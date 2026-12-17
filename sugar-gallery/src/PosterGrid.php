<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

use InvalidArgumentException;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Layout;
use SugarCraft\Mouse\Zones\Manager as ZoneManager;

/**
 * A responsive, 2-D virtualized poster grid for large collections.
 *
 * The grid is *sparse*: it knows the {@see total()} item count up front but
 * holds only the {@see PosterCard}s that have been fetched, keyed by their
 * ABSOLUTE index. Indices with no card yet render as skeleton placeholders.
 * Only the rows inside the viewport are ever rendered, so a 50,000-item library
 * costs the same to draw as a 50-item one.
 *
 * Paging is owner-driven: after every cursor move the owner reads
 * {@see visibleRange()} (the absolute index window now on screen, the terminal
 * analogue of the web grid's `need-range` event) and fetches the page(s)
 * covering it, splicing the results back in with {@see withItems()} at their
 * absolute index. Navigation methods clamp safely and keep the cursor's row
 * inside the viewport. Immutable: every mutator returns a new grid (clone),
 * leaving the receiver untouched.
 *
 * Each cell is a uniform `cardWidth × cellHeight` box (`cellHeight =
 * posterHeight + 2`, reserving a title and a progress row) so columns and rows
 * always line up regardless of which cards carry progress bars — the progress
 * line is drawn only by cards that carry one; the box pads the reserved row
 * for the rest.
 */
final class PosterGrid
{
    /** @var array<int, PosterCard> absolute index → card (sparse) */
    private array $items = [];

    /**
     * Process-wide memo of boxed cells: geometry + the cell's CONTENT identity
     * — the card's own {@see PosterCard::renderMemoKey()} when it has one
     * (sugar-gallery-047: no per-frame md5 over a full-art block), else a
     * length+hash guard — → the width/height-normalised block. {@see render()}
     * re-boxes every visible cell every frame and most frames repeat the
     * previous frame's cells verbatim (every unloaded cell is the *same*
     * skeleton), so caching {@see box()}'s per-line {@see Width::string()} work
     * turns a per-frame cost into a one-time one — and the sentinel sweep
     * rides the cached block, so a steady frame hashes nothing and sweeps
     * nothing. Keyed by content so it can never return a stale box; bounded to
     * {@see BOX_CACHE_CAP}, evicting the oldest half when full.
     *
     * @var array<string, string>
     */
    private static array $boxCache = [];

    /** Cap on the shared boxed-cell memo; the eviction law itself has one
     *  home at {@see RenderMemo::evictIfFull()} (sugar-gallery-046). */
    private const BOX_CACHE_CAP = RenderMemo::CACHE_CAP;

    private int $total = 0;
    private int $cursor = 0;
    private int $scrollRow = 0;
    private int $cols = 80;
    private int $rows = 24;

    /**
     * Optional injected box memo (P3-13b). Null means the process-wide
     * $boxCache above — the historical default every existing caller keeps,
     * byte-identical. An injected cache instead receives the same geometry-
     * joined keys, so an embedder owns the store's size and lifetime per
     * grid instance. One grid never consults both doors: injection replaces
     * the static path, it does not layer under it.
     */
    private ?PosterCache $cache = null;

    private function __construct(
        private int $cardWidth,
        private int $posterHeight,
        private int $hSpacing,
        private int $vSpacing,
    ) {
    }

    /**
     * A new empty grid laid out with the given card geometry. Feed it a viewport
     * ({@see withViewport()}) and a result set ({@see withReset()} / {@see withItems()}).
     */
    public static function new(int|CardSize $cardWidth, ?int $posterHeight = null, int $hSpacing = 2, int $vSpacing = 1): self
    {
        $size = CardSize::from($cardWidth, $posterHeight, $hSpacing, $vSpacing);

        return new self($size->width(), $size->height(), $size->hSpacing(), $size->vSpacing());
    }

    /** The effective card geometry as one {@see CardSize} value. */
    public function cardSize(): CardSize
    {
        return CardSize::new($this->cardWidth, $this->posterHeight, $this->hSpacing, $this->vSpacing);
    }

    // ---- geometry ------------------------------------------------------

    /**
     * Effective card width — the CLAMPED value construction promised
     * (≥ 4). The clamp was invisible before these accessors existed
     * (sugar-gallery-006): hosts had to re-derive it by hand to size a
     * surrounding frame.
     */
    public function cardWidth(): int
    {
        return $this->cardWidth;
    }

    /** Effective poster rows per card (clamped ≥ 1). */
    public function posterHeight(): int
    {
        return $this->posterHeight;
    }

