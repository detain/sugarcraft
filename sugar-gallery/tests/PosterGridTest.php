<?php

declare(strict_types=1);

namespace SugarCraft\Gallery\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Width;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;
use SugarCraft\Gallery\SparseWindow;
use SugarCraft\Style\Layout;
use SugarCraft\Mouse\Zones\Manager as ZoneManager;

final class PosterGridTest extends TestCase
{
    protected function setUp(): void
    {
        // Hermetic (sg-S20 / sugar-gallery-008): the grid's empty notice and
        // the failed-cell body resolve through the T registry live, so pin
        // the assertion locale instead of inheriting the runner's or an
        // earlier test's — the house pattern of RailGuardTest.
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::reset();
    }

    /**
     * A standard grid: cardWidth 10, posterHeight 3 (→ cellHeight 5), spacing
     * 2/1, viewport 48×18 → 4 columns × 3 visible rows.
     */
    private function grid(int $total): PosterGrid
    {
        return PosterGrid::new(10, 3, 2, 1)->withViewport(48, 18)->withReset($total);
    }

    /** @param int[] $indices @return array<int, PosterCard> */
    private function cardsAt(array $indices): array
    {
        $items = [];
        foreach ($indices as $i) {
            $items[$i] = PosterCard::new((string) $i, 'Item ' . $i);
        }

        return $items;
    }

    public function testPositionStringIsTheOneCounterHome(): void
    {
        // sugar-gallery-045: the padded '(n/total)' readout was hand-built in
        // two places (grid print path + Rail header) where one drifts and the
        // docs' promise of a shared shape dies quietly.
        self::assertSame('  (3/12)', PosterGrid::positionString(3, 12));
        self::assertSame(
            PosterGrid::positionString(3, 12),
            $this->grid(12)->moveTo(2)->positionText(),
            'positionText() delegates byte-identically',
        );
    }

    public function testAccessorsReportTheClampedGeometry(): void
    {
        // sugar-gallery-006: new() clamps cardWidth to 4 and posterHeight to 1
        // but the effective values were undiscoverable — hosts re-derived the
        // construction law by hand to size a surrounding frame.
        $g = PosterGrid::new(2, 0, -5, -7);

        self::assertSame(4, $g->cardWidth(), 'the floor is what the grid actually paints with');
        self::assertSame(1, $g->posterHeight());
        self::assertSame(0, $g->hSpacing());
        self::assertSame(0, $g->vSpacing());
        self::assertSame(3, $g->cellHeight(), 'poster 1 + title + reserved progress row');
    }

    public function testWithCardSizeRidesItemsAndReEntersCursorThroughSynced(): void
    {
        // sugar-gallery-011: resizing meant rebuilding the grid and
        // re-splicing every cached card. Now it is one carrier.
        $g = $this->grid(50)->withItems($this->cardsAt([0, 1, 2]))->moveTo(7);
        $r = $g->withCardSize(12, 5, 3, 2);

        self::assertSame([12, 5, 3, 2], [$r->cardWidth(), $r->posterHeight(), $r->hSpacing(), $r->vSpacing()]);
        self::assertSame(50, $r->total());
        self::assertSame('Item 1', $r->item(1)?->title, 'loaded cards ride unchanged');
        self::assertSame(7, $r->cursorIndex(), 'a still-valid cursor does not move');
        self::assertSame(10, $g->cardWidth(), 'the original keeps its geometry (immutable)');

        // Clamps apply here too — withCardSize is a second ingress, not a
        // back door around the construction floors.
        $clamped = $g->withCardSize(1, -3);
        self::assertSame([4, 1, 2, 1], [$clamped->cardWidth(), $clamped->posterHeight(), $clamped->hSpacing(), $clamped->vSpacing()], 'null spacings keep the current gutters');
    }

    public function testWithCardSizeRendersByteIdenticalToEquivalentConstruction(): void
    {
        // Acceptance law: resize is not a second layout path.
        $direct = PosterGrid::new(12, 5, 3, 2)->withViewport(64, 30)->withItems($this->cardsAt([0, 1, 2, 3]))->withTotal(4);
        $resized = PosterGrid::new(7, 2, 1, 0)->withViewport(64, 30)->withItems($this->cardsAt([0, 1, 2, 3]))->withTotal(4)->withCardSize(12, 5, 3, 2);

        self::assertSame($direct->render(), $resized->render());
    }

    public function testGeometry(): void
    {
        $g = $this->grid(50);

        self::assertSame(4, $g->columns());
        self::assertSame(3, $g->visibleRows());
        self::assertSame(5, $g->cellHeight());
        self::assertSame(13, $g->totalRows(), 'ceil(50/4) = 13');
        self::assertSame(50, $g->total());
    }

