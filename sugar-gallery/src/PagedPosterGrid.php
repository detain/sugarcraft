<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

/**
 * Typed page orchestration over a {@see PosterGrid} — the fetch-side half of
 * a paged library the grid itself deliberately refuses to own.
 *
 * PosterGrid is renderer-agnostic and I/O-free: it answers what is visible
 * ({@see PosterGrid::visibleRange()}) and lets an owner splice results at
 * absolute indices ({@see PosterGrid::withItems()}). A host wired to a paged
 * API then hand-rolls the same three things every time: which pages cover
 * the window, which of those are still missing, and where a returning page
 * splices. This companion owns exactly that arithmetic. A page is a
 * fixed-size slice of the absolute index space — page p covers
 * [p * pageSize, (p + 1) * pageSize - 1] — a page counts as fetched once
 * {@see withLoadedPage()} records it, and {@see pagesToFetch()} returns the
 * not-yet-fetched pages intersecting the (optionally widened) visible window.
 *
 * Like the wrapped grid there is no clock, no fetch, no I/O — a caller drives
 * {@see withLoadedPage()} when a page lands. Immutable: every with* flows
 * through one private {@see mutate()}; the grid's own navigation verbs still
 * return plain grids, so re-enter here through {@see withGrid()}.
 *
 * P3-13b (spec 2's typed paging surface; the P4-13-6 consumer wires it to a
 * real transport).
 */
