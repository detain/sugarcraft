<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Integration;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Posix\PosixPump;
use SugarCraft\Pty\PtySystemFactory;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Vcr\Recorder;
use SugarCraft\Vcr\Tests\Support\RequiresWorkingPty;
use SugarCraft\Vcr\Tests\Support\Stream;

/**
 * P6.5.6 — performance baseline. Measure wallclock for the canonical
 * Shirley benchmark (`bash -c 'seq 100000'`) WITH and WITHOUT the
 * recorder tap, reduce each scenario to a trimmed mean, and assert the
 * recorder overhead ratio stays within budget.
 *
 * Measurement protocol (matches the plan's CI-tolerance guidance):
 *   - One warmup iteration to seed FFI handles / kernel caches.
 *   - 6 timed iterations per scenario (two interleaved rounds of
 *     ROUNDS = 3 without/with pairs, controlling for CPU cache drift).
 *   - Sort + trimmed mean — discard the min and max, average the
 *     middle four — which is more stable than a median on this
 *     sample size while still shrugging off single-shot stalls.
 *   - Assert (mean_with - mean_without) / mean_without ≤ budget.
 *
 * The assertion budget is {@see self::OVERHEAD_BUDGET} = 8 % to absorb
 * shared-runner noise without losing the regression signal; the plan's
 * 2 % acceptance target ({@see self::PLAN_TARGET_OVERHEAD}) is
 * reported but not asserted. A real recorder regression lands at
 * dozens of percent (full JSON serialization per chunk), so 8 % still
 * catches the class of bug this test exists to flag.
 */
final class ShirleyOverheadTest extends TestCase
{
    use RequiresWorkingPty;

    /**
     * Hard ceiling on the recorder overhead ratio. Plan acceptance is
     * "≤ 2 %", but the assertion budget includes CI tolerance.
     * Using trimmed mean (discarding min/max) gives more stable central
     * tendency, so we can use a slightly tighter budget.
     */
    private const OVERHEAD_BUDGET = 0.08;

    /** Plan's stated acceptance target — reported separately. */
    private const PLAN_TARGET_OVERHEAD = 0.02;

    /** Number of full round-trips (without, with) to reduce ordering bias. */
    private const ROUNDS = 3;

    /** Hard cap on the total integration runtime (seconds). */
    private const MAX_TOTAL_SEC = 45.0;

    /**
     * Per-iteration pump bound (microseconds). PosixPump::run() carries no
     * internal deadline, so an unbounded iteration whose child stalls hangs
     * the whole suite instead of failing; one healthy iteration takes well
     * under a second.
     */
    private const RUN_DEADLINE_US = 15_000_000;

    /**
     * How long a child the pump has let go of may take to be reaped before
     * the iteration counts as stalled (seconds).
     */
    private const REAP_GRACE_SEC = 5.0;

    /**
     * A wallclock ratio is only meaningful when the bench has the CPU to
     * itself: on an oversubscribed host the scheduler, not the recorder,
     * decides the gap (measured 78 % at a load average of about 77 on a
     * 64-core host, -2.6 % on the same host at load 5). Above this many
     * runnable tasks per core the benchmark skips instead of asserting.
     */
    private const MAX_LOAD_PER_CORE = 1.0;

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

        // Warmup — first PTY open lazily caches the FFI cdef, the
        // process page table, and the kernel's pty allocator pools.
        // Discard the timing.
        $this->runOnce(false);

        // Interleave runs to reduce ordering bias: do full round-trips
        // (without, with) rather than all without first then all with.
        // This controls for CPU cache state drift across the bench.
        $without = [];
        $with = [];
        for ($r = 0; $r < self::ROUNDS; $r++) {
            $without[] = $this->runOnce(false);
            $with[]    = $this->runOnce(true);
        }
        for ($r = 0; $r < self::ROUNDS; $r++) {
            $without[] = $this->runOnce(false);
            $with[]    = $this->runOnce(true);
        }

        // Use trimmed mean (discard min and max) for more stable central
        // tendency than median, which is still sensitive to outliers.
        \sort($without);
        \sort($with);
        $trim = 1;
        $withoutTrimmed = \array_slice($without, $trim, \count($without) - 2 * $trim);
        $withTrimmed = \array_slice($with, $trim, \count($with) - 2 * $trim);
        $avgWithout = \array_sum($withoutTrimmed) / \count($withoutTrimmed);
        $avgWith = \array_sum($withTrimmed) / \count($withTrimmed);

        $overhead = ($avgWith - $avgWithout) / $avgWithout;

