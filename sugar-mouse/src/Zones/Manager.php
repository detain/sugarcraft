<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Zones;

use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Mouse\LineWidthCache;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scan;
use SugarCraft\Mouse\ZoneGrid;

/**
 * Mouse-zone manager. Wraps content with sentinel-tagged zone markers
 * identifying a logical "zone". {@see scan()} later finds those markers,
 * records each zone's bounding box in terminal cells, and returns the
 * cleaned-up frame.
 *
 * Marker + bounding-box computation are delegated to this package's
 * primitive layer — {@see \SugarCraft\Mouse\Mark} and
 * {@see \SugarCraft\Mouse\Scan} (single source of truth for the wire format
 * across the SugarCraft tree). Markers are the private-use-area sentinel
 * tag pairs emitted by {@see \SugarCraft\Mouse\Mark::zone()} (encoding in
 * {@see \SugarCraft\Mouse\Mark::wrap()}):
 *
 *   open:  U+E000 <id> U+E001
 *   close: U+E000 /<id> U+E001
 *
 * The sentinels cannot appear in ANSI escape sequences or ASCII text, but
 * they do live in the private-use area shared with pasted foreign glyphs —
 * the id charset below and the lone-sentinel rule in {@see \SugarCraft\Mouse\Scan}
 * are what keep foreign PUA bytes from forging a zone. Sweeping untrusted
 * content is the consumer's duty (see {@see \SugarCraft\Mouse\Sentinel}).
 * Ids must match the primitive's charset `\A[A-Za-z0-9._:-]+\z` (letters,
 * digits, and `._:-`) — the single statement of this rule; the helpers below
 * cross-reference it instead of repeating it. An id carrying a sentinel,
 * control, or whitespace byte would desync scanning, so {@see mark()} rejects
 * it with an InvalidArgumentException. The combined `prefix() . $id` is what
 * gets validated.
 *
 * Zones discovered during the most recent {@see scan()} replace any
 * previously known zones for the same id; other ids persist. A recorded
 * zone stays queryable until a later scan replaces its id, {@see clear()}
 * drops it, or {@see close()} empties the registry. Zones from an
 * off-screen frame are not forgotten on their own. A consumer whose
 * layout reuses ids must therefore re-scan every frame it renders (or
 * clear) before trusting {@see get()} / {@see anyInBounds()} results.
 *
 * No stacking concept: the registry carries no z-order, priority stamp,
 * layer field, or modal state — hit-tests resolve by smallest covering
 * area, so a full-screen modal scanned into a live registry loses every
 * interior click to the smaller base zones painted under it. Overlaying
 * means retiring the base ids ({@see suspendForModal()} / {@see clear()})
 * or split managers (one `Manager` per layer) — the overlay contract in
 * README's Zones section states the rule in full.
 */
final class Manager
{
    /** @var array<string, Zone> */
    private array $zones = [];
    private bool $enabled = true;
    private string $idPrefix = '';

    /**
     * Lazily-built spatial index over {@see $zones}, holding the package's
     * one hit rule. null until the first hit-test after the registry changes.
     *
     * @var ZoneGrid<Zone>|null
     */
    private ?ZoneGrid $grid = null;

    /** Widths of unchanged inert lines, carried from one scan to the next. */
    private readonly LineWidthCache $lineWidths;

    /**
     * Public for BC; {@see new()} is the house spelling.
     *
     * @deprecated Since 2026-12-21 (sugar-mouse-008): {@see self::new()} is
     *             the canonical minting door and is exactly this call. The
     *             constructor stays public so existing `new Manager()` sites
     *             keep compiling; direct construction retires with the
     *             sunset ledger, not before.
     */
    public function __construct()
    {
        $this->lineWidths = LineWidthCache::new();
    }

