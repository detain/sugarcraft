# SugarMouse

> Formerly published as `sugarcraft/candy-mouse` (renamed 2026-10); the former
> `candy-zone` package was absorbed into this one (2026-10). <!-- @rename-keep -->

[![codecov](https://codecov.io/gh/sugarcraft/sugar-mouse/branch/master/graph/badge.svg?flag=sugar-mouse)](https://codecov.io/gh/sugarcraft/sugar-mouse)

Mouse zones for terminal apps — wrap rendered chunks with sentinel-tagged
zone markers, scan the frame to discover each zone's bounding box, then ask which
zone a mouse event landed in. One package, two layers:

- **Primitive layer (`SugarCraft\Mouse`)** — self-contained Mark/Scan/Get
  hit-testing, `Scanner`, `ZoneClickTracker` press/release dedup, and the
  `Selection` / `SelectionRange` text-selection machine. The three verbs
  name three collaborators: `Mark` emits the sentinel tags, `Scan` decodes
  them, and `get()` answers "where is this id"; `hit()` answers "which zone
  is under this cell". Scanning is normally driven through `Scanner`.
  No Manager wiring needed; each consumer owns its own `Scanner` instance.
- **Zones `Manager` layer (`SugarCraft\Mouse\Zones`)** — the app-facing
  bubblezone surface: a `Zones\Manager` that owns a zone registry, the
  package-level `Zones` facade, and the hover / drag / multi-click trackers.
  The `Manager` layer delegates marker encoding and geometry to the
  primitive layer **in this same package** — the wire format lives in
  exactly one place.

```
composer require sugarcraft/sugar-mouse
```

Requires PHP `^8.3`; the only package dependency is `sugarcraft/sugar-core`
(escape-sequence constants, `Sanitize`, `Width`, and the core `MouseMsg` /
`MouseWheelMsg` wire types the Zones layer consumes).

**`ext-intl` is a hard prerequisite for any host whose frames place zones
next to emoji, flags or other non-BMP clusters.** Composer lists the
extension under `suggest` only because ASCII-only and Latin-accented frames
measure identically with or without it; it is not permission to provision an
emoji-bearing app without the extension. Without `ext-intl` every cluster's
cell width is summed per code point, so a zone after a ZWJ family emoji
registers four columns right of where it paints and every hit in that run
mis-resolves, silently. Install `php8.3-intl` (or `docker-php-ext-install
intl`) on such hosts. The measured divergences are spelled out under **Scan
rules**.

## Quickstart

```php
<?php

require 'vendor/autoload.php';

use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\MouseEvent;
use SugarCraft\Mouse\Scanner;
use SugarCraft\Mouse\ZoneClickTracker;

// 1. Wrap interactive content with sentinel-tagged zone markers.
$rendered = Mark::zone('btn-ok', '  OK  ')
              . Mark::zone('btn-cancel', 'Cancel');

// 2. Scan after rendering to populate the zone registry.
$scanner = Scanner::new()->scan($rendered);

// 3. Reverse-lookup on mouse events ('  OK  ' spans cols 1-6 on row 1).
$zone = $scanner->hit(4, 1); // Zone 'btn-ok'

// 4. A click fires only when the release's fresh re-hit agrees with the
//    press zone on id and box — resolve each event against the frame it
//    arrived in; never reuse the press-side zone for the release.
$tracker = ZoneClickTracker::new();
$tracker->track(MouseEvent::press(4, 1), $scanner->hit(4, 1));
$click = $tracker->track(MouseEvent::release(4, 1), $scanner->hit(4, 1));
if ($click !== null) {
    echo "Clicked zone: " . $click->zone->id . "\n"; // btn-ok
}
```

## Key classes

Every class that takes constructor arguments exposes the canonical
`::new()` factory (same signature; the constructor stays public for BC —
the house convention from AGENTS.md). The tabled
`Grapheme`, `Selection`, `SelectionRange`, `ZoneGrid`, `ZoneId` and
`ZoneRouter` are the exception: their constructors are private, so their
factories are the only door.

| Class | Role |
|---|---|
| `Mark` | Emits the private-use sentinel tags around content; helpers sweep untrusted labels and render hostile ids safely (member details in the census below) |
| `Scan` | Stateless, reentrant decoder behind `Scanner` — the static `Scan::parse($rendered, $width)` returns `id => Zone`; `Scan::strip($rendered)` is the public static byte-wise marker remover |
| `Scanner` | Parse sentinels; `get(id)` / `zone(ZoneId)` and `hit(col, row)` / `hitAll(col, row)` lookups |
| `ZoneGrid` | The bucket-grid index and the package's one hit rule (smallest covering area wins, ties to the first registered), shared by `Scanner` and `Zones\Manager` |
| `ZoneId` | Typed zone id — namespace plus key, wire spelling `namespace:key` — so consumers stop parsing string prefixes |
| `ZoneRouter` | Immutable dispatch table from typed ids (exact id, or whole namespace) to handlers; `routeMouse()` hit-tests and routes in one call |
| `LineWidthCache` | Widths of unchanged inert lines, so a re-scan only re-measures the lines that changed (`Scanner` and `Manager` each own one) |
| `Grapheme` | One grapheme cluster per step: ext-intl when loaded, PCRE `\X` otherwise |
| `Zone` | Readonly bounding box (start/end col/row) with `width()` / `height()` and `inBounds(MouseEvent)` |
| `ZoneClickTracker` | Press+Release dedup per button |
| `MouseEvent` | Immutable event (x, y, button, action enum) |
| `PrimitiveAction` | `Press` / `Release` / `Drag` / `Scroll` enum; also carries the X10 button consts `BUTTON_LEFT/MIDDLE/RIGHT` and the wheel pair `BUTTON_WHEEL_UP/BUTTON_WHEEL_DOWN` (legacy of the primitive's numeric-button vocabulary). Renamed from `MouseAction` on 2026-12-17 so it no longer echoes `SugarCraft\Core\MouseAction`; the old name stays loadable as a dated deprecated alias |
| `Selection` | Press → drag → release text-selection state machine over a selectable region |
| `SelectionRange` | Normalized, inclusive stream range a selection covers; `extract()` copies its text out of a frame and `highlight()` repaints the covered cells |
| `Sentinel` | The two framing codepoints (`U+E000` open / `U+E001` close), anchored to sugar-core |
| `ClickResult` | The agreed press+release pair `ZoneClickTracker::track()` returns on a confirmed click |
| `Lang` | Refusal-message lookup for this package's catalog (`lang/`, seven bare keys under Lang namespace `mouse`; the `sugar-mouse:` label rides inside each message) |
| `Zones\MsgZoneInBounds` | Zone-bound Msg emitted by `Manager::anyInBoundsAndUpdate()` into a Model's `update()` — the only Zones-layer message that lives outside the `Msg\` namespace |

### Primitive API (member census)

| Class | Member | When to use it |
|---|---|---|
| all classes | `::new(...)` | House factory with the constructor's exact signature (`Zone`, `MouseEvent`, `ClickResult`, `ZoneClickTracker`, `Zones\*` trackers, `Zones\Zone`, `MsgZoneInBounds`, every `Msg\*`) — the constructor remains public for BC |
| `Mark` | `new()` / `disabled()` | Marking-enabled / marking-off instance |
| `Mark` | `zone(id, content)` | Static one-shot wrap through an always-enabled marker |
| `Mark` | `wrap(id, content)` | Encode one zone on an instance (honors its enabled flag) |
| `Mark` | `withEnabled(bool)` | Fork with the emit flag flipped (bytes still validated) |
| `Mark` | `isValidId(id)` | The id grammar predicate shared by encoder and decoder |
| `Mark` | `stripZoneSentinels(text)` | Sweep foreign sentinel framing bytes off labels you did not render — formerly spelled `untrusted()`, which remains as a deprecated alias |
| `Mark` | `escapeForMessage(id)` | Render a hostile id safely inside an error message |
| `Scan` | `parse(rendered, ?width, ?cache)` | Static decode: `id => Zone` bounding boxes (width clamps, zero-paint rects drop); an optional `LineWidthCache` skips re-measuring unchanged inert lines, same result |
| `Scan` | `strip(rendered)` | Byte-wise tag removal — same rule `parse()` decodes, so bounds and bytes stay in lock-step |
| `Scanner` | `new()` | House factory for the registry-backed reverse-lookup |
| `Scanner` | `scan(frame, ?width)` | Record the frame's zones (replaces previously recorded ids) |
| `Scanner` | `get(id)` | One zone by id |
| `Scanner` | `hit(col, row)` | Smallest zone under a cell, ties to the first registered (col-first!) — the same rule as `Manager::zoneAt()` |
| `Scanner` | `hitAll(col, row)` | Every zone under a cell, innermost first |
| `Scanner` | `zone(ZoneId)` | One zone by typed id |
| `Scanner` | `lineWidths()` | The `LineWidthCache` the scanner carries between scans |
| `Scanner` | `all()` | Every zone the latest `scan()` recorded — the registry holds exactly that frame (the `Manager` registry merges instead) |
| `Scanner` | `idsStartingWith(prefix)` | The reading side of the prefix vocabulary (`newPrefix()` stamps, this selects) |
| `Scanner` | `prefixed(prefix)` | @deprecated alias of `idsStartingWith()`; kept for live external callers |
| `Scanner` | `clear()` | Empty the registry |
| `Zone` | `inBounds(event)` | Cell containment for a `MouseEvent` |
| `Zone` | `pos(event)` | `[col, row]` offset from the zone's top-left, 0-based, negative outside |
| `Zone` | `width()` / `height()` | Cell extents |
| `Zone` | `isZero()` | Degenerate zone (no cell painted) — scans drop these |
| `MouseEvent` | `press/release/drag/scroll(col, row, button)` | Statics for the four actions |
| `ZoneClickTracker` | `track(event, ?zone)` | Press arms, release confirms — `?ClickResult` |
| `ZoneClickTracker` | `observeRelease(event, ?zone)` | Non-consuming agreement predicate (see [Event vocabularies](#event-vocabularies)) |
| `ZoneClickTracker` | `setPressZone(zone, button)` | @deprecated order-coupled vestige of the two-call setter flow; prefer `track()`'s zone argument |
| `Selection` | `new(rowFrom, ..., colTo)` | Private ctor, static factory (row-first!) |
| `Selection` | `begin(row, col)` / `dragTo(row, col)` | Press anchors; move extends (row-first!) |
| `Selection` | `beginEvent(event, shiftExtend)` / `dragToEvent(event, shiftExtend)` | MouseMsg-shaped doors onto the same two steps (transpose col-first internally) |
| `Selection` | `clear()` | End the gesture (anchor and head released) |
| `Selection` | `range()` | The covered `SelectionRange` while active, else null |
| `Selection` | `active()` | A gesture holds an anchor (press until `clear()`) |
| `Selection` | `dragging()` | Head left the anchor — geometric truth; a there-and-back sweep un-drags. Apps wanting a latched flag past a click tolerance latch their own (candy-code's adapter does) |
| `SelectionRange` | `new(rowA, colA, rowB, colB, ?edgeFrom, ?edgeTo)` | Normalize the pair; edges may widen, never cross (see Edge cells); 0/negative cells throw `selection.off_terminal` naming the parameter |
| `SelectionRange` | `spanOnRow(row)` | `[from, to]` cells cut on this row's own start/end, or null outside the range |
| `SelectionRange` | `cellContains(row, col)` | Is this cell selected |
| `SelectionRange` | `cells()` | Generator over every selected `[row, col]` in reading order |
| `SelectionRange` | `extract(lines)` | The copied text out of a painted frame (row R is `lines[R - 1]`) |
| `SelectionRange` | `highlight(lines, ?paint)` | The frame with the covered cells repainted from plain text — styled content arrives unstyled under the band (reverse video by default; pass `$paint` to choose the band's colors, see Text selection) |
| `ZoneGrid` | `of(zones)` / `smallestAt(col, row)` / `allAt(col, row)` / `count()` | Build the index; the owning zone; the innermost-first stack |
| `ZoneId` | `of(namespace, key)` / `parse(wire)` | Build (throws on bad material) / read back (null when not a typed id) |
| `ZoneId` | `wire()` / `intKey()` / `inNamespace(ns)` / `equals(id)` / `mark(content)` | Wire spelling; strict integer key (null for `07`, `7a`, overflow); namespace equality; markup |
| `ZoneRouter` | `new()` / `on(ZoneId, handler)` / `onNamespace(ns, handler)` | Immutable registration; an exact route beats a namespace route; namespaces match by equality, never by prefix |
| `ZoneRouter` | `route(id, ...args)` / `handles(id)` / `routeMouse(event, scanner\|manager)` | Dispatch `(ZoneId, ...args)`; is anything routed; hit-test then dispatch `(ZoneId, event, zone)` |
| `LineWidthCache` | `new()` / `lookup()` / `store()` / `beginFrame()` / `hits()` / `misses()` / `size()` / `clear()` | Two-generation width cache (`parse()` calls `beginFrame()` itself) |
| `Grapheme` | `next(s, i)` / `nextWithoutIntl(s, i)` | The cluster at byte `i`; the no-intl fallback, public so it can be checked against ICU |

### Choosing your tracker idiom

Two state idioms share this package, split by layer:

| Layer | Classes | Contract |
|---|---|---|
| Primitive | `Selection`, `ZoneClickTracker`, `Scanner` | Mutates in place; `begin()` / `dragTo()` / `track()` update the receiver and return a plain value (`bool` / `?ClickResult` / chainable `$this`) |
| Zones trackers | `DragTracker`, `ZoneHoverTracker`, `MultiClickTracker` | Fork-returning; `update()` yields a `[tracker, ?Msg]` pair and the caller rebinds the returned tracker after every event |

The split is deliberate: a live gesture is sequential state, and the
primitive machines are ports of in-place codebases. But the ecosystem
cost is real. candy-code hand-wrote an immutable adapter over
`Selection` (its `Tui\TextSelection` works on a clone per step) and
declined the Zones `DragTracker` in favor of its own
`PaneDragController`. Pick one idiom per UI and bridge at the
boundary. Converging the primitives onto fork-returning is a
family-wide BC break — an open owner decision.

`Selection` / `SelectionRange` were ported from candy-code's
`Tui\TextSelection`, and candy-code now runs on them: `Tui\TextSelection` is
an immutable adapter over a cloned `Selection` machine, reads its geometry and
copied text through `SelectionRange`, and speaks the same 1-based cells end to
end. The highlight repaint now lives here too (`SelectionRange::highlight()`,
style injected as a closure so this lib needs no sugar-style); candy-code's own
copy moves onto it in a later step. What the adapter keeps locally is what
this lib leaves to the app — a drift-latched dragging flag and the
release/copy record.

The `Zones` layer (`Manager`, `Zones`, `Zone` adapter, `ZoneHoverTracker`,
`DragTracker`, `MultiClickTracker`) is documented in its own section below.

## Sentinel design & trust boundary

Zone markers are two three-byte Unicode **private-use** codepoints:
U+E000 (open) and U+E001 (close), anchored to sugar-core's
`Sanitize::ZONE_SENTINEL_OPEN` / `::ZONE_SENTINEL_CLOSE` so a sanitizer sweep
and the markup it defends against can never drift apart.

**What they defend against.** Ordinary ASCII UI text cannot carry these
bytes, and well-behaved renderers never emit them inside escape payloads, so
normal rendering cannot fabricate a zone boundary. That is a policy of honest
output, not a property of the wire grammar. Escape payloads are arbitrary
bytes: the decoder walks OSC/CSI runs as opaque pass-through, so a forged tag
buried inside one is inert. But an unterminated CSI/OSC run swallows the rest
of its frame — including *legitimate* markers — by design, so hostile input
can still disturb recorded geometry. Sweeping untrusted bytes before
composition is therefore the consumer-side duty spelled out under **The
consumer's duty** below (`Mark::stripZoneSentinels()` /
`Sanitize::untrustedForMarkedFrames()`). But the PUA is not empty space: pasted foreign frames,
image-overlay payloads and Nerd Font / powerline glyph runs all live in the
private-use area. Content that already contains `U+E000 <id> U+E001` is
structurally indistinguishable from a marker this lib emitted — the sentinels
*delimit* our markup, they authenticate nothing.

**The defenses in this lib:**

- **Id charset.** `Mark::isValidId()` accepts only
  `\A[A-Za-z0-9._:-]+\z`, matched byte-wise (no `/u`) and anchored with
  `\A…\z`, not `^…$` (a trailing newline slips past `$`). An id can never
  smuggle a sentinel, control, escape or non-ASCII byte into the stream.
- **The lone-sentinel rule.** A `U+E000` that does not begin a valid tag
  costs its own three bytes when scanning (an unterminated-open run at
  end-of-string loses the same three and keeps any id-shaped text after
  it); everything else is measured as visible text. The rule protects zone
  **identity**: foreign bytes cannot swallow a span and re-rectangle the
  frame. But it is NOT width-neutral. Other private-use codepoints
  (`U+E002+` image-overlay markers, Nerd Font glyphs) count as one visible
  cell each. A host that masks them for its own width math must measure
  against what actually reaches the terminal, or every such glyph drifts
  the recorded geometry one cell. That masking is a consumer-side duty
  like the sweep below (candy-code's `maskImageMarkers` is the precedent).
- **Bounded work.** `Mark::MAX_ID_BYTES` (256) is checked before any
  substring is materialized, so an attacker-controlled span between a stray
  `U+E000` and a distant `U+E001` is rejected in O(1).
  `Mark::MAX_CONTENT_BYTES` (1 MiB) caps what `Mark` will emit around a
  chunk. Both caps bound the EMIT side. Parsing has no cap of its own: feed
  `Scan::parse()` only frames you expect to be terminal-sized. A hostile
  multi-megabyte blob is untrusted input like anything else you pass in. The
  parse-side cost profile — and what each malformed shape degrades to — is
  tabulated in the `Scan` class docblock rather than repeated here.

**The consumer's duty.** Anything pasted or otherwise untrusted must be
swept *before* it is composed into a marked frame. This package re-exports
the surgical sweep as `Mark::stripZoneSentinels()`, which **is** sugar-core's
`Sanitize::stripZoneSentinels()` — a `str_replace` of the two sentinel
codepoints and nothing else. `Sanitize::untrustedForMarkedFrames()` is a
larger, composed operation instead: it runs the ANSI/C0 sweep of
`Sanitize::untrusted()` first, then the sentinel sweep
(`stripZoneSentinels(untrusted($s))`). That composed policy is what
candy-code's renderer runs on its input path. Mind the
difference: `Mark::stripZoneSentinels()` strips *sentinels only*, while
`Sanitize::untrusted()` strips *ANSI* — different sweeps (the Mark door was
formerly spelled `untrusted()`; the near-miss name is why it was renamed, and
the alias stays until a gated BC decision retires it). Any other host of marked frames owns the same responsibility —
the fleet-wide write-up is `docs/TRUST-BOUNDARY.md` in the sugarcraft
monorepo. The reservation is fleet-wide: by construction, image-overlay
markers were moved to U+E002+, so they can never collide **as tags** with
this arena. They remain ordinary visible cells to the scanner; see the
lone-sentinel rule above.

Scanning *reads* the sentinels from the rendered string to compute zone
bounding boxes; it never modifies the string. Stripping the sentinels from
the bytes actually written to the terminal is the consumer's job (e.g.
candy-code's renderer scans, then strips; `Manager::scan()` returns the
stripped, display-ready frame).

## Coordinate order

Nearly everything is **(col, row)** — `Scanner::hit($col, $row)`,
`Manager::zoneAt($col, $row)`, `Zone::pos()` returning `[col, row]`, and
`MouseMsg`'s own `$x`/`$y`. Two islands are row-first by design, because a
text selection is addressed like a file:

| API | Order |
|---|---|
| `Selection::new($rowFrom, $rowTo, $colFrom, $colTo)`, `begin($row, $col)`, `dragTo($row, $col)` | row, col |
| `SelectionRange::new($rowA, $colA, $rowB, $colB)`, `extract()` indexing `$lines[$row - 1]` | row, col |

`SelectionRange`'s promoted fields are named (`startRow`, `startCol`, …),
so construction from a `range()` result is unambiguous. And every cell is
1-based. A 0 (or negative) row/col is refused loudly at construction with
`selection.off_terminal`; its message names the offending parameter
("got 0 for parameter colA — clamp or rebase the pointer before building
a range").

The transposition trap: both orders are bare `int, int`, so a transposed
call compiles, passes every guard, and silently resolves the wrong cell —
a hit turns into a miss, or the wrong zone — and `selection.off_terminal`
catches only the transpositions that fall off the terminal. Every public
coordinate `@param` now states its order literally; when you hold a mouse
event, route it through `Selection::beginEvent()` / `dragToEvent()`, which
own the single (col, row) → (row, col) transpose, instead of hand-rolling
one at the call site.

## Text selection

`Selection` turns a press → drag → release gesture into a
`SelectionRange`; the range then answers two questions about a painted
frame. `extract()` copies the covered text out of it, and `highlight()`
repaints the covered cells so the drag is visible while it is held.

`highlight()` repaints the run from its **plain** text. That is what makes
the band read the same over every color the frame uses — and it is a
flattening: **styled content arrives unstyled under the band.** A red word
selected under the default paint shows as reverse video over the terminal's
defaults, not red-on-black. Only the covered cells lose their styling; the
head and the tail splice keep theirs.

The opt-out is the `$paint` closure, and it is the only lever: it receives
the run *after* the strip, so it cannot recover the frame's per-cell colors
— it supplies the pair the band shows instead. Pin an explicit fg/bg beside
the reverse to keep the reverse-video look with your own colors:

```php
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Mouse\SelectionRange;

// Light grey on dark grey, reversed. SGR 39/49 hand the defaults back and
// 27 un-reverses, so the reset() seams highlight() adds at each band edge
// still land clean.
$paint = static fn (string $run): string =>
    Ansi::sgr(38, 5, 231, 48, 5, 238, 7) . $run . Ansi::sgr(27, 39, 49);

$frame = ["\e[31merror: disk full\e[0m"];
[$band] = SelectionRange::new(1, 1, 1, 5)->highlight($frame, $paint);
// "\e[0m\e[38;5;231;48;5;238;7merror\e[27;39;49m\e[0m\e[31m: disk full\e[0m"
//  The band is reversed on the pinned pair; the tail keeps its own red.

[$default] = SelectionRange::new(1, 1, 1, 5)->highlight($frame);
// "\e[0m\e[7merror\e[27m\e[0m\e[31m: disk full\e[0m"
//  The default band is plain text under SGR 7: the red is gone under it.
```

Passing a sugar-style renderer is the same lever with the theme's own pair —
`$style->render(...)` as a first-class callable, e.g.
`Style::new()->reverse()` for the default look, or
`Style::new()->foreground($fg)->background($bg)` to pick the band's colors.

## Accessibility

Zone tags are private-use-area codepoints: screen readers announce them as
dotted-circle placeholder glyphs or "unknown character" noise, and the mouse
trackers (hover, drag, multi-click) are pointer-only affordances. Ship a
keyboard path for every zone-driven action. Print only the stripped
frame. At the `Zones\Manager` layer, `scan()` returns it display-ready;
at the primitive layer, the standalone tag remover is `Scan::strip()`
(`Scanner` never modifies the string — stripping what you print is the
consumer's job). Never `echo` marked bytes. Follow the mode-lifecycle rules under
[Mouse-tracking modes](#mouse-tracking-modes) so assistive terminals are
not flooded by leaked `?1003` motion reporting.

Concrete parity rules:

- Tab / Shift+Tab (or the arrow keys) move focus across the actionable
  zones in reading order, and Enter fires the focused one — every zone
  action needs this route, not just the click.
- A hover affordance (tooltip, highlight, data-fetch-on-hover) needs a
  focus-revealed twin: show on keyboard focus what `ZoneEnterMsg` shows on
  pointer entry, hide on blur.
- Drag needs a no-motion fallback — a select-then-choose-destination
  keyboard flow — since terminals without `1002`/`1003` report no
  cross-boundary moves at all.
- Never gate a command on tracker state alone (hover zone, `MultiClickTracker`
  streak): the keyboard path must reach the same command without pointer
  history.
- A multi-click affordance (`MultiClickTracker` streaks) is a timed pointer
  gesture — build a keyboard or single-action twin for the same command,
  and consider surfacing `MultiClickTracker`'s `clickIntervalMs` as an
  app-exposed setting: the 500 ms default is a pointer-timing tolerance,
  and users with tremor or reduced dexterity may need it wider (cf. WCAG
  guidance on user-controlled timing).

## Scan rules

The static `Scan::parse()` — what `Scanner::new()->scan()` calls — decodes
exactly the grammar `Mark` encodes: a tag
is `U+E000 [/] <id> U+E001` with an id `Mark::isValidId()` accepts, and every
byte of a tag is zero-width. Anything else is measured as text, so a stray
sentinel cannot re-rectangle the zones after it (see the identity-vs-width
caveat above). The static `Scan::strip()` removes exactly the well-formed
tags — the public half of the parse/strip pair:

| Input to `parse()` | Result |
|---|---|
| Duplicate id in one render | throws `InvalidArgumentException` |
| Orphan close / unclosed open | tag skipped, no zone (a frame clipped to the viewport legitimately cuts one end off a zone) |
| Zone whose content paints no cell (`''`, `"\n"`, SGR only) | no zone — there is no cell to hit, so it cannot steal a neighbor's clicks |
| Zone whose clamped rect paints no cell (opens past `?width`, or width < 1) | dropped too — never collapsed to an edge sliver claiming the viewport's last column |
| Empty-id tag (`U+E000 U+E001`) | zero-width, inert |
| Lone sentinel, or an id with spaces/escapes/non-ASCII/over `Mark::MAX_ID_BYTES` | only the 3 sentinel bytes are skipped; the following bytes count as visible text |

**`ext-intl` is a hard prerequisite on hosts that scan emoji, never an
optional nicety.** The rows above record geometry in cells, and cell counts
come from sugar-core's `Width::string()`, which without the extension sums
each cluster's width per code point: a ZWJ family emoji counts 6 cells where
the terminal paints 2, so every zone to its right registers four columns off
the frame the user sees and every downstream hit mis-resolves — silently,
with no runtime signal. Any app whose scannable frames carry emoji,
regional-indicator flags or other non-BMP clusters must provision the
extension (`apt install php8.3-intl`; `docker-php-ext-install intl` in
containers) rather than run on the fallback. The measured divergence census
follows below.

Line endings: `\n` and `\r\n` both start a new row. A lone `\r` returns to
column 1 on the same row, as a terminal does. A zone that paints again
after a lone `\r` widens its bounding box to start at column 1. A zone
that opened mid-row but painted nothing before the `\r` (a progress-bar
redraw) covers only the cells it painted after the `\r`. The same holds
for a leading `\n`: a zone that painted nothing before the newline starts
on the first row it paints, at column 1, whatever column it opened on —
`'123456789' . zone("\nabc")` and a bare `zone("\nabc")` opened at column
1 are both cols 1-3 of row 2.
The re-anchor departs from bubblezone, which keeps the open position. A
bubblezone zone opened past its content's last column reports an inverted
rectangle no click ever matches. A bubblezone zone opened short of it
(`'12' . zone("\nabcdef")`) claims unpainted cols 3-6 of row 1 while
missing the painted cols 1-2 of row 2. A bubblezone zone opened at
column 1 gets a box that also spans unpainted row 1.

**Grapheme clustering follows the host's Unicode tables.** Cell columns
advance one grapheme cluster at a time, so how a cluster *ends* decides where
zones land. With `ext-intl` the split follows the bundled ICU's UAX #29
rules; without it (or when `grapheme_extract()` returns `''` mid-sequence)
`Grapheme` asks PCRE's extended grapheme cluster matcher (`\X`, always
compiled into PHP) over a window of whole code points, so ZWJ emoji
families, regional-indicator flags and an accent on a Latin base still
come back as ONE cluster. That fixes only the cluster *boundary*: each
cluster's cell width comes from sugar-core's `Width::string()`, which without
`ext-intl` splits per code point and sums the parts. Measured on PHP 8.3.37
(ICU 74.2 versus `disable_functions=grapheme_extract`), a ZWJ family
(U+1F468 U+200D U+1F469 U+200D U+1F467) is 2 cells with `ext-intl` and 6
without, a skin-tone emoji (U+1F44D U+1F3FD) 2 and 4, क्ष (below) 1 and 2,
U+0600 U+1F468 1 and 3, and U+0600 U+4E00 1 and 3; a flag pair (2) and
`e` + U+0301 (1) measure the same on both. So a zone after a family emoji
lands four columns further right on a host without `ext-intl`. That gap is
sugar-core's per-code-point width fallback, not `Grapheme`, and it adds to
the boundary splits below. The window starts at 32 code points and doubles while
the cluster fills it, up to 4096; only a cluster longer than that (a
pathological combining run) is cut there, where ICU would take it whole. Only bytes that are not valid UTF-8 fall back to one
lead-byte-sized unit. `\X` approximates UAX #29 rather than implementing it:
measured on PCRE2 10.42 against ICU 74, it splits an Indic conjunct such as
क्ष (U+0915 U+094D U+0937) into two clusters, so a zone after it lands one
column further right without `ext-intl`; it splits a regional indicator
from a combining mark after it (same cell count); and it splits a Prepend
code point from an Extended_Pictographic code point (an emoji, narrow or
wide) after it — U+0600 U+1F468 or U+0600 U+2764, which ICU keeps as one
cluster (GB9b) — so the pair measures one cell plus the emoji's own width
instead of one, and a zone after it lands that many columns further right
(two after U+1F468, one after U+2764). The trigger is the
Extended_Pictographic property, not display width: a Prepend before a CJK
ideograph, an Indic or Latin letter, or a regional indicator stays one
cluster on both paths (its width can still differ, as measured above for
U+4E00). ICU and PCRE also track
their own Unicode versions, so a code point newer than one of them can
cluster differently host to host. Layouts whose zones must land on the same
column on every host, including Indic text and brand-new emoji, require
`ext-intl` as a hard prerequisite — the statement above the line-ending
rules is the install policy. Runs of printable ASCII are taken
in one step (no ASCII code point is Prepend, so ASCII joins only a non-ASCII
neighbor), with the run's last byte left to the cluster path when a combining
mark follows it; ASCII after a Prepend code point such as U+0600 stays in that
Prepend's cluster on both paths (UAX #29 GB9b); an Extended_Pictographic
code point after one does not (the U+0600 U+1F468 / U+2764 split above).

**Re-scans re-measure only changed lines.** Pass a `LineWidthCache` to
`Scan::parse()` (`Scanner` and `Zones\Manager` each carry one) and every
*inert* line — no zone markup, no lone `\r`, no DCS/SOS/PM/APC string — has
its width cached by content. A transcript that appends at the bottom then pays
the per-cluster walk only for the new lines; the result is identical with or
without the cache. The cache keeps two generations (this frame's lines and the
last frame's), so its memory stays bounded to about two frames.

## Multi-row zones

A zone spanning multiple rows (e.g. `"line1\nline2"`) is stored as the
**smallest axis-aligned bounding box** that contains all cells it painted.
Consequences worth knowing before you mark reflowed or indented text:

- The box is a union rectangle: an interior cell that was never part of the
  content (the gap beside a short line) still reports as inside the zone.
  The hit-test for multi-line content is approximate *by design*.
- Only rows the zone actually painted extend it. Interior blank rows between
  painted rows stay covered (both ends are the zone's own cells); trailing
  blank lines inside the tags — content ending `"\n\n"` before the close
  tag — add nothing, so the box ends on the last row that holds a painted
  cell of the zone.

## Mouse-tracking modes

This lib is a text-processing component: it never writes to the TTY itself.
The terminal must be told to report mouse events before any tracker can see
one, and the trackers need different reporting:

| Mode | Reports | Needed by |
|---|---|---|
| `1000` | press / release / wheel | `ZoneClickTracker`, `MultiClickTracker` (clean press+release pairs, clicks) |
| `1002` | 1000 + drag (button held, crossing a cell) | `DragTracker` boundary crossings while pressed |
| `1003` | all motion, button held or not | `ZoneHoverTracker` (enter/exit with no press at all) |
| `1006` | SGR-style extended coordinates: reports arrive as `CSI < b ; x ; y M|m` — `M` press, `m` release, `b` the button code plus modifier bits | any of the above beyond row/col 223, where legacy X10 single-byte coordinates saturate |

- **Never send `?1000h` alone.** The `1000` row above describes the reports a
  terminal sends once it is also speaking SGR: `?1000h` by itself makes the
  terminal report in the legacy X10 form (`CSI M b x y`), and the reading side
  of this dependency set — sugar-core's `InputReader` — decodes the SGR
  form (`1006`) and nothing else. A bare `?1000h` therefore yields **zero**
  mouse messages for every tracker in this lib: a dead mouse with no
  diagnostic. Send the two together, which is what
  `Manager::clickTrackingAnsi(bool)` returns; the full caveat, and why the
  absent X10 decoder is a sugar-core question rather than a sugar-mouse one,
  is spelled out below.

The decimal extended-coordinate siblings of `1006` — mode `1015` (urxvt
style, `CSI b ; x ; y M`) and mode `1016` (xterm, the SGR report shape but
carrying pixel coordinates) — are emitted and parsed by neither this lib
nor sugar-core; decoding them is sugar-input's opt-in path. Swapping
`1006` for either of those modes is a host-layer decision that changes
what your input layer must speak, not just what the coordinates mean.

`Manager::motionTrackingAnsi(bool)` returns the all-motion byte string:
`\x1b[?1003h\x1b[?1006h` on enable and the LIFO `\x1b[?1006l\x1b[?1003l` on
disable — motion tracking plus the SGR coordinate companion, byte-identical
to sugar-core's `Ansi::mouseAllMotionOn()/Off()`. Core also pairs the
plain-click case (`mouseAllOn/Off` = 1000+1006) and the held-drag case
(`mouseCellMotionOn/Off` = 1002+1006) the same way. The other modes are the host
app's enable sequence. Its input layer (e.g. sugar-input) turns the
reports into `MouseMsg` / `MouseEvent` values, so the `b` field is
decoded before this lib ever sees a message. Strip the modifier bits
(4 shift, 8 alt, 16 ctrl; 32 marks a held-drag motion) before comparing
button numbers, and fold xterm's wheel pair
(`MouseAction::BUTTON_WHEEL_UP` / `BUTTON_WHEEL_DOWN`) into one wheel
event.
Consequence: the hover tracker reacts to press and motion reports —
enter/exit fire on a plain `1000` press — but wheel *wire* reports (the
`MouseWheelMsg` type) are inert for all three `Zones` trackers — hover,
drag and `MultiClickTracker` alike (a scroll is not a press; those trackers
gate on the message type, while the primitive `ZoneClickTracker` refuses
the wheel buttons `64`/`65` outright, whatever action a hand-built event
stamps them with). Press-free hover needs motion
reporting (`1003`); the drag tracker's cross-boundary moves need at least
`1002`; click trackers work on plain `1000` reporting alone.

One caveat on that last sentence: "`1000` alone" describes the reports the
terminal sends — press, release and wheel — not what `?1000h` by itself
enables. Here is why that matters: the reading side on the default stack is
sugar-core's `InputReader`, which decodes the SGR form `CSI < b ; x ; y M|m`
and nothing else; there is no X10 decoder in this dependency set (legacy
mode-9/1000 reports arrive as `CSI M b x y`). So turning on `?1000h` without
its SGR companion produces **zero** mouse messages this lib can see. The two
modes therefore go together, and this lib ships them together rather than
leaving the pairing to the integrator: `Manager::clickTrackingAnsi(bool)`
returns core's `Ansi::mouseAllOn()` / `mouseAllOff()` bytes (`?1000h ?1006h`
on enable, the LIFO `?1006l ?1000l` on disable). Core pairs the other
reporting modes the same way — `mouseCellMotionOn()` /
`mouseAllMotionOn()` put `?1002h` / `?1003h` beside the same `?1006h`
companion. Readers that do speak
X10 live outside this dependency set. Sugar-mouse requires
`sugarcraft/sugar-core` only; sugar-input's X10 path is an opt-in host
arrangement, not something this lib relies on. The root cause sits on that
reading side, not here: whether sugar-core's `InputReader` should learn to
decode legacy mode-9/1000 reports at all is a sugar-core scope question,
recorded against that package, and nothing in this lib waits on the answer.

**Mode lifecycle.** This lib never touches the TTY, so it cannot undo what
it never wrote: whoever enables `1000`/`1002`/`1003`/`1006` owns the
disable on every exit path — including crashes (a `register_shutdown` hook
or the frame runner's `finally`); `examples/zones-list-default.php` shows
the pairing — enable bytes written up front, the off-bytes sibling in a
`finally` that survives an uncaught throw. A leaked `?1003` streams every mouse move
into the session for its remaining lifetime, a continuous byte flood that
hits assistive tech hardest (Orca and brltty users cannot wave it away).
Interop floor: `1002`/`1003` are the xterm family (Konsole ships no 1003,
tmux re-encodes reports). Design for `1000`-only degradation when motion
reports never arrive.

## Zones `Manager` layer (`SugarCraft\Mouse\Zones`)

Wrap rendered chunks with named markers, let the `Manager` discover their
bounding boxes, then ask zones whether a
{@see \SugarCraft\Core\Msg\MouseMsg} fell inside them. The `Zones` layer
is the app-facing surface. The marker scheme and its parser live once in
the primitive `Mark` / `Scan` classes of this same package, reused by
every SugarCraft zone consumer. `mark()` encodes through
`SugarCraft\Mouse\Mark::wrap()` on an instance carrying the manager's
enabled flag — not the always-enabled `Mark::zone()` static convenience.
The distinction matters once `setEnabled(false)` has flipped the manager
off: `scan()` is then identity and strips nothing, so a marker the static
would still have emitted would leak into the printed frame. `scan()`
takes its bounding boxes from the static `SugarCraft\Mouse\Scan::parse()`
and strips the markers so the returned frame is display-ready.

```php
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;   // the wire enum (Press / Release / Motion)
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Manager;

$z = Manager::new();

// Build a frame
$btnOk     = $z->mark('btn:ok',     '  OK  ');
$btnCancel = $z->mark('btn:cancel', 'Cancel');
$frame     = $btnOk . '   ' . $btnCancel;

// Scan once before printing — Manager records marker positions and strips them.
$displayable = $z->scan($frame);
echo $displayable;

// Later, when a MouseMsg arrives (1-based col, row — the same grid `get()`
// measures; here col 5 lands inside the six-cell "  OK  " button):
$click = new MouseMsg(5, 1, MouseButton::Left, MouseAction::Press);
if ($z->get('btn:ok')?->inBounds($click)) {
    // ...
}
```

Mind the two `MouseAction` enums: `SugarCraft\Core\MouseAction` is the
wire-level event kind carried by `MouseMsg` (above), while
`SugarCraft\Mouse\MouseAction` is this library's primitive marker-action
enum (with the X10 button constants). Same class name, different namespaces
— if a file needs both, alias one.

Never mark text you did not author without sweeping it first: a label that
already contains `U+E000 <id> U+E001` is structurally a tag, so
`$z->mark('item', Mark::stripZoneSentinels($userLabel))` strips the framing bytes
before wrapping — neither sentinel is in the id charset, so what survives
cannot re-form a tag.

Markers are **private-use-area sentinel tags** — zero-width *to the
scanner* and not ANSI, so they never affect the recorded layout; hosts may
still render unknown PUA codepoints, see
[Sentinel design & trust boundary](#sentinel-design--trust-boundary)
for the full threat model:

```
open:  U+E000 <id> U+E001
close: U+E000 /<id> U+E001
```

`Manager::scan()` computes each zone's bounding box in 1-based terminal
cells, accounting for ANSI styling and Unicode (CJK) width, and takes the
optional `?int $width` clamp the primitive exposes: ends clamp into
`[1, width]`, and a zone left painting no cell after clamping — one that
opens fully past the right edge, or any viewport narrower than one column
— is dropped rather than collapsed onto the edge column (the same
paints-no-cell/claims-nothing rule as the malformed-markup table above).

**One hit rule — and a persistent registry.** Both layers resolve a cell
through the same `ZoneGrid`: the SMALLEST covering area wins (nested
components: innermost wins), and equal areas go to the zone the latest scan
closed first (a re-scanned id takes that scan's close order).
`Scanner::hit()` and `Manager::zoneAt()` / `anyInBounds()` therefore name
the same owner for a frame when the Manager holds exactly that frame's
zones — it scanned the frame and every id the frame did not paint was
cleared (the `idsAbsentFromFrame()` prune step below); a Manager still
holding zones from earlier frames can resolve a cell to one of those
instead. (They used to disagree even then: the Scanner once resolved by
registration order alone.) The Manager's
lookups scan one grid bucket instead of the whole registry. The primitive
`Scanner::scan()` replaces its whole zone set from the frame it parses;
`Manager::scan()` merges into its registry: ids re-recorded in a new frame are replaced and
take that frame's close order (so an equal-area tie never depends on render history), and
ids not present are kept. The consequence: a zone whose widget stopped
rendering stays clickable until something replaces it under the same id,
`clear($id)` removes it, or `close()` wipes the registry. So re-scan every
frame you want authoritative, and clear ids you retire —
`idsAbsentFromFrame($seen)` turns a frame's painted-id list into exactly the
ids to drop — `examples/zones-list-default.php` runs that prune in a frame
loop and shows the ghost zone stop answering clicks one frame later.
Use `allInBounds($msg)`
for the full
stack (smallest first) and `zoneAt($col, $row)` to hit-test cells without a
mouse message (scroll wheel landed here, tooltip anchor, etc.).

**Overlay contract (no stacking primitive).** Neither layer has a z-order:
no priority stamp, no layer field, no modal state. Because the `Manager`
resolves by smallest covering area, a full-screen modal scanned into the
same registry loses every hit to any smaller zone painted underneath it —
clicks land on invisible controls. Do not overlay layers inside one
registry: retire the base ids (`clear($id)` / `clear()`) before a modal
opens, or give each layer its own `Manager` (`new()` / `newPrefix()`)
and route events to the top layer first. `suspendForModal()` is the
retire branch with an undo: it snapshots the registry, clears it, and
returns a restore door that refills only the ids the modal did not
re-record (live entries win, so a base id re-scanned during the modal
keeps its new bounds). A stacking primitive (zone
priority / paint-order stamp, area demoted to tiebreak) is an open owner
decision; until it ships, the retire-or-split rule above is the contract.

**Id format:** the marked id — including any manager prefix, i.e.
`prefix() . $id` — must match `\A[A-Za-z0-9._:-]+\z` (ASCII letters, digits,
and `._:-`, byte-wise). The primitive validates this in `Mark::wrap()` and
`mark()` throws `\InvalidArgumentException` on a bad id, since an id carrying a
sentinel / control / whitespace byte would desync zone scanning. The real
consumer ids (`tab-N`, `cell:N`, `item:N`) and the auto-generated prefixes
(`1-`, `2-`, …) already comply.

### Manager API

Beyond `mark()` / `scan()` / `get()`:

- `Manager::new()` — the canonical factory: a fresh un-prefixed manager,
  independent of every other instance (not the shared default — that is
  `Zones::defaultManager()`). The three empty-prefix spellings —
  `Manager::newUnprefixed()`, the older `Manager::newGlobal()` and direct
  `new Manager()` — are dated deprecated aliases routing through it, as is
  the empty spelling `Manager::newWithIdPrefix('')`.
- `setEnabled(bool)` / `isEnabled()` — flip marker emission off in
  non-interactive contexts (CI logs, file dumps). When off, `mark()`
  returns content verbatim and `scan()` is identity.
- `Manager::newPrefix(string $prefix = '')` — namespace every id with a
  prefix so two SugarMouse-aware components don't collide on `'item-0'`.
  Called without an argument, it auto-generates a monotonic prefix from the
  process `ZoneRegistry`, unique in the process while that registry is a
  `ZoneRegistry::new()` one; an app that injects its own registry calls
  `$registry->newPrefix()` instead. Caveat: after
  `Zones::setRegistry(ZoneRegistry::isolated())` the static door (this and
  `Zones::newPrefix()`) follows the isolated registry's own counter, which
  starts again at `1-`, so it can reissue a prefix a manager built before the
  injection still holds; keep those managers off each other's frames. `Manager::newWithIdPrefix($prefix)` is the
  raw factory with no counter bookkeeping; it forwards the empty-prefix
  spelling `Manager::newWithIdPrefix('')` to `Manager::new()`.
- `zone(ZoneId)` — the typed spelling of `get()`; `lineWidths()` — the
  manager's `LineWidthCache`.
- `zoneAtOrigin(localCol, localRow, originCol, originRow)` — hit-test a
  container-LOCAL cell (the coordinate a sub-view paints) against the
  absolute screen registry: a pane that knows its screen origin resolves
  "what is under my list's third row" without hand-shifting every call
  site. A local point below-left of the origin is outside the container
  and returns null rather than hitting through the pane's top-left wall
  into a neighbor's zones.
- `prefix()` — read-only accessor for the prefix string.
- `get($id)` / `all()` / `clear(?$id)` — single-zone lookup, every
  zone, and targeted-or-wipe-all clear.
- `suspendForModal()` — the overlay contract's retire branch as one
  call: snapshot the registry, clear it, and invoke the returned
  restore door when the modal closes (refills holes only, in snapshot
  order; idempotent). See the overlay contract above.
- `close()` — drop every zone and flip the manager into pass-through
  mode. Idempotent. Recovery after closing is a deliberate sequence:
  1. Re-arm the shared default with `Zones::setDefaultManager(null)`;
     the next `defaultManager()` call lazily builds a fresh enabled manager.
  2. `scan()` a frame before hit-testing anything. `Zones::setEnabled(true)`
     alone only flips marking back on — the zone registry is already gone,
     so no hit resolves until a scan records zones again.
  (The silently-dead symptom is also spelled out in `close()`'s docblock.)

### Package-level facade

Deprecated on 2026-12-17 (sugar-mouse-012): the Phase-5 decision for this
facade is **deprecated with a sunset, not adopted**. The fleet audit found
zero consumers outside this package, and the global-state hazard stands —
the shared default manager is one process-wide slot, so two programs in one
process interfere through it. New code owns its scope: build a
`ZoneRegistry` (or an explicit `Manager::new()`) per program and
pass it around. The facade ships behavior-unchanged for existing callers
until the sunset ledger removes it; the static `Manager::newPrefix()` routes
through this class's registry, so that door must be relocated first. What
follows documents the surface as shipped:

`SugarCraft\Mouse\Zones\Zones` follows the package-level surface of
bubblezone, Go names camelCased into PHP statics over a single shared
`Manager`: `defaultManager()` / `setDefaultManager()` / `mark()` /
`scan()` / `get()` / `clear()` / `close()` / `setEnabled()` / `isEnabled()`
(the Go surface's `Enabled` is `isEnabled()` here) / `newPrefix()` /
`anyInBounds()` / `anyInBoundsAndUpdate()`:

```php
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Zones;

$header = 'Dashboard';            // the content to make clickable
$marked = Zones::mark('header', $header);
$cleaned = Zones::scan($marked);  // registers 'header', returns the display-ready frame
$mouse = new MouseMsg(4, 1, MouseButton::None, MouseAction::Motion);
if (Zones::get('header')?->inBounds($mouse)) { /* … */ }
```

`Zones::setDefaultManager(?Manager)` swaps in a custom manager —
useful in tests (`Zones::setDefaultManager(null)` flushes state) or
when you want every package-level call routed through a prefixed
manager.

**No hidden statics: the registry.** The facade's default manager lives in
one `ZoneRegistry` instance (`Zones::registry()`). Programs and tests that
want isolation build their own and pass it around; registries never share a
default manager or zones. Auto prefixes have one scope rule, because
`Manager::scan()` accepts any id that starts with its prefix and two managers
holding the same `<n>-` absorb each other's zones: every `ZoneRegistry::new()`
registry — the process registry among them — draws from ONE process-wide
counter, so no two default registries ever hand out the same prefix (the
guarantee the static `Manager::newPrefix()` always gave). Only
`ZoneRegistry::isolated()` keeps a counter of its own, starting at `1-` and
unique within that registry alone; its managers must not scan frames painted
by another registry's. Injecting one with `Zones::setRegistry()` moves the
static `Manager::newPrefix()` / `Zones::newPrefix()` onto that counter too, so
the static door can then reissue a prefix handed out before the injection.
The registry slot and the process counter are the only
static state in the Zones layer:

```php
use SugarCraft\Mouse\Zones\ZoneRegistry;

$zones = ZoneRegistry::new();
$list  = $zones->newPrefix();          // "<n>-", unique in the process
$main  = $zones->defaultManager();     // this program's default manager
$test  = ZoneRegistry::isolated();
$test->newPrefix();                    // "1-", unique within $test only
Zones::setRegistry(null);              // tests: drop the default manager; auto prefixes keep counting
```

### Typed zone ids and routing

`ZoneId::of('toolcall', 42)` marks, scans and strips exactly like the string
id `toolcall:42` — the string API is untouched — and a `ZoneRouter` dispatches
a hit by type instead of by `str_starts_with()` and `(int) substr()`:

```php
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\{ZoneId, ZoneRouter};

$frame  = ZoneId::of('menu', 'quit')->mark('Quit') . ' ' . ZoneId::of('row', 3)->mark('third row');
$router = ZoneRouter::new()
    ->on(ZoneId::of('menu', 'quit'), fn (ZoneId $id, MouseMsg $m) => 'quit')
    ->onNamespace('row', fn (ZoneId $id, MouseMsg $m) => $id->intKey()); // null for a malformed key, never 0

$result = $router->routeMouse($msg, $scanner); // or a Zones\Manager; null when nothing routed
```

An exact route beats a namespace route; a namespace matches by equality
(`tab` never catches `tabs:3`); a zone whose id is not a typed id is simply
unrouted. With a prefixed `Manager`, routes are written against the ids
passed to `mark()` — the manager's prefix is stripped before parsing.

### Hover tracking

`ZoneHoverTracker` wraps a `Manager` and tracks which zone the cursor
is in across `MouseMsg` events. It emits `ZoneEnterMsg` when the cursor
crosses into a zone and `ZoneExitMsg` when it leaves — ideal for
tooltips, highlights, or data-fetch-on-hover. Hover is a pointer-only
affordance: pair every hover reveal with a keyboard-focus equivalent, see
[Accessibility](#accessibility). `update()` treats wheel reports
(`MouseWheelMsg` — filtered by type, not by action) as inert and hit-tests
everything else: press, release and motion all count. A plain mode-`1000`
press inside a zone fires `ZoneEnterMsg`, scrolling does not; and because
entry is triggered by any in-zone event arriving with no hovered zone
current, a release inside a zone that was never entered fires
`ZoneEnterMsg` too. Press-free hover tracking needs the terminal to report
motion (mode `1003`, see
[Mouse-tracking modes](#mouse-tracking-modes)):

```php
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\ZoneHoverTracker;
use SugarCraft\Mouse\Zones\Msg\ZoneEnterMsg;
use SugarCraft\Mouse\Zones\Msg\ZoneExitMsg;

$manager = Manager::new();
$manager->scan($manager->mark('btn', 'OK'));  // registry knows 'btn' (row 1, cols 1-2)
$mouseMsg = new MouseMsg(1, 1, MouseButton::None, MouseAction::Motion);

$tracker = ZoneHoverTracker::new($manager);

[$tracker, $msg] = $tracker->update($mouseMsg);
if ($msg instanceof ZoneEnterMsg) {
    // cursor entered $msg->zone
} elseif ($msg instanceof ZoneExitMsg) {
    // cursor left $msg->zone
}
```

**Boundary crossing:** moving directly from zone A to zone B produces
an exit for A first; call `update()` again to receive the enter for B.
This two-step pattern lets the application animate the exit before
routing the enter. If a re-feed is awkward (the pointer already sits on B and no
further motion will arrive), there are two ways in. Read
`pendingEnter()`: it reports the owed zone without consuming it. Or
re-invoke `update()` with a synthetic motion at the same coordinates;
the emitted `ZoneEnterMsg` then matches.
**Vanished zones clear silently:** if the hovered zone is removed from
the registry before its exit can be built, no message is emitted (an
Exit must name a live `Zone`) but the tracker state clears, so the next
in-zone event correctly re-enters. `DragTracker` is deliberately the opposite: one boundary
crossing emits its `ZoneDragMoveMsg` in the same call. Do not re-feed
the event there or you will spin.

**State accessors:**
- `currentZoneId()` — id of the hovered zone, or null
- `currentZone()` — `Zone` object, or null
- `pendingEnter()` — the `Zone` whose Enter is owed after a lone Exit(A),
  reported without consuming it (null when nothing is pending)
- `withManager(Manager)` — rebind to a different manager (e.g. a
  prefixed manager in a sub-component)
- `withCurrentZoneId(?string)` — restore from a serialized state; null
  clears the hovered state (and drops any owed enter)

### Drag tracking

`DragTracker` wraps a `Manager` and tracks press → move → release
drag sequences within and across zones. It emits a `ZoneDragStartMsg` on
button-down inside a zone, `ZoneDragMoveMsg` when the cursor crosses a
zone boundary while dragging, and `ZoneDragEndMsg` on button release. Drag
is pointer-only: anything it triggers needs a keyboard alternative, see
[Accessibility](#accessibility). Cross-boundary moves only arrive when the terminal reports drag or all
motion (mode `1002` / `1003`, see
[Mouse-tracking modes](#mouse-tracking-modes)):

```php
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\DragTracker;
use SugarCraft\Mouse\Zones\Msg\ZoneDragStartMsg;
use SugarCraft\Mouse\Zones\Msg\ZoneDragMoveMsg;
use SugarCraft\Mouse\Zones\Msg\ZoneDragEndMsg;

$manager = Manager::new();
$manager->scan($manager->mark('btn', 'OK'));  // registry knows 'btn' (row 1, cols 1-2)
$mouseMsg = new MouseMsg(1, 1, MouseButton::Left, MouseAction::Press);

$tracker = DragTracker::new($manager);

[$tracker, $msg] = $tracker->update($mouseMsg);
if ($msg instanceof ZoneDragStartMsg) {
    // drag started in $msg->originZone
} elseif ($msg instanceof ZoneDragMoveMsg) {
    // cursor crossed from $msg->originZone into $msg->currentZone
} elseif ($msg instanceof ZoneDragEndMsg) {
    // drag ended; started at $msg->originZone, released over
    // $msg->currentZone (null when the release was outside every zone)
}
```

**Origin vs. current zone:** the origin zone is fixed for the entire
drag and never changes. The current zone updates whenever the cursor
crosses a zone boundary during the drag. The end message's current zone
is resolved from the release event itself — the zone under the cursor at
release, or null outside all zones — not the last crossed one.

**Boundary crossing:** moving directly from zone A to zone B while
dragging emits ONE `ZoneDragMoveMsg(originZone: A, currentZone: B)` in
that same `update()` call.

**Button identity:** the Press records which button started the drag; a
Release of a different button is inert. Releasing the drag button always
ends the drag — even when the origin zone has been removed from the manager.
That end is silent: no message, but the tracker clears so it cannot wedge.
A second
Press while a drag is open — the right-press steal — closes the first
gesture before anything else can claim it. `ZoneDragEndMsg(origin, null)`
is emitted (null target: abandoned, not released over a zone) and the
tracker idles. The stealing Press starts nothing; the next Press opens
the new drag.

**Click vs. zero-distance drag:** a press and release in the same spot of
the same zone satisfies both state machines — `MultiClickTracker` counts it and
`DragTracker` emits `ZoneDragStartMsg` followed by `ZoneDragEndMsg` with
`currentZone === originZone`. The Start firing on the Press itself means a
plain click inside a zone flashes the drag UI for one event pair unless the
app gates it. Paint drag effects only from the first emitted
`ZoneDragMoveMsg` — `hasDragged()` is the tracker's own latch of exactly
that rule: false after the start-Press, true from the first emitted Move,
reset when the drag ends (candy-code's selection controller hand-rolls
this gate today). Neither tracker ships a travel threshold (bubblezone has
none either); if a widget wants EITHER a click OR a drag per gesture, gate
drag effects on a start/end box difference or on `hasDragged()`. An
opt-in movement threshold is a lib ruling that has not been taken.

**State accessors:**
- `originZoneId()` / `originZone()` — zone the drag started from, or null
- `currentZoneId()` / `currentZone()` — zone the cursor is in, or null
- `dragButton()` — button that started the drag, or null
- `hasDragged()` — whether the current drag has emitted its first
  `ZoneDragMoveMsg` (false at start-Press, true after the first Move,
  reset on End)
- `withManager(Manager)` — rebind to a different manager (state carried)
- `withZoneIds(?string $origin, ?string $current)` — restore from
  a serialized id snapshot (button identity is not carried by ids)

### Click tracking

`MultiClickTracker` wraps a `Manager` and tracks double/triple click
streaks inside zones (renamed from `ClickCounter` — the old name collided
with upstream's `NewZoneClickTracker`, a different machine than this lib's
own `ZoneClickTracker`; `ClickCounter` remains loadable as a deprecated
alias). It emits `DoubleClickMsg` on the second press
and `TripleClickMsg` on the third press — all within a configurable
click interval (default 500 ms — a pointer-timing tolerance, not a law:
`MultiClickTracker::new($manager, clickIntervalMs: N)` widens the window, and
apps should consider exposing it as a setting for users with tremor or
reduced dexterity, per the Accessibility section). The streak resets when the interval
expires or when a PRESS lands in a different zone (or outside every zone)
or with a different button — the streak is keyed on (zone id, button)
(sugar-mouse-013, 2026-12-20); hover movement never touches the streak,
and wheel reports are inert. Presses arrive
with plain mode-`1000` reporting (see
[Mouse-tracking modes](#mouse-tracking-modes)):

```php
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Mouse\Zones\Manager;
use SugarCraft\Mouse\Zones\MultiClickTracker;
use SugarCraft\Mouse\Zones\Msg\DoubleClickMsg;
use SugarCraft\Mouse\Zones\Msg\TripleClickMsg;

$manager = Manager::new();
$manager->scan($manager->mark('btn', 'OK'));  // registry knows 'btn' (row 1, cols 1-2)
$mouseMsg = new MouseMsg(1, 1, MouseButton::Left, MouseAction::Press);

$counter = MultiClickTracker::new($manager);

[$counter, $msg] = $counter->update($mouseMsg);
if ($msg instanceof DoubleClickMsg) {
    // second press in same zone within interval
} elseif ($msg instanceof TripleClickMsg) {
    // third press in same zone within interval
}
```

**Thinking twice (the revoke question):** `DoubleClickMsg` fires the
moment the second press lands — a later third press emits
`TripleClickMsg` but cannot take the double back. Word-vs-line actions
(double = word, triple = line) therefore need app-layer deferral: on
receiving `DoubleClickMsg`, schedule the word action only after the
remaining interval elapses with no third press (or hold word selection
until the window closes). The counter itself stays immediate-delivery;
an opt-in `deferDoubleClick` was declined in favor of this recipe; its
copyable minimum — pending action, deadline, cancel path — is worked in
`examples/zones-deferred-double.php`.
Button identity is part of the streak key, so a left-click followed by a
quick right-click inside a word is a click plus a context menu, never a
spurious word selection — the button change restarts the count at 1.

**State accessors:**
- `clickCount()` — current streak count (0 when no streak is active)
- `withManager(Manager)` — rebind to a different manager (the streak is
  carried)
- `$counter->manager` / `$counter->clickIntervalMs` — public **readonly**
  properties; rebind via `withManager()` or tune by constructing a new
  counter. The third constructor parameter, `?callable $now`, is a test
  clock seam (defaults to the monotonic `hrtime()` clock, so an NTP step
  can neither swallow nor coalesce a streak); there are no setters.

### Motion tracking escape sequences

`Manager::motionTrackingAnsi(bool $on)` returns the terminal escape
sequence that enables or disables all-motion tracking (mode 1003) together
with SGR extended coordinates (mode 1006) — the exact bytes and their LIFO
disable order are spelled out under
[Mouse-tracking modes](#mouse-tracking-modes) above. The name is literal: it
returns bytes and emits nothing (renamed from `setMotionTracking()`,
whose setter shape invited discarding the return — a deprecated alias
still delegates). Write the returned string to
the TTY to activate motion reporting before processing mouse move
events. This manager does not directly emit — it is a
text-processing component that produces the raw CSI sequence.

The 1003+1006 pairing is this lib's own design, not an upstream mirror:
verified 2026-12-21 against lrstanley/bubblezone @ master 3179700, its
`Manager` ships no `SetMotionTracking` (manager.go:73-242) and no
mouse-mode bytes in any of its Go sources — upstream hands motion
reporting to bubbletea's own `MouseMode` (bubblezone README:177-178:
`view.MouseMode = tea.MouseModeCellMotion`). So the 1006 companion is an
addition to a byte sequence upstream never emitted, not a departure from
a "bare 1003 pair"; the Manager docblock and the P4 amendment in
`docs/research/libraries/sugar-mouse-zones-research.md` carry the same
2026-12-21 truth.

`Manager::clickTrackingAnsi(bool $on)` is the same builder for the plain-click
case: `\x1b[?1000h\x1b[?1006h` on enable and the LIFO
`\x1b[?1006l\x1b[?1000l` on disable, byte-identical to core's
`Ansi::mouseAllOn()/Off()`, and it emits nothing either. Reach for it instead
of writing `?1000h` by hand — that is the bare-mode foot-gun the bold bullet
under [Mouse-tracking modes](#mouse-tracking-modes) warns about.

### Event vocabularies

Three action vocabularies meet here, and mixing them up is the classic
integration bug:

- **Core wire** (`SugarCraft\Core\MouseAction`): `Press` / `Release` /
  `Motion`, carried on `MouseMsg`. Wheel is a distinct message type
  (`MouseWheelMsg`) whose action field core's reader fills with `Press`.
- **Primitive** (`SugarCraft\Mouse\MouseAction`): `Press` / `Release` /
  `Drag` / `Scroll`, carried on `MouseEvent` with X10 button ints — what
  `ZoneClickTracker` and `Selection` consume.
- **Wire bytes** (SGR mode 1006): one integer `b` encoding button plus
  modifier bits — decoded by your input layer before either enum exists.

`Zones\Zone::toMouseEvent()` is the one public bridge (Core → primitive,
wheel type matched first so it becomes `Scroll`, not `Press`).

A `ZoneClickTracker::track()` null on Release is silent **by design** —
forgotten re-hit zone, a zone that moved between frames, and a
press-with-nothing all collapse to the same null (a lost click beats
firing the wrong control). `observeRelease($event, $hit)` answers "would
this release complete the click?" without consuming the pending press, so
you can tell the first cause from the other two. The two-call
`setPressZone()` is a deprecated order-coupled vestige: calling it before
`track(Press)` is a documented no-op — pass the press zone in `track()`.

### Tips

- Each id should be unique within a `Manager`. Use
  `Manager::newPrefix()` per UI sub-tree so two child models don't
  shadow each other's ids.
- Run `scan()` once on the **full root frame**, not per sub-tree —
  nested zone bounds depend on the outer layout.
- `Manager::scan()` strips the markers from its return value, so
  measuring what you print (sugar-core's `Width::string()`) sees
  only visible cells.
- `Zone::isZero()` reports whether both corners are still 0 — the shape
  bubblezone's `Get()` returned for an unknown id. It is a compatibility
  check, NOT a content discriminator: `Scan` never records a zone that
  painted no cell, and every stored zone has corners ≥ 1, so `get()`
  returning null is how "never rendered" surfaces here.
- Organic shapes (ASCII art) report a rectangular bounding box —
  the marker pair only carries 4 corners' worth of information.
- Exception and refusal messages resolve through `SugarCraft\Mouse\Lang`
  against `lang/en.php`. Seven keys carry bare names under the Lang
  namespace `mouse`. The `sugar-mouse:` label rides inside each
  message value, not in the keys. The package ships `en` only.
- `scan()` is synchronous (no background worker), so
  `close()` is purely a state reset / disable rather than a thread
  join.
- `scan()` strips exactly the tags the static primitive `Scan::parse()`
  decodes:
  `U+E000 [/] <id> U+E001` where `<id>` passes `Mark::isValidId()` (or is
  empty) is removed whole. Any other sentinel — an open `U+E000` with no
  closing `U+E001`, one whose would-be id holds a space/newline/CR/escape/
  non-ASCII byte or exceeds `Mark::MAX_ID_BYTES`, or a bare `U+E001` — loses
  only its own 3 bytes, and the text after it is kept, because the scanner
  measures that text as visible cells. Orphan closes / unclosed opens with a
  valid id are removed and record no zone, but every open/close tag pair
  should still be balanced for a zone's bounds to be discovered.

### API summary

Grouped by layer — the primitive rows answer "what decoded geometry do I have",
the Zones rows answer "what does the app-facing manager and its trackers do".

**Primitive layer (`SugarCraft\Mouse`)**

| Class | Method | Description |
|---|---|---|
| `Scan` | `strip(rendered)` | Public byte-wise removal of well-formed tags |
| `Scanner` | `idsStartingWith(prefix)` | Zones whose ids begin with `$prefix` — the reading side of the prefix vocabulary (`newPrefix()` stamps, this selects); formerly spelled `prefixed()`, which remains as a deprecated alias |
| `Mark` | `stripZoneSentinels(text)` | Sweep foreign sentinel framing bytes off untrusted labels — formerly spelled `untrusted()`, kept as a deprecated alias |
| `Zone` | `inBounds(mouseMsg)` | Test if mouse is inside zone |

**Zones layer (`SugarCraft\Mouse\Zones`)**

| Class | Method | Description |
|---|---|---|
| `Manager` | `new()` | Build a fresh un-prefixed manager independent of every other instance — not the shared default (that is `Zones::defaultManager()`); the former spellings `newUnprefixed()` and `newGlobal()` remain as dated deprecated aliases routing through it |
| `Manager` | `newPrefix(prefix)` | Create prefixed manager for isolation (counter in the process `ZoneRegistry`) |
| `Manager` | `newWithIdPrefix(prefix)` | Raw prefixed factory, no counter bookkeeping |
| `Manager` | `zone(ZoneId)` / `lineWidths()` | Typed lookup / the manager's line-width cache |
| `Manager` | `mark(name, rendered)` | Wrap output with zone marker |
| `Manager` | `scan(output, ?width = null)` | Merge-record zones into the registry (re-recorded ids replace, absent ids persist; a `newPrefix()` manager skips ids outside its prefix, an un-prefixed (`new()`) manager records every id), strip markers, clamp columns to `?width` |
| `Manager` | `anyInBounds(mouseMsg)` | Return the innermost zone under the mouse |
| `Manager` | `get(name)` | Get zone by name |
| `Manager` | `motionTrackingAnsi(bool)` | Return paired CSI 1003+1006 enable (`\x1b[?1003h\x1b[?1006h`) / LIFO off-bytes sibling (`\x1b[?1006l\x1b[?1003l`) — bytes only, emits nothing; formerly the `setMotionTracking` setter |
| `Manager` | `clickTrackingAnsi(bool)` | Return paired CSI 1000+1006 enable / LIFO disable sequence for press / release / wheel (bytes only, emits nothing — `?1000h` never ships alone, since nothing here decodes the legacy form) |
| `Manager` | `allInBounds(mouseMsg)` | Every covering zone, smallest area first |
| `Manager` | `zoneAt(col, row)` | Cell hit-test without a mouse message |
| `Manager` | `zoneAtOrigin(localCol, localRow, originCol, originRow)` | Container-local cell hit-test against the absolute registry; null below-left of the origin |
| `Manager` | `idsAbsentFromFrame(ids)` | Registered ids missing from the ids a frame painted — the prune seam |
| `Manager` | `anyInBoundsAndUpdate(model, msg)` | Dispatch `MsgZoneInBounds` into a Model |
| `Manager` | `suspendForModal()` | Retire the base ids for a modal: snapshot + clear, returns a restore door (refills holes only; live re-scans win) — overlay contract above |
| `Manager` | `clear(?id)` / `close()` | Drop one zone by plain name or prefixed wire id (what `mark()` stamps, what `get()` reads) / wipe the registry and flip to pass-through — recovery steps under Manager API |
| `Zone` | `toMouseEvent(mouseMsg)` | Core→primitive action/button bridge |
| `Zones` (static) | `mark` / `scan` / `get` / `clear` / `close` / `setEnabled` / `isEnabled` / `newPrefix` / `anyInBounds*` | @deprecated package-level facade over the default manager (sunset planned, 2026-12-17); new code owns a `ZoneRegistry` per program |
| `Zones` (static) | `defaultManager()` | Read the shared default `Manager` the package-level facade routes through (`Manager::new()` builds a different, independent instance) |
| `Zones` (static) | `registry()` / `setRegistry(?registry)` | The process `ZoneRegistry` holding the facade's state / replace or reset it |
| `ZoneRegistry` | `new()` / `isolated()` / `defaultManager()` / `setDefaultManager(?m)` / `newPrefix(prefix)` / `newUnprefixed()` / `successor()` | Per-app home of the default manager — inject one instead of relying on statics; `new()` registries share the process-wide prefix counter, `isolated()` keeps its own; `successor()` is an empty registry whose auto prefixes continue after this one's |
| `ZoneHoverTracker` | `__construct(manager)` | Track hover state over a manager |
| `ZoneHoverTracker` | `update(mouseMsg)` | Process mouse event, return enter/exit msg |
| `ZoneHoverTracker` | `currentZone()` | Get the hovered Zone or null |
| `ZoneEnterMsg` | `zone` | Zone the cursor just entered |
| `ZoneExitMsg` | `zone` | Zone the cursor just left |
| `DragTracker` | `__construct(manager)` | Track drag sequences over a manager |
| `DragTracker` | `update(mouseMsg)` | Process mouse event, return drag msg |
| `DragTracker` | `originZone()` | Get the origin Zone or null |
| `DragTracker` | `currentZone()` | Get the current Zone or null |
| `ZoneDragStartMsg` | `originZone / currentZone` | Zone where drag started; zone at current cursor |
| `ZoneDragMoveMsg` | `originZone / currentZone` | Fixed origin zone; zone cursor just crossed into |
| `ZoneDragEndMsg` | `originZone / currentZone` | Zone drag started from; zone at release |
| `MultiClickTracker` | `__construct(manager, clickIntervalMs)` | Track double/triple click streaks |
| `MultiClickTracker` | `update(mouseMsg)` | Process press event, return double/triple msg |
| `MultiClickTracker` | `clickCount()` | Current streak count (0 = no streak) |
| `MultiClickTracker` | `withManager(manager)` | Rebind hit-testing, carry the streak across |
| `ZoneHoverTracker` | `withManager(manager)` | Rebind hit-testing, carry the hovered zone and owed enter |
| `ZoneHoverTracker` | `withCurrentZoneId(?id)` | Restore (or clear) hover from a serialized id — drops any owed enter |
| `ZoneHoverTracker` | `pendingEnter()` | The enter owed after a boundary crossing, reported without consuming |
| `DragTracker` | `withManager(manager)` | Rebind hit-testing, carry the open gesture |
| `DragTracker` | `withZoneIds(?origin, ?current)` | Restore an open drag from serialized ids (zones re-resolved from the registry) |
| `DragTracker` | `dragButton()` | The `MouseButton` the open drag was pressed with (null when idle) |
| `DragTracker` | `originZoneId()` / `currentZoneId()` | Id spellings of the two zone accessors (survive zone re-resolution) |
| `Zones\Zone` | `fromMouseZone(zone)` | Adapt a primitive `Zone` into the hit-testable adapter (bridge, not copy) |
| `Zones\Zone` | `contains(other)` | Does this zone's rect fully cover another's |
| `Zones\Zone` | `width()` / `height()` / `isZero()` | Geometry straight off the wrapped rect |
| `Zones\Zone` | `pos(mouseMsg)` | `[col, row]` from the zone's top-left, 0-based |
| `MsgZoneInBounds` | `zone` / `mouse` | The hit zone and the event that hit it (payload properties) |
| `DoubleClickMsg` | `zone` | Zone of the second press |
| `TripleClickMsg` | `zone` | Zone of the third press |


## Examples

Runnable, self-explanatory files under `examples/` (after
`composer install`, run e.g. `php examples/zones-buttons.php`):

- `zones-buttons.php` — a button row through `Manager::newUnprefixed()`,
  marking, scanning and resolving clicks to zone ids.
- `zones-list-default.php` — a selectable list: one manager, per-row
  marked items, click-to-focus resolution, the `idsAbsentFromFrame()`
  prune that retires a scrolled-off row's ghost zone, and the click-mode
  enable/off pairing in a `finally` — plus a scripted keyboard twin
  driving the same cursor with Down/Enter.
- `zones-deferred-double.php` — the "Thinking twice" deferral recipe as
  a runnable state machine: hold the word action a double earns, revoke
  it if a third press lands, fire it when the window closes (scripted
  clock, deterministic output).
- `zones-nested-components.php` — two `Manager::newPrefix()` managers
  (left/right panes) keeping identically-named ids from shadowing each
  other.

## Where this fits

The whole stack consumes this package through one of its two layers:
sugar-widgets and sugar-gallery drive `Zones\Manager` instances; candy-code's TUI
runs the primitive `Selection` / `SelectionRange` machine for its
mouse text-selection, and its renderer owns the sentinel sweep described
above.

## Credits & inspiration

Originally inspired by [lrstanley/bubblezone](https://github.com/lrstanley/bubblezone) and the wider Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project. The Mark/Scan/Get pattern follows bubblezone's API; `ZoneClickTracker` addresses [bubblezone issue #10](https://github.com/lrstanley/bubblezone/issues/10).
