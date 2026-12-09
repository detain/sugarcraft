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

    public function testAStalledStdoutReaderIsBackPressureNotChildSilence(): void
    {
        $this->requirePtySyscalls();

        // STDOUT is a non-blocking pipe whose reader sleeps 1 s before it
        // reads anything: twenty grace windows. The pump stops reading the
        // master while STDOUT owes bytes, so it cannot tell whether the child
        // is silent. Before the fix the grace lapsed during the stall, run()
        // returned -1 with the child still writing, and the reader got only
        // what fit in the pipe.
        $reader = \proc_open(
            [\PHP_BINARY, '-r', 'usleep(1000000); $n = 0; $tail = "";'
                . ' while (!feof(STDIN)) { $c = fread(STDIN, 65536); if ($c === false) { break; }'
                . ' $n += strlen($c); $tail = substr($tail . $c, -16); }'
                . ' echo $n, "|", $tail;'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($reader);
        [$sink, $report] = $pipes;
        \stream_set_blocking($sink, false);

        $pair = (new PosixPtySystem())->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', 'seq ' . self::FLOOD_LINES]);
        $stdin = \fopen('/dev/null', 'r');
        $this->assertIsResource($stdin);
        $pump = new PosixPump();
        try {
            $exit = $pump->run(
                $pair->master(),
                $stdin,
                $sink,
                $child,
                (new PumpOptions())
                    ->withStdinEofGraceSec(0.05)
                    ->withFlushDeadlineSec(0.05)
                    ->withPumpDeadlineUs(20_000_000),
            );
            \fclose($sink);
            $sink = null;
            [$bytes, $tail] = \explode('|', (string) \stream_get_contents($report), 2) + [1 => ''];
        } finally {
            $this->reap($child);
            \fclose($stdin);
            if ($sink !== null) {
                \fclose($sink);
            }
            \fclose($report);
            \proc_close($reader);
            $pair->master()->close();
        }

        $this->assertSame(0, $exit, 'a stalled reader must not end the run while the child is still writing');
        $this->assertSame(0, $pump->droppedBytes());
        $this->assertGreaterThan(1_000_000, (int) $bytes, 'the reader must receive the whole flood');
        $this->assertStringEndsWith(self::FLOOD_LINES . "\r\n", $tail);
    }

    public function testTheSshPresetStillEndsAChattyChildAtTheGrace(): void
    {
        $this->requirePtySyscalls();

        // sugar-ssh-server's session pump has no bound of its own unless the
        // context carries a deadline. Its preset keeps the grace running
        // from the EOF, so a child that never stops writing (`yes`) is still
        // handed back at the grace for the transport to kill, instead of
        // keeping the session alive forever. The pump deadline only bounds a
        // regression; it is ten seconds away.
        $opts = PumpOptions::sshDefault()
            ->withStdinEofGraceSec(0.05)
            ->withFlushDeadlineSec(0.05)
            ->withPumpDeadlineUs(10_000_000);

        [$exit, $elapsed, $alive] = $this->pumpChatty($opts);

        $this->assertSame(-1, $exit);
        $this->assertTrue($alive, 'the pump hands the live child back, it never kills it');
        $this->assertLessThan(5.0, $elapsed, 'the grace must end the run, not the pump deadline');
    }

    public function testTheDefaultPolicyKeepsDrainingAChattyChildUntilACallerBound(): void
    {
        $this->requirePtySyscalls();

        // The default counterpart: output restarts the grace, so `yes` keeps
        // the run going until the caller's bound, which E717 requires.
        $opts = (new PumpOptions())
            ->withStdinEofGraceSec(0.05)
            ->withFlushDeadlineSec(0.05)
            ->withPumpDeadlineUs(600_000);

        [$exit, $elapsed, $alive] = $this->pumpChatty($opts);

        $this->assertSame(-1, $exit);
        $this->assertTrue($alive);
        $this->assertGreaterThanOrEqual(0.6, $elapsed, 'output must keep restarting the grace until the bound');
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

    public function testAChildThatClosedItsTtyDoesNotSpinThePumpUntilTheDeadline(): void
    {
        $this->requirePtySyscalls();

        // With no slave fd open the master reads EOF (EIO) and select keeps
        // reporting it readable. The pump used to loop on that with no wait,
        // pinning a core for the whole exit deadline.
        $pair = (new PosixPtySystem())->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/sh', '-c', 'exec 0<&- 1>&- 2>&-; exec sleep 30']);
        $stdin = \fopen('/dev/null', 'r');
        $stdout = \fopen('php://memory', 'w+b');
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);
        $cpu = static function (): float {
            $ru = \getrusage();
            return $ru['ru_utime.tv_sec'] + $ru['ru_utime.tv_usec'] / 1e6
                + $ru['ru_stime.tv_sec'] + $ru['ru_stime.tv_usec'] / 1e6;
        };
        $cpuBefore = $cpu();
        try {
            (new PosixPump())->run(
                $pair->master(),
                $stdin,
                $stdout,
                $child,
                (new PumpOptions())->withFlushDeadlineSec(0.05),
                1.0,
            );
            $this->fail('a child that outlives the exit deadline must make run() throw');
        } catch (PumpDeadlineExceededException) {
            $this->assertLessThan(0.5, $cpu() - $cpuBefore, 'the pump must wait, not spin, on a master at EOF');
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

    /**
     * Pump `yes` with stdin on /dev/null and return [exit code, seconds the
     * run took, whether the child was still alive when it returned].
     *
     * @return array{int, float, bool}
     */
    private function pumpChatty(PumpOptions $opts): array
    {
        $pair = (new PosixPtySystem())->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', 'exec yes']);
        $stdin = \fopen('/dev/null', 'r');
        $stdout = \fopen('/dev/null', 'w');
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);
        try {
            $start = \microtime(true);
            $exit = (new PosixPump())->run($pair->master(), $stdin, $stdout, $child, $opts);
            return [$exit, \microtime(true) - $start, !$child->exited()];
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
