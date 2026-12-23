<img src=".assets/icon.png" alt="sugar-flexbox" width="160" align="right">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-flexbox)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-flexbox)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-flexbox?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-flexbox)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarFlexbox

> Formerly published as `sugarcraft/sugar-stickers` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Stickers\` → `SugarCraft\Flexbox\`. <!-- @rename-keep -->

sugar-flexbox — layout building blocks for terminal UIs, for PHP 8.3+. Provides four components: `FlexBox` (flexbox-like row/column layout), `Table` (sortable, filterable, styled grids with a cursor), `Viewport` (scrollable window with sticky regions), and `Scrollbar` (decorative scroll indicators).

The library carries the house i18n plumbing (`src/Lang.php` plus locale files under `lang/`) but nothing in the shipped interface calls it yet: every label and message is English-only today, and the wiring stands ready for the day a string needs translating.

## Where it fits

The full data-grid genre belongs to `sugar-table` — the canonical
keyboard-driven table with per-cell styles, pagination and frozen
columns. sugar-flexbox sits beside it as the layout layer: the flexbox
engine, a lightweight model `Table` for panes that need sorting,
filtering and a cursor without taking on a grid dependency, the
scrolling `Viewport` behind long documents, and the decorative
`Scrollbar`. As of this writing no in-repo package imports
`SugarCraft\Flexbox` classes (grep-verified): this lib is a published
building block for programs written against it, not a dependency of the
fleet it serves.

State reads follow one rule across all four components: plain
constructor-carried state is a public `readonly` property (e.g.
`Column->title`, `Column->width`, `FlexItem->ratio`) — it can never lie,
because nothing can write it after construction; anything derived,
settled, or guarded is an accessor (`Table::cursor()`,
`Table::rawCurrentRow()`, `Column::sortDir()`, `Viewport::yOffset()`) —
the settle-and-refuse logic lives there, so the property face stays
boring and the interesting reads are always method calls you can
intercept.

## Features

### FlexBox
- **CSS flexbox-like** responsive grid layout for terminal UIs
- **Direction**: row (horizontal) or column (vertical) — `FlexBox::row()` /
  `FlexBox::column()` choose it at construction and `withDirection(Direction::Row)`
  flips it on a built box
- **Align** items with the `Align` enum: `Align::Start` / `Align::Center` /
  `Align::End` / `Align::Stretch`, set via `withAlign()`
- **Gap** between items
- **Ratio-based sizing** — items with grow ratios fill available space
- **Justify** leftover main-axis space with the `Justify` enum (`withJustify()`):
  `Start`, `End`, `Center`, `SpaceBetween`, `SpaceAround`, `SpaceEvenly`
- **Wrap** row items onto further lines with the `Wrap` enum (`withWrap()`)

### Table
- **Sortable columns** — `withSort($column, $ascending = true)` sets an order, `sortByNext($column)` flips it (mouse wiring belongs to the app); when BOTH cells are numeric they compare as numbers — 2 sorts before 100, and a column mixing '9' and text sorts as text; string comparison is Unicode case-folded, so 'a' precedes 'B' and (with ext-intl loaded) 'Ärger' sorts with the A's. Columns authored with `Column::sorted($dir, $priority)` are priority-ordered tiebreakers under the clicked primary (1 = first, 0 = last, each leg with its own direction) — a click never authors or erases them — and their arrows show beside the active one. The sort arrow is prepended before the header is truncated, so a sorted column narrower than arrow plus text shows the arrow alone; `Column::unsorted()` is the clearing half of `sorted()` — it drops the authored direction AND the priority, so the column leaves the tiebreak chain entirely
- **Filterable** — keeps rows where any cell contains a Unicode case-folded substring ('ärger' finds 'Ärger', 'strasse' finds 'Straße'; ext-intl adds full accent folding — without it, letters still case-fold but accented words keep their code-point neighbourhood); matching runs on the stored raw strings, not the render-time sanitized text
- **Configurable columns** — title, width (0 = hidden: the column contributes no cell, joint, or ruler cluster), alignment, formatter (`Column::new()`, `withAlign()`, `withStyle()`, `withFormatter()`); the render pipeline runs formatter → sanitize → truncate/pad, so a formatter's output is sanitized like any other cell value and cannot smuggle color to the screen — styling belongs to `withStyle()`; a formatter answers string or `null` (null keeps the raw value) — anything else refuses at format time naming the column; `withTruncation('…')` arms a cut signal on the truncate leg — a value overflowing the column gets its LAST cell reserved for the hint, so a truncated cell always ends with it and a complete cell never gains one (default `''` is today's silent hard clip, byte-identical; anything that is not one sanitized single-cell rune refuses at the door)
- **Cell styling** — per-column ANSI style support
- **Empty states** — a filter that eats every row says so: by default one spanning row across the table width carries the library's neutral "No matches" copy, resolved through `Lang::t` (so a host locale or an `overrideNamespace` rewords it without touching the builder). `withEmptyText('no match')` supplies your own message for that state, `withEmptyText('')` opts out back to the bare frame, `withEmptyText(null)` returns to the default. The NO-DATA case (nothing was ever added) stays bare on purpose — apps own that canvas, and the pair `totalRowCount()` (rows supplied) vs `rowCount()` (settled view) plus `filterText()` is the API for painting custom copy per state
- **Themeable borders** — `withSeparator()` themes the column joint; `withRulerChars($fill, $joint)` themes the ruler's two runes under the same ingress (sanitized, exactly one cell each or the door refuses by name), so an ASCII theme renders a fully ASCII frame. Defaults ('─' / '┬') are byte-identical to every frame ever shipped. `withSortArrows($asc, $desc)` themes the header's two sort arrows under the same one-cell ingress ('▲' / '▼' by default, byte-identical), so the sorted-column glyph stops smuggling unicode into an ASCII theme
- **Cursor tracking** — get current row/cell on selection. Note the cursor
  style is empty by default, so `withCursor()` alone marks nothing on screen —
  call `withCursorStyle()` to paint the cursor row. The style wraps the whole
  row, separator joints included, so the focused row renders solid; pair it
  with `withCursorMarker('> ')` for focus a colour-less host can still see —
  the marker rides inside the first column's allocated width (the first
  VISIBLE one when width-0 columns hide parts of the frame), so frame
  dimensions never move.
- **Delta rendering** — the stateful `TableRenderer` emits only the cells that changed between frames (see Buffer diffing below)
- **Terminal fit** — `withMaxWidth($cells)` paints the frame inside a cell budget: the painted columns share it in proportion to their authored widths (largest-remainder, never below one cell, never above the authored one) and the tail is dropped when even that cannot fit, so every physical line measures at most `$cells` and `computeTotalWidth()` answers the fitted number. `maxWidth()` reads the budget, `clearMaxWidth()` takes the door off, and a table already inside it is untouched

### Viewport
- **Scrollable viewport** — composes the canonical `sugar-forms` `Viewport`
  directly (FBX-20: the lib's require and imports name Forms, not the
  deprecated `sugar-widgets` `class_alias` façade)
- **Keyboard navigation** — line-up/down, page-up/down, half-page-up/down (`halfPageUp()`/`halfPageDown()`), scroll-left/right, goto-top/bottom; every one is also reachable through `update()` with a `KeyMsg`, so a key handler and a wheel share one code path (the complete key→verb→method table lives under Accessibility below; `examples/viewport-keys.php` drives the whole contract headlessly)
- **Sticky regions** — `withStickyHeader($rows)` / `withStickyFooter($rows)` pin lines across scrolling; a row can never appear
  in both regions (the footer is clamped when the document is shorter than header + footer), and a document that FITS the box —
  nothing scrolled out — renders the plain streaming frame instead of reserving blank bands for pinned rows.
  Toggling either setter can therefore change the row count a pane emits — ask `renderedLineCount()` for the rows
  `view()` actually paints before sizing sibling panes (finding-049)
- **Sync partner** — `withLinkedViewport($other)` is a decorative association: it marks the viewport as synced and is readable via
  `hasLinkedViewport()`, and the bare accessor `linkedViewport()` answers WHICH partner (the same instance that was attached, or
  `null` when none is), but propagates nothing (scroll state never crosses to the partner)
- **Mouse wheel** — `withMouseWheelEnabled(bool)` arms it and `withMouseWheelDelta($lines)`
  sizes the step (default 3); wheel motion reaches the same `update()` door as keys (`MouseWheelMsg`)
- **Horizontal scrolling** — `scrollLeft()` / `scrollRight()` shift by `withHorizontalStep($cells)`
  (default 6, minimum 1, or pass an explicit per-step count), and `horizontalScrollPercent()`
  answers the slider position
- **Position queries** — the reads that gate a binding or paint an indicator:
  `atTop()` / `atBottom()` answer the vertical ends, `atLeftmost()` /
  `atRightmost()` the horizontal ones, and `scrollPercent()` answers the
  VERTICAL slider position (0.0 at the top, 1.0 at the bottom — and 1.0 for a
  document that fits; `horizontalScrollPercent()` is its named-axis twin).
  `totalLineCount()` sizes the whole document and `visibleLineCount()` the
  delegate's window; the rows `view()` actually paints stay
  `renderedLineCount()`'s answer
- **Argument policy** — dimensions THROW on negatives (`Viewport::new(-5, 10)`
  refuses) while zero is legal and degenerate boxes simply render nothing;
  sticky row counts THROW on negatives too (`withStickyHeader(-1)` refuses by
  name) because they are an argument bug, not geometry — 0 disables the
  region, and the render-time cap to available height stays a geometry
  clamp; scroll offsets never throw — they CLAMP into range
  (`withYOffset(-2)` answers 0); and FlexBox with no items or width ≤ 0
  renders `''` rather than refusing
- **Smooth scroll** and scrollbar toggle (`showScrollbar()`; the old boolean
  `withScrollbar()` spelling is a deprecated forwarder); attaching a component
  with `withVerticalScrollbar()` arms the bar and renders the SAME thumb/track
  in the plain and sticky paths; thumb/track runes pass a sanitize + one-cell
  door at ingress — a control byte, embedded newline or multi-cell rune is
  refused by name. The sticky path's pair can also be set directly through
  `withScrollbarRunes($thumb, $track)`, which runs BOTH values through that
  same door before the delegate sees them; `withVerticalScrollbar()` reaches
  the identical door by unwrapping the component's own thumb/track, so one
  law covers both spellings
- **Height-stable scrollbar chrome** — an armed viewport paints its thumb/track column
  at the FULL frame height from the first frame, so a pane never grows a row of chrome
  when content arrives (finding-050); a document with no lines is pure track, because a
  thumb can only represent lines that exist. The bar-off faces keep the streaming row
  count, and `renderedLineCount()` mirrors both laws
- **More-content hint** — a bar-OFF frame whose bottom row is not the document's last
  line reserves that row's final cell for `…` (`Viewport::DEFAULT_MORE_HINT`), so "lines
  remain below" is legible without arming a column. It marks nothing on a fitting frame,
  nothing on the last page of a scrolled one, and nothing under a sticky footer (whose
  region already shows the tail), so every no-overflow frame keeps the bytes it always
  painted. `withMoreHint('>')` themes it, `withMoreHint('')` opts out to the pre-hint
  bytes, and any other value passes the same sanitize + one-cell door as the scrollbar
  runes — the marked row still measures exactly `width()` cells

### Scrollbar
- **The API** — `Scrollbar::vertical()` / `Scrollbar::horizontal()` build a bar;
  `view($state, $height)` renders it into exactly `$height` lines (the door's
  noun is the delegate's `$height`, so a named-argument call typing `rows:`
  fails with PHP's own unknown-named-argument Error), where `$state` is a
  `SugarCraft\Forms\Scrollbar\ScrollbarState` or its array shape
  `['total' => n, 'position' => row, 'viewport' => visibleRows]`; a `Viewport`
  composes one through `withVerticalScrollbar()` and paints it when `showScrollbar()`
  is on (see Viewport above); that column IS an armed frame's more-content signal, so
  the bottom-row `…` hint rides the bar-off faces only and the two never double up
- **Theming** — `withThumbChar()` / `withTrackChar()` set the runes (sanitized,
  exactly one cell — the door refuses anything control-bearing, multi-codepoint
  or wider by name), and `withArrows(bool)` toggles the end caps (vertical only —
  the horizontal bar boots arrowless)

```php
use SugarCraft\Flexbox\Scrollbar;

