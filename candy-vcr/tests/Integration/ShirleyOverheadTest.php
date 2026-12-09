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
 * The assertion is now a ratio taken inside a single recorded run: the time
 * the pump spends in the tap ({@see TimedRecorderTap}) divided by that run's
 * wall time. Load inflates the numerator and the denominator together. When
 * the run is starved, the denominator also absorbs the wait, so the share
 * falls rather than rises. Measured: 26-27 % idle, 12 % with seq and the pump
 * pinned to one core, 3 % with two busy loops on that core. So it never goes
 * red because of load. A per-chunk cost regression (a second serialization,
 * an fflush per event) moves it past {@see self::TAP_SHARE_BUDGET} on an
 * unloaded host. The median of six recorded runs is asserted, so one stalled
 * run cannot decide it.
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
     * the recorded runs). Measured at 26-27 % on an unloaded 64-core host
     * and lower under load (see the class docblock). The ceiling leaves
     * room for slower hosts and still catches a per-chunk cost that has
     * roughly doubled.
     */
    private const TAP_SHARE_BUDGET = 0.40;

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
            'shirley overhead: tap share median=%.1f%% (min=%.1f%% max=%.1f%%, budget <=%.0f%%); '
            . 'wall without=%.3f ms, with=%.3f ms, end-to-end=%+.2f%% (plan target <=%.1f%%, not asserted)',
            $medianShare * 100,
            $shares[0] * 100,
            $shares[\count($shares) - 1] * 100,
            self::TAP_SHARE_BUDGET * 100,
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
        $this->assertLessThan(self::TAP_SHARE_BUDGET, $medianShare, $report);
    }

    /**
     * One timed iteration of the benchmark. Spawns bash under a fresh
     * PTY pair, runs the pump (optionally with a timed recorder tap) under
     * an exit deadline of whatever the bench budget has left, checks that
     * seq's complete output arrived, and returns the wall time plus the
     * time spent inside the tap.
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
        try {
            $opts = new PumpOptions();
            $tap = null;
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
            $length = \ftell($stdout);
            $this->assertIsInt($length);
            \rewind($stdout);
            $this->assertSame(
                self::SEQ_TAIL,
                \stream_get_contents($stdout, \strlen(self::SEQ_TAIL), $length - \strlen(self::SEQ_TAIL)),
                'the pump must deliver seq\'s complete output',
            );

            return ['wall' => $elapsed, 'tap' => $tap?->tapSeconds() ?? 0.0];
        } finally {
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
}
