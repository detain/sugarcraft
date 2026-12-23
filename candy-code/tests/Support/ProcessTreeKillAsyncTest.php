<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * Audit R3: {@see ProcessContainment::killTreeAsync()} and
 * {@see ProcessContainment::reapAsync()} do the work killTree() and the
 * bounded WNOHANG reaps did, without holding the event-loop thread for it.
 *
 * What waits is the grace and the reap. Stopping the tree and signaling it is
 * one step inside the call: what the loop would run between the two can wait
 * for a lock a stopped process holds, and then the signal never comes.
 */
final class ProcessTreeKillAsyncTest extends TestCase
{
    use ReapsForkedChildrenTrait;

    /** @var list<int> */
    private array $strays = [];

    private string $dir = '';

    protected function setUp(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('posix_kill') || !\function_exists('posix_getpgrp')) {
            self::markTestSkipped('ext-pcntl and ext-posix are required to fork and signal a real tree.');
        }
        if (!ProcessTree::available()) {
            self::markTestSkipped('the tree walk is Linux /proc only; elsewhere killTreeAsync() is the direct kill.');
        }
        if (ProcessContainment::detachedSpawnBinary() === '') {
            self::markTestSkipped('no usable setsid(1): commands are not detached, so there is no group to orphan.');
        }

        $this->dir = \sys_get_temp_dir() . '/killtree_async_' . \getmypid() . '_' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->reapTrackedForkedChildren();
        foreach ($this->strays as $pid) {
            @\posix_kill($pid, 9);
        }
        if ($this->dir !== '' && \is_dir($this->dir)) {
            foreach (\glob($this->dir . '/*') ?: [] as $file) {
                @\unlink($file);
            }
            @\rmdir($this->dir);
        }

