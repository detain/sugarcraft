<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\ChildPump;
use SugarCraft\Async\ChildResult;
use SugarCraft\Async\ChildRun;
use SugarCraft\Async\WindowsPipes;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * Cancel, the opt-in idle deadline and the Windows stdin branch, for both the
 * blocking run() and the loop-driven launch(). launch() runs on a private
 * StreamSelectLoop, never the shared Loop::get().
 */
final class ChildRunControlTest extends TestCase
{
    private function php(string $code): array
    {
        return [PHP_BINARY, '-r', $code];
    }

    private function requirePosixPipes(): void
    {
        if (WindowsPipes::runtimeNeedsIt()) {
            $this->markTestSkipped('launch() reads through stream callbacks, which Windows pipes do not offer.');
        }
    }

    /**
     * Run the loop until $promise settles or $budget seconds pass; a rejection is rethrown.
     *
     * A promise launch() already settled (a token cancelled before launch) skips
     * the loop: its callbacks ran before run(), where stop() is lost, so the loop
     * would sit out the whole budget. Same shape as ChildRunLaunchTest::settle().
     */
    private function settle(LoopInterface $loop, PromiseInterface $promise, float $budget = 10.0): ChildResult
    {
        $result = null;
        $error = null;
        $promise->then(
            static function (ChildResult $r) use (&$result, $loop): void {
                $result = $r;
                $loop->stop();
            },
            static function (\Throwable $e) use (&$error, $loop): void {
                $error = $e;
                $loop->stop();
            },
        );
        if ($result === null && $error === null) {
            $guard = $loop->addTimer($budget, static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();
            $loop->cancelTimer($guard);
        }

        if ($error !== null) {
            throw $error;
        }
        $this->assertInstanceOf(ChildResult::class, $result, 'launch did not settle within the budget');

        return $result;
    }

    // ---------------------------------------------------------------- run()

    public function testRunCancelledFromItsOwnOnChunkKillsTheChildAndReportsCancelled(): void
    {
        $source = CancellationSource::new();
        $started = microtime(true);

        $r = ChildRun::new($this->php('fwrite(STDOUT, "go"); fflush(STDOUT); sleep(30);'))
            ->withTimeout(20.0)
            ->withCancellation($source->token())
            ->withOnChunk(static function () use ($source): void {
                $source->cancel();
            })
            ->run();

        $this->assertSame(ChildResult::CANCELLED, $r->status);
        $this->assertTrue($r->cancelled());
        $this->assertFalse($r->succeeded());
        $this->assertLessThan(5.0, microtime(true) - $started, 'the cancel must not wait out the child');
    }

    public function testRunAlreadyCancelledTokenSpawnsNothing(): void
    {
        $marker = tempnam(sys_get_temp_dir(), 'cr-cancel');
        $this->assertIsString($marker);
        @unlink($marker);
        try {
            $source = CancellationSource::new();
            $source->cancel();

            $r = ChildRun::new($this->php('file_put_contents(' . var_export($marker, true) . ', "ran");'))
                ->withCancellation($source->token())
                ->run();

            $this->assertSame(ChildResult::CANCELLED, $r->status);
            $this->assertNull($r->exitCode, 'nothing was started, so there is no exit status');
            $this->assertFileDoesNotExist($marker, 'the child must not run once the token is cancelled');
        } finally {
            @unlink($marker);
        }
    }

    public function testRunIdleDeadlineKillsASilentChild(): void
    {
        $started = microtime(true);

        $r = ChildRun::new($this->php('fwrite(STDOUT, "hi"); fflush(STDOUT); sleep(30);'))
            ->withTimeout(20.0)
            ->withIdleTimeout(0.4)
            ->run();

        $this->assertSame(ChildResult::TIMED_OUT, $r->status);
        $this->assertSame('hi', $r->stdout, 'output written before the silence is kept');
        $this->assertLessThan(5.0, microtime(true) - $started, 'the idle kill must not wait for the deadline');
    }

    public function testRunIdleDeadlineKillsASilentChildThatClosedItsOutput(): void
    {
        // Both pipes close at once, then the child lingers. The pump reaches CLOSED,
        // and the idle budget must still cut the child well before the 5 s deadline.
        $started = microtime(true);

        $r = ChildRun::new(['sh', '-c', 'exec >&- 2>&-; sleep 6'])
            ->withTimeout(5.0)
            ->withIdleTimeout(0.5)
            ->run();

        $this->assertSame(ChildResult::TIMED_OUT, $r->status);
        $this->assertLessThan(3.0, microtime(true) - $started, 'the idle kill must not wait for the deadline');
    }

    /** @return iterable<string, array{list<string>, bool}> the command, and whether the handler throws */
    public static function runsStoppedAsTheyStart(): iterable
    {
        $child = ['sleep', '10'];
        yield 'a handler that throws' => [$child, true];
        yield 'a handler that cancels' => [$child, false];
        yield 'a handler that throws, and no child to stop' => [['/no/such/program'], true];
    }

    /**
     * The signal arrives when the child runs already and run() has not got to
     * the point where it can stop it. The functions of a namespace stay for the
     * rest of a process, so this has one of its own.
     *
     * @param list<string> $command
     */
    #[DataProvider('runsStoppedAsTheyStart')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASignalRightAfterTheSpawnStopsTheChild(array $command, bool $throws): void
    {
        if (!\function_exists('pcntl_async_signals') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('needs ext-pcntl and ext-posix to stop a run from a signal handler');
        }
        require_once __DIR__ . '/Support/sigterm-right-after-proc-open.php';
        $source = CancellationSource::new();
        $heard = 0;
        \pcntl_async_signals(true);
        \pcntl_signal(\SIGTERM, static function () use ($source, $throws, &$heard): void {
            ++$heard;
            $throws ? throw new \DomainException('stop') : $source->cancel();
        });

        $result = $thrown = null;
        try {
            $result = ChildRun::new($command)->withTimeout(20.0)->withCancellation($source->token())->run();
        } catch (\DomainException $e) {
            $thrown = $e;
        }
        $async = \pcntl_async_signals();
        \pcntl_signal(\SIGTERM, \SIG_DFL);
        $pid = $GLOBALS['childOfProcOpen'];
        $runsOn = $pid !== null && \posix_kill($pid, 0);
        if ($runsOn) {
            \posix_kill($pid, \SIGKILL);
        }

        $this->assertFalse($runsOn, 'nobody stopped the child');
        $this->assertSame(1, $heard);
        $this->assertSame($throws, $thrown !== null);
        $this->assertSame($throws ? null : ChildResult::CANCELLED, $result?->status);
        $this->assertTrue($async, 'handlers run by themselves again');
    }

    /** @param list<string> $command */
    #[DataProvider('runsStoppedAsTheyStart')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASignalRightAfterTheSpawnStopsALaunchedChild(array $command, bool $throws): void
    {
        if (!\function_exists('pcntl_async_signals') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('needs ext-pcntl and ext-posix to stop a launch from a signal handler');
        }
        require_once __DIR__ . '/Support/sigterm-right-after-proc-open.php';
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();
        $heard = 0;
        \pcntl_async_signals(true);
        \pcntl_signal(\SIGTERM, static function () use ($source, $throws, &$heard): void {
            ++$heard;
            $throws ? throw new \DomainException('stop') : $source->cancel();
        });

        $result = $thrown = null;
        try {
            ChildRun::new($command)->withTimeout(20.0)->withCancellation($source->token())->launch($loop)
                ->then(static function (ChildResult $r) use (&$result): void {
                    $result = $r;
                });
        } catch (\DomainException $e) {
            $thrown = $e;
        }
        $async = \pcntl_async_signals();
        \pcntl_signal(\SIGTERM, \SIG_DFL);
        $pid = $GLOBALS['childOfProcOpen'];
        if ($thrown === null) {
            $loop->run();
        }
        // After a throw nobody runs the loop, so the child is looked for before it turns.
        $runsOn = $pid !== null && \posix_kill($pid, 0);
        if ($runsOn) {
            \posix_kill($pid, \SIGKILL);
        }

        $this->assertFalse($runsOn, 'nobody stopped the child');
        $this->assertSame(1, $heard);
        $this->assertSame($throws, $thrown !== null);
        $this->assertSame($throws ? null : ChildResult::CANCELLED, $result?->status);
        $this->assertTrue($async, 'handlers run by themselves again');
        if ($throws) {
            $left = static fn (string $what): mixed => (new \ReflectionProperty(StreamSelectLoop::class, $what))->getValue($loop);
            $this->assertTrue($left('timers')->isEmpty(), 'a timer of the launch is left on the loop');
            $this->assertSame([[], []], [$left('readStreams'), $left('writeStreams')]);
        }
    }

    public function testRunCancelRaisedFromASignalInsideThePostCloseWaitKillsTheChild(): void
    {
        // Both pipes close at once and the child lingers for 6 s. The SIGALRM cancel
        // lands at about 1 s, after the pump has returned and inside the exit wait,
        // so the wait itself must see it: the child is killed and reported CANCELLED.
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_alarm')) {
            $this->markTestSkipped('needs ext-pcntl to raise the cancel from a signal handler');
        }
        $source = CancellationSource::new();
        $started = microtime(true);

        \pcntl_async_signals(true);
        \pcntl_signal(\SIGALRM, static function () use ($source): void {
            $source->cancel();
        });
        try {
            \pcntl_alarm(1);
            $r = ChildRun::new(['sh', '-c', 'exec >&- 2>&-; sleep 6'])
                ->withTimeout(10.0)
                ->withCancellation($source->token())
                ->run();
        } finally {
            \pcntl_alarm(0);
            \pcntl_signal(\SIGALRM, \SIG_DFL);
            \pcntl_async_signals(false);
        }

        $this->assertSame(ChildResult::CANCELLED, $r->status);
        $this->assertTrue($r->cancelled());
        $this->assertLessThan(5.0, microtime(true) - $started, 'the cancel must not wait out the lingering child');
    }