$bar = Scrollbar::vertical()->withArrows(true);
echo $bar->view(['total' => 100, 'position' => 30, 'viewport' => 24], 9);
```

## Install

```bash
composer require sugarcraft/sugar-flexbox
```

## FlexBox Quick Start

All dimensions (widths, heights, gaps, bases, ratios across FlexBox, Table and
Viewport) are **terminal cells** — columns × rows — not bytes or pixels.

```php
use SugarCraft\Flexbox\Flex\{FlexBox, FlexItem};

$box = FlexBox::row(
    FlexItem::new('Panel A')->withRatio(1),
    FlexItem::new('Panel B')->withRatio(2),
    FlexItem::new('Panel C')->withRatio(1),
)->withGap(1);

echo $box->render(80, 24);
```

Build the item set in one go: `row()`/`column()`/`withItems()` take the whole list and
copy it ONCE, while `addItem()` appends immutably — O(n) list copies per call, O(n²) to
build n items. Measured: chained `addItem()` costs 2.6 ms at 1k items and 18.1 ms at 3k;
bulk construction stays flat. An item's text is `FlexItem::new($content)` at
construction and `withContent($text)` afterwards — a NEW item, never an
in-place edit, because the split lines and both axis measures memoize against
the instance they came from.

### How sizing works

Every dimension is in **cells**, and allocation follows one deterministic model (no
reverse-direction counterparts exist; `justify-content` and `flex-wrap` are the
`withJustify()` and `withWrap()` setters described below):

`FlexItem::new()` defaults to grow-ratio **1** — plain items divide the free
space evenly, not proportionally to content; CSS's `flex-grow: 0` intuition
requires an explicit `withRatio(0)`, and a ratio-0 item with no basis then
falls to the 1-cell floor (rule 3), never to its content width. The fixed-size
recipe is `withBasis()`, not `withRatio(0)`.

1. **Basis first.** Each item's `withBasis(cells)` reserves a fixed main-axis slice
   (row: width, column: height), clamped to the container: ANY positive basis is a
   fixed-size item that never grows — even one that also carries a ratio takes exactly
   its basis and is excluded from the flex pool. `withWidth()` is a deprecated alias of
   `withBasis()` (REMOVED-IN: 2.0.0) — in column mode the reserved axis is the HEIGHT, so the
   direction-flavoured name lies in half the modes; `withBasis` names the axis by role.
2. **Gaps next.** `n` items cost `(n - 1) x gap` cells before any ratio math; the gap is
   clamped at render time if the budget cannot pay for it.
3. **Ratios split the rest.** Every flex item is paid its 1-cell floor first; what
   survives that reservation is shared by grow ratios with an exact-sum guarantee: each
   flex item's share of the remainder is the rounded-down quotient, and the rounding
   remainder is handed out in item order (80 cells across ratios 1:1:1 yields 27/27/26,
   always the same way). A share is never 0 while an item is in the flex pool: when the
   container cannot pay every flex sibling a cell, each still keeps its floor cell and
   the renderer's final clamp contains the overflow (3 ratio-1 items across 2 cells
   allocate 1/1/1, painting 1/1). Floors-first kills the starved-budget shrink that
   motivated the fix (dated disclosure 2026-12-23, finding sugar-flexbox-048: the old
   divide-first shape allocated two ratio-1 items beside one ratio-0 sibling 1/1/1
   across one cell but 1/1/0 across two, and 3 ratio-1 items across 2 cells yielded
   1/1/0), and an equal-ratio pool at zero gap is genuinely monotone — widening never
   shrinks an item. Unequal ratios keep a residual carry-order non-monotonicity: when
   several floor() terms tick at the same width the leftover can drop by more than one
   cell, and the in-order carry then moves off a sibling that received one at the
   smaller box — ratios 2:1:2 allocate 4/3/3 across 10 cells but 5/2/4 across 11, so
   the middle item shrinks 3 to 2.
4. **Align** (`start`/`center`/`end`/`stretch`) is ONE value that drives BOTH axes — there
   is no separate cross-axis knob (main-axis placement of leftover space is
   `withJustify()`, below), and rows are always placed top-down. In row mode the case
   selects the box height (`stretch` fills the declared height, every other case the
   tallest item) as well as how each item's text sits inside its allocated cell. In column
   mode each line is placed inside the width the ITEM MEASURES — `stretch` uses the
   container width, every other case the item's own measured width — so column-mode
   alignment discriminates only lines of DIFFERENT lengths within one item: a uniform-width item renders byte-identical under
   `start`/`center`/`end` (centring a whole item against the container is padding's
   layer, not alignment's). **Warning:** `center` is therefore indistinguishable from
   `start` for uniform-width items, and a mis-set alignment fails silently — the enum
   door is type-safe but intent-blind, and nothing errors when the layout cannot
   express the centering you meant. Content beyond the declared height is
   clamped, never distributed; `render(w, h)` output always fits the requested box. Ask before you clip:
   `requiredHeight(int $totalWidth): int` answers the number of lines the content
   claims at that width (wrap-grown lines included), and `contentOverflowed(int
   $totalWidth, int $totalHeight): bool` is the one-call form of `requiredHeight($w)
   > $h` — true means `render()` will drop lines to the clamp, so an app can paginate,
   grow the pane, or show a "more" hint instead of watching items vanish silently.

#### Justify and wrap

`withJustify(Justify $j)` places leftover main-axis cells: widths in a row box, heights in
a column box. Leftover exists only where no ratio item absorbs it (fixed `withBasis()`
items, ratio-0 items on their 1-cell floor, or the no-flex fallback), as in CSS.
`Justify::Start` is the default and leaves the line unpadded, exactly as before the
setter existed. `End` and `Center` pack the items to one side or the middle; `Center`
puts the odd cell on the trailing side. `SpaceBetween` puts all leftover between items,
and a single item behaves as `Start`. `SpaceAround` gives each item equal space on both
sides, with half-size edges. `SpaceEvenly` gives every gap, edges included, the same
size. A `withGap()` value is a minimum between items, and the justified share is added
on top of it. Leftover that does not divide evenly goes to the trailing slots first, so
the odd cell lands where `Center` puts it and each split sums to the leftover exactly.
`flex-start` and `flex-end` from sugar-dashboard's `JustifyContent` map to `Start` and
`End`; a cell grid has no writing mode, so the logical and physical edges coincide.

```php
use SugarCraft\Flexbox\Flex\{FlexBox, FlexItem, Justify};

