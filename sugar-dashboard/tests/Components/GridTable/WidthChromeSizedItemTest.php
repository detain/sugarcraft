<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\GridTable;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Card\Card;
use SugarCraft\Dashboard\Components\GridTable\Calc;
use SugarCraft\Dashboard\Components\GridTable\Column;
use SugarCraft\Dashboard\Components\GridTable\GridTable;
use SugarCraft\Dashboard\Components\GridTable\BorderConfig;
use SugarCraft\Dashboard\Components\GridTable\Row;
use SugarCraft\Dashboard\Keys\KeyMap;
use SugarCraft\Dashboard\Layout\Viewport;

/**
 * Pins for the GridTable width-math seat (sugar-dashboard-STEP-12):
 * the (numCols+1) wall chrome the frame paints beside the columns is
 * subtracted from the allocation before Calc lays the columns out
 * (sugar-dashboard-022), the shrink floor is honest for a degenerate
 * budget (093), renderers enter the column measure (094), maxWidth caps
 * re-spend their slack (237), and the grid answers the SizedItem channel
 * its containers measure through (027).
 */
final class WidthChromeSizedItemTest extends TestCase
{
    /**
     * @param list<Column> $columns
     * @param list<Row> $rows
     */
    private function grid(array $columns, array $rows, int $width, int $height): GridTable
    {
        /** @var GridTable $sized */
        $sized = GridTable::new($columns, $rows)->setSize($width, $height);

        return $sized;
    }

    /**
     * @return list<int>
     */
    private function lineWidths(GridTable $grid): array
    {
        return array_map(
            static fn(string $line): int => Width::string($line),
            explode("\n", $grid->render()),
        );
    }

    public function testTheSeatProbeRendersExactlyItsAllocatedWidth(): void
    {
        // The finding's empirical proof: setSize(40, 10) on a three-column
        // grid rendered 44-cell lines — the full allocation was passed to
        // Calc as the CONTENT budget and the four wall cells (left + three
        // right seats, numCols+1) landed on top of it. Every line must now
        // measure exactly 40 cells against the sugar-core Width oracle.
        $grid = $this->grid(
            [Column::new('a', 'Alpha'), Column::new('b', 'Beta'), Column::new('c', 'Gamma')],
            [new Row(['a' => '1', 'b' => '2', 'c' => '3'])],
            40,
            10,
        );

        $widths = $this->lineWidths($grid);

        $this->assertNotEmpty($widths);
        foreach ($widths as $i => $w) {
            $this->assertSame(40, $w, "line {$i} overflows the allocation");
        }
    }

    public function testTheChromeSubtractionHoldsAcrossWidthsAndColumnCounts(): void
    {
        $cases = [
            [2, 30], [3, 40], [5, 80], [4, 27],
        ];

        foreach ($cases as [$cols, $width]) {
            $columns = [];
            $cells = [];
            for ($i = 0; $i < $cols; $i++) {
                $columns[] = Column::new("k{$i}", "Header-{$i}");
                $cells["k{$i}"] = "v{$i}";
            }
            $grid = $this->grid($columns, [new Row($cells)], $width, 10);

            foreach ($this->lineWidths($grid) as $i => $w) {
                $this->assertSame($width, $w, "{$cols} cols at {$width}: line {$i}");
            }
        }
    }

    public function testABorderlessGridChargesNothingForWalls(): void
    {
        // Borderless characters are 0-cell, so the chrome subtraction is 0
        // and the columns keep the whole allocation.
        $sized = new GridTable(
            [Column::new('a', 'Alpha'), Column::new('b', 'Beta')],
            [new Row(['a' => '1', 'b' => '2'])],
            null,
            BorderConfig::borderless(),
        );

        foreach ($this->lineWidths($sized->setSize(20, 10)) as $i => $w) {
            $this->assertSame(20, $w, "borderless line {$i}");
        }
    }

    public function testADegenerateBudgetShrinksToOneCellPerColumnInsteadOfOverflowing(): void
    {
        // sugar-dashboard-093: shrinkToFit used to RETURN THE UNSHRUNK
        // MINIMUMS for budget <= 0, so a zero allocation produced a frame
        // as wide as the content instead of the honest one-cell floor its
        // docblock promises. Zero and negative now take the same floor the
        // below-column-count branch already gave.
        $cols = [Column::new('a', 'AAAA'), Column::new('b', 'BBBB'), Column::new('c', 'CCCC')];
        $rows = [new Row(['a' => 'aaaaaaaaaa', 'b' => 'bbbbbbbbbb', 'c' => 'cccccccccc'])];

        $this->assertSame([1, 1, 1], Calc::calculateColumnWidths($rows, $cols, 0));
        $this->assertSame([1, 1, 1], Calc::calculateColumnWidths($rows, $cols, -5));

        // And through the frame: the one-cell floor outranks the budget, so
        // the degenerate frame honestly paints 3 content + 4 chrome cells,
        // rectangular and nowhere near the 30-cell content the old branch
        // returned unshrunk.
        $grid = $this->grid($cols, $rows, 2, 10);
        $widths = $this->lineWidths($grid);
        foreach ($widths as $i => $w) {
            $this->assertSame(7, $w, "degenerate line {$i}");
        }
    }

    public function testARendererDecoratedCellIsMeasuredOnTheDisplayedString(): void
    {
        // sugar-dashboard-094: colMinWidth measured the RAW value while the
        // row renders renderer(value), so a padding renderer ("**x**")
        // truncated the decoration it never budgeted for.
        $cols = [
            Column::new('n', 'N', renderer: static fn(mixed $v): string => "**{$v}**"),
            Column::new('m', 'M'),
        ];
        $rows = [new Row(['n' => 'abc', 'm' => 'x'])];

        // Displayed 'abc' is '**abc**' — seven cells, not three.
        $widths = Calc::calculateColumnWidths($rows, $cols, 12);
        $this->assertGreaterThanOrEqual(7, $widths[0], 'the renderer output sets the column minimum');

        $grid = $this->grid($cols, $rows, 12, 10);
        $this->assertStringContainsString('**abc**', $grid->render());
    }