    public function testNavVerbsSaturateAtSentinelSizedTotals(): void
    {
        // sugar-gallery-034, QA's exact chain: a host that seeds
        // reset(PHP_INT_MAX) for an unknown-length remote used to hit
        // cursor + page-size overflowing int → float inside pageDown(), and
        // synced()'s int parameter TypeErrored on the way in.
        $sentinel = $this->grid(0)->withReset(PHP_INT_MAX)->moveTo(PHP_INT_MAX - 1);
        self::assertSame(PHP_INT_MAX - 1, $sentinel->cursorIndex());

        $paged = $sentinel->pageDown();
        self::assertSame(PHP_INT_MAX - 1, $paged->cursorIndex(), 'clamped at the last index — no float, no TypeError');
        self::assertSame($paged, $paged->pageDown(), 'repeating the verb is an identity no-op');

        self::assertSame(PHP_INT_MAX - 1, $paged->right()->cursorIndex(), 'right() saturates too');
        self::assertSame($paged, $paged->down(), 'down() at the sentinel stays identity');

        // Normal totals keep their old windowing through the shared helper.
        $g = $this->grid(50);
        self::assertSame(12, $g->moveTo(0)->pageDown()->cursorIndex(), '4 cols * 3 rows steps a full page');
        self::assertSame(49, $g->moveTo(44)->pageDown()->cursorIndex(), 'the last partial page lands exactly on the last index');
    }

    public function testVisibleRangeStaysIntAtSentinelSizedTotals(): void
    {
        // sugar-gallery-001: the documented withReset(PHP_INT_MAX) pattern made
        // visibleRange() leak a float $end — ($lastRow + 1) * $cols overflowed
        // int at the ceiling — and that float tripped the int-pair guards in
        // both withoutItemsOutside() and SparseWindow::fromPair() on every
        // pagesToFetch cycle.
        $g = $this->grid(0)->withReset(PHP_INT_MAX)->moveTo(PHP_INT_MAX - 1);

        $range = $g->visibleRange();

        self::assertIsInt($range[0], 'the window start stays an int at the ceiling total');
        self::assertIsInt($range[1], 'the window end stays an int at the ceiling total');
        self::assertSame(PHP_INT_MAX - 1, $range[1], 'the end saturates on the last index');

        $window = SparseWindow::fromPair($range);
        self::assertNotNull($window, 'the pair feeds the window seam without a type error');

        self::assertSame($g, $g->withoutItemsOutside($range), 'and the int-pair gate in withoutItemsOutside()');
    }

    public function testEmptyGrid(): void
    {
        $g = $this->grid(0);

        self::assertTrue($g->isEmpty());
        self::assertSame(0, $g->totalRows());
        self::assertSame('', $g->render());
        self::assertSame([0, -1], $g->visibleRange());
        // Navigation is a safe no-op on an empty grid.
        self::assertSame($g, $g->right());
        self::assertSame($g, $g->down());
        self::assertSame($g, $g->end());
    }

    public function testResetReturnsToTop(): void
    {
        $g = $this->grid(50)->moveTo(40);
        self::assertGreaterThan(0, $g->scrollRow());

        $g = $g->withReset(20);
        self::assertSame(20, $g->total());
        self::assertSame(0, $g->cursorIndex());
        self::assertSame(0, $g->scrollRow());
        self::assertSame(0, $g->loadedCount());
    }

    public function testHorizontalNavigationClamps(): void
    {
        $g = $this->grid(50);

        self::assertSame($g, $g->left(), 'left at index 0 is a no-op');
        $g = $g->right()->right()->right();
        self::assertSame(3, $g->cursorIndex());

        $end = $this->grid(50)->end();
        self::assertSame(49, $end->cursorIndex());
        self::assertSame($end, $end->right(), 'right at the last item is a no-op');
    }

    public function testVerticalNavigation(): void
    {
        $g = $this->grid(50);

        self::assertSame($g, $g->up(), 'up in the top row is a no-op');

        $g = $g->down(); // 0 → 4 (one full row)
        self::assertSame(4, $g->cursorIndex());
        $g = $g->up();   // 4 → 0
        self::assertSame(0, $g->cursorIndex());
    }

    public function testDownStepsOntoLastItemOfAPartialRow(): void
    {
        // total 10, 4 cols → rows [0-3][4-7][8-9].
        $g = $this->grid(10)->moveTo(6); // row 1, col 2
        $g = $g->down();
        self::assertSame(9, $g->cursorIndex(), 'no full row below → jump to the last item');

        self::assertSame($g, $g->down(), 'already on the last row → no-op');
    }

    public function testScrollFollowsCursorDownAndUp(): void
    {
        $g = $this->grid(50); // visibleRows 3, scroll 0
        $g = $g->down()->down()->down(); // 0→4→8→12 (row 3)
        self::assertSame(12, $g->cursorIndex());
        self::assertSame(1, $g->scrollRow(), 'row 3 pushed the viewport down by one');

        $g = $g->up()->up()->up(); // back to row 0
        self::assertSame(0, $g->cursorIndex());
        self::assertSame(0, $g->scrollRow(), 'viewport scrolled back to the top');
    }

    public function testEndAndHomeScroll(): void
    {
        $g = $this->grid(50)->end();
        self::assertSame(49, $g->cursorIndex());
        self::assertSame(10, $g->scrollRow(), 'max scroll = totalRows(13) - visibleRows(3)');

        $g = $g->home();
        self::assertSame(0, $g->cursorIndex());
        self::assertSame(0, $g->scrollRow());
    }

    public function testPageDownAndPageUp(): void
    {
        $g = $this->grid(50);
        $g = $g->pageDown(); // + columns*visibleRows = +12
        self::assertSame(12, $g->cursorIndex());

        $g = $g->pageUp();
        self::assertSame(0, $g->cursorIndex());

        // page down past the end clamps to the last item.
        $g = $this->grid(50)->pageDown()->pageDown()->pageDown()->pageDown()->pageDown();
        self::assertSame(49, $g->cursorIndex());
    }

