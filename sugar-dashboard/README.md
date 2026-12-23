# SugarDashboard

sugar-dashboard — a TUI building-block library for PHP 8.3+: column grid,
constraint layout, ratio grid, data grid, tree, modal, status bar, tabs,
plot/canvas, and a module/plugin system, with components organized into the
namespaces below.

## Installation

```bash
composer require sugarcraft/sugar-dashboard
```

## Namespace Structure (13 Namespaces)

| Namespace | Description |
|-----------|-------------|
| `Foundation\` | Pure interfaces + low-level primitives (Item, Sizer, Style, Theme, Color, Rect, Drawable, Buffer, Cell) |
| `Layout\` | Layout primitives (Stack, VStack, HStack, ZStack, FlexLayout, GridLayout, Frame, Panel, Split, Spacer, Window, etc.) |
| `Components\` | UI components (Modal, Select, Toast, Tabs, StatusBar, Form, Feedback, Nav, Card, Calendar, Tree, Table, etc.) |
| `Plot\` | Deprecated compatibility shims only — the chart/plot family lives in `sugar-charts` (`SugarCraft\Charts\Plot\...`, P3-11 fusion 2026-12-09); see the Plot section below |
| `Module\` | Module interface + base implementations |
| `Registry\` | Registry pattern for modules |
| `Plugin\` | Plugin system with JSON protocol |
| `Modules\` | Built-in modules (Clock, System, Weather, etc.) |
| `Msg\` | Host-traffic message types — `TickMsg`, the one shared module refresh tick (addressed via `TickMsg::for($module)` it drives a single module; source-less it serves every ticking module — the five legacy per-module markers `Modules\{Clock,Uptime,Weather,Generic}\TickMsg` and `Modules\System\RefreshMsg` were `class_alias` shims and are gone as of the 2.0 legacy-surface cleanup), and `AdapterTickMsg`, the scheduled refresh tick that drives legacy panel updates (kept a dedicated type so unrelated traffic, keystrokes above all, passes through without a blocking plugin round-trip) |
| `Keys\` | Key registry and mappings |
| `Position\` | ANSI-aware geometry helpers |
| `Output\` | Extracted helpers (truncate, render bar) |
| `State\` | State management |

---

## Foundation Namespace

> **Presentation contract ownership (decision, dated 2026-12-21).** The shared
> Foundation family — the render/sizing contracts (`Item`, `Sizer`, `SizedItem`,
> `Drawable`) and the primitives they traffic in (`Buffer`, `Cell`, `Rect`,
> `Style`, `Theme`, `ColorMode`, `Threshold`, `GradientStore`, `NetAutoScale`) —
> is owned by `sugar-charts`: the canonical declarations live under
> `SugarCraft\Charts\Plot\Foundation\`, and every present class in this library
> implements those canonical interfaces directly — deliberate interop, not
> accidental coupling: one sizing/draw contract family shared across the two
> presentation libraries, so a chart and a dashboard card measure and paint
> through the same types. The thirteen `SugarCraft\Dashboard\Foundation\`
> spellings are `@deprecated` `class_alias` transition shims (P3-12 identity
> fusion, owner GAP-2 ruling 2026-12-10) that keep old `use` lines resolving
> unchanged; new code names the canonical FQN. Removing this alias layer is the
> **still-pending half of the 2.0 cleanup**: the 2026-12-09 wave deleted the accessor
> forwarders and the `Color`/tick/`State` shims and left these thirteen riding by
> decision — see *What "2.0" means in this README* under Accessor cleanup. The
> identity roster is fail-closed guarded by
> `tests/FoundationIdentityFusionTest.php`. Foundation types that remain
> genuinely dashboard-local: `Measurable`, `EnumCoerce`, `EdgeStyle`,
> `DivergingScale`, `Segment`, `StyleParser`.

### Namespace map — which name to type in new code

> **Dogfood law (finding sugar-dashboard-068).** Inside `src/`, the thirteen fused
> names are spelled canonically: the P3-12 fusion (2026-12-09) rewired every
> internal signature to the charts FQNs, so the only occurrences of a fused
> `SugarCraft\Dashboard\Foundation\*` name left in `src/` are the thirteen
> `class_alias` literals in the shim files themselves. `examples/` and `tests/`
> keep the dash spelling on purpose — they are the compatibility surface the
> shims exist for. New downstream code names the canonical FQN from the map
> below; the dash spelling keeps resolving unchanged until that pending 2.0 alias
> wave.

| Dash name (`SugarCraft\Dashboard\Foundation\`) | Type in new code | Status |
|---|---|---|
| `Buffer` | `\SugarCraft\Charts\Plot\Foundation\Buffer` | deprecated alias until 2.0 |
| `Cell` | `\SugarCraft\Charts\Plot\Foundation\Cell` | deprecated alias until 2.0 |
| `ColorMode` | `\SugarCraft\Charts\Plot\Foundation\ColorMode` | deprecated alias until 2.0 |
| `Drawable` | `\SugarCraft\Charts\Plot\Foundation\Drawable` | deprecated alias until 2.0 |
| `GradientStore` | `\SugarCraft\Charts\Plot\Foundation\GradientStore` | deprecated alias until 2.0 |
| `Item` | `\SugarCraft\Charts\Plot\Foundation\Item` | deprecated alias until 2.0 |
| `NetAutoScale` | `\SugarCraft\Charts\Plot\Foundation\NetAutoScale` | deprecated alias until 2.0 |
| `Rect` | `\SugarCraft\Charts\Plot\Foundation\Rect` | deprecated alias until 2.0 |
| `SizedItem` | `\SugarCraft\Charts\Plot\Foundation\SizedItem` | deprecated alias until 2.0 |
| `Sizer` | `\SugarCraft\Charts\Plot\Foundation\Sizer` | deprecated alias until 2.0 |
| `Style` | `\SugarCraft\Charts\Plot\Foundation\Style` | deprecated alias until 2.0 |
| `Theme` | `\SugarCraft\Charts\Plot\Foundation\Theme` | deprecated alias until 2.0 |
| `Threshold` | `\SugarCraft\Charts\Plot\Foundation\Threshold` | deprecated alias until 2.0 |
| `DivergingScale` | `SugarCraft\Dashboard\Foundation\DivergingScale` | canonical (dashboard-local) |
| `EdgeStyle` | `SugarCraft\Dashboard\Foundation\EdgeStyle` | canonical (dashboard-local) |
| `EnumCoerce` | `SugarCraft\Dashboard\Foundation\EnumCoerce` | canonical (dashboard-local) |
| `Measurable` | `SugarCraft\Dashboard\Foundation\Measurable` | canonical (dashboard-local) |
| `Segment` | `SugarCraft\Dashboard\Foundation\Segment` | canonical (dashboard-local) |
| `StyleParser` | `SugarCraft\Dashboard\Foundation\StyleParser` | canonical (dashboard-local) |

The six dashboard-local rows are why `grep -r "Dashboard\\Foundation" src/` still
finds hits outside the shim files: the `Measurable` natural-extent contract and
the `EnumCoerce` coercion helper have no charts twin — genuinely this library's,
named as survivors by the ownership decision above.

### Interfaces & Contracts

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Item` | Anything that can be rendered as a string — canonical `\SugarCraft\Charts\Plot\Foundation\Item`; the dash name is a deprecated alias (see the ownership decision above) | `render(): string` |
| `Sizer` | An Item that knows its own dimensions (extends Item) — canonical `\SugarCraft\Charts\Plot\Foundation\Sizer`; the dash name is a deprecated alias (see the ownership decision above) | `setSize(int $width, int $height): Sizer`, `render(): string` |
| `SizedItem` | A `Sizer` that can also report its intrinsic (unconstrained) size — the measurement contract every layout container in the library uses to size its children (extends `Sizer`) — canonical `\SugarCraft\Charts\Plot\Foundation\SizedItem`; the dash name is a deprecated alias (see the ownership decision above) | `innerSize(): array` |
| `Drawable` | Universal draw contract with rect/setRect/draw — canonical `\SugarCraft\Charts\Plot\Foundation\Drawable`; the dash name is a deprecated alias (see the ownership decision above) | `rect(): Rect`, `setRect(Rect): void`, `draw(Buffer): void` |
| `Measurable` | A box whose natural (chrome-inclusive) extent can be measured without first being allocated. | |

### Low-Level Primitives

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Cell` | Single terminal cell (rune + Style) — canonical `\SugarCraft\Charts\Plot\Foundation\Cell`; the dash name is a deprecated alias (see the ownership decision above); distinct from `\SugarCraft\Vterm\Cell\Cell` | |
| `Buffer` | Cell grid buffer for drawing — canonical `\SugarCraft\Charts\Plot\Foundation\Buffer`; the dash name is a deprecated alias (see the ownership decision above); distinct from `\SugarCraft\Vterm\Buffer\Buffer` | `cell(x,y)`, `setCell(x,y,Cell)`, `fill(rect,Cell)` |
| `Rect` | Rectangle geometry (rectmath bounds model: minX/minY/maxX/maxY) — canonical `\SugarCraft\Charts\Plot\Foundation\Rect`; the dash name is a deprecated alias (see the ownership decision above); distinct from `\SugarCraft\Core\Rect` (offset+size model) | `contains()`, `intersect()`, `dx()`, `dy()` |
| `Style` | Terminal styling (inline foreground/background Color slots) — canonical `\SugarCraft\Charts\Plot\Foundation\Style`; the dash name is a deprecated alias (see the ownership decision above); distinct from `\SugarCraft\Style\Style` (padding/margin/borders) | `withForeground()`, `withBackground()`, `withBold()`, `toAnsi()` |
| `StyleParser` | Parses `[text](fg:red,bg:blue)` into Dash Cell arrays — the package's own single source of truth, NOT drop-in compatible with `\SugarCraft\Style\StyleParser` | |
| `Theme` | Pre-defined theme palettes (9 color slots + helpers; `fg()`/`bg()` emit at the process-wide `ColorMode` capability, `NO_COLOR` → empty string) — canonical `\SugarCraft\Charts\Plot\Foundation\Theme`; the dash name is a deprecated alias (see the ownership decision above); distinct from `\SugarCraft\Style\Theme` (13 slots, readonly properties, immutable `with*()` builders, no render helpers) | `dark()`, `dracula()`, `oneDark()`, `githubDark()`, `light()` |
| `ColorMode` | Process-wide color capability gate for every renderer in the library — charts, gauges and chrome route through it instead of each deciding on its own — the one capability authority; canonical `\SugarCraft\Charts\Plot\Foundation\ColorMode`, the dash name a deprecated alias (see the ownership decision above); it deliberately diverges from `ColorProfile::detect()` in three documented, probe-pinned places, see Color Environment | `use(?ColorProfile): void`, `profile(): ColorProfile` |
| `Threshold` | Maps a numeric value (typically a 0..1 ratio) to a `Color` via ordered stops — the shared "green below 60%, yellow below 80%, red above" pattern that gauges, meters and status indicators would otherwise each reinvent; `health()` is the preset triple — canonical `\SugarCraft\Charts\Plot\Foundation\Threshold`; the dash name is a deprecated alias (see the ownership decision above) | `of(array $stops)`, `health(?ok, ?warn, ?critical)`, `colorFor(float): Color`, `stops()` |
| `EnumCoerce` | Accept-both coercion for knobs converging from a stringly vocabulary onto the enum that already models it (D-147): enum cases pass through, legacy case-value strings resolve with an `E_USER_DEPRECATED` notice, unknown values throw at the boundary instead of silently defaulting; string-backed enums only | `from(BackedEnum\|string, class-string, string): BackedEnum` |
| `EdgeStyle` | String enum `Solid`/`Dashed`/`Dotted`/`Bold` — currently dormant: no consumers in the library (the live tree-edge variant is `Components\Tree\EdgeStyle`, which carries `Double` in place of `Bold` and is consumed by `Network`) | |
| `Segment` | 7-segment display component (digital-clock/calculator style) — renders characters from horizontal and vertical segments | `new(string)`, `withDigitWidth()`, `withShowColon()`, `withOnColor()`, `withOffColor()`, `withContent()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/segment.gif) |

> **Dual-source-of-truth (SSOT) note.** The Foundation family (`Style`/`Theme`/`Rect`/`Buffer`/`Cell` among the thirteen names fused by the ownership decision above) is canonical in `sugar-charts`; that charts-side family stays intentionally distinct from the same-named types in `sugar-style`/`sugar-core`/`sugar-vterm` — distinct design lineages, diverging API shapes. `StyleParser` is dashboard-local and NOT drop-in compatible with `\SugarCraft\Style\StyleParser`. `Color` was a true duplicate of `\SugarCraft\Core\Util\Color`; unlike the thirteen fused Foundation shims (which ride to the pending 2.0 alias wave), its `class_alias` was removed outright by the 2026-12-09 cleanup wave — import `\SugarCraft\Core\Util\Color` directly. See `CALIBER_LEARNINGS.md` entries `[pattern:dual-foundation-ssot]`, `[pattern:presentation-contract-charts-owned]`, `[pattern:dual-style-ssot]`, `[pattern:dual-theme-ssot]`, `[pattern:dual-rect-models]`, `[pattern:dual-buffer-roles]`, `[pattern:dual-cell-shapes]`.