$bar = FlexBox::row(
    FlexItem::new('Home')->withBasis(6),
    FlexItem::new('Save')->withBasis(6),
)->withJustify(Justify::SpaceBetween);

echo $bar->render(30, 1), "\n";
```

`withWrap(Wrap::Wrap)` breaks a row box onto further lines when its items overflow the
width. Each item's hypothetical size is its `withBasis()` or, when unset, its natural
content width; a ratio-0 item with no basis counts as its 1-cell floor, the size it is
drawn at (rule 3). A line closes before the item that would overflow it, counting the gap
that line is drawn with: a `withGap()` wider than the box is capped as it is for NoWrap,
so a set that fits on one line does not break. Each wrapped line is then laid out across
the full width under the same ratio, justify and align rules.
Wrapped lines stack flush with no row gap; `withGap()` only spaces items within a line.
The box height is the sum of the line heights, clamped to the height passed to `render()`,
and `Align::Stretch` pads it to that height. Wrap applies to row boxes only. A column box
ignores `withWrap()` and does not reflow into extra columns. There is no `wrap-reverse`:
sugar-dashboard's `FlexWrap::WrapReverse` was never honored by its layout, so it is not
carried over.

Two differences from the wrap in sugar-dashboard's `FlexLayout` (the behavior it replaces):

- **Sizing.** The dashboard wraps only when natural widths overflow, and otherwise keeps
  natural widths. Flexbox items default to ratio 1 and grow, so a set that fits still
  fills the width: `FlexItem::new('a')` and `FlexItem::new('b')` at width 10 draw
  `a    b    `, where the dashboard draws `ab`. Within flexbox, a set of growing items that
  fits draws the same cells under `Wrap::Wrap` and `Wrap::NoWrap` (fixed-basis items differ
  in padding, below).
- **Per-line allocation.** Each wrapped line runs the ratio allocation again. `aaaa`,
  `bbbbbbbb`, `cc` at width 10 draw `aaaa      ` and then `bbbbbcc   `: the second line
  holds `bbbbbbbb` and `cc` together, and its eight-cell item is cut to five cells. The
  dashboard keeps `bbbbbbbbcc` on that line.
- **Padding.** A wrapped line is padded to the full width. A NoWrap line of fixed-basis
  items is not: `aa` and `bb` at `withBasis(2)` in width 8 draw `aabb` under NoWrap and
  `aabb    ` under Wrap. The box is padded to its full height only under `Align::Stretch`;
  the dashboard always pads.

To build a sidebar plus a fill panel: give the sidebar `withBasis(20)` and the panel
`withRatio(1)`. There is no center-a-dialog primitive in this lib — pad with fixed-ratio
spacers (`withRatio(1)` on each side, content `withRatio(n)`) instead. Setting
`withAlign(Align::Center)` is NOT such a primitive: for uniform-width items it renders
byte-identical to `Align::Start` and a mis-set value fails silently (see item 4 above).

The alignment cases come from the shared `Align` enum: `FlexBox::withAlign()` takes it,
and `Column::withAlign()` takes it too (`Start`/`Center`/`End` place the cells;
`Stretch` is sizing-only and refuses at the column door). Columns additionally still
accept the legacy `'left'`/`'right'`/`'center'` strings — same placement, coerced at
the door, retiring with 2.0.0.

```php
use SugarCraft\Flexbox\Flex\{Align, FlexBox, FlexItem};