    public function testMoveToJumpsAndScrolls(): void
    {
        $g = $this->grid(50)->moveTo(26); // row 6
        self::assertSame(26, $g->cursorIndex());
        self::assertSame(4, $g->scrollRow(), 'row 6 with 3 visible rows → scroll 6-3+1 = 4');

        // Out-of-range jumps clamp.
        self::assertSame(49, $g->moveTo(999)->cursorIndex());
        self::assertSame(0, $g->moveTo(-5)->cursorIndex());
    }

    public function testVisibleRange(): void
    {
        $g = $this->grid(50);
        self::assertSame([0, 11], $g->visibleRange(), 'rows 0-2 × 4 cols = indices 0-11');

        self::assertSame([0, 15], $g->visibleRange(1), 'one overscan row adds 4 more');

        $g = $g->end();
        self::assertSame([40, 49], $g->visibleRange(), 'clamped to total at the bottom');
    }

    public function testVisibleRangeClampsOverscanAtTop(): void
    {
        $g = $this->grid(50);
        // Overscan above row 0 cannot go negative.
        self::assertSame(0, $g->visibleRange(5)[0]);
    }

    public function testVisibleWindowIsTheTypedSpellingOfVisibleRange(): void
    {
        // sugar-gallery-022: the VO seam must say exactly what the canonical
        // raw pair says, in every state including overscan and the empty grid.
        $g = $this->grid(50);

        self::assertEquals(
            SparseWindow::fromPair($g->visibleRange()),
            $g->visibleWindow(),
            'visibleWindow() equals fromPair(...visibleRange())',
        );
        self::assertSame($g->visibleRange(), $g->visibleWindow()->toPair(), 'the pair round-trip is identical');

        $scrolled = $g->end();
        self::assertSame($scrolled->visibleRange(1), $scrolled->visibleWindow(1)->toPair(), 'overscan rides the typed seam');

        self::assertSame([0, -1], $this->grid(0)->visibleWindow()->toPair(), 'an empty grid answers the empty window');
    }

    public function testVisibleWindowFeedsWidenWithoutHandDestructuring(): void
    {
        // The seam the VO exists to protect: a host holding the grid's window
        // widens it directly — pair spelling and VO spelling answer the same.
        $g = $this->grid(50);

        self::assertSame(
            $g->visibleWindow()->widen(4)->toPair(),
            SparseWindow::new(0, 0)->widen(4, $g->visibleRange())->toPair(),
            'the raw pair and the VO widen identically at the grid seam',
        );
    }

    public function testWithItemsSplicesAtAbsoluteIndex(): void
    {
        $g = $this->grid(50)->withItems($this->cardsAt([20, 21, 22]));

        self::assertSame(3, $g->loadedCount());
        self::assertSame('20', $g->item(20)?->id);
        self::assertNull($g->item(0), 'untouched indices stay empty');
        self::assertSame(50, $g->total(), 'splicing does not change the total');
    }

    public function testWithItemsMergesPages(): void
    {
        $g = $this->grid(50)
            ->withItems($this->cardsAt([0, 1]))
            ->withItems($this->cardsAt([10, 11]));

        self::assertSame(4, $g->loadedCount());
        self::assertNotNull($g->item(1));
        self::assertNotNull($g->item(10));
    }

    public function testWithItemAndCursorCard(): void
    {
        $g = $this->grid(50)->withItem(0, PosterCard::new('0', 'First'));
        self::assertSame('First', $g->cursorCard()?->title);
        self::assertSame($g, $g->withItem(-1, PosterCard::new('x', 'bad')), 'negative index ignored');
    }

    public function testWithTotalClampsCursor(): void
    {
        $g = $this->grid(50)->end(); // cursor 49
        $g = $g->withTotal(20);

        self::assertSame(20, $g->total());
        self::assertSame(19, $g->cursorIndex(), 'cursor clamped into the smaller set');
    }

    public function testWithViewportReclampsScroll(): void
    {
        $g = $this->grid(50)->end(); // scroll 10 with 3 visible rows
        // Grow the viewport so more rows fit → scroll must shrink.
        $g = $g->withViewport(48, 60); // visibleRows = (60+1)/6 = 10
        self::assertSame(10, $g->visibleRows());
        self::assertSame(3, $g->scrollRow(), 'max scroll = 13 - 10 = 3');
    }

    public function testRenderSkeletonForMissingItems(): void
    {
        $out = $this->grid(8)->render();

        self::assertStringContainsString('░', $out, 'unloaded cells render as skeletons');
    }

    public function testRenderShowsFocusedCardOnlyWhenFocused(): void
    {
        $g = $this->grid(4)->withItems($this->cardsAt([0, 1, 2, 3]));

        self::assertStringContainsString('▸', $g->render(true));
        self::assertStringNotContainsString('▸', $g->render(false), 'an unfocused grid draws no cursor');
        self::assertStringContainsString('Item 0', $g->render(true));
    }

    public function testRenderHeightMatchesVisibleRows(): void
    {
        // 3 visible rows × cellHeight 5 + 2 vertical gaps = 17.
        self::assertSame(17, Layout::height($this->grid(50)->render()));

        // Only two rows of content (total 6, 4 cols) → 5 + 1 + 5 = 11.
        self::assertSame(11, Layout::height($this->grid(6)->render()));
    }

