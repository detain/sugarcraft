<img src=".assets/icon.png" alt="sugar-table" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-table)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-table)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-table?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-table)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarTable

sugar-table — a customizable data table component for PHP 8.3+ terminal UIs: programmatic row cursor, keyboard-driven scrolling, and per-cell styling. The TEA path (`update()`/`step()`) consumes key and wheel events directly, resolving them through `TableKeyMap` onto shared intents; raw clicks carry terminal-absolute coordinates, so the host hit-tests those and sends the row's `ClickRowMsg` (the imperative cursor + scroll API stays for hosts that prefer to wire events themselves).

## Contents

- [Features](#features)
- [Install](#install)
- [Quick Start](#quick-start)
- [Where this fits](#where-this-fits)
- [Columns](#columns)
- [Rows](#rows)
- [Navigation & Sorting](#navigation--sorting)
- [Keyboard Navigation](#keyboard-navigation)
- [TEA Update Path (Model)](#tea-update-path-model)
- [Global Search](#global-search)
- [Missing Data Indicator](#missing-data-indicator)
- [Empty States](#empty-states)
- [Pagination](#pagination)
- [Viewport Virtualization](#viewport-virtualization)
- [Frozen Columns](#frozen-columns)
- [Horizontal Scroll](#horizontal-scroll)
- [Column Visibility Toggle](#column-visibility-toggle)
- [Column Width Computation](#column-width-computation)
- [Keeping a Table Across Frames](#keeping-a-table-across-frames)
- [Internationalization](#internationalization)
- [Security & Untrusted Content](#security--untrusted-content)
- [Accessibility](#accessibility)
- [Border Styling](#border-styling)
- [Cell Padding Control](#cell-padding-control)
- [Multiline Rows](#multiline-rows)
- [Row Expansion](#row-expansion)
- [Multi-Row Selection (Checked Rows)](#multi-row-selection-checked-rows)
- [Divergences from Upstream](#divergences-from-upstream)
- [Full API at a Glance](#full-api-at-a-glance)
- [Accessors](#accessors)
- [Shared Foundations](#shared-foundations)
- [Snapshot Tests](#snapshot-tests)
- [License](#license)
- [Credits & inspiration](#credits--inspiration)
- [Naming (camelCase house API)](#naming-camelcase-house-api)

## Features

- **Column definitions**: key (uniqueness is enforced at construction — a duplicate key in `fromColumns()`/`withColumns()` raises `InvalidArgumentException` naming it), title, width (fixed or flexible), optional style
- **Row data**: each `Row` carries a key-value map (`RowData`). `withRows()` /
  `addRows()` / `addRow()` take `Row` objects or plain key-map arrays, coerced
  to rows at the entry point; a list element of any other type throws
  `InvalidArgumentException` naming the index. A value renders as text when it is scalar or `__toString`-able
  (booleans print as `1` or nothing); arrays, resources and other non-scalars
  render as an empty string. A key the row omits shows the missing-data
  placeholder (see Missing Data Indicator)
- **Styled cells**: `StyledCell` wraps value + ANSI style, overrides row/column/base styles (never string-cast one directly — see Rows)
- **Row styles**: zebra striping, bold rows, per-row ANSI styling
- **Selection**: single-row cursor via `selectNext()`/`selectPrevious()`/`withSelectedIndex()`; row 0 carries the highlight on first render (use `withSelectable(false)` for a cursorless table); `handleScrollKey()` scrolls
- **Pagination**: page size, page navigation, auto footer
- **Sorting**: asc/desc, multi-column sort, numeric + string sort
- **Filtering**: filter by column text
- **Frozen columns**: pins a contiguous prefix of columns from the left; an index set outside that rule raises `InvalidArgumentException`
- **Horizontal scroll**: max width with overflow, frozen columns stay visible
- **Missing data indicator**: configurable placeholder for absent cells — the default `--` (a double hyphen, chosen over a lone `-` that collides with minus signs and host names) can still be replaced with `withMissingIndicator('(empty)')` for an unmistakable absent-cell signal
- **Border styling**: `withBorder(Border $border)` — consume any `SugarCraft\Style\Border` family (normal/rounded/thick/double/block/ascii/hidden/markdownBorder) + `withBorderStyle(string|Style|TextStyle $ansiStyle)` for ANSI color/styling on default border
- **Borderless mode**: `withBorderless()` — renders no outer box (no top/bottom border rows, no left/right border columns; a single space separates columns) so the table composes inside another bordered shell (e.g. a sugar-panels content box) without a double border. A selected row's reverse-video highlight stays continuous across the column gaps
- **Width control**: `withWidth(int $cols)` pins the total render width;
  `ColumnWidth::Flex` columns split the leftover room by weight. Default
  `cellPadding` is 0 (flush) — chosen for width economy; `withCellPadding(1)`
  buys readability when columns run together
- **Pin exactness**: the pin is honoured both ways. Pinning BELOW the declared
  widths scales the visible columns down proportionally (their content clips
  with a visible `…` rather than vanishing). Pinning ABOVE the natural width
  with no `Flex`/`Percent` column to absorb the surplus throws rather than
  silently rendering narrower than `$cols`. Lines are clamped at the frame
  edge, never padded past it
- **Viewport virtualization**: render only visible rows via `withViewportHeight()` + `withScrollY()`
- **Render cost**: O(visible cells) per frame (flat-grid pass); the Content/Dynamic width calculation scans the full row set once per width memo — keep large datasets viewport-scoped and hold one `Table` across frames (see Keeping a Table Across Frames)
- **Column width modes**: `ColumnWidth` enum — Fixed, Percent, Dynamic, Content, Flex
- **Cell text wrapping**: `WrapMode` enum — None, WordWrap, Character
- **Multiline row rendering**: `withMultilineMode(bool $multiline)` — when enabled, rows expand to the maximum height of any cell; when disabled (default), cells are clamped to one line (backward compatible)

## Install

```bash
composer require sugarcraft/sugar-table
```

## Quick Start

Plain key-map arrays are coerced to rows — write `Row::new(RowData::from(…))`
only when you need row-level styling or per-cell `StyledCell`s (see Rows).

```php
use SugarCraft\Table\{Column, Table};

$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
])->withRows([
    ['id' => '1', 'name' => 'Alice', 'city' => 'NYC'],
    ['id' => '2', 'name' => 'Bob',   'city' => 'LA'],
    ['id' => '3', 'name' => 'Carol', 'city' => 'CHI'],
]);

echo $t->view();
```

`addRow()` and `addRows()` take the same plain-array form. Runnable
references: `php examples/basic.php`, `php examples/features.php`.

## Where this fits

sugar-table renders through sugar-cellbuffer and leans on sugar-core (TEA
runtime types), sugar-input (key decoding behind `TableKeyMap`), sugar-mouse
(zone markers) and sugar-style (`Border` family). Its fleet consumer today
is candy-sql (`src/ResultTable.php` and the admin report pages). For static,
non-interactive table output — a one-shot report string rather than a live
component — reach for `SugarCraft\Style\Table\Table` (sugar-style's static
renderer) instead; sugar-table earns its keep when a user pages, sorts,
filters, selects or scrolls the rows.

## Columns

```php
Column::new($key, $title, $width)        // key, display title, fixed width
    ->withFlexibleWidth($share)          // weight when ColumnWidth::Flex splits leftover
    ->withFlexWidth($share)              // same, named after upstream NewFlexColumn's flexFactor, so Go ports read 1:1
    ->withMaxWidth($max)                 // hard width ceiling, applied after flex distribution (content truncates with '…'; 0 = none)
    ->withStyle('1;34')                  // ANSI SGR style
    ->withFilterable()                   // opt into search/Filter scanning (see Global Search)
    ->withAlignLeft()                    // left-align (default is right)
    ->withWidthMode($mode, $percent)     // the single width-mechanism spelling: ColumnWidth::Fixed|Percent|Dynamic|Content|Flex; $percent required for Percent, discarded by every other mode
    ->withColumnWidth($mode, $percent)   // legacy spelling, percent defaults 0.0; same normalization applies
    ->withWrapMode(WrapMode::None)       // WrapMode::None|WordWrap|Character
```

### ColumnWidth Enum

`ColumnWidth` specifies how a column's width is computed at render time.
The table computes actual widths in `computeColumnWidths($tableWidth)` and uses
them consistently throughout rendering (header, data cells, separators).
A `Fixed` width is a non-negative integer: `Column::new()` throws on a
negative width (`InvalidArgumentException` naming the column — the constructor
is the choke point every wither passes through) and accepts 0, which lays out
an empty column.

| Case        | Description                                              |
|-------------|----------------------------------------------------------|
| `Fixed`     | Fixed character count (uses `Column.width`)                |
| `Percent`   | Percentage of total table width (uses `Column.percentValue`, 0–100) |
| `Flex`      | Weighted share of the leftover room (weight = `withFlexibleWidth`, default 1) |
| `Dynamic`   | Min-width from content, flex share of remaining space     |
| `Content`   | Exactly fit content (min 1 char)                           |

```php
use SugarCraft\Table\ColumnWidth;

// The single spelling is withWidthMode(mode[, percent]): percent belongs
// only to Percent, and any other mode discards it rather than storing a
// value the resolver can never honour.

// Fixed 10-character column
$col = Column::new('id', 'ID', 10)
    ->withWidthMode(ColumnWidth::Fixed);

// 25% of table width
$col = Column::new('name', 'Name', 20)
    ->withWidthMode(ColumnWidth::Percent, 25.0);

// Dynamic (content width or flex share, whichever is larger)
$col = Column::new('city', 'City', 15)
    ->withWidthMode(ColumnWidth::Dynamic);

// Content-based (exact fit to widest cell)
$col = Column::new('email', 'Email', 30)
    ->withWidthMode(ColumnWidth::Content);
```

**Dynamic + Content example** — auto-size two columns while a third takes 25%:

```php
$t = Table::fromColumns([
    Column::new('id',   'ID',     5)
        ->withWidthMode(ColumnWidth::Fixed),
    Column::new('name', 'Name',  20)
        ->withWidthMode(ColumnWidth::Dynamic),        // auto-size to content
    Column::new('note', 'Note',  10)
        ->withWidthMode(ColumnWidth::Content),        // exact content fit
    Column::new('pct',  'Pct',    0)
        ->withWidthMode(ColumnWidth::Percent, 25.0),  // always 25% of table
])->withRows([...]);

echo $t->view();  // pct takes 25% of the table width, id stays 5, the three
                  // interior gaps (4 columns -> 3 gaps) come off first — name
                  // (Dynamic) and note (Content) share what remains
```

### WrapMode Enum

`WrapMode` controls how cell text is wrapped:

| Case        | Description                                              |
|-------------|----------------------------------------------------------|
| `None`      | Truncate at the column width and append … (U+2026)     |
| `WordWrap`  | Break at word boundaries                                  |
| `Character` | Break at any character (grapheme) boundary, no padding on last line |

```php
use SugarCraft\Table\{Column, WrapMode};

$col = Column::new('desc', 'Description', 20)
    ->withWrapMode(WrapMode::WordWrap);  // or WrapMode::Character or WrapMode::None
```

## Rows

Load rows in bulk — `withRows()` (replace) or `addRows()` (append) copy the
whole set once. `addRow()` appends a single row and is fine occasionally, but
building N rows by looping it is O(N²) immutable copies.

```php
$row = Row::new($rowData)
    ->withStyle('1')                    // bold entire row
    ->withZebra();                      // opt this row into a stripe (needs the table switch)

// Styled cell (overrides row+column style)
StyledCell::new('value', '31;1')        // red bold cell

// Zebra striping is two-level: the table switch arms it (default off),
// row opt-ins select which rows stripe.
$t = $t->withZebra(true);
```

**Stripe model**: the even slot defaults to `30;47` (black on white), the odd
slot to no style; `withZebraStyleEven()` / `withZebraStyleOdd()` replace
either with an SGR string, a `CellBuffer\Style` or a `SugarCraft\Style\Style`.
The selected row never carries a stripe — the cursor band is the single
highlight, so a selected striped row renders byte-identically to a selected
unstriped one.
`Row::withZebra(bool $on = true)` opts a row into the ODD stripe explicitly,
overriding its positional parity; `withZebra(false)` (or no call at all)
leaves parity in charge. While the table switch is on, rows without an
opt-in stripe by position: even `rowIndex` takes the `30;47` stripe, odd
does not. With the switch off — the default — nothing stripes, whatever the
rows ask for. (ST-28: the earlier `withZebra(int $styleIndex)` two-state
selector was a fake — only 0/1 ever differed and 0 duplicated the even
position's own stripe; the bool names exactly what the state can mean.
Pre-1.0 hard switch; no caller in the census passed a non-default index.)

**String-cast warning**: `(string)` on a `StyledCell` (and every implicit
`Stringable` coercion — `echo`, `print`, `sprintf('%s')`, concatenation) emits
its raw value wrapped in the cell's SGR codes with **no sanitization**. Never
cast cells that hold untrusted input; render through `Table::view()`, which
sanitizes every cell's text.

## Navigation & Sorting

```php
$t = $t->sortBy('name', ascending: true);
$t = $t->filter('name', 'alice');       // filter column by text
$t = $t->selectNext();                  // move cursor down
$t = $t->selectPrevious();              // move cursor up
$t->currentRow();                   // selected Row or null (not RowData!)
$t->currentRowData();                // selected RowData or null
```

The rendered table carries no sort-direction or filter marker in its output —
but the active state is readable, not write-only: `sortColumns()` returns the
sort stack in priority order, `activeFilters()` the per-column filter texts,
and `searchText()` the global needle, so hosts that show their own decorations
(sort arrows, filter chips) read them back instead of shadow-tracking what
they passed in. `totalWidth()` exposes the solved render budget in columns —
the number the frame lays out against — so a host composes panes around the
table without pre-computing it by hand.

`sortBy()` has the full signature `sortBy(string $colKey, bool $ascending = true, bool $primary = true)`:

```php
// Multi-column: city ascending, then age descending within each city.
// Secondary sorts require primary: false.
$t = $t->sortBy('city')
        ->sortBy('age', ascending: false, primary: false);
```

- `sortBy()` is deterministic: the `$ascending` flag decides the direction,
  so re-applying the same sort never flips it. The header-style flip lives
  in `toggleSort(string $colKey): self` — on the sole active sort key it
  toggles asc/desc; otherwise the key becomes the primary ascending sort
- An unknown column key throws `InvalidArgumentException`
- `clearSort()` removes all sorting

### Sort Types and Comparator Hook

By default a column compares as a float when both sides are numeric and as
case-insensitive text otherwise (`SortType::Auto`). Per column:

```php
use SugarCraft\Table\SortType;

Column::new('file', 'File', 12)->withSortType(SortType::Natural);   // item2 < item10
Column::new('zip',  'Zip',   6)->withSortType(SortType::Text);      // '10' < '9', never numeric
Column::new('ver',  'Ver',   8)->withSortFunc(
    static fn (mixed $a, mixed $b): int => version_compare((string) $a, (string) $b),
);
```

`withSortFunc()` receives the two cells' raw values (a `StyledCell` is
unwrapped), returns the ascending comparison, and wins over the sort type;
the table flips it for descending. `null` clears it.

## Keyboard Navigation

Scroll the table vertically using keyboard input via `scrollYForKey()` and `handleScrollKey()` (`handleKey()` is the older, deprecated alias — the name promised navigation while it only ever scrolls):

`handleScrollKey()` drives vertical scrolling ONLY. Moving the row cursor
(`selectNext()`/`selectPrevious()`), turning pages (`withPage()`/`nextPage()`/
`previousPage()`) and horizontal panning (`withScrollX()`) are separate API
calls — no key constant performs them, so the host must map its own keys to them.

```php
use SugarCraft\Table\Table;

// Key constants for navigation
$t = $t->handleScrollKey(Table::KEY_ARROW_UP);    // scroll up one row
$t = $t->handleScrollKey(Table::KEY_ARROW_DOWN);  // scroll down one row
$t = $t->handleScrollKey(Table::KEY_PAGE_UP);     // scroll up one viewport
$t = $t->handleScrollKey(Table::KEY_PAGE_DOWN);   // scroll down one viewport
$t = $t->handleScrollKey(Table::KEY_HOME);        // scroll to top
$t = $t->handleScrollKey(Table::KEY_END);         // scroll to bottom
```

### Key Constants

| Constant          | Description                      |
|-------------------|----------------------------------|
| `KEY_ARROW_UP`    | Scroll up by 1 row                |
| `KEY_ARROW_DOWN`  | Scroll down by 1 row              |
| `KEY_PAGE_UP`     | Scroll up by one viewport height |
| `KEY_PAGE_DOWN`   | Scroll down by one viewport height |
| `KEY_HOME`        | Scroll to first row              |
| `KEY_END`         | Scroll to last row               |

Each row above is the raw target `scrollYForKey()` computes. Applying it
re-anchors the window to the cursor, so a parked cursor shortens the travel —
see "How It Works — Keyboard Navigation" below.

These spellings are scroll-only (the ST-18 split): the TEA cursor path
carries its own string roster, `TableKeyMap::CURSOR_UP` … `CURSOR_END`, and
no spelling serves both paths. A `Table::KEY_*` name given to
`TableKeyMap::forName()` returns null; a `CURSOR_*` name given to
`handleScrollKey()` is a no-op.

### scrollYForKey() — Raw Scroll Calculation

Returns the new `scrollY` value for a key without modifying the table:

```php
$newScrollY = $t->scrollYForKey(Table::KEY_ARROW_UP);
$t = $t->withScrollY($newScrollY);
```

This is useful when you need the raw integer value for your own integration
logic. The value is the uncoupled target: pass it back through `withScrollY()`
and it is re-anchored so the cursor stays visible (see "How It Works — Keyboard Navigation" below).

### handleScrollKey() — Convenience Wrapper

Returns a new Table with `scrollY` already adjusted:

```php
$t = $t->handleScrollKey($keyFromInputHandler);
```

This combines `scrollYForKey()` + `withScrollY()` in one call.

### Integration Example

```php
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Table\Table;

// Create table with viewport virtualization enabled
$t = Table::fromColumns([...])
    ->withRows([...])  // Row objects — see Rows
    ->withViewportHeight(15);

// sugar-input decodes key presses into KeyEvent; pass it straight in. Key
// names match case-insensitively, so 'ArrowDown' (sugar-input spelling) and
// 'arrowDown' (Table::KEY_* spelling) both work, and a key RELEASE event
// is a no-op.
/** @var KeyEvent $event */
$t = $t->handleScrollKey($event);

// Or pass the constants directly
$t = $t->handleScrollKey(Table::KEY_PAGE_DOWN);
```

### How It Works — Keyboard Navigation

- **Key mapping**: `scrollYForKey()` uses a `match` expression to map key names to scroll deltas
- **Bounds clamping**: `scrollYForKey()` clamps its raw target to `0` at the top and `maxScrollY()` at the bottom
- **maxScrollY()**: public; returns `max(0, rows on the current page - viewportHeight)` when a viewport is set, else `0` — page-aware, so End can never strand the viewport
- **Scroll follows the cursor**: every applied scroll (`withScrollY()`, and so `handleScrollKey()`) re-anchors the window so the highlighted row stays on screen: the window may move toward the cursor but never past it. With the cursor parked at row 0 and a 10-row viewport, `KEY_PAGE_DOWN` and `KEY_END` compute a deep target and snap straight back — the frame repaints unchanged. Travel past a parked cursor comes from the cursor itself: `selectNext()`/`withSelectedIndex()` scroll the window to reveal the row they select.
- **No-op for unknown keys**: Unrecognized keys return the current `scrollY` unchanged
- **Requires viewport**: Keyboard scrolling only works when `withViewportHeight()` is set

Combine scrolling with cursor selection in one frame:

```php
// Combined: keyboard scroll + cursor selection
$t = $t->withScrollY($t->scrollYForKey($key))  // update scroll
       ->selectNext();                         // move selection
```

## TEA Update Path (Model)

`Table` implements `SugarCraft\Core\Model`, so a TEA host can keep the table
in its model tree and route input through `update()`:

```php
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\KeyType;

[$next, $cmd] = $table->update(new KeyMsg(KeyType::Down));  // cursor down
// $cmd carries the one announcement: a consumed transition that MOVES the
// selection emits RowSelectedMsg; scroll, check and sort-in-place answer null.
```

`update()` pairs with `step()`, which answers a `TableStep` carrying
`table()`, `cmd()`, `consumed()` and `changed()` — `consumed()` says the table
answered the message (even when nothing moved), so a host can tell a key it
owns from one to route elsewhere. `init()` and `subscriptions()` return null:
the table has no startup effects and arms nothing on the shared loop.

**Intents are the one dispatch point.** Every transition is an intent message
in `SugarCraft\Table` (`RowNextMsg`, `RowPrevMsg`, `RowFirstMsg`, `RowLastMsg`,
`PageNextMsg`, `PagePrevMsg`, `ScrollColumnMsg`, `ScrollByMsg`,
`ToggleCheckMsg`, `SortColumnMsg`, `ClearSortMsg`, `ClickRowMsg`), and each one
rides exactly one of the imperative methods above. `update()` accepts the raw
event or the intent — `TableKeyMap::resolve()` turns key and wheel events into
intents and lets intents pass through, so keyboard, mouse and direct intent
traffic cannot diverge from the imperative API.

| Event                             | Intent            | Imperative twin                  |
|-----------------------------------|-------------------|----------------------------------|
| Up / Down / `k` / `j`             | `RowPrevMsg` / `RowNextMsg` | `selectPrevious()` / `selectNext()` |
| Home / End / `G`                  | `RowFirstMsg` / `RowLastMsg` | `withSelectedIndex(0 / totalRows()-1)` |
| PageUp / PageDown / `p` / `n`     | `PagePrevMsg` / `PageNextMsg` | `previousPage()` / `nextPage()` |
| Left / Right / `h` / `l`          | `ScrollColumnMsg(∓1)` | `scrollLeft()` / `scrollRight()` |
| Wheel up / down                   | `ScrollByMsg(∓1)` | `handleScrollKey(KEY_ARROW_UP / DOWN)` |
| Space (rune or named)             | `ToggleCheckMsg`  | `toggleChecked()` on the cursor row |
| — (host-mapped)                   | `SortColumnMsg` / `ClearSortMsg` | `toggleSort()` / `clearSort()` |
| — (host hit-tested)               | `ClickRowMsg(i)`  | `withSelectedIndex(i)` |

Space is the one roster key that changes row state without announcing it: the
toggle is consumed and the checked set moves, but the cursor index never does,
and `RowSelectedMsg` reports movement — so `cmd()` is null. A host that voices
state instead of repainting the grid queries `checked()` / `checkedRows()` after
a consumed `ToggleCheckMsg` rather than waiting for a message (see
"Accessibility"). Enter is unbound on both paths, so a host keeps it for its own
submit or accept.

Two deliberate omissions from the keyboard map: releases and ctrl/alt chords
return unconsumed (host command territory), and shift on a named key is outside
the vocabulary — shift-carrying letters like `G` ride the rune instead.

Two string vocabularies, no shared spelling (the ST-18 split of the old
dual Home/End roster): the imperative `handleKey()`/`handleScrollKey()` pair
owns `Table::KEY_HOME` … `KEY_END` as viewport scroll offsets (the ST-15
scroll-only doctrine), and the TEA cursor path owns
`TableKeyMap::CURSOR_HOME` … `CURSOR_END`, resolving through `forName()` to
the cursor intents `RowFirstMsg`/`RowLastMsg` and their siblings. A string
can no longer scroll on one path and move the cursor on the other —
`forName()` returns null for every `Table::KEY_*` spelling, and
`handleScrollKey()` no-ops every `CURSOR_*` spelling. The `KeyMsg` event path
is unchanged: `KeyType::Home`/`End` events still resolve to
`RowFirstMsg`/`RowLastMsg`.

Mouse clicks resolve from coordinates only with a zone manager attached:
`withZoneManager()` makes `view()` stamp sugar-mouse markers over the header
line (`<zoneId>:header`) and every painted data row (`<zoneId>:row:<n>` — the
page-global index, the same identity `selectedIndex()` carries). The host
scans the frame (`$manager->scan($table->view())`) and routes the resulting
`MsgZoneInBounds` to `update()`; row presses resolve to `ClickRowMsg` and
header presses map their frame cell onto the column painted there, landing
`SortColumnMsg` — repeated clicks on one header toggle asc/desc through
`toggleSort()`, no host code required. Left press only: releases,
other buttons, and clicks over gutters or borders consume the event without
effect. A table embedded in a pane still cannot know its screen origin, so the
host-less path stays fully supported: hit-test the click (`view()` line math
and `computeColumnWidths()` are public) and send `ClickRowMsg` directly — the
fallback. The wheel answers either way — it resolves to `ScrollByMsg` from any
table, with or without a zone manager — but its travel is the same
cursor-anchored scroll as `handleScrollKey()`: with a viewport set, the window
moves toward the highlighted row and never past it, so wheel notches against a
parked cursor repaint the same window until the cursor itself travels (a row
click or a cursor key moves it).
`TableKeyMap::forName()` maps the cursor string roster
(`TableKeyMap::CURSOR_UP` …) onto the same intents for hosts driving string
input through the TEA path.

```php
use SugarCraft\Table\TableKeyMap;

// The cursor roster arrives at the intents:
$intent = TableKeyMap::forName(TableKeyMap::CURSOR_DOWN);  // RowNextMsg
$step = $table->step($intent);
```

Errors ride the imperative grammar: `SortColumnMsg` on an unknown column
throws the `InvalidArgumentException` `sortBy()` documents, and an explicit
`ToggleCheckMsg` naming a missing row throws like `toggleChecked()`.
Cursor-addressed intents (`ClickRowMsg`, `RowFirstMsg`, `RowLastMsg`) clamp
exactly as `withSelectedIndex()` does.

## Global Search

`withFilterFunc(fn (Row $row, string $text): bool)` swaps the substring scan
for a host predicate (fuzzy matching, structured queries) — it runs once per
row while `search()` text is non-empty and ANDs with the column filters,
which keep their substring rule. `withFilterFunc(null)` restores the
built-in match.

Call `search()` to run one needle across the scanned columns at once: a row
survives when ANY scanned column contains the text, case-insensitively, and
it must also pass every active `filter()`. Which columns are scanned is the
shared filterable gate — described once, under "How It Works — Global Search" below.

```php
$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
])->withRows([
    Row::new(RowData::from(['id' => '1', 'name' => 'Alice',   'city' => 'NYC'])),
    Row::new(RowData::from(['id' => '2', 'name' => 'Bob',     'city' => 'LA'])),
    Row::new(RowData::from(['id' => '3', 'name' => 'Carol',   'city' => 'CHI'])),
]);

$t = $t->search('alice');    // finds row with "Alice" (case-insensitive)
$t = $t->search('ny');       // finds row with "NYC"
$t = $t->search('');         // clears search (shows all rows)
$t = $t->clearSearch();     // alias for search('')
```

### How It Works — Global Search

- **Case-insensitive**: `search('ALICE')` matches `"alice"`, `"Alice"`, `"ALICE"`
- **OR logic**: A row matches if **any** column contains the search text
- **Filterable gate**: once **any** column opts in with `withFilterable()`, `search()` and `filter()` scan **only** the marked columns; with none marked, every column is scanned
- **Combines with filters**: Global search is ANDed with column filters — a row must match both
- **Resets view state**: `search()` — like `filter()`, `sortBy()` and `withRows()` —
  re-anchors cursor, page and scroll offset to the start

```php
// Combined: Filter by name column AND search the scanned columns for "ny"
$t = $t->filter('name', 'alice')  // name must contain "alice"
        ->search('ny');           // some column must contain "ny"

// Row 1 (Alice, NYC): passes Filter, passes search ✅
// Row 2 (Bob, LA):    fails Filter ❌
// Row 3 (Carol, CHI): fails both ❌
```

### Interaction with filter()

| Method     | Scope        | Logic   |
|------------|--------------|---------|
| `filter()` | Single column | AND (row must match ALL column filters) |
| `search()` | Filterable columns (the gate above) | OR (row matches if ANY scanned column contains text) |

- **Unknown column key**: `filter()` and `sortBy()` throw `InvalidArgumentException`
- **Entry-point types**: `fromColumns()` requires every index to hold a `Column`;
  row setters require `Row` (or a data array, coerced). An offender is named with
  its index and actual type (`withRows()[2] must be Row or array, got string`)
  instead of surfacing as a deep `TypeError`; `Column::new()` likewise rejects a
  negative width at construction (`width must be >= 0`)
- **Unmarked column**: once any column carries `withFilterable()`, `filter()` on a
  column that lacks the mark throws `InvalidArgumentException` — mark the column
  first. (Filter text stranded by a later column swap stays inert at render time
  rather than filtering silently against new data.)

Both can be active simultaneously:

```php
$t = $t->filter('city', 'ny')     // city must contain "ny"
        ->search('li');           // some column must contain "li"

// Row 1 (Alice, NYC): city contains "ny", search finds "li" in "Alice" ✅
// Row 2 (Bob, LA):    "LA" has no "ny" — fails Filter ❌
// Row 3 (Carol, CHI): "CHI" has no "ny" — fails Filter ❌
//                          ("li" matches neither "Carol" nor "CHI" anyway)
```

## Missing Data Indicator

A cell whose row carries no entry for the column renders the missing-data
placeholder instead of blank space (an empty string is a value and does NOT
trigger it):

```php
$t = $t->withMissingIndicator('(empty)');                    // default is '--'
$t = $t->withMissingIndicator(StyledCell::new('?', '1;31')); // bold red placeholder
```

A cell counts as missing under the one no-value law (ST-50): a raw `null` or
a `StyledCell` wrapping `null` — never an empty string, which is a value.
The indicator accepts a plain string or a `StyledCell`; a styled indicator
paints its SGR style in ordinary cells like any other cell value, while the
expanded-detail join is plain text by construction, so there it contributes
only its text.

The default is `--` (OG-6): a lone `-` collided with minus signs and
hyphenated data. It is two cells wide, so a one-cell column shows `…` instead;
pass `withMissingIndicator('·')` for a one-cell marker (note `·` is also the
control-character marker `Sanitize` paints, so it carries two meanings) or any
placeholder that cannot collide with your content.

## Empty States

These edge cases render predictable output instead of crashing:

- **No columns to paint** — a table with zero columns, or with every column hidden
  (`withHiddenCols()` covering them all), renders as the empty string.
- **No rows** — a table whose row set is empty renders the translatable
  `No data` line (`no_data`, see Internationalization) centered in the content
  area. It shows whether or not the header row is visible, and in borderless
  and footer-armed tables alike.
- **Filtered to nothing** — when `filter()` or `search()` narrows every row
  away, the line reads `No rows match your filter` (`no_matches`) instead:
  the rows exist and the needle excludes them, so an empty store and an
  over-strict filter never look identical.
- **Scrolled past the end** — `withScrollX()` clamps to `maxScrollX()`, so the
  offset itself can no longer scroll past the last scrollable column. The blank
  window is still reachable one way: when the columns inside the clamped window
  are all hidden (`withHiddenCols()`), with no frozen prefix the whole table
  renders as the empty string; with one, only the frozen columns paint.

Pinned by `tests/TableEmptyStateTest.php`.

## Pagination

```php
$t = $t->withPageSize(25)               // 25 rows per page
    ->withPage(2);                      // 0-based: jumps to the THIRD page
echo $t->pageFooter();                  // 'Page 3 of 4' with 100 rows (i18n-aware)
```

### Footer Types

Control what the footer displays using the `FooterType` enum:

```php
use SugarCraft\Table\{Table, FooterType};

$t = Table::fromColumns([...])
    ->withRows([...])
    ->withPageSize(25)
    ->withFooterType(FooterType::Page);  // Default: "Page 1 of 4"
```

| Case   | Footer Display                          | Method                   |
|--------|----------------------------------------|--------------------------|
| `Page` | `Page N of M`                          | `pageFooter()`           |
| `Rows` | `Showing X to Y of Z rows`             | `rowsFooter()`           |
| `Both` | `Page N of M  \|  Showing X to Y of Z rows` | `pageFooter()` + `rowsFooter()` |

```php
// Show only row count footer
$t = $t->withFooterType(FooterType::Rows);
echo $t->view();  // Footer: "Showing 1 to 25 of 100 rows"

// Show both page and row count
$t = $t->withFooterType(FooterType::Both)
    ->withPage(1);   // page index 1 (0-based)
echo $t->view();  // Footer: "Page 2 of 4  |  Showing 26 to 50 of 100 rows"
```

The footer row renders whenever pagination is active — with `withPageSize(n)`,
`n > 0`, there is a footer. It is on by default; call `withShowFooter(false)` to
silence it. With pagination off, no footer renders unless a static footer is set.

The row count footer uses the `showing_rows` i18n key and updates automatically based on the current page and any active filters/searches.

### Wrapping, Static Footer and Format Strings

- `withPaginationWrap(true)` cycles instead of clamping: `selectNext()` past
  the last row lands on the first, `selectPrevious()` before the first on the
  last, and `nextPage()`/`previousPage()` cycle the page ring (default off).
- `withStaticFooter('42 items')` replaces the Page/Rows label with fixed text
  and shows the footer even without pagination; `''` restores the default.
- `Column::withFormatString('$%.2f')` runs the displayed text through
  `sprintf` — display only, sort/filter/search read the raw value, missing
  cells keep the unformatted indicator, and an invalid template throws when
  set. Expanded-row detail lines stay unformatted.

### Numeric Setters: Coercion vs Throw

- `withScrollX()`, `withScrollY()`, `withViewportHeight()`, `withWidth()` and
  `withCellPadding()` clamp negatives to `0` (a negative viewport height means
  virtualization off, same as `0`)
- `withPageSize(n)` with `n <= 0` disables pagination entirely: all rows render
  and the footer disappears
- `withPage()` and `selectPage()` clamp out-of-range pages to the nearest valid
  one and move the cursor onto the page's first row
- `ColumnWidth::Percent` outside `0.0`–`100.0` throws `InvalidArgumentException`

## Viewport Virtualization

Render only a visible slice of rows for large datasets:

```php
$t = Table::fromColumns([...])
    ->withRows($bigDataset)
    ->withViewportHeight(15);          // show 15 rows at a time

// The window follows the cursor (see How It Works — Keyboard
// Navigation): a bare withScrollY() past the parked cursor snaps back, so
// deep travel starts by moving the cursor.
$t = $t->withSelectedIndex(30)         // park the cursor at row 30...
       ->withScrollY(30);              // ...then start the window there

echo $t->view();                        // renders rows 30-44

$currentScroll = $t->scrollY();        // get current scroll offset
```

The table automatically slices the visible row range from the filtered+sorted view.
`scrollY()` returns the current vertical scroll offset; `withScrollY()` clamps
it to `0`..`maxScrollY()` and then re-anchors it so the cursor stays visible.

**Rows, not lines.** `withViewportHeight(n)` counts ROWS: with a wrapping
column in `withMultilineMode(true)` an `n`-row viewport can paint many more
than `n` lines. `renderedLineCount()` reports how many lines the frame
actually paints (border, header, wrapped rows, footer; 0 when nothing
renders). `withMaxLines(int $lines)` budgets the data region by lines
instead. Whole rows are kept while their cumulative height fits; the rest
are truncated, never split. At least one row always renders, and the cursor
row is always kept on-screen. Keeping the cursor wins over the budget: when
the cursor row alone is taller than `$lines`, the data region renders at
exactly that row's height — the frame overshoots the budget and the host
clips. `0` (default) means no budget.

## Frozen Columns

Pin columns from the left so they remain visible when scrolling horizontally:

```php
$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
    Column::new('note', 'Note',  40),
])->withRows([...])
  ->withFrozenCols([0, 1]);           // freeze ID and Name columns

echo $t->view();                       // ID and Name always visible
```

### How It Works — Frozen Columns

- **Frozen columns** (specified by index — or by key with `withFrozenKeys()`, the audit-ST-24 companion) are always rendered, regardless of scroll position
- **The frozen set must be a contiguous prefix starting at index 0.** `withFrozenCols([1])` or `[0, 2]` throws `InvalidArgumentException`, and frozen indices must stay disjoint from hidden ones. Consequence: to freeze non-adjacent columns, re-order them first or hide the columns in between
- **Non-frozen columns** scroll horizontally: they become visible starting at index `count(frozenCols) + scrollX`
- Use `withScrollX($offset)` to scroll the non-frozen columns

### Frozen Columns with Horizontal Scroll

Combine frozen columns with `scrollX` for a spreadsheet-like experience:

```php
$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
    Column::new('note', 'Note',  40),
    Column::new('tags', 'Tags',  20),
])->withRows([...])
  ->withFrozenCols([0, 1])            // freeze ID and Name
  ->withScrollX(2);                   // skip 2 non-frozen columns (City, Note)

echo $t->view();
// Visible columns: ID, Name, Tags
// City and Note columns are hidden (scrolled out of view)
```

### Visibility Logic

A column is visible when:

1. Its index is in the `frozenCols` array (always visible), OR
2. Its index >= `count(frozenCols) + scrollX` (in the scrollable region)

Visibility matching is a strict integer comparison against the ORIGINAL
column index (hidden/frozen sets and scroll never renumber columns). The
frozen/hidden DISJOINTNESS guards use loose `array_intersect` by design —
both sides are int-normalized before they meet, so loose and strict agree
there; the strictness above is about matching, not the guards (audit 070).

```php
// Given: frozenCols = [0, 1], scrollX = 1
// Non-frozen columns start at index: 2 + 1 = 3
// Column 0 (frozen):  visible
// Column 1 (frozen):  visible
// Column 2 (index 2): NOT visible (2 < 3)
// Column 3 (index 3): visible (3 >= 3)
// Column 4 (index 4): visible (4 >= 3)
```

## Horizontal Scroll

Scroll horizontally through columns that exceed the table width:

```php
$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
    Column::new('note', 'Note',  40),
])->withRows([...])
  ->withScrollX(2);                 // skip first 2 non-frozen columns

echo $t->view();
// Columns 0 and 1 are hidden from view
```

### Overflow Window, Pan Helpers and Arrows

```php
$t = $t->withMaxTotalWidth(40)      // columns + gaps budget; the rest sit off-screen
       ->withOverflowArrows()       // '«' when scrolled off left, '»' when cut off right
       ->scrollRight();             // pan one column; scrollLeft() pans back
```

`withMaxTotalWidth()` windows the scrollable columns by their declared widths
(frozen columns always stay, one scrollable column is always kept);
`scrollRight()` stops once nothing overflows; `scrollX()` reads the offset and
`maxScrollX()` reports the right-most offset that stop condition reaches —
without a width budget, the position where the last scrollable column is the
window's first. Arrows are opt-in, and each arrow takes one character cell out
of the header title it sits on.

### How It Works — Horizontal Scroll

- **scrollX** skips `$offset` non-frozen columns from the left of the scrollable region
- **Frozen columns** (if any) are always visible regardless of scrollX
- **`withScrollX()` clamps to `maxScrollX()`**: negatives are clamped to 0
  automatically (the same coercion polarity as `withScrollY()`), and an offset
  past the right-most legal one lands on `maxScrollX()` — the last scrollable
  column stays in the window and the setter can never scroll the table blank
- **A blank window still has one door**: when the columns inside the clamped
  window are all hidden (`withHiddenCols()`), no scrollable column remains —
  without a frozen prefix the table renders as the empty string; with one,
  only the frozen columns paint (see Empty States)

### Interaction with Frozen Columns

When combining `withScrollX()` with `withFrozenCols()`:

```php
$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
    Column::new('note', 'Note',  40),
    Column::new('tags', 'Tags',  20),
])->withRows([...])
  ->withFrozenCols([0])             // freeze ID column
  ->withScrollX(2);                 // skip 2 non-frozen columns

echo $t->view();
// Column 0 (ID, frozen):  visible
// Column 1 (Name):        skipped (index 1 < 1 + 2 = 3)
// Column 2 (City):        skipped (index 2 < 3)
// Column 3 (Note):        visible (index 3 >= 3)
// Column 4 (Tags):        visible (index 4 >= 3)
```

Visibility follows that same formula — stated once under Visibility Logic above.

## Column Visibility Toggle

Hide columns by index without removing them from the table:

```php
use SugarCraft\Table\Table;

$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
    Column::new('note', 'Note',  40),   // this column can be hidden
])->withRows([...])
  ->withHiddenCols([3]);                 // hide the Note column (index 3)

echo $t->view();
// Only ID, Name, City columns are rendered; Note column is hidden
```

### How It Works — Column Visibility Toggle

- **Hidden columns are excluded from rendering** but still exist in the table
- **Indices are validated loudly** — `withHiddenCols()` throws on a non-int entry (`Hidden column index must be int, got string`) and on an out-of-range index (`out of range (table has N columns)`); the silent-ignore behavior this bullet used to describe died with ST-13's unified validation
- **Data, filters, and sorting still work** on hidden columns — you can filter by a hidden column's data
- **Useful for optional columns** that can be toggled visible/invisible via UI
- **Column indices refer to the original column order** — not affected by scroll position

Key-addressed companions (audit ST-24) resolve column keys to their original
indices at the door — an unknown key throws naming the key — then run the
identical index validation:

```php
$t = $t->withHiddenKeys(['city', 'note']);   // same as the int set for those columns
$t = $t->withFrozenKeys(['id']);             // the contiguous prefix, spelled by key
```

```php
// Hide multiple columns
$t = $t->withHiddenCols([2, 3]);         // hide columns at indices 2 and 3

// Show all columns (empty array)
$t = $t->withHiddenCols([]);             // no columns hidden

// Frozen and hidden must be DISJOINT: withFrozenCols([0])->withHiddenCols([0]) throws
$t = $t->withFrozenCols([0])
        ->withHiddenCols([2]);           // hide a non-frozen column
```

### Interaction with Frozen Columns and Scroll

Hidden columns are **never rendered**, regardless of frozen status or scroll position:

```php
// Given: frozenCols = [0], hiddenCols = [2], scrollX = 0
// Column 0 (frozen):   visible
// Column 1 (index 1):   visible (>= 1 + 0 = 1)
// Column 2 (index 2):   NEVER visible (in hiddenCols)
// Column 3 (index 3):   visible (>= 1 + 0 = 1)
```

## Column Width Computation

Compute actual column widths from `ColumnWidth` enum values:

```php
$widths = $t->computeColumnWidths(80);
// Returns: [5, 20, 15, 40]  (colIndex => character width)

foreach ($t->columns() as $i => $col) {
    printf("%s => %d chars\n", $col->title, $widths[$i]);
}
```

The resolver computes widths in several passes:

1. **Pass 1**: Collect Fixed/Percent widths, count Dynamic/Content columns
2. **Pass 2**: Distribute the remaining space across the flex slots
3. **Flex**: weighted share (weight = `withFlexibleWidth`); with `withWidth()` set the last Flex
   column absorbs the rounding slack so the sum is exact
4. **Dynamic**: the larger of the measured content width and one flex share — the
   share width is the remaining space divided across every flexible slot
   (Flex contributes its weight, Dynamic and Content count as one share each)
5. **Content**: exact content width (min 1)

**Over-subscribed percents.** Visible `Percent` columns summing past 100 are
normalised (each scaled by `100 / sum`) so the set terminates inside the table
width — two 60% columns lay out exactly like two 50% ones, with or without a
`withWidth()` pin; sets at or under 100 are untouched. `withStrictPercent(true)`
is the opt-in alternative: the same sum throws `InvalidArgumentException` when
it is configured (`withStrictPercent()`, `withColumns()`, `withHiddenCols()`),
counting visible columns only.

## Keeping a Table Across Frames

The render path memoizes its expensive work — the per-column content-width
scan, the width calculation, the filter/sort rebuild — inside the `Table` value
itself, and every wither that does not change the data carries those caches
into the new value. The immutable builder is therefore a *persistent* object,
not a disposable one: hold **one** `Table` in your application state and
update it per frame with `withRows()`, `selectNext()`, `filter()`,
`withWidth()` and friends. Only the setters that change what is measured or
in which frame — rows, columns, width, cell padding, hidden columns —
discard the cached work; a cursor move or a style change carries it through.

Rebuilding per frame — `Table::fromColumns(...)->withRows(...)` inside a
render loop — forfeits all of that: every rebuild re-scans every cell for
content widths and re-runs the filter/sort pass, turning the O(visible
cells) frame back into O(rows × columns). The cache fields are internal
layout plumbing, not public API; the supported surface is "keep the value,
call withers".

## Internationalization

All translatable strings live in `lang/en.php` under the `'table'` namespace.

**Available keys** (`lang/en.php`):

| Key            | Default string                    | Parameters            |
|----------------|-----------------------------------|-----------------------|
| `page_of`      | `Page {page} of {total}`          | `{page}`, `{total}`   |
| `no_data`      | `No data`                         | —                     |
| `showing_rows` | `Showing {from} to {to} of {total} rows` | `{from}`, `{to}`, `{total}` |
| `no_matches`   | `No rows match your filter`       | —                     |

To add a locale, copy `lang/en.php` to `lang/<code>.php` and translate the
values. The lookup chain follows `SugarCraft\Core\I18n\T`:
exact locale → base language → `en` → the raw namespaced key (the
`'table.'`-prefixed string, e.g. `table.page_of` — not the short key passed to
`Lang::t()`).

**Adding new translatable strings:**

```php
// In any source file:
use SugarCraft\Table\Lang;

$label = Lang::t('no_matches');            // 'No rows match your filter'
$pager = Lang::t('page_of', ['page' => 2, 'total' => 4]); // 'Page 2 of 4'
```

## Security & Untrusted Content

Every cell value, column title and expanded-detail line passes through
`Sanitize::value()` (`src/Sanitize.php`) on its way to the buffer, so untrusted
data cannot emit escape sequences:

- Control bytes are neutralized — TAB, every other C0 byte and DEL become `·`,
  C1 codepoints are replaced, and invalid UTF-8 is repaired to `U+FFFD` rather
  than silently dropped. Raw ANSI arriving inside a value (a `\x1b[2J` off the
  network) paints as visible junk (`·[2J`) and is never honored. Newlines
  collapse to `↵` in single-line cells; `withMultilineMode()` paths keep them
  as row structure.
- The sugar-mouse zone sentinels (U+E000/U+E001) are stripped, so a forged
  click target cannot ride cell data, titles or the missing-value indicator into
  the table. That covers both shapes of host: one that zones around the table,
  and one that consumes the table's rendered output.
- **Marked-frame opt-in**: other Private-Use codepoints (image markers from
  U+E002 up, patched-font glyphs) pass by design — they are legitimate content
  for ordinary surfaces. A host whose frame allocates meaning from that arena
  (an image-overlay compositor, a custom zone protocol) calls
  `withMarkedFrameSanitization()`: every ingress then sweeps the whole BMP
  Private-Use block so cell data can never forge an arena marker. Residual
  host duty: content that never rides a table ingress — border glyphs you
  configure yourself and the exact bytes of the note above — is still yours.
- Trojan-Source bidi overrides and zero-width space render as visible
  `<U+XXXX>` markers instead of silently reordering or blanking the line a
  human reads.
- Style channels are parse-restricted: SGR strings given to `withStyle`,
  `withHeaderStyle` or a `StyleFunc` are parsed into a structured attribute set
  (canonicalized to 24-bit at render), never echoed as raw bytes. The funnel
  behind `withBaseStyle`, `withBorderStyle`, `withHeaderStyle`, the zebra
  setters and the `StyleFunc` return refuses any string that is not bare
  semicolon-separated SGR parameters, and a `StyledCell` style is gated at
  construction to the bytes `[0-9;:]` — a raw ESC or any other byte throws
  naming itself.

This is terminal-injection defense, not HTML escaping — the output is ANSI for
a terminal. One bypass is deliberate: casting a `StyledCell` to string emits
its raw value wrapped in its SGR codes **unsanitized** (the style bytes are
construction-gated, the value is not — see the string-cast warning under
Rows); render untrusted content only through `view()`. Pinned by
`tests/TableSanitizeTest.php`; see also the fleet-wide
[`docs/TRUST-BOUNDARY.md`](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md).

## Accessibility

What the renderer does for you:

- **Selection is pure reverse video** (`ESC[0;7m`) composed over the row's
  winning style — it needs no color channel, so the cursor row stays readable
  on light and dark palettes alike. A cursorless table is one call away:
  `withSelectable(false)`. In a bordered table the cursor row's in-row rules
  and right edge ride the same reverse run, so the band is solid end to end
  (bordered and borderless agree).
- **Zebra striping defaults to a black-on-white inversion** (`30;47` on even
  stripes, odd stripes plain) rather than a dimmed grey — again readable
  without a color vocabulary; restyle with `withZebraStyleEven/Odd()`. Enable
  it with `$table->withZebra(true)`.
- **The empty-state message is translatable** (`no_data`, see
  Internationalization) instead of a silent blank box.
- **Motion and markers**: the style vocabulary accepts `5` (blink), but
  blinking text is a WCAG 2.2.2 hazard — prefer the static reverse-video
  selection band above for state, and let `RowSelectedMsg` carry the
  cursor-move announcement. Expanded rows carry no marker glyph of their
  own: an expanded row reads as its full-width joined line, so
  `toggleExpanded()` is the state-changing path and `isExpanded()` the
  query a host can voice instead of parsing the grid.
- **The checked-state toggle is silent**: `RowSelectedMsg` is a cursor-move
  announcement, so `toggleChecked()` — space on the TEA path — flips the
  gutter and answers `cmd()` null. Voice the state from the query,
  `checked()` / `checkedRows()` after a consumed toggle, the same recipe as
  `isExpanded()` above; the `[ ]` / `[x]` marks are positional text a screen
  reader reads as characters, not as a state change.

Known limits — there is no color-blind or a11y mode:

- No `NO_COLOR`, non-TTY or plain-text degrade path exists: SGR sequences are
  always emitted (only the Security section's sanitisation ever removes bytes).
- The border is drawn with box-drawing glyphs, and the default `1;37` header
  style paints slot 7 as the fixed TrueColor `#E5E5E5`, which can vanish on
  light themes (see Border Styling). Together they add screen-reader noise and
  contrast risk. The quiet remedy: `withBorder(Border::ascii())` (or
  `Border::hidden()`) plus `withHeaderStyle('')`.
- The output is a text grid: there is no semantic association between a header
  cell and its column beyond visual alignment, so assistive technology reads
  positions, not relationships.

## Border Styling

Customize the table border using the `SugarCraft\Style\Border` family:

```php
use SugarCraft\Table\Table;
use SugarCraft\Style\Border;

$t = Table::fromColumns([...])
    ->withRows([...])
    ->withBorder(Border::rounded());

// Or style the default border with ANSI colors:
$t = $t->withBorderStyle('1;32');       // bold green
```

Border variants, by the glyphs they paint at the eight frame positions
(corners, horizontal edges, vertical edges):

- `Border::normal()` — box-drawing single lines: ┌ ┐ └ ┘ corners, ─ edges, │ sides
- `Border::rounded()` — the same single lines with ╭ ╮ ╰ ╯ rounded corners
- `Border::thick()` — heavy box-drawing: ┏ ┓ ┗ ┛, ━, ┃
- `Border::double()` — double lines: ╔ ╗ ╚ ╝, ═, ║
- `Border::block()` — the full block █ at all eight positions
- `Border::ascii()` — pure ASCII: `+` corners, `-` edges, `|` sides
- `Border::hidden()` — spaces everywhere; the frame occupies its cells but
  paints no glyph
- `Border::markdownBorder()` — `|`/`-` pipes for Markdown-compatible output;
  visual style only, no SGR frame

Header cells default to `1;37` (bold + ANSI color slot 7). Slot colors resolve
through a fixed TrueColor table — slot 7 renders as `#E5E5E5`, which can vanish on
light terminal themes. Palette-adaptive hosts should pass `withHeaderStyle('1')`
(bold only, terminal default foreground) or `withHeaderStyle('')`.

sugar-table consumes only `Border`'s eight position glyphs — the four edges
plus four corners — and never its junction glyphs (├/┤/┬/┴/┼). Corner, vertical
and horizontal glyphs are therefore all that is ever drawn. The header
separator rule is built from the horizontal glyph, with the vertical glyph
placed in each inter-column gap; the inter-column separators use the vertical
glyph throughout. Rendered `block()`
frame:

```
████████
█   A█   B█
████████
█  xx█  yy█
████████
```

Available border factories: `Border::normal()`, `Border::rounded()`, `Border::thick()`, `Border::double()`, `Border::block()`, `Border::ascii()`, `Border::hidden()`, `Border::markdownBorder()`.

Note: `Border::markdownBorder()` is a visual style only — rendered tables are NOT
parseable as GitHub-flavoured markdown (the rules are full-width single-cell
separators, not pipe rows). Do not route `view()` output into markdown renderers.

### Row Separators

`withRowSeparator(true)` draws the header's rule between data rows (never
after the last one); it works bordered and borderless, with multiline rows,
and the rule lines count in `renderedLineCount()`.

## Cell Padding Control

Add inner spacing inside each cell for better visual breathing room:

```php
use SugarCraft\Table\Table;

$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('city', 'City',  15),
])->withRows([
    Row::new(RowData::from(['id' => '1', 'name' => 'Alice',   'city' => 'NYC'])),
    Row::new(RowData::from(['id' => '2', 'name' => 'Bob',     'city' => 'LA'])),
    Row::new(RowData::from(['id' => '3', 'name' => 'Carol',   'city' => 'CHI'])),
])->withCellPadding(1);                // 1 space on each side
    // ->withCellPadding(2);            // 2 spaces for more breathing room
    // ->withCellPadding(0);            // no padding (flush with borders)

echo $t->view();
// With padding 1 (right-aligned default):
//   "│  1  │             Alice  │          NYC  │"
// Without padding:
//   "│    1│               Alice│            NYC│"
```

### How It Works — Cell Padding

- **Padding** adds whitespace on the left and right sides of each cell's content
- **Does not affect column width calculations** — the column width remains the same; padding is subtracted from the effective content width
- **Applied to header and data cells** — both headers and row data benefit from consistent inner padding
- **Combined with other features** — works with frozen columns, horizontal scroll, multiline mode, and row expansion

```php
// Combine padding with other features
$t = $t->withCellPadding(2)
        ->withFrozenCols([0])
        ->withMultilineMode(true);
```

## Multiline Rows

Enable multiline row rendering to display tall cell content that wraps within its column width:

```php
use SugarCraft\Table\{Table, Column, Row, RowData, WrapMode};

$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20)->withWrapMode(WrapMode::WordWrap),
    Column::new('city', 'City',  15)->withWrapMode(WrapMode::Character),
])
    ->withRows([
        Row::new(RowData::from([
            'id'   => '1',
            'name' => 'Alice Johnson',
            'city' => 'New York City',
        ])),
        Row::new(RowData::from([
            'id'   => '2',
            'name' => 'Bob Smith with a very long name',
            'city' => "Los\nAngeles",  // embedded newline
        ])),
    ])
    ->withMultilineMode(true);          // rows expand to max cell height
    // ->withMultilineMode(false);     // default, clamps to single line

echo $t->view();
```

### How It Works — Multiline Rows

When `withMultilineMode(true)` is enabled:

- **Row height** equals the maximum number of lines across all visible cells after text wrapping
- **Short cells** are vertically padded with empty space to match row height
- **Borders** span the full row height on each line
- **Cell wrapping** respects the column's `WrapMode`: `WordWrap` breaks at word boundaries, `Character` breaks at any character, `None` truncates with a trailing … (U+2026)

When disabled (the default), cells are clamped to one line for backward compatibility.

### Interaction with WrapMode

A literal newline in a value splits the cell into multiple lines even under `WrapMode::None` (each segment is still clipped to the column width). `WrapMode` controls *flowing* of content that exceeds one line: `WordWrap` breaks at spaces, `Character` at any character (grapheme) boundary. `withMultilineMode(true)` grows rows to the tallest cell; disabled (default) clips to the first line.

```php
// Word wrap example — breaks at word boundaries within 8 characters
Column::new('bio', 'Bio', 8)->withWrapMode(WrapMode::WordWrap);
// "one two three four" → "one two", "three", "four" (3 lines)

// Character wrap example — breaks at any character within 5 characters
Column::new('code', 'Code', 5)->withWrapMode(WrapMode::Character);
// "ABCDEFGHIJ" → "ABCDE", "FGHIJ" (2 lines)
```

## Row Expansion

Expand a row to render it as one full-width detail line spanning the table.
The joined line is clipped to the span, with a trailing `…` signaling the cut
— and only when the joined text cannot fit it; ordinary cells keep truncating
at their own column widths:

```php
use SugarCraft\Table\{Table, Column, Row, RowData};

$t = Table::fromColumns([
    Column::new('id',   'ID',     5),
    Column::new('name', 'Name',  20),
    Column::new('desc', 'Desc',  15),   // truncated at 15 chars (trailing …) normally
])
    ->withRows([
        Row::new(RowData::from([
            'id'   => '1',
            'name' => 'Alice',
            'desc' => 'This is a very long description that would normally be truncated',
        ])),
        Row::new(RowData::from([
            'id'   => '2',
            'name' => 'Bob',
            'desc' => 'Short',
        ])),
    ])
    ->withExpandedRows([0]);              // expand row 0 (Alice)

echo $t->view();
// Row 0 (Alice): one joined detail line across the table width —
//                not squeezed into the 15-char Desc column
// Row 1 (Bob):   normal per-column truncation applies
```

### Toggle Expansion

Use `toggleExpanded()` to interactively expand/collapse rows:

```php
$t = $t->toggleExpanded(0);   // expand row 0 (Alice)
$t = $t->toggleExpanded(0);   // collapse row 0 (back to truncated)
$t = $t->toggleExpanded(1);   // expand row 1 (Bob)
```

### Check Expansion State

Use `isExpanded()` to query whether a row is currently expanded:

```php
$t = $t->withExpandedRows([0]);
$t->isExpanded(0);   // true — row 0 is expanded
$t->isExpanded(1);   // false — row 1 is not expanded
```

### How It Works — Row Expansion

- **Full-width bypass**: an expanded row ignores the per-column widths — its cell
  texts join into ONE line spanning the table's full width (two-space gap between
  values); content longer than that span is still edge-clipped with a trailing …
  (U+2026). Row-level styling (row style, zebra, selection reverse) applies to the
  whole line; per-cell StyledCell styles do not.
- **Row identity**: Expanded rows are tracked by object identity (`Row` instance), not
  by index. `withRows()` prunes identities that leave the new data set (no
  stale-object retention); note an equal-valued refresh builds new `Row` objects, so
  re-wrapping identical data collapses an active expansion.
- **Pagination**: All expansion methods (`withExpandedRows`, `toggleExpanded`,
  `isExpanded`) use page-relative indices via `pagedRows()`

### Row Index Domains

The library runs three different row-index domains side by side — mixing them
is the classic off-by-one-page bug. Pick by call site:

| Domain | Used by | Meaning |
|--------|---------|---------|
| **Page-global** | `withSelectedIndex()`, `selectedIndex()`, cursor keys | Absolute index into the full row list; stays valid across page turns and scrolling (the highlight follows the data row). |
| **Page-relative** | `withExpandedRows()`, `toggleExpanded()`, `isExpanded()` | 0-based index into `pagedRows()` — the current page only. Validated against the live page; out-of-page indices throw `OutOfBoundsException`. Expansion itself is stored by `Row` object identity. |
| **Render slot** | `withStyleFunc()` callback `$row` | Index within the rows rendered in this frame (window slot after paging and scrolling). Stable contract of the callback signature; do not confuse it with the cursor domain. |

- **Multiline mode**: When multiline mode is on (`withMultilineMode(true)`),
  expanded rows also bypass column width constraints so all wrapped content is
  visible

- **No content filtering**: Expansion does not filter or transform row data;
  it only controls rendering behavior (truncation vs full display)
- **Fail fast**: Invalid indices throw `OutOfBoundsException`

```php
// With 30 rows: expand the first row of page 1 (rows are 0-based).
$t = $t->withPageSize(10)->withPage(1)->withExpandedRows([0]);

// Index 0 is this page's first slot — the row 10 overall, not the first
// row of the table.
$t->isExpanded(0);   // true

// Switching pages re-bases the index: slot 0 now holds row 20 overall,
// a different Row object that was never expanded.
$t = $t->withPage(2);
$t->isExpanded(0);   // false

// The three index domains — cursor, expansion slots, styleFunc row — are
// tabulated under "Row Index Domains" above.
```

## Multi-Row Selection (Checked Rows)

The cursor (`selectNext()`, `selectedRow()`) is one row; the checked set is
independent of it and mirrors upstream's `Row.Selected` set:

```php
$t = $t->withCheckMarks()                // '[ ]' / '[x]' gutter before the first column
       ->toggleChecked();                // Space-key action: toggle the cursor row
$t = $t->toggleChecked(4);               // or any row by page-global view index
$t->checkedRows();                       // list<Row> in view order
$t = $t->withAllRowsChecked()->withAllRowsUnchecked();
```

Rows are tracked by object identity (like row expansion), so `withRows()`
drops rows that no longer exist; filtered-out rows stay checked but are not
listed by `checkedRows()`. `withCheckMarks('○', '●')` picks other marks; the
gutter sits outside a `withWidth()` pin. The imperative `KEY_*` roster carries
no space or enter, so a host driving `handleScrollKey()` maps space to
`toggleChecked()` itself; on the TEA path space is already bound — both as the
`' '` rune and as `KeyType::Space` — and a host binding it there too would
double-map it (see the intent table under "TEA Update Path (Model)"). The gutter
is presentation only: the TEA toggle checks the cursor row with or without
`withCheckMarks()`, and it announces nothing (see "Accessibility").

## Divergences from Upstream

Everything Evertras/bubble-table offers is ported except this list of
deliberate gaps. The list is no longer scoped to particular areas
(2026-12-21, sugar-table-STEP-26 / sugar-table-026): an absent upstream
axis gets a dated row here, and the rows added then were verified
against upstream `main` on that date.

- **Sorting**: no `SortTypeAuto` time/date handling — dates sort as text or
  through a column `withSortFunc()` hook.
- **Filtering**: no built-in fuzzy filter (`WithFuzzyFilter`) and no
  interactive filter-input affordance; `withFilterFunc()` is the seam for
  both. Column filters (`filter()`) stay substring-only.
- **Selection**: the checked set renders in a gutter, not as upstream's
  inline leading column. The imperative `KEY_*` roster carries no space or
  enter; the TEA path binds space to `ToggleCheckMsg` and leaves enter unbound.
- **Paging**: `withMaxLines()` truncates the data region by lines, but pages
  are still counted in rows — upstream's line-based `WithTargetHeight` /
  `WithMinimumHeight` paging is not ported.
- **Overflow**: `withMaxTotalWidth()` windows by declared widths, not by the
  solved (Flex/Percent/Content) widths.
- **Key-map configurability** (dated 2026-12-21, verified against upstream
  `main`): upstream routes keys inside `Update()` through a
  host-configurable `KeyMap` (`WithKeyMap`/`DefaultKeyMap`); this port's
  TEA routing (`TableKeyMap`) is a fixed vocabulary. A host that wants
  private bindings dispatches the intent messages itself
  (`ScrollByMsg`, `ClickRowMsg`, `ToggleCheckMsg`, …) from its own key
  handling.
- **Focus gating** (dated 2026-12-21, verified against upstream `main`):
  upstream gates key handling on `Focused(true)` — its `update.go`
  early-returns while unfocused; this port has no focus affordance,
  `update()` consumes every mapped key unconditionally. Focus is the
  host's to gate from the outside: the `null` pass-through for unmapped
  keys is the seam.
- **Table title** (dated 2026-12-21, verified against upstream `main`):
  not a gap — a table-level title surface was checked for and found
  ABSENT upstream (`options.go`/`model.go`/`keys.go`/`update.go` carry no
  title field; per-column titles are ported). Recorded so the axis is
  accounted for rather than silently skipped.

## Full API at a Glance

Every public member of the five surface classes, mechanically re-derived from
the source — signature plus the first COMPLETE sentence of the member's own
docblock. (The section used to grab the first docblock LINE, which cut rows
mid-phrase; the sentence is the unit now, and the `src/Table.php` +
`src/Column.php` lead lines carry one terminal period apiece so the two agree.)
A member with no docblock of its own carries —; the six `KEY_*` constants
share one roster docblock, shown on its first declaration. Public `readonly`
state carries its docblock sentence, or `public state` where only an inline
comment documents it. Members the render pipeline owns (`@internal`:
`Column::renderHeader()`, `Column::renderCell()`, `Column::formatText()`, and
the `RenderCanvas` / `CellLineMemo` layout plumbing) are excluded on rule, not
by omission: they are machinery for `view()`, not API surface. The TEA `Model`
contract entries (`init()`, `subscriptions()`, `step()`, `update()`), the
mouse-zone setters and the key-name constants are rows like every other
member — nothing public outside `@internal` is left out, and a member that
appears here without a prose section elsewhere in this README is still
documented: this table is the completeness floor.

### Table

| Member | Purpose (first complete sentence of the docblock) |
|---|---|
| `static fromColumns(array $columns): self` | — |
| `withRows(array $rows): self` | Replace the whole row set in ONE bulk copy. |
| `toggleChecked(?int $viewIndex = null): self` | Toggle the multi-row selection (checked set) of the row under the cursor, or of the row at `$viewIndex` in the page-global filtered/sorted view (OG-5 / ST-38). |
| `withRowChecked(Row $row, bool $checked = true): self` | Set one Row's checked state explicitly; a Row not in the table throws. |
| `withAllRowsChecked(): self` | Check every row of the filtered/sorted view (all pages). |
| `withAllRowsUnchecked(): self` | Clear the checked set. |
| `checked(Row $row): bool` | — |
| `checkedRows(): array` | The checked rows in view order (rows filtered out of the view are excluded but stay checked). |
| `withCheckMarks(string $unchecked = '[ ]', string $checked = '[x]'): self` | Show a checkbox gutter before the first column: `$unchecked` / `$checked` are the per-row marks (default '[ ]' / '[x]'). |
| `withoutCheckMarks(): self` | Remove the checkbox gutter (the checked set itself is kept). |
| `withColumns(array $columns): self` | Replace all columns with a new set. |
| `withBaseStyle(string\|Style\|TextStyle $ansiStyle): self` | Base SGR style painted under every cell. |
| `withMissingIndicator(string\|StyledCell $s): self` | Set the placeholder that paints any cell whose value is missing (raw null or StyledCell(null) — one no-value law). |
| `withBorderStyle(string\|Style\|TextStyle $ansiStyle): self` | Apply an ANSI SGR style to the default border (e.g. "1;32" for bold green). |
| `withSelectable(bool $v = true): self` | — |
| `withPageSize(int $n): self` | Rows per page. |
| `withPage(int $n): self` | Navigate to a page, clamped to the valid range, and park the cursor on that page's first row (audit finding #9: an out-of-range page used to leak — a negative page made array_slice count from the END). |
| `withFrozenCols(array $indices): self` | Pin columns by index so they remain visible during horizontal scroll. |
| `withFrozenKeys(array $keys): self` | Key-addressed companion of {@see self::withFrozenCols()}: resolves each key to its original column index — unknown keys throw naming the key — then applies the identical contiguous-prefix law. |
| `withScrollX(int $offset): self` | Set the horizontal scroll offset for non-frozen columns. |
| `withViewportHeight(int $height): self` | Visible-row window for viewport virtualization. |
| `withMaxLines(int $lines): self` | Line budget for the data region (OG-3 / ST-20). |
| `maxLines(): int` | — |
| `renderedLineCount(): int` | Total lines the current frame paints (border, header, data rows at their wrapped heights, footer) — 0 when nothing renders. |
| `withScrollY(int $offset): self` | — |
| `scrollY(): int` | — |
| `withZebra(bool $v = true): self` | — |
| `withZebraStyleEven(string\|Style\|TextStyle $style): self` | Style of the EVEN zebra stripe (default black on light-gray, '30;47'). |
| `withZebraStyleOdd(string\|Style\|TextStyle $style): self` | Style of the ODD zebra stripe (default none); see {@see withZebraStyleEven()}. |
| `withHeaderStyle(string\|Style\|TextStyle $s): self` | Header row style (default "1;37"). |
| `withShowHeader(bool $v): self` | — |
| `withShowFooter(bool $v): self` | — |
| `withFooterType(FooterType $type): self` | Set the footer display type. |
| `withBorder(Border $border): self` | Set the border character family for the table. |
| `withMultilineMode(bool $multiline = true): self` | Toggle multi-line row rendering. |
| `withStyleFunc(?callable $fn): self` | Set a per-cell style callback. |
| `withCellPadding(int $padding): self` | Set inner cell padding. |
| `withMarkedFrameSanitization(bool $v = true): self` | Route every content/header ingress through the marked-frame policy (strict Private-Use sweep). |
| `withBorderless(bool $v = true): self` | — |
| `withWidth(int $cols): self` | Pin the total render width (in cells). |
| `withHiddenCols(array $indices): self` | Hide columns by index without removing them from the table. |
| `withStrictPercent(bool $v = true): self` | Opt-in strict percent budgeting (OG-9 arm B / ST-61): with it on, a VISIBLE Percent set summing past 100 throws InvalidArgumentException when it is configured (here, withColumns(), withHiddenCols()) instead of being scaled down at solve time (the default, arm A: over-subscribed percents are normalised so the set never exceeds the table width). |
| `withHiddenKeys(array $keys): self` | Key-addressed companion of {@see self::withHiddenCols()}: resolves each key to its original column index — unknown keys throw naming the key — then applies the identical validation. |
| `withExpandedRows(array $indices): self` | Set which rows are expanded on the current page. |
| `toggleExpanded(int $rowIndex): self` | Toggle the expanded state of a row on the current page. |
| `isExpanded(int $rowIndex): bool` | Check if a row on the current page is currently expanded. |
| `addRow(Row\|array $row): self` | Append ONE row: each call is an immutable copy of the row set, so building N rows by looping this method is O(N²) copies — load bulk with withRows() or addRows(). |
| `addRows(array $rows): self` | Append rows in ONE bulk copy (the counterpart to the single-add quadratic above; see withRows() for the replace-all form). |
| `selectNext(): self` | — |
| `selectPrevious(): self` | — |
| `withSelectedIndex(int $index): self` | Move the selection directly to a 0-based index in the PAGE-GLOBAL filtered/sorted view, clamped to it, and auto-page so the cursor stays visible (page = intdiv(index, pageSize)) — exactly what a caller tracking its own cursor needs. |
| `selectPage(int $page): self` | Jump to a page and park the cursor on its first row. |
| `nextPage(): self` | — |
| `previousPage(): self` | — |
| `withPaginationWrap(bool $v = true): self` | Cycle instead of clamp (OG-5 / ST-68): with wrapping on, selectNext() past the last row lands on the first, selectPrevious() before the first lands on the last, and nextPage()/previousPage() cycle the page ring. |
| `withMaxTotalWidth(int $cells): self` | Cap the content span (columns plus gaps, excluding the outer border) at `$cells` and window the scrollable columns to what fits, measured on declared widths; the rest sit off-screen until scrollRight(). |
| `withOverflowArrows(bool $v = true): self` | Mark horizontal overflow in the header (OG-5 / ST-70): '«' leads the first scrolled header cell while columns are scrolled off on the left, '»' ends the last one while withMaxTotalWidth() cuts columns on the right. |
| `scrollX(): int` | — |
| `maxScrollX(): int` | The largest scrollX the current view can show — exactly the offset a scrollRight() chain reaches and stops on. |
| `scrollLeft(): self` | Pan one scrollable column left; clamps at 0. |
| `scrollRight(): self` | Pan one scrollable column right; stops once the last column is the window's first (never scrolls past the data) and, with withMaxTotalWidth(), once nothing overflows on the right any more. |
| `withRowSeparator(bool $v = true): self` | Draw a horizontal rule between data rows (OG-5 / ST-71), the same rule the header uses, never after the last row. |
| `withStaticFooter(string $text): self` | Fixed footer text (OG-5 / ST-69) replacing the Page/Rows label. |
| `const KEY_ARROW_UP = 'arrowUp'` | Key constants for scrollYForKey() and handleKey() — a sugar-table extension: upstream routes keys inside its Update() through a configurable, focus-gated KeyMap, so it ships no standalone key-name roster for host-driven scroll helpers. |
| `const KEY_ARROW_DOWN = 'arrowDown'` | — |
| `const KEY_PAGE_UP = 'pageUp'` | — |
| `const KEY_PAGE_DOWN = 'pageDown'` | — |
| `const KEY_HOME = 'home'` | — |
| `const KEY_END = 'end'` | — |
| `scrollYForKey(string\|KeyEvent $key): int` | Return the new scrollY value for a given keyboard key. |
| `handleScrollKey(string\|KeyEvent $key): self` | Return a new Table with scrollY adjusted for the given keyboard key. |
| `handleKey(string\|KeyEvent $key): self` | Delegating alias of {@see handleScrollKey()}, kept because the old name promised navigation while only ever scrolling. |
| `maxScrollY(): int` | The largest scrollY the current view can show. |
| `withZoneManager(?Manager $manager): self` | Attach (or detach, with null) a sugar-mouse zone manager. |
| `withZoneId(string $id): self` | Zone id namespace for the stamps (default 'table'). |
| `init(): ?\Closure` | Model contract: the table has no startup side effects. |
| `subscriptions(): ?Subscriptions` | Model contract: the table subscribes to nothing on the shared loop. |
| `step(Msg $msg): TableStep` | Apply one input or intent message, reporting what happened. |
| `update(Msg $msg): array` | Model contract: one message in, the next table out. |
| `sortBy(string $colKey, bool $ascending = true, bool $primary = true): self` | Sort by $colKey, deterministically: the $ascending flag decides the direction, so calling this twice with the same arguments yields the same state (sugar-table-001 — the flag used to be a suggestion the prior state could overrule, which turned a host re-applying its sort across a refresh into an accidental flip). |
| `toggleSort(string $colKey): self` | Flip $colKey's direction the way a header click does: when it is the sole active sort its asc/desc toggles; otherwise it becomes the primary ascending sort. |
| `clearSort(): self` | — |
| `filter(string $colKey, string $text): self` | — |
| `clearFilter(string $colKey): self` | — |
| `clearAllFilters(): self` | — |
| `search(string $text): self` | Global full-text search (case-insensitive). |
| `withFilterFunc(?callable $fn): self` | Replace the global search's substring match with a host predicate (OG-5 / ST-37): `fn(Row $row, string $searchText): bool`, called once per row while search() text is non-empty; true keeps the row. |
| `clearSearch(): self` | Clear the global search. |
| `columns(): array` | — |
| `column(string $key): ?Column` | Return the column with the given key, or null if not found. |
| `rows(): array` | — |
| `filteredSortedRows(): array` | — |
| `pagedRows(): array` | — |
| `currentRow(): ?Row` | The selected row in the PAGE-GLOBAL filtered/sorted view (audit #5: it used to index the page-local slice while withSelectedIndex clamped globally — a cursor past page 0 read null). |
| `currentRowData(): ?RowData` | — |
| `selectedRow(): ?Row` | The currently selected Row from the filtered/sorted view, or null when the view is empty. |
| `totalRows(): int` | — |
| `totalPages(): int` | — |
| `selectedIndex(): int` | — |
| `currentPage(): int` | — |
| `pageSize(): int` | — |
| `sortColumns(): array` | Active sort stack in priority order: the first entry is the primary key, later entries tie-break it (the state sortBy() and clearSort() mutate was write-only; hosts re-tracked it blind). |
| `activeFilters(): array` | Active per-column filter texts, keyed by column key (the state filter()/clearFilter() mutate; an empty map means unfiltered). |
| `searchText(): string` | Active global search needle ('' when unset). |
| `totalWidth(): int` | Total rendered width of the table in columns (pinned width when set, else the solved content widths plus inter-column borders) — the pre-render budget readout candy-sql hand-computes today (audit finding 075; cross-lib note is report-only, out of group). |
| `pageFooter(): string` | — |
| `rowsFooter(): string` | Return a "Showing X to Y of Z rows" footer string. |
| `computeColumnWidths(int $tableWidth): array` | Compute actual column widths based on ColumnWidth enum values. |
| `view(): string` | — |

### Column

| Member | Purpose (first complete sentence of the docblock) |
|---|---|
| `readonly string $key` | public state |
| `readonly string $title` | public state |
| `readonly int $width` | public state |
| `readonly int $flexibleWidth` | 0 = fixed, >0 = flexible width share. |
| `readonly int $maxWidth` | Hard cap for horizontal scrolling. |
| `readonly bool $filterable` | Whether this column participates in filtering. |
| `readonly bool $alignLeft` | Left-align instead of right-align. |
| `readonly string $style` | Column-level ANSI style. |
| `readonly ColumnWidth $columnWidth` | Column width specification (Fixed/Percent/Dynamic/Content/Flex). |
| `readonly float $percentValue` | Percentage value (0-100) when columnWidth is Percent. |
| `readonly WrapMode $wrapMode` | Text wrapping mode. |
| `readonly SortType $sortType` | How the column's values compare when sorted (OG-5 / ST-36). |
| `readonly ?\Closure $sortFunc` | Custom comparator overriding $sortType; see {@see withSortFunc()}. |
| `readonly string $formatString` | sprintf template applied to the displayed value; '' = none (OG-5 / ST-69). |
| `static new(string $key, string $title, int $width): self` | — |
| `withFlexibleWidth(int $share): self` | — |
| `withFlexWidth(int $share): self` | Alias of withFlexibleWidth() under the Go flex-width name, so ports read 1:1. |
| `withMaxWidth(int $max): self` | — |
| `withFilterable(bool $v = true): self` | — |
| `withAlignLeft(bool $v = true): self` | — |
| `withStyle(string $ansiStyle): self` | — |
| `withColumnWidth(ColumnWidth $columnWidth, float $percentValue = 0.0): self` | — |
| `withWidthMode(ColumnWidth $mode, ?float $percent = null): self` | The single spelling for (re)declaring a column's width mechanism: mode plus, for Percent only, the percentage. |
| `withWrapMode(WrapMode $wrapMode): self` | — |
| `withSortType(SortType $type): self` | Choose how this column's values compare under Table::sortBy() (OG-5 / ST-36). |
| `withSortFunc(?callable $fn): self` | Per-column comparator hook; null restores $sortType. |
| `withFormatString(string $format): self` | sprintf template for the displayed value ('%.2f', '$%s'); '' clears it. |
| `static clipToWidth(string $text, int $width): string` | Clamp one line of text to a display-width budget, announcing the cut with '…' (U+2026, 1 cell) so truncated content is never silent. |
| `static splitClusters(string $text): array` | Split text into clusters for character-level wrapping and width fitting. |

### Row

| Member | Purpose (first complete sentence of the docblock) |
|---|---|
| `readonly RowData $data` | public state |
| `readonly string $style` | public state |
| `readonly bool $zebra` | public state |
| `static new(RowData $data): self` | — |
| `withStyle(string $ansiStyle): self` | — |
| `withZebra(bool $on = true): self` | Opt this row into (or out of) the ODD zebra stripe, overriding its positional parity. |

### RowData

| Member | Purpose (first complete sentence of the docblock) |
|---|---|
| `static from(array $data): self` | — |
| `get(string $key): mixed` | Get a cell value by column key. |
| `has(string $key): bool` | Check if a key is present in this row. |
| `all(): array` | — |
| `with(string $key, mixed $value): self` | — |

### StyledCell

| Member | Purpose (first complete sentence of the docblock) |
|---|---|
| `readonly mixed $value` | public state |
| `readonly string $style` | public state |
| `static new(mixed $value, string $ansiStyle = ''): self` | Sole construction door: value objects are built via ::new(). |
| `withStyle(string $ansiStyle): self` | — |
| `__toString(): string` | `(string)` cast — stringifies with the cell's raw SGR wrapper; see String-cast warning. |

### Intents (message classes)

The shared `Table` intents: what `TableKeyMap::resolve()` produces from key
and wheel events, and what a host may route straight into `update()`/`step()`
itself. Payloads are public `readonly` properties. Unless stated otherwise, a
row index is in the PAGE-GLOBAL filtered/sorted view domain — the same number
`selectedIndex()` reports — and an out-of-range cursor-addressed index clamps
exactly like `withSelectedIndex()`.

| Class | Constructor | Payload | Purpose (first complete sentence of the docblock) |
|---|---|---|---|
| `ClickRowMsg` | `__construct(int $viewIndex)` | `readonly int $viewIndex` — the clicked view row; the host-less click path (hit-test, then send) | Intent: a row was clicked. |
| `RowSelectedMsg` | `__construct(int $selectedIndex)` | `readonly int $selectedIndex` — page-global, same domain as `selectedIndex()`; emitted through the `Cmd` channel, never sent by a host | Announcement: the cursor moved to a different row. |
| `ScrollByMsg` | `__construct(int $delta = 1)` | `readonly int $delta` — lines; positive scrolls down, wheel notches land here | Intent: scroll the viewport by rows, leaving the cursor alone. |
| `ScrollColumnMsg` | `__construct(int $delta = 1)` | `readonly int $delta` — column steps; positive pans right, each step re-clamped | Intent: pan the columns horizontally. |
| `SortColumnMsg` | `__construct(string $columnKey)` | `readonly string $columnKey` — unknown key throws the `InvalidArgumentException` `sortBy()` documents | Intent: sort by a column, toggling the direction when it is already the sole primary sort. |
| `ToggleCheckMsg` | `__construct(?int $viewIndex = null)` | `readonly ?int $viewIndex` — null means the cursor row (the space-bar path); an explicit missing row throws `OutOfBoundsException` | Intent: flip the checkbox on one row. |
| `RowNextMsg` | `__construct()` (parameterless) | — | Intent: move the row cursor one row down. |
| `RowPrevMsg` | `__construct()` (parameterless) | — | Intent: move the row cursor one row up. |
| `RowFirstMsg` | `__construct()` (parameterless) | — | Intent: park the row cursor on the first row of the filtered/sorted view. |
| `RowLastMsg` | `__construct()` (parameterless) | — | Intent: park the row cursor on the last row of the filtered/sorted view. |
| `PageNextMsg` | `__construct()` (parameterless) | — | Intent: turn one page forward. |
| `PagePrevMsg` | `__construct()` (parameterless) | — | Intent: turn one page backward. |
| `ClearSortMsg` | `__construct()` (parameterless) | — | Intent: drop every active sort, restoring natural row order. |

## Accessors

sugar-table exposes **zero** `getFoo()`-form property accessors: property reads
ride public `readonly` state (`$column->style`, `$column->width`,
`$row->data`, `$cell->value`) or bare methods (`Table::columns()`,
`Table::currentRow()`, `Table::scrollY()`, plus the query-state readouts
`Table::sortColumns()`, `Table::activeFilters()`, `Table::searchText()`,
`Table::totalWidth()` — audit ST-03, value copies, never live storage).

The only public names carrying get/has/is vocabulary are adjudicated
exceptions, not property accessors:

- `RowData::get($key)` is a keyed map lookup — the fleet's single-word lookup
  vocabulary.
- `RowData::has($key)` is a key-presence test, the same single-word vocabulary.
- `Table::isExpanded($rowIndex)` is a page-indexed predicate with no bare
  accessor to duplicate.
- `TableKeyMap::isIntent()` names the gate of `resolve()` — "intent" is the
  noun the map returns, so the bare form would read as the answer itself.

Nothing in this lib carries a `@deprecated` accessor.

`tests/BareAccessorEraTest.php` fails closed if a `getFoo()` accessor is ever
shipped here, if a keeper above disappears without a ruling, or if this list
and the roster in that test drift apart. Rename-era history lives in
`CALIBER_LEARNINGS.md`.

## Shared Foundations

sugar-table adopts `sugar-cellbuffer` for all buffer-based rendering. Layout fills a flat mutable
`RenderCanvas` grid in a single pass; it is materialized into an immutable `Buffer` exactly once per
`view()` call. `view()` writes only internal render memos (width calculation, filter/sort cache, style
parse) — never visible state.

### styleFunc Signature

`Table::withStyleFunc()` accepts a callable with the signature:

```php
function(int $row, int $col, string $value): SugarCraft\CellBuffer\Style|SugarCraft\Style\Style|string
```

- **Returns `string`** — an ANSI SGR code string such as `'1;31'`. It is not
  echoed verbatim. Every style string is parsed at render time into a
  restricted attribute set (see the cheat table below); anything outside that
  vocabulary is dropped. The `38;5`/`48;5` codes expand to 24-bit through the
  fixed xterm cube (levels 0/51/102/153/204/255), and the frame emits
  canonicalized 24-bit SGR.
  *Golden tests note:* because output is canonicalized, golden byte
  comparisons must never assume the input codes survive to the frame —
  compare against the emitted 24-bit form.
- **Returns `SugarCraft\CellBuffer\Style`** — the buffer-level style value;
  converted to its SGR codes and folded through the same parser.
- **Returns `SugarCraft\Style\Style`** — the declarative sugar-style object;
  flattened to its opening attribute codes (adaptive/complete color pairs
  resolve through the active color profile first).

One rule covers all three: **anything else throws** `InvalidArgumentException`
naming the `(row, col)` cell (audit ST-23) — an int, a bool, an array, or a
forgotten `return` is announced at the first frame, never silently inherited.

#### SGR cheat table

| Code | Effect | Code | Effect |
|------|--------|------|--------|
| `0`  | reset — clears everything accumulated before it in the string (a leading `0` is a no-op on the fresh state) | `53` | overline |
| `1`  | bold | `30`–`37` | foreground: black, red, green, yellow, blue, magenta, cyan, white |
| `2`  | faint | `40`–`47` | background: same eight |
| `3`  | italic | `90`–`97` | foreground: bright black … bright white |
| `4`  | underline | `100`–`107` | background: bright eight |
| `5`  | blink | `38;2;r;g;b` | 24-bit foreground |
| `7`  | reverse | `48;2;r;g;b` | 24-bit background |
| `9`  | strikethrough | `38;5;n` / `48;5;n` | xterm-256 fg/bg (expanded to 24-bit) |

Anything outside this table's vocabulary is dropped at parse time — the
recognised set is what `Style` carries; `withStyleFunc()` returns are folded
into it whatever their accepted form.

## Snapshot Tests

Render output is covered by golden-file snapshot tests. Fixture files live
in `tests/fixtures/` with a `.golden` extension and are compared against
actual ANSI byte output via `SugarCraft\Testing\Snapshot\Assertions::assertGoldenAnsi()`.
The comparator is **create-only**: an existing fixture is never rewritten.
To re-baseline after intentional output changes, delete the stale
`tests/fixtures/<name>.golden` first, then recreate it with the update flag:

```sh
SUGAR_TESTING_UPDATE_GOLDENS=1 vendor/bin/phpunit
```

(`UPDATE_GOLDENS=1` is the legacy spelling of the same switch; a mismatch
failure message names the file to delete.)

## License

MIT

## Credits & inspiration

Design antecedent: [Evertras/bubble-table](https://github.com/Evertras/bubble-table); SugarCraft is developed as a native PHP project.

## Naming (camelCase house API)

`Table`'s verbs and readouts (`selectNext()`, `selectPrevious()`, `selectPage()`,
`nextPage()`, `previousPage()`, `sortBy()`, `clearSort()`, `filter()`,
`clearFilter()`, `clearAllFilters()`, `clearSearch()`, `columns()`, `rows()`,
`currentRow()`, `currentRowData()`, `selectedRow()`, `totalRows()`,
`totalPages()`, `selectedIndex()`, `currentPage()`, `pageSize()`,
`pageFooter()`, `rowsFooter()`, `view()`) are declared camelCase. They were
originally PascalCase mirroring upstream bubble-table; because PHP method
resolution is case-insensitive the old spellings (`SelectNext()`, `View()`, …)
keep resolving to the same methods, deprecated in guidance, never in dispatch.
`tests/ApiAliasTest.php` pins the zero-PascalCase-declaration law and the
per-spelling parity.
