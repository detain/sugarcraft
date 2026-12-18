<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

/**
 * Keeps a background fill alive across the SGR resets inside a styled run.
 *
 * A row built from styled segments closes each one with `\e[0m`, which also
 * drops any background the row sits on: a panel painted with a fill showed
 * the terminal's own background from the first styled label to its right
 * border. {@see reassert()} re-opens the fill after every SGR that drops the
 * background, so the run reads as one surface while each segment keeps its
 * own foreground.
 *
 * Mirrors no upstream file: lipgloss has no nested-reset fill.
 */
final class SgrFill
{
    /**
     * $text with $open (the fill's own SGR) re-emitted after every SGR that
     * drops the background. An empty $open (a profile that paints no color)
     * returns $text unchanged.
     */
    public static function reassert(string $text, string $open): string
    {
        if ($open === '' || !str_contains($text, "\e[")) {
            return $text;
        }

        return preg_replace_callback(
            '/\e\[([0-9;]*)m/',
            static fn (array $m): string => $m[0] . (self::dropsBackground($m[1]) ? $open : ''),
            $text,
        ) ?? $text;
    }

    /**
     * Whether an SGR parameter list drops the background: a full reset
     * (empty or `0`) or a default-background `49`. The color arguments of
     * `38`/`48` are skipped, so a `5;0` or `2;0;0;0` is never read as a
     * reset.
     */
    public static function dropsBackground(string $params): bool
    {
        if ($params === '') {
            return true;
        }

        $parts = explode(';', $params);
        $count = \count($parts);
        for ($i = 0; $i < $count; ++$i) {
            $p = $parts[$i] === '' ? 0 : (int) $parts[$i];
            if ($p === 0 || $p === 49) {
                return true;
            }
            if (($p === 38 || $p === 48) && isset($parts[$i + 1])) {
                $i += $parts[$i + 1] === '5' ? 2 : 4;
            }
        }

        return false;
    }
}