    public function testRenderMarksZonesForMouseHitTesting(): void
    {
        $zones = ZoneManager::newGlobal();
        $rendered = $this->grid(8)->render(true, $zones);
        $zones->scan($rendered);

        self::assertNotNull($zones->get('cell:0'), 'each cell is a hit-testable zone');
        self::assertNotNull($zones->get('cell:5'));
    }

    public function testPopulatedGridIsNotEmptyAndCursorCardIsNullUntilLoaded(): void
    {
        $g = $this->grid(50);
        self::assertFalse($g->isEmpty());
        self::assertNull($g->cursorCard(), 'no page loaded yet');
        self::assertNotNull($g->withItem(0, PosterCard::new('0', 'First'))->cursorCard());
    }

    public function testCursorRowTracksTheCursor(): void
    {
        $g = $this->grid(50);
        self::assertSame(0, $g->cursorRow());
        self::assertSame(6, $g->moveTo(26)->cursorRow(), 'index 26 / 4 cols = row 6');
    }

    public function testWithItemsSkipsNegativeKeys(): void
    {
        $g = $this->grid(50)->withItems([-1 => PosterCard::new('x', 'bad'), 2 => PosterCard::new('2', 'ok')]);

        self::assertSame(1, $g->loadedCount());
        self::assertNotNull($g->item(2));
    }

    public function testSharedGuardListLegIsOptInAtTheSparseDoor(): void
    {
        // sg-S03 (sugar-gallery-006 + -020): ONE implementation tree-wide,
        // homed on PosterCard; the grid's sparse splice door documents
        // gapped absolute-index maps, so it must keep accepting them
        // (default leg only) while a list door refuses them.
        $list = [PosterCard::new('0', 'A'), PosterCard::new('1', 'B')];
        self::assertSame($list, PosterCard::assertCardList('guard', $list, requireList: true));

        $gapped = [0 => PosterCard::new('0', 'A'), 2 => PosterCard::new('2', 'C')];
        self::assertSame($gapped, PosterCard::assertCardList('guard', $gapped));
        $g = $this->grid(50)->withItems($gapped);
        self::assertSame(2, $g->loadedCount());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('guard() expects a list of');
        PosterCard::assertCardList('guard', $gapped, requireList: true);
    }

    public function testOversizedPosterIsBoxedSoColumnsStayAligned(): void
    {
        // A poster line far wider than the 10-cell card must not inflate its
        // column: box() clips every line to cardWidth so all rows match width.
        $wide = (PosterCard::new('0', 'Wide'))->withPoster(str_repeat('X', 40));
        $rendered = $this->grid(4)->withItems([0 => $wide])->render(true);

        $widths = array_map(static fn (string $l): int => Layout::width($l), explode("\n", $rendered));
        self::assertCount(1, array_unique($widths), 'every grid row is the same width despite the oversized poster');
    }

    public function testImmutabilityNoOpReturnsSameInstance(): void
    {
        $g = $this->grid(50);
        $moved = $g->right();

        self::assertNotSame($g, $moved);
        self::assertSame(0, $g->cursorIndex(), 'the original grid is unchanged');
    }

    public function testWithoutItemsOutsideEvictsCardsOutsideTheWindow(): void
    {
        $g = $this->grid(50)->withItems($this->cardsAt([0, 5, 20, 21, 22, 45]));
        self::assertSame(6, $g->loadedCount());

        $pruned = $g->withoutItemsOutside([20, 22]);

        self::assertSame(3, $pruned->loadedCount(), 'only the in-window cards survive');
        self::assertNotNull($pruned->item(20));
        self::assertNotNull($pruned->item(22));
        self::assertNull($pruned->item(5), 'a card below the window is evicted');
        self::assertNull($pruned->item(45), 'a card above the window is evicted');

        // Memory-bound eviction is immutable: the receiver keeps every card.
        self::assertSame(6, $g->loadedCount(), 'the original grid is untouched');
        self::assertNotNull($g->item(45));
    }

    public function testWithoutItemsOutsideIsANoOpWhenWindowCoversAll(): void
    {
        $g = $this->grid(50)->withItems($this->cardsAt([10, 11, 12]));

        self::assertSame($g, $g->withoutItemsOutside([0, 49]), 'a covering window → identity no-op');
        self::assertSame($g, $g->withoutItemsOutside([10, 12]), 'the exact window → identity no-op');
    }

    public function testWithoutItemsOutsideEmptyWindowDropsEverything(): void
    {
        $g = $this->grid(50)->withItems($this->cardsAt([1, 2, 3]));

        // visibleRange() returns [0, -1] for an empty grid; passing that (or any
        // empty [a,b] with b < a) evicts all cached cards.
        self::assertSame(0, $g->withoutItemsOutside([0, -1])->loadedCount());
    }

    public function testNeedsFetchDedupsAgainstTheLastLoadedRange(): void
    {
        $g = $this->grid(50); // visibleRange() == [0, 11]

        self::assertTrue($g->needsFetch(null), 'nothing fetched yet → fetch');
        self::assertTrue($g->needsFetch([0, 5]), 'partial coverage → fetch');
        self::assertFalse($g->needsFetch([0, 11]), 'exact coverage → skip');
        self::assertFalse($g->needsFetch([0, 20]), 'superset coverage → skip');

        // Moving to a window the old fetch does not cover needs a fresh fetch.
        $scrolled = $g->end(); // visibleRange() == [40, 49]
        self::assertTrue($scrolled->needsFetch([0, 11]), 'cursor moved past the loaded window → fetch');
    }

