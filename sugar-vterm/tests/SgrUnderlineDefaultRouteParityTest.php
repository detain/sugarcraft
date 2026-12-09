<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Sgr\UnderlineStyle;
use SugarCraft\Vterm\Terminal\Terminal;

/**
 * Route-B parity pins for the CRITICAL-1 cure (reviewer VT-PALETTE-1-R1):
 * the plain {@see Terminal} feed path — the ONLY route the root Terminal
 * and candy-vcr's ScreenAssertion use — keeps the HISTORICAL per-subparam
 * 4: walk byte-for-byte, and the consolidated whole-group 4:N
 * underline-colour surface ({@see Sgr::applyParams()} $underlineColorSurface)
 * renders differently ONLY under the explicit opt-in.
 *
 * Every legacy pin below was captured from origin/master (git-archive
 * extraction) with a base-API-only probe and re-verified byte-identical
 * on this branch; the values are hand-transcribed here so a regression
 * to whole-group-by-default consumption reddens this file, not just the
 * /tmp probe.
 */
#[Group('underline-parity')]
final class SgrUnderlineDefaultRouteParityTest extends TestCase
{
    /**
     * Feed a one-line stream through the PLAIN route-B terminal (12
     * columns; the default 80-col screen would not fit the longest pin).
     *
     * @return list<Cell>
     */
    private static function cells(string $stream): array
    {
        $terminal = Terminal::new(12, 1);
        $terminal->feed($stream);

        $cells = [];
        for ($col = 0; $col < 12; ++$col) {
            $cells[] = $terminal->cellAt(0, $col);
        }
        return $cells;
    }

    /**
     * Assert the 13 pen fields a cell carries. Parameters mirror the
     * probe's twelve stable field order, plus the new underline colour
     * (always null on the default route — that is the leak's boundary).
     */
    private static function assertPen(
        ?Sgr $pen,
        bool $bold = false,
        bool $italic = false,
        bool $underline = false,
        ?UnderlineStyle $style = null,
        bool $blink = false,
        bool $reverse = false,
        bool $dim = false,
        ?Color $foreground = null,
        ?Color $background = null,
        ?Color $underlineColor = null,
    ): void {
        self::assertNotNull($pen, 'routed cells carry the pen');
        self::assertSame($bold, $pen->bold);
        self::assertSame($italic, $pen->italic);
        self::assertSame($underline, $pen->underline);
        if ($style !== null) {
            self::assertSame($style, $pen->underlineStyle);
        }
        self::assertSame($blink, $pen->blink);
        self::assertSame($reverse, $pen->reverse);
        self::assertSame($dim, $pen->dim);
        self::assertTrue(Color::equalsOrBothNull($foreground, $pen->foreground));
        self::assertTrue(Color::equalsOrBothNull($background, $pen->background));
        self::assertTrue(
            Color::equalsOrBothNull($underlineColor, $pen->underlineColor),
            'the default route must never populate the underline colour',
        );
    }

    public function testPlainFourSemicolonStreamIsUnchangedByTheSurface(): void
    {
        $cells = self::cells("\e[1;4;33mD");

        self::assertSame('D', $cells[0]->char);
        self::assertPen(
            $cells[0]->sgr,
            bold: true,
            underline: true,
            style: UnderlineStyle::Single,
            foreground: Color::indexed16(3),
        );
    }

    public function testDefaultRouteLeaksFourOneTailAsIndependentSgrsAsBefore(): void
    {
        $cells = self::cells("\e[4:1:5:33mAB\e[mCD");

        // 4:1 consumes two slots → single underline; the tail rides on as
        // INDEPENDENT SGRs exactly like master: 5 = blink, 33 = yellow fg.
        foreach ([0, 1] as $col) {
            self::assertPen(
                $cells[$col]->sgr,
                underline: true,
                style: UnderlineStyle::Single,
                blink: true,
                foreground: Color::indexed16(3),
            );
        }

        // The explicit reset restores the default pen after the leak chain.
        self::assertSame('C', $cells[2]->char);
        self::assertPen($cells[2]->sgr, style: UnderlineStyle::None);
        self::assertPen($cells[3]->sgr, style: UnderlineStyle::None);
    }

