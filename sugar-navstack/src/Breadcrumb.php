<?php

declare(strict_types=1);

namespace SugarCraft\NavStack;

use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scanner;
use SugarCraft\Mouse\Zone;

/**
 * Renders a NavStack as a breadcrumb string.
 *
 * E.g. "Home › Settings › Display"
 *
 * Can truncate to a max width by dropping the leftmost (oldest) segments.
 *
 * When a {@see Scanner} is attached via {@see withScanner()}, each
 * crumb item is wrapped in a named zone marker so the parent can
 * {@see scan()} to record bounding boxes for mouse routing.
 *
 * **Typed state (P2-5)** — configuration lives in the immutable
 * {@see BreadcrumbSettings} value object, and the per-render geometry
 * lives in the immutable {@see Frame} value object; this class holds a
 * reference to one of each and swaps references, never field values.
 * Two setter families ride the same objects: the legacy `set*` family
 * (`setSeparator`, `setTruncator`, `setMaxWidth`, `setZonePrefix`,
 * `setEmptyLabel`, `setItemRenderer`) retunes THIS bar's reference in
 * place and returns `$this` for fluent chaining — callers that ignore
 * the return see exactly the pre-P2-5 render behavior, and must still
 * not assume copy-on-write for the `set*` family. One deliberate
 * departure from the pre-P2-5 flow (MM-02, sugar-navstack-006): a
 * geometry-affecting retune also drops the scanned flag, exactly like
 * a re-render — `hit()`/`hitItem()` after a `set*` throw
 * "before scan() of the current render" instead of answering from the
 * bytes of a row that no longer exists. The focus family
 * (`setFocusedIndex`, `focusFirst/Last/Next/Previous`) paints no
 * bytes at all and therefore never invalidates. The canonical `with*`
 * family (`withSeparator` … `withItemRenderer`, `withScanner`,
 * `withFocusedIndex`) derives a NEW Breadcrumb and leaves the receiver
 * untouched, in line with the repo-wide immutable convention.
 *
 * Dated exemption (sugar-navstack-028, 2026-12-16): the legacy `set*`
 * family is a deliberate exception to that convention — hosts and
 * {@see Shell} call sites were built against the in-place contract, and
 * converting them to derive-a-new-bar would change observable sharing
 * for no behavioral gain. New code uses the `with*` family; the `set*`
 * family's RENDER bytes stay identical to its pre-P2-5 behavior — its
 * only deviation is the MM-02 scan invalidation above, which turns a
 * silent misroute into the rule table's own stale-geometry throw.
 *
 * **Trust split** — titles taken from the stack (or handed to
 * {@see renderTitles()}) are untrusted and run through
 * {@see TitleSanitizer::sanitize()} — terminal controls, zone sentinels,
 * invisible-formatting spoofers, and CR/LF/tab are stripped before any
 * width math. Output from a custom {@see withItemRenderer()} closure is
 * instead treated as host-theme territory: it passes through UNTOUCHED
 * (sanitizing it would strip the very ANSI styling a theme exists to add).
 * A renderer returning user data verbatim is responsible for sanitizing it
 * itself first. One honest exception to "untouched": a crumb the width cap
 * CUTS loses its interior SGR bytes — the cut keeps a plain byte-prefix —
 * so "styling survives" is exact only for un-cut crumbs (see
 * {@see truncateSegment()}). Width math itself counts VISIBLE CELLS: SGR
 * bytes are stripped before measuring and never consume the budget.
 *
 * Design antecedent: KevM/bubbleo Breadcrumb (Go); implemented as a
 * native PHP component.
 *
 * @see https://github.com/KevM/bubbleo
 */
final class Breadcrumb
{
    /**
     * Adapted from KevM/bubbleo Breadcrumb — the upstream constructor takes
     * the navstack model; this port's renderer is stack-free until render.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * Immutable configuration (P2-5): separator, truncator, cap, zone
     * prefix, empty label, renderer, scanner — validated at the
     * {@see BreadcrumbSettings} doors. Null until first touched; the
     * shipped defaults live in {@see BreadcrumbSettings::new()} (glyph
     * defaults reference the single source, NS-13). Writes swap THIS
     * bar's reference, so a shallow clone never sees another bar's
     * retunes even though the object itself is shared until swapped.
     */
    private ?BreadcrumbSettings $settings = null;

    /**
     * The painted-frame ledger (P2-5): visible indices, scan state,
     * elision cost (NS-21), scan row offset, and reflected focus — the
     * five facts that used to be loose fields. Null until first touched;
     * {@see Frame::empty()} is the pre-render blank. Every render and
     * scan swaps this reference with a transition-derived Frame.
     */
    private ?Frame $frame = null;

    /**
     * Zone marker helper (lazy init on first use). Stateless beyond its
     * readonly `enabled` flag, so sharing it across clones is harmless.
     */
    private ?Mark $marker = null;

    /**
     * Focus INTENT from withFocusedIndex() or its deprecated in-place twin (NS-16);
     * resolved against the visible set at each render — a stale field
     * here never reaches a host.
     */
    private ?int $focusedRaw = null;

    /**
     * Render stamp (NS-08): identity of the exact stack object the LAST
     * render() consumed, plus its generation at that moment. Weak on
     * purpose — a breadcrumb outliving its stack holds no anchor. Renders
     * with no stack to validate against (renderTitles(), empty renders)
     * clear it, and {@see hitItem()} refuses dispatches whose stack has
     * since mutated or is a different object (e.g. a filtered() copy).
     */
    private ?\WeakReference $stampedStack = null;
    private int $stampedGeneration = 0;

    /**
     * The bar's keyboard surface: an immutable lib-local {@see NavKeyMap},
     * minted lazily on first read. Kept beside (not inside) the settings
     * and frame VOs because the map is navigation behavior, not painted
     * geometry or layout chrome. Clones may share the object — it is
     * immutable, and `with*()` swaps the reference, never edits it.
     */
    private ?NavKeyMap $navKeyMap = null;

