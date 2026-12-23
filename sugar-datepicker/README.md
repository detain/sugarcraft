<img src=".assets/icon.png" alt="sugar-datepicker" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-datepicker)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-datepicker)
[![Packagist](https://img.shields.io/badge/packagist-dev--master-informational)](https://packagist.org/packages/sugarcraft/sugar-datepicker)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarDatepicker

> Formerly published as `sugarcraft/sugar-calendar` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Calendar\` → `SugarCraft\DatePicker\`. <!-- @rename-keep -->

sugar-datepicker — an interactive date picker component for terminal UIs, for PHP 8.3+.

## Features

- **Month/year navigation** — programmatic `GoTo*` steps, `PageUp`/`PageDown`
  month steps and `y`/`u` year steps driven through the `Model`; the view
  window is clamped to the
  calendar floor (January 0001) and to optional `min`/`max` bounds
- **Keyboard handling** — `handleKey()` for arrow keys, Home/End, Enter to
  select, Esc to clear (works in both single and range modes)
- **Date selection** — select/clear a single date, or a start/end range
- **Min/max date constraints** — the month view clamps to the allowed window
  and Enter silently refuses a selection outside it (the receiver comes back
  unchanged); the cursor can still rest on out-of-bounds days, which the grid
  renders dimmed (faint) whatever their today/selected state — the disabled
  cue composes onto state colours rather than being masked by them
- **Model–Update–View (TEA) integration** — a `Model` wrapper implementing the sugar-core
  `Model` contract (`init()`/`update(Msg)`/`view()`), recording picker events
  into an optional `EventStore`
- **Today highlight** — show the reference "today" distinctly; `withoutToday()`
  hides the marker outright, `withClockToday()` resumes wall-clock following
- **Configurable week start** — `withFirstDayOfWeek()` rotates the day-name row
  and the day columns so any weekday can open the week (default Sunday); the
  locale catalogs stay positional, so no week start can attach a name to a
  column that does not belong to it
- **Selected date and range styling** — nine SGR style setters, validated
- **Pure renderer** — outputs ANSI strings, no external TUI framework needed

## Related widgets

`SugarCraft\Dashboard\Components\Select\DatePicker` (sugar-dashboard) is a
**separate** widget with its own API: a labelled form-input field for dashboard
grids — it wraps a text entry with an optional calendar popup and speaks the
dashboard `SizedItem` protocol. This package is the standalone TEA calendar:
no label chrome, no popup overlay, no dashboard dependency. Neither consumes
the other; pick by context (form field → dashboard, embedded calendar → this
one).

## Install

```bash
composer require sugarcraft/sugar-datepicker:@dev
```

No tagged release yet — the package currently ships only `dev-master` from Packagist, so consume it with the `@dev` constraint above until the first version tag lands. The 2026-10 rename left the old `sugarcraft/sugar-calendar` provider registered and frozen at its last old-name release; depend on the new name only.

## Quick Start

```php
use SugarCraft\DatePicker\DatePicker;

$picker = DatePicker::new(new \DateTimeImmutable('2026-05-01'));
$picker = $picker->handleKey(DatePicker::KEY_ENTER);  // select the cursor date

echo $picker->view();  // render the month grid
$selected = $picker->selectedDate();  // 2026-05-01

// The positional twin, for a date the host holds as parts (a database row, a
// parsed entry) rather than as an object. Day defaults to the 1st; the picker
// opens on that month with the cursor on that day and nothing selected.
$picker = DatePicker::at(2026, 5, 15);
```

Or drive it as a TEA model:

```php
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\DatePicker\DatePicker;
use SugarCraft\DatePicker\Model;

$model = Model::new(new \DateTimeImmutable('2026-05-15'));
[$model, $cmd] = $model->update(new KeyMsg(KeyType::Right));
[$model, $cmd] = $model->update(new KeyMsg(KeyType::Enter));  // selects the date
echo $model->view();

// A fully configured picker enters the model directly (seed time and picker
// are mutually exclusive — passing both throws):
$picker = DatePicker::new(new \DateTimeImmutable('2026-05-15'))
    ->withRangeMode(true)
    ->withWidth(30);
$model = Model::new(picker: $picker);

// Mid-flight reconfiguration keeps the attached EventStore instance:
$model = $model->withPicker(fn (DatePicker $p) => $p->withRangeMode(false));
```

## Navigation

```php
// Month navigation
$picker = $picker->goToPreviousMonth();
$picker = $picker->goToNextMonth();
$picker = $picker->goToPreviousYear();
$picker = $picker->goToNextYear();
$picker = $picker->goToToday();

// Set arbitrary month
$picker = $picker->setTime(new \DateTimeImmutable('2025-12-01'));
```

Steps never throw and never wrap: the view position is clamped at the calendar
floor (January 0001 — earlier years cannot be represented as `Y-m-d` grid
dates) and, when set, at the `min`/`max` bound months. Stepping at a clamp
boundary is a no-op. The cursor index is re-clamped into the new month on
every navigation step: it keeps its grid position whenever that position is a
day cell of the new month, so a step into a shorter month lands on its last
day only when the old index falls past the new month's day-cell window.
The mirror edge exists at the top, symmetric: forward stepping at December
9999 is a no-op, exactly like backward stepping at January 0001. Year 10000
cannot round-trip the strict four-digit `!Y-m-d` grid encoding, so the view
ceiling refuses to enter it. (Historical note: until 2026-11 this edge
degraded instead — the view rendered year `10000` with a `null` cursor date
and a refusing `selectDate()`, never crashing, and QA pinned that tolerated
behaviour; the clamp restates the same safety as design rather than accident.)
The bounds setters enforce the same window at the boundary:
`withMinDate`/`withMaxDate` throw `InvalidArgumentException` naming the date
when it lies outside `0001-01-01..9999-12-31` — a zero date (classic MySQL
empty-row value) can no longer floor the view into an all-dim dead month.

## Selection

Single mode (default) — `Enter` (via `handleKey` or the `Model`) selects the
date under the cursor; `Esc` clears the selection:

```php
$picker = $picker->handleKey(DatePicker::KEY_ENTER);  // SelectDate() under the hood
$picker = $picker->handleKey(DatePicker::KEY_ESCAPE); // ClearDate() under the hood
$picker = $picker->clearDate();                       // programmatic equivalent
$picker = $picker->toggleSelection();                 // select-or-clear in one call
```

If the cursor rests on an empty lead-in/trailing grid cell, Enter is REFUSED in
every mode (the cursor only moves within the current grid; arrow keys do not
wrap into neighbouring months). A dimmed, out-of-bounds day is refused too.
Both refusals return the picker unchanged and surface as a `selection_refused`
event when a bare Enter drove the key through `Model` (see Events).

Range mode — the first Enter sets the start, the second the end (normalized so
start ≤ end), a third restarts:

```php
$picker = $picker->withRangeMode(true);
$picker = $picker->handleKey(DatePicker::KEY_ENTER); // rangeStart
// ... move cursor ...
$picker = $picker->handleKey(DatePicker::KEY_ENTER); // rangeEnd (complete)
$picker = $picker->rangeStart();
$picker = $picker->rangeEnd();
```

Restoring a saved range does not need keystrokes: `withRange($from, $to)`
presets both endpoints programmatically — each must lie inside the current
bounds (throws naming the offender otherwise) and they may not be crossed.
It deliberately does **not** enable range mode; compose the two:

```php
$picker = $picker
    ->withRange(new \DateTimeImmutable('2026-05-04'), new \DateTimeImmutable('2026-05-08'))
    ->withRangeMode(true);
$cleared = $picker->withRange(null); // clears both endpoints, keeps the mode
```

## Min/max bounds

```php
$picker = $picker
    ->withMinDate(new \DateTimeImmutable('2026-03-10'))
    ->withMaxDate(new \DateTimeImmutable('2026-05-20'));

$picker->inBounds(new \DateTimeImmutable('2026-04-01')); // true
$picker = $picker->withoutMinDate();  // lift one bound again
$picker = $picker->withoutMaxDate();
```

Bounds are compared at midnight (time-of-day is ignored). Setting a bound
pulls the currently viewed month into the window and re-clamps the cursor.
Selecting a date outside the window is refused (the receiver is returned
unchanged); an existing selection is never retroactively cleared — it simply
remains dimmed like any other out-of-bounds day. Each setter
throws an `InvalidArgumentException` only when the new bound crosses the
existing one — setting `minDate` after `maxDate` (or `maxDate` before
`minDate`) is accepted as long as the resulting pair stays ordered.

## Today anchor

```php
$picker = $picker->withToday(new \DateTimeImmutable('2026-05-15')); // pin "today"
$picker = $picker->withoutToday();     // hide the marker (no today cell renders)
$picker = $picker->withClockToday();   // follow the wall clock again
$picker->today();                      // the RESOLVED anchor (pin or wall clock)
```

`today()` is the read side of that trio: it returns the resolved anchor the
picker itself uses — the `withToday()` pin when one is set, the wall clock
otherwise — honoring the same last-call-wins precedence across the three
setters, so a host labelling its own "Jump to today" button never re-derives
the state. While `withoutToday()` hides the marker, `today()` still resolves
an anchor (the date exists; only the highlight is off) and `todayHidden()`
reports the marker state.

`withoutToday()` is a true hide (dp-33): until `withClockToday()` or a fresh
`withToday()` restores an anchor, no cell wears the today/selected-today style.
`goToToday()` still navigates to the real
current day while hidden: the date exists, the highlight is off (unless that
day lies outside a `min`/`max` window, in which case the view stays clamped
inside the window — see the Min/max bounds section above). A
clock-following picker re-reads the wall clock on every render, so a session
open across midnight silently repaints a different today — there is no tick
source to cache against, by design.

## Rendering

```php
echo $picker->view();                 // default 21 columns, no week numbers
echo $picker->view(30, true);         // 34 columns: 30-wide grid + 4-cell week column
```

`view()` takes a column `width` and a `showWeekNumbers` flag. The TOTAL width —
the `width`-wide calendar area plus the optional 4-cell ISO week column — is
clamped into `[natural grid: 21 without a week column / 25 with one, 63]` and
never rejected. The floor guarantees all seven day columns stay visible (a
narrower request would amputate the Friday/Saturday columns while leaving their
days selectable), so the rendered width is never below the natural grid.
Those two arguments are optional: a null argument falls back to the picker's
configured render state (`withWidth()` / `withShowWeekNumbers()`), so the
argless contract render honours the host's intent without every caller
re-passing it.

Because out-of-band requests clamp silently, a host that lays out around the
picker should not shadow the arithmetic: `renderWidth()` is the exact oracle,
running the same clamp path as `view()` for the same arguments (and falling
back to the stored render state when called argless):

```php
$picker->renderWidth(30, true);      // 34 — what view(30, true) will measure
$picker->renderWidth(64);            // 63 — the band ceiling, never rejected
```

The band's endpoints are published too: `DatePicker::MIN_TOTAL_WIDTH` (21,
plus the 4-cell week column when enabled) and `DatePicker::MAX_TOTAL_WIDTH`
(63).

### Week start

The leftmost day column shows Sunday by default. `withFirstDayOfWeek(int)`
chooses a different weekday for it (`0=Sun … 6=Sat`), and the rotation carries
the whole grid with it: the day-name row, the day cells, `dateAtCursor()` and
`hitTest()` all follow the same law, so a coordinate keeps answering the day
that is painted at it.

```php
$picker = $picker->withFirstDayOfWeek(1);  // Mo Tu We Th Fr Sa Su
$picker->firstDayOfWeek();                 // 1 — the effective week start
```

- **Invalid values clamp, never wrap, never throw** — the same coercion law as
  the width band: `-3` becomes `0`, `9` becomes `6`. The setter stores the
  clamped value, so `firstDayOfWeek()` reports what the grid renders.
- **The cursor keeps its date.** Rotating the layout moves columns under the
  focus, so the cursor is re-aimed at the same day it was pointing at; a
  cursor that sat on a blank lead-in cell has no date to keep and is pulled
  into the new day-cell window instead. Navigation itself is unchanged: Left
  and Right are still one day, Up and Down still one week.
- **The ISO gutter is untouched.** A row's week number is read off its
  Thursday — the weekday ISO 8601 uses to identify a week, and the one that
  always falls in the majority week of a row cut on any weekday — so rotating
  the start never renumbers a day.
- **This is layout, not locale data.** The `day.0`–`day.6` keys keep their
  positional identity (index 0 is each locale's Sunday name) and the rotation
  moves whole columns; see Internationalization below.

### Sizing for hosts

Every render is exactly nine rows:

| Row | Content |
|-----|---------|
| 0   | header (`May 2026`, locale template) |
| 1   | day-name abbreviations (order follows `withFirstDayOfWeek()`) |
| 2   | `─` separator |
| 3–8 | six week rows |

- **Clamped to the band, never rejected.** A request below the natural floor
  clamps UP (a host asking for 10 columns receives 21, or 25 with the week
  gutter — more than asked), and a request above 63 clamps DOWN to
  `MAX_TOTAL_WIDTH`. `renderWidth()` is the oracle of that law.
- **A resize reaches the grid.** `Model::update()` consumes `WindowSizeMsg`
  (sugar-core's startup dispatch and every terminal resize) and refits the
  render width to the live column count: the terminal is the source of truth
  for size, so a shrink after `withWidth(120)` renders 60 columns, not 63
  cells of wrap garbage — and a wide terminal grows an unconfigured picker
  the same way. The week gutter is part of the total, so it comes off first:
  a resize to 60 on a `withShowWeekNumbers(true)` picker stores 56 and
  measures 60. The band law still wins at the edges (below 21 columns, or 25
  with the gutter, the grid renders its natural minimum), and a non-positive
  column count is a failed measurement, not a size, so the configured width
  stands. A bare (non-TEA) host owns the same arithmetic itself:
  `withWidth($cols)`, or `withWidth($cols - 4)` with the week gutter, then
  `renderWidth()` to confirm.
- **Height never clips or scrolls.** On a six-row region (rows 0–5 visible),
  rows 6–8 simply fall off the bottom — measuring the container is the host's
  duty; reserve nine rows (or place the widget in scrollable chrome).
- **The separator is box-drawing `─` (U+2500):** the grid assumes a UTF-8
  output charset and will mojibake on latin1/CP437 hosts.
- **The ISO week column renders LEFT**, shifting the seven-cell band four
  columns right — the geometry `hitTest()` mirrors, so coordinate math must
  use the same flag.

**Mouse seam.** `hitTest($col, $row)` maps a character coordinate of a
rendered view to the `DateTimeImmutable` under it, or `null` — header,
day-name row, separator, the week-number gutter, blank lead-in/trailing cells,
and out-of-band padding all answer `null` and never throw. It mirrors the
picker's week-column state (third argument overrides it), so a host with a
mouse-aware framework converts its click cells and hits this seam instead of
re-deriving the grid math; which coordinates are even clickable (chrome vs
content zone-marking) stays host-side. The seam also reads the picker's
configured week start, so a Monday-first grid hits Monday's column first.

**Precondition: paint from the same state you route clicks through.** The
`Model` click leg maps coordinates through `hitTest()` using the picker's
STORED geometry, while `Model::view()` forwards its explicit
`($width, $showWeekNumbers)` arguments straight to `DatePicker::view()`. A host
that paints `view(25, true)` over a picker stored with the week gutter OFF
renders a grid whose column geometry differs from what `hitTest()` assumes —
clicks land one to four columns off, with no warning. The ordinary
`withWidth()`/`withShowWeekNumbers()` path is safe (stored and rendered state
agree); only the explicit-arg `view()` can desync them, so pass the same
arguments to both, or set the state once and call `view()` argless.

P2-11: `Model::update` now consumes left `MouseClickMsg` directly: terminal
1-based SGR coordinates minus one are translated into the same 0-based view
space `hitTest` answers (layout hosts subtract the zone origin before
forwarding, mirroring the forms precedent); wheel, motion, release and non-left
buttons answer unchanged with zero events. A day click aims the cursor via
`moveToDate` then runs the Enter leg, so out-of-bounds clicks announce
`selection_refused` in parity with the keyboard.

Range selection by mouse is **click→click, not press-drag-release**: the v1
mouse seam is deliberately press-only (no drag state — the
`Model::applyClick` docblock), so each left click is exactly one keyboard
Enter and range mode walks the same three legs per click. The first click
arms the anchor; the second click on any in-bounds day completes the range,
and the pair is normalized rather than sequenced — a second click EARLIER
than the anchor swaps the two, so the ends may be picked in either order.
The trap is the third click: once a range is complete, another in-bounds
click does not extend it — it discards the finished range and arms the
clicked day as the anchor of a fresh one (the `range_restarted` event).
Chrome and blank cells never restart anything (they change nothing and
record nothing), and an out-of-bounds day only refuses as above; Escape
cancels a pending range and never the selection. A host that wants true
press-drag-release selection composes it from the public pieces —
`hitTest()` under its own press-drag-release stream feeding `withRange()`.

## Styling

Nine style setters accept bare SGR digit strings (e.g. `'7'`, `'1;31'`,
`'4;35'`) up to `SGR_MAX_LEN` (32 characters). The accept set and the decoder
are one enumerated truth (`SUPPORTED_SGR`): attributes `1`-`7` and `9`,
foregrounds `30`-`37`/`90`-`97`, backgrounds `40`-`47`/`100`-`107`. Anything
else — escape sequences, dangling delimiters, the extended-color introducers
`38`/`48` and `58`, the reset/off codes (`0`, `21`-`29`, `39`, `49`, `53`),
`8` (hidden) and out-of-table numbers — is refused loudly with the offending
code named, because a setter that silently dropped the code (or mis-read
`58;5;9` as blink+strike) would be a style lie. Blink `5`/`6` is accepted but
discouraged — prefer `1`/`4`/`7`; hosts with a reduced-motion lint should
avoid it:

```php
$picker = $picker
    ->withHeaderStyle('1;36')
    ->withDayNameStyle('1')
    ->withDayStyle('37')
    ->withTodayStyle('1;33')
    ->withSelectedStyle('1;32')
    ->withSelectedTodayStyle('1;33;44')
    ->withCursorStyle('7')
    ->withRangeStyle('4;35')
    ->withWeekNumberStyle('1;94');
```

Shipped defaults (the values a fresh picker renders with — the example above
deliberately overrides them):

| Setter                 | Default SGR | Renders as      |
|------------------------|-------------|-----------------|
| `withHeaderStyle`      | `'1;37'`    | bold white      |
| `withDayNameStyle`     | `'90'`      | bright black    |
| `withDayStyle`         | `null`      | ambient foreground |
| `withTodayStyle`       | `'1;32'`    | bold green      |
| `withSelectedStyle`    | `'1;36'`    | bold cyan       |
| `withSelectedTodayStyle` | `'1;33'`  | bold yellow     |
| `withCursorStyle`      | `'7'`       | reverse video   |
| `withRangeStyle`       | `'1;35'`    | bold magenta    |
| `withWeekNumberStyle`  | `'90'`      | bright black    |

There is no dedicated disabled-day style: every out-of-bounds day always
receives the built-in faint composition, layered onto whichever style the
chain above chose, and none of the nine setters influence it.

The plain-day slot is the one string-or-null setter: its `null` default leaves
the unselected, non-today, non-range bulk of the grid on the terminal's
ambient foreground (byte-identical to the pre-slot renderer), and a set value
clears back to ambient with `withDayStyle(null)` or `withDayStyle('')`.

## Accessibility and terminal fallbacks

The picker emits raw SGR unconditionally — nothing in this lib consults a
colour profile, honours `NO_COLOR`, or sniffs for dumb terminals. That policy
belongs to the host, and the seams are:

- **Strip host-side.** For text-safe output, pipe `view()` through the host's
  own ANSI stripper (sugar-core's `Ansi::strip` is the same seam the golden
  tests use), and run the optional `ColorProfile` ladder in the host framework
  — this widget prints digits and leaves the decision to the consumer.
  Stripped output is **layout-only**: every state signal (cursor, today,
  selected, range fill, range-edge underline, disabled faint) is an SGR
  attribute, so once the escapes are gone a pinned-today grid is byte-identical
  to plain text and carries zero state. A screen-reader or text-safe host must
  announce state from the `Model` → `EventStore` `PickerEvent` stream and the
  polling accessors (`selectedDate()`, `isSelecting()`, …), never from the
  stripped `view()`.
- **Monochrome at the source.** An empty style string is accepted and clears
  a slot to the terminal's ambient colour — dropping every attribute cue with
  it — so a colourless build re-points the eight colour-coded setters at
  attribute-only codes instead, e.g.
  `->withHeaderStyle('1')->withDayNameStyle('2')->withTodayStyle('1;4')`
  `->withSelectedStyle('3')->withSelectedTodayStyle('1;3')`
  `->withCursorStyle('7')->withRangeStyle('9')->withWeekNumberStyle('2')` —
  bold / faint / italic / underline / reverse / crossed-out stay
  distinguishable without any colour channel. The plain-day slot needs no
  re-pointing: its `null` default is already the ambient baseline. The week
  gutter is one of the nine: since `withWeekNumberStyle()` its `90` default
  is a re-pointable slot, not the hardcoded TrueColor escape it used to be.
- **Marginal contrast.** The shipped `90` bright-black `withDayNameStyle` and
  `withWeekNumberStyle` defaults are the lowest-contrast values; `37` or `97`
  are the suggested alternates on dark themes. On a light-background terminal the mirror holds:
  the shipped bold-white `1;37` header default — and `37`/`97` state colours
  generally — vanishes against a pale background, so prefer `30`/`1;30` for
  the header and day names and avoid `37`/`97` for state cells there.
- **Which cues survive a colorless display.** Three built-in attribute cues
  survive: the cursor's reverse block, the faint attribute on disabled days
  (faint composes onto the state colour rather than masking it, so a dimmed
  today keeps BOTH cues), and the range-edge underline — range start/end cells
  always receive an OR-ed underline so the endpoints stay distinguishable from
  the magenta fill. The faint and underline legs are hardcoded — no setter
  reaches them — so both survive a colorless build untouched; the cursor's
  reverse is the shipped default of a setter slot, so a host keeps that cue
  attribute-only by re-pointing `withCursorStyle('7')`, not because the
  attribute is unconfigurable (see the Monochrome bullet above).
  Green/cyan/yellow state colours alone do not survive.
  Where even that is not enough, `withoutToday()` (see Today anchor) removes
  the marker outright rather than faking suppression.
- **Blink.** Codes `5`/`6` decode but are discouraged (see Styling); hosts
  with a reduced-motion lint should avoid them.

### Embedding hazard: do not bind bare Ctrl chords to quit

NUL bytes and corrupted paste sequences arrive on many terminals as `Char`
messages with invented Ctrl chords (`rune=''`, `ctrl=true`). This widget's
`Model` is inert to them — unguarded keys are ignored and guarded keys refuse
loudly — but a host that maps "any Ctrl chord" to quit force-quits on every
garbage paste. Bind quit to a named key or an explicit, labelled chord.

## Keyboard handling

`handleKey()` is the non-TEA wire surface; `Model` is the TEA one. Both
channels' vocabularies, in one table (dp-10, printables added by dp-36):

| Action | `handleKey()` string (`KEY_*` value) | Model `KeyMsg` type |
|---|---|---|
| Move cursor | `left`, `right`, `up`, `down` | `KeyType::Left`/`Right`/`Up`/`Down` |
| First/last selectable day | `home`, `end` | `KeyType::Home`, `KeyType::End` |
| Select / arm or complete a range leg | `enter` | `KeyType::Enter` |
| Clear selection / cancel range | `esc` (BC wire value) or `escape` (sugar-core spelling) — both act | `KeyType::Escape` |
| Month back / forward | `pgup`, `pgdn` | `KeyType::PageUp`, `KeyType::PageDown` |
| Vim-style cursor moves | — (Model channel only) | bare lowercase runes `h`/`j`/`k`/`l` on `KeyType::Char` |
| Jump to today | — (Model channel only) | bare rune `t` on `KeyType::Char` |
| Toggle selection (no-move Enter) | — (Model channel only) | `space` — `KeyType::Space` or `KeyType::Char` with `rune=' '`; single mode only |
| Year back / forward | — (Model channel only) | bare lowercase runes `y`/`u` on `KeyType::Char` |
| Day selection (mouse, P2-11); range mode: second click completes, third restarts | — (no wire spelling) | `MouseClickMsg` with `MouseButton::Left` |

The same vocabulary ships as machine-readable rows via `Model::keymap()` —
keys label plus English action, sixteen rows including the mouse line; hosts
render their own localized help surface, and the grid bytes never change (help
stays host UI).

Unrecognized keys are surfaced through `error_log('datepicker: unknown key …')`
and leave the receiver unchanged (loud at integration time, state-safe at
runtime — no throw). The sink is injectable: `withUnknownKeySink($callable)`
routes the same diagnostic to a host logger and `withUnknownKeySink(null)`
restores `error_log`; either way the key is sanitized (control/NUL/ESC bytes
dotted out) and bounded to 64 characters before it reaches the sink. A TEA
application never needs to call `handleKey()`: the `Model` maps every `KeyType`
arm itself.

Honest limitations — four upstream features are deliberate divergences, not
omissions: (1) upstream's `Focus` enum, tab-cycling and per-focus arrows are
DROPPED here (single-cursor design, so no key vocabulary exists for them);
(2) upstream's replaceable-every-binding `key.Binding` seam is NOT ported —
the mapping is a fixed table (`KEY_*` constants plus the dp-36 printable
arms), and rebinding is a host-layer job: match the keys you want in your own
input reducer and call the public picker methods (`moveCursorLeft()`,
`goToNextMonth()`, `toggleSelection()`, …) or emit your own `KeyMsg`
equivalents — every action the fixed table can take is also a public method;
(3) there is no month-wrap on arrow keys and no typeahead year entry (arrows
clamp at the grid edge and can rest on empty lead-in/trailing cells, where
Enter is refused in every mode — dp-26); (4) upstream's `KeyMap` carried a
`Quit` binding, dropped here because quitting is the host's duty, not the
widget's — `Model::update()` returns a permanently-null command, and the
"Embedding hazard" section above spells out why a widget that emitted its own
quit would force-quit on a garbage paste.
Home and End land on the first/last
**selectable** day of the viewed month: the jump scans past dimmed
min/max-violating days, and a whole month outside the window leaves the cursor
in place. Chord policy: through the `Model`, the action keys Enter,
Escape, PageUp, PageDown and the printable bindings h/j/k/l/t/y/u/space are
host-reserved under ANY chord — Ctrl, Alt or Shift held — so a chat host's
Shift+Enter newline (or a terminal's Ctrl+L) is never hijacked, and a shifted
'H' is not silently a left arrow either. The arrows
and Home/End are the deliberate terminal-compatibility exception: they act bare
and chorded alike. `PageUp`/`PageDown` step one month on both channels;
`y`/`u` step one year through the `Model`, and larger jumps between months
and years go through the `goTo*()` methods.

## Events

`Model::new()` takes an optional `EventStore` as its second argument. When one
is attached, every state *transition* — a value change, never a flag edge — is
recorded as a typed event the host drains with `release()` after each update.
Each drained row has the fixed shape `array{type: string, payload: array, time: int}` —
`time` is whole epoch-seconds from the store's clock seam (real wall clock by
default; inject `EventStore::new(clock: …)` for deterministic tests).
Event kinds are `PickerEvent` constants; compare against the constants, never
hand-copied strings (a typo in a raw literal fails silently, a typo in a class
constant does not):

- **`PickerEvent::CURSOR_MOVED`** (`'cursor_moved'`) — payload `{index, date}`
  (`date` is `Y-m-d` or `null` on an empty cell) — the cursor index changed.
- **`PickerEvent::RANGE_STARTED`** (`'range_started'`) — payload `{date}`
  (`Y-m-d`) — range mode's first Enter armed the start (unset → set).
- **`PickerEvent::RANGE_RESTARTED`** (`'range_restarted'`) — payload
  `{from, to}`, where `from` is the dropped previous start and `to` the newly
  armed start: a third Enter on a completed range drops the finished end and
  re-arms the cursor's day (dp-09; `to` may equal `from` — dropping the
  completed end IS the transition).
- **`PickerEvent::RANGE_CLEARED`** (`'range_cleared'`) — payload `{from}` —
  range endpoints went from armed to fully cleared (Escape, pending or
  completed alike).
- **`PickerEvent::DATE_SELECTED`** (`'date_selected'`) — single mode: payload
  `{date}` when the selected day changed; range mode: `{date, rangeStart,
  rangeEnd}` when the end becomes non-null (the start-arming Enter is reported
  by `RANGE_STARTED`, not here).
- **`PickerEvent::DATE_CLEARED`** (`'date_cleared'`) — empty payload `{}` — the
  single-mode selection went from set to unset (Esc or a toggling Enter).
- **`PickerEvent::MONTH_CHANGED`** (`'month_changed'`) — payload
  `{year, month}` — the viewed month stepped (PageUp/PageDown); a step
  clamped by the bound months records nothing.
- **`PickerEvent::SELECTION_REFUSED`** (`'selection_refused'`) — payload
  `{date, reason}` — a bare Enter, or a bare Space through the single-mode
  toggle, could not select (dp-09, symmetric across modes since dp-26).
  `reason` is `out_of_bounds` (dimmed day under cursor,
  `date` carries it) or `empty_cell` (blank lead-in/trailing cell — the
  single-mode first-of-month fallback that could select a day up to six cells
  away is retired; `date` is null there). A chorded Enter or Space never
  acts, so it is never refused either.

Recording channel (settled ruling): the TEA `Model` is the *only* emitter.
`DatePicker::handleKey()` and the imperative methods are the non-TEA surface
and record nothing — a host driving the picker directly either wraps it in a
`Model` or diffs picker states itself; that asymmetry is the contract, not an
oversight.

The event census is now complete: range restarts, cancels, month steps and
refusals are all announced. Polling stays the authoritative channel — a
`SELECTION_REFUSED` is an announcement of an error state a host may surface
immediately, not a replacement for reading `selectedDate()`/`rangeStart()`/
`rangeEnd()` after each update.

## API surface

Beyond `DatePicker` itself, the shipped public classes are:

- **`PickerEvent`** — final const-only class: the eight recorded event kinds
  (`CURSOR_MOVED`, `RANGE_STARTED`, `RANGE_RESTARTED`, `RANGE_CLEARED`,
  `DATE_SELECTED`, `DATE_CLEARED`, `MONTH_CHANGED`, `SELECTION_REFUSED`) as
  the published wire vocabulary; see Events above.
- **`DateRange`** — an immutable start/end value object: constructed with
  `DateRange::new(?$start, ?$end)` (either endpoint may be null — an
  open-ended range carries a null `end`); promoted public
  readonly `$start`/`$end` plus `withStart()`/`withEnd()` clones;
  `contains($date)` (compares calendar days, timezone-safe — while the range is
  open-ended a null end admits every day from the start forward, the
  mid-selection caveat), `durationInDays(?$now = null)` (whole calendar days
  between the endpoints' wall dates — `2026-01-01` to `2026-01-03` returns `2`
  although the calendar span covers three days; **signed**: an inverted range
  returns the negative count while `contains()` still reads it as empty;
  optional clock seam: a null end measures against `$now`), and
  `isComplete()`.
- **`EventStore`** / **`EventStoreInterface`** — the host-facing transition
  channel: `record($type, $payload)`, `release()` (drain-and-clear),
  `hasEvents()`, `count()`, and a `__construct(?\Closure $clock = null)`
  deterministic-time seam for tests. It keeps a bounded ring of `MAX_EVENTS`
  (1000) and evicts the oldest records beyond that, so a host that never drains
  cannot grow memory without limit.
- **`Navigation::gridIndexToDate($index, $month, $year, $firstDayOfWeek = 0)`** —
  maps a raw grid index to a date, or returns `null` when the index is a
  lead-in/trailing cell outside the month's day range (the same semantics as
  `dateAtCursor()`); it throws when `month` is outside 1–12 or `year` is below 1,
  which the picker's view floor prevents from ever reaching it in normal use.
  The optional fourth argument is the week start the index belongs to (an
  out-of-range value clamps), and `Navigation::leadInCells($firstDow,
  $firstDayOfWeek)` is the single rotation law both it and the picker read: the
  number of blank cells before the 1st.
- **`Lang`** — the lib-internal i18n façade (extends the sugar-core base): it
  exists so `Lang::t()` resolves through this package's namespace and is not a
  host-facing API — consume translations by editing `lang/<code>.php`, never by
  calling into this class.
- **`Model`** — the TEA wrapper (`init()`/`update($msg)`/`view()`/
  `subscriptions()`). Its `update()` command is **always null** — a host learns
  the outcome by polling `picker()->selectedDate()`/`rangeStart()`/`rangeEnd()`
  after each update, never from a returned command. The messages it consumes
  are `KeyMsg`, left `MouseClickMsg` and `WindowSizeMsg` (the resize seam —
  see *Sizing for hosts*); everything else is ignored. The `EventStore` is a
  complete mirror — every transition the picker makes, range-mode cancel and
  restart paths included, all eight kinds (see Events above) — but it stays a
  convenience channel, so polling remains authoritative. The shared
  `Core\Model::view()` contract is argless, and it honours the picker's
  render state: configure width and the week-number column with
  `withWidth()`/`withShowWeekNumbers()` and every contract-driven render
  uses them; an explicit `picker()->view($width, $showWeekNumbers)` still
  wins per call (a null argument falls back to state either way).
- **`DatePicker::at($year, $month, $day = 1)`** — the positional-integer factory,
  the twin of `new(new DateTimeImmutable(...))` for a date held as data. It
  returns a picker viewing the resolved month with the cursor on the resolved
  day and **no selection** (`at()` seeds the view; Enter still applies it). Out
  of range is split by kind: `$month` outside 1–12 and `$year` outside the
  representable 0001–9999 window both throw, naming the offending value, because
  either would otherwise parse into a wrong-but-plausible adjacent period; an
  out-of-month `$day` is not an error and **normalizes** through the real
  calendar exactly as PHP's own parser does — `at(2026, 2, 30)` opens March 2026
  aimed at the 2nd, the same state `new()` reaches for `2026-02-30`, and
  `at(2026, 3, 0)` walks back to February 28th.
- **`DatePicker` accessors** — `minDate()`, `maxDate()`, `isRangeMode()`,
  `cursorIndex()`, `viewMonth()`, `viewYear()`, `firstDayOfWeek()`,
  `dateAtCursor()`, `today()` (the resolved today anchor; see Today anchor),
  `todayHidden()`, `hitTest()` (see Mouse seam), and
  `moveToDate()` (aim the cursor at an existing value — it never navigates: a
  date outside the viewed month re-aims the cursor at that month's first
  selectable day, so pair it with `setTime()` for off-view jumps).
- **Naming** — camelCase is the house API (AGENTS.md). The picker's verbs
  and accessors are declared in camelCase (`goTo*()`, `setTime()`,
  `move*()`, `selectDate()`, `clearDate()`, `toggleSelection()`,
  `selectedDate()`, `isSelecting()`, `cursorIndex()`, `viewMonth()`,
  `viewYear()`, `view()`, `with*Style()`) alongside the `with*()`/`without*()`
  builders, `handleKey()`, `rangeStart()`, `rangeEnd()`, `isRangeMode()`,
  `minDate()`, `maxDate()` and `dateAtCursor()`. They were originally
  declared PascalCase mirroring upstream bubble-datepicker; the rename keeps
  every PascalCase call site working unchanged because PHP method resolution
  is case-insensitive — the old spellings are deprecated in guidance, not in
  dispatch; the full pair table below is the human copy, and
  `ReadmeKeyboardTableDriftTest` enforces set-equality with its
  machine-readable source, `ApiAliasTest::aliasProvider()`. There is
  still no `setRangeMode()`: the shipped spelling is `withRangeMode()`;
  `Model::view()` stays lowercase because that is the sugar-core contract.

| Deprecated PascalCase | Canonical camelCase |
|---|---|
| `GoToPreviousMonth()` | `goToPreviousMonth()` |
| `GoToNextMonth()` | `goToNextMonth()` |
| `GoToPreviousYear()` | `goToPreviousYear()` |
| `GoToNextYear()` | `goToNextYear()` |
| `GoToToday()` | `goToToday()` |
| `SetTime()` | `setTime()` |
| `MoveToDate()` | `moveToDate()` |
| `MoveCursorLeft()` | `moveCursorLeft()` |
| `MoveCursorRight()` | `moveCursorRight()` |
| `MoveCursorUp()` | `moveCursorUp()` |
| `MoveCursorDown()` | `moveCursorDown()` |
| `SelectDate()` | `selectDate()` |
| `ClearDate()` | `clearDate()` |
| `ToggleSelection()` | `toggleSelection()` |
| `SelectedDate()` | `selectedDate()` |
| `IsSelecting()` | `isSelecting()` |
| `CursorIndex()` | `cursorIndex()` |
| `ViewMonth()` | `viewMonth()` |
| `ViewYear()` | `viewYear()` |
| `View()` | `view()` |
| `WithHeaderStyle()` | `withHeaderStyle()` |
| `WithDayNameStyle()` | `withDayNameStyle()` |
| `WithTodayStyle()` | `withTodayStyle()` |
| `WithSelectedStyle()` | `withSelectedStyle()` |
| `WithSelectedTodayStyle()` | `withSelectedTodayStyle()` |
| `WithCursorStyle()` | `withCursorStyle()` |
| `WithRangeStyle()` | `withRangeStyle()` |

## Internationalization

Day abbreviations and month names resolve through the shared sugar-core i18n
lookup (`Lang::t`): keys `day.0`–`day.6` (Sunday-first), `month.1`–`month.12`,
and the header template `header => '{month} {year}'` live in `lang/en.php`,
which is the source of truth. `{month}` and `{year}` are protected placeholder
tokens: a locale may reorder them (`'{year}年{month}月'`-style) but never drop or
rename them, and `LangCoverageTest` enforces both tokens in every shipped
file. Seventeen locales ship:
`ar`, `cs`, `de`, `en`, `es`, `fr`, `it`, `ja`, `ko`, `nl`, `pl`, `pt`, `pt-br`,
`ru`, `tr`, `zh-cn`, `zh-tw` — the recommended set from `LOCALES.md`. The
lookup ladder is exact → base → `en` → raw, so a new locale is just another
`lang/<code>.php` file carrying the same key set. Every shipped file — not
merely English — is machine-checked by `LangCoverageTest`, which closes the
ladder hole where a missing or partial locale file could hide behind the
English fallback: its glob walk over the real files goes red instead. The
check is a value-side one, not only a structural one: every locale's
`day.0`–`day.6` values must match a pinned Sunday-first roster row, index 0
being that locale's own Sunday name, so a translated file that seats the week
Monday-first or repeats a name goes red even though every key and width stays
in budget. The budgets ride the same gate: `day.*` values fit the 3-column cell
budget (an oversized name is clipped to its own slot at render time, never
overwriting the next column), `month.*` fit the 16-column header budget (the
natural 21-wide floor minus the year slot), and the `day.0`–`day.6` positional
Sunday-first order is pinned.

The keys are POSITIONAL: `day.0` is the locale's Sunday name and `day.6` its
Saturday name, because the index is PHP's `date('w')` weekday number. That
identity is what `LangCoverageTest` pins, and it is independent of where the
week is cut — `withFirstDayOfWeek(int)` rotates which weekday the LEFTMOST
column shows (default `0`, Sunday), and the rotation moves whole columns, so a
Monday-first culture ships its positional catalog unchanged (`de` keeps
`day.0 = 'So'`) and simply opens its week on `Mo`. Translating a file changes
the labels, never the layout; writing `day.0` = Monday is still a corrupted
catalog and the roster arm still goes red.

The knob is an extension, not a parity restoration: the design antecedent is
Sunday-only, and `lang/en.php` had named a week-start setter as a ship
precondition while all seventeen locales shipped. That precondition is now met
(dated flip, 2026-12-21), and it closes the class of bug the precondition was
written for: a Monday-first host no longer has to re-seat positional values to
get its own calendar, because re-seating them is precisely the corrupted
catalog the value-side roster pins exist to catch.

## Shared foundations

- **[sugar-cellbuffer](https://github.com/sugarcraft/sugar-cellbuffer)** — month grid
  rendered as a 7-column × N-row `Buffer`; the day cells are laid out by
  `DatePicker`, and `Buffer::toAnsi()` serializes them to canonical ANSI SGR output.
- **[sugar-core](https://github.com/sugarcraft/sugar-core)** — `Util\Width` is the
  canonical display-width oracle (the picker delegates its cell placement
  widths to it); `I18n\Lang` powers the translations above.
- **[sugar-testing](https://github.com/sugarcraft/sugar-testing)** — golden-file
  snapshot tests via `assertGoldenAnsi()` pin canonical month layouts.

## Examples

```sh
php examples/basic.php         # single-mode walk: navigate, move, select
php examples/constraints.php   # min/max bounds: refused and accepted Enter legs
php examples/interactive.php   # real Program loop: scripted KeyMsgs through update(), EventStore transcript
```

The third example, `examples/interactive.php`, mounts `Model` inside a
sugar-core `Program` loop and feeds it a fixed script of `KeyMsg`s — the
runnable reference for how a live keystroke travels through `update()`. It
ends by printing the drained `EventStore` transcript plus the final grid, so
the event wiring is verifiable without a TTY. Every transcript line is a
byte-for-byte store event (`cursor_moved`, `date_selected`, `date_cleared`,
`range_started` appear in this script — four of the eight kinds); the only
other line is the host's mode switch, prefixed `[host]` so it can never be
mistaken for a fifth wire event. The loop reads from a held-open socket pair
rather than STDIN, because `Program` turns a real stdin EOF into a
cooperative quit that would truncate the script mid-run.

Run them from the lib root; from a standalone clone of the split repo, run
`composer install` first so the sibling `sugarcraft/*` packages resolve.

## License

MIT

## Credits & inspiration

Design antecedent: [EthanEFung/bubble-datepicker](https://github.com/EthanEFung/bubble-datepicker); SugarCraft is developed as a native PHP project.
