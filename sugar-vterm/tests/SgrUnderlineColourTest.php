<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Handler\SgrHandler;
use SugarCraft\Vterm\Sgr\Sgr;
use SugarCraft\Vterm\Sgr\UnderlineStyle;

/**
 * The underline-colour pen surface: SGR 4:N tails and SGR 58 resolve onto
 * Sgr::$underlineColor, and 59 resets it.
 *
 * The whole-group 4:N surface is OPT-IN (the trailing $underlineColorSurface
 * on {@see Sgr::applyParams()} — reviewer CRITICAL-1 cure). The DEFAULT
 * reproduces the historical per-subparam walk byte-for-byte: tail slots
 * ride on as independent SGRs and 58 stays consume-only; the C3 positives
 * below arm the surface, the 2-slot and legacy legs stay on the default so
 * both surfaces are pinned by this file's split. Route-B stream parity
 * (a plain Terminal\Terminal feed with a 4:N sequence keeping legacy pens)
 * lives in {@see SgrUnderlineDefaultRouteParityTest}.
 *
 * The vterm tail grammar is deliberately pinned by shape (this test is the
 * contract, not a comment): a 1-slot tail is an indexed candidate,
 * [5, N] selects indexed, [2, R, G, B] and [2, CS, R, G, B] direct RGB —
 * everything else (including the colour-space-led [CS, 2, R, G, B] form
 * xterm itself ignores) paints style only. This resolves the divergence
 * between vterm's 4:N colon walk and candy-code's walker, whose leading-
 * colorSpace candidate is unrepresentable in Sgr::applyParams' int list.
 *
 * Pen data ONLY: no Cell or renderer path serializes $underlineColor (see
 * the class docblock on Sgr), which is exactly why the walk is byte-
 * compatible and why SGR 24 keeps the colour (ECMA-48: 24 turns the
 * underline OFF; 59 is the colour's reset — xterm agrees).
 */