    /**
     * The active key map, minting the shipped defaults on first read.
     * A bar built via `withNavKeyMap()` holds the host's map; a `null`
     * resets back to defaults through the same lazy door.
     */
    private function keyMap(): NavKeyMap
    {
        return $this->navKeyMap ??= NavKeyMap::new();
    }

    /** The bindings this bar answers to — the host-readable map object. */
    public function navKeyMap(): NavKeyMap
    {
        return $this->keyMap();
    }

    /**
     * Canonical binding swap: returns a NEW bar carrying `$map` (null =
     * the shipped defaults). The receiver is untouched — the focus and
     * movement family below stays the in-place intent channel, while
     * configuration changes ride the with*() law like every other seat.
     */
    public function withNavKeyMap(?NavKeyMap $map): self
    {
        $new = $this->copy();
        $new->navKeyMap = $map;
        return $new;
    }

    /**
     * Keyboard integration: translate a key through the active map and
     * run the matched focus intent. Returns true only when the bar can
     * act: the chord must match AND something must be visible. A matched
     * chord on a bar with an empty visible set — never rendered, fully
     * elided, or an empty stack — returns false (sugar-navstack-010):
     * the direct focus* calls still no-op silently there, but the
     * keyboard door refuses to swallow a key it cannot move, so the host
     * falls through.
     */
    public function handleKey(KeyMsg $msg): bool
    {
        if ($this->frame()->visibleIndices() === []) {
            return false;
        }
        switch ($this->keyMap()->match($msg)) {
            case NavKeyMap::FOCUS_FIRST:
                $this->focusFirst();
                return true;
            case NavKeyMap::FOCUS_LAST:
                $this->focusLast();
                return true;
            case NavKeyMap::FOCUS_NEXT:
                $this->focusNext();
                return true;
            case NavKeyMap::FOCUS_PREVIOUS:
                $this->focusPrevious();
                return true;
            default:
                return false;
        }
    }

    /** The bar's settings object, minting the shipped defaults on first read. */
    private function settings(): BreadcrumbSettings
    {
        return $this->settings ??= BreadcrumbSettings::new();
    }

    /** The bar's frame ledger, minting the blank frame on first read. */
    private function frame(): Frame
    {
        return $this->frame ??= Frame::empty();
    }

    /**
     * Set the string drawn between crumbs (and folded into each zone's
     * click region except after the last crumb).
     *
     * In-place sibling of {@see withSeparator()}; validation rules and
     * refusal messages are documented there. MM-02 (sugar-navstack-006):
     * the retune also drops the scanned flag — the separator folds into
     * every zone's click region, so the live geometry describes a row
     * this bar no longer paints; `hit()`/`hitItem()` throw "before
     * scan()" until the host re-renders and re-scans.
     *
     * @deprecated since P2-5 — the canonical path is {@see withSeparator()};
     *             this twin is retained for pre-P2-5 hosts that call set*
     *             and discard the return (their observable behavior is
     *             deliberately unchanged, and the Packagist surface stays).
     *
     * @throws \InvalidArgumentException On an empty or multi-line separator
     */
    public function setSeparator(string $s): self
    {
        $this->settings = $this->settings()->withSeparator($s);
        $this->frame    = $this->frame()->invalidateScan();
        return $this;
    }

    /**
     * New bar configured with $s as its separator; this bar untouched.
     *
     * Host ANSI styling survives; sugar-mouse zone sentinels are stripped
     * (a separator carrying `\x{E000}crumb-0\x{E001}` would forge a fake
     * zone into every crumb's rendered row), and multi-line separators are
     * refused because the breadcrumb is a single-row widget.
     *
     * @throws \InvalidArgumentException On an empty or multi-line separator
     */
    public function withSeparator(string $s): self
    {
        $new           = $this->copy();
        $new->settings = $this->settings()->withSeparator($s);
        $new->frame    = $new->frame()->invalidateScan();
        return $new;
    }

    /**
     * Set the elision marker shown in place of dropped leftmost crumbs.
     *
     * In-place sibling of {@see withTruncator()}; rules documented there.
     * Like every geometry-affecting `set*` (MM-02, sugar-navstack-006),
     * the retune drops the scanned flag: the marker owns cells in front
     * of every survivor, so the live zones describe a row this bar no
     * longer paints.
     *
     * @deprecated since P2-5 — the canonical path is {@see withTruncator()};
     *             retained for pre-P2-5 hosts that ignore the return.
     *
     * @throws \InvalidArgumentException On a multi-line truncator
     */
    public function setTruncator(string $s): self
    {
        $this->settings = $this->settings()->withTruncator($s);
        $this->frame    = $this->frame()->invalidateScan();
        return $this;
    }

    /**
     * New bar using $s as its elision marker; this bar untouched.
     *
     * An empty truncator is allowed (a silent "older crumbs were dropped"
     * marker); zone sentinels are stripped and CR/LF refused for the same
     * single-line/zone-forgery reasons as {@see withSeparator()}.
     *
     * @throws \InvalidArgumentException On a multi-line truncator
     */
    public function withTruncator(string $s): self
    {
        $new           = $this->copy();
        $new->settings = $this->settings()->withTruncator($s);
        $new->frame    = $new->frame()->invalidateScan();
        return $new;
    }

    /**
     * Label painted when the stack is empty (NS-15) — in-place sibling of
     * {@see withEmptyLabel()}; the depth-0 contract is documented there.
     * Invalidates the scanned flag like the rest of the geometry-affecting
     * `set*` family (MM-02): the label IS the painted row at depth 0, so a
     * scan made under the old copy no longer describes this bar.
     *
     * @deprecated since P2-5 — the canonical path is {@see withEmptyLabel()};
     *             retained for pre-P2-5 hosts that ignore the return.
     */
    public function setEmptyLabel(string $label): self
    {
        $this->settings = $this->settings()->withEmptyLabel($label);
        $this->frame    = $this->frame()->invalidateScan();
        return $this;
    }