    /**
     * Build a fresh un-prefixed manager, independent of every other
     * instance — the canonical minting door, the house `::new()` root.
     * Distinct from the {@see Zones} facade's shared default manager
     * ({@see Zones::defaultManager()}) — use that one only when the whole
     * program agrees on a single zone namespace.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * @deprecated Since 2026-12-21 (sugar-mouse-008): renamed to
     *             {@see self::new()} — the house factory root. The old
     *             name spelled out what the manager lacks (no id prefix)
     *             instead of what it builds; the un-prefixed shape is
     *             simply what `new()` mints. This is a thin delegating
     *             alias; new code calls {@see self::new()}.
     */
    public static function newUnprefixed(): self
    {
        return self::new();
    }

    /**
     * @deprecated Since 2026-11-13, first renamed to
     *             {@see self::newUnprefixed()} and since 2026-12-21
     *             (sugar-mouse-008) to {@see self::new()}: the old name
     *             taught the wrong thing — "global" suggested a
     *             program-wide singleton, but the instance is exactly the
     *             opposite (an independent, un-prefixed manager). This is
     *             a thin delegating alias; new code calls the factory by
     *             what it builds.
     */
    public static function newGlobal(): self
    {
        return self::new();
    }

    /**
     * Build a manager that namespaces every id with a unique prefix.
     *
     * Useful when you compose multiple SugarMouse-aware components into
     * the same Program — each component grabs its own prefixed manager
     * so two `ItemList`s using the literal id `"item-0"` don't collide.
     *
     * Mirrors bubblezone's `NewPrefix`. Pass an explicit `$prefix` to
     * fix the namespace; omit (or pass empty) to auto-generate one
     * from a monotonic counter. The generated prefix `<n>-` is legal id
     * material by construction (see the id law in the class docblock), so
     * `prefix() . $id` stays valid.
     * An explicit numeric prefix that collides with the auto shape is
     * RESERVED: the counter jumps past it, so a later auto-generated
     * manager never silently merges the two registries.
     *
     * Routes through the process {@see ZoneRegistry}
     * ({@see Zones::registry()}). While that is a {@see ZoneRegistry::new()}
     * registry, its counter is the one process-wide counter every such
     * registry shares, so the prefix is unique in the process. A
     * {@see ZoneRegistry::isolated()} registry keeps a counter of its own,
     * unique within that registry only — and once one is injected with
     * {@see Zones::setRegistry()}, this static door draws from it: it starts
     * again at `1-` and can reissue a prefix a manager built before the
     * injection still holds, so keep those managers off each other's frames.
     */
    public static function newPrefix(string $prefix = ''): self
    {
        return Zones::registry()->newPrefix($prefix);
    }

    /**
     * A manager stamping exactly `$prefix` onto every id, with no counter
     * bookkeeping — the raw constructor {@see ZoneRegistry::newPrefix()}
     * builds on. An empty prefix builds an un-prefixed manager — the same
     * instance {@see new()} mints, and this door forwards that spelling
     * through it. Prefer {@see newPrefix()} (or a registry's) unless the
     * prefix is already known to be unique, and {@see new()} outright when
     * no prefix is wanted.
     */
    public static function newWithIdPrefix(string $prefix): self
    {
        if ($prefix === '') {
            return self::new();
        }
        $m = new self();
        $m->idPrefix = $prefix;
        return $m;
    }