---

## Layout Namespace

### Layout Enums

| Type | Values |
|------|--------|
| `LayoutDirection` | `Horizontal`, `Vertical` |
| `SplitDirection` | `Horizontal`, `Vertical` |
| `AlignItems` | `Start`, `End`, `FlexStart`, `FlexEnd`, `Center`, `Stretch`, `Baseline` |
| `FlexDirection` | `Row`, `Column`, `RowReverse`, `ColumnReverse` |
| `FlexWrap` | `NoWrap`, `Wrap`, `WrapReverse` |
| `HAlign` | `Left`, `Right`, `Center` |
| `VAlign` | `Top`, `Middle`, `Bottom` |
| `JustifyContent` | `Start`, `End`, `FlexStart`, `FlexEnd`, `Center`, `SpaceBetween`, `SpaceAround`, `SpaceEvenly` |

### Layout Containers

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `StackedGrid` | Multi-column stacked grid layout with items in columns | `withItem(Item, ItemOptions)`, `new(Options)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/stacked-grid.gif) |
| `GridLayout` | CSS Grid-style layout with rows/columns/gaps | `columns(int, items)`, `rows(int, items)`, `withGap()`, `withItem()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/grid-layout.gif) |
| `FlexLayout` | Flexbox-style layout with direction/wrap/justify | `row()`, `column()`, `withJustify()`, `withAlignItems()`, `withGap()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/flex-layout.gif) |
| `VStack` | Vertical stack with alignment and spacing | `new(...items)`, `spaced(int, ...items)`, `centered(...items)`, `right(...items)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/vstack.gif) |
| `HStack` | Horizontal stack with spacing and alignment | `new(...items)`, `spaced(int, ...items)`, `centered(...items)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/hstack.gif) |
| `ZStack` | Layered stack (items on top of each other) | `new(...items)`, `left(...items)`, `right(...items)`, `top(...items)`, `bottom(...items)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/zstack.gif) |
| `Stack` | Vertical column of children with configurable spacing | `new(...items)`, `spaced(int, ...items)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/stack.gif) |
| `Split` | Two-pane split (horizontal or vertical) with ratio control and optional dividers | `new(...items)`, `horizontal()`, `vertical()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/split.gif) |
| `Center` | A centered content layout component. | | |
| `GridItem` | Represents an item positioned in a GridLayout. | | |
| `Layout` | Advanced layout algorithm for arranging multiple items. | | |
| `StackLayout` | A stack layout that arranges items in a stack (vertical by default). | | |

### Border & Frame Components

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Frame` | Bordered frame wrapping any Item with title/padding | `new(Item)`, `withBorder()`, `withBorderColor()`, `withPadding()`, `withTitle()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/frame.gif) |
| `Panel` | Panel with header/content/footer sections | `new(Item|string)`, `titled(Item|string, string)`, `withContent()`, `withHeader()`, `withFooter()`, `withStyle()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/panel.gif) |

### Spacing & Layout Helpers

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Spacer` | Empty space filler with optional fill character | `new(int $width, int $height)`, `dotted(int)`, `dashed(int)`, `vertical(int, int)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/spacer.gif) |
| `LayoutItem` | Child wrapper carrying flex-grow or fixed sizing for the layout engines | `flex(Item, int)`, `fixed(Item)` | |
| `Window` | Titled, bordered window with close/maximize controls and optional drop shadow | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/window.gif) |
| `Screen` | Full-screen host: alternate-buffer entry, cursor/mouse enable, teardown that reverses exactly what setup armed (size negotiates `COLUMNS`/`LINES`, never ioctls) | | |
| `Viewport` | Clip-and-scroll container: renders a sized window over content taller or wider than it | | |
| `Sidebar` | Navigation column over labeled items with optional icons, active highlight and dividers | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/sidebar.gif) |
| `Breakpoint` | Static helpers for responsive breakpoints — `narrow()`/`medium()`/`wide()`/`pick()` (default thresholds 90/140) | `narrow(int $width, int $threshold = 90): bool`, `medium(int $width, int $narrow = 90, int $wide = 140): bool`, `wide(int $width, int $threshold = 140): bool`, `pick(int $width, array $thresholds): string` | |
| `Pad` | Padding wrapper — CSS-style padding with optional borders (for the tree-structured focus split, see the live `Layout\Boxer` subtree) | | |

### Layout Subsystems (Tile, Boxer, RatioGrid, Focus)

These four subsystems carry the layout names in the GIF grid and the
`dashboard-live` demo. Each lives under `src/Layout/` (the data grid they
feed, `Components\GridTable`, is documented in the Components section).

| Type | Description | Key Methods/Factories |
|------|-------------|----------------------|
| `TileLayout` | Constraint-based tile layout (bubbletea tilelayout pattern): a named root splits its region among child `Tile`s horizontally or vertically | `horizontal(name)`, `vertical(name)`, `withTile()`, `withTiles()`, `withDirection()`, `withGap()`, `withTheme()`, `setSize()`, `render()`, `innerSize()` |
| `Constraint` | How a child is sized along a container axis — the fixed/flex/fit constraint model: fixed pixels, a flex weight, or fit-to-content, with min/max clamps; the active flavour is reported as a `ConstraintKind` enum | `fixed(px)`, `flex(weight)`, `fit()`, `withMinSize()`, `withMaxSize()` |
| `Resolver` | Five-phase tile-dimension solver turning constraints into concrete rectangles (`resolveLinear` for one axis, `resolveTile` for the 2-D walk) | `resolveLinear()`, `resolveTile()` |
| `SizeHint` | Min + desired size a widget reports to the solver; widgets supply one through the `SizeHinter` contract | `empty()` |
| `Boxer` | Tree-based layout engine (bubbleboxer pattern): nested horizontal/vertical `Node` splits addressed by dotted string path (e.g. `0.1.2`); items live beside the tree, so editing a leaf never rebuilds the layout tree | `leaf(address, Item)`, `tree(Node, modelMap)`, `horizontal(...nodes)`, `vertical(...nodes)`, `editLeaf(address, callable)`, `setSize()`, `render()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/boxer-demo.gif) |
| `RatioGrid` | Grid whose rows/columns are sized by ratio (termui grid pattern); cells placed by `(row, col)` coordinate, `NewColRow` carries the generated guides | `new(columns, rows)`, `withCell(row, col, GridItem)`, `setSize()`, `render()`, `innerSize()` |
| `FocusManager` | Persistence wrapper over sugar-focus's `FocusRing` for a layout hierarchy: the ring owns the ordered focusable ids and wrap-around Tab/Shift-Tab traversal; `persistState()`/`restoreState()` park the focused id through a `State\Persistence` file so focus survives panel swaps and reloads | `register(id)`, `unregister(id)`, `focus(id)`, `blur(id)`, `isFocused(id)`, `focusedId()`, `focusNext()`, `focusPrevious()`, `persistState(persistence, path)`, `restoreState(persistence, path)` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/focus.gif) |
| `Boxer\Node` | A node in the boxer layout tree. | |
| `Boxer\NotFoundError` | Error thrown when a leaf address is not found in the model map. | |
| `Boxer\PlaceholderItem` | Blank stand-in content for a declared leaf that no one has edited yet. | |
| `Boxer\SizeError` | Error thrown when there is not enough space for nodes in the layout tree. | |
| `RatioGrid\GridItem` | A grid item with ratio-based sizing. | |
| `RatioGrid\NewColRow` | Represents a new column or row in a ratio grid. | |
| `Support\PersistState` | Shared collapsed-address persistence for the layout engines. | |
| `Tile\BaseTile` | Base tile implementation. | |
| `Tile\ConstraintKind` | ConstraintKind identifies which constraint type is active. Mirrors tealeaves tealayout_constraint.go constraintKind. | |
| `Tile\Dimension` | Dimension represents a width/height pair. Mirrors tealeaves SizeHint.Min/SizeHint.Desired type. | |
| `Tile\Direction` | Direction for tile layout arrangement. | |
| `Tile\Size` | Size constraints for a tile. | |
| `Tile\SizeHinter` | SizeHinter is implemented by widgets that can report their size preferences given available space. The layout engine calls sizeHint during resolution for Fit-constrained and minSizeFit children. | |
| `Tile\ThemedTile` | A tile that knows how to re-theme itself, preserving its own type. | |
| `Tile\Tile` | A tile in a tile layout. | |

### Layout\Grid (StackedGrid Option Parts)