$boxes = FlexBox::row(
    FlexItem::new('ab'),
    FlexItem::new('cd'),
)->withAlign(Align::Center);

echo $boxes->render(20, 1);
```

## Table Quick Start

Table, Column and Viewport are immutable: every builder returns a NEW
instance, so the result must be assigned (or chained) — calling a method for
effect discards it. Viewport is the case that bites, because its verbs read as
commands: the line/page/half-page steps (`lineUp`/`lineDown`/`pageUp`/
`pageDown`/`halfPageUp`/`halfPageDown`), the ends (`gotoTop`/`gotoBottom`), the
horizontal pair (`scrollLeft`/`scrollRight`) and the state setters
(`showScrollbar`, `withStickyHeader`/`withStickyFooter`, `withContent`,
`withSize`) every one answers a NEW Viewport — `$viewport->pageDown();`
compiles, scrolls nothing, and hands the old offset back to the next `view()`.
Builders come in two shapes: `withColumn()`/`withRow()` append one item, and
`withColumns()`/`withRows()` take the whole set in ONE spread — prefer the
bulk doors when the data is known up front (each chained singular append
copies the growing list once per call).

```php
use SugarCraft\Flexbox\Flex\Align;
use SugarCraft\Flexbox\Table\{Table, Column};

$table = Table::new()
    ->withColumns([
        Column::new('Name', 20),
        Column::new('Age', 5)->withAlign(Align::End),
        Column::new('City', 15),
    ])
    ->withRows([
        ['Alice', '30', 'NYC'],
        ['Bob', '25', 'LA'],
        ['Carol', '35', 'Chicago'],
    ]);