    /** Effective horizontal gutter (clamped ≥ 0). */
    public function hSpacing(): int
    {
        return $this->hSpacing;
    }

    /** Effective vertical gutter (clamped ≥ 0). */
    public function vSpacing(): int
    {
        return $this->vSpacing;
    }

    /**
     * Re-lay the card geometry mid-session (a resizable pane): the loaded
     * items ride unchanged and the cursor re-enters range through the same
     * {@see synced()} law the viewport verbs use (sugar-gallery-011: geometry
     * was frozen at construction, forcing hosts to rebuild the grid and
     * re-splice every cached card to resize it). Null spacing arguments
     * keep the grid's current gutters.
     */
    public function withCardSize(int|CardSize $cardWidth, ?int $posterHeight = null, ?int $hSpacing = null, ?int $vSpacing = null): self
    {
        $size = CardSize::from($cardWidth, $posterHeight, $hSpacing ?? $this->hSpacing, $vSpacing ?? $this->vSpacing);
        $clone = clone $this;
        $clone->cardWidth = $size->width();
        $clone->posterHeight = $size->height();
        $clone->hSpacing = $size->hSpacing();
        $clone->vSpacing = $size->vSpacing();

        return $clone->synced($clone->cursor);
    }

    // ---- result set ----------------------------------------------------

    /**
     * Begin a fresh result set of $total items (e.g. after a filter/sort
     * change): drops all cached cards and returns the cursor to the top.
     */
    public function withReset(int $total): self
    {
        $clone = clone $this;
        $clone->items = [];
        $clone->total = max(0, $total);
        $clone->cursor = 0;
        $clone->scrollRow = 0;

        return $clone;
    }

    /**
     * Update the known total without dropping cached cards (e.g. a first page
     * revealed how many items exist), clamping the cursor into range.
     */
    public function withTotal(int $total): self
    {
        $clone = clone $this;
        $clone->total = max(0, $total);

        return $clone->synced($clone->cursor);
    }

    /**
     * The shared card-map ingress law. A host-supplied card map must have
     * int keys and PosterCard values, or it is refused AT ADMISSION naming
     * the entry method (2026-11-03 fail-loud law; sugar-gallery-003: Rail
     * ran its own unguarded copy of this shape, so a string key entered
     * there and detonated later as a frame-wide TypeError inside render()).
     *
     * @param array<array-key, mixed> $items
     * @return array<int, PosterCard> the same map, typed after the guard
     */
    public static function assertCardList(string $entryMethod, array $items): array
    {
        foreach ($items as $index => $card) {
            if (!is_int($index) || !($card instanceof PosterCard)) {
                throw new InvalidArgumentException(sprintf(
                    '%s() expects int keys and %s values, got key %s and value %s',
                    $entryMethod,
                    PosterCard::class,
                    get_debug_type($index),
                    get_debug_type($card),
                ));
            }
        }

        return $items;
    }

    /**
     * The shared inclusive-window pair law: exactly [int $start, int $end],
     * with null allowed where the call site documents it. An associative
     * ['start' => …, 'end' => …] used to fall through to unguarded [0]/[1]
     * reads — null bounds that silently lied (sugar-gallery-004).
     *
     * @param array<array-key, mixed>|null $pair
     * @return array{0:int, 1:int}|null
     */
    private static function assertIntPair(?array $pair, string $entryMethod): ?array
    {
        if ($pair === null) {
            return null;
        }
        if (count($pair) !== 2 || !array_key_exists(0, $pair) || !array_key_exists(1, $pair)
            || !is_int($pair[0]) || !is_int($pair[1])) {
            throw new InvalidArgumentException(
                sprintf('%s() expects an inclusive [int $start, int $end] pair', $entryMethod),
            );
        }

        return $pair;
    }

    /**
     * Splice a page of cards in at their ABSOLUTE indices, merging with whatever
     * is already loaded (new cards win). This is how a range fetch lands.
     *
     * Non-numeric keys and wrong-typed values are refused loudly at this
     * ingress via the shared {@see assertCardList()} law: `'abc' >= 0`
     * evaluates TRUE in PHP 8, so a string key used to slip into the sparse
     * map and detonate later as a frame-wide TypeError deep inside render() —
     * fail-fast, not silent-drop. (Keys PHP casts to int — `'2'`, `2.7`,
     * `true` — arrive already cast, so they splice at the int index.)
     * Intentionally-negative indices are skipped quietly (a pinned contract for
     * hosts that splice whole API pages without pre-filtering).
     *
     * @param array<array-key, mixed> $items absolute index → card
     */
    public function withItems(array $items): self
    {
        $items = self::assertCardList('withItems', $items);

        $clone = clone $this;
        foreach ($items as $index => $card) {
            if ($index >= 0) {
                $clone->items[$index] = $card;
            }
        }

        return $clone;
    }

