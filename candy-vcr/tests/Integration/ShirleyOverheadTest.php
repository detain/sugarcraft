<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Recorder as RecorderContract;
use SugarCraft\Pty\Posix\PosixPump;
use SugarCraft\Pty\PtySystemFactory;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Vcr\Recorder;
use SugarCraft\Vcr\Tests\Support\RequiresWorkingPty;
use SugarCraft\Vcr\Tests\Support\Stream;
use SugarCraft\Vcr\Tests\Support\TimedRecorderTap;

/**
 * P6.5.6 — performance baseline. Run the canonical Shirley benchmark
 * (`bash -c 'seq 100000'`) WITH and WITHOUT the recorder tap and assert the
 * tap's cost stays within budget.
 *
 * WHAT IS ASSERTED, AND WHY IT IS NOT THE WALL-CLOCK DIFFERENCE. The bench
 * used to assert (mean_with - mean_without) / mean_without <= 8 %. That
 * number is not a property of the recorder. A seq-to-PTY pump is bound by
 * whichever side is slower at that moment. When seq is the bottleneck, the
 * tap's work hides in the pump's wait and the difference is ~0 %. When the
 * pump is starved of CPU, the tap's full cost shows. Host load decides which
 * case you get. Measured on one 64-core host (load ~25), the same tree
 * gave -9 % .. +7 % in one minute and +12 % .. +87 % in another, while
 * nothing in the code changed. No budget separates a regression from that
 * noise. The old test also hung on such a host (see below).
 *
 * WHAT IS GATED, BY COUNT. Exact and immune to load: every recorded run
 * must write exactly one cassette output event per chunk the pump handed to
 * the tap, and those events must reassemble, byte for byte, the output the
 * pump delivered. A second serialization or write per chunk (a duplicated
 * event), a dropped or split event, or a tap that records bytes the terminal
 * never saw fails here on any host. The flush policy per event is pinned the
 * same way, by count, in RecorderTest's FlushMeter tests.
 *
 * WHAT IS GATED, BY RATIO. The recorder's CPU cost per chunk, against the
 * irreducible work for the same chunk. After each recorded run, the chunks
 * that run recorded are replayed, in this process, into a fresh Recorder
 * and into a reference writer that only JSON-encodes the event line and
 * fwrite()s it to a file. Each chunk is timed through both, back to back,
 * with the order alternating, over {@see self::COST_PASSES} passes, and each
 * side keeps its fastest time per chunk ({@see self::recorderCostRatio()}).
 * The two sides run on the same core in the same instant, so load slows both
 * alike, and taking the minimum drops a preemption that hit one timing. The
 * asserted number is the median, over the recorded runs, of
 * sum(recorder) / sum(reference), held to {@see self::COST_RATIO_BUDGET}.
 * Measured on one host: 1.2-1.3 for 4 KiB chunks and 1.8 for 512-byte
 * chunks, both unchanged with three busy loops pinned on the bench's core.
 * A recorder that does its per-chunk work four times measured 5.0 and 7.5,
 * so the 3.0 ceiling catches it at either size;
 * testCostRatioGateCatchesAFourfoldPerChunkCost pins that.
 *
 * WHAT IS ONLY REPORTED. The tap's share of a recorded run's wall time (the
 * time the pump spends in the tap, {@see TimedRecorderTap}, over that run's
 * wall time) and the end-to-end difference against the plan's 2 % target
 * ({@see self::PLAN_TARGET_OVERHEAD}) go to STDERR as information. Both are
 * set by host load, not by the recorder: a run takes about 70 ms, so one
 * busy moment moves them. Measured on one tree, the share's median ran from
 * 17-27 % idle to 67.2 % while a ParaTest job loaded the host, and a ceiling
 * above that noise let a 4x per-chunk cost through, since a share s0 only
 * becomes m*s0 / (m*s0 + 1 - s0) when the cost grows m-fold. The cost ratio
 * above is the gate for that regression.
 *
 * BOUNDED. Each run passes PosixPump::run() an exit deadline: what is left of
 * {@see self::MAX_TOTAL_SEC}. With stdin on /dev/null the pump used to end
 * its loop at the stdin-EOF grace while seq was still writing. The blocking
 * wait() then sat beside a full PTY that nobody drained, for 1067 s on one
 * host. The pump now drains a child that is still producing. Beyond that,
 * the exit deadline makes a stall throw PumpDeadlineExceededException with
 * the elapsed time and byte count instead of hanging. The child is
 * SIGKILLed and reaped in runOnce()'s finally either way.
 *
 * Every run must also deliver seq's complete output and exit 0, so the bench
 * fails if the pump ever cuts a run short again.
 */
