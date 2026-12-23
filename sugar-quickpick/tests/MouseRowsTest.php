<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\Sentinel;
use SugarCraft\QuickPick\FilteredItem;
use SugarCraft\QuickPick\Item;
use SugarCraft\QuickPick\QuickPick;

/**
 * P2-10 mouse row contract: the component publishes the row-zone ID
 * vocabulary (prefix + generation epoch + filtered ordinal) and resolves
 * host hit ids back to items and cursor moves. The view bytes stay sentinel-free by design:
 * sugar-core Width measures a lone sentinel as one cell but a full tag as
 * the id plus both sentinels (19 cells for the documented shape), so
 * inline zone markup would corrupt the composition grid (sugar-overlay
 * wraps zones at composition time instead — Veil::mark()/composite()).
 * These pins hold the contract and the sentinel absence.
 */
final class MouseRowsTest extends TestCase
{
    /**
     * Five rows so the filtered ordinal and the raw corpus ordinal differ
     * after narrowing — the whole point of pinning ids to filter results.
     *
     * @return list<Item>
     */
    private static function mouseCorpus(): array
    {
        return [
            new FilteredItem(0, 'grape'),
            new FilteredItem(1, 'apple pie'),
            new FilteredItem(2, 'grapefruit'),
            new FilteredItem(3, 'cherry'),
            new FilteredItem(4, 'grenade'),
        ];
    }

    public function testRowZoneIdCarriesThePublishedPrefix(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $this->assertSame('quickpick:row:0:0', $pick->rowZoneId(0));
        $this->assertSame('quickpick:row:0:7', $pick->rowZoneId(7));
    }

    public function testRowZoneIdRefusesANegativeIndex(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not be negative');
        $pick->rowZoneId(-1);
    }

    public function testABareZoneIdResolvesToTheFilteredItem(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $hit = $pick->itemAtRowZoneId($pick->rowZoneId(2));
        $this->assertInstanceOf(Item::class, $hit);
        $this->assertSame('grapefruit', $hit->value());
    }

    public function testASentinelWrappedOpeningTagResolvesToo(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());
        $wrapped = Sentinel::OPEN . $pick->rowZoneId(1) . Sentinel::CLOSE . 'apple pie';