    /**
     * New bar painting $label at depth 0; this bar untouched (NS-15).
     *
     * A fixed-row bar otherwise cannot distinguish "cold app" from
     * "deliberately blank" — depth 0 rendered '' everywhere. When a label
     * is set, the EMPTY render emits it through the same width pipeline a
     * title runs: {@see TitleSanitizer}'s sweep at the boundary, then the
     * width cap with the truncator vocabulary. It is never a clickable
     * zone: with no item behind it, a scanned empty render carries zero
     * zones and {@see hit()}/{@see hitItem()} answer null over the
     * label's cells. Mirrors nothing upstream — bubbleo's Breadcrumb has
     * no empty state; this is a SugarCraft affordance for host chrome.
     * The HTML surface takes no label state (NavStack owns none);
     * screen-reader hosts pass their own copy to `viewHtml()`'s `$label`.
     */
    public function withEmptyLabel(string $label): self
    {
        $new           = $this->copy();
        $new->settings = $this->settings()->withEmptyLabel($label);
        $new->frame    = $new->frame()->invalidateScan();
        return $new;
    }

    /**
     * Hard cap on rendered cell width; 0 disables the cap — in-place
     * sibling of {@see withMaxWidth()}; cap law documented there. The
     * retune drops the scanned flag (MM-02, sugar-navstack-006): the cap
     * decides which crumbs exist on the row and where they sit, so a
     * `hit()` after a retune but before the next render+scan would answer
     * from the geometry of a row that no longer exists.
     *
     * @deprecated since P2-5 — the canonical path is {@see withMaxWidth()};
     *             retained for pre-P2-5 hosts that ignore the return.
     *
     * @throws \InvalidArgumentException On a negative cap
     */
    public function setMaxWidth(int $w): self
    {
        $this->settings = $this->settings()->withMaxWidth($w);
        $this->frame    = $this->frame()->invalidateScan();
        return $this;
    }

    /**
     * New bar capped at $w cells; this bar untouched.
     *
     * When the cap is smaller than the truncator marker itself, the marker
     * is dropped so the surviving crumb still receives cells — the cap is
     * never breached and crumbs never render as empty unclickable zones.
     *
     * @throws \InvalidArgumentException On a negative cap
     */
    public function withMaxWidth(int $w): self
    {
        $new           = $this->copy();
        $new->settings = $this->settings()->withMaxWidth($w);
        $new->frame    = $new->frame()->invalidateScan();
        return $new;
    }

    /**
     * Rename the per-crumb zone id prefix — in-place sibling of
     * {@see withZonePrefix()}; alphabet law documented there. MM-02
     * (sugar-navstack-027): the retune drops the scanned flag, so a
     * dispatch after a prefix swap throws the rule table's stale-geometry
     * `LogicException` at {@see hit()} instead of dying as a silent null
     * when the old `{oldPrefix}-N` ids stop matching the new pattern.
     *
     * @deprecated since P2-5 — the canonical path is {@see withZonePrefix()};
     *             retained for pre-P2-5 hosts that ignore the return.
     *
     * @throws \InvalidArgumentException On an empty or out-of-alphabet prefix
     */
    public function setZonePrefix(string $prefix): self
    {
        $this->settings = $this->settings()->withZonePrefix($prefix);
        $this->frame    = $this->frame()->invalidateScan();
        return $this;
    }

    /**
     * New bar minting zone ids as `{prefix}-{stackIndex}`; this bar
     * untouched (default `crumb`). Note that {@see withScanner()} CLONES
     * the Scanner, so two breadcrumb widgets can never share one scanner
     * instance; the prefix serves the reachable multi-widget shape
     * instead — a host merging the zone enumerations (or one dispatch
     * table) of several breadcrumbs, each with its own scanner, keeps
     * `crumb-2` unambiguous across the combined view.
     *
     * Restricted to sugar-mouse's zone-id alphabet
     * (`[A-Za-z0-9._:-]`, non-empty) so a prefix can never carry sentinel,
     * delimiter, or control bytes.
     *
     * @throws \InvalidArgumentException On an empty or out-of-alphabet prefix
     */
    public function withZonePrefix(string $prefix): self
    {
        $new           = $this->copy();
        $new->settings = $this->settings()->withZonePrefix($prefix);
        $new->frame    = $new->frame()->invalidateScan();
        return $new;
    }

    /**
     * Custom per-item renderer — in-place sibling of
     * {@see withItemRenderer()}; the closure contract and NS-17 smoke
     * call are documented there. The renderer's output IS the painted
     * crumb, so like the rest of the geometry-affecting family (MM-02)
     * the swap drops the scanned flag.
     *
     * @deprecated since P2-5 — the canonical path is {@see withItemRenderer()};
     *             retained for pre-P2-5 hosts that ignore the return.
     *
     * @throws \InvalidArgumentException On a smoke-call violation
     */
    public function setItemRenderer(\Closure $fn): self
    {
        $this->settings = $this->settings()->withItemRenderer($fn);
        $this->frame    = $this->frame()->invalidateScan();
        return $this;
    }