final readonly class PagedPosterGrid
{
    /**
     * @param array<int, true> $fetchedPages page index → recorded flag
     */
    private function __construct(
        private PosterGrid $grid,
        private int $pageSize,
        private array $fetchedPages,
    ) {
    }

    /** Wrap a grid with fixed-size pages; a pageSize below 1 clamps to 1. */
    public static function new(PosterGrid $grid, int $pageSize = 25): self
    {
        return new self($grid, max(1, $pageSize), []);
    }

    /** The wrapped grid — rendering and navigation stay the grid's surface. */
    public function grid(): PosterGrid
    {
        return $this->grid;
    }

    /** Cells per page (clamped ≥ 1). */
    public function pageSize(): int
    {
        return $this->pageSize;
    }

    /** The grid's item total, passed through. */
    public function total(): int
    {
        return $this->grid->total();
    }

    /** Loaded-card count, passed through. */
    public function loadedCount(): int
    {
        return $this->grid->loadedCount();
    }

    /** Cursor position, passed through. */
    public function cursorIndex(): int
    {
        return $this->grid->cursorIndex();
    }

    /** How many pages the total spans (0 on an empty result set). */
    public function pageCount(): int
    {
        $total = $this->grid->total();

        return $total <= 0 ? 0 : intdiv($total - 1, $this->pageSize) + 1;
    }

    /** The page under the cursor (0 on an empty grid). */
    public function pageIndex(): int
    {
        return intdiv($this->grid->cursorIndex(), $this->pageSize);
    }

    /** The visible window in typed form — the grid's raw pair as a value. */
    public function window(int $overscanRows = 0): SparseWindow
    {
        return SparseWindow::fromPair($this->grid->visibleRange($overscanRows)) ?? SparseWindow::empty();
    }

    /** Which pages are recorded as loaded (ascending).
     *
     * @return list<int>
     */
    public function fetchedPages(): array
    {
        $pages = array_keys($this->fetchedPages);
        sort($pages);

        return $pages;
    }

    /**
     * The pages intersecting the visible window — widened by $overscanPages
     * whole pages on each side — that are not yet recorded as fetched,
     * ascending. This is what {@see PosterGrid::needsFetch()} answers for one
     * contiguous range, lifted to fixed-size pages: an owner loops this list,
     * fires one request per page, and calls {@see withLoadedPage()} as each
     * answer lands. A page PAST the end of the result set is never returned
     * (there is nothing there to load), and an empty window (zero-total grid)
     * fetches nothing.
     *
     * @return list<int>
     */
    public function pagesToFetch(int $overscanPages = 0): array
    {
        // sugar-gallery-007: saturate the whole-page margin BEFORE the
        // multiplication, mirroring the clamp-before-add law the window and
        // grid seams already carry. A sentinel overscan count against a
        // multi-cell page turned the product into float, and the int-typed
        // widen() door TypeErrored before the page-count clamp below could
        // bound the request by the pages that actually exist.
        $overscan = max(0, $overscanPages);
        $margin = $overscan > intdiv(PHP_INT_MAX, $this->pageSize) ? PHP_INT_MAX : $overscan * $this->pageSize;
        $window = $this->window()->widen($margin);
        if ($window->isEmpty()) {
            return [];
        }

        $lastPage = max(0, $this->pageCount() - 1);
        $endPage = min(intdiv($window->end(), $this->pageSize), $lastPage);

        $pages = [];
        for ($page = intdiv($window->start(), $this->pageSize); $page <= $endPage; $page++) {
            if (!isset($this->fetchedPages[$page])) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /**
     * Splice one page's cards into the wrapped grid at the page's absolute
     * offsets (page p lands at index p * pageSize) through the grid's own
     * {@see PosterGrid::withItems()} ingress law — wrong-typed keys or values
     * throw, negative relative keys are skipped quietly exactly as withItems
     * skips them — and, when at least one card was spliced, mark the page
     * fetched. A SHORT page is still a loaded page: the tail of a result set
     * counts as fetched even when fewer cards arrive than pageSize. A payload
     * that splices NOTHING (empty, or only negative page-relative keys) is
     * not recorded as fetched: the page stays in {@see pagesToFetch()} so a
     * later retry can still land.
     *
     * @param array<array-key, PosterCard> $cards page-relative offset → card
     */
    public function withLoadedPage(int $page, array $cards): self
    {
        $page = max(0, $page);
        $absolute = [];
        $cards = PosterCard::assertCardList('withLoadedPage', $cards);
        foreach ($cards as $offset => $card) {
            if ($offset >= 0) {
                $absolute[$page * $this->pageSize + $offset] = $card;
            }
        }

        if ($absolute === []) {
            return $this;
        }

        return $this->mutate(
            grid: $this->grid->withItems($absolute),
            fetchedPages: $this->fetchedPages + [$page => true],
        );
    }

    /**
     * Begin a fresh result set of $total cards through the grid's own
     * {@see PosterGrid::withReset()} (every card drops, the cursor homes) and
     * clear the fetched-page bitmap with it — the wrapper-level door for a
     * filter/sort change, where no page flag from the old result set can
     * still mean anything (sugar-gallery-002).
     */
    public function withReset(int $total): self
    {
        return $this->mutate(grid: $this->grid->withReset($total), fetchedPages: []);
    }

    /**
     * Update the known total through the grid's own
     * {@see PosterGrid::withTotal()} — cached cards survive — and clear the
     * fetched-page bitmap: a re-bounded result set re-lays every page span,
     * so no pre-swap flag is trustworthy and each page refetches at most
     * once (sugar-gallery-002). A host that wants its flags *reconciled*
     * rather than cleared swaps the plain grid through {@see withGrid()}.
     */
    public function withTotal(int $total): self
    {
        return $this->mutate(grid: $this->grid->withTotal($total), fetchedPages: []);
    }

    /**
     * Replace the wrapped grid after navigating or resizing it — left(),
     * down(), withTotal() all return plain grids — and reconcile the
     * fetched-page bitmap against the incoming one: a page keeps its flag
     * only while the new grid still carries a real record in that page's
     * span. A swap that shrinks the result set (grid()->withReset(30) over a
     * 60-item wrap) therefore drops every stranded flag and
     * {@see pagesToFetch()} re-asks for the pages whose cards went with the
     * old span (sugar-gallery-002; before this reconciliation the flags rode
     * the swap untouched and pagesToFetch() answered [] forever over
     * skeleton rows). Navigation swaps — moveTo(), down() — carry the cards
     * through untouched, so their flags all survive.
     */
    public function withGrid(PosterGrid $grid): self
    {
        $kept = [];
        foreach (array_keys($this->fetchedPages) as $page) {
            if ($this->pageHasRecord($grid, $page)) {
                $kept[$page] = true;
            }
        }

        return $this->mutate(grid: $grid, fetchedPages: $kept);
    }
    /**
     * Evict every loaded card outside $window through the grid's own prune law
     * ({@see PosterGrid::withoutItemsOutside()}) and forget every fetched page
     * that no longer intersects it or no longer carries a record in its span
     * once the eviction landed — the pair that stops a long scroll from
     * re-asking for pages whose cards it just dropped, while a page whose
     * last card fell outside the window self-heals back into the fetch list
     * instead of stranding as flagged-but-empty (sugar-gallery-002). Returns
     * the receiver unchanged when neither side has work, mirroring
     * withoutItemsOutside()'s identity no-op contract.
     */
    public function prune(SparseWindow $window): self
    {
        $pruned = $this->grid->withoutItemsOutside($window->toPair());

        $kept = [];
        foreach (array_keys($this->fetchedPages) as $page) {
            $first = $page * $this->pageSize;
            $intersects = !$window->isEmpty()
                && $first <= $window->end()
                && $first + $this->pageSize - 1 >= $window->start();
            if ($intersects && $this->pageHasRecord($pruned, $page)) {
                $kept[$page] = true;
            }
        }

        if ($pruned === $this->grid && count($kept) === count($this->fetchedPages)) {
            return $this;
        }

        return $this->mutate(grid: $pruned, fetchedPages: $kept);
    }

    // ---- internals -----------------------------------------------------

    /** The single reconstruction point every with* flows through. */
    private function mutate(?PosterGrid $grid = null, ?array $fetchedPages = null): self
    {
        return new self(
            $grid ?? $this->grid,
            $this->pageSize,
            $fetchedPages ?? $this->fetchedPages,
        );
    }

    /**
     * Does $grid carry a real record anywhere in $page's absolute span
     * ([p * pageSize, (p + 1) * pageSize - 1])? The one presence law both
     * reconciliation doors consult (sugar-gallery-002): a flagged page with
     * no card behind it is a promise the grid is not keeping.
     */
    private function pageHasRecord(PosterGrid $grid, int $page): bool
    {
        $first = $page * $this->pageSize;
        for ($index = $first; $index < $first + $this->pageSize; $index++) {
            if ($grid->item($index) !== null) {
                return true;
            }
        }

        return false;
    }
}
