<?php

declare(strict_types=1);

namespace SugarCraft\Cli\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Cli\Tests\Support\BoundedChild;

/**
 * Smoke-runs the shipped examples as real child processes (finding 045).
 *
 * WHY A CHILD AT ALL: examples/cli-page.php and examples/logo.php are the
 * only byte-verified consumers of the full presenter surface from outside
 * the test namespace — call-site drift (the SC-ST1 signature rework, for
 * one) stays green in the suite while the examples rot. Running them under
 * PHP_BINARY catches that.
 *
 * Child discipline goes through BoundedChild, mirroring this lib's own
 * DefaultThemeTest probe: the process is wall-clock-bounded (a timeout(1)
 * wrap where coreutils ships it, a TERM→KILL teardown ladder where it does
 * not) so a wedged example dies inside the budget instead of hanging the
 * runner, stdout goes to /dev/null (a closed pipe could SIGPIPE a chatty
 * example; the bytes are irrelevant here), stderr is drained to EOF BEFORE
 * proc_close (an undrained stderr pipe is a deadlock, and proc_close is
 * the wait), and the exit code is asserted — no orphan outlives either path.
 *
 * No TTY assumption: both examples resolve width through the probe's 80-cell
 * fallback on a piped STDOUT, so they run identically under CI and interactively.
 */
final class ExamplesTest extends TestCase
{
    /** Wall-clock budget per example; the examples finish in well under a second. */
    private const WALL_CLOCK_BUDGET_SECONDS = 20;

    public function testCliPageExampleRunsClean(): void
    {
        $this->runExample(__DIR__ . '/../examples/cli-page.php');
    }

    public function testLogoExampleRunsClean(): void
    {
        $this->runExample(__DIR__ . '/../examples/logo.php');
    }

    private function runExample(string $script): void
    {
        self::assertFileExists($script);

        $result = BoundedChild::run(
            [\PHP_BINARY, $script],
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['pipe', 'w'],
            ],
            self::WALL_CLOCK_BUDGET_SECONDS,
            \dirname($script),
        );

        self::assertArrayHasKey(2, $result['streams'], 'BoundedChild must drain the stderr pipe');
        self::assertSame(
            0,
            $result['exit'],
            $script . ' exited ' . $result['exit']
                . ($result['exit'] === 137 ? ' (SIGKILL by the wall-clock budget — the example wedged)' : '')
                . "\nstderr: " . $result['streams'][2],
        );
        self::assertSame('', $result['streams'][2], $script . ' must run without stderr output');
    }

    /**
     * Helper pin (sugar-cli-010): the fallback arm must terminate a stubborn
     * child on its own. On this host timeout(1) exists, so the arm is
     * exercised by handing the helper a PATH that cannot reveal it — a
     * nonexistent directory. The child itself needs no PATH: the argv form
     * of proc_open spawns PHP_BINARY directly, no shell lookup involved.
     */
    public function testBoundedChildFallbackTerminatesStubbornChild(): void
    {
        $start = microtime(true);
        $result = BoundedChild::run(
            [\PHP_BINARY, '-r', 'sleep(30);'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            1,
            null,
            ['PATH' => '/bounded-child-pin-no-path'],
        );
        $elapsed = microtime(true) - $start;

        self::assertLessThan(10.0, $elapsed, 'the TERM→KILL ladder must bound the child');
        self::assertNotSame(0, $result['exit'], 'a sleep(30) child torn down by the ladder must not report success');
        self::assertSame('', $result['streams'][2], 'the torn-down child must leave stderr drained');
    }

    /**
     * Helper pin (sugar-cli-010): where timeout(1) is available the wrap arm
     * stays in effect — a child sleeping past the budget dies by the wrap's
     * SIGKILL (PHP's proc_close reports the signal number for signal death),
     * not by the fallback ladder.
     */
    public function testBoundedChildWrapArmStillBoundsViaTimeout(): void
    {
        if (!BoundedChild::hasTimeout(null)) {
            self::markTestSkipped('no timeout(1) on PATH; the wrap arm cannot be exercised here');
        }

        $start = microtime(true);
        $result = BoundedChild::run(
            [\PHP_BINARY, '-r', 'sleep(30);'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            1,
        );
        $elapsed = microtime(true) - $start;

        self::assertLessThan(10.0, $elapsed, 'the timeout wrap must bound the child');
        self::assertNotSame(0, $result['exit'], 'the timeout wrap must answer non-zero on a budget kill');
        self::assertSame('', $result['streams'][2], 'the wrapped budget kill must leave stderr drained');
    }
}