$sorted = $table->withSort(0);     // sort by Name column → new Table
$filtered = $sorted->withFilter('ca'); // case-folded substring in ANY cell → keeps the Carol row (its "Chicago" city matches too)

$atCursor = $filtered
    ->withCursorStyle('1;36')    // the default style ('') marks nothing on screen
    ->withCursor(0);             // cursor row of the materialized view

echo $atCursor->render();
echo $atCursor->rawCurrentCell(0), "\n";
```

The cursor is guarded at its door: `withCursor()` throws unless the index
addresses the settled materialized view (a pending sort or filter is resolved
first). Sorting and filtering carry the selection with the row it stood on —
matched by stored cell values, the first identical row wins — and a selection
whose row a filter drops lands back at row 0. `cursor()` answers the raw index
(`null` only while the view holds no rows); `rawCurrentRow()` and
`rawCurrentCell()` answer that row's stored values or `null`.

A paint window can hide the selection: `cursorPainted()` answers whether the
cursor row lies inside `withVisibleRange()` at all — the sensor for a frame
with no visible focus — and `withCursorFollowing()` sets the cursor under the
same strict range law, sliding the window (never shrinking it) only when the
move would otherwise paint nothing.

The rest of the query surface, named once so it is findable:
`rowCount()` is the settled view's size, `totalRowCount()` counts every
stored row filter aside, `colCount()` the columns, `columns()` the column
roster — index-addressed exactly as the sort keys and the header render see
it — `filterText()` answers the active filter, `clearFilter()` is exactly
`withFilter('')`, and `buildLines()` returns the individual frame lines that
`render()` implodes — memo, renderer and suite all read the same source of
truth. The paint window is `withVisibleRange($from, $to)`, the virtualization
door for a big table: it chooses which VIEW rows `render()` draws (the header
and ruler always paint) and nothing else — `cursor()` and `rowCount()` keep
addressing the FULL settled view, so a windowed frame is byte-identical to the
slice of a full frame at the same indices.

A hard clip is silent: a value cut to fit and the exact-fit value that
survives the cut paint the same bytes, so the frame cannot answer "was
this truncated?". **`withTruncation('…')`** arms a per-column cut signal:
when a value overflows its column width, the column's LAST cell is
reserved for the hint — a truncated cell always ends with it, a complete
cell never gains one. The door is single-cell: anything sanitizing to
other than exactly one terminal cell refuses by name, and an
escape-decorated hint stores its clean rune. `''` is the default and
restores today's hard clip byte-identical, and a width-0 hidden column
paints no cell at all, hint included. The residual ambiguity is
documented, not fixed: a complete value that already ends in the hint
rune is byte-indistinguishable from a cut one — choose a hint your data
cannot end with.

```php
use SugarCraft\Flexbox\Table\{Table, Column};

$table = Table::new()
    ->withColumn(Column::new('Name', 6))
    ->withColumn(Column::new('Path', 10)->withTruncation('…'))
    ->withRows([
        ['Alice', '/home/alice/notes.txt'],
        ['Bob', '/tmp/b.txt'],
    ]);