    /** Set (or replace) a single card by absolute index — e.g. an async poster arriving. */
    public function withItem(int $index, PosterCard $card): self
    {
        if ($index < 0) {
            return $this;
        }
        $clone = clone $this;
        $clone->items[$index] = $card;

        return $clone;
    }

    /**
     * Evict every loaded card whose absolute index falls OUTSIDE the inclusive
     * [$start, $end] window, keeping the sparse {@see $items} map bounded to the
     * live region. The map otherwise only ever grows — each range fetch
     * accumulates cards forever, even after the user scrolls far past them — so
     * an owner paging a very large library should prune off-screen cards after
     * each move, typically passing a widened {@see visibleRange()} (a superset of
     * what will be re-fetched). Returns the receiver unchanged when the window
     * already covers every loaded card (nothing to evict), so a caller can
     * cheaply detect the no-op by identity.
     *
     * @param array{0:int, 1:int} $range inclusive [startIndex, endIndex]; an
     *                                    empty window ([a,b] with b < a) drops all
     * @throws InvalidArgumentException if the pair is not exactly two ints
     */
    public function withoutItemsOutside(array $range): self
    {
        // Shape-gate before the destructure via the shared pair law:
        // ['start' => 0, 'end' => 5] used to fatal with
        // "Cannot access offset of type string".
        self::assertIntPair($range, 'withoutItemsOutside');
        [$start, $end] = $range;

        $kept = [];
        foreach ($this->items as $index => $card) {
            if ($index >= $start && $index <= $end) {
                $kept[$index] = $card;
            }
        }

        if (count($kept) === count($this->items)) {
            return $this;
        }

        $clone = clone $this;
        $clone->items = $kept;

        return $clone;
    }

    // ---- viewport ------------------------------------------------------

    /** Resize the rendered area (cells), re-clamping the scroll to keep the cursor visible. */
    public function withViewport(int $cols, int $rows): self
    {
        $clone = clone $this;
        $clone->cols = max(1, $cols);
        $clone->rows = max(1, $rows);

        return $clone->synced($clone->cursor);
    }

    /**
     * Route this grid's box memo through an injected cache instead of the
     * process-wide statics; pass null to return to the default door.
     *
     * The cached bytes are keyed by geometry and content only, so switching
     * doors never rewrites anything an existing clone holds — the injected
     * store is SHARED by every clone made afterwards (shallow clone), which
     * is the point: one owned cache, many grid values riding it.
     */
    public function withCache(?PosterCache $cache): self
    {
        $clone = clone $this;
        $clone->cache = $cache;

        return $clone;
    }

    // ---- navigation ----------------------------------------------------

    public function left(): self
    {
        return $this->synced($this->cursor - 1);
    }

    public function right(): self
    {
        return $this->synced($this->forward($this->cursor, 1));
    }

    public function up(): self
    {
        $cols = $this->columns();

        return $this->cursor >= $cols ? $this->synced($this->cursor - $cols) : $this;
    }

    public function down(): self
    {
        $cols = $this->columns();
        $last = $this->total - 1;
        // Saturate BEFORE the addition (sugar-gallery-034): cursor + cols is
        // only computed when it provably stays inside int range.
        if ($this->cursor <= $last - $cols) {
            return $this->synced($this->cursor + $cols);
        }

        // No full row below, but step onto the last item if it sits on a lower
        // (partial) row than the cursor.
        if ($last > $this->cursor && intdiv($last, $cols) > intdiv($this->cursor, $cols)) {
            return $this->synced($last);
        }

        return $this;
    }

    public function pageDown(): self
    {
        return $this->synced($this->forward($this->cursor, $this->columns() * $this->visibleRows()));
    }

    public function pageUp(): self
    {
        return $this->synced($this->cursor - $this->columns() * $this->visibleRows());
    }

    public function home(): self
    {
        return $this->synced(0);
    }

    public function end(): self
    {
        return $this->synced($this->total - 1);
    }

    /**
     * One forward-jump law for the nav verbs: clamp to the last index BEFORE
     * the addition, never after it (sugar-gallery-034) — a host seeding
     * withReset(PHP_INT_MAX) for an unknown-length remote used to turn pageDown()
     * at the sentinel edge into an int→float overflow and a TypeError inside
     * synced(). Backward jumps cannot overflow and stay with synced()'s
     * clamp.
     */
    private function forward(int $from, int $delta): int
    {
        $last = $this->total - 1;

        return $from <= $last - $delta ? $from + $delta : $last;
    }