    /**
     * New bar rendering items through $fn; this bar untouched.
     *
     * The closure MUST return string|null:
     * fn(NavigationItem $item, int $index, bool $focused): ?string.
     * Return null to fall back to the default (sanitized) title rendering.
     *
     * SMOKE CALL (NS-17): assignment probes the closure once with a
     * SYNTHETIC item — `new NavigationItem('probe', null)`, index 0, focus
     * false — and refuses a non-string/non-null answer right there, instead
     * of letting a misconfiguration surface at first paint. The probe is a
     * documented contract, not an accident: renderers must be side-effect
     * free (repo law) and must not assume real stack data on argument one.
     * `null` is ALWAYS a legal answer, so no legitimately-correct closure
     * can fail the probe; a closure that THROWS during the probe is
     * rejected with its own exception, uncaught and unmodified.
     *
     * The third argument is the focus flag from {@see withFocusedIndex()}
     * (NS-16) — true for exactly the one crumb whose stack index matches
     * the intent at call time; 2-arg closures keep working, PHP ignores
     * the extra positional argument (pinned).
     *
     * Returned strings are emitted RAW — see the trust split in the class
     * docblock; theme styling is preserved, sanitizing host data is the
     * closure's own responsibility. One line-shape duty rides the return
     * (MM-04): a string carrying CR or LF THROWS
     * `itemRenderer return must be single-line` at render time — the
     * refusal, not a fold, in the separator family's vocabulary (see
     * {@see withSeparator()}; a fold would rewrite the host's theme bytes
     * behind its back). The bar is a single-row widget and the raw leg
     * cannot mint a second physical row.
     *
     * Width math counts VISIBLE CELLS — SGR bytes are stripped before
     * measuring (sugar-core Width), so a themed trail elides exactly where
     * the unstyled one does. Caveat: a crumb that must be CUT to fit the
     * cap loses its interior SGR bytes (the cut returns a plain
     * byte-prefix via Width::truncate); uncut output passes through
     * untouched. A code-side SGR re-open after the cut would be a
     * sugar-core-shaped design change — follow-up candidate, not shipped.
     *
     * @throws \InvalidArgumentException Raised at ASSIGNMENT when the smoke
     *                                   call answers with a non-string,
     *                                   non-null value (NS-17); the same
     *                                   violation at RENDER time still
     *                                   throws (second line of defense for
     *                                   closures that break lazily)
     */
    public function withItemRenderer(\Closure $fn): self
    {
        $new           = $this->copy();
        $new->settings = $this->settings()->withItemRenderer($fn);
        $new->frame    = $new->frame()->invalidateScan();
        return $new;
    }

    /**
     * Attach a {@see Scanner} for mouse-click hit-testing.
     *
     * The scanner is COPIED, never aliased: this breadcrumb and any clones
     * derived from it keep registering zones into the copy, so two
     * breadcrumbs seeded from the same instance can never overwrite each
     * other's `crumb-N` zones. Read the owned scanner back via
     * {@see scanner()} if you need to enumerate zones yourself.
     *
     * When a scanner is attached, each crumb item is wrapped in a named
     * zone marker during render. After rendering, call scan($output) on
     * the scanner to parse zone bounds, then hit($col, $row) to find
     * which crumb was clicked.
     */
    public function withScanner(?Scanner $scanner): self
    {
        $clone          = $this->copy();
        $clone->settings = $this->settings()->withScanner($scanner === null ? null : clone $scanner);
        $clone->frame    = $clone->frame()->invalidateScan();
        return $clone;
    }

    /**
     * The single copy mechanism of this class (NS-25): a plain shallow
     * clone, routed through by every derive-a-new-bar site.
     *
     * Why raw clone instead of sugar-core's Mutable trait: Mutable/mutate()
     * fits value objects whose field set is immutable; the Breadcrumb
     * holds its field set in two immutable value objects (P2-5 — settings
     * and frame) and the shallow clone's only sharing is the documented-
     * harmless one (sugar-core Width math is stateless; the scanner is
     * re-cloned at {@see withScanner()} so two bars never co-write zones;
     * the shared settings/frame objects can only be CHANGED by swapping a
     * receiver's own reference, never through the object). A trait
     * adoption would be ceremony around one line.
     *
     * Dated exemption (sugar-navstack-028, 2026-12-16): this raw-clone
     * copy() is the mutable-by-design deviation the class docblock
     * stamps above — the shallow clone is the deliberate mechanism the
     * `with*` family derives new bars through, kept off sugar-core
     * Concerns\Mutable for the reasons just listed.
     */
    private function copy(): self
    {
        return clone $this;
    }

    /**
     * The scanner owned by this breadcrumb (as copied in by
     * {@see withScanner()}), or null when click tracking is disabled.
     */
    public function scanner(): ?Scanner
    {
        return $this->settings()->scanner;
    }

    /**
     * Feed a rendered breadcrumb string to the internal scanner so that
     * subsequent hit-testing can determine which crumb zone contains
     * a given coordinate pair.
     *
     * Scanner failure shapes (NS-20 rule table — three behaviors, one
     * place, no memorization tax):
     *   no scanner attached ...... scan() THROWS; hit()/hitItem() null
     *   scanner, not scanned ..... hit()/hitItem() THROW (stale geometry)
     *   scanned .................. geometry live until the next render()
     *                                 OR the next geometry retune (MM-02,
     *                                 sugar-navstack-006: the `set*` family
     *                                 and the config `with*` family —
     *                                 separator, truncator, empty label,
     *                                 max width, zone prefix, item
     *                                 renderer — drop the scanned flag
     *                                 just like a re-render does, because
     *                                 the live zones describe a row this
     *                                 bar no longer paints; the focus
     *                                 family paints no bytes and never
     *                                 invalidates)
     * hit()'s quiet null without a scanner is DELIBERATE — hosts wire
     * mouse support optionally and a stray click must not crash them;
     * scan() is an explicit opt-in call, so its no-scanner leg fails
     * loudly. {@see hit()} and {@see hitItem()} repeat this table.
     *
     * Call this after render() returns, before calling hit().
     * $viewportWidth — the terminal's column count — is REQUIRED (NS-20):
     * sugar-mouse clamps zone extents to it the same way the emulator
     * wraps the row, so cells past the edge stay UNCLICKABLE instead of
     * minting the phantom clicks the README Click-Region section warns
     * about. A nullable width was rejected outright: unclamped zones are
     * exactly that bug class, and an optional parameter that must not
     * stay unset is a lie of optionality. Pass `$row` when the breadcrumb
     * is not painted on terminal row 1 — hit() then takes absolute
     * terminal coordinates. `$row` is 1-based: `0` is coerced to the same
     * offset as `1` (the first row), never a "no row" sentinel.
     *
     * @throws \LogicException When no scanner is attached (the call would
     *                         silently record nothing and every later
     *                         hit() would dead-end)
     */
    public function scan(string $rendered, int $viewportWidth, int $row = 1): self
    {
        $scanner = $this->settings()->scanner;
        if ($scanner === null) {
            throw new \LogicException('Breadcrumb::scan() requires a scanner attached via withScanner()');
        }
        $scanner->scan($rendered, $viewportWidth);
        $this->frame = $this->frame()->recordScan(max(0, $row - 1));
        return $this;
    }

