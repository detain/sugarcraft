<?php

declare(strict_types=1);

namespace SugarCraft\Files\Tests\Support;

use SugarCraft\Testing\PtyHarness;

/**
 * bin/candy-files running on a REAL pty — thin delegate to the shared
 * sugar-testing PtyHarness (sp-S15).
 *
 * What stays app-specific is only the argv; the copy this replaces drifted
 * from candy-top's (no liveState, no drainUntilQuiet, a bare posix_kill
 * signal path) and both arms now live once in the harness.
 */
final class PtyRun
{
    /** null when this host cannot do pty tests; @see PtyHarness::unavailable() */
    public static function unavailable(): ?string
    {
        return PtyHarness::unavailable();
    }

    /**
     * @param list<string>          $args candy-files arguments (left dir, right dir, ...)
     * @param array<string, string> $env  overrides on a minimal UTF-8 base environment
     */
    public static function start(array $args, array $env = [], int $cols = 120, int $rows = 40): PtyHarness
    {
        return PtyHarness::start(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/candy-files', ...$args],
            $env,
            $cols,
            $rows,
        );
    }
}
