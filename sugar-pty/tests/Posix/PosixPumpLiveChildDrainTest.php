<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Posix;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Recorder;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Exception\PumpDeadlineExceededException;
use SugarCraft\Pty\Posix\PosixPtySystem;
use SugarCraft\Pty\Posix\PosixPump;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\Tests\FixtureMaster;
use SugarCraft\Pty\Tests\Support\RequiresPtyCapability;

/**
 * Regression pins for the candy-vcr Shirley hang (CIFIX-VTERM-VCR).
 *
 * `bash -c 'seq 100000'` with stdin on /dev/null: the pump ended its loop at
 * the stdin-EOF grace, measured from the EOF itself, while seq was still
 * writing. Nobody read the master after that, the PTY buffer filled, and seq
 * blocked in a tty write. The caller's wait() then hung for 1067 s. The pump
 * now restarts the grace on every chunk it reads, never gives up while bytes
 * are waiting in the master, and takes an exit deadline that throws instead
 * of hanging.
 *
 * Every live-child test here is bounded twice: by a pump bound (the soft
 * pumpDeadlineUs or the throwing exit deadline) and by the suite's
 * HangWatchdog. The child is SIGKILLed and reaped in the finally.
 */
final class PosixPumpLiveChildDrainTest extends TestCase
{
    use RequiresPtyCapability;

    /** Lines the flooding child prints: ~1.3 MB, far beyond any PTY buffer. */
    private const FLOOD_LINES = 200000;

    public function testDefaultRunKeepsDrainingAChildThatOutgrowsThePtyWhileThePumpIsBusy(): void
    {
        $this->requirePtySyscalls();

        // The pump is busy for 0.3 s inside the first recorder call. That is
        // six grace windows: the child fills the PTY and blocks on it
        // meanwhile. Before the fix the next loop pass saw the lapsed grace
        // and left, the 0.05 s flush took a sliver of the remaining ~1.3 MB,
        // and the run returned -1 with the child stuck in a tty write.
        $opts = (new PumpOptions())
            ->withStdinEofGraceSec(0.05)
            ->withFlushDeadlineSec(0.05)
            ->withPumpDeadlineUs(20_000_000)
            ->withRecorder($this->busyOnFirstChunk(300_000));

        [$exit, $output] = $this->pumpFlood($opts, null);

        $this->assertSame(0, $exit, 'the child must run to completion, not be cut off at the grace');
        $this->assertStringEndsWith(self::FLOOD_LINES . "\r\n", $output);
    }

    public function testExitDeadlineDrainsAChildThatOutgrowsThePtyWhileThePumpIsBusy(): void
    {
        $this->requirePtySyscalls();

        $opts = (new PumpOptions())
            ->withStdinEofGraceSec(0.0)
            ->withFlushDeadlineSec(0.05)
            ->withRecorder($this->busyOnFirstChunk(300_000));

        [$exit, $output] = $this->pumpFlood($opts, 20.0);

        $this->assertSame(0, $exit);
        $this->assertStringEndsWith(self::FLOOD_LINES . "\r\n", $output);
    }

    public function testExitDeadlineOutlastsAGraceTheChildSpendsSilent(): void
    {
        $this->requirePtySyscalls();

        // Silent for eight grace windows, then a flood. The default run would
        // end at the grace. The exit deadline replaces the grace as the bound
        // while the child lives.
        $opts = (new PumpOptions())
            ->withStdinEofGraceSec(0.05)
            ->withFlushDeadlineSec(0.05);

        [$exit, $output] = $this->pumpFlood($opts, 20.0, 'sleep 0.4; ');

        $this->assertSame(0, $exit);
        $this->assertStringEndsWith(self::FLOOD_LINES . "\r\n", $output);
    }

