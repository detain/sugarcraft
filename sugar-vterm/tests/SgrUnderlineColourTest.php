<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Handler\SgrHandler;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Sgr\UnderlineStyle;

/**
 * Pins for the underline-colour pen surface (VT-PALETTE-1 item 3): the whole
 * `4:...` colon group is consumed (no tail-slot leaks), the shipped tail
 * grammar is pinned by shape, and SGR 58/59 store/clear the pen-side colour.
 * Pen data only — no Cell or renderer path serializes it, so these pins
 * coexist with the untouched golden byte suites.
 */
final class SgrUnderlineColourTest extends TestCase
{
    /**
     * `4:1:5:33` — indexed colour tail resolves to a pen colour, the style is
     * Single, and the group's slots never re-enter the walk: the trailing 7
     * in the second vector paints reverse exactly ONCE (before this surface,
     * the leaked tail slots re-parsed as independent SGRs and mispainted).
     */
    public function testColonUnderlineWithIndexedTailStoresColourAndConsumesWholeGroup(): void
    {
        $pen = Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), [true, true, true, true]);
        self::assertNotNull($pen->underlineColor);
        self::assertSame(2, $pen->underlineColor->kind);
        self::assertSame(33, $pen->underlineColor->value);
        self::assertSame(UnderlineStyle::Single, $pen->underlineStyle);
        self::assertTrue($pen->underline);
        self::assertFalse($pen->bold);

        $withTrailer = Sgr::applyParams([4, 1, 5, 33, 7], Sgr::empty(), [true, true, true, false, false]);
        self::assertTrue($withTrailer->reverse);
        // The old 2-slot-only consumption leaked `5` (blink) and `33` (fg) as
        // independent SGRs; whole-group consumption leaves them unread.
        self::assertFalse($withTrailer->blink);
        self::assertNull($withTrailer->foreground);
        self::assertEquals($withTrailer, $pen->withReverse(true));
    }

    /**
     * `[2, R, G, B]` and `[2, CS, R, G, B]` direct-RGB tails resolve; a
     * colour-space-led tail (`[CS, 2, ...]`) is outside the shipped grammar
     * and paints style only — but the whole group is still consumed.
     */
    public function testDirectRgbTailGrammarIsPinnedByShape(): void
    {
        $rgb = Sgr::applyParams([4, 1, 2, 200, 30, 40], Sgr::empty(), [true, true, true, true, true, true]);
        self::assertNotNull($rgb->underlineColor);
        self::assertSame(3, $rgb->underlineColor->kind);
        self::assertSame((200 << 16) | (30 << 8) | 40, $rgb->underlineColor->value);

        $csRgb = Sgr::applyParams([4, 1, 2, 0, 200, 30, 40], Sgr::empty(), array_fill(0, 7, true));
        self::assertNotNull($csRgb->underlineColor);
        self::assertSame((200 << 16) | (30 << 8) | 40, $csRgb->underlineColor->value);

        // Style-led colour space first — outside the grammar: style lands,
        // no colour is invented, and nothing leaks (trailing 7 once).
        $led = Sgr::applyParams([4, 2, 0, 2, 200, 30, 40, 7], Sgr::empty(), [true, true, true, true, true, true, false, false]);
        self::assertNull($led->underlineColor);
        self::assertSame(UnderlineStyle::Double, $led->underlineStyle);
        self::assertTrue($led->reverse);
    }

    /**
     * A bare indexed candidate (`4:1:33`) resolves through the same byte gate;
     * malformed tails (missing/out-of-range bytes, unknown mode) leave the pen
     * colour unset while the style still lands and the group is consumed.
     */
    public function testTailResolutionSharesTheByteGate(): void
    {
        $bare = Sgr::applyParams([4, 1, 33], Sgr::empty(), [true, true, true]);
        self::assertNotNull($bare->underlineColor);
        self::assertSame(33, $bare->underlineColor->value);

        foreach ([
            [4, 1, 5, 999],
            [4, 1, 2, 300, 0, 0],
            [4, 1, 7, 1, 2, 3],
            [4, 1, 2, -1, 5, 6],
        ] as $vector) {
            $pen = Sgr::applyParams($vector, Sgr::empty(), array_fill(0, count($vector), true));
            self::assertNull($pen->underlineColor, 'malformed tail must not invent a colour');
            self::assertSame(UnderlineStyle::Single, $pen->underlineStyle);
        }
    }

    /**
     * Two-slot colon groups (`4:0`..`4:5`, unknown) behave EXACTLY as before
     * this surface: no colour stored, style per the table, 2 slots consumed.
     */
    public function testTwoSlotGroupsAreUnchanged(): void
    {
        $bare = Sgr::applyParams([4, 3], Sgr::empty(), [true, true]);
        self::assertNull($bare->underlineColor);
        self::assertSame(UnderlineStyle::Curly, $bare->underlineStyle);

        $unknown = Sgr::applyParams([4, 9], Sgr::empty(), [true, true]);
        self::assertNull($unknown->underlineColor);
        self::assertSame(UnderlineStyle::Single, $unknown->underlineStyle);

        $off = Sgr::applyParams([4, 0], Sgr::empty(), [true, true]);
        self::assertFalse($off->underline);
        self::assertSame(UnderlineStyle::None, $off->underlineStyle);
        self::assertNull($off->underlineColor);
    }

    /**
     * SGR 58 sets the pen colour through BOTH forms, and never disturbs the
     * foreground/background/bold it rides beside (the shapes xterm's own
     * get_subparam offset rule resolves for 38 — parity is the point).
     */
    public function testSgr58ResolvesColonAndSemicolonFormsOntoThePenOnly(): void
    {
        $seed = Sgr::applyParams([1, 30], Sgr::empty());

        $indexed = Sgr::applyParams([58, 5, 9], $seed);
        self::assertNotNull($indexed->underlineColor);
        self::assertSame(2, $indexed->underlineColor->kind);
        self::assertSame(9, $indexed->underlineColor->value);
        self::assertTrue($indexed->bold);
        self::assertEquals(Color::indexed16(0), $indexed->foreground);

        $colonOmittedCs = Sgr::applyParams([58, 2, -1, 255, 0, 0], $seed, array_fill(0, 6, true));
        self::assertNotNull($colonOmittedCs->underlineColor);
        self::assertSame(3, $colonOmittedCs->underlineColor->kind);
        self::assertSame(255 << 16, $colonOmittedCs->underlineColor->value);

        $colonExplicitCs = Sgr::applyParams([58, 2, 16, 255, 0, 0], $seed, array_fill(0, 6, true));
        self::assertEquals($colonOmittedCs->underlineColor, $colonExplicitCs->underlineColor);

        $flat = Sgr::applyParams([58, 2, 16, 255, 0], $seed);
        self::assertNotNull($flat->underlineColor);
        self::assertSame((16 << 16) | (255 << 8) | 0, $flat->underlineColor->value);
    }

    /**
     * A malformed 58 form ignores the whole specification — the pen colour
     * stays unset and the slot consumption (length) is IDENTICAL to the
     * resolved shape, which is the CsiHandlerImpl::sgrExtendedDiscard parity
     * the old discard arm was built for.
     */
    public function testMalformed58LeavesPenUnsetAndConsumptionIntact(): void
    {
        foreach ([[58, 5, 999], [58, 5, -1], [58, 5]] as $vector) {
            $pen = Sgr::applyParams($vector, Sgr::empty());
            self::assertNull($pen->underlineColor);
        }
        // A malformed 58 index poisons only the colour form: the group keeps
        // its full 3-slot length, so a following independent SGR still lands.
        $after = Sgr::applyParams([58, 5, 300, 7], Sgr::empty());
        self::assertNull($after->underlineColor);
        self::assertTrue($after->reverse);

        $colonBad = Sgr::applyParams([58, 2, 255, 0], Sgr::empty(), array_fill(0, 4, true));
        self::assertNull($colonBad->underlineColor);
    }

    /**
     * SGR 59 clears the stored colour (ECMA-48 8.4.44); 24 takes the
     * UNDERLINE off but deliberately keeps the colour — turning an underline
     * off and back on must not invent a different one.
     */
    public function testResetAndOffSemantics(): void
    {
        $coloured = Sgr::applyParams([58, 2, -1, 1, 2, 3], Sgr::empty(), array_fill(0, 6, true));
        self::assertNotNull($coloured->underlineColor);

        $reset = Sgr::applyParams([59], $coloured);
        self::assertNull($reset->underlineColor);
        // 59 reset only the colour: bold/underline state rides through.
        self::assertEquals($coloured->withUnderlineColor(null), $reset);

        $off = Sgr::applyParams([24], $coloured);
        self::assertFalse($off->underline);
        self::assertNotNull($off->underlineColor, 'SGR 24 must not erase the stored colour');
    }

    /**
     * Equality distinguishes the new field, and the with* family carries it
     * — a pen rebuilt through any setter keeps its underline colour.
     */
    public function testEqualityAndCarriers(): void
    {
        $plain = Sgr::applyParams([4, 1], Sgr::empty(), [true, true]);
        $coloured = Sgr::applyParams([4, 1, 5, 9], Sgr::empty(), [true, true, true, true]);
        self::assertFalse($plain->equals($coloured));

        foreach ([
            $coloured->withBold(true),
            $coloured->withItalic(true),
            $coloured->withForeground(Color::indexed16(4)),
            $coloured->withBackground(Color::default()),
            $coloured->withUnderlineStyle(UnderlineStyle::Curly),
            $coloured->withReverse(true),
            $coloured->withDim(true),
            $coloured->withHidden(true),
            $coloured->withBlink(true),
            $coloured->withStrikethrough(true),
            $coloured->withUnderline(false),
        ] as $rebuilt) {
            self::assertEquals($coloured->underlineColor, $rebuilt->underlineColor);
        }

        self::assertNull($coloured->withUnderlineColor(null)->underlineColor);
    }

    /**
     * Handler delegation carries the new surface unchanged (apply ≡ applyParams).
     */
    public function testHandlerDelegatesUnderlineColour(): void
    {
        $handler = new SgrHandler();
        $viaHandler = $handler->apply([4, 1, 5, 33], Sgr::empty(), [true, true, true, true]);
        self::assertEquals(Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), [true, true, true, true]), $viaHandler);
        self::assertNotNull($viaHandler->underlineColor);
    }
}