    public function testAnSgrRendererDoesNotInflateTheColumn(): void
    {
        // Width::string ignores escapes, so a colorizing renderer adds
        // visible cells only for its text: 'red' stays three cells wide.
        $cols = [Column::new('k', 'K', renderer: static fn(mixed $v): string => "\x1b[31m{$v}\x1b[0m")];
        $rows = [new Row(['k' => 'red'])];

        $widths = Calc::calculateColumnWidths($rows, $cols, 200);

        $this->assertSame(3, $widths[0]);
    }

    public function testMaxWidthSlackIsRedistributedToTheUncappedColumns(): void
    {
        // sugar-dashboard-237: the maxWidth clamp was the last word, so a
        // capped column left its slack unspent and the sum came in under
        // the budget. The freed cells now go to the columns still below
        // their cap and the budget is filled exactly.
        $cols = [
            Column::new('a', 'A', maxWidth: 5),
            Column::new('b', 'B'),
        ];
        $rows = [new Row(['a' => str_repeat('x', 40), 'b' => 'y'])];

        $widths = Calc::calculateColumnWidths($rows, $cols, 30);

        $this->assertSame(5, $widths[0], 'the cap holds');
        $this->assertSame(30, array_sum($widths), 'the capped slack is re-spent, not dropped');
        $this->assertSame(25, $widths[1], 'the uncapped column absorbs the freed cells');
    }

    public function testEveryColumnAtItsCapLeavesTheSlackUnspent(): void
    {
        // The cap outranks the fill: with both columns capped there is no
        // column allowed to grow, and the honest result is under budget.
        $cols = [
            Column::new('a', 'AAAA', maxWidth: 4),
            Column::new('b', 'BBBB', maxWidth: 4),
        ];
        $rows = [new Row(['a' => str_repeat('x', 30), 'b' => str_repeat('y', 30)])];

        $widths = Calc::calculateColumnWidths($rows, $cols, 30);

        $this->assertSame([4, 4], $widths);
    }

    public function testTheGridImplementsTheSizedItemChannelItsContainersMeasure(): void
    {
        // sugar-dashboard-027: GridTable was the flagship widget stuck on
        // bare Sizer, so every container measuring behind
        // `instanceof SizedItem` skipped it.
        $grid = GridTable::new(
            [Column::new('a', 'Alpha'), Column::new('b', 'Beta')],
            [new Row(['a' => '1', 'b' => '2'])],
        );

        $this->assertInstanceOf(SizedItem::class, $grid);

        // Unallocated: the natural frame — content minimums + wall chrome
        // across, chrome lines + rows down. 'Alpha' (5) and 'Beta' (4) sum
        // to 9 content plus the three wall cells (left + two right seats);
        // the default BorderConfig emits outer(2) + header row(1) + header
        // separator(1) + footer separator(1) = 5 chrome lines plus the
        // single row.
        [$w, $h] = $grid->innerSize();
        $this->assertSame(12, $w);
        $this->assertSame(6, $h);

        // Allocated: the allocation is the truth, as rendered.
        /** @var GridTable $sized */
        $sized = $grid->setSize(40, 10);
        $this->assertSame([40, 10], $sized->innerSize());
        $this->assertSame($sized->innerSize()[0], $this->lineWidths($sized)[0], 'innerSize matches the painted frame');
    }

    public function testCardMeasuresItsGridContentThroughInnerSize(): void
    {
        // Card::calculateNaturalWidth reads SizedItem content through
        // innerSize(); a bare-Sizer content was skipped and the card sized
        // itself to the string rendering of the object instead.
        $grid = GridTable::new(
            [Column::new('a', 'Alpha'), Column::new('b', 'Beta')],
            [new Row(['a' => '1', 'b' => '2'])],
        );

        $card = Card::new($grid);

        // grid natural width 12 + borders 2 + padding 2 = 16.
        [$w] = $card->innerSize();
        $this->assertSame(16, $w);

        // And the height leg: the card takes the grid's 6 lines as its
        // content height (1 top border + content + 1 bottom border = 8).
        [, $h] = $card->innerSize();
        $this->assertSame(8, $h);
    }

    public function testViewportSeesTheGridAsScrollableContent(): void
    {
        // Viewport::canScroll() is false for every non-SizedItem content —
        // the grid used to be one, so a grid taller or wider than its pane
        // silently never scrolled.
        $grid = GridTable::new(
            [Column::new('a', 'Alpha-column-label'), Column::new('b', 'Beta-column-label')],
            [new Row(['a' => 'aaaaaaaaaaaaaaaa', 'b' => 'bbbbbbbbbbbbbbbb'])],
        );

        /** @var Viewport $viewport */
        $viewport = Viewport::new($grid)->setSize(10, 3);

        $this->assertTrue($viewport->canScroll(), 'the natural grid exceeds the 10x3 pane');
    }

    public function testKeyMapDelegatesInnerSizeToTheGrid(): void
    {
        // KeyMap::innerSize() answers [0, 0] for content that cannot
        // measure itself; the grid now reports its own box through the
        // delegation branch.
        $grid = GridTable::new(
            [Column::new('a', 'Alpha'), Column::new('b', 'Beta')],
            [new Row(['a' => '1', 'b' => '2'])],
        );

        $map = KeyMap::new($grid);

        $this->assertSame($grid->innerSize(), $map->innerSize());
    }
}