    /**
     * Toggle marker emission and scanning. When `$enabled = false`,
     * `mark()` returns `$content` verbatim (no markers wrapped — but the
     * id is STILL validated, so flipping the manager off must not become
     * a way to smuggle an illegal id through the emit path) and
     * `scan()` is a no-op pass-through. Useful for non-interactive
     * output (CI logs, file dumps) where the markers add nothing.
     *
     * Mirrors bubblezone's `SetEnabled`.
     */
    public function setEnabled(bool $on): void
    {
        $this->enabled = $on;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Build the plain-click tracking byte sequence — RETURNS bytes, emits
     * nothing. The press/release/wheel sibling of
     * {@see motionTrackingAnsi()}: where that pairs mode 1003 (all motion)
     * with mode 1006 (SGR extended coordinates), this pairs mode 1000
     * (press, release, wheel) with the SAME 1006 companion.
     *
     * The companion is not optional, and that is the whole reason this
     * method exists. `?1000h` on its own makes the terminal report in the
     * legacy X10 form (`CSI M b x y`), while the reading side of this
     * dependency set — sugar-core's `InputReader`, which sugar-mouse
     * requires — decodes the SGR form (`CSI < b ; x ; y M|m`) and nothing
     * else. A bare `?1000h` therefore produces ZERO mouse messages every
     * tracker in this lib can see: a dead mouse with no diagnostic. There
     * is no X10 decoder to fall back on anywhere in the dependency set, so
     * the pair is emitted here rather than the legacy form being tolerated.
     * Whether `InputReader` should also learn mode-9/1000 decoding is a
     * sugar-core scope question, recorded against that package and
     * deliberately not answered by this lib.
     *
     * The bytes delegate to sugar-core's canonical helpers
     * ({@see \SugarCraft\Core\Util\Ansi::mouseAllOn()} /
     * {@see \SugarCraft\Core\Util\Ansi::mouseAllOff()}), so enable/disable
     * ordering — including the LIFO disable pair `?1006l` before `?1000l`
     * — matches every other SugarCraft app instead of being a second
     * spelling of it.
     *
     * As with {@see motionTrackingAnsi()}, whoever writes the returned
     * string to the TTY owns the disable on every exit path: this manager is
     * a text-processing component and never touches the terminal itself —
     * see the lifecycle note in README's Mouse-tracking modes section.
     *
     * Mirrors nothing upstream: lrstanley/bubblezone ships no mouse-mode
     * bytes at all (verified 2026-12-21 at master 3179700, the same read
     * behind {@see motionTrackingAnsi()}). This is the lib's own byte
     * builder, named after the `Ansi::mouseAll*` spelling it delegates to.
     */
    public function clickTrackingAnsi(bool $on): string
    {
        return $on === true ? Ansi::mouseAllOn() : Ansi::mouseAllOff();
    }

    /**
     * Build the all-motion tracking byte sequence — RETURNS bytes, emits
     * nothing. The old `setMotionTracking` name taught setter reflexes and
     * a discarded call was a silent zero-effect failure; this name states
     * what the method is.
     *
     * When `$on` is true, returns the paired sequence enabling
     * all-motion tracking (mode 1003) and SGR extended coordinate
     * reporting (mode 1006); when false, the LIFO disable pair.
     * ("SGR" names 1006 — the report byte format — not 1003.)
     * Bare 1003 would leave coordinates on legacy X10 single-byte
     * encoding, where everything beyond row/col 223 saturates — the
     * exact failure this package's own mode table warns about.
     *
     * The bytes delegate to sugar-core's canonical helpers
     * ({@see \SugarCraft\Core\Util\Ansi::mouseAllMotionOn()} /
     * {@see \SugarCraft\Core\Util\Ansi::mouseAllMotionOff()}), so
     * enable/disable ordering matches every other SugarCraft app.
     *
     * The caller writes the returned string to the terminal to
     * activate/deactivate motion reporting. This manager does not
     * directly emit to the TTY — it is a text-processing component.
     * Motion tracking is unrelated to the zone markers: whoever enables it
     * is also responsible for disabling it on every exit path — see the
     * lifecycle note in README's Mouse-tracking modes section.
     *
     * Verification basis (raw fetch of lrstanley/bubblezone @ master
     * 3179700, 2026-12-21): there is no upstream `SetMotionTracking` to
     * mirror — manager.go:73-242 lists checkInitialized, Close,
     * SetEnabled, Enabled, NewPrefix, Mark, Clear, Get, getReverse,
     * zoneWorker, Scan — and no mouse-mode byte string appears in
     * manager.go, manager_global.go, messages.go, scanner.go or
     * zoneinfo.go; the Ruby port marcoroth/bubblezone-ruby ships none
     * either. Upstream hands motion reporting to bubbletea's own
     * `MouseMode` (bubblezone README:177-178: `view.MouseMode =
     * tea.MouseModeCellMotion`). The former "emits the bare 1003 pair"
     * assertion was phantom and is retired under this 2026-12-21
     * date-stamp, shared by README's "Motion tracking escape sequences"
     * section and the P4 amendment in the zones research doc. This
     * method is the lib's own byte builder, named after the house
     * `Ansi::mouseAllMotion*` spelling it delegates to.
     */
    public function motionTrackingAnsi(bool $on): string
    {
        return $on === true ? Ansi::mouseAllMotionOn() : Ansi::mouseAllMotionOff();
    }

    /**
     * @deprecated Renamed to {@see motionTrackingAnsi()} — this is a pure
     *             byte-string builder, not a setter. The alias delegates
     *             byte-for-byte; it retires next cycle.
     */
    public function setMotionTracking(bool $on): string
    {
        return $this->motionTrackingAnsi($on);
    }

    /** Read-only accessor for the prefix this manager prepends to ids. */
    public function prefix(): string
    {
        return $this->idPrefix;
    }

    /**
     * Wrap $content with start/end markers for `prefix() . $id`.
     *
     * Delegates the marker encoding to {@see \SugarCraft\Mouse\Mark}
     * (validation inside {@see \SugarCraft\Mouse\Mark::wrap()}) so the
     * wire format lives in exactly one place. When the manager is
     * disabled the content is returned verbatim — but the id is still
     * validated, so disabling the manager cannot smuggle an illegal id
     * through the emit path.
     *
     * @throws \InvalidArgumentException When `prefix() . $id` falls outside the
     *         id law stated in the class docblock (the check runs in
     *         Mark::wrap). This package's own prefixes and the id shapes
     *         real consumers use (`tab-N`, `cell:N`, `item:N`) comply.
     */
    public function mark(string $id, string $content): string
    {
        // Mark::wrap validates unconditionally and emits only when enabled —
        // routing the disabled case through it as well keeps the validation
        // contract identical in both modes.
        return (new Mark($this->enabled))->wrap($this->idPrefix . $id, $content);
    }

    /**
     * Strip markers from $rendered, recording each zone's bounding box,
     * and return the cleaned frame ready for the terminal.
     *
     * Bounding-box computation is delegated to {@see \SugarCraft\Mouse\Scan}
     * (CJK-width aware via sugar-core's Width), then the discovered zones are
     * upserted into this manager's registry as {@see Zone} adapters — same id,
     * same bounds. The registry merges rather than replaces: ids seen this
     * scan replace prior entries and move to the end in this scan's close
     * order; other ids persist ahead of them. Stripping goes
     * through {@see \SugarCraft\Mouse\Scan::strip()}, the same rule parse
     * decodes, so bounds and bytes stay in lock-step.
     *
     * A prefixed manager only absorbs tags whose id carries its own prefix —
     * markers from a sibling component's namespace in the same frame are
     * stripped from the returned bytes but never enter this registry.
     *
     * No-op when {@see setEnabled()} has flipped the manager off — the input
     * passes through unchanged and no zones are recorded.
     *
     * @param int|null $width Viewport width; when given, zone columns are
     *                        clamped into [1, $width] (see
     *                        {@see \SugarCraft\Mouse\Scan::parse()}).
     */
    public function scan(string $rendered, ?int $width = null): string
    {
        if (!$this->enabled) {
            return $rendered;
        }

        // The primitive layer (Scan) is the single source of truth for parsing + bounds.
        $this->grid = null;
        foreach (Scan::parse($rendered, $width, $this->lineWidths) as $id => $mouseZone) {
            // Array keys come back int for a purely numeric id; strict_types needs the string.
            $id = (string) $id;
            if ($this->idPrefix !== '' && !str_starts_with($id, $this->idPrefix)) {
                continue; // foreign namespace in the same frame — strip it, don't own it
            }
            // Re-insert rather than overwrite: an overwrite keeps the id at its
            // FIRST-ever position, so the equal-area tie would follow render
            // history instead of this frame's close order (Scanner's order).
            unset($this->zones[$id]);
            $this->zones[$id] = Zone::fromMouseZone($mouseZone);
        }

        return Scan::strip($rendered);
    }

    /**
     * Look up a recorded zone.
     *
     * Accepts the SHORT id passed to {@see mark()} (this manager's prefix is
     * tried first) as well as the wire id stored in a hit result
     * (`$zone->id`, already prefixed) — the trackers hand back wire ids, so
     * both spellings must round-trip on a prefixed manager.
     *
     * Staleness: an id from a frame that scrolled off resolves until it is
     * re-scanned or cleared (see class docs; {@see idsAbsentFromFrame()}).
     */
    public function get(string $id): ?Zone
    {
        return $this->zones[$this->idPrefix . $id] ?? $this->zones[$id] ?? null;
    }

    /** @return array<string, Zone> */
    public function all(): array
    {
        return $this->zones;
    }

    /**
     * Generation-diff prune helper: the registered ids that did not appear
     * among `$scannedIds`, in registry order (latest recording last).
     *
     * Feed it the ids the current frame actually painted (ids as registered
     * on this manager — full spellings, prefix included) and `clear()` the
     * result to drop zones whose content scrolled off without ever being
     * re-marked. The registry never forgets on its own (see class docs);
     * this is the seam that lets a consumer notice.
     *
     * @param iterable<string> $scannedIds
     * @return list<string>
     */
    public function idsAbsentFromFrame(iterable $scannedIds): array
    {
        $seen = [];
        foreach ($scannedIds as $id) {
            $seen[$id] = true;
        }
        $absent = [];
        foreach (array_keys($this->zones) as $id) {
            if (!isset($seen[$id])) {
                $absent[] = (string) $id; // numeric ids come back as int keys; clear() takes ?string
            }
        }
        return $absent;
    }

    /**
     * Forget zone state. With no argument, drops every recorded zone
     * (the original `clear()` shape, kept for back-compat). Pass an
     * `$id` to drop a single zone — equivalent to the upstream
     * `Manager::Clear(id string)` overload. Like {@see get()}, the `$id`
     * may be the short or the wire spelling.
     */
    public function clear(?string $id = null): void
    {
        $this->grid = null;
        if ($id === null) {
            $this->zones = [];
            return;
        }
        unset($this->zones[$this->idPrefix . $id], $this->zones[$id]);
    }

    /**
     * Retire the whole registry for the lifetime of a modal and hand back
     * the undo — the convenience door on the overlay contract stated in
     * README's Zones section: the registry has no stacking concept, so a
     * full-screen modal scanned into a live registry loses every interior
     * hit to the smaller base zones under it. The contract is to retire
     * the base ids or split managers; this is the retire branch with a
     * snapshot — it records the current registry, clears it, and returns
     * a restore door to invoke when the modal closes.
     *
     * Restore law mirrors {@see scan()}'s merge: ids re-recorded while the
     * registry was suspended keep their live entry — the restore only
     * refills the holes, in snapshot order — and entries the modal left
     * behind are untouched. The door is idempotent (a second call refills
     * nothing) and safe to hold: nested suspends each capture their own
     * snapshot, so restore inner doors before outer ones (LIFO).
     *
     * Not a bubblezone mirror: upstream ships no modal state — this is
     * the lib's own snapshot-and-clear convenience over {@see clear()}.
     *
     * @return \Closure void(): void — invoke to put the snapshot back.
     */
    public function suspendForModal(): \Closure
    {
        $snapshot = $this->zones;
        $this->clear();

        return function () use ($snapshot): void {
            $this->grid = null;
            foreach ($snapshot as $id => $zone) {
                if (!isset($this->zones[$id])) {
                    $this->zones[$id] = $zone;
                }
            }
        };
    }

    /**
     * Tear down the manager. Mirrors bubblezone's `Manager::Close()` —
     * upstream stops the background `zoneWorker` goroutine here. Our
     * port computes everything synchronously inside `scan()` so there
     * is no worker to stop, but `close()` still drops every recorded
     * zone and disables the manager so subsequent `mark()` / `scan()`
     * calls become pass-throughs. Idempotent.
     *
     * WARNING — close()-then-use is silent by design: after this the
     * registry is empty and scanning is a pass-through, so every hit-test
     * resolves nothing and markers stop appearing. To run a fresh UI
     * through the facade, re-arm with `Zones::setDefaultManager(null)`
     * (or use a new manager instance); `setEnabled(true)` alone revives
     * marking but not the dropped zones.
     */
    public function close(): void
    {
        $this->zones = [];
        $this->grid = null;
        $this->enabled = false;
    }

    /**
     * The innermost (smallest-area) recorded zone whose bounds contain
     * `$mouse`; on equal area the zone the latest scan closed first wins
     * (a re-scanned id takes this scan's close order, not the position of
     * its first-ever recording). This is THE hit
     * rule, shared with the primitive {@see \SugarCraft\Mouse\Scanner::hit()}
     * through {@see ZoneGrid}, so both layers name the same owner for one
     * painted frame when this Manager holds exactly that frame's zones (it
     * scanned the frame and every id the frame did not paint was cleared via
     * {@see idsAbsentFromFrame()}); zones kept from earlier frames can win a
     * cell the frame's Scanner gives to another zone. This registry has no stacking concept — no priority,
     * layer, or modal state — see the overlay contract in README's Zones
     * section before scanning a full-screen modal over a live registry.
     * Returns null if no zone matches (or if the Msg isn't a {@see MouseMsg}
     * to begin with — handy when an update() loop routes every Msg here
     * without filtering first).
     *
     * Backed by the bucket grid, so a click or hover motion scans one
     * bucket's candidates, not the whole registry.
     *
     * Staleness: reflects the last scan() — zones from frames that scrolled
     * off stay hit-eligible until their id is re-scanned or cleared; prune
     * with {@see idsAbsentFromFrame()}.
     *
     * Mirrors bubblezone's `Manager::AnyInBounds()`.
     */
    public function anyInBounds(Msg $mouse): ?Zone
    {
        if (!$mouse instanceof MouseMsg) {
            return null;
        }
        return $this->zoneAt($mouse->x, $mouse->y);
    }

    /**
     * Every zone whose bounds contain `$mouse`, ordered innermost first
     * (ascending area; equal areas in registry order — the latest scan's
     * close order for the ids it recorded — matching
     * {@see anyInBounds()}). Lets a consumer route a click to ALL owners
     * of a cell — e.g. a container and the button inside it — instead of
     * only the smallest.
     *
     * A non-mouse Msg is refused here, unlike {@see anyInBounds()},
     * which keeps its documented null-on-non-mouse contract because the
     * {@see Zones} facade and {@see anyInBoundsAndUpdate()} route
     * unfiltered update() traffic through it. This helper's `[]` is
     * already the answer for a legitimate miss, so swallowing a keypress
     * would leave a routing bug indistinguishable from a click on empty
     * space.
     *
     * Staleness: same last-scan() contract as {@see anyInBounds()}.
     *
     * @throws \InvalidArgumentException When $mouse is not a MouseMsg;
     *         the message names the received class.
     * @return list<Zone>
     */
    public function allInBounds(Msg $mouse): array
    {
        if (!$mouse instanceof MouseMsg) {
            // Literal, not a Lang key: LangTest's roster detector globs
            // top-level src/*.php only, so a Zones/-minted catalogue key
            // fails its unused-key arm (measured 2026-12-17).
            throw new \InvalidArgumentException(
                'sugar-mouse: Manager::allInBounds() takes a mouse Msg; received ' . get_class($mouse)
                    . ' — a non-mouse Msg here is a routing bug: the empty list it would'
                    . ' return is indistinguishable from a click on empty space.'
            );
        }
        if ($this->zones === []) {
            return [];
        }
        return $this->grid()->allAt($mouse->x, $mouse->y);
    }

    /**
     * Pure-geometry lookup without a Msg: the innermost zone covering cell
     * ($col, $row), 1-based — same area/tie rule as {@see anyInBounds()}.
     * Lets consumers resolve what is under the wheel, the caret, or an
     * arbitrary position without fabricating a MouseMsg.
     *
     * No stacking concept: smallest area wins, so a full-screen overlay
     * scanned into this registry loses the interior cells to the base
     * zones under it — retire the base ids ({@see suspendForModal()} /
     * {@see clear()}) or split managers before overlaying a modal; see
     * the overlay contract in README's Zones section.
     *
     * Staleness: same last-scan() contract as {@see anyInBounds()}.
     *
     * @param int $col Terminal column (1-based) — (col, row) order.
     * @param int $row Terminal row (1-based) — (col, row) order.
     */
    public function zoneAt(int $col, int $row): ?Zone
    {
        if ($this->zones === []) {
            return null;
        }
        return $this->grid()->smallestAt($col, $row);
    }

    /**
     * Origin-aware hit test: resolve a CONTAINER-LOCAL 1-based point — the
     * coordinate a sub-view paints and a consumer tracks — against the
     * registry of ABSOLUTE screen cells scan() recorded. Terminals only ever
     * report absolute clicks, but a pane composing its own layout knows its
     * screen origin and its children's local positions; this translates
     * local (1,1) to the origin cell itself, so a host can resolve "what is
     * under my list's third row" without hand-shifting every call site.
     *
     * A local point below-left of the origin (col or row < 1) is OUTSIDE the
     * container and returns null WITHOUT wrapping into whatever absolute
     * cell the raw shift would reach — a pane must never hit-test through
     * its own top-left wall into a neighbor's zones.
     *
     * Not a bubblezone mirror: upstream is purely screen-space; this is the
     * monorepo's container-frame extension.
     *
     * Staleness: same last-scan() contract as {@see zoneAt()}.
     *
     * @param int $localCol  Container-local column (1-based) — (col, row) order.
     * @param int $localRow  Container-local row (1-based) — (col, row) order.
     * @param int $originCol Absolute screen column of the container's top-left — (col, row) order.
     * @param int $originRow Absolute screen row of the container's top-left — (col, row) order.
     */
    public function zoneAtOrigin(int $localCol, int $localRow, int $originCol, int $originRow): ?Zone
    {
        if ($localCol < 1 || $localRow < 1) {
            return null;
        }
        return $this->zoneAt($originCol + $localCol - 1, $originRow + $localRow - 1);
    }

    /**
     * The zone recorded under a typed id — the {@see \SugarCraft\Mouse\ZoneId}
     * spelling of {@see get()} (short or wire form, like get()).
     */
    public function zone(\SugarCraft\Mouse\ZoneId $id): ?Zone
    {
        return $this->get($id->wire());
    }

    /** The line-width cache {@see scan()} reads and fills. */
    public function lineWidths(): LineWidthCache
    {
        return $this->lineWidths;
    }

    /** @return ZoneGrid<Zone> */
    private function grid(): ZoneGrid
    {
        return $this->grid ??= ZoneGrid::of($this->zones);
    }

    /**
     * Hit-test `$mouse` against every recorded zone. If a zone matches,
     * dispatch a {@see MsgZoneInBounds} carrying the hit zone + the
     * original Msg through `$model->update()` and return the resulting
     * pair `[Model, ?Cmd]`. If nothing matches, dispatch the original
     * Msg verbatim.
     *
     * Mirrors bubblezone's `Manager::AnyInBoundsAndUpdate()` — the
     * idiomatic dispatch helper for routing a click to whichever
     * sub-component owns the hit area without writing an explicit
     * dispatch table.
     *
     * @return array{0:Model,1:?\Closure}
     */
    public function anyInBoundsAndUpdate(Model $model, Msg $mouse): array
    {
        $zone = $this->anyInBounds($mouse);
        // The instanceof is type narrowing, not a behavior guard:
        // anyInBounds() already returns null for non-MouseMsg traffic, so a
        // non-null $zone proves the type — restated here so static analysis
        // accepts the MsgZoneInBounds construction.
        if ($zone !== null && $mouse instanceof MouseMsg) {
            return $model->update(new MsgZoneInBounds($zone, $mouse));
        }
        return $model->update($mouse);
    }
}
