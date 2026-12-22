<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests\Render;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Markdown\Render\LinePainter;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

final class LinePainterTest extends TestCase
{
    public function testEveryLineIsStyledAloneAndNoneIsPadded(): void
    {
        $this->assertSame(
            "\x1b[1ma\x1b[0m\n\n\x1b[1m  long line\x1b[0m\n",
            LinePainter::paint(Style::new()->bold(), "a\n\n  long line\n"),
        );
        $this->assertSame('', LinePainter::paint(Style::new()->bold(), ''));
    }

    public function testAColorOnlyBlockIsNotFilled(): void
    {
        $this->assertSame(
            "\x1b[2ma\x1b[0m\n\x1b[2mlonger\x1b[0m",
            LinePainter::block(Style::new()->faint(), "a\nlonger"),
        );
    }

    public function testASlabIsFilledToItsWidestLineAfterTheText(): void
    {
        $slab = Style::new()->background(Color::ansi(4));

        $this->assertSame(
            "\x1b[44m日本\x1b[0m\n\x1b[44me\u{301}\x1b[0m\x1b[44m   \x1b[0m\n\x1b[44m    \x1b[0m",
            LinePainter::block($slab, "日本\ne\u{301}\n"),
        );
    }

    public function testASlabIsNeverFilledPastItsLimit(): void
    {
        $out = LinePainter::block(Style::new()->reverse(), "ab\n" . str_repeat('x', 30), 10);

        $this->assertSame([10, 30], array_map(Width::string(...), explode("\n", $out)));
    }

    public function testABoxIsDrawnOnceAroundTheWholeBlock(): void
    {
        $box = Style::new()->border(Border::normal())->padding(0, 1);
        $expected = "┌───────┐\n│ a     │\n│ bb cc │\n└───────┘";

        $this->assertSame($expected, Ansi::strip(LinePainter::block($box, "a\nbb cc")));
        $this->assertSame($expected, Ansi::strip(LinePainter::frame($box, "a\n\x1b[1mbb\x1b[0m cc")));
        $this->assertSame('a', LinePainter::textStyle($box)->render('a'), 'a token carries none of the box');
    }

    public function testABoxKeepsItsBackgroundBehindTheFillOfAStyledLine(): void
    {
        $box = Style::new()->background(Color::ansi(4))->padding(0, 1);
        $rows = explode("\n", LinePainter::frame($box, "\x1b[1;44ma\x1b[0m\n\x1b[1;44mwide\x1b[0m"));

        // The token's reset must not leave the three fill cells unpainted.
        $this->assertMatchesRegularExpression('/a\x1b\[0m\x1b\[44m {3}/', $rows[0]);
        $this->assertSame([6, 6], array_map(Width::string(...), $rows));
    }
}
