<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Table\{Column, Row, RowData, Table, WrapMode};

/**
 * OG-3 / ST-20: withViewportHeight() counts ROWS; renderedLineCount() makes
 * the resulting height queryable and withMaxLines() budgets by lines.
 */
final class TableLineBudgetTest extends TestCase
{
    /** Each row wraps to 2 lines (11 chars into a 6-wide cell). */
    private function wrapped(int $rows = 5): Table
    {
        $data = [];
        for ($i = 0; $i < $rows; $i++) {
            $data[] = Row::new(RowData::from(['d' => \sprintf('%02dABCDEFGHI', $i)]));
        }

        return Table::fromColumns([Column::new('d', 'D', 6)->withWrapMode(WrapMode::Character)])
            ->withRows($data)
            ->withMultilineMode(true)
            ->withSelectable(false);
    }

    private function lines(Table $t): int
    {
        return \substr_count($t->view(), "\n") + 1;
    }

    public function testRenderedLineCountMatchesViewLines(): void
    {
        $t = $this->wrapped()->withViewportHeight(2);
        $this->assertSame($this->lines($t), $t->renderedLineCount());
        // viewport counts rows: 2 rows * 2 wrapped lines + border/header chrome.
        $this->assertGreaterThan(2 + 4, $t->renderedLineCount());
    }

    public function testRenderedLineCountIsZeroWithoutColumns(): void
    {
        $this->assertSame(0, Table::fromColumns([])->renderedLineCount());
    }

    public function testMaxLinesTruncatesWholeRows(): void
    {
        $unbounded = $this->wrapped();
        $rowLines = 2; // 11-char value at width 6 wraps to two lines

        $budget = $unbounded->withMaxLines($rowLines * 2);
        $view = $budget->view();
        $this->assertStringContainsString('00', $view);
        $this->assertStringContainsString('01', $view);
        $this->assertStringNotContainsString('02A', $view);
        $this->assertSame(0, $unbounded->maxLines());
        $this->assertSame($rowLines * 2, $budget->maxLines());
    }

    public function testMaxLinesAlwaysKeepsOneRow(): void
    {
        $view = $this->wrapped()->withMaxLines(1)->view();
        $this->assertStringContainsString('00A', $view);
        $this->assertStringNotContainsString('01A', $view);
    }

    public function testMaxLinesKeepsCursorRowOnScreen(): void
    {
        $t = $this->wrapped()->withSelectable(true)->withMaxLines(1)->withSelectedIndex(3);
        $view = $t->view();
        $this->assertStringContainsString('03A', $view);
    }

    public function testNegativeMaxLinesClampsToOff(): void
    {
        $this->assertSame(0, $this->wrapped()->withMaxLines(-4)->maxLines());
    }

    public function testOverTallCursorRowOvershootsBudgetAndHostClips(): void
    {
        $data = [
            Row::new(RowData::from(['d' => '00ABCDEFGHI'])),
            Row::new(RowData::from(['d' => '01ABCDEFGHI'])),
            Row::new(RowData::from(['d' => '02ABCDEFGHI'])),
            Row::new(RowData::from(['d' => '03ABCDEFGHIJKLMNOPQRSTUV'])),
            Row::new(RowData::from(['d' => '04ABCDEFGHI'])),
        ];
        $t = Table::fromColumns([Column::new('d', 'D', 6)->withWrapMode(WrapMode::Character)])
            ->withRows($data)
            ->withMultilineMode(true)
            ->withSelectable(true)
            ->withMaxLines(3)
            ->withSelectedIndex(3);

        $view = $t->view();
        // Cursor protection wins over the budget: the 4-line cursor row
        // renders whole inside a 3-line budget, alone in the data region —
        // frame == row height, and the host clips the overshoot.
        foreach (['03ABCD', 'EFGHIJ', 'KLMNOP', 'QRSTUV'] as $fragment) {
            $this->assertStringContainsString($fragment, $view);
        }
        foreach (['00A', '01A', '02A', '04A'] as $absent) {
            $this->assertStringNotContainsString($absent, $view);
        }
        // Chrome (top border + header + separator + bottom border) + 4 row
        // lines: the data region is the cursor row's height, not maxLines.
        $this->assertSame(8, $t->renderedLineCount());
        $this->assertSame(8, \substr_count($view, "\n") + 1);
    }
}
