<?php

declare(strict_types=1);

namespace SugarCraft\Style\Tests;

use SugarCraft\Core\Util\Color;
use SugarCraft\Style\Border\BorderGradientBlend;
use PHPUnit\Framework\TestCase;

/**
 * Coverage for {@see BorderGradientBlend} — N-color (1-5) gradient
 * interpolation to 4 border-side colors.
 */
final class BorderGradientBlendTest extends TestCase
{
    public function testOneColorReturnsSameColorOnAllSides(): void
    {
        $c = Color::hex('#ff0000');
        $blend = BorderGradientBlend::fromColors($c);

        $this->assertCount(1, $blend->colors());
        $this->assertCount(4, $blend->sides());

        foreach ($blend->sides() as $side) {
            $this->assertEquals($c->r, $side->r);
            $this->assertEquals($c->g, $side->g);
            $this->assertEquals($c->b, $side->b);
        }
    }

    public function testTwoColorsInterpolatesToFourSides(): void
    {
        $c0 = Color::hex('#000000'); // black
        $c1 = Color::hex('#ffffff'); // white
        $blend = BorderGradientBlend::fromColors($c0, $c1);

        $this->assertCount(2, $blend->colors());
        $this->assertCount(4, $blend->sides());

        // Stops sit at t = i/3 (0, 1/3, 2/3, 1), so black→white lands on the
        // 85/170 thirds, not the 64/128/192 quarters of an i/4 grid.
        $sides = $blend->sides();
        $this->assertSame('#000000', $sides[0]->toHex(), 'top side: t=0, pure c0');
        $this->assertSame('#555555', $sides[1]->toHex(), 'right side: t=1/3 blend');
        $this->assertSame('#aaaaaa', $sides[2]->toHex(), 'bottom side: t=2/3 blend');
        $this->assertSame('#ffffff', $sides[3]->toHex(), 'left side: t=1, pure c1');
    }

    public function testStopsLandOnThirdsGridNotQuarters(): void
    {
        // The stop grid is t = i/3 (0, 1/3, 2/3, 1) — the off-by-one hazard
        // is an i/4 grid (0, 1/4, 1/2, 3/4), which for black→white would
        // yield #404040/#808080/#bfbfbf instead of the thirds' 85/170
        // steps. Pinning the full 2-colour row distinguishes the two grids
        // on every interior side.
        $blend = BorderGradientBlend::fromColors(
            Color::hex('#000000'),
            Color::hex('#ffffff'),
        );

        $sides = $blend->sides();
        $this->assertSame(
            ['#000000', '#555555', '#aaaaaa', '#ffffff'],
            array_map(fn($s) => $s->toHex(), $sides),
            'stops must be 0, 1/3, 2/3, 1 — not 0, 1/4, 1/2, 3/4',
        );
        $this->assertNotContains('#404040', array_map(fn($s) => $s->toHex(), $sides), 'quarter-grid value must not appear');
        $this->assertNotContains('#808080', array_map(fn($s) => $s->toHex(), $sides), 'quarter-grid value must not appear');
        $this->assertNotContains('#bfbfbf', array_map(fn($s) => $s->toHex(), $sides), 'quarter-grid value must not appear');
    }

    public function testThreeColorsInterpolatesProportionally(): void
    {
        $c0 = Color::hex('#ff0000'); // red at t=0
        $c1 = Color::hex('#00ff00'); // green at t=0.5
        $c2 = Color::hex('#0000ff'); // blue at t=1
        $blend = BorderGradientBlend::fromColors($c0, $c1, $c2);

        $this->assertCount(3, $blend->colors());
        $this->assertCount(4, $blend->sides());

        // Stops at t = 0, 1/3, 2/3, 1 over the two segments [c0,c1] and
        // [c1,c2]: t=1/3 is localT=2/3 into red→green, t=2/3 is localT=1/3
        // into green→blue. The interior hexes pin the i/3 grid — an i/4
        // grid would put pure green on the third side instead.
        $sides = $blend->sides();
        $this->assertSame('#ff0000', $sides[0]->toHex(), 'top side: t=0, pure c0');
        $this->assertSame('#55aa00', $sides[1]->toHex(), 'right side: 2/3 of the way red→green');
        $this->assertSame('#00aa55', $sides[2]->toHex(), 'bottom side: 1/3 of the way green→blue');
        $this->assertSame('#0000ff', $sides[3]->toHex(), 'left side: t=1, pure c2');
    }

    public function testFourColorsDirectMapping(): void
    {
        $c0 = Color::hex('#ff0000');
        $c1 = Color::hex('#00ff00');
        $c2 = Color::hex('#0000ff');
        $c3 = Color::hex('#ffff00');
        $blend = BorderGradientBlend::fromColors($c0, $c1, $c2, $c3);

        $this->assertCount(4, $blend->colors());
        $this->assertCount(4, $blend->sides());

        $sides = $blend->sides();
        // Each side should be at a different stop along the 4-color gradient
        // First side closest to c0, last side closest to c3
        $this->assertEquals('#ff0000', $sides[0]->toHex());
        $this->assertEquals('#00ff00', $sides[1]->toHex());
        $this->assertEquals('#0000ff', $sides[2]->toHex());
        $this->assertEquals('#ffff00', $sides[3]->toHex());
    }

    public function testFiveColorsUsesFirstFourForSides(): void
    {
        $c0 = Color::hex('#ff0000');
        $c1 = Color::hex('#00ff00');
        $c2 = Color::hex('#0000ff');
        $c3 = Color::hex('#ffff00');
        $c4 = Color::hex('#ff00ff');
        $blend = BorderGradientBlend::fromColors($c0, $c1, $c2, $c3, $c4);

        $this->assertCount(5, $blend->colors());
        $this->assertCount(4, $blend->sides());

        // c4 is NOT ignored: the 4 stops sample t = 0, 1/3, 2/3, 1 across
        // 4 segments, so they land on c0 (segment 0), 2/3 into green→blue
        // (segment 1), 2/3 into blue→yellow (segment 2) and c4 (t=1 hits
        // segment 3's upper end). Asserting the exact hexes by side name
        // reddens a wrong pick or a c4-blend-in.
        $sides = $blend->sides();
        $this->assertSame('#ff0000', $sides[0]->toHex(), 'top side: pure c0 (red)');
        $this->assertSame('#00aa55', $sides[1]->toHex(), 'right side: 2/3 of the way green→blue');
        $this->assertSame('#aaaa55', $sides[2]->toHex(), 'bottom side: 2/3 of the way blue→yellow');
        $this->assertSame('#ff00ff', $sides[3]->toHex(), 'left side: pure c4 (magenta)');
    }

    public function testThrowsOnZeroColors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BorderGradientBlend::fromColors();
    }

    public function testThrowsOnMoreThanFiveColors(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        BorderGradientBlend::fromColors(
            Color::hex('#ff0000'),
            Color::hex('#00ff00'),
            Color::hex('#0000ff'),
            Color::hex('#ffff00'),
            Color::hex('#ff00ff'),
            Color::hex('#ffffff'),
        );
    }
}
