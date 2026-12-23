# sugar-focus

> Formerly published as `sugarcraft/candy-focus` (renamed 2026-10). <!-- @rename-keep -->

A tiny, dependency-free **focus ring** for full-window terminal UIs: an ordered
set of focusable regions with a single focused member and wrap-around
Tab/Shift-Tab traversal.

It is the "which panel has focus" state for a TUI layout. Register each
focusable region (sidebar, content grid, filter bar…), map **Tab** to `next()`
and **Shift-Tab** to `previous()`, and give the region returned by `current()`
an accent border when you render. The ring carries no rendering or key decoding
of its own, so it composes with any sugar-core model without pulling in
dependencies.

## Install

```sh
composer require sugarcraft/sugar-focus
```

## Quick start

```php
use SugarCraft\Focus\FocusRing;

$ring = FocusRing::of('sidebar', 'grid', 'filter'); // 'sidebar' is focused

$ring = $ring->next();        // → 'grid'
$ring = $ring->next();        // → 'filter'
$ring = $ring->next();        // → 'sidebar' (wraps)
$ring = $ring->previous();    // → 'filter' (wraps the other way)
$ring = $ring->focus('grid'); // jump straight to a region

$ring->current();             // 'grid'
$ring->isFocused('grid');     // true
```

When the regions come from a string-backed enum, `FocusRing::ofEnum(Pane::class)`
is the enum-cycle adapter: ids are the case values in declaration order, so it
replaces the `of(...array_map(static fn (Pane $p): string => $p->value, Pane::cases()))`
unpacking (and the `Pane::from`/`tryFrom` id round-trips) at the construction
site. A class that is not a string-backed enum throws.

Wire it into a sugar-core model's `update()`. Which traversal pair you
call depends on who owns the cursor. When the ring owns it — focus lives
in the `FocusRing` and you store the new ring — map Tab/Shift-Tab to the
movers:

```php
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

if ($msg instanceof KeyMsg && $msg->type === KeyType::Tab
    && !$msg->ctrl && !$msg->alt) {
    $ring = $msg->shift ? $this->ring->previous() : $this->ring->next();
    return [$this->withRing($ring), null];
}
```

When your model owns the cursor — it already tracks the focused id and
the ring is just the traversal table — ask the pure queries instead, and
the ring never moves:

```php
if ($msg instanceof KeyMsg && $msg->type === KeyType::Tab
    && !$msg->ctrl && !$msg->alt) {
    $landed = $msg->shift
        ? $this->ring->previousOf($this->paneId)
        : $this->ring->nextOf($this->paneId);
    return [$landed === null ? $this : $this->withPaneId($landed), null];
}
```

`nextOf()` / `previousOf()` are pure queries: the id focus would land on
stepping forward / backward from `$id`, without moving focus. `null`
answers exactly when `$id` is not registered, so the null answer doubles
as the membership test — no `has()` guard, no nullable `current()`
unwrapping. They mirror `next()` / `previous()` including the no-op
shape: an id with nowhere enabled to go answers with itself.

On the wire, **Shift+Tab** arrives as `Tab` with `shift: true` — sugar-core's
`InputReader` decodes `ESC [ Z` (CSI-Z, the literal "Backtab" sequence
terminals send for Shift+Tab) into that shape. The ring leg is gated on
`!$msg->ctrl && !$msg->alt`, so **Ctrl+Tab** and **Ctrl+Shift+Tab** stay free
for other bindings — but that holds only on terminals that *report* modifiers
(kitty keyboard negotiation, or an xterm `modifyOtherKeys`-style decoder).
On legacy/basic terminals Ctrl+Tab is byte-identical to bare Tab: nothing can
separate the two there, and those presses move the ring like a plain Tab would.

…and let each region style itself in `view()`:

```php
$style = $ring->isFocused('sidebar') && $ring->isEnabled('sidebar')
    ? $accentBorder : $plainBorder;
```