    public function testNeedsFetchHonoursOverscanWhenMeasuringCoverage(): void
    {
        $g = $this->grid(50); // visibleRange(1) == [0, 15]

        self::assertTrue($g->needsFetch([0, 11], 1), 'overscan enlarges the window past the loaded range → fetch');
        self::assertFalse($g->needsFetch([0, 15], 1), 'range covers the overscanned window → skip');
    }

    public function testNeedsFetchIsFalseOnAnEmptyGrid(): void
    {
        self::assertFalse($this->grid(0)->needsFetch(null), 'an empty grid has nothing to fetch');
    }

    public function testBoxCacheClearsAndRendersByteIdentical(): void
    {
        // An oversized poster forces box() to do real per-line width work.
        $wide = (PosterCard::new('0', 'Wide'))->withPoster(str_repeat('X', 40));
        $g = $this->grid(4)->withItems([0 => $wide]);

        PosterGrid::clearBoxCache();
        $a = $g->render(true);
        self::assertGreaterThan(0, PosterGrid::clearBoxCache(), 'rendering populated the box memo');

        // Re-render from a cold cache: bytes must match the cached render exactly.
        $b = $g->render(true);
        self::assertSame($a, $b, 'cached and cold-computed boxes are byte-identical');

        self::assertGreaterThan(0, PosterGrid::clearBoxCache());
        self::assertSame(0, PosterGrid::clearBoxCache(), 'a second clear finds an empty memo');
    }

    public function testNewClampsGeometryToMinimums(): void
    {
        // -029: the clamps are asserted through the PUBLIC surface the
        // consumer reads, not reflection into the fields behind it — if a
        // future shape renames storage but breaks cardWidth()/cellHeight()
        // the promise, the pin must still go red.
        $g = PosterGrid::new(1, 0, -5, -3);

        self::assertSame(4, $g->cardWidth(), 'cardWidth floored at 4');
        self::assertSame(1, $g->posterHeight(), 'posterHeight floored at 1');
        self::assertSame(3, $g->cellHeight(), 'title + poster + position rows');
        self::assertGreaterThanOrEqual(1, $g->columns(), 'a sub-cell viewport still promises one column');

        // And the painted rows honour the clamped geometry: five 4-wide
        // cards at zero spacing fill the 20-cell viewport, nothing wider.
        $painted = $g
            ->withViewport(20, 8)
            ->withItems([0 => PosterCard::new('a', 'A')])
            ->withTotal(1)
            ->render(false);
        $widths = array_map(static fn (string $l): int => Width::string($l), explode("\n", $painted));
        self::assertSame(20, max($widths), 'the widest row fills the clamped grid');
        foreach ($widths as $w) {
            self::assertLessThanOrEqual(20, $w, 'no row overflows the viewport');
        }
    }

    public function testClearBoxCacheOnEmptyCacheReturnsZero(): void
    {
        PosterGrid::clearBoxCache(); // ensure clean state
        self::assertSame(0, PosterGrid::clearBoxCache(), 'clearing an empty cache returns 0');
    }

    public function testWithItemsReplacesExistingCardAtSameIndex(): void
    {
        $g = $this->grid(10)->withItem(5, PosterCard::new('5', 'Original'));
        self::assertSame('Original', $g->item(5)?->title);

        // Replacing at the same index
        $g = $g->withItem(5, PosterCard::new('5', 'Replacement'));
        self::assertSame('Replacement', $g->item(5)?->title);
        self::assertSame(1, $g->loadedCount(), 'count unchanged since we replaced');
    }

    // ---- visibleCards() / indicesNeedingPoster() --------------------------

    public function testPendingHelpersAreEmptyOnAnEmptyGrid(): void
    {
        $g = $this->grid(0);

        self::assertSame([], $g->visibleCards());
        self::assertSame([], $g->indicesNeedingPoster());
        self::assertSame([], $g->visibleCards(4), 'overscan cannot widen a window that has no items');
    }

    public function testVisibleCardsReturnsLoadedCardsAtTheirAbsoluteIndices(): void
    {
        // 4 cols × 3 visible rows → the window is [0, 11]; nothing outside it.
        $g = $this->grid(50)->withItems([
            0 => PosterCard::new('0', 'Zero'),
            3 => PosterCard::new('3', 'Three')->withPoster('ansi'),
            11 => PosterCard::new('11', 'Eleven'),
            12 => PosterCard::new('12', 'Twelve — just past the window'),
        ]);

        self::assertSame([0, 3, 11], array_keys($g->visibleCards()), 'ascending, and only what the window covers');
        self::assertSame([0, 3, 11, 12], array_keys($g->visibleCards(1)), 'one overscan row reaches index 12');
    }

