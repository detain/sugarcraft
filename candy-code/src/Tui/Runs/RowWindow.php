<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

/**
 * Which rows of a list a few lines of screen show: the ones round the
 * selected row, and one line for each side that has more, saying how many.
 * A list that fits is shown whole.
 */
final readonly class RowWindow
{
    private function __construct(
        /** The first row shown. */
        public int $from,
        /** How many rows are shown. */
        public int $shown,
        /** Rows hidden above, 0 when there is no line that says so. */
        public int $above,
        /** Rows hidden below, 0 when there is no line that says so. */
        public int $below,
    ) {
    }

    /**
     * @param int $lines how many lines there are, at least 1. Under 3 they are
     *        all rows: a line that counts would leave no room for the list
     */
    public static function around(int $selected, int $count, int $lines): self
    {
        $lines = max(1, $lines);
        if ($count <= $lines) {
            return new self(0, max(0, $count), 0, 0);
        }
        $selected = max(0, min($selected, $count - 1));
        if ($lines < 3) {
            return new self(min($selected, $count - $lines), $lines, 0, 0);
        }
        // With one line spent on each side; the side at the end of the list gets its line back.
        $rows = $lines - 2;
        $from = max(0, min($selected - intdiv($rows, 2), $count - $rows));
        if ($from <= 1) {
            return new self(0, $lines - 1, 0, $count - $lines + 1);
        }
        if ($from + $rows >= $count - 1) {
            $from = $count - $lines + 1;

            return new self($from, $lines - 1, $from, 0);
        }

        return new self($from, $rows, $from, $count - $from - $rows);
    }
}