final class ShirleyOverheadTest extends TestCase
{
    use RequiresWorkingPty;

    /**
     * Ceiling on the median recorder cost ratio: the recorder's time per
     * chunk over the reference encode-and-write of the same chunk (class
     * docblock). Measured 1.2-1.8 at idle and under load; a fourfold
     * per-chunk cost measured 5.0-7.5.
     */
    private const COST_RATIO_BUDGET = 3.0;

    /** Replay passes per ratio measurement; each chunk keeps its fastest time. */
    private const COST_PASSES = 5;

    /** Plan's end-to-end acceptance target: reported, not asserted. */
    private const PLAN_TARGET_OVERHEAD = 0.02;

    /** Number of full round-trips (without, with) per interleaved pass. */
    private const ROUNDS = 3;

    /**
     * Hard cap on the total integration runtime (seconds). Enforced through
     * each run's exit deadline, not only checked afterwards.
     */
    private const MAX_TOTAL_SEC = 45.0;

    /** What `seq 100000` ends with once the PTY has turned "\n" into "\r\n". */
    private const SEQ_TAIL = "100000\r\n";

    private function requirePosixBench(): void
    {
        // VCR-S45 (finding 049): adopt the shared two-phase gate instead
        // of the hand-duplicated probe list. The old arms passed every
        // probe on hosts whose pty-shim was actually dead, so the
        // benchmark hard-FAILED where it should SKIP; the smoke-spawn
        // phase now flushes that out first.
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('This benchmarks PosixPump, the POSIX record path; Windows records through WindowsRecordLoop.');
        }
        $this->requirePtySyscalls();
        if (!\is_executable('/bin/bash')) {
            $this->markTestSkipped('/bin/bash is not executable on this host.');
        }
    }

    /**
     * Acceptance pin for the gate adoption (finding 049): a not-ok
     * shared probe must SKIP the benchmark with the probe's reason,
     * never reach the timing code to hard-FAIL on a host whose
     * pty-shim is dead.
     */
    public function testBrokenPtyProbeSkipsInsteadOfFailing(): void
    {
        $cache = new \ReflectionProperty(self::class, 'ptyProbeCache');
        $cache->setValue(null, ['ok' => false, 'reason' => 'simulated dead shim']);
        try {
            $this->requirePosixBench();
            $this->fail('requirePosixBench() must skip when the PTY gate reports not-ok');
        } catch (\PHPUnit\Framework\SkippedWithMessageException $e) {
            $this->assertStringContainsString('simulated dead shim', $e->getMessage());
        } finally {
            $cache->setValue(null, null);
        }
    }

    /**
     * The ratio gate catches the regression the tap share could not: a
     * recorder whose per-chunk work costs four times as much. Pure CPU, no
     * PTY, so it runs on every host. The chunks are seq 100000's output as
     * the PTY delivers it, cut at 4 KiB, where the measured margin is
     * smallest (class docblock).
     */
    public function testCostRatioGateCatchesAFourfoldPerChunkCost(): void
    {
        $seq = '';
        for ($i = 1; $i <= 100000; $i++) {
            $seq .= $i . "\r\n";
        }
        $chunks = \str_split($seq, 4096);

        $base = self::recorderCostRatio($chunks);
        $fourfold = self::recorderCostRatio(
            $chunks,
            static fn (RecorderContract $inner): RecorderContract => new class ($inner) implements RecorderContract {
                public function __construct(private readonly RecorderContract $inner)
                {
                }

                public function recordResize(int $cols, int $rows): void
                {
                    $this->inner->recordResize($cols, $rows);
                }

                public function recordInputBytes(string $bytes): void
                {
                    $this->inner->recordInputBytes($bytes);
                }

                public function recordOutput(string $bytes): void
                {
                    for ($i = 0; $i < 4; $i++) {
                        $this->inner->recordOutput($bytes);
                    }
                }

                public function recordQuit(): void
                {
                    $this->inner->recordQuit();
                }

                public function close(): void
                {
                    $this->inner->close();
                }
            },
        );

        $this->assertLessThanOrEqual(self::COST_RATIO_BUDGET, $base, 'the shipped recorder must sit under the ratio budget');
        $this->assertGreaterThan(self::COST_RATIO_BUDGET, $fourfold, 'a fourfold per-chunk cost must cross the ratio budget');
    }

    public function testRecorderOverheadOnSeq100k(): void
    {
        $this->requirePosixBench();

        $start = \microtime(true);
        $benchDeadline = $start + self::MAX_TOTAL_SEC;

        // Warmup — first PTY open lazily caches the FFI cdef, the
        // process page table, and the kernel's pty allocator pools.
        // Discard the timing.
        $this->runOnce(false, $benchDeadline);

        // Interleave runs to reduce ordering bias: do full round-trips
        // (without, with) rather than all without first then all with.
        $without = [];
        $with = [];
        $shares = [];
        $ratios = [];
        for ($pass = 0; $pass < 2; $pass++) {
            for ($r = 0; $r < self::ROUNDS; $r++) {
                $without[] = $this->runOnce(false, $benchDeadline)['wall'];
                $run = $this->runOnce(true, $benchDeadline);
                $with[] = $run['wall'];
                $shares[] = $run['tap'] / $run['wall'];
                $ratios[] = $run['ratio'];
            }
        }

        $medianShare = self::median($shares);
        $medianRatio = self::median($ratios);

        // The tap share and the end-to-end difference (trimmed means, min
        // and max dropped) are reported for the record, not asserted
        // (class docblock).
        \sort($without);
        \sort($with);
        $avgWithout = \array_sum(\array_slice($without, 1, -1)) / (\count($without) - 2);
        $avgWith = \array_sum(\array_slice($with, 1, -1)) / (\count($with) - 2);
        $overhead = ($avgWith - $avgWithout) / $avgWithout;

        $report = \sprintf(
            'shirley overhead: recorder cost ratio median=%.2f (min=%.2f max=%.2f, budget <=%.1f); '
            . 'tap share median=%.1f%% (min=%.1f%% max=%.1f%%, not asserted); '
            . 'wall without=%.3f ms, with=%.3f ms, end-to-end=%+.2f%% (plan target <=%.1f%%, not asserted)',
            $medianRatio,
            \min($ratios),
            \max($ratios),
            self::COST_RATIO_BUDGET,
            $medianShare * 100,
            $shares[0] * 100,
            $shares[\count($shares) - 1] * 100,
            $avgWithout * 1000,
            $avgWith * 1000,
            $overhead * 100,
            self::PLAN_TARGET_OVERHEAD * 100,
        );
        \fwrite(\STDERR, "\n[ShirleyOverheadTest] {$report}\n");

        $this->assertLessThanOrEqual(
            self::COST_RATIO_BUDGET,
            $medianRatio,
            "recorder cost per chunk against the reference encode-and-write; {$report}",
        );

        $this->assertLessThan(
            self::MAX_TOTAL_SEC,
            \microtime(true) - $start,
            'perf bench must stay under 45 s wallclock',
        );
    }

    /**
     * One timed iteration of the benchmark. Spawns bash under a fresh
     * PTY pair, runs the pump (optionally with a timed recorder tap) under
     * an exit deadline of whatever the bench budget has left, checks that
     * seq's complete output arrived, and returns the wall time plus the
     * time spent inside the tap. A recorded run also gets the count-based
     * gate (class docblock): one cassette output event per tap chunk,
     * reassembling exactly the delivered output; its recorded chunks then
     * give the run's recorder cost ratio.
     *
     * The cassette file is unlinked immediately after the run so disk
     * pressure stays bounded across the bench.
     *
     * @return array{wall: float, tap: float, ratio: float}
     */
    private function runOnce(bool $withRecorder, float $benchDeadline): array
    {
        $remaining = $benchDeadline - \microtime(true);
        if ($remaining <= 0.0) {
            $this->fail(\sprintf('perf bench spent its %.0f s budget before this run', self::MAX_TOTAL_SEC));
        }

        $system = PtySystemFactory::new();
        $pair = $system->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', 'seq 100000']);
        $stdin = Stream::devNull();
        $stdout = Stream::memory('w+b');
        $cassette = null;
        $tap = null;
        try {
            $opts = new PumpOptions();
            if ($withRecorder) {
                $cassette = \tempnam(\sys_get_temp_dir(), 'shirley-perf-');
                $this->assertIsString($cassette);
                $tap = new TimedRecorderTap(Recorder::open($cassette));
                $opts = $opts->withRecorder($tap);
            }

            $start = \microtime(true);
            $exit = (new PosixPump())->run(
                $pair->master(),
                $stdin,
                $stdout,
                $child,
                $opts,
                $remaining,
            );
            $elapsed = \microtime(true) - $start;

            $this->assertSame(0, $exit, 'seq must run to completion and exit 0');
            \rewind($stdout);
            $delivered = (string) \stream_get_contents($stdout);
            $this->assertStringEndsWith(self::SEQ_TAIL, $delivered, 'the pump must deliver seq\'s complete output');

            $ratio = 0.0;
            if ($tap !== null && $cassette !== null) {
                $tap->close();
                $chunks = $this->assertRecordedOncePerChunk($cassette, $tap->chunks(), $delivered);
                $ratio = self::recorderCostRatio($chunks);
            }

            return ['wall' => $elapsed, 'tap' => $tap?->tapSeconds() ?? 0.0, 'ratio' => $ratio];
        } finally {
            $tap?->close();
            if (!$child->exited()) {
                $child->kill(\defined('SIGKILL') ? \SIGKILL : 9);
                $child->wait();
            }
            \fclose($stdin);
            \fclose($stdout);
            if (!$pair->master()->isClosed()) {
                $pair->master()->close();
            }
            if ($cassette !== null && \file_exists($cassette)) {
                @\unlink($cassette);
            }
        }
    }

    /**
     * The count-based gate: exactly one cassette output event per chunk the
     * pump handed to the tap, and the events' bytes in order are exactly what
     * the pump delivered.
     *
     * @return list<string> the recorded output events' bytes, in order
     */
    private function assertRecordedOncePerChunk(string $cassette, int $chunks, string $delivered): array
    {
        $lines = \file($cassette, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);
        $events = [];
        $recorded = '';
        foreach ($lines as $line) {
            $event = \json_decode($line, true);
            if (!\is_array($event)) {
                $this->fail("cassette line is not JSON: {$line}");
            }
            if (($event['k'] ?? null) !== 'output') {
                continue;
            }
            if (!\is_string($event['b'] ?? null)) {
                $this->fail("cassette output event carries no byte string: {$line}");
            }
            $events[] = $event['b'];
            $recorded .= $event['b'];
        }
        $this->assertGreaterThan(0, $chunks, 'the tap must see the run\'s output');
        $this->assertSame($chunks, \count($events), 'one cassette output event per tap chunk: no second write, no split, no drop');
        $this->assertSame(\strlen($delivered), \strlen($recorded), 'recorded output must equal delivered output');
        $this->assertTrue($recorded === $delivered, 'recorded output must reassemble the delivered bytes exactly');

        return $events;
    }

    /**
     * The recorder's CPU cost for these chunks over the reference cost of
     * JSON-encoding each one as an output event line and fwrite()ing it to
     * a file. Each chunk goes through both back to back, the order
     * alternating by chunk and pass, and each side keeps its fastest time
     * per chunk over {@see self::COST_PASSES} passes, so load that slows the
     * core slows both sides and a preemption inside one timing is dropped.
     *
     * @param list<string> $chunks
     * @param (\Closure(RecorderContract): RecorderContract)|null $wrap
     *        decorates the recorder under test (the gate's own self-test)
     */
    private static function recorderCostRatio(array $chunks, ?\Closure $wrap = null): float
    {
        $recorderPath = \tempnam(\sys_get_temp_dir(), 'shirley-cost-rec-');
        $referencePath = \tempnam(\sys_get_temp_dir(), 'shirley-cost-ref-');
        if ($recorderPath === false || $referencePath === false) {
            throw new \RuntimeException('cannot create the cost-ratio scratch files');
        }
        $reference = null;
        $recorder = null;
        try {
            $recorder = Recorder::open($recorderPath);
            $target = $wrap === null ? $recorder : $wrap($recorder);
            $reference = \fopen($referencePath, 'wb');
            if ($reference === false) {
                throw new \RuntimeException("cannot open {$referencePath}");
            }
            $t0 = \microtime(true);
            $recorderNs = \array_fill(0, \count($chunks), \PHP_INT_MAX);
            $referenceNs = $recorderNs;
            for ($pass = 0; $pass < self::COST_PASSES; $pass++) {
                foreach ($chunks as $i => $chunk) {
                    $recorderFirst = ($i + $pass) % 2 === 0;
                    for ($side = 0; $side < 2; $side++) {
                        if ($recorderFirst === ($side === 0)) {
                            $start = \hrtime(true);
                            $target->recordOutput($chunk);
                            $recorderNs[$i] = \min($recorderNs[$i], \hrtime(true) - $start);
                        } else {
                            $start = \hrtime(true);
                            \fwrite($reference, \json_encode(
                                ['t' => \round(\microtime(true) - $t0, 3), 'k' => 'output', 'b' => $chunk],
                                \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE,
                            ) . "\n");
                            $referenceNs[$i] = \min($referenceNs[$i], \hrtime(true) - $start);
                        }
                    }
                }
            }

            return \array_sum($recorderNs) / \max(1, \array_sum($referenceNs));
        } finally {
            $recorder?->close();
            if (\is_resource($reference)) {
                \fclose($reference);
            }
            @\unlink($recorderPath);
            @\unlink($referencePath);
        }
    }

    /** @param non-empty-list<float> $values */
    private static function median(array $values): float
    {
        \sort($values);
        $mid = \intdiv(\count($values), 2);

        return \count($values) % 2 === 0 ? ($values[$mid - 1] + $values[$mid]) / 2 : $values[$mid];
    }
}