    public function testIndicesNeedingPosterSkipsSkeletonsAndFilledCells(): void
    {
        $g = $this->grid(50)->withItems([
            0 => PosterCard::new('0', 'No url'),
            // A card that names an empty url is not fetchable either — the default
            // predicate's other branch.
            9 => PosterCard::new('9', 'Blank url', ''),
            1 => PosterCard::new('1', 'Url, no art', 'https://cdn/1.png'),
            2 => PosterCard::new('2', 'Art already inlined', 'https://cdn/2.png')->withPoster('ansi'),
            3 => PosterCard::new('3', 'Art as an overlay', 'https://cdn/3.png')->withImage('bytes', 7),
            // An overlay blob with no id paints no marker, so it is not a fill: the
            // owner has to be able to re-queue it or the cell stays a skeleton forever.
            4 => PosterCard::new('4', 'Overlay, no id', 'https://cdn/4.png', posterImage: 'bytes'),
        ]);

        // 0 has no source to fetch from; 2 and 3 are filled (hasPoster() spans both
        // fill modes); only 1 and 4 are pending — 4 because an overlay with no id
        // paints nothing, so the window must offer it again rather than park a
        // permanent skeleton. Index 9 is loaded but names no URL, and indices
        // 5..8/10..11 are absent from the sparse map — skeletons either way.
        self::assertSame([1, 4], $g->indicesNeedingPoster());
        self::assertFalse($g->item(4)->hasPoster());
    }

    public function testPendingHelpersNeverMutateTheGrid(): void
    {
        $g = $this->grid(50)->withItem(1, PosterCard::new('1', 'Pending', 'https://cdn/1.png'));

        $g->visibleCards();
        $g->indicesNeedingPoster(2);

        self::assertSame(1, $g->loadedCount());
        self::assertSame(0, $g->cursorIndex(), 'read-only queries cannot move the cursor');
        self::assertSame(0, $g->scrollRow());
    }

    public function testEvictionMakesCellsPendingAgainAfterRefetch(): void
    {
        $loaded = $this->grid(50)->withItems([
            0 => PosterCard::new('0', 'Zero', 'https://cdn/0.png')->withPoster('ansi'),
            1 => PosterCard::new('1', 'One', 'https://cdn/1.png'),
        ]);
        self::assertSame([1], $loaded->indicesNeedingPoster());

        // Pruning to an empty window drops the map; the indices are then skeleton
        // cells (absent from the pending list) until the owner re-fetches them.
        $evicted = $loaded->withoutItemsOutside([0, -1]);
        self::assertSame(0, $evicted->loadedCount());
        self::assertSame([], $evicted->indicesNeedingPoster());

        $refetched = $evicted->withItems([0 => PosterCard::new('0', 'Zero', 'https://cdn/0.png')]);
        self::assertSame([0], $refetched->indicesNeedingPoster(), 'the poster was evicted with the card, so it is pending again');
    }

    public function testAnEmptyGridRendersNothing(): void
    {
        // Documented law (docs-review-1023 m4): total() === 0 paints NO
        // skeleton frame — render() returns '' and the owner draws its own
        // empty-state.
        $g = PosterGrid::new(16, 9)->withViewport(80, 24);
        self::assertSame('', $g->render());
        self::assertSame('', $g->withReset(0)->render(focused: true, zones: null));
    }

    public function testRightAndLeftWalkByCellAcrossRowBoundaries(): void
    {
        // The README edge truth (docs-review-1017 m1): ← → move by ONE CELL
        // and therefore wrap onto the next/previous row at the row edges —
        // they are index steps, not within-row clamps.
        $g = PosterGrid::new(10, 4, 0, 0)->withViewport(20, 24)->withReset(4);
        self::assertSame(2, $g->columns());

        $walk = [];
        foreach ([1, 1, 1] as $i) {
            $g = $g->right();
            $walk[] = $g->cursorIndex();
        }
        self::assertSame([1, 2, 3], $walk, 'right() steps the index, crossing rows');

        $g = $g->right();
        self::assertSame(3, $g->cursorIndex(), 'right() clamps at the last item');

        $back = [];
        foreach ([1, 1, 1] as $i) {
            $g = $g->left();
            $back[] = $g->cursorIndex();
        }
        self::assertSame([2, 1, 0], $back);

        $g = $g->left();
        self::assertSame(0, $g->cursorIndex(), 'left() clamps at the first item');
    }

    public function testCardsWithSameGeometryAndDifferentArtNeverShareABoxedFrame(): void
    {
        // SG-S15 (sugar-gallery-047): the box memo keys on the CARD's render
        // identity, not geometry alone — replace the content key with a
        // constant (or drop the poster hash from it) and cell one comes back
        // wearing cell zero's art. Both posters fit the same 10×1 area; only
        // the marker letter differs.
        $blockArt = static fn (string $mark): string => $mark . str_repeat("\e[48;2;10;20;30m█\e[0m", 30);
        $a = (PosterCard::new('0', 'one'))->withPoster($blockArt('Q'));
        $b = (PosterCard::new('1', 'two'))->withPoster($blockArt('Z'));
        $g = PosterGrid::new(10, 1, 2, 0)->withViewport(30, 10)->withReset(2)->withItems([0 => $a, 1 => $b]);

        PosterGrid::clearBoxCache();
        $frame = $g->render(true);

        self::assertSame(1, substr_count($frame, 'Q'), 'the first cell carries its own art');
        self::assertSame(1, substr_count($frame, 'Z'), 'the second cell is not a cached copy of the first');
    }

    public function testTheSentinelSweepRidesTheCachedBox(): void
    {
        // SG-S15: the forged-sentinel sweep runs once, inside box()'s miss
        // path — the cached frame is the swept-and-fitted boundary. A sweep
        // dropped anywhere on this route leaves U+E000 in a frame; storing the
        // raw block before sweeping shows up on the second render.
        $card = (PosterCard::new('0', "Forg\u{E000}ed"))->withPoster(str_repeat('█', 6));
        $g = $this->grid(1)->withItems([0 => $card]);
        PosterGrid::clearBoxCache();

        $first = $g->render(true);
        $second = $g->render(true);

        self::assertStringNotContainsString("\u{E000}", $first, 'the miss path sweeps before fitting');
        self::assertStringNotContainsString("\u{E000}", $second, 'the hit path returns swept bytes');
        self::assertSame($first, $second, 'a steady frame re-emits the cached box verbatim');
    }

