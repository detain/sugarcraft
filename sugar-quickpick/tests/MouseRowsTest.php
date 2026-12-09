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
 * vocabulary (prefix + filtered ordinal) and resolves host hit ids back
 * to items and cursor moves. The view bytes stay sentinel-free by design:
 * sugar-core Width counts a lone sentinel as eight cells, so inline zone
 * markup would corrupt the composition grid (sugar-overlay wraps zones at
 * composition time instead — Veil.php). These pins hold the contract and
 * the sentinel absence.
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

        $this->assertSame('quickpick:row:0', $pick->rowZoneId(0));
        $this->assertSame('quickpick:row:7', $pick->rowZoneId(7));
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

        $hit = $pick->itemAtRowZoneId('quickpick:row:2');
        $this->assertInstanceOf(Item::class, $hit);
        $this->assertSame('grapefruit', $hit->value());
    }

    public function testASentinelWrappedOpeningTagResolvesToo(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());
        $wrapped = Sentinel::OPEN . 'quickpick:row:1' . Sentinel::CLOSE . 'apple pie';

        $hit = $pick->itemAtRowZoneId($wrapped);
        $this->assertInstanceOf(Item::class, $hit);
        $this->assertSame('apple pie', $hit->value());
    }

    public function testForeignAndMalformedIdsResolveToNull(): void
    {
        $pick = QuickPick::new(self::mouseCorpus());

        $this->assertNull($pick->itemAtRowZoneId('overlay:close:0'));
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
        $narrowed = $pick->type('gr');
        $this->assertCount(3, $narrowed->items()); // grape, grapefruit, grenade

        // Row 4 existed in the unfiltered frame; the narrowed frame has no
        // such row, so a lagging click must be ignored, not clamped.
        $this->assertNull($narrowed->itemAtRowZoneId('quickpick:row:4'));
        $this->assertNotNull($narrowed->itemAtRowZoneId('quickpick:row:2'));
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

        // The contract ships ids, not inline markup: a lone sentinel costs
        // eight cells under Width::of and would corrupt every row budget.
        $this->assertStringNotContainsString(Sentinel::OPEN, $frame);
        $this->assertStringNotContainsString(Sentinel::CLOSE, $frame);

        $clicked = $pick->clickRow(1);
        $this->assertStringNotContainsString(Sentinel::OPEN, $clicked->view("background\ncontent"));
        $this->assertStringNotContainsString(Sentinel::CLOSE, $clicked->view("background\ncontent"));
    }
}