The `isEnabled()` conjunct matters: focus can legally park on a disabled
region, so `isFocused()` alone can paint an accent border on a dimmed panel —
`if ($ring->isParked())` names that whole-ring state in one call.
The same parked state must stay inert in key routing: dispatch shortcuts with
`FocusKeymap::actionForRing()` (see *Keymaps per region* below), which checks
the wall for you, rather than hand-feeding `current()` to `actionFor()` and
remembering `isEnabled()` at each call site.

Pair the paint with a non-color cue. An accent border is invisible to users
who cannot distinguish the hue, so `examples/focus-ring.php` prints a text
status row per panel as well — `> FOCUS`, `> parked`, `idle`, `off` — and a
footer naming the focused region (WCAG 1.4.1 *Use of Color*; border
strength itself under 1.4.11 *Non-text Contrast*).

## Behavior

- A **non-empty ring always has exactly one focused region**; an empty ring
  focuses nothing (`current()` is `null`, `index()` is `-1`).
- `register()` appends to the traversal order and focuses the region only when
  the ring was empty; re-registering an existing id is a no-op.
- `unregister()` keeps focus on the same region where possible; removing the
  focused region lands focus on the nearest **enabled** survivor at or after
  the vacated slot — the slot is first clamped to the new end, so removing the
  focused *tail* lands on the new tail rather than wrapping to the head, and
  the wrap reaches the earliest enabled survivor only when every survivor
  ahead of the slot is disabled. With nothing enabled left, focus parks on the
  clamped slot itself; emptying the ring clears focus.
- `next()` / `previous()` wrap around and are no-ops with fewer than two
  **enabled** regions — with one exception: focus parked on a disabled region
  beats the no-op and moves to the nearest enabled survivor in that direction.
- `reorder()` replaces the traversal order in one step: ids are deduped
  (first wins), focus stays on the current region if it survives (otherwise
  focus lands on the first **enabled** survivor — index 0 only when every
  survivor is disabled), new ids are added and missing ids dropped.
- **Immutable** — every mutator returns a new `FocusRing` and leaves the
  receiver untouched, so it slots into the immutable-model architecture.
  No-op calls (registering an existing id, focusing an unknown, disabled or
  already-focused id, traversal with nowhere to go, reordering an empty ring
  to an empty set…) return the *same* instance, so `$new === $old` cheaply
  detects "nothing changed".

### Disabled regions

- `disable()` keeps a region registered but makes `next()` / `previous()` skip
  it; `enable()` puts it back. Both are no-ops for unknown ids or ids already
  in that state.
- Disabling the **focused** region does not move focus — `current()` still
  names it. The following `next()` or `previous()` call moves focus to the
  nearest enabled region in that direction — even a sole enabled survivor.
- `focus()` refuses a disabled id: it is a no-op, just like focusing an
  unknown or already-focused region. Restore order relies on this — focus
  first, then re-apply the disabled flags (see the persistence recipe below).
- Once focus sits on the only enabled region, `next()` / `previous()` are
  no-ops; with every region disabled they are no-ops too.
- **Paint the accent with `isFocused($id) && isEnabled($id)`.** Focus can
  legally park on a disabled region — `disable()` never moves it, and
  `unregister()` lands on the vacated slot when every survivor is disabled —
  so `isFocused()` alone can highlight a dimmed panel. For the ring as a
  whole the same fact is `if ($ring->isParked())`; the per-id pair remains
  the test when painting many regions at once.
- `register()` always adds an enabled region (a re-registered id was
  unregistered first, so it comes back enabled by construction).
  `unregister()` clears the removed id's flag, and `reorder()` keeps flags
  only for ids that survive — so a region dropped while disabled and later
  re-added comes back enabled.
- **Three refusal grammars, never mixed.** Malformed ids at CONSTRUCTION
  (`ofStrict()` duplicates, `restore()` non-string id lists, `ofEnum()`
  non-backed/non-string-backed classes) throw — a
  programmer error named loudly. Steady-state mutations answer their own
  receiver as a silent no-op when there is nothing to move (`focus()` onto a
  disabled id, `next()` with one enabled region). When a caller wants to
  branch, ask: `canFocus()` / `tryFocus()` return the honest false/null for
  every refusal, so "nothing moved" stops being detected by identity
  comparison.

