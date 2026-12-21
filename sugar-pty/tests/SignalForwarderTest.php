<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use SugarCraft\Pty\Posix\PosixChild;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\SigchldOwner;
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Pty\Tests\Support\RecordingLoop;

final class SignalForwarderTest extends TestCase
{
    use \SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

    private const SAFETY_SECONDS = 5.0;

    /** @var list<PosixChild> children the SIGCHLD-ledger pins spawn */
    private array $spawned = [];

    protected function tearDown(): void
    {
        foreach ($this->spawned as $child) {
            if (!$child->exited()) {
                $child->kill(9);
            }
            $child->wait();
        }
        $this->spawned = [];
        // Guard against handler bleed across tests — restore default
        // dispositions for every signal we touch.
        if (\defined('SIGWINCH')) {
            SignalForwarder::reset(SIGWINCH);
        }
        if (\defined('SIGCHLD')) {
            SignalForwarder::reset(SIGCHLD);
        }
        if (\defined('SIGUSR1')) {
            SignalForwarder::reset(SIGUSR1);
        }
    }

    public function testPcntlReadyReflectsExtensionAvailability(): void
    {
        $this->assertSame(
            \function_exists('pcntl_signal') && \function_exists('pcntl_signal_dispatch'),
            SignalForwarder::pcntlReady(),
        );
    }

