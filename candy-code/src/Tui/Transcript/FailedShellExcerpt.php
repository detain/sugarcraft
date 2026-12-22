<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Core\Util\Width;

/**
 * What a collapsed row shows of a failed command's long output: its first
 * lines and, with the rest of the budget, its last ones.
 *
 * A command explains its failure at the end (the compiler's last error, a
 * stack trace, the `[exit status N]` trailer the Bash tool adds), so an
 * excerpt that keeps only the head hides the one thing the row is kept open
 * for. The first lines stay because they say what was running.
 *
 * Works on text that is already scrubbed, like
 * {@see \SugarCraft\Code\Renderer::collapseToolOutput()}, whose two budgets
 * (lines and display cells) it shares.
 */
final class FailedShellExcerpt
{
    /** Lines kept from the start while the budget leaves the tail at least as many. */
    private const HEAD_LINES = 2;

    /** The start's share of the cell budget is one part in this many. */
    private const HEAD_CELL_SHARE = 4;

    /** Tools whose output is a command's own, so its end carries the error. */
    private const SHELL_TOOLS = ['bash', 'ptyrun'];

    private function __construct(
        /** The lines kept from the start; '' when the budget has room for the end only. */
        public readonly string $head,
        /** The lines kept from the end. */
        public readonly string $tail,
        /** Whole lines left out; 0 when only part of a kept line was. */
        public readonly int $hidden,
    ) {
    }

    /** Whether $tool runs a command, so a failure of it gets this excerpt. */
    public static function covers(string $tool): bool
    {
        return \in_array(strtolower($tool), self::SHELL_TOOLS, true);
    }

    /** The excerpt of $output, or null when the whole of it is within both budgets. */
    public static function of(string $output, int $maxLines, int $maxCells): ?self
    {
        $maxLines = max(1, $maxLines);
        $maxCells = max(1, $maxCells);
        // Blank lines at the end would spend the tail's budget on nothing.
        $rows = preg_split('/\r\n|\r|\n/', rtrim($output, "\r\n")) ?: [];
        $count = \count($rows);
        if ($count <= $maxLines && Width::of(implode("\n", $rows)) <= $maxCells) {
            return null;
        }

        $headLines = min(self::HEAD_LINES, intdiv($maxLines, 2), $count);
        $headCells = $headLines === 0 ? 0 : intdiv($maxCells, self::HEAD_CELL_SHARE);
        // A single long line is cut in its middle: it is both ends at once.
        $tailLines = min($maxLines - $headLines, max(1, $count - $headLines));

        $head = [];
        foreach (\array_slice($rows, 0, $headLines) as $row) {
            $room = $headCells - array_sum(array_map(Width::of(...), $head));
            if ($room < 1) {
                break;
            }
            $head[] = Width::clipCells($row, $room);
        }

        $tail = [];
        $room = $maxCells - $headCells;
        foreach (array_reverse(\array_slice($rows, -$tailLines)) as $row) {
            if ($room < 1) {
                break;
            }
            $cells = Width::of($row);
            $tail[] = $cells <= $room ? $row : Width::ELLIPSIS . Width::dropAnsi($row, $cells - $room + 1);
            $room -= $cells;
        }

        return new self(
            implode("\n", $head),
            implode("\n", array_reverse($tail)),
            max(0, $count - \count($head) - \count($tail)),
        );
    }
}