`StackedGrid` itself is catalogued under Layout Containers; these three are
its `Layout\Grid\` option value parts.

| Type | Description | Key Properties |
|------|-------------|----------------|
| `Options` | Grid-level configuration options — `fitScreen: false` keeps short columns at their natural width (capped at the even share, so the frame never overflows); true (default) pads every column to the even share | `$fitScreen: bool` (default: true) |
| `ItemOptions` | Per-item placement options within StackedGrid | `$column: int` (0-based), `$expandVertical: bool` |
| `ItemWithOptions` | Internal pairing of Item + ItemOptions | `$item: Item`, `$options: ItemOptions` |

---

## Plot Namespace (deprecated compatibility shims)

The Plot family was absorbed by `sugar-charts` (P3-11, 2026-12-09). What remains here is a
compatibility shim surface only: every `SugarCraft\Dashboard\Plot\...` name still resolves via
`class_alias`, so existing `use` lines keep working unchanged; new code names the canonical
`SugarCraft\Charts\Plot\...` class (full tables below). Removing this alias layer is the
still-pending half of the 2.0 cleanup — the 2026-12-09 wave removed other legacy surfaces and
left these shims in place by decision (see *What "2.0" means in this README* under Accessor
cleanup).

### Still-exported shims

| Type (as `use SugarCraft\Dashboard\...`) | Description | Key methods | GIF |
| --- | --- | --- | --- |
| `Plot` | Line/scatter chart with braille plotting | `new(data, width, height)`, `withData()`, `withMode()`, `withColor()`, `withHorizontalScale()`, `withShowAxes()` | |
| `Plot\Gradient101` | btop `Theme::generateGradients`: expand ≥2 stops into a 101-entry ramp (index = percent) with btop's truncating integer law | `expand(list<Color>): list<Color>` |
| `Foundation\NetAutoScale` | btop net-graph ceiling hysteresis (grow/shrink only after 5 sustained samples) | `new(sync)`, `offer(down, up)`, `downloadMax()`, `uploadMax()`, `maxFor()`, `counters()`, `forceRescale()` |
| `Foundation\GradientStore` | Named 101-entry ramps — `at('cpu', 73)` is btop `Theme::g("cpu")[73]` | `new()`, `fromStops()`, `ramp()`, `withGradient()`, `at()`, `gradient()`, `has()`, `names()` |
| `Plot\DistanceFade` | btop proc-list distance fade (text dims, metrics blend to grey away from the selection; value redundancy aid — see **Value redundancy** above) | `ramp()`, `distance()`, `fadeIndex()`, `fadeColor()`, `metricPosition()`, `metricColor()`, `flatMetricColor()`, `metricValues()` |
| `RingBuffer` | Indexed ring buffer for time-series data. | | |

> **That table is the headline subset, not the roster.** `src/Plot/` ships 64 files: 37
> one-literal `class_alias` shims (pinned pair-by-pair by `tests/Plot/AliasesTest.php`) and
> 27 files that re-materialize a type locally (`tests/Plot/PlotComponentRosterTest.php`
> rosters each with its owning test). The two `Foundation\` rows above are two of the
> thirteen fused names — every alias, and the name to type instead, is in the namespace map
> under *Foundation Namespace*. A `SugarCraft\Dashboard\Plot\...` spelling not listed
> above still resolves through the same layer.

## Chart & graph types — canonical homes in sugar-charts

Every type below is declared in `sugar-charts` under `SugarCraft\Charts\...`; the
`SugarCraft\Dashboard\...` spelling resolves to the same class through the shims above
(post P3-11 fusion, 2026-12-10).

### Chart, gauge & sparkline types

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `SugarCraft\Charts\Plot\Chart\Chart` | Bar/line chart with axes, labels, grid | `new(dataPoints, type)`, `withDataPoints()`, `withType()`, `withColor()`, `withGrid()`, `withShowValues()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/chart.gif) |
| `SugarCraft\Charts\Plot\Chart\AreaChart` | Area chart for time series data | `new(series)`, `withShowGrid()`, `withShowLegend()`, `withMaxValue()`, `withStacked()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/area-chart.gif) |
| `SugarCraft\Charts\Plot\Chart\Area` | Stacked area chart with gradient fills | `new(dataPoints)`, `sample(int)`, `withDataPoints()`, `withStacked()`, `withShowLegend()` | |
| `SugarCraft\Charts\Plot\Chart\AreaPoint` | Area chart data point: `label: string`, `value: float`, `y0: float|null` | | |
| `SugarCraft\Charts\Plot\Chart\Bar` | Horizontal status bar with colors | `new(string)`, `withContent()`, `withForeground()`, `withBackground()`, `withAlign()`, `withBorders()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/bar.gif) |
| `SugarCraft\Charts\Plot\Chart\CandlestickChart` | Financial candlestick chart | `new()`, `withCandle()`, `addCandle()`, `withShowGrid()`, `withShowVolume()` | |
| `SugarCraft\Charts\Plot\Chart\Candlestick` | Single OHLC candlestick: `label`, `open`, `high`, `low`, `close` | `bullish()`, `bearish()`, `isBullish()` | |
| `SugarCraft\Charts\Plot\Chart\Donut` | Donut chart with proportional segments | `new(data)`, `mocha(data)`, `withSize()`, `withCenterLabel()`, `withShowPercentage()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/donut.gif) |
| `SugarCraft\Charts\Plot\Chart\Gauge` | Horizontal progress bar / gauge | `new(float $ratio)`, `withWidth()`, `withFilledColor()`, `withEmptyColor()`, `withPercentage()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/gauge.gif) |
| `SugarCraft\Charts\Plot\Chart\GaugeChart` | Circular gauge chart | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/gauge-chart.gif) |
| `SugarCraft\Charts\Plot\Chart\GaugeCircle` | Circular gauge face for a bounded value | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/gauge-circle.gif) |
| `SugarCraft\Charts\Plot\Chart\HeatMapChart` | 2D heatmap with color gradient | `new(data)`, `sample()`, `withRowLabels()`, `withColumnLabels()`, `withLowColor()`, `withHighColor()` | |
| `SugarCraft\Charts\Plot\Chart\Heatmap` | Heat map visualization with legend | `new(data)`, `sample()`, `withLegend()`, `withValues()`, `withLowColor()`, `withHighColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/heatmap.gif) |
| `SugarCraft\Charts\Plot\Chart\RadarChart` | Radar/spider chart for multi-axis data | `new(labels, series)`, `withSize()`, `withGridLines()`, `withShowLabels()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/radar-chart.gif) |
| `SugarCraft\Charts\Plot\Chart\Sparkline` | Inline sparkline chart (ring buffer) | `new(int $width = 40)` with data via `push()`/`pushAll()` (no ctor data), `withWidth()`, `withHeight()`, `withDataPoints()`, `withFill()`, `withDimEdge()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/sparkline.gif) |
| `SugarCraft\Charts\Plot\Chart\SparklineBar` | Bar-style sparkline | `new(array $data)`, `withData()`, `withWidth()`, `withHeight()`, `withShowValues()` (default **on** — pass `false` to opt out), `withColor()`, `withMaxColor()`, `withMinColor()`, `withBarGaps()`, `withSeparator()`, `setSize()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/sparkline-bar.gif) |
| `SugarCraft\Charts\Plot\Chart\SparklineArea` | Area-style sparkline | `new(array $data)`, `withData()`, `withWidth()`, `withHeight()`, `withShowLine()`, `withShowFill()`, `withLineColor()`, `withFillColor()`, `withMaxColor()`, `withMinColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/sparkline-area.gif) |
| `SugarCraft\Charts\Plot\Chart\SparkArea` | Spark area chart | `new(array $values)`, `withHeight()`, `withColor()`, `withShowMinMax()`, `withGradient()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/spark-area.gif) |
| `SugarCraft\Charts\Plot\Chart\FunnelChart` | Conversion funnel: tapering stage bars with per-stage values and percentages | `new(array $stages)`, `withHorizontal()`, `withShowValues()` (default **on** — pass `false` to opt out), `withShowPercentages()` (default **on** — pass `false` to opt out), `setSize()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/funnel-chart.gif) |
| `SugarCraft\Charts\Plot\Chart\Funnel` | Funnel visualization component | | |
| `SugarCraft\Charts\Plot\Chart\Meter` | Analog meter — now with btop's one-row position-colored `■` bar (value redundancy aid — see **Value redundancy** above) | `withGradient(stops, positionWise)`, `withGlyph()`, `withInvert()`, `withMeterBg()`, `memoStats()`, `resetMemo()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/meter.gif) |
| `SugarCraft\Charts\Plot\Chart\OHLC` | Open-High-Low-Close data | | |
| `SugarCraft\Charts\Plot\Chart\OHLCPoint` | OHLC data point | | |
| `SugarCraft\Charts\Plot\Chart\Waterfall` | Waterfall chart | | |
| `SugarCraft\Charts\Plot\Chart\WaterfallItem` | Waterfall bar item | | |
| `SugarCraft\Charts\Plot\Chart\Progress` | Progress indicator | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/progress.gif) |
| `SugarCraft\Charts\Plot\Chart\ProgressRing` | Circular progress indicator | `new(float $ratio)`, `withRadius()`, `withPercentage()` (the `N%` label is **on** by default — pass `false` to opt out), `withRatio()`, `withFilledColor()`, `withEmptyColor()`, `setSize()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/progress-ring.gif) |
| `SugarCraft\Charts\Plot\Chart\Bubble` | Bubble chart | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/bubble.gif) |
| `SugarCraft\Charts\Plot\Chart\BubblePoint` | Bubble chart point | | |
| `SugarCraft\Charts\Plot\Chart\WordCloud` | Weighted words placed by importance (`{word, weight}` shapes) | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/word-cloud.gif) |
| `SugarCraft\Charts\Plot\Chart\DotMatrix` | Dot matrix display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dot-matrix.gif) |
| `SugarCraft\Charts\Plot\Chart\Partition` | Partition chart | | |
| `SugarCraft\Charts\Plot\Chart\PartitionSegment` | Partition segment | | |

### Graph & network types

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `SugarCraft\Charts\Plot\Graph\Graph` | Generic two-axis chart: colors, axis labels and grid, legend, point highlighting | | |
| `SugarCraft\Charts\Plot\Canvas\Canvas` | Drawing canvas | | |

### btop-derived graph & process-row types

| Type | Description | Key Methods/Factories |
|------|-------------|----------------------|
| `SugarCraft\Charts\Plot\Braille\BrailleCanvas` | Dot canvas — now with an optional value→color ramp | `withGradient(stops, ?scale)`, `withValue()`, `withoutGradient()`, `gradient()`, `value()` |
| `SugarCraft\Charts\Plot\Braille\DualSampleGraph` | btop `Draw::Graph`: two adjacent samples quantized into one glyph; braille / block / block2 / tty families | `new(width, height, family, invert, noZero, maxValue, offset)`, `push()`, `withData()`, `withGradient()`, `withUnderlay()`, `underlay()`, `render()` |
| `SugarCraft\Charts\Plot\ProcRow\ProcRowComposer` | One btop process-list row: pid, name, cmd, threads, user, mem, 5×1 cpu graph on graph_bg, cpu% | `new(width)` (box inner width), `row(ProcRow, row, selected, selectMax, ?graph, followed)`, `withColumns()`, `withPalette()`, `withProcColors()`, `withProcGradient()`, `withFamily()` |
| `SugarCraft\Charts\Plot\ProcRow\ProcRow` | Process DTO (pid, name, cmd, threads, user, cpu, memPercent, ?memLabel) | `new(...)` |
| `SugarCraft\Charts\Plot\ProcRow\ProcColumns` | btop column widths | `btop(boxWidth, cpuGraphs)`, `new(prog, cmd, threads, user, cpuGraphs)`, `width()` |
| `SugarCraft\Charts\Plot\ProcRow\ProcRowPalette` | Theme slots + the `proc` / `proc_color` / `process` ramps | `btop()`, `new(...)`, `withRamps()`, `withSelected()`, `withFollowed()` |
| `SugarCraft\Charts\Plot\ProcRow\ProcGraphTracker` | Per-pid mini-graph lifecycle: a graph is created when a pid is first seen busy (cpu > 0), dropped after 10 consecutive samples below `IDLE_THRESHOLD` (0.1) | `new(width, family)`, `observe(pid, cpu)`, `retain(pids)`, `graph(pid)`, `sample(cpu)` |

#### Value redundancy (color-vision aids)

Color alone should never be the only channel carrying a reading. These
shipped toggles encode the same value redundantly as text, position, or
shape, so the panels stay readable in a color-blind terminal:

- `Chart::withShowValues()` — prints the numeric value on each bar.
- `Gauge::withPercentage()` — prints the fill ratio as a number beside
  the bar length.
- `Heatmap::withValues()` — writes each cell's value over the gradient
  fill. (`HeatMapChart` carries the low→high gradient but no value
  overlay; label it yourself when color is the only channel.)
- `Plot\Chart\Meter::withGradient($stops, positionWise: true)` — hue maps
  to fill *position*, so the meter reads identically by height alone.
- `Plot\DistanceFade` — selection distance is expressed as a dimming
  falloff, a shape cue independent of the palette.
- `Plot\Braille\DualSampleGraph::withGradient()` and
  `Plot\Braille\BrailleCanvas::withGradient()` — the color follows the
  sample value; the glyph geometry always carries it on its own.

Ported from [aristocratos/btop](https://github.com/aristocratos/btop) for
[candy-top](https://github.com/detain/sugarcraft/tree/master/candy-top);
every class is a standalone immutable value object, and the integer
color/quantization laws are byte-faithful to btop (several are pinned
against oracle fixtures generated from btop's own C++).

Run `php examples/dual-sample-graph.php` for all four graph families,
an inverted graph, the underlay mini-graph and position-mode meters.

#### Gradient101 + BrailleCanvas gradients

`Gradient101::expand($stops)` is the shared ramp: two stops are one
0..100 leg, three stops split at 50 (btop's start/mid/end), more stops
split evenly. `BrailleCanvas::withGradient($stops, ?Closure $scale = null)`
attaches such a ramp; afterwards every `setPoint()` / `setLine()` with a
`null` color paints the ramp color at the canvas' current value
(`withValue()`), while an explicit color still wins. `$scale` maps a raw
sample onto 0..1 (clamped) — the place for btop's
`(v + offset) * 100 / max_value` law. The ramp, scale and value survive
`setSize()`; `withoutGradient()` detaches it.

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Plot\Braille\BrailleCanvas;
use SugarCraft\Dashboard\Plot\Gradient101;

$stops = [Color::hex('#80d0a3'), Color::hex('#dcd179'), Color::hex('#d45454')]; // btop Default cpu
$ramp  = Gradient101::expand($stops);   // 101 Colors; $ramp[50] is #dcd179

$canvas = BrailleCanvas::new(16, 8)
    ->withGradient($stops, scale: static fn (int|float $v): float => $v / 100);
$x = 0;
foreach ([10, 35, 60, 90, 40, 20, 75, 100] as $v) {
    $h = (int) round($v / 100 * 7);
    $canvas = $canvas->withValue($v)->setLine($x, 7, $x, 7 - $h)->setLine($x + 1, 7, $x + 1, 7 - $h);
    $x += 2;
}
echo $canvas->render();
```

#### DualSampleGraph

btop's history graph. Each cell pairs the previous and current sample,
each quantized to a band 0..4 per graph row, and looks the pair up in
btop's 5×5 `graph_symbols` table — so braille packs two samples per cell,
and every `push()` scrolls the frame half a cell (a whole cell in `tty`).

- `new(int $width, int $height, string $family = FAMILY_BRAILLE, bool $invert = false, bool $noZero = false, int $maxValue = 0, int $offset = 0)` —
  families `FAMILY_BRAILLE` (`⣿`), `FAMILY_BLOCK` (quadrants; bands 1/2
  share a glyph), `FAMILY_BLOCK2` (2×3 sextants, btop PR #1783 — needs a font
  with Symbols for Legacy Computing; underlay `🬭`) and `FAMILY_TTY` (shades,
  one sample per cell). `DualSampleGraph::FAMILIES` lists all four.
- Values are percents 0..100 unless `$maxValue > 0`, which applies btop's
  `clamp((v + offset) * 100 / maxValue, 0, 100)` (a positive `$offset`
  alone implies `maxValue` 100). `$invert` draws top-down (btop's upload
  graph); `$noZero` keeps the bottom row at band ≥ 1 so idle still shows a
  floor line.
- `push(...$values)` appends, `withData(...$values)` replaces the
  history. History is retained up to the widest width seen (floor
  `HISTORY_CELLS` = 1024), so shrinking and growing back redraws old
  samples.