        $hit = $pick->itemAtRowZoneId($wrapped);
        $this->assertInstanceOf(Item::class, $hit);
        $this->assertSame('apple pie', $hit->value());
    }

    public function testForeignAndMalformedIdsResolveToNull(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $this->assertNull($pick->itemAtRowZoneId('overlay:close:0'));
        // Generation-less ids (the pre-018 shape) are stale by definition.
        $this->assertNull($pick->itemAtRowZoneId('quickpick:row:2'));
        $this->assertNull($pick->itemAtRowZoneId('quickpick:row:'));
        $this->assertNull($pick->itemAtRowZoneId('quickpick:row:x'));
        $this->assertNull($pick->itemAtRowZoneId('quickpick:row:-1'));
        $this->assertNull($pick->itemAtRowZoneId('quickpick:row:1.5'));
        $this->assertNull($pick->itemAtRowZoneId(''));
        // Wrapped but never closed: malformed, answered null rather than parsed loose.
        $this->assertNull($pick->itemAtRowZoneId(Sentinel::OPEN . 'quickpick:row:0'));
    }

    public function testAStaleHitAfterNarrowingResolvesToNull(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());
        $row4 = $pick->rowZoneId(4);
        $narrowed = $pick->type('gr');
        $this->assertCount(3, $narrowed->items()); // grape, grapefruit, grenade

        // Row 4 existed in the unfiltered frame; the narrowed frame has no
        // such row, so a lagging click must be ignored, not clamped. The
        // epoch leg fails first (-018); the range check only backs it up.
        $this->assertNull($narrowed->itemAtRowZoneId($row4));
        $this->assertNotNull($narrowed->itemAtRowZoneId($narrowed->rowZoneId(2)));
    }

    public function testClickRowMovesTheCursorToTheFilteredOrdinal(): void
    {
        $pick = QuickPick::new(self::mouseCorpus())->type('gr');
        $clicked = $pick->clickRow(2);

        $this->assertSame(2, $clicked->cursor());
        $selected = $clicked->selected();
        $this->assertInstanceOf(Item::class, $selected);
        $this->assertSame($pick->items()[2]->value(), $selected->value());
    }

    public function testClickRowAcceptsBothEdgesOfTheCurrentFrame(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $this->assertSame(0, $pick->clickRow(0)->cursor());
        $this->assertSame(4, $pick->clickRow(4)->cursor());
    }

    public function testClickRowRefusesIndicesOutsideTheCurrentFrame(): void
    {
        $pick = QuickPick::new(self::mouseCorpus())->type('gr');

        try {
            $pick->clickRow(3);
            $this->fail('expected the one-past-last row to be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('3-row', $e->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $pick->clickRow(-1);
    }

    public function testClickRowLeavesTheOriginalCursorUntouched(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $pick->clickRow(3);

        $this->assertSame(0, $pick->cursor());
    }

    public function testTheViewCarriesNoSentinelBytesTheWidthMachineryCannotSee(): void
    {
        $pick = QuickPick::new(self::mouseCorpus())->show();
        $frame = $pick->view("background\ncontent");

        // The contract ships ids, not inline markup: a tag costs the id plus
        // both sentinels under Width::of (19 cells for the documented shape)
        // and would corrupt every row budget.
        $this->assertStringNotContainsString(Sentinel::OPEN, $frame);
        $this->assertStringNotContainsString(Sentinel::CLOSE, $frame);

        $clicked = $pick->clickRow(1);
        $this->assertStringNotContainsString(Sentinel::OPEN, $clicked->view("background\ncontent"));
        $this->assertStringNotContainsString(Sentinel::CLOSE, $clicked->view("background\ncontent"));
    }

    public function testAListSwapInvalidatesCapturedZoneIds(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());
        $captured = $pick->rowZoneId(1);

        // -018: a same-length replacement keeps ordinal 1 in range, but the
        // item painted under it is a different one — without the epoch leg a
        // lagging click would resolve to 'mango' where the user saw
        // 'apple pie'. Stale-by-SWAP now answers null, like every other
        // stale hit.
        $swapped = $pick->withItems([
            new FilteredItem(0, 'kiwi'),
            new FilteredItem(1, 'mango'),
            new FilteredItem(2, 'pear'),
            new FilteredItem(3, 'plum'),
            new FilteredItem(4, 'quince'),
        ]);

        $this->assertNull($swapped->itemAtRowZoneId($captured));

        // The current generation's own ids still resolve — to the NEW item
        // at the same ordinal.
        $fresh = $swapped->itemAtRowZoneId($swapped->rowZoneId(1));
        $this->assertInstanceOf(Item::class, $fresh);
        $this->assertSame('mango', $fresh->value());
    }

    public function testZoneIdsSurviveMutationsThatLeaveTheFilteredListAlone(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());
        $captured = $pick->rowZoneId(2);

        // -018 green arm: prompt, cursor and visibility moves never
        // re-derive the filtered list, so the generation — and a captured
        // id — stays live across them.
        $painted = $pick->withPrompt('? ')->cursorUp(1)->hide();

        $hit = $painted->itemAtRowZoneId($captured);
        $this->assertInstanceOf(Item::class, $hit);
        $this->assertSame('grapefruit', $hit->value());

        // show(preserve: true) is the documented pure visibility flip.
        $preserved = $pick->show(preserve: true);
        $this->assertNotNull($preserved->itemAtRowZoneId($captured));
    }

    public function testAnOrdinalBeyondPhpIntMaxResolvesToNull(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());
        // Derive the live epoch leg from a minted id so these pins exercise
        // the ordinal guard (-020), not the staleness check.
        $legs = \explode(':', \substr($pick->rowZoneId(0), \strlen(QuickPick::ROW_ZONE_PREFIX)));
        $epoch = $legs[0];

        // 20 digits — past PHP_INT_MAX, where the int cast would saturate.
        $this->assertNull($pick->itemAtRowZoneId(
            QuickPick::ROW_ZONE_PREFIX . $epoch . ':99999999999999999999'
        ));
        // The finding's verbatim pin (pre-epoch shape): junk answers null.
        $this->assertNull($pick->itemAtRowZoneId('quickpick:row:99999999999999999999'));
        // Exactly PHP_INT_MAX clears the guard and falls to the range check.
        $this->assertNull($pick->itemAtRowZoneId(
            QuickPick::ROW_ZONE_PREFIX . $epoch . ':' . \PHP_INT_MAX
        ));
    }
}
