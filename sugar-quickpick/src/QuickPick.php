<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick;

use SugarCraft\Core\Util\Tty;
use SugarCraft\Core\Util\Width;
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Sentinel;
use SugarCraft\QuickPick\Support\AnsiWalk;
use SugarCraft\QuickPick\Support\ResizeSlot;
use SugarCraft\QuickPick\Support\UntrustedText;
use SugarCraft\QuickPick\Support\WidthMemo;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Pty\SignalForwarder;

/**
 * The QuickPick — fuzzy finder / quick-pick overlay component.
 *
 * Renders a filterable list overlay on top of a background view.
 * Background continues to update while the overlay is shown.
 *
 * The component itself reads no input and decodes no keys: it is state and
 * rendering only. The host wires terminal events onto type()/backspace()/
 * cursor*()/selected()/hide() (see README “Wiring keyboard input”).
 *
 * Mirrors the state-and-rendering core of Genekkion/theHermit `list.Model`
 * (list/model.go: shown flag, dimensions, cursor, offset, items, filtered
 * view); the composition contract, bars, and i18n catalogue are native to
 * sugar-quickpick. History persistence is NOT this lib's machinery — the
 * P2-10 merge moved the one surviving FileHistory into sugar-readline
 * (SugarCraft\Readline\History\FileHistory); hosts inject history values
 * into the filter list themselves.
 *
 * Hand-carried withers (dated exemption, S-X06 ruling 2026-11-13, stamped
 * 2026-12-21): this carrier exceeds the seven-input threshold at which the
 * ruling routes `with*()` through one `mutate()`, and it deliberately keeps
 * the clone-and-assign shape — the exemption adjudicated by the qp-S19
 * API-shape sweep (sugar-quickpick-049). Behavioral immutability holds:
 * every setter clones and the receiver is never mutated (the README's
 * identity sentence states the binding rule). The shape is deliberate
 * because most bodies must post-clone recompute anyway — width-memo
 * invalidation, corpus-memo rebuild, zone-epoch bump, re-filter, cursor
 * reset — so a named `mutate()` would carry the untouched fields and still
 * leave every body hand-written after it. A full `Concerns\Mutable`
 * adoption across this 20+-field carrier is the recorded owner alternative.
 * MutateDriftGuardTest walks only candy-code/src, so no guard polices this
 * shape in siblings; the enforcement gap is the fleet note in this lib's
 * CALIBER_LEARNINGS.md.
 *
 * @see https://github.com/Genekkion/theHermit
 */
final class QuickPick
{
    /**
     * Maximum filter length in CODEPOINTS (256).
     *
     * The cap bounds two things at once: per-frame matcher work (every
     * keystroke re-filters and re-highlights the whole corpus) and the width
     * of the header row the filter is echoed into. Input beyond it is not
     * refused whole — {@see type()} clamps the appended run to the remaining
     * budget, so a paste at 255 lands exactly 256 and no more; once the
     * filter is AT the cap, further input is refused and the header edge
     * shows the overflow indicator (see {@see filterAtCap()}).
     */
    public const MAX_FILTER_LENGTH = 256;

    /**
     * The genuine file descriptor behind PHP's `STDIN` constant.
     *
     * `attachSigwinch()` has to hand `ioctl(TIOCSWINSZ)` a DESCRIPTOR number,
     * and an `(int)` cast of a PHP stream yields something else entirely: its
     * RESOURCE ID. MEASURED on PHP 8.3.6 in a fresh CLI process — `(int) STDIN`
     * is 1, `(int) STDOUT` is 2, `(int) STDERR` is 3, over descriptors 0, 1
     * and 2. So the former `(int) \STDIN` argument addressed descriptor 1, which
     * is STDOUT: the ioctl reached the terminal only while stdout happened to BE
     * that terminal, and silently no-op'd (rc != 0, so `$onResize` never fired)
     * as soon as stdout was redirected to a pipe or file. Same defect class
     * sugar-core addresses in `Tty\PosixBackend::descriptorForStream()` — which
     * is documented as internal to sugar-core, so it is not callable from here.
     *
     * The READ side was never wrong: `ttySize()` passes the `STDIN` *resource*
     * to `Tty`, which resolves the descriptor itself. This constant exists so
     * both sides name one stream — the write targets the descriptor whose
     * geometry the read queries.
     */
    private const STDIN_DESCRIPTOR = 0;

    /** Padding added to prompt+filter length when computing auto width. */
    private const WIDTH_PAD_HEADER = 5;

    /** Padding added to longest item length when computing auto width. */
    private const WIDTH_PAD_ITEM = 2;

    /** @var list<Item> */
    private array $allItems = [];

    /**
     * -009/-037 corpus memos, rebuilt ONLY where $allItems is replaced
     * (ctor, withItems) — never on a keystroke path:
     *  - folded: per-item lowercase spelling + codepoint length (anchor pass)
     *  - valueSlots: distinct-value slots with the orders that carry each
     *  - valueToSlot / orderToSlot: the hash maps feeding both.
     *
     * @var list<array{folded: string, length: int}>
     */
    private array $foldedMemo = [];

    /** @var list<array{value: string, orders: list<int>}> */
    private array $valueSlots = [];

    /** @var array<string, int> candidate value => slot index */
    private array $valueToSlot = [];

    /** @var list<int> item order => slot index */
    private array $orderToSlot = [];

    /**
     * Batch-SUPPORT probe cache (-037), keyed by ranker identity; a WeakMap
     * survives the fluent clones (object properties copy by handle) and
     * releases entries with the ranker itself.
     *
     * @var \WeakMap<FuzzyMatcher, bool>|null
     */
    private ?\WeakMap $batchSupport = null;

    /** @var list<Item> */
    private array $filteredItems = [];

    /**
     * Generation epoch for the row-zone vocabulary (-018).
     *
     * Bumped by every mutation that re-derives the filtered list (withItems,
     * withFilterFn, withRanker, show without preserve, type, backspace,
     * clear) and minted into rowZoneId(), so an id captured from a painted
     * frame resolves only against the very list it was painted from: a
     * same-length list SWAP answers null through itemAtRowZoneId() instead
     * of handing back the different item that now sits at the same ordinal.
     * Mutations that leave the filtered list alone (cursor moves, prompt,
     * visibility, show(preserve: true)) never bump it, so ids stay live
     * across ordinary repaints.
     */
    private int $zoneEpoch = 0;

    /**
     * How many full-substring hits the anchor rule alone rejected on the
     * last filter pass (-032). Recomputed with every keystroke on the
     * substring path; reset to 0 by the empty-text and ranker paths, which
     * carry no anchor rule, and by the substring path itself while
     * withAnchorBias(false) is in force (-062: no bias, no bias-drops). The
     * renderer turns it into the 'hidden by anchor bias' hint row.
     */
    private int $anchorDropped = 0;

    /**
     * P2-10 narrowing (rank 59): the raw filter text of the last substring
     * pass, and the corpus orders whose folded value contained that pass's
     * needle — the complete substring-hit set, BEFORE the anchor rule and
     * the host predicate were applied. When a keystroke only EXTENDS the
     * previous text, the next walk can start from these survivors: case
     * folding in mb_strtolower is a context-free per-codepoint map, so the
     * folded previous needle is a prefix of the folded new needle, and any
     * value containing the new needle must also contain the old one. The
     * seed is therefore a superset of the true hits, the per-item
     * {@see mb_strpos()} still decides every one, and the output stays
     * byte-identical to a full-corpus walk. Reset whenever a pass cannot
     * chain: the empty-text and ranker paths, withItems() corpus swaps, and
     * the show()/clear() resets that assign filtered state directly.
     */
    private ?string $narrowFrom = null;

    /** @var list<int> corpus orders, ascending — the last pass's full hit set */
    private array $narrowOrders = [];

    private bool $isShown = false;

    /** 0-based cursor index within filteredItems. */
    private int $cursor = 0;

    private string $filterText = '';

    private string $prompt = '> ';

    /** @var \Closure(string $item, bool $isSelected, int $number = 0): string */
    private \Closure $itemFormatter;

    /**
     * Whether the item's ordinal reaches the formatter (-073). The house
     * default renders "$number. " for number > 0; with a false flag both
     * this property's readers pass number 0, so the default formatter
     * renders the cursor dot alone and a custom formatter sees "no number"
     * through the same documented channel — no formatter rewrite needed to
     * opt out of numbering.
     */
    private bool $numbered = true;

    /** @var \Closure(Item $item): bool Filter function applied to items. */
    private \Closure $filterFn;

    private ItemFactory $itemFactory;

    /**
     * Optional fuzzy ranker. When set, a non-empty filter text is scored against
     * every item's value via sugar-fuzzy (true subsequence matching) and the
     * filtered list is ordered by descending score instead of the default
     * substring/anchor filter; match highlighting follows the scored indices.
     */
    private ?FuzzyMatcher $ranker = null;

    /**
     * Whether the substring pass applies the anchor rule (-062). True (the
     * shipped default) keeps a hit only when its first occurrence starts in
     * the first half of the folded label; false downgrades the pass to
     * plain case-folded containment — every substring hit is kept, in
     * corpus order. The drop census follows the switch: off means every hit
     * is accepted, so {@see $anchorDropped} lands on 0 and the disclosure
     * row cannot claim drops the rule never made.
     */
    private bool $anchorBias = true;

    /** Match highlight style (ANSI SGR codes, e.g. "\e[33m"). */
    private string $matchStyle = '';

    /**
     * Host-provided group label per item value (e.g. "Files" vs
     * "Directories"). Returns ?string: null or '' means the item is
     * ungrouped. The lib never derives groups itself — it has no idea what a
     * value MEANS; the host that built the list does (§6 #19 grouped rows).
     */
    private ?\Closure $groupLabelFor = null;

    /**
     * Paint a header row at the start of each labelled run. Opt-ON default:
     * every existing consumer's frames stay byte-identical until a host asks
     * for grouping.
     */
    private bool $groupHeaders = false;

    /** ANSI SGR style applied to group header rows, mirror of $matchStyle. */
    private string $groupHeaderStyle = '';

    /** Height of the overlay list window. */
    private int $windowHeight = 10;

    /** Width of the overlay window (0 = auto from prompt). */
    private int $windowWidth = 0;

    /**
     * Authoritative match indices from the last ranked filter pass, keyed by
     * the item object itself (a WeakMap so discarded items are collected).
     * The renderer consumes these instead of re-asking the ranker (-069) and
     * instead of ever looking at formatter output for match targets (-060).
     *
     * @var \WeakMap<Item, list<int>>
     */
    private \WeakMap $rankedHits;

    /**
     * Auto-width cache, shared by handle across every clone of this family
     * (see {@see WidthMemo}). Kept as an object, not a property, so that a
     * resize observed by ANY instance invalidates the view of ALL of them.
     */
    private WidthMemo $widthMemo;

    /** Top-left X offset for the overlay. */
    private int $xOffset = 0;

    /** Top-left Y offset for the overlay. */
    private int $yOffset = 0;

    /**
     * Optional size-provider seam for {@see ttySize()}. Null runs the sugar-core
     * Tty ladder. Hosts that already track their geometry (a TEA loop watching
     * its own resize events) can inject a zero-probe answer; tests inject
     * throwing and zero-answering doubles to pin the net (-014).
     *
     * @var \Closure(): array{cols: int, rows: int}|null
     */
    private ?\Closure $ttySizeProvider = null;

    /** Border rune set for the overlay window (composed from sugar-style). */
    private ?Border $border = null;

    /** Style for the overlay window (composed from sugar-style). */
    private ?Style $style = null;

    /** Help bar rendered below the filter list. */
    private ?HelpBar $helpBar = null;

    /** Status bar rendered at the bottom of the overlay. */
    private ?StatusBar $statusBar = null;

    /**
     * The resize callback's home, shared by handle across every clone of this
     * family (see {@see ResizeSlot}) exactly like {@see WidthMemo}. The
     * installed SIGWINCH handler reads the slot on every signal, so
     * withOnResize() retargets a live attach and withOnResize(null) detaches
     * it — the callback is no longer frozen to the attach-time instance (-013).
     */
    private ResizeSlot $resizeSlot;

