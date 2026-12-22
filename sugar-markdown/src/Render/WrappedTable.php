<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Render;

use League\CommonMark\Extension\Table\TableCell;
use SugarCraft\Core\SgrState;
use SugarCraft\Core\Util\Width;
use SugarCraft\Markdown\Theme;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Style\Table\Table;

/**
 * Draws a table that fits a given width by wrapping each cell inside its own
 * column ({@see \SugarCraft\Markdown\Renderer::withTableColumnWrap()}), or,
 * when the pane cannot hold that many columns, by listing each row.
 *
 * A table that is still arriving is drawn again for every chunk, so the parts
 * are drawn separately and kept: how wide a cell would like to be, each cell
 * wrapped to its column, and each finished row. While the column widths hold,
 * a chunk costs the cell and the row it changed. sugar-style's Table draws
 * every row and rule, so the geometry has one owner.
 *
 * Mirrors no single upstream symbol: glamour hands wrapping to lipgloss'
 * table resizer.
 *
 * @internal
 */
final class WrappedTable
{
    private readonly RenderMemo $memo;

    private int $rowsDrawn = 0;

    public function __construct(private readonly Theme $theme, private readonly Border $border)
    {
        $this->memo = new RenderMemo();
    }

    /**
     * @param non-empty-list<array{0: list<string>, 1: bool}> $sections rendered cells per row, and whether it is the header
     * @param array<int, ?string>                             $aligns   GFM alignment per column
     * @param int                                             $width    display cells for the whole table
     */
    public function render(array $sections, array $aligns, int $width): string
    {
        $shares = $this->shares($sections, $width);
        if ($shares === null) {
            return $this->records($sections, max(1, $width));
        }

        $header = null;
        $rows = [];
        foreach ($sections as [$cells, $isHeader]) {
            $row = $this->row($cells, $shares, $aligns, $isHeader);
            if ($isHeader) {
                $header = $row;
            } else {
                $rows[] = $row;
            }
        }

        // Only the rules of this one are used: top, header, separator, bottom.
        $rules = explode("\n", $this->table()
            ->headers(...array_map(static fn (int $share): string => str_repeat(' ', $share), $shares))
            ->render());

        return implode("\n", [
            $rules[0],
            ...($header === null ? [] : [$header, $rules[2]]),
            ...$rows,
            $rules[3],
        ]);
    }

    /**
     * The table without its grid, for a pane too narrow to give every column
     * a cell: each body row as a list of `label: value` lines folded at $width,
     * a rule between two rows. A grid would run past the pane and be cut there,
     * columns and all.
     *
     * @param non-empty-list<array{0: list<string>, 1: bool}> $sections
     */
    private function records(array $sections, int $width): string
    {
        $labels = [];
        $records = [];
        foreach ($sections as [$cells, $isHeader]) {
            if ($isHeader) {
                $labels = $cells;
            } else {
                $records[] = $cells;
            }
        }

        // A table whose first row is still arriving shows its labels.
        return implode("\n" . str_repeat($this->border->top, $width) . "\n", array_map(
            fn (array $cells): string => $this->record($labels, $cells, $width),
            $records === [] ? [[]] : $records,
        ));
    }

    /**
     * @param list<string> $labels
     * @param list<string> $cells
     */
    private function record(array $labels, array $cells, int $width): string
    {
        $key = "record $width";
        foreach ([$labels, $cells] as $parts) {
            foreach ($parts as $part) {
                $key .= ' ' . \strlen($part) . ':' . $part;
            }
            $key .= ' /';
        }

        return $this->memo->get($key, function () use ($labels, $cells, $width): string {
            $this->rowsDrawn++;
            $labelStyle = $this->textStyle(true);
            $valueStyle = $this->textStyle(false);
            $lines = [];
            for ($i = 0, $count = max(\count($labels), \count($cells)); $i < $count; $i++) {
                $label = $labels[$i] ?? '';
                $value = $cells[$i] ?? '';
                $line = implode(' ', [
                    ...($label === '' ? [] : [$labelStyle->renderAround($label . ':')]),
                    ...($value === '' ? [] : [$valueStyle->renderAround($value)]),
                ]);
                if ($line !== '') {
                    $lines[] = TokenWrap::wrap($line, $width);
                }
            }

            return implode("\n", SgrState::balanceRows(explode("\n", implode("\n", $lines))));
        });
    }

    /** The values computed so far, for tests that count work. */
    public function computed(): int
    {
        return $this->memo->computed();
    }

    /** The rows drawn so far, counted where they are drawn, so a row that bypasses the memo counts too. */
    public function rowsDrawn(): int
    {
        return $this->rowsDrawn;
    }

    private function table(): Table
    {
        return Table::new()->border($this->border);
    }

