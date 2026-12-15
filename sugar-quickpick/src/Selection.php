<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick;

use SugarCraft\Core\Util\Width;

/**
 * The selection-cursor algebra the filter UIs all need: a position in a hit
 * list, moved, clamped, and displayed.
 *
 * QuickPick itself walks its cursor with a CLAMP at both ends (see
 * {@see QuickPick::cursorUp()}), but hosts that wrap instead — a reverse
 * history search stepping past the last hit returns to the first, the
 * command palette cycles — were each re-deriving the same modulo, the same
 * range clamp, and the same tail-preserving clip of the typed line in their
 * own private helpers. This VO is that shared algebra, extracted verbatim
 * from the consumer rules pinned by candy-code's tests/Tui/
 * PickerParityPinsTest.php (finding candy-code-094, the sugar-quickpick
 * extraction verdict: the state half stays app-side; the CURSOR rides here).
 *
 * The three ops:
 *
 * - {@see self::movedBy()} — step a cursor with a delta, wrapping modulo the
 *   hit count. Vacuous when there are no rows: a cursor has nowhere to go.
 * - {@see self::clampedInto()} — bring a possibly-stale cursor into a list
 *   that shrank under it, for paint and accept sites that must not fault.
 * - {@see self::filterTail()} — cut the filter line to a cell budget by
 *   KEEPING ITS TAIL: typing happens at the end, so the ellipsis marks what
 *   scrolled off the left, never off the caret.
 *
 * Immutable: every op answers a new Selection (or a string for the clip).
 */
final class Selection
{
    /** The ellipsis cell the tail clip prepends when content scrolls off. */
    private const ELLIPSIS = '…';

    private function __construct(public readonly int $index)
    {
    }

    /**
     * Wrap a cursor position. No range is implied here — the position means
     * what it says; the ops that need a list take its count as an argument.
     */
    public static function at(int $index): self
    {
        return new self($index);
    }

    /**
     * Step by $delta (either sign, any magnitude) and wrap at both ends,
     * modulo $count. With zero (or fewer) rows the cursor parks where it
     * was — the vacuous step the overlays answer with the same instance.
     */
    public function movedBy(int $delta, int $count): self
    {
        if ($count <= 0) {
            return $this;
        }

        return new self((($this->index + $delta) % $count + $count) % $count);
    }

    /**
     * Bring the cursor into a hit list of $count rows: negatives land on the
     * first, oversize on the last, and an empty list answers position zero
     * (the accept-side shape — the refuse-the-click law is the caller's,
     * which is why the overlays still reject out-of-range clicks outright).
     */
    public function clampedInto(int $count): self
    {
        if ($count <= 0) {
            return new self(0);
        }

        return new self(\max(0, \min($this->index, $count - 1)));
    }

    /**
     * Cut $text to $cells DISPLAY CELLS keeping its tail: if it already
     * fits it returns byte-identical, otherwise leading spaces go first
     * (indent is not content the user is typing) and characters are dropped
     * from the left until the kept suffix fits beside the ellipsis. A budget
     * too small to keep even one character answers the ellipsis alone.
     *
     * This is the query-line clip shared by every host that paints a live
     * filter: the caret stays visible at the right edge as typing pushes
     * text off the left.
     */
    public static function filterTail(string $text, int $cells): string
    {
        if (Width::string($text) <= $cells) {
            return $text;
        }

        $keep = \ltrim($text, ' ');
        while ($keep !== '' && Width::string(self::ELLIPSIS . $keep) > $cells) {
            $keep = \mb_substr($keep, 1);
        }

        return $keep === '' ? self::ELLIPSIS : self::ELLIPSIS . $keep;
    }
}
