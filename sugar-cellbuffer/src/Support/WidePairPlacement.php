<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Support;

use SugarCraft\CellBuffer\Cell;

/**
 * The wide-pair placement law, shared verbatim by Buffer's copy-on-write
 * paths and the mutable BufferBuilder scratch (CB-34) so the degradation
 * rules exist in exactly one place — a builder that diverged from
 * withCellAt() would mint grids the immutable API can never produce.
 *
 * Expects the composing class to carry `int $width` / `int $height` grid
 * dimensions and a row-major flat `array $grid` keyed $row * $width + $col.
 */
trait WidePairPlacement
{
    /**
     * @throws \OutOfRangeException
     */
    private function assertInBounds(int $col, int $row): void
    {
        if ($col < 0 || $col >= $this->width || $row < 0 || $row >= $this->height) {
            throw new \OutOfRangeException(
                "Cell ({$col}, {$row}) is out of buffer bounds ({$this->width}x{$this->height})"
            );
        }
    }

    /**
     * Write one cell into a working grid, keeping the wide-cell pairing
     * invariant of the Cell docblock structurally true afterwards. The law
     * is declared-span GENERAL (sugar-cellbuffer-001): it fires for every
     * lead whose declared width is 2 or more — the run-length spans sugar-
     * table border fills store (width 3+) — not just for the width-2 pair
     * the original law named:
     *
     *  - a lead of declared width W gets width-0 continuations across the
     *    W-1 columns it covers; a straddle that would paint past the last
     *    column DEGRADES to a blank — the lead would otherwise overrun the
     *    row past the frame (auto-wrap then shifts every following row in
     *    raw mode); applyDiff() mirrors the degrade so grid, diff, encoder
     *    and text() stay within the width by construction;
     *  - replacing a lead with a real cell blanks every left-behind
     *    continuation so the cleared columns repaint instead of ghosting;
     *  - writing a real cell onto any continuation of a span blanks the
     *    stranded lead (and that span's other orphans) instead of leaving
     *    a half-open pair;
     *  - a lead landing on partner slots that are themselves covered by
     *    other leads blanks those leads' orphaned tails, so overwriting a
     *    wide cell never orphans half a span;
     *  - masked slots whose displaced occupant is itself a lead get that
     *    lead blanked and its own tail swept the same way.
     *
     * Continuation-to-continuation writes pass through untouched, so a
     * well-formed source span blits byte-identically.
     *
     * @param non-empty-array<int, Cell> $grid working grid, mutated in place
     */
    private function placeWithPair(array &$grid, int $col, int $row, Cell $cell): void
    {
        $idx = $row * $this->width + $col;
        $previous = $grid[$idx];
        $previousWidth = $previous->width();

        $newWidth = $cell->width();
        if ($newWidth >= 2 && $col + $newWidth > $this->width) {
            $cell = Cell::new(); // straddle degrade — see docblock
            $newWidth = 1;
        }

        $last = $col + $newWidth - 1; // final column the new lead covers

        if ($newWidth >= 2) {
            for ($c = $col; $c <= $last; $c++) {
                if ($c !== $col) {
                    $displaced = $grid[$row * $this->width + $c];
                    if ($displaced->width() >= 2) {
                        // A covered lead is voided; sweep its orphan tail.
                        // An ordinary cell under the span simply vanishes
                        // into the continuation — nothing else to sweep.
                        $grid[$row * $this->width + $c] = Cell::continuation();
                        $this->blankSpanTail($grid, $row, $c, $displaced->width(), $col, $last);
                    }
                }
                $grid[$row * $this->width + $c] = $c === $col ? $cell : Cell::continuation();
            }
            if ($previousWidth >= 2) {
                // The incoming cell is itself a lead: the else-branch sweep
                // never runs, so the replaced lead's partners beyond the new
                // span's reach must be swept here — a width-2 write over a
                // width-3 lead would otherwise strand the third column as an
                // orphan continuation its (now narrower) covering lead no
                // longer reaches.
                $this->blankSpanTail($grid, $row, $col, $previousWidth, $col, $last);
            }
        } else {
            $grid[$idx] = $cell;
            if ($newWidth !== 0 && $previousWidth >= 2) {
                // Replacing a lead with a narrower real cell: every
                // continuation of the old span still sitting to the right
                // becomes an independently repaintable blank.
                for ($c = $col + 1; $c < $col + $previousWidth && $c < $this->width; $c++) {
                    if ($grid[$row * $this->width + $c]->width() === 0) {
                        $grid[$row * $this->width + $c] = Cell::new();
                    }
                }
            }
        }

        if ($newWidth !== 0 && $previousWidth === 0 && $col > 0) {
            // Writing onto a continuation: walk back over the span's own
            // partner columns to its lead and void the lead if its declared
            // span reaches this column (half-open pairs are swept, not
            // trusted to the old one-slot-left guess).
            $leadCol = $col - 1;
            while ($leadCol > 0 && $grid[$row * $this->width + $leadCol]->width() === 0) {
                $leadCol--;
            }
            $left = $grid[$row * $this->width + $leadCol];
            if ($left->width() >= 2 && $leadCol + $left->width() > $col) {
                $grid[$row * $this->width + $leadCol] = Cell::new();
                // Void the lead and sweep its WHOLE partner run: the slots
                // left of $col are the dead span's own continuations (all
                // width-0, so the sweep guard keeps any real cell — and the
                // fresh cell at $col — untouched).
                $this->blankSpanTail($grid, $row, $leadCol, $left->width(), $col, $last);
            }
        }
    }

    /**
     * Blank the orphaned partner columns of a voided lead that lie OUTSIDE
     * the interval [$coveredFrom, $coveredThrough] the new placement claims
     * — inside that interval the slots already carry the new span's own
     * partners and must stay continuations. Only width-0 slots are touched,
     * so genuinely separate cells are never swept by mistake.
     *
     * @param non-empty-array<int, Cell> $grid working grid, mutated in place
     */
    private function blankSpanTail(array &$grid, int $row, int $leadCol, int $leadWidth, int $coveredFrom, int $coveredThrough): void
    {
        $from = $leadCol + 1;
        $to = min($leadCol + $leadWidth - 1, $this->width - 1);
        for ($c = $from; $c <= $to; $c++) {
            if ($c >= $coveredFrom && $c <= $coveredThrough) {
                continue;
            }
            if ($grid[$row * $this->width + $c]->width() === 0) {
                $grid[$row * $this->width + $c] = Cell::new();
            }
        }
    }
}
