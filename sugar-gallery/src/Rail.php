<?php

declare(strict_types=1);

namespace SugarCraft\Gallery;

use InvalidArgumentException;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Zones\Manager as ZoneManager;
use SugarCraft\Style\Layout;

/**
 * A horizontal carousel of {@see PosterCard}s with a title, a cursor, and a
 * scroll offset. Immutable; the owning model moves the cursor and swaps in
 * loaded posters. Use a {@see PosterGrid} instead when you need a 2-D,
 * virtualized view of a large collection.
 */
final readonly class Rail
{
    /**
     * @internal The canonical state surface is {@see cursorIndex()} /
     *     {@see scrollIndex()} (sugar-gallery-049). These public readonly
     *     props stay for byte-compatible property reads and snapshot
     *     carriers — new readers go through the accessors.
     */
    public readonly int $cursor;

    /** @internal Canonical surface is {@see scrollIndex()}; see {@see $cursor}. */
    public readonly int $scroll;

    /**
     * The main path through the constructor is "restore a saved (cursor, scroll)
     * pair",
     * so the constructor CLAMPS rather than validates: the cursor lands inside
     * [0, count-1] and the scroll at or below it, instead of a stale restore
     * printing e.g. "(1000/2)" with a phantom empty row. Every with*-carrier
     * rides the same clamp via {@see carrying()};
     * the render-time window re-clamp in {@see windowedScroll()} still handles
     * perRow changes between moves.
     *
     * @param list<PosterCard> $cards
     * @param array{railWidth:int, cardWidth:int, spacing:int}|null $geometry
     *                          Optional stored layout (see {@see withGeometry()});
     *                          null until a host stores one. Validated at
     *                          admission — the tuple is checked key-by-key
     *                          before it is stored (sugar-gallery-036).
     * @throws InvalidArgumentException when $cards violates the shared card-map
     *         shape law (int keys, PosterCard values) or the list law
     *         (sequential keys from 0 — sugar-gallery-006: focus lookup is
     *         key-addressed while painting is positional, so a gapped map
     *         desynchronises the two), or when $geometry is a partial,
     *         non-int or negative tuple — admission-time, naming
     *         this entry point (sugar-gallery-003, sugar-gallery-036).
     *
     * The list's shape law runs ONCE at this boundary; carries that keep the
     * list ride the trusted clone in {@see carrying()} (sugar-gallery-024),
     * so a keystroke never re-walks N cards.
     */
    public function __construct(
        public string $title,
        public array $cards = [],
        int $cursor = 0,
        int $scroll = 0,
        public ?array $geometry = null,
    ) {
        PosterCard::assertCardList('Rail::__construct', $cards, requireList: true);
        self::assertGeometry($geometry);

        [$this->cursor, $this->scroll] = self::clampedWindow($cursor, $scroll, $this->cards);
    }

    /**
     * The ONE window-clamp law (sugar-gallery-024): cursor lands inside
     * [0, count-1], scroll at or below the cursor — shared by the constructor
     * and every carrying() rebuild so they can never disagree (windowedScroll()
     * is the same single-source precedent for the render-time window).
     *
     * @param list<PosterCard> $cards
     *
     * @return array{int, int}
     */
    private static function clampedWindow(int $cursor, int $scroll, array $cards): array
    {
        $last = $cards === [] ? 0 : count($cards) - 1;
        $cursor = max(0, min($last, $cursor));

        return [$cursor, max(0, min($cursor, $scroll))];
    }

    /**
     * Admission gate for the stored geometry tuple (sugar-gallery-036): the
     * constructor validated $cards but took $geometry on faith, so a hostile
     * partial array like `['railWidth' => 80]` survived until moveCursor()
     * raw-read the missing keys — undefined-index warnings plus a TypeError
     * from perRow(). Refuse the whole tuple at construction, naming the entry
     * point; null stays legal (no stored geometry yet).
     *
     * @param array<array-key, mixed>|null $geometry
     */
    private static function assertGeometry(?array $geometry): void
    {
        if ($geometry === null) {
            return;
        }

        foreach (['railWidth', 'cardWidth', 'spacing'] as $key) {
            if (!array_key_exists($key, $geometry)) {
                throw new InvalidArgumentException(
                    "Rail::__construct(): geometry is missing the '{$key}' key — pass the full ['railWidth', 'cardWidth', 'spacing'] tuple (see withGeometry()).",
                );
            }

            $value = $geometry[$key];
            if (!is_int($value)) {
                throw new InvalidArgumentException(
                    "Rail::__construct(): geometry['{$key}'] must be int, " . get_debug_type($value) . ' given.',
                );
            }

            if ($value < 0) {
                throw new InvalidArgumentException(
                    "Rail::__construct(): geometry['{$key}'] must be non-negative, {$value} given.",
                );
            }
        }
    }

    /** Canonical factory — mirrors the public constructor. */
    public static function new(string $title, array $cards = [], int $cursor = 0, int $scroll = 0, ?array $geometry = null): self
    {
        return new self($title, $cards, $cursor, $scroll, $geometry);
    }

    /**
     * Store the layout tuple (`railWidth`, `cardWidth`, `spacing`) on the rail
     * so `moveCursor()` can derive its window without the host re-threading
     * the numbers (sugar-gallery-001). Additive: explicit call-site values
     * always win, and `render()` keeps taking its own geometry — this stores
     * the same three numbers in ONE place for the zero-arg move path.
     */
    public function withGeometry(int $railWidth, int $cardWidth, int $spacing = 2): self
    {
        return $this->carrying([
            'geometry' => ['railWidth' => $railWidth, 'cardWidth' => $cardWidth, 'spacing' => $spacing],
        ]);
    }

    /**
     * The one carrier law (mirrors PosterCard::carrying() and, for the
     * rebuild, PosterGrid::synced()'s clone path): every with-family and
     * move-family mutator goes through a full state snapshot plus named
     * overrides, so a field added to the constructor can never be silently
     * dropped by a hand-rolled positional reconstruction again. The snapshot
     * rides get_object_vars($this) — the field list has ONE source of truth,
     * the properties themselves (sugar-gallery-021); the old hand-spelled
     * copy of it could drift the moment a sixth field landed.
     *
     * Cost law (sugar-gallery-024): the O(N) card-list admission stays at the
     * boundaries — the constructor and withCards()/withCard() ingress — and a
     * carry that keeps the list rides the trusted clone instead of `new self`
     * re-walking every card on every keystroke. Identical-state carries return
     * the receiver unchanged, the same identity law PosterGrid::synced()
     * follows. Geometry overrides still pass the admission gate — it is a
     * scalar tuple check, not a list walk.
     *
     * @param array<string, mixed> $overrides
     */
    private function carrying(array $overrides): self
    {
        foreach ($overrides as $name => $value) {
            if (!property_exists(self::class, (string) $name)) {
                throw new InvalidArgumentException(sprintf(
                    'Rail::carrying(): "%s" is not a constructor field of %s.',
                    (string) $name,
                    self::class,
                ));
            }
        }

        $state = array_merge(get_object_vars($this), $overrides);

        if (array_key_exists('geometry', $overrides) && $overrides['geometry'] !== $this->geometry) {
            self::assertGeometry($state['geometry']);
        }

        $cardsReplaced = array_key_exists('cards', $overrides);
        if (!$cardsReplaced
            && $state['title'] === $this->title
            && $state['cursor'] === $this->cursor
            && $state['scroll'] === $this->scroll
            && $state['geometry'] === $this->geometry
        ) {
            return $this;
        }

        [$state['cursor'], $state['scroll']] = self::clampedWindow(
            (int) $state['cursor'],
            (int) $state['scroll'],
            $state['cards'],
        );

        $queue = &self::carryStateRef();
        $queue = $state;

        try {
            return clone $this;
        } finally {
            $queue = null;
        }
    }

    /**
     * A `readonly class` forbids mutable static properties, so the snapshot
     * {@see carrying()} hands to {@see __clone()} lives in a by-reference
     * method-static — the same form PosterCard::fitCacheRef() gives the
     * process-wide fitted-body memo (sugar-gallery-024).
     *
     * @return array<string, mixed>|null
     */
    private static function &carryStateRef(): ?array
    {
        static $state = null;

        return $state;
    }

    /**
     * Consumes the carry queue (sugar-gallery-024). A queue-less clone — an
     * external `clone $rail` — stays a byte-identical copy, exactly as before:
     * readonly props are re-initialisable inside __clone, which is what lets
     * the trusted carry path bypass the constructor's admission re-walk.
     */
    protected function __clone(): void
    {
        $state = self::carryStateRef();
        if ($state === null) {
            return;
        }

        $this->title = $state['title'];
        $this->cards = $state['cards'];
        $this->cursor = $state['cursor'];
        $this->scroll = $state['scroll'];
        $this->geometry = $state['geometry'];
    }

    /**
     * Replace the card list; the constructor clamp pulls cursor/scroll back
     * into range for the new list. The shared card-map shape law refuses bad
     * maps at this ingress, naming withCards() (sugar-gallery-003), and the
     * list leg refuses gapped ones (sugar-gallery-006).
     *
     * @param list<PosterCard> $cards
     */
    public function withCards(array $cards): self
    {
        return $this->carrying(['cards' => PosterCard::assertCardList('Rail::withCards', $cards, requireList: true)]);
    }

    /**
     * Replace a single card by id (e.g. when its poster finishes loading).
     * A card whose id is not in the list is a silent no-op: the RECEIVER
     * comes back unchanged — the same identity law synced() and
     * withoutItemsOutside() follow; RailTest pins the silent no-op.
     * No admission re-walk (sugar-gallery-024): the receiver's list was
     * admitted at its ingress, and replacing an int-keyed slot with a
     * PosterCard-typed value keeps that shape by induction.
     */
    public function withCard(PosterCard $card): self
    {
        $cards = $this->cards;
        foreach ($cards as $i => $existing) {
            if ($existing->id === $card->id) {
                $cards[$i] = $card;

                return $this->carrying(['cards' => $cards]);
            }
        }

        return $this;
    }

    /** Return a copy with a different title (immutable+fluent). */
    public function withTitle(string $title): self
    {
        return $this->carrying(['title' => $title]);
    }

    /**
     * The cursor position as a method — the grid-shaped read so generic host
     * code can ask any viewport for its position the same way
     * (`$grid->cursorIndex()` / `$rail->cursorIndex()`); delegates to the
     * public readonly prop (sugar-gallery-044). This accessor — not the
     * prop — is THE canonical state surface (sugar-gallery-049).
     */
    public function cursorIndex(): int
    {
        return $this->cursor;
    }

    /** The first painted row, grid-shaped read; see {@see cursorIndex()}. Canonical surface like its sibling (sugar-gallery-049). */
    public function scrollIndex(): int
    {
        return $this->scroll;
    }

    /**
     * Return a copy with a different cursor, clamped to [0, count-1].
     * Scroll is clamped to at most the cursor so the card stays visible.
     * To restore an arbitrary (cursor, scroll) pair, construct the rail
     * directly: `new Rail($title, $cards, $cursor, $scroll)` (or {@see new()},
     * same signature) — the constructor applies the SAME clamp, so a stale
     * pair degrades to the nearest legal window rather than rendering lies.
     */
    public function withCursor(int $cursor): self
    {
        return $this->carrying(['cursor' => $cursor]);
    }

    public function focusedCard(): ?PosterCard
    {
        return $this->cards[$this->cursor] ?? null;
    }

    public function isEmpty(): bool
    {
        return $this->cards === [];
    }

    /**
     * Does the stored (or given) geometry actually fit the rail? perRow()
     * floors at one, so a rail narrower than a single card still renders —
     * and silently LIES about what is visible (sugar-gallery-016). This is
     * the detection seam a host wants before laying a screen around the
     * rail; the rail keeps its floor and clamps an over-wide column into
     * itself at paint rather than collapsing to blank, mirroring
     * {@see PosterGrid::fitsViewport()}. Defaults to the rail's stored
     * geometry; explicit arguments always win.
     *
     * @throws InvalidArgumentException when no geometry is stored and an
     *         argument is omitted — the same remedy-naming law as
     *         {@see moveCursor()}.
     */
    public function fitsViewport(?int $railWidth = null, ?int $cardWidth = null): bool
    {
        if ($railWidth === null || $cardWidth === null) {
            if ($this->geometry === null) {
                throw new InvalidArgumentException(
                    'Rail::fitsViewport() needs $railWidth/$cardWidth arguments or stored geometry — pass them or build the rail via withGeometry() first',
                );
            }
            $railWidth ??= $this->geometry['railWidth'];
            $cardWidth ??= $this->geometry['cardWidth'];
        }

        return max(1, $railWidth) >= max(4, $cardWidth);
    }

    /**
     * Move the cursor by $delta, scrolling so it stays visible. Omit $perRow
     * to use the stored geometry set by {@see withGeometry()}; an explicit
     * $perRow always wins (override). With no stored geometry and no
     * argument, the call fails loud naming both remedies.
     */
    public function moveCursor(int $delta, ?int $perRow = null): self
    {
        if ($this->cards === []) {
            return $this;
        }

        if ($perRow === null) {
            if ($this->geometry === null) {
                throw new InvalidArgumentException(
                    'Rail::moveCursor() needs a $perRow argument or stored geometry — pass $perRow or build the rail via withGeometry() first',
                );
            }
            $perRow = self::perRow($this->geometry['railWidth'], $this->geometry['cardWidth'], $this->geometry['spacing']);
        }

        // sugar-gallery-037: saturate BEFORE the addition, mirroring
        // PosterGrid::forward() — at sentinel deltas the raw sum
        // $this->cursor + $delta overflows int into float, and every strict
        // int consumer downstream (the carrier, the promoted props) would
        // TypeError on it. The comparison form keeps every reachable branch
        // on int arithmetic; the max/min belt re-clamps the ordinary path.
        $last = count($this->cards) - 1;
        $cursor = $this->cursor <= $last - $delta ? $this->cursor + $delta : $last;
        $cursor = max(0, min($last, $cursor));

        return $this->carrying([
            'cursor' => $cursor,
            'scroll' => self::windowedScroll($cursor, $this->scroll, max(1, $perRow)),
        ]);
    }

    /**
     * The minimum scroll that keeps $cursor inside a $perRow-wide window —
     * the ONE copy of this math, shared by {@see moveCursor()} and the
     * render-time re-clamp. The result is always >= 0, so a rail constructed
     * with a
     * negative scroll normalises on the first move as well as on render.
     */
    private static function windowedScroll(int $cursor, int $scroll, int $perRow): int
    {
        if ($cursor < $scroll) {
            return max(0, $cursor);
        }

        if ($cursor >= $scroll + $perRow) {
            return max(0, $cursor - $perRow + 1);
        }

        return max(0, $scroll);
    }

    /**
     * How many cards of $cardWidth fit in $railWidth at $spacing gap. The
     * clamps here are the ONE row-fit law: they mirror the grid's constructor
     * floors (`cardWidth ≥ 4`) and the rail's render-head clamps, so direct
     * callers and `render()` can never disagree about the window (each card
     * paints at 4 cells minimum no matter what it is asked for — a perRow
     * computed from an unfloored cardWidth promises more slots than fit).
     */
    public static function perRow(int $railWidth, int|CardSize $cardWidth, ?int $spacing = null): int
    {
        if ($cardWidth instanceof CardSize) {
            $spacing ??= $cardWidth->hSpacing();
            $cardWidth = $cardWidth->width();
        }
        $spacing ??= 2;
        return max(1, intdiv(max(1, $railWidth) + max(0, $spacing), max(4, $cardWidth) + max(0, $spacing)));
    }

    /**
     * Paint the rail: the heading line, then the windowed cards joined at
     * $spacing. The heading is swept by AnsiGuard::stripControls(); the card
     * bodies are NOT swept — if zones mark the same frame, run the rail's
     * output through AnsiGuard::stripSentinels() before composing it
     * (sugar-gallery-033: a forged C1 zone sentinel in un-trusted poster art
     * would otherwise ride the join into the owner's marker scan).
     *
     * Passing $zones marks one `rail:<absolute index>` zone per visible row,
     * mirroring the grid's per-cell marking shape (sugar-gallery-053); the
     * empty-rail frame has no rows, so no zones are marked. The ids are
     * absolute card indices, stable across scroll frames.
     */
    public function render(int $railWidth, bool $focused, int|CardSize $cardWidth, ?int $posterHeight = null, ?int $spacing = null, ?ZoneManager $zones = null): string
    {
        $size = CardSize::from($cardWidth, $posterHeight, $spacing);
        $cardWidth = $size->width();
        $posterHeight = $size->height();
        $spacing = $spacing ?? $size->hSpacing();
        // Clamp the degenerate edges ONCE, at the method head, and let every
        // use below ride the clamped values (sugar-gallery-005/-021: the
        // header floored the rail while perRow() ran raw, so railWidth=60 at
        // cardWidth=2 painted 88-cell rows — fifteen 4-wide cards the
        // unfloored division happily promised). These are the same floors
        // PosterGrid::new() enforces at construction; perRow() re-applies
        // them for direct callers.
        $railWidth = max(1, $railWidth);
        $cardWidth = max(4, $cardWidth);
        $spacing = max(0, $spacing);

        $count = count($this->cards);
        // The rail title rides the SAME trust boundary the plain card title
        // documents: titles are DB/server-sourced, so the exact scanner
        // PosterCard::render() runs ({@see AnsiGuard::stripControls()}) gates
        // the heading too — a server-returned title can move no cursor, clear
        // no screen, and smuggle no OSC-8 hyperlink into the frame.
        // Both header lines are then clamped to $railWidth so an over-long
        // title cannot overflow the rail (the width twin of the README's
        // exact-width invariant).
        $prefix = ($focused ? '●' : '○') . ' ';
        $counter = $count > 0 ? PosterGrid::positionString($this->cursor + 1, $count) : '';
        $title = AnsiGuard::stripControls($this->title);

        // The position/total counter is DATA, not decoration, and the yield
        // priority is single-sourced here: the TITLE gives way first (the
        // reservation trims it with room cut out for the ellipsis), then the
        // BULLET — when bullet and counter together still exceed the rail
        // with the title fully yielded, fitHead's right-truncation would eat
        // the counter tail, exactly the data the reservation exists to
        // protect (sugar-gallery-038: the reservation and the safety net
        // contradicted each other at extreme clip). The counter is last out.
        if (Width::string($prefix . $title . $counter) > $railWidth) {
            $room = $railWidth - Width::string($prefix . $counter) - 1;
            $title = $room > 0 ? Width::truncate($title, $room) . '…' : '';
            if ($counter !== '' && Width::string($prefix . $counter) > $railWidth) {
                $prefix = '';
            }
        }

        $head = self::fitHead($prefix . $title . $counter, $railWidth);

        if ($this->cards === []) {
            // The one prose string in this widget is a translation lookup,
            // not a literal (lang/ is wired into sugar-core's T registry by
            // src/Lang.php). The two-space indent
            // stays structural, outside the translated value.
            // No zones are marked on this branch — an empty rail has no rows
            // to hit (sugar-gallery-053).
            return $head . "\n" . self::fitHead('  ' . Lang::t('rail.empty'), $railWidth);
        }

        $perRow = self::perRow($railWidth, $cardWidth, $spacing);

        // Render-time scroll clamp: ensure the focused card is always inside
        // the visible window even after a stale scroll (e.g. after withCards()
        // or a railWidth/cardWidth change between moves). Same math as
        // moveCursor() via windowedScroll() — Rail is readonly, nothing mutates.
        $scroll = self::windowedScroll($this->cursor, $this->scroll, $perRow);

        $visible = array_slice($this->cards, $scroll, $perRow);

        $blocks = [];
        foreach ($visible as $offset => $card) {
            $absolute = $scroll + $offset;
            $block = $card->render($focused && $absolute === $this->cursor, $cardWidth, $posterHeight);
            // Zone parity with the grid's per-cell marking (sugar-gallery-053):
            // id is the ABSOLUTE card index, so a hit maps straight back into
            // $this->cards and the same row keeps its id across scroll frames.
            $blocks[] = $zones !== null ? $zones->mark('rail:' . $absolute, $block) : $block;
        }

        $joined = Layout::joinHorizontalWithSpacing(0.0, $spacing, ...$blocks);

        if ($cardWidth > $railWidth) {
            // sugar-gallery-016: the perRow() floor of 1 means a card wider
            // than the rail still paints — one 12-cell column on a 6-cell
            // rail — so the "every row fits the rail" invariant held only
            // while the window math promised at least one whole column.
            // Clip the overflowing rows cell-wise to the rail (the same
            // ellipsis marker fitHead() uses for the header). When
            // cardWidth <= railWidth the intdiv window above guarantees
            // every joined row already fits, so the clip never fires on the
            // normal path and existing byte-pins stay untouched.
            $joined = implode("\n", array_map(
                static fn (string $row): string => Width::clipCells($row, $railWidth),
                explode("\n", $joined),
            ));
        }

        return $head . "\n" . $joined;
    }

    /**
     * Lines {@see render()} will emit: one head line, the poster block, the
     * title row, plus a progress-bar row when ANY loaded card carries
     * progress. sugar-gallery-017: an EMPTY rail is the standing exception —
     * it paints the head line and the localised empty-state note and nothing else, so
     * the reservation is 2 for every declared poster height.
     * sugar-gallery-026 (G-4 default-leg): the height is reserved
     * from declared geometry instead of measured off a first paint — and
     * `Layout::joinHorizontalWithSpacing()` pads the uneven blocks to the
     * tallest one, so one bar anywhere raises the whole rail.
     *
     * CONSERVATIVE UPPER BOUND: the rail paints at most `perRow()` cards, so
     * a bar on an off-window card reserves a line `render()` will not paint.
     * Diff-paint owners that size a damage rect from this must clear the
     * spare line rather than trust it to carry ink.
     */
    public function frameHeight(int|CardSize $posterHeight): int
    {
        // sugar-gallery-017: the empty rail's paint is the head line plus the
        // localised empty-state note — no poster block, no title row, no bar. The
        // declared poster height scales nothing; answer before unwrapping it.
        if ($this->cards === []) {
            return 2;
        }

        if ($posterHeight instanceof CardSize) {
            $posterHeight = $posterHeight->height();
        }
        $bar = 0;
        foreach ($this->cards as $card) {
            if ($card->progress !== null) {
                $bar = 1;
                break;
            }
        }

        return 1 + max(1, $posterHeight) + 1 + $bar;
    }

    /**
     * Cap a plain (already control-stripped) header line at $max visible
     * cells, with an ellipsis on overflow — the same shape
     * PosterCard::render() uses for plain titles, so both header rows keep
     * the "every row fits the rail" invariant regardless of locale. After
     * the counter-reservation pass this is the safety net for the extreme
     * widths where chrome alone cannot fit.
     */
    private static function fitHead(string $line, int $max): string
    {
        $max = max(1, $max);

        return Width::string($line) <= $max
            ? $line
            : Width::truncate($line, max(0, $max - 1)) . '…';
    }
}