    /**
     * Return the zone at the given ABSOLUTE terminal coordinate, or null
     * if no crumb zone contains that cell.
     *
     * Failure shapes follow the scan() rule table (NS-20): no scanner ->
     * QUIET null (optional-mouse hosts must not crash on a stray click);
     * scanner attached but scan() not run for the current render ->
     * THROWS, because {@see render()}, {@see renderTitles()} and every
     * geometry retune (MM-02: the `set*` family and the config `with*`
     * family drop the scanned flag) invalidate the geometry, and a hit
     * against stale bounds would misroute.
     *
     * @throws \LogicException  When a scanner is attached but scan() has
     *                          not run for the current render (a hit
     *                          against stale geometry would misroute)
     */
    public function hit(int $col, int $row): ?Zone
    {
        $scanner = $this->settings()->scanner;
        if ($scanner === null) {
            return null;
        }
        if ($this->frame()->isScanned() === false) {
            throw new \LogicException('Breadcrumb::hit() called before scan() of the current render');
        }
        $localRow = $row - $this->frame()->scanRowOffset();
        if ($localRow < 1) {
            return null;
        }
        return $scanner->hit($col, $localRow);
    }

    /**
     * Resolve an ABSOLUTE terminal coordinate straight to the stack item
     * whose crumb zone contains it — the one-call click dispatcher.
     *
     * Zone ids carry full-stack indices, so the returned item matches the
     * stack position regardless of left-elision; use the caller's own
     * stack (the one rendered) for the lookup.
     *
     * NS-08 makes "your own stack" EXECUTABLE: the render stamped the
     * stack object and its mutation generation, and a dispatch whose stack
     * has since mutated — or is a different object (the renumber trap:
     * `filtered()` renumbers, so zones painted from a filtered copy must
     * never resolve against the original, nor vice versa) — THROWS instead
     * of misrouting silently. Clicks landing outside every crumb still
     * return null quietly (that's the hit() contract, not staleness).
     *
     * STAMPLESS LEGACY STATE: zones minted by {@see renderTitles()} carry no
     * stamp — no stack was consumed at render time — so on that path this
     * guard cannot fire and resolution stays POSITIONAL against the stack
     * handed in: the clicked zone indexes that stack's own items, on the
     * host's honor.
     *
     * PREFIX-MISMATCH LEG (MM-02, sugar-navstack-027): a zone id that does
     * not match this bar's `{prefix}-N` pattern resolves to a quiet null —
     * that is the foreign-zone contract (the scanner saw a marker from
     * another widget's row), not staleness. The RETUNE that used to strand
     * dispatch in this silent null (`setZonePrefix()` between scan and
     * click) no longer reaches it: the prefix swap drops the scanned flag
     * like every other geometry retune, so `hit()` throws the rule table's
     * stale-geometry `LogicException` first.
     *
     * @throws \LogicException When the stack handed in is not the one (or
     *                         the un-mutated same generation of the one)
     *                         the current zones were rendered from, or
     *                         when a geometry retune invalidated the scan
     *                         this dispatch rides (via hit())
     */
    public function hitItem(NavStack $stack, int $col, int $row): ?NavigationItem
    {
        $zone = $this->hit($col, $row);
        if ($zone === null) {
            return null;
        }
        $pattern = '/\A' . preg_quote($this->settings()->zonePrefix, '/') . '-(\d+)\z/';
        if (preg_match($pattern, $zone->id, $m) !== 1) {
            // Foreign zone id under this bar's prefix — a routine miss,
            // not a stale-retune mask (MM-02: a prefix swap now throws at
            // hit() long before this arm can swallow it).
            return null;
        }
        if ($this->stampedStack !== null
            && ($this->stampedStack->get() !== $stack
                || $stack->generation() !== $this->stampedGeneration)) {
            throw new \LogicException(
                'hitItem() dispatched against a stack that is not the generation this '
                . 'breadcrumb rendered — the clicked zone cannot resolve honestly here. '
                . 'Re-render and re-scan the SAME stack you dispatch on (mutations and '
                . 'filtered() copies both change what crumb-N points at).'
            );
        }
        return $stack->items()[(int) $m[1]] ?? null;
    }

    /**
     * Stack indices made visible by the most recent render (empty before
     * the first render, and after a render of an empty stack). When
     * {@see withMaxWidth()} elides older crumbs, these are the survivors'
     * true positions — exactly the indices zone ids carry. Positions are
     * meaningful ONLY for the stack that render() consumed — `filtered()`
     * renumbers, and {@see hitItem()} refuses dispatches against a
     * different stack or a since-mutated generation (NS-08).
     *
     * @return list<int>
     */
    public function visibleIndices(): array
    {
        return $this->frame()->visibleIndices();
    }

    /**
     * Mark which crumb the item renderer should style as selected (NS-16).
     *
     * Intent only: the flag is handed to the renderer as its third
     * argument at the NEXT render. A focus that is not in the visible set
     * — beyond the stack, negative, or elided off the left edge — is
     * treated as null, same clamp philosophy as {@see NavStack::popTo()}
     * on an oversized index (NS-03): no throw, and
     * {@see focusedIndex()} reports what the render actually reflected.
     * `null` clears the selection.
     *
     * @deprecated since P2-5 — the canonical path is
     *             {@see withFocusedIndex()}; retained for pre-P2-5 hosts
     *             that ignore the return.
     */
    public function setFocusedIndex(?int $index): self
    {
        $this->focusedRaw = $index;
        return $this;
    }

    /**
     * New bar carrying $index as its focus intent; this bar untouched
     * (NS-16). Same intent-not-resolution law as the deprecated in-place twin:
     * the flag reaches a host only after the next render reflects it.
     */
    public function withFocusedIndex(?int $index): self
    {
        $new             = $this->copy();
        $new->focusedRaw = $index;
        return $new;
    }