- `withGradient($stops)` colors through a `Gradient101` ramp: a one-row
  graph colors each cell by `max(prev, cur)`, taller graphs color each
  row by its vertical position (value redundancy aid — glyph height alone
  still carries the reading; see **Value redundancy** under Chart
  Components).
- `withUnderlay(Color $inactiveFg)` paints btop's `graph_bg` glyph
  (`⣀` / `▄` / `🬭` / `░` for the braille / block / block2 / tty families
  respectively, see `underlayGlyph()`) wherever a one-row graph is
  transparent; static `underlay($family, $cells, $inactiveFg)` returns the
  bare strip for callers that compose it themselves.
- `render(?ColorProfile)` returns `height` lines; it implements `Sizer`,
  so `setSize()` drops it into any layout.

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Plot\Braille\DualSampleGraph;

$stops = [Color::hex('#80d0a3'), Color::hex('#dcd179'), Color::hex('#d45454')];

echo DualSampleGraph::new(12, 3)
    ->withGradient($stops)
    ->withData(5, 12, 30, 55, 80, 95, 70, 45, 20, 10, 35, 60)
    ->render(), "\n";

// Upload-style: block glyphs, grows downward, raw bytes/s scaled to a 2 KiB ceiling.
echo DualSampleGraph::new(12, 2, DualSampleGraph::FAMILY_BLOCK, invert: true, maxValue: 2048)
    ->push(128, 512, 1024, 2048, 1500, 900)
    ->render(), "\n";

// A btop proc-list mini-graph: 5×1, never fully blank, on the grey underlay.
echo DualSampleGraph::new(5, 1, noZero: true)
    ->withUnderlay(Color::hex('#404040'))
    ->push(0, 40, 90)
    ->render(), "\n";
```

#### Meter position mode

`Meter::withGradient(array $stops, bool $positionWise = false)` attaches a
`Gradient101` ramp. With `positionWise: false` the analog body is colored
by the meter's value. With `positionWise: true` the meter renders btop's
one-row `Draw::Meter` bar instead: cell `i` (1-based) sits at
`y = round(i * 100 / width)`, is filled while `value >= y` and takes ramp
color `y` — so a 50% bar on green→red is green-to-yellow, never all
yellow — and the unfilled tail is painted in `meter_bg`.

- `withWidth()` honours widths down to 1 cell in position mode (a layout
  `setSize()` width wins when set).
- `withGlyph(string = '■')`, `withInvert(bool = true)` (leftmost cell takes
  the ramp's high end, e.g. a discharging battery),
  `withMeterBg(?Color)` (null = btop's `#404040`).
- Rendered bars are memoized process-wide per shape (stops, width, invert,
  glyph, meter_bg) × value 0..100, like btop's per-meter
  `std::array<string,101>` cache, bounded to 64 shapes / 4 MiB.
  `Meter::memoStats()` / `Meter::resetMemo()` expose and clear it;
  `Meter::cacheKey(...)` is the shape key.

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Plot\Chart\Meter;

$stops = [Color::hex('#80d0a3'), Color::hex('#dcd179'), Color::hex('#d45454')];

echo Meter::new(0.62)->withWidth(20)->withGradient($stops, positionWise: true)->render(), "\n";
echo Meter::new(0.30)->withWidth(20)->withGradient($stops, positionWise: true)
    ->withInvert()->withGlyph('▮')->withMeterBg(Color::hex('#202020'))->render(), "\n";
```

#### NetAutoScale + GradientStore

`NetAutoScale` is btop's network-graph ceiling, per direction: a speed
above the ceiling bumps a *fast* counter, one under a tenth of it (with
the ceiling above 10 KiB) bumps a *slow* counter, and only a counter
reaching 5 rescales — to `avg × 1.3` (grow) or `avg × 3` (shrink) of the
last 5 samples, floored at `NetAutoScale::FLOOR` (10 KiB/s). The first
`offer()` always rescales. `new(sync: true)` mirrors btop's `net_sync`
(one shared ceiling). `forceRescale(?$downHistory, ?$upHistory)` arms a
rescale on the next offer; the public `$rescaled` flag says whether the
last offer moved a ceiling.

`GradientStore` is the named-ramp registry a themed monitor reads per
cell. `fromStops()` takes btop-style flat keys (`<name>_start` /
`_mid` / `_end`; keys without `_start` are ignored), `withGradient()`
registers or replaces one (start-only fills all 101 entries), and
`at($name, $percent)` clamps the percent and throws
`\OutOfBoundsException` for an unknown name. Expanded ramps are memoized
process-wide (`MEMO_CAP` = 256).

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Foundation\{GradientStore, NetAutoScale};

$scale = NetAutoScale::new()->offer(50_000, 4_000);   // first offer rescales
// $scale->downloadMax() === 65000, $scale->uploadMax() === 10240 (floor)
for ($i = 0; $i < 5; $i++) {
    $scale = $scale->offer(200_000, 4_000);           // 5 sustained samples above → grow
}
// $scale->downloadMax() === 260000

$store = GradientStore::fromStops([
    'cpu_start' => Color::hex('#80d0a3'),
    'cpu_mid'   => Color::hex('#dcd179'),
    'cpu_end'   => Color::hex('#d45454'),
])->withGradient('proc', Color::hex('#cccccc'), end: Color::hex('#404040'));
echo $store->at('cpu', 73)->toHex();                  // #d99868
```

#### Process rows: ProcRowComposer, DistanceFade, ProcGraphTracker

`ProcRowComposer::new($width)` (the box's inner width) renders btop's normal-view process
row, exactly `width()` cells wide, with btop's own column sizing
(`ProcColumns::btop()`; pass `withColumns(ProcColumns::new(...))` for a
custom layout). The selected (`$row + 1 === $selected`) or `followed`
row is a bold highlight bar; every other row fades its text by distance
from the selection and colors cpu/name, mem and threads by value
(`withProcGradient()` / `withProcColors()` toggle btop's
`proc_gradient` / `proc_colors`). Control characters in name/cmd/user
become spaces. Colors come from `ProcRowPalette` (`btop()` is btop's
Default theme; `withRamps()` accepts ramps from a `GradientStore`).

`DistanceFade` exposes the underlying law as static helpers — including
btop's deliberate off-by-one (`$selected` is 1-based, `$row` 0-based).
`ProcGraphTracker` owns the per-pid 5×1 `DualSampleGraph`s: `observe()`
once per pid per fresh collection, `retain($livePids)` to sweep dead
pids; `sample()` lifts any cpu in [0.1, 5) to 5 so a barely-busy
process still shows.

```php
use SugarCraft\Dashboard\Plot\ProcRow\{ProcGraphTracker, ProcRow, ProcRowComposer};

$composer = ProcRowComposer::new(78);   // inner width of an 80-column proc box
$tracker  = ProcGraphTracker::new();
$procs = [
    ProcRow::new(1234, 'php', 'php bin/candy-top', threads: 3, user: 'joe', cpu: 42.5, memPercent: 3.2),
    ProcRow::new(888, 'mysqld', '/usr/sbin/mysqld', threads: 38, user: 'mysql', cpu: 7.1, memPercent: 11.0),
];
foreach ([10.0, 30.0, 42.5] as $cpu) {   // three collection ticks
    $tracker = $tracker->observe(1234, $cpu)->observe(888, 7.1);
}
foreach ($procs as $row => $p) {
    echo $composer->row($p, $row, selected: 1, selectMax: count($procs), graph: $tracker->graph($p->pid)), "\n";
}
```

---

## Components Namespace

> **Keyboard, focus, mouse and resize contract.** No class under
> `Components\` reads input itself: nothing in `src/Components/` consumes key,
> mouse, or resize events. Interactive widgets are pure renderers whose entire
> input vocabulary is their state setters (`withValue()`, `withActiveIndex()`,
> `withSelected()`, …), and focus-emphasis is host-driven the same way — a
> focused `Input` gets its highlight through the border color passed to it,
> not through an internal focus bit.
>
> What the lib provides is the machinery the host wires together:
> `Keys\KeyMap::handle(Key)` dispatches a decoded key to its bound `KeyAction`
> closures (`on()` / `onAny()` / `off()`; `Keys\KeyIdentifier` mints the
> standard binding ids `quit()`, `help()`, `refresh()`, `focusNext()`,
> `focusPrev()`); `Layout\FocusManager` holds the ordered set of focusable ids,
> delegating wrap-around Tab/Shift-Tab traversal to sugar-focus's `FocusRing`
> and adding a per-id focused-history flag with durable save/restore; and
> `Layout\Screen::setup()` / `teardown()` emit the session preamble and trailer
> — alternate screen, hidden cursor, and mouse tracking (`Ansi::mouseAllOn()`)
> when enabled. Resize arrives as sugar-core's `WindowSizeMsg`. Legacy plugins
> see none of this traffic — only the tick and the dimensions, per "What a
> plugin can react to" under Plugin Namespace.
>
> `examples/dashboard-live.php` is the worked end-to-end wiring: `q`/`Ctrl-C`
> quit, `Tab`/`Shift+Tab` and the arrows rotate panel focus through a
> `FocusManager`, and each panel renders into its `Boxer` layout cell. It is
> the one example that needs a real terminal: piped, it names the PTY
> requirement on stderr and exits without rendering — every other example
> renders a pipe-safe one-shot frame (the golden harness asserts those bytes).

### Components\GridTable (Data Grid)

The flagship interactive table — a full-featured data grid with sort, filter,
pagination, and column freezing (tealeaves/teagrid law, adapted to PHP with
wither-style immutable setters). The assembly entry point is `GridTable`
itself; everything else in the directory is its value part.

| Type | Description | Key Methods/Factories |
|------|-------------|----------------------|
| `GridTable` | The grid: columns + rows + interactive state, renderable via the `Item` contract | `new(columns, rows)`, `withColumns()`, `withRows()`, `setSize()`, `sort()`, `sortState()`, `filter()`, `filterText()`, `pagination()`, `page()`, `freezeColumns()`, `scrollTo()`, `render()` |
| `Column` / `Row` / `Cell` | Grid geometry value parts — column definition (title, width, format), row, and formatted cell | `Cell` carries `value()`/`format()` |
| `Header` / `Footer` | Column header and summary footer renderers | `Footer` summarises configured columns |
| `Sort` / `SortState` / `SortDirection` | Sort engine and its immutable state: active column, direction, `toggleDirection()` | `isSorted()`, `column()`, `direction()` |
| `Filter` | Text/condition filtering across columns | `filters()`, `hasFilter()`, `isActive()`, `withFilter()`, `withoutFilter()`, `clear()` |
| `Pagination` | Page windowing with clamping | `withPage()`, `clampPage()`, `totalPages()`, `offset()` |
| `Overflow` / `OverflowMode` | Per-cell overflow policy (clip/ellipsis/wrap family) | mode enum + helper |
| `Scrolling` | Vertical/horizontal scroll state feeding `scrollTo()` | |
| `BorderChars` / `BorderConfig` / `BorderRegion` | Border character sets and per-region border configuration | |
| `Calc` | Column-width arithmetic shared by sort/filter/pagination passes | |

### Components\Form (Form & Input)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Input` | Text input field | `new(?string)`, `labeled()`, `password()`, `withValue()`, `withPlaceholder()`, `withLabel()`, `withError()`, `withBorderColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/input.gif) |
| `Textarea` | Multi-line text area | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/textarea.gif) |
| `Checkbox` | Checkbox group with single/multi-select | `new(options)`, `withSelectedIndex()`, `withOptionChecked()`, `withMultiSelect()`, `withCheckedColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/checkbox.gif) |
| `Toggle` | Toggle switch | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/toggle.gif) |
| `SwitchComponent` | Switch component | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/switch-component.gif) |
| `Slider` | Slider control | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/slider.gif) |
| `Editor` | Text editor | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/editor.gif) |
| `CommandPalette` | Command palette | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/command-palette.gif) |
| `Cursor` | Terminal cursor | | |
| `Rating` | Star rating display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/rating.gif) |
| `CursorState` | Cursor blinking states. | | |
| `PaletteContainsMatcher` | Plain case-insensitive CONTAINS ranker — the dashboard palette's documented filter semantics (P3-12 Leg-2), expressed as the canonical {@see FuzzyMatcher} contract so {@see \SugarCraft\QuickPick\QuickPick} can drive the candidate walk. | | |
| `PaletteItem` | Bridges one dashboard palette command onto the sugar-quickpick item contract: {@see value()} carries the matchable label, {@see number()} the 1-based corpus ordinal, and {@see command()} the full command array so the palette can hand its caller back exactly what {@see CommandPalette::withCommands()} was given. | | |

### Components\Select (Choice Inputs)

