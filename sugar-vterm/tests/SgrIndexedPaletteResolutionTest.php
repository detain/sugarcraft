<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Color\Palette;
use SugarCraft\Vterm\Handler\SgrHandler;
use SugarCraft\Vterm\Sgr\MalformedPolicy;
use SugarCraft\Vterm\Sgr\Sgr;

/**
 * VT-PALETTE-1 review-remediation R2 (MAJOR-1): the consumer palette opt-in
 * resolves 38;5;/48;5; indices THROUGH the supplied table in the SGR apply
 * path, end-to-end, and the default path stays byte-identical.
 *
 * The reviewer's capability target is candy-codeshot's 256-entry xterm table
 * (index 1 = #cd0000): under the opt-in the pen must carry that RGB as a
 * truecolour Color, not vterm's own indexed256(1). A missing slot falls back
 * to the indexed256 mapping — the table overrides where it speaks, never
 * erases a paint. Malformed index slots keep ignoring the whole form
 * regardless of the table.
 *
 * Two-way discrimination: dropping the lookup reddens the positive pins
 * (kind/value); leaking the table onto the default path reddens the negative
 * polarity (the bare 5-arg call must still paint indexed256(1)).
 *
 * Deterministic: zero sleeps, zero wall-clock, zero I/O.
 */
final class SgrIndexedPaletteResolutionTest extends TestCase
{
    /**
     * codeshot's AnsiParser spelling of index 1 (vterm's Theme calls the same
     * slot maroon 0x800000 — the three-way disagreement is why the table is
     * consumer-owned; see Palette).
     */
    private const MAROON_ONE = 0xcd0000;

    public function testForegroundIndexResolvesThroughConsumerPalette(): void
    {
        $pen = Sgr::applyParams([38, 5, 1], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, Palette::new([1 => self::MAROON_ONE]));

        self::assertNotNull($pen->foreground);
        self::assertSame(3, $pen->foreground->kind, 'a populated palette slot must paint truecolour, not vterm indexed256');
        self::assertSame(self::MAROON_ONE, $pen->foreground->value);
        self::assertSame(205, $pen->foreground->red());
        self::assertSame(0, $pen->foreground->green());
        self::assertSame(0, $pen->foreground->blue());
    }

    public function testBackgroundIndexResolvesThroughConsumerPalette(): void
    {
        $pen = Sgr::applyParams([48, 5, 1], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, Palette::new([1 => self::MAROON_ONE]));

        self::assertNotNull($pen->background);
        self::assertSame(3, $pen->background->kind);
        self::assertSame(self::MAROON_ONE, $pen->background->value);
    }

    public function testColonFormResolvesThroughConsumerPalette(): void
    {
        // `CSI 38:5:1 m` — one colon group, flattened with continuation flags.
        $pen = Sgr::applyParams(
            [38, 5, 1],
            Sgr::empty(),
            [true, true, false],
            MalformedPolicy::RepaintDefaults,
            false,
            Palette::new([1 => self::MAROON_ONE]),
        );

        self::assertNotNull($pen->foreground);
        self::assertSame(3, $pen->foreground->kind, 'the colon kind-5 arm shares the semicolon resolution');
        self::assertSame(self::MAROON_ONE, $pen->foreground->value);
    }

    public function testPaletteMissFallsBackToVtermIndexedMapping(): void
    {
        $pen = Sgr::applyParams([38, 5, 9], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, Palette::new([1 => self::MAROON_ONE]));

        self::assertNotNull($pen->foreground);
        self::assertSame(2, $pen->foreground->kind, 'a slot the table never spoke about keeps the indexed256 paint');
        self::assertSame(9, $pen->foreground->value);
    }

    public function testDefaultCallKeepsTheIndexedPathByteIdentical(): void
    {
        $bare = Sgr::applyParams([38, 5, 1]);
        $explicitNull = Sgr::applyParams([38, 5, 1], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, null);
        $resolved = Sgr::applyParams([38, 5, 1], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, Palette::new([1 => self::MAROON_ONE]));

        self::assertNotNull($bare->foreground);
        self::assertSame(2, $bare->foreground->kind, 'no opt-in, no change: the default paints vterm indexed256');
        self::assertSame(1, $bare->foreground->value);
        self::assertTrue($bare->foreground->equals(Color::indexed256(1)));
        self::assertTrue($bare->equals($explicitNull), 'an explicitly null palette is the same door as omitting it');
        self::assertFalse($bare->equals($resolved), 'the opted-in pen must differ from the default pen (opt-in actually bites)');
    }

    public function testMalformedIndexStillIgnoresTheWholeFormUnderAPalette(): void
    {
        $table = Palette::new([1 => self::MAROON_ONE]);

        $semicolon = Sgr::applyParams([38, 5, 999], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, $table);
        self::assertTrue($semicolon->equals(Sgr::empty()), 'an out-of-range index ignores the whole form regardless of the table');

        $colon = Sgr::applyParams([38, 5, 999], Sgr::empty(), [true, true, false], MalformedPolicy::RepaintDefaults, false, $table);
        self::assertTrue($colon->equals(Sgr::empty()), 'the colon arm keeps the same ignore-the-group rule');
    }

    public function testHandlerDoorResolvesThroughThePalette(): void
    {
        $pen = (new SgrHandler())->apply([38, 5, 1], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, Palette::new([1 => self::MAROON_ONE]));

        self::assertNotNull($pen->foreground);
        self::assertSame(3, $pen->foreground->kind, 'the handler forwards the palette door verbatim (end-to-end for direct walkers)');
        self::assertSame(self::MAROON_ONE, $pen->foreground->value);
    }

    public function testNeighbourArmsAreUntouchedByThePalette(): void
    {
        $table = Palette::new([1 => self::MAROON_ONE]);

        $basic = Sgr::applyParams([31], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, $table);
        self::assertNotNull($basic->foreground);
        self::assertSame(1, $basic->foreground->kind, 'SGR 31 stays the ANSI-16 arm — the table governs only ;5 forms');
        self::assertSame(1, $basic->foreground->value);

        $direct = Sgr::applyParams([38, 2, 10, 20, 30], Sgr::empty(), null, MalformedPolicy::RepaintDefaults, false, $table);
        self::assertNotNull($direct->foreground);
        self::assertSame(3, $direct->foreground->kind);
        self::assertSame((10 << 16) | (20 << 8) | 30, $direct->foreground->value, 'a direct truecolour spec never consults the table');
    }
}