    /**
     * Move the focus intent to the FIRST visible crumb (key-handling
     * companion of {@see withFocusedIndex()} — intent, resolved at the
     * next render, NS-16). No-ops on an empty visible set; returns
     * `$this` in the retune-in-place style of the `set*` family.
     */
    public function focusFirst(): self
    {
        $visible = $this->frame()->visibleIndices();
        if ($visible === []) {
            return $this;
        }
        $this->focusedRaw = $visible[0];
        return $this;
    }

    /** Move the focus intent to the LAST visible crumb; see {@see focusFirst()}. */
    public function focusLast(): self
    {
        $visible = $this->frame()->visibleIndices();
        if ($visible === []) {
            return $this;
        }
        $this->focusedRaw = $visible[\count($visible) - 1];
        return $this;
    }

    /**
     * Move the focus intent one crumb RIGHT within the visible set (home
     * key rule for a focused breadcrumb; see {@see focusFirst()}). From no
     * intent, or an intent the last render could not reflect (hidden or
     * elided), the movement FRESH-STARTS at the first visible crumb —
     * same spirit as {@see NavStack::canPop()} refusing a jump the state
     * cannot honestly make. Clamped at the right end; never wraps.
     */
    public function focusNext(): self
    {
        $visible = $this->frame()->visibleIndices();
        if ($visible === []) {
            return $this;
        }
        if ($this->focusedRaw !== null
            && ($pos = \array_search($this->focusedRaw, $visible, true)) !== false) {
            $this->focusedRaw = $visible[min($pos + 1, \count($visible) - 1)];
            return $this;
        }
        $this->focusedRaw = $visible[0];
        return $this;
    }

    /**
     * Move the focus intent one crumb LEFT within the visible set; see
     * {@see focusNext()} for the fresh-start and no-wrap rules (mirrored:
     * from no/hidden intent the movement lands on the LAST visible
     * crumb). Clamped at the left end.
     */
    public function focusPrevious(): self
    {
        $visible = $this->frame()->visibleIndices();
        if ($visible === []) {
            return $this;
        }
        if ($this->focusedRaw !== null
            && ($pos = \array_search($this->focusedRaw, $visible, true)) !== false) {
            $this->focusedRaw = $visible[max($pos - 1, 0)];
            return $this;
        }
        $this->focusedRaw = $visible[\count($visible) - 1];
        return $this;
    }

    /**
     * The focus the most recent render reflected: the raw intent when it
     * survived into the visible set, otherwise null (NS-16). Renders
     * without a stack (renderTitles(), empty renders) never carry focus.
     */
    public function focusedIndex(): ?int
    {
        return $this->frame()->focusedVisibleIndex();
    }

    /**
     * The terminal cells the left-elision marker occupies on the CURRENT
     * scanned render, as `[start, end, row]` (1-based, absolute — same
     * coordinate space as {@see hit()}), or null when there is nothing to
     * bind (NS-21).
     *
     * The marker is deliberately NOT a clickable crumb zone: it rides
     * outside the zone wrapping so hitItem() never forges an item for it
     * (a zone id would have to pass through hitItem's item contract).
     * Hosts that want a "click … to expand" affordance use THIS span as
     * the reveal handle — a hit($col, $row) landing inside it is an
     * expansion gesture, not a navigation. The richer alternative (a
     * reserved `{prefix}-elided` zone id in a non-item alphabet slot) is
     * left for a later phase; the span is the cheap honest truth.
     *
     * Null covers every state that means "no marker can be clicked right
     * now" — no scanner attached, no scan() of the current render, or a
     * render that did not elide (including the degenerate corners where
     * the marker itself is dropped to give the survivor cells). Quiet
     * null, not the hit() throw: this is a paint-time query a host may
     * run with mouse support entirely absent.
     *
     * @return null|array{int, int, int}
     */
    public function elisionSpan(): ?array
    {
        $frame = $this->frame();
        if ($this->settings()->scanner === null || $frame->isScanned() === false || $frame->elidedPrefixCells() === 0) {
            return null;
        }

        return [1, $frame->elidedPrefixCells(), 1 + $frame->scanRowOffset()];
    }

    /**
     * Render the current navigation stack as a breadcrumb string.
     *
     * Mirrors KevM/bubbleo Breadcrumb.render.
     */
    public function render(NavStack $stack): string
    {
        $items = $stack->items();
        if ($items === []) {
            return $this->renderEmptyLabel();
        }

        $settings = $this->settings();
        $titles   = [];
        foreach ($items as $i => $item) {
            $title = $settings->itemRenderer !== null
                // NS-16: the third argument carries the focus flag; 2-arg
                // host closures keep working (PHP extra-arg tolerance,
                // pinned in BreadcrumbTest).
                ? ($settings->itemRenderer)($item, $i, $i === $this->focusedRaw)
                : null;

            if ($title !== null && \is_string($title) === false) {
                throw new \InvalidArgumentException('itemRenderer must return string|null');
            }

            // MM-04 (sugar-navstack-008): the single-row invariant. The
            // renderer's return is the ONE leg emitted RAW (trust split), so
            // before this gate it was the only channel that could silently
            // mint a second physical row while Width math, scan(), hit() and
            // elisionSpan() all assume one. REFUSED, not folded, in the
            // separator family's vocabulary — withSeparator()/withTruncator()
            // both throw "must be single-line" on the same /[\r\n]/ regex,
            // and the lib's other raw leg (NavStack::view()'s gutter gate)
            // refuses its control class by throw too. Folding would rewrite
            // the host's theme bytes behind its back; the closure contract
            // says single-line and the door now holds it.
            if ($title !== null && \preg_match('/[\r\n]/', $title) === 1) {
                throw new \InvalidArgumentException('itemRenderer return must be single-line');
            }

            // Default fallback path carries the UNTRUSTED stack title and
            // is sanitized; a renderer's own string is host-theme territory
            // and passes through raw (trust split — see class docblock).
            $titles[] = $title ?? TitleSanitizer::sanitize($item->title);
        }

        $out = $this->doRender($titles);
        // Stamp AFTER doRender: the generation the painted zones were
        // resolved against is the stack's state at render time.
        $this->stampedStack      = \WeakReference::create($stack);
        $this->stampedGeneration = $stack->generation();
        // NS-16: focus survives only if its crumb survived the width math.
        $this->frame = $this->frame()->reflectFocus(
            \in_array($this->focusedRaw, $this->frame()->visibleIndices(), true)
                ? $this->focusedRaw
                : null
        );
        return $out;
    }

