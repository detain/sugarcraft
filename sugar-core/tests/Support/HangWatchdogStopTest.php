<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Regression: teardown with nothing left on disk must not raise a PHP warning.
 * An @-suppressed unlink() of a missing file still reaches the error handler,
 * where PHPUnit turns it into an exception outside any test.
 *
 * Second method (FIX-F, 2026-12-13): child-driven proof of the pre-first-beat
 * bound — the silence BEFORE any Test\Prepared heartbeat is now itself
 * budget-bounded, which is the cure for the chronic macOS "Run tests" cancel
 * that this watchdog was blind to.
 */
final class HangWatchdogStopTest extends TestCase
{
    public function testStopWithNothingLeftOnDiskRaisesNoError(): void
    {
        $dir = sys_get_temp_dir() . '/sugar-core-hang-stop-' . bin2hex(random_bytes(6));
        // Neither the heartbeat, its tmp siblings nor the state dir exist.
        $make = \Closure::bind(
            static fn (string $heartbeat, string $stateDir): HangWatchdog => new HangWatchdog($heartbeat, $stateDir),
            null,
            HangWatchdog::class,
        );
        $watchdog = $make($dir . '/heartbeat', $dir);

        $raised = [];
        set_error_handler(static function (int $errno, string $message) use (&$raised): bool {
            $raised[] = $message;

            return true;
        });
        try {
            $watchdog->stop();
            $watchdog->stop();
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $raised, 'stop() must only touch files that exist');
    }

    /**
     * FIX-F (2026-12-13), the cure's keystone. The chronic macOS sugar-core
     * failure is a hang BEFORE the first Test\Prepared: no heartbeat ever
     * lands, and the pre-FIX-F watchdog treated that silence as innocence —
     * spinning until CI cancelled the job at 35 minutes and discarded the
     * log. This test stands a REAL sleeper in as the hung runner (an
     * in-process double cannot model an out-of-process kill contract; E490
     * lesson) and demands the watchdog terminate the silence on its own
     * budget, NAME it on stderr, and leave the sleeper dead.
     *
     * Non-vacuity is proven by mutation, not prose: with the pre-first-beat
     * block neutered (git show 1fa224cf03:…hang-watchdog.php is the old
     * shape), this test's poll expires and it goes RED in bounded time —
     * and the lane evidence records the old script spinning under an outer
     * `timeout -s KILL` for the true hang signature.
     */
    public function testSilenceBeforeTheFirstBeatIsKilledAndNamed(): void
    {
        if (!\function_exists('proc_open') || !HangKill::supported()) {
            self::markTestSkipped('the out-of-process watchdog needs proc_open and a signal seam');
        }

        $dir = \sys_get_temp_dir() . '/sugar-core-hang-firstbeat-' . \bin2hex(\random_bytes(6));
        self::assertTrue(@\mkdir($dir, 0700, true));
        $heartbeat = $dir . '/heartbeat'; // deliberately never written

        // The hung runner: alive to the watchdog's view, silent forever.
        $sleeper = \proc_open([PHP_BINARY, '-r', 'sleep(30);'], [1 => ['file', '/dev/null', 'w']], $sleeperPipes);
        self::assertIsResource($sleeper);
        $sleeperPid = \proc_get_status($sleeper)['pid'];
        self::assertGreaterThan(0, $sleeperPid);

        $watchdog = \proc_open(
            [PHP_BINARY, __DIR__ . '/hang-watchdog.php', (string) $sleeperPid, $heartbeat, '1.5', \sprintf('%.6f', \microtime(true))],
            [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
            $watchdogPipes,
        );
        self::assertIsResource($watchdog);

        try {
            // Bounded poll for the watchdog's own verdict (budget 1.5s + probe
            // slack). If the bound regrows to "never", this fails RED at 15s
            // — loud, never blind.
            $deadline = \microtime(true) + 15.0;
            $status = \proc_get_status($watchdog);
            while ($status['running'] && \microtime(true) < $deadline) {
                \usleep(100_000);
                $status = \proc_get_status($watchdog);
            }
            self::assertFalse($status['running'], 'pre-first-beat silence must TERMINATE on the budget, not spin');
            self::assertSame(1, $status['exitcode'], 'the watchdog exits 1 after delivering the kill');

            $report = \stream_get_contents($watchdogPipes[2]);
            self::assertIsString($report);
            self::assertStringContainsString('pre-first-beat', $report, 'the report must name the phase');
            self::assertStringContainsString('NO test ever started', $report);

            // The kill must have landed. Poll proc_get_status to reap (its
            // waitpid is the reliable transition; a bare signal-0 probe would
            // count a zombie as alive — pipe-eof-proc-status-race law).
            $reapDeadline = \microtime(true) + 5.0;
            $sleeperStatus = \proc_get_status($sleeper);
            while ($sleeperStatus['running'] && \microtime(true) < $reapDeadline) {
                \usleep(50_000);
                $sleeperStatus = \proc_get_status($sleeper);
            }
            self::assertFalse($sleeperStatus['running'], 'the watchdog must SIGKILL the hung runner');
        } finally {
            foreach ($watchdogPipes as $pipe) {
                if (\is_resource($pipe)) {
                    @\fclose($pipe);
                }
            }
            @\proc_terminate($watchdog);
            @\proc_close($watchdog);
            @\proc_terminate($sleeper);
            @\proc_close($sleeper);
            @\unlink($heartbeat);
            @\rmdir($dir);
        }
    }
}