    public function testRunCancelAfterTheIdleStopStillReportsCancelled(): void
    {
        // The first chunk's consumer sleeps past the 1 s idle budget, so the next
        // heartbeat sets the idle stop. The child's second chunk is then read and
        // cancels: CANCELLED must beat TIMED_OUT, as ChildRunLaunch::outcome() does.
        $source = CancellationSource::new();
        $slept = false;
        $r = ChildRun::new($this->php('fwrite(STDOUT, "a"); fflush(STDOUT); usleep(300000); fwrite(STDOUT, "b"); fflush(STDOUT); sleep(30);'))
            ->withTimeout(20.0)
            ->withIdleTimeout(1.0)
            ->withCancellation($source->token())
            ->withOnChunk(static function (int|string $slot, string $chunk) use ($source, &$slept): void {
                if (!$slept) {
                    $slept = true;
                    usleep(1_500_000);
                }
                if (str_contains($chunk, 'b')) {
                    $source->cancel();
                }
            })
            ->run();

        $this->assertSame(ChildResult::CANCELLED, $r->status);
        $this->assertTrue($r->cancelled());
    }

    public function testRunClosedOutputChildThatExitsInsideTheIdleBudgetIsExited(): void
    {
        // Output closes at once and the child exits 0.3 s later, inside the 0.5 s
        // idle budget: the post-close wait must report the exit, not a kill.
        $r = ChildRun::new(['sh', '-c', 'exec >&- 2>&-; sleep 0.3; exit 3'])
            ->withTimeout(5.0)
            ->withIdleTimeout(0.5)
            ->run();

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame(3, $r->exitCode);
    }

