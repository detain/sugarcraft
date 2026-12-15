<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

/**
 * The allowBots three-state floor (docs/SPEC.md §7.4): the documented grammar
 * is 'true' admits / 'false' refuses / 'mentions' admits only addressed bots.
 *
 * Config JSON may carry a real boolean where the grammar spells a string —
 * SPEC §7.4 itself writes bare `true`/`false`. A bare (string) cast turns the
 * boolean into '1' and (strCfg discipline) turns any non-string into the
 * default, so a documented permissive setting silently misbehaved. Both read
 * sites normalize through here so the documented grammar holds whichever
 * spelling arrives (owner ruling D-2(a), candy-discord-009). Unknown spellings
 * stay unknown: they match neither arm of the floor, so they admit nothing —
 * the fail-closed direction the floor already erred toward is preserved.
 */
final class BotsMode
{
    public const string DEFAULT = 'mentions';

    public static function normalize(mixed $value, string $default = self::DEFAULT): string
    {
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (\is_string($value)) {
            return $value;
        }

        return $default;
    }
}