    /** Jump the cursor to an absolute index (e.g. an A–Z letter offset), clamped. */
    public function moveTo(int $index): self
    {
        return $this->synced($index);
    }

    // ---- the need-range window -----------------------------------------

    /**
     * The inclusive absolute-index window currently on screen, optionally
     * widened by $overscanRows above and below for prefetch. The owner compares
     * this to what it last fetched and loads the covering page(s). Returns
     * `[0, -1]` (an empty range) when there are no items.
     *
     * @return array{0:int, 1:int} [startIndex, endIndex] inclusive
     */
    public function visibleRange(int $overscanRows = 0): array
    {
        if ($this->total <= 0) {
            return [0, -1];
        }

        $cols = $this->columns();
        $overscan = max(0, $overscanRows);
        $lastRow = $this->totalRows() - 1;

        // sugar-gallery-001: clamp the row to the real grid BEFORE multiplying,
        // mirroring forward()'s saturation law. At a withReset(PHP_INT_MAX)
        // sentinel total the last legitimate row's (row + 1) * $cols product
        // overflowed int into float, and the min() above returned the float —
        // leaking a non-int index into every downstream int-pair guard. On the
        // bottom row the product is always >= total - 1, so saturating straight
        // to total - 1 is byte-identical to the old min() for normal totals.
        $firstRow = min(max(0, $this->scrollRow - $overscan), $lastRow);
        $visibleLast = min($this->scrollRow + $this->visibleRows() - 1 + $overscan, $lastRow);

        $start = min($firstRow * $cols, $this->total - 1);
        $end = $visibleLast >= $lastRow ? $this->total - 1 : min(($visibleLast + 1) * $cols - 1, $this->total - 1);

        return [$start, $end];
    }

    /**
     * The visible window in typed form — the {@see SparseWindow} spelling of
     * {@see visibleRange()}, equal to `SparseWindow::fromPair(...visibleRange())`
     * in every state including the empty `[0, -1]` grid (sugar-gallery-022).
     * The raw pair stays the canonical return; this seam exists so a host
     * stops hand-wrapping the pair to reach the VO's `widen()`/`contains()`
     * arithmetic. Takes the same $overscanRows as the pair seam.
     */
    public function visibleWindow(int $overscanRows = 0): SparseWindow
    {
        return SparseWindow::fromPair($this->visibleRange($overscanRows)) ?? SparseWindow::empty();
    }

    /**
     * Whether the current {@see visibleRange()} still needs a fetch given the
     * last range the owner already loaded — the fetch-dedup companion to
     * {@see visibleRange()}. Returns true when the visible window (widened by the
     * same $overscanRows you page with) is NOT fully covered by $lastFetched, so
     * an owner can skip the redundant range fetch while the cursor moves inside
     * an already-loaded window:
     *
     *     $want = $grid->visibleRange(1);
     *     if ($grid->needsFetch($lastFetched, 1)) {
     *         // fetch [$want[0], $want[1]], splice with withItems(), then:
     *         $lastFetched = $want;
     *     }
     *
     * Pass null for $lastFetched (nothing fetched yet) to always fetch. Returns
     * false on an empty grid — there is nothing to load.
     *
     * @param array{0:int, 1:int}|null $lastFetched inclusive [start, end] already loaded
     * @throws InvalidArgumentException if $lastFetched is neither null nor an
     *         inclusive [int $start, int $end] pair (shared pair law).
     */
    public function needsFetch(?array $lastFetched, int $overscanRows = 0): bool
    {
        // Parse at the boundary (sugar-gallery-004): the raw [0]/[1] reads
        // below turned an associative ['start' => …, 'end' => …] — the shape
        // hosts reach for when they name their tuple — into null bounds, so
        // needsFetch() answered TRUE for every window: a permanent
        // over-fetch loop instead of the documented dedup.
        $lastFetched = self::assertIntPair($lastFetched, 'needsFetch');

        [$start, $end] = $this->visibleRange($overscanRows);
        if ($end < $start) {
            return false;
        }
        if ($lastFetched === null) {
            return true;
        }

        return !($lastFetched[0] <= $start && $end <= $lastFetched[1]);
    }

