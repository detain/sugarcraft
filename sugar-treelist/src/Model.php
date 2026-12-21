<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

use Psr\Log\LoggerInterface;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Fuzzy\ScoringProfile;

/**
 * Core list model — stores items, renders visible lines within a viewport.
 *
 * List view model. Key properties:
 * - Items are stored as {@see Item} wrappers around \Stringable values
 * - CursorOffset keeps the cursor N lines from the TOP edge of the viewport
 *   (the gap is enforced above the cursor only, render-clamped to height - 1)
 * - lineOffset controls how many lines *before* the cursor to show in the
 *   prefixer/suffixer gap — distinct from cursorOffset which is the viewport
 *   anchor; lineOffset is passed to initPrefixer()/initSuffixer() to compute
 *   relative positioning markers
 * - Wrap limits how many physical lines a multi-line item may produce
 * - Prefixer/Suffixer hooks customise per-line prefix and suffix strings
 * - LessFunc/EqualsFunc plug in external sorting/equality logic
 *
 * ## Per-instance state
 *
 * Each Model instance has its own $idCounter starting at 0. Cloned models
 * via mutate() share the counter's current value (clone is a shallow copy of
 * primitives), so two independent model instances may produce items with the
 * same ID. This is fine for display but IDs should not be used for cross-model
 * identity without coordination.
 *
 * Usage:
 * ```php
 * // one rebinding rule for everything below: every with*() returns a NEW
 * // Model — chain or rebind, the receiver is never touched.
 * $model = Model::tree() // Default gutters: join column + visible cursor marker
 *     ->withViewport(80, 24)
 *     ->withItemsFromArray(['apple', 'banana', 'cherry']);
 * echo $model->view();
 * ```
 *
 * ## Immutability
 *
 * Every fluent `with*()` setter returns a NEW Model; the receiver is never
 * touched, so rebind (or chain) each step. The carve-out is the render
 * bookkeeping: `view()` updates, and `resetPreviousFrame()` drops, the
 * row-delta memo in place — frames travel down one instance lineage, and
 * that memo is state about the SCREEN, not about item or configuration data.
 * Where a caller wants a frame without that state, `renderFrame()` is the
 * pure door: the full frame every call, memo neither read nor written.
 * The older `set*()`/`add*()`/`cursor*()` names and the verb trio
 * `removeItem()`/`clear()`/`sort()` survive as `@deprecated` one-way aliases
 * delegating to the `with*()` surface (removed in 2.0.0).
 *
 * ## Upstream chain
 *
 * Primary design source: `charmbracelet/bubbles/list` (the cursor/filter/
 * saturation surface ported here). Naming and tree-gutter vocabulary come
 * from `treilik/bubblelister`, the Go wrapper around bubbles/list this
 * component's ancestor credited.
 *
 * @see https://github.com/charmbracelet/bubbles/tree/main/list
 * @see https://github.com/treilik/bubblelister
 */
final class Model
{
    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /**
     * Upper bound for a single viewport dimension. Guards view()/lines() —
     * which lay out up to width × height of content — against a
     * memory-exhaustion DoS from an absurd dimension. Far larger than any
     * real terminal (a few thousand cells). It is NOT the last word on the
     * prose sink: that addresses one row per viewport line and carries its
     * own, much tighter ceiling in {@see MAX_PROSE_ROWS} (sugar-treelist-015).
     */
    public const MAX_DIMENSION = 100000;

    /**
     * Upper bound for the viewport AREA (width × height) accepted by the fluent
     * setters. {@see MAX_DIMENSION} alone guards each axis independently, so
     * 100000×100000 would pass while a full repaint still tries to allocate
     * 10 billion characters — the per-axis cap does not achieve its stated
     * DoS purpose without a product cap. 4M cells ≈ 2000×2000,
     * far beyond any real terminal while keeping a full repaint comfortably cheap.
     */
    public const MAX_TOTAL_CELLS = 4_000_000;

    /**
     * Hard ceiling on how many bytes of a single item value one frame will
     * scan (256 KB). The row budget bounds the WRAP loop, and renderItem()
     * additionally sizes its raw scan window to the budget (every displayed
     * cell costs at least one raw byte, so rows × (width + 1) + 1 is
     * provably enough) — but a huge viewport must not widen the scan without
     * limit, so this ceiling stands behind it. Without any bound, the
     * sanitize/split/expand sweeps ran O(value) no matter how small the
     * viewport: a pathological Stringable (a 4.4 MB log tail) froze the
     * frame at ~161 ms/view. When raw bytes fall outside the window the
     * item renders the window plus a loud truncation marker row.
     */
    public const MAX_ITEM_RENDER_BYTES = 262_144;

    /**
     * Hard ceiling on the rows a prose frame paints (sugar-treelist-015).
     *
     * The area guard {@see assertArea()} deliberately passes a viewport whose
     * axes multiply to nothing, so withViewport(0, MAX_DIMENSION) is accepted
     * — and the prose frame used to address one row per viewport line
     * regardless of width, emitting ~100k 'CSI row;1H … CSI K' rows (1.4 MB)
     * per view() call through the very door whose docblock says a per-axis
     * cap alone does not achieve its stated purpose. The frame is bounded by
     * this constant instead: 4096 rows is still far beyond any real terminal,
     * so no usable frame is shortened by it.
     */
    public const MAX_PROSE_ROWS = 4096;

    /**
     * Narrowest content column a GUTTERED viewport may paint (sugar-
     * treelist-039). With the shipped tree() gutters the reservation is
     * 7-8 cells, so viewport widths 8-10 used to paint 1-3-cell content
     * columns: every item reduced to one or two characters plus its
     * truncation marker - a wall of clipped slivers, arguably worse than
     * the refusal that already fired one cell narrower. Such a frame now
     * raises `list.no_content_width` too, and the sentence's claim (the
     * gutters consume the whole viewport) stays true across the widened
     * range: what is left is not a usable column. The floor is
     * gutter-scoped - a host that attached no gutters and asked for a
     * 2-cell pane made that choice itself, and the pinned gutterless
     * contract keeps rendering (testGutterlessNarrowViewportIsNotARefusal).
     */
    public const MIN_CONTENT_WIDTH = 4;

    /**
     * Exception code carried by every refusal THIS library raises whose
     * message is frame copy the library authored (the gutter-overrun refusal
     * today). view()'s sink paints a marked message and replaces anything
     * else with the neutral `list.render_failed` sentence, so a host
     * callable's developer-facing text can never become UI copy
     * (sugar-treelist-001). Private and deliberately outside anything a host
     * would type by hand.
     */
    private const PROSE_REFUSAL_CODE = 0x544C5246; // "TLRF"

    // Configuration is PRIVATE: every field below has a guarded fluent setter
    // and a bare accessor, so no write can bypass
    // assertDimension()/assertArea()/sgrCodes()/the filter bookkeeping. A
    // public surface would let `$m->width = 1_000_000` skip the guards and
    // let `$m->filterFn = ...` desynchronise items/originalItems.

    private int $width  = 80;  // viewport width in cells
    private int $height = 24;  // viewport height in lines
    private int $cursorOffset = 5;  // gap between cursor and viewport edge
    private int $lineOffset = 5;    // how many lines before cursor to show
    private int $wrap = 0;          // max lines per item (0 = unlimited)

    /** What one page budgets in the page movers (sugar-treelist-011). */
    private PageUnit $pageUnit = PageUnit::items;

    /** How many distinct styles the splice memo keeps (FIFO eviction). */
    private const SGR_SPLICE_MEMO_SLOTS = 4;

    /**
     * @var array<string,string>|null splice-point validation memo: up to
     *      self::SGR_SPLICE_MEMO_SLOTS (raw style => codes) pairs that
     *      passed sgrCodes' gate, keyed by exact value (sugar-treelist-058).
     *      Widened from one slot by sugar-treelist-028: hosts rendering two
     *      differently styled models alternately onto one terminal made the
     *      single pair evict each other on every row, re-paying the regex
     *      gate per line. A bent or different style string still misses it
     *      and re-pays the full check.
     */
    private static ?array $sgrSpliceMemo = null;

    /** Slot optional; once installed the comparison itself must return int. */
    private ?\Closure $lessFunc = null;

    /** Slot optional; once installed the comparison itself must return bool. */
    private ?\Closure $equalsFunc = null;

    private ?Prefixer $prefixer = null;
    private ?Suffixer $suffixer = null;

    /** Style for non-current items (ANSI string); set via withLineStyle(). */
    private string $lineStyle = '';

    /** Style for current item (ANSI string); set via withCurrentStyle(). */
    private string $currentStyle = '';

    /** Slot optional; once installed the predicate itself must return bool. */
    private ?\Closure $filterFn = null;

    private ?FilterState $filterState = null;

    /**
     * The query the active fuzzy filter was installed with, kept for the
     * filtered-to-zero frame's echo (sugar-treelist-018). A hand-wired
     * withFilterFn() predicate has no query to name, so null is the door's
     * own knowledge, not a missing state; the invariant is that this is
     * non-null only while {@see self::$filterFn} is installed.
     */
    private ?string $filterQuery = null;

    /**
     * Logger carried by the model for the render doors (sugar-treelist-043).
     * Installed via {@see self::withLogger()}; null means "log nowhere", and
     * null IS the meaning here, so no paired $XSet sentinel rides it.
     */
    private ?LoggerInterface $logger = null;

    /**
     * The optional cursor key map behind {@see self::handleKey()}
     * (sugar-treelist-013). Installed via {@see self::withKeyMap()}; null
     * means "no map: handleKey() translates nothing". The map is opt-in and
     * null is itself the meaning, so no paired $XSet sentinel rides it — the
     * same law as $logger above.
     */
    private ?KeyMap $keyMap = null;

    // -------------------------------------------------------------------------
    // Internal state
    // -------------------------------------------------------------------------

    /** @var list<Item> */
    private array $items = [];

    /** @var list<Item> */
    private array $originalItems = [];

    private int $cursorIndex = 0;
    /** Per-instance item ID counter. Cloned models inherit the counter's
     * current value, so different Model instances may produce items with
     * colliding IDs. Use itemIds() for stable in-model identity only. */
    private int $idCounter = 0;

    /**
     * Rows of the last frame emitted by view() — the row-granular delta memo.
     *
     * Each entry is one complete styled row (the exact bytes a full frame
     * would write on that screen line, SGR included). null means "no memo:
     * the next view() writes a full frame". This is render bookkeeping, not
     * item data: it never affects lines(), only the framing of view().
     *
     * @var list<string>|null
     */
    private ?array $previousRows = null;

    /** @var int|null Previous output width for resize detection */
    private ?int $prevWidth = null;

    /** @var int|null Previous output height for resize detection */
    private ?int $prevHeight = null;

    // -------------------------------------------------------------------------
    // Immutable mutation helper
    // -------------------------------------------------------------------------

