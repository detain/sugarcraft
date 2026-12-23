<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Support;

use SugarCraft\Testing\PtyHarness;

/**
 * bin/candy-top running on a REAL pty — thin delegate to the shared
 * sugar-testing PtyHarness (sp-S15).
 *
 * What stays app-specific is only the argv and the CANDY_TOP_LOGO=off
 * default; every wait/reap/signal truth lives in the harness once, so the
 * drifted arms this file used to carry (posix_kill bypass, the leaner
 * readUntilCount, no drainUntilQuiet) are gone with it.
 */
final class PtyRun
{
    /** null when this host cannot do pty tests; @see PtyHarness::unavailable() */
    public static function unavailable(): ?string
    {
        return PtyHarness::unavailable();
    }

    /**
     * @param list<string>          $args candy-top arguments
     * @param array<string, string> $env  overrides on a minimal UTF-8 base environment
     */
    public static function start(array $args, array $env = [], int $cols = 120, int $rows = 40): PtyHarness
    {
        return PtyHarness::start(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/candy-top', ...$args],
            ['CANDY_TOP_LOGO' => 'off', ...$env],
            $cols,
            $rows,
        );
    }
}