#[Group('underline-colour')]
final class SgrUnderlineColourTest extends TestCase
{
    /**
     * 4:1:5:33 — the indexed-tail form. The style paints single, the tail
     * stores the colour, and the WHOLE group is consumed: nothing leaks to
     * replay as bold/blink/fg (CRITICAL-1's own example, now opt-in).
     */
    public function testColonUnderlineWithIndexedTailStoresColourAndConsumesWholeGroup(): void
    {
        $pen = Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), [true, true, true, true], underlineColorSurface: true);

        self::assertTrue($pen->underline);
        self::assertSame(UnderlineStyle::Single, $pen->underlineStyle);
        self::assertNotNull($pen->underlineColor);
        self::assertSame(2, $pen->underlineColor->kind);
        self::assertSame(33, $pen->underlineColor->value);

        // Nothing leaked: blink (slot 5) and foreground (slot 33) stay as-is.
        self::assertFalse($pen->blink);
        self::assertNull($pen->foreground);

        // A trailing independent slot rides on after the consumed group
        // exactly once (the walk advances past the whole colon group).
        $withTrailer = Sgr::applyParams([4, 1, 5, 33, 7], Sgr::empty(), [true, true, true, false, false], underlineColorSurface: true);
        self::assertTrue($withTrailer->reverse);
        self::assertFalse($withTrailer->blink);
        self::assertNull($withTrailer->foreground);
        self::assertEquals($withTrailer, $pen->withReverse(true));
    }

    /**
     * Direct-RGB tails: [2,R,G,B] and [2,CS,R,G,B] both resolve (the CS
     * slot is skipped, matching the pinned tail grammar). The colour-space-
     * led [CS,2,R,G,B] form — xterm's own "no interpretation" case —
     * resolves to no colour but the whole group is STILL consumed, so the
     * trailing 7 lands as an independent SGR exactly once (no double-play).
     */
    public function testDirectRgbTailGrammarIsPinnedByShape(): void
    {
        $rgb = Sgr::applyParams([4, 1, 2, 200, 30, 40], Sgr::empty(), array_fill(0, 6, true), underlineColorSurface: true);
        self::assertNotNull($rgb->underlineColor);
        self::assertSame(3, $rgb->underlineColor->kind);
        self::assertSame((200 << 16) | (30 << 8) | 40, $rgb->underlineColor->value);

        $rgbCs = Sgr::applyParams([4, 1, 2, 0, 200, 30, 40], Sgr::empty(), array_fill(0, 7, true), underlineColorSurface: true);
        self::assertEquals($rgb->underlineColor, $rgbCs->underlineColor);

        $led = Sgr::applyParams([4, 2, 0, 2, 200, 30, 40, 7], Sgr::empty(), [true, true, true, true, true, true, false, false], underlineColorSurface: true);
        self::assertNull($led->underlineColor);                          // pinned vterm grammar: no interpretation
        self::assertSame(UnderlineStyle::Double, $led->underlineStyle);  // style paints regardless
        self::assertTrue($led->reverse);                                 // trailing 7 consumed exactly once
        self::assertFalse($led->blink);                                  // the colon tail never replayed 0/2/R/G/B
    }

    /**
     * The tail candidate resolves through the SAME byte gate the 38/28/58
     * walk uses (indexedColour) — an out-of-range 5,N byte stores no colour
     * but consumes the group anyway.
     */
    public function testTailResolutionSharesTheByteGate(): void
    {
        $ok = Sgr::applyParams([4, 1, 33], Sgr::empty(), array_fill(0, 3, true), underlineColorSurface: true);
        self::assertNotNull($ok->underlineColor);
        self::assertSame(33, $ok->underlineColor->value);

        foreach ([[4, 1, 5, 999], [4, 1, 2, 300, 0, 0], [4, 1, 7, 1, 2, 3], [4, 1, 2, -1, 5, 6]] as $vec) {
            $bad = Sgr::applyParams($vec, Sgr::empty(), array_fill(0, count($vec), true), underlineColorSurface: true);
            self::assertNull($bad->underlineColor, 'malformed tail must store no colour: ' . implode(',', $vec));
            self::assertSame(UnderlineStyle::Single, $bad->underlineStyle);
        }
    }

    /**
     * 2-slot groups (`4:0`..`4:5`, unknown 4:X) are IDENTICAL on both
     * surfaces — pen AND consumption (the opt-in path falls through to the
     * same arms' values; see consumeUnderlineColour's docblock). These run
     * on the default; the armed equality leg below proves the equivalence.
     */
    public function testTwoSlotGroupsAreUnchanged(): void
    {
        $curly = Sgr::applyParams([4, 3], Sgr::empty(), [true, false]);
        self::assertSame(UnderlineStyle::Curly, $curly->underlineStyle);
        self::assertNull($curly->underlineColor);

        $unknown = Sgr::applyParams([4, 9], Sgr::empty(), [true, false]);
        self::assertSame(UnderlineStyle::Single, $unknown->underlineStyle);
        self::assertNull($unknown->underlineColor);

        $off = Sgr::applyParams([4, 0], Sgr::empty(), [true, false]);
        self::assertFalse($off->underline);
        self::assertSame(UnderlineStyle::None, $off->underlineStyle);
        self::assertNull($off->underlineColor);

        foreach ([[4, 3], [4, 9], [4, 0]] as $vec) {
            $armed = Sgr::applyParams($vec, Sgr::empty(), [true, false], underlineColorSurface: true);
            $default = Sgr::applyParams($vec, Sgr::empty(), [true, false]);
            self::assertTrue($default->equals($armed), '2-slot pens must agree on both surfaces: ' . implode(',', $vec));
        }
    }

    /**
     * SGR 58 resolves through the SHARED extended decoder (colon and
     * semicolon forms) and stores onto $underlineColor — pen data only, no
     * foreground/background, and nothing serializes the pen. Under the
     * opt-in surface; the DEFAULT 58 arm is consume-only (C1 route-B bytes
     * unchanged — pinned in the parity test).
     */
    public function testSgr58ResolvesColonAndSemicolonFormsOntoThePenOnly(): void
    {
        $seed = Sgr::applyParams([1, 30], Sgr::empty());
        self::assertTrue($seed->bold);

        $idx = Sgr::applyParams([58, 5, 9], $seed, null, underlineColorSurface: true);
        self::assertNotNull($idx->underlineColor);
        self::assertSame(2, $idx->underlineColor->kind);
        self::assertSame(9, $idx->underlineColor->value);
        self::assertTrue($idx->bold);                       // the pen is otherwise untouched...
        self::assertEquals(\SugarCraft\Vterm\Color\Color::indexed16(0), $idx->foreground); // ...and 58 does NOT touch fg

        $rgb = Sgr::applyParams([58, 2, -1, 255, 0, 0], $seed, array_fill(0, 6, true), underlineColorSurface: true);
        self::assertNotNull($rgb->underlineColor);
        self::assertSame(3, $rgb->underlineColor->kind);
        self::assertSame((255 << 16) | (0 << 8) | 0, $rgb->underlineColor->value);

        $colon = Sgr::applyParams([58, 2, 16, 255, 0, 0], $seed, array_fill(0, 6, true), underlineColorSurface: true);
        self::assertEquals($rgb->underlineColor, $colon->underlineColor);

        $flat = Sgr::applyParams([58, 2, 16, 255, 0], $seed, null, underlineColorSurface: true); // semicolon, no flags: extendedLength takes the flat arm
        self::assertNotNull($flat->underlineColor);
        self::assertSame(3, $flat->underlineColor->kind);
        self::assertSame((16 << 16) | (255 << 8) | 0, $flat->underlineColor->value);
    }

    /**
     * Malformed 58 forms resolve to NULL (byte gate) → no pen set, and the
     * group consumes per the shared walk so a trailing slot behaves exactly
     * as the CsiHandlerImpl parity comment in C1 requires. Holds on the
     * DEFAULT route (the shapes null out under both surfaces).
     */
    public function testMalformed58LeavesPenUnsetAndConsumptionIntact(): void
    {
        foreach ([[58, 5, 999], [58, 5, -1], [58, 5]] as $vec) {
            $bad = Sgr::applyParams($vec, Sgr::empty(), null);
            self::assertNull($bad->underlineColor, 'malformed 58 must not set the colour: ' . implode(',', $vec));
        }

        $trailer = Sgr::applyParams([58, 5, 300, 7], Sgr::empty(), null);
        self::assertNull($trailer->underlineColor);
        self::assertTrue($trailer->reverse);   // the 7 rode on as an independent SGR exactly once

        $rgbShort = Sgr::applyParams([58, 2, 255, 0], Sgr::empty(), array_fill(0, 4, true));
        self::assertNull($rgbShort->underlineColor);
    }

    /**
     * 59 resets the underline COLOUR; 24 resets the underline STYLE and
     * KEEPS the colour (ECMA-48 + xterm parity). Both reset arms are the
     * opt-in surface — the DEFAULT 59 leaves a stored colour untouched,
     * which is what keeps default consumers byte-identical (pinned in the
     * parity test).
     */
    public function testResetAndOffSemantics(): void
    {
        $coloured = Sgr::applyParams([58, 2, -1, 1, 2, 3], Sgr::empty(), array_fill(0, 6, true), underlineColorSurface: true);
        self::assertNotNull($coloured->underlineColor);

        $reset = Sgr::applyParams([59], $coloured, null, underlineColorSurface: true);
        self::assertNull($reset->underlineColor);
        self::assertEquals($coloured->withUnderlineColor(null), $reset);

        $off = Sgr::applyParams([24], $coloured, null, underlineColorSurface: true);
        self::assertFalse($off->underline);
        self::assertNotNull($off->underlineColor); // colour survives the style reset
    }

    /**
     * equals() covers $underlineColor (it is observable state) and every
     * with* carrier passes it through unchanged (immutability law).
     */
    public function testEqualityAndCarriers(): void
    {
        $plain = Sgr::applyParams([4, 1], Sgr::empty(), [true, false]);
        $coloured = Sgr::applyParams([4, 1, 5, 9], Sgr::empty(), array_fill(0, 4, true), underlineColorSurface: true);
        self::assertNotNull($coloured->underlineColor);

        self::assertFalse($plain->equals($coloured));
        self::assertTrue($coloured->equals(Sgr::applyParams([4, 1, 5, 9], Sgr::empty(), array_fill(0, 4, true), underlineColorSurface: true)));

        $carriers = [
            'withBold' => $coloured->withBold(true),
            'withItalic' => $coloured->withItalic(true),
            'withUnderline' => $coloured->withUnderline(true),
            'withUnderlineStyle' => $coloured->withUnderlineStyle(UnderlineStyle::Double),
            'withReverse' => $coloured->withReverse(true),
            'withBlink' => $coloured->withBlink(true),
            'withStrikethrough' => $coloured->withStrikethrough(true),
            'withDim' => $coloured->withDim(true),
            'withHidden' => $coloured->withHidden(true),
            'withForeground' => $coloured->withForeground(Color::indexed16(1)),
            'withBackground' => $coloured->withBackground(Color::indexed16(1)),
        ];
        foreach ($carriers as $method => $next) {
            self::assertSame(
                $coloured->underlineColor,
                $next->underlineColor,
                "$method must carry the stored underline colour through unchanged",
            );
        }

        $viaSetter = $coloured->withUnderlineColor(null);
        self::assertNull($viaSetter->underlineColor);
    }

    /**
     * The handler delegates the surface flag end-to-end: apply(..., surface:
     * true) matches applyParams(..., surface: true); the DEFAULT apply stays
     * the historical walk (same as legacy applyParams), which is what
     * ScreenHandler routes through unchanged.
     */
    public function testHandlerDelegatesUnderlineColour(): void
    {
        $handler = new SgrHandler();

        $armed = $handler->apply([4, 1, 5, 33], Sgr::empty(), [true, true, true, true], underlineColorSurface: true);
        self::assertNotNull($armed->underlineColor);
        self::assertEquals(
            Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), [true, true, true, true], underlineColorSurface: true),
            $armed,
        );

        $legacy = $handler->apply([4, 1, 5, 33], Sgr::empty(), [true, true, true, true]);
        self::assertNull($legacy->underlineColor);
        self::assertTrue($legacy->blink);            // the tail leaked, as on master
        self::assertEquals(Sgr::applyParams([4, 1, 5, 33], Sgr::empty(), [true, true, true, true]), $legacy);
    }
}