    /**
     * The cards loaded inside the visible window — widened by $overscanRows, the
     * same way you page — keyed by their ABSOLUTE index. This is the iteration an
     * owner otherwise hand-rolls as
     * `for ($i = $start; $i <= $end; $i++) { $grid->item($i) … }`: skeleton
     * indices are simply absent from the result, and the map is ascending.
     *
     * @return array<int, PosterCard>
     */
    public function visibleCards(int $overscanRows = 0): array
    {
        [$start, $end] = $this->visibleRange($overscanRows);

        $cards = [];
        for ($i = max(0, $start); $i <= $end; $i++) {
            $card = $this->items[$i] ?? null;
            if ($card !== null) {
                $cards[$i] = $card;
            }
        }

        return $cards;
    }

    /**
     * The absolute indices inside the visible window that still need a poster,
     * so an owner queues exactly those async fills and nothing else:
     *
     *     foreach ($grid->indicesNeedingPoster(overscanRows: 1) as $index) {
     *         // load the poster for $grid->item($index), splice back withItem()
     *     }
     *
     * An index qualifies when a card is loaded there, that card has nothing to
     * paint yet ({@see PosterCard::hasPoster()} spans both fill modes — inline
     * ANSI, or an overlay with a marker id to address it), and $isFillable agrees
     * a poster can be sourced for it. The default $isFillable is "the card names
     * a poster URL"; a supplied predicate REPLACES that default rather than adding
     * to it, so pass your own rule when the URL is discovered lazily (a detail
     * fetch first — then return true for every card) or when your transport policy
     * rejects some URLs outright (a card the owner cannot fetch should keep its
     * skeleton instead of being queued on every scroll).
     *
     * $isCached is an optional pre-flight probe, typically a disk-cache lookup
     * keyed by url + width + height + render protocol. It changes nothing about
     * WHAT the finished frame looks like; it lets the owner skip queueing an index
     * whose bytes already sit in the cache (and would therefore resolve
     * synchronously anyway), turning a per-cell promise round-trip into a no-op.
     *
     * Deliberately renderer-agnostic: no image protocol, URL scheme, host
     * allow-list, SSRF rule or concurrency policy is encoded here. Those are the
     * calling application's transport domain; this method only knows the grid's
     * own geometry — which cells are on screen, and which of them are still empty.
     *
     * @param (callable(PosterCard): bool)|null $isFillable defaults to "has a non-empty posterUrl"
     * @param (callable(PosterCard): bool)|null $isCached   defaults to "nothing is cached"
     *
     * @return list<int> absolute indices needing a poster, ascending
     */
    public function indicesNeedingPoster(
        int $overscanRows = 0,
        ?callable $isFillable = null,
        ?callable $isCached = null,
    ): array {
        $isFillable ??= static fn (PosterCard $card): bool => $card->posterUrl !== null && $card->posterUrl !== '';

        $pending = [];
        foreach ($this->visibleCards($overscanRows) as $index => $card) {
            if ($card->hasPoster() || !$isFillable($card) || ($isCached !== null && $isCached($card))) {
                continue;
            }
            $pending[] = $index;
        }

        return $pending;
    }

    // ---- geometry / accessors ------------------------------------------

    public function columns(): int
    {
        return max(1, intdiv($this->cols + $this->hSpacing, $this->cardWidth + $this->hSpacing));
    }

    public function visibleRows(): int
    {
        return max(1, intdiv($this->rows + $this->vSpacing, $this->cellHeight() + $this->vSpacing));
    }

    public function totalRows(): int
    {
        return $this->total <= 0 ? 0 : intdiv($this->total - 1, $this->columns()) + 1;
    }

    public function cellHeight(): int
    {
        return $this->posterHeight + 2;
    }

    public function total(): int
    {
        return $this->total;
    }

    /**
     * How many loaded cards sit INSIDE the current total. Entries the host
     * spliced past the end of the list (then shrank withTotal) stay in the
     * sparse map for the next widening, but they are not loaded content of
     * this collection — counting them over-reported progress.
     */
    public function loadedCount(): int
    {
        $count = 0;
        foreach ($this->items as $index => $card) {
            if ($index < $this->total) {
                $count++;
            }
        }

        return $count;
    }

    public function cursorIndex(): int
    {
        return $this->cursor;
    }

    public function cursorRow(): int
    {
        return intdiv($this->cursor, $this->columns());
    }

    public function scrollRow(): int
    {
        return $this->scrollRow;
    }

    /**
     * The loaded card at an absolute index, or NULL for an index the host has
     * not spliced in yet (a skeleton cell — which is still a hit-testable
     * `cell:<index>` zone by design, so clicking an unloaded slot works).
     */
    public function item(int $index): ?PosterCard
    {
        return $this->items[$index] ?? null;
    }

