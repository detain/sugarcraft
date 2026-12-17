<?php

declare(strict_types=1);

namespace SugarCraft\Gallery\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Gallery\PagedPosterGrid;
use SugarCraft\Gallery\PosterCard;
use SugarCraft\Gallery\PosterGrid;
use SugarCraft\Gallery\SparseWindow;

/**
 * Typed page orchestration (P3-13b): fixed-size pages over the grid's
 * absolute index space, fetched-page bookkeeping, window-covering
 * pagesToFetch arithmetic, and prune dropping BOTH the sparse map and the
 * fetched records outside the window. Pure state — no transport, no clock.
 */
final class PagedPosterGridTest extends TestCase
{
    /** A 4-cell-wide card grid: 13 columns x 6 rows at the default viewport. */
    private static function grid(int $total): PosterGrid
    {
        $grid = PosterGrid::new(4, 1);

        return $total > 0 ? $grid->withReset($total) : $grid;
    }

    /** One-column, one-row viewport so visible windows are exactly one item. */
    private static function narrowGrid(int $total): PosterGrid
    {
        $grid = PosterGrid::new(4, 1)->withViewport(6, 3);

        return $total > 0 ? $grid->withReset($total) : $grid;
    }

    private static function card(string $id): PosterCard
    {
        return PosterCard::new($id, 'Title ' . $id);
    }

    /** A page payload of $count cards with page-relative offsets 0..count-1.
     *
     * @return list<PosterCard>
     */
    private static function page(int $count): array
    {
        $cards = [];
        for ($i = 0; $i < $count; $i++) {
            $cards[] = self::card('c' . $i);
        }

        return $cards;
    }

    public function testPageSizeClampsAtOneAndPassesTheGridThrough(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 0);