    public function testExpiredExitDeadlineThrowsAndLeavesTheChildForTheCaller(): void
    {
        $this->requirePtySyscalls();

        $pair = (new PosixPtySystem())->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', 'printf started; exec sleep 30']);
        $stdin = \fopen('/dev/null', 'r');
        $stdout = \fopen('php://memory', 'w+b');
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);
        $start = \microtime(true);
        try {
            (new PosixPump())->run(
                $pair->master(),
                $stdin,
                $stdout,
                $child,
                (new PumpOptions())->withFlushDeadlineSec(0.05),
                0.3,
            );
            $this->fail('a child that outlives the exit deadline must make run() throw');
        } catch (PumpDeadlineExceededException $e) {
            $elapsed = \microtime(true) - $start;
            $this->assertSame(0.3, $e->deadlineSec);
            $this->assertGreaterThanOrEqual(0.3, $e->elapsedSec);
            $this->assertLessThan(5.0, $elapsed, 'the deadline must end the run, not the 30 s sleep');
            $this->assertTrue($e->childRunning);
            $this->assertFalse($child->exited(), 'the pump never kills the child');
            $this->assertSame(\strlen('started'), $e->readBytes);
            $this->assertStringContainsString('0.300s exit deadline', $e->getMessage());
            // The streams are handed back in their original (blocking) mode
            // before the exception leaves run().
            $this->assertTrue((bool) \stream_get_meta_data($stdin)['blocked']);
            \rewind($stdout);
            $this->assertSame('started', \stream_get_contents($stdout));
        } finally {
            $this->reap($child);
            \fclose($stdin);
            \fclose($stdout);
            $pair->master()->close();
        }
    }

    public function testExitDeadlineNeedsAChild(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('needs a child');

        (new PosixPump())->run(new FixtureMaster(''), \STDIN, \STDOUT, null, null, 1.0);
    }

    /**
     * @return iterable<string, array{float}>
     */
    public static function invalidExitDeadlines(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'infinite' => [\INF];
        yield 'not a number' => [\NAN];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidExitDeadlines')]
    public function testExitDeadlineMustBeAFinitePositiveNumber(float $deadline): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exitDeadlineSec must be a finite number of seconds > 0');

        (new PosixPump())->run(new FixtureMaster(''), \STDIN, \STDOUT, $this->idleChild(), null, $deadline);
    }

    /**
     * Spawn the flooding child, pump it with stdin on /dev/null, and return
     * [exit code, everything delivered to STDOUT].
     *
     * @return array{int, string}
     */
    private function pumpFlood(PumpOptions $opts, ?float $exitDeadlineSec, string $prelude = ''): array
    {
        $pair = (new PosixPtySystem())->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', $prelude . 'seq ' . self::FLOOD_LINES]);
        $stdin = \fopen('/dev/null', 'r');
        $stdout = \fopen('php://memory', 'w+b');
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);
        try {
            $exit = (new PosixPump())->run($pair->master(), $stdin, $stdout, $child, $opts, $exitDeadlineSec);
            \rewind($stdout);
            return [$exit, (string) \stream_get_contents($stdout)];
        } finally {
            $this->reap($child);
            \fclose($stdin);
            \fclose($stdout);
            $pair->master()->close();
        }
    }

    private function reap(Child $child): void
    {
        if (!$child->exited()) {
            $child->kill(\defined('SIGKILL') ? \SIGKILL : 9);
            $child->wait();
        }
    }

    /** A recorder that keeps the pump busy for `$us` inside the first output chunk. */
    private function busyOnFirstChunk(int $us): Recorder
    {
        return new class ($us) implements Recorder {
            private bool $slept = false;

            public function __construct(private readonly int $us)
            {
            }

            public function recordResize(int $cols, int $rows): void
            {
            }

            public function recordInputBytes(string $bytes): void
            {
            }

            public function recordOutput(string $bytes): void
            {
                if (!$this->slept) {
                    $this->slept = true;
                    \usleep($this->us);
                }
            }

            public function recordQuit(): void
            {
            }

            public function close(): void
            {
            }
        };
    }

    /** A child that is never consulted: the deadline is rejected first. */
    private function idleChild(): Child
    {
        return new class implements Child {
            public function pid(): int
            {
                return 0;
            }

            public function exited(): bool
            {
                return false;
            }

            public function wait(): int
            {
                return 0;
            }

            public function exitCode(): ?int
            {
                return null;
            }

            public function kill(int $signal): void
            {
            }
        };
    }
}