    /** The card under the cursor, or NULL when that slot has not been fetched. */
    public function cursorCard(): ?PosterCard
    {
        return $this->items[$this->cursor] ?? null;
    }

    /**
     * The grid's own position readout — "  (3/12)" in the Rail header's shape,
     * or `''` for an empty grid. The grid frame is deliberately chrome-free
     * (every row is cell geometry the owner composes), so unlike Rail it prints
     * no heading: the composing screen places this string where it belongs
     * (before this seam, the 2-D view had no way to tell the user where they
     * were). The bytes come from the one shared {@see positionString()} home
     * so grid and rail can never drift apart (sugar-gallery-045).
     */
    public function positionText(): string
    {
        if ($this->total <= 0) {
            return '';
        }

        return self::positionString($this->cursor + 1, $this->total);
    }

    /**
     * One home for the padded `(n/total)` counter: two-space gutter, one-based
     * position, digits never localised — built here and only here (grid print
     * path and Rail header alike delegate).
     */
    public static function positionString(int $oneBased, int $total): string
    {
        return '  (' . $oneBased . '/' . $total . ')';
    }

    /**
     * Does the configured cell geometry actually fit a viewport? columns()
     * and visibleRows() floor at one, so a sub-cell viewport still renders —
     * and silently LIES about what is visible. This is
     * the detection seam callers want before laying a screen around the grid;
     * the grid keeps its floor rather than collapsing frames to blank.
     * Defaults to the grid's own current viewport.
     */
    public function fitsViewport(?int $cols = null, ?int $rows = null): bool
    {
        $cols ??= $this->cols;
        $rows ??= $this->rows;

        return $cols >= $this->cardWidth && $rows >= $this->cellHeight();
    }

    public function isEmpty(): bool
    {
        return $this->total <= 0;
    }

    /**
     * The localised empty-state notice (lang key `grid.empty`) for owners that
     * paint one. {@see render()} itself stays silent on an empty grid — it
     * returns `''` because no geometry was reserved for a message, and the
     * frame contract (exactly viewport-wide rows or nothing) outranks the
     * nicety; this accessor exists so the sentence is not copy-pasted per app,
     * and it resolves live so a T::setLocale() mid-session is honoured.
     */
    public static function emptyMessage(): string
    {
        return Lang::t('grid.empty');
    }

    // ---- rendering -----------------------------------------------------

    /**
     * Render the visible rows. The cell at the cursor is highlighted only when
     * $focused (so an unfocused grid shows no cursor). When a {@see ZoneManager}
     * is given, each real cell is wrapped as zone id `cell:<index>` for mouse
     * hit-testing — the caller scans the assembled frame and resolves clicks.
     *
     * @return string the framed rows, or `''` when the grid is empty
     *                (`total() === 0` — nothing is reserved, nothing is drawn;
     *                the owner paints its own empty-state).
     */
    public function render(bool $focused = true, ?ZoneManager $zones = null): string
    {
        if ($this->total <= 0) {
            return '';
        }

        $cols = $this->columns();
        $vis = $this->visibleRows();
        $totalRows = $this->totalRows();

        $rowBlocks = [];
        for ($r = $this->scrollRow; $r < $this->scrollRow + $vis && $r < $totalRows; $r++) {
            $cells = [];
            for ($c = 0; $c < $cols; $c++) {
                $idx = $r * $cols + $c;
                $cells[] = $this->renderCell($idx, $focused && $idx === $this->cursor, $zones);
            }
            $rowBlocks[] = Layout::joinHorizontalWithSpacing(0.0, $this->hSpacing, ...$cells);
        }

        return $rowBlocks === [] ? '' : Layout::joinVerticalWithSpacing(0.0, $this->vSpacing, ...$rowBlocks);
    }

