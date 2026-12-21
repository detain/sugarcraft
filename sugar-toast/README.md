<img src=".assets/icon.png" alt="sugar-toast" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-toast)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-toast)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-toast?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-toast)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarToast

sugar-toast — a floating alert notification component for terminal UIs on PHP 8.3+. Alerts composite over the host's background frame at one of nine anchor positions and never block input.

## Features

- **9 positions**: TopLeft, TopCenter, TopRight, BottomLeft, BottomCenter, BottomRight, MiddleLeft, MiddleCenter, MiddleRight
- **4 alert types**: Error, Warning, Info, Success — severity carried by icon + color (add `withAccessibleText()` for a plain-text word; box shape and border glyphs are the same across types)
- **Dynamic width**: full `maxWidth` by default; auto-fit to content engages ONLY via the fit-content master switch — `withFitContent(n)` (or its BC alias `withMinWidth(n>0)`) — and `withFixedWidth()` disengages it. A floor above the cap is meaningless: the cap wins (no throw — the doors cannot see each other). Stacked boxes then anchor at ragged per-message offsets (shrink-to-fit vs stack-alignment trade)
- **Symbol sets**: NerdFont (icons), Unicode (symbols), Ascii (plain text end
  to end). Ascii routes the whole frame through ASCII: icons `[E]` `[W]` `[I]`
  `[S]`, borders `+ - |` and the progress bar `# .`. NerdFont and Unicode keep
  the rounded box-drawing frame (`╭ ─ ╮ │ ╰ ╯`) and block bar (`█ ░`).
- **Auto-dismiss**: time-based expiry, pruned by the host tick
- **Multiple alerts**: queue of toasts rendered in order
- **Progress toasts**: inline progress bar (renders 0–100%; pass 0.0–1.0)
  beneath the message body
- **Accessible text mode**: `withAccessibleText()` names the severity in words and prints progress percentages — a text channel beside the frame's color/glyph language (WCAG 1.4.1) — recommended for any host whose output may be read as plain text (screen readers, copy-paste, log extraction); see Accessibility
- **Action buttons**: `[Label]` buttons attached to an alert with closure callbacks
- **Styled alerts**: per-alert background/foreground/border color overrides
- **History log**: immutable, bounded record of dismissed, overflow-evicted and refused (DropNewest) alerts (default cap 100)
- **Pure renderer**: outputs ANSI strings; works with any TUI framework
- **Accessibility environment variables**: `REDUCE_MOTION`/`PREFERS_REDUCED_MOTION` drop blink; `NO_COLOR`/`CLICOLOR=0` drop all color bytes (renderer palette, custom alert colors, inline message SGR); `CLICOLOR_FORCE` overrides
  - The gates are deliberately not spec-literal — a literal `NO_COLOR=0` counts as unset (suppression off), and `CLICOLOR` must read exactly `0` to drop color (`CLICOLOR=00` keeps it); the divergence law lives in the color-decision docblock
  - Environment-only checks — sugar-toast composites for its host and never probes a TTY itself

## Install

```bash
composer require sugarcraft/sugar-toast
```

## Quick Start

```php
use SugarCraft\Toast\{Position, Toast, ToastType};

$toast = Toast::new(50)  // max width 50
    ->withPosition(Position::TopRight)
    ->withDuration(10.0);  // seconds

// Add alerts
$toast = $toast->alert(ToastType::Success, 'File saved!');
$toast = $toast->alert(ToastType::Error, 'Connection failed');

// Render into a viewport
$bg = str_repeat("background content\n", 20);
echo $toast->view($bg);
```

Nothing surprising in the defaults:

| Default | Value |
|---|---|
| position | `TopLeft` |
| `maxWidth` | 50 |
| `minWidth` | 0 (auto-fit off; fit-content engages only via `withFitContent(n)` / its BC alias `withMinWidth(n>0)`, and a floor above the cap is meaningless — the cap wins) |
| `duration` | `null` — alerts persist until dismissed; persistence is the explicit `Alert::$persistent` sentinel, not a magic `null` expiry |
| `allowEscToClose` | true |
| `maxConcurrent` | `null` (unbounded) |
| overflow | `DropOldest` |
| history limit | 100 |
| symbol set | `Unicode` |