        $report = \sprintf(
            "shirley overhead: without=%.3f ms (min=%.3f max=%.3f), with=%.3f ms (min=%.3f max=%.3f), overhead=%.2f%% (plan target ≤%.1f%%, CI budget ≤%.1f%%)",
            $avgWithout * 1000,
            $without[0] * 1000,
            $without[\count($without) - 1] * 1000,
            $avgWith * 1000,
            $with[0] * 1000,
            $with[\count($with) - 1] * 1000,
            $overhead * 100,
            self::PLAN_TARGET_OVERHEAD * 100,
            self::OVERHEAD_BUDGET * 100,
        );
        \fwrite(\STDERR, "\n[ShirleyOverheadTest] {$report}\n");

        $totalElapsed = \microtime(true) - $start;
        $this->assertLessThan(
            self::MAX_TOTAL_SEC,
            $totalElapsed,
            'perf bench must stay under 45 s wallclock',
        );

        // Checked after the bench, not before it: the load
        // that matters is the load the samples were taken under.
        $this->skipWhenHostIsOversubscribed($report);

        $this->assertLessThan(
            self::OVERHEAD_BUDGET,
            $overhead,
            $report,
        );
    }

    /**
     * Skip, rather than fail, a timing ratio sampled on a host whose
     * one-minute load average exceeds {@see self::MAX_LOAD_PER_CORE} per
     * core. Hosts without a load average or a core count keep asserting.
     */
    private function skipWhenHostIsOversubscribed(string $report): void
    {
        $load = \function_exists('sys_getloadavg') ? \sys_getloadavg() : false;
        $cores = self::onlineCores();
        if ($load === false || $cores === null) {
            return;
        }
        if ($load[0] > $cores * self::MAX_LOAD_PER_CORE) {
            $this->markTestSkipped(\sprintf(
                'host oversubscribed (1-min load %.1f on %d cores); timing ratio is not meaningful: %s',
                $load[0],
                $cores,
                $report,
            ));
        }
    }

    private static function onlineCores(): ?int
    {
        $cpuinfo = @\file_get_contents('/proc/cpuinfo');
        if (\is_string($cpuinfo)) {
            $n = \preg_match_all('/^processor\s*:/m', $cpuinfo);
            if (\is_int($n) && $n > 0) {
                return $n;
            }
        }
        return null;
    }

    /**
     * One timed iteration of the benchmark. Spawns bash under a fresh
     * PTY pair, runs the pump (optionally with a recorder tap),
     * returns wallclock seconds.
     *
     * The cassette file is unlinked immediately after the run so disk
     * pressure stays bounded across the bench.
     */
    private function runOnce(bool $withRecorder): float
    {
        $system = PtySystemFactory::new();
        $pair = $system->open(80, 24);
        $child = $pair->slave()->spawn(['/bin/bash', '-c', 'seq 100000']);

        $stdin = Stream::devNull();
        $stdout = Stream::memory('w+b');
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);

        // stdin is /dev/null, so the pump sees stdin EOF at once and, with
        // the default 0.3 s grace, returns 0.3 s later whether or not the
        // child is done. On a loaded host seq outlives that grace, nobody
        // drains the master any more, seq blocks on a full PTY and a
        // blocking wait() never returns. Stretch the grace to the run
        // deadline so only child exit, master EOF or the deadline end it.
        $opts = (new PumpOptions())
            ->withStdinEofGraceSec(self::RUN_DEADLINE_US / 1_000_000)
            ->withPumpDeadlineUs(self::RUN_DEADLINE_US);
        $cassette = null;
        if ($withRecorder) {
            $cassette = \tempnam(\sys_get_temp_dir(), 'shirley-perf-');
            $this->assertIsString($cassette);
            $opts = $opts->withRecorder(Recorder::open($cassette));
        }

        $start = \microtime(true);
        (new PosixPump())->run(
            $pair->master(),
            $stdin,
            $stdout,
            $child,
            $opts,
        );
        // Reap by polling, never a bare wait(): the pump deadline is an
        // exit condition, not a kill, so a stalled child would block
        // wait() forever. One still running after the grace is killed and
        // the iteration fails.
        $reapBy = \microtime(true) + self::REAP_GRACE_SEC;
        while (!$child->exited() && \microtime(true) < $reapBy) {
            \usleep(100);
        }
        $elapsed = \microtime(true) - $start;
        $stalled = !$child->exited();
        if ($stalled) {
            $child->kill(Child::SIGKILL);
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
        if ($stalled) {
            $this->fail(\sprintf(
                'seq 100000 under the pump did not exit within %.1f s (recorder %s); child killed',
                $elapsed,
                $withRecorder ? 'on' : 'off',
            ));
        }
        return $elapsed;
    }
}