    public function testRunIdleDeadlineDoesNotFireWhileOutputKeepsFlowing(): void
    {
        // Twelve chunks, 150 ms apart: 1.8 s in all, well past the 0.6 s idle budget,
        // but never silent for longer than it.
        $code = 'for ($i = 0; $i < 12; $i++) { fwrite(STDOUT, "x"); fflush(STDOUT); usleep(150000); }';

        $r = ChildRun::new($this->php($code))
            ->withTimeout(20.0)
            ->withIdleTimeout(0.6)
            ->run();

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame(0, $r->exitCode);
        $this->assertSame(str_repeat('x', 12), $r->stdout);
    }

    public function testRunIdleDeadlineIsOffByDefault(): void
    {
        // Silent for a second, well past any idle budget a caller might set, and
        // within the default deadline: with no idle budget it exits on its own.
        $r = ChildRun::new($this->php('usleep(1000000); exit(0);'))->run();

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertTrue($r->succeeded());
    }

    /** @return iterable<string, array{0: callable(ChildRun): ChildRun}> */
    public static function badControlBuilders(): iterable
    {
        yield 'zero idle' => [static fn (ChildRun $r): ChildRun => $r->withIdleTimeout(0.0)];
        yield 'negative idle' => [static fn (ChildRun $r): ChildRun => $r->withIdleTimeout(-1.0)];
        yield 'infinite idle' => [static fn (ChildRun $r): ChildRun => $r->withIdleTimeout(INF)];
    }

