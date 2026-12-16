<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Style;

/**
 * Pins for the MM06 fold door (finding sugar-cellbuffer-011):
 * `Style::applyingSgr(?Style $base, string $params)` is the total-function
 * seam over `fromSgr` — same decode, same throws, never null. The three
 * fleet decoder forks (toast/overlay/datepicker) are meant to route here;
 * these tests legislate the contract they will find.
 *
 * @covers \SugarCraft\CellBuffer\Style
 */
final class ApplyingSgrTest extends TestCase
{
    /**
     * Fold over a base keeps untouched slots: an attribute ON code rides
     * onto a palette pen without disturbing either channel's slot identity
     * or belt hex.
     */
    public function testFoldOverBaseKeepsUntouchedSlots(): void
    {
        $base = Style::fromSgr('31;44');
        self::assertNotNull($base);

        $folded = Style::applyingSgr($base, '1');

        $this->assertInstanceOf(Style::class, $folded);
        $this->assertSame(1, $folded->fgSlot());
        $this->assertSame(4, $folded->bgSlot());
        $this->assertSame($base->fg(), $folded->fg());
        $this->assertSame($base->bg(), $folded->bg());
        $this->assertTrue($folded->hasBold());
        $this->assertFalse($base->hasBold());
    }

    /** A slot set through the door records the slot plus its canonical belt. */
    public function testFoldRecordsSlotWithCanonicalBelt(): void
    {
        $folded = Style::applyingSgr(null, '38;5;9');

        $this->assertSame(9, $folded->fgSlot());
        $this->assertSame(Style::fromSgr('38;5;9')?->fg(), $folded->fg());
    }

    /**
     * The null-return disambiguation: a run carrying a reset term folds to
     * the DEFAULT PEN, not to the base — that is the "everything was reset"
     * reading fromSgr() spells as null.
     */
    public function testResetTermFoldsToDefaultPen(): void
    {
        $base = Style::fromSgr('31;44;1;4');
        self::assertNotNull($base);

        $folded = Style::applyingSgr($base, '0');

        $this->assertNull($folded->fg());
        $this->assertNull($folded->bg());
        $this->assertNull($folded->fgSlot());
        $this->assertNull($folded->bgSlot());
        $this->assertSame(0, $folded->attrs());
    }

    /**
     * The other null-return reading: an ignored code is a no-op fold and
     * leaves the base standing untouched (same value, per the fold law).
     */
    public function testNoOpFoldLeavesBaseStanding(): void
    {
        $base = Style::fromSgr('32;43');
        self::assertNotNull($base);

        $folded = Style::applyingSgr($base, '6');

        $this->assertTrue($base->equals($folded));
        $this->assertSame(2, $folded->fgSlot());
        $this->assertSame(3, $folded->bgSlot());
    }

    /** A no-op fold onto no pen at all answers the default pen, never null. */
    public function testNoOpFoldWithNullBaseYieldsDefaultPen(): void
    {
        $folded = Style::applyingSgr(null, '6');

        $this->assertInstanceOf(Style::class, $folded);
        $this->assertTrue(Style::new()->equals($folded));
    }

    /**
     * A fail-stopped truncated extended colour leaves the pen built so far:
     * with a base the base stands; from null the fold is the default pen.
     */
    public function testTruncatedExtendedColourFoldsFailSoftLikeFromSgr(): void
    {
        $base = Style::fromSgr('35');
        self::assertNotNull($base);

        $this->assertTrue($base->equals(Style::applyingSgr($base, '38;5')));
        $this->assertTrue(Style::new()->equals(Style::applyingSgr(null, '38;5')));
    }

    /** Unknown (malformed) parameters throw exactly like fromSgr does. */
    public function testMalformedParamsThrowLikeFromSgr(): void
    {
        $fromSgrMessage = null;
        try {
            Style::fromSgr('abc');
        } catch (\InvalidArgumentException $e) {
            $fromSgrMessage = $e->getMessage();
        }
        self::assertNotNull($fromSgrMessage, 'fromSgr must refuse a non-numeric parameter run');

        try {
            Style::applyingSgr(Style::bold(), 'abc');
            $this->fail('applyingSgr must throw the same InvalidArgumentException as fromSgr');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($fromSgrMessage, $e->getMessage());
        }
    }

    /**
     * Delegation pin: wherever fromSgr answers a Style, the door hands back
     * that identical fold — the door adds a return contract, never a second
     * decoder, so fromSgr's golden bytes cannot drift through it.
     *
     * @param string $params
     * @dataProvider foldAgreesWithFromSgrWheneverNonNull
     */
    public function testFoldAgreesWithFromSgr(string $params): void
    {
        $base = Style::fromSgr('32;43');
        self::assertNotNull($base);

        $expected = Style::fromSgr($params, $base);
        $folded = Style::applyingSgr($base, $params);

        if ($expected !== null) {
            // Value equality plus the emitted bytes: the door is the SAME
            // fold fromSgr builds, and the pin rides the byte surface the
            // acceptance names (golden bytes unmoved), not instance identity.
            $this->assertTrue($expected->equals($folded));
            $this->assertSame($expected->toAnsi(), $folded->toAnsi());
        } else {
            // Null fromSgr means reset-to-default or untouched base; the
            // door resolves it to a Style either way.
            $this->assertInstanceOf(Style::class, $folded);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foldAgreesWithFromSgrWheneverNonNull(): array
    {
        return [
            'bold on'            => ['1'],
            'reset then colour'  => ['0;31'],
            '256 fg'             => ['38;5;123'],
            'truecolor fg'       => ['38;2;10;20;30'],
            'mixed run'          => ['31;42;1;4'],
            'underline colour'   => ['58;5;7'],
            'clear fg'           => ['39'],
            'clear bg and ul'    => ['49;59'],
            'colon truecolor'    => ['38:2:1:200:100:50'],
            'bold on then off'   => ['1;22'],
            'italic strike bar'  => ['3;9;53;55'],
        ];
    }
}