### Iteration, counting and persistence

- `FocusRing` implements `IteratorAggregate`, `Countable` and
  `JsonSerializable`: `foreach ($ring as $id)` walks every registered id
  (disabled ones included) in traversal order, `count($ring)` is the number of
  registered regions, and `json_encode($ring)` produces
  `{"ids":[…],"focused":…,"index":n,"disabled":[…]}`.
- The snapshot's `disabled` list is in traversal order and always holds
  strings, numeric ids such as `"1"` included. `focused` names the id directly
  (drift-proof against reordering) while `index` rides along for readers of
  older snapshots. Restore from a file with `fromJson()`, the inverse of
  `json_encode()`:

```php
$ring = FocusRing::fromJson($json)
    ?? FocusRing::of('sidebar', 'grid', 'filter');  // unreadable file: rebuild defaults
```

  For an **array** payload, `restore()` prefers the `focused` id over the
  positional leg when both are present, and an *unknown* `focused` id lands on
  the first region — the first **enabled** one, or index 0 when every region is
  disabled — the `index` leg is consulted only when the focus leg is
  absent or not a string, and then clamped into the surviving ring rather than
  trusted (a
  legacy session file from before a layout change cannot crash startup). It
  drops `disabled` entries for regions that no longer exist and still loads
  legacy positional-only snapshots — which carry no `disabled` key, so
  everything in them comes back **enabled**. Malformed `ids` throw
  `InvalidArgumentException`; everything else *in the array payload* degrades
  fail-soft. Entry comparison is string-on-string: a hand-edited
  numeric `1` in `disabled` never matches the id `"1"`, so that region comes
  back **enabled** — ids in the list must be JSON strings. Note the parameter
  is typed `array`: a corrupt file
  whose `json_decode()` yields `null` or a string is a caller-side `is_array`
  guard away — restore() itself never sees it. That guard is `fromJson()`:
  decode-rot answers `null`, and the demo's `s`/`r` keys run the round trip
  live on the running ring — the disabled set included, so `r` after `s`
  restores exactly what `x` had parked.

The ring never sanitizes ids for you, and snapshot data is the one input you
do not control: a restored id is whatever the file said. Ids flow to
`current()` verbatim — the demo prints `current()` raw in its footer — so any
id you paint must first pass through your terminal-sanitization layer. The
sugar-core companion has exactly these helpers:
`SugarCraft\Core\Util\Sanitize::untrusted()` for plain output, and
`untrustedForMarkedFrames()` when frames carry sugar-mouse zones. A restored
string holding the U+E000/U+E001 zone sentinels would otherwise forge a mouse
zone at paint time.

## Modals and focus traps

A modal dialog is just more regions, and the trap is the disabled set. The
ring holds every piece of state a trap needs — the saved id and the captured
background are just two host variables:

```php
// Open: capture, wall the background off, add the dialog, focus into it.
$saved = $ring->current();
$background = $ring->enabledIds();
$trap = $ring;
foreach ($background as $id) {
    $trap = $trap->disable($id);                         // the wall
}
$trap = $trap->register('dialog-ok')->focus('dialog-ok');

$trap = $trap->next();                                   // Tab stays in the dialog

// Close: background back, dialog unregistered, focus restored.
$ring = $trap;
foreach ($background as $id) {
    $ring = $ring->enable($id);
}
$ring = $ring->unregister('dialog-ok');
$ring = $saved !== null && $ring->isEnabled($saved)
    ? $ring->focus($saved)
    : $ring->focusFirst();
```

`next()` and `previous()` skip disabled regions and wrap, so once the
background is walled off, Tab is trapped inside the dialog with no extra
machinery. Restore in that order — enable the background *before* focusing
the saved id — because `focus()` refuses a disabled region, and re-enabling
first is what lets the saved panel accept focus again.