    public function testAFailedCellStaysLocaleLiveThroughTheGridPath(): void
    {
        // SG-S15: renderMemoKey() answers null for a failed card BECAUSE its
        // notice resolves through Lang at draw time; the box memo then falls
        // back to the length+hash guard, so a locale flip between frames must
        // still reach the screen. Content-key failed cards to "save a hash"
        // and the German row never arrives.
        // cardWidth 24: both notices must survive the title-row budget whole
        // (the default helper's 10-cell grid would truncate them before the
        // sweep question ever arises).
        $g = PosterGrid::new(24, 1, 0, 0)->withViewport(40, 10)->withReset(1)->withItems([0 => (PosterCard::new('0', 'X'))->withFailed()]);
        PosterGrid::clearBoxCache();
        $english = $g->render(true);
        self::assertStringContainsString('(unavailable)', $english);

        // The de-window rides try/finally (sg-S20 / sugar-gallery-008): the
        // old straight-line restore stranded the WHOLE process in German if
        // anything between setLocale('de') and the restore threw — every
        // later test in the shard then asserted against translated bytes.
        // House shape from PosterCardTest's locale-live pin.
        $previous = T::locale();
        try {
            T::setLocale('de');
            $german = $g->render(true);
            self::assertStringContainsString('(nicht verfügbar)', $german, 'the fallback key keeps the notice locale-live');
        } finally {
            T::setLocale($previous);
        }
    }

    public function testTheBoxMemoEvictsTheOldestHalfPastTheCap(): void
    {
        // sugar-gallery-008 twin of the fit-memo pin: drive 2,100 distinct
        // cell contents through the grid's box memo (one key per overlay id,
        // focus false keeps the content key stable) and prove the cap bites,
        // the survivor is still found by key, and the victim recomputes the
        // same bytes — at a fixed 1×1-cell viewport, so crossing the cap does
        // not cost the suite 2,100 full-width renders.
        PosterGrid::clearBoxCache();
        $cacheRef = new \ReflectionClass(PosterGrid::class);

        $early = [];
        $draw = static fn (int $id): string => PosterGrid::new(10, 1, 0, 0)->withViewport(10, 3)->withReset(1)->withItems([0 => (PosterCard::new('1', 'Item 1'))->withImage('x', $id)])->render(false);
        for ($id = 1; $id <= 2100; $id++) {
            $frame = $draw($id);
            if ($id === 20 || $id === 2100) {
                $early[$id] = $frame;
            }
        }

        $keys = array_keys($cacheRef->getStaticPropertyValue('boxCache'));
        $hasId = static function (int $id) use ($keys): bool {
            foreach ($keys as $key) {
                if (str_starts_with($key, 'i|' . $id . '|')) {
                    return true;
                }
            }
            return false;
        };

        $cacheSize = count($keys);
        self::assertLessThanOrEqual(2048, $cacheSize, 'the box memo never outruns its cap');
        self::assertGreaterThanOrEqual(1024, $cacheSize, 'the eviction keeps the young half, not everything');
        self::assertTrue($hasId(2100), 'a survivor stays addressable by its own key');
        self::assertFalse($hasId(20), 'the oldest half really left the building');

        self::assertSame($early[2100], $draw(2100), 'a surviving geometry re-renders byte-identical from the memo');
        self::assertSame($early[20], $draw(20), 'an evicted geometry recomputes byte-identical');
    }

    public function testSkeletonCellsRideTheDimensionOnlyFastPath(): void
    {
        // sugar-gallery-045: an unloaded cell is two dimensions and a focus
        // bit, and a scrolled library is mostly unloaded cells. The grid keys
        // its box memo on exactly that (k|f/k|- + the geometry the box pads
        // to) instead of content-hashing generated skeleton bytes per frame;
        // a steady frame then grows the memo by nothing and re-emits the
        // same bytes.
        PosterGrid::clearBoxCache();
        $cacheRef = new \ReflectionClass(PosterGrid::class);

        $g = $this->grid(200); // cardWidth 10, posterHeight 3 → cellHeight 5
        $first = $g->render(true);

        $keys = array_keys($cacheRef->getStaticPropertyValue('boxCache'));
        sort($keys);
        self::assertSame(['k|-|10|5', 'k|f|10|5'], $keys, 'every box is a dimension-keyed skeleton — no h| content-hash was born');

        $second = $g->render(true);
        $keysAgain = array_keys($cacheRef->getStaticPropertyValue('boxCache'));
        sort($keysAgain);
        self::assertSame($keys, $keysAgain, 'a warm frame stores nothing new');
        self::assertSame($first, $second, 'the fast path changes no bytes');
        self::assertStringContainsString('▸', $first, 'the focus twin is really in play');
    }

