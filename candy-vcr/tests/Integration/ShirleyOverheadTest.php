<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Integration;

use PHPUnit\Framework\TestCase;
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
 * WHAT IS GATED. Two kinds of assertion, neither of them a wall-clock
 * difference:
 *
 * 1. Count-based, exact, and immune to load. Every recorded run must write
 *    exactly one cassette output event per chunk the pump handed to the tap,
 *    and those events must reassemble, byte for byte, the output the pump
 *    delivered. A second serialization or write per chunk (a duplicated
 *    event), a dropped or split event, or a tap that records bytes the
 *    terminal never saw fails here on any host. The flush policy per event
 *    is pinned the same way, by count, in RecorderTest's FlushMeter tests.
 *
 * 2. A ceiling on the tap's share of a recorded run's wall time: the time
 *    the pump spends in the tap ({@see TimedRecorderTap}) divided by that
 *    run's own wall time, median of six recorded runs. This share is NOT
 *    load-proof. Measured: 17-27 % idle and lower under pure CPU load (3 %
 *    with seq and the pump pinned to one busy core), but 37.6-46.8 % medians
 *    (28-58 % single runs) on the same tree under the concurrent load of
 *    other test sessions. The old 0.40 budget sat inside that distribution
 *    and failed four runs in ten. {@see self::TAP_SHARE_CEILING} is set above
 *    it with a real margin, so it guards only against a gross regression: a
 *    share of s0 becomes m*s0 / (m*s0 + 1 - s0) when the per-chunk cost
 *    grows m-fold, so from the 26 % idle figure the 0.65 ceiling trips at
 *    about a 5x per-chunk cost. Smaller CPU regressions are below what any
 *    in-run timing on a shared host can separate from load; the counts in
 *    (1) are the precise gate.
 *
 * The end-to-end difference is still measured and reported on STDERR,
 * against the plan's 2 % target ({@see self::PLAN_TARGET_OVERHEAD}), as
 * information only.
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
     * Ceiling on the tap's share of a recorded run's wall time (median of
     * the recorded runs). The highest median measured under load was
     * 46.8 % and the highest single run 58 % (class docblock); 0.65 sits 18
     * points above that median, so load alone does not reach it, and it
     * still trips on a per-chunk cost about five times the idle one.
     */
    private const TAP_SHARE_CEILING = 0.65;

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
        for ($pass = 0; $pass < 2; $pass++) {
            for ($r = 0; $r < self::ROUNDS; $r++) {
                $without[] = $this->runOnce(false, $benchDeadline)['wall'];
                $run = $this->runOnce(true, $benchDeadline);
                $with[] = $run['wall'];
                $shares[] = $run['tap'] / $run['wall'];
            }
        }

        \sort($shares);
        $mid = \intdiv(\count($shares), 2);
        $medianShare = ($shares[$mid - 1] + $shares[$mid]) / 2;

        // End-to-end difference, trimmed means (min and max dropped):
        // reported for the record, not asserted (class docblock).
        \sort($without);
        \sort($with);
        $avgWithout = \array_sum(\array_slice($without, 1, -1)) / (\count($without) - 2);
        $avgWith = \array_sum(\array_slice($with, 1, -1)) / (\count($with) - 2);
        $overhead = ($avgWith - $avgWithout) / $avgWithout;

        $report = \sprintf(
            'shirley overhead: tap share median=%.1f%% (min=%.1f%% max=%.1f%%, ceiling <%.0f%%); '
            . 'wall without=%.3f ms, with=%.3f ms, end-to-end=%+.2f%% (plan target <=%.1f%%, not asserted)',
            $medianShare * 100,
            $shares[0] * 100,
            $shares[\count($shares) - 1] * 100,
            self::TAP_SHARE_CEILING * 100,
            $avgWithout * 1000,
            $avgWith * 1000,
            $overhead * 100,
            self::PLAN_TARGET_OVERHEAD * 100,
        );
        \fwrite(\STDERR, "\n[ShirleyOverheadTest] {$report}\n");

        $this->assertLessThan(
            self::MAX_TOTAL_SEC,
            \microtime(true) - $start,
            'perf bench must stay under 45 s wallclock',
        );
        $this->assertLessThan(self::TAP_SHARE_CEILING, $medianShare, $report);
    }

    /**
     * One timed iteration of the benchmark. Spawns bash under a fresh
     * PTY pair, runs the pump (optionally with a timed recorder tap) under
     * an exit deadline of whatever the bench budget has left, checks that
     * seq's complete output arrived, and returns the wall time plus the
     * time spent inside the tap. A recorded run also gets the count-based
     * gate (class docblock): one cassette output event per tap chunk,
     * reassembling exactly the delivered output.
     *
     * The cassette file is unlinked immediately after the run so disk
     * pressure stays bounded across the bench.
     *
     * @return array{wall: float, tap: float}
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

            if ($tap !== null && $cassette !== null) {
                $tap->close();
                $this->assertRecordedOncePerChunk($cassette, $tap->chunks(), $delivered);
            }

            return ['wall' => $elapsed, 'tap' => $tap?->tapSeconds() ?? 0.0];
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
     */
    private function assertRecordedOncePerChunk(string $cassette, int $chunks, string $delivered): void
    {
        $lines = \file($cassette, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);
        $events = 0;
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
            $events++;
            $recorded .= $event['b'];
        }
        $this->assertGreaterThan(0, $chunks, 'the tap must see the run\'s output');
        $this->assertSame($chunks, $events, 'one cassette output event per tap chunk: no second write, no split, no drop');
        $this->assertSame(\strlen($delivered), \strlen($recorded), 'recorded output must equal delivered output');
        $this->assertTrue($recorded === $delivered, 'recorded output must reassemble the delivered bytes exactly');
    }
}
