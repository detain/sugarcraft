<?php

declare(strict_types=1);

namespace SugarCraft\AnsiInspect\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\AnsiInspect\Exec\ExecRunner;
use SugarCraft\Pty\Contract\Child;

/**
 * Contract tests for the exec-mode runner (audit 003): the pump loop is
 * pinned against a fake session/child pair — the pump itself never requires a
 * real pseudo-terminal, exactly as the finding prescribes. The real-PTY leg
 * lives in CliTest behind a capability skip; the one exception below is
 * {@see testAThrowEscapingThePumpLeavesNoChildBehind}, which has to hold a
 * real kernel child to prove the reap (also skipped, and it is the leg
 * audit 006 asked for by name).
 */
final class ExecRunnerTest extends TestCase
{
    /**
     * The pump's scripted world. `read()` answers with the script in order and
     * `''` once it runs out, so no test can hang the pump on it; a `null`
     * entry is a scripted quiet tick — "no data this poll" — which is the
     * branch where the child's liveness answer decides whether the pump keeps
     * waiting or ends. The child reports `exited()` from the poll count: with
     * `$exitAfterReads` it is gone only once the session has been polled that
     * many times; without it the double keeps its historical always-exited
     * shape. `$witness` is the test's read-back handle on the timeout each
     * poll was handed and how often liveness was consulted.
     *
     * @param list<string|null> $script
     * @param int|null          $exitAfterReads
     * @param \stdClass|null    $witness
     *
     * @return callable(list<string>): array{0: object, 1: object}
     */
    private static function fakeSession(array $script, int $status, ?int $exitAfterReads = null, ?\stdClass $witness = null): callable
    {
        return static function (array $cmd) use ($script, $status, $exitAfterReads, $witness): array {
            $witness ??= new \stdClass();
            $witness->polls = [];
            $witness->exitedCalls = 0;
            $session = new class ($script, $witness) {
                /** @param list<string|null> $chunks */
                public function __construct(private array $chunks, private \stdClass $witness)
                {
                }

                public function read(int $len, ?float $timeout): ?string
                {
                    $this->witness->polls[] = $timeout;
                    if ($this->chunks === []) {
                        return ''; // exhausted script: EOF, never a hanging null
                    }
                    return array_shift($this->chunks);
                }

                public function close(): void
                {
                }
            };
            $child = new class ($status, $witness, $exitAfterReads) {
                public function __construct(
                    private int $status,
                    private \stdClass $witness,
                    private ?int $exitAfterReads,
                ) {
                }

                public function exited(): bool
                {
                    $this->witness->exitedCalls++;
                    return $this->exitAfterReads === null
                        || count($this->witness->polls) >= $this->exitAfterReads;
                }

                public function wait(): int
                {
                    return $this->status;
                }

                public function kill(int $signal): void
                {
                    // Never reached: this child exits on its own inside the
                    // scripted polls, so the ladder is never armed.
                    TestCase::fail('a child that has exited must not be terminated');
                }
            };
            return [$session, $child];
        };
    }

    /**
     * The `-- cat` shape: a child that is quiet forever and never exits on its
     * own. `kill()` is the only thing that can end it, which makes the signal
     * log the whole evidence of the ladder's shape.
     *
     * @param \stdClass $state        the one witness object, prepared by
     *                                {@see hungState()} so the test reads back
     *                                the same state the run wrote
     * @param bool       $ignoresSigterm true = a child that traps TERM and dies
     *                                only to KILL, which is what the escalation
     *                                rung exists for
     *
     * @return callable(list<string>): array{0: object, 1: object}
     */
    private static function hungSession(object $state, bool $ignoresSigterm): callable
    {
        return static function (array $cmd) use ($state, $ignoresSigterm): array {
            $session = new class ($state) {
                public function __construct(private \stdClass $state)
                {
                }

                public function read(int $len, ?float $timeout): ?string
                {
                    return null; // quiet, and never gone
                }

                public function close(): void
                {
                    $this->state->closed = true;
                }
            };
            $child = new class ($state, $ignoresSigterm) {
                public function __construct(private \stdClass $state, private bool $ignoresSigterm)
                {
                }

                public function exited(): bool
                {
                    return (bool) $this->state->exited;
                }

                public function kill(int $signal): void
                {
                    $this->state->signals[] = $signal;
                    if ($signal === Child::SIGKILL || !$this->ignoresSigterm) {
                        $this->state->exited = true;
                    }
                }

                public function wait(): int
                {
                    // The signal death a real child would report — 128 + TERM.
                    return 128 + Child::SIGTERM;
                }
            };

            return [$session, $child];
        };
    }

