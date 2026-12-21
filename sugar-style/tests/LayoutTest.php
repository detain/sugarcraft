<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Layout;
use SugarCraft\Style\Position;
use PHPUnit\Framework\TestCase;

final class LayoutTest extends TestCase
{
    public function testWidthSingleLine(): void
    {
        $this->assertSame(11, Layout::width('hello world'));
    }

    public function testWidthMultiLine(): void
    {
        $this->assertSame(11, Layout::width("hi\nhello world\na"));
    }

    public function testHeight(): void
    {
        $this->assertSame(1, Layout::height('hello'));
        $this->assertSame(3, Layout::height("a\nb\nc"));
        $this->assertSame(1, Layout::height(''));
    }

    public function testSize(): void
    {
        $this->assertSame([5, 2], Layout::size("hello\nworld"));
    }

    public function testJoinHorizontalSameHeight(): void
    {
        $a = "1\n2";
        $b = "X\nY";
        $this->assertSame("1X\n2Y", Layout::joinHorizontal(Position::TOP, $a, $b));
    }

    public function testJoinHorizontalDifferentHeights(): void
    {
        $a = "AAA\nBBB\nCCC";
        $b = "X";
        // Top anchors X at top, pads with empty.
        $top = Layout::joinHorizontal(Position::TOP, $a, $b);
        $this->assertSame("AAAX\nBBB \nCCC ", $top);
        // Bottom anchors X at bottom.
        $bot = Layout::joinHorizontal(Position::BOTTOM, $a, $b);
        $this->assertSame("AAA \nBBB \nCCCX", $bot);
        // Center anchors X in middle.
        $mid = Layout::joinHorizontal(Position::CENTER, $a, $b);
        $this->assertSame("AAA \nBBBX\nCCC ", $mid);
    }

    public function testJoinHorizontalEmptyArgs(): void
    {
        $this->assertSame('', Layout::joinHorizontal(Position::TOP));
    }

    public function testJoinVerticalSameWidth(): void
    {
        $this->assertSame("hi\nho", Layout::joinVertical(Position::LEFT, 'hi', 'ho'));
    }

    public function testJoinVerticalDifferentWidths(): void
    {
        $a = 'AAA';
        $b = 'X';
        $this->assertSame("AAA\nX  ", Layout::joinVertical(Position::LEFT, $a, $b));
        $this->assertSame("AAA\n  X", Layout::joinVertical(Position::RIGHT, $a, $b));
        $this->assertSame("AAA\n X ", Layout::joinVertical(Position::CENTER, $a, $b));
    }

    public function testPlaceHorizontalCenters(): void
    {
        // gap = 7-2 = 5, round(0.5*5) = round(2.5) → PHP rounds half-up to 3
        // so left=3, right=2 (the "odd extra" goes to the left)
        $this->assertSame('   hi  ', Layout::placeHorizontal(7, Position::CENTER, 'hi'));
    }

    public function testPlaceVerticalAddsRows(): void
    {
        $out = Layout::placeVertical(5, Position::CENTER, 'hi');
        // 'hi' has width 2; vertical placement keeps it on 1 row, pads above and below
        $lines = explode("\n", $out);
        $this->assertCount(5, $lines);
        $this->assertSame('hi', $lines[2]);
    }

    public function testPlaceFillsRectangle(): void
    {
        $out = Layout::place(5, 3, Position::CENTER, Position::CENTER, 'hi');
        // 5x3, 'hi' width=2 → h-gap=3, round(1.5)=2 left, 1 right
        // 3-1=2 vertical rows extra, round(1.0)=1 top, 1 bottom
        $expect = "     \n  hi \n     ";
        $this->assertSame($expect, $out);
    }

    public function testPlaceTopLeft(): void
    {
        $out = Layout::place(5, 3, Position::LEFT, Position::TOP, 'hi');
        $this->assertSame("hi   \n     \n     ", $out);
    }

    public function testPlaceCustomFill(): void
    {
        $out = Layout::place(4, 2, Position::CENTER, Position::CENTER, '', '.');
        $this->assertSame("....\n....", $out);
    }

    public function testJoinHorizontalPreservesMultilineEachBlock(): void
    {
        $left = "L1\nL2";
        $right = "R1\nR2";
        $this->assertSame("L1R1\nL2R2", Layout::joinHorizontal(Position::TOP, $left, $right));
    }

    public function testJoinHorizontalWithSpacingAddsGap(): void
    {
        $a = "AA";
        $b = "BB";
        // With spacing=1, there should be 1 space between blocks
        $result = Layout::joinHorizontalWithSpacing(Position::TOP, 1, $a, $b);
        $this->assertSame("AA BB", $result);
    }