echo $table->render(), "\n"; // the 21-cell path ends in '…'; the 10-cell one does not
```

A table wider than the terminal used to be honest about its width and
nothing else: `render()` emitted the grid as measured, and a console
soft-wraps that overflow so a name column bleeds onto the next row's
cells — the alignment the frame exists to express, gone. The door ships
now: **`withMaxWidth($cells)` fits the frame into a cell budget**. The
painted columns share it in proportion to their authored widths (a
largest-remainder apportionment, so the rounding is even), every kept
column gets at least one cell, and when one cell per column cannot fit
the TAIL columns are dropped. Every physical line then measures at most
`$cells` and `computeTotalWidth()` answers that fitted number, so the
arithmetic and the emitted bytes stay one source of truth — which is
also what keeps `TableRenderer`'s delta box honest: the grid it diffs and
the rectangle the terminal paints are the same rectangle. Fitting only
ever shrinks: a table already inside the budget paints exactly as
authored, never stretched to fill it, and `clearMaxWidth()` takes the
door off.

```php
use SugarCraft\Flexbox\Table\{Table, Column};

$table = Table::new()
    ->withColumn(Column::new('Name', 20))
    ->withColumn(Column::new('City', 20))
    ->withRow(['Alice', 'New York City, NY']);

$fit = $table->withMaxWidth(24);   // a 43-cell grid inside a 24-cell budget
echo $fit->render(), "\n";         // header, ruler and rows all land on 24
```

Fit is not paging. A table whose columns must keep their authored widths
belongs in a `Viewport`, whose horizontal scroll
(`scrollLeft()`/`scrollRight()`) moves whole cells through the over-wide
region instead of shrinking them; the gate-before-you-paint discipline
(`computeTotalWidth()` against your terminal width) still works and is
what the door automates.

## Viewport Quick Start

Every `view()` row is exactly `width()` cells — plain, sticky and
scrollbar faces alike (long rows are clamped, short ones right-padded; a
left scroll drops cells first, then the clamp applies). The row COUNT
follows the FACE, then the document. The scrollbar face pads its window
to the frame, so a bar-on `Viewport` paints exactly `height` rows on
EVERY document — an empty or one-line one included — which is what keeps
its chrome from popping into existence as content arrives (finding-050).
The bar-off faces follow the document: a document longer than the frame
paints exactly `height` rows (the sticky face pads its regions; the
streaming window is full), while a document that FITS the frame paints
`min(height, lines left)` rows — a 1-line document in a 10-row frame
paints 1 row — even with sticky regions armed, because nothing scrolled
out means the streaming frame answers (finding-052). Toggling
`withStickyHeader()`/`withStickyFooter()` or `showScrollbar()` can
therefore change the count a pane emits; never size sibling chrome off a
sticky assumption — ask `renderedLineCount()`, which answers the rows
`view()` actually emits, pinned against every face. A bar-OFF frame with
lines still below its bottom row marks that row's last cell with the
more-content hint (`…`, themed by `withMoreHint()`) — the lighter twin of
the armed column.


```php
use SugarCraft\Flexbox\Viewport;

$lines = implode("\n", array_map(
    static fn (int $i): string => sprintf('Line %02d', $i),
    range(1, 50),
)) . "\n";

$viewport = Viewport::fromContent($lines, 80, 24);
$viewport = $viewport->showScrollbar(true);

// Viewport implements Core\Model (init/update/view/subscriptions): run it
// as a program root, or drive it from your own Model's update() and
// render the view it returns.
$viewport = $viewport->lineDown(3)->withStickyHeader(1);
echo $viewport->view();                    // Line 01 stays pinned; the numbered body has scrolled past Line 04
```

All four demos under `examples/` run headless in CI (each is executed
and asserted silent by the snippet suite): `flexbox.php` for the sizing
rules, `table.php` for the styled grid, `sort-filter.php` for sorting,
filtering and the cursor, and `viewport-keys.php` for the
key/wheel `update()` contract.

## Trust boundary

Table, Column and FlexBox treat everything they render as **untrusted data**.
Cell values and column titles pass through `Sanitize::untrusted()`, which
strips every terminal escape sequence (ESC, CSI, and the bare C0 control
bytes NUL/BEL/DEL all vanish), and then the structural characters are swept:
a line feed or a CRLF pair collapses to a single space, a tab becomes a
single space, and a lone carriage return is DELETED (not replaced). No
control byte survives to reach the screen, so hostile content can never
smuggle a terminal escape sequence into a frame.
Style strings (`FlexItem::withStyle()`, `Column::withStyle()`,
`Table::withHeaderStyle()`, `Table::withCursorStyle()`) pass through one door:
a legal SGR parameter string — codes 0..255 separated by single `;` — passes
byte-identical; the colon sub-param form (`38:5:N`, `38:2:[CS:]R:G:B`) is
accepted and canonicalized to the semicolon spelling, with the colorspace id
dropped (the grammar the renderer speaks carries no CS slot); the empty
string or `null` clears the style — the doors coerce `null` to `''`, so
`withStyle(null)` answers a no-style instance. Anything else throws
`InvalidArgumentException` naming the refused property, so the style knobs
cannot be repurposed as an escape channel.

Viewport and Scrollbar are **trusted-input by design**: the Viewport splits
your `withContent()` / `fromContent()` string on `\n` and renders the lines as given (the
delegated widget stores content without a sweep), and the Scrollbar emits the
track/thumb runes and labels you passed straight to the terminal. Feed them
program-generated frames, or sanitize user input yourself first.

One asymmetry to know about: the FlexBox **measures** an item's content —
width, height and the ratio split are computed from the raw string — before
the render-time sweep runs. Only one byte actually skews the two views: a
**tab** is measured as four cells (the terminal's default tab stop) yet the
sweep prints a single space, so a tabbed line reserves four cells and paints
one — a small over-allocation, never a truncation. Every other stripped byte
(ESC/CSI/NUL/BEL/DEL, and the lone carriage return) measures zero both before
and after the sweep, so it cannot shift a layout at all; a line feed simply
splits the content into two measured lines rather than consuming a cell.

The cursor reads break the sweep the other way: `Table::rawCurrentRow()` and
`Table::rawCurrentCell()` answer with the stored strings **as given** — the
sanitize pass belongs to `render()`, not to the accessors — which is exactly
why the `raw` word sits in their names (they used to be the benign
`currentRow()`/`currentCell()`; those remain as pinned deprecated forwarders
until 2.0.0). A value that came from an untrusted row must be cleaned by you
before it is echoed or logged.

## Buffer diffing (TableRenderer)

`Table::render()` is pure — it always returns a full frame. `TableRenderer` is the stateful
companion that maintains the previous frame as a `SugarCraft\CellBuffer\Buffer` and emits
deltas instead. On each `render()` it builds the current Buffer, computes `current->diff(previous)`
(from [sugar-cellbuffer](https://github.com/detain/sugarcraft/tree/master/sugar-cellbuffer)),
and returns only the changed cells' ANSI ops via `encode($ops)` on a per-render `DiffEncoder`
instance; the current frame
then replaces the previous one. Style changes are visible to the diff (colors are carried per
cell), and a dimension change resets the state so the next frame is complete again.

```php
use SugarCraft\Flexbox\Table\{Column, Table, TableRenderer};

