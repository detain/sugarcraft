<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Style\Align;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Style\Table\Table;
use PHPUnit\Framework\TestCase;

final class TableTest extends TestCase
{
    public function testEmptyTableRendersEmpty(): void
    {
        $this->assertSame('', Table::new()->render());
    }

    public function testHeadersAndRowsWithNormalBorder(): void
    {
        $out = Table::new()
            ->headers('Name', 'Age')
            ->row('Alice', '30')
            ->row('Bob',   '25')
            ->border(Border::normal())
            ->render();

        $expected =
            "┌───────┬─────┐\n"
          . "│ Name  │ Age │\n"
          . "├───────┼─────┤\n"
          . "│ Alice │ 30  │\n"
          . "│ Bob   │ 25  │\n"
          . "└───────┴─────┘";
        $this->assertSame($expected, $out);
    }

    public function testBlockBorderTableHasNoJunctionHoles(): void
    {
        // lipgloss BlockBorder fills the junction runes with █ too; with
        // space junctions the header rule and frame rows had holes.
        $out = Table::new()
            ->headers('A', 'B')
            ->row('x', 'y')
            ->border(Border::block())
            ->render();

        $expected =
            "█████████\n"
          . "█ A █ B █\n"
          . "█████████\n"
          . "█ x █ y █\n"
          . "█████████";
        $this->assertSame($expected, $out);
    }

    public function testRoundedBorderUsesRoundedCorners(): void
    {
        $out = Table::new()
            ->row('a')
            ->border(Border::rounded())
            ->render();
        $this->assertStringStartsWith('╭', $out);
        $this->assertStringContainsString('╮', $out);
        $this->assertStringContainsString('╰', $out);
        $this->assertStringContainsString('╯', $out);
    }

    public function testNoBorderUsesTwoSpaceColumnGap(): void
    {
        $out = Table::new()
            ->row('Alice', '30')
            ->row('Bob',   '25')
            ->render();
        $expected =
            "Alice  30\n"
          . "Bob    25";
        $this->assertSame($expected, $out);
    }

    public function testHeaderAlignCenter(): void
    {
        $out = Table::new()
            ->headers('Age')
            ->row('100')
            ->headerAlign(Align::Center)
            ->border(Border::normal())
            ->render();
        // Width = 3 ("100"). Header "Age" centered in 3 → "Age" (no extra).
        // 4-cell row width still 3.
        $this->assertStringContainsString('│ Age │', $out);
        $this->assertStringContainsString('│ 100 │', $out);
    }

    public function testRowAlignRight(): void
    {
        $out = Table::new()
            ->row('a')
            ->row('bbb')
            ->rowAlign(Align::Right)
            ->render();
        // Col width = 3. 'a' right-aligned → "  a", 'bbb' → "bbb".
        $expected = "  a\nbbb";
        $this->assertSame($expected, $out);
    }

    public function testJaggedRowsArePadded(): void
    {
        $out = Table::new()
            ->row('a', 'b', 'c')
            ->row('x') // missing 2 cells
            ->border(Border::normal())
            ->render();

        // Should not throw, all rows have same column count, missing cells empty.
        $this->assertStringContainsString('│ x │', $out);
    }

    public function testStyleFuncIsCalledForEachCell(): void
    {
        $calls = [];
        Table::new()
            ->headers('A', 'B')
            ->row('1', '2')
            ->styleFunc(function (int $row, int $col) use (&$calls): Style {
                $calls[] = [$row, $col];
                return Style::new();
            })
            ->render();
        $this->assertContains([Table::HEADER_ROW, 0], $calls);
        $this->assertContains([Table::HEADER_ROW, 1], $calls);
        $this->assertContains([0, 0], $calls);
        $this->assertContains([0, 1], $calls);
    }

