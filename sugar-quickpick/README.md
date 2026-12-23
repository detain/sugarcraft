<img src=".assets/icon.png" alt="sugar-quickpick" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-quickpick)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-quickpick)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-quickpick?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-quickpick)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarQuickpick

> Formerly published as `sugarcraft/candy-hermit` (renamed 2026-10). <!-- @rename-keep -->

sugar-quickpick — a fuzzy finder / quick-pick overlay for terminal UIs (PHP 8.3+). Renders a filterable list overlay on top of a background view while the background continues to update.

## Install

```bash
composer require sugarcraft/sugar-quickpick
```

> **Stability:** this package requires its `sugarcraft/` siblings at
> `dev-master`. A Composer project left on the default `stable` minimum-stability
> cannot resolve them — add `"minimum-stability": "dev", "prefer-stable": true`
> to the consuming root (or pin the released `sugarcraft/*` tags once cut). The
> monorepo publishes all libs together, so sibling versions always line up.

## Requirements

- **Four hard sibling packages** (all `sugarcraft/*`, all `dev-master` —
  the stability note above applies to them too):
  - **sugar-core** — cell-width math (`Util\Width`, the composition
    arithmetic the frame defends), the one-probe-per-frame `Tty` size
    ladder `view()` reads, the escape/sanitizing helpers behind the
    untrusted-text sweep, and the i18n registry (`I18n\Lang`) backing
    the chrome catalog.
  - **sugar-fuzzy** — the `FuzzyMatcher` contract `withRanker()`
    accepts for true subsequence scoring; the default substring filter
    needs nothing from it.
  - **sugar-mouse** — the zone-id vocabulary of the mouse row contract:
    every id `rowZoneId()` mints is validated through `Mark::isValidId()`,
    and pointer hosts wrap and hit-test their painted rows with
    `Mark`/`Scan` (see *API — mouse rows* and *Wiring pointer input*
    below).
  - **sugar-style** — the `Border` and `Style` objects consumed by
    `withBorder()`/`withStyle()`, and the shared `Bar\HelpBar` /
    `Bar\StatusBar` primitives the package's own bars are modelled on.
- **PHP 8.3+.** No hard extension floor. `sugarcraft/sugar-pty` is a
  *suggested* dependency: it supplies `SignalForwarder`, the automatic
  SIGWINCH installer used by `attachSigwinch()`, and it brings an
  `ext-ffi` install floor with it. Skip it entirely if you do not want
  auto-attached resize signals — everything else in the library is pure
  string rendering. When sugar-pty is absent `attachSigwinch()` returns
  `false` and you drive resizes yourself (see below).
- **ext-pcntl** — only for `attachSigwinch()`, the opt-in SIGWINCH
  re-render attach. Without it (or without sugar-pty) `attachSigwinch()`
  returns `false` and everything else keeps working. On a resized terminal
  the auto width then re-probes only when some width-affecting mutation
  (`withPrompt()`, `withItems()`, `type()`, …) drops the memoized computed
  width — or call `invalidateAutoWidth()` yourself once per resize (one
  call invalidates the whole clone family; the width holder is shared).
- **A UTF-8 capable terminal** — the built-in chrome draws U+2195 `↕`
  (overflow marker), U+2500 `─` (separator), U+258F `▏` (filter caret),
  U+22EF `⋯` (filter-cap overflow) and U+2502 `│` (the HelpBar entry
  separator, which ships with the shared sugar-style bar primitive, not a
  locale key); a legacy non-UTF-8 terminal shows them as mojibake.
  The `● ` cursor dot is a visual cue only — assistive tech voices it as
  "black circle" or drops it, never "selected" — so screen-reader-serving
  hosts should emit a word-form indicator through `withItemFormatter()`
  (which replaces dot and ordinals wholesale). Host-substitutable vs fixed:
  the cursor bullet (`● `) and
  the ordinal prefix are your `withItemFormatter`'s bytes — pick any ASCII
  if you must — while the chrome rows live in the lang
  catalog — `showing_range`, `no_matches`, `no_items`, `anchor_hidden`,
  `anchor_hidden_inline` and `window_too_short` (`lang/en.php:19-24`),
  plus the glyph keys `filter_caret` and `filter_overflow` — measured
  with `Width::of()` cell math, and are not re-flowed for narrower
  locales by the frame arithmetic. The `─` separator rule is NOT
  cataloged: it is a hardcoded `str_repeat('─', …)` in `src/QuickPick.php`,
  and a bordered frame repeats the host Border's own glyph instead —
  minting a `header_separator` lang key to make it locale-swappable is an
  owner call, not taken here. The catalog ships for the 17-file
  family (`ar cs de en es fr it ja ko nl pl pt-br pt ru tr zh-cn zh-tw` —
  the 16-locale core family plus `zh-tw`, the set sugar-toast,
  sugar-datepicker, sugar-readline and sugar-treelist also ship);
  `\SugarCraft\Core\I18n\T::setLocale()`/`T::detect()` — the registry this
  package's `SugarCraft\QuickPick\Lang` facade reads through — choose the
  chrome rows, `zh-tw` resolves
  directly, and any other unresolved locale falls back through the base
  language to `en`.
  Translated rows keep the leading two-space indent and the
  `{placeholder}` tokens, and the glyph keys `filter_caret` and
  `filter_overflow` are byte-frozen in every locale — so a locale changes
  the chrome text only, never the geometry.

## Quick Start — string items

The simplest use case with plain string items:

```php
use SugarCraft\QuickPick\QuickPick;

// Items to filter
$items = ['apple', 'banana', 'cherry', 'date', 'elderberry'];

// Create the overlay
$h = QuickPick::new($items)
    ->withPrompt('> ')
    ->withItemFormatter(fn($item, $selected) => ($selected ? '*' : ' ') . " $item");

// Show and type to filter
$h = $h->show();
$h = $h->type('ba');  // filter by 'ba'

echo $h->view("background content\nmore background");

// Navigate
$h = $h->cursorDown();
$h = $h->cursorUp();

// Select
$selected = $h->selected();  // ?Item — null when nothing is selected

// Hide
$h = $h->hide();
```