$renderer = TableRenderer::new();

$table = Table::new()
    ->withColumn(Column::new('Status', 8))
    ->withColumn(Column::new('Job', 20))
    ->withRow(['running', 'nightly-backup']);

echo $renderer->render($table);            // full first frame

$changed = Table::new()
    ->withColumn(Column::new('Status', 8))
    ->withColumn(Column::new('Job', 20))
    ->withRow(['done', 'nightly-backup']);

echo $renderer->render($changed);          // only the 'Status' cell is re-painted
```

Call `reset()` to force the next `render()` to emit a full frame (e.g. after the terminal
was cleared externally).

**SSH bandwidth + flicker win:** a one-character change emits only the ops for
the affected cells instead of a full repaint — on an 80×24 screen the
full-frame ceiling is 1,920 cell ops (one per cell), so a delta that touches a
handful of cells sends orders of magnitude less per-frame data on the wire, and
it avoids the flicker of rewrite-based terminals. A full frame is re-emitted on
the first render after startup or an explicit `reset()`; when the table's
dimensions change, the next frame diffs against the previous one on a union
canvas so cells the new size no longer paints arrive as erases (a SHRINK does
not ghost) — callers that clear the terminal out-of-band must still call
`reset()`.

## Accessibility

The renderer's a11y posture, stated as contract rather than hope:

- **Focus is never carried by colour alone.** The cursor row's default
  cue is its background style — invisible on monochrome terminals, to
  colour-blind users, and under `NO_COLOR` hosts. `withCursorMarker()`
  prepends a glyph inside the first VISIBLE column's width (a width-0
  column hides its cell, so the cue lands on the leftmost painted one;
  frame dimensions never move); the glyph is a *shape* change, though, and a screen
  reader announces neither colour nor shape — pair the visual cue with
  a spoken one by reading `cursor()`/`currentRow()` on every change
  and announcing it in your app's layer. The sort state IS a glyph
  (▲/▼ in the header, never colour), and a filtered-to-nothing table
  says so by default with a neutral "No matches" row — `withEmptyText()`
  rewords that copy or opts out of it (with `totalRowCount()` and
  `filterText()` answering why the view is empty).
- **Reduced motion has a real switch.** `withSmoothScroll(false)` makes
  every scroll jump settle in one frame; the mouse wheel never arms an
  animation (that leg is instant by design, FBX-13), and `view()` is a
  pure function of state — repeated calls return identical bytes, so a
  restatement for a screen reader costs nothing.
- **Keyboard is the primary path; the mouse is parity.** The wrapper
  forwards `update()` verbatim to the canonical `sugar-forms` viewport,
  so the table below IS the complete live binding contract of
  `SugarCraft\Flexbox\Viewport` — nineteen key spellings across the ten
  scroll verbs, documented as-is:

  | Key | Verb | Method |
  |-----|------|--------|
  | Up arrow / `k` | line up one | `lineUp(1)` |
  | Down arrow / `j` | line down one | `lineDown(1)` |
  | Left arrow / `h` | scroll left one step | `scrollLeft()` |
  | Right arrow / `l` | scroll right one step | `scrollRight()` |
  | PageUp / `b` | page up | `pageUp()` |
  | PageDown / Space / `f` | page down | `pageDown()` |
  | Ctrl+u | half-page up | `halfPageUp()` |
  | Ctrl+d | half-page down | `halfPageDown()` |
  | Home / `g` | goto top | `gotoTop()` |
  | End / `G` | goto bottom | `gotoBottom()` |

  The no-arg horizontal pair steps by `withHorizontalStep()` (default
  6); the page moves travel one frame, the half-page moves half a
  frame. `examples/viewport-keys.php` drives every one of these
  bindings (plus both wheel directions) headlessly and checks the
  resulting offsets. A keyboard-driven app never needs a mouse event,
  and a wheel event reaches the same verb as the key it mirrors — the STEP
  is the wheel's own: one notch moves `withMouseWheelDelta()` lines (default
  3), so as shipped a notch scrolls THREE arrow presses, and step-for-step
  parity with the mirrored key needs `withMouseWheelDelta(1)`.

  **Single-rune capture hazard.** Eight of the nineteen spellings are
  BARE runes — `k` `j` `h` `l` `b` `f` `g` `G` — and one is `Space`:
  the delegate matches them on any `KeyMsg` that reaches `update()`,
  with no focus, mode or modifier check. A host that forwards every
  keystroke to the viewport unconditionally steals those characters
  from anything else on screen — typing `g` in a search field teleports
  the document to the top, a space in a text input pages it down.
  Dispatch to focused inputs FIRST and hand the viewport only the keys
  it is allowed to see, or gate its `update()` on focus yourself. `G`
  is case-sensitive (Shift+g): folding runes to lowercase silently
  turns goto-bottom into goto-top. Ctrl+u/Ctrl+d additionally collide
  with cooked-terminal line-edit conventions (kill-to-start /
  delete-char), so a host mixing raw and cooked input owns that
  overlap.
- **Colour policy is the host's, not the library's.** Nothing here
  reads `NO_COLOR` or `TERM` — stripping is the terminal's (or the
  user's wrapper's) decision, and style strings you pass in are
  validated SGR passed through *deliberately*: the semicolon form lands
  byte for byte, while the colon sub-param form canonicalizes to it
  (colorspace id dropped — see the trust boundary). The
  examples print a fixed `1;37` style for illustration; your app should
  honour the same host policy its users set.
- **Sticky header clamp is a content guarantee, not a layout quirk.**
  Header rows are capped at `height − footer rows`: a pinned header
  that left zero room for the body would repeat content screen-reader
  users already heard in the footer band. The row budget is the
  disclosure; `cursor()` never lies (FBX-26's door refuses indexes
  that address nothing).

## Accessor deprecation (2026-10-24)

`Viewport`'s dimension accessors follow the house bare-accessor convention:
call `width()` and `height()`; sizing itself has ONE spelling,
`withSize($width, $height)` (`setWidth()`/`setHeight()` were the second
vocabulary and now forward to it, carrying the receiver's other
dimension); and `Table`'s mutation-flavoured builders are
now `withColumn()/withRow()/withSort()/withFilter()/withCursor()` — every one
of them returns a **new** Table; the receiver is unchanged, so muscle-memory
chaining like `$t->addRow($r);` inside a loop dropped rows silently. The
scrollbar toggle's old boolean
`withScrollbar()` reads as a fluent setter and shadows the component-attach
verb `withVerticalScrollbar()` — its honest name is `showScrollbar()`. The
legacy spellings still work — they are one-line backward-compatibility
forwarders that return the same values — but each is marked `@deprecated`
with `REMOVED-IN: 2.0.0` in its docblock and they will be deleted in
sugar-flexbox v2.0.0. Migrating is a name swap with no behavior change:

| Namespace | Class | Deprecated | Use instead |
|-----------|-------|------------|-------------|
| `Flexbox` | `Viewport` | `getWidth()` | `width()` |
| `Flexbox` | `Viewport` | `getHeight()` | `height()` |
| `Flexbox` | `Viewport` | `withScrollbar()` | `showScrollbar()` |
| `Flexbox` | `Viewport` | `setWidth()` | `withSize()` |
| `Flexbox` | `Viewport` | `setHeight()` | `withSize()` |
| `Flexbox` | `Viewport` | `setContent()` | `withContent()` |
| `Flexbox` | `Viewport` | `setYOffset()` | `withYOffset()` |
| `Flexbox` | `Viewport` | `setXOffset()` | `withXOffset()` |
| `Flexbox` | `Viewport` | `syncWith()` | `withLinkedViewport()` |
| `Flexbox` | `Viewport` | `isSynced()` | `hasLinkedViewport()` |
| `Flexbox\Table` | `Table` | `addColumn()` | `withColumn()` |
| `Flexbox\Table` | `Table` | `addRow()` | `withRow()` |
| `Flexbox\Table` | `Table` | `sortBy()` | `withSort()` |
| `Flexbox\Table` | `Table` | `filter()` | `withFilter()` |
| `Flexbox\Table` | `Table` | `setCursor()` | `withCursor()` |
| `Flexbox\Table` | `Table` | `currentRow()` | `rawCurrentRow()` |
| `Flexbox\Table` | `Table` | `currentCell()` | `rawCurrentCell()` |
| `Flexbox\Flex` | `FlexItem` | `withWidth()` | `withBasis()` |
| `Flexbox\Table` | `Column` | `make()` | `new()` |
| `Flexbox\Table` | `Column` | `clearStyle()` | `withStyle()` |

## License

MIT

## Credits & inspiration

Design antecedent: [76creates/stickers](https://github.com/76creates/stickers); SugarCraft is developed as a native PHP project.
The badges and CI above live in the [SugarCraft monorepo](https://github.com/detain/sugarcraft) where this library is developed; the package is published standalone as `sugarcraft/sugar-flexbox`.