    #[DataProvider('badControlBuilders')]
    public function testRejectsBadIdleTimeouts(callable $apply): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $apply(ChildRun::new(['true']));
    }

    public function testTheControlBuildersAreImmutableAndNullClearsThem(): void
    {
        $base = ChildRun::new(['true']);
        $source = CancellationSource::new();
        $tuned = $base->withIdleTimeout(2.0)->withCancellation($source->token());

        $this->assertNotSame($base, $tuned);
        $this->assertNull((new \ReflectionProperty(ChildRun::class, 'idleTimeout'))->getValue($base));
        $this->assertNull((new \ReflectionProperty(ChildRun::class, 'cancellation'))->getValue($base));

        $cleared = $tuned->withIdleTimeout(null)->withCancellation(null);
        $this->assertNull((new \ReflectionProperty(ChildRun::class, 'idleTimeout'))->getValue($cleared));
        $this->assertNull((new \ReflectionProperty(ChildRun::class, 'cancellation'))->getValue($cleared));
    }

    public function testStdinIsStagedToAFileOnWindowsAndFedToTheChild(): void
    {
        if (!WindowsPipes::runtimeNeedsIt()) {
            $this->markTestSkipped(
                'The Windows stdin branch stages the payload to a file, and only the Windows runtime takes it; this host is not Windows.',
            );
        }
        $payload = str_repeat('staged-line' . "\n", 2000); // past one 4 KiB pipe buffer

        $r = ChildRun::new($this->php('fwrite(STDOUT, stream_get_contents(STDIN));'))
            ->withStdin($payload)
            ->withTimeout(20.0)
            ->run();

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame($payload, $r->stdout, 'the staged file must reach the child as its whole stdin');
    }

    // -------------------------------------------------------------- launch()

    public function testLaunchCancelKillsTheChildAndReportsCancelled(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();
        $pid = null;
        $started = microtime(true);

        $promise = ChildRun::new($this->php('sleep(30);'))
            ->withTimeout(20.0)
            ->withCancellation($source->token())
            ->withOnSpawn(static function (int $spawned) use (&$pid): void {
                $pid = $spawned;
            })
            ->launch($loop);
        $loop->addTimer(0.2, static function () use ($source): void {
            $source->cancel();
        });

        $r = $this->settle($loop, $promise);

        $this->assertSame(ChildResult::CANCELLED, $r->status);
        $this->assertTrue($r->cancelled());
        $this->assertLessThan(5.0, microtime(true) - $started, 'the cancel must not wait out the child');
        $this->assertIsInt($pid);
        $this->assertTrue(
            BoundedShutdown::waitBounded(static fn (): bool => BoundedShutdown::pidExited($pid), 3.0),
            'the cancelled child must be killed and reaped',
        );
    }

    public function testLaunchAlreadyCancelledTokenResolvesWithoutSpawning(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();
        $source->cancel();
        $spawned = false;

        $r = $this->settle($loop, ChildRun::new($this->php('sleep(30);'))
            ->withCancellation($source->token())
            ->withOnSpawn(static function () use (&$spawned): void {
                $spawned = true;
            })
            ->launch($loop));

        $this->assertSame(ChildResult::CANCELLED, $r->status);
        $this->assertFalse($spawned, 'a token cancelled before launch must not start the child');
    }

    public function testLaunchCancelAfterTheChildFinishedChangesNothing(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();

        $r = $this->settle($loop, ChildRun::new($this->php('fwrite(STDOUT, "done");'))
            ->withCancellation($source->token())
            ->launch($loop));
        $source->cancel();

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame('done', $r->stdout);
        $this->assertTrue($r->succeeded());
    }

    /**
     * Regression: a child that had ended by itself while the loop was elsewhere
     * was reported as cancelled, so a caller that repeats what a cancel cut off
     * did finished work again.
     */
    public function testLaunchCancelAfterTheChildEndedUnseenReportsTheExit(): void
    {
        $this->requirePosixPipes();
        if (!is_readable('/proc/self/stat')) {
            $this->markTestSkipped('needs procfs');
        }
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();
        $pid = 0;
        $promise = ChildRun::new($this->php('fwrite(STDOUT, "done"); fwrite(STDERR, "note"); exit(3);'))
            ->withCancellation($source->token())
            ->withOnSpawn(static function (int $spawned) use (&$pid): void {
                $pid = $spawned;
            })
            ->launch($loop);
        // The loop does not turn here, so nothing of the end is seen before the cancel.
        $ended = BoundedShutdown::waitBounded(
            static fn (): bool => preg_match('/\) Z /', (string) @file_get_contents("/proc/{$pid}/stat")) === 1,
            10.0,
        );
        $this->assertTrue($ended, 'the child must have ended');
        $source->cancel();

        $r = $this->settle($loop, $promise);

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame(3, $r->exitCode);
        $this->assertSame('done', $r->stdout);
        $this->assertSame('note', $r->stderr);
    }

    /**
     * Regression: a child killed by the caller, who cancels right after, was
     * reported as one that had ended by itself.
     */
    public function testLaunchCancelAfterASignalEndedTheChildReportsCancelled(): void
    {
        $this->requirePosixPipes();
        if (!is_readable('/proc/self/stat') || !function_exists('posix_kill')) {
            $this->markTestSkipped('needs procfs and ext-posix');
        }
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();
        $pid = 0;
        $promise = ChildRun::new($this->php('sleep(30);'))
            ->withCancellation($source->token())
            ->withOnSpawn(static function (int $spawned) use (&$pid): void {
                $pid = $spawned;
            })
            ->launch($loop);
        posix_kill($pid, 9);
        $this->assertTrue(BoundedShutdown::waitBounded(
            static fn (): bool => preg_match('/\) Z /', (string) @file_get_contents("/proc/{$pid}/stat")) === 1,
            10.0,
        ), 'the child must have ended');
        $source->cancel();

        $this->assertSame(ChildResult::CANCELLED, $this->settle($loop, $promise)->status);
    }

    /** A cancel out of the callback answers what was read: the rest is not pushed into that callback. */
    public function testLaunchCancelInsideOnChunkDoesNotReadOnInsideIt(): void
    {
        $this->requirePosixPipes();
        if (!is_readable('/proc/self/stat')) {
            $this->markTestSkipped('needs procfs');
        }
        $loop = new StreamSelectLoop();
        $source = CancellationSource::new();
        $pid = $depth = $deepest = 0;
        $promise = ChildRun::new($this->php('fwrite(STDOUT, str_repeat("x", ' . (3 * ChildPump::READ_BYTES) . '));'))
            ->withCancellation($source->token())
            ->withOnSpawn(static function (int $spawned) use (&$pid): void {
                $pid = $spawned;
            })
            ->withOnChunk(static function () use ($source, &$depth, &$deepest): void {
                $deepest = max($deepest, ++$depth);
                $source->cancel();
                $depth--;
            })
            ->launch($loop);
        $this->assertTrue(BoundedShutdown::waitBounded(
            static fn (): bool => preg_match('/\) Z /', (string) @file_get_contents("/proc/{$pid}/stat")) === 1,
            10.0,
        ), 'the child must have ended');

        $r = $this->settle($loop, $promise);

        $this->assertSame(ChildResult::CANCELLED, $r->status);
        $this->assertSame(1, $deepest);
    }

    public function testLaunchIdleDeadlineKillsASilentChild(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $started = microtime(true);

        $r = $this->settle($loop, ChildRun::new($this->php('fwrite(STDOUT, "hi"); fflush(STDOUT); sleep(30);'))
            ->withTimeout(20.0)
            ->withIdleTimeout(0.4)
            ->launch($loop));

        $this->assertSame(ChildResult::TIMED_OUT, $r->status);
        $this->assertSame('hi', $r->stdout);
        $this->assertLessThan(5.0, microtime(true) - $started, 'the idle kill must not wait for the deadline');
    }

    public function testLaunchIdleDeadlineKillsASilentChildThatClosedItsOutput(): void
    {
        // The launch counterpart of the run() case: both pipes close at once, then the
        // child lingers. The idle check runs on the loop whether or not pipes are open,
        // so the 0.5 s budget must cut the child well before the 5 s deadline.
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $started = microtime(true);

        $r = $this->settle($loop, ChildRun::new(['sh', '-c', 'exec >&- 2>&-; sleep 6'])
            ->withTimeout(5.0)
            ->withIdleTimeout(0.5)
            ->launch($loop));

        $this->assertSame(ChildResult::TIMED_OUT, $r->status);
        $this->assertLessThan(3.0, microtime(true) - $started, 'the idle kill must not wait for the deadline');
    }

    public function testLaunchIdleDeadlineDoesNotFireWhileOutputKeepsFlowing(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $code = 'for ($i = 0; $i < 12; $i++) { fwrite(STDOUT, "x"); fflush(STDOUT); usleep(150000); }';

        $r = $this->settle($loop, ChildRun::new($this->php($code))
            ->withTimeout(20.0)
            ->withIdleTimeout(0.6)
            ->launch($loop));

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame(0, $r->exitCode);
        $this->assertSame(str_repeat('x', 12), $r->stdout);
    }

    public function testLaunchIdleDeadlineIsOffByDefault(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();

        $r = $this->settle($loop, ChildRun::new($this->php('usleep(1000000); exit(0);'))->launch($loop));

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertTrue($r->succeeded());
    }

    public function testLaunchStagedWindowsStdinReachesTheChild(): void
    {
        if (!WindowsPipes::runtimeNeedsIt()) {
            $this->markTestSkipped(
                'The Windows stdin branch stages the payload to a file, and only the Windows runtime takes it; this host is not Windows.',
            );
        }
        $loop = new StreamSelectLoop();
        $payload = str_repeat('staged-line' . "\n", 2000);

        $r = $this->settle($loop, ChildRun::new($this->php('fwrite(STDOUT, stream_get_contents(STDIN));'))
            ->withStdin($payload)
            ->withTimeout(20.0)
            ->launch($loop));

        $this->assertSame(ChildResult::EXITED, $r->status);
        $this->assertSame($payload, $r->stdout);
    }

    /** The reader takes 8 KiB every 60 ms and prints nothing until EOF: silent on output, busy on stdin. */
    private const STDIN_TAKER = '$n = 0; while (($c = fread(STDIN, 8192)) !== "" && $c !== false) { $n += strlen($c); usleep(60000); } fwrite(STDOUT, (string) $n);';

    /**
     * Stdin the child accepts counts as activity. The child writes nothing until
     * its input ends, so only the stdin writes keep the idle budget from cutting it.
     * The payload is well past the pipe buffer, so the feed is paced by the child's
     * reads, about every 60 ms. The budget must outlast the drain of the buffer
     * after the last write (about 0.5 s on Linux, 64 KiB at this pace), because the
     * child is still reading buffered input then and no write is accepted. The
     * 1 s budget leaves that margin; without the stdin activity the child is cut at 1 s.
     */
    public function testRunStdinTakenByTheChildCountsAsIdleActivity(): void
    {
        $this->requirePosixPipes();
        $payload = str_repeat('x', 262144);

        $r = ChildRun::new($this->php(self::STDIN_TAKER))
            ->withStdin($payload)
            ->withTimeout(20.0)
            ->withIdleTimeout(1.0)
            ->run();

        $this->assertSame(ChildResult::EXITED, $r->status, 'a child still accepting its stdin is not idle');
        $this->assertSame((string) strlen($payload), $r->stdout);
    }

    public function testLaunchStdinTakenByTheChildCountsAsIdleActivity(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $payload = str_repeat('x', 262144);

        $r = $this->settle($loop, ChildRun::new($this->php(self::STDIN_TAKER))
            ->withStdin($payload)
            ->withTimeout(20.0)
            ->withIdleTimeout(1.0)
            ->launch($loop), 20.0);

        $this->assertSame(ChildResult::EXITED, $r->status, 'a child still accepting its stdin is not idle');
        $this->assertSame((string) strlen($payload), $r->stdout);
    }

    /** The control for the stdin budget: one small write at the start is not enough to keep a silent child alive. */
    public function testRunChildSilentOnBothOutputAndStdinIsKilledByIdle(): void
    {
        $started = microtime(true);

        $r = ChildRun::new($this->php('sleep(30);'))
            ->withStdin('x')
            ->withTimeout(20.0)
            ->withIdleTimeout(0.4)
            ->run();

        $this->assertSame(ChildResult::TIMED_OUT, $r->status);
        $this->assertLessThan(5.0, microtime(true) - $started, 'the idle kill must not wait for the deadline');
    }

    public function testLaunchChildSilentOnBothOutputAndStdinIsKilledByIdle(): void
    {
        $this->requirePosixPipes();
        $loop = new StreamSelectLoop();
        $started = microtime(true);

        $r = $this->settle($loop, ChildRun::new($this->php('sleep(30);'))
            ->withStdin('x')
            ->withTimeout(20.0)
            ->withIdleTimeout(0.4)
            ->launch($loop));

        $this->assertSame(ChildResult::TIMED_OUT, $r->status);
        $this->assertLessThan(5.0, microtime(true) - $started, 'the idle kill must not wait for the deadline');
    }
}
