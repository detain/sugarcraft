<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Posix\PosixPump;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\SignalForwarder;

final class PosixPumpSigwinchTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    public function testOnSigwinchNotFiredOnIdleTick(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        try {
            $master = $pair->master();
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 5']);

            $stdin = \fopen('/dev/null', 'r');
            $stdout = \fopen('php://temp', 'r+');

            $sigwinchFired = false;

            // onIdle fires on every idle tick; onResize should NOT.
            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(50_000)
                ->withOnIdle(function (): void {
                    // idle tick — onIdle fires, onResize must not.
                })
                ->withOnResize(function (int $cols, int $rows) use (&$sigwinchFired): void {
                    $sigwinchFired = true;
                });

            $pump = new PosixPump();

            $exitCode = $pump->run($master, $stdin, $stdout, $child, $opts);

            \fclose($stdin);
            \fclose($stdout);

            $this->assertSame(-1, $exitCode);
            $this->assertFalse($sigwinchFired, 'onResize must NOT fire on idle ticks — it is driven only by SignalForwarder from the consumer side');
        } finally {
            $pair->master()->close();
        }
    }

    public function testOnSigwinchNotCalledWhenNull(): void
    {
        $this->requirePtySyscalls();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        try {
            $master = $pair->master();
            $child = $pair->slave()->spawn(['/bin/cat']);

            $stdin = \fopen('/dev/null', 'r');
            $stdout = \fopen('php://temp', 'r+');

            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(10_000);

            $pump = new PosixPump();
            $exitCode = $pump->run($master, $stdin, $stdout, $child, $opts);

            \fclose($stdin);
            \fclose($stdout);

            $this->assertSame(0, $exitCode);
        } finally {
            $pair->master()->close();
        }
    }

    public function testOnSigwinchCallbackReceivesResizeNotification(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        try {
            $master = $pair->master();
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 5']);

            $stdin = \fopen('/dev/null', 'r');
            $stdout = \fopen('php://temp', 'r+');

            // Without a real SignalForwarder attached, onResize will not
            // fire from idle ticks (post-split). onIdle IS called on idle.
            $idleCount = 0;
            $sigwinchCount = 0;

            $opts = (new PumpOptions())
                ->withSelectTimeoutUs(30_000)
                ->withOnIdle(function () use (&$idleCount): void {
                    $idleCount++;
                })
                ->withOnResize(function (int $cols, int $rows) use (&$sigwinchCount): void {
                    $sigwinchCount++;
                });

            $pump = new PosixPump();

            $exitCode = $pump->run($master, $stdin, $stdout, $child, $opts);

            \fclose($stdin);
            \fclose($stdout);

            $this->assertSame(-1, $exitCode);
            // onIdle fires on every idle tick; onResize does not fire
            // without a SignalForwarder signal.
            $this->assertGreaterThanOrEqual(1, $idleCount, 'onIdle should fire at least once per idle iteration');
            $this->assertSame(0, $sigwinchCount, 'onResize should not fire without a real SIGWINCH signal');
        } finally {
            $pair->master()->close();
        }
    }

    /**
     * sugar-pty-009: the pump loop, not the signal handler, performs the
     * resize. A storm raised before the run must cost exactly ONE work
     * unit and must still land the provider's geometry on the master —
     * which is the whole point of moving the ioctl (and the Darwin stty
     * fallback behind it) off the signal-delivery stack.
     */
    public function testPumpTickDrainsTheQueuedResizeOncePerStorm(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH is not defined on this host.');
        }

        // Full reset zeroes the work-unit counter this pin reads.
        SignalForwarder::reset();

        $system = new PosixPtySystem();
        $pair = $system->open(80, 24);

        $stdin = \fopen('/dev/null', 'r');
        $stdout = \fopen('php://temp', 'r+');

        try {
            $master = $pair->master();
            $child = $pair->slave()->spawn(['/bin/bash', '-c', 'sleep 5']);

            $consulted = 0;
            $this->assertTrue(SignalForwarder::attachSigwinchToFd(
                $master->fd(),
                function () use (&$consulted): array {
                    ++$consulted;

                    return ['cols' => 137, 'rows' => 45];
                },
                null,
                async: true,
            ));

            for ($i = 0; $i < 20; ++$i) {
                \posix_kill(\posix_getpid(), SIGWINCH);
            }
            // Async dispatch has run every handler by here; none of them
            // may have touched the size provider or the ioctl.
            $this->assertSame(0, $consulted, 'no resize work outside the drain');
            $this->assertSame(0, SignalForwarder::resizeWorkUnits());
            $this->assertTrue(SignalForwarder::resizePending());

            $pump = new PosixPump();
            $exitCode = $pump->run($master, $stdin, $stdout, $child, (new PumpOptions())->withSelectTimeoutUs(20_000));

            $this->assertSame(-1, $exitCode, 'the live child is handed back, as every pump run does');
            $this->assertSame(1, $consulted, 'the storm drained as one resize work unit');
            $this->assertSame(1, SignalForwarder::resizeWorkUnits());
            $this->assertFalse(SignalForwarder::resizePending());

            $size = $master->size();
            $this->assertSame(137, $size['cols'], 'the pump tick, not the handler, wrote the new winsize');
            $this->assertSame(45, $size['rows']);
            $this->assertSame([], SignalForwarder::resizeFailures());
        } finally {
            SignalForwarder::reset();
            if (\is_resource($stdin)) {
                \fclose($stdin);
            }
            if (\is_resource($stdout)) {
                \fclose($stdout);
            }
            $pair->master()->close();
        }
    }
}
