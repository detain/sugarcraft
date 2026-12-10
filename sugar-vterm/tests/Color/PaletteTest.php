<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests\Color;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Vterm\Color\Palette;
use SugarCraft\Vterm\Theme;

/**
 * VT-PALETTE-1 (1): the consumer-owned indexed palette surface. The table
 * itself stays consumer data — these pins test the SHAPE (validation,
 * resolution doors, immutability), never a frozen palette's bytes.
 */
final class PaletteTest extends TestCase
{
    private static function sample(): Palette
    {
        return Palette::new([
            0 => 0x000000,
            1 => 0xCD0000, // codeshot's xterm-ish red, NOT vterm's maroon —
            // the 3-way table disagreement this VO exists to stay neutral about.
            197 => 0xFF005F,
            255 => 0xEEEEEE,
        ]);
    }

    public function testEntryRoundTripAndMisses(): void
    {
        $palette = self::sample();
        self::assertSame(0xCD0000, $palette->entry(1));
        self::assertSame(0xEEEEEE, $palette->entry(255));
        self::assertNull($palette->entry(2), 'unpopulated slot reads null, not black');
        self::assertNull($palette->entry(-1), 'below range reads null — no clamp inside the VO');
        self::assertNull($palette->entry(256), 'above range reads null');
        self::assertTrue($palette->has(1));
        self::assertTrue($palette->has(0), 'slot 0 holds 0x000000 — a populated ZERO is still present (isset over null-sentinel misses)');
        self::assertFalse($palette->has(2), 'unset slot');
        self::assertSame(4, $palette->size());
    }

    public function testStrictDoorResolvesTruecolorAndThrowsOnMisses(): void
    {
        $palette = self::sample();
        $color = $palette->color(1);
        self::assertTrue(Color::truecolor(0xCD, 0x00, 0x00)->equals($color));

        $this->expectException(\InvalidArgumentException::class);
        $palette->color(2);
    }

    public function testStrictDoorRejectsOutOfRange(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::sample()->color(999);
    }

    public function testSoftDoorIsNullOnEveryMiss(): void
    {
        $palette = self::sample();
        self::assertNotNull($palette->tryColor(197));
        self::assertTrue(Color::truecolor(0xFF, 0x00, 0x5F)->equals($palette->tryColor(197)));
        self::assertNull($palette->tryColor(2), 'unset slot');
        self::assertNull($palette->tryColor(-1), 'the -1 sentinel: compose the fallback at the call site');
        self::assertNull($palette->tryColor(999), 'out of range is IGNORED, never clamped');
    }

    public function testOutOfRangeFallbackIsCallerComposition(): void
    {
        // The two documented policies from the class docblock, proven live:
        $palette = self::sample();
        $black = $palette->tryColor(-1) ?? Color::truecolor(0, 0, 0);
        self::assertTrue(Color::truecolor(0, 0, 0)->equals($black), '-1→black as a compose, not a clamp');
        self::assertNull($palette->tryColor(999), 'ignore-the-form stays a miss');
    }

    public function testWithEntryIsImmutableAndOverwrites(): void
    {
        $base = self::sample();
        $updated = $base->withEntry(1, 0x800000);
        self::assertSame(0xCD0000, $base->entry(1), 'the original never moves');
        self::assertSame(0x800000, $updated->entry(1), 'the delta wins');
        self::assertSame(4, $updated->size(), 'overwrite does not grow the table');
        $grown = $base->withEntry(2, 0x00CD00);
        self::assertSame(5, $grown->size());
        self::assertFalse($base->has(2));
    }

    public function testWithEntriesMergesDeltaWinning(): void
    {
        $merged = self::sample()->withEntries([1 => 0x008000, 4 => 0x123456]);
        self::assertSame(0x008000, $merged->entry(1));
        self::assertSame(0x123456, $merged->entry(4));
        self::assertSame(0xCD0000, self::sample()->entry(1), 'merge returned a new palette');
    }

    /** @param array<int, int> $entries malformed VALUES, range-typed keys */
    #[DataProvider('badTableProvider')]
    public function testValidationFailsFastOnMalformedTables(array $entries): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Palette::new($entries);
    }

    /**
     * The malformed shapes are all index→RGB-typed tables whose VALUES break
     * the range contract — the fast-fail under test is the range door, not a
     * type door.
     *
     * @return array<string, array{array<int, int>}>
     */
    public static function badTableProvider(): array
    {
        return [
            'negative index' => [[-1 => 0x000000]],
            'index above 255' => [[256 => 0x000000]],
            'rgb above 24-bit' => [[0 => 0x1000000]],
            'negative rgb' => [[0 => -1]],
        ];
    }

    public function testWithEntryValidatesToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::sample()->withEntry(300, 0x000000);
    }

    public function testThemeBridgeWrapsTheSameEntriesAdditively(): void
    {
        $theme = new Theme();
        $palette = $theme->toPalette();
        self::assertSame(256, $palette->size(), 'the default theme carries every slot');
        self::assertSame(0x800000, $palette->entry(1), 'the bridge serves the THEME table verbatim — maroon, not codeshot red');
        self::assertSame(Theme::defaultPalette()[231], $palette->entry(231));
        self::assertSame(0xEEEEEE, $palette->entry(255), 'the theme ramp tops at 0xEEEEEE — the bridge does not "fix" it');

        // The bridge differs from Theme::color() exactly where the brief says
        // policy must be caller-visible: out of range is a MISS, not 0/black.
        self::assertSame(0, $theme->color(999), 'the legacy Theme door clamps to 0');
        self::assertNull($palette->entry(999));
        self::assertNull($palette->tryColor(999));

        $named = Theme::tokyoNight()->toPalette();
        self::assertSame(0xF7768E, $named->entry(1));
        $truthyZeroSlot = $named->withEntry(0, 0x15161E)->has(0);
        self::assertTrue($truthyZeroSlot, 'has() uses isset semantics — slot 0 of tokyoNight is a truthy lookup');
    }

    public function testBridgeSnapshotDoesNotFollowTheme(): void
    {
        $palette = (new Theme())->toPalette();
        $mutated = $palette->withEntry(1, 0xFF0000);
        self::assertSame(0x800000, (new Theme())->toPalette()->entry(1), 'a Palette never writes back through the bridge');
        self::assertSame(0xFF0000, $mutated->entry(1));
    }
}