    public function testDefaultRouteKeepsTheTrailingSemicolonSlotIndependent(): void
    {
        $cells = self::cells("\e[4:1:5:33;7mZ1");

        self::assertPen(
            $cells[0]->sgr,
            underline: true,
            style: UnderlineStyle::Single,
            blink: true,
            reverse: true,
            foreground: Color::indexed16(3),
        );
    }

    public function testDefaultRouteLeakedResetStillWinsOverTheUnderlineAsBefore(): void
    {
        $cells = self::cells("\e[4:2:0:2:200:30:40mT");

        // The ECMA-48 reading stores an RGB tail; the leak route does NOT:
        // the zero repaints a full reset (None), then 2 = dim, 30 = black
        // fg, 40 = black bg — master byte-for-byte, no underline left.
        self::assertPen(
            $cells[0]->sgr,
            style: UnderlineStyle::None,
            dim: true,
            foreground: Color::indexed16(0),
            background: Color::indexed16(0),
        );
    }

    public function testDefaultRouteNeovimCurlyPlusRgbTailLeaksDimNotColour(): void
    {
        $cells = self::cells("\e[4:3:2:16711680mE\e[0mF");

        self::assertPen($cells[0]->sgr, underline: true, style: UnderlineStyle::Curly, dim: true);
        self::assertPen($cells[1]->sgr, style: UnderlineStyle::None);
    }

    public function testDefaultRouteMixedRedThenDoubleTailLeaksBrightRedFg(): void
    {
        $cells = self::cells("\e[31;4:2:5:94mC");

        // 4:2 → Double (two slots); leaked 5 → blink; leaked 94 overrides
        // the red 31 with the parser's legacy 94 → k1v12 mapping.
        self::assertPen(
            $cells[0]->sgr,
            underline: true,
            style: UnderlineStyle::Double,
            blink: true,
            foreground: Color::indexed16(12),
        );
    }

    public function testDefaultRouteFiftyEightFiftyNineNeverTouchThePenBytes(): void
    {
        $cells = self::cells("\e[58;5;9mX\e[59mY");

        // Consume-only on the default route: X and Y keep the default pen.
        self::assertPen($cells[0]->sgr, style: UnderlineStyle::None);
        self::assertPen($cells[1]->sgr, style: UnderlineStyle::None);

        $reset = self::cells("\e[1;31;4mP\e[59mQ");
        self::assertPen(
            $reset[1]->sgr,
            bold: true,
            underline: true,
            style: UnderlineStyle::Single,
            foreground: Color::indexed16(1),
        );
    }

    public function testOptedInSurfaceRendersTheSameStreamDifferentlyOnThePen(): void
    {
        // The armed route-B path is the Sgr level the host composes with:
        // ScreenHandler threads the subparam flags; the walker's DEFAULT
        // surface is proven stream-identical to master above, so the
        // opt-in is the ONLY shape that folds the 4:N tail into the pen.
        $subparams = [true, true, true, true];
        $default = Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), $subparams);
        $armed = Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), $subparams, underlineColorSurface: true);

        // Default: tail leaks — blink true, fg yellow, no underline colour.
        self::assertPen(
            $default,
            underline: true,
            style: UnderlineStyle::Single,
            blink: true,
            foreground: Color::indexed16(3),
        );

        // Armed: whole group consumed — no leak, colour consolidated.
        self::assertPen(
            $armed,
            underline: true,
            style: UnderlineStyle::Single,
            blink: false,
            foreground: null,
            underlineColor: Color::indexed256(33),
        );

        self::assertFalse($default->equals($armed), 'the surface must be observable on the pen');
    }
}