    /**
     * Render a custom list of titles (not from a NavStack).
     *
     * Inputs are treated like stack titles: untrusted, sanitized at this
     * boundary before width math and zone wrapping. The MAX_TITLE_BYTES
     * ingest bound IS enforced here (NS-11) — an oversized title throws
     * exactly as {@see NavigationItem}'s constructor would. The remaining
     * host duty is list LENGTH: render N huge-but-capped titles and you
     * still pay for N crumbs of width math. Whitespace-only titles are
     * deliberately NOT refused here (asymmetry vs the constructor, which
     * rejects blank titles at ingest): this is the raw-list channel, and
     * a whitespace crumb renders as its sanitized spaces — consuming
     * cells like any other crumb. Pinned both ways below.
     *
     * @param list<string> $titles
     */
    public function renderTitles(array $titles): string
    {
        if ($titles === []) {
            return $this->renderEmptyLabel();
        }

        foreach ($titles as $index => $title) {
            if (\strlen($title) > NavigationItem::MAX_TITLE_BYTES) {
                throw new \InvalidArgumentException(
                    'renderTitles() title ' . $index . ' exceeds ' . NavigationItem::MAX_TITLE_BYTES . ' bytes'
                );
            }
        }

        $out = $this->doRender(\array_map([TitleSanitizer::class, 'sanitize'], $titles));
        // No stack was consumed: nothing to validate future dispatches
        // against — clear any previous render stamp (NS-08). There is no
        // renderer path here either, so no crumb can carry focus (NS-16).
        $this->clearStamp();
        $this->frame = $this->frame()->reflectFocus(null);
        return $out;
    }

    private function clearStamp(): void
    {
        $this->stampedStack      = null;
        $this->stampedGeneration = 0;
    }

    /**
     * The depth-0 render shared by render() and renderTitles() (NS-15):
     * the legacy '' while no label is set (byte-stable default), else the
     * sanitized label through the same width pipeline as a real crumb —
     * including elision truncator and cap — but never zone-wrapped. The
     * state ledger is the empty render's: no visible indices, nothing
     * scanned, no focus, no stamp — and no elision span either, since
     * there is nothing an expansion gesture could reveal.
     */
    private function renderEmptyLabel(): string
    {
        $this->frame = $this->frame()->paint([], 0)->reflectFocus(null);
        $this->clearStamp();

        $emptyLabel = $this->settings()->emptyLabel;
        if ($emptyLabel === '') {
            return '';
        }

        $out = $this->doRender([TitleSanitizer::sanitize($emptyLabel)], false);
        // doRender recorded the pseudo-crumb (range(0,0)) and possibly a
        // marker; a depth-0 stack has no visible indices and no elision.
        $this->frame = $this->frame()->paint([], 0);
        return $out;
    }

    /**
     * Shared render logic — handles truncate then zone-wrap.
     *
     * Titles arrive already sanitized (render()/renderTitles() boundaries);
     * re-sanitizing here would destroy a custom renderer's ANSI styling.
     *
     * @param list<string> $titles  Items in display order (oldest→newest), sanitized
     * @param bool         $clickable When false the scanner wrap is SKIPPED — the
     *                                NS-15 empty-label pseudo-crumb has no item to
     *                                dispatch, so it must never own a zone.
     */
    private function doRender(array $titles, bool $clickable = true): string
    {
        $settings    = $this->settings();
        $this->frame = $this->frame()->invalidateScan();

        $prefix      = '';
        $visibleFrom = 0;   // stack index of the first surviving crumb
        $all         = $titles;

        // Truncate from the left if too wide
        if ($settings->maxWidth > 0 && $this->effectiveWidth(\implode($settings->separator, $titles)) > $settings->maxWidth) {
            [$titles, $elided] = $this->truncate($titles);
            $prefix      = $elided === true ? $settings->truncator : '';
            $visibleFrom = \count($all) - \count($titles);
        }

        // Hard-cap enforcement. Left-dropping bottoms out at the single
        // most-recent crumb; when even prefix+that crumb overflows, the
        // crumb is ellipsized to the remaining budget — and if the marker
        // alone already breaches the cap, it is dropped so the survivor
        // still gets cells (setMaxWidth is a cap that is never breached,
        // and no crumb ever renders empty/unclickable).
        $result = $prefix . \implode($settings->separator, $titles);
        if ($settings->maxWidth > 0 && $this->effectiveWidth($result) > $settings->maxWidth) {
            if (\count($titles) === 1) {
                if ($this->effectiveWidth($prefix) < $settings->maxWidth) {
                    $titles = [$this->truncateSegment($titles[0], $settings->maxWidth - $this->effectiveWidth($prefix))];
                } else {
                    $prefix = '';
                    $titles = [$this->truncateSegment($titles[0], $settings->maxWidth)];
                }
            } else {
                // Unreachable by construction: whenever two or more crumbs
                // survive, truncate()'s last accepted candidate IS exactly
                // this prefix+join string, so the guard cannot breach the
                // cap. The old belt-brace silently DROPPED the prefix with
                // the survivors still un-clamped (NS-19); a fail-loud
                // LogicException means any future truncate() change that
                // breaks the invariant goes red on first render instead of
                // shipping an overflowing bar. The degenerate corners that
                // legitimately drop the prefix live in the count === 1 arm
                // above and stay pinned in ZoneGeometryTest.
                throw new \LogicException('unreachable: truncate() kept ' . \count($titles) . ' crumbs yet the cap is breached');
            }
            $result = $prefix . \implode($settings->separator, $titles);
        }

        // The marker's final form (kept, or dropped by a degenerate corner
        // above) is what the row actually shows — publish its cell count for
        // elisionSpan() (NS-21). Assigned unconditionally: a re-render that
        // stops eliding must clear the previous span.
        $elidedCells = $prefix === '' ? 0 : $this->effectiveWidth($prefix);

        // Record the survivors' full-stack positions for visibleIndices():
        // either the whole stack, or the contiguous newest tail truncate()
        // kept (its loop breaks at the first non-fit, so survivors are a
        // suffix, never a scattering).
        $total       = \count($all);
        $visible     = $visibleFrom > 0
            ? \range($visibleFrom, $total - 1)
            : \range(0, $total - 1);
        $this->frame = $this->frame()->paint($visible, $elidedCells);

        // Wrap each crumb in a zone marker when a scanner is attached. The
        // truncator prefix rides OUTSIDE the zone wrapping (it is not a
        // clickable crumb) (bind it via elisionSpan(), NS-21) and the zones carry stack indices, so a
        // "crumb-N" hit always dispatches to stack position N even after
        // left-elision renumbers what is visible.
        if ($clickable && $settings->scanner !== null) {
            $result = $prefix . $this->wrapAllCrumbs($titles, $visibleFrom);
        }

        return $result;
    }