    private function renderCell(int $idx, bool $focused, ?ZoneManager $zones): string
    {
        if ($idx >= $this->total) {
            // A trailing slot in the last partial row — keep the grid square.
            return $this->blankCell();
        }

        $card = $this->items[$idx] ?? null;
        if ($card === null) {
            // M6: the focused cursor must survive into an unloaded cell — end()
            // and friends sync onto an index whose art has not been fetched yet,
            // and a focus-blind skeleton silently swallowed the marker.
            $body = $this->skeletonCell($focused);
        } else {
            // sugar-gallery-003: key first, consult the memo, render only on
            // the miss. The old shape passed $card->render(...) inside box()'s
            // argument list, where PHP evaluates it before any cache is ever
            // consulted — a warm frame paid the full per-cell render (COW body
            // rows, strip-then-truncate title) for a box it then discarded.
            //
            // M8/m19: the untrusted-for-marked-frames law enforced at the choke
            // point where text becomes a click-target. VERBATIM poster/styled-
            // title bytes may carry forged U+E000/U+E001 zone sentinels; box()
            // sweeps them BEFORE fitting (so width accounting and the emitted
            // frame stay consistent) and before marking, and it does so ONCE —
            // the sweep rides the cached block (sugar-gallery-047) — which
            // means a hostile card can neither mint a phantom `cell:` zone nor
            // spoof another cell's id into a duplicate-zone throw on the app's
            // click path. The hit path returns that already-swept block.
            $contentKey = $card->renderMemoKey($focused, $this->cardWidth, $this->posterHeight)
                ?? $this->failedCellKey($card, $focused);
            $boxed = $this->cachedBox($this->boxKey($contentKey));
            if ($boxed === null) {
                $block = $card->render($focused, $this->cardWidth, $this->posterHeight);
                $boxed = $this->box($block, $contentKey);
            }

            $body = $boxed;
        }

        return $zones !== null ? $zones->mark('cell:' . $idx, $body) : $body;
    }

    /**
     * Normalise a card render to exactly cardWidth × cellHeight *visual* cells:
     * clip/pad the line count to cellHeight and every line (ANSI-aware) to
     * cardWidth, so an over- or under-sized poster can never inflate its column
     * and break grid alignment.
     *
     * The forged-sentinel sweep rides the cached block: it runs here, before
     * fitting, so width accounting sees the bytes the frame will emit. The
     * optional {@see PosterCard::renderMemoKey()} content key lets a card-name
     * its exact render instead of paying a second full-art md5 every frame
     * (sugar-gallery-047); without one, the length+hash guard below still keys
     * the memo — same bytes, same key.
     */
    /**
     * Full memo key of a boxed cell: the content identity (a card's
     * {@see PosterCard::renderMemoKey()}, a failed card's
     * {@see failedCellKey()}, a skeleton's or blank's dimension-only key,
     * or box()'s length+hash fallback) plus the geometry the box pads or
     * truncates to. ONE construction site, and every consult-before-work
     * fast path runs it through {@see cachedBox()} — a fast path that
     * looked up keys nothing ever stores is worse than no fast path.
     */
    private function boxKey(string $contentKey): string
    {
        return $contentKey . '|' . $this->cardWidth . '|' . $this->cellHeight();
    }

    /**
     * The two-door memo consult: the injected store when one is wired, else
     * the process-wide static (P3-13b's law — injection REPLACES the static
     * path, it never layers under it). ONE spelling shared by box(),
     * skeletonCell()'s consult-before-generate route, blankCell()'s and
     * renderCell()'s render-on-miss route (sugar-gallery-003), so no consult
     * site can drift from what the store sites write.
     */
    private function cachedBox(string $fullKey): ?string
    {
        if ($this->cache !== null) {
            return $this->cache->get($fullKey);
        }

        return self::$boxCache[$fullKey] ?? null;
    }

    private function box(string $block, ?string $contentKey = null): string
    {
        $key = $this->boxKey($contentKey ?? 'h|' . strlen($block) . '|' . md5($block));
        $boxed = $this->cachedBox($key);
        if ($boxed !== null) {
            return $boxed;
        }

        $width = $this->cardWidth;
        $height = $this->cellHeight();
        $lines = explode("\n", AnsiGuard::stripSentinels($block));

        if (count($lines) > $height) {
            $lines = array_slice($lines, 0, $height);
        }
        $lineCount = count($lines);
        while ($lineCount < $height) {
            $lines[] = '';
            $lineCount++;
        }

        foreach ($lines as $i => $line) {
            $w = Width::string($line);
            if ($w > $width) {
                $lines[$i] = Width::truncateAnsi($line, $width);
            } elseif ($w < $width) {
                $lines[$i] = Width::padRight($line, $width);
            }
        }

        $boxed = implode("\n", $lines);

        if ($this->cache !== null) {
            $this->cache->set($key, $boxed);

            return $boxed;
        }

        self::$boxCache = RenderMemo::evictIfFull(self::$boxCache);
        self::$boxCache[$key] = $boxed;

        return $boxed;
    }

    /**
     * Drop the shared boxed-cell memo, returning how many entries were cleared.
     * The counterpart to {@see PosterCard::clearFitCache()}: the cache is
     * self-bounding ({@see BOX_CACHE_CAP}), but a long-lived program can call
     * this to reclaim memory eagerly. Purely an optimization — never changes a
     * single rendered byte.
     */
    public static function clearBoxCache(): int
    {
        $count = count(self::$boxCache);
        self::$boxCache = [];

        return $count;
    }

