<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

/**
 * The one width ladder every centered overlay box follows: the permission
 * modal, the command palette, the session / history / message / directory
 * pickers and the key reference.
 *
 *   inner = clamp(natural, floor, cap)
 *   floor = min(minInner, cols - chrome)          never narrower than before
 *   cap   = min(cols - chrome - margin,
 *               max(minInner, cols * share / 100),
 *               maxInner)
 *
 * A fixed width folded long rows into a narrow column on a wide pane while
 * most of the pane went unused; a box that always took a share of the pane
 * would turn a short list into a huge empty frame. So the box grows with its
 * content (`natural`, the widest row it would like unwrapped) up to a share
 * of the pane, never past its own ceiling, and never below the width it had
 * before — so a narrow pane draws exactly what it always drew. A list
 * overlay whose rows fill whatever width they get (the pickers) passes no
 * natural width and takes its cap.
 *
 * Mirrors no upstream file: charmbracelet has no overlay sizing rule.
 */
final class OverlayWidth
{
    /** Columns a widened box leaves free beside itself, so it still reads as a box over the transcript. */
    public const MARGIN_COLS = 4;

    /** The share of the pane a wide box may take, in percent. */
    public const SHARE_PERCENT = 80;

    /** The pickers' old fixed width, kept as their floor. */
    public const PICKER_MIN = 76;

    /** The pickers' ceiling: past it a list row is harder to scan than to clip. */
    public const PICKER_MAX = 120;

    /**
     * Columns the pickers take off their pane width before sizing: the
     * `min($inner - 4, …)` they have always drawn at.
     */
    public const PICKER_CHROME_COLS = 4;

    /**
     * Content width for a box on a pane $cols wide whose content would like
     * $natural cells, spending $chromeCols on its own border and padding.
     */
    public static function inner(int $cols, int $natural, int $minInner, int $maxInner, int $chromeCols, int $marginCols = self::MARGIN_COLS, int $sharePercent = self::SHARE_PERCENT): int
    {
        $room = $cols - $chromeCols;
        $floor = max(1, min($minInner, $room));
        $cap = max($floor, min(
            $room - $marginCols,
            max($minInner, intdiv($cols * $sharePercent, 100)),
            $maxInner,
        ));

        return max($floor, min($natural, $cap));
    }

    /**
     * A picker's box width on a pane $paneCols wide: the rows fill the box,
     * so it takes the ladder's cap.
     */
    public static function picker(int $paneCols): int
    {
        return self::inner($paneCols, \PHP_INT_MAX, self::PICKER_MIN, self::PICKER_MAX, self::PICKER_CHROME_COLS);
    }
}