        self::assertSame(1, $paged->pageSize(), 'a zero page size would divide by zero forever');
        self::assertSame(10, $paged->total());
        self::assertSame(0, $paged->loadedCount());
        self::assertSame(0, $paged->cursorIndex());
        self::assertInstanceOf(PosterGrid::class, $paged->grid());
    }

    public function testPageCountUsesCeilingOverTheTotal(): void
    {
        self::assertSame(0, PagedPosterGrid::new(self::grid(0), 4)->pageCount());
        self::assertSame(1, PagedPosterGrid::new(self::grid(1), 4)->pageCount());
        self::assertSame(2, PagedPosterGrid::new(self::grid(8), 4)->pageCount());
        self::assertSame(3, PagedPosterGrid::new(self::grid(10), 4)->pageCount(), 'a tail page is still a page');
    }

    public function testEmptyWindowFetchesNothing(): void
    {
        $paged = PagedPosterGrid::new(self::grid(0), 4);

        self::assertSame([], $paged->pagesToFetch(), 'zero total means nothing to load');
        self::assertSame([0, -1], $paged->window()->toPair(), 'the empty window rides visibleRange');
        self::assertTrue($paged->window()->isEmpty());
    }

    public function testFullyVisibleWindowAnswersEveryPageOnce(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4);

        self::assertSame([0, 1, 2], $paged->pagesToFetch());
        self::assertSame([0, 9], $paged->window()->toPair());
    }

    public function testLoadedPagesDropOutOfTheFetchListWithoutGaps(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4)
            ->withLoadedPage(1, [self::card('d'), self::card('e')]);

        self::assertSame([0, 2], $paged->pagesToFetch());
        self::assertSame([1], $paged->fetchedPages());
    }

    public function testCardsLandAtAbsoluteOffsetsThroughTheGridIngressLaw(): void
    {
        $card = self::card('e');
        $paged = PagedPosterGrid::new(self::grid(10), 4)->withLoadedPage(1, [1 => $card]);

        self::assertSame($card, $paged->grid()->item(4 + 1), 'page 1 plus page-relative offset 1');
        self::assertNull($paged->grid()->item(2), 'no neighbouring index was disturbed');
        self::assertSame(1, $paged->loadedCount());
    }

    public function testAShortTailPageStillCountsAsFetched(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4)->withLoadedPage(2, [self::card('i')]);

        self::assertSame(1, $paged->loadedCount());
        self::assertSame([0, 1], $paged->pagesToFetch(), 'the tail answer arrived, page and all');
    }

    /**
     * sugar-gallery-038: a page payload whose splice marks zero cards (an empty list,
     * or one carrying only negative page-relative keys) is NOT recorded as fetched —
     * the page stays in the fetch list so a later retry can still land. A payload
     * that splices at least one card still flags, short tail included.
     */
    public function testZeroSplicePageIsNotRecordedAsFetched(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4);

        $empty = $paged->withLoadedPage(2, []);
        self::assertSame($paged, $empty, 'a zero-card payload returns the receiver untouched');
        self::assertSame([0, 1, 2], $empty->pagesToFetch(), 'the empty page stays in the fetch list');
        self::assertSame([], $empty->fetchedPages());

        $negative = $paged->withLoadedPage(2, [-1 => self::card('x'), -4 => self::card('y')]);
        self::assertSame($paged, $negative, 'an all-out-of-range payload returns the receiver untouched');
        self::assertContains(2, $negative->pagesToFetch(), 'skipped-everything does not mark the page fetched');

        $oneCard = $paged->withLoadedPage(2, [self::card('i')]);
        self::assertNotContains(2, $oneCard->pagesToFetch(), 'a one-card payload still flags');
        self::assertSame([2], $oneCard->fetchedPages());
    }

    public function testWithLoadedPageRefusesWrongTypedEntriesPerTheCardListLaw(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('withLoadedPage');

        PagedPosterGrid::new(self::grid(4), 2)->withLoadedPage(0, ['nope' => self::card('x')]);
    }

    public function testNegativePageAndNegativeCursorClampToZero(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4)->withLoadedPage(-3, [self::card('a')]);

        self::assertSame([0], $paged->fetchedPages(), 'page -3 lands on page 0');
        self::assertEquals(self::card('a'), $paged->grid()->item(0), 'page -3 splices like page 0');
    }

    public function testOverscanPagesWidenByWholePageWidths(): void
    {
        $paged = PagedPosterGrid::new(self::narrowGrid(10), 4);

        self::assertSame([0, 0], $paged->window()->toPair(), 'one column, one row: a single visible item');
        self::assertSame([0], $paged->pagesToFetch(), 'one visible item is inside one page');
        self::assertSame([0, 1], $paged->pagesToFetch(1), 'one page of overscan reaches page 1');
        self::assertSame([0], $paged->pagesToFetch(-5), 'a negative overscan clamps to zero');
    }

    public function testPagesToFetchSaturatesAtSentinelOverscan(): void
    {
        // sugar-gallery-007 (same family as the widen() ceiling fix): the
        // whole-page margin multiplied PHP_INT_MAX past the int ceiling and
        // the int-typed widen() door TypeErrored before the page-count clamp
        // could bound the request by the pages that actually exist.
        $paged = PagedPosterGrid::new(self::narrowGrid(10), 4);

        self::assertSame([0, 1, 2], $paged->pagesToFetch(PHP_INT_MAX), 'a sentinel overscan asks for every page, never a float');

        $twoFetched = $paged
            ->withLoadedPage(0, [self::card('a')])
            ->withLoadedPage(1, [self::card('b')]);
        self::assertSame([2], $twoFetched->pagesToFetch(PHP_INT_MAX), 'the saturating request still honors what was fetched');

        self::assertSame([0, 1], $paged->pagesToFetch(1), 'ordinary overscan keeps the old arithmetic');
    }

    public function testPageCountTruncationKeepsOverscanFromInventingPages(): void
    {
        // 10 items / size 4 = pages 0..2; the overscan widened end (4) must
        // never request a page 3 the result set does not have.
        $paged = PagedPosterGrid::new(self::narrowGrid(10), 4);

        self::assertSame([0, 1], $paged->pagesToFetch(1));
        self::assertSame(3, $paged->pageCount());
    }

    public function testPageIndexFollowsTheCursorThroughGridNavigation(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4);

        self::assertSame(0, $paged->pageIndex());
        $moved = $paged->withGrid($paged->grid()->moveTo(5));
        self::assertSame(1, $moved->pageIndex(), 'cursor 5 sits on page 1 of size 4');
        self::assertSame(5, $moved->cursorIndex(), 'the wrapped grid re-enters intact');
        self::assertSame([0, 1, 2], $moved->pagesToFetch(0), 'navigation does not mark anything fetched');
    }

    /**
     * sugar-gallery-002 (the regression): QA's scenario — wrap 60 items,
     * walk all three pages, swap the grid to a smaller total through the
     * wrapper's only re-entry door. withReset drops every card, so the
     * reconciliation in withGrid() must drop the now-record-less flags and
     * pagesToFetch() must re-ask instead of answering [] forever.
     */
    public function testShrinkSwapThroughWithGridRefetchesStrandedPages(): void
    {
        $paged = PagedPosterGrid::new(self::grid(60), 25)
            ->withLoadedPage(0, self::page(25))
            ->withLoadedPage(1, self::page(25))
            ->withLoadedPage(2, self::page(10));

        self::assertSame([0, 1, 2], $paged->fetchedPages());

        $swapped = $paged->withGrid($paged->grid()->withReset(30));

        self::assertSame(30, $swapped->total());
        self::assertSame(0, $swapped->loadedCount(), 'withReset dropped every card');
        self::assertNull($swapped->grid()->item(0), 'the visible slot is a skeleton');
        self::assertSame([], $swapped->fetchedPages(), 'no flagged page carries a record any more');
        self::assertSame([0, 1], $swapped->pagesToFetch(), 'the re-ask: the whole shrunken set is fetchable again');
        self::assertSame([0, 1], $swapped->withGrid($swapped->grid()->down())->pagesToFetch(), 'the strand does not return through navigation');

        $refetched = $swapped->withLoadedPage(0, self::page(25));
        self::assertSame([0], $refetched->fetchedPages(), 'the recovery loop lands normally');
        self::assertSame([1], $refetched->pagesToFetch());
    }

    /**
     * sugar-gallery-002: a navigation swap carries the cards through, so the
     * presence reconciliation keeps every still-valid flag — the fix must
     * not turn every cursor move into a refetch storm.
     */
    public function testNavigationSwapKeepsFetchedFlags(): void
    {
        $paged = PagedPosterGrid::new(self::grid(30), 4)
            ->withLoadedPage(0, [self::card('a')])
            ->withLoadedPage(2, [self::card('k')]);

        $moved = $paged->withGrid($paged->grid()->moveTo(9));

        self::assertSame([0, 2], $moved->fetchedPages(), 'the flagged pages still carry records after the move');
        self::assertSame(9, $moved->cursorIndex(), 'the wrapped grid re-enters intact');
        self::assertNotContains(0, $moved->pagesToFetch(PHP_INT_MAX), 'a navigation swap does not re-ask for what it still holds');
    }

    /** sugar-gallery-002: the wrapper-level reset door clears the bitmap with the cards. */
    public function testWrapperWithResetClearsTheFetchedBitmap(): void
    {
        $paged = PagedPosterGrid::new(self::grid(60), 25)
            ->withLoadedPage(0, [self::card('a')])
            ->withLoadedPage(1, [self::card('z')]);

        $reset = $paged->withReset(30);

        self::assertSame(30, $reset->total());
        self::assertSame(0, $reset->loadedCount(), 'the grid reset rode through the wrapper');
        self::assertSame(0, $reset->cursorIndex(), 'the cursor homed like PosterGrid::withReset');
        self::assertSame([], $reset->fetchedPages());
        self::assertSame([0, 1], $reset->pagesToFetch());
        self::assertSame([0, 1], $paged->fetchedPages(), 'the receiver never changes');
    }

    /** sugar-gallery-002: the wrapper-level total door clears the bitmap but keeps the cards. */
    public function testWrapperWithTotalClearsTheFetchedBitmapAndKeepsCards(): void
    {
        $paged = PagedPosterGrid::new(self::grid(60), 25)
            ->withLoadedPage(0, [self::card('a')]);

        $shrunk = $paged->withTotal(30);

        self::assertSame(30, $shrunk->total());
        self::assertSame(1, $shrunk->loadedCount(), 'withTotal keeps cached cards');
        self::assertSame([], $shrunk->fetchedPages(), 'a re-bounded set re-lays the spans, so no flag is trusted');
        self::assertContains(0, $shrunk->pagesToFetch(), 'page 0 refetches at most once');
    }

    /** sugar-gallery-002: growing through the wrapper is a plain total update — cards ride, bitmap clears. */
    public function testGrowSwapThroughWrapperKeepsCardsAndGridFlags(): void
    {
        $paged = PagedPosterGrid::new(self::grid(10), 4)
            ->withLoadedPage(0, [self::card('a')])
            ->withLoadedPage(1, [self::card('e')])
            ->withLoadedPage(2, [self::card('i')]);

        $grown = $paged->withGrid($paged->grid()->withTotal(90));

        self::assertSame([0, 1, 2], $grown->fetchedPages(), 'every flagged page still carries its record');
        self::assertSame(3, $grown->loadedCount());
        self::assertSame(range(3, 22), $grown->pagesToFetch(PHP_INT_MAX), 'the new pages are unfetched and fetchable, the old flags are not re-asked');
    }

    public function testPruneDropsCardsAndFetchedRecordsOutsideTheWindow(): void
    {
        $paged = PagedPosterGrid::new(self::grid(30), 4)
            ->withLoadedPage(0, array_map(self::card(...), ['a', 'b', 'c', 'd']))
            ->withLoadedPage(1, array_map(self::card(...), ['e', 'f', 'g', 'h']))
            ->withLoadedPage(2, array_map(self::card(...), ['i', 'j', 'k', 'l']));

        $pruned = $paged->prune(SparseWindow::new(8, 11));

        self::assertSame([2], $pruned->fetchedPages(), 'pages 0 and 1 no longer intersect [8,11]');
        self::assertSame(4, $pruned->loadedCount(), 'only page 2 cards survive the sparse prune');
        self::assertNull($pruned->grid()->item(0));
        self::assertNotNull($pruned->grid()->item(8));

        self::assertSame($pruned, $pruned->prune(SparseWindow::new(8, 11)), 'second prune is an identity no-op');
    }

    public function testPruneKeepsPagesThatIntersectAnywhere(): void
    {
        $paged = PagedPosterGrid::new(self::grid(30), 4)
            ->withLoadedPage(0, [self::card('d')])
            ->withLoadedPage(1, [3 => self::card('e')]);

        // Page 1 covers [4,7]; window [7,29] touches it at exactly index 7,
        // where page 1's card now sits — the flag survives on the touching
        // edge because a record survives there too (sugar-gallery-002: the
        // prune leg checks presence as well as overlap; a card stranded
        // outside the window would drop the flag instead).
        $pruned = $paged->prune(SparseWindow::new(7, 29));

        self::assertSame([1], $pruned->fetchedPages(), 'a touching edge with a surviving record still intersects');
        self::assertSame([0, 1], $paged->fetchedPages(), 'the receiver never changes');
    }

    /**
     * sugar-gallery-002 (prune self-heal leg): a page whose span still
     * intersects the window but whose LAST record sits outside it is evicted
     * by the prune — the flag must drop with it so the page re-enters the
     * fetch list instead of stranding as flagged-but-empty.
     */
    public function testPruneDropsAFlagWhoseLastRecordWasEvicted(): void
    {
        $paged = PagedPosterGrid::new(self::grid(30), 4)
            ->withLoadedPage(1, [self::card('e')]);

        // Page 1 covers [4,7] and intersects [5,29], but its only card sits
        // at index 4 — outside the window, so the prune evicts it.
        $pruned = $paged->prune(SparseWindow::new(5, 29));

        self::assertSame([], $pruned->fetchedPages(), 'overlap without a surviving record no longer earns the flag');
        self::assertContains(1, $pruned->pagesToFetch(), 'the page self-heals back into the fetch list');
    }

    public function testWindowMatchesTheRawSeamsPair(): void
    {
        $grid = self::grid(10);
        $paged = PagedPosterGrid::new($grid, 4);

        self::assertSame($grid->visibleRange(2), $paged->window(2)->toPair(), 'typed and raw say the same range');
    }
}