`current()` reports `null` when nothing was focused — a dialog opened over an
empty ring must restore via `focusFirst()` (or accept where `unregister()`
landed), never by handing `null` to the `string` parameter of `focus()`.

Mind the edges: a dialog id that is already registered is background, not
dialog — `register()` is a silent no-op on a duplicate and `focus()` then
refuses it behind the wall you just built, so mint dialog ids that cannot
collide; `unregister()` of the *focused* region lands on the nearest enabled
survivor, so bring the background back before removing the dialog when you
want the saved region exactly; and `reorder()` drops the disabled flags of
any id it removes — rebuilding background order through `reorder()`
deliberately clears stale state, re-disable afterwards if the panels were
meant to stay out of traversal.

Runnable end to end: [`examples/modal-trap.php`](https://github.com/sugarcraft/sugar-focus/blob/master/examples/modal-trap.php) — `php examples/modal-trap.php`, `m` opens the dialog and `x` closes it through the whole capture → chained `disable()` → `register()`/`focus()` → chained `enable()` → `unregister()` → restore lifecycle above; with no TTY it draws one frame and exits 0.

### Click to focus

The ring speaks plain ids, and so does the pointer: a sugar-mouse scanner
answers a click with `hit($col, $row)` and the hit zone's `->id` is just a
string. `focusHit()` is the join — hand it `$zone?->id` and focus moves there
through the same wall Tab obeys, so a click can never teleport into a region
traversal skips:

```php
$zone = $scanner->hit($mouse->x, $mouse->y);   // MouseMsg: public readonly int $x/$y (sugar-core/src/Msg/MouseMsg.php)
$ring = $ring->focusHit($zone?->id);   // null (missed every zone) is a no-op
```

This is the dispatch grammar sugar-navstack's `Breadcrumb` already uses for
click-to-act — named zones, host-owned scanner, quiet-null miss — pointed at
focus instead of navigation. Where a modal is up, the painted geometry and
the focus ring read one source: sugar-overlay's `Veil::zoneRects()` /
`lastZoneRect()` publish the exact rects the scan found, so a host draws its
focus highlight from the same rectangles the pointer already resolves
(SO-15). Ids that reached the ring from outside the process (a restored
snapshot, a client-supplied zone name) are untrusted strings — sweep them
the way the persistence recipe above sweeps `restore()`, because a forged
mouse-zone sentinel id would otherwise reach paint.

### Non-visual access

SGR borders are invisible *and* inaudible: an Orca-style reader never sees the
accent paint, so the ring's state must reach the user as text. Announce
`current()` by name whenever it changes — the demo's footer (`● focused: …`)
is that contract in miniature. For a "region k of n" position, pair
`enabledIndex() + 1` with `enabledCount()` instead of the raw
`index()`/`count()` pair: it reflects what Tab can actually reach.
`enabledIndex()` is `null` when focus is parked on a disabled region or the
ring is empty — announce the region name alone in that case, never position
`0`. Seen this way the modal recipe above is not a dialog hack but the
keyboard-accessibility pattern itself: the disabled set *is* the focus order
(WCAG 2.4.3 *Focus Order*), and a ring-driven text marker is how focus stays
perceivable (2.4.7 *Focus Visible*).

## Keymaps per region

The ring decides *where* focus is; `FocusKeymap` decides what a key *does*
there. It is keyed by the same region ids, so routing a key is one call that
takes the ring:

```php
use SugarCraft\Focus\FocusKeymap;

$keys = FocusKeymap::of(...$ring->enabledIds())
    ->bind('editor', 'tab', 'insertTab')
    ->bind('editor', 'ctrl+s', 'save')
    ->bind('preview', 'tab', 'toggleWrap');

$action = $keys->actionForRing($ring, 'tab'); // per-region meaning, gated on the wall
```

`actionForRing()` is the conjunction, not a convenience. It answers `null` when
the ring is empty and when focus is *parked* on a disabled region, so a
shortcut can never fire from a panel traversal deliberately skips. Handing a
region id to `actionFor()` yourself still works for a host that owns the wall,
but it carries two silent failure modes the gated verb closes: `disable()` on
the focused region parks focus there without moving it, and on an empty ring
`current()` is null — cast to a string that is `''`, which names no region and
matches no binding, so every keystroke is swallowed instead of answering that
nothing is reachable. `actionFor()` stays the ungated query: it takes a region
id and knows nothing about rings.

Keys are opaque strings — sugar-input enum names, normalized `ctrl+k`
spellings, literal bytes; the host's vocabulary, never a wire format invented
here. Actions are opaque too: the keymap only *names* what a key means, and
the host dispatches on the returned string.

Mutations demand their target (binding into an unregistered region throws);
queries answer about what is (`actionFor()` reports `null` for both an unknown
region and an unbound key). Like the ring, the map is immutable, and no-ops
return `$this`: re-binding a key to the action it already names, or clearing
an unbound key, costs nothing and moves nothing — so hosts can compare with
`===` to learn whether anything changed.

The modal ritual from above gets its missing half: a dialog is simply a
dialog *region*, its keys laid down with `mergeRegionBindings()` when it opens
(overlaying that region only — background keys were never touched, so closing
needs no undo), while the ring's disabled wall gates where keys may land:

```php
$keys = $keys->mergeRegionBindings('dialog', [
    'esc'   => 'dismissDialog',
    'enter' => 'confirmDialog',
]);
```

`of()`, `addRegion()`/`removeRegion()`, `bind()`/`unbind()`/`replace()`,
`actionFor()`/`actionForRing()`/`isBound()`/`keysFor()`/`bindingsFor()`, and the
`jsonSerialize()`/`restore()`/`fromJson()` snapshot pair are the surface; the
API table below is the full contract.

## API

| Method | Description |
|---|---|
| `FocusRing::new(): self` | An empty ring. |
| `FocusRing::of(string ...$ids): self` | A ring of regions (duplicates dropped), focusing the first. |
| `FocusRing::ofStrict(string ...$ids): self` | Like `of()`, but throws `InvalidArgumentException` on a duplicate id. |
| `FocusRing::ofEnum(class-string<BackedEnum> $caseClass): self` | The enum-cycle adapter: a ring over a string-backed enum's case values in declaration order (ids = case values, first case focused). Throws `InvalidArgumentException` when the class is not a backed enum or its cases are not string-backed. |
| `FocusRing::restore(array $snapshot): self` | Inverse of `jsonSerialize()` — clamps stale indices on legacy positional-only snapshots, unknown `focused` ids land on the first **enabled** region (index 0 only when every region is disabled), drops unknown disabled entries; a legacy positional-only snapshot has no `disabled` key, so every region comes back enabled. Takes a decoded **array** — read JSON strings through `fromJson()` instead. |
| `FocusRing::fromJson(string $json): ?self` | `json_decode` + `restore()` with the guard built in: text that does not parse to an array answers **null** (disk rot — `??` a default ring); parsed-but-structurally-broken ids still **throw** from `restore()` (producer bug, not rot). |
| `register(string $id): self` | Add an enabled region to the end of the order. |
| `unregister(string $id): self` | Remove a region, preserving focus where possible. |
| `reorder(string ...$ids): self` | Replace the traversal order, keeping focus on the current id when it survives. |
| `focus(string $id): self` | Focus a specific registered, **enabled** region (no-op otherwise). |
| `focusHit(?string $id): self` | Click-to-focus verb: hand it the zone id of a pointer hit (a sugar-mouse scanner's `$zone->id`; `null` = the click landed on no zone) and focus moves there through the same disabled wall `next()` obeys. Miss, unregistered, disabled, or already-focused are silent no-ops returning `$this`. |
| `canFocus(string $id): bool` / `tryFocus(string $id): ?self` | The ask-first pair over `focus()`: `canFocus()` is true exactly when `focus()` would move (registered, enabled, not already focused — one bool for all three refusals); `tryFocus()` returns the moved ring or **null** when focus would not move. |
| `next(): self` / `previous(): self` | Tab / Shift-Tab traversal (wrapping, skipping disabled regions). |
| `nextOf(string $id): ?string` / `previousOf(string $id): ?string` | Pure query: the id traversal would land on if focus sat on `$id` (focus not moved; `null` for unregistered ids). |
| `peekNext(): ?string` / `peekPrevious(): ?string` | The ring-level pair: where `next()` / `previous()` would land from the CURRENT focus (focus not moved; `null` on an empty ring; the no-op shape answers the current id, so `peekNext() === current()` means Tab would do nothing). |
| `focusFirst(): self` / `focusLast(): self` | Jump to the first / last **enabled** region (no-op when none is enabled). |
| `disable(string $id): self` / `enable(string $id): self` | Exclude a region from / restore it to traversal. |
| `isEnabled(string $id): bool` | Whether `$id` is registered and not disabled (`false` conflates unregistered with disabled — use `has()` to tell them apart). |
| `enabledIds(): list<string>` / `disabledIds(): list<string>` | Enabled / disabled ids in traversal order. |
| `enabledCount(): int` / `disabledCount(): int` | Enabled / disabled region counts. |
| `current(): ?string` | The focused region id, or `null`. |
| `isFocused(string $id): bool` | Whether `$id` is the focused region (paint with `&& isEnabled($id)`). |
| `has(string $id): bool` | Whether `$id` is registered. |
| `index(): int` | Focused position into **all registered ids**, or `-1` when empty (`enabledIndex()` for the "k of n" enabled ordinal). |
| `enabledIndex(): ?int` | Focused region's 0-based ordinal into `enabledIds()`, or `null` when the ring is empty or focus is parked on a disabled region. |
| `ids(): list<string>` | Registered region ids in traversal order. |
| `count(): int` | Number of registered regions (`Countable`, so `count($ring)` works too). |
| `isEmpty(): bool` | Whether the ring has no regions. |
| `isParked(): bool` | Whether focus currently sits on a **disabled** region (non-empty ring with `enabledIndex()` null) — the paint/key-routing guard for the focused region in one call; parks happen only via `disable()`/`unregister()`/`restore()`. |
| `getIterator(): Traversable<int, string>` | `foreach` support — every registered id in traversal order. |
| `jsonSerialize(): array` | `['ids' => …, 'focused' => …, 'index' => …, 'disabled' => …]` snapshot for `json_encode()`; `restore()` reads it back. |

### Keymap API

| Method | Description |
|---|---|
| `FocusKeymap::new(): self` | An empty map — the seed before `addRegion()` calls. |
| `FocusKeymap::of(string ...$regions): self` | A map with regions but no bindings (the usual join: `of(...$ring->enabledIds())` — see the churn note under this table). Throws on an empty list (`new()` is the honest empty map) or a repeated name. |
| `FocusKeymap::restore(array $snapshot): self` | Inverse of `jsonSerialize()`; every listed region gets a (possibly empty) table, `bindings` optional. Malformed shapes throw a fixed-sentence core that then *names* the offending region or key, quoted and clipped by the library's sanitizer — escaped, never raw, so a hostile name cannot forge terminal output through an error the host prints verbatim. |
| `FocusKeymap::fromJson(string $json): ?self` | Parse-or-null wrapper over `restore()`: unparseable text answers **null** (disk rot); well-formed-but-corrupt still **throws** (producer bug, not rot). |
| `addRegion(string ...$regions): self` | Register regions (empty or repeated names throw). Bindings live under them, so they come first. |
| `removeRegion(string ...$regions): self` | Forget regions and everything bound under them (unknown names throw). |
| `bind(string $region, string $key, string $action): self` | Bind a key within one registered region. Re-binding the same action returns `$this` (identity no-op). |
| `unbind(string $region, string $key): self` | Drop one binding; an unbound key is an identity no-op, an unknown region throws. |
| `replace(string $region, array $bindings): self` | Wholesale swap of one region's table (locale rebinds, external stores). |
| `mergeRegionBindings(string $region, array $additional): self` | Overlay one region's table — the modal ritual's key half: dialog keys land on the dialog region, background regions untouched. |
| `actionFor(string $region, string $key): ?string` | The routing answer: the bound action, or `null` for an unknown region or unbound key. Queries report, they do not blame. |
| `actionForRing(FocusRing $ring, string $key): ?string` | The gated join: the action bound to `$key` in the region the ring currently holds, or **null** when the ring is empty or focus is parked on a disabled region. Delegates to `actionFor()` otherwise, so an unbound key answers null the same way. |
| `isBound(string $region, string $key): bool` | Whether a key names an action in a region. |
| `keysFor(string $region): list<string>` | The region's keys in binding order (digit-string names come back as strings; the array-key coercion runs identically on lookup). |
| `bindingsFor(string $region): array<string, string>` | The region's whole table, key names cast to strings. |
| `regions(): list<string>` / `hasRegion(string $region): bool` / `regionSet(): array<string, true>` | Registration reads; `regions()` preserves registration order. |
| `totalBindings(): int` | Every binding across every region (the modal count a key-hint painter checks). |
| `count(): int` / `isEmpty(): bool` | Region count (`Countable`) and the empty check. |
| `jsonSerialize(): array` | `['regions' => …, 'bindings' => …]` snapshot for `json_encode()`; `restore()` reads it back. |

The `of(...$ring->enabledIds())` join reads the ring once, at build time, and
that is its churn story: the map's regions follow the enabled set *as it stood
then*. A region disabled afterwards keeps its bindings — the map is a query
surface, not a second wall, and `actionForRing()` is what gates — while a
region enabled afterwards is unknown to the map until the host rebuilds it. The
sharper edge is a `register()` after the join: the new id is not a registered
region in the map, so `bind()` on it is refused with "The region is not registered in this keymap." `addRegion($id)`
first, then `bind()`. Rebuilding the whole map through `of()` is the wrong cure
for that, because it discards every binding laid down by hand in between;
`addRegion()` is additive and keeps them.

Note the deliberate asymmetry between the two `of()` factories: `FocusRing::of()` de-duplicates first-wins and never throws, because a repeated id in a traversal list carries no second meaning, whereas `FocusKeymap::of()` throws on a repeated name, because region names are the map's unique registration namespace and a clash there is a producer bug the host should hear about.

## License

MIT © Joe Huss

## Credits & inspiration

The focus ring is an **original SugarCraft design — no 1:1 Go counterpart**.
It plays the role that charmbracelet/bubbles' focus handling plays in its
stack, but as a standalone, dependency-free ring, so the attribution above is
by analogy only (the Go side; the repo consumers below are real users, not
analogies).

Used by: sugar-dashboard's `Layout\FocusManager` (imports
`SugarCraft\Focus\FocusRing`) and candy-code's `Tui\Pane` tab cycle — the ring
is the shared keyboard-focus primitive under both TUIs. The companion
`FocusKeymap` routes keys through whatever region the ring currently holds —
same ids key both surfaces, and neither invents a meaning for the other's.

Runnable example: [`examples/focus-ring.php`](https://github.com/sugarcraft/sugar-focus/blob/master/examples/focus-ring.php) — run it with `php examples/focus-ring.php`; with no TTY it draws one frame and exits 0. The shipped demo lays out for roughly 70 columns or wider; narrower terminals wrap the panel rows, and the full repaint means the next keystroke self-heals the frame.

*Demo note (2026-11-13): a looping terminal capture — it clears and repaints
the frame each loop, so it may flicker on some displays.*

<img loading="lazy" src="https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-focus/.vhs/focus-ring.gif" alt="sugar-focus demo">