The choice-input family; `Option`, `OverlayPosition` and `AutoPositionHelper`
in the same namespace are its value parts.

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Radio` | Radio button | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/radio.gif) |
| `Select` | Dropdown select component | `new(options)`, `withSelectedIndex()`, `withOptions()`, `withSelectedColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/select.gif) |
| `ComboBox` | Combo box | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/combo-box.gif) |
| `Dropdown` | Dropdown menu | | |
| `DatePicker` | Date picker | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/date-picker.gif) |
| `ColorPicker` | Color picker | | |
| `AutoPositionHelper` | Determines optimal overlay position based on available space. Mirrors teafields position.go auto-positioning logic. | | |
| `Option` | Represents a single option in a select dropdown. | | |
| `OverlayPosition` | Positioning options for overlay components like dropdowns, tooltips, and modals. | | |

---

### Components\Feedback (Non-Modal Feedback)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `InlineAlert` | Inline non-modal alert (info, warning, error, success). Renamed from `Alert` (sugar-dashboard-040, 2026-12-23) so one name carries one concept: this package spoke `Alert` for three types — this inline sibling, `Components\Modal\Alert` below (the bordered overlay variant the `alert` demo/GIF renders) and the sugar-toast `Alert` queue DTO the `Toast` engine composes. The old name stays loadable as a dated `@deprecated` `class_alias` (identity-pinned by `tests/Components/Feedback/AlertAliasTest.php`). Severity is the shared `Toast\Level` VO: the string consts map through it and the level door takes either | `new(string)`, `info()`, `warning()`, `error()`, `success()`, `level()`, `withMessage()`, `withTitle()`, `withLevel(Level|string)`, `withBorderColor()` | |
| `LoadingText` | Animated loading text | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/loading-text.gif) |
| `Skeleton` | Loading skeleton | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/skeleton.gif) |
| `Spinner` | Loading spinner | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/spinner.gif) |
| `EmptyState` | Empty state placeholder | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/empty-state.gif) |

### Components\Toast (Transient Feedback)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Toast` | Toast message | `new()`, `info()`, `success()`, `warning()`, `error()`, `fromNotification()`, `fromQueue()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/toast.gif) |
| `NotificationQueue` | Dual-ring queue: active `items` + `history`, sized per instance by the constructor (`maxItems = 20`, `maxHistory = 50` defaults, each clamped to at least 1) | `new()`, `push()`, `dismiss()`, `current()`, `recent()`, `all()`, `history()`, `count()`, `historyCount()` | |
| `Level` | Library-wide severity VO: `Info`, `Warning`, `Error`, `Success` — the shared enum every toast/feedback/modal severity door coerces through, owning the palette table | `fromString()`, `coerce()`, `toToastType()`, `fromToastType()`, `palette()`, `icon()`, `isError()`, `isHighlighted()` | |
| `Notification` | Toast notification DTO: `message`, `level`, `title` | `info()`, `warning()`, `error()`, `success()` | |
| `Tooltip` | Tooltip popup | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/tooltip.gif) |
| `Hint` | Hint/caption text line — muted/italic/severity presets, optional icon prefix, wraps long text within the allocated width | `new(string)`, `muted()`, `italic()`, `info()`, `success()`, `warning()`, `danger()`, `withText()`, `withColor()`, `withStyle()`, `withIcon()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/hint.gif) |
| `NoticePosition` | Screen-position enum for toast notifications: the four corners, edge centres, `Center` and `Anchor` — resolves to vertical/horizontal alignment and maps to the sugar-toast `Position` vocabulary | `vertical()`, `horizontal()`, `isCorner()`, `isCenter()`, `isAnchor()`, `toToastPosition()` | |

### Components\Modal (Modal Dialogs)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Modal` | Modal dialog overlay | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/modal.gif) |
| `Alert` | Modal alert / message box — severity presets ride the shared `Toast\Level` VO (factories carry their level; the triple and icon come off its palette), optional title, left border accent and icon prefix (bubbletea/lipgloss lineage). **This** is the variant the `alert` demo renders; the inline non-modal sibling is `Components\Feedback\InlineAlert` above (and neither is the sugar-toast `Alert` DTO `Toast` composes) | `new(string)`, `info()`, `warning()`, `error()`, `success()`, `level()`, `withMessage()`, `withTitle()`, `withLevel(Level|string)`, `withBorderColor()`, `withBackgroundColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/alert.gif) |
| `ConfirmModal` | Confirmation dialog — ok/cancel phrasing by default, `yesNo()` for Y/N, `danger()` for the destructive styling | `new(string)`, `ok()`, `yesNo()`, `danger()` | |
| `ListModal` | Modal list of strings with optional per-item edit/delete callbacks — empty lists paint the `Feedback\EmptyState`, a clipped window announces hidden rows (`▲ +N` / `▼ +N` + `n/m` count) and width-clipped rows end in an ellipsis; hint labels are host-supplied (no key binding is advertised that the component cannot enforce) | `new(array $items, ?string $title)`, `withSelectedIndex()`, `withOnEdit()`, `withOnDelete()`, `withEditHint()`, `withDeleteHint()` | |
| `MultiselectModal` | Modal multi-select over an options list | `new(array $options, ?string $title)`, `withSelectedIndices()` | |
| `ProgressModal` | Modal progress readout (current/total with optional label) | `new(int $current, int $total, ?string $label)` | |
| `Notification` | Alert card for modal overlays — styled severity message with optional icon (not the `Components\Toast` DTO above, which is the queue payload) | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/notification.gif) |
| `Drawer` | Drawer panel | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/drawer.gif) |
| `Wizard` | Multi-step wizard | | |
| `WizardStep` | Wizard step | | |
| `Popover` | Popover content | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/popover.gif) |
| `Msg\AnsweredDeleteMsg` | Represents a delete action on an item (used by ListModal, MultiselectModal). | | |
| `Msg\AnsweredEditMsg` | Represents an edit action on an item (used by ListModal, MultiselectModal). | | |
| `Msg\AnsweredNoMsg` | Represents a negative answer (No / Cancel). | | |
| `Msg\AnsweredYesMsg` | Represents an affirmative answer (OK / Yes / Confirm). | | |
| `Msg\ClosedMsg` | Represents the modal being closed (cancelled). | | |
| `Msg\Msg` | Base class for modal message types (TEA-style). | | |

> **Modal message protocol.** `Components\Modal\Msg\` defines the TEA-style answer types a modal interaction produces: `AnsweredYesMsg`, `AnsweredNoMsg`, `AnsweredEditMsg`, `AnsweredDeleteMsg` and `ClosedMsg`, each a `final readonly` class extending a shared abstract readonly `Msg` base so a host can pattern-match the whole family in one `match` arm. The bundled dialogs are renderable `Item`s — turning key presses into these messages is the host program's seam; the library ships the vocabulary, not the dispatcher.

---

### Components\Nav (Navigation)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Breadcrumb` | Breadcrumb navigation | `new(items)`, `fromPath()`, `withItems()`, `withSeparator()`, `withActiveIndex()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/breadcrumb.gif) |
| `Pagination` | Pagination controls | | |
| `PaginationSimple` | Simple pagination | | |
| `Stepper` | Step progress indicator | | |
| `Navbar` | Navigation bar | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/navbar.gif) |
| `Menu` | Menu component | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/menu.gif) |
| `Ladder` | Ladder diagram | | |
| `Sequence` | Sequence diagram | | |
| `Scrollbar` | Custom scrollbar | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/scrollbar.gif) |
| `SequenceMessage` | A message sent between participants in a sequence diagram. | | |
| `SequenceParticipant` | A participant (object/actor) in a sequence diagram. | | |

### Components\Tabs (Tabbed Views)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Tabs` | Tabbed interface | `new(tabs)`, `withSelectedIndex()`, `withActiveColor()`, `withTabs()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/tabs.gif) |
| `TabsVertical` | Vertical tab navigation | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/tabs-vertical.gif) |
| `TabPane` | Pane container for tab content — renders content within a tab-pane context with optional border styling | `new(Item)`, `withBorderColor()`, `withBorderChar()`, `withPadded()` | |

### Components\StatusBar (Status Bar)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `StatusBar` | Status bar with left/center/right zones | `new()`, `withLeft()`, `withCenter()`, `withRight()`, `withSegments()`, `withForeground()`, `withBackground()`, `withBorders()` | |
| `StatusIndicator` | Status indicator dot | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/status-indicator.gif) |
| `MenuItem` | A menu item for use in status bar menus. | | |

---

### Components\Card (Card & Content Components)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Card` | Card container component | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/card.gif) |
| `Header` | Page header | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/header.gif) |
| `Footer` | Page footer | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/footer.gif) |
| `Cover` | Cover layout | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/cover.gif) |
| `Jumbotron` | Jumbotron hero section | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/jumbotron.gif) |
| `CTA` | Call-to-action component | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/cta.gif) |
| `Profile` | User profile card | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/profile.gif) |
| `Testimonial` | Testimonial quote | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/testimonial.gif) |
| `Pricing` | Pricing table | | |
| `Features` | Feature grid | | |
| `Accordion` | Accordion/collapsible | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/accordion.gif) |
| `Comment` | Comment component | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/comment.gif) |
| `ActivityFeed` | Activity feed | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/activity-feed.gif) |
| `Leaderboard` | Leaderboard display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/leaderboard.gif) |
| `BoxDrawing` | Unicode box-drawing frame generator | `new(?string)`, `titled(string)`, `double()`, `rounded()`, `bold()`, `withStyle()`, `withBorderColor()`, `withBackgroundColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/box-drawing.gif) |
| `BorderText` | Text with ASCII-art border characters | `new(Item|string)`, `withBorders(Item|string)`, `withBorderColor()`, `withTextColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/border-text.gif) |
| `Divider` | Horizontal or vertical divider line | `new(?string)`, `h(?string)`, `v(?string)`, `withStyle()`, `withLabel()`, `withColor()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/divider.gif) |
| `Bullet` | Bullet chart | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/bullet.gif) |
| `MetricsGrid` | Grid of metric displays | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/metrics-grid.gif) |
| `Label` | Form label | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/label.gif) |
| `Chip` | Chip/tag component | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/chip.gif) |
| `ChipGroup` | Group of chips | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/chip-group.gif) |
| `Badge` | Badge/tag component | `new(string)`, `success()`, `warning()`, `error()`, `info()`, `withStyle()`, `withSize()`, `withIcon()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/badge.gif) |
| `BadgeGroup` | Group of badges | | |
| `Stat` | Single stat display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/stat.gif) |
| `Stats` | Statistics display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/stats.gif) |
| `Metric` | Metric display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/metric.gif) |
| `Text` | Word-wrapped text content | `new(string)`, `withMaxWidth()`, `withTrim()`, `withHorizontalAlign()` | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/text.gif) |
| `Paragraph` | Paragraph text | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/paragraph.gif) |
| `Code` | Code block with syntax highlighting | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/code.gif) |
| `Kbd` | Keyboard key display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/kbd.gif) |
| `Markdown` | Markdown rendering | | |
| `Highlight` | Syntax highlighted code | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/highlight.gif) |
| `Diff` | Diff view | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/diff.gif) |
| `ActivityEvent` | An event in an activity feed. | | |
| `DefinitionList` | A definition list: aligned `label : value` rows with a placeholder for missing values. | | |
| `MetricCard` | A metric card for the metrics grid. | | |
| `MetricTrend` | Trend direction for metrics. | | |
| `Tag` | A tag / chip component for displaying labels and metadata. | | |
| `Transformer` | Text case transformation component. | | |

### Components\Media (Media Components)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Image` | Image display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/image.gif) |
| `Picture` | Picture frame | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/picture.gif) |
| `Avatar` | User avatar | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/avatar.gif) |
| `AvatarGroup` | Group of avatars | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/avatar-group.gif) |
| `Icon` | Icon display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/icon.gif) |
| `QRCode` | QR code | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/qr-code.gif) |
| `Barcode` | Barcode | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/barcode.gif) |
| `Video` | Video player | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/video.gif) |
| `Audio` | Audio player | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/audio.gif) |
| `FigletText` | ASCII art text (FIGlet style) | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/figlet-text.gif) |
| `ASCIIBanner` | ASCII banner text | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/ascii-banner.gif) |
| `Emoji` | Emoji display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/emoji.gif) |
| `Marquee` | Scrolling marquee text | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/marquee.gif) |
| `Shadow` | Drop shadow effect wrapping any Item | `new(Item)`, `withStyle()`, `withColor()`, `withOffset()`, `withHeavy()`, `withNoShadow()` | |
| `Pictogram` | Pictogram display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/pictogram.gif) |
| `ControlsStyle` | Video player controls display mode. | | |
| `WaveformStyle` | Waveform visualization style. | | |

