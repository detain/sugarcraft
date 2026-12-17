<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\GridTable;

use SugarCraft\Core\Util\Width;

/**
 * Calculation utilities for grid layout.
 *
 * Every width here is a terminal display-cell count (sugar-core Width), not a
 * code-point count: a CJK ideograph occupies two cells and an emoji two, so
 * measuring with mb_strlen() made those columns too narrow and misaligned the
 * frame.
 *
 * The measure is Width::string's, so it differs from the old code-point rule
 * for wide, zero-width and combining characters, for tabs and for SGR: a CJK
 * ideograph or emoji is two cells, not one; a zero-width or combining mark adds
 * none (e followed by U+0301 is one cell, not two); a tab is charged
 * Width::TAB_WIDTH cells, not one; and SGR sequences cost nothing, not their
 * byte count. Printable ASCII is unchanged.
 *
 * The tab charge is a measurement, not an expansion, and it reaches three
 * places: colMinWidth() (the column width), the pad count GridTable adds with
 * Width::padRight (header, row, frozen and notice rows), and where truncate()
 * cuts. Nothing expands the tab. GridTable writes cell values raw, so a tab that
 * fits still reaches the terminal, which draws it to the next tab stop, not
 * necessarily four cells on. Example: a column labeled "Name" holding "a\tb" is
 * six cells wide with no pad space; the code-point rule made it four with one.
 */
final class Calc
{
    /**
     * Calculate column widths to fill available width.
     *
     * The budget is the CONTENT width: the caller subtracts the wall chrome
     * the frame paints around the columns (GridTable::widthChrome) before
     * asking. The widths sum to exactly the budget whenever the maxWidth
     * caps allow it; the one-cell-per-column floor is the honest exception
     * for a degenerate budget.
     *
     * @param list<Row> $rows
     * @param list<Column> $columns
     * @return list<int> Calculated widths for each column
     */
    public static function calculateColumnWidths(
        array $rows,
        array $columns,
        int $availableWidth,
    ): array {
        if ($columns === []) {
            return [];
        }

        $minWidths = self::columnMinimums($rows, $columns);
        $totalMin = array_sum($minWidths);
        $numCols = count($columns);

        // The minimums overflow the budget: fail toward FIT, not overflow
        // (finding sugar-dashboard-046 - the old branch returned the minimums
        // and the single caller never handled them, so the frame grew past its
        // allocation). Shrink proportionally so the result sums to exactly the
        // budget; one cell per column is the floor.
        if ($totalMin > $availableWidth) {
            return self::applyMaxWidths(self::shrinkToFit($minWidths, $availableWidth), $columns);
        }

        // If we have enough space for minimums, distribute extra space
        $extra = $availableWidth - $totalMin;
        $widths = $minWidths;

        // Even split with the leading columns taking the remainder (finding
        // sugar-dashboard-236: the comment here promised a "GCD reduction"
        // the code never performed — plain floor division plus a +1 walk).
        if ($extra > 0 && $numCols > 1) {
            // First pass: try to give each column equal extra space
            $baseExtra = (int) floor($extra / $numCols);
            $remainder = $extra - ($baseExtra * $numCols);

            for ($i = 0; $i < $numCols; $i++) {
                $widths[$i] = $minWidths[$i] + $baseExtra;
                if ($i < $remainder) {
                    $widths[$i]++;
                }
            }
        }

        return self::applyMaxWidths($widths, $columns);
    }

    /**
     * The narrowest content box that shows every label and every DISPLAYED
     * value whole: the sum of the column minimums (renderer included, see
     * colMinWidth). GridTable::innerSize() reports it plus its wall chrome
     * when no allocation has been made (sugar-dashboard-027).
     *
     * @param list<Row> $rows
     * @param list<Column> $columns
     */
    public static function naturalWidth(array $rows, array $columns): int
    {
        return array_sum(self::columnMinimums($rows, $columns));
    }

    /**
     * Per-column content minimums with the column-level minWidth floors
     * applied — the shared first stage of calculateColumnWidths() and
     * naturalWidth().
     *
     * @param list<Row> $rows
     * @param list<Column> $columns
     * @return list<int>
     */
    private static function columnMinimums(array $rows, array $columns): array
    {
        $minWidths = array_map(
            fn(Column $col): int => self::colMinWidth($col, $rows),
            $columns,
        );

        foreach ($columns as $i => $col) {
            if ($col->minWidth !== null && $minWidths[$i] < $col->minWidth) {
                $minWidths[$i] = $col->minWidth;
            }
        }

        return $minWidths;
    }