    public function testAttachSigwinchInstallsHandlerAndReturnsTrue(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $invocations = 0;
            $ok = SignalForwarder::attachSigwinch(
                $pty,
                function () use (&$invocations): array {
                    $invocations++;
                    return ['cols' => 100, 'rows' => 30];
                },
                async: false,  // dispatch sync so we can drive signal delivery deterministically
            );

            $this->assertTrue($ok);

            // Deliver SIGWINCH to ourselves, dispatch the queued
            // handler, then assert the kernel-stored winsize matches
            // what the size provider returned.
            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            $this->assertSame(1, $invocations, 'size provider should have been invoked exactly once');
            $size = $pty->size();
            $this->assertSame(100, $size['cols']);
            $this->assertSame(30,  $size['rows']);
        } finally {
            $pty->close();
        }
    }

    public function testSigwinchHandlerNoOpsAfterPtyClose(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        $invocations = 0;
        SignalForwarder::attachSigwinch(
            $pty,
            function () use (&$invocations): array {
                $invocations++;
                return ['cols' => 90, 'rows' => 25];
            },
            async: false,
        );

        $pty->close();

        // Once the master is closed, SIGWINCH receipt must NOT call the
        // size provider — the handler short-circuits via isClosed().
        \posix_kill(\posix_getpid(), SIGWINCH);
        SignalForwarder::dispatch();

        $this->assertSame(0, $invocations, 'size provider must not run after close()');
    }

    public function testSigwinchHandlerSwallowsProviderExceptions(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            SignalForwarder::attachSigwinch(
                $pty,
                function (): array {
                    throw new \RuntimeException('size lookup blew up');
                },
                async: false,
            );

            // Must NOT throw, must NOT crash dispatch.
            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            // Master still operational after the swallowed throw.
            $this->assertFalse($pty->isClosed());
        } finally {
            $pty->close();
        }
    }

    public function testAttachSigchldInstallsHandler(): void
    {
        $this->requirePcntl();
        if (!\defined('SIGCHLD')) {
            $this->markTestSkipped('SIGCHLD is not defined on this host.');
        }

        $reaped = false;
        $ok = SignalForwarder::attachSigchld(
            function () use (&$reaped): void {
                $reaped = true;
            },
            async: false,
        );

        $this->assertTrue($ok);

        \posix_kill(\posix_getpid(), SIGCHLD);
        SignalForwarder::dispatch();

        $this->assertTrue($reaped, 'reaper callback should run on SIGCHLD');
    }

    public function testReadSurvivesEintrFromSigwinch(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH not available.');
        }

        // Schedule a SIGWINCH for ~30 ms from now. The master read() is
        // mid-stream_select; the signal interrupts it (EINTR) and the
        // read loop dispatches pending pcntl handlers and re-arms the
        // deadline. The full read should still time out at ~80 ms,
        // not abort early on the EINTR.
        \pcntl_async_signals(true);
        $invocations = 0;

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            SignalForwarder::attachSigwinch(
                $pty,
                function () use (&$invocations): array {
                    $invocations++;
                    return ['cols' => 110, 'rows' => 35];
                },
            );

            // Fork an alarm via pcntl_alarm — but pcntl_alarm sends
            // SIGALRM, not SIGWINCH. Easier to schedule the kill via
            // a tick-based registered shutdown; simpler still: use a
            // tiny child process to deliver the SIGWINCH.
            $pid = \posix_getpid();
            $alarmChild = \proc_open(
                ['/bin/sh', '-c', "sleep 0.03 && kill -WINCH {$pid}"],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
            );
            $this->assertIsResource($alarmChild);

            $start = \microtime(true);
            $bytes = $pty->read(1024, 0.08);
            $elapsed = \microtime(true) - $start;

            // Reap the alarm helper — its job is done.
            foreach ($pipes as $p) {
                if (\is_resource($p)) {
                    \fclose($p);
                }
            }
            \proc_close($alarmChild);

            $this->assertNull($bytes, 'read must still time out cleanly after EINTR retry');
            $this->assertGreaterThanOrEqual(0.07, $elapsed, "read returned too fast — EINTR likely aborted the wait (elapsed: {$elapsed}s)");
            $this->assertLessThan(1.0, $elapsed, 'read overshot timeout wildly');
            $this->assertGreaterThanOrEqual(1, $invocations, 'SIGWINCH handler should have run during the read');
        } finally {
            $pty->close();
        }
    }

    public function testChildSeesResizeAfterSigwinch(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();
        if (!\is_executable('/usr/bin/tput') && !\is_executable('/bin/tput')) {
            $this->markTestSkipped('tput not available.');
        }
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH not available.');
        }

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        $tmp = \tempnam(\sys_get_temp_dir(), 'sugar-pty-sigwinch-');
        $this->assertNotFalse($tmp);

        try {
            SignalForwarder::attachSigwinch(
                $pty,
                fn (): array => ['cols' => 142, 'rows' => 47],
                async: false,
            );

            // Spawn a child that sleeps long enough for us to deliver
            // the SIGWINCH AND for the dispatch to land before tput
            // queries TIOCGWINSZ on the slave PTY.
            $child = $pair->slave()->spawn(
                ['/bin/sh', '-c', "sleep 0.05; tput cols > {$tmp}; tput lines >> {$tmp}"],
                ['TERM' => 'xterm-256color', 'PATH' => '/usr/bin:/bin'],
            );

            // Deliver + dispatch SIGWINCH while the child is in its
            // sleep — the resize lands before tput runs.
            \usleep(10_000);
            \posix_kill(\posix_getpid(), SIGWINCH);
            SignalForwarder::dispatch();

            $exit = $child->wait();
            $this->assertSame(0, $exit);

            $out = (string) \file_get_contents($tmp);
            $lines = \array_values(\array_filter(\explode("\n", \trim($out)), 'is_numeric'));
            $this->assertCount(2, $lines, "expected two numeric lines, got: " . \var_export($out, true));
            $this->assertSame('142', $lines[0]);
            $this->assertSame('47',  $lines[1]);
        } finally {
            if (\file_exists($tmp)) {
                \unlink($tmp);
            }
            $pty->close();
        }
    }

    private function requireSigchldLifecycle(): void
    {
        $this->requirePcntl();
        if (!\defined('SIGCHLD')) {
            $this->markTestSkipped('SIGCHLD is not defined on this host.');
        }
        if (!\function_exists('pcntl_async_signals') || !\function_exists('pcntl_signal_get_handler')) {
            $this->markTestSkipped('pcntl_async_signals / pcntl_signal_get_handler required.');
        }
    }

    public function testFullResetDetachesTrackedHandlersAndClearsAsyncState(): void
    {
        $this->requireSigchldLifecycle();

        $this->assertTrue(SignalForwarder::attachSigchld(static fn () => null));
        $this->assertContains(SIGCHLD, SignalForwarder::attachedSignals());
        $this->assertTrue(SignalForwarder::asyncEnabled());

        SignalForwarder::reset();

        $this->assertSame([], SignalForwarder::attachedSignals());
        $this->assertFalse(SignalForwarder::asyncEnabled());
        // The disposition itself must be back to default, not just the
        // bookkeeping — a long-lived process must not leak handlers
        // into its next logical session.
        $this->assertSame(\SIG_DFL, \pcntl_signal_get_handler(SIGCHLD));
    }

    public function testTargetedResetKeepsAsyncStateForRemainingHandlers(): void
    {
        $this->requireSigchldLifecycle();

        try {
            $this->assertTrue(SignalForwarder::attachSigchld(static fn () => null));
            $this->assertTrue(SignalForwarder::asyncEnabled());

            SignalForwarder::reset(SIGCHLD);

            $this->assertNotContains(SIGCHLD, SignalForwarder::attachedSignals());
            $this->assertSame(\SIG_DFL, \pcntl_signal_get_handler(SIGCHLD));
            // Other handlers in the process may still rely on async
            // dispatch — only the no-argument full reset may undo it.
            $this->assertTrue(SignalForwarder::asyncEnabled());
        } finally {
            SignalForwarder::reset();
        }
    }

    /**
     * A targeted reset must detach exactly what was attached: a host
     * handler on a signal this class never installed stays in place
     * (PTY-35). Before the fix the targeted leg SIG_DFL'd any signo it
     * was handed, laundering an installed host handler into null-land.
     */
    public function testTargetedResetLeavesUnattachedHostDispositionsAlone(): void
    {
        $this->requireSigchldLifecycle();
        if (!\defined('SIGUSR1')) {
            $this->markTestSkipped('SIGUSR1 is not defined on this host.');
        }

        $hostHandler = static function (int $signo): void {};
        \pcntl_signal(SIGUSR1, $hostHandler);

        try {
            $this->assertNotContains(SIGUSR1, SignalForwarder::attachedSignals());

            SignalForwarder::reset(SIGUSR1);

            $this->assertSame(
                $hostHandler,
                \pcntl_signal_get_handler(SIGUSR1),
                'the targeted reset must not uninstall a handler it never installed',
            );
        } finally {
            \pcntl_signal(SIGUSR1, \SIG_DFL);
        }
    }

    public function testAttachAfterFullResetReenablesAsyncDispatch(): void
    {
        $this->requireSigchldLifecycle();

        try {
            SignalForwarder::reset();
            $this->assertFalse(SignalForwarder::asyncEnabled());

            $this->assertTrue(SignalForwarder::attachSigchld(static fn () => null));
            $this->assertTrue(SignalForwarder::asyncEnabled());
        } finally {
            SignalForwarder::reset();
        }
    }

    /**
     * sugar-pty-009, the storm shape: N rapid SIGWINCHes raise one flag
     * and the next drain performs ONE resize work unit. The work unit is
     * the only path that reaches SizeIoctl — and on arm64 Darwin that
     * path is the one that spawns stty(1) — so counting work units through
     * the class seam is what proves a window drag can no longer be a
     * process-spawn storm.
     */
    public function testSigwinchStormCoalescesIntoOneResizeWorkUnit(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH is not defined on this host.');
        }

        // Full reset zeroes the counters these pins read.
        SignalForwarder::reset();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $consulted = 0;
            $reported = 0;
            $this->assertTrue(SignalForwarder::attachSigwinchToFd(
                $pty->fd(),
                function () use (&$consulted): array {
                    ++$consulted;

                    return ['cols' => 132, 'rows' => 43];
                },
                function (int $cols, int $rows) use (&$reported): void {
                    ++$reported;
                },
                async: false,
            ));

            for ($i = 0; $i < 25; ++$i) {
                \posix_kill(\posix_getpid(), SIGWINCH);
            }
            SignalForwarder::dispatch();

            $this->assertSame(1, $consulted, 'a storm must consult the size provider once, not once per signal');
            $this->assertSame(1, $reported, 'the resize hook must fire once per storm');
            $this->assertSame(1, SignalForwarder::resizeWorkUnits(), 'exactly one resize work unit for 25 signals');
            $this->assertFalse(SignalForwarder::resizePending(), 'the drain cleared the flag');
            $this->assertSame([], SignalForwarder::resizeFailures(), 'a clean storm resize records no failure');

            $size = $pty->size();
            $this->assertSame(132, $size['cols']);
            $this->assertSame(43, $size['rows']);
        } finally {
            SignalForwarder::reset();
            $pty->close();
        }
    }

    /**
     * sugar-pty-009: nothing on the handler path may spawn a child. The
     * handler runs (async dispatch, mid-opcode) and stops at the flag —
     * the size provider, the ioctl and the caller hook all wait for the
     * drain. resizeWorkUnits() is the counted seam: it must not move
     * while only handlers have executed.
     */
    public function testSigwinchHandlerItselfPerformsNoResizeWork(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH is not defined on this host.');
        }

        SignalForwarder::reset();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        try {
            $consulted = 0;
            $this->assertTrue(SignalForwarder::attachSigwinchToFd(
                $pty->fd(),
                function () use (&$consulted): array {
                    ++$consulted;

                    return ['cols' => 118, 'rows' => 38];
                },
                null,
                async: true,
            ));

            \posix_kill(\posix_getpid(), SIGWINCH);
            // Async dispatch runs the handler at the next opcode boundary,
            // so by this line the signal has already been "handled".
            $this->assertTrue(SignalForwarder::resizePending(), 'the handler must have raised the flag');
            $this->assertSame(0, $consulted, 'the handler must not consult the size provider');
            $this->assertSame(0, SignalForwarder::resizeWorkUnits(), 'the handler must not run a resize work unit');

            $this->assertSame(1, SignalForwarder::drainResizes(), 'the drain performs the queued work');
            $this->assertSame(1, $consulted);
            $this->assertSame(1, SignalForwarder::resizeWorkUnits());
            $this->assertFalse(SignalForwarder::resizePending());
        } finally {
            SignalForwarder::reset();
            $pty->close();
        }
    }

    /**
     * sugar-pty-009: the catch-all used to eat every failure. A throwing
     * size provider is now named, counted, and warned about ONCE per leg,
     * and the drain never lets it escape into the caller's loop.
     */
    public function testResizeFailureIsNamedCountedAndWarnedOnce(): void
    {
        $this->requirePtySyscalls();
        $this->requirePcntl();
        if (!\defined('SIGWINCH')) {
            $this->markTestSkipped('SIGWINCH is not defined on this host.');
        }

        SignalForwarder::reset();

        $pair = (new PosixPtySystem())->open();
        $pty = $pair->master();
        $warnings = [];
        \set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
            $warnings[] = $msg;

            return true;
        });

        try {
            $this->assertTrue(SignalForwarder::attachSigwinch(
                $pty,
                static function (): array {
                    throw new \RuntimeException('size lookup blew up');
                },
                async: false,
            ));

            for ($storm = 0; $storm < 2; ++$storm) {
                \posix_kill(\posix_getpid(), SIGWINCH);
                // Must not throw across the drain: the host's loop survives
                // a failing resize exactly like it survived the old silent
                // handler — but now it can ASK what happened.
                SignalForwarder::dispatch();
            }

            $failures = SignalForwarder::resizeFailures();
            $this->assertArrayHasKey('sizeProvider', $failures);
            $this->assertSame(2, $failures['sizeProvider']['count'], 'every failed leg is counted');
            $this->assertStringContainsString('size lookup blew up', $failures['sizeProvider']['message']);
            $this->assertCount(1, $warnings, 'one leg name warns once, however often it fails');
            $this->assertStringContainsString('sizeProvider', $warnings[0]);
            $this->assertFalse($pty->isClosed(), 'a swallowed resize must leave the master alone');
        } finally {
            \restore_error_handler();
            SignalForwarder::reset();
            $pty->close();
        }
    }

    /**
     * sp-S31 (sugar-pty-026): a mid-process reset that detaches SIGCHLD
     * must nudge the owner ledger itself. The displacement is real here:
     * SignalForwarder stays attached while a bare host restore leaves the
     * disposition SIG_DFL, so the loop's onExit() listener arms against a
     * default disposition — and the reset's SIG_DFL leg then replaces the
     * loop's own handler. The handover must fire on the reset() call, not
     * at the listener's next slow re-check.
     */
    public function testMidProcessResetNudgesTheDisplacedSigchldOwner(): void
    {
        $this->requireSigchldLifecycle();

        $this->assertTrue(SignalForwarder::attachSigchld(static fn () => null, async: false));
        \pcntl_signal(SIGCHLD, \SIG_DFL);

        $loop = new RecordingLoop();
        $child = $this->spawnShell('sleep 0.2; exit 5');
        $exit = null;
        $child->waitAsync($loop, 0.01)->then(static function (int $code) use (&$exit): void {
            $exit = $code;
        });
        $this->assertSame([SIGCHLD], $loop->signalsAdded, 'the wait must arm the loop SIGCHLD listener');
        $this->assertSame([], $loop->periodicTimers, 'no fallback poll before the displacement');

        try {
            SignalForwarder::reset(SIGCHLD);

            $this->assertSame(
                [0.01],
                $loop->periodicTimers,
                'the displaced owner must see the notification from reset() at once',
            );

            $this->runBounded($loop, static fn (): bool => $exit !== null);
            $this->assertSame(5, $exit, 'the handed-over wait must still resolve through the poll');
        } finally {
            SignalForwarder::reset();
            \pcntl_signal(SIGCHLD, \SIG_DFL);
        }
    }

    /**
     * The nudge is gated on the SIGCHLD leg: a reset that detaches nothing
     * owes the owner ledger no notification, and one that detaches SIGCHLD
     * owes exactly one. Counted straight against the ledger so the gate
     * itself, not only the handover, is pinned.
     */
    public function testSigchldNudgeIsGatedOnTheDetachedLeg(): void
    {
        $this->requireSigchldLifecycle();

        SignalForwarder::reset();

        $notifications = 0;
        $handover = static function () use (&$notifications): void {
            ++$notifications;
        };
        $watchId = SigchldOwner::watch($handover);
        try {
            SignalForwarder::reset(SIGCHLD);
            $this->assertSame(0, $notifications, 'a reset that detached nothing must not nudge the ledger');

            $this->assertTrue(SignalForwarder::attachSigchld(static fn () => null, async: false));
            $this->assertSame(1, $notifications, 'attachSigchld already nudges: the watch entry is live');

            SignalForwarder::reset(SIGCHLD);
            $this->assertSame(2, $notifications, 'detaching SIGCHLD must nudge once more');
        } finally {
            SigchldOwner::unwatch($watchId);
            SignalForwarder::reset();
        }
    }

    private function requirePosix(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('sugar-pty is POSIX-only; Windows ConPTY is a separate port.');
        }
        if (!\is_executable('/bin/sh')) {
            $this->markTestSkipped('/bin/sh is not executable on this host.');
        }
    }

    private function spawnShell(string $script): PosixChild
    {
        $this->requirePosix();
        $proc = \proc_open(
            ['/bin/sh', '-c', $script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->assertIsResource($proc);
        $status = \proc_get_status($proc);
        $child = new PosixChild((int) $status['pid'], $proc);
        $this->spawned[] = $child;

        return $child;
    }

    /**
     * Run $loop until $done() holds, checked every 10 ms, behind the safety
     * cap; $done must read its state by reference. The check re-arms
     * one-shot timers, so it never shows up among the periodic timers a
     * test asserts on.
     */
    private function runBounded(LoopInterface $loop, callable $done): void
    {
        $check = null;
        $arm = static function () use (&$arm, &$check, $loop, $done): void {
            $check = $loop->addTimer(0.01, static function () use ($arm, $loop, $done): void {
                if ($done()) {
                    $loop->stop();

                    return;
                }
                $arm();
            });
        };
        $arm();
        $safety = $loop->addTimer(self::SAFETY_SECONDS, static fn () => $loop->stop());
        $loop->run();
        if ($check !== null) {
            $loop->cancelTimer($check);
        }
        $loop->cancelTimer($safety);
    }
}