        parent::tearDown();
    }

    /**
     * A stopped process keeps its locks, so it may not stay stopped while the
     * caller does something else: when the call returns, the whole tree has
     * its signal, and no tick of the loop was needed for it.
     */
    public function testTheTreeIsKilledWhenTheCallReturns(): void
    {
        $marker = 'sleep 30.' . \random_int(100000, 999999);
        $child = $this->forkTracked();
        if ($child === 0) {
            (new Bash($this->dir))->execute(['command' => $marker]);
            ForkedChild::exitNow(0);
        }
        $command = ProcessTreeKillTest::awaitRunning($marker, 5.0);
        \array_push($this->strays, ...$command);
        self::assertNotSame([], $command, 'fixture: the command never started');

        $resolved = false;
        ProcessContainment::killTreeAsync($child, new \React\EventLoop\StreamSelectLoop())->then(static function () use (&$resolved): void {
            $resolved = true;
        });
        self::assertTrue($resolved, 'the kill was left to a loop');

        \pcntl_waitpid($child, $status);
        $this->forgetForkedChild($child);
        self::assertTrue(\pcntl_wifsignaled($status) && \pcntl_wtermsig($status) === 9, 'the root was not SIGKILLed');
        self::assertSame([], ProcessTreeKillTest::survivingAfter($marker, 2.0), 'the setsid command outlived the async tree kill');
    }

    /** Nothing of the kill is left for later, when the caller may be gone. */
    public function testACallerThatIsKilledRightAfterItLeavesNoStoppedProcessBehind(): void
    {
        $caller = $this->forkTracked();
        if ($caller === 0) {
            $child = $this->forkTracked();
            if ($child === 0) {
                for ($i = 0; $i < 4_000; $i++) {
                    \usleep(5_000);
                }
                ForkedChild::exitNow(0);
            }
            \file_put_contents($this->dir . '/child', (string) $child);
            ProcessContainment::killTreeAsync($child, new \React\EventLoop\StreamSelectLoop());
            ForkedChild::exitNow(0);
        }
        \pcntl_waitpid($caller, $status);
        $this->forgetForkedChild($caller);
        $child = (int) \file_get_contents($this->dir . '/child');
        self::assertGreaterThan(0, $child);
        $this->strays[] = $child;

        $this->await(static fn (): bool => ProcessTree::stat($child) === null);
    }

    /** The same with a grace: nobody is stopped through it, and each is asked once. */
    public function testAGraceBeginsWithEverybodyRunningAndAskedOnce(): void
    {
        $child = $this->forkTracked();
        if ($child === 0) {
            \pcntl_async_signals(true);
            \pcntl_signal(\SIGTERM, function (): void {
                \file_put_contents($this->dir . '/terms', 'x', \FILE_APPEND);
            });
            \file_put_contents($this->dir . '/up', '');
            for ($i = 0; $i < 4_000; $i++) {
                \usleep(5_000);
            }
            ForkedChild::exitNow(0);
        }
        $this->await(fn (): bool => \is_file($this->dir . '/up'));

        $loop = new \React\EventLoop\StreamSelectLoop();
        $done = false;
        ProcessContainment::killTreeAsync($child, $loop, 0.3)->then(static function () use (&$done): void {
            $done = true;
        });
        // No tick yet, and it runs: it hears the signal.
        $this->await(fn (): bool => \is_file($this->dir . '/terms'));
        self::assertFalse($done);
        $loop->run();

        self::assertTrue($done);
        \pcntl_waitpid($child, $status);
        $this->forgetForkedChild($child);
        self::assertTrue(\pcntl_wifsignaled($status) && \pcntl_wtermsig($status) === 9);
        self::assertSame('x', \file_get_contents($this->dir . '/terms'));
    }

    /** What runs between two statements could wait for a lock the stopped tree holds. */
    public function testNoSignalHandlerRunsWhileTheTreeIsStopped(): void
    {
        $child = $this->forkTracked();
        if ($child === 0) {
            for ($i = 0; $i < 4_000; $i++) {
                \usleep(5_000);
            }
            ForkedChild::exitNow(0);
        }
        $seen = [];
        $previous = \pcntl_async_signals(true);
        \pcntl_signal(\SIGCHLD, static function () use (&$seen, $child): void {
            $seen[] = ProcessTree::stat($child)['state'] ?? 'gone';
        });
        try {
            ProcessContainment::killTree($child);
            $this->await(static function () use (&$seen): bool {
                return $seen !== [];
            });
        } finally {
            \pcntl_signal(\SIGCHLD, \SIG_DFL);
            \pcntl_async_signals($previous);
        }
        \pcntl_waitpid($child, $status);
        $this->forgetForkedChild($child);

        self::assertNotContains('T', $seen);
    }

    /** @param \Closure(): bool $done */
    private function await(\Closure $done): void
    {
        $deadline = \microtime(true) + 5.0;
        while (!$done() && \microtime(true) < $deadline) {
            \usleep(5_000);
        }
        self::assertTrue($done());
    }

    /**
     * The loop stops while the grace is still running, Ctrl+C right after
     * Escape: only the shutdown entry stands between a SIGTERM-ignoring tree
     * and a process that exits leaving it alive.
     *
     * Driven in a separate PHP process. Its output goes to a file, never to a
     * pipe this test reads, so a tree that is left cannot hold the exec() open;
     * timeout(1) bounds it anyway. Both tree members trap
     * SIGTERM and drop a marker file instead of exiting; the driver runs its
     * loop until both markers exist (so the 15 provably went out and the 9,
     * 30 s of grace away, provably did not), then stops the loop and exits.
     */
    public function testAGraceTheLoopNeverFinishesEndsInSigkillAtShutdown(): void
    {
        $script = $this->dir . '/grace.php';
        $log = $this->dir . '/grace.log';
        \file_put_contents($script, \sprintf(<<<'PHP'
            <?php
            declare(strict_types=1);
            require %s;
            $dir = %s;
            $stubborn = static function (string $name) use ($dir): void {
                pcntl_async_signals(true);
                pcntl_signal(SIGTERM, static function () use ($dir, $name): void {
                    @file_put_contents($dir . '/term-' . $name, 'seen');
                });
            };
            $child = pcntl_fork();
            if ($child === 0) {
                $stubborn('child');
                $grandchild = pcntl_fork();
                if ($grandchild === 0) {
                    $stubborn('grandchild');
                    file_put_contents($dir . '/grandchild.pid', (string) posix_getpid());
                    while (true) {
                        usleep(10000);
                    }
                }
                while (true) {
                    usleep(10000);
                }
            }
            echo $child, "\n";
            $deadline = microtime(true) + 5.0;
            while (!is_file($dir . '/grandchild.pid') && microtime(true) < $deadline) {
                usleep(10000);
            }
            usleep(50000);
            $loop = new \React\EventLoop\StreamSelectLoop();
            \SugarCraft\Code\Support\ProcessContainment::killTreeAsync($child, $loop, 30.0);
            $loop->addPeriodicTimer(0.005, static function () use ($loop, $dir): void {
                if (is_file($dir . '/term-child') && is_file($dir . '/term-grandchild')) {
                    echo "in-grace\n";
                    $loop->stop();
                }
            });
            $loop->addTimer(10.0, static fn() => $loop->stop());
            $loop->run();
            echo "stopped\n";
            PHP,
            \var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            \var_export($this->dir, true),
        ));

        \exec(
            HostProc::sh('timeout -s KILL 30 ' . \escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg($script)
                . ' > ' . \escapeshellarg($log) . ' 2>&1'),
            $unused,
            $exit,
        );
        $lines = \file($log, \FILE_IGNORE_NEW_LINES) ?: [];
        $members = \array_filter([
            (int) ($lines[0] ?? 0),
            (int) @\file_get_contents($this->dir . '/grandchild.pid'),
        ], static fn(int $pid): bool => $pid > 0);
        \array_push($this->strays, ...$members);

        self::assertSame(0, $exit, 'the driver script failed: ' . \implode("\n", $lines));
        self::assertCount(2, $members, 'fixture: the tree never came up: ' . \implode("\n", $lines));
        self::assertContains('in-grace', $lines, 'the loop stopped before both members had their SIGTERM: ' . \implode("\n", $lines));

        $deadline = \microtime(true) + 2.0;
        do {
            $alive = \array_values(\array_filter(
                $members,
                static fn(int $pid): bool => \posix_kill($pid, 0)
                    && !\in_array(ProcessTree::stat($pid)['state'] ?? 'X', ['Z', 'X'], true),
            ));
            if ($alive !== []) {
                \usleep(20_000);
            }
        } while ($alive !== [] && \microtime(true) < $deadline);
        self::assertSame([], $alive, 'a grace stranded by a stopped loop left its SIGTERM-ignoring tree alive after the process exited');
    }

    public function testRefusesZeroAndTheCallersOwnPid(): void
    {
        $sentinel = $this->dir . '/alive';
        $child = $this->forkTracked();
        if ($child === 0) {
            // Own group first, so a regression that DID signal 0 or self stops
            // or kills only this child, never the runner.
            \posix_setpgid(0, 0);
            ProcessContainment::killTreeAsync(0);
            ProcessContainment::killTreeAsync(\posix_getpid());
            \file_put_contents($sentinel, 'ok');
            ForkedChild::exitNow(0);
        }

        $deadline = \microtime(true) + 3.0;
        while (\pcntl_waitpid($child, $status, \WNOHANG) === 0 && \microtime(true) < $deadline) {
            \usleep(10_000);
        }
        $this->forgetForkedChild($child);
        @\posix_kill($child, 9);

        self::assertFileExists($sentinel, 'killTreeAsync() signalled pid 0 or the caller itself');
    }

    public function testReapAsyncCollectsAnExitedChildWithoutArmingATimer(): void
    {
        $child = $this->forkTracked();
        if ($child === 0) {
            ForkedChild::exitNow(0);
        }
        $deadline = \microtime(true) + 2.0;
        while ((ProcessTree::stat($child)['state'] ?? 'X') !== 'Z' && \microtime(true) < $deadline) {
            \usleep(5_000);
        }

        $unreaped = null;
        ProcessContainment::reapAsync([$child], 0.1)->then(static function (array $left) use (&$unreaped): void {
            $unreaped = $left;
        });
        $this->forgetForkedChild($child);

        self::assertSame([], $unreaped, 'an already-exited child is collected on the first, synchronous poll');
        self::assertSame(-1, \pcntl_waitpid($child, $status, \WNOHANG), 'the reap left a zombie');
    }

    /**
     * The give-up half, which is where the old window cost the loop its whole
     * budget: a child nothing killed is polled on timers, handed back, and the
     * call itself returns at once.
     */
    public function testReapAsyncGivesUpOnALiveChildWithoutBlocking(): void
    {
        $child = $this->forkTracked();
        if ($child === 0) {
            \usleep(3_000_000);
            ForkedChild::exitNow(0);
        }

        $started = \microtime(true);
        $promise = ProcessContainment::reapAsync([$child], 0.1, 0.005, Loop::get());
        $returnedAfter = \microtime(true) - $started;

        $unreaped = null;
        $promise->then(static function (array $left) use (&$unreaped): void {
            $unreaped = $left;
        });
        self::assertNull($unreaped, 'a live child cannot have been settled synchronously');
        self::assertLessThan(0.05, $returnedAfter, 'reapAsync() spent its budget on the caller\'s thread');

        $this->settle($promise);
        self::assertSame([$child], $unreaped, 'the live child must be handed back for a later sweep');
        self::assertTrue(\posix_kill($child, 0), 'fixture: the child must still be alive');
    }

    private function settle(PromiseInterface $promise): void
    {
        $loop = Loop::get();
        $done = false;
        $promise->then(static function () use (&$done, $loop): void {
            $done = true;
            $loop->stop();
        });
        if (!$done) {
            $guard = $loop->addTimer(10.0, static fn() => $loop->stop());
            $loop->run();
            $loop->cancelTimer($guard);
        }
    }
}