    public function testStyleFuncStylesHeaderDifferently(): void
    {
        $out = Table::new()
            ->headers('Name')
            ->row('Alice')
            ->styleFunc(function (int $row): Style {
                return $row === Table::HEADER_ROW
                    ? Style::new()->bold()->colorProfile(ColorProfile::Ansi)
                    : Style::new();
            })
            ->render();
        // Header line should contain bold SGR, body line should not.
        $lines = explode("\n", $out);
        $this->assertStringContainsString("\x1b[1m", $lines[0]);
        $this->assertStringNotContainsString("\x1b[1m", $lines[1]);
    }

    public function testBorderHeaderToggleHidesSeparator(): void
    {
        $with = Table::new()
            ->headers('A')
            ->row('1')
            ->border(Border::normal())
            ->render();
        $without = Table::new()
            ->headers('A')
            ->row('1')
            ->border(Border::normal())
            ->borderHeader(false)
            ->render();
        $this->assertStringContainsString('├', $with);
        $this->assertStringNotContainsString('├', $without);
    }

    public function testBorderRowAddsSeparatorBetweenRows(): void
    {
        $out = Table::new()
            ->row('1')
            ->row('2')
            ->border(Border::normal())
            ->borderRow(true)
            ->render();
        $this->assertStringContainsString('├', $out);
    }

    public function testBorderColumnOffJoinsCellsWithoutSeparator(): void
    {
        $out = Table::new()
            ->row('A', 'B')
            ->border(Border::normal())
            ->borderColumn(false)
            ->render();
        // No interior │ between A and B
        $lines = explode("\n", $out);
        // Body line: │ A  B │
        $this->assertStringNotContainsString('│ A │ B │', $lines[1]);
        $this->assertStringContainsString('│', $lines[1]);
    }

    public function testOffsetSkipsRows(): void
    {
        $out = Table::new()
            ->row('keep-me-out')
            ->row('shown')
            ->offset(1)
            ->render();
        $this->assertStringNotContainsString('keep-me-out', $out);
        $this->assertStringContainsString('shown', $out);
    }

    public function testWidthCapTruncates(): void
    {
        // When widthCap is set, columns are shrunk to fit and cell content
        // is truncated to the column width. With 1 column and no border,
        // the full widthCap is available for content (no column padding).
        $out = Table::new()
            ->row('this is a long row')
            ->width(8)
            ->render();
        // Cell truncated to 8 chars (full widthCap for single-column no-border).
        $this->assertSame('this is ', $out);
    }

    public function testWidthCapOnAllEmptyCellsDoesNotDivideByZero(): void
    {
        // Every cell measures 0 and the border overhead alone exceeds the
        // cap: the shrink loop used to divide by the zero content total.
        $bordered = Table::new()->row('', '')->width(3)->border(Border::normal())->render();
        $this->assertSame("┌──┬──┐\n│  │  │\n└──┴──┘", $bordered);

        $plain = Table::new()->row('', '')->width(0)->render();
        $this->assertSame('  ', $plain);
    }

    public function testWrapCallbackReceivesColumnWidth(): void
    {
        $seen = [];
        Table::new()
            ->row('abcdefghij', 'xy')
            ->width(9)
            ->wrap(function (string $cell, int $w) use (&$seen): array {
                $seen[] = [$cell, $w];
                return [$cell];
            })
            ->render();
        // 9-cell cap, no border: 2-space gap leaves 7 content cells,
        // scaled 10:2 → floor(5.83)=5, floor(1.16)=1.
        $this->assertSame([['abcdefghij', 5], ['xy', 1]], $seen);
    }