    /**
     * Clamp to the maxWidth caps and RE-SPEND what the caps free
     * (sugar-dashboard-237: the clamp used to be the last word, so a
     * capped column left its slack unspent and the frame came in under
     * its allocation). The re-spend is exactly the amount the clamp
     * removed — never more — so an uncapped layout keeps its even
     * distribution (an uncapped column is not "slack"); the freed cells
     * go round-robin to the columns still below their cap, and when
     * every column sits at its cap the leftover stays unspent, because
     * the cap outranks the fill. Runs on the shrink path too, so a cap
     * is honored however the budget was met.
     *
     * @param array<int, int> $widths
     * @param list<Column> $columns
     * @return list<int>
     */
    private static function applyMaxWidths(array $widths, array $columns): array
    {
        $numCols = count($columns);
        $before = array_sum($widths);

        foreach ($columns as $i => $col) {
            if ($col->maxWidth !== null && $widths[$i] > $col->maxWidth) {
                $widths[$i] = $col->maxWidth;
            }
        }

        $slack = $before - array_sum($widths);

        while ($slack > 0) {
            $grew = false;
            for ($i = 0; $i < $numCols && $slack > 0; $i++) {
                $cap = $columns[$i]->maxWidth;
                if ($cap !== null && $widths[$i] >= $cap) {
                    continue;
                }
                $widths[$i]++;
                $slack--;
                $grew = true;
            }
            if (!$grew) {
                break;
            }
        }

        return $widths;
    }

    /**
     * Scale minimum widths down until they sum to exactly the budget.
     *
     * Largest-remainder rounding keeps the split proportional; the max(1,…)
     * floor can overshoot after flooring, which is shaved back off the widest
     * columns. A budget below the column count cannot seat one cell per column
     * — every column then gets its single cell and the sum says so.
     *
     * @param array<int, int> $minWidths
     * @return array<int, int>
     */
    private static function shrinkToFit(array $minWidths, int $budget): array
    {
        $numCols = count($minWidths);

        // A budget under the column count — zero and negative included
        // (sugar-dashboard-093: the old guard returned the UNSHRUNK minimums
        // for budget <= 0, so a degenerate allocation produced a frame many
        // times the budget instead of the honest one-cell floor this
        // docblock promises) — cannot seat one cell per column; every
        // column still gets its single cell and the sum says so.
        if ($budget < $numCols) {
            return array_fill(0, $numCols, 1);
        }

        $totalMin = array_sum($minWidths);
        $scaled = [];
        $remainders = [];

        foreach ($minWidths as $i => $w) {
            $exact = $w * $budget / $totalMin;
            $scaled[$i] = max(1, (int) floor($exact));
            $remainders[$i] = $exact - floor($exact);
        }

        $diff = $budget - array_sum($scaled);

        if ($diff > 0) {
            arsort($remainders);
            foreach ($remainders as $i => $_remainder) {
                if ($diff <= 0) {
                    break;
                }
                $scaled[$i]++;
                $diff--;
            }
        } elseif ($diff < 0) {
            $excess = -$diff;
            $order = array_keys($scaled);
            usort($order, fn(int $a, int $b): int => $scaled[$b] <=> $scaled[$a]);
            foreach ($order as $i) {
                if ($excess <= 0) {
                    break;
                }
                $take = min($excess, $scaled[$i] - 1);
                if ($take > 0) {
                    $scaled[$i] -= $take;
                    $excess -= $take;
                }
            }
        }

        return $scaled;
    }

    /**
     * Calculate minimum width for a column based on content.
     *
     * Measured on the DISPLAYED string: a column with a renderer shows
     * renderer(value), and sugar-dashboard-094 caught the minimum being
     * computed from the raw value — a renderer that pads ("**x**", a status
     * glyph, an SGR-wrapped label) got a width sized for what the cell never
     * paints, so its real content was truncated by a budget that never
     * accounted for the decoration. SGR still costs nothing (Width::string
     * ignores escapes), so a colorizing renderer does not inflate the column.
     *
     * @param list<Row> $rows
     */
    private static function colMinWidth(Column $col, array $rows): int
    {
        $width = Width::string($col->label);

        foreach ($rows as $row) {
            $value = $row->get($col->key);
            if ($value !== null) {
                if ($col->renderer !== null) {
                    $str = (string) ($col->renderer)($value);
                } else {
                    $str = is_string($value) ? $value : (string) $value;
                }
                $len = Width::string($str);
                if ($len > $width) {
                    $width = $len;
                }
            }
        }

        return $width;
    }

    /**
     * Truncate a string to at most $maxWidth display cells, ending in an
     * ellipsis when it is cut. Never splits a grapheme cluster.
     *
     * Behavior change (P0-A11): a string that is cut loses every escape sequence
     * it carries, not only SGR. Width::clipCells hands the cut to Width::truncate,
     * which runs Ansi::strip over the whole string, so CSI, OSC (OSC 8 hyperlinks
     * included), DCS, SOS, PM and APC sequences and raw C1 bytes all go. Master's
     * mb_substr kept the escapes that fell before the cut and could cut mid-escape,
     * so a clipped GridTable cell or unsorted header label rendered partly styled.
     * Now it renders plain. A string that fits is returned whole, escapes included.
     * Pinned by testSgrBytesAreNotChargedToCells and
     * testAClippedOsc8HyperlinkLosesItsEscapes in DisplayCellWidthTest.
     */
    public static function truncate(string $str, int $maxWidth): string
    {
        if ($maxWidth <= 0) {
            return '';
        }

        return Width::clipCells($str, $maxWidth, '…');
    }
}
