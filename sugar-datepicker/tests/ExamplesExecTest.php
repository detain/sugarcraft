<?php

declare(strict_types=1);

namespace SugarCraft\DatePicker\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Exec pins for the two non-interactive demos: each example must run to
 * completion with stdin closed (the piped-CI shape), exit 0 and emit its
 * expected output markers — the same drain-then-proc_close arm that guards
 * examples/interactive.php in InteractiveDemoTest.
 *
 * dp-11 lineage: constraints.php is the historical trap demo — Home used to
 * park on the grid-valid but dimmed out-of-bounds day (the old pin disclosed
 * at tests/DatePickerTest.php:381), and dp-11 flipped the trap to a cure. The
 * markers below pin the cured selectable-day contract end to end, so a
 * regression of the clamp redds this arm through the demo itself.
 *
 * Mirrors sugar-datepicker-009.
 */
final class ExamplesExecTest extends TestCase
{
    public function testBasicExampleRunsToCompletionAgainstClosedStdin(): void
    {
        $output = self::runExample('basic.php');

        self::assertStringContainsString('=== Date Picker: May 2026 ===', $output);
        self::assertStringContainsString('=== Next Month (June 2026) ===', $output);
        // The two selection legs: down+right from July 4 lands July 12, and
        // the direct-API leg (two rights from Dec 1) lands Dec 3. The last one
        // is the script's final line — its presence proves the run was not
        // truncated.
        self::assertStringContainsString('Selected: 2026-07-12', $output);
        self::assertStringContainsString('Selected: 2026-12-03', $output);
    }

    public function testConstraintsExampleRunsToCompletionAndPinsClampOutput(): void
    {
        $output = self::runExample('constraints.php');

        // Navigation clamps at the bound months...
        self::assertStringContainsString('One more step back stays put: 2026-05', $output);
        // ...the dp-11 Home clamp lands on the first selectable day...
        self::assertStringContainsString('Home clamps to the first selectable day: 2026-05-10', $output);
        // ...selection on a dimmed cell is refused, at the bound it accepts...
        self::assertStringContainsString('Enter on the dimmed out-of-bounds cell: refused', $output);
        self::assertStringContainsString('Enter on the bound itself: 2026-05-10', $output);
        // ...and lifting the bound restores free navigation. Final line of the
        // script: its presence proves the run was not truncated.
        self::assertStringContainsString('After withoutMinDate(), one month back lands in April 2026: 2026-04', $output);
    }

    private static function runExample(string $name): string
    {
        $script = \dirname(__DIR__) . '/examples/' . $name;
        $cmd = \escapeshellarg(\PHP_BINARY) . ' ' . \escapeshellarg($script);

        $process = \proc_open($cmd, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($process);

        $stdout = (string) \stream_get_contents($pipes[1]);
        $stderr = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        $exit = \proc_close($process);

        self::assertSame(0, $exit, "example {$name} must self-exit cleanly with stdin closed; stderr: " . $stderr);

        return $stdout;
    }
}