    /**
     * All three seeds are factory-reachable through {@see new()} as well
     * (S-28/-056); the fluent path is the filterFn builder — withFilterFn()
     * today, canonically withFilterFn() after the naming sweep (S-24).
     *
     * @param array<array-key, string|Item> $items
     * @param \Closure(string $item, bool $isSelected, int $number = 0): string|null $itemFormatter
     * @param \Closure(Item $item): bool|null $filterFn
     */
    public function __construct(
        array $items = [],
        ?\Closure $itemFormatter = null,
        ?\Closure $filterFn = null,
    ) {
        $this->widthMemo     = new WidthMemo();
        $this->resizeSlot    = new ResizeSlot();
        $this->rankedHits    = new \WeakMap();
        $this->itemFactory   = new ItemFactory();
        $this->allItems      = $this->coerceItems($items);
        $this->installCorpusMemos();
        $this->filteredItems = $this->allItems;
        $this->itemFormatter = $itemFormatter
            ?? fn (string $item, bool $selected, int $number = 0): string =>
                ($selected ? '● ' : '  ') . ($number > 0 ? "$number. " : '') . $item;
        $this->filterFn = $filterFn
            ?? fn (Item $item): bool => true;
    }

    // -------------------------------------------------------------------------
    // Factory
    // -------------------------------------------------------------------------

    public static function new(
        array $items = [],
        ?\Closure $itemFormatter = null,
        ?\Closure $filterFn = null,
    ): self {
        return new self($items, $itemFormatter, $filterFn);
    }

    // -------------------------------------------------------------------------
    // Configuration (with* fluent setters)
    // -------------------------------------------------------------------------