    /**
     * Ellipsis-truncate a single crumb so its visible width fits $budget.
     * Grapheme-aware via sugar-core Width. Used only for the lone surviving
     * (most-recent) crumb when even it alone overflows maxWidth.
     *
     * Byte honesty: the kept prefix is a PLAIN byte-prefix — any interior
     * SGR styling of the crumb is lost by the cut (Width::truncate strips
     * escape bytes rather than re-opening styles). The lone-ellipsis marker
     * below is a byte-budget cut marker, not an elision announcement.
     */
    private function truncateSegment(string $segment, int $budget): string
    {
        if ($budget <= 0) {
            return '';
        }
        if ($this->effectiveWidth($segment) <= $budget) {
            return $segment;
        }
        $ellipsis      = '…';
        $ellipsisWidth = $this->effectiveWidth($ellipsis);
        if ($ellipsisWidth >= $budget) {
            // No room for content beside the ellipsis — hard-cut to budget.
            return Width::truncate($segment, $budget);
        }
        return Width::truncate($segment, $budget - $ellipsisWidth) . $ellipsis;
    }

    /**
     * Truncate titles to fit within maxWidth, returning the surviving titles.
     * Items are kept from most-recent to oldest until they fit.
     *
     * Deliberate divergence from KevM/bubbleo Breadcrumb.truncate: upstream
     * keeps the last crumb verbatim and can exceed the width budget; this
     * port treats maxWidth as a hard cap (doRender() finishes the job).
     *
     * @param list<string> $titles  Items in display order (oldest→newest)
     * @return array{list<string>, bool}  [kept titles oldest→newest, whether any were elided]
     */
    private function truncate(array $titles): array
    {
        $settings = $this->settings();

        // Single right-to-left running-sum walk (NS-19). The old loop
        // re-imploded, re-reversed and re-measured the whole candidate on
        // every iteration, O(n^2) cell math at MAX_STACK_DEPTH (measured
        // worst case ~850 ms for a 10k stack at a cap that keeps ~450
        // crumbs). Width is additive across well-formed segments —
        // Width::string strips SGR, and balanced escape sequences strip
        // identically before and after concatenation — so accumulating
        // per-title widths keeps the fit decisions identical: whenever two
        // or more crumbs survive, the truncator plus this sum IS the string
        // doRender() re-measures (its hard-cap LogicException is the
        // tripwire if that invariant ever breaks).
        $truncatorWidth = $this->effectiveWidth($settings->truncator);
        $separatorWidth = $this->effectiveWidth($settings->separator);

        $total     = \count($titles);
        $joinWidth = $this->effectiveWidth($titles[$total - 1]);
        $first     = $total - 1;

        for ($i = $total - 2; $i >= 0; $i--) {
            $grown = $joinWidth + $separatorWidth + $this->effectiveWidth($titles[$i]);
            if ($truncatorWidth + $grown > $settings->maxWidth) {
                break;
            }
            $joinWidth = $grown;
            $first     = $i;
        }

        return [\array_slice($titles, $first), $first > 0];
    }

    /**
     * Wrap each crumb item in a named zone marker.
     *
     * Each item is individually wrapped so click coordinates map back
     * to the correct crumb. Zone names carry the crumb's position in the
     * FULL stack (`{prefix}-$stackOffset`, incremented per visible crumb),
     * not its position among the survivors — after withMaxWidth() elides
     * the oldest crumbs, a hit on the leftmost visible crumb still
     * reports its true stack index, so the caller's popTo($index)
     * dispatch cannot silently misroute.
     *
     * The separator after each non-final crumb is folded INTO that zone's
     * content so the gutter users instinctively click ("Home ›") routes to
     * the crumb on its left instead of dead-zoning. Width math is
     * unaffected: the same cells render either way and cap accounting
     * happens pre-wrap.
     *
     * Uses sugar-mouse Mark::wrap() internally — no external Manager needed.
     *
     * @param list<string> $titles      Visible items in display order (oldest→newest)
     * @param int          $stackOffset Index of the first visible item in the full stack
     */
    private function wrapAllCrumbs(array $titles, int $stackOffset = 0): string
    {
        if ($this->marker === null) {
            $this->marker = new Mark();
        }
        $settings = $this->settings();
        $last     = \count($titles) - 1;
        $wrapped  = [];
        foreach ($titles as $i => $title) {
            $content   = $title . ($i < $last ? $settings->separator : '');
            $wrapped[] = $this->marker->wrap($settings->zonePrefix . '-' . ($stackOffset + $i), $content);
        }
        return \implode('', $wrapped);
    }

    /**
     * The map's help surface as data — key spelling => purpose, one row
     * per bound chord (the datepicker `Model::keymap()` precedent). The
     * bar deliberately ships no rendered help overlay; hosts compose
     * their own legend from this.
     *
     * @return array<string,string>
     */
    public function keyHelp(): array
    {
        return $this->navKeyMap()->help();
    }

    /** Visible cell width — delegates to sugar-core's grapheme-aware util. */
    private function effectiveWidth(string $s): int
    {
        return Width::string($s);
    }
}