    public function testWrapCallbackRendersEveryReturnedLine(): void
    {
        $out = Table::new()
            ->row('Al', str_repeat('x', 12))
            ->border(Border::normal())
            ->width(14)
            ->wrap(fn(string $cell, int $w): array => str_split($cell, max(1, $w)))
            ->render();
        // Cap 14: overhead 4 (cell padding) + 3 (border runes) leaves 7,
        // scaled 2:12 → 1 and 6. "Al" wraps to two lines, the x's to two.
        $this->assertSame(
            "┌───┬────────┐\n"
            . "│ A │ xxxxxx │\n"
            . "│ l │ xxxxxx │\n"
            . "└───┴────────┘",
            $out,
        );

        // A cell with fewer lines than its row-mates pads with blank lines.
        $ragged = Table::new()
            ->row('A', str_repeat('x', 12))
            ->border(Border::normal())
            ->width(14)
            ->wrap(fn(string $cell, int $w): array => str_split($cell, max(1, $w)))
            ->render();
        $this->assertSame(
            "┌───┬────────┐\n"
            . "│ A │ xxxxxx │\n"
            . "│   │ xxxxxx │\n"
            . "└───┴────────┘",
            $ragged,
        );
    }

    public function testWrapCallbackOverWideLinesAreTruncatedAndEmptyListIsBlank(): void
    {
        $out = Table::new()
            ->row('abcdef', 'z')
            ->width(5)
            ->wrap(fn(string $cell): array => $cell === 'z' ? [] : [$cell])
            ->render();
        // Cap 5, 2-space gap → 3 content cells, scaled 6:1 → 2 and 1 (floor).
        $this->assertSame('ab   ', $out);
    }

    /** A cell with several lines is as wide as its widest line, not as all of them together. */
    public function testAMultiLineCellIsMeasuredByItsWidestLine(): void
    {
        $this->assertSame(
            "┌──────┬─────┐\n"
            . "│ ab   │ one │\n"
            . "│ 日本 │     │\n"
            . "│ e\u{301}    │     │\n"
            . "├──────┼─────┤\n"
            . "│ x    │  y  │\n"
            . "│      │  zz │\n"
            . "└──────┴─────┘",
            Table::new()
                ->headers("ab\n日本\ne\u{301}", 'one')
                ->row('x', " y\r\n zz")
                ->border(Border::normal())
                ->render(),
        );
    }

    public function testStylingOpenAcrossACellBreakNeverReachesTheBorder(): void
    {
        $this->assertSame(
            "┌────┬───┐\n"
            . "│ \x1b[31mab\x1b[0m │ x │\n"
            . "│ \x1b[31mc\x1b[0m  │   │\n"
            . "└────┴───┘",
            Table::new()->row("\x1b[31mab\nc\x1b[0m", 'x')->border(Border::normal())->render(),
        );
    }

    /** The run is bold on both lines, and both keep the style around the cell. */
    public function testTheCellStyleHoldsOnEveryLineOfAStyledRun(): void
    {
        $this->assertSame(
            "┌──────┐\n"
            . "│ \x1b[31m\x1b[1mbold\x1b[0m\x1b[0m │\n"
            . "│ \x1b[31m\x1b[1mrun\x1b[0m\x1b[31m \x1b[0m │\n"
            . "└──────┘",
            Table::new()
                ->row("\x1b[1mbold\nrun\x1b[0m")
                ->styleFunc(static fn (int $row, int $column): Style => Style::new()->foreground(Color::ansi(1)))
                ->border(Border::normal())
                ->render(),
        );
    }

    /** Behind the run, and in the blanks that fill the column. */
    public function testTheCellStyleGoesOnBehindAStyledRun(): void
    {
        $this->assertSame(
            "┌─────────┐\n"
            . "│ \x1b[41m\x1b[1mbo\x1b[0m\x1b[41m then\x1b[0m │\n"
            . "│ \x1b[41m\x1b[1mx\x1b[0m\x1b[41m      \x1b[0m │\n"
            . '└─────────┘',
            Table::new()
                ->row("\x1b[1mbo\x1b[0m then")
                ->row("\x1b[1mx\x1b[0m")
                ->styleFunc(static fn (int $row, int $column): Style => Style::new()->background(Color::ansi(1)))
                ->border(Border::normal())
                ->render(),
        );
    }
}