    public function testTheBoxMemoIsConsultedBeforeTheCardRenders(): void
    {
        // sugar-gallery-003: the old shape passed $card->render(...) INSIDE
        // box()'s argument list, where PHP evaluates the argument before any
        // memo is consulted — a warm frame paid the full per-cell render for
        // a box it then discarded. PosterCard is final readonly, so there is
        // no counting subclass; the fit memo IS the counter. render() is the
        // only route that repopulates PosterCard's fitted-body memo, so after
        // clearing it between frames, an EMPTY memo at frame two proves the
        // warm frame never reached render().
        $card = (PosterCard::new('0', 'Item 0'))->withPoster(str_repeat('x', 10));
        $g = PosterGrid::new(10, 3, 2, 1)->withViewport(10, 18)->withReset(1)->withItems([0 => $card]);
        PosterGrid::clearBoxCache();
        PosterCard::clearFitCache();

        $first = $g->render(false);
        self::assertGreaterThan(0, PosterCard::clearFitCache(), 'the cold frame ran the card render and filled the fit memo');

        $second = $g->render(false);
        self::assertSame(0, PosterCard::clearFitCache(), 'the warm frame answered from the box memo without evaluating render()');
        self::assertSame($first, $second, 'skipping the render on a hit moves no bytes');
    }

    public function testBlankCellsRideTheMemoUnderADimensionOnlyKey(): void
    {
        // sugar-gallery-061: the trailing slots of a partial last row are pure
        // dimensions, yet blankCell() rebuilt the space block every call — the
        // one per-cell branch outside the memo. Four columns with five items
        // leaves three blanks in the second row; they must share ONE
        // dimension-only key, a warm frame must add nothing, and the emitted
        // tail must be exactly the blank box the old rebuild produced.
        $g = PosterGrid::new(10, 3, 2, 1)->withViewport(48, 18)->withReset(5);
        PosterGrid::clearBoxCache();
        $cacheRef = new \ReflectionClass(PosterGrid::class);
        $blankKeys = static function () use ($cacheRef): array {
            $k = array_values(array_filter(
                array_keys($cacheRef->getStaticPropertyValue('boxCache')),
                static fn (string $key): bool => str_starts_with($key, 'b|'),
            ));
            sort($k);

            return $k;
        };

        $first = $g->render(false);
        self::assertSame(['b|10|5'], $blankKeys(), 'the three trailing blanks memoize under one dimension-only key');

        $second = $g->render(false);
        self::assertSame(['b|10|5'], $blankKeys(), 'a warm frame stores no new blank');
        self::assertSame($first, $second, 'routing the blank through the memo changes no bytes');

        // Geometry: cellHeight 5, vSpacing 1 → the second row's lines start at
        // index 6 (5 cell lines + 1 gutter line). Its first poster line is
        // item 4's skeleton, the 2-wide gutter, then the three memoized
        // blanks: 10 + (2+10)*3 = 46 visual columns.
        $lines = explode("\n", $second);
        self::assertSame(
            str_repeat('░', 10) . str_repeat(' ', 36),
            $lines[6],
            'the memoized blank tail is exactly the space block the old per-frame rebuild emitted',
        );
    }

    public function testFailedCellsShareAStableLocaleKeyWithoutTheBlockHash(): void
    {
        // sugar-gallery-063: renderMemoKey() answers null for a failed card by
        // design (locale-live notice), so the old route fell through to box()'s
        // length+md5(block) fallback — a full-block hash per failed cell per
        // frame. The stable 'f|locale|focus|t<field>' key must replace it: no
        // h| key is ever born for a failed cell, two identical failures share
        // one entry, a warm frame re-keys nothing, and distinct titles never
        // collide (the literal 'f|w|h|locale' sketch from the finding WOULD
        // collide them — the failed card still draws its title row).
        $a = PosterCard::new('0', 'Same Title');
        $b = PosterCard::new('1', 'Same Title');
        $g = PosterGrid::new(10, 3, 2, 1)->withViewport(48, 18)->withReset(2)
            ->withItems([0 => $a->withFailed(), 1 => $b->withFailed()]);
        PosterGrid::clearBoxCache();
        $cacheRef = new \ReflectionClass(PosterGrid::class);
        $memoKeys = static function () use ($cacheRef): array {
            $k = array_keys($cacheRef->getStaticPropertyValue('boxCache'));
            sort($k);

            return $k;
        };

        $first = $g->render(false);
        $keys = $memoKeys();
        self::assertSame([], array_values(array_filter($keys, static fn (string $k): bool => str_starts_with($k, 'h|'))), 'no failed cell rides the length+hash fallback');
        self::assertSame(1, count(array_filter($keys, static fn (string $k): bool => str_starts_with($k, 'f|en|-|t'))), 'two identical failures memoize as one entry');

        $second = $g->render(false);
        self::assertSame($keys, $memoKeys(), 'a warm frame hashes nothing new and stores nothing new');
        self::assertSame($first, $second, 'the stable key changes no bytes');

        // The collision arm the finding's literal sketch would have shipped:
        // same geometry, same focus, a DIFFERENT title — two keys, two boxes.
        PosterGrid::clearBoxCache();
        $g2 = PosterGrid::new(10, 3, 2, 1)->withViewport(48, 18)->withReset(2)
            ->withItems([0 => $a->withFailed(), 1 => (PosterCard::new('1', 'Other Title'))->withFailed()]);
        $g2->render(false);
        self::assertSame(2, count(array_filter($memoKeys(), static fn (string $k): bool => str_starts_with($k, 'f|'))), 'distinct titles never share the failed-cell key');
    }
}