`new()`/`withItems()` coerce string inputs to `FilteredItem`, each taking its
**input position** as ordinal — rows are counted whole: in a mixed `[Item, 'a']`
list `'a'` is number 2, not 1.

## Quick Start — numbered items

Use the `Item` interface + `FilteredItem` for numbered list items:

```php
use SugarCraft\QuickPick\QuickPick;
use SugarCraft\QuickPick\FilteredItem;

// Create numbered items
$items = [
    new FilteredItem(1, 'apple'),
    new FilteredItem(2, 'banana'),
    new FilteredItem(3, 'cherry'),
];

// Create the overlay with Item[] and a custom filter function
$h = QuickPick::new($items)
    ->withFilterFn(fn($item): bool => $item->number() > 0)  // filter by custom predicate
    ->withPrompt('> ');

if ($choice = $h->selected()) {   // selected() is ?Item — null when nothing is selected
    // Selection history is host-side: persist the value with
    // sugar-readline's SugarCraft\Readline\History\FileHistory and replay
    // stored values as items on the next launch.
    $chosen = $choice->value();
}
```

## Fuzzy ranking (sugar-fuzzy)

By default the filter is a **contiguous, case-folded substring match with an
anchor bias**: a candidate is kept only when the first match starts in the
**first half** of the item text. The rule is measured in Unicode codepoints,
not bytes, so multibyte values (é, 日, emoji) halve where a user would expect.
The fold is plain per-codepoint `mb_strtolower`, so context-sensitive cases do not
work: Turkish dotted `İ` folds to `i` + combining dot, and typing `istanbul`
finds no match in an `İstanbul` corpus — supply a folded corpus or a
`withFilterFn()` predicate if that locale matters.
Worked misses: `ry` does not match `cherry` (its first hit starts past the
midpoint — the accepted window is positions `[0, len/2)`, so a hit beginning
exactly at the halfway point is already rejected), and `e` does not match
`apple` (its first hit is past halfway).
When the bias hides matches that plain substring would have kept, the frame
says so: a `N hidden by anchor bias` row counts what the rule dropped.
Both misses are deliberate — deep matches are usually noise — and `withRanker()` is
one escape hatch: plug in a
[sugar-fuzzy](https://github.com/sugarcraft/sugar-fuzzy) ranker to switch to **true subsequence matching**,
ordering the list by descending fuzzy score and highlighting the scored runes.
A ranker alone only REORDERS — emphasis is a separate switch: nothing is
painted until you also set `withMatchStyle()` with an SGR string — the example
below ships both switches:

```php
use SugarCraft\QuickPick\QuickPick;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;

// Self-contained corpus: 'terminal' is a t·m·l subsequence, no other item has all three runes.
$items = ['terminal', 'editor', 'compiler'];

// requireFullQuery: true is what makes "no other item has all three runes"
// the rule that runs: by default the matcher also keeps PARTIAL subsequence
// scores, so 'editor' (t) and 'compiler' (m, l) would survive at 'tml' too.
$h = QuickPick::new($items)
    ->withRanker(new SmithWatermanMatcher(requireFullQuery: true))   // or any FuzzyMatcher
    ->withMatchStyle("\e[1m")
    ->show()
    ->type('tml');   // keeps only "terminal"; the default substring filter would miss it

// withRanker(null) restores the default substring filter.
```

A custom `withFilterFn()` predicate still applies on top of the ranker.

### Turning the bias off: `withAnchorBias(false)`

`withRanker()` replaces the rule with subsequence scoring; when plain
**contains** scoring is what you want, `withAnchorBias(false)` turns the
first-half requirement off and nothing else — the substring pass then keeps
EVERY case-folded hit in corpus order, so `ry` answers both `cherry` and
`rye`. The `N hidden by anchor bias` census stays coherent with the switch:
off means nothing is bias-dropped, so the disclosure row cannot fire against
a rule that is not in force. The default (`true`) is the shipped rule,
byte-for-byte.

This retires the workarounds the bias grew at its consumers: the
sugar-dashboard palette carries a 79-line CONTAINS ranker adapter
(`sugar-dashboard/src/Components/Form/PaletteContainsMatcher.php`) installed
through `withRanker()` purely to neutralize the bias, and candy-code's
`HistorySearch`/`MessagePicker` keep the lib's filter text empty and route
the query through a `withFilterFn(mb_stripos)` predicate so the anchored
path never engages. Both can settle on `withAnchorBias(false)`; consumer
adoption is cross-target and is not done here.

## Features

| Feature | Description |
|---------|-------------|
| **Fuzzy filtering** | Filter list items as you type with anchor-aware substring matching, or plug in a sugar-fuzzy ranker via `withRanker()` for true subsequence scoring |
| **Overlay compositing** | Background view renders underneath; overlay chars replace background at specified positions |
| **Background continues updating** | The QuickPick doesn't block the underlying view |
| **Fully styleable** | Custom filter prompt, item format, matching highlight, window dimensions |
| **String renderer** | `view()` returns strings you manage — it never writes to a stream or moves a cursor, and a width that fits the screen renders identically everywhere. The only terminal I/O lives in the width path and is all read-only or opt-in — see *Requirements* and *SIGWINCH resize* |
| **Item interface** | Work with structured `Item` objects instead of raw strings |
| **Persistent history** | host-side since December 2026: sugar-readline's `FileHistory` stores selections (confine jail, bounded rows, short-write rollback) |
| **Custom filter predicates** | `withFilterFn()` lets you filter items by arbitrary criteria |
| **Border & Style composition** | `withBorder()` and `withStyle()` compose `sugar-style` `Border` and `Style` for window decoration |
| **HelpBar / StatusBar** | `withHelpBar()` and `withStatusBar()` attach keyboard-shortcut and status-line renders below the overlay |
| **SIGWINCH resize** | `withOnResize()` + `attachSigwinch()` forward terminal resize events via `SignalForwarder::attachSigwinchToFd` |
| **Colorless by design** | The frame itself emits no color: selection rides the `●` cursor dot, position rides plain ordinals. SGR appears only where the host opts in (`withMatchStyle()`, the item formatter, `withStyle()`) — and once opted in it goes out unconditionally, so honoring `NO_COLOR`/`CLICOLOR` is the host's job (skip the opt-ins on dumb terminals) |

## Architecture

```
SugarCraft\QuickPick
├── QuickPick           — Fuzzy finder overlay (main class)
├── Lang                — chrome text catalog (lang/*.php — 17 locales: the 16-locale core family plus zh-tw, via the core i18n registry)
├── Item                — Interface for filterable items
├── FilteredItem        — Numbered item implementation of Item
├── HelpBar             — Keyboard shortcut summary line
├── StatusBar           — Status message line with optional segments
├── QuickPickHost       — update()/view() composition contract, state in the return tuple
├── Model               — @deprecated alias of QuickPickHost (soft landing)
├── ItemFactory         — string[]/Item[] coercion (used by new()/withItems(); coerced strings take their input position as ordinal)
├── Concerns
│   └── Visible         — show()/hide()/isVisible() shared by HelpBar/StatusBar
└── Support
    ├── AnsiWalk        — escape-preserving grapheme-cluster walker (highlighting)
    ├── UntrustedText   — trust-boundary guard for rendered strings
    └── WidthMemo       — shared auto-width holder (one cache across the clone family)
```

**Static memos.** `Support\AnsiWalk::pieces()` and `Support\UntrustedText::guard()`
each cache per string in a process-static table, and a long-lived host (PHP-FPM
worker, ReactPHP daemon) carries that residency for its whole lifetime. Both
tables are bounded on two axes: at most 4096 entries, oldest dropped, AND
no key longer than 8 KiB is written through at all — past the gate the transform
re-runs per call. The entry cap bounds the COUNT of retained rows only; a memo
value grows with its key, so the byte gate is what puts a ceiling under retained
bytes. A normal item row is a few hundred bytes and stays on the cached path
either way, and every answer is byte-identical with or without a hit.

The `examples/` directory in the repository is package-internal: it exists to
drive the VHS demo tapes and is not shipped as a runnable template.

## API — QuickPick factory

```php
// Create with items (string[] or Item[]), an optional item formatter and an
// optional custom filter predicate
public static function new(array $items = [], ?\Closure $itemFormatter = null, ?\Closure $filterFn = null): self
```

All three seeds are factory-reachable through `new()`: the third parameter
seeds a custom filter predicate without a fluent call. `withFilterFn()`
(configuration below) is the canonical fluent path for that seed.

## API — QuickPick configuration (fluent setters)

Every `with*()` below returns a **clone**; the receiver is never
mutated. Bind the result (`$h = $h->withPrompt('> ');`) or the change is lost.

```php
// Replace items (string[] or Item[]). The filter text is KEPT and the new
// list is re-filtered with it; the cursor resets to 0.
public function withItems(array $items): self

// Configure the filter prompt
public function withPrompt(string $prompt): self

// Set ANSI SGR codes for matched character highlighting (e.g. "\e[33m")
public function withMatchStyle(string $ansiStyle): self

// Set overlay window height in rows INCLUDING header+separator, so the
// visible item count is height − 2 (clamped to a minimum of 2) — minus one
// more row when the overflow marker is needed. Chrome states live in the
// item area and consume an item row: the marker `  ↕ showing %d-%d of %d`
// (1-based window of rows ACTUALLY PAINTED, on overflow), the anchor-bias
// disclosure — folded into the marker row when both fire, `  N hidden by
// anchor bias` on its own otherwise —, `  no matches` when a non-empty
// filter matches nothing, `  no items` when the filter is empty and the
// list is too, and `  N hidden — window too short` when the
// budget cannot afford a single item row while items exist.
// All are pad-only — never intentionally truncated — so on a frame
// narrower than the text they keep their full length: over an empty
// background they spill past where the right border would sit, and over a
// background-backed row the spill pushes that row's surviving tail
// rightward instead of overwriting it. Truncating them to the frame width
// would be a behavior change and is deliberately not done.
// HelpBar and StatusBar rows append BELOW this height. The value is a
// MAXIMUM: each frame also budgets the live terminal's rows — the windowed
// region shrinks to `min(h, rows − reserved chrome)` (border and visible
// help/status rows come off the screen first; a two-row minimum frame is
// the floor), so a tall frozen window never spills past a short terminal
// (shrink-only: growing back recovers up to h, never past it). The
// reservation collapses before the floor is reached: when it would starve
// the list of its only item row while items exist, the help row goes
// first, then the status row. The floor is a floor, not a promise:
// on a screen too short to spare header + separator + reserved chrome,
// the frame can still overrun by the rows the terminal could not spare —
// a slightly overflowing minimal frame was judged better than rendering
// nothing honest (disclosed posture; the stricter bars-hide
// alternative is an owner call and not taken).
public function withWindowHeight(int $h): self

// Set overlay width. 0 (default) = auto: the computed prompt+items width is
// clamped to min(computed, cols), and when a border is attached the frame
// is re-clamped so the runes fit inside cols too — an auto frame never
// exceeds the live terminal, bordered or not (the border used to spend
// two runes ON TOP of a cols-wide memo, composing cols+2-cell rows, and
// the old max(20, cols) ceiling wrapped real sub-20-column screens;
// a degenerate zero-width probe is absorbed by the 80-column leg of the
// throw-net instead). view() PROBES the terminal ONCE per frame through
// sugar-core's Tty ladder — ioctl(TIOCSWINSZ) on STDIN, then the
// COLUMNS/LINES environment, then /dev/tty, then a stty shell-out — and
// threads that single answer into the auto-width clamp, the row budget and
// the composite placement (each leg used to run its own probe, so a
// mid-frame resize could make them disagree). The ladder's LAST answer is
// Backend::LAST_RESORT_SIZE, 200×60. A piped run therefore renders at
// whatever that ladder reports (commonly the 200×60 last resort on a
// headless runner), NOT at a phantom 80×24: QuickPick's own 80×24 is the
// throw-only net, reached when the ladder raises or answers a zero
// dimension. The cache stores a border-free content ceiling and
// invalidates on every mutation that can change it (filter edits,
// item/prompt swaps); a memo hit is honestly RE-CLAMPED against the live
// cols at render time, so a narrowing no SIGWINCH handler invalidated
// still cannot overflow. A positive value is the OUTER width,
// negative inputs clamp to 0/auto, and it is clamped down to the live
// columns at render time (an over-cols width used to compose
// wrapping rows); a border consumes two of those cells with a
// border-consumed minimum of 3 so the runes are never sliced.
public function withWindowWidth(int $w): self

// Position the overlay at (x, y). Pure placement: visibility is unchanged
// (use show()/hide()), negative coordinates clamp to 0, and the column is
// clamped at compose time so the overlay never starts past the terminal's
// right edge (withOffset(1000, 0) used to emit 1023-cell rows).
public function withOffset(int $x, int $y): self

// Custom item formatter:
//   Closure(string $value, bool $isSelected, int $number): string
// Replaces the built-in default rendering (a '● ' cursor prefix on the
// selected row, 'N. ' ordinals, indent alignment for the rest) ENTIRELY —
// re-render $isSelected/$number yourself if you still want an indicator.
// It always receives the VALUE STRING (never an Item), even for Item objects,
// plus the selection flag and the item's ordinal. Values arrive already
// guarded (control bytes, escape sequences and forged zone sentinels are
// stripped before you see them); SGR you add survives highlighting.
public function withItemFormatter(\Closure $fn): self

// Printed ordinals on/off. Off means the formatter is handed number
// 0 for every row — the built-in default then renders the cursor dot alone,
// so opting out of numbering no longer requires replacing the formatter
// (and re-deriving the dot yourself). A custom formatter that honors the
// documented "0 = no number" contract opts out the same way.
public function withNumbered(bool $numbered = true): self

// Custom filter predicate: Closure(Item $item): bool
// Applied in addition to the built-in filter (contiguous substring match by
// default; fuzzy scoring only when withRanker() is active); return false to
// exclude the item
public function withFilterFn(\Closure $fn): self

// Plug in a sugar-fuzzy ranker (null restores the default substring filter).
// When set, a non-empty filter ranks items by descending fuzzy score (true
// subsequence matching) and highlighting follows the scored indices.
// Cost note: every keystroke re-scores the WHOLE corpus against the filter —
// on the order of hundreds of ms on 20k-item lists (the substring path is
// low double-digit ms; both figures are machine-dependent). Debounce at the
// host or keep corpora modest.
public function withRanker(?\SugarCraft\Fuzzy\FuzzyMatcher $matcher): self

// Turn the anchor rule off (false) or back on (true, the default). Off
// downgrades the substring pass to plain case-folded containment: every hit
// is kept, in corpus order, and the `N hidden by anchor bias` census drops
// to zero with the rule. Only the default path is affected — a ranker
// from withRanker() replaces the substring pass either way.
public function withAnchorBias(bool $on = true): self

// Apply a sugar-style Border to the overlay window
public function withBorder(?\SugarCraft\Style\Border $border): self

// Apply a sugar-style Style to the overlay window
public function withStyle(?\SugarCraft\Style\Style $style): self

// Attach a HelpBar (keyboard shortcut summary) below the filter list. Its
// rendered line is hard-clipped to the overlay width (no ellipsis), so a
// wide legend under-reports its own keys at narrow widths — size the
// overlay to fit the legend or keep the legend short. Auto width never
// measures the legend: help/status lines are chrome below the
// window, not content the frame is sized for, so a wide legend widens
// nothing — pass an explicit withWindowWidth() that fits it.
public function withHelpBar(?HelpBar $helpBar): self

// Attach a StatusBar (status message line) at the bottom of the overlay;
// the same hard clip to the overlay width applies.
public function withStatusBar(?StatusBar $statusBar): self

// Register a callback invoked after SIGWINCH resize events (cols, rows)
public function withOnResize(?\Closure $callback): self

// Attach SIGWINCH handler via SignalForwarder::attachSigwinchToFd (requires ext-pcntl);
// the optional $installer replaces the default pcntl delivery (demonstrated below)
public function attachSigwinch(?callable $installer = null): bool

// Replace the TTY geometry probe with a host-supplied size provider — the
// supported test/CI seam for scripted resizes (see SIGWINCH resize below);
// null restores the sugar-core Tty ladder
public function withTtySizeProvider(?\Closure $provider): self
```

> **Naming.** These builders are canonically `with*()` (house law: a
> clone-returning builder is a `with`-mutation; a discarded return is then
> visibly a no-op). The historical `set*()` names (`setPrompt`,
> `setMatchStyle`, `setWindowHeight`, `setWindowWidth`, `setOffset`,
> `setItemFormatter`, `setFilterFn`, `setRanker`) were removed outright by
> the repo-wide setter campaign (2026-12-09). There is no
> backward-compat shim: hosts must call the `with*()` builders and assign
> the returned instance.

## API — QuickPick state mutations

```php
// Show the overlay. The default is the destructive reopen: it resets the
// cursor and clobbers the filter text, restoring the full list — hosts
// relied on that reset, so it stays the default. Pass $preserve = true
// to reopen keeping the in-flight filter text, cursor and list.
public function show(bool $preserve = false): self

// Hide the overlay
public function hide(): self

// Append one or more characters to the filter text and re-filter. Resets
// the cursor to 0. Input is END-ONLY by design — the drawn caret `▏` sits
// at the end of the filter and there is no motion through it; a mid-filter
// typo means backspace/clear and retype. The MAX_FILTER_LENGTH (256
// codepoint) budget accepts input up to the cap: a paste at 255 is
// truncated so the filter lands exactly 256, never past it, and at the
// cap nothing is appended — the call is a no-op and the header edge
// shows a `⋯` overflow indicator (see filterAtCap()).
public function type(string $chars): self

// True once the filter holds MAX_FILTER_LENGTH codepoints: type() then
// appends nothing and the header edge shows the `⋯` overflow indicator.
public function filterAtCap(): bool

// Remove the last codepoint from the filter text — grapheme clusters such
// as '👍🏽' span several codepoints, so clearing one may take several
// backspaces. Unlike type(), the cursor CLAMPS to the new list
// end instead of resetting — deliberate asymmetry: narrowing preserves
// your place, widening does not.
public function backspace(): self

// Clear filter text and show all items
public function clear(): self

// Move cursor up (default 1). A step below 1 throws InvalidArgumentException
// (negative steps silently reversed direction and parked the cursor
// out of range).
public function cursorUp(int $n = 1): self

// Move cursor down (default 1). A step below 1 throws (same rule as
// cursorUp).
public function cursorDown(int $n = 1): self

// Jump to first item
public function cursorTop(): self

// Jump to last item
public function cursorBottom(): self
```

## API — QuickPick queries

```php
public function isVisible(): bool     // Whether overlay is visible (canonical)
public function isShown(): bool       // Alias of isVisible() — original name kept
public function cursor(): int        // Current 0-based cursor index
public function filterText(): string // Current filter string
public function numbered(): bool     // Whether rows carry printed ordinals (see withNumbered())
public function selected(): ?Item   // Currently selected Item (or null)
public function items(): array       // Filtered items (list<Item>)
public function itemCount(): int      // Number of visible (filtered) items
public function allCount(): int      // Total number of items
public function visibleRows(): int // ITEM rows the painted band currently affords (0 when starved)
public function windowTop(): int   // 0-based index into items() of the first painted row
public function matchIndices(Item $item): ?array  // Ranked match indices (codepoints into value()) from the last ranked pass; null on the substring path / empty filter / unscored item
public function border(): ?\SugarCraft\Style\Border
public function style(): ?\SugarCraft\Style\Style
public function helpBar(): ?HelpBar
public function statusBar(): ?StatusBar
public function onResize(): ?\Closure  // Registered resize callback (cols, rows)
```

## API — QuickPick rendering

```php
// Composite the overlay over a background view and return the result.
public function view(string $backgroundView): string
```

The method was originally declared `View()`. It is now lowercase `view()`,
matching PSR-1 and the Model–Update–View render contract of `QuickPickHost::view()`. Nothing to
migrate: PHP resolves method names case-insensitively, so an existing
`$h->View($bg)` call still binds here.

## API — mouse rows

The pointer contract, published since December 2026: the picker owns the
**zone-id vocabulary** for its filter-result rows; the host marks the
rows it paints and routes hits back. `view()` itself never emits zone
markup — see the sentinel note below.

```php
// Zone-id prefix for one filter-result row. A hit whose id starts with
// this prefix belongs to the picker; anything else is foreign.
public const ROW_ZONE_PREFIX = 'quickpick:row:';

// The zone id a host should attach to the row at FILTERED ordinal
// $index. Shape: `quickpick:row:<epoch>:<index>` — <epoch> is the
// generation of the filtered list. A negative $index throws
// InvalidArgumentException. Ids are round-trip-only: mint them here,
// hand them back to itemAtRowZoneId(); a host that parses the legs
// itself is re-implementing the staleness rule.
public function rowZoneId(int $index): string

// Resolve a row hit back to the Item it targets, or null when the hit
// is foreign, malformed, or STALE (the list changed since the frame
// carrying the zone was painted). Accepts both shapes a host may hand
// back: the bare id exactly as rowZoneId() mints it, and the
// sentinel-wrapped opening tag as it sits raw in a frame
// (Sentinel::OPEN . $id . Sentinel::CLOSE . …). Never throws.
public function itemAtRowZoneId(string $zoneId): ?Item

// Aim the cursor at the row the user clicked; selected() then answers
// that item. $index is a filtered ordinal — the same leg you minted
// with rowZoneId() — never a raw screen row, which would count header
// and hint rows too. Throws InvalidArgumentException outside the
// current filter result.
public function clickRow(int $index): self
```

**Round-trip.** `rowZoneId($row)` at paint time → mark the row with the
id → `itemAtRowZoneId($id)` at hit time. The id is a token exchanged
between exactly those two calls; every minted id is validated through
sugar-mouse's `Mark::isValidId()`, so the lib never mints an id its own
scanner could not parse.

**Host marks, not the lib.** The picker never wraps rows in zone
sentinels inside `view()`: sugar-core's `Width` measures a lone sentinel
as one cell, but a tag is sentinel + id + sentinel —
`Width::of(OPEN . $id . CLOSE)` is 19 cells for the documented id shape
— so in-band tags would corrupt the grid the composition math defends.
The house pattern is sugar-overlay's `Veil`, which wraps zones at
COMPOSITION time (`sugar-overlay` `Veil::mark()` / `Veil::composite()`)
— the host wraps its own painted rows the same way, and the picker's
bytes stay sentinel-free.

**Generation epoch.** The `<epoch>` leg is the filtered list's
generation. It bumps on every mutation that re-derives that list
(`withItems()`, `withFilterFn()`, `withRanker()`, `withAnchorBias()`,
`show()` without `preserve`, `type()`, `backspace()`, `clear()`), so a
captured id
resolves only against the very list it was painted from — after a
same-length list SWAP, a same-ordinal hit answers `null` instead of
handing back the different item now sitting at that ordinal. Mutations
that leave the filtered list alone (cursor moves, `withPrompt()`,
visibility, `show(preserve: true)`) never bump it, so ids stay live
across ordinary repaints.

**Throw/null polarity.** Id-shaped input — bytes arriving off the wire —
is answered quietly: `itemAtRowZoneId()` returns `null` for foreign
prefixes, junk, malformed tags, out-of-range ordinals and stale
generations, because routing a stale hit is ordinary mouse-life.
Index-shaped input — a number the host computed itself — is answered
loudly: `rowZoneId()` throws on a negative index and `clickRow()`
throws outside the current filter result. A host mis-deriving a row
from a screen coordinate fails fast instead of selecting the wrong
item.

**Enter parity.** `clickRow($row)` is the mouse leg of the keyboard
accept path: the returned clone's `selected()` answers the clicked Item
exactly as a `cursorDown()` to that row would — read `selected()`, then
`hide()`, the same sequence the keyboard table documents. Like every
other mutation it is a fluent clone: bind it.

For pointer, remote and switch-access hosts this vocabulary *is* the
alternative-input path: selecting a row needs no keyboard event at all.

## Grouped rows

The library never derives groups — only the host knows an item's section.
Supply a label resolver and opt the headers on:

```php
$pick = $pick
    ->withGroupLabel(static fn (string $value): ?string => match (true) {
        str_starts_with($value, 'src/') => 'Source',
        str_starts_with($value, 'tests/') => 'Tests',
        default => null,          // null or '' = ungrouped
    })
    ->withGroupHeaders()          // default OFF: frames stay byte-identical
    ->withGroupHeaderStyle("\e[1;36m");
```

Headers are display-only furniture: they label contiguous runs (a run that
resumes after another label gets a fresh header), they never enter the
cursor index or the `quickpick:row:<epoch>:<index>` mouse-zone
vocabulary (*API — mouse rows* above), and every header is COUNTED
IN the row budget: the window walk pays for each header it emits,
shrinks the item count so all emitted
lines fit the budget, keeps the selected row painted (the window slides to
it), and the overflow marker survives headers instead of being sliced off.
Label text goes through the same untrusted sweep as item values, so a
forged hyperlink in a host label cannot reach the screen.

## API — Item interface

```php
use SugarCraft\QuickPick\Item;
use SugarCraft\QuickPick\FilteredItem;

// Item contract
interface Item {
    public function number(): int;  // 1-based ordinal for display
    public function value(): string; // Display text
}

// Numbered item implementation
final readonly class FilteredItem implements Item {
    public function __construct(private int $number, private string $value) {}
    public static function new(int $number, string $value): self; // house factory, same seeds
    public function number(): int { return $this->number; }
    public function value(): string { return $this->value; }
}
```

## History persistence

This lib stopped shipping its own history store in December 2026. The one
surviving `FileHistory` lives in **sugar-readline**
(`SugarCraft\Readline\History\FileHistory`) and absorbed this package's three
laws there: an eager `baseDir` confine jail on the constructor, bounded 64 KiB
read rows (a row that fills the window without a newline is drained whole,
dropped, and counted by `droppedOversizedLines()`), and short-write verification
with rollback on the append fast path. Hosts keep selection history by injecting
values read from that store into `withItems()`; ordinals stay positional
(`FilteredItem` numbers are display seeds, not archive keys).

One caution for hosts that reach past selections: `filterText()` returns the filter
**raw as typed** — control bytes, newlines, and invalid UTF-8 included
(`type("\xff\xfe")` stores `fffe`; `type("a\nb")` stores `610a62`) — so guard or
sweep it yourself before writing it into `FileHistory`; the untrusted-text path
protects the screen, not the store.

## API — HelpBar

```php
use SugarCraft\QuickPick\HelpBar;

// Create with optional shortcuts — word-form labels are the
// screen-reader-safe choice (see the note below the fence)
$bar = new HelpBar([
    'Up/Down' => 'navigate',
    'Enter'   => 'select',
    'PgUp'    => 'page back',   // redundant next to Up/Down...
]);

// ...so drop it again: withoutShortcut() removes an entry by key
$bar = $bar->withoutShortcut('PgUp')
           ->withShortcut('Ctrl+R', 'reload');

// HelpBar::new($shortcuts, $visible) is the house factory — same seeds. The
// optional bool starts the bar hidden: new HelpBar([], visible: false)
// renders '' until show().

// Read back the entries (key → description)
$shortcuts = $bar->shortcuts();

// Render: "Up/Down: navigate │ Enter: select │ Ctrl+R: reload"
echo $bar->render();

// Visibility lives on both bars (Visible trait): show() / hide() /
// isVisible(), all fluent except the query. A hidden bar renders the empty
// string — that is how the overlay omits the line entirely:
$bar->hide()->render();       // ''
$bar->hide()->isVisible();    // false
$bar->show()->isVisible();    // true
```

Shortcut labels are free-form strings rendered verbatim, so prefer word-form
entries like 'Up/Down' over glyphs like '↑↓' for screen-reader listeners —
the frame interprets neither, the difference is purely what a reader hears.

## API — StatusBar

```php
use SugarCraft\QuickPick\StatusBar;

// Create with optional message
$bar = new StatusBar('3 of 12 items');

// StatusBar::new($message, $visible) is the house factory — same seeds; the
// second constructor parameter is the optional visibility flag (default true).

// Fluent setters
$bar = $bar->withMessage('Searching...')   // replaces the constructor message
           ->withSegment('count', '7');    // named segment

// Read back the message and the named segments (name → value)
$message  = $bar->message();
$segments = $bar->segments();

// Render: "[count: 7] Searching..."
echo $bar->render();

// Each call removes exactly one thing — a named segment, the message, or
// visibility — and returns a clone: $bar itself still holds the state echoed
// above, so all three lines start from the same full frame:
$bar->withoutSegment('count')->render(); // 'Searching...'
$bar->withNoMessage()->render();         // '[count: 7]'
$bar->hide()->render();                  // '' — a hidden bar renders empty
$bar->hide()->isVisible();               // false — the query completes the
$bar->show()->isVisible();               // true  — show()/hide()/isVisible() trio
```

## Wiring keyboard input

QuickPick **reads no input itself**. It holds state and renders; your event
loop decodes terminal keys and forwards them. A conventional mapping:

| Key | Call |
|-----|------|
| printable text | `$h = $h->type($s)` |
| Backspace | `$h = $h->backspace()` |
| Ctrl+U | `$h = $h->clear()` |
| Up / Down | `$h = $h->cursorUp()` / `$h->cursorDown()` (step argument optional; there are no page keys — a paging host steps by `$h->visibleRows()`, the live band the frame actually paints) |
| Home / End | `$h = $h->cursorTop()` / `$h->cursorBottom()` |
| Enter (accept) | `$choice = $h->selected()` — `null` means nothing to accept — then `$h = $h->hide()` |
| Esc (cancel) | `$h = $h->hide()` |

`hide()` is not `accept()`: the overlay simply stops rendering; reading
`selected()` **before** hiding is your accept path. The `QuickPickHost`
interface's `update(QuickPick $model, string $msg): array` — returning
`[$host, $picker]` — expects exactly this forwarding —
`$msg` strings are host-defined, nothing in this library decodes them.

## Wiring pointer input

Same split as the keyboard table above: QuickPick decodes no pointer
events. Your loop hit-tests the frame you painted and forwards the
result through the mouse row API (*API — mouse rows* above).

> **The index-space trap.** Zone ids key by **filtered row
> index** — the position in `items()` after the current filter pass —
> while `number()` (and the `$number` argument `withItemFormatter()`
> receives) is the **item ordinal**, a 1-based display seed from the
> full corpus. The two index spaces agree only while nothing is
> filtered; once a filter narrows the list, a host that tags rows with
> the formatter's `$number` silently clicks the wrong row. Tag with the
> `foreach` key over `items()`, never with `$item->number()`.

```php
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\MouseEvent;
use SugarCraft\Mouse\Scan;
use SugarCraft\QuickPick\QuickPick;

$h = QuickPick::new(['apple', 'banana', 'cherry', 'date'])->show();

// Paint: tag each row you draw with the id minted for its FILTERED
// index — the key of items() — never with $item->number().
$ids = [];
$frame = '';
foreach ($h->items() as $row => $item) {
    $ids[$row] = $h->rowZoneId($row);
    $frame .= Mark::zone($ids[$row], $item->value()) . "\n";
}

// Hit: your event loop decoded a click; Scan::parse answers the painted
// frame as id => Zone (1-based cols/rows).
$event = MouseEvent::press(3, 2);   // (col, row) — the 'banana' row
foreach (Scan::parse($frame) as $id => $zone) {
    if (!$zone->inBounds($event)) {
        continue;
    }
    if (($hit = $h->itemAtRowZoneId($id)) === null) {
        continue;                    // stale or foreign hit — ignored quietly
    }
    $h = $h->clickRow((int) array_search($id, $ids, true));
    echo $h->selected()?->value(), "\n";   // banana — Enter parity
    $h = $h->hide();
}
```

A host that hit-tests the raw frame itself, without running `Scan::parse`
first, can hand the sentinel-wrapped opening tag straight to
`itemAtRowZoneId()` — both shapes are accepted; the staleness check is
the id's epoch leg, wherever the id came from.

> **Owner row (the emit-zones alternative).** The lib could instead wrap
> its own rows inside `view()` for clickability out of the box. That
> would change the frame bytes every existing host renders — sentinels
> in the output, and the full-tag width (the id plus both sentinels, 19
> cells for the documented shape) inside the composition math — so it is
> recorded as an **owner call, not taken
> here**; the shipped default is docs-only: the host marks at
> composition time, as above.

## SIGWINCH resize

```php
use SugarCraft\QuickPick\QuickPick;

$h = QuickPick::new($items)
    ->withOnResize(function (int $cols, int $rows): void {
        echo "Terminal resized to {$cols}x{$rows}\n";
    });

// attachSigwinch() returns bool — whether the handler installed — not the
// QuickPick, so call it on its own line rather than continuing the chain.
if ($h->attachSigwinch() === false) {
    // A genuine install failure: no sugar-pty (suggested, not required), no
    // ext-pcntl, no SIGWINCH support, the OS refused pcntl_signal(), or no
    // withOnResize() callback was registered.
    // Poll the size yourself, or simply carry on without resize events.
}
```

Two ways to live without sugar-pty. The plain one: handle the signal in
your own runtime and tell the picker its cached width is stale — one call
covers the whole clone family because the width holder is shared:

```php
$loop->addSignal(SIGWINCH, function () use (&$h): void {
    $h->invalidateAutoWidth();   // next view() re-measures from the terminal
});
```

A scripted resize in a test or CI harness needs no signal at all: point
`withTtySizeProvider()` at a closure answering `{cols, rows}` and call
`invalidateAutoWidth()` — the provider replaces the real Tty probe outright,
so in production that swap is a deliberate choice, not an accident. Pass
`null` to restore the sugar-core `Tty` ladder.

The wired one: pass an installer callable. It receives the descriptor to
watch, the geometry probe, and the composed handler (invalidation + your
`withOnResize` callback), and answers whether it installed — reuse the
library's exact semantics over any delivery mechanism you have:

```php
$h->attachSigwinch(
    fn(int $fd, callable $probe, \Closure $handler): bool => my_signal_registry::watch(SIGWINCH,
        static fn(): void => $handler(...$probe()),
    ),
);
```

Installing and reporting are separate facts. A `true` return only says the
handler is wired up: SIGWINCH is raised by the terminal driver, so on a
non-tty STDIN (pipe, redirect) the callback may simply never fire even
though the attach succeeded. If you want a size-polling fallback, gate it
on `stream_isatty(STDIN)` — not on the return value.

The width memo and the resize callback are both shared objects, not
per-instance properties, so a resize invalidates the whole clone family at
once and no callback identity is frozen at attach: attach before or after
your fluent pipeline settles, the live clone still sees every geometry
change, and `withOnResize()` works in any order relative to
`attachSigwinch()` — a callback set (or cleared with `withOnResize(null)`)
on a clone made after the attach retargets (detaches) the installed handler
on the very next signal, without re-attaching the signal disposition.

Signals are process-global. In a long-lived host (PHP-FPM worker, ReactPHP
daemon, test suite) detach them at session teardown with
`SugarCraft\Pty\SignalForwarder::reset()` — when you used the default
installer; your own `$installer` owns its teardown.

## Composition contract — QuickPickHost

Implement `QuickPickHost` to use QuickPick inside a larger Model–Update–View
application. `update()` answers a TWO-element array — `[host, picker]` —
because every keystroke on a QuickPick is a fresh fluent clone: the tuple
carries the updated picker back, so the host needs no mutable state
whatsoever (the single-value `: Model` shape used to force it).

```php
use SugarCraft\QuickPick\QuickPick;
use SugarCraft\QuickPick\QuickPickHost;

final class MyModel implements QuickPickHost {
    /** @return array{0: QuickPickHost, 1: QuickPick} */
    public function update(QuickPick $model, string $msg): array {
        $next = match ($msg) {
            'down'  => $model->cursorDown(),
            'up'    => $model->cursorUp(),
            default => $model,
        };
        return [$this, $next];
    }

    public function view(QuickPick $model): string {
        return $model->view($this->background);
    }
}
```

> **Naming.** The contract shipped as `Model` — the bare word collided with
> sugar-core's house `SugarCraft\Core\Model`, a different shape. The
> old name remains as an empty `@deprecated` alias (`interface Model extends
> QuickPickHost`), so `instanceof` checks and type-hints keep resolving;
> IMPLEMENTORS of the old single-return shape must adopt the tuple — the
> alias cannot abstract a signature change.

## Using QuickPick as a model-only engine

`QuickPick` is not a TEA `Model` and does not become one: the class itself
implements nothing (`src/QuickPick.php:56` — `final class QuickPick`, no
interface), and `QuickPickHost` above is a contract the HOST implements, not
a superclass the engine needs. The filter/cursor/selection layer is
therefore usable on its own, and a host that paints its own rows never
calls `view()`. That is how every in-repo consumer actually uses it:

- `candy-code/src/Tui/HistorySearch.php` and
  `candy-code/src/Tui/MessagePicker/MessagePicker.php` rebuild the engine
  per keystroke (`QuickPick::new($entries)->withFilterFn(...)`) and read
  the survivors back through `items()`; MessagePicker keeps its own
  `msg-row:` zone vocabulary rather than the picker's.
- `sugar-dashboard/src/Components/Form/CommandPalette.php` seeds a
  `withRanker()` engine, calls `type($query)` on it, and renders the
  returned `items()` in its own component loop — the engine cursor is
  unused there.
- `candy-ssh-launcher/src/Picker.php` holds the engine as its model state
  and drives `type()` / `cursorUp()` / `cursorDown()` from its own key
  loop, drawing each row itself.

The split is the same across all four: **the host owns rows, keys and
zones; the engine owns items, filter and cursor.** Two internals the engine
once kept private are now published queries. The per-item match indices for
highlighting — which ssh-launcher's `matchesFromModel()` used to re-derive by
re-running `matchAll()` over the whole filtered set every frame — are now a
pure read off the carried WeakMap via `matchIndices()`, so a highlight
host drops from O(corpus)/frame to O(visible rows); the adoption leg belongs to
the `candy-ssh-launcher` Picker seat that consumes it. The visible-row budget
for paging closed the same way: `visibleRows()` and `windowTop()` answer the
band the frame actually paints (the same reservation math behind the `↕
showing a-b of n` marker), so a paging host steps by the query instead of
hand-mirroring it — ssh-launcher's `pageSpan()` can now delegate. The mouse
row-zone vocabulary (`rowZoneId()` / `itemAtRowZoneId()` / `clickRow()`, the
`quickpick:row:` ids) landed with the generation-epoch zones and is documented
under *API — mouse rows* above; a pointer host marks rows at paint time with
`rowZoneId()` and resolves hits through `itemAtRowZoneId()` instead of
re-deriving rows by hand.

The flip side is worth stating plainly: `view()` and that mouse row-zone
API have ZERO in-repo consumers today — every claim about them in this
README is exercised by the package's own tests, not by a shipping app.

```php
use SugarCraft\QuickPick\QuickPick;

// The engine alone: items + filter + cursor. No frame is ever composed.
$pick = QuickPick::new(['apple', 'banana', 'cherry', 'date', 'elderberry']);

$pick = $pick->type('a');            // host decoded the key; engine re-filters
foreach ($pick->items() as $item) {  // host owns the rows: draw them your way
    echo $item->value(), "\n";        // apple, banana, date
}
$pick = $pick->cursorDown();         // host owns the keys; engine owns the cursor
echo $pick->cursor(), ' -> ', $pick->selected()?->value() ?? '(none)', "\n";
// 1 -> banana
```

## License

MIT

## Credits & inspiration

Originally inspired by [Genekkion/theHermit](https://github.com/Genekkion/theHermit) — the antecedent's own tagline, "a fuzzy finder / quick-fix overlay for terminal UIs"; SugarCraft is developed as a native PHP project.

### Divergences from the antecedent

Four upstream behaviors were consciously not ported as-is; each is a
design stance, not a gap (the first three dated 2026-11, the fourth
2026-12-21, reviewed against the whole surface):

- **No `title`/`titleStyle` channel** — upstream's framed heading row above
  the list has no equivalent here. The header IS the prompt+filter line;
  hosts that need a title render it in the background view or attach a
  `StatusBar`. (`withPrompt()` covers the in-frame label role.)
- **No auto-centering** — upstream recomputes its left padding on every
  resize message; this lib keeps positioning MANUAL (`withOffset(x, y)`).
  The frame is composed over the host's own string, so centering math
  belongs to whoever owns that string — an automatic padding would fight
  host layouts that are not full-screen.
- **Frameless, colorless by default** — upstream ships bordered, colored
  lipgloss styling out of the box. The default here is pure Unicode runes
  (no SGR at all, border off), because the overlay is designed to sit on
  arbitrary host output without repainting it; border and style are opt-in
  (`withBorder()`, `withStyle()`, `withMatchStyle()`).
- **Numbered by default** (dated 2026-12-21) — upstream's ordinals are
  opt-in: its model carries an `isNumbered` flag gating the printed `N.`
  prefix. The default here is inverted — rows carry their ordinal out of
  the box and `withNumbered(false)` is the opt-out. On a shortlist the
  number IS a selection affordance, so it ships printed; switched off,
  the item formatter is handed number 0 for every row and the house
  default renders dot-only.

### Where it fits

QuickPick is a TRANSIENT SELECTION overlay: a fuzzy-filtered choice on top of
a view string you already render — command palette, file picker, quick-pick.
It is not a form control: if the choice is one field inside a larger
input flow, `sugar-forms`/`sugar-widgets` own that lifecycle (focus, submit,
validation); if you need a persistent interactive table, that is
`sugar-table` or `sugar-treelist`. It is consumed in-repo: `candy-code`'s
`HistorySearch` and `MessagePicker`, `sugar-dashboard`'s `CommandPalette` and
`candy-ssh-launcher`'s `Picker` all drive it — every one of them model-only
(see *Using QuickPick as a model-only engine* above). The sentence this
paragraph carried until 2026-12-17 — "no in-repo app consumes it" — was false
to disk. Upstream mapping lives in
`docs/MATCHUPS.md`; the pre-port pattern research (Bubble Tea, bubbles/list,
readline histories, Fish) is kept in
`docs/research/libraries/sugar-quickpick-research.md`, which carries a dated
status banner against the shipped surface.