### Components\Calendar (Calendar & Date Components)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Calendar` | Calendar view | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/calendar.gif) |
| `ListComponent` | List renderer | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/list-component.gif) |
| `HeatmapCalendar` | GitHub-style calendar heatmap | `new(data)`, `sample()`, `withLowColor()`, `withHighColor()`, `withEmptyChar()` | |

### Components\System (System/Console Components)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Console` | Terminal console | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/console.gif) |
| `Terminal` | Terminal emulator | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/terminal.gif) |
| `Log` | Log entry | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/log.gif) |
| `LogViewer` | Log file viewer | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/log-viewer.gif) |
| `HexDump` | Hex dump viewer | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/hex-dump.gif) |
| `Clock` | Digital clock | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/clock.gif) |
| `Timer` | Countdown timer | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/timer.gif) |
| `Stopwatch` | Stopwatch | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/stopwatch.gif) |
| `NProgress` | npm-style progress bar | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/nprogress.gif) |
| `ProgressBar` | Progress bar | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/progress-bar.gif) |
| `ProgressList` | List of progress items | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/progress-list.gif) |
| `ConsoleEntry` | Declared in `src/Components/System/ConsoleEntry.php`. | | |
| `ConsoleStream` | Declared in `src/Components/System/ConsoleStream.php`. | | |
| `LogEntry` | A log entry with timestamp, level, and message. | | |
| `LogLevel` | Log entry severity levels. | | |
| `PromptStyle` | Terminal prompt styles. | | |

---

### Components\Tree (Tree Structure Components)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `Tree` | Tree structure | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/tree.gif) |
| `TreeNode` | Tree node | | |
| `StateMachine` | UML-style state machine diagram | `new()`, `addState()`, `addTransition()`, `addGuard()`, `withInitialState()` | |
| `StateNode` | Node in a state machine (id/label/isInitial/isFinal/entryActions/exitActions) | | |
| `StateTransition` | Transition between states (from/to/label/trigger/action/guard/type) | | |
| `TransitionType` | Enum: `Normal`, `Guard`, `Internal` | | |
| `Sankey` | Sankey diagram for flow visualization | `new()`, `addNode()`, `addFlow()`, `withHorizontal()`, `withShowLabels()` | |
| `SankeyNode` | Node in Sankey diagram: `id`, `label`, `value`, `color` | | |
| `SankeyFlow` | Flow connection: `source`, `target`, `value`, `color` | | |
| `Sunburst` | Nested-ring hierarchy of a weighted tree | | |
| `Treemap` | Space-filling nested rectangles for a weighted tree | | |
| `TreemapLeaf` | Leaf node in treemap | | |
| `TreeViz` | Branching tree drawing over a `TreeProvider` model | | |
| `Network` | Network diagram | | |
| `NetworkNode` | Node in network | | |
| `NetworkShape` | `Circle`, `Square`, `Diamond`, `Hexagon`, `Star` | | |
| `MindMap` | Radial mind-map rendering of a branch model | | |
| `OrgChart` | Organization chart | | |
| `ClassDiagram` | UML class diagram | | |
| `Flowchart` | Flowchart diagram | | |
| `FlowchartNode` | Node in flowchart | | |
| `FlowchartNodeType` | `Process`, `Decision`, `StartEnd`, `InputOutput`, `Connector`, `Data` | | |
| `Dendrogram` | Dendrogram/tree diagram | | |
| `DendrogramNode` | Node in dendrogram | | |
| `Gantt` | Gantt chart | | |
| `PERT` | PERT chart | | |
| `Timeline` | Timeline display | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/timeline.gif) |
| `TimelineViz` | Chronological event track with grouped milestones | | |
| `TimelineNode` | Node in timeline | | |
| `ArrayTreeProvider` | Basic tree data provider implementation. | | |
| `BranchPattern` | Branch line patterns. | | |
| `BranchStyle` | Style options for tree branches. | | |
| `ClassMember` | UML class member (attribute or method). | | |
| `ClassRelation` | A relationship between classes. | | |
| `ConnectionStyle` | Connection line styles for mind map branches. | | |
| `DrilldownTree` | A drill-down tree view component. | | |
| `EdgeStyle` | Declared in `src/Components/Tree/EdgeStyle.php`. | | |
| `GanttTask` | A Gantt chart task with start time and duration. | | |
| `MindMapDirection` | Layout direction for mind map branches. | | |
| `MindMapNode` | A mind map node with optional children. | | |
| `OrgChartNode` | An organizational chart node with optional reports. | | |
| `OrgChartStyle` | Organizational chart layout style. | | |
| `PertStatus` | Status of a PERT task. | | |
| `PertTask` | A task node in a PERT chart. | | |
| `SunburstSegment` | A segment in a Sunburst chart. | | |
| `TimeScale` | Gantt chart time scale. | | |
| `TimelineEvent` | An event in a timeline. | | |
| `TreeProvider` | Interface for tree data providers. | | |
| `TreeVizNode` | A node in a tree visualization. | | |
| `UMLClass` | A UML class in a class diagram. | | |
| `Visibility` | Visibility modifier for class members. | | |

### Components\Table (Table Components)

| Type | Description | Key Methods/Factories | GIF |
|------|-------------|----------------------|-----|
| `TableChart` | Table-based chart | | |
| `TableBordered` | Bordered table | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/table-bordered.gif) |
| `TableZebra` | Zebra-striped table | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/table-zebra.gif) |

---

## Keys Namespace (Key Registry)

| Type | Description | Key Properties |
|------|-------------|----------------|
| `Key` | Keyboard key combination; `withCtrl()` / `withAlt()` / `withShift()` return modified copies; `matches()` tests an incoming key | `toString()` |
| `KeyAction` | Action triggered by a key combination | `execute()` |
| `KeyMap` | Keyboard shortcut handler (renderable, implements `SizedItem`) | `on()`, `onAny()`, `off()` |
| `Category` | String-backed enum of key-binding categories | `label()` |
| `KeyIdentifier` | Unique identifier for a key binding, built from a string via `of()` | `of()`, `quit()`, `help()`, `refresh()`, `focusNext()`, `focusPrev()` |
| `KeyMeta` | Metadata for a key binding (display string, full description) | `display()`, `fullDescription()` |
| `KeyRegistry` | Static central registry for key bindings (teautils KeyRegistry pattern) | `register()`, `get()`, `byCategory()`, `categories()`, `match()`, `reset()` |

## State Namespace (State Management)

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Persistence` | Atomic JSON state save/load (final; delegates to sugar-core `AtomicJsonFile`) | `save(path, data)`, `load(path): ?array` |

> **Privacy:** state and cache writes publish private files — both `Persistence` and
> `WeatherModule` use `AtomicJsonFile::withPermissions(0600)`, and directories they
> create are derived to `0700`. The weather cache at `~/.cache/sugar-dashboard/weather.json`
> holds your location data (the `WeatherModule`'s configured location, or the
> IP-derived city when it runs in `auto` mode — the live example reads the
> `WEATHER_LOCATION` environment variable) and is never world-readable. An `AtomicJsonFile` write also leaves a contentless
> `.<basename>.lock` sidecar (mode 0600) beside the file: it is the cross-process
> write lock and is deliberately **never deleted** — removing it re-opens the race
> it exists to close.

> **Note:** `TransitionType`, `StateNode`, and `StateTransition` moved to `Components\Tree\` namespace (PSR-4 one-class-per-file); their `State\` backward-compatibility `class_alias` re-exports were removed in the 2.0 legacy-surface cleanup — import them from `Components\Tree\`. `StateMachine` lives only in `Components\Tree\` — there is no `State\StateMachine` re-export, and no `State\State` type exists; the state-machine diagram component is documented under the Tree section.

## Position Namespace (ANSI-Aware Geometry)

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Center` | Geometry helper computing centered coordinates inside a container (see note below for the renderable `Layout\Center`) | | ![](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/center.gif) |
| `Overlay` | Auto-positioning helper for overlays — computes the optimal position relative to an anchor, choosing above or below based on available space, clamped to container bounds | `calculate(int $overlayWidth, int $overlayHeight, int $anchorX, int $anchorY, int $containerWidth, int $containerHeight): array`, `fitsBelow()`, `fitsAbove()` | |

> Note: `Position\Center` is the geometry helper (computes centered
> coordinates); `Layout\Center` is a separate renderable wrapper that centres
> an item in the `Layout` namespace. Both are live classes — distinct
> responsibilities, same word.

## Output Namespace (Extracted Helpers)

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Truncate` | String truncation with ANSI awareness |
| `RenderBar` | Bar rendering helper — color follows the process-wide `ColorMode` capability (`?ColorProfile` parameter; `NO_COLOR` strips every escape) |
| `WrapCells` | Cell-aware text wrapping |

## Module Namespace (Module Interface)

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Module` | MVC-style Model–Update–View interface aligned with `Core\Model`: `init(): ?Closure`, `update(Msg): array{0:Module,1:?Cmd}`, `view(): string|View`, `subscriptions(): ?Subscriptions`, plus `name(): string`, `minSize(): array{0:int,1:int}` |
| `BaseModule` | Abstract helper — `withState(array): static` for immutable state, default `update()` returns `[self,null]` |
| `LegacyModule` | Array-state module adapter; the `Module` contract supersedes it (see the accessor-deprecation section for the family roster) |
| `LegacyModuleAdapter` | `@internal` wrapper that adapts `LegacyModule` to the `Module` contract |
| `ModuleConfig` | Module configuration |
| `ImagePlacer` | Optional interface for image placements |
| `ImagePlacement` | Image placement data |
| `TickEpoch` | Focus-regain epoch counter |
| `BoundedCommand` | One bounded child-process run: argv array (no shell interpolation), wall-clock deadline (default 5s), 1 MiB output ceiling, and a guaranteed TERM→KILL reap. The pump and the ladder are sugar-async's `ChildRun`. A Model update or tick must use `runAsync()`, which runs the child on the loop and settles on a promise; `run()` blocks the caller until the deadline and is for code outside the loop. `SETTLE_CEILING_SECONDS` is how long a started run can take to settle, and bounds how long a module may treat a command as in flight | `runAsync(LoopInterface $loop, array $argv, float $timeoutSeconds, int $maxOutputBytes): PromiseInterface` · `run(array $argv, float $timeoutSeconds, int $maxOutputBytes): array` |
| `ProcAvailability` | Probe-once availability of Linux `/proc` pseudo-files — probe once, degrade quietly, show a visible 'n/a' sentinel on hosts without `/proc` instead of failing | `has(string $path): bool` |
| `RunLaunch` | When one run's child was actually launched, as opposed to when its tick asked for it. A host may hold a Cmd for a while before running it, and the settle ceiling a module latches against must count from the launch, or a run that queued for longer than the ceiling is treated as stale while its child is alive. | |