    /**
     * One table row, side rules included, without the rules above and below.
     *
     * @param list<string>        $cells
     * @param list<int>           $shares
     * @param array<int, ?string> $aligns
     */
    private function row(array $cells, array $shares, array $aligns, bool $isHeader): string
    {
        $parts = [];
        foreach ($shares as $i => $share) {
            $body = $cells[$i] ?? '';
            // The length keeps two rows apart whatever the cells contain.
            $parts[] = $share . ($isHeader ? 'h' : 'b') . ($aligns[$i] ?? '') . \strlen($body) . ':' . $body;
        }

        return $this->memo->get('row ' . implode(' ', $parts), function () use ($parts, $cells, $shares, $aligns, $isHeader): string {
            $wrapped = [];
            foreach ($shares as $i => $share) {
                $wrapped[] = $this->memo->get(
                    'cell ' . $parts[$i],
                    fn (): string => $this->cell($cells[$i] ?? '', $share, $isHeader, $aligns[$i] ?? null),
                );
            }

            $this->rowsDrawn++;

            return $this->table()->borderTop(false)->borderBottom(false)->row(...$wrapped)->render();
        });
    }

    /**
     * One cell wrapped inside its column: all text kept, every line
     * self-contained, and every line padded to exactly $width cells on the
     * side the column's alignment asks for.
     *
     * The theme's cell style colors the text only. Padding, a border or a size
     * it may also set would take room the column does not have.
     */
    private function cell(string $body, int $width, bool $isHeader, ?string $align): string
    {
        $style = $this->textStyle($isHeader);
        $lines = $this->natural($body) <= $width
            ? explode("\n", $body)
            : SgrState::balanceRows(explode("\n", TokenWrap::wrap($body, $width)));

        foreach ($lines as $i => $line) {
            $line = $line === '' ? '' : $style->renderAround($line);
            $lines[$i] = match ($align) {
                TableCell::ALIGN_RIGHT => Width::padLeft($line, $width),
                TableCell::ALIGN_CENTER => Width::padCenter($line, $width),
                default => Width::padRight($line, $width),
            };
        }

        return implode("\n", $lines);
    }

    private function textStyle(bool $isHeader): Style
    {
        $style = $isHeader ? $this->theme->tableHeader : $this->theme->tableCell;

        return $style === null ? Style::new() : LinePainter::textStyle($style);
    }

    /** Cells $body takes on one line: its widest line, if it holds several. */
    private function natural(string $body): int
    {
        return $this->memo->get('natural ' . $body, static fn (): int => max(array_map(Width::string(...), explode("\n", $body))));
    }

    /**
     * The narrowest column $body can be wrapped into. Usually one cell, but a
     * wide character needs two and some emoji sequences more, so the wrapper
     * itself is asked.
     */
    private function floor(string $body): int
    {
        if (preg_match('/[^\x00-\x7f]/', $body) !== 1) {
            return $body === '' ? 0 : 1;
        }

        return $this->memo->get('floor ' . $body, static fn (): int => max(array_map(Width::string(...), explode("\n", TokenWrap::wrap($body, 1)))));
    }

    /**
     * The content width of each column. All columns get the same level, except
     * that none is wider than its content or narrower than its floor; the
     * level is the highest one that fits, and the cells it leaves over go to
     * the first columns that can still use one.
     *
     * Null when the floors alone are wider than the pane: there is no grid
     * that fits. Not proportional to the content like the clipping budget: there, one
     * long cell squeezes a two-character column to nothing, and every
     * character that streams into any cell moves every column.
     *
     * @param non-empty-list<array{0: list<string>, 1: bool}> $sections
     *
     * @return ?list<int>
     */
    private function shares(array $sections, int $width): ?array
    {
        $columns = max(array_map(static fn (array $section): int => \count($section[0]), $sections));
        $natural = array_fill(0, $columns, 0);
        foreach ($sections as [$cells]) {
            foreach ($cells as $i => $cell) {
                $natural[$i] = max($natural[$i], $this->natural($cell));
            }
        }
        // One rule more than there are columns, and a blank on each side of a cell.
        $room = $width - (3 * $columns + 1);
        if (array_sum($natural) <= $room) {
            return $natural;
        }

        $floors = array_fill(0, $columns, 0);
        foreach ($sections as [$cells]) {
            foreach ($cells as $i => $cell) {
                $floors[$i] = max($floors[$i], min($natural[$i], $this->floor($cell)));
            }
        }
        if (array_sum($floors) > $room) {
            return null;
        }

        $at = static fn (int $level): array => array_map(
            static fn (int $most, int $least): int => min($most, max($least, $level)),
            $natural,
            $floors,
        );
        $low = 0;
        $high = max($natural);
        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);
            if (array_sum($at($middle)) <= $room) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        $shares = $at($low);
        $over = $room - array_sum($shares);
        foreach ($at($low + 1) as $i => $next) {
            if ($over > 0 && $next > $shares[$i]) {
                $shares[$i]++;
                $over--;
            }
        }

        return $shares;
    }
}