Note the one thing the quickstart does not show: an expiry never fires on its
own. sugar-toast keeps no timers — a timed alert leaves the screen at the next
rendered frame after its instant (rendering draws only live alerts; the queue
itself is pruned on writes and by the public `pruneExpired()` door), so a live
program needs a repaint tick. The [Loop Integration](#loop-integration)
section wires exactly that. The bundled demos — `examples/basic.php`,
`examples/types.php`, `examples/accessibility.php` and `examples/actions.php`
— show the core surface running: positions, types, symbol sets, durations and
`ttl`, the accessibility knobs, progress update-in-place, action buttons with
their hit-test rects, the `[+N more]` action fold and a custom type registry.
They are not the whole door count: `compositeInto(Buffer)`, `frame()` with its
`placeAt()`, and the history log are documented below and pinned by the suite,
but no runnable demo exercises them.

## Alert Types

```php
ToastType::Error
ToastType::Warning
ToastType::Info
ToastType::Success
```

One deliberate divergence from upstream (dated 2026-12-16): bubbleup's four
built-ins are Info, Warning, Error, **Debug** — this type set ships
**Success** in place of Debug, because an alert queue has no log-level filter
to route a Debug case into while "operation completed" is a message hosts
surface. The upstream spelling is one registry entry away: an
`AlertTypeDefinition` keyed `debug`.

Each type also provides a localized label via `ToastType::label()` (e.g.
`ToastType::Success->label()` → `"Success"` in English).

`ToastType` is string-backed: all four cases are backed by their lower-case
names (`Error` → `'error'`, and likewise `warning`, `info`, `success`), so
`->value` is safe to persist or to match against a wire string. `alert()`
accepts either a `ToastType` enum case or a case-insensitive string
(`"error"`/`"ERROR"`, `"warning"`, `"info"`, `"success"`). Passing an unknown
string throws `InvalidArgumentException` unless a registry resolves it.

**Custom alert types** ride a registry value, mirroring bubbleup's
`RegisterNewAlertType(AlertDefinition{Key, ForeColor, Prefix})` without its
process-global state (every `Toast` here is immutable):

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Toast\{AlertTypeDefinition, AlertTypeRegistry, Toast, ToastType};

$registry = AlertTypeRegistry::new()->with(
    AlertTypeDefinition::new('deploy', '🚀', Color::hex('#a855f7'), base: ToastType::Success)
);
$toast = Toast::new()->withTypeRegistry($registry)->alert('deploy', 'v2.4 is live');
```

A definition carries the `key`, the header `prefix`/glyph, an optional icon
`color`, and a `base` built-in that supplies what a definition cannot own:
the translated severity word under `withAccessibleText()` and the ASCII
fallback letter (override either with `label:` / `asciiPrefix:`; under
`SymbolSet::Ascii` the base's `[S]`-style prefix shows unless you set
`asciiPrefix`). String types resolve registry-first, then the four built-ins,
so a definition keyed `error` re-skins the built-in. An unregistered unknown
string still throws `InvalidArgumentException` naming the known keys. Keys are
`[a-z][a-z0-9_-]*` (lookups are case-insensitive); prefixes are validated
(no control or private-use characters, at most 8 cells) because they are
spliced into the painted frame. The resulting `Alert` carries the definition
in `->definition`; its `->type` is the base severity.

## Positions

```php
Position::TopLeft
Position::TopCenter
Position::TopRight
Position::BottomLeft
Position::BottomCenter
Position::BottomRight
Position::MiddleLeft
Position::MiddleCenter
Position::MiddleRight
```

## Overflow & Concurrency

```php
Overflow::DropOldest  // remove oldest alert to make room (default)
Overflow::DropNewest  // discard the new alert, filing it into history (never silently lost)
Overflow::Enqueue     // allow queue to exceed maxConcurrent
```

Control the maximum number of concurrent alerts with `withMaxConcurrent(int|null)`:

- Pass an integer `>= 1` to cap the queue size — `0` and negatives throw
- Pass `null` for unlimited (default) — expired alerts still leave the queue on
  the next write, but persistent (non-expiring) alerts accumulate until the
  host calls `clear()` or `dismiss()`

When the cap is reached, the configured `Overflow` strategy determines
behavior. `Enqueue`'s surplus is NOT transient: persistent (non-expiring)
alerts accumulate in the queue and stay there until the host clears or
replaces them, so under `Enqueue` the queue length only ever grows.

Per-alert SIZE is bounded too: `Toast::MAX_MESSAGE_CELLS` (fixed at 8 192)
truncates an over-long message with a visible `" …[truncated]"` marker, and
`Toast::MAX_ACTIONS_PER_ALERT` (fixed at 64) paints only the first 64 buttons
— the rest fold into a pressable `"[+N more]"` row that is a rect in `actionRects()` (flagged by a non-zero `fold`) and expands through `expandAt()` / `withActionsExpanded()` up to `Toast::MAX_EXPANDED_ACTIONS` (512); past that ceiling it is dim bracketless prose again. The caps bind the RENDER
only: the full message text and the complete action list still ride the
`Alert` into history and `activeAlerts()`, so nothing is silently lost to a
host that reads the data instead of the pixels.

## Stacking & The Frame

The frame is `max(background rows, viewportHeight)` rows tall and a stack
never outgrows it. The fold-to-fit legs of these laws are pinned by
`ToastStackingRecoveryTest`.

- **Whole boxes while they fit.** When the boxes cannot be painted inside that
  canvas WITHOUT overlapping, `view()` keeps whole boxes and folds the rest
  into one dim `+N hidden` row at the far end of the stack (locale-aware, the
  `hidden` lang key).
- **The overflow policy picks the survivors.** `DropNewest` keeps the oldest,
  every other policy keeps the newest — and at least one box always paints (an
  alert taller than the canvas is the host's to size).
- **The keep-rule is queue order and nothing else.** No severity or priority
  term enters the choice, so under the default `DropOldest` policy an `Error`
  pushed first CAN be the thing behind `+N hidden` while two later `Info`s
  paint: the visible hierarchy inverts severity with no hint on screen.
- **Hidden is not dismissed.** Hidden alerts stay in `activeAlerts()` and
  return when the stack shrinks, and `actionRects()` `alertIndex` values stay
  in `activeAlerts()` space across a fold — nothing is lost to a host that
  reads the data instead of the pixels.
- **Tolerate the inversion by capping or resurfacing.** Hosts that cannot
  tolerate it cap `withMaxConcurrent()` so the stack always fits the canvas, or
  dismiss-and-resurface: `dismiss()` the stack, `clear()` to resume queueing,
  then re-`alert()` the critical message so it paints again.
- **A stack that fits is unchanged.** It paints byte-for-byte as it always did,
  and the fold row carries no button and never lands in `actionRects()`.
- **Middle anchors pile UP from the center**, so a middle stack stops fitting
  well before its height reaches the canvas (that is where the old pile-up
  occlusion lived) and folds earlier than the top/bottom families.
- **Expiry reflow still MOVES surviving boxes** (no stable anchors), so hosts
  with accessibility-critical stacks should cap `maxConcurrent` or use
  `Enqueue` deliberately — its surplus drains only as timed alerts expire: with
  persistent alerts the queue never drains on its own.

Four placement laws ride the same geometry:

- **`view()` bounds the canvas before allocating it.** Each dimension must lie
  in `1..Toast::MAX_VIEWPORT_DIMENSION` (4 096 cells) and the product must fit
  `Toast::MAX_VIEWPORT_CELLS` (1 000 000 cells), or an
  `InvalidArgumentException` is thrown before any allocation — the frame is a
  real `width × height` cell grid, so bogus winsizes fail loud instead of
  exhausting memory. The ceilings are re-checked on the DERIVED frame pair
  too: the frame grows with the background's line count and with a single
  over-tall box, so a 20k-line background string fails loud through the same
  catchable door instead of allocating past the caps.
- **The single-box growth rule.** Fold-to-fit arms for MULTI-box stacks only,
  so ONE alert taller than the canvas GROWS the frame (a 42-row box on an
  8-row viewport is the published behavior, not a defect): the box, not the
  viewport, sets the height. `withMaxBoxHeight(?int $rows = null)` is the
  opt-in ceiling: an over-tall box keeps its header rows and its tail is
  replaced by one dim `+N hidden` fold row, so no single box outgrows
  `$rows`; the clipped content still rides the Alert in `activeAlerts()` and
  `history()`, and the default `null` keeps every existing frame
  byte-identical.
- **Boxes that cannot fit ellipsize with `…`.** On very narrow frames the drop
  clears the whole styled prefix — icon and the accessible severity word
  (`withAccessibleText()`) go together, with the line indent — and
  message/action content degrades instead of vanishing. One carve-out: under
  color suppression a box too narrow for the icon keeps the bracketless
  severity letter (`E`, one cell) beside the message — the zero-channel
  retreat — and at an inner width of one cell even that letter goes, the
  message owning the cell (see Accessibility).
- **`Position::xOffset()` is honest about oversize.** Its right/center arms go
  **negative** when a box is wider than the viewport; `view()` clamps with
  `max(0)`, and hosts calling the accessor directly must clamp the same way.

## Persistent Alerts

By default, alerts inherit `withDuration()` for auto-dismiss timing. A `null`
`$expiresAt` means "use the default", not "never expire" — persistence is its
own explicit sentinel on `Alert`. To get a persistent alert that never expires
automatically, either keep the toast's duration unset (the default, or
`withDuration(null)`) so queued alerts inherit nothing, or mark the alert
itself persistent — `withCancelledExpiry()` and its deprecated alias
`withoutExpiry()` (kept working until 2.x) set the sentinel. The sentinel reaches the queue through `push()` alone:
`alert()` and `progressToast()` build fresh non-persistent alerts, so on a
toast with `withDuration()` configured they inherit an expiry whatever the
intent — cancel one after the fact with `cancelAlert()`. `push()` skips
duration inheritance for a sentinel-carrying alert, so the escape hatch works
even on a toast that has `withDuration()` configured:

```php
$toast = Toast::new(50)->withPosition(Position::TopRight)->withDuration(5.0);
$toast = $toast->alert(ToastType::Info, 'Connected');       // expires in 5 s — inheritance works
$toast = $toast->push(Alert::new(ToastType::Info, 'Pinned')->withCancelledExpiry()); // escape hatch: survives anyway

// Per-alert escape hatch from an inherited expiry — persistent is explicit,
// so push() will NOT re-arm the toast's duration on this alert:
$alert = Alert::new(ToastType::Info, 'Connected')->withCancelledExpiry();
$toast = $toast->push($alert);
```

Note the trap the recipe sidesteps: its first line arms `withDuration(5.0)`,
so the pinned boxes survive through the sentinel path, not through a quiet
duration. On a toast that has `withDuration()` armed, a plain `alert()`
inherits an expiry the moment it queues — a sticky box quietly self-destructs
on the inherited timer unless you take the sentinel path above (`push()`
exempts a `withCancelledExpiry()` alert from duration inheritance) or release
the duration with `withDuration(null)`.

**The queueing doors take two expiry knobs.** `$expiresAt` is an *absolute*
epoch instant (`microtime(true)` space): a duration-shaped (sub-epoch) value
is born expired and NAN/INF never expire — the duration-shaped instant and
the non-finite values are each refused outright, not honored in silence. `$ttlSeconds` is the *relative* form: the door resolves
it against the current clock itself, and the two knobs are mutually exclusive
— passing both throws, naming both parameters. With neither, the door
inherits `withDuration()`; with one, the alert carries exactly what you gave
it (`null` duration + no knob = never expires).

The `Alert` constructor itself accepts a `persistent` flag alongside an
explicit `$expiresAt`: it takes the pair without complaint, but the
sentinel wins — `isExpired()` short-circuits on persistence, so the stored
timestamp stays unread while the flag stands.

A later `withExpiry()`/`withExtendedExpiry()` on a persistent alert clears the
sentinel (asking for a timer is asking for a timer). `Toast::cancelAlert()`
routes through the same sentinel.

**Why `Alert` has no `$XSet` companions.** Nullable fields (`expiresAt`,
`progress`, the three colors) deliberately carry no "was it set?" flags: where
null and unset would be observably different the lib already pairs a real state
flag (`persistent` beside `expiresAt`), and for `progress` and the colors the
two states render identical bytes. This is a pinned, deliberate divergence from
the house sentinel rule, not an oversight — see `AlertTest`.

Persistent alerts never expire, so `pruneExpired()` cannot remove them — take
them down with `dismiss()` (files EVERY queued alert into the history log —
including ones already expired but not yet pruned — and stops
rendering until you `clear()`) or `clear()` (drops the queue without
recording). While dismissed, the queueing doors `alert()`, `progressToast()`
and `push()` throw; call `clear()` first. The queue-editing doors do not
check the flag — `removeAlert()`, `pruneExpired()`, `cancelAlert()` and
`extendAlert()`/`extendAll()` operate on the emptied queue and no-op
silently on a dismissed instance.

### Expiry at a glance

Five doors, one concept, three clock anchors. This table is the single truth
every expiry docblock points at; where a door refuses a value, the refusal
wording is shared (`Alert::EXPIRY_RULE` for absolute epochs,
`Alert::TTL_RULE` for relative seconds).

| Door | Clock anchor | Space | `null` means |
|---|---|---|---|
| `Toast::withDuration(?float)` | — (instance default) | relative seconds | no auto-dismiss — the default; queued alerts inherit nothing |
| `alert()` / `progressToast()` `$expiresAt` | wall clock, read at the door | absolute epoch (`microtime(true)` space) | INHERIT `withDuration()` — NOT "never expires" |
| `alert()` / `progressToast()` `$ttlSeconds` | the door resolves it | relative seconds, stored as an absolute epoch | knob not supplied; supplying BOTH knobs throws |
| `Toast::push(Alert)` | push time | arms a deferred `Alert::withTtl()` lifetime; ttl beats duration | a plain alert with no expiry of its own inherits `withDuration()` — unless it carries the persistent sentinel |
| `Alert::withExpiry(float)` | call time ("now") | relative, stored as an absolute epoch | — (no null form: finite seconds above 0) |
| `Alert::withExtendedExpiry(float)` | call time | relative RESET, not a push-back | — |
| `Alert::withTtl(float)` | push time (deferred) | relative, armed only when queued | — |
| `Alert::withCancelledExpiry()` (deprecated alias `withoutExpiry()`) | — | persistent sentinel | never expires |

Param order at the queueing doors: `$expiresAt` is the 3rd positional
parameter and `$ttlSeconds` the 6th — they sit on either side of `$actions`
and `$id`, not adjacent; prefer named arguments when either knob is set.

## Loop Integration

Expired alerts leave the queue on every write (`alert()`/`progressToast()`/
`push()`), and `pruneExpired()` removes them explicitly — but a quiet queue with
no incoming writes still needs something to *call* it. Rather than poll on a
fixed interval, ask the toast when the next prune is due and
schedule a single timer for exactly that moment:

```php
use SugarCraft\Core\Cmd;
use SugarCraft\Core\Msg;

final class RepaintMsg implements Msg {}  // host-defined: sugar-toast ships no
                                          // message class of its own
$delay = $toast->secondsUntilNextExpiry();  // seconds until the soonest expiry, or null
if ($delay !== null) {
    // sugar-core's one-shot timer: Cmd::tick(float $seconds, \Closure $produce)
    // where $produce MUST return the Msg to dispatch into update() — a null
    // (or empty) body dispatches nothing, and the chain dies at the first expiry.
    $cmd = Cmd::tick($delay, static fn (): Msg => new RepaintMsg());
}
```

The tick is one-shot, so the host re-arms from inside `update()` — that is also
where the expired alert actually leaves the screen (the returned model renders
the frame without it):

```php
if ($msg instanceof RepaintMsg) {
    $this->toast = $this->toast->pruneExpired();
    $next = $this->toast->secondsUntilNextExpiry();
    return [
        $this,
        // Reschedule for the new soonest expiry; when nothing is left to
        // expire there is nothing to arm (null = no timer).
        $next === null ? null : Cmd::tick($next, static fn (): Msg => new RepaintMsg()),
    ];
}
```

- **`nextExpiry(): ?float`** — the soonest expiry instant (seconds since epoch)
  among queued alerts that auto-dismiss, or `null` if none expire. May be in the
  past when an alert is already due. Expiry is read from the wall clock
  (`CLOCK_REALTIME`), so a system clock step — an NTP sync, for instance — can
  stretch or cut an alert's on-screen lifetime.

- **`secondsUntilNextExpiry(): ?float`** — the same as a delay from now, clamped
  to `>= 0.0` (an already-due alert yields `0.0`), or `null` if nothing expires.

`tickCmd(): ?\Closure` packages that recipe: it is the `Cmd::tick()` for the
soonest live expiry, delivering a `ToastTickMsg` (its `at` is the instant it
was scheduled for), or `null` when no live alert is waiting to expire — so a
quiet queue arms nothing, and a queue whose timed alerts have all expired
arms nothing either. Return it after every toast change and re-ask on the
tick:

```php
use SugarCraft\Toast\{Alert, Toast, ToastTickMsg, ToastType};

$toast = Toast::new()->push(Alert::new(ToastType::Error, 'Disk full')->withTtl(3.0));
$cmd = $toast->tickCmd();   // fires in 3 s with a ToastTickMsg

// in update():
if ($msg instanceof ToastTickMsg) {
    $this->toast = $this->toast->pruneExpired();
    return [$this, $this->toast->tickCmd()];   // null once nothing is left to expire
}
```

`Alert::withTtl(float $seconds)` is the relative lifetime for a pre-built
alert: the clock starts when `push()` queues it, not when the alert is built
(that is `withExpiry()`), and it overrides the toast's `withDuration()`.

A host that keeps its frame as a sugar-cellbuffer `Buffer` paints the toast
layer straight into it with `compositeInto(Buffer $buffer): Buffer` — the
same boxes on the same cells `view()` paints for that canvas, with no
background string to re-parse; the buffer keeps its size, so a box taller
than it is clipped.

```php
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\Toast\{Position, Toast, ToastType};

$host    = Buffer::new(80, 24);             // the host's live cell grid
$painted = Toast::new(50)                   // compositeInto returns a NEW Buffer;
    ->withPosition(Position::TopRight)      // $host is never mutated
    ->alert(ToastType::Error, 'Connection lost')
    ->compositeInto($host);
echo $painted->toAnsi();                    // the cells view() would have painted
```

## Internationalization

Every user-facing string the renderer emits — type labels, the `+N more` action
fold, the `…[truncated]` message marker and the `+N hidden` stack fold — is
internationalized via `SugarCraft\Toast\Lang::t()`; host-supplied message and
label text passes through untouched. All translatable strings live as bare keys
in `lang/en.php`; the `toast` lookup namespace is baked into `src/Lang.php`,
not a nesting level inside the arrays. Border and bar glyphs are not text and
stay locale-neutral. The English bytes are pinned by the cap tests; every other
locale is pinned by the locale-parity guard (`LangCoverageTest`).

**Available keys** (`lang/en.php`):

| Key               | Default string                    | Parameters   |
|-------------------|-----------------------------------|--------------|
| `type.info`       | `Info`                            | —            |
| `type.warning`    | `Warning`                         | —            |
| `type.error`      | `Error`                           | —            |
| `type.success`    | `Success`                         | —            |
| `dismiss`         | `Press Escape to dismiss`         | —            |
| `count`           | `Notifications: {count}`          | `{count}`    |
| `more`            | `+{count} more`                   | `{count}`    |
| `truncated`       | `…[truncated]`                    | —            |
| `hidden`          | `+{count} hidden`                 | `{count}`    |

> **Note:** The `dismiss` and `count` keys are provided as convenience strings
> for host-rendered dismiss-hint and counter UI. They are **not** emitted or
> rendered by `view()` itself — the library outputs only the alert overlay.

`lang/` ships every LOCALES.md code (17 files: en, fr, de, es, pt, pt-br,
zh-cn, zh-tw, ja, ru, it, ko, pl, nl, tr, cs, ar); keys and `{count}` placeholders are
contract — only values translate. To add one, copy `lang/en.php` to
`lang/<code>.php` and translate the values. The lookup chain follows
`SugarCraft\Core\I18n\T`: exact locale → base language → `en` → raw key.
That chain makes a new key a mandatory two-part step, with two distinct
failure modes: a key missing from `lang/en.php` renders as its raw key in
every locale, while a key missing from one of the other 16 locale files
renders the English fallback instead of a translation — silently.

**Using the façade:**

```php
use SugarCraft\Toast\Lang;
use SugarCraft\Toast\ToastType;

$label   = ToastType::Error->label();             // 'Error' (i18n-aware)
$prompt  = Lang::t('dismiss');                     // 'Press Escape to dismiss'
$counter = Lang::t('count', ['count' => 3]);       // 'Notifications: 3'
```

**Adding new translatable strings:**

```php
// In any source file:
use SugarCraft\Toast\Lang;

// Simple key:
$msg = Lang::t('dismiss');

// With placeholder:
$counter = Lang::t('count', ['count' => $n]);
```

## Progress Toasts

Add a progress bar beneath the message body using `progressToast()`. Pass a
stable `id` and re-queuing with the same id **updates the box in place** —
without it, every tick appends another box, and on the default unlimited
concurrency the queue leaks a fresh toast per frame:

```php
use SugarCraft\Toast\{Toast, ToastType};

$toast = Toast::new();
$toast = $toast->progressToast(ToastType::Info, 'Downloading...', 0.65, id: 'download');
// Re-render as progress updates — same id, same box, replaced at its slot:
$toast = $toast->progressToast(ToastType::Info, 'Downloading...', 0.80, id: 'download');
// Finished — retire it without filing a dismissal in history:
$toast = $toast->removeAlert('download');
```

An id-carrying re-queue replaces the live alert at its queue position (order
among siblings preserved), bypasses the overflow policy and never consumes an
extra `maxConcurrent` slot — it is an update, not an append. Each tick
re-inherits the expiry, so a progress bar whose host stopped ticking
eventually expires on its own instead of freezing on screen forever.
`alert()` and `push()` accept ids too; `removeAlert(string $id)` retires a
single alert by identity. `progressToast()` accepts the same `$expiresAt` and
`$ttlSeconds` overrides as `alert()`. The progress value (0.0–1.0) is clamped on attach
(`withProgress()`) and again at render; the `Alert` constructor itself
refuses only non-finite values and stores everything else as given. `NAN`/`INF` are refused with
an `InvalidArgumentException` rather than rendering a lying bar.

## Action Buttons

Attach clickable buttons to an alert. Either build an `Alert` and enqueue it
with `push()`, or pass `actions:` to `alert()` directly:

```php
use SugarCraft\Toast\{Action, Alert, Toast, ToastType};

$toast = Toast::new();
$action = Action::new('Retry', function (): void {
    // reconnect logic here
});

$alert = Alert::new(ToastType::Error, 'Connection lost')
    ->withActions([$action]);
$toast  = $toast->push($alert);

// Equivalent shorthand:
$toast = $toast->alert(ToastType::Error, 'Connection lost', actions: [$action]);
```

The library renders the `[Label]` buttons; dispatching them is the host's
job — and sugar-toast ships the geometry to do it with. `Action` is a value object
with `readonly string $label` (normalized at construction: only inline SGR
survives, see Security & Trust Boundary) and `readonly \Closure(): void
$callback`. `actionRects()` returns a hit-test rectangle for every rendered
button — `{action, alert, alertIndex, actionIndex, row, col, width, fold}` in the
same absolute frame coordinates `view()` composites in — and `actionAt()`
answers "which action covers this cell?". sugar-toast stays zone-neutral:
it emits no mouse zones and pulls in no mouse dependency; the host owns
input.

```php
use SugarCraft\Toast\{Action, Alert, Position, Toast, ToastType};

// Host-side context the dispatch call needs: the frame the toast is painted
// over (`view()`'s background), its dimensions, the click in frame coords
// (subtract your pane offset), and the callbacks the buttons run.
$background = str_repeat("background content\n", 20);
$cols = 80;
$rows = 24;
$clickCol = 12;
$clickRow = 3;
$reconnect = fn () => null;  // your reconnect
$giveUp = fn () => null;     // your bail-out path

$toast = Toast::new(60)
    ->withPosition(Position::TopLeft)
    ->alert(ToastType::Error, 'Connection lost', actions: [
        Action::new('Retry', fn () => $reconnect()),
        Action::new('Cancel', fn () => $giveUp()),
    ]);

// Mouse: map the terminal's click to frame coords (subtract your pane
// offset), then dispatch whatever button is under the cursor:
$action = $toast->actionAt($clickCol, $clickRow, $background, $cols, $rows);
if ($action !== null) {
    ($action->callback)();
}

// Keyboard: enumerate the same rects — e.g. Alt+<n> fires the n-th button,
// or draw a focus ring at {row, col, width} and activate on Enter.
$hotkeys = [];
foreach ($toast->actionRects($background, $cols, $rows) as $n => $rect) {
    if ($rect['fold'] > 0) {
        continue;  // skip the [+N more] row: it is not a button
    }
    $hotkeys['alt+' . ($n + 1)] = $rect['action'];
}
```

**The `[+N more]` fold.** An alert with more than 64 buttons ends in a
`[+N more]` row. It appears in `actionRects()` as one extra rect whose
`fold` is the hidden-button count (`0` on every real button) and whose
`action` is a harmless no-op stand-in — `actionAt()` never returns it, so
existing dispatch loops are unaffected, though a hotkey table built by
enumerating rects should skip `fold > 0` entries. The mouse door is
`$next = $toast->expandAt($col, $row)` (a new `Toast` with that alert
expanded, or `null` when the cell is not a fold row); the keyboard door is
`$toast->withActionsExpanded($alertIndex)` (`activeAlerts()` index space;
pass `false` to collapse). Expansion is host state on the immutable `Toast`,
so the host re-renders with the returned instance.

`actionRects()`/`actionAt()`/`activeAlerts()` all ignore expired alerts, so
the clickable set is exactly what is on screen.

**Hit-test the frame you rendered.** The doors read the last `view()` by
default: omit the frame arguments and `actionRects()`/`actionAt()` answer
about exactly the bytes on screen (the layout memo lives until any state
changes, so it can never go stale). Passing frame arguments is still
allowed — but arguments that DIFFER from the last render throw
`\LogicException` instead of quietly describing a screen nobody is
looking at.

`frame()` hands the whole render over as one `ToastFrame` value:

- `rows` — the composed frame, byte-identical to what `view()` returned;
- `x` / `y` — the top-most (newest, paint-order last) box's top-left cell;
- `actionRects()` — every painted button's hit rect, in queue order;
- `actionAt($col, $row)` — which `Action` covers a frame cell;
- `boxRows()` / `boxLines()` — the frame as lines: the full padded viewport,
  and the box rectangle alone cropped cell-exact out of it;
- `placeAt($col, $row)` — just the boxes' bounding rectangle, re-anchored at a
  host-chosen cell.

So parsing rendered ANSI to locate (or inset) the box is no longer required.

## Styled Alerts

Each alert accepts explicit background, foreground, and border colors; an
unset (`null`) override means UNSTYLED — no fill, terminal-default text and
border. It is deliberately NOT the type palette: the type's color reaches
only the icon.

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Toast\{Alert, Toast, ToastType};

$alert = Alert::new(ToastType::Success, 'Deployed')
    ->withBackgroundColor(Color::hex('#1a2f23'))
    ->withForegroundColor(Color::hex('#9ece6a'))
    ->withBorderColor(Color::hex('#9ece6a'));

$toast = Toast::new();
$toast = $toast->push($alert);
```

One consequence to know before relying on theme remaps: the type palette and
the 16-color SGR codes reach the terminal as packed 24-bit RGB (the renderer
decodes them through sugar-core's canonical table), not as `31`/`33`-style
slot numbers — so a user's 16-color theme remaps will restyle the rest of the
frame but will **not** restyle toasts.

## Titles & Icons

An alert may carry a `title`: when set, the renderer paints a dedicated bold
row inside the box header (icon first, then the title) and the message wraps
as plain body lines below it, so title and message truncate independently.
`withTitle(null)` (the default) keeps the box byte-identical to the untitled
path — hosts no longer need to fold the title into the message blob.
`withIcon()` swaps the type/definition glyph for one alert only; the override
rides the same severity color run and the accessible-word channel, and
`withIcon(null)` inherits again.

```php
$alert = Alert::new(ToastType::Info, 'Build finished in 42 s')
    ->withTitle('CI')
    ->withIcon('⚙');
```

## Accessibility

The frame speaks in glyphs and color; sugar-toast hands hosts the knobs that
carry the same meaning without either. The renderer itself handles no input
and owns no screen-reader surface, so the pieces below form the recommended
HOST CONTRACT:

1. **Escape dismisses.** Read `allowEscToClose()` each frame; when the host
   sees Escape and the flag is on, call `dismiss()`. The flag is a
   preference the host consumes — the renderer never acts on it.
2. **Keyboard access to buttons.** `actionRects()` enumerates every painted
   `[Label]` button in absolute frame cells — bind Alt+<n> or a focus ring
   to the enumeration and route activations through `actionAt($col, $row)`
   (see Action Buttons).
3. **A dismiss prompt in words.** `Lang::t('dismiss')` is a convenience
   string for host-rendered UI; `view()` never emits it (see
   Internationalization).
4. **A text channel for severity.** `withAccessibleText()` writes the
   severity word into each header and numeric percentages onto progress
   rows — the only text beside the glyph/color language, and the knob that
   keeps meaning alive for screen readers, copy-paste and log extraction
   (WCAG 1.4.1). Default off keeps every frame byte-identical.

Environment policy: `REDUCE_MOTION`/`PREFERS_REDUCED_MOTION` drop blink and
`NO_COLOR`/`CLICOLOR=0` drop every color byte (gates and their deliberate
non-spec-literal edges are spelled out in the Features list above).
Suppression keeps the glyph: the icon rides the header plain, never replaced
by a letter. The bracketed `[E]`/`[W]`/`[I]`/`[S]` prefixes belong to the
`Ascii` symbol set only — that set keeps icon, border and progress bar ASCII
end-to-end, the other two assume UTF-8 output. A single BRACKETLESS severity
letter (`E`, one cell wide) exists only in frames too narrow for the icon AND
only under color suppression — the zero-channel retreat — and at an inner
width of one cell even that letter goes: the message owns the cell outright,
no severity channel surviving that floor. These ladder rungs are pinned by
`tests/ToastMotionAndColorEnvTest.php:186-227`.

Deep stacks fold into a `+N hidden` row rather than occluding each other, but
expiry reflow moves boxes, so accessibility-critical hosts should cap
`maxConcurrent` deliberately (see Stacking & The Frame and Overflow &
Concurrency).

## History Log

`Toast` maintains an immutable history of every DISMISSED and every
overflow-EVICTED alert via `HistoryLog`:

```php
use SugarCraft\Toast\Toast;

// Dismiss live alerts: they move into the history log and rendering stops
// until clear()
$toast = Toast::new();
$toast = $toast->dismiss();

// Retrieve the log
$history = $toast->history();  // list<Alert>

foreach ($history as $alert) {
    echo $alert->type->label() . ': ' . $alert->message . "\n";
}
```

Recording rules: `dismiss()` files EVERY queued survivor — including alerts
that had expired but not yet been pruned; a `DropOldest` eviction files the
evictee; a `DropNewest` refusal files the refused arrival (it was never
displayed, so history is its only trace); `clear()` (a bulk reset,
not a dismissal) files nothing.

`HistoryLog` is immutable and implements `\Countable`; `HistoryLog::new()` and the constructor accept only a `list<Alert>` (garbage payloads and string-keyed arrays throw) — `dismiss()` returns a new `Toast` with an
updated log; prior instances are unchanged. The log is capped at 100 entries
by default, oldest-first eviction; `withHistoryLimit(?int)` adjusts it
(`null` = unbounded). A newly LOWERED limit caps FUTURE pushes — entries
already over the new cap survive until the next push evicts them.

## API Summary

| Method | Description |
|--------|-------------|
| `Toast::new(int $maxWidth = 50)` | The one construction door — queue with a 50-cell width cap; `<= 0` throws like `withMaxWidth()` (no silent 1-cell floor) |
| `->withPosition(Position)` | Anchor the boxes; all nine positions, see Positions |
| `->withDuration(?float $seconds)` | Default TTL inherited by queueing doors; `null` never expires, non-finite/`<= 0` throw — see Persistent Alerts |
| `->withMaxWidth(int)` | Width cap in cells; `<= 0` throws (the refusal message names the reason) — see Features |
| `->withMinWidth(int)` | Fit-content floor — BC alias of the master switch: `0` (default) FIXED-WIDTH full cap, positive engages auto-fit; negative throws. A floor above the cap is meaningless — the cap wins, no throw — see Features |
| `->withFitContent(int)` | Engage the fit-content master switch by name: the box shrinks toward its message between this floor and the cap; `<= 0` throws (call `withFixedWidth()` instead) — equivalent to `withMinWidth(n)` |
| `->withFixedWidth()` | Disengage the fit-content master switch by name: boxes hold full width at the cap — equivalent to `withMinWidth(0)` |
| `->withSymbolSet(SymbolSet)` | Glyph set (NerdFont/Unicode/Ascii) — Ascii also swaps borders for `+ - |` and the bar for `# .` |
| `->withAllowEscToClose(bool)` | Preference flag the host reads to decide Escape dismissal (the renderer handles no input) — see Accessibility |
| `->withAccessibleText(bool $on = true)` | Opt-in text channel: severity word in the header + percentage on progress rows; default off keeps frames byte-identical — see Accessibility |
| `->withHostZoneCarry(bool $on = true)` | Carry the host's U+E000..U+E001 zone markers through the composite; `off` blits opaque chrome — see Security & Trust Boundary |
| `->withMaxBoxHeight(?int $rows = null)` | Opt-in ceiling for a single rendered box, in rows: header kept, tail folds to one `+N hidden` row; `null` = no ceiling (the published growth rule), `< 2` throws — see Stacking & The Frame |
| `->withMaxConcurrent(?int $n)` | Cap concurrent alerts; `null` = unlimited, `< 1` throws — see Overflow & Concurrency |
| `->withOverflow(Overflow)` | Strategy when the cap is reached — see Overflow & Concurrency |
| `->withHistoryLimit(?int $n)` | History cap, oldest evicted first; default 100, `null` unbounded, `0` no-history, negatives throw — see History Log |
| `->alert(ToastType\|string, string, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null)` | Queue an alert; string type is case-insensitive — expiry knobs in Persistent Alerts, update-in-place in Progress Toasts |
| `->progressToast(ToastType\|string, string, float $progress, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null)` | Queue an alert with a progress bar (clamps on attach, NAN/INF throw) — same id = same box, see Progress Toasts |
| `->push(Alert $alert): self` | Enqueue a pre-built `Alert` (styled/actioned) |
| `->cancelAlert(int $index): self` | Make a queued alert persistent (never auto-dismisses) |
| `->removeAlert(string $id): self` | Retire the queued alert with this id, unrecorded (companion of id updates) |
| `->extendAlert(int $index, float $additionalSeconds): self` | Re-arm one queued alert's timer to N seconds from NOW (a reset, not a push-back) |
| `->extendAll(float $additionalSeconds): self` | Re-arm every expiring alert's timer to N seconds from NOW |
| `->allowEscToClose(): bool` | Read the Escape-dismiss preference flag (host consumes it) |
| `->maxBoxHeight(): ?int` | Read the single-box row ceiling (`null` = no ceiling) — see Stacking & The Frame |
| `->accessibleText(): bool` | Read the accessible-text preference flag |
| `->error(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null)` | Convenience door for `ToastType::Error` — full `alert()` tail delegated verbatim |
| `->warning(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null)` | Convenience door for `ToastType::Warning` — full `alert()` tail delegated verbatim |
| `->info(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null)` | Convenience door for `ToastType::Info` — full `alert()` tail delegated verbatim |
| `->success(string $message, ?float $expiresAt = null, ?array $actions = null, ?string $id = null, ?float $ttlSeconds = null)` | Convenience door for `ToastType::Success` — full `alert()` tail delegated verbatim |
| `->hasActiveAlert(): bool` | True if non-expired alerts queued |
| `->nextExpiry(): ?float` | Soonest expiry instant (epoch seconds, wall clock) of an auto-dismissing alert, or `null` |
| `->secondsUntilNextExpiry(): ?float` | Delay until the next expiry, clamped `>= 0.0`, or `null` — schedule one prune tick |
| `->tickCmd(): ?\Closure` | `Cmd::tick()` delivering a `ToastTickMsg` at the soonest live expiry; `null` when no live alert is waiting to expire — see Loop Integration |
| `->compositeInto(Buffer $buffer): Buffer` | Paint the toast layer into a host's cell buffer (same placement as `view()`, clipped to the buffer) — see Loop Integration |
| `->dismiss() / clear() / pruneExpired()` | Lifecycle: `dismiss()` files every queued alert into history and mutes rendering until `clear()`; `clear()` resets the dismissed state but files nothing into history; `pruneExpired()` drops expired alerts silently — see History Log |
| `->history(): list<Alert>` | Every recorded alert — dismissed, `DropOldest` evictees, `DropNewest` refusals; cumulative, `clear()` never resets it — see History Log |
| `->activeAlerts(): list<Alert>` | The live queue exactly as `view()` sees it — the index space `cancelAlert()`/`extendAlert()`/`actionRects()` share |
| `->actionRects(?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): list<array{action:Action,alert:Alert,alertIndex:int,actionIndex:int,row:int,col:int,width:int,fold:int}>` | Frame cells of every painted `[Label]` button — omitted args read the last render, mismatched args throw; the expandable `[+N more]` fold is a rect flagged `fold > 0` |
| `->frame(?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): ?ToastFrame` | The rendered frame as a value object (`boxRows()`/`actionRects()`/`actionAt()`); `null` when nothing renders |
| `->actionAt(int $col, int $row, ?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): ?Action` | The dispatch door: which Action (if any) covers a frame cell — top-most (newest) box wins where rows overlap |
| `->withActionsExpanded(int $alertIndex, bool $on = true): self` | Expand (or collapse) one alert's `[+N more]` action fold — `activeAlerts()` index; out of range is a no-op |
| `->expandAt(int $col, int $row, ?string $background = null, ?int $viewportWidth = null, ?int $viewportHeight = null): ?Toast` | The mouse door for the fold: the Toast with that alert expanded when the cell is a `[+N more]` row, else `null` |
| `ToastFrame::foldAt(int $col, int $row): ?int` | `activeAlerts()` index whose fold row covers the cell, or `null` |
| `ToastFrame::boxRows(): list<string>` | The composed frame as lines (no trailing-newline artifact) — the full padded viewport-sized frame; use `boxLines()` for the box rectangle alone |
| `ToastFrame::boxLines(): list<string>` | The box rows alone: every row of `bounds`, cropped cell-exact, background stripped; self-contained under the reset law — a styled row ends in `\x1b[0m`, an unpainted row stays bare |
| `ToastFrame::pasteInto(string $frame, int $col, int $row): string` | Splice the box rows into a host's raw string frame at cell (`$col`, `$row`) — the Width doors + reset sandwich in-lib; box rows past the frame's last line are not painted |
| `ToastFrame::placeAt(int $col, int $row): ToastFrame` | Re-anchor the painted boxes at a host-chosen cell (inset): a frame whose `boxRows()` are only the boxes' bounding rectangle, background stripped, with `x`/`y`/`bounds` and every hit rect translated to the new origin |
| `Lang::t(string $key, array $params = []): string` | Translate a known key ('dismiss', 'count', 'more', 'truncated', 'hidden', 'type.*') — see Internationalization |
| `->view(string $background, int $viewportWidth = 80, int $viewportHeight = 24): string` | Render the toast layer over the background — frame bounds and ellipsize laws in Stacking & The Frame |

| Class | Method | Description |
|-------|--------|-------------|
| `Alert` | `withProgress(float)` | Attach progress bar (0.0–1.0; out-of-range clamps on attach, NAN/INF throw) |
| `Alert` | `withActions(list<Action>)` | Attach action buttons |
| `Alert` | `isExpired(): bool` | Check expiry |
| `Alert` | `withExpiry(float $duration)` | Set expiry from now |
| `Alert` | `withTtl(float $seconds)` | Relative lifetime armed when `push()` queues the alert (finite, `> 0`); overrides `withDuration()` — see Loop Integration |
| `Alert` | `->ttl: ?float` | Pending relative lifetime (seconds); `push()` arms it into `expiresAt` |
| `Alert` | `new(ToastType, ?string, ?float, ?float, array, ?Color, ?Color, ?Color, bool $persistent = false, ?string $id = null)` | Factory — constructor mirror (`type`/`message` positional, the rest named); the one seed door, see Persistent Alerts |
| `Alert` | `->type: ToastType` | Severity — drives icon, palette and the accessible label (public readonly) |
| `Alert` | `->message: ?string` | User-visible message text (`null` renders as empty) |
| `Alert` | `->expiresAt: ?float` | Absolute seconds-since-epoch expiry; `null` = INHERIT the toast duration — see Persistent Alerts |
| `Alert` | `->progress: ?float` | Bar 0.0–1.0 or `null`; the constructor stores as given, `withProgress()` clamps, NAN/INF throw |
| `Alert` | `->actions: list<Action>` | Clickable action buttons |
| `Alert` | `->backgroundColor: ?Color` | Box background fill (`null` = UNSTYLED, see Styled Alerts) |
| `Alert` | `->foregroundColor: ?Color` | Message-text color (`null` = UNSTYLED, see Styled Alerts) |
| `Alert` | `->borderColor: ?Color` | Box-glyph (border) color (`null` = UNSTYLED, see Styled Alerts) |
| `Alert` | `->persistent: bool` | Explicit never-expire sentinel — queueing doors skip duration inheritance while it stands, see Persistent Alerts |
| `Alert` | `->id: ?string` | Stable identity for update-in-place — see Progress Toasts |
| `Alert` | `withoutExpiry()` | DEPRECATED forwarder to `withCancelledExpiry()` (kept working until 2.x) |
| `Alert` | `withCancelledExpiry()` | Canonical persistence door: set the sentinel + clear the expiry (used by `Toast::cancelAlert()`) |
| `Alert` | `withExtendedExpiry(float)` | Reset the expiry to N seconds from NOW |
| `Alert` | `withBackgroundColor(?Color)` | Override box background (`null` = no fill, plain render) |
| `Alert` | `withForegroundColor(?Color)` | Override text color (`null` = terminal default, not the type color) |
| `Alert` | `withBorderColor(?Color)` | Override border color (`null` = terminal default, not the type color) |
| `Alert` | `withTitle(?string)` | Dedicated bold title row inside the box header (`null` clears → untitled render is byte-identical) — see Titles & Icons |
| `Alert` | `withIcon(?string)` | Per-alert glyph override at header paint (`null` = inherit the type/definition icon) — see Titles & Icons |
| `Alert` | `->title: ?string` | Title row text (`null` = no title row; public readonly) |
| `Alert` | `->icon: ?string` | Per-alert icon override (`null` = inherit; public readonly) |
| `Toast` | `withTypeRegistry(?AlertTypeRegistry)` | Register custom alert types; string types resolve registry-first, then built-ins |
| `AlertTypeRegistry` | `new(): self` | Empty immutable registry |
| `AlertTypeRegistry` | `with(AlertTypeDefinition): self` | A registry with the definition added (same key replaces) |
| `AlertTypeRegistry` | `resolve(string $key): ?AlertTypeDefinition` | Case-insensitive lookup |
| `AlertTypeRegistry` | `keys(): list<string>` | Registered keys |
| `AlertTypeDefinition` | `new(string $key, string $prefix, ?Color $color = null, ToastType $base = Info, ?string $label = null, ?string $asciiPrefix = null): self` | Custom type: key, header glyph/prefix, icon color, base severity; validated at construction |
| `Action` | `new(string $label, \Closure(): void $callback)` | Factory |
| `Action` | `->label: non-empty-string` | Button label (non-empty string; readonly) — inline SGR kept, other control/escape constructs stripped, printable-empty refused |
| `Action` | `->callback: \Closure(): void` | Callback (readonly) |
| `ToastTickMsg` | `->at: float` | The expiry instant a `tickCmd()` tick was scheduled for |
| `HistoryLog` | `new(array $entries = []): self` | Factory mirroring the sibling `::new()`s; seeds from a `list<Alert>`, garbage throws |
| `HistoryLog` | `push(Alert, ?int $limit = null): self` | Append alert, evicting oldest past `$limit`; new log |
| `HistoryLog` | `pushAll(array $alerts, ?int $limit = null): self` | Append every alert in one merge, evicting oldest past `$limit`; new log — result-equivalent to repeated `push()` |
| `HistoryLog` | `all(): list<Alert>` | Return all entries |
| `HistoryLog` | `count(): int` | Entry count |
| `Position` | `xOffset(int $alertWidth, int $viewportWidth): int` | X offset of a box in a viewport (left 0, center floored, right flush) — **negative** when the box outgrows the viewport, clamp like `view()` — see Stacking & The Frame |
| `Position` | `xOffsetClamped(int $alertWidth, int $viewportWidth): int` | `xOffset()` floored at column 0 — the exact column `view()` paints at; use it instead of hand-clamping |
| `Position` | `yOffset(int $alertHeight, int $viewportHeight, int $stackedHeightBefore = 0): int` | Y offset; top families stack downward, bottom/middle upward against `$stackedHeightBefore`, clamped to row 0 |
| `ToastType` | `label(): string` | Translated severity word (`Lang::t('type.*')`) — surfaced by `withAccessibleText()` |
| `ToastType` | `icon(SymbolSet $set): string` | Icon glyph for this type under the given symbol set |
| `ToastType` | `nerdIcon(): string` | NerdFont icon symbol for the type |
| `ToastType` | `unicodeIcon(): string` | Unicode symbol (✖ ⚠ ℹ ✔) — fallback when no NerdFont |
| `ToastType` | `asciiPrefix(): string` | Plain ASCII prefix (`[E]` `[W]` `[I]` `[S]`) |
| `ToastType` | `color(): string` | ANSI SGR color code for the type's icon (31/33/34/32 — emitted as packed RGB, see Styled Alerts) |

| Enum | Cases |
|-------|-------|
| `Position` | TopLeft, TopCenter, TopRight, BottomLeft, BottomCenter, BottomRight, MiddleLeft, MiddleCenter, MiddleRight |
| `ToastType` | Error, Warning, Info, Success |
| `Overflow` | DropOldest, DropNewest, Enqueue |
| `SymbolSet` | NerdFont, Unicode, Ascii |

## Shared Foundations

- **[sugar-core](https://github.com/sugarcraft/sugar-core)** — the runtime
  foundation the API tables already lean on: cell width/font metrics, color
  conversion (`Color::hex`), the `Sanitize` choke point, and the `I18n` base
  behind `Lang`.

- **[sugar-cellbuffer](https://github.com/sugarcraft/sugar-cellbuffer)** — alert queue
  composited via `Buffer`; each toast is a sub-`Buffer` composited into the
  screen `Buffer` for per-cell positioning and overlap resolution.

- **[sugar-testing](https://github.com/sugarcraft/sugar-testing)** (require-dev —
  test infrastructure) — golden-file snapshot tests via `assertGoldenAnsi()`
  pin canonical queue layouts.

## Naming in a host app

`Alert` and `Toast` are the shipped names — plain nouns that a host's own
domain vocabulary has usually claimed first. The names stay (renaming shipped
classes breaks every consumer to buy a spelling), so the idiom when they
collide is the import alias:

```php
use SugarCraft\Toast\Toast as ToastEngine;  // the host keeps its own Toast
use SugarCraft\Toast\{Alert as ToastAlert, ToastType};
```

Both hosts in this monorepo survive exactly this way: sugar-dashboard's own
component class IS `Toast`, so it imports the engine as `ToastEngine`
(`sugar-dashboard/src/Components/Toast/Toast.php`), and candy-sql keeps its own
`Admin\Alerts\Alert` DTO and maps its severity into `ToastType` rather than
importing the lib's `Alert` beside it (`candy-sql/src/Admin/Alerts/`). Nothing
in the library depends on the local spelling — alias whichever name your host
already owns.

## Security & Trust Boundary

Toast content is app-supplied — and in a TUI the terminal is a sink. `view()`
renders alert text through the sugar-cellbuffer grid and re-encodes it, so the
output stream contains only the SGR sequences the renderer itself emits:

One exception to "re-encodes it": with an empty or dismissed queue `view()`
returns the `$background` string **unchanged** — no grid round-trip happens at
all, so that frame carries exactly the bytes the host passed in, whatever they
are.

- **Control bytes can't escape**: raw ESC payloads, OSC hyperlinks (`\e]8;;…\e\\`)
  and BEL in a message are never forwarded — the output carries no OSC, no BEL,
  and no escape sequence the library itself did not build — from parsed message
  or label styling — and nothing else (a host OSC-8 run living in the background
  frame is a different channel and IS re-emitted intact — see the hyperlink
  bullet below). A forged `\e[2J` inside a message survives only as styled cells.
- **Inline SGR in a message is honored as styling** (bold/color etc. are
  re-encoded through the grid). Treat that as a feature boundary: if the text
  is attacker-authored, sanitise before enqueueing —
  `SugarCraft\Core\Util\Sanitize::untrusted()` (or `untrustedForDisplay()`)
  strips the markup you do not want interpreted.
- **PUA zone sentinels are ordinary printable text here**: the U+E000/U+E001
  markers that sugar-mouse overlay plumbing uses pass through the grid like any
  other glyph — a message containing forged markers WILL carry them into the
  composed frame. Hosts that parse zone markers from rendered output must run
  `Sanitize::untrustedForMarkedFrames()` on attacker-authored text BEFORE
  enqueueing it.
- **Your own zone markers survive the overlay**: when `view()` receives a
  marked background frame, the composite CARRIES the host's U+E000..U+E001
  spans through — covered sentinel cells are restored over the box, so every
  open marker keeps its close (pairing preserved in all nine positions;
  unmarked frames stay byte-identical). The deliberate cost is cosmetic: box
  chrome shows holes where a marker was restored. The sweep duty above still
  applies to attacker-authored *toast text*, never to the host's own markers. A host that would rather have unbroken chrome than carried
  markers can opt out with `withHostZoneCarry(false)`: the box then blits
  opaquely and any zone span running under it loses its covered half.
- **Host OSC-8 hyperlinks survive compositing**: background rows are parsed,
  not echoed — an `\e]8;;url\e\\…\e]8;;\e\\` link run is re-attached to the
  grid as a real hyperlink and re-emitted intact on the rows the toast does
  not cover (and it round-trips through delta hosts that feed `view()`'s own
  output back as the next background). Rows the box covers are replaced
  whole; nothing ever returns as printable `]8;;…` garbage. The same walker
  fails closed on an *unterminated* sequence opening too: an OSC/DCS introducer
  (`\e]8;;…` and friends) that never reaches its ST swallows the remainder of
  **that line** — framing never survives as printable garbage, but a host
  re-feeding partial deltas loses the trailing text on the truncated row
  (the trade lives in the `consumeStringSequence()` docblock).

The full fleet-wide contract lives in
[`docs/TRUST-BOUNDARY.md`](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md)
— §1 "the terminal is a sink".

## License

MIT

## Credits & Inspiration

Design antecedent: [DaltonSW/bubbleup](https://github.com/DaltonSW/bubbleup); SugarCraft is developed as a native PHP project.