## Registry Namespace (Module Registry)

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Registry` | Instance store for module constructors — the host owns one and passes it around; `register`/`get`/`has`/`list`/`reset` are instance methods, so two registries never share a namespace (the old class-level statics made `reset()` a global mutation with order-dependent callers). Auto-wraps `LegacyModule` via `LegacyModuleAdapter` |
| `Constructor` | Type alias for module constructors. | |

## Plugin Namespace (Plugin System)

| Type | Description | Key Methods |
|------|-------------|-------------|
| `Request` | Plugin request DTO |
| `Response` | Plugin response DTO |
| `PluginSdk` | Plugin runner loop |
| `ExternalModule` | Spawns a plugin binary as a `LegacyModule`; the host registers it through `Registry` which wraps it in `LegacyModuleAdapter` to meet the `Module` contract |
| `Discovery` | Plugin discovery from filesystem |
| `Verb` | The plugin wire vocabulary (sugar-dashboard-103). | |
| `Wire` | Shared doctrine of the plugin wire: the printable-preview budget and the minSize validation/clamp ladder (sugar-dashboard-199 dedup). | |

> **Plugin lifecycle (what a plugin author owes).** `ExternalModule` spawns the
> binary with `proc_open` and speaks line-delimited JSON over stdin/stdout. Each
> reply must arrive within 5 s on the same line it was requested on, one line at
> a time, capped at 1 MiB per line — a plugin that answers late, answers twice,
> or floods is disabled for the session rather than silently retried. Teardown is
> bounded: closing the three pipes gives a well-behaved plugin its graceful EOF
> exit, a 2 s polite poll follows, then the shared TERM → grace-poll → KILL →
> reap ladder (sugar-core `BoundedShutdown`) runs, so a wedged plugin binary can
> never outlive the dashboard that started it — the ladder kills the direct
> child; grandchildren it spawns (say, from a shell wrapper) outlive it, so
> authors needing tree-killing wrap the command themselves. Plugin children get
> a small explicit environment allow-list (an internal
> allow-list of `PATH`, `HOME`, `USER`, `LANG`, `TERM`, `COLORTERM`,
> built by a private `ExternalModule` helper — internal behavior, not public API); the dashboard's
> own secrets are never handed to third-party binaries by inheritance. Any
> plugin-supplied text reaching terminal chrome (names, error lines) passes
> through an internal
> sanitizer (private `ExternalModule` helper, not public API) that strips control bytes, CR reflow, and zone
> sentinels and clips over-length labels. The same bounded-teardown story
> covers `GenericModule` and `SystemModule` command runs (5 s deadline, 1 MiB
> output cap via `BoundedCommand`, with the same direct-children-only reap), and
> the weather fetch, which runs off the update door: on a host with `pcntl`
> it forks a `ForkedTask` child under a 15 s parent deadline, and the
> child's HTTP client is capped by `WttrInClient`'s 5 s stream timeout. A
> host without `pcntl` falls back to an in-process fetch that blocks the
> frame for up to that 5 s timeout.
>
> **What a plugin can react to.** A legacy plugin panel is non-interactive by
> construction: `LegacyModuleAdapter::update()` forwards exactly two message
> kinds into the round-trip — `Msg\AdapterTickMsg` (the scheduled refresh tick)
> and `Core\Msg\WindowSizeMsg` (a resize). Every other routed message, keys
> above all, is dropped at the wrapper: each keystroke used to trigger a
> synchronous write+read against the plugin child, blocking the frame until the
> answer arrived. The plugin's `view($state, $w, $h)` therefore receives the
> dimensions from the last `WindowSizeMsg`, starting at 80×24 until the host
> forwards a real size, and its refresh cadence is the `interval` the plugin
> advertises from `init()` metadata (default 30 s, floored at 1 s) re-armed as
> the `plugin-refresh` tick subscription — not the host's own tick rate. A
> panel that needs keyboard input is a host component, not a plugin.
>
> **Motion & reduced motion.** The library owns no clock and no event loop:
> every render is a synchronous, pure snapshot, and all apparent motion is
> frame-driven by the host. The moving surfaces are exactly three —
> `Components\Feedback\Spinner`, whose `render()` picks its animation frame
> from wall time against the `withInterval()` speed it was given,
> `Components\Media\Marquee`, whose `render($frame)` scrolls text by a frame
> offset the host advances in cells (`nextFrame()`, `withSpeed()` cells per
> frame under the sugar-dashboard-117 cell law, optional `withFadeEdges()`;
> `withDirection()` is stored but inert — no shipped door consumes it), and
> `Components\StatusBar\StatusIndicator`, whose `render($now)` alternates the
> dot between the configured color and its 50%-toward-black blend on a 500 ms
> half-cycle from the timestamp the host supplies (a bare `render()` is the
> still, bright frame). Everything else that looks
> alive is presentation only: `Components\System\Timer` displays whatever
> `withElapsedSeconds()` the host feeds it, the tree's `StateTransition` carries an
> expanded/collapsed state rather than an animation, and the plot canvases
> (`DotMatrix`, `BrailleCanvas`, `DualSampleGraph`) render their input
> statically. Because the host supplies every frame, a reduced-motion
> presentation is always reachable from the outside — render a fixed frame
> (`Spinner::frameAt(0)`, or a constant `$frame` for `Marquee`) and hold the
> redraw cadence still. There is deliberately no `REDUCE_MOTION`/
> `prefers-reduced-motion` runtime knob inside the library; honoring such a
> signal is a host-policy decision (the candy-top app owns that precedent),
> and the frames above stay valid no matter which way that ruling lands.
>
> **Color environment.** Every color emission funnels through
> `Foundation\ColorMode` — the library's one capability authority (finding
> M-7 is about renderers never calling `ColorProfile::detect()` on their
> own, not about the two chains agreeing): the chain checks
> `CLICOLOR_FORCE`/`FORCE_COLOR` (truthy beats every off-switch), then
> `TERM=dumb` → plain text, then `NO_COLOR` present-and-non-empty → color
> off with decoration kept, then `CLICOLOR=0` → the same, and everything
> else lands on the TrueColor floor. It diverges from what
> `ColorProfile::detect()` would answer in the documented places, each
> pinned by `tests/Foundation/ColorModeDetectDivergenceTest.php`. Since
> P1-10a `detect()` answers through sugar-colorprofile's chain when that
> package is installed, so `NO_COLOR=0` and the force-over-`NO_COLOR` order
> now agree with this funnel. What still differs: a forced level is
> TrueColor here, while detect answers the chain's level (`FORCE_COLOR=1` is
> its Ansi floor); the chain funnels without negotiating sub-tiers, so
> `TERM=xterm-256color` answers TrueColor here versus detect's `Ansi256`
> (detect additionally consults `COLORTERM`, `TERM_PROGRAM` and CI hosts,
> and refuses color on a non-tty stdout — a pipe keeps byte-identical
> output here, and embedding hosts that know the real destination collapse
> that last gap deliberately with
> `ColorMode::use(ColorProfile::detect(null, $stdout))`); and `TERM=dumb`
> answers `NoTty` here, where `detect()` answers `Ascii` and only
> `ColorProfile::detectTerminal()` answers `NoTty`. An explicit
> profile argument — or a seeded override — always wins over the process
> mode.
>
> **Sizing.** The library never reads the terminal itself: hosts forward
> `Core\Msg\WindowSizeMsg` to the root model, which is what `LegacyModuleAdapter`
> and the `dashboard-live.php` demo consume (the demo falls back to the
> `COLUMNS`/`LINES` environment when unattended). For a full assembly story —
> event loop, Boxer layout, FocusManager, per-panel tick — read
> `examples/dashboard-live.php` top to bottom.

## Modules Namespace (Built-in Modules)

All built-in modules extend `BaseModule` and use `withState()` for immutable state updates.

> **Per-instance names.** Every built-in takes an optional `name:` ctor
> knob; unset it keeps the type name (`'clock'`), set it gives this
> instance its own identity (`'clock-berlin'`). Ticks are addressed to the
> instance's name, and the module registry keys on it — so hosting two
> clocks side by side just means naming them apart.

> **Requirements & environment.** `SystemModule`, `UptimeModule` and friends read
> Linux interfaces — `/proc/stat`, `/proc/meminfo`, `/proc/cpuinfo` —
> and degrade to empty output on other kernels rather than failing. GPU rows are
> queried through `nvidia-smi` only when that binary is present (memoized probe),
> so non-NVIDIA machines pay nothing. `WeatherModule` reaches `wttr.in` over the
> network and falls back to its cache (and to stale cache) when offline.

| Type | Description |
|------|-------------|
| `Clock\ClockModule` | Single-line clock |
| `System\SystemModule` | CPU/mem/uptime stats (+ GPU via nvidia-smi when present) |
| `Uptime\UptimeModule` | System uptime |
| `Generic\GenericModule` | Arbitrary command runner — string commands go to the shell (trusted-input contract); array argv runs without a shell, bounded by a kill ladder |
| `Weather\WeatherModule` | Live weather from wttr.in + 30min cache + stale fallback |
| `Weather\WttrInClient` | wttr.in J1 JSON API client implementing `HttpClient` |
| `Weather\HttpClient` | Interface for weather fetch — allows test doubles |
| `Weather\WeatherSnapshot` | Readonly DTO: `tempC`, `condition`, `location`, `fetchedAt` |
| `Generic\CommandOutputMsg` | The settled result of one run of a Generic module's command, delivered back to the module that started it. The command runs on the loop, so a tick never blocks on it; `$output` is the text view() shows (output, or the named failure). `$run` names the run that produced it: a hung run can settle after a newer one has started, and only the newest may clear the in-flight latch. |
| `System\GpuSampleMsg` | The settled result of one nvidia-smi sample, delivered back to the System module that asked for it. The sample runs on the loop ({@see SystemModule}) so a hung driver cannot freeze a tick; this message carries its outcome home. |
| `Weather\WeatherFailureMsg` | Carries a failed weather lookup back into update(). |
| `Weather\WeatherParseFailure` | The bytes arrived but are not a wttr.in j1 document: invalid JSON or a shape the parser refuses. |
| `Weather\WeatherResultMsg` | Async result of an off-loop weather fetch. |
| `Weather\WeatherTransportFailure` | The network channel itself failed: the stream could not be opened, the reply was aborted, or it exceeded the size cap. |

---

## Usage Example

```php
use SugarCraft\Dashboard\Layout\{Frame, VStack, Panel};
use SugarCraft\Dashboard\Layout\Grid\{StackedGrid, Options, ItemOptions};
use SugarCraft\Dashboard\Components\Card\Text;

// Create a stacked grid layout
$grid = new StackedGrid(new Options(fitScreen: true));

// Add items to columns
$grid = $grid->withItem(
    Frame::new(
        VStack::centered(
            Text::new('Welcome to SugarDashboard'),
            Text::new('Build beautiful TUIs')
        )
    )->withPadding(1),
    new ItemOptions(column: 0, expandVertical: true)
);

// Add a panel to the second column
$grid = $grid->withItem(
    Panel::titled(
        Text::new('This is a panel'),
        'Dashboard'
    ),
    new ItemOptions(column: 1)
);