    /**
     * The witness object a hung fake reports through: quiet, never exiting,
     * until the ladder signals it.
     */
    private static function hungState(): object
    {
        $state = new \stdClass();
        $state->exited = false;
        $state->signals = [];
        $state->closed = false;

        return $state;
    }

    public function testChunksAreReportedLineByLineAndChildStatusIsCarried(): void
    {
        $lines = [];
        $code = ExecRunner::run(
            ['printf', 'hi'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession(["a\x1b[31m", "red\x1b[0m", ''], 7),
        );

        $this->assertSame(7, $code, 'the child exit status is the tool exit status');
        $this->assertSame(
            ['a', 'ESC[31m  SGR foreground red', 'red', 'ESC[0m  SGR reset'],
            $lines,
        );
    }

    /**
     * Pin the `--show-offsets` argument's journey through the exec decoration
     * path (candy-ansi-inspect-030): bin hands ExecRunner::run() the flag and
     * every emitted line goes through Inspector::formatSegment($segment,
     * $showOffsets). The one-shot streaming shapes are pinned in
     * ByteOffsetTest, but nothing drove exec with the flag set — dropping the
     * argument at either formatSegment call site kept this suite green.
     * Three chunks plus a dangling ESC, full prefix: each line carries its
     * segment's absolute hex byte offset into the child's output stream,
     * across chunk boundaries — and the ESC the stream ends mid-sequence on
     * is flushed by the post-pump finish() loop, pinning THAT
     * formatSegment($segment, $showOffsets) call site too, not only the one
     * inside $consume. The bin's argument journey is pinned by
     * CliTest::testExecArmShowOffsetsPrefixesEveryReportLine.
     */
    public function testShowOffsetsDecoratesEveryExecLineWithItsHexByteOffset(): void
    {
        $lines = [];
        $code = ExecRunner::run(
            ['printf', 'hi'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession(["a\x1b[31m", "red\x1b[0m", "\x1b", ''], 3),
            STDERR,
            true,
        );

        $this->assertSame(3, $code);
        // 'a' at 0, the 5-byte CSI at 1, 'red' at 6, the 4-byte reset at 9,
        // the dangling ESC at 13 (0xd) — offsets measured against the whole
        // stream, not per chunk; the tail line comes from finish(), not feed.
        $this->assertSame(
            ['@0  a', '@1  ESC[31m  SGR foreground red', '@6  red', '@9  ESC[0m  SGR reset', '@d  ESC  ESC '],
            $lines,
            'the offset column survives the exec pump and its finish() tail unchanged',
        );
    }

    public function testBytesStillPendingAfterTheExitProbeAreDrainedBeforeTheTail(): void
    {
        // A chunk sits in the master buffer while the loop watches for the
        // exit/EOF edge: the drain pass must hand it to the inspector before
        // finish() renders the tail. Note how the plain text across chunks
        // joins into ONE segment — chunk boundaries never mint segments.
        $lines = [];
        $code = ExecRunner::run(
            ['sh', '-c', 'printf x'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession(["\x1b[1mdim-start", "x\x1b[0m", "\x1b[31m", '', ''], 0),
        );

        $this->assertSame(0, $code);
        $this->assertSame(
            ['ESC[1m  SGR bold', 'dim-startx', 'ESC[0m  SGR reset', 'ESC[31m  SGR foreground red'],
            $lines,
        );
    }

    /**
     * audit 014, the quiet-vs-gone distinction the old double could not
     * script: a `null` read means "no data this poll", and only the child's
     * liveness answer decides whether the pump keeps waiting or ends. A live
     * child must survive a quiet tick — its later output is still polled for,
     * on the blocking timeout, not left to the zero-bound drain — and the
     * first quiet tick that finds the child gone ends the pump. Reviewer
     * mutation: deleting the `exited()` probe in ExecRunner's quiet branch
     * (quiet becomes an unconditional break) turns the recorded poll sequence
     * and the liveness-consult count red — the run stops polling before the
     * child ever had the chance to exit.
     */
    public function testQuietTickOnALiveChildKeepsPollingUntilTheExitEdge(): void
    {
        $witness = new \stdClass();
        $lines = [];
        $code = ExecRunner::run(
            ['sh', '-c', 'sleep 0.1; printf late'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession([null, "late\x1b[0m", null, ''], 5, exitAfterReads: 2, witness: $witness),
        );

        $this->assertSame(5, $code, 'the run ends on the child\'s own exit, not on the deadline');
        $this->assertSame(['late', 'ESC[0m  SGR reset'], $lines);
        // Quiet (alive), data, quiet (gone) — three polls handed the blocking
        // timeout — then one zero-bound drain read of the scripted EOF.
        $this->assertSame(
            [ExecRunner::POLL_TIMEOUT_SEC, ExecRunner::POLL_TIMEOUT_SEC, ExecRunner::POLL_TIMEOUT_SEC, 0.0],
            $witness->polls,
            'late output is polled for, not drained past a premature break',
        );
        $this->assertSame(4, $witness->exitedCalls, 'two quiet ticks probed liveness; awaitExit and reap add the other two');
    }

    /**
     * audit 014's other arm: the pump ends on a quiet tick that found the
     * child gone, yet bytes printed between the last poll and the exit
     * observation still sit in the master buffer — the post-exit zero-bound
     * drain is what reports them, and its own null arm ends it. Reviewer
     * mutation: with quiet becoming an unconditional break, this run never
     * reaches the buffered chunk — the drain hits the scripted null first —
     * and the reported lines go empty.
     */
    public function testBytesBufferedBehindAQuietExitAreDrainedOnTheZeroBound(): void
    {
        $witness = new \stdClass();
        $lines = [];
        $code = ExecRunner::run(
            ['sh', '-c', 'printf buffered'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession([null, null, "buffered\x1b[0m", null], 9, exitAfterReads: 2, witness: $witness),
        );

        $this->assertSame(9, $code);
        $this->assertSame(
            ['buffered', 'ESC[0m  SGR reset'],
            $lines,
            'the drain reports what the exit edge left buffered',
        );
        // Two quiet polls until the exit edge ends the pump, then the drain's
        // zero-bound reads: the buffered chunk, then the null that stops it.
        $this->assertSame(
            [ExecRunner::POLL_TIMEOUT_SEC, ExecRunner::POLL_TIMEOUT_SEC, 0.0, 0.0],
            $witness->polls,
        );
        $this->assertSame(4, $witness->exitedCalls);
    }

    public function testCommandThatPrintsNothingReportsNothingAndKeepsTheStatus(): void
    {
        $lines = [];
        $code = ExecRunner::run(
            ['true'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession([''], 0),
        );

        $this->assertSame(0, $code);
        $this->assertSame([], $lines);
    }

    /**
     * The bytes-arrived-but-nothing-dispatched arm of the empty-tail emit
     * (candy-ansi-inspect-031): a lone invalid UTF-8 byte dies in the parser's
     * UTF-8 window without ever calling back into the handler (README
     * deviation 10), and finish() has no buffered text to flush — measured at
     * this tip, feed("\xff")+finish() returns zero segments, so a child whose
     * whole output is such a byte reports nothing on its own. The runner still
     * answers the non-empty stream with one empty report line, the same shape
     * the bin's one-shot arm echoes for the same bytes. Reviewer mutation:
     * deleting the `$gotBytes && !$printed` emit leaves the run silent and
     * this `['']` assertion red.
     */
    public function testALoneInvalidByteStreamEchoesOneEmptyReportLine(): void
    {
        $lines = [];
        $code = ExecRunner::run(
            ['sh', '-c', 'printf \\377'],
            static function (string $line) use (&$lines): void {
                $lines[] = $line;
            },
            self::fakeSession(["\xff", ''], 4),
        );

        $this->assertSame(4, $code, 'the child status still rides out on the empty-tail path');
        $this->assertSame(
            [''],
            $lines,
            'a non-empty stream that dispatched nothing still gets one empty report line',
        );
    }
    public function testUnavailablePtyIsARefusalWhoseReasonGoesThroughTheTokenizer(): void
    {
        $err = fopen('php://memory', 'r+');
        $this->assertIsResource($err);
        $code = ExecRunner::run(
            ["printf\r injected"],
            static function (string $line): void {
                self::fail('nothing may be reported when the PTY never opened');
            },
            static function (array $cmd): array {
                throw new \RuntimeException("no /dev/ptmx\r here\x1b[31m");
            },
            $err,
        );
        rewind($err);
        $text = (string) stream_get_contents($err);
        fclose($err);

        $this->assertSame(ExecRunner::EXIT_UNAVAILABLE, $code);
        $this->assertStringContainsString('pseudo-terminal', $text);
        $this->assertStringContainsString('no /dev/ptmxCR hereESC[31m', $text, 'the throw message arrives tokenized');
        $this->assertStringNotContainsString("\x1b", $text, 'the refusal itself goes through the byte tokenizer');
        $this->assertStringNotContainsString("\r", $text, 'the throw message cannot forge refusal lines');
    }

    public function testEmptyCommandIsAFailFastProgrammingError(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ExecRunner::run([], static function (string $line): void {
        });
    }

    /**
     * audit 006, the headline shape: `candy-ansi-inspect -- cat` used to spin
     * forever, because the pump had no wall bound and the child never gets
     * stdin. The deadline ends it, the ladder reaches it, and the status is
     * the disclosed one rather than a status the command never produced.
     */
    public function testDeadlineTerminatesAChildThatNeverStops(): void
    {
        $state = self::hungState();
        $factory = self::hungSession($state, ignoresSigterm: false);
        $lines = 0;
        $started = microtime(true);
        $code = ExecRunner::run(
            ['cat'],
            static function (string $line) use (&$lines): void {
                $lines++;
            },
            $factory,
            STDERR,
            false,
            0.2,
        );
        $elapsed = microtime(true) - $started;

        $this->assertSame(ExecRunner::EXIT_TIMEOUT, $code, 'the termination is disclosed as 124, not the child signal death');
        $this->assertSame([Child::SIGTERM], $state->signals, 'the polite rung is the one that lands');
        $this->assertTrue($state->closed, 'the master is closed on the deadline path too');
        $this->assertSame(0, $lines, 'a quiet child reports nothing');
        // 0.2 s deadline + a TERM rung that takes immediately; anything unbounded
        // shows up here as a suite that never finishes instead.
        $this->assertLessThan(5.0, $elapsed, 'the run is bounded by the wall clock, not by the child');
    }

    /**
     * The escalation rung: a child that traps SIGTERM and stays running must
     * still be ended. Costs one TERM grace of real time — that grace is the
     * shipped constant, and shortening it for the test would pin a ladder the
     * tool does not run.
     */
    public function testTheLadderEscalatesToSigkillWhenSigtermIsIgnored(): void
    {
        $state = self::hungState();
        $factory = self::hungSession($state, ignoresSigterm: true);

        $code = ExecRunner::run(
            ['cat'],
            static function (string $line): void {
            },
            $factory,
            STDERR,
            false,
            0.2,
        );

        $this->assertSame([Child::SIGTERM, Child::SIGKILL], $state->signals);
        $this->assertSame(ExecRunner::EXIT_TIMEOUT, $code);
    }

    /**
     * The deadline is a WALL bound, not an idle bound: a child flooding the
     * master is cut by the same clock, and one that had already exited keeps
     * its own status through the timeout arm (nothing was terminated here).
     */
    public function testAFloodingChildIsCutByTheSameDeadline(): void
    {
        $factory = static function (array $cmd): array {
            $session = new class () {
                public function read(int $len, ?float $timeout): ?string
                {
                    return "\x1b[0m"; // a segment per read, forever
                }

                public function close(): void
                {
                }
            };
            $child = new class () {
                public function exited(): bool
                {
                    return true;
                }

                public function wait(): int
                {
                    return 7;
                }

                public function kill(int $signal): void
                {
                    TestCase::fail('a child that already exited must not be signalled');
                }
            };

            return [$session, $child];
        };

        $segments = 0;
        $started = microtime(true);
        $code = ExecRunner::run(
            ['yes'],
            static function (string $line) use (&$segments): void {
                $segments++;
            },
            $factory,
            STDERR,
            false,
            0.2,
        );
        $elapsed = microtime(true) - $started;

        $this->assertGreaterThan(0, $segments, 'the flood was being reported when the wall cut it');
        $this->assertSame(7, $code, 'a status the child produced itself still rides out unchanged');
        $this->assertLessThan(5.0, $elapsed);
    }

    /**
     * The bound cannot be argued out of by the caller: a deadline that would
     * put the spin back is a programming error, not a disable switch.
     *
     * @return array<string, array{0: float}>
     */
    public static function unusableDeadlines(): array
    {
        return [
            'zero' => [0.0],
            'negative' => [-1.0],
            'infinite' => [\INF],
            'nan' => [\NAN],
        ];
    }

    #[DataProvider('unusableDeadlines')]
    public function testAnUnusableDeadlineIsAFailFastProgrammingError(float $deadline): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ExecRunner::run(
            ['cat'],
            static function (string $line): void {
            },
            self::hungSession(self::hungState(), ignoresSigterm: false),
            STDERR,
            false,
            $deadline,
        );
    }

    /**
     * audit 006's other half, and the reason this file holds one real-PTY leg:
     * the old `finally` closed the master and stopped, so a throw escaping the
     * read loop abandoned a live child (measured at the tip: `ps` still showed
     * the `sleep 30` pid 0.3 s after the exception surfaced). No fake can show
     * that — only a kernel-scheduled process can.
     */
    public function testAThrowEscapingThePumpLeavesNoChildBehind(): void
    {
        try {
            $pair = \SugarCraft\Pty\PtySystemFactory::new()->open();
            $child = $pair->slave()->spawn(['sh', '-c', 'sleep 30']);
        } catch (\Throwable $e) {
            $this->markTestSkipped('no pseudo-terminal on this runner: ' . $e->getMessage());
        }

        $pid = $child->pid();
        $this->assertNotSame(0, $pid);
        $state = self::processState($pid);
        $this->assertNotSame('', $state, 'the fixture child is running before the run starts');

        $session = new class ($pair->master()) {
            public function __construct(private readonly \SugarCraft\Pty\Contract\MasterPty $master)
            {
            }

            public function read(int $len = 8192, ?float $timeout = 0.05): ?string
            {
                throw new \RuntimeException('planted read-loop fault');
            }

            public function close(): void
            {
                $this->master->close();
            }
        };

        try {
            try {
                ExecRunner::run(
                    ['sh', '-c', 'sleep 30'],
                    static function (string $line): void {
                        self::fail('nothing may be reported once the read threw');
                    },
                    static function (array $cmd) use ($session, $child): array {
                        return [$session, $child];
                    },
                );
                $this->fail('the planted fault was expected to escape run()');
            } catch (\RuntimeException $e) {
                $this->assertSame('planted read-loop fault', $e->getMessage());
            }

            // The reap is a signal plus a status change, so give it a bounded
            // window rather than trusting a single sample.
            $until = microtime(true) + 5.0;
            while (self::processState($pid) !== '' && microtime(true) < $until) {
                usleep(20_000);
            }
            $this->assertSame(
                '',
                self::processState($pid),
                'the exception path must leave neither a running child nor a zombie',
            );
        } finally {
            if (self::processState($pid) !== '') {
                exec('kill -9 ' . $pid . ' 2>/dev/null');
            }
        }
    }

    /**
     * `ps` state of one pid, or '' when the kernel no longer knows it — which
     * is also the answer for a reaped zombie, so one probe covers both failures.
     */
    private static function processState(int $pid): string
    {
        return trim((string) shell_exec('ps -o stat= -p ' . $pid . ' 2>/dev/null'));
    }
}