    /**
     * Replace the item list.
     *
     * The current filter text is KEPT — the new list is immediately
     * re-filtered with it (withItems() is not “clear the filter”). The
     * cursor resets to 0.
     */
    public function withItems(array $items): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidateItems();
        $clone->allItems = $clone->coerceItems($items);
        $clone->installCorpusMemos();
        // P2-10: corpus orders just changed meaning — the old survivor list
        // indexes a corpus that no longer exists. Force the next pass full.
        $clone->narrowFrom   = null;
        $clone->narrowOrders = [];
        $clone->anchorDropped = 0; // -011: the census pairs with the seed — no active bias may still report drops
        // Early exit when no filter active — avoid applyFilter() overhead for the common empty-text case.
        $clone->filteredItems = $clone->filterText === ''
            ? $clone->allItems
            : $clone->applyFilter($clone->filterText);
        $clone->zoneEpoch++;
        $clone->cursor = 0;
        return $clone;
    }

    public function withPrompt(string $prompt): self
    {
        $clone = clone $this;
        // The prompt feeds computeWidth(); a stale cache would keep the old
        // header-sized frame after a longer prompt arrives (M10).
        $clone->widthMemo->invalidate();
        $clone->prompt = $prompt;
        return $clone;
    }

    public function withMatchStyle(string $ansiStyle): self
    {
        $clone = clone $this;
        $clone->matchStyle = $ansiStyle;
        return $clone;
    }

    /**
     * Arm group labelling: $resolver receives an item's raw value and answers
     * ?string. Pair with withGroupHeaders() to actually paint them; setting a
     * resolver alone changes nothing on screen (headers stay opt-ON).
     *
     * Takes a `\Closure`, not a bare `callable`, to match the rest of the
     * fluent-builder family (sugar-quickpick-064): the store was already
     * `?\Closure` and every in-repo call site passes a closure, so the
     * `fromCallable` hop had no consumer left.
     */
    public function withGroupLabel(\Closure $resolver): self
    {
        $clone = clone $this;
        $clone->groupLabelFor = $resolver;
        return $clone;
    }

    /** Turn group header rows on/off. Default OFF (§6 #19). */
    public function withGroupHeaders(bool $on = true): self
    {
        $clone = clone $this;
        $clone->groupHeaders = $on;
        return $clone;
    }

    /** SGR style wrapped around header rows, blank = unstyled. */
    public function withGroupHeaderStyle(string $ansiStyle): self
    {
        $clone = clone $this;
        $clone->groupHeaderStyle = $ansiStyle;
        return $clone;
    }

    /**
     * Set the overlay window height in ROWS of the frame — header and
     * separator included, so the visible item count is $h - 2, minus one
     * more row when the overflow marker is needed. The marker shows only
     * when it fits inside the window: if reserving its row would empty
     * the list band, the marker is suppressed rather than growing the
     * frame (-002). -003: grouped headers are COUNTED IN that budget —
     * the window walk pays for every header it emits, and the selected
     * row stays painted because the window slides to it when the shrink
     * would push the cursor off the tail.
     *
     * The windowed region — header, separator, item rows, headers, chrome
     * — is emitted as EXACTLY the frame's row budget: $h is the MAXIMUM,
     * padded up to it when short, clamped when any row would overflow,
     * never grown past it. The budget shrinks on short terminals —
     * `min($h, ttyRows − reserved chrome)` (border and visible help/status
     * rows come off the screen first; floor two rows) — so the composed
     * frame fits the screen (-029). On a roomy screen the budget is $h.
     *
     * Chrome states live in the item area: the overflow marker
     * '  ↕ showing %d-%d of %d' — its range describes rows ACTUALLY
     * PAINTED (-003) —, the anchor-bias disclosure, folded into the
     * marker row when both fire so the slice never amputates either
     * (-004), '  no matches' when a non-empty filter matches nothing,
     * '  no items' when the corpus itself is empty (-028), and — when
     * even the collapsed budget cannot afford one item row while items
     * exist — '  N hidden — window too short' in place of the separator
     * band (-002). Item and header rows are truncateAnsi-clipped to the
     * frame; these chrome rows are pad-only — never intentionally
     * truncated — so on a frame narrower than the text they keep their
     * full length: the spill passes the border column over an empty
     * background, and over a background-backed row it pushes the
     * surviving tail rightward instead of overwriting it (clipping them
     * to the frame would be a deliberate behavior change and is not
     * done).
     *
     * Clamped to a minimum of 2: below that no item row can ever exist,
     * and at exactly 2 the frame is header + separator only — no chrome
     * row survives the clamp. helpBar/statusBar rows are appended BELOW
     * the windowed region — the composited frame may exceed $h when they
     * are visible — but are reserved for by the terminal-row budget, so
     * the whole frame still fits a short screen (-029). That reservation
     * collapses before the floor is reached: when it would starve the
     * list of its only item row while items exist, the help row goes
     * first, then the status row (-002). The floor is a floor, not a
     * promise — on a screen too short to spare header + separator +
     * reserved chrome the frame can still overrun by the rows the
     * terminal could not spare (-009, disclosed posture: a slightly
     * overflowing minimal frame beats rendering nothing honest; the
     * stricter bars-hide alternative is an owner call and not taken).
     */
    public function withWindowHeight(int $h): self
    {
        $clone = clone $this;
        $clone->windowHeight = \max(2, $h);
        return $clone;
    }

    /**
     * Set the overlay width in cells.
     *
     * The domain rule (-027): negatives are meaningless and clamp to 0 =
     * auto (width computed from prompt + items, clamped to the terminal
     * minus the border's two runes when one is attached, -001). A positive
     * value is the OUTER width — when a border is attached via
     * withBorder(), two of those cells go to the side runes, and the
     * render clamps such a frame to a border-consumed minimum of 3 cells
     * (two runes + one content cell) so the border is never sliced.
     * An over-wide positive value is clamped to the live terminal's
     * columns at compose time — a frame wider than the screen would
     * wrap, breaking the composite's width contract.
     */
    public function withWindowWidth(int $w): self
    {
        $clone = clone $this;
        // -027: negatives used to reach view() verbatim; only `> 0` hid
        // them. Normalise at the boundary so the field is always trusted
        // downstream (0 = auto, positive = outer width).
        $clone->windowWidth = \max(0, $w);
        return $clone;
    }

    /**
     * Position the overlay at (x, y) cells into the background. Pure
     * placement: it does NOT show or hide the overlay (M4).
     *
     * Negative offsets would index the background from the wrong side and
     * silently smear the composite; they clamp to 0 (mm8). The column is
     * clamped at compose time so the overlay never starts past the live
     * terminal's right edge (-063: withOffset(1000, 0) used to emit
     * 1023-cell rows).
     */
    public function withOffset(int $x, int $y): self
    {
        $clone = clone $this;
        $clone->xOffset = \max(0, $x);
        $clone->yOffset = \max(0, $y);
        return $clone;
    }

    /**
     * Set the formatter for item display lines.
     *
     * The closure receives the item's value (string), a bool indicating
     * whether it is currently selected, and optionally the item's number
     * (int, default 0) — it always returns the formatted display string.
     * A list switched off numbering with withNumbered(false) hands every
     * row number 0 through that same channel.
     */
    public function withItemFormatter(\Closure $fn): self
    {
        $clone = clone $this;
        // Item widths feed computeWidth() through the formatter; the per-item
        // measurement table belongs to the old closure and must not survive
        // the swap (M10).
        $clone->widthMemo->invalidateItems();
        $clone->itemFormatter = $fn;
        return $clone;
    }

    /**
     * Turn the printed ordinals on or off (-073).
     *
     * Upstream's numbering is opt-in; before this builder the only opt-out
     * was installing a custom item formatter — which also threw away the
     * house cursor dot and forced the host to re-derive it. The flag rides
     * the documented number channel instead: off means the formatter is
     * handed 0 for every row, which the house default renders as dot-only
     * and a custom formatter can honor the same way.
     *
     * Flipping the flag changes every row's width, so the per-item
     * measurement table goes with it (same discipline as
     * withItemFormatter(), M10).
     */
    public function withNumbered(bool $numbered = true): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidateItems();
        $clone->numbered = $numbered;
        return $clone;
    }

    public function withFilterFn(\Closure $fn): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->filterFn = $fn;
        $clone->filteredItems = $clone->applyFilter($clone->filterText);
        $clone->zoneEpoch++;
        $clone->cursor = 0;
        return $clone;
    }

    /**
     * Set (or clear, with null) a sugar-fuzzy ranker. When set, a non-empty
     * filter text ranks items by descending fuzzy score (true subsequence match)
     * instead of the default contiguous-substring/anchor filter, and match
     * highlighting follows the scored indices. The custom filterFn still applies
     * as a predicate. Pass null to restore the default substring behaviour.
     *
     * Coupling rule (-050): ranking and emphasis are separate switches. A
     * ranker alone REORDERS and scores — nothing is painted until a match
     * style is set via withMatchStyle(); with a ranker installed but an empty
     * style, the scored indices simply go unrendered. Ship both together
     * (`->withRanker($m)->withMatchStyle("\e[33m")`) unless the reordering is
     * the whole point.
     *
     * Cost: the ranker re-scores the ENTIRE visible corpus on every keystroke
     * (distinct values only — duplicates share one scoring pass). Measured on a
     * 20k-item corpus that is several hundred milliseconds per key against low
     * double-digit milliseconds for the substring path, both machine-dependent.
     * On large corpora keep the ranking opt-in per surface, or debounce key
     * delivery host-side before calling type().
     *
     * The anchor bias is the substring path's strictness: when it rejects a
     * legitimate late match (needle only occurs in the second half of a
     * label), withAnchorBias(false) turns the rule off and withRanker()
     * replaces it with subsequence scoring.
     */
    public function withRanker(?FuzzyMatcher $matcher): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->ranker = $matcher;
        $clone->filteredItems = $clone->applyFilter($clone->filterText);
        $clone->zoneEpoch++;
        $clone->cursor = 0;
        return $clone;
    }

    /**
     * Turn the anchor rule off (false) or back on (true, the default) — the
     * escape hatch the finding sugar-quickpick-062 asked for.
     *
     * With the bias on, the substring pass keeps a hit only when its first
     * occurrence starts in the first half of the folded label, so 'ry'
     * misses 'cherry'. Off, the pass is plain case-folded containment:
     * every substring hit survives, in corpus order ('ry' answers both
     * 'cherry' and 'rye'). The drop census stays coherent either way — off
     * means nothing is bias-dropped, so the 'hidden by anchor bias'
     * disclosure cannot fire against a rule that is not in force.
     *
     * This retires the workarounds the bias grew at its consumers: the
     * sugar-dashboard palette carries a 79-line CONTAINS ranker adapter
     * (Components/Form/PaletteContainsMatcher.php) installed through
     * withRanker() purely to neutralize the bias, and candy-code's
     * HistorySearch/MessagePicker keep the lib's filter text empty and
     * route the query through a withFilterFn(mb_stripos) predicate so the
     * anchored path never engages. Consumer adoption is cross-target — not
     * edited here.
     *
     * Orthogonal to withRanker(): a ranker replaces the substring pass
     * entirely, so the bias only governs the default path.
     */
    public function withAnchorBias(bool $on = true): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->anchorBias = $on;
        $clone->filteredItems = $clone->applyFilter($clone->filterText);
        $clone->zoneEpoch++;
        $clone->cursor = 0;
        return $clone;
    }

    /**
     * Apply a border from sugar-style.
     *
     * Frames every rendered row: top/bottom rules, side runes on interior
     * rows, and the header separator joins with the border's T-runes. An
     * explicit withWindowWidth() counts the frame (content shrinks by two);
     * auto width adds the frame on top of the computed content width.
     * Pass null to render borderless.
     */
    public function withBorder(?Border $border): self
    {
        $clone = clone $this;
        $clone->border = $border;
        return $clone;
    }

    /**
     * Apply a style from sugar-style.
     *
     * Each rendered frame row is passed through Style::render(), so the
     * style's SGR attributes paint the whole overlay window (including the
     * border runes when one is set). Pass null to render unstyled.
     */
    public function withStyle(?Style $style): self
    {
        $clone = clone $this;
        $clone->style = $style;
        return $clone;
    }

    /**
     * Attach a help bar below the filter list.
     */
    public function withHelpBar(?HelpBar $helpBar): self
    {
        $clone = clone $this;
        $clone->helpBar = $helpBar;
        return $clone;
    }

    /**
     * Attach a status bar at the bottom of the overlay.
     */
    public function withStatusBar(?StatusBar $statusBar): self
    {
        $clone = clone $this;
        $clone->statusBar = $statusBar;
        return $clone;
    }

    /**
     * Register a callback to invoke after SIGWINCH resize events.
     * The callback receives (cols: int, rows: int). Pass null to detach a
     * previously registered callback (attachSigwinch() then returns false).
     *
     * The callback lives in the family's shared {@see ResizeSlot}, which a
     * wither updating by handle is the exact discipline {@see WidthMemo}
     * already established here (S-10): the slot is family state, not
     * per-instance state. So a clone made AFTER attachSigwinch() can
     * retarget the live handler — the next signal fires the NEW callback —
     * and withOnResize(null) detaches it without disturbing the installed
     * signal disposition (-013).
     */
    public function withOnResize(?\Closure $callback): self
    {
        $clone = clone $this;
        $clone->resizeSlot->callback = $callback;
        return $clone;
    }

    /**
     * Attach a SIGWINCH handler via SignalForwarder that queries the live
     * TTY dimensions and forwards (cols, rows) to the callback currently in
     * the family's shared resize slot.
     *
     * Requires ext-pcntl. Returns true if the handler was installed; false if
     * pcntl/SIGWINCH is unavailable or no $onResize callback is registered.
     *
     * ## What fires the callback, precisely
     *
     * On each SIGWINCH the installed handler reads the geometry through
     * {@see ttySize()} — `Tty::size()` on the `STDIN` resource, sugar-core's
     * full ladder (ioctl → COLUMNS/LINES env → /dev/tty → stty, last resort
     * 200×60; the 80×24 inside ttySize() is only the throw/zero net) — then
     * pushes it to the terminal with `ioctl(STDIN_DESCRIPTOR, TIOCSWINSZ)`.
     * `SignalForwarder`
     * invokes `$onResize` only when that ioctl returns 0, so a failed resize is
     * silent by design. That coupling is why the descriptor must be genuine:
     * pointing it at a non-terminal makes every resize a no-op and the callback
     * unreachable, with no error surfaced anywhere.
     *
     * Delegates to {@see SignalForwarder::attachSigwinchToFd()}; signal
     * dispositions are process-global, so detach them with
     * `SignalForwarder::reset()` at session teardown.
     *
     * ## sugar-pty is OPTIONAL (suggest, not require)
     *
     * SignalForwarder is the ONLY sugar-pty symbol this class touches, and
     * only on this opt-in path — a hard require made an FFI-less host unable
     * to install a string renderer it uses completely (-026). Without
     * sugar-pty the default install returns false; the host then either
     * calls {@see self::invalidateAutoWidth()} from its own SIGWINCH hook
     * (the shared width holder makes one call reach the whole clone
     * family), or passes its own $installer.
     *
     * @param (callable(int $fd, callable():array{cols:int,rows:int}, \Closure): bool)|null $installer
     *                          custom delivery: receives the descriptor to
     *                          watch, the geometry probe, and the composed
     *                          handler; answers whether it installed. When
     *                          null, SignalForwarder is used if present.
     */
    public function attachSigwinch(?callable $installer = null): bool
    {
        if ($this->resizeSlot->callback === null) {
            return false;
        }

        // Capture $this in a local variable so the static closure can dereference
        // the attach-time instance for its geometry read (ttySize() is pure I/O:
        // it queries the terminal, not model state). The width invalidation and
        // the callback dispatch deliberately do NOT go through $model — they
        // route through the shared WidthMemo and ResizeSlot handles, so every
        // clone in the family sees the resize and no clone's identity is
        // frozen into the installed handler (-013).
        $model = $this;
        $probe = static fn (): array => $model->ttySize();

        if ($installer !== null) {
            return (bool) $installer(self::STDIN_DESCRIPTOR, $probe, $this->sigwinchHandler());
        }

        if (\class_exists(SignalForwarder::class) === false) {
            // Manual-invalidate mode, documented above: sugar-pty absent.
            return false;
        }

        return SignalForwarder::attachSigwinchToFd(
            // A DESCRIPTOR, not `(int) \STDIN` — see self::STDIN_DESCRIPTOR for
            // why the cast silently targeted STDOUT instead.
            self::STDIN_DESCRIPTOR,
            $probe,
            $this->sigwinchHandler(),
        );
    }

    /**
     * Drop the memoized auto width so the next view() re-measures.
     *
     * The public half of manual-invalidate mode: hosts that deliver their
     * own SIGWINCH (event-loop signal watcher, poll fallback, plain
     * terminal-driver knowledge) call this once per resize instead of
     * depending on sugar-pty. The width holder is SHARED across the clone
     * family (S-10), so one call here invalidates every live clone — no
     * need to thread it through the fluent pipeline.
     */
    public function invalidateAutoWidth(): void
    {
        $this->widthMemo->invalidate();
    }

    /**
     * The composed callback attachSigwinch() registers: invalidate the shared
     * width memo, then forward (cols, rows) to whatever callback the family's
     * shared resize slot holds AT SIGNAL TIME. Exposed as a seam so the resize
     * semantics are testable without a terminal — SignalForwarder only fires
     * on a real TIOCSWINSZ.
     *
     * Both halves route through shared-by-handle carriers (WidthMemo,
     * ResizeSlot), so the handler holds no instance identity at all: a clone
     * made after the attach retargets it through withOnResize() and
     * withOnResize(null) detaches it mid-attach (-013).
     */
    private function sigwinchHandler(): \Closure
    {
        $memo = $this->widthMemo;
        $slot = $this->resizeSlot;
        return static function (int $cols, int $rows) use ($memo, $slot): void {
            // mm3: an auto-width frame sized against the OLD geometry is stale
            // the moment the terminal changes shape. The memo is shared by
            // handle, so one invalidation reaches the live clone no matter
            // when attachSigwinch() ran relative to the fluent pipeline.
            $memo->invalidate();
            $cb = $slot->callback;
            if ($cb !== null) {
                $cb($cols, $rows);
            }
        };
    }

    /**
     * Query the TTY geometry through the provider seam (default: sugar-core's
     * {@see Tty} on `STDIN`).
     *
     * The ladder this answers for is sugar-core's, and it does NOT end at
     * 80×24: `Tty::size()` walks ioctl → `COLUMNS`/`LINES` env → `/dev/tty`
     * → `stty`, and its LAST step is `Backend::LAST_RESORT_SIZE` — **200×60**
     * (`sugar-core/src/Util/Tty/Backend.php:57`). A piped or otherwise
     * non-interactive STDIN therefore renders at the geometry that ladder
     * reports (commonly 200×60), not at a phantom 80×24.
     *
     * QuickPick's own `80×24` is only the THROW-ONLY net: it is reached when
     * the ladder raises (a closed/dead descriptor a probe cannot survive) or
     * when the provider answers a zero for a dimension. The `?: 80`/`?: 24`
     * legs absorb exactly that degenerate zero answer.
     *
     * @return array{cols: int, rows: int}
     */
    private function ttySize(): array
    {
        try {
            $size = $this->ttySizeProvider !== null
                ? ($this->ttySizeProvider)()
                : (new Tty(\STDIN))->size();
            return [
                'cols' => $size['cols'] ?: 80,
                'rows' => $size['rows'] ?: 24,
            ];
        } catch (\Throwable) {
            return ['cols' => 80, 'rows' => 24];
        }
    }

    /**
     * Install a geometry provider for {@see ttySize()} (see the property for
     * the semantics). The supported test/CI seam for scripted resizes — a
     * new provider answer plus {@see invalidateAutoWidth()} stands in for a
     * signal a harness cannot deliver, and the README says so (SIGWINCH
     * resize). Any non-null provider replaces the sugar-core Tty ladder
     * outright, so a production call deliberately stops the real probe.
     * Clone-returning like every other builder; the provider is shared
     * state for the clone family only in the sense that every fluent clone
     * carries the same closure handle.
     */
    public function withTtySizeProvider(?\Closure $provider): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->ttySizeProvider = $provider;
        return $clone;
    }

    // -------------------------------------------------------------------------
    // State mutations (new instance, or $this where state is unchanged)
    // -------------------------------------------------------------------------

    /**
     * Show the overlay.
     *
     * By default this is the documented destructive reopen: the in-flight
     * filter text and cursor are clobbered and the full list is restored
     * (hide-then-show is the start-over gesture, and hosts relied on the
     * reset before any opt-out existed, so the default stays).
     *
     * -015 adds the opt-out: `show(preserve: true)` reopens WITHOUT the
     * clobber — the filter text, cursor, filtered list and narrowing seed
     * all ride over from the hidden state. It is a pure visibility flip:
     * every filteredItems-changing mutation already re-filters with the
     * kept text (withItems, type, backspace, clear), so the preserved
     * cursor is in range by the same invariant the hidden state already
     * enjoys, and the width memo is still invalidated because the geometry
     * may have moved while hidden.
     */
    public function show(bool $preserve = false): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->isShown = true;
        if ($preserve) {
            return $clone; // -015: preserved reopen — filter, cursor and list ride over
        }
        $clone->cursor  = 0;
        $clone->filterText = '';
        // P2-10: direct state assignment bypasses applyFilter — drop the stale seed.
        $clone->narrowFrom   = null;
        $clone->narrowOrders = [];
        $clone->anchorDropped = 0; // -011: the census pairs with the seed — no active bias may still report drops
        $clone->filteredItems = $clone->allItems;
        $clone->zoneEpoch++;
        return $clone;
    }

    public function hide(): self
    {
        $clone = clone $this;
        $clone->isShown = false;
        return $clone;
    }

    /**
     * Append one or more characters to the filter text.
     *
     * The parameter is a string, not a single character: paste-shaped input
     * and multi-codepoint keypresses are appended whole — up to the cap.
     *
     * Editing is END-ONLY by design: there is no caret movement through the
     * filter string, the rendered `▏` cell always sits at the end of what is
     * typed. A mid-filter typo means backspace-and-retype (or clear()); full
     * left/right/home/end motion would be a different API and was
     * deliberately not shipped (gate G9).
     *
     * The {@see MAX_FILTER_LENGTH} budget (256 codepoints) is enforced by
     * CLAMPING the incoming run: only the first `remaining` codepoints are
     * appended, so a 10-char paste accepted at 255 lands exactly 256 — the
     * cap bounds both the per-frame work and the header width, and the
     * filter can never exceed it (-058: the old check ran BEFORE the append,
     * so a paste accepted at 255 landed whole past 256). At exactly 256 the
     * filter shows the overflow indicator and further input is refused;
     * `filterAtCap()` is the accessor for that state.
     *
     * The filter text is stored RAW, exactly as typed (-016): no control
     * sweep and no newline repair runs on the append path, so
     * `type("\xff\xfe")` leaves the bytes `fffe` in the filter and
     * `type("a\nb")` leaves `610a62`. Rendering stays safe — the filter
     * header is written through the untrusted-text path — but the bytes
     * live on in persisted state: a host that saves `filterText()` (for
     * example into sugar-readline's `FileHistory`) must guard them itself
     * before writing. Sweeping inside `type()` was considered and
     * deliberately not taken: it would change what `filterText()` returns,
     * which is the host's contract to sanitize.
     */
    public function type(string $chars): self
    {
        // Counted in codepoints, not bytes: MAX_FILTER_LENGTH is a limit on the
        // text a user sees and that the matcher indexes, so charging a 4-byte
        // emoji the same 1 as 'a' would silently shrink the budget for non-Latin
        // input to a quarter.
        $remaining = self::MAX_FILTER_LENGTH - \mb_strlen($this->filterText, 'UTF-8');
        if ($remaining <= 0) {
            return $this; // at the cap — nothing to append into
        }
        $accepted = \mb_strlen($chars, 'UTF-8') > $remaining
            ? \mb_substr($chars, 0, $remaining, 'UTF-8')
            : $chars;
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->filterText .= $accepted;
        $clone->filteredItems = $clone->applyFilter($clone->filterText);
        $clone->zoneEpoch++;
        $clone->cursor = 0;
        return $clone;
    }

    /**
     * Drop the last codepoint from the filter text.
     *
     * The unit is a CODEPOINT, deliberately matching how the rest of the class
     * reads the filter: `highlightMatches()` compares folded text position by
     * `mb_strpos`/`mb_strlen` in UTF-8 units and `applyFilter()` matches it
     * against item values, so both sides of the comparison advance one
     * codepoint at a time. A byte cut here instead (`substr($s, 0, -1)`) left a dangling UTF-8
     * lead byte behind — typing 'é' then backspacing produced the invalid
     * string `"\xc3"`, which corrupted the filter, the downstream match, and
     * the highlighting, and desynchronised the list from what was displayed.
     *
     * Trade-off stated honestly: a multi-codepoint grapheme such as '👍🏽'
     * (thumbs-up + skin-tone modifier) takes two backspaces to clear, because
     * the modifier is its own codepoint and the matcher indexes it as one.
     *
     * Cursor behaviour is deliberately asymmetric with type(): backspace
     * CLAMPS the cursor to the new list end (narrowing preserves your
     * place), while type() RESETS it to 0 (widening starts from the top).
     *
     * Identity: an empty filter has nothing to drop, so backspace() on it
     * returns $this — the one rule of this block is new instance, or $this
     * where state is unchanged (mirrors type() at the cap).
     */
    public function backspace(): self
    {
        if ($this->filterText === '') {
            return $this; // -014: nothing to drop — the no-op answers $this
        }
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->filterText = \mb_substr($clone->filterText, 0, -1, 'UTF-8');
        $clone->filteredItems = $clone->applyFilter($clone->filterText);
        $clone->zoneEpoch++;
        $clone->cursor = \max(0, \min($clone->cursor, \count($clone->filteredItems) - 1));
        return $clone;
    }

    public function clear(): self
    {
        $clone = clone $this;
        $clone->widthMemo->invalidate();
        $clone->filterText = '';
        // P2-10: direct state assignment bypasses applyFilter — drop the stale seed.
        $clone->narrowFrom   = null;
        $clone->narrowOrders = [];
        $clone->anchorDropped = 0; // -011: the census pairs with the seed — no active bias may still report drops
        $clone->filteredItems = $clone->allItems;
        $clone->zoneEpoch++;
        $clone->cursor = 0;
        return $clone;
    }

    public function cursorUp(int $n = 1): self
    {
        // -025: a negative step silently reversed direction and parked the
        // cursor out of range (cursorUp(-99) on 5 items landed at 99, where
        // selected() answers null). Hiding a host bug is worse than an
        // exception — refuse it loudly.
        if ($n < 1) {
            throw new \InvalidArgumentException("cursorUp() requires a step of 1 or more, got $n");
        }
        $clone = clone $this;
        $clone->cursor = \max(0, $clone->cursor - $n);
        return $clone;
    }

    public function cursorDown(int $n = 1): self
    {
        // -025: mirror of cursorUp — a negative step is a host bug, refuse
        // it instead of silently moving the wrong way.
        if ($n < 1) {
            throw new \InvalidArgumentException("cursorDown() requires a step of 1 or more, got $n");
        }
        $clone = clone $this;
        $max = \count($clone->filteredItems) - 1;
        $clone->cursor = \min($max >= 0 ? $max : 0, $clone->cursor + $n);
        return $clone;
    }

    public function cursorTop(): self
    {
        $clone = clone $this;
        $clone->cursor = 0;
        return $clone;
    }

    public function cursorBottom(): self
    {
        $clone = clone $this;
        $clone->cursor = \max(0, \count($clone->filteredItems) - 1);
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Mouse row contract (P2-10)
    // -------------------------------------------------------------------------

    /**
     * Zone-id prefix for one filter-result row. Hosts that paint their own
     * marked frames route a hit whose id starts with this prefix back to
     * {@see itemAtRowZoneId()} / {@see clickRow()}.
     */
    public const ROW_ZONE_PREFIX = 'quickpick:row:';

    /**
     * The zone id a host should attach to the row at filtered ordinal $index.
     *
     * Shape: `quickpick:row:<epoch>:<index>` — <epoch> is the generation of
     * the filtered list (the zoneEpoch property), so ids are
     * round-trip-only: capture them from this method and hand them back to
     * {@see itemAtRowZoneId()}; a host that parses the legs itself is
     * re-implementing the staleness rule (-018).
     *
     * P2-10 host contract (AUD rank 59 family, D23): this component never
     * emits zone markup inline in {@see view()} — sugar-core Width counts a
     * lone sentinel as eight cells, so in-band tags would corrupt the grid
     * the composition math defends. The house pattern is sugar-overlay's
     * Veil, which wraps zones at COMPOSITION time (sugar-overlay
     * Veil.php::renderVeilFrame); the picker instead publishes the id
     * vocabulary so a host (or a later P4-6/P4-12 CC-2/P4-13 wiring step)
     * can wrap or scan rows in its own frame without touching our bytes.
     *
     * Ids carry the sugar-mouse charset (colons included); the final id is
     * validated through {@see Mark::isValidId()} so the lib never mints an
     * id its own scanner could not parse.
     */
    public function rowZoneId(int $index): string
    {
        if ($index < 0) {
            throw new \InvalidArgumentException(
                'row zone index must not be negative, got ' . $index
            );
        }
        $id = self::ROW_ZONE_PREFIX . $this->zoneEpoch . ':' . $index;
        if (!Mark::isValidId($id)) {
            throw new \InvalidArgumentException('row zone id is not a valid sugar-mouse id: ' . $id);
        }
        return $id;
    }

    /**
     * Resolve a row hit back to the Item it targets, or null when the hit is
     * foreign, malformed, or STALE (the row list changed — narrowed,
     * widened, re-ranked or swapped — since the frame that carried the zone
     * was painted). The epoch leg of the id is the staleness check: it must
     * equal the current generation, so a same-ordinal hit from a replaced
     * list answers null like every other stale hit (-018).
     *
     * Accepts both shapes a host may hand us: the bare id exactly as
     * {@see rowZoneId()} mints it, and the sentinel-wrapped opening tag as
     * it sits raw in a frame ("\x{e000}<id>\x{e001}…"). A host that already
     * ran {@see \SugarCraft\Mouse\Scan} on the frame gets bare ids from the
     * parsed zones and passes those directly. Foreign prefixes, junk bytes,
     * and out-of-range ordinals answer null without throwing — routing a
     * stale hit is ordinary mouse-life, only an absolute index the host
     * computes itself is loud (see {@see clickRow()}).
     */
    public function itemAtRowZoneId(string $zoneId): ?Item
    {
        $id = $zoneId;
        if (\str_starts_with($id, Sentinel::OPEN)) {
            $close = \strpos($id, Sentinel::CLOSE);
            if ($close === false) {
                return null; // malformed tag — cannot be one of ours
            }
            $id = \substr($id, \strlen(Sentinel::OPEN), $close - \strlen(Sentinel::OPEN));
        }
        if (!\str_starts_with($id, self::ROW_ZONE_PREFIX)) {
            return null;
        }
        $tail = \substr($id, \strlen(self::ROW_ZONE_PREFIX));
        // -018: the tail is <epoch>:<ordinal>. String equality against the
        // canonical decimal of the current generation is the whole staleness
        // check — stale-by-SWAP, stale-by-shrink, generation-less legacy and
        // hand-junked ids all answer null — and it never casts, so a forged
        // epoch leg cannot overflow either.
        $sep = \strpos($tail, ':');
        if ($sep === false || \substr($tail, 0, $sep) !== (string) $this->zoneEpoch) {
            return null;
        }
        $ordinal = \substr($tail, $sep + 1);
        if ($ordinal === '' || !\ctype_digit($ordinal)) {
            return null;
        }
        // -020: reject an ordinal implying more than PHP_INT_MAX before the
        // int cast — (int) of an unbounded digit string saturates (and has
        // been known to wrap into the live index range), while the contract
        // says junk answers null. Equal-length digit strings compare
        // lexicographically == numerically.
        $max = (string) \PHP_INT_MAX;
        if (\strlen($ordinal) > \strlen($max)
            || (\strlen($ordinal) === \strlen($max) && $ordinal > $max)
        ) {
            return null;
        }
        $index = (int) $ordinal;
        return $this->filteredItems[$index] ?? null;
    }

    /**
     * Aim the cursor at the row the user clicked; {@see selected()} then
     * answers that item. The index is a filtered ordinal — pair it with
     * {@see itemAtRowZoneId()} from the same hit, never with a raw screen
     * row, which would count header and hint rows too.
     */
    public function clickRow(int $index): self
    {
        $rows = \count($this->filteredItems);
        if ($index < 0 || $index >= $rows) {
            throw new \InvalidArgumentException(
                'row index ' . $index . ' is outside the current ' . $rows . '-row filter result'
            );
        }
        $clone = clone $this;
        $clone->cursor = $index;
        return $clone;
    }

    // -------------------------------------------------------------------------
    // Queries
    // -------------------------------------------------------------------------

    /**
     * Whether the overlay is currently shown. Canonical visibility query —
     * one name across the package with the
     * {@see \SugarCraft\QuickPick\Concerns\Visible} trait and the bars
     * (sugar-quickpick-065).
     */
    public function isVisible(): bool
    {
        return $this->isShown;
    }

    /**
     * Alias of {@see self::isVisible()} — the original name, kept for hosts
     * that adopted it (dated 2026-12-21, sugar-quickpick-065); new code
     * should call `isVisible()`.
     */
    public function isShown(): bool
    {
        return $this->isShown;
    }

    public function cursor(): int
    {
        return $this->cursor;
    }

    /**
     * The filter exactly as typed — raw, unswept (-016). Control bytes,
     * newlines, and invalid UTF-8 can be present; guard before persisting
     * (see type() and the README history-persistence section).
     */
    public function filterText(): string
    {
        return $this->filterText;
    }

    /** Whether rows carry printed ordinals (see withNumbered()). */
    public function numbered(): bool
    {
        return $this->numbered;
    }

    /**
     * True once the filter holds MAX_FILTER_LENGTH codepoints: appended
     * input is then refused and the header edge shows the overflow
     * indicator ({@see filterChrome()}).
     */
    public function filterAtCap(): bool
    {
        return \mb_strlen($this->filterText, 'UTF-8') >= self::MAX_FILTER_LENGTH;
    }

    /**
     * The chrome cell(s) drawn immediately after the filter text in the
     * header: `▏` is the end-of-filter caret, and while the filter sits at
     * the cap a `⋯` overflow indicator follows it.
     *
     * These two runes are HARDCODED here on purpose: the S-15 chrome-key
     * pass wraps every drawn chrome string in the Lang lookup table and
     * will pick them up at this one seat — until then they ship plain.
     */
    private function filterChrome(): string
    {
        // S-15 (-013): the caret and the overflow indicator live in the lang
        // catalogue as one glyph-substitutable unit. This is their single
        // source — the header clip and the width maths both measure what
        // this returns, so a locale that swaps the caret re-flows correctly
        // for free.
        return $this->filterAtCap() ? Lang::t('filter_overflow') : Lang::t('filter_caret');
    }

    /**
     * Returns the currently selected item, or null if the cursor is out of
     * bounds (e.g., empty filtered list).
     */
    public function selected(): ?Item
    {
        $items = $this->filteredItems;
        $idx   = $this->cursor;
        return $items[$idx] ?? null;
    }

    /** @return list<Item> */
    public function items(): array
    {
        return $this->filteredItems;
    }

    public function itemCount(): int
    {
        return \count($this->filteredItems);
    }

    public function allCount(): int
    {
        return \count($this->allItems);
    }

    /**
     * How many ITEM rows the painted band currently affords (-061).
     *
     * The answer comes from the same live-budget math the painter runs —
     * {@see frameBudget()} reserves the chrome the -002 model owns and
     * {@see windowPlan()} pays for grouped headers and the marker row — so
     * the pair ({@see windowTop()}, {@see visibleRows()}) is the exact band
     * the `↕ showing a-b of n` marker describes, never a host-side
     * re-derivation that a budget-rule change silently desyncs. A paging
     * host steps by this number instead of hand-mirroring the reservation
     * (ssh-launcher's `pageSpan()`). Pure read: no state is stored, and a
     * hidden picker answers the window its frame WOULD paint. When the
     * band affords nothing (starved window, empty filter), 0.
     */
    public function visibleRows(): int
    {
        return $this->paintedWindow()['visible'];
    }

    /**
     * 0-based index into items() of the FIRST painted row (-061).
     *
     * The window's top edge as the painter slid it: clamped so the cursor
     * stays inside [windowTop(), windowTop()+visibleRows()). Pairs with
     * {@see visibleRows()}; 0 whenever nothing is painted.
     */
    public function windowTop(): int
    {
        return $this->paintedWindow()['top'];
    }

    /**
     * The ranker's match indices for one item, carried out of the LAST ranked
     * filter pass, or null when the engine holds no ranked answer for it (-063).
     *
     * A highlight host that paints its own rows (the model-only integration —
     * candy-ssh-launcher's `matchesFromModel()`) used to re-run `matchAll()`
     * over the whole filtered set every frame to recover indices the engine had
     * ALREADY computed and thrown away; this accessor hands them back so the
     * per-frame cost drops from O(corpus) to O(visible rows). The answer is a
     * pure read off the same {@see $rankedHits} WeakMap the renderer consumes
     * (-069) — it never re-asks the ranker.
     *
     * The grammar is decided once, here: this is a RANKED-path read. It returns
     * a non-null list only while the last filter evaluation was a ranked pass —
     * a ranker set AND a non-empty filter — and the ranker scored this item.
     * Every other case answers null: no ranker (the default contiguous-substring
     * path computes its highlights inline and carries nothing), an empty filter
     * (nothing was scored), or an item the ranker stayed silent for. Null is the
     * host's cue to derive its own indices (or to set a ranker) — not an error,
     * not "no match", simply "no carried answer".
     *
     * The list addresses the item's RAW value() in Unicode CODEPOINTS — the
     * spelling candidates are scored against and what {@see highlightFuzzy()}
     * paints — so a row whose guarded or formatted display diverges from the
     * raw value still returns the raw-addressed offsets; how to place them on
     * the host's own string is the host's call.
     *
     * @return list<int>|null
     */
    public function matchIndices(Item $item): ?array
    {
        // The two guards mirror the renderer's own precondition (ranker set +
        // non-empty filter): only then was rankedHits rebuilt by the current
        // pass, so anything else risks answering from a stale table.
        if ($this->ranker === null || $this->filterText === '') {
            return null;
        }

        return isset($this->rankedHits[$item]) ? $this->rankedHits[$item] : null;
    }

    public function border(): ?Border
    {
        return $this->border;
    }

    public function style(): ?Style
    {
        return $this->style;
    }

    public function helpBar(): ?HelpBar
    {
        return $this->helpBar;
    }

    public function statusBar(): ?StatusBar
    {
        return $this->statusBar;
    }

    /**
     * The callback the family's shared resize slot currently holds — on a
     * live clone this is whatever withOnResize() last set, not what was set
     * when attachSigwinch() ran.
     *
     * @return \Closure(int, int): void|null
     */
    public function onResize(): ?\Closure
    {
        return $this->resizeSlot->callback;
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Render the QuickPick overlay and composite it over $backgroundView.
     *
     * Named `view()` (lowercase) to honour the TEA/Bubble-Tea render contract
     * this library ports, the sibling {@see QuickPickHost::view()} it is
     * handed to, and PSR-1's lowerCamelCase method rule. The rename is NOT
     * a break for callers:
     * PHP resolves method names case-insensitively, so existing `$hermit->View()`
     * call sites and docs keep working and resolve here. A capitalised `View()`
     * shim à la sugar-core's `Program::getModel()` is therefore both unnecessary
     * and impossible — declaring it would be a redeclare fatal.
     *
     * @param string $backgroundView  The underlying view (e.g. current app output)
     * @return string  The composited output with QuickPick overlay chars replacing background
     *                 — and the background's byte shape respected: a trailing
     *                 "\n" the overlay did not consume comes back (-052), and
     *                 when hidden the input is returned verbatim.
     */
    public function view(string $backgroundView): string
    {
        if ($this->isShown === false) {
            return $backgroundView;
        }

        $border = $this->border;
        $size   = $this->ttySize();

        if ($this->windowWidth > 0) {
            // The caller chose the OUTER width; clamp it to the live
            // terminal (-027: an over-cols width used to compose wrapping
            // rows). A border frame consumes two of its cells for the side
            // runes and needs a third for content — never slice the runes.
            $outerWidth = \min($this->windowWidth, $size['cols']);
            if ($border !== null) {
                $outerWidth = \max(3, $outerWidth);
                $innerWidth = $outerWidth - 2;
            } else {
                $innerWidth = $outerWidth;
            }
        } else {
            // Auto width sizes the CONTENT; the border is added on top so
            // item text never loses two cells to the frame.
            $innerWidth = $this->widthMemo->width ??= $this->autoWidth($size);
            // -001: autoWidth() caps the CONTENT at cols, but a border
            // spends two runes on top of it, so a cols-wide memo composed
            // cols+2-cell rows. Re-clamp against the border's live take
            // AFTER the memo read: the cache stays border-free (a
            // withBorder() toggle must not poison a sibling's answer) and
            // a memo frozen on a wider terminal is honestly re-capped at
            // render time (-005: resize without SIGWINCH handling never
            // invalidates, but it can no longer overflow).
            $innerWidth = \min($innerWidth, \max(1, $size['cols'] - ($border !== null ? 2 : 0)));
            $outerWidth = $border !== null ? $innerWidth + 2 : $innerWidth;
        }

        // S-40 (-029) + -002: the row reservation lives in frameBudget()
        // so the visibleRows()/windowTop() queries (-061) read the exact
        // budget this frame spends. $size is the frame's single ttySize()
        // probe (-007), threaded in.
        $budget        = $this->frameBudget($size);
        $rowBudget     = $budget['rows'];
        $dropHelpBar   = $budget['dropHelp'];
        $dropStatusBar = $budget['dropStatus'];

        $bgLines = \explode("\n", $backgroundView);
        // -052: a background ending in "\n" carries that terminator as its
        // final byte; explode surfaces it as a trailing empty element. The
        // pop lets the composite write over the last line (and pad a tall
        // overlay against a short background), but re-joining used to drop
        // the byte: composing over "bg\n" answered "bg", silently rewriting
        // a byte-shape the overlay never touched. The predicate is the
        // BYTE test, not the element test — the empty string's lone
        // element is not a terminator. Remember it, restore it on the way out.
        $trailingNewline = \str_ends_with($backgroundView, "\n");
        if ($bgLines !== [] && \end($bgLines) === '') {
            \array_pop($bgLines);
        }

        // -002 floor: after every collapse the screen still cannot pay for
        // one item row while items exist — the separator band becomes an
        // honest notice instead of a silently empty list (and the border
        // must not overwrite it with its middle rule).
        $starved = $this->isStarved($rowBudget);

        // Build the overlay once — the previous code built it twice (once just to
        // count lines for padding, once to composite).
        $lines = $this->buildOverlayLines($innerWidth, $rowBudget, $starved, !$dropHelpBar, !$dropStatusBar);
        if ($border !== null) {
            $lines = $this->applyBorder($lines, $border, $innerWidth, $starved);
        }
        if ($this->style !== null) {
            $style = $this->style;
            $lines = \array_map(static fn (string $line): string => $style->render($line), $lines);
        }

        $totalOverlayLines = \count($lines);
        if ($totalOverlayLines > \count($bgLines)) {
            // Pad background with empty lines so compositeOver has room.
            $padding = \array_fill(0, $totalOverlayLines - \count($bgLines), '');
            $bgLines = \array_merge($bgLines, $padding);
        }

        $composited = $this->compositeOver($lines, $outerWidth, $bgLines, $size);
        return $trailingNewline ? $composited . "\n" : $composited;
    }

    /**
     * Frame a list of overlay lines with a sugar-style Border.
     *
     * The header separator row (index 1) uses the border's top rule with
     * left/right T-junctions (├────┤) instead of the borderless plain
     * ──── rule, so the frame reads as one connected rectangle.
     *
     * @param list<string> $lines      Rows already padded to $innerWidth
     * @param Border       $border     Host-configured runes (trusted input)
     * @param int          $innerWidth Content width between the side runes
     * @param bool         $starved    -002: the separator row carries the
     *                                 honest window-too-short notice instead
     *                                 of the plain rule, so the middle-rule
     *                                 rewrite must leave it alone.
     * @return list<string>            Framed rows (count + 2)
     */
    private function applyBorder(array $lines, Border $border, int $innerWidth, bool $starved = false): array
    {
        if (!$starved && \count($lines) >= 2) {
            $lines[1] = \str_repeat($border->top, $innerWidth);
        }
        foreach ($lines as $i => $line) {
            [$l, $r] = $i === 1
                ? [$border->middleLeft, $border->middleRight]
                : [$border->left, $border->right];
            $lines[$i] = $l . $line . $r;
        }
        \array_unshift(
            $lines,
            $border->topLeft . \str_repeat($border->top, $innerWidth) . $border->topRight
        );
        $lines[] = $border->bottomLeft . \str_repeat($border->bottom, $innerWidth) . $border->bottomRight;

        return $lines;
    }

    /**
     * Build the array of overlay lines for the current state at the given width.
     *
     * @param int  $winWidth      Content width of the windowed region
     * @param int  $rowBudget     Row budget for the windowed region, computed
     *                            by view() from the frozen windowHeight minus
     *                            whatever the live terminal cannot spare
     *                            (-029); the -002 invariant reads against
     *                            THIS number, not the frozen one.
     * @param bool $starved       -002: the budget cannot pay for one item row
     *                            even after the chrome collapse, so the
     *                            separator band becomes an honest notice.
     * @param bool $showHelpBar   -002: false when view() collapsed the help
     *                            row to buy the window an item row.
     * @param bool $showStatusBar -002: same, for the status row.
     *
     * @return list<string>
     */
    private function buildOverlayLines(
        int $winWidth,
        int $rowBudget,
        bool $starved = false,
        bool $showHelpBar = true,
        bool $showStatusBar = true
    ): array {
        $prompt   = $this->prompt;
        $filter   = $this->filterText;
        // The header echoes the filter text typed at runtime and the prompt
        // (which hosts commonly seed from a previously selected history
        // entry). Both are untrusted: guard before they reach the frame.
        // The caret/overflow chrome is appended AFTER the clip and gets its
        // cells reserved before it, so an over-long filter still shows the
        // indicator AT THE FILTER EDGE instead of clipping it away — the
        // text side keeps the same clip+pad contract as every frame row (a
        // prompt+filter longer than the frame must not emit an over-wide
        // row; a pad-only header over an empty background bypassed even the
        // composite's width guarantee).
        $chrome     = $this->filterChrome();
        $headerText = UntrustedText::guard($prompt . $filter);
        $headerLine = Width::padRight(
            Width::truncateAnsi($headerText, \max(0, $winWidth - Width::of($chrome))) . $chrome,
            $winWidth
        );

        $items = $this->filteredItems;
        $count = \count($items);

        $lines = [$headerLine];

        if ($starved) {
            // -002: the budget cannot pay for one item row while items wait
            // behind it (and view()'s chrome collapse found nothing left to
            // cut). An empty list band reads as a broken search, so the
            // separator band becomes an honest one-line notice instead.
            $lines[] = Width::padRight(
                Lang::t('window_too_short', ['count' => $count]),
                $winWidth
            );

            return $this->finishWindow($lines, $winWidth, $rowBudget, $showHelpBar, $showStatusBar);
        }

        $sep = \str_repeat('─', $winWidth);
        $lines[] = $sep;

        // -003/-004: the band math (chrome reservation, grouped-header walk,
        // cursor slide) lives in windowPlan() so the visibleRows()/
        // windowTop() queries (-061) answer with the plan this frame paints.
        $plan       = $this->windowPlan($rowBudget);
        $top        = $plan['top'];
        $maxShow    = $plan['visible'];
        $headerAt   = $plan['headerAt'];
        $chromeRow  = $plan['chromeRow'];
        $overflow   = $plan['overflow'];
        $disclosure = $plan['disclosure'];

        for ($i = 0; $i < $maxShow; $i++) {
            $actualIndex = $top + $i;
            $isSelected  = ($actualIndex === $this->cursor);
            $rawValue    = $items[$actualIndex]->value();

            if ($headerAt[$i] !== null) {
                $header = $this->groupHeaderStyle !== ''
                    ? $this->groupHeaderStyle . UntrustedText::guard($headerAt[$i]) . "\e[0m"
                    : UntrustedText::guard($headerAt[$i]);
                $lines[] = Width::padRight(Width::truncateAnsi($header, $winWidth), $winWidth);
            }
            // Guard the raw value BEFORE handing it to the formatter: the
            // value may come from sugar-readline's FileHistory or any other corpus
            // the caller does not vet, while the formatter's own SGR is
            // host styling applied after — it must survive.
            $guarded     = UntrustedText::guard($rawValue);
            $itemStr     = ($this->itemFormatter)($guarded, $isSelected, $this->displayNumber($items[$actualIndex]));

            // Emphasis is a two-key switch (-050): a filter must exist AND
            // the host must have asked for a style — a ranker alone only
            // reorders, so scored indices go unrendered without one.
            if ($filter !== '' && $this->matchStyle !== '') {
                $itemStr = $this->ranker !== null
                    ? $this->highlightFuzzy($itemStr, $guarded, $rawValue, $items[$actualIndex])
                    : $this->highlightMatches($itemStr, $guarded, $filter);
            }

            $itemStr = \str_replace(["\r\n", "\r", "\n"], ' ', $itemStr);
            $itemStr = Width::padRight(Width::truncateAnsi($itemStr, $winWidth), $winWidth);
            $lines[] = $itemStr;
        }

        if ($chromeRow && $overflow) {
            // -003: the range describes rows ACTUALLY PAINTED (top+maxShow),
            // not slots the walk could not afford. -004: when the anchor
            // bias hid items too, the disclosure folds into this same
            // reserved row instead of spending a second one the slice would
            // eat.
            $markerText = Lang::t('showing_range', ['from' => $top + 1, 'to' => $top + $maxShow, 'total' => $count]);
            if ($disclosure) {
                $markerText .= Lang::t('anchor_hidden_inline', ['count' => $this->anchorDropped]);
            }
            $lines[] = Width::padRight($markerText, $winWidth);
        } elseif ($count === 0) {
            // M12: an empty result set used to render as blank rows —
            // indistinguishable from a frozen UI. Say so, and say WHY:
            // -028 an empty corpus with no filter active prints 'no
            // items' (nothing to pick); a filter that matched nothing
            // prints 'no matches' (the filter is the problem).
            $lines[] = Width::padRight($filter !== '' ? Lang::t('no_matches') : Lang::t('no_items'), $winWidth);
            // -032: the anchor rule is documented, but a silent drop still
            // reads as "the search is broken". Say what the bias hid — on a
            // drop, not on a rule. Catalogue-wrapped with the rest of the
            // chrome rows (S-15). With no items there is no overflow
            // marker to fold into, so the census keeps its own row — but
            // only while the budget still has it (-004: never in the slice
            // tail; a band too short to pay suppresses it, the -002 law).
            if ($disclosure && \count($lines) < $rowBudget) {
                $lines[] = Width::padRight(
                    Lang::t('anchor_hidden', ['count' => $this->anchorDropped]),
                    $winWidth
                );
            }
        } elseif ($disclosure) {
            // -032/-004: a drop without overflow — the disclosure owns the
            // reserved chrome row (or is suppressed when the band was too
            // short to reserve one, rather than amputated by the slice).
            if (\count($lines) < $rowBudget) {
                $lines[] = Width::padRight(
                    Lang::t('anchor_hidden', ['count' => $this->anchorDropped]),
                    $winWidth
                );
            }
        }

        return $this->finishWindow($lines, $winWidth, $rowBudget, $showHelpBar, $showStatusBar);
    }

    /**
     * Pad or clamp the windowed region to exactly $rowBudget and append the
     * help/status chrome the frame still has room for.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function finishWindow(array $lines, int $winWidth, int $rowBudget, bool $showHelpBar, bool $showStatusBar): array
    {
        // -002 invariant: the windowed region never emits more than the
        // row budget (padded up to exactly it below); help/status chrome
        // appends under it by design and is outside this budget — but IS
        // reserved for it by view()'s row clamp (-029), and -002 lets that
        // clamp collapse the bars when their reservation would starve the
        // list of its only item row.
        $lines = \array_slice($lines, 0, $rowBudget);

        while (\count($lines) < $rowBudget) {
            $lines[] = \str_repeat(' ', $winWidth);
        }

        if ($showHelpBar && $this->helpBar !== null && $this->helpBar->isVisible()) {
            $helpLine = $this->helpBar->render();
            if ($helpLine !== '') {
                $helpLine = Width::padRight(Width::truncateAnsi($helpLine, $winWidth), $winWidth);
                $lines[] = $helpLine;
            }
        }

        if ($showStatusBar && $this->statusBar !== null && $this->statusBar->isVisible()) {
            $statusLine = $this->statusBar->render();
            if ($statusLine !== '') {
                $statusLine = Width::padRight(Width::truncateAnsi($statusLine, $winWidth), $winWidth);
                $lines[] = $statusLine;
            }
        }

        return $lines;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * The row budget for one frame's windowed region (-029, shrink-only).
     *
     * The frozen windowHeight is the MAXIMUM the frame may ever occupy;
     * the screen spares only `ttyRows - reservedChrome` for it, where
     * reservedChrome counts the rows appended after the window (border
     * top+bottom, one row per visible help/status bar). The floor keeps
     * the two rows every frame must have (header + the separator band —
     * the -002 lesson: anything smaller renders nothing honest), and
     * -002's collapse arm in view() spends the bar reservations before
     * the floor is reached. The floor is a FLOOR, stated honestly: on a
     * terminal shorter than header + separator + reserved chrome, the
     * two-row minimum means the composed frame can still overrun the
     * screen by the rows the terminal could not spare — a slightly
     * overflowing minimal frame was judged better than rendering nothing
     * at all (the stricter alternative, hiding the chrome bars entirely
     * to buy those rows back, is a disclosed owner call and not taken).
     */
    private function effectiveRows(int $ttyRows, int $reservedChrome): int
    {
        return (int) \min($this->windowHeight, \max(2, $ttyRows - $reservedChrome));
    }

    /**
     * The row budget one frame spends, after the -029 chrome reservation
     * and the -002 bar collapse.
     *
     * S-40 (-029): terminal ROWS are consulted too. The frozen
     * windowHeight is a MAXIMUM; rows the frame will grow after the
     * window (border top+bottom, visible help/status bars) are reserved
     * from the screen first. Shrink-only: a resize upward can recover
     * up to the frozen value but never past it, mirroring the
     * antecedent's model re-clamp.
     *
     * -002: a window too short to afford even ONE item row while items
     * exist is the bars' fault before it is the screen's — help/status
     * are chrome BELOW the window, so the first collapse retires their
     * reservation and drops them for this frame (help first, then
     * status), one row at a time, while the frozen height is not the
     * binding cap (dropping buys nothing against a min() ceiling). If
     * even the bare frame cannot pay, the window is starved (-061's
     * queries answer zero rows there; buildOverlayLines() replaces the
     * separator band with an honest notice instead of painting a list
     * that reads as silently empty).
     *
     * view() paints from this plan and paintedWindow() reads it, so a
     * query can never answer a different budget than the frame used.
     *
     * @param array{cols: int, rows: int} $size  the frame's tty probe
     * @return array{rows: int, dropHelp: bool, dropStatus: bool}
     */
    private function frameBudget(array $size): array
    {
        $reservedChrome = ($this->border !== null ? 2 : 0)
            + ($this->helpBar !== null && $this->helpBar->isVisible() ? 1 : 0)
            + ($this->statusBar !== null && $this->statusBar->isVisible() ? 1 : 0);
        $rowBudget      = $this->effectiveRows($size['rows'], $reservedChrome);

        $dropHelpBar   = false;
        $dropStatusBar = false;
        while (
            $rowBudget <= 2
            && $size['rows'] - $reservedChrome < $this->windowHeight
            && \count($this->filteredItems) > 0
        ) {
            if (!$dropHelpBar && $this->helpBar !== null && $this->helpBar->isVisible()) {
                $dropHelpBar = true;
            } elseif (!$dropStatusBar && $this->statusBar !== null && $this->statusBar->isVisible()) {
                $dropStatusBar = true;
            } else {
                break;
            }
            $reservedChrome--;
            $rowBudget = $this->effectiveRows($size['rows'], $reservedChrome);
        }

        return ['rows' => $rowBudget, 'dropHelp' => $dropHelpBar, 'dropStatus' => $dropStatusBar];
    }

    /**
     * -002 floor: after every collapse the screen still cannot pay for
     * one item row while items exist — the separator band becomes an
     * honest notice instead of a silently empty list.
     */
    private function isStarved(int $rowBudget): bool
    {
        return $rowBudget - 2 < 1 && \count($this->filteredItems) > 0;
    }

    /**
     * The painted band's plan for a given row budget: which items the
     * window shows, where it starts, and which chrome rows it reserves.
     *
     * -003/-004: every row the frame emits — items, headers, marker,
     * disclosure — is paid for out of the budget BEFORE the band is
     * fixed. The old math reserved the marker row but counted item
     * slots only, so headers grew the band past the budget and the
     * slice amputated whatever landed in the tail (usually the marker
     * or the -032 disclosure). One chrome row carries the overflow
     * marker, the anchor disclosure, or both folded together.
     *
     * buildOverlayLines() renders exactly this plan and the
     * visibleRows()/windowTop() queries read it (-061): the pair is the
     * band the `↕ showing a-b of n` marker describes, never a
     * host-side re-derivation.
     *
     * @return array{top: int, visible: int, headerAt: array<int, ?string>, chromeRow: bool, overflow: bool, disclosure: bool}
     */
    private function windowPlan(int $rowBudget): array
    {
        $items      = $this->filteredItems;
        $count      = \count($items);
        $band       = \max(0, $rowBudget - 2);
        $disclosure = $this->anchorDropped > 0;

        // Grouped rows (§6 #19): the run tracker is display state only — the
        // cursor and mouse-row zones keep indexing $items, headers carry no
        // zone. A label change (including a reset through an ungrouped item)
        // emits one header for the new run. -003: the walk counts each
        // header as the row it really is, so maxShow is the number of ITEMS
        // that fit once their headers are paid for. When the shrink would
        // push the cursor off the painted tail, top slides back and the
        // window re-walks — the selected row is the one row the frame must
        // keep visible.
        $grouped = $this->groupHeaders && $this->groupLabelFor !== null;
        $fit     = function (int $band) use ($count, $items, $grouped): array {
            $visibleRows = $band;
            $top         = $this->cursor < $visibleRows
                ? 0
                : \max(0, \min($this->cursor - $visibleRows + 1, $count - $visibleRows));

            $walk = function (int $start) use ($count, $items, $grouped, $visibleRows): array {
                $rows  = 0;
                $max   = 0;
                $prev  = '';
                $heads = [];
                for ($i = $start; $i < $count; $i++) {
                    $label   = $grouped ? ($this->groupLabelFor)($items[$i]->value()) : null;
                    $labeled = \is_string($label) && $label !== '';
                    $header  = ($labeled && $label !== $prev) ? 1 : 0;
                    if ($rows + $header + 1 > $visibleRows) {
                        if ($header === 1 && $rows + 1 <= $visibleRows) {
                            // The header would push its own item off the band:
                            // paint the row unlabelled — the run continues from
                            // above the window — rather than drop the item.
                            $header = 0;
                        } else {
                            break;
                        }
                    }
                    $rows += $header + 1;
                    $heads[$max] = $header === 1 ? $label : null;
                    $max++;
                    $prev = $labeled ? $label : '';
                }

                return [$max, $heads];
            };

            [$maxShow, $headerAt] = $walk($top);
            // -003: the selected row is the one row the frame must keep
            // visible. A header can cost the window its last slot, pushing
            // the cursor off the painted tail — slide top forward (and, if
            // the re-walk from there costs another slot, back) until the
            // cursor lands inside [top, top+maxShow). Walking from the
            // cursor's own index always paints at least it, so this
            // terminates; the guard bound is belt-and-braces.
            for ($pass = 0; $pass < 16 && $maxShow > 0 && ($this->cursor < $top || $this->cursor >= $top + $maxShow); $pass++) {
                $next = $this->cursor < $top
                    ? \max(0, $this->cursor)
                    : \min($this->cursor, $count - 1);
                if ($next === $top) {
                    break;
                }
                $top                  = $next;
                [$maxShow, $headerAt] = $walk($top);
            }

            return [$top, $maxShow, $headerAt];
        };

        // First pass at the full band; overflow the walk itself reveals
        // (headers eating slots count even when count <= band) or a pending
        // anchor disclosure buys the reserved chrome row — but only while
        // the band can still afford an item: -002 suppressed the marker at
        // band 1 rather than grow the frame, and the same law now covers
        // the folded disclosure.
        [$top, $maxShow, $headerAt] = $fit($band);
        $chromeRow                  = false;
        if ($count > 0 && $band >= 2 && ($count > $maxShow || $disclosure)) {
            $band      = $band - 1;
            $chromeRow = true;
            [$top, $maxShow, $headerAt] = $fit($band);
        }

        return [
            'top'        => $top,
            'visible'    => $maxShow,
            'headerAt'   => $headerAt,
            'chromeRow'  => $chromeRow,
            'overflow'   => $count > $maxShow,
            'disclosure' => $disclosure,
        ];
    }

    /**
     * The band the frame would paint from the live terminal size: the
     * shared read path behind visibleRows() and windowTop() (-061).
     *
     * @return array{top: int, visible: int}
     */
    private function paintedWindow(): array
    {
        $budget = $this->frameBudget($this->ttySize());
        if ($this->isStarved($budget['rows'])) {
            return ['top' => 0, 'visible' => 0];
        }
        $plan = $this->windowPlan($budget['rows']);

        return ['top' => $plan['top'], 'visible' => $plan['visible']];
    }

    /**
     * Coerce a mixed input array into a list of Item objects.
     *
     * Delegates to ItemFactory::coerce().
     *
     * @param array<Item|string> $items
     * @return list<Item>
     */
    private function coerceItems(array $items): array
    {
        return $this->itemFactory->coerce($items);
    }

    /**
     * Build the fold/slot memos for the current $allItems. Called wherever
     * the corpus is installed — the fold was previously recomputed for the
     * entire corpus on EVERY keystroke (-009).
     */
    private function installCorpusMemos(): void
    {
        $folded      = [];
        $slots       = [];
        $valueToSlot = [];
        $orderToSlot = [];

        foreach ($this->allItems as $order => $item) {
            $value = $item->value();
            // The anchor rule measures the FOLDED spelling (fold can change
            // codepoint count for special cases like 'İ'), so memoize that.
            $fold            = \mb_strtolower($value, 'UTF-8');
            $folded[$order]  = ['folded' => $fold, 'length' => \mb_strlen($fold, 'UTF-8')];

            $slot            = $valueToSlot[$value] ?? ($valueToSlot[$value] = \count($slots));
            $slots[$slot]  ??= ['value' => $value, 'orders' => []];
            $slots[$slot]['orders'][] = $order;
            $orderToSlot[$order]      = $slot;
        }

        $this->foldedMemo  = $folded;
        $this->valueSlots  = $slots;
        $this->valueToSlot = $valueToSlot;
        $this->orderToSlot = $orderToSlot;
    }

    /**
     * Filter allItems using the configured filter function.
     * When filterText is empty, returns all items.
     * Otherwise applies both the filterText (contiguous substring match whose
     * FIRST occurrence must start in the first half of the label — measured in
     * Unicode codepoints — the "anchor bias", switchable via
     * {@see withAnchorBias()}) and the custom filterFn.
     * Consequence: with the bias on, a needle that occurs only in the second
     * half is rejected ('ry' misses 'cherry', 'e' misses 'apple'); off, every
     * substring hit is kept, and withRanker() swaps this rule for full fuzzy
     * subsequence scoring.
     *
     * @return list<Item>
     */
    private function applyFilter(string $text): array
    {
        $fn = $this->filterFn;
        if ($text === '') {
            // Single-pass collect — avoids array_filter + array_values creating two intermediate arrays.
            $this->anchorDropped = 0; // no needle, no bias to drop anything
            // P2-10: no prior substring pass to extend — drop the narrowing seed.
            $this->narrowFrom   = null;
            $this->narrowOrders = [];
            $filtered = [];
            foreach ($this->allItems as $item) {
                if ($fn($item)) {
                    $filtered[] = $item;
                }
            }
            return $filtered;
        }
        if ($this->ranker !== null) {
            $this->anchorDropped = 0; // the ranker replaces the anchor rule entirely
            // P2-10: ranked passes produce an reordered, score-thresholded
            // set — not a substring-hit superset — so they neither chain
            // forward nor seed a later substring walk.
            $this->narrowFrom   = null;
            $this->narrowOrders = [];
            return $this->applyRankedFilter($this->ranker, $text);
        }
        // The anchor rule is computed in CODEPOINTS, not bytes: a multibyte
        // prefix must not push an early match past the halfway line, and the
        // haystack's folded spelling is measured in the same units as the
        // needle position (mb_* with an explicit UTF-8 encoding argument —
        // the ASCII fast path would leave 'ecl' unable to reach 'Éclair').
        $lower    = \mb_strtolower($text, 'UTF-8');
        $filtered = [];
        // -032 adds the drop census beside the memo walk: `substringHits`
        // counts every full-substring answer, `anchored` counts those the
        // bias accepted — their difference is what ONLY the anchor rule
        // rejected (a host-predicate rejection is not the bias's doing).
        $substringHits = 0;
        $anchored      = 0;
        // P2-10 (rank 59): when this text strictly extends the previous
        // substring pass, walk only that pass's survivors — they are the
        // complete hit set for a needle that is a prefix of this one, so
        // nothing reachable is skipped and the mb_strpos below still judges
        // every candidate. The seed stays corpus-ascending because hits are
        // appended in walk order, keeping the result byte-identical to the
        // full walk.
        $canNarrow = $this->narrowFrom !== null
            && $this->narrowFrom !== ''
            && \str_starts_with($text, $this->narrowFrom);
        $orders    = $canNarrow ? $this->narrowOrders : \array_keys($this->foldedMemo);
        $hits      = [];
        // -009: the folded spelling and codepoint length are the corpus
        // memo built at install; a keystroke now pays only one mb_strpos
        // per item plus the host predicate — no per-keystroke fold of the
        // whole corpus.
        foreach ($orders as $order) {
            $memo = $this->foldedMemo[$order];
            $pos  = \mb_strpos($memo['folded'], $lower, 0, 'UTF-8');
            if ($pos === false) {
                continue;
            }
            $hits[] = $order;
            $substringHits++;
            // -062: with the bias off the rule is a pass-through — every hit
            // counts as anchored, so the census below lands on 0 and the
            // disclosure row stays honest.
            $isAnchored = !$this->anchorBias || $pos * 2 < $memo['length'];
            if ($isAnchored) {
                $anchored++;
                if ($fn($this->allItems[$order])) {
                    $filtered[] = $this->allItems[$order];
                }
            }
        }
        $this->anchorDropped = $substringHits - $anchored;
        $this->narrowFrom    = $text;
        $this->narrowOrders  = $hits;
        return $filtered;
    }

    /**
     * Rank items by descending sugar-fuzzy score for a non-empty filter text,
     * keeping only positive-scoring items that also pass the filterFn predicate.
     * Ties break on the items' original order so ranking is stable.
     *
     * @return list<Item>
     */
    private function applyRankedFilter(FuzzyMatcher $ranker, string $text): array
    {
        $fn = $this->filterFn;

        // -037: an empty batch answer is a REAL answer — "nothing scored".
        // The per-item fallback is reserved for rankers that CANNOT batch:
        // probed once per ranker identity (the WeakMap rides the fluent
        // clones) instead of re-scoring the whole corpus on every empty
        // keystroke.
        if ($this->batchSupport !== null && $this->batchSupport->offsetExists($ranker) && $this->batchSupport[$ranker] === false) {
            return $this->applyRankedFilterPerItem($ranker, $text, $fn);
        }

        // Duplicate values must keep duplicate items: a value-keyed lookup
        // would alias every repeat of a value onto ONE Item, so the cursor,
        // selected() and the rendered numbers could all land on the wrong
        // object. Score each DISTINCT value once (the ranker's work stays
        // proportional to unique text), then re-expand the hits across every
        // SURVIVING order that carries that value. -009: the dedup groups
        // are the install-time slot memos — a keystroke never hashes the
        // corpus again, only reads ints.
        $survivors = [];
        foreach ($this->allItems as $order => $item) {
            if ($fn($item) === false) {
                continue;
            }
            $survivors[$this->orderToSlot[$order]][] = $order;
        }

        if ($survivors === []) {
            return [];
        }

        $candidates = [];
        foreach (\array_keys($survivors) as $slot) {
            $candidates[] = $this->valueSlots[$slot]['value'];
        }

        try {
            $results = $ranker->matchAll($text, $candidates);
            $this->batchSupport ??= new \WeakMap();
            $this->batchSupport[$ranker] = true;
        } catch (\BadMethodCallException | \LogicException | \Error) {
            // -012: only STRUCTURAL answers demote — the batch half is
            // missing (undefined method → Error) or the ranker refuses it
            // by contract (BadMethodCallException/LogicException). Fall
            // back per-item now and skip the batch probe for its identity
            // forever after. Anything else is a real failure inside the
            // ranker: let it propagate — one transient hiccup must not
            // be mistaken for a missing half and demote the identity in
            // silence.
            $this->batchSupport ??= new \WeakMap();
            $this->batchSupport[$ranker] = false;
            return $this->applyRankedFilterPerItem($ranker, $text, $fn);
        }

        /** @var list<array{item: Item, score: int, order: int}> $scored */
        $scored = [];
        // A fresh hit table per filter run: a ranker that answers for fewer
        // candidates than offered must not leave LAST run's indices readable
        // for a survivor it no longer scores.
        $hits = new \WeakMap();
        foreach ($results as $result) {
            if ($result === null || $result->isMatched() === false) {
                continue;
            }
            $slot = $this->valueToSlot[$result->haystack] ?? null;
            if ($slot === null || !isset($survivors[$slot])) {
                // A result naming a candidate we never offered is contract
                // noise — same drop the old `?? []` applied to it.
                continue;
            }
            $indices = $result->indices();
            foreach ($survivors[$slot] as $order) {
                $scored[]                = [
                    'item'  => $this->allItems[$order],
                    'score' => $result->score,
                    'order' => $order,
                ];
                $hits[$this->allItems[$order]] = $indices;
            }
        }
        $this->rankedHits = $hits;

        // Re-sort by score desc, then original order asc for stable tie-breaking
        // (matchAll may use alphabetical tie-break which differs from original order)
        \usort(
            $scored,
            static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['order'] <=> $b['order']),
        );

        return \array_map(static fn (array $s): Item => $s['item'], $scored);
    }

    /**
     * Per-item fallback for rankers whose matchAll() half is unsupported
     * (-037) — the only half of the contract that can answer for every
     * candidate on its own. NOT consulted when a supported batch answer is
     * merely empty.
     *
     * @return list<Item>
     */
    private function applyRankedFilterPerItem(FuzzyMatcher $ranker, string $text, \Closure $fn): array
    {
        /** @var list<array{item: Item, score: int, order: int}> $scored */
        $scored = [];
        $hits   = new \WeakMap();
        foreach ($this->allItems as $order => $item) {
            if ($fn($item) === false) {
                continue;
            }
            $result = $ranker->match($text, $item->value());
            if ($result === null || $result->isMatched() === false) {
                continue;
            }
            $scored[] = ['item' => $item, 'score' => $result->score, 'order' => $order];
            $hits[$item] = $result->indices();
        }
        $this->rankedHits = $hits;

        \usort(
            $scored,
            static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['order'] <=> $b['order']),
        );

        return \array_map(static fn (array $s): Item => $s['item'], $scored);
    }

    private function computeWidth(): int
    {
        // Split the cost: the header term (prompt + filter) is two short
        // Width::of calls and recomputes honestly every frame; the item term
        // walks per-item measurements cached in the shared memo, so a filter
        // keystroke — which only swaps the survivor SET — formats nothing
        // again (-010).
        //
        // Measurement happens in visible cells (ANSI-stripped, wide-rune
        // aware) so the auto width matches what view() actually renders —
        // which is true only because the formatter receives the SAME guarded
        // value here as on the render path below: guard() first, so a host
        // that echoes or caches the closure argument never sees the unguarded
        // string (review M8).
        $headerTerm = Width::of($this->prompt) + Width::of($this->filterText) + Width::of($this->filterChrome()) + self::WIDTH_PAD_HEADER;

        return \max($headerTerm, $this->measuredItemMaxWidth() + self::WIDTH_PAD_ITEM);
    }

    /**
     * Widest formatted survivor, max of the selected and unselected
     * decorations (-061: a formatter whose selected flag is WIDER must not
     * have the focused row clipped by a frame sized for the plain variant).
     * Measurements live in the shared memo keyed by item object and belong to
     * one formatter identity; swapping either replaces the table.
     */
    private function measuredItemMaxWidth(): int
    {
        $memo      = $this->widthMemo;
        $formatter = $this->itemFormatter;
        if ($memo->measuredWith?->get() !== $formatter) {
            $memo->measuredWith = \WeakReference::create($formatter);
            $memo->itemWidths   = new \WeakMap();
        }
        $widths = $memo->itemWidths;

        $max = 0;
        foreach ($this->filteredItems as $item) {
            $width = $widths[$item] ?? $this->measureItem($item, $widths);
            if ($width > $max) {
                $max = $width;
            }
        }
        return $max;
    }

    /**
     * The ordinal a row is SHOWN with: the item's own number, or zero for
     * every row while withNumbered(false) holds. Zero means "no number" in
     * the formatter contract (the house default prints nothing extra for
     * it), which is exactly what un-numbering promises.
     */
    private function displayNumber(Item $item): int
    {
        return $this->numbered ? $item->number() : 0;
    }

    /**
     * Measure one item under both selection flags and remember the wider
     * answer. The formatter is pure with respect to these two calls: the
     * render path formats each visible row once with its actual flag.
     */
    private function measureItem(Item $item, \WeakMap $widths): int
    {
        $guarded = UntrustedText::guard($item->value());
        $number  = $this->displayNumber($item);

        $plain    = Width::of(($this->itemFormatter)($guarded, false, $number));
        $selected = Width::of(($this->itemFormatter)($guarded, true, $number));

        return $widths[$item] = \max($plain, $selected);
    }

    /**
     * Natural auto width of the frame, clamped to the terminal.
     *
     * M11: computeWidth() used to grow with the longest item without
     * bound — a single 300-character history entry produced a 300-cell
     * frame that wrapped the terminal and smeared the composite. The
     * clamp keeps the frame inside the live column count (falling back
     * to the 80-column default geometry); -059 removed the 20-cell
     * comfort ceiling, which on a real sub-20-column terminal exceeded
     * the screen itself and wrapped — Width::truncateAnsi() already
     * guards the rows at any width.
     *
     * $size is the single per-frame probe view() already took (S-40): the
     * answer is a BORDER-FREE content ceiling — view() re-clamps it against
     * the border's take after the memo read (-001), so the cache never
     * stores a border-dependent number.
     */
    private function autoWidth(array $size): int
    {
        $cols = $size['cols'];

        // -059: the old clamp was min(computed, max(20, cols)) — on a real
        // terminal narrower than 20 columns the 20-cell comfort ceiling
        // exceeded the screen itself, so an "auto" frame wrapped. The width
        // can never exceed the live terminal; degenerate zero-width probes
        // are already absorbed by ttySize()'s `?: 80` fallback.
        return \min($this->computeWidth(), $cols);
    }

    /**
     * Highlight every contiguous occurrence of the filter text within a
     * formatted item string (the default substring strategy).
     *
     * Match targets are computed on the GUARDED VALUE only — the formatter's
     * chrome (marker, ordinal) is never a match, whatever it spells (-060).
     * Offsets are mapped into the formatted string through its occurrence(s)
     * of the value, counted in DISPLAY codepoints (escape sequences are
     * invisible), and re-emission keeps the formatter's own escape sequences
     * verbatim — see {@see AnsiWalk::paint()}.
     */
    private function highlightMatches(string $formatted, string $value, string $filter): string
    {
        // -068: fold the value and the filter ONCE (two C-level mb_* calls)
        // and walk occurrences with mb_strpos, instead of materialising the
        // row into per-codepoint arrays and slicing a window per offset.
        $foldedValue  = \mb_strtolower($value, 'UTF-8');
        $foldedFilter = \mb_strtolower($filter, 'UTF-8');
        $needleLen    = \mb_strlen($foldedFilter, 'UTF-8');
        $valueLen     = \mb_strlen($value, 'UTF-8');

        // An empty value carries no cell to emphasise — and a zero-length
        // needle is not a scan `mb_strpos()` can be walked with: it answers
        // its own offset, even AT the end of the haystack, so the occurrence
        // list below would grow without bound. The ranked path refuses the
        // same shape with its `raw === ''` guard; the substring path inherits
        // it here. (The pre-fix code spun on this input too — it never
        // reached an answer to emit.)
        if ($value === '') {
            return $formatted;
        }

        // -072: collect the occurrences first, then take every one of their
        // display shifts from a single walk of the full row. The per-occurrence
        // `plain(mb_substr($formatted, 0, $occurrence))` this replaces was a
        // guaranteed memo miss by construction — a distinct prefix key for each
        // occurrence of a line that paint() keys whole in the same frame.
        $occurrences = [];
        $search      = 0;
        $rowLen      = \mb_strlen($formatted, 'UTF-8');
        while ($search < $rowLen
            && ($occurrence = \mb_strpos($formatted, $value, $search, 'UTF-8')) !== false) {
            $occurrences[] = $occurrence;
            // Monotonic advance: on a valid-UTF-8 row `occurrence >= search`
            // and $valueLen >= 1, so this is `occurrence + $valueLen` — the
            // previous step, byte for byte — and it never passes $rowLen,
            // which is where mb_strpos() would start throwing. The `max()`
            // only bites where the row is NOT valid UTF-8: there mb_strpos()
            // answers a position behind the offset it was given and the plain
            // sum stops moving. Collecting occurrences before walking them
            // would turn that pre-existing stall into unbounded growth.
            $search = \max($occurrence + $valueLen, $search + 1);
        }

        if ($occurrences === []) {
            return $formatted;
        }

        $matched = [];
        foreach (AnsiWalk::displayShifts($formatted, $occurrences) as $shift) {
            for ($pos = \mb_strpos($foldedValue, $foldedFilter, 0, 'UTF-8');
                 $pos !== false;
                 $pos = \mb_strpos($foldedValue, $foldedFilter, $pos + $needleLen, 'UTF-8')) {
                // Non-overlapping forward scan, exactly the previous semantics
                // — but confined to the value's own cells.
                for ($j = 0; $j < $needleLen; $j++) {
                    $matched[$shift + $pos + $j] = true;
                }
            }
        }

        return $matched === [] ? $formatted : AnsiWalk::paint($formatted, $matched, $this->matchStyle);
    }

    /**
     * Highlight the runes the ranker already answered for this item, using
     * the indices carried out of the LAST filter pass (-069: the renderer
     * must never re-run match()/matchAll() per visible row — applyRankedFilter
     * produced the authoritative MatchResults and threw them away).
     *
     * The indices address the RAW value (candidates are raw text); a row whose
     * guarded spelling differs never carries a carried answer, so it renders
     * unstyled rather than painting offsets computed against a different
     * string. When no carried answer exists — a ranker that stayed silent for
     * this candidate — the row is re-emitted unchanged, host styling included.
     *
     * The indices map onto EVERY occurrence of the raw value in the row,
     * each with its own display-codepoint shift (008) — the same
     * all-occurrence shape the substring path paints, so a formatter that
     * embeds the value twice emphasises both copies identically under
     * either filter mode and the -060 contract reads the same on both.
     */
    private function highlightFuzzy(string $formatted, string $guarded, string $raw, Item $item): string
    {
        if ($guarded !== $raw || $raw === '' || !isset($this->rankedHits[$item])) {
            return $formatted;
        }

        $indices = $this->rankedHits[$item];
        $rawLen  = \mb_strlen($raw, 'UTF-8');

        // Non-overlapping forward scan over the occurrences of the raw
        // value, exactly the substring path's walk (008); the empty-value
        // guard above keeps mb_strpos's zero-length-needle 0 from spinning.
        // -072: same one-walk shape as the substring path — the occurrences
        // are collected, then their shifts come from a single pass over the
        // row instead of one re-split prefix per occurrence.
        $occurrences = [];
        $search      = 0;
        $rowLen      = \mb_strlen($formatted, 'UTF-8');
        while ($search < $rowLen
            && ($occurrence = \mb_strpos($formatted, $raw, $search, 'UTF-8')) !== false) {
            $occurrences[] = $occurrence;
            // Same monotonic advance as the substring path (-072).
            $search = \max($occurrence + $rawLen, $search + 1);
        }

        if ($occurrences === []) {
            return $formatted;
        }

        $matched = [];
        foreach (AnsiWalk::displayShifts($formatted, $occurrences) as $shift) {
            foreach ($indices as $index) {
                $matched[$shift + $index] = true;
            }
        }

        return $matched === [] ? $formatted : AnsiWalk::paint($formatted, $matched, $this->matchStyle);
    }

    /**
     * @param array{cols: int, rows: int} $size The frame's single ttySize()
     *        probe, threaded from view() (S-40) — a second read here would
     *        answer a geometry that shifted mid-frame.
     */
    private function compositeOver(array $overlayLines, int $winWidth, array $bgLines, array $size): string
    {
        // -063: an extreme x offset used to compose rows as wide as
        // xOffset+width (withOffset(1000, 0) emitted 1023-cell lines).
        // Clamp the placement column to the live terminal's right edge;
        // y is bounded by the background itself (rows past it are the
        // host's own padding), so only x needs the guard.
        $cols = $size['cols'];
        $x    = \min($this->xOffset, \max(0, $cols - $winWidth));
        $y    = $this->yOffset;

        foreach ($overlayLines as $lineIdx => $line) {
            $destY = $y + $lineIdx;
            if ($destY < 0 || $destY >= \count($bgLines)) {
                continue;
            }

            // Replace segment of background line with overlay chars
            $bgLine = $bgLines[$destY];
            $bgLine = $this->replaceSegment($bgLine, $x, $winWidth, $line);
            $bgLines[$destY] = $bgLine;
        }

        return \implode("\n", $bgLines);
    }

    /**
     * Replace a segment of a line with overlay characters.
     *
     * Slices by visible CELL columns via Width::truncateAnsi()/dropAnsi(),
     * never by grapheme count: the overlay carries ANSI styling whose escape
     * bytes are not columns, and grapheme cluster counts for emoji-with-
     * modifier differ between PHP 8.3 and 8.4 ICU behaviour — grapheme_substr
     * on a styled string cut INSIDE the SGR sequence on 8.4.
     *
     * The replacement arrives pre-sized: buildOverlayLines() clips and pads
     * every row to the frame width, so there is no re-measure/re-clamp pass
     * here — the caller's $width is the truth it already enforced.
     */
    private function replaceSegment(string $line, int $x, int $width, string $replacement): string
    {
        // The prefix must occupy exactly $x display columns even when the
        // background line ends earlier (or is empty): a short row would
        // otherwise drag the whole overlay left of its column, and the
        // former empty-line early return landed it at column 0 outright.
        $prefix = $x > 0 ? Width::padRight(Width::truncateAnsi($line, $x), $x) : '';
        $suffix = Width::dropAnsi($line, $x + $width);

        return $prefix . $replacement . $suffix;
    }
}