// Set size and render (setSize returns a sized clone — assign it)
$grid = $grid->setSize(80, 24);
echo $grid->render();
```

## Testing

```bash
cd sugar-dashboard && composer install && vendor/bin/phpunit
```

## Key Bindings and Interactive Flow

The library deliberately ships **no hard-wired keystrokes**: widgets expose
programmatic behavior and the host wires keys to them. `Keys\KeyMap`
registers bindings (`on()`/`onAny()`; the FIRST registration per
combination wins, later duplicates warn and are shadowed) and dispatches
decoded input through `handle()`; `Keys\KeyRegistry` is the semantic-ID
roster for status-bar and help rendering. `Layout\FocusManager` carries the
focus ring. `examples/dashboard-live.php` is the worked end-to-end wiring:

| Component | Behavior (public API) | Demo keys (`dashboard-live`) |
|---|---|---|
| `Layout\FocusManager` | `focusNext()`, `focusPrevious()`, `focus(id)` | `Tab` / `Shift+Tab`, arrow keys rotate panel focus |
| `GridTable\GridTable` | `sort(Column)`, `filter(string)`, `page(int)` | host-bound — the grid exposes state, not keystrokes |
| `Form\CommandPalette` | `withQuery()` feeds `filteredCommands()`; `withSelectedIndex()` moves the cursor | host-bound — invocation is the app's chosen key (commonly `Ctrl+P`) |
| `Modal` family | `withShowClose()` / close-label controls; dismissal is host dispatch | host-bound — the `Esc` convention belongs to the app |
| whole app | quit, theme flip | `q` or `Ctrl+C`; `Ctrl+T` swaps the live demo between `Theme::dark()` and `Theme::light()` |

The palette/theme key flow: themes are slot palettes (`Theme::dark()`,
`dracula()`, `oneDark()`, `githubDark()`, `light()`, …) applied through the
`withTheme()`/`withPalette()` builders named in the component tables, while
color *capability* is negotiated by the `Foundation\ColorMode` chain (see
Color Environment above, including its three documented divergences from
`ColorProfile::detect()`). `examples/comboBox.php` and
`examples/dashboard-form.php` are render demos: caret, highlight and value
movement on `Input`/`Select`/`Toggle`/`Slider` are model methods the host
drives from its own key map.

## GIF Demos

| Demo | Description |
|------|-------------|
| ![Dashboard Live](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-live.gif) | **Interactive dashboard** — Clock/System/Weather panels with keyboard focus rotation (Tab/arrows), q/Ctrl-C quit |
| ![Dashboard Layout](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-layout.gif) | Layout containers demo |
| ![Dashboard Charts](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-charts.gif) | Charts demo |
| ![Dashboard Form](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-form.gif) | Form demo |
| ![Dashboard Nav](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-nav.gif) | Navigation demo |
| ![Dashboard Status](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-status.gif) | Status indicators demo |
| ![Dashboard Text](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-text.gif) | Text components demo |
| ![Dashboard Time](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-time.gif) | Time components demo |
| ![Dashboard UI](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-ui.gif) | UI components demo |
| ![Dashboard Complex](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-complex.gif) | Complex layout demo |
| ![Dashboard Data](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-data.gif) | Data display demo |
| ![Dashboard Devtools](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-devtools.gif) | Devtools demo |
| ![Dashboard Accordion Timeline](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-accordion-timeline.gif) | Accordion and timeline components |
| ![Dashboard Media](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-media.gif) | Media components demo |
| ![Dashboard Metrics](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-metrics.gif) | Metrics display demo |
| ![Boxer](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/boxer.gif) | **Three-panel Boxer layout** — horizontal split with three named leaves and visual focus indicator |
| ![GridTable](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/gridtable.gif) | **Sortable/filterable GridTable** — pagination, column sort, text filter across 25 rows |
| ![Plot Braille](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/plot-braille.gif) | **Plot marker comparison** — side-by-side MarkerDot vs MarkerBraille rendering |
| ![Dashboard](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard.gif) | Dashboard basics (`examples/dashboard.php`) |
| ![Dashboard Modules](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-modules.gif) | Dashboard component grid (`examples/dashboard.php`) |
| ![Dashboard Showcase](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/dashboard-showcase.gif) | Full component showcase (`examples/dashboard-showcase.php`) |
| ![Tag](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/tag.gif) | Tag component (`examples/tag.php`) |
| ![State](https://raw.githubusercontent.com/detain/sugarcraft/master/sugar-dashboard/.vhs/state.gif) | Status indicator states (`examples/state.php`) |

## Example Demos

The `examples/` directory contains standalone demo files that showcase individual components and combinations:

| Demo | Description |
|------|-------------|
| `dashboard-live.php` | **Interactive dashboard** — the headline demo. Program event loop, raw mode, Clock/System/Weather modules, Boxer layout, FocusManager, per-panel tick, keyboard navigation (Tab/arrows), quit (q/Ctrl-C). Run with `php examples/dashboard-live.php` |
| `dashboard-showcase.php` | Multi-component server dashboard with gauges, charts, timeline, breadcrumb, avatar group |
| `dashboard-complex.php` | Full-featured analytics dashboard with charts, stats, funnel, sparkline |
| `dashboard-accordion-timeline.php` | Collapsing Accordion sections beside a milestone Timeline |
| `dashboard-metrics.php` | Stat cards and StatusIndicator dots over live series |
| `dashboard-status.php` | Spinner, Progress and Gauge faces with Alert variants |
| `dashboard-charts.php` | Chart components including area, donut, radar, heatmap |
| `dashboard-form.php` | Input, Select, Toggle, Slider and Checkbox arranged in a framed two-column grid (render-only) |
| `dashboard-ui.php` | Badge, Tag and Chip variants on Card and Text chrome (render-only) |
| `dashboard-nav.php` | Breadcrumb trails and the Navbar row (render-only) |
| `dashboard-text.php` | FigletText banners and a Marquee scroller (render-only) |
| `dashboard-time.php` | Clock, Timer and Stopwatch faces with a Calendar heat grid (render-only) |
| `dashboard-media.php` | QRCode, Barcode and Pictogram plates (render-only) |
| `dashboard-data.php` | GridTable, List components and a TreeNode table across grid layouts (render-only) |
| `dashboard-devtools.php` | Diff views, HexDump panels and a LogViewer (render-only) |
| `dashboard-layout.php` | VStack/HStack/ZStack nesting over a framed grid shell (render-only) |
| `dual-sample-graph.php` | btop-style `DualSampleGraph` in all four families (braille / block / block2 / tty), inverted + underlay graphs, and position-colored `Meter` bars |

The table lists the headline demos only — `examples/` carries the full set
(one file per component family and beyond); see the directory for anything
not named above.

## Accessor cleanup (2026-12-09)

The 2026-10-24 ruling 3b started the accessor-deprecation era: every
swept legacy `get*()` accessor became a byte-identical BC forwarder to
its bare twin (89 pairs, reduced to 88 when D-133 retired `Address`).
The 2.0 legacy-surface cleanup (lane C1) has now **removed all 88
forwarders** — bare accessors are the only public spelling, matching
the fleet-wide accessor law. External consumers must move to the bare
names; `tests/AccessorDeprecationTest.php` keeps the 88-pair roster as
a regression pin so no forwarder can re-grow. Protocol-bound `get*()`
implementations (contracts that declare the name themselves) remain by
contract, unchanged. The non-get `@deprecated` holdovers are gone
too: `copyGrids()` and the two `withElapsed()` names retired in the
P3-12 pass (pinned absent by reflection in that same test), and
`Chart::resetPreviousFrame()` deleted outright by the 2026-12-10 owner
ruling. Nothing non-get waits on a follow-up removal pass.

### What "2.0" means in this README

"2.0" names a cleanup milestone that has been **executed in waves**, not a release that
has shipped, so the README's two 2.0 tenses are two halves of one milestone:

- **The executed wave (2026-12-09, lane C1) is done and closed.** It deleted all 88
  `get*()` BC forwarders and 9 `class_alias` shims — `Foundation\Color`, the five
  per-module tick markers (`Modules\{Clock,Uptime,Weather,Generic}\TickMsg` and
  `Modules\System\RefreshMsg`) and the three `State\` re-exports. Text that says a
  surface "was removed in the 2.0 legacy-surface cleanup" refers to this wave.
- **The alias wave is still pending.** The 37 `SugarCraft\Dashboard\Plot\*` shims and
  the thirteen fused `SugarCraft\Dashboard\Foundation\*` names keep resolving today, and
  their removal waits on an owner call. Text that says a shim is "scheduled for removal at
  2.0" refers to this wave — it is not a date promise, and it is not already done.

The pending half is the alias layer alone. Nothing in this section should be read as
"2.0 shipped": the shipped surface is
what `src/` declares today, guarded by `tests/FoundationIdentityFusionTest.php`,
`tests/Plot/AliasesTest.php` and `tests/AccessorDeprecationTest.php`.

## Dependencies

- PHP **8.3+** (`^8.3`).
- Composer runtime deps — this list **is** the committed manifest's `require` block:
  eleven `sugarcraft/*` packages plus `react/promise`, nothing more and nothing less.
  - `sugarcraft/sugar-animation` `dev-master` — the schedule/decoder/frame types
    `Components\Media\AnimationPresenter` plays GIFs through.
  - `sugarcraft/sugar-async` `dev-master` — `ChildRun`/`ChildResult` behind
    `Module\BoundedCommand`, and the `ForkChannel`/`ForkedTask` doors the weather module
    fetches through off-loop.
  - `sugarcraft/sugar-cellbuffer` `dev-master` — the cell-grid `Buffer` the chart render
    context composes its frames into.
  - `sugarcraft/sugar-charts` `dev-master` — load-bearing since the P3-11/P3-12 fusions:
    the canonical `SugarCraft\Charts\Plot\*` declarations this package's Plot and
    Foundation aliases target, and the interfaces its own classes implement directly.
  - `sugarcraft/sugar-colorprofile` `dev-master` — require-only wiring, spelled out in the
    manifest's `extra.sugarcraft.deferred-wiring` row: sugar-core's `ColorProfile::detect()`
    hands the environment ladder to this package's `DetectionChain` behind a `class_exists`
    guard, so `src/` never names the namespace; without the require, detection falls back to
    `Ascii` (no color capability negotiated, text kept).
  - `sugarcraft/sugar-core` `dev-master` — the TEA runtime: `Model`/`Msg`/`Cmd`, `Width`, `Truncate`, and `Util\Sanitize` this lib's trust posture leans on (see Security below).
  - `sugarcraft/sugar-focus` `dev-master` — focus traversal for the interactive components (`Layout\FocusManager` drives sugar-focus's `FocusRing`).
  - `sugarcraft/sugar-fuzzy` `dev-master` — the `FuzzyMatcher`/`MatchResult` contract the command palette's ranker implements.
  - `sugarcraft/sugar-quickpick` `dev-master` — the filter-list engine backing `Components\Form\CommandPalette`.
  - `sugarcraft/sugar-style` `dev-master` — the SGR style value objects every styled cell routes through.
  - `sugarcraft/sugar-toast` `dev-master` — transient notification surface shared with the host app.
  - `react/promise` `^3.3` — the promise adapter `Cmd::promise` results are handed back on (the weather fetch door resolves through it).
- Dev-only (manifest `require-dev`): `phpunit/phpunit` `^10.5`, `brianium/paratest` `~7.4.9` (the parallel PHPUnit front-end, for local shard runs), `sugarcraft/candy-vcr` (`@dev`), `sugarcraft/sugar-pty` — recording/PTY test support, never a runtime need.
- Sibling deps are `require` entries only: standalone installs resolve them from Packagist, and CI injects the monorepo path-repo closure before each install (no path repositories are committed to this manifest).
- Optional integrations (inbound consumers, not deps) — every clause below is a grep
  against the tree, not an era recollection:
  - **candy-top imports nothing from this namespace.** `grep -rn 'SugarCraft\Dashboard' candy-top/src`
    is empty; the plot and foundation vocabulary it draws with — `DualSampleGraph`,
    `DistanceFade`, the `ProcRow\*` family, `NetAutoScale`, `GradientStore`, across
    `Panel/Net/NetPanel.php`, `Panel/Proc/ProcView.php`, the Cpu/Mem/Gpu/Proc/Vms/Ctr views and
    `Theme/ThemeConfig.php` — is imported from the canonical `sugar-charts` declarations
    (`SugarCraft\Charts\Plot\...`), never from the dash spellings. That posture
    is enforced fail-closed by `candy-top/tests/Support/PlotImportCensusTest.php`, which reddens
    on any fresh `SugarCraft\Dashboard\Plot` import and rosters its own dated exceptions; the two
    surviving dash-spelling seats are `candy-top/tests/Panel/Net/NetPanelTest.php` and
    `candy-top/tests/Theme/ThemeConfigTest.php`, both riding the Foundation alias window, which
    is why candy-top still carries `sugarcraft/sugar-dashboard` — as a `require-dev` entry only.
  - **candy-sql is the one runtime consumer here, and only of the card components**:
    `Components\Card\{Card, Badge, DefinitionList, Divider}`, imported in
    `Admin/ServerStatus/ServerStatusPage.php`, `Admin/ServerStatus/ServerInfoCard.php` and
    `Admin/PerfSchema/PerfSchemaPage.php`. Its chart primitives are not this package's
    either: `Chart\AreaChart`, `Chart\Gauge`, `Chart\Donut`, `Chart\Meter`,
    `Braille\BrailleMatrix` (in `Admin/Dashboard/MultiSeriesCell.php`) and
    `Foundation\Threshold` all arrive as `SugarCraft\Charts\Plot\...` imports, so no live
    consumer depends on the deprecated shim surface at all. In PHP files, the only
    other `SugarCraft\Dashboard` spellings outside this package are the two rostered
    candy-top test seats and the candy-top census guard above, a sugar-charts
    resolution probe and README guard (see the next bullet), and one docblock pointer
    from `sugar-core/src/Util/Width.php` to `Components\Card\Highlight` — prose, not
    a dependency. Elsewhere the namespace name lives in prose only: other packages'
    READMEs, `sugar-charts/CALIBER_LEARNINGS.md` and the `docs/` tree.
  - **sugar-charts consumes none of this package's aliases in `src/`.** It names no
    `SugarCraft\Dashboard` type there, declares `sugarcraft/sugar-dashboard` in `require-dev`
    plus a `suggest` pairing only, and its `tests/ReadmeCanvasBridgeTest.php` fails closed if
    a `use SugarCraft\Dashboard` import ever appears in its own README — the P3-11 law that
    the runtime edge runs one way, from here to charts. Its only dev-side use is that test's
    resolution probe, which checks both spellings answer the same class.

## Security & trust boundaries

- **Plugin discovery fails closed, never open to the neighborhood.** `Plugin\Discovery` scans only a directory you opted into: `CANDY_DASHBOARD_PLUGINS_DIR` first, then the XDG config and HOME-derived plugin dirs. A candidate directory that is group/world-writable, owned by another uid, or missing from all three env homes is **refused with a logged reason** (`error_log`) — discovery never falls back to a world-writable `/tmp` and never loads code it cannot attribute.
- **Unencodable plugin state disables the panel, it does not corrupt the frame.** The module state store refuses non-UTF-8 payloads at the send seam and normalizes reply bytes at the store seam, so a hostile plugin cannot push broken sequences through persisted state.
- **Every untrusted string is swept before it renders.** Plugin view content, module labels, the GenericModule output buffer, weather condition/location text, and plot legend/label data all pass through sugar-core's `SugarCraft\Core\Util\Sanitize::untrusted()` (or `untrustedForDisplay()` plus `stripZoneSentinels()` on marked-frame chrome) at their choke points — control bytes cannot escape a panel onto the wire, and forged PUA zone markers cannot reach a host's zone parser.
- **The weather transport is bounded.** The wttr.in client refuses replies above the lib's own 1 MiB doctrine (`Module\BoundedCommand::MAX_OUTPUT_BYTES`) — declared Content-Length up front, byte-counted during the read — and failure reasons are typed (`WeatherTransportFailure` vs `WeatherParseFailure`), so a black-holed or hostile endpoint stalls nothing and the card says why it is empty.
- **The layout subsystem is documented as experimental.** The `Layout`, `Keys`, and `State` namespaces carry an evolving surface ahead of the 2.0.0 freeze; the alternative — dogfooding them onto the Module render path first — is a standing owner decision, and the frames stay valid either way. Nothing in this section is a promise that today's layout API is the shipped one.

## License

MIT License - See LICENSE file for details.

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.
