<img src=".assets/icon.png" alt="" width="160">

<!-- BADGES:BEGIN -->
[![build status](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![test coverage](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-panels)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-panels)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-panels?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-panels)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP version](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarPanels

> Formerly published as `sugarcraft/sugar-boxer` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Boxer\` → `SugarCraft\Panels\`. <!-- @rename-keep -->

sugar-panels — a box-drawing layout engine that composes terminal content into horizontal and vertical panel layouts with borders and padding, for PHP 8.3+.

## Features

- **H/V composition** — build arbitrary layouts by nesting `horizontal()` and `vertical()` panels
- **Box-drawing borders** — Unicode box-drawing glyphs (╭ ╮ ╰ ╯ │ ─), any sugar-style `Border` style
- **No-border mode** — `noBorder()` flattens a subtree: neither its frames nor its dividers are painted, so adjacent panels touch. To hide one box's own frame without flattening the subtree, use `withBorder(false)` instead
- **Leaf padding** — inner whitespace around painted content; containers ignore it, their children fill the box
- **ANSI-aware content** — styled/colored leaf text **is placed** by *visible* columns: escape sequences ride with the grapheme they style (zero width), wide graphemes keep their two columns, and a clipped or unbalanced span is auto-reset so color never bleeds past the box
- **Word-wrap at paint time** — a leaf line wider than its region is re-wrapped to fit at cell boundaries; over-long words split at grapheme boundaries, and only height overflow is dropped (see *Small viewports*)
- **Flex / grow children** — `withFlex(int)` / `withGrow()`: a fixed child claims its **natural size** (widest visible line, floored by `minWidth`), a flex child fills the leftover by weight — so "sidebar = fixed, content = FILL" works without hand-counting columns
- **Exact size claims** — `withWidth(int)` / `withHeight(int)`: the painted box is **exactly** that many cells on its axis (frame and padding included). The claim replaces the node's own `min*`/`max*` there and wins over `withFlex()`: the claimant is laid out fixed at its claim, the siblings share the rest, and margin rides **outside** the claim. When the span cannot honor it the claim keeps its cells like any fixed child and the viewport clips the frame — nothing throws (see *Small viewports*). Upstream's `SizeFunc` handed nodes absolute sizes: `withWidth()` / `withHeight()` are the port's equivalent for the fixed-size cases and the flex weights carry the relative-distribution cases; sugar-panels still accepts no caller size function, so a port whose `SizeFunc` computed sizes from the viewport expresses that intent through claims and weights instead
- **Dimension hints** — `min*` floors the natural size, `max*` caps the node's **total footprint** (frame + padding + content), and the cap is what a flex basis claims
- **Natural sizing** — `totalWidth()` / `totalHeight()` report the footprint a node asks for, measured from content
- **Constraint-solved sizing** — flex distribution and the legacy `min*` hint split share one engine, two parity modes (default + compat): `SugarCraft\Constraints\GreedySolver` from `sugarcraft/sugar-constraints` solves the hint path in its default configuration and the flex pass in compat mode
- **Leaf content** — leaf nodes take `string` (cast a `Stringable` yourself; the signature is strict)
- **Stateful diff renderer** — first paint and every resize emit the full frame; later same-size renders emit only diff ops from the per-instance frame cache, and every frame with at least one column is self-positioning (see *Frame protocol*). Outputs plain ANSI strings; works with any TUI framework. Practical rule: call `resetPreviousFrame()` whenever terminal state may be unknown (clear, alt-screen switch, text capture)
- **Immutable nodes** — every `with*()` returns a *new* `Node`; an existing node is never modified, so keep the chained result

## Where it fits

Nothing in this monorepo requires sugar-panels today — the in-repo consumer
count is zero, and the sibling references are comments, among them a
sugar-image block-rendering regression test, the sugar-flexbox test parity
roster, and a sugar-table docblock using a panels content box as its example.
It ships for
*your* application, as the pane-composing layout layer of the ecosystem.

When an adjacent library does a similar-looking job:

- Need the **CSS flexbox computation** itself (a node tree solved for boxes,
  no painting) → `sugar-flexbox`. sugar-panels carries its own lighter H/V +
  flex split and paints the result.
- Need **modal foregrounds over existing content** (dimming, zone hit-testing)
  → `sugar-overlay`. It composites layers; sugar-panels tiles one region.
- Need a **tabular data grid** (row cursor, scrolling, per-cell styling) →
  `sugar-table`. It renders the table; sugar-panels frames the panes around it.

For nested horizontal/vertical panes with borders, titles and flex weights,
painted as plain ANSI strings, sugar-panels is the library.

## Install

```bash
composer require sugarcraft/sugar-panels
```

Snippets assume the Composer autoloader (`require 'vendor/autoload.php';`).

> **Stability** (dated 2026-12-17): the bare `composer require
> sugarcraft/sugar-panels` above resolves only when the host allows dev
> stability (or uses the `dev-master as` alias idiom), because this manifest
> pins its siblings at `dev-master` — `sugar-cellbuffer`, `sugar-core`,
> `sugar-constraints` and `sugar-style` (composer.json:32-35) — which a fresh
> project's default `minimum-stability: stable` refuses. The release-side
> alternative, widening these constraints to tagged versions at tag time, is
> owned by the maintainer release lane, not by consumers.

## Quick start

```php
use SugarCraft\Panels\SugarPanels;

$panels = SugarPanels::new();

$layout = $panels->vertical(
    $panels->horizontal(
        $panels->leaf("Left panel"),
        $panels->leaf("Right panel"),
    ),
    $panels->leaf("Bottom bar"),
);

echo $panels->render($layout, 40, 5);
```

The `Node` statics (`Node::leaf()`, `Node::horizontal()`,
`Node::vertical()`) are the canonical constructors; the `$panels->leaf()`
helpers used above are a convenience wrapper over them, so tree-building is
never renderer-dependent.

> **Construction doors.** Three public ways build the same tree: the `Node::`
> statics (canonical), the `$panels->` helpers (thin wrappers over them), and
> the `SugarPanels` constructor (which makes a renderer, not a node). Reach for
> the statics in reusable code, the wrappers where a renderer is already in hand.

That prints (protocol and styling stripped — see *Frame protocol*):

```text
╭──────────────────╮╭──────────────────╮
│Left panel        ││Right panel       │
╰──────────────────╯╰──────────────────╯
╭──────────────────────────────────────╮
╰──────────────────────────────────────╯
```

Leaves are bordered **by default**; containers — `horizontal()` and
`vertical()` — ship **frameless**, so a nested layout paints one frame per box
you decorated, not one per level. At five rows the bottom bar is still squeezed
to its border rows: give the viewport enough rows to hold what you asked for,
and switch a leaf's frame off with `withBorder(false)` when it is scaffolding
too:

```php
use SugarCraft\Panels\SugarPanels;

$panels = SugarPanels::new();

$layout = $panels->vertical(
    $panels->horizontal(
        $panels->leaf("Left panel"),
        $panels->leaf("Right panel"),
    )->withGrow(),
    $panels->leaf("Bottom bar")->withBorder(false),
);

echo $panels->render($layout, 60, 7);
```

```text
╭────────────────────────────╮╭────────────────────────────╮
│Left panel                  ││Right panel                 │
│                            ││                            │
│                            ││                            │
│                            ││                            │
╰────────────────────────────╯╰────────────────────────────╯
Bottom bar
```

The horizontal row carries `withGrow()`, so it flexes to six of the seven rows
while `Bottom bar` — the fixed child — claims its measured natural single row at
the bottom. This natural-size claiming runs only on the flex pass, and needs
at least one growing sibling; with no flex child at all the split is
proportional instead (see *Flex and natural sizes*). Every row the renderer
emits is padded to the viewport width — `Bottom bar` included.

The doubled `││` seam is expected: every box draws its own frame and edges are
never shared (see *Border characters*).

## Flex and natural sizes

A child with `flex === 0` is sized from its own content, so a sidebar does not
need a hand-picked width:

```php
use SugarCraft\Panels\SugarPanels;

$panels = SugarPanels::new();

$dashboard = $panels->horizontal(
    $panels->leaf("nav\nhome\nabout")->withBorder(false),
    $panels->leaf("main content area")->withBorder(false)->withGrow(),
)->withBorder(false)->withSpacing(1);

echo $panels->render($dashboard, 40, 3);
```

```text
nav   main content area
home
about
```

The sidebar is five columns wide because `about` is its widest line, then comes the
one column of spacing — six columns are consumed before `main` starts on column
seven. Escape runs cost no columns
(`Width::string` sees the visible text), and a CJK glyph charges two.

## Layout API

```php
use SugarCraft\Panels\SugarPanels;

$panels = SugarPanels::new();

// Leaf node with string content
$leaf = $panels->leaf('Hello, World!');

// Horizontal split (side by side)
$row = $panels->horizontal($leaf, $panels->leaf('second'));

// Vertical split (stacked)
$column = $panels->vertical($row, $leaf);

// Node with explicit dimensions. Every with*() returns a NEW node — a chain
// whose result is discarded has no effect on the original.
$sized = $panels->leaf('Panel')
    ->withMinWidth(20)
    ->withMaxWidth(80)
    ->withMinHeight(5)
    ->withMaxHeight(40)
    ->withPadding(1)              // inner padding
    ->withBorder(true)            // show box border (the leaf default; containers ship frameless)
    ->withSpacing(1);             // gap between children

// No-border (flat) layout: frames and dividers inside the subtree are dropped
$flat = $panels->noBorder($column);

echo $panels->render($sized, 40, 10);

// A fresh renderer per viewport (the examples/borders.php precedent): reusing
// one reads the second size as a resize, and the resize prologue wipes the
// first layout off the terminal mid-snippet.
$panels = SugarPanels::new();
echo $panels->render($flat, 40, 4);
```

## Styling with sugar-style

sugar-panels composes canonical styling primitives from
[`sugar-style`](https://github.com/sugarcraft/sugar-style):

```php
use SugarCraft\Core\Util\Color;
use SugarCraft\Panels\SugarPanels;
use SugarCraft\Style\{Align, Border, Style, VAlign};

$panels = SugarPanels::new();

// Start from a plain leaf; every with*() returns a NEW node, so reassign.
$node = $panels->leaf('Styled panel');

// Set the border character set — Border::normal(), rounded(), thick(),
// double(), block(), ascii(), hidden(), markdownBorder(); Border::catalog()
// lists them. Passing null clears the explicit style but preserves border
// visibility.
$node = $node->withBorderStyle(Border::rounded());  // ╭ ╮ ╰ ╯ │
$node = $node->withBorderStyle(Border::double());   // ╔ ╗ ╚ ╝ ║ ═
$node = $node->withBorderStyle(null);               // clear explicit style

// Apply foreground/background colors and attributes via Style
// (Style's constructor is private — build through the fluent API)
$node = $node->withStyle(Style::new()->fg(Color::parse('cyan'))->bg(Color::parse('black')));

// Box title text rendered in the top border
$node = $node->withTitle('My Panel');

// Outer spacing (top, right, bottom, left) — sugar-panels-specific
$node = $node->withMargin(1);                  // all sides
$node = $node->withMargin(1, 2);               // top/bottom=1, left/right=2
$node = $node->withMargin(1, 2, 1, 2);         // explicit all four

// Text alignment within the content area (default is left / top)
$node = $node->withAlignH(Align::Center);
$node = $node->withAlignH(Align::Right);
$node = $node->withAlignV(VAlign::Middle);
$node = $node->withAlignV(VAlign::Bottom);

echo $panels->render($node, 40, 10);
```

A container's `withBorderStyle()` picks the glyphs of its own frame; `withStyle()`
colors only leaf content — a style set on a container never reaches the frame
glyphs, they are always painted unstyled. Content styling belongs to the leaf.
The one exception is the focus frame (see *Focus, scrolling and cells*).

## Focus, scrolling and cells

```php
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\Panels\{Node, SugarPanels};
use SugarCraft\Style\Style;

$panels = SugarPanels::new();

// A focus frame: the focused node's frame paints with the focus border set
// (Border::thick() unless withFocusBorderStyle() chose one) and focus pen.
$log = Node::leaf(\implode("\n", \range(1, 50)))
    ->withTitle('log')
    ->withFocused(true)
    ->withFocusStyle(Style::new()->bold())
    // Skip 40 rows from the top; past the end it clamps to the last page.
    ->withScrollOffset(40)
    ->withGrow();

// A leaf can paint pre-built cells instead of text: each cell keeps its own
// pen, link and width, and the renderer places it without re-parsing escapes.
$cells = Node::leaf(Buffer::fromString("\x1b[32mready\x1b[0m", 10, 1));

echo $panels->render(Node::horizontal($log, $cells), 40, 8);
```

Focus never moves a cell: it changes which glyphs and pen the frame uses, so
toggling it repaints the frame alone. A node whose frame is hidden has no
focus frame to show. The example pairs `withFocused(true)` with a
`withFocusStyle()` accent on purpose: the out-of-the-box cue is `Border::thick()`
line-weight alone, and many fonts draw that box set at near-identical weight —
with `NO_COLOR` or a low-vision reader it can vanish silently, so a pen on the
frame is the honest signal, not a decoration.

## Splitter and divider drag

`Splitter` owns the sizes of a run of panes along one axis and moves the
dividers between them from mouse messages. Positions are screen cells, so a
host routes raw mouse coordinates straight in:

```php
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\{MouseAction, MouseButton};
use SugarCraft\Panels\{Node, Splitter, SugarPanels};

$split = Splitter::horizontal(Node::leaf('files'), Node::leaf('editor'))
    ->withBounds(0, 0, 40, 10)   // painted at column 0, row 0, 40x10
    ->withMinPaneSize(5);

// Divider 0 is the last column of pane 0 (column 19 for an even split).
[$split] = $split->update(new MouseMsg(19, 3, MouseButton::Left, MouseAction::Press));
[$split] = $split->update(new MouseMsg(11, 3, MouseButton::Left, MouseAction::Motion));
[$split] = $split->update(new MouseMsg(11, 3, MouseButton::Left, MouseAction::Release));

echo \implode(',', $split->sizes), "\n"; // 12,28
echo SugarPanels::new()->render($split->node(), 40, 10);
```

`withDividerDrag($position)` is the same move without the mouse (the dragged
divider, else the nearest one). `Splitter::vertical()` stacks the panes and
drags by row. `node()` is an ordinary `Node` tree: the dividers are the usual
spacing-0 separators, or the panes' own frame edges.

That shared seam declines to overwrite a glyph that is already painted, so a
pane whose text reaches its own edge leaves the boundary with no rule on screen
at all. `withDivider()` is the sugar for that case: it reserves the divider
column with a one-cell margin on the pane that owns it and paints the seam with
your glyph — `'─'` for a vertical splitter, whose rule reads across the stack.
The rule is then always visible, and always grabbable at exactly the column
`dividerPositions()` names. It costs the left-hand pane one cell and adds no
child to the tree, so `withPanes()` still shares the span between your panes
alone. `withDivider(null)` puts the shared seam back.

`update()` answers in the house TEA (The Elm Architecture) tuple, but its
second element is always null — no command is ever issued, so read the new
sizes from the returned splitter rather than branching on a command that can
never arrive.

`withMinPaneSize()` is best-effort under a tight viewport: when the span
cannot hold every pane at the minimum, the fit partitions honestly instead —
at least one cell per pane that fits, zeros only at the tail — so
`dividerPositions()` never name off-screen columns and a painted rule always
hit-tests as grabbable. `minHonored()` reports which regime is live. A pair
of zero-cell panes cannot pay for a drag: that move declines deterministically
and the panes stay recoverable through the divider on their other side.

## API reference

### `SugarPanels`

| Method | Description |
|--------|-------------|
| `$panels->leaf(string\|Buffer)` | Leaf node with string content, or pre-built cells |
| `$panels->horizontal(Node ...)` | Horizontal (row) layout |
| `$panels->vertical(Node ...)` | Vertical (column) layout |
| `$panels->noBorder(Node)` | Flatten a subtree: no frames, no dividers (contrast `withBorder(false)`, which hides one box's frame only) |
| `$panels->render(Node, int $width, int $height)` | Paint one frame; throws `InvalidArgumentException` on a viewport outside the documented ranges |
| `$panels->resetPreviousFrame()` | Drop the frame cache — next `render()` repaints in full, without erasing |
| `$panels->paintedLeaves(): int` | How many leaves the last `render()` painted — all of them on a full frame or a layout change, only the changed ones on a same-layout delta |
| `SugarPanels::MAX_VIEWPORT_DIMENSION` | 4096 cells — largest viewport side accepted |
| `SugarPanels::MAX_VIEWPORT_CELLS` | 1,000,000 cells — largest viewport area accepted (the exception message prints it bare: `1000000`) |

### `Node`

| Method | Description |
|--------|-------------|
| `Node::leaf(string\|Buffer)` | Static leaf constructor: text, or pre-built cells (`Buffer`) |
| `Node::horizontal(Node ...)` | Static horizontal constructor — frameless by default |
| `Node::vertical(Node ...)` | Static vertical constructor — frameless by default |
| `Node::noBorder(Node)` | Static no-border constructor |
| `$node->totalWidth()` / `totalHeight()` | Footprint the node claims: natural content, floored by `min*`, capped by `max*`, plus padding, frame and margin |
| `->withMinWidth(int)` / `->withMinHeight(int)` | Floor for the natural size. That floor enters the flex path through fixed children's bases; a grown child gets only its weighted share, its `min*` is not applied, and `totalWidth()` / `totalHeight()` over-claim for grown children; in the legacy equal-split fallback, a `min*` acts as a proportional **weight**, not a floor |
| `->withMaxWidth(int)` / `->withMaxHeight(int)` | Cap on the node's painted footprint (frame + padding + content). `0` means no cap. Margin rides **outside** the cap: the claimed footprint is cap + margin, and `totalWidth()` / `totalHeight()` say so |
| `->withWidth(int)` / `->withHeight(int)` | Exact box size on that axis (frame + padding included). The claim **replaces** the node's own `min*`/`max*` there and wins over `withFlex()` and the legacy `min*`-weight split: the claimant is laid out fixed at its claim and the siblings share what is left. `0` releases the claim, negatives clamp to `0`. Margin rides **outside** the claim, as with `max*`; a slot wider than the claim never re-inflates it, and a span too tight clips the frame rather than throwing |
| `->withPadding(int)` | Inner padding (cells) — leaf nodes only; ignored on containers |
| `->withBorder(bool)` | Show/hide **this node's own** frame — **on by default** for leaves, **off** for `horizontal()`/`vertical()` containers (the sp-S02 flip); the chosen style survives a `false → true` round-trip (contrast `noBorder()`, which flattens a whole subtree) |
| `->withSpacing(int)` | Gap between children (cells). At `0` the divider shares the previous child's boundary, and it declines to overwrite a glyph that is already painted; at spacing ≥ 1 the gap stays blank — no rule is drawn at all. Neither regime gives you a visible rule for free: hand a plain layout a dedicated 1-cell divider child (`Node::leaf('│')`), or call `Splitter::withDivider()` and let the splitter reserve the column for you |
| `->withContent(string)` | Replace leaf content (new node) — a container paints its children, so content stored there is inert |
| `->withFlex(int)` | Fill leftover space by weight (0 = fixed, natural size); a `withWidth()` / `withHeight()` claim overrides it on that axis |
| `->withGrow()` | Shorthand for `withFlex(1)` |
| `->withBorderStyle(?Border)` | Border char set from sugar-style |
| `->withStyle(?Style)` | Style (color, attributes) from sugar-style; styles the leaf content, not the frame |
| `->withTitle(string)` | Box title text, painted into the top border (one line; newlines are flattened) |
| `->withMargin(int $top, ...)` | Outer margin (top/right/bottom/left) |
| `->withAlignH(?Align)` | Horizontal text alignment (null clears) |
| `->withAlignV(?VAlign)` | Vertical text alignment (null clears) |
| `->withCells(?Buffer)` | Cells a leaf paints instead of its text (null returns to the text); placed top-left in the content box and clipped |
| `->withScrollOffset(int)` | Rows of leaf content skipped from the top (text rows after wrap, or cell rows); clamps to the last full page |
| `->withFocused(bool)` | Paint this node's frame as the focus frame |
| `->withFocusBorderStyle(?Border)` | Border set of the focus frame (null = `Border::thick()`) |
| `->withFocusStyle(?Style)` | Pen for the focus frame glyphs (null = unstyled) |

### Reading a node

The tables above are the write surface; a host debugging a layout reads state
off the node directly. These are the public reading members — every entry is a
declared `readonly` property or an accessor over one:

| Read | Returns |
|------|---------|
| `$node->kind` | `Node::LEAF` / `Node::HORIZONTAL` / `Node::VERTICAL` / `Node::NOBORDER` — the wire form of the shape |
| `$node->isLeaf()` / `isHorizontal()` / `isVertical()` / `isNoBorder()` | Shape predicates over `kind`, spelled so a call site cannot hand-typo a constant |
| `$node->children` | `Node[]` — the child list (empty on a leaf) |
| `$node->content` | The leaf's sanitized text (inert on a container) |
| `$node->minWidth` / `maxWidth` / `minHeight` / `maxHeight` / `width` / `height` / `flex` / `padding` / `spacing` / `margin` | The dimension hints as set (`margin` is `[top, right, bottom, left]`; `width` / `height` are the exact claims, `0` = none) |
| `$node->border` / `borderStyle` / `style` / `title` / `alignH` / `alignV` / `cells` / `scrollOffset` / `focused` / `focusBorderStyle` / `focusStyle` | The style and focus facets as set |
| `$node->marginWidth()` / `marginHeight()` | The node's own left+right / top+bottom margin — the amount a `max*` cap rides *outside*, so `totalWidth()` reaches `maxWidth + marginWidth()` |
| `$node->totalWidth()` / `totalHeight()` | The footprint the node claims (see *Small viewports*) |
| `$splitter->sizes` / `$splitter->panes` / `$splitter->axis` / `$splitter->divider` | A splitter's current pane sizes, its pane list, its axis, and its rule glyph (`null` = the shared spacing-0 seam) |
| `$splitter->dividerPositions()` / `minHonored()` | The columns/rows the dividers sit on, and whether every pane still clears `minPaneSize` |

### `Splitter`

| Method | Description |
|--------|-------------|
| `Splitter::horizontal(Node ...)` / `Splitter::vertical(Node ...)` | Panes side by side (drag by column) / stacked (drag by row) |
| `->withBounds(int $x, int $y, int $w, int $h)` | Where the splitter is painted, in screen cells; sizes rescale to the new span |
| `->withSizes(int ...)` / `->withMinPaneSize(int)` | Explicit pane sizes (fitted to the span; throws on a negative size or a list whose length does not match the pane count) / smallest size a drag leaves — best-effort under a tight viewport (see `minHonored()`) |
| `->withPanes(Node ...)` | Replace the panes (sizes kept when the count is unchanged) |
| `->withDividerDrag(int $position, ?int $divider = null)` | Move a divider to a screen column (row) |
| `->withDivider(?string $glyph = '│')` | Paint a rule of `$glyph` on every divider, reserving the column so it always shows; `null` returns the shared spacing-0 seam. Throws when `$glyph` is not exactly one cell wide |
| `->update(Msg): array{Splitter, null}` | Left press on a divider grabs it, motion moves it, release lets go; the second element is always null |
| `->dividerAt(int $col, int $row)` / `->dividerPositions()` / `->isDragging()` | Hit test and divider positions |
| `->minHonored(): bool` | Whether every pane currently sits at or above the minimum (false exactly when a tight viewport or a clamped drag has pushed the partition under the floor) |
| `->node()` | The `Node` tree for the current sizes |

### `Sanitize`

Applied to every piece of text you put into a node: `Node::leaf()`, `withContent()` and `withTitle()` normalize their text through it before it reaches the grid.

| Method | Description |
|--------|-------------|
| `Sanitize::painted(string)` | Normalize content destined for the grid (UTF-8 repair, CR/TAB collapse, unpaintable-control removal) |
| `Sanitize::paintedTitle(string)` | Same, with line feeds additionally flattened to spaces — a title paints on one row |
| both | Idempotent: feeding output back in changes nothing, so a host may pre-sanitize and round-trip content unchanged |

## Border characters

```
╭────┬────╮   ← top-left, top horiz, top-right, cross
│    │    │   ← vert bar
├────┼────┤   ← left-join, cross, right-join
╰────┴────╯   ← bottom-left, bottom horiz, bottom-right
```

Each panel draws its own frame — the renderer does **not** merge adjacent
borders into the junction glyphs (├ ┤ ┬ ┴ ┼) sketched above. Where two bordered
panels meet, the neighbor's left/top edge characters stand in for the join, so a
nested layout reads as doubled `││` seams rather than crosses.

**Divergences from the antecedent (recorded 2026-11):** this per-node framing is
the biggest one — upstream treilik/bubbleboxer places separator rules *between*
panels and shares edges, while sugar-panels frames every node individually
because border presets, titles and margins are per-node properties that a shared
edge cannot express.

At `withSpacing(0)` the divider has no gap of its own and shares the previous
child's boundary. It never paints over a visible glyph, and the verdict is taken
for the whole span at once: a bordered neighbor's own edge is the separator (its
`╮`/`╯` corners survive), a neighbor whose line simply ended early keeps its text
row intact instead of collecting half a rule across the padding, and in a
borderless layout the divider appears where a column or row is genuinely free —
which means a zero-gap layout can legitimately show no divider at all. A
`Splitter` opts out of that edge with `withDivider()`, which reserves the seam
column so the rule is always drawn (see *Splitter and divider drag*).

**Leaf addressing (recorded 2026-12):** upstream treilik/bubbleboxer also maps
each leaf to its content model through an `address` string, and that leaf↔model
routing is deliberately unported: sugar-panels renders a tree of values to a
plain ANSI string and leaves model ownership to the host, so no `Node` carries
an id and there is no public paint-rect accessor either — a host cannot ask
where (row, column, size) each leaf was painted. The near-relative is
`paintedLeaves(): int`, which counts how many leaves the last `render()`
painted (see *Buffer diffing*) and says nothing about where they landed.

**DEFER (recorded 2026-12):** a public `renderRects()` accessor over the
internal op list would close the hit-testing gap, and is deferred rather than
rejected — the planned refactor of that op list into typed display-list records
makes it nearly free. Re-scope it then, if a real consumer needs per-pane mouse
routing or click-to-focus.

## Buffer diffing

The renderer keeps the previous frame's cell grid and `Buffer` across renders
(widths derived per cell, so wide graphemes and embedded SGR spans stay intact),
computes `current->diff(previous)` (from
[sugar-cellbuffer](https://github.com/sugarcraft/sugar-cellbuffer)), and emits only
the delta ANSI ops through the cellbuffer `DiffEncoder`. The current frame then
replaces the stored one for the next render.

**Dirty leaves.** Layout and paint are two passes: the layout walk records the
frames, leaves and dividers to paint, in paint order. When a same-size frame
lays out exactly like the previous one, only the leaves whose paint inputs
changed (text, cells, style, frame, scroll offset, focus) are repainted, the
dividers beside them are re-decided, and the buffer is patched at just the
changed cells. The result is the grid a full repaint would produce, cell for
cell; a changed layout (or a flex overflow that lands one box on another)
repaints every leaf. `paintedLeaves()` is a leaf **count**, not a route label: it
says how many leaves the last frame painted (the whole set on a full repaint,
only the changed ones on a same-size delta), but the repaint *path* itself is
read off the frame's prologue — the `ESC [ 2J` erase that opens a full frame
after a resize (see *Frame protocol*) — or forced with `resetPreviousFrame()`.

### Frame protocol

Every frame with at least one column is self-positioning. Such a frame opens
with a cursor home (`ESC [ H`), because diff ops address cells absolutely and the
encoder omits the move when the first change is already at (0,0): without the
home, a frame paints wherever the last one happened to leave the cursor. A full
frame that follows a **resize** additionally opens with an erase-in-display
(`ESC [ 2J`), since cells outside the new viewport are never visited and would
otherwise sit on screen as ghosts. The first frame, a delta, and a zero-area frame
erase nothing, and a manual `resetPreviousFrame()` does not erase either — a host
that owns a region did not ask to wipe it.

**Region hosts:** that home is the absolute screen row 1 column 1, and a *delta*
addresses every run with absolute CUPs — deltas are only safe when the renderer
owns the whole viewport. If you paint a sub-region of a bigger terminal — a
band in a dashboard, a pane beside another renderer's output — call
`resetPreviousFrame()` before every render, strip the leading `ESC [ H` (and the
`ESC [ 2J` resize prologue when present), prepend your own cursor move to the
region origin, and write the rest verbatim: a full frame positions relatively
after that one token — cells contiguous, rows newline-separated — so it cannot
pull the cursor out of the region.

**Stateful contract:** the diff cache lives on the `SugarPanels` instance, and one
instance owns one output region. The first render (and every render after a size
change) emits the full frame; subsequent same-size renders emit only diff ops —
ops that make sense only against the screen still showing what *this* renderer
last painted there. Interleaving two renderers into one stream, or writing other
output between frames, merges the renderings. If the terminal may have been
touched outside this renderer — a clear, an alt-screen switch, another program —
call `resetPreviousFrame()` so the next render repaints fully.

**SSH bandwidth + flicker win:** a one-character change in a viewport produces a
handful of delta bytes instead of a full-screen repaint, so an SSH session carries
far less per-frame data and the full-screen flicker of rewrite-based terminals
disappears. The first render after startup or a resize is a full frame (no diff is
possible before it), which is why a new instance and a manual reset always paint
the whole grid.

## Input ranges

| Input | Behavior |
|-------|-----------|
| `render()` viewport width/height | Negative, or larger than `MAX_VIEWPORT_DIMENSION` per side, or more than `MAX_VIEWPORT_CELLS` in total → `InvalidArgumentException` **before** anything is allocated. A viewport is host input (a winsize read, a tmux resize), so the failure is loud rather than an out-of-memory death |
| `render()` zero width or height | Valid: nothing paints, no escape bytes are emitted, and no diff state is left behind — a collapsed pane cannot poison the next size. The raw shape is degenerate though: zero height returns the empty string, zero width returns `height - 1` bare newlines — still no protocol, but each bare newline scrolls a real terminal down one line, so write these frames to a private region or handle width 0 in the host |
| `withMin*` / `withMax*` / `withWidth` / `withHeight` / `withPadding` / `withSpacing` / `withMargin` / `withFlex` | Negative values clamp to `0`; `max*` of `0` means "no cap", and a `width` / `height` claim of `0` means "no claim". Nothing throws — a hint is a hint. The exceptions in the library are `Splitter::withSizes()` — a size is not a hint there, so negatives **and** a list whose length does not match the pane count both throw `InvalidArgumentException` — and `Splitter::withDivider()`, whose glyph must be exactly one cell wide. The Node-side knobs above still clamp |
| A container whose children collapse to zero columns | The container's own frame is painted first, then the children are skipped, so the layout still reads as a panel |
| Leaf / title content | Repaired, not rejected (see *Trust boundary*) |

## Small viewports

Content that does not fit is handled quietly — but quietly is not the same as
dropped. A line wider than the interior is **word-wrapped** at cell boundaries:
it reflows on spaces, and a single word still too long splits at grapheme
boundaries (a grapheme is atomic, so one wider than the region — a CJK glyph in
a one-column box — is emitted as its own oversized chunk and then clipped).
Only *height* overflow is dropped without a trace: the wrapped continuations
consume the row budget, and lines past the interior height are not painted at
all. A bordered box given fewer than two rows or two columns declines to draw its
frame at all — a box one cell wide or tall paints nothing — yet its parent still
counts the one-cell slot the node measured, so the space goes to an invisible
box rather than degrading to a visibly truncated rule. Nothing warns: the renderer
exposes no warning channel, and a host repainting every frame would not want
one anyway.
Reflow keeps spacing: a line that already fits passes through verbatim, and a
line that needed re-wrapping is re-joined on the whitespace runs it split on.
Intentional interior runs of whitespace — column alignment in a table, padded
key bindings in a hint — therefore survive a wrap intact: a re-joined line and
its verbatim neighbor carry the same spacing. Nothing needs pre-wrapping to
keep its alignment.

Ask the node first: `totalWidth()` / `totalHeight()` return the footprint a
node claims **before word-wrap** — the unwrapped rectangle. A TEA host keeps
the node tree in its application model, so this is the measurement to take in
`update()`, before any viewport is chosen. The renderer reflows long lines at
paint time and rows past the interior height are simply not painted, so a host
that sized the viewport to the claim can still render into silence: a leaf
whose natural size the solver measured as 3 rows × 201 columns (content plus
its own border and padding) was given a 10-column-wide pane and overflowed to
28 painted rows (measured). Size the region to `totalWidth()` first and the
wrap stays cosmetic; when it must be narrower, budget
`ceil(claimedWidth / interiorWidth)` rows for the wrapped continuations.
A visible degradation cue is deliberately not invented here — it would change the
bytes of every clipped frame — and is left as a product decision.

## Trust boundary

Leaf and title content is treated as **trusted input**: escape sequences are
preserved and ride in the cell of the grapheme they style, exactly as the
ANSI-aware feature above promises. Do not embed text from untrusted sources
without sanitizing it first — `SugarCraft\Core\Util\Sanitize::untrusted()` is
the tool for that. Handing unsanitized text to `leaf()` / `withTitle()` lets a
payload forge SGR, OSC-8 hyperlinks, or other terminal control strings. See the
fleet-wide [trust-boundary notes](https://github.com/detain/sugarcraft/blob/master/docs/TRUST-BOUNDARY.md).

What the library does guarantee is enforced at its own choke, in
`SugarCraft\Panels\Sanitize::painted()` and `Sanitize::paintedTitle()`, applied to
content and titles as they enter a `Node`:

- Malformed UTF-8 is repaired to replacement characters, so the width oracle and
  the painted bytes agree (a truncated multi-byte sequence used to bill zero
  columns while still occupying one).
- The mouse zone sentinels (`U+E000` / `U+E001`) are stripped. They are ordinary
  private-use text, so an escape-aware sweep would not notice them, and a forged
  pair in panel content could otherwise claim screen regions from a `sugar-mouse`
  host. Other private-use codepoints — the image markers from `U+E002` onward — pass
  through.
- `CR` and `CRLF` become `LF`, and `TAB` becomes `sugar-core`'s tab stop. A
  carriage return reaching the grid repaints the frame's own rows from column
  zero, which erases borders and spills panel text into neighboring panes.
- Remaining C0 controls and `DEL` are removed. `ESC`, `LF` and `BEL` are spared:
  `ESC` is the feature, `LF` is the line break, and `BEL` cannot be told apart
  from the terminator of a preceding OSC sequence — sweeping it would turn a
  terminated sequence into an unterminated one.
- C1 controls (`U+0080`–`U+009F`) are removed. They are the 8-bit equivalents
  of the escape introducers this sanitizer spares: xterm, VTE and kitty read
  8-bit CSI as `ESC [`, 8-bit OSC as `ESC ]`, and DCS as `ESC P`. One smuggled
  C1 therefore reaches the terminal's parser with full escape authority — and
  even a C1 an emulator ignores still occupies a column the renderer counted
  as zero.
- In a title, `LF` becomes a space: titles paint on one row of the border, and a
  newline there moves the cursor mid-frame.

Two consequences worth knowing. An **unterminated OSC** — or DCS/SOS/PM/APC —
genuinely has no end: the renderer treats the rest of the line as its payload,
exactly as a terminal does, so the sequence swallows the remainder of its row;
sanitize untrusted text rather than relying on the layout to survive it. What it
no longer leaves open is the *emulator's* string state: a run the input never
terminated is emitted with a String Terminator (`ESC \`) appended, so the bytes
that follow it in the frame — the box's own border, a neighboring pane — are
painted instead of eaten, and the frame cache keeps telling the truth about which
cells are on screen (a delta sends only changed cells). That recovery is
automatic, and it repairs state, not lost text; `resetPreviousFrame()` stays the
manual recourse when the terminal's state is suspect for any other reason. And
the hostile-size containment is **fail-soft by design**: the per-cell carry
budget and the pending-escape budget drop the styling bytes past the cap, so an
over-budget payload paints its text with its styling lost. Geometry stays intact — columns,
clipping and the frame are computed from visible width.

## Accessibility and text extraction

- **Delta frames are not a document.** A same-size re-render emits only the cells
  that changed, so capturing a window of output and reading it as text will miss
  most of the screen. To snapshot the grid, call `resetPreviousFrame()` and render
  once more (that frame is a full repaint), or accumulate the frames yourself.
- **Every row is the viewport width in terminal cells**, and rows are
  newline-separated — the last row carries no trailing newline — so
  `explode("\n", $frame)` after peeling the leading `ESC [ 2J` / `ESC [ H` gives a
  rectangular grid. The rectangle is measured in cells, not characters: a wide
  grapheme writes an empty string into each continuation cell, so a row holding
  CJK or emoji is rectangular in cells yet ragged in bytes, and SGR spans ride
  inside the rows until `SugarCraft\Core\Util\Ansi::strip()` reduces them to plain
  text.
- **Framing is not color.** `Border::hidden()` and a borderless layout at
  `withSpacing(1)` draw no visible boundary, so structure is conveyed by position
  alone. If a layout's meaning depends on which box content belongs to, keep a
  visible frame or a title on it.
- **Focus is a frame, not a model.** sugar-panels paints; it has no cursor or
  selection, and it does not decide which panel is active. A host marks the
  active panel with `withFocused(true)`: the frame switches to the focus border
  set (`Border::thick()` by default), so the cue survives without color, and
  `withFocusStyle()` adds a pen on top. `withStyle()` still never reaches a frame.

## Examples

| File | Shows |
|------|-------|
| `examples/basic.php` | Two separate single-level splits — a three-column horizontal row and a two-pane vertical stack, sized by `min*` hints |
| `examples/borders.php` | Every `Border` preset, side by side with their names |
| `examples/nested.php` | A three-level vertical/horizontal/vertical nest — every box is bordered |
| `examples/flex.php` | Fixed sidebar sized by its content plus a growing pane |
| `examples/diff.php` | The stateful loop: full frame, delta frame, resize frame |

```bash
php examples/basic.php
```

Every example is executed by the suite (`tests/ReadmeSnippetsTest.php`), so a
snippet that drifts from the API fails CI rather than misleads a reader.

## Internationalization

sugar-panels emits no user-facing strings, so it ships no translation
surface: the dormant `Lang` facade and its pre-wired `align.*` / `valign.*`
keys — never read by the render path — were dropped in 2026-11 before any
caller landed. A future label UI starts from the shared
`SugarCraft\Core\I18n\Lang` base; the house lookup chain is exact locale →
base locale → `en` → raw key.

## License

MIT

## Credits and inspiration

Upstream: [treilik/bubbleboxer](https://github.com/treilik/bubbleboxer); SugarCraft is developed as a native PHP project.