    public function testJoinHorizontalWithSpacingThreeBlocks(): void
    {
        $a = "A";
        $b = "B";
        $c = "C";
        $result = Layout::joinHorizontalWithSpacing(Position::TOP, 2, $a, $b, $c);
        $this->assertSame("A  B  C", $result);
    }

    public function testJoinVerticalWithSpacingAddsGap(): void
    {
        $a = "AAA";
        $b = "B";
        $result = Layout::joinVerticalWithSpacing(Position::LEFT, 1, $a, $b);
        $this->assertSame("AAA\n   \nB  ", $result);
    }

    public function testJoinVerticalWithSpacingEmptyArgs(): void
    {
        $this->assertSame('', Layout::joinVerticalWithSpacing(Position::LEFT, 5));
    }

    public function testJoinHorizontalWithSpacingEmptyArgs(): void
    {
        $this->assertSame('', Layout::joinHorizontalWithSpacing(Position::TOP, 1));
    }

    public function testJoinVerticalWithSpacingCenter(): void
    {
        $a = "AAA";
        $b = "B";
        // Center alignment for shorter block
        $result = Layout::joinVerticalWithSpacing(Position::CENTER, 1, $a, $b);
        $lines = explode("\n", $result);
        $this->assertCount(3, $lines);
    }

    public function testPlaceHorizontalLeft(): void
    {
        $this->assertSame('hi   ', Layout::placeHorizontal(5, Position::LEFT, 'hi'));
    }

    public function testPlaceHorizontalRight(): void
    {
        $this->assertSame('   hi', Layout::placeHorizontal(5, Position::RIGHT, 'hi'));
    }

    public function testPlaceHorizontalWithFillChar(): void
    {
        $this->assertSame('hi...', Layout::placeHorizontal(5, Position::LEFT, 'hi', '.'));
    }

    public function testPlaceHorizontalWiderThanContent(): void
    {
        // When content is wider than target, it should be returned unchanged
        $this->assertSame('hello', Layout::placeHorizontal(3, Position::LEFT, 'hello'));
    }

    public function testPlaceVerticalTop(): void
    {
        $out = Layout::placeVertical(5, Position::TOP, 'hi');
        $lines = explode("\n", $out);
        $this->assertCount(5, $lines);
        $this->assertSame('hi', $lines[0]);
    }

    public function testPlaceVerticalBottom(): void
    {
        $out = Layout::placeVertical(5, Position::BOTTOM, 'hi');
        $lines = explode("\n", $out);
        $this->assertCount(5, $lines);
        $this->assertSame('hi', $lines[4]);
    }

    public function testPlaceVerticalShorterThanContent(): void
    {
        // When content is taller than target, it should be returned unchanged
        $out = Layout::placeVertical(2, Position::CENTER, "a\nb\nc");
        $this->assertSame("a\nb\nc", $out);
    }

    /**
     * Finding 053 pin: tile() derives the tiled width arithmetically
     * ($unitW * $repeat) instead of re-walking its own str_repeat output.
     * That is only sound because cell widths compose under repetition —
     * escapes carry zero width and every copy contributes the same
     * clusters. Pin the composition argument rather than assume it: on a
     * probe grid that includes escape-heavy units (SGR, truecolor,
     * OSC 8 hyperlinks, ZWJ family, flag sequences, combining accents,
     * wide CJK), tile() must stay byte-identical to the full-walk
     * reference on every cell.
     */
    public function testTileArithmeticWidthMatchesFullWalkOnProbeGrid(): void
    {
        $units = [
            '-', 'ab', '-=', 'え', '中', '─', "e\u{0301}",
            "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}",
            "\u{1F1EF}\u{1F1F5}",
            "\u{1F468}\u{200D}",
            "\x1b[31m─\x1b[0m",
            "\x1b[1;32m==\x1b[m",
            "\x1b[44m \x1b[0m",
            "\x1b[31mr\x1b[0m\x1b[32mg\x1b[0m",
            "\x1b]8;;http://example.com\x07link\x1b]8;;\x07",
            "\x1b[7m 中 \x1b[27m",
            "\x1b[38;2;10;20;30m\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\x1b[0m─",
        ];
        foreach ($units as $unit) {
            $unitW = Width::string($unit);
            for ($width = 0; $width <= 40; $width++) {
                $walked = '';
                if ($width > 0 && $unitW > 0) {
                    $out = str_repeat($unit, intdiv($width + $unitW - 1, $unitW));
                    $walked = Width::string($out) > $width
                        ? Width::truncateAnsi($out, $width)
                        : $out;
                }
                $this->assertSame(
                    $walked,
                    Layout::tile($unit, $width),
                    sprintf(
                        'tile(%s, %d) diverged from the full-walk reference',
                        addcslashes($unit, "\x00..\x1f"),
                        $width,
                    ),
                );
            }
        }
    }
}