    private function skeletonCell(bool $focused = false): string
    {
        // sugar-gallery-045: unloaded cells ARE the majority of a scrolled
        // library, and every one of them is the same two numbers plus a
        // focus bit — keying the memo on the dimensions (the box suffix
        // carries cardWidth/cellHeight) lets a warm frame return the cached
        // block from an isset() instead of paying str_repeat, array_fill,
        // implode and a full-content md5 per cell per frame. Generation runs
        // only on the miss path, so the bytes are unchanged by construction.
        $contentKey = 'k|' . ($focused ? 'f' : '-');
        $boxed = $this->cachedBox($this->boxKey($contentKey));
        if ($boxed !== null) {
            return $boxed;
        }

        // The focus marker replaces the first skeleton cell rather than adding
        // one, so the row stays exactly cardWidth wide (the grid invariant).
        $row = $focused
            ? '▸' . str_repeat('░', max(0, $this->cardWidth - 1))
            : str_repeat('░', $this->cardWidth);
        $rows = array_fill(0, $this->posterHeight, $row);

        return $this->box(implode("\n", $rows), $contentKey);
    }

    /**
     * The stable box-memo key for a FAILED cell. {@see PosterCard::renderMemoKey()}
     * answers null for these by design — the notice line resolves through Lang
     * at draw time and must stay locale-live — but "live" means the key names
     * the locale, not that the whole rendered block is re-hashed every frame
     * (sugar-gallery-063). Geometry rides the {@see boxKey()} suffix like every
     * other cell; focus, the discriminated title field and the progress leg
     * mirror renderMemoKey()'s own composition so the partition over failed
     * cells matches the bytes render() emits — two identical failures share
     * one entry, two distinct titles never do. Deliberately NOT the finding's
     * literal `'f|w|h|' + locale` sketch: that collides same-geometry failed
     * cards with different titles, and a key that moves a rendered byte is
     * out of the question.
     */
    private function failedCellKey(PosterCard $card, bool $focused): string
    {
        $titleField = $card->styledTitle !== null ? 'S' . $card->styledTitle : 'P' . $card->title;

        return 'f|' . T::locale() . '|' . ($focused ? 'f' : '-')
            . '|t' . md5($titleField)
            . ($card->progress !== null ? '|p' . $card->progress : '');
    }

    private function blankCell(): string
    {
        // sugar-gallery-061: the one per-cell branch that never touched the
        // memo — a trailing slot of a partial last row is pure dimensions, so
        // it rides box() under a dimension-only key (boxKey() appends
        // cardWidth/cellHeight) and the blank block is constructed only on
        // the miss path. The block box() fits is already exactly
        // cardWidth × cellHeight spaces, so the memo stores and returns the
        // same bytes the old per-frame rebuild emitted.
        $boxed = $this->cachedBox($this->boxKey('b'));
        if ($boxed !== null) {
            return $boxed;
        }

        return $this->box(implode("\n", array_fill(0, $this->cellHeight(), str_repeat(' ', $this->cardWidth))), 'b');
    }

    // ---- internals -----------------------------------------------------

    /**
     * Clamp the cursor into range and scroll the viewport the minimum needed to
     * keep the cursor's row visible. Returns the receiver unchanged when nothing
     * moves, so callers can cheaply detect "no-op" by identity.
     */
    private function synced(int $cursor): self
    {
        if ($this->total <= 0) {
            // An empty grid has no window to keep — reset rather than freeze
            // a stale cursor/scroll that would resurface (wrongly) after the
            // next withTotal() widens the list again.
            if ($this->cursor === 0 && $this->scrollRow === 0) {
                return $this;
            }

            $clone = clone $this;
            $clone->cursor = 0;
            $clone->scrollRow = 0;

            return $clone;
        }

        $cursor = max(0, min($this->total - 1, $cursor));

        $cols = $this->columns();
        $vis = $this->visibleRows();
        $row = intdiv($cursor, $cols);
        $maxScroll = max(0, $this->totalRows() - $vis);

        $scroll = $this->scrollRow;
        if ($row < $scroll) {
            $scroll = $row;
        } elseif ($row >= $scroll + $vis) {
            $scroll = $row - $vis + 1;
        }
        $scroll = max(0, min($scroll, $maxScroll));

        if ($cursor === $this->cursor && $scroll === $this->scrollRow) {
            return $this;
        }

        $clone = clone $this;
        $clone->cursor = $cursor;
        $clone->scrollRow = $scroll;

        return $clone;
    }
}