    /**
     * Create a new instance by cloning and applying changes via $fn.
     *
     * Mirrors the sugar-style/Style.php mutate() pattern.
     *
     * @param callable(self): void $fn
     */
    private function mutate(callable $fn): self
    {
        $clone = clone $this;
        $fn($clone);
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    /**
     * Create a new Model with sane defaults.
     *
     * Default prefixer (DefaultPrefixer) and default suffixer (DefaultSuffixer)
     * are NOT set automatically — call withPrefixer/withSuffixer to enable them.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * The decorated happy path: {@see self::new()} plus the Default
     * prefixer/suffixer pair that nearly every real list wants (join
     * column + cursor marker, so the selection is actually visible).
     *
     * Plain new() stays deliberately undecorated — custom-gutter
     * consumers must not get gutters they then remove — but repeating
     * `setPrefixer(new DefaultPrefixer())->setSuffixer(new DefaultSuffixer())`
     * at every call site while an unconfigured list renders cursor-less
     * and silent was the lib's biggest friction (sugar-treelist-021).
     */
    public static function tree(): self
    {
        return (new self())->withTreeDefaults();
    }

    /**
     * Install the Default prefixer/suffixer pair in one clone — the
     * instance-side spelling of {@see self::tree()}, so configuration
     * already in flight can pick the defaults up mid-chain. An explicit
     * withPrefixer()/withSuffixer() still overrides afterwards.
     */
    public function withTreeDefaults(): self
    {
        return $this->mutate(function ($m): void {
            $m->prefixer = new DefaultPrefixer();
            $m->suffixer = new DefaultSuffixer();
        });
    }

    // -------------------------------------------------------------------------
    // Public API — fluent setters
    // -------------------------------------------------------------------------

    public function withWidth(int $width): self
    {
        self::assertDimension($width, 'width');
        self::assertArea($width, $this->height);
        return $this->mutate(fn($m) => $m->width = $width);
    }

    /**
     * @deprecated Renamed to {@see self::withWidth()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setWidth(int $width): self { return $this->withWidth($width); }

    public function withHeight(int $height): self
    {
        self::assertDimension($height, 'height');
        self::assertArea($this->width, $height);
        return $this->mutate(fn($m) => $m->height = $height);
    }

    /**
     * @deprecated Renamed to {@see self::withHeight()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setHeight(int $height): self { return $this->withHeight($height); }

    public function withViewport(int $width, int $height): self
    {
        self::assertDimension($width, 'width');
        self::assertDimension($height, 'height');
        self::assertArea($width, $height);
        return $this->mutate(fn($m) => [$m->width, $m->height] = [$width, $height]);
    }

    /**
     * @deprecated Renamed to {@see self::withViewport()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setViewport(int $width, int $height): self { return $this->withViewport($width, $height); }

    /**
     * Reject an out-of-range viewport dimension.
     *
     * A negative dimension is invalid input; an absurdly large one would make
     * a full repaint lay out width×height characters and exhaust memory
     * (DoS). Zero is permitted — {@see lines()} rejects a zero viewport at
     * render time with a RuntimeException, which existing callers rely on.
     *
     * @throws \InvalidArgumentException when $n is negative or above MAX_DIMENSION.
     */
    private static function assertDimension(int $n, string $name): void
    {
        if ($n < 0 || $n > self::MAX_DIMENSION) {
            throw new \InvalidArgumentException(\sprintf(
                '%s must be between 0 and %d, got %d.',
                $name,
                self::MAX_DIMENSION,
                $n,
            ));
        }
    }

    /**
     * Reject a viewport whose AREA exceeds {@see MAX_TOTAL_CELLS}.
     *
     * Complements the per-axis assertDimension(): two individually-valid axes
     * can still multiply into a memory-exhaustion allocation in
     * the renderer. Zero on either axis passes (no allocation; lines()
     * rejects a zero viewport at render time).
     *
     * @throws \InvalidArgumentException when width×height exceeds MAX_TOTAL_CELLS.
     */
    private static function assertArea(int $width, int $height): void
    {
        if ($width > 0 && $height > 0 && $width * $height > self::MAX_TOTAL_CELLS) {
            throw new \InvalidArgumentException(\sprintf(
                'Viewport area %dx%d (%d cells) exceeds MAX_TOTAL_CELLS (%d).',
                $width,
                $height,
                $width * $height,
                self::MAX_TOTAL_CELLS,
            ));
        }
    }

    // -------------------------------------------------------------------------
    // Accessors (bare, per repo convention)
    // -------------------------------------------------------------------------

    public function width(): int { return $this->width; }

    public function height(): int { return $this->height; }

    public function cursorOffset(): int { return $this->cursorOffset; }

    public function lineOffset(): int { return $this->lineOffset; }

    public function wrap(): int { return $this->wrap; }

    public function pageUnit(): PageUnit { return $this->pageUnit; }

    /** @return (\Closure(\Stringable, \Stringable): int)|null */
    public function lessFunc(): ?\Closure { return $this->lessFunc; }

    /** @return (\Closure(\Stringable, \Stringable): bool)|null */
    public function equalsFunc(): ?\Closure { return $this->equalsFunc; }

    public function prefixer(): ?Prefixer { return $this->prefixer; }

    public function suffixer(): ?Suffixer { return $this->suffixer; }

    public function lineStyle(): string { return $this->lineStyle; }

    public function currentStyle(): string { return $this->currentStyle; }

    /** @return (\Closure(\Stringable): bool)|null */
    public function filterFn(): ?\Closure { return $this->filterFn; }

    public function filterState(): ?FilterState { return $this->filterState; }

    /**
     * The query installed by {@see self::withFuzzyFilter()}, or null when
     * nothing is filtering or the active filter was hand-wired through
     * {@see self::withFilterFn()} (a predicate has no query to name). Keeps
     * the empty frame's no-matches echo honest (sugar-treelist-018).
     */
    public function filterQuery(): ?string { return $this->filterQuery; }

    public function logger(): ?LoggerInterface { return $this->logger; }

    public function keyMap(): ?KeyMap { return $this->keyMap; }

    /**
     * Install the comparison used by {@see withSorted()}.
     *
     * One stated policy for callback slots (sugar-treelist-011/025): the
     * slot is optional, but an installed comparison must return int — a
     * null verdict is a misconfiguration and withSorted() refuses it loudly with
     * a LogicException naming lessFunc, never a silent TypeError from usort.
     *
     * @param \Closure(\Stringable, \Stringable): int|null $fn  (null return refused at call time)
     */
    public function withLessFunc(?\Closure $fn): self
    {
        return $this->mutate(fn($m) => $m->lessFunc = $fn);
    }

    /**
     * @deprecated Renamed to {@see self::withLessFunc()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setLessFunc(?\Closure $fn): self { return $this->withLessFunc($fn); }

    /**
     * Install the comparison used by {@see find()}.
     *
     * Same stated policy as {@see self::withLessFunc()}: find() refuses a
     * null verdict with a LogicException naming equalsFunc instead of
     * silently reading it as "not equal".
     *
     * @param \Closure(\Stringable, \Stringable): bool|null $fn  (null return refused at call time)
     */
    public function withEqualsFunc(?\Closure $fn): self
    {
        return $this->mutate(fn($m) => $m->equalsFunc = $fn);
    }

    /**
     * @deprecated Renamed to {@see self::withEqualsFunc()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setEqualsFunc(?\Closure $fn): self { return $this->withEqualsFunc($fn); }

    /**
     * Desired number of context lines kept above the cursor.
     *
     * DO NOT CONFUSE: this is the viewport scroll knob. The near-homophone
     * {@see self::withLineOffset()} does not move the viewport at all — it
     * is a pass-through context value for gutter hooks (sugar-treelist-028).
     *
     * Validated like every other geometry knob (negative values are a caller
     * bug, not a render decision). The renderer additionally clamps the gap
     * to height-1, so an offset larger than the viewport can never strand
     * the cursor outside the frame.
     *
     * @throws \InvalidArgumentException on negative $n
     */
    public function withCursorOffset(int $n): self
    {
        self::assertDimension($n, 'cursorOffset');
        return $this->mutate(fn($m) => $m->cursorOffset = $n);
    }

    /**
     * @deprecated Renamed to {@see self::withCursorOffset()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setCursorOffset(int $n): self { return $this->withCursorOffset($n); }

    /**
     * Maximum rendered lines per item (0 = unlimited, subject to the viewport).
     *
     * @throws \InvalidArgumentException on negative $maxLines
     */
    public function withWrap(int $maxLines): self
    {
        self::assertDimension($maxLines, 'wrap');
        return $this->mutate(fn($m) => $m->wrap = $maxLines);
    }

    /**
     * @deprecated Renamed to {@see self::withWrap()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setWrap(int $maxLines): self { return $this->withWrap($maxLines); }

    /**
     * Choose what one page budgets: ITEMS (the upstream default — a page
     * spans `height` items however tall each renders) or ROWS (a page spans
     * `height` RENDERED rows, counted with the lib's own row math, so
     * multi-line and wrapped items consume their rows instead of jumping).
     *
     * Additive knob (sugar-treelist-011): existing hosts page exactly as
     * before until they opt into ROWS. Phase-5 decision row: flipping the
     * default to ROWS is breaking — the shipped choice is items + this knob.
     *
     * Caveat: a ROWS-mode mover lays items out through renderItem(), so it
     * inherits the render door — on a viewport whose gutters consume every
     * column it can throw RuntimeException('list.no_content_width') where the
     * ITEMS movers are total; view() still degrades to the swept error frame.
     */
    public function withPageUnit(PageUnit $unit): self
    {
        return $this->mutate(fn($m) => $m->pageUnit = $unit);
    }

    public function withPrefixer(Prefixer $p): self
    {
        return $this->mutate(fn($m) => $m->prefixer = $p);
    }

    /**
     * @deprecated Renamed to {@see self::withPrefixer()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setPrefixer(Prefixer $p): self { return $this->withPrefixer($p); }

    public function withSuffixer(Suffixer $s): self
    {
        return $this->mutate(fn($m) => $m->suffixer = $s);
    }

    /**
     * @deprecated Renamed to {@see self::withSuffixer()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setSuffixer(Suffixer $s): self { return $this->withSuffixer($s); }

    public function withLineStyle(string $ansiStyle): self
    {
        self::sgrCodes($ansiStyle); // reject non-SGR (escape-injection) input up front
        return $this->mutate(fn($m) => $m->lineStyle = $ansiStyle);
    }

    /**
     * @deprecated Renamed to {@see self::withLineStyle()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setLineStyle(string $ansiStyle): self { return $this->withLineStyle($ansiStyle); }

    public function withCurrentStyle(string $ansiStyle): self
    {
        self::sgrCodes($ansiStyle); // reject non-SGR (escape-injection) input up front
        return $this->mutate(fn($m) => $m->currentStyle = $ansiStyle);
    }

    /**
     * @deprecated Renamed to {@see self::withCurrentStyle()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setCurrentStyle(string $ansiStyle): self { return $this->withCurrentStyle($ansiStyle); }

    /**
     * Install the logger the render doors report a degraded frame to
     * (sugar-treelist-043).
     *
     * The fluent cure for {@see self::view()}'s bespoke parameter: a host that
     * embeds the model in a sugar-core app configures the sink once, like
     * every other knob, instead of threading a {@see LoggerInterface} through
     * each paint call. null (the default) logs nowhere — a failed frame still
     * degrades to prose either way, the report is simply dropped.
     *
     * Precedence: a logger passed to view() AT THE CALL overrides this one;
     * the carried logger is the fallback, never the override. Passing null to
     * view() therefore does not mute a logger installed here — the parameter
     * has no third state. {@see self::renderFrame()} takes no parameter at
     * all, so it always reports through the carried logger.
     */
    public function withLogger(?LoggerInterface $logger): self
    {
        return $this->mutate(fn($m) => $m->logger = $logger);
    }

    /**
     * Context-line offset handed to the prefixer/suffixer on every init call
     * (relative positioning input for gutter hooks — not a viewport knob).
     *
     * DO NOT CONFUSE: scrolling is cursor-driven; the viewport knob is
     * {@see self::withCursorOffset()}, not this pass-through (sugar-treelist-028).
     *
     * @throws \InvalidArgumentException on negative $n
     */
    public function withLineOffset(int $n): self
    {
        self::assertDimension($n, 'lineOffset');
        return $this->mutate(fn($m) => $m->lineOffset = $n);
    }

    /**
     * @deprecated Renamed to {@see self::withLineOffset()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setLineOffset(int $n): self { return $this->withLineOffset($n); }

    /**
     * Set a filter function and return a new Model with filtering active.
     *
     * The filterFn receives a \Stringable and returns bool (true = keep item);
     * a null verdict is refused with a LogicException (same stated policy as
     * withSorted()/find() — it no longer silently drops the item).
     * Setting a filter transitions filterState to filtering; the items list
     * is immediately filtered. While a filter is active the model keeps the
     * pristine list authoritative — see {@see reapplyFilter()} — so the
     * filter behaves as a live VIEW over the data: mutations under an active
     * filter are not lost, and re-applying a wider predicate (or calling
     * withoutFilter()) reveals everything that was really there.
     *
     * @param \Closure(\Stringable): bool $fn
     */
    public function withFilterFn(\Closure $fn): self
    {
        $clone = clone $this;
        $clone->filterFn = $fn;
        $clone->filterState = FilterState::filtering;
        // sugar-treelist-018: a hand-wired predicate has no query, and a
        // replacement installed over a fuzzy filter must not inherit the
        // old query for the empty frame's echo. withFuzzyFilter() stamps
        // its own on the clone this door returns.
        $clone->filterQuery = null;
        // Capture the pristine list ONLY when transitioning unfiltered → filtering.
        // Re-applying a filter (filter-as-you-type) must keep the originals saved by
        // the first withFilterFn(); overwriting them with the already-filtered list
        // would make withoutFilter() restore a shrunken subset.
        if ($this->filterFn === null) {
            $clone->originalItems = $clone->items;
        }
        $clone->reapplyFilter();
        // Reset diff state so the next view() emits a full frame, not a delta
        // against the pre-filter frame (which has a different line set).
        $clone->previousRows = null;
        $clone->prevWidth = null;
        $clone->prevHeight = null;
        return $clone;
    }

    /**
     * Clear the filter and return a new Model with unfiltered items.
     *
     * Restores the original item list and transitions filterState to unfiltered.
     *
     * Note: When no filter is active ($filterFn is null), this returns $this
     * directly rather than a clone via mutate(). This is intentional — cloning
     * to return an identical instance would add unnecessary overhead for a
     * guaranteed no-op. Callers checking referential identity will see $this
     * when the filter is already absent, which is the expected no-op behavior.
     * The arm establishes no state either (sugar-treelist-036): filterState()
     * stays null on a never-filtered model — the zero-cost path deliberately
     * skips the record a clone would carry, so filterState() !== null means
     * "a door changed filtering", not "a filter door was called".
     */
    public function withoutFilter(): self
    {
        if ($this->filterFn === null) {
            return $this;
        }
        $clone = clone $this;
        $clone->filterFn = null;
        $clone->filterState = FilterState::unfiltered;
        $clone->filterQuery = null;
        // Same identity re-anchor as reapplyFilter() (sugar-treelist-007):
        // widening the view must keep the selection on the item shown, not
        // leave the cursor index pointing at whatever now occupies it.
        $cursorId       = $clone->items[$clone->cursorIndex]->id ?? null;
        $clone->items   = $clone->originalItems;
        $clone->originalItems = [];
        $clone->cursorIndex = self::relocateCursor($clone->items, $cursorId, $clone->cursorIndex);
        // Reset diff state so the next view() emits a full frame, not a delta
        // against the pre-unfilter frame (which has a different line set).
        $clone->previousRows = null;
        $clone->prevWidth = null;
        $clone->prevHeight = null;
        return $clone;
    }

    /**
     * Filter items by fuzzy relevance to a query, and return a new Model.
     *
     * Sugar for {@see self::withFilterFn()} over the FuzzyMatch shim in strict
     * mode (full-query coverage): an item survives while every query
     * character appears in it IN ORDER (case-folded), so a two-letter query
     * no longer keeps half the list on one incidental character — a local
     * alignment can score a stray single letter above zero. The list keeps
     * everything else exactly as the filter door does — the pristine list
     * stays authoritative, so calling this once per keystroke re-projects
     * from the WHOLE original list (widening a query as the user backspaces
     * reveals everything again without hand-wiring a capture).
     * An empty query clears the filter; {@see self::withoutFuzzyFilter()}
     * is the explicit counterpart. Matching is not ranking: the surviving
     * items keep their list order (the filter door cannot reorder) — use
     * {@see FuzzyMatch::match()} directly when score-descending order is the
     * product requirement.
     *
     * Costs scale with list size (~63 us/item on the canonical profile):
     * over a few thousand items, pre-screen with a cheap str_contains filter
     * and fuzzy-rank the survivors — see the README narrow-first recipe.
     *
     * A host that needs different doors than strict mode opens — a wider
     * candidate cap, a looser alignment, a tuned profile bundle — passes a
     * pre-configured {@see FuzzyMatch} via $matcher (sugar-treelist-003);
     * its own knobs then govern membership exactly as configured, replacing
     * the strict rule rather than layering under it. Passing $profile
     * alongside $matcher is a contradiction and refused.
     *
     * Upstream's FilterValue() indirection is not ported: filters here see
     * the item's display string — for field-search parity, project the
     * searchable text in a withFilterFn() predicate.
     *
     * @param string                    $query   The search query (empty clears the filter)
     * @param ScoringProfile|null       $profile Scoring weights for the default matcher (null = canonical); the type is the canonical sugar-fuzzy class — the local ScoringProfile alias names the same one
     * @param FuzzyMatch|null           $matcher Pre-configured matcher to filter with (null = build a strict-mode matcher from $profile)
     * @throws \InvalidArgumentException If both $profile and $matcher are given
     */
    public function withFuzzyFilter(string $query, ?ScoringProfile $profile = null, ?FuzzyMatch $matcher = null): self
    {
        if ($query === '') {
            return $this->withoutFuzzyFilter();
        }
        if ($profile !== null && $matcher !== null) {
            throw new \InvalidArgumentException('withFuzzyFilter() takes either a scoring profile or a pre-configured FuzzyMatch, not both.');
        }

        // sugar-treelist-004: strict at the construction site — the with-clone
        // route built the SSOT matcher twice and threw the first one away.
        $matcher ??= new FuzzyMatch($profile, strictMode: true);

        $filtered = $this->withFilterFn(
            static fn(\Stringable $item): bool => $matcher->score($query, (string) $item) > 0
        );
        // sugar-treelist-018: the door knows the query and the clone from
        // withFilterFn() is this call's to own, so stamp it for the
        // filtered-to-zero frame's honest echo.
        $filtered->filterQuery = $query;

        return $filtered;
    }

    /**
     * Clear a filter installed by {@see self::withFuzzyFilter()}.
     *
     * The filter is a single slot, so this clears ANY active filter — fuzzy
     * or hand-wired — exactly like {@see self::withoutFilter()}, which it
     * delegates to (restore of the pristine list, cursor re-anchor by
     * identity, full-frame reset included).
     */
    public function withoutFuzzyFilter(): self
    {
        return $this->withoutFilter();
    }

    /**
     * Recompute the visible list from the pristine list while filtering.
     *
     * While a filter is active, `items` is a PROJECTION of `originalItems`,
     * not a second source of truth: every mutation lands on the pristine list
     * first and this runs immediately after, so nothing added, removed,
     * cleared or sorted under a filter can be silently lost, resurrected, or
     * undone when the filter lifts. The cursor re-anchors by item identity,
     * clamping by position only when the selected item itself is filtered out.
     *
     * Call only on a clone (inside mutate()) or during a filter transition.
     */
    private function reapplyFilter(): void
    {
        if ($this->filterFn === null) {
            return;
        }
        $fn = $this->filterFn;
        // Identity re-anchor (sugar-treelist-007): as the projection shrinks
        // the cursor must stay on the item the user was looking at, exactly
        // as remove/sort re-anchor — clamping the raw position teleports the
        // selection to an unrelated row (items aa,ab,ba,bb with the cursor on
        // ba, filtered to !a*, used to land on bb). The position clamp is the
        // fallback only when the selected item itself was filtered out.
        $cursorId = $this->items[$this->cursorIndex]->id ?? null;
        $this->items = array_values(array_filter(
            $this->originalItems,
            // Same stated policy as withSorted()/find() (sugar-treelist-011/025):
            // a null verdict is a misconfigured predicate; refusing it beats
            // the old silent drop where (bool) null quietly excluded items.
            static function (Item $item) use ($fn): bool {
                $keep = $fn($item->value);
                if ($keep === null) {
                    throw new \LogicException('The filterFn callback returned null; it must return a bool (true keeps the item).');
                }
                return (bool) $keep;
            },
        ));
        $this->cursorIndex = self::relocateCursor($this->items, $cursorId, $this->cursorIndex);
    }

    /**
     * Put the cursor back on the same logical item after a list edit.
     *
     * Clamping the raw index silently hands the cursor to a DIFFERENT item
     * whenever something above it is removed. Re-anchoring by Item::$id keeps
     * it on the row the user was looking at; when the cursor item itself was
     * removed, the cursor stays at the same position (which now holds the
     * following item), clamped into range.
     *
     * @param array<array-key, Item> $items
     */
    private static function relocateCursor(array $items, ?int $cursorId, int $preferredIndex): int
    {
        if ($cursorId !== null) {
            // sugar-treelist-006: early-exit scan, not a full index map. The
            // cursor lands on the item the user was looking at, which is
            // overwhelmingly near the top of the walk; building an id=>index
            // array over the whole list (array_flip(array_map(...))) paid
            // 50k closures per keystroke to consume one entry. The clamp
            // fallback below is unchanged.
            foreach ($items as $index => $item) {
                if ($item->id === $cursorId) {
                    return (int) $index;
                }
            }
        }
        return max(0, min($preferredIndex, count($items) - 1));
    }

    // -------------------------------------------------------------------------
    // Items
    // -------------------------------------------------------------------------

    /**
     * Add an item to the list.
     *
     * INTAKE CONTRACT (sugar-treelist-022/036): a plain string is a
     * first-class item value — `withItem('file.php')` just works and is
     * normalized to a {@see StringItem} internally. Anything that is neither
     * string nor \Stringable (null, bool, int, float, array, plain object)
     * is refused with an InvalidArgumentException naming the door; the old
     * array door CAST such values instead, so ['ok',null,1,true,2.5] became
     * ['ok','','1','1','2.5'] and a blank `$row['name'] ?? null` row looked
     * like library corruption. The @param docblock carries the accepted
     * union for static analysis; the runtime door parses it.
     *
     * The id is minted on the clone inside mutate(), never on the receiver —
     * otherwise a forked call would silently advance the base model's counter
     * (breaking the "instances are immutable" contract) and desync its id
     * stream from later forks. Sibling forks of one base legitimately re-mint
     * the same id; ids are per-instance identity only (see class docblock).
     *
     * While a filter is active the item joins the pristine list and is then
     * projected through the predicate: an item that does not match stays
     * invisible but is never lost — withoutFilter() (or a widened predicate)
     * reveals it.
     *
     * COST NOTE (sugar-treelist-014): under an active filter each withItem()
     * call re-derives the whole projection, so streaming results in one at a
     * time is quadratic — measured 2000→4000 appends at 697→2801 ms (ratio
     * 4.0). Batch with withItemsFromArray()/withItems(): they append many
     * items in one clone and re-apply the filter ONCE per call.
     *
     * @param string|\Stringable $value
     * @throws \InvalidArgumentException if the value is neither string nor \Stringable
     */
    public function withItem(mixed $value): self
    {
        $value = self::normalizeItem($value, 'Model::withItem()', 'the value');

        return $this->mutate(function ($m) use ($value) {
            $item = Item::new($value, $m->idCounter++);
            if ($m->filterFn !== null) {
                $m->originalItems[] = $item;
            } else {
                $m->items[] = $item;
            }
            $m->reapplyFilter();
        });
    }

    /**
     * @deprecated Renamed to {@see self::withItem()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function addItem(mixed $value): self { return $this->withItem($value); }

    /**
     * Add multiple items in one call (one clone, multiple pushes).
     *
     * Intake follows the {@see withItem()} contract: every element must be
     * string or \Stringable, refused by position otherwise.
     *
     * Filtered models follow the {@see withItem()} rule: pushes go to the
     * pristine list, the projection is recomputed once.
     *
     * @param string|\Stringable ...$values
     * @throws \InvalidArgumentException if an element is neither string nor \Stringable
     */
    public function withItems(mixed ...$values): self
    {
        $normalized = [];
        foreach ($values as $k => $value) {
            $normalized[] = self::normalizeItem(
                $value,
                'Model::withItems()',
                \is_int($k) ? 'argument #' . ($k + 1) : "argument \$$k",
            );
        }

        return $this->mutate(function ($m) use ($normalized) {
            foreach ($normalized as $value) {
                $item = Item::new($value, $m->idCounter++);
                if ($m->filterFn !== null) {
                    $m->originalItems[] = $item;
                } else {
                    $m->items[] = $item;
                }
            }
            $m->reapplyFilter();
        });
    }

    /**
     * @deprecated Renamed to {@see self::withItems()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function addItems(mixed ...$values): self { return $this->withItems(...$values); }

    /**
     * Add multiple items from a plain array.
     *
     * INTAKE CONTRACT (sugar-treelist-022/036): elements may be string or
     * \Stringable; strings are normalized to StringItem exactly as at the
     * scalar doors. Non-string/non-Stringable elements (null, bool, int,
     * float — the shapes the old door silently CAST into '', '1', '2.5')
     * are refused with an InvalidArgumentException naming the element's
     * position and actual type.
     *
     * Filtered models follow the {@see withItem()} rule.
     *
     * @param array<array-key, \Stringable|string> $values
     * @throws \InvalidArgumentException if an element is neither string nor \Stringable
     */
    public function withItemsFromArray(array $values): self
    {
        $normalized = [];
        foreach ($values as $k => $value) {
            $normalized[] = self::normalizeItem(
                $value,
                'Model::withItemsFromArray()',
                \is_int($k) ? "element $k" : "element '$k'",
            );
        }

        return $this->mutate(function ($m) use ($normalized) {
            foreach ($normalized as $value) {
                $item = Item::new($value, $m->idCounter++);
                if ($m->filterFn !== null) {
                    $m->originalItems[] = $item;
                } else {
                    $m->items[] = $item;
                }
            }
            $m->reapplyFilter();
        });
    }

    /**
     * @deprecated Renamed to {@see self::withItemsFromArray()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function addItemsFromArray(array $values): self { return $this->withItemsFromArray($values); }

    /**
     * The single intake ruling every item door parses through (accept the
     * two honest shapes, refuse the rest by position), so the coercion
     * contract lives in exactly one place and Item can keep demanding a
     * \Stringable internally.
     *
     * @throws \InvalidArgumentException
     */
    private static function normalizeItem(mixed $value, string $door, string $position): \Stringable
    {
        if ($value instanceof \Stringable) {
            return $value;
        }
        if (\is_string($value)) {
            return new StringItem($value);
        }
        throw new \InvalidArgumentException(\sprintf(
            '%s: %s must be a string or a %s object, %s given.',
            $door,
            $position,
            '\\Stringable',
            \get_debug_type($value),
        ));
    }

    /**
     * Remove an item by its VISIBLE index. Cursor is re-anchored by identity.
     *
     * The index addresses the projected list the user sees; removal is
     * applied to the authoritative storage (pristine list while filtering),
     * the projection is recomputed, and the cursor follows the logical item it
     * was on — removing a row above the cursor no longer silently renames the
     * selected item.
     *
     * An out-of-range index throws (sugar-treelist-009): the old silent no-op
     * let an off-by-one after post-filter projection math delete nothing
     * invisibly, against the library's own throwing convention — this door
     * now refuses with the exact same OutOfBoundsException and message shape
     * as itemAt() (pinned by the parity test). {@see tryRemoveItem()} is the
     * non-throwing sibling for a legitimate miss.
     *
     * COST NOTE (sugar-treelist-014 shape, sugar-treelist-033): under an
     * active filter each call pays an O(n) id scan of the pristine list plus
     * a full re-derivation of the projection, so removing k rows one at a
     * time is Θ(k·n). Batch a subtree reconciliation with
     * {@see withItemsRemoved()}: it collects the target ids once, filters the
     * pristine list once and re-applies the filter once.
     *
     * @throws \OutOfBoundsException if $index is out of range
     */
    public function withRemovedItem(int $index): self
    {
        if ($index < 0 || $index >= \count($this->items)) {
            // Identical refusal to itemAt() — one message shape for the whole
            // out-of-range family (sugar-treelist-009).
            throw new \OutOfBoundsException(\sprintf(
                'Index %d is out of bounds (list has %d items)',
                $index,
                \count($this->items)
            ));
        }
        $cursorId = $this->items[$this->cursorIndex]->id;
        $preferred = $this->cursorIndex;
        return $this->mutate(function ($m) use ($index, $cursorId, $preferred) {
            $targetId = $m->items[$index]->id;
            if ($m->filterFn !== null) {
                $m->originalItems = \array_values(\array_filter(
                    $m->originalItems,
                    static fn(Item $item): bool => $item->id !== $targetId,
                ));
                $m->reapplyFilter();
            } else {
                \array_splice($m->items, $index, 1);
            }
            $m->cursorIndex = self::relocateCursor($m->items, $cursorId, $preferred);
        });
    }

    /**
     * @deprecated Renamed to {@see self::withRemovedItem()} for the fluent
     *             house vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function removeItem(int $index): self { return $this->withRemovedItem($index); }

    /**
     * Remove an item by its VISIBLE index, or return null when the index is
     * out of range.
     *
     * The non-throwing sibling of {@see withRemovedItem()} — mirrors tryItemAt()'s
     * relationship to itemAt() (sugar-treelist-009): a legitimate miss (the
     * row the host meant to delete is already gone) reads as null, while the
     * throwing door stays the right default for programmer errors. Hit and
     * miss share the exact range test with withRemovedItem()/itemAt(), so
     * `tryRemoveItem($i) === null` iff `withRemovedItem($i)` throws.
     */
    public function tryRemoveItem(int $index): ?self
    {
        if ($index < 0 || $index >= \count($this->items)) {
            return null;
        }
        return $this->withRemovedItem($index);
    }

    /**
     * Remove several items by their VISIBLE indices in one call (sugar-treelist-033).
     *
     * The batch cure for the {@see withRemovedItem()} COST NOTE: one pass collects
     * the target ids, one pass filters the authoritative list, and while a
     * filter is active the projection is re-derived exactly ONCE — at most
     * four full walks regardless of how many rows go. Removing k rows one at
     * a time under a live filter is Θ(k·n) with ~4 n-walks each; a host
     * reconciling a changed subtree hands the whole index set here instead.
     *
     * Indices address the visible projection, like every other index door.
     * Duplicates are idempotent (ids are collected into a set); an empty
     * array removes nothing and returns a fresh clone, the same shape as
     * withItemsFromArray([]). The cursor re-anchors by identity exactly as
     * {@see withRemovedItem()} does: it stays on the item it was on when that
     * item survives the batch, and clamps by position when it does not.
     *
     * @param array<array-key, int> $indices
     * @throws \InvalidArgumentException if an element is not an int
     * @throws \OutOfBoundsException if an index is out of range — the same
     *         refusal as {@see withRemovedItem()}/itemAt(), so a bad batch aborts
     *         loudly before anything is removed
     */
    public function withItemsRemoved(array $indices): self
    {
        $count = \count($this->items);
        $targetIds = [];
        foreach ($indices as $k => $index) {
            if (!\is_int($index)) {
                throw new \InvalidArgumentException(\sprintf(
                    'Model::withItemsRemoved(): %s must be an int, %s given.',
                    \is_int($k) ? "element $k" : "element '$k'",
                    \get_debug_type($index),
                ));
            }
            if ($index < 0 || $index >= $count) {
                throw new \OutOfBoundsException(\sprintf(
                    'Index %d is out of bounds (list has %d items)',
                    $index,
                    $count
                ));
            }
            $targetIds[$this->items[$index]->id] = true;
        }
        $cursorId = $this->items[$this->cursorIndex]->id ?? null;
        $preferred = $this->cursorIndex;

        return $this->mutate(function ($m) use ($targetIds, $cursorId, $preferred) {
            if ($targetIds !== []) {
                if ($m->filterFn !== null) {
                    $m->originalItems = \array_values(\array_filter(
                        $m->originalItems,
                        static fn(Item $item): bool => !isset($targetIds[$item->id]),
                    ));
                    $m->reapplyFilter();
                } else {
                    $m->items = \array_values(\array_filter(
                        $m->items,
                        static fn(Item $item): bool => !isset($targetIds[$item->id]),
                    ));
                    $m->cursorIndex = self::relocateCursor($m->items, $cursorId, $preferred);
                }
            }
        });
    }

    /**
     * Clear all items and reset cursor.
     *
     * While a filter is active the pristine list is cleared too — otherwise
     * lifting the filter would resurrect everything this call just deleted.
     */
    public function withCleared(): self
    {
        return $this->mutate(function ($m) {
            $m->items = [];
            $m->originalItems = [];
            $m->cursorIndex = 0;
        });
    }

    /**
     * @deprecated Renamed to {@see self::withCleared()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function clear(): self { return $this->withCleared(); }

    /**
     * Sort items using the configured LessFunc.
     *
     * With no LessFunc configured there is nothing to order by: the call is an
     * identity return and hands back $this unchanged (no clone is minted).
     *
     * The cursor follows the logical item it was on (Item::$id), so a sort is
     * never silently a de-select. While a filter is active the pristine list
     * is the thing ordered, so the new order survives withoutFilter() instead
     * of being un-sorted by the stale pristine copy.
     *
     * @throws \LogicException if the installed lessFunc returns null for a
     *         comparison (the slot being unset is fine — see withLessFunc()).
     */
    public function withSorted(): self
    {
        if ($this->lessFunc === null) {
            return $this;
        }
        $cursorId = ($this->items[$this->cursorIndex] ?? null)?->id;
        $preferred = $this->cursorIndex;
        return $this->mutate(function ($m) use ($cursorId, $preferred) {
            $list = $m->filterFn !== null ? $m->originalItems : $m->items;
            // One stated policy for callback returns (sugar-treelist-011/025):
            // null is a misconfigured comparison, not a sortable value —
            // naming the slot here beats a TypeError surfacing from inside
            // usort far from the setter.
            \usort($list, function (Item $a, Item $b): int {
                $order = ($this->lessFunc)($a->value, $b->value);
                if ($order === null) {
                    throw new \LogicException('Model::withSorted(): the lessFunc comparison returned null; it must return an int (negative, zero, or positive).');
                }
                return $order;
            });
            if ($m->filterFn !== null) {
                $m->originalItems = $list;
                $m->reapplyFilter();
            } else {
                $m->items = $list;
            }
            $m->cursorIndex = self::relocateCursor($m->items, $cursorId, $preferred);
        });
    }

    /**
     * @deprecated Renamed to {@see self::withSorted()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function sort(): self { return $this->withSorted(); }

    // -------------------------------------------------------------------------
    // Cursor
    // -------------------------------------------------------------------------

    public function cursorIndex(): int
    {
        return $this->cursorIndex;
    }

    /**
     * Return the value at the cursor.
     *
     * Port of the cursor-item access from charmbracelet/bubbles/list's
     * Model.Cursor() (the Go cursor accessor returns the selected item).
     * The name follows treilik/bubblelister's vocabulary — Go ships no
     * CursorItem symbol, so this is a naming lineage, not a method cite
     * (sugar-treelist-022).
     *
     * Error strategy: fail-fast (throws). Unlike view() which catches
     * exceptions and returns an error string for resilient TUI rendering,
     * cursorItem() is a query API that expects the caller to handle the
     * empty-list case explicitly. Throwing keeps the API predictable.
     *
     * @throws \RuntimeException if the list has no items
     */
    public function cursorItem(): \Stringable
    {
        if ($this->isEmpty()) {
            // Raw English on purpose (sugar-treelist-001): a developer
            // refusal, not UI copy. view() answers an empty list with its own
            // localized prose frame and never sweeps this message onto the
            // screen, so the text must not shift with the locale — grep,
            // log-matching and test pins all key off it.
            throw new \RuntimeException('The list has no items to display.');
        }
        return $this->items[$this->cursorIndex]->value;
    }

    /**
     * Return the value at the cursor, or null when the list is empty.
     *
     * The non-throwing sibling of {@see cursorItem()} — mirrors tryItemAt()'s
     * relationship to itemAt(). Prefer it in render/keystroke paths where an
     * empty list is a normal state, not a caller bug.
     */
    public function tryCursorItem(): ?\Stringable
    {
        return ($this->items[$this->cursorIndex] ?? null)?->value;
    }

    public function withCursor(int $index): self
    {
        return $this->mutate(fn($m) => $m->cursorIndex = \max(0, \min($index, \count($m->items) - 1)));
    }

    /**
     * @deprecated Renamed to {@see self::withCursor()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function setCursor(int $index): self { return $this->withCursor($index); }

    /**
     * Move the cursor up by $n items (negative $n moves down).
     *
     * Saturating: $n at either end of the integer range can overflow the
     * subtraction into a float (which strict_types would then reject), so
     * unreachable magnitudes clamp straight to the list bounds instead of
     * being arithmetically evaluated.
     */
    public function withCursorUp(int $n = 1): self
    {
        $count = \count($this->items);
        if ($n > $this->cursorIndex) {
            return $this->withCursor(0);
        }
        if ($n < -$count) {
            // Negative beyond the whole list moving "up" = past the end.
            return $this->withCursor($count - 1);
        }
        return $this->withCursor($this->cursorIndex - $n);
    }

    /**
     * @deprecated Renamed to {@see self::withCursorUp()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function cursorUp(int $n = 1): self { return $this->withCursorUp($n); }

    /**
     * Move the cursor down by $n items (negative $n moves up).
     *
     * Saturating — see {@see withCursorUp()} for why raw addition is unsafe.
     */
    public function withCursorDown(int $n = 1): self
    {
        $count = \count($this->items);
        if ($n > $count) {
            return $this->withCursor($count - 1);
        }
        if ($n < -$this->cursorIndex) {
            // Negative beyond the whole list moving "down" = past the top.
            return $this->withCursor(0);
        }
        return $this->withCursor($this->cursorIndex + $n);
    }

    /**
     * @deprecated Renamed to {@see self::withCursorDown()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function cursorDown(int $n = 1): self { return $this->withCursorDown($n); }

    /**
     * Page size for the ITEMS unit (the default): one viewport height worth
     * of ITEMS — not displayed lines; multi-line items advance by one per
     * page unit, the documented upstream semantic. A zero-height viewport —
     * legal before any resize, only the render doors refuse it — pages by one
     * item, the same max(1, height) floor the overflow guards use, so the
     * movers never silently freeze while Up/Down still walk the list.
     *
     * The ROWS unit is the other arm of {@see self::pageUnit()}: it budgets
     * `height` RENDERED rows per page instead and lives in
     * {@see self::rowPageSpan()} (sugar-treelist-011).
     */
    private function pageSpan(int $pages): int
    {
        // height*$pages overflows to float at extreme $pages; saturate first.
        // intdiv() is exact at the boundary where float division is not.
        $factor = max(1, $this->height);
        if ($pages > \intdiv(\PHP_INT_MAX, $factor)) {
            return \PHP_INT_MAX;
        }
        if ($pages < \intdiv(\PHP_INT_MIN, $factor)) {
            return \PHP_INT_MIN;
        }
        return $factor * $pages;
    }

    /**
     * Page size for the ROWS unit: the number of ITEMS whose rendered rows
     * fill `height * $pages` rows, walked from the cursor outward with the
     * lib's own row math (renderItem() — the same layout lines() paints, so
     * multi-line and wrapped items cost their real rows).
     *
     * Returns the item count in the requested direction ($up = toward lower
     * indices); a negative $pages reverses the direction exactly as a
     * negative ITEMS span does at the movers. The walk is bounded by the
     * list ends, so a saturated budget lands on the end of the list rather
     * than overflowing. renderItem() lays out one item at a time and every
     * item renders at least one row, so the walk is O(items crossed) with
     * the per-item cost already capped by MAX_ITEM_RENDER_BYTES.
     *
     * Caveat: the walk calls renderItem() per item, so a gutter-overrun
     * viewport throws RuntimeException('list.no_content_width') from the mover
     * itself, where the ITEMS movers are total and view() degrades to the
     * swept error frame instead.
     */
    private function rowPageSpan(int $pages, bool $up): int
    {
        $negative = $pages < 0;
        // PHP_INT_MIN has no positive magnitude on a 64-bit int; saturate it.
        $magnitude = $negative ? ($pages === \PHP_INT_MIN ? \PHP_INT_MAX : -$pages) : $pages;
        if ($magnitude === 0) {
            return 0;
        }
        $factor = max(1, $this->height);
        $budget = $magnitude > \intdiv(\PHP_INT_MAX, $factor) ? \PHP_INT_MAX : $factor * $magnitude;

        $dir = ($up !== $negative) ? -1 : 1;
        $count = \count($this->items);
        $rows = 0;
        $steps = 0;
        for ($i = $this->cursorIndex + $dir; $i >= 0 && $i < $count; $i += $dir) {
            $steps++;
            $rows += \count($this->renderItem($i));
            if ($rows >= $budget) {
                break;
            }
        }
        return $negative ? -$steps : $steps;
    }

    /**
     * Move cursor up by one viewport height (page up).
     *
     * CONCRETE SHAPE (sugar-treelist-031): a page spans `height` ITEMS by
     * default, not displayed rows — the upstream semantic. On a height-10
     * viewport whose items each wrap to two rows, one PageUp moves the
     * cursor ten items: twenty visible rows, a landing place arbitrary in
     * row terms. Hosts that page by displayed rows used to have to map rows
     * back to items themselves; {@see self::withPageUnit()} PageUnit::rows
     * now does that mapping with the lib's own row math (sugar-treelist-011).
     */
    public function withCursorPageUp(int $pages = 1): self
    {
        if ($this->pageUnit === PageUnit::rows) {
            return $this->withCursorUp($this->rowPageSpan($pages, up: true));
        }
        return $this->withCursorUp($this->pageSpan($pages));
    }

    /**
     * @deprecated Renamed to {@see self::withCursorPageUp()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function cursorPageUp(int $pages = 1): self { return $this->withCursorPageUp($pages); }

    /**
     * Move cursor down by one viewport height (page down).
     *
     * Item-not-row semantics exactly as {@see self::withCursorPageUp()}
     * (sugar-treelist-031): a PgDn over wrapped multi-line items jumps a
     * visually arbitrary number of rows — unless the model runs the ROWS
     * unit set by {@see self::withPageUnit()} (sugar-treelist-011), which
     * budgets `height` rendered rows per page instead.
     */
    public function withCursorPageDown(int $pages = 1): self
    {
        if ($this->pageUnit === PageUnit::rows) {
            return $this->withCursorDown($this->rowPageSpan($pages, up: false));
        }
        return $this->withCursorDown($this->pageSpan($pages));
    }

    /**
     * @deprecated Renamed to {@see self::withCursorPageDown()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function cursorPageDown(int $pages = 1): self { return $this->withCursorPageDown($pages); }

    /**
     * Move cursor to the first item (index 0).
     */
    public function withCursorToStart(): self
    {
        return $this->withCursor(0);
    }

    /**
     * @deprecated Renamed to {@see self::withCursorToStart()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function cursorToStart(): self { return $this->withCursorToStart(); }

    /**
     * Move cursor to the last item.
     */
    public function withCursorToEnd(): self
    {
        return $this->withCursor(\count($this->items) - 1);
    }

    /**
     * @deprecated Renamed to {@see self::withCursorToEnd()} for the fluent house
     *             vocabulary; returns a new Model, receiver unchanged.
     *             REMOVED-IN: 2.0.0
     */
    public function cursorToEnd(): self { return $this->withCursorToEnd(); }

    /**
     * Install (or rebind, or remove) the cursor key map that
     * {@see self::handleKey()} reads (sugar-treelist-013).
     *
     * The optional half of the finding: a TEA host used to hand-roll the
     * KeyMsg -> withCursorUp()/withCursorDown()/... switch; a {@see KeyMap}
     * carries that table as data instead. Adoption is opt-in — a model with
     * no map installed keeps handleKey() inert, and nothing about rendering
     * changes. Rebinding and disabling go through the VO's own doors
     * (`$map->withKeys('pageUp', 'u')`, `$map->withoutKeys('last')`)
     * re-installed here; null removes the map (null is the meaning — see the
     * field note on $keyMap).
     */
    public function withKeyMap(?KeyMap $keyMap): self
    {
        return $this->mutate(fn($m) => $m->keyMap = $keyMap);
    }

    /**
     * Translate one key press through the installed {@see KeyMap} into a
     * cursor move — the boilerplate killer behind sugar-treelist-013.
     *
     * The cursor-moving actions route through the existing doors:
     * `cursorUp`/`cursorDown` to withCursorUp()/withCursorDown(),
     * `pageUp`/`pageDown` to withCursorPageUp()/withCursorPageDown() (so the
     * PageUnit knob keeps deciding what a page budgets), and `first`/`last`
     * to withCursorToStart()/withCursorToEnd(). Anything the map does not
     * fire — an unknown key, a disabled action, a blocked modifier, a Kitty
     * release/repeat, or no map at all — returns the model unchanged, the
     * same instance when nothing moved: this is a lookup, not a queue. The
     * lib stays loop-free — handleKey() consumes the KeyMsg the host already
     * decoded, returns a Model, dispatches no Msg and carries no Cmd.
     */
    public function handleKey(KeyMsg $msg): self
    {
        return match ($this->keyMap?->actionFor($msg)) {
            'cursorUp'   => $this->withCursorUp(),
            'cursorDown' => $this->withCursorDown(),
            'pageUp'     => $this->withCursorPageUp(),
            'pageDown'   => $this->withCursorPageDown(),
            'first'      => $this->withCursorToStart(),
            'last'       => $this->withCursorToEnd(),
            default      => $this,
        };
    }

    /**
     * Return the item value at the given index.
     *
     * @throws \OutOfBoundsException if $index is out of range — the message
     *         is raw English by design (developer-error surface, fleet-
     *         consistent with assertDimension): the render path never calls
     *         itemAt(), so localized screens reaching this throw mean the
     *         HOST displayed English — use tryItemAt() on those surfaces.
     */
    public function itemAt(int $index): \Stringable
    {
        if ($index < 0 || $index >= \count($this->items)) {
            throw new \OutOfBoundsException(\sprintf(
                'Index %d is out of bounds (list has %d items)',
                $index,
                \count($this->items)
            ));
        }
        return $this->items[$index]->value;
    }

    /**
     * Return the item value at the given index, or null if out of range.
     */
    public function tryItemAt(int $index): ?\Stringable
    {
        if ($index < 0 || $index >= \count($this->items)) {
            return null;
        }
        return $this->items[$index]->value;
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function length(): int
    {
        return \count($this->items);
    }

    /**
     * Return the IDs of all items in order.
     *
     * Useful for tests to verify item identity without reflection.
     * Lineage-local identity only: cloned models inherit the idCounter
     * value (see the property note above), so different Model forks can
     * mint colliding IDs — never treat these as cross-session or
     * persistence keys (sugar-treelist-027).
     *
     * @return list<int>
     */
    public function itemIds(): array
    {
        return \array_map(fn(Item $item): int => $item->id, $this->items);
    }

    /**
     * Find the index of an item whose EqualsFunc matches the given value.
     * Returns -1 if not found — the {@see tryFind()} companion returns null
     * and completes this lib's try* absence idiom (sugar-treelist-032).
     *
     * Intake follows the {@see withItem()} contract: a plain string finds
     * its own value; anything neither string nor \Stringable is refused.
     *
     * @param string|\Stringable $value
     * @throws \InvalidArgumentException if the value is neither string nor \Stringable
     * @throws \LogicException if the installed equalsFunc returns null for a
     *         comparison (unset slot falls back to string equality).
     */
    public function find(mixed $value): int
    {
        return $this->locate($value, 'find') ?? -1;
    }

    /**
     * Non-throwing absence sibling of {@see find()}: null when nothing
     * matches, instead of the -1 sentinel that forces `if ($i !== -1)` next
     * to every tryItemAt()/tryCursorItem() call site (sugar-treelist-032).
     *
     * Programmer errors still throw — a junk needle or a null-returning
     * equalsFunc is a misconfiguration, not an absence. find() stays as
     * the sentinel-returning sibling for house-convention reasons (the
     * -1 idiom this door exists to escape; sugar-treelist-032), not for
     * upstream parity: neither bubbles/list nor bubblelister ships a
     * find symbol (sugar-treelist-047).
     *
     * @param string|\Stringable $value
     * @throws \InvalidArgumentException if the value is neither string nor \Stringable
     * @throws \LogicException if the installed equalsFunc returns null for a
     *         comparison (unset slot falls back to string equality).
     */
    public function tryFind(mixed $value): ?int
    {
        return $this->locate($value, 'tryFind');
    }

    /**
     * Shared search walk behind find()/tryFind(); $door keeps every error
     * message naming the door actually called.
     */
    private function locate(mixed $value, string $door): ?int
    {
        $value = self::normalizeItem($value, 'Model::' . $door . '()', 'the value');

        if ($this->equalsFunc === null) {
            // A computed Stringable needle pays its __toString once per
            // search, not once per item (sugar-treelist-059).
            $needle = (string) $value;
            foreach ($this->items as $i => $item) {
                if ((string) $item->value === $needle) {
                    return $i;
                }
            }
            return null;
        }
        foreach ($this->items as $i => $item) {
            $matches = ($this->equalsFunc)($item->value, $value);
            if ($matches === null) {
                // Same stated policy as sort()/reapplyFilter()
                // (sugar-treelist-011/025): null names a misconfiguration,
                // it does not silently read as "not equal".
                throw new \LogicException('Model::' . $door . '(): the equalsFunc comparison returned null; it must return a bool.');
            }
            if ($matches) {
                return $i;
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Render the visible lines of the list within the viewport.
     *
     * Window geometry follows the standard scroll-end contract:
     * - the window aims to show cursorOffset lines above the cursor item,
     *   the cursor item, then as many following lines as fit;
     * - when the list runs out below, the window grows from ABOVE instead
     *   of shifting down (a shift could only leave holes), so the frame is
     *   filled with maximum context at the tail and a list shorter than the
     *   viewport renders in full;
     * - invariants: count(returned lines) <= height, and the cursor item's
     *   first line is always inside the returned window.
     *
     * Work stays bounded: only items inside (or adjacent to) the window are
     * rendered — a pass never walks the whole list.
     *
     * @return list<string> Visible lines
     * @throws \RuntimeException If the viewport has zero dimensions, the list
     *   is empty, or the gutter reservations leave no content column.
     */
    public function lines(): array
    {
        // Both refusals are raw English (sugar-treelist-001): lines() is a
        // developer door whose message goes to a log or a stack trace, never
        // onto the screen — view() resolves its own localized prose for the
        // same two states. Lang::t here would make one string serve as both
        // UI copy and grep-able developer text, and it shifted with locale.
        if ($this->isEmpty()) {
            throw new \RuntimeException('The list has no items to display.');
        }
        if ($this->width <= 0 || $this->height <= 0) {
            throw new \RuntimeException('The viewport has zero width or height, so the list cannot be displayed.');
        }

        // A top gap that cannot fit beside the cursor row is clamped at render
        // time; withCursorOffset() accepts any sane int, so the frame geometry
        // must not depend on the caller having sized the gap against height.
        $topGap = \min($this->cursorOffset, $this->height - 1);

        // --- Lines above the cursor, collected nearest-first, capped at $topGap.
        // $walkIndex/$walkLine remember how far upward the window could still
        // grow, so the scroll-end backfill below continues this walk instead of
        // re-deriving it; $rendered completes that promise (sugar-treelist-057):
        // an item the walk laid out is memo'd for the call, so the backfill
        // reuses its lines rather than paying renderItem twice. ---
        $above = [];
        $rendered = [];
        $walkIndex = $this->cursorIndex - 1;
        $walkLine = null; // null = all of $walkIndex still unconsumed
        while ($walkIndex >= 0 && \count($above) < $topGap) {
            $itemLines = $rendered[$walkIndex] ??= $this->renderItem($walkIndex);
            $start = $walkLine ?? (\count($itemLines) - 1);
            $i = $start;
            for (; $i >= 0 && \count($above) < $topGap; $i--) {
                $above[] = $itemLines[$i];
            }
            if ($i >= 0) {
                $walkLine = $i; // walk stopped mid-item; $i is the next line to take
            } else {
                $walkLine = null;
                $walkIndex--;   // item consumed whole
            }
        }

        $allLines = \array_reverse($above);

        // --- Cursor item and everything below it, capped by the frame. ---
        $count = \count($this->items);
        for ($index = $this->cursorIndex; $index < $count && \count($allLines) < $this->height; $index++) {
            foreach ($rendered[$index] ??= $this->renderItem($index) as $line) {
                if (\count($allLines) >= $this->height) {
                    break 2;
                }
                $allLines[] = $line;
            }
        }

        // --- Scroll-end backfill: the list ran out below the cursor, so the
        // frame is short. Extend the window upward (the capped walk above is
        // the only source of withheld lines) until the frame is full or the
        // list head is reached. This is what keeps the cursor from being
        // stranded on a one-line frame at the end of the list.
        // sugar-treelist-005: the withheld lines collect into a second
        // nearest-first buffer and ONE reverse+merge closes the frame after
        // the loop. The old per-iteration array_merge($prepend, $allLines)
        // re-copied the whole frame on every item it pulled in — O(height²)
        // per frame exactly when the frame is tall and the cursor sits at
        // the list end. ---
        $withheld = [];
        while (\count($allLines) + \count($withheld) < $this->height && $walkIndex >= 0) {
            $itemLines = $rendered[$walkIndex] ??= $this->renderItem($walkIndex);
            $available = ($walkLine ?? (\count($itemLines) - 1)) + 1;
            $take = \min($this->height - \count($allLines) - \count($withheld), $available);
            $firstLine = $available - $take; // first unconsumed line still needed
            // Nearest-first, matching the capped walk's collection order:
            // the bottom line of the slice goes in first, so the reverse
            // below restores natural top-to-bottom order in one pass.
            for ($i = $available - 1; $i >= $firstLine; $i--) {
                $withheld[] = $itemLines[$i];
            }
            $walkLine = $firstLine > 0 ? $firstLine - 1 : null;
            if ($walkLine === null) {
                $walkIndex--;
            }
        }
        if ($withheld !== []) {
            $allLines = \array_merge(\array_reverse($withheld), $allLines);
        }

        return $allLines;
    }

    /**
     * Renders the list and yields the laid-out rows one at a time.
     *
     * HONEST SCOPE (sugar-treelist-029): rendering is EAGER — lines()
     * computes the complete array before the first yield, so this provides
     * no interleaving points for event loops. The name says ITERATE, not
     * stream; it exists for generator-shaped consumers and is byte-identical
     * to lines() when fully consumed.
     *
     * Inherits lines() throws contract verbatim: RuntimeException on an
     * empty list, a zero viewport, or gutters consuming every column.
     *
     * @return \Generator<int, string, mixed, void>
     * @throws \RuntimeException on the same conditions as lines()
     */
    public function eachLine(): \Generator
    {
        foreach ($this->lines() as $index => $line) {
            yield $index => $line;
        }
    }

    /**
     * @deprecated Renamed to {@see self::eachLine()} — the stream name
     *             promised a laziness this eager renderer never had
     *             (sugar-treelist-029). Returns the identical generator.
     *             REMOVED-IN: 2.0.0
     */
    public function linesStream(): \Generator
    {
        return $this->eachLine();
    }

    /**
     * Render the list and return the frame as a single string.
     *
     * Frame terminator protocol (sugar-treelist-016): intra-frame rows are
     * joined with bare LFs (no carriage return — dumb-consumer hosts ride the
     * terminal's ONLCR mapping), but the LAST written row of every frame
     * carries no trailing LF. Rows are addressed absolutely, so the next
     * frame re-homes via CUP wherever the cursor sits, while a trailing LF
     * emitted ON the terminal's bottom row would scroll the whole painted
     * frame up one line — a full-height list leaves the terminal's last row
     * unterminated by design.
     *
     * On the first render (or after a resize or a failed frame) emits the
     * FULL output. On subsequent renders with the same dimensions emits a
     * row-granular delta: each row whose bytes changed is rewritten at its
     * absolute screen position (CUP to column 1) followed by erase-to-end,
     * so stale content of any previous length on that row is cleared.
     * Unchanged rows cost nothing, which is what keeps SSH traffic small
     * for cursor moves; a style-only change (the cursor moving on a styled
     * list) repaints exactly the affected rows because rows are compared
     * as complete styled strings.
     *
     * The delta is deliberately ROW-granular rather than cell-granular.
     * sugar-cellbuffer's Cell/Style model cannot round-trip SGR spellings
     * other than RGB, and its cell grid has nowhere honest to put the
     * escape bytes a styled row carries — an earlier cell projection
     * leaked them as printable runes and corrupted every delta frame on
     * styled lists. Writing whole rows sidesteps the whole class of
     * problem: no style transport is needed, wide glyphs are never split,
     * and each repaint is positionally self-contained.
     *
     * Sink discipline (sugar-treelist-001): a programmer error is not UI
     * state. An \Error — so a \TypeError too — escaping the frame build is
     * logged as the last resort and RE-THROWN: swallowed, it settled into the
     * pane as a readable sentence and the bug never reached a stack trace.
     * Any other throwable still degrades to a prose frame, but the frame
     * carries the neutral localized `list.render_failed` sentence rather than
     * the exception's own text, which is developer-facing and, coming out of
     * a host callable, untrusted. That text goes to the logger, never to the
     * screen. The single message the sink still paints is a refusal this
     * library raised itself (tagged {@see PROSE_REFUSAL_CODE}): its message is
     * this lib's own localized frame copy.
     *
     * Every one of these properties is also what {@see self::renderFrame()}
     * returns on a cold model, unconditionally and without touching the memo:
     * that door is the pure twin of this one, for snapshot tests, string
     * buffers and docs snippets (sugar-treelist-012).
     *
     * @param LoggerInterface|null $logger If provided, errors are logged at WARNING level
     *
     * @deprecated The PARAMETER, not the method. sugar-treelist-043 records
     *             it as the one bespoke argument shape on a surface otherwise
     *             made of no-arg accessors and `with*()` doors: carry the sink
     *             with {@see self::withLogger()} and call `view()` bare.
     *             REMOVED-IN: 2.0.0 — until then a logger at the call
     *             overrides the carried one, the single precedence rule both
     *             spellings share.
     */
    public function view(?LoggerInterface $logger = null): string
    {
        // sugar-treelist-043 precedence: the parameter wins at the call, the
        // logger carried by the model is the fallback.
        $logger ??= $this->logger;

        // An empty list is a NORMAL filter-as-you-type state, not an
        // exception to throw, catch and sweep on every render
        // (sugar-treelist-060): the identical height-filled prose frame is
        // built directly. lines() keeps throwing — that door promises
        // content; view() promises a frame.
        if ($this->isEmpty()) {
            return $this->proseFrame($this->emptyStateMessage());
        }

        // The same discipline for a zero viewport (sugar-treelist-001): the
        // frame resolves its own localized sentence instead of sweeping the
        // raw-English refusal out of lines() — the two doors no longer share
        // one string with two duties.
        if ($this->width <= 0 || $this->height <= 0) {
            return $this->proseFrame(Lang::t('list.zero_viewport'));
        }

        try {
            // Detect window resize — reset the row memo so we emit a full frame.
            if ($this->prevWidth !== null && ($this->prevWidth !== $this->width || $this->prevHeight !== $this->height)) {
                $this->previousRows = null;
            }
            $this->prevWidth = $this->width;
            $this->prevHeight = $this->height;

            $lines = $this->lines();

            // First frame or resize: emit full output and memoise its rows.
            if ($this->previousRows === null) {
                $this->previousRows = $lines;
                return \implode("\n", $lines);
            }

            // Subsequent frames with the same dimensions: rewrite only the
            // changed rows. Each write opens with an absolute CUP, so the
            // delta makes no assumption about where the cursor sits.
            $previous = $this->previousRows;
            $this->previousRows = $lines;

            return $this->deltaRows($previous, $lines);
        } catch (\Error $e) {
            // A programmer error is not UI state (sugar-treelist-001). The
            // last-resort log exists so the failure is recorded even for a
            // host that injected no logger; the original then walks out of
            // view() with its trace intact.
            self::logAbortedRender('view()', $e);

            throw $e;
        } catch (\Throwable $e) {
            $logger?->warning('View rendering failed: {message}', ['message' => $e->getMessage()]);

            return $this->proseFrame(self::failureFrameMessage($e), failed: true);
        }
    }

    /**
     * The PURE full-frame door: what a cold {@see self::view()} paints, every
     * call, with zero delta-memo writes (sugar-treelist-012).
     *
     * view() is a hidden state machine — it memos the rows it emitted, so the
     * first call returns the full frame, a second unchanged call returns only
     * the rows that moved, and a third returns nothing at all. That is what
     * keeps SSH traffic small, and it is exactly what a snapshot test, a
     * string-buffer composition or a docs snippet must not be written
     * against: the same expression on the same model yields different bytes
     * depending on what was rendered before it. renderFrame() has no such
     * dependence. It never READS the memo, so no earlier paint can change its
     * answer, and it never WRITES the memo, so it cannot corrupt the delta a
     * later view() diffs against. Two calls are byte-identical and
     * previousRows/prevWidth/prevHeight are untouched (both pinned by
     * reflection in RowDeltaTest).
     *
     * Byte-for-byte this is view()'s cold arm for every state: the
     * newline-joined rows for a list, the absolute CUP+EL stream for a prose
     * frame, the swept message alone where there is no row to address. It is
     * the frame the delta path assumes the screen already shows — the right
     * door for composing a snapshot, the wrong one for a live loop, where it
     * re-transmits the whole viewport on every tick.
     *
     * The sink law is view()'s unchanged: an \Error (so a \TypeError too)
     * escaping the frame build is a programmer error, logged as a last resort
     * and re-thrown with its trace intact; any other Throwable degrades to a
     * prose frame carrying {@see self::failureFrameMessage()}. The report goes
     * to the logger carried by the model ({@see self::withLogger()}) — this
     * door takes no parameter, which is the whole point of sugar-treelist-043.
     */
    public function renderFrame(): string
    {
        if ($this->isEmpty()) {
            return $this->renderProseFrame($this->emptyStateMessage());
        }

        if ($this->width <= 0 || $this->height <= 0) {
            return $this->renderProseFrame(Lang::t('list.zero_viewport'));
        }

        try {
            // lines() is memo-free already, and the cold content arm of view()
            // is exactly this join — no addressing, no bookkeeping.
            return \implode("\n", $this->lines());
        } catch (\Error $e) {
            self::logAbortedRender('renderFrame()', $e);

            throw $e;
        } catch (\Throwable $e) {
            // The message string is view()'s on purpose: one sink, one
            // grep-able sentence, whichever door caught the throwable.
            $this->logger?->warning('View rendering failed: {message}', ['message' => $e->getMessage()]);

            return $this->renderProseFrame(self::failureFrameMessage($e));
        }
    }

    /**
     * Last-resort log line for an \Error escaping a render door
     * (sugar-treelist-001). Shared by view() and renderFrame() so the two can
     * never drift on what an aborted render says; the original still walks out
     * with its trace.
     */
    private static function logAbortedRender(string $door, \Error $e): void
    {
        \error_log(\sprintf('sugar-treelist: %s aborted: %s: %s', $door, $e::class, $e->getMessage()));
    }

    /**
     * The prose an empty frame paints (sugar-treelist-018): a list filtered
     * down to zero says the filter found nothing - echoing the query when
     * the model knows it - while a truly-empty dataset keeps saying there
     * are no items. The two states used to paint byte-identical copy, so a
     * user could not tell a broken dataset from a too-tight filter and got
     * no hint to widen it. Both doors (view()'s empty arm and renderFrame())
     * resolve through this one source so the frames stay byte-identical to
     * each other.
     */
    private function emptyStateMessage(): string
    {
        if ($this->filterState === FilterState::filtering) {
            return $this->filterQuery === null
                ? Lang::t('list.no_matches')
                : Lang::t('list.no_matches_query', ['query' => $this->filterQuery]);
        }

        return Lang::t('list.no_items');
    }

    /**
     * The prose a failed frame paints (sugar-treelist-001 sink law): a refusal
     * this library tagged with PROSE_REFUSAL_CODE is its own frame copy and is
     * verbatim, anything else — a host callable's developer-facing text above
     * all — is the neutral localized sentence. One source for both doors.
     */
    private static function failureFrameMessage(\Throwable $e): string
    {
        return $e instanceof \RuntimeException && $e->getCode() === self::PROSE_REFUSAL_CODE
            ? $e->getMessage()
            : Lang::t('list.render_failed');
    }

    /**
     * Builds a full-viewport frame that carries prose instead of items —
     * the empty-state frame (view()'s exception-free empty arm — no items,
     * or no matches for the active filter; sugar-treelist-060/018), the
     * zero-viewport frame and every failed frame
     * share it, so all read byte-identically to the t03-era pins.
     *
     * Prose is untrusted text and this return value is frame content: it
     * goes through the same frame sweep (sanitize + CR fold) as item values
     * so no control byte, forged zone sentinel, or cursor-return overwrite
     * can ride the error sink.
     *
     * Two further bounds bring the sink under laws the item path already
     * obeys:
     *  - WIDTH (sugar-treelist-014): every row is hard-wrapped to the
     *    viewport through the very {@see hardWrap()} items use. The
     *    no-line-wider-than-viewport invariant used to stop at the item path,
     *    so a 77-cell refusal sentence painted 77 cells into a 4-column pane,
     *    and the overflow of the last addressed row wrote BELOW the promised
     *    height-row frame — inside a multi-pane grid that pushes or scrolls
     *    host chrome.
     *  - AREA (sugar-treelist-015): the frame never addresses more than
     *    {@see MAX_PROSE_ROWS} rows, so an absurd height cannot emit ~100k
     *    CUP+EL rows through the door assertArea() leaves open when one axis
     *    is zero.
     *
     * The frame is as tall as the viewport it replaces (up to that cap): a
     * one-line return left rows 2..height of the previous frame untouched, so
     * a list that shrinks to empty (withCleared(), or a filter matching
     * nothing) painted its message over a ghost of the old rows. Each row
     * reuses the delta path's addressing — CUP homes the row, swept prose (or
     * nothing) writes it, CSI K erases the stale tail — and ends unterminated
     * per the {@see self::view()} terminator protocol
     * (sugar-treelist-016). With no usable height (a zero viewport is itself
     * a refusal) the message stands alone.
     *
     * The row memo (sugar-treelist-034): a prose frame IS what the screen now
     * shows, so its rows are memoized and a second identical-state view()
     * deltas to nothing instead of re-transmitting the whole height-tall frame
     * on every tick while an empty filter result holds. The FAILED arm keeps
     * the old memo-clear: that frame is an apology painted over a broken
     * render, and the next successful view() must repaint in full rather than
     * delta against rows an exception invented. An unaddressed (no-height)
     * frame clears the memo too — there is nothing for a later delta to
     * compare against.
     *
     * The layout half lives in {@see self::proseRows()} so
     * {@see self::renderFrame()} can frame the very same rows without any of
     * this bookkeeping (sugar-treelist-012).
     */
    private function proseFrame(string $message, bool $failed = false): string
    {
        $swept = self::sweepForFrame($message);
        $rows  = $this->proseRows($swept);

        if ($rows === null) {
            $this->previousRows = null;
            $this->prevWidth    = null;
            $this->prevHeight   = null;

            return \implode("\n", \explode("\n", $swept));
        }

        $previous = $this->previousRows;
        $cold     = $failed
            || $previous === null
            || ($this->prevWidth !== null && ($this->prevWidth !== $this->width || $this->prevHeight !== $this->height));

        $this->previousRows = $failed ? null : $rows;
        $this->prevWidth    = $failed ? null : $this->width;
        $this->prevHeight   = $failed ? null : $this->height;

        return $cold ? $this->addressedFrame($rows) : $this->deltaRows($previous, $rows);
    }

    /**
     * The prose frame's ROWS — the layout half of {@see self::proseFrame()},
     * and pure: sweep, wrap to the viewport column budget, clamp by the row
     * cap, pad to the frame height. The memo is neither read nor written, so
     * the two framing doors share one copy of the bounds law
     * (sugar-treelist-014/015) and differ only about bookkeeping.
     *
     * null answers "there is no row to address": with no usable height the
     * swept message stands on its own, which is the caller's cue to emit it
     * unaddressed.
     *
     * @param string $swept already swept by {@see self::sweepForFrame()}
     * @return list<string>|null
     */
    private function proseRows(string $swept): ?array
    {
        if ($this->height < 1) {
            return null;
        }

        $rowCap = \min($this->height, self::MAX_PROSE_ROWS);
        $rows   = $this->width > 0
            // The item path's own wrap choke at the viewport column budget;
            // the row cap rides down with it, so a pathological message costs
            // O(cap), not O(message). hardWrap() answers [row, width] pairs
            // (sugar-treelist-031); a prose frame lays out rows only.
            ? \array_column($this->hardWrap($swept, $this->width, $rowCap), 0)
            // Zero columns is no column budget at all — nothing can be laid
            // out inside a pane that is not there — so the swept lines stand.
            : \explode("\n", $swept);

        // Count clamp, then pad to the frame height: every row the frame owns
        // is addressed, or a row of the frame it replaces ghosts through.
        return \array_pad(\array_slice($rows, 0, $rowCap), $rowCap, '');
    }

    /**
     * The prose frame's cold bytes with no memo read and no memo write —
     * {@see self::proseFrame()} minus the bookkeeping, which is what keeps
     * {@see self::renderFrame()} pure for the empty-list, zero-viewport and
     * failed arms as well as the content path (sugar-treelist-012).
     */
    private function renderProseFrame(string $message): string
    {
        $swept = self::sweepForFrame($message);
        $rows  = $this->proseRows($swept);

        return $rows === null
            ? \implode("\n", \explode("\n", $swept))
            : $this->addressedFrame($rows);
    }

    /**
     * Full frame in the delta path's addressing: one CUP-homed,
     * erase-to-end write per row, so a frame replacing a taller one leaves no
     * stale row behind. Writes are joined with bare LFs; the last write
     * carries no terminator (sugar-treelist-016).
     *
     * @param list<string> $rows
     */
    private function addressedFrame(array $rows): string
    {
        $writes = [];
        foreach ($rows as $index => $content) {
            // CSI <row>;1 H homes the write; CSI K clears the stale tail.
            $writes[] = Ansi::CSI . ($index + 1) . ';1H' . $content . Ansi::CSI . 'K';
        }

        return \implode("\n", $writes);
    }

    /**
     * Row-granular delta against the memoized rows: only the rows whose bytes
     * changed are rewritten, each at its absolute screen position with its
     * stale tail erased. The content path and the prose frames share this one
     * sink — that is what lets a repeated prose frame cost zero bytes
     * (sugar-treelist-034). The last written row carries no trailing LF
     * (sugar-treelist-016).
     *
     * @param list<string> $previous
     * @param list<string> $rows
     */
    private function deltaRows(array $previous, array $rows): string
    {
        $writes = [];
        $rowCount = \max(\count($rows), \count($previous));
        for ($row = 0; $row < $rowCount; $row++) {
            $newRow = $rows[$row] ?? '';
            if ($newRow === ($previous[$row] ?? '')) {
                continue;
            }
            // CSI <row>;1 H homes the write; CSI K clears the stale tail.
            $writes[] = Ansi::CSI . ($row + 1) . ';1H' . $newRow . Ansi::CSI . 'K';
        }

        return \implode("\n", $writes);
    }

    // -------------------------------------------------------------------------
    // Internal rendering
    // -------------------------------------------------------------------------

    /**
     * Frame-content sweep: sugar-core's marked-frames sanitization, then a
     * CR→LF fold. {@see Sanitize::untrustedForMarkedFrames()} deliberately
     * keeps TAB, LF and CR (they are layout characters, not control damage) —
     * but a bare CR inside an ANSI frame returns the cursor to column 1 and
     * overwrites earlier content, so it must never ride a full-frame or
     * CUP+EL delta sink. Folding AFTER the sweep turns every CR into an
     * ordinary line break that hardWrap() already understands: content
     * SPLITS at a carriage return, it never splices. (Sanitize::
     * untrustedForDisplay() also folds CR, but it drops the zone-sentinel
     * sweep, so it cannot be this choke point.)
     */
    private static function sweepForFrame(string $text): string
    {
        return \str_replace(["\r\n", "\r"], "\n", Sanitize::untrustedForMarkedFrames($text));
    }

    /**
     * Frame-content sweep for a fragment spliced INSIDE an already-wrapped
     * row: a Prefixer/Suffixer return. Identical sanitization to
     * sweepForFrame(), then every line break is DROPPED rather than folded —
     * unlike item content, a gutter fragment has no row to break onto, and an
     * embedded LF here would fragment the frame row itself. The same choke,
     * then, with a stricter tail: control bytes, ANSI, and zone sentinels
     * stripped and no break survives, so an extension can neither forge a
     * frame nor split one.
     */
    private static function sweepForInline(string $text): string
    {
        return \str_replace(["\n", "\r"], '', self::sweepForFrame($text));
    }

    /**
     * Cut a raw value to the render window (bytes) on a codepoint boundary:
     * back over any trailing continuation bytes, then drop an orphaned or
     * truncated lead byte. A split codepoint would hand the /u-mode tokenizer
     * in hardWrap() a malformed chunk and silently drop the row
     * (sugar-treelist-012's failure shape) — the cut must never manufacture
     * that state at its own seam. A lone trailing CR is dropped for the same
     * reason on the fold leg: with its LF outside the window it is not a line
     * ending yet, and sweepForFrame() would invent one.
     */
    private static function cutRenderWindow(string $raw, int $window): string
    {
        $cut = \substr($raw, 0, $window);
        $end = \strlen($cut) - 1;
        while ($end >= 0 && (\ord($cut[$end]) & 0xC0) === 0x80) {
            $end--; // continuation bytes of a sequence whose lead survived
        }
        if ($end >= 0 && (\ord($cut[$end]) & 0xC0) === 0xC0) {
            $lead  = \ord($cut[$end]);
            $want  = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : 2);
            if (\strlen($cut) - $end < $want) {
                $end--; // lead truncated mid-sequence: drop it too
            }
        }
        if ($end >= 0 && $cut[$end] === "\r") {
            $end--; // CR whose LF never made the window
        }
        return \substr($cut, 0, $end + 1);
    }

    /**
     * Replace every maximal malformed UTF-8 subsequence with the substitute
     * character '?' (ASCII, one display cell).
     *
     * Well-formed input is untouched byte for byte (validated: € and emoji
     * survive intact), and the repair can only shrink or preserve length —
     * each invalid subsequence is at least one byte and yields exactly one —
     * so the render-window invariant "every displayed cell costs at least
     * one raw byte" keeps holding after repair. The durable core-side cure
     * is blocked (sugar-core Sanitize::repairUtf8 is private, an Outside
     * item), so the repair lives at this lib's own choke.
     */
    private static function repairUtf8(string $text): string
    {
        // sugar-treelist-035: the '?'-per-invalid-subsequence contract is
        // guaranteed, not ambient. mb_convert_encoding substitutes per the
        // process-wide mb_substitute_character setting, which neither this
        // lib nor the host is required to keep at 63: a host with =long gets
        // U+FFFD (2 cells) and =entity gets '&#65533;' (8), silently
        // reshaping the documented frame anatomy and overrunning the content
        // column the clamp sized as one cell. Arm '?' for the conversion and
        // restore whatever the host had (false = disabled round-trips as
        // null, the setter's own disable spelling).
        $previous = \mb_substitute_character();
        \mb_substitute_character(63);

        try {
            return \mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        } finally {
            \mb_substitute_character($previous === false ? null : $previous);
        }
    }

    /**
     * Viewport guarantee for an assembled row (sugar-treelist-006): the
     * reservation a Prefixer/Suffixer DECLARED at init time is what wrap and
     * suffix padding are charged against; whatever the extension actually
     * returned may be narrower, but it must never push the row past the
     * viewport — a component embedded in a multi-pane TUI cannot be allowed
     * to corrupt its siblings. The SUFFIX falls first (it is the outermost
     * decoration), then the PREFIX, and only after both gutters are spent
     * does the item CONTENT give cells; the loop always terminates with a
     * row that fits. Grapheme-safe: no codepoint is cut at its seam.
     */
    private function clampRowToViewport(string $prefix, string $content, string $suffix, ?int $legWidthSum = null): string
    {
        $line = $prefix . $content . $suffix;
        // sugar-treelist-031: the row composer already knows each leg's display
        // width, so their sum replaces the measure of the joined row — a string
        // whose key is new every frame. The sum is exact unless a leg OPENS with
        // a non-ASCII byte that could fuse into the previous leg's last cluster,
        // and a fusable seam still pays the full measure, so the fall order below
        // is always decided on real cells.
        $over = ($legWidthSum !== null && self::seamsAreAdditive($prefix, $content, $suffix))
            ? $legWidthSum - $this->width
            : $this->ansiWidth($line) - $this->width;
        if ($over <= 0) {
            return $line;
        }
        // Fall order: suffix, prefix, content — the earlier legs only pay
        // while cells remain in that leg.
        $hadContent = $content !== '';
        [$suffix, $dropped] = $this->dropRightCells($suffix, $over);
        $over -= $dropped;
        if ($over > 0) {
            [$prefix, $dropped] = $this->dropRightCells($prefix, $over);
            $over -= $dropped;
        }
        if ($over > 0) {
            [$content, ] = $this->dropRightCells($content, $over);
            if ($content === '' && $hadContent) {
                // Strict arm of the width-1 contract (sugar-treelist-039):
                // a content leg eaten whole by the clamp — the single 2-cell
                // grapheme in a 1-cell column — is substituted with a 1-cell
                // marker, never left as a silently EMPTY row (the t06 clamp
                // had traded the old over-wide row for data loss).
                $content = '?';
            }
        }
        return $prefix . $content . $suffix;
    }

    /**
     * Is the sum of these legs' individual widths the width of their
     * concatenation? Only a leg that OPENS with a non-ASCII byte can break the
     * equality: a cluster extension (combining mark, ZWJ, variation selector)
     * splices into the previous leg's last cluster instead of starting one. This
     * is the same seam rule hardWrap() applies to the row widths it carries
     * (sugar-treelist-031), so an ASCII seam is charged without a measure and a
     * fusable one is measured whole.
     */
    private static function seamsAreAdditive(string $prefix, string $content, string $suffix): bool
    {
        $behindLeg = false;
        foreach ([$prefix, $content, $suffix] as $leg) {
            if ($leg === '') {
                continue; // no leg, therefore no seam
            }
            if ($behindLeg && \ord($leg[0]) >= 0x80) {
                return false;
            }
            $behindLeg = true;
        }

        return true;
    }

    /**
     * Drop whole graphemes off the RIGHT of $s until at least $cells display
     * cells are released (never past the start of the string). Returns
     * [remainder, cellsReleased].
     *
     * @return array{0: string, 1: int}
     */
    private function dropRightCells(string $s, int $cells): array
    {
        if ($s === '' || $cells <= 0) {
            return [$s, 0];
        }
        $length = \grapheme_strlen($s);
        if ($length === null) {
            // Malformed bytes carry zero display width (Width::string agrees),
            // so there are no cells this field can honestly release; keeping
            // the string whole matches what the clamp already measures.
            return [$s, 0];
        }
        $keep   = $length;
        $released = 0;
        while ($keep > 0 && $released < $cells) {
            $released += \max(1, Width::string(\grapheme_substr($s, $keep - 1, 1)));
            $keep--;
        }
        return [\grapheme_substr($s, 0, $keep), $released];
    }

    /**
     * Render styled lines for a single item — applies prefix, optional padded
     * suffix, and per-item style. Behaviour-level cite: charmbracelet/
     * bubbles/list composes styled rows inside its delegate; this port
     * splits the same composition across the Prefixer/Suffixer doors and
     * joins them here (no upstream symbol matches this shape one-to-one,
     * so the cite names the design, not a method — sugar-treelist-016).
     *
     * @return list<string>
     */
    private function renderItem(int $itemIndex): array
    {
        $item = $this->items[$itemIndex];

        $prefixWidth = 0;
        $suffixWidth = 0;
        if ($this->prefixer !== null) {
            $prefixWidth = $this->prefixer->initPrefixer(
                $item->value, $itemIndex, $this->cursorIndex,
                $this->lineOffset, $this->width, $this->height,
                \count($this->items),
            );
        }
        if ($this->suffixer !== null) {
            $suffixWidth = $this->suffixer->initSuffixer(
                $item->value, $itemIndex, $this->cursorIndex,
                $this->lineOffset, $this->width, $this->height,
            );
        }

        $contentWidth = $this->width - $prefixWidth - $suffixWidth;
        // The floor joins the refusal (sugar-treelist-039): with a real
        // gutter reservation in play, a 1-3 cell content column is the same
        // failure the zero-width refusal already names - the gutters have
        // consumed the usable viewport - just arrived at one to three cells
        // earlier. Gutterless, narrow is the host's own choice and stays a
        // render, not a refusal (the pinned gutterless contract).
        if ($contentWidth <= 0 || ($prefixWidth + $suffixWidth > 0 && $contentWidth < self::MIN_CONTENT_WIDTH)) {
            // Gutter overrun is a refusal, not a blank: with shipped defaults
            // the reservation (~7 cells) exceeds narrow side-pane widths, and
            // every row used to render invisible while the cursor navigated
            // happily — the list LOOKED empty and nothing said why. The
            // adjacent degenerate geometry (zero viewport) already refused
            // loudly; both now share the localized-throw contract, and
            // view()'s height-tall error frame carries the sentence — which
            // is why this one refusal stays localized and carries the prose
            // marker: its message IS the frame copy (sugar-treelist-001).
            throw new \RuntimeException(Lang::t('list.no_content_width'), self::PROSE_REFUSAL_CODE);
        }

        // The item value is untrusted display data. Ansi::strip() alone removes
        // only ESC-initiated sequences, so bare C0 (NUL/BEL/BS/VT/FF/SO-US) and
        // DEL from the value would flow through renderItem() into BOTH view()
        // sinks. Sanitize::untrustedForMarkedFrames() is the single choke point:
        // it neutralizes C0/DEL/C1 AND sweeps the U+E000/U+E001 mouse-zone
        // sentinels, so a forged value can never open or steal a candy-mouse
        // zone on the consuming terminal. (Sanitize::untrusted() passes the
        // whole BMP private-use arena through BY CONTRACT — that is correct
        // for image-marker frames but wrong for a frame sink that composes
        // zone markers downstream; the marked-frames variant is the fleet cure.)
        // sweepForFrame() additionally folds CR to LF after the sanitization:
        // a mid-content bare CR survives untrusted() BY DESIGN and would
        // otherwise ride the CUP+EL delta as a cursor-return overwrite.
        // The legitimate SGR ESC is injected LATER by applyStyle(), after this
        // point, and therefore survives — item-value ANSI is stripped by design.
        // Row budget + scan window: no item can usefully contribute more rows
        // than the viewport shows (wrap() caps tighter still), so hardWrap()
        // extracts paragraphs lazily and stops at the budget — a pathological
        // 200k-line value costs O(budget), not O(value). The one shape
        // laziness cannot bound is a single huge paragraph, so the RAW scan
        // window is sized to the budget too: every displayed cell needs at
        // least one raw byte (repair, sanitize and CR-fold never grow the
        // value), so rowsNeeded × (contentWidth + 1) + 1 bytes is provably
        // enough, and anything beyond it is undisplaysize. The window is
        // additionally hard-capped at MAX_ITEM_RENDER_BYTES — a huge viewport
        // must not widen the scan past a fixed ceiling either. Whenever raw
        // bytes remain outside the window the tail was dropped and the frame
        // carries a loud truncation marker row: prefix content is never a
        // silent lie.
        // Malformed UTF-8 is repaired HERE, before any grapheme-aware step:
        // Sanitize is byte-oriented and preserves invalid sequences, and
        // grapheme_strlen() returns NULL for them — an over-long malformed
        // word used to collapse splitOverWidth() to one silently EMPTY row
        // while a SHORT malformed value emitted its raw bytes verbatim (the
        // same damage, shape-dependent). One repair path covers both.
        $rawValue = self::repairUtf8((string) $item->value);
        $rawLength = \strlen($rawValue);
        $rowCap    = $this->wrap > 0 ? $this->wrap : $this->height;
        $window    = min(
            $rawLength,
            self::MAX_ITEM_RENDER_BYTES,
            $rowCap * ($contentWidth + 1) + 1,
        );
        $valueTruncated = $window < $rawLength;
        $sweepSource    = $valueTruncated ? self::cutRenderWindow($rawValue, $window) : $rawValue;
        // hardWrap() answers [row, width] pairs (sugar-treelist-031): the
        // wrapper's carried width is what the suffix padding and the viewport
        // clamp are charged against below, so a frame stops measuring rows it has
        // just measured — above all the JOINED row, whose key is new every frame
        // and took a guaranteed miss + insert on the shared sugar-core Width memo.
        $wrapped   = $this->hardWrap(self::sweepForFrame($sweepSource), $contentWidth, $rowCap);
        $rawLines  = \array_column($wrapped, 0);
        $rowWidths = \array_column($wrapped, 1);
        if ($this->wrap > 0 && \count($rawLines) > $this->wrap) {
            $rawLines  = \array_slice($rawLines, 0, $this->wrap);
            $rowWidths = \array_slice($rowWidths, 0, $this->wrap);
        }
        if ($valueTruncated) {
            $marker      = Lang::t('list.render_truncated');
            $markerWidth = $this->ansiWidth($marker);
            if (\count($rawLines) >= $rowCap) {
                if ($rowCap === 1) {
                    // sugar-treelist-017: a one-row budget must not buy its
                    // announcement with the item's only content row. At the
                    // default one-line-per-item shape — a search-box dropdown, the
                    // headline use case — the old replacement erased the match the
                    // host listed and left the marker alone on the row: fail-silent
                    // content loss on the very path the marker string promises
                    // renders "its first window PLUS this loud row". The row now
                    // CLIPS to make room for the marker inline. Only a column too
                    // narrow to hold the marker beside anything degenerates to the
                    // marker by itself, which is what the viewport clamp trimmed it
                    // to in that geometry anyway.
                    $clipTo   = \max(0, $contentWidth - $markerWidth);
                    $clipped  = $rawLines[0];
                    $overflow = $rowWidths[0] - $clipTo;
                    if ($overflow > 0) {
                        [$clipped, ] = $this->dropRightCells($clipped, $overflow);
                    }
                    // The clip is kept only when it really landed. The remainder
                    // must fit the cells the marker leaves AND be a string the
                    // viewport clamp can still cut: dropRightCells() refuses to
                    // release cells from a malformed row (grapheme_strlen is null
                    // there), and a content leg it cannot trim would ride the frame
                    // over-wide — worse than the row it replaced. Where the clip
                    // cannot be honoured, the marker alone is exactly the shape the
                    // cap row has always made.
                    if ($clipped !== '' && \grapheme_strlen($clipped) !== null
                        && $this->ansiWidth($clipped) <= $clipTo) {
                        $rawLines[0] = $clipped . $marker;
                        // The joined row fuses at a non-ASCII seam (the marker
                        // opens with U+2026), so its width is measured, not summed.
                        $rowWidths[0] = $this->ansiWidth($rawLines[0]);
                    } else {
                        $rawLines[0]  = $marker; // the cap row announces the cut
                        $rowWidths[0] = $markerWidth;
                    }
                } else {
                    $rawLines[$rowCap - 1]  = $marker; // the cap row announces the cut
                    $rowWidths[$rowCap - 1] = $markerWidth;
                }
            } else {
                $rawLines[]  = $marker;
                $rowWidths[] = $markerWidth;
            }
        }
        $total = \count($rawLines);

        $output = [];
        foreach ($rawLines as $lineIdx => $lineContent) {
            // Extension returns splice into the row unswept otherwise: the
            // Model sweeps them to plain inline text (PB-TREELIST-M10) so a
            // prefixer/suffixer can forge neither a frame nor a row break.
            $linePrefix   = self::sweepForInline($this->prefixer?->prefix($lineIdx, $total) ?? '');
            $prefixCells  = $this->ansiWidth($linePrefix);
            $contentCells = $rowWidths[$lineIdx];

            // Suffix is only emitted (and content right-padded) when the suffixer
            // actually produces a non-empty marker for this line. Matches the
            // delegate composition in the primary design source (bubbles/list).
            // Padding is measured against the ACTUAL swept gutter widths so the
            // marker lands flush at the viewport edge and an extension that
            // returns more cells than it declared cannot push the row past the
            // viewport through the padding leg either (sugar-treelist-006).
            $lineSuffix  = '';
            $suffixCells = 0;
            if ($this->suffixer !== null) {
                $rawSuffix = self::sweepForInline($this->suffixer->suffix($lineIdx, $total));
                if ($rawSuffix !== '') {
                    $rawSuffixCells = $this->ansiWidth($rawSuffix);
                    $free  = $this->width - $prefixCells - $contentCells - $rawSuffixCells;
                    $pad   = \max(0, $free);
                    $lineSuffix  = \str_repeat(' ', $pad) . $rawSuffix;
                    $suffixCells = $pad + $rawSuffixCells;
                }
            }

            $line  = $linePrefix . $lineContent . $lineSuffix;
            // Viewport guarantee (sugar-treelist-006): a custom gutter that
            // returns more cells than its declared reservation used to flow
            // through verbatim — one hostile prefixer corrupted sibling panes
            // of a multi-pane TUI. The assembled row is clamped to the
            // viewport: the suffix gives cells first, then the prefix, and
            // only a spent gutter makes the value itself fall.
            $line = $this->clampRowToViewport($linePrefix, $lineContent, $lineSuffix,
                $prefixCells + $contentCells + $suffixCells);
            $style = ($itemIndex === $this->cursorIndex) ? $this->currentStyle : $this->lineStyle;
            if ($style !== '') {
                $line = $this->applyStyle($line, $style);
            }

            $output[] = $line;
        }

        return $output;
    }

    /**
     * Wrap text at contentWidth, preserving whitespace runs (2026-11-03).
     *
     * The old splitter broke on /\s+/ and rejoined with single spaces, which
     * silently ate indentation and double-spaced columns — exactly the tree
     * data a list renderer is for. Wrapping now tokenizes into word and
     * whitespace runs: a leading run (indent) stays attached to its line, an
     * interior run survives inside a line, a run straddling a wrap boundary
     * is consumed, and an empty logical line renders as an empty row
     * (paragraph breaks are content, not noise). An indent run wider than
     * the content column cannot be honoured and is dropped, matching the
     * old collapse.
     *
     * A word alone wider than the budget is split at DISPLAY-width boundaries
     * (SugarCore Width — CJK/emoji count 2 cells); a grapheme wider than the
     * whole budget cannot be split further and keeps its own (overflowing)
     * chunk.
     *
     * @param int|null $maxLines Stop after this many rows (row budget: the
     *                           paragraph walk stops there, so one pathological
     *                           value costs O(budget) per frame, not O(value)).
     *
     * sugar-treelist-031: each row rides out with the display width the wrap
     * loop already carried, so the row composer charges padding and clamping
     * against a width it does not have to re-derive. That carried width is the
     * width of the row AS EMITTED: part widths sum exactly across ASCII seams
     * and the loop re-measures whole wherever a non-ASCII token splices onto a
     * carried row, while a chunk of an over-wide word is measured rather than
     * re-using the sum that sized it (that sum floors every grapheme at one
     * cell, which a zero-width mark does not honour).
     *
     * @return list<array{0: string, 1: int}>  [row, display width]
     */
    private function hardWrap(string $text, int $contentWidth, ?int $maxLines = null): array
    {
        if ($contentWidth <= 0) {
            // Mirror of renderItem()'s gutter-overrun refusal: a zero-width
            // wrap budget must never degrade to a silent blank row for any
            // future caller (renderItem refuses before reaching here today).
            // Marked like renderItem's refusal: localized frame copy.
            throw new \RuntimeException(Lang::t('list.no_content_width'), self::PROSE_REFUSAL_CODE);
        }
        $budget = $maxLines ?? \PHP_INT_MAX;

        $lines = [];
        // Lazy paragraph extraction: a strpos-driven walk, so the scan stops
        // at the row budget instead of materialising all 200k lines of a huge
        // value before the first budget check can fire. (A bounded explode()
        // would fuse the tail paragraphs on their newlines into one "line"
        // and smuggle raw \n into a rendered row; taking one whole paragraph
        // at a time does not.) The walk mirrors explode()'s trailing-paragraph
        // semantics exactly: "a\n" yields ["a", ""].
        $offset = 0;
        $length = \strlen($text);
        do {
            $breakAt       = \strpos($text, "\n", $offset);
            $end           = $breakAt === false ? $length : $breakAt;
            $paragraphLine = \substr($text, $offset, $end - $offset);
            $offset        = $end + 1;
            // HTAB is a layout command, not content: the host terminal would
            // expand it to a tab stop no width calculation here can see, so
            // the frame could exceed its column budget. Expand to spaces
            // (run length preserved) instead of smuggling a jump into a row.
            // (The old /\s+/ splitter collapsed tabs with everything else;
            // CR never reaches here either — sweepForFrame() folds it into
            // an LF upstream of the split.)
            $paragraphLine = \strtr($paragraphLine, "\t", ' ');
            if ($paragraphLine === '') {
                $lines[] = ['', 0];
                if (\count($lines) >= $budget) {
                    return $lines;
                }
                continue;
            }

            // Alternate: word, run, word, run, … (first element may be ''
            // when the line opens with whitespace). sugar-treelist-032: the
            // parity of the capture alternation IS the whitespace test —
            // DELIM_CAPTURE guarantees even chunks are words and odd chunks
            // are the runs matched by (\s+), so the per-token re-scan this
            // loop used to pay for every chunk is gone. The preg_split false
            // fallback (invalid UTF-8) yields a single even chunk, which the
            // old /\A\s+\z/u test (likewise false on invalid UTF-8) already
            // classified as a word.
            $tokens = \preg_split('/(\s+)/u', $paragraphLine, -1, \PREG_SPLIT_DELIM_CAPTURE)
                ?: [$paragraphLine];

            $current      = '';
            $currentWidth = 0;
            $pending      = '';
            $pendingWidth = 0;
            foreach ($tokens as $tokenIndex => $token) {
                if ($token === '') {
                    continue;
                }
                if (($tokenIndex & 1) === 1) {
                    $pending      = $token;
                    $pendingWidth = $this->ansiWidth($token);
                    continue;
                }

                $tokenWidth = $this->ansiWidth($token);

                if ($tokenWidth > $contentWidth) {
                    // Unbreakable word: flush, then chunk it with the pending
                    // run still attached (the indent rides the first chunk).
                    if ($current !== '') {
                        $lines[] = [$current, $currentWidth];
                        $current      = '';
                        $currentWidth = 0;
                        if (\count($lines) >= $budget) {
                            return $lines;
                        }
                    }
                    $chunks = $this->splitOverWidth(
                        $pending . $token,
                        $contentWidth,
                        $budget - \count($lines),
                    );
                    $pending      = '';
                    $pendingWidth = 0;
                    foreach ($chunks as [$chunk, $chunkWidth]) {
                        $lines[] = [$chunk, $chunkWidth];
                        if (\count($lines) >= $budget) {
                            return $lines;
                        }
                    }
                    continue;
                }

                if ($current === '' && $pendingWidth > $contentWidth) {
                    $pending      = ''; // an indent wider than the column cannot fit
                    $pendingWidth = 0;
                }

                // Carried widths replace the whole-concat re-measure that made
                // this loop O(row-length²) on wide viewports (a 1500-word line
                // in a 5000-col panel measured 220 ms). The sum is exact
                // unless the token FUSES into the last cluster of the carried
                // row, and a cluster extension (combining mark, ZWJ, variation
                // selector) is never ASCII: an open non-ASCII token spliced
                // directly onto a carried row is re-measured whole at the seam.
                // A pending whitespace run absorbs any leading mark (ASCII
                // seams are additive), and an overcount can only flush a row
                // early, which is safe. Plain word/whitespace rows never pay a
                // re-measure.
                $candidateWidth = $currentWidth + $pendingWidth + $tokenWidth;
                if ($current !== '' && $pending === ''
                    && $candidateWidth <= $contentWidth && \ord($token[0]) >= 0x80) {
                    $candidateWidth = $this->ansiWidth($current . $token);
                }

                if ($current !== '' && $candidateWidth > $contentWidth) {
                    $lines[] = [$current, $currentWidth]; // the run straddling the break is consumed
                    if (\count($lines) >= $budget) {
                        return $lines;
                    }
                    $current      = $token;
                    $currentWidth = $tokenWidth;
                } else {
                    $current      = $current . $pending . $token;
                    $currentWidth = $candidateWidth;
                }
                $pending      = '';
                $pendingWidth = 0;
            }

            if ($current !== '') {
                $lines[] = [$current, $currentWidth];
                if (\count($lines) >= $budget) {
                    return $lines;
                }
            }
        } while ($offset <= $length);

        return $lines !== [] ? $lines : [['', 0]];
    }

    /**
     * Split a word that exceeds maxWidth into cell-budgeted chunks.
     *
     * Chunks accumulate whole graphemes while their DISPLAY WIDTH (SugarCore
     * Width — CJK/emoji count 2 cells) fits maxWidth; grapheme-count
     * chunking let a CJK word of width 16 through a 12-cell viewport
     * unsplitted. A grapheme wider than the whole budget cannot be split
     * further and keeps its own chunk here; the row-composition clamp
     * (clampRowToViewport) then substitutes a 1-cell marker for content it
     * would otherwise erase — the strict arm of the sugar-treelist-039
     * contract: geometry is never bought by silently dropping caller data.
     * Pinned by ModelTest::testUnsplittableWideGraphemeIsSubstitutedNotErasedAtWidthOne.
     *
     * @param int|null $maxChunks Stop after this many chunks (row budget).
     *
     * @return list<array{0: string, 1: int}>  [chunk, display width]
     */
    private function splitOverWidth(string $word, int $maxWidth, ?int $maxChunks = null): array
    {
        $chunks = [];
        // grapheme_str_split() is unavailable on older bundled ext-intl, so
        // walk grapheme units explicitly via grapheme_substr.
        $total = \grapheme_strlen($word);

        for ($start = 0; $start < $total;) {
            $end = $start;
            $width = 0;
            while ($end < $total) {
                $graphemeWidth = \max(1, Width::string(\grapheme_substr($word, $end, 1)));
                if ($end > $start && $width + $graphemeWidth > $maxWidth) {
                    break;
                }
                $width += $graphemeWidth;
                $end++;
            }
            $chunk = \grapheme_substr($word, $start, $end - $start);
            // The width EMITTED with the chunk is measured, not the $width that
            // sized it: that sum floors every grapheme at one cell so a zero-width
            // mark still spends budget (which is what stops an over-wide word from
            // looping forever), while the row widths callers are charged against
            // must be the chunk's real cell count (sugar-treelist-031).
            $chunks[] = [$chunk, Width::string($chunk)];
            $start = $end;
            if ($maxChunks !== null && $maxChunks > 0 && \count($chunks) >= $maxChunks) {
                break; // row budget reached: the remainder is never displayed
            }
        }

        return $chunks ?: [['', 0]];
    }

    // -------------------------------------------------------------------------
    // Style helpers
    // -------------------------------------------------------------------------

    /**
     * Re-validate at the splice point (defense in depth): setters already
     * reject non-SGR styles, but reflection into the now-private fields must
     * still not smuggle an OSC/APC/other escape into the output stream.
     * The per-frame tuple memo (sugar-treelist-058) is keyed on the RAW
     * style string — any mutated or reflection-bent value misses the memo
     * and pays the full sgrCodes gate again.
     */
    private function applyStyle(string $s, string $style): string
    {
        // Simple ANSI SGR: \e[Xm or \e[X;Y;Zm
        if ($style === '') {
            return $s;
        }
        $memo = self::$sgrSpliceMemo;
        if ($memo !== null && \array_key_exists($style, $memo)) {
            $codes = $memo[$style];
            // Recency bump: re-insert so the FIFO eviction below always drops
            // the least-recently-spliced style, never a hot one.
            unset($memo[$style]);
            $memo[$style] = $codes;
            self::$sgrSpliceMemo = $memo;
        } else {
            $codes = self::sgrCodes($style);
            $memo ??= [];
            $memo[$style] = $codes;
            if (\count($memo) > self::SGR_SPLICE_MEMO_SLOTS) {
                unset($memo[\array_key_first($memo)]);
            }
            self::$sgrSpliceMemo = $memo;
        }
        if ($codes === '') {
            return $s;
        }
        return Ansi::CSI . $codes . 'm' . $s . Ansi::reset();
    }

    /**
     * Validate an ANSI SGR style string and return its bare numeric parameters.
     *
     * The style may be wrapped (`"\e[1;31m"`) or bare (`"1;31"`); either form is
     * stripped to the parameter bytes. Anything outside the SGR grammar
     * (`[0-9;]`) is rejected so a caller-supplied style cannot smuggle an
     * OSC/APC/other escape sequence into the emitted stream — a terminal-escape
     * injection that could rewrite the title, run clipboard/hyperlink payloads,
     * or corrupt the display.
     *
     * @throws \InvalidArgumentException when $style contains non-SGR bytes.
     */
    private static function sgrCodes(string $style): string
    {
        if ($style === '') {
            return '';
        }
        // Lax by design: trim() also swallows stray [, ] and m spellings
        // ("m1;3", "[;1"), so those parse as the same SGR parameters. That is
        // cosmetic acceptance, never injection — anything beyond [0-9;] that
        // survives the trim is rejected below, which is what the README's
        // "reject non-SGR escapes" promise rests on. The charlist names ESC
        // once (sugar-treelist-040; it used to carry both \e and \x1b — the
        // same 0x1B byte twice); the C1 CSI byte (0x9B) is deliberately NOT
        // trimmed — it survives the trim only to be refused by the gate.
        $codes = \trim($style, "\e[]m");
        if (\preg_match('/^[0-9;]*$/', $codes) !== 1) {
            throw new \InvalidArgumentException(
                'Style must contain only ANSI SGR parameters (digits and semicolons); '
                . 'escape or control sequences are not allowed.',
            );
        }
        return $codes;
    }

    /** Compute printable (non-ANSI) cell width. */
    private function ansiWidth(string $s): int
    {
        return Width::string($s);
    }

    /**
     * Reset the previous-frame row memo, forcing the next view() to emit
     * a full frame (used on window resize or cursor-position-lost events).
     *
     * This method intentionally mutates the internal state for performance
     * reasons in the event-stream context. The alternative (returning a new
     * model with previousRows=null) would require callers to track the
     * returned instance, which breaks the typical event-handler pattern
     * where the same model instance is reused across frames. The mutation
     * is safe because it only affects delta framing, not item data.
     *
     * The memo travels with the instance lineage: mutate()-built clones
     * inherit it, so rendering DIFFERENT lineages alternately onto one
     * terminal without a reset here produces deltas against the other
     * lineage's rows. Call resetPreviousFrame() on the model you are about
     * to paint whenever you switch which instance owns the screen.
     */
    public function resetPreviousFrame(): void
    {
        $this->previousRows = null;
    }
}
