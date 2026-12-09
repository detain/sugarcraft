<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Sgr\Sgr;

/**
 * Truth table for omitted and out-of-range extended-colour parameters.
 *
 * The live rule, already documented in Sgr::extended()/extendedColon(), is
 * IGNORE-WHOLE-FORM: an extended-colour sequence whose index or triplet is
 * missing or invalid paints NOTHING, and the group's slots are consumed so
 * the leftovers cannot replay as independent SGRs. (Historic briefings
 * described a "clamp the missing slot to 255" fallback — no such path
 * exists in this pen; these tests pin the real semantics so a future
 * refactor cannot invent one silently.)
 *
 * @see \SugarCraft\Vterm\Sgr\Sgr::extended()
 * @see \SugarCraft\Vterm\Sgr\Sgr::extendedColon()
 */
final class SgrOmittedExtendedTest extends TestCase
{
    /** A distinctive pen to prove "unchanged" is a real claim. */
    private static function seed(): Sgr
    {
        return Sgr::applyParams([1, 4, 38, 5, 197], Sgr::empty());
    }

    public function testSemicolonFiveOmittedAtEndOfListPaintsNothing(): void
    {
        $pen = Sgr::applyParams([38, 5], self::seed());
        self::assertTrue($pen->equals(self::seed()));

        $pen = Sgr::applyParams([48, 5], self::seed());
        self::assertTrue($pen->equals(self::seed()));
    }

    public function testSemicolonFiveNegativeIndexPaintsNothing(): void
    {
        $pen = Sgr::applyParams([38, 5, -1], self::seed());
        self::assertTrue($pen->equals(self::seed()));

        $pen = Sgr::applyParams([48, 5, -1], self::seed());
        self::assertTrue($pen->equals(self::seed()));
    }

    public function testSemicolonFiveOutOfRangeIndexPaintsNothing(): void
    {
        $pen = Sgr::applyParams([38, 5, 999], self::seed());
        self::assertTrue($pen->equals(self::seed()));
    }

    public function testSemicolonFiveInvalidGroupIsConsumedNotReplayed(): void
    {
        // 999 must not leak: the walk consumes 38;5;999 wholesale, so only
        // the trailing 7 lands. A clamp-to-255 pen would paint index 255
        // here, and a replaying pen would treat 999 as its own SGR.
        $pen = Sgr::applyParams([38, 5, 999, 7], Sgr::empty());
        self::assertNull($pen->foreground);
        self::assertTrue($pen->reverse);
    }

    public function testSemicolonTwoIncompleteOrInvalidTripletPaintsNothing(): void
    {
        self::assertTrue(Sgr::applyParams([38, 2], self::seed())->equals(self::seed()));
        self::assertTrue(Sgr::applyParams([38, 2, 1, 2], self::seed())->equals(self::seed()));
        self::assertTrue(Sgr::applyParams([48, 2, 1], self::seed())->equals(self::seed()));
        // Out-of-range component: the whole 5-slot group is consumed, the
        // trailing 7 lands, and no partial colour is invented.
        $pen = Sgr::applyParams([38, 2, 300, 0, 0, 7], Sgr::empty());
        self::assertNull($pen->foreground);
        self::assertTrue($pen->reverse);
    }

    public function testUnknownExtendedKindConsumesTheMarkerPairOnly(): void
    {
        // Kind 7 is neither 5 nor 2: the walk eats `38;7` and replays the
        // rest as independent SGRs (bold, dim, italic land; no colour does).
        $pen = Sgr::applyParams([38, 7, 1, 2, 3], Sgr::empty());
        self::assertTrue($pen->bold);
        self::assertTrue($pen->dim);
        self::assertTrue($pen->italic);
        self::assertNull($pen->foreground);
    }

    public function testColonOmittedIndexIsConsumedWhole(): void
    {
        // `38:5` with no index inside the group: too short to resolve, the
        // colon arm consumes the group untouched (no semicolon replay).
        $pen = Sgr::applyParams([38, 5], self::seed(), [true, true]);
        self::assertTrue($pen->equals(self::seed()));
    }

    public function testColonInvalidTripletIsConsumedWhole(): void
    {
        // `38:2:1:2` — colon group of four, below the five-slot minimum.
        $pen = Sgr::applyParams([38, 2, 1, 2], self::seed(), [true, true, true, true]);
        self::assertTrue($pen->equals(self::seed()));
    }

    public function testColonNegativeComponentIsConsumedWithoutPainting(): void
    {
        // `38:2:-1:255:0` — the five-slot colon group reaches the triplet
        // offset, the -1 fails colourByte(), and the whole group is consumed
        // with the pen untouched: no partial colour, no leftover replay.
        $pen = Sgr::applyParams([38, 2, -1, 255, 0], Sgr::empty(), [true, true, true, true, true]);
        self::assertNull($pen->foreground);
    }

    public function testValidControlsPaintAsDocumented(): void
    {
        $pen = Sgr::applyParams([1, 38, 5, 30, 7], Sgr::empty());
        self::assertTrue($pen->bold);
        self::assertNotNull($pen->foreground);
        self::assertSame(2, $pen->foreground->kind);
        self::assertSame(30, $pen->foreground->value);
        self::assertTrue($pen->reverse);

        $pen = Sgr::applyParams([38, 5, 197], Sgr::empty(), [true, true, false]);
        self::assertNotNull($pen->foreground);
        self::assertSame(197, $pen->foreground->value);
    }

    public function testFiftyEightOmittedIndexKeepsPenColourNull(): void
    {
        $pen = Sgr::applyParams([58, 5], Sgr::empty());
        self::assertNull($pen->underlineColor);

        $pen = Sgr::applyParams([58, 5, 999, 7], Sgr::empty());
        self::assertNull($pen->underlineColor);
        self::assertTrue($pen->reverse);
    }
}
