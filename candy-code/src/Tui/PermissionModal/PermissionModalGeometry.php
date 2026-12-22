<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\PermissionModal;

use SugarCraft\Code\Tui\OverlayWidth;

/**
 * How big the permission modal may be on a pane of `$cols` x `$rows`, given
 * the width its content would like.
 *
 * The width follows the ladder every overlay shares ({@see OverlayWidth}),
 * with this modal's own floor, ceiling and chrome. A fixed 60
 * cells left a long diff, a long command or a list of long options folded
 * into a narrow column on a 160-column pane while most of the pane went
 * unused (owner report 2026-12-17); a box that always took a share of the
 * pane would make a yes/no question a huge empty frame and stretch prose past
 * a readable measure. So:
 *
 *   inner = clamp(natural, floor, cap)
 *   floor = min(MIN_INNER, cols - CHROME_COLS)    never narrower than before
 *   cap   = min(cols - CHROME_COLS - MARGIN_COLS,
 *               max(MIN_INNER, cols * WIDTH_SHARE_PERCENT / 100),
 *               MAX_INNER)
 *
 * where `natural` is the widest UNWRAPPED row the body wants, prose counted at
 * most {@see PROSE_MEASURE} ({@see PermissionText::naturalWidth()}). Below
 * `MIN_INNER + CHROME_COLS` columns the box is exactly as wide as it was: the
 * whole pane less its own chrome, from 7 columns up.
 *
 * The height is the OD-4 law, unchanged: the box's total height stays within
 * `rows - VIEWPORT_ROWS`, so {@see rowBudget()} is what is left for content
 * once the box's own border and padding are paid.
 *
 * Mirrors no upstream file: charmbracelet has no permission prompt.
 */
final readonly class PermissionModalGeometry
{
    /** The narrowest content width a modal gets wherever the pane allows it. */
    public const MIN_INNER = 60;

    /** The widest: past this a row is harder to read than to wrap. */
    public const MAX_INNER = 140;

    /** Cells a prose paragraph counts toward the natural width. */
    public const PROSE_MEASURE = 100;

    /** The share of the pane a wide modal may take, in percent. */
    public const WIDTH_SHARE_PERCENT = 80;

    /**
     * Columns the box spends on itself: `border()` 1 each side plus
     * `padding(1, 2)` 2 each side = 6. Taken off the pane width before the
     * content width is chosen so the finished box never reaches the terminal
     * over-wide (the overlay clip would cut its right border).
     */
    public const CHROME_COLS = 6;

    /**
     * Columns a widened box leaves free beside itself, so it still reads as a
     * box over the transcript rather than a second pane.
     */
    public const MARGIN_COLS = 4;

    /**
     * Rows the box spends on itself: `border()` 1 each of top and bottom plus
     * `padding(1, ...)` 1 each = 4.
     */
    public const CHROME_ROWS = 4;

    /** The blank rows among {@see CHROME_ROWS}: given to the content when it does not fit. */
    public const PADDING_ROWS = 2;

    /**
     * Rows the modal always leaves outside its own box (owner ruling OD-4),
     * so the user keeps a visible grip on the transcript above and the input
     * row below.
     */
    public const VIEWPORT_ROWS = 2;

    private function __construct(
        private int $inner,
        private int $rowBudget,
        private int $tightRowBudget,
    ) {
    }

    public static function for(int $cols, int $rows, int $naturalInner): self
    {
        return new self(
            OverlayWidth::inner($cols, $naturalInner, self::MIN_INNER, self::MAX_INNER, self::CHROME_COLS, self::MARGIN_COLS, self::WIDTH_SHARE_PERCENT),
            max(1, $rows - self::VIEWPORT_ROWS - self::CHROME_ROWS),
            max(1, $rows - self::VIEWPORT_ROWS - self::CHROME_ROWS + self::PADDING_ROWS),
        );
    }

    /** Content width of the box, in cells. */
    public function inner(): int
    {
        return $this->inner;
    }

    /** Content rows the box may hold, its own chrome already paid. */
    public function rowBudget(): int
    {
        return $this->rowBudget;
    }

    /**
     * Content rows of a box drawn without its blank padding rows, for content
     * that does not fit {@see rowBudget()}: a blank row must not hold a place
     * a row of the question could have. The box is no taller for it.
     */
    public function tightRowBudget(): int
    {
        return $this->tightRowBudget;
    }
}
