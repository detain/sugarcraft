<img src=".assets/icon.png" alt="" width="160">

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-treelist)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-treelist)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-treelist?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-treelist)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

# SugarTreelist

> Formerly published as `sugarcraft/candy-lister` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Lister\` → `SugarCraft\TreeList\`. <!-- @rename-keep -->

sugar-treelist — a PHP port of the `charmbracelet/bubbles/list` rendering surface for terminal UIs, for PHP 8.3+ (naming and tree-gutter context from `treilik/bubblelister`). Renders items with custom prefix/suffix hooks (box-drawing gutters by default), whitespace-faithful word wrap, cursor navigation, and host-driven live filtering.

## Features

- **Customizable Prefixer** — generates per-line prefix strings (1-based line numbers by default, box-drawing borders, tree branches)
- **Customizable Suffixer** — generates per-line suffix strings (status markers, padding)
- **Line wrapping** — items wrap to multiple lines within a fixed viewport width, whitespace-faithfully (indentation and inter-word runs survive)
- **Cursor navigation** — current item highlighted with configurable style
- **Viewport awareness** — fixed-height rendering via `withViewport()`; `withCursorOffset()` controls the context gap kept above the cursor (render-clamped so it can never exceed the viewport)
- **`Stringable` items** — any PHP object with `__toString()` or `Stringable` works as a list item
- **Plain-string intake** — every item door (`withItem()`, `withItems()`, `withItemsFromArray()`, `find()`) accepts `string|\Stringable` and normalizes internally; `null`/bool/int/float are refused with an `InvalidArgumentException` naming the offender's `get_debug_type()` (never silently cast to `''`/`'1'`/`'2.5'`). The other half of that name splits by **polarity**: a *batch* door reports the rejected element's *position* (`withItems()` → `argument #2`, `withItemsFromArray()` → `element 1`), while a *scalar* door has no position to report and says `the value` instead (`withItem()`, `find()`). `StringItem` remains for typed slots and explicit adapters.
- **`LessFunc` / `EqualsFunc`** — plug-in sorting and equality comparison
- **Fuzzy matching** — `FuzzyMatch` scores candidates by delegating to sugar-fuzzy's `SmithWatermanMatcher` (SSOT — see [Deprecation & delegation](#deprecation--delegation))
- **Filter state machine** — `withFilterFn()` / `withoutFilter()` with `FilterState` enum tracking (unfiltered / filtering; `filterState()` returns `null` on a never-filtered model — `withoutFilter()` on an already-unfiltered one is a zero-clone no-op that establishes no state, sugar-treelist-036); a filter is a live view, mutations project through it. `withFuzzyFilter()` / `withoutFuzzyFilter()` are the fuzzy search door over the same machinery
- **Delta rendering** — `view()` emits a full frame first, then repaints only the rows that changed; `resetPreviousFrame()` forces a repaint and `renderFrame()` skips the bookkeeping entirely (see [Delta rendering](#delta-rendering))
- **Optional cursor key map** — the `KeyMap` VO (defaults `up`/`k`, `down`/`j`, `pgup`, `pgdn`, `g`, `G`) plus `Model::handleKey(KeyMsg)` replace the switch every TEA host hand-rolls; rebind/disable at the VO doors, adoption optional, the loop stays host-side (see [Key map](#key-map), sugar-treelist-013)

## What this lib does NOT port

`charmbracelet/bubbles/list` (and its ancestor `treilik/bubblelister`) carry
UI machinery this renderer deliberately leaves to the host:

- **Title / Description / StatusMessage blocks** — the list is a renderer,
  not a panel; the chrome around it belongs to the host's own `view()`.
- **The pagination indicator** — scroll state is derivable (`cursorIndex()`
  over `length()`); per-row decoration is the suffixer's job.
- **`SetFilterText` and the filter input line** — filtering here is a live
  view through `withFilterFn()` / `withFuzzyFilter()`; the host owns the text
  box whose keystrokes feed those doors.
- **`FilterValue()` on `Item`** — upstream items can carry searchable text
  that differs from their display text (match-on-path, show-label). That
  indirection is not ported: filters here see the item's display string.
  Field-search is a `withFilterFn()` projection — match the predicate
  against the searchable fields (sugar-treelist-048).
- **Multi-select (`Select`/`Deselect`/`SelectAll`/`ToggleSelected`,
  `SelectedItems()`, `Multiselect(bool)`)** — none of it is ported: this is a
  single-cursor model. Hosts wanting checked lists keep the selection beside
  the renderer, as a set keyed on `itemIds()`/`find()` (sugar-treelist-049).
- **`Reverse()`** — one sort door instead of two mutually-contradicting
  states: pass your own `LessFunc`, or reverse the array before
  `withItemsFromArray()`.
- **`InsertItem` / `CopyItem`** — PHP lists round-trip arrays; rebuild the
  sequence and hand it to the intake doors (`withRemovedItem()` did port, as
  a fluent clone-returning leg).

The gaps are correct-by-thesis: `bubbles/list` is a full `tea.Model` with
input handling baked in, while sugar-treelist is the rendering half — the
loop stays outside by design. Dated flip (sugar-treelist-013, 2026-12-21):
the cursor key-map **VO** is now ported — `KeyMap` + `Model::handleKey()`
(see [Key map](#key-map)) — while the full `Update` loop is still
host-side: the map translates keys the host hands it and never owns the
queue. The rest of this list stays as written (see
[Cursor & navigation API](#cursor--navigation-api)).

## Where it fits / what to use instead

sugar-treelist is a **stand-alone renderer**: it owns no event loop, binds no
keys by default (an optional [`KeyMap`](#key-map) can carry the cursor
chords, but the host still decodes and hands over each key), and carries
**zero in-repo dependents** — measured across this monorepo,
nothing outside `sugar-treelist/` requires it or imports its namespace (the
root manifest's entry is monorepo wiring, not a consumer). Its one sibling edge
points the other way: the fuzzy leg delegates to sugar-fuzzy, reciprocally
documented under [Deprecation & delegation](#deprecation--delegation). A host
that wants a decorated list therefore brings the loop, the key bindings and the
chrome around it, and takes only the row layout from here.

When the shape you need is not "a flat list wearing a tree gutter", one of
these siblings is the right tool:

- **A real expand/collapse hierarchy** → `SugarCraft\Dashboard\Components\Tree\Tree`
  (sugar-dashboard): nodes that carry children, depth indentation, branch and
  end markers, collapsible state. sugar-treelist's gutter is decoration over a
  **flat** item list — tree structure is yours to encode as leading whitespace
  in the item text, and the renderer never collapses or expands a branch.
- **A fuzzy finder / quick-pick overlay** → sugar-quickpick: it owns the filter
  input line, the ranked candidates and the overlay placement over a live
  background view. Filtering here is a *live view* through
  `withFilterFn()` / `withFuzzyFilter()`; the text box whose keystrokes feed it
  stays the host's (see [What this lib does NOT port](#what-this-lib-does-not-port)).
- **A multi-column data grid** → sugar-table: per-column widths, sorting,
  pagination, frozen columns and multi-row selection. Mind the honest boundary
  — sugar-table has **no tree mode**; its hierarchy affordance is expanding a
  row into a full-width detail line (`withExpandedRows()`), not nesting
  children. Reach for it when the data is tabular, not when it is hierarchical.

## Install

```bash
composer require sugarcraft/sugar-treelist
```

## Quick Start

```php
use SugarCraft\TreeList\Model;

// Model::tree() = new() + the Default prefixer/suffixer pair: a ╭ ├ ╰
// join column, 1-based line numbers and a visible > cursor marker. Plain
// new() stays deliberately undecorated for custom-gutter consumers, and
// withTreeDefaults() picks the pair up mid-chain.
//
// Fluent setters RETURN NEW Models — rebind (or chain); instances are
// immutable as far as data goes — but view()/resetPreviousFrame() mutate
// the delta-render row memo in place (see Delta rendering), and two no-op
// doors skip even the clone: withoutFilter() with no filter installed, and
// withSorted() with no lessFunc installed, return $this itself (identity, not a
// fresh copy — see Filter state machine).
$model = Model::tree()
    ->withWidth(80)
    ->withHeight(24)
    ->withItemsFromArray(['First item', 'Second item', 'Third item']);

echo $model->view();
// Renders the list with a ╭ ├ ╰ box-drawing gutter, 1-based line numbers, and > cursor marker
```

Navigating that list from the host's key loop is where the boilerplate
lives. The counter-example — the switch every TEA host re-implements:

```php
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\TreeList\Model;

function update(Model $list, KeyMsg $msg): Model
{
    return match ($msg->string()) {
        'up', 'k'   => $list->withCursorUp(),
        'down', 'j' => $list->withCursorDown(),
        'pageup'    => $list->withCursorPageUp(),
        'pagedown'  => $list->withCursorPageDown(),
        'g'         => $list->withCursorToStart(),
        'G'         => $list->withCursorToEnd(),
        default     => $list,
    };
}
```

The optional `KeyMap` VO carries that table as data, so the switch
collapses to one door (sugar-treelist-013):

```php
use SugarCraft\TreeList\{KeyMap, Model};

$list = $list->withKeyMap(KeyMap::new()); // up/k, down/j, pgup, pgdn, g/G

function update(Model $list, KeyMsg $msg): Model
{
    return $list->handleKey($msg); // routes the cursor keys; any other key returns $list unchanged
}
```

Nothing loop-like enters the lib either way: `handleKey()` translates the
`KeyMsg` the host already decoded, calls the same `withCursor*()` doors,
and returns a Model — no Msg dispatch, no `Cmd` (see
[Key map](#key-map) for rebinding, disabling and the matching rule).

### Naming: `with*` everywhere

Clone-returning setters are named `with*()` (the house fluent vocabulary — a
`with*()` call that is not rebinded is as loud as a forgotten assignment can
be, and `set*()` on an immutable value would lie about what it does). The
older `set*()`/`add*()`/`cursor*()` spellings survive as **one-way deprecated
aliases** delegating to their `with*()` canonicals (`setWidth()` →
`withWidth()`, `addItem()` → `withItem()`, `cursorUp()` → `withCursorUp()`,
and so on for the full surface); they return a new Model and leave the
receiver unchanged, exactly like the canonicals. The verb trio `removeItem()`
/ `clear()` / `sort()` joined that roster behind `withRemovedItem()` /
`withCleared()` / `withSorted()` (sugar-treelist-042) — the same one-way
deprecation, the same delegation. The aliases are removed in
2.0.0 — write new code against `with*()`.

One **parameter** is on that deprecation path without an alias beside it:
`view(?LoggerInterface)` is the one bespoke argument shape on a surface of
no-arg accessors and `with*()` doors (sugar-treelist-043). Its canonical is
`withLogger()` — install the sink on the model, call `view()` bare. The
parameter still works and, at the call, still **overrides** the carried logger
(the carried one is the fallback, never a second sink); the parameter is removed
in 2.0.0, `view()` itself is not. `renderFrame()` takes no parameter at all, so
it always reports through the carried logger.

## Item Types

**Note:** Item values are rendered through the library frame choke
(`Model::sweepForFrame`: sugar-core `Sanitize::untrustedForMarkedFrames` plus a
CR→LF fold): C0/C1 control bytes, DEL, any ANSI embedded in the item text, and
mouse-zone sentinels (U+E000/U+E001) are stripped at render time, and carriage
returns become line breaks (content splits, never overwrites) — item content
can forge neither a frame nor a click zone. Malformed UTF-8 is repaired at the
same choke before any grapheme-aware step: each invalid byte subsequence
becomes one `?` cell (well-formed text is untouched), so short and over-long
damaged values take the same path and a damaged word never collapses to a
silently empty row. The repair glyph is *guaranteed*, not ambient: the
conversion arms `mb_substitute_character(63)` for its own duration and
restores whatever the host had, so the one-cell `?` holds even in a process
configured for `long` (U+FFFD, 2 cells) or `entity` (`&#65533;`, 8) — the
clamp math that sizes a replacement as one cell never has to trust the
machine's ini (sugar-treelist-035). The only styles that reach the
output are the SGR parameters you pass to
`withLineStyle()`/`withCurrentStyle()` — each is sanitize-then-reject: leading
escape/`[`/`m` decoration bytes are trimmed before the `[0-9;]` gate, so a
style like `m1;3` is repaired to `1;3` and accepted, while anything else that
survives the trim is refused (no escape bytes can ever ride through), and the
`DefaultPrefixer`/`DefaultSuffixer` glyph knobs refuse control bytes at init.
The library emits no colour of its own: all styles are caller-supplied — pass
empty style strings to emit no colour (sugar-treelist neither reads nor acts on
the `NO_COLOR` variable).

```php
// Plain strings are first-class item values — the intake doors normalize
// them to StringItem internally (see Plain-string intake above).
$model = $model->withItem('Plain string item');

// Any Stringable object
class MyItem implements \Stringable {
    public function __toString(): string { return 'Formatted item'; }
}
$model = $model->withItem(new MyItem());
```

## Custom Prefixer

`DefaultPrefixer` renders the box-drawing gutter and has knobs. The safe door
is the fluent `with*()` setter family — each returns a configured **clone**
to attach:

| Knob (the safe door) | Deprecated field | Default | What it controls |
| --- | --- | --- | --- |
| `withFirstSep()` | `$firstSep` | `╭` | top corner (first item) |
| `withSeparator()` | `$separator` | `├` | middle join (items between the ends) |
| `withLastSep()` | `$lastSep` | `╰` | bottom corner (last item) |
| `withSeparatorWrap()` | `$separatorWrap` | `│` | continuation rows of a wrapped item |
| `withCurrentMarker()` | `$currentMarker` | `>` | marks the current item |
| `withEmptyMarker()` | `$emptyMarker` | ` ` (one space) | non-cursor rows |
| `withNumber()` | `$number` | on | toggle the number column — its field width is derived from the largest number the pass renders, so columns stay aligned past nine items |
| `withNumberRelative()` | `$numberRelative` | off | number as each item's unsigned distance from the cursor: 2 1 0 1 2 |
| `withNumberZeroBased()` | `$numberZeroBased` | off | opt back into the legacy 0-based absolute index — by default the column prints 1-based ordinals: the first row is `1` |
| `withPrefixWrap()` | `$prefixWrap` | on | continuation rows use `separatorWrap` instead of the join glyph |

Glyph strings are validated — control bytes and malformed UTF-8 are refused
at the setter door and again at init. The listed fields stay public and
writable for upstream Go exported-struct parity, but every one of them is
**`@deprecated`** in the source, and for good reason — the field write is
the hazard counter-example, the cross-fork mutation story: the prefixer
instance is **shared** by every model fork attached to it, so writing a
field mutates all of those models at once (cross-clone coupling), silently
breaking the immutable fork-tree the Model upholds:

```php
$prefixer = DefaultPrefixer::new();
$m1 = $m1->withPrefixer($prefixer);
$m2 = $m2->withPrefixer($prefixer); // same instance attached to both forks

$prefixer->firstSep = 'X';           // HAZARD: mutates BOTH forks at once
$m1 = $m1->withPrefixer($prefixer->withFirstSep('X')); // SAFE: a configured clone
```

Prefer the `with*()` door; the field path is a dated parity exemption
(sugar-treelist-007) that turns readonly at 2.0.0. The join glyph follows
the item's **position in the list**, so the gutter reads as a tree — the list
itself stays flat: tree structure is yours to encode as leading whitespace in
the item text, which survives the whitespace-faithful wrapper verbatim.
`DefaultSuffixer::withCurrentMarker()` (default `<`; its `$currentMarker`
field is the same deprecated parity door with the same cross-fork hazard)
marks the cursor row.

The composed row anatomy, stock knobs (numbers print 1-based ordinals;
`╭`/`├`/`╰` follow each item's position in the rendered list; a wrapped item
continues under a separatorWrap `│` with no number and no marker):

```text
╭ 1 > cursor row content            <   marker '>' and suffix '<' on cursor
│     wrapped continuation              rows only; continuation rows lead │
├ 2   a middle item                       
╰ 3   last item, no suffix                

 ╰─┬─╯ └┬┘ └──────────┬───────────┘ └┬┘
   │   │              │              └ suffixer currentMarker '<'
   │   │              └ content padded to the viewport width
   │   └ marker: currentMarker '>' or a space on other rows
   └ join glyph (╭ first / ├ middle / ╰ last) + space
 number column (field width = widest printed ordinal) + space
```


Guide the cursor with text, not colour alone. Keep a marker glyph
(`$currentMarker`, or your suffixer's) so position survives monochrome
terminals and screen readers — relying on `withCurrentStyle()`'s colour by
itself is a WCAG 1.4.1 (use of colour) warning; if you do style-only, add a
redundant cue. Passing `''` to any glyph knob drops that decoration (control
bytes are refused loudly, empty is not). `lines()` never deltas, but it styles
exactly per configuration: every row leaves `renderItem()` through
`Model::applyStyle()` whenever its knob is non-empty — `withCurrentStyle()` on
the cursor item's rows, `withLineStyle()` on every other row — so a styled list
hands out SGR-wrapped rows, not plain text. The full plain-text mode is three
steps, not one: `withLineStyle('')` + `withCurrentStyle('')` + `lines()`. With
both knobs cleared the rows carry no escape byte at all, and `lines()` is the
right reader for assistive and scripted-output hosts.

To implement the contract yourself:

```php
use SugarCraft\TreeList\{Prefixer, Model};
use SugarCraft\Core\Util\Width;

$model = $model->withPrefixer(new class implements Prefixer {
    public function initPrefixer(
        \Stringable $value, int $currentIndex, int $cursorIndex,
        int $lineOffset, int $width, int $height, int $totalItems
    ): int {
        return Width::string('• '); // widest emission, measured — see below
    }
    public function prefix(int $currentLine, int $totalLines): string {
        return $currentLine === 0 ? '• ' : '  ';
    }
});
```

Return the **cell width your `prefix()` can emit** (here: `Width::string('• ')`,
the widest of the two strings) — the Model subtracts the declared reservation
from the content budget verbatim and never re-measures the emitted prefix, so
a `return 0` for a two-cell gutter reproduces ragged, over-wide rows. Prefer
measuring with `Width::string()` over typing the number by hand:
East-Asian-Ambiguous glyphs (`•` `★`, and the stock gutter set `╭ ├ ╰ │`) are
1 cell under this measure but 2 on a host that applies the Ambiguous-in-CJK
doubling a GNU `wcwidth` table does, and a hand-computed reservation silently
desyncs from the renderer there. So the shipped `DefaultPrefixer` is safe at
its defaults because one oracle prices its gutters the same way twice — not
because box-drawing glyphs are wide-proof: they are themselves EAW=A, and on a
host that disagrees with the oracle they paint 2 cells where 1 was reserved.
Nor does sitting outside the ambiguous class make a typed number safe: `☰`
(U+2630, EAW=Neutral) still costs 2 cells here, on a wide leg of the policy.
Measure anything you are not certain of. An emitted prefix wider than
its reservation no longer overruns the viewport — every assembled row is
clamped to it — but the clamp is a safety net, not a budget: the overflow is
lost to the eye.

## Custom Suffixer

```php
use SugarCraft\TreeList\{Suffixer, Model};

$model = $model->withSuffixer(new class implements Suffixer {
    public function initSuffixer(
        \Stringable $value, int $currentIndex, int $cursorIndex,
        int $lineOffset, int $width, int $height
    ): int {
        return 0;
    }
    public function suffix(int $currentLine, int $totalLines): string {
        return '';
    }
});
```

Returning `''` from `suffix()` means *no suffix and no padding* on that line —
the reserved width is still subtracted from the content budget on every line,
but only a non-empty return is right-aligned, measured from the actual widths
of that row's prefix, content, and suffix, so the marker lands flush at the
viewport edge. Reserve the width your widest real suffix needs: a return
wider than the reservation can no longer overrun the viewport — every
assembled row is clamped to it, with the suffix giving cells first, then the
prefix, and only a spent gutter making the item content fall (a hostile
gutter degrades its own leg instead of corrupting sibling panes).

## Viewport

Set the rendering viewport dimensions before calling `view()`:

```php
$model = $model->withViewport(80, 25);     // or withWidth(80)->withHeight(25)
$model = $model->withCursorOffset(3);
$model = $model->withLineOffset(5);
$model = $model->withWrap(2);
```

| Setter | What it controls |
| --- | --- |
| `withCursorOffset(n)` | context gap kept **above** the cursor at the viewport top (render-clamped to `height - 1`) |
| `withLineOffset(n)` | context value reported to `initPrefixer()`/`initSuffixer()` for relative markers — not the viewport anchor, not a scroll budget |
| `withWrap(n)` | per-item displayed-row cap — `0` means **no per-item cap**; rows still stay bounded by the viewport height |

Geometry setters reject negative values and dimensions beyond the
`MAX_DIMENSION` cap; the `MAX_TOTAL_CELLS` area cap applies to the viewport
(width × height) only. Zero is accepted at set time for every knob; a zero
viewport dimension is refused loudly at render, while zero
`cursorOffset`/`lineOffset` are legal steady states and zero `wrap` means no
per-item cap. `withCursorOffset` is additionally **clamped at
render** to `height - 1`, so it can never ask for more context rows than the
viewport has. Scrolling uses a scroll-end clamp: near the bottom of the list
the window slides back so the frame stays full and the cursor row is always
inside it — short lists simply show everything.

One width-corner contract (sugar-treelist-039): a single grapheme wider
than the whole content column cannot be split. A pre-clamp build let such a
row overflow the viewport; the row clamp then turned it into a silently
EMPTY row — data loss. The shipped rule is strict substitution: eaten
content always leaves a 1-cell `?` marker, so the geometry holds and the
row is never blank without cause.

### Per-item render budget

One item value cannot make a frame scan unbounded text. The renderer reads at
most a `min(Model::MAX_ITEM_RENDER_BYTES, rowCap × (contentWidth + 1) + 1)`-byte
window of the repaired value, where `rowCap` is `withWrap(n)`'s `n` when the
per-item cap is on and the viewport height otherwise: every displayed cell
costs at least one raw byte (UTF-8 repair,
sanitize and the CR→LF fold never grow a value), so that window is provably
large enough for anything the frame could show, and `MAX_ITEM_RENDER_BYTES`
(`262_144`) is the fixed ceiling that stops a huge viewport from widening the
scan past a constant. Bytes outside the window are dropped, and the drop is
loud rather than a silent prefix: `list.render_truncated` (`… (item truncated)`
in English) takes the last row the item may occupy. Two shapes are worth
knowing before you assert on them. First, the **row budget**, not the byte
ceiling, is what usually trips it: in a gutterless 20-wide, 2-row viewport the
window is 43 bytes, so a 40-byte value renders whole and a 44-byte one is
truncated — both far under `262_144`. Second, the marker takes a row of its
own whenever the item has more than one to give; a one-row budget
(`rowCap === 1`) clips the value instead and rides the marker inline on that
same row, so the announcement never erases the only content the item was
allowed. A column too narrow to hold the marker beside anything falls back
to the clamped marker alone.

### Resize wiring

The lib never queries the terminal itself — geometry is host-fed by design.
The responsive contract is one step per resize: re-read the size, re-clone
the viewport, render:

```php
use SugarCraft\Core\Util\Tty;

$tty  = new Tty();                   // facade over the platform TTY backends
$size = $tty->size();                // @return array{cols: int, rows: int}
$model = $model->withViewport($size['cols'], $size['rows']);
echo $model->view();                 // the frame after a dimension change is a full repaint
```

Inside a sugar-core `Program` there is no poll to write: the runtime emits
`SugarCraft\Core\Msg\WindowSizeMsg` (public readonly `$cols`/`$rows`) once at
startup and again on every resize (SIGWINCH on POSIX), so the host re-clones
from the message in `update()`:

```php
if ($msg instanceof WindowSizeMsg) {
    $this->model = $this->model->withViewport($msg->cols, $msg->rows);
}
```

Three properties of the shipped doors make this wiring coherent without extra
bookkeeping:

- `withViewport(int $width, int $height): self` returns a new instance and
  validates both axes at the door (`MAX_DIMENSION` per axis, `MAX_TOTAL_CELLS`
  for the product), so a resize into an absurd size throws
  `InvalidArgumentException` instead of corrupting a frame — clamp odd values
  host-side before cloning them in.
- `view()` detects the dimension change itself and drops the row memo, so the
  next frame is always a full repaint. You do **not** need
  `resetPreviousFrame()` for a plain resize — it stays necessary only for the
  fork-switch and out-of-band-write cases documented under Delta rendering.
- The cursor is an **item index**, not a row position, and the scroll window
  is recomputed from it at every render (the scroll-end clamp above), so a
  resize never drops the selection: a narrower or taller viewport re-anchors
  the window around the same item.

## Filtering

Attach a filter function to narrow the visible items. The model tracks filter state via the `FilterState` enum; `filterState()` is `null` on a fresh model and becomes an explicit state only when a door actually changes filtering: `withFilterFn()` / `withFuzzyFilter()` record `filtering`, and `withoutFilter()` records `unfiltered` **when it clears a real filter** — called on an already-unfiltered model it is a zero-clone no-op that leaves `filterState()` `null` (sugar-treelist-036; semantically a never-filtered list is unfiltered, it just carries no recorded state yet):

```php
use SugarCraft\TreeList\{Model, FilterState};

// Start with a list — the batch door is one clone for the whole set, and
// plain strings are first-class item values.
$model = Model::tree()
    ->withWidth(80)
    ->withHeight(24)
    ->withItemsFromArray(['apple', 'banana', 'cherry', 'apricot', 'blueberry']);

// Filter to items starting with "a"
$filtered = $model->withFilterFn(
    fn(\Stringable $item) => stripos((string) $item, 'a') === 0
);
// filterState is now FilterState::filtering

echo $filtered->length(); // 2 (apple, apricot)
echo $filtered->view();

// Remove filter and restore original items
$restored = $filtered->withoutFilter();
// filterState is now FilterState::unfiltered
echo $restored->length(); // 5
```

Filter state transitions (the `unfiltered` from-state is the state once `withoutFilter()` has been called at least once — see the null note above):

| From | To | Trigger |
|------|----|---------|
| `unfiltered` | `filtering` | `withFilterFn()` called (filter applied, items reduced) |
| `filtering` | `unfiltered` | `withoutFilter()` called (original items restored) |

Both halves of that law carry one exception to the rebind rule:
`withoutFilter()` on a model that has **no filter installed** is an identity
no-op — it returns `$this` itself, minting no clone — and `withSorted()` with **no
`lessFunc` installed** likewise hands back `$this` (a silent no-ordering
pass, not an error). Rebinding stays correct in every case; identity-aware
callers just see the same object on those two no-op paths. The identity arm
establishes no state either: `withoutFilter()` on a never-filtered model
leaves `filterState()` `null` — the zero-clone path is a documented perf
choice, not a state-establishing call, so a host reading
`filterState() !== null` as "the app has touched filtering" must count an
effective clear-all among the untouched shapes (sugar-treelist-036).

The machine is deliberately two cases. Upstream (lipgloss bubbles) models a
third `FilterApplied` state bridging "a predicate is installed" and "it has
been run over the authoritative storage" — a window that exists there because
filter-aware mutations can land on the *view* instead of the full list. This
port keeps the pristine list as the single authoritative storage and
re-derives the projection on every mutation (the live-view law below), so
configuration and application are the same clone transition: `filtering` says
both, `unfiltered` says neither, and a third state would describe no
behavior. `withoutFilter()` therefore restores the complete pristine list —
including any items appended, removed, or re-sorted while filtering.

Filtering down to zero is a distinct visible state (sugar-treelist-018):
while `filterState()` is `filtering` and the projection is empty,
`view()` / `renderFrame()` paint `list.no_matches` — or, when the model
knows the query, `list.no_matches_query` echoing it (`filterQuery()` is
that knowledge: the string set by `withFuzzyFilter()`, `null` for a
hand-wired `withFilterFn()` predicate, which has no query to name) —
instead of the `list.no_items` sentence, which stays reserved for a
truly-empty dataset. A user can tell a too-tight filter from a broken
dataset, and the echoed query is the hint to widen it.

A filter is a **live view**, not a one-time snapshot: while filtering,
`withItem()`/`withItems()`/`withItemsFromArray()`/`withRemovedItem()`/`withItemsRemoved()`/`withCleared()`/`withSorted()`
all act on the authoritative list and the projection is re-derived immediately
— added items appear when (and only when) the predicate accepts them, removals
stick, and lifting the filter with `withoutFilter()` reveals exactly the
mutations that happened underneath. `withRemovedItem()` re-anchors the cursor by
item **identity**: it stays on the same logical item it was on (clamping only
when that item was itself removed), and an out-of-range index throws
`OutOfBoundsException` with the same message bytes as `itemAt()` —
`tryRemoveItem()` is the `try*` sibling returning `null` on a legitimate miss
(sugar-treelist-009: the silent no-op let an off-by-one after post-filter
projection math delete nothing invisibly). Narrowing or lifting the filter
does the same — `withFilterFn()` and `withoutFilter()` keep the selection on
the item it was resting on whenever that item survives (stays visible, or
comes back); the cursor only falls back to position-clamping when the selected
item itself is filtered out. Appending into a live filter with one `withItem()`
call per item re-derives the whole projection every time (quadratic for a
streaming result set) — batch with `withItemsFromArray()`/`withItems()`, which
re-apply once per call. Removals carry the identical COST NOTE
(sugar-treelist-033): each `withRemovedItem()` under an active filter pays an id
scan of the pristine list plus a full projection re-derivation, so removing k
rows one at a time is Θ(k·n). The shape that needs the batch door is a subtree
reconciliation — the tree redrew under a filtered view and 200 of the 5000
visible rows are gone — where a host hands the whole visible-index set to
`withItemsRemoved()` in one call: ids are collected once, the pristine list is
filtered once, the projection re-derives once (at most four full walks no
matter how many rows go, pinned through the predicate-walk seam). Out-of-range
or non-int indices in a batch throw before anything is removed.

Fuzzy search as the user types is one door — no hand-wired matcher, no
capture closure to re-wrap per keystroke:

```php
$searching = $model->withFuzzyFilter('ap');       // apple, apricot (coverage rule)
$narrower  = $searching->withFuzzyFilter('apic'); // apricot only
$widened   = $narrower->withFuzzyFilter('ap');    // apple + apricot again —
                                                  // re-projected from the pristine list
$restored  = $widened->withoutFuzzyFilter();      // all five items
```

`withFuzzyFilter()` keeps an item only when every query character appears in
it **in order** (full-query coverage — a stray shared letter is not a match),
and an empty query clears the filter. Like `withFilterFn()` it is a live view:
each call re-derives the projection from the whole original list, which is
what makes typing and backspacing behave correctly. Matching is not ranking —
survivors keep list order; use `FuzzyMatch::match()` directly when
score-descending order is the product requirement. Upstream's `FilterValue()`
indirection is not ported: filters here see the item's display string — for
field-search parity, project the searchable text in a `withFilterFn()`
predicate.

## Fuzzy Matching

`FuzzyMatch` ranks candidates by Smith-Waterman local-alignment score. It is a
thin delegating shim: the DP core lives in sugar-fuzzy's `SmithWatermanMatcher`
(SSOT), and this class keeps sugar-treelist's own public contract —
`\Stringable` items and input-order tiebreak on equal scores (intentionally
*not* `SmithWatermanMatcher::matchAll()`, whose haystack-ascending tiebreak
would reorder equal-score items). The tiebreak is carried structurally: each
hit keeps its input position through the sort (PHP's `usort` is unstable), and
duplicate strings collapse to one scoring pass, so equal scores always mean
"input order", with or without repeats:

```php
use SugarCraft\TreeList\FuzzyMatch;
use SugarCraft\TreeList\StringItem;

$matcher = new FuzzyMatch();

// Score a single candidate
$score = $matcher->score('april', 'apricot'); // 27 (consecutive match bonus applied)

// Filter and rank a list of items
$items = [
    new StringItem('April'),
    new StringItem('September'),
    new StringItem('June'),
    new StringItem('July'),
    new StringItem('November'),
];

$results = $matcher->match('sep', $items);
// Returns [ [StringItem('September'), 19], ... ] sorted by score descending

// Threshold and limit (pass-throughs to the SSOT's batch door):
$real = $matcher->match('sep', $items, minScore: 8, limit: 5);
// Only September survives — April/June/November aligned at 3 on a stray letter.
```

**Score guidance.** Local alignment rewards *any* in-order letters, so an
incidental hit is not zero: on the canonical profile a single stray character
scores `matchScore` (3), a two-letter adjacent hit scores 11, and a real
substring lands at 19-27. A `qqzzrr` typo still paints every item containing
one `q` or `z` at score 3 under the default threshold. For typo-tolerant
search on the canonical weights, `minScore: 8` is the measured junk line:
it clears every single-letter alignment while keeping genuine multi-letter
hits. Raise it further when short queries look noisy, or use strict mode
below, which refuses the alignment shape outright rather than reweighting it.

**Tie order.** Equal scores keep input order — nothing ranks above a real hit
because it came first, but a page of same-scored items renders in list order,
so put items in the order you want ties to surface in (favourites first).

**Strict mode (full-query coverage).** `withStrictMode()` keeps a candidate
only when *every* query character appears in it in order: `bxz` no longer
"matches" `abcdef` on its lone `b`, while `gst` still matches `git status`.

**Candidate cap (DoS guard).** sugar-fuzzy caps input lengths
(`SmithWatermanMatcher::DEFAULT_MAX_QUERY_LENGTH` /
`DEFAULT_MAX_CANDIDATE_LENGTH`). Over-cap input is aligned on its **prefix**
on the same score scale as every other item, so a very long candidate ranks
consistently with short ones. The trade-off: **text that exists only past the
candidate cap is not searched.** The candidate side of the cap is tunable
(`withCandidateCap(int $characters)`, also settable through the constructor);
both knobs survive `withProfile()`.

**Knobs and pruning.** The constructor takes `($profile, $maxCandidateLength,
$strictMode)`; `withCandidateCap()`, `withStrictMode()` and `withProfile()`
return tuned copies; `candidateCap()` / `isStrictMode()` report them; and
`matchGenerator(...)` yields the same ranked pairs as `match(...)`. Passing
`minScore` through the SSOT batch door means its ceiling prune fires: a
candidate whose best attainable score provably cannot reach the threshold is
skipped without paying for the quadratic alignment (measured: 20 001 mostly
duplicate short items, `match('ab')` default = 311 ms with 20 001 hits vs
`minScore: 17` = 68 ms with none — the prune plus the unmaterialised hit list).

**Narrow-first recipe (measured).** Full scoring is ~63 µs/item: an 8 000-item
palette costs ~430 ms per keystroke through `match()` alone, and a `withFuzzyFilter`
over the same corpus re-projects in ~85 ms (coverage refusals exit before the
DP). For very large lists, pre-screen with a cheap `str_contains` pass and
fuzzy-rank only the survivors:

```php
$needle = 'stat';
$survivors = [];
foreach ($items as $item) {
    if (stripos((string) $item, $needle) !== false) {
        $survivors[] = $item; // the contiguous core at least appears
    }
}
$ranked = $matcher->match($needle, $survivors); // 8 000 items: 430 ms -> 80 ms measured
```

The trade-off is recall: scattered in-order alignments (`gst` → `git status`)
never survive a `str_contains($needle)` pre-screen — pre-screen on a core that
real hits contain contiguously, or drop the pre-screen and pay the scan.

**Filtering a Model as the user types** is `withFuzzyFilter()` (the coverage
rule, re-projected from the pristine list per call); see [Filtering](#filtering).

### Match positions and highlighting

Upstream also carried per-candidate matched indexes on its ranks and echoed
them back as highlighted filter results (the `Rank{Index, MatchedIndexes}` +
`MatchesForItem` filter-aware-rendering leg). That leg is not part of this
port: `FuzzyMatch::match()` reports `[item, score]` pairs only. Hosts that
want the matched runs styled have the pieces in the sugar-fuzzy sibling —
`SmithWatermanMatcher` hands back `MatchResult` objects carrying the indexes,
and `SugarCraft\Fuzzy\Highlighter` wraps matched runs in a caller-supplied
styler. Placing that inside the list's gutters is host-side work — and note
the render choke sanitizes SGR embedded in item values (see Item Types), so
paint highlights with styles at render time (styled gutters, per-row
`withLineStyle()`), never as raw escape bytes inside the text.

## Deprecation & delegation

This lib is a façade over [sugar-fuzzy](https://github.com/sugarcraft/sugar-fuzzy)
for fuzzy scoring (reciprocally documented in sugar-fuzzy's README):

- `SugarCraft\TreeList\ScoringProfile` is a **`@deprecated` `class_alias`** to
  sugar-fuzzy's `SugarCraft\Fuzzy\ScoringProfile` — the single source of truth.
  It is aliased, not subclassed, so `new FuzzyMatch(ScoringProfile::strict())`
  hands the SSOT matcher an instance it accepts natively.
- `SugarCraft\TreeList\FuzzyMatch` is a **thin delegating shim** over
  `SmithWatermanMatcher` (keeping sugar-treelist's own `\Stringable`-item
  contract and input-order tiebreak, plus the prefix-alignment cap behaviour
  documented above). Its `?ScoringProfile` constructor parameter and
  `withProfile()` exist for migration only — because the alias is the same
  class, sugar-fuzzy's own profile passes straight through; new code depends
  on `SugarCraft\Fuzzy\` directly.

**New code should depend on `SugarCraft\Fuzzy\*` directly** and use
`sugar-fuzzy`'s `SmithWatermanMatcher` / `ScoringProfile`; the re-exports here
exist only for back-compat.

## Delta rendering

`Model::view()` keeps a memo of the rows it emitted last time
(`?list<string> $previousRows` — styled row text, one entry per emitted frame
line). The first render emits a full frame; each later render compares rows one
by one and repaints **only the changed rows**, each addressed absolutely: one
cursor-position before the row's own bytes and one erase-line after them.
Intra-frame rows are joined with bare `\n` (no carriage return), relying on the
host terminal's `ONLCR` mapping to wrap each line — the same convention the
full frame uses — but the LAST written row of every frame carries no trailing
`\n`: a full-height list leaves the terminal's last row unterminated by design.
Rows are addressed absolutely, so the next frame re-homes via CUP wherever the
cursor sits, while a trailing `\n` emitted ON the terminal's bottom row would
scroll the whole painted frame up one line and drop its first row off-screen.
Unchanged rows cost nothing; a changed row costs its own content plus a fixed
addressing overhead. A resize, a filter transition, `resetPreviousFrame()`, or a failed
frame clears the memo and forces the next `view()` to emit a full repaint.

**Counter-example — the memo is state, so `view()` is not a snapshot:** a second
identical `view()` returns only deltas (an unchanged second frame is the empty
string), so asserting on `view()` twice, or concatenating several `view()` calls
into one string, tests the renderer's memory instead of the frame. Use
`renderFrame()` for snapshot composition: it returns the full frame on every
call — byte-identical to what a cold `view()` paints — and it neither reads nor
writes `previousRows` / `prevWidth` / `prevHeight`, so no earlier paint can
change its answer and it cannot corrupt the delta a later `view()` diffs
against. That is the right door for a test, a string buffer or a docs snippet;
it is the wrong door for a live loop, where it re-transmits the whole viewport
on every tick.

**Placement constraint:** a delta row opens with `CSI <row>;1 H`, so the delta
addresses the **screen from its top-left origin** — frame row 1 is terminal row
1, not the first row of the pane the host parked the list in. A host that paints
anything above the list (a header, a status line, sibling chrome in a stacked
layout) must not let `view()` emit a delta at that position: read `lines()` and
write the rows itself, or call `resetPreviousFrame()` before every paint so each
frame takes the cold full-frame path, which carries no addressing at all and
flows from wherever the host left the cursor.

**Prose frames are addressed too:** the empty-list, zero-viewport and failed
frames come from `proseFrame()`, which emits an absolute-positioned CUP+EL
stream even on a cold model — `resetPreviousFrame()` does not un-address them,
and the rows it writes feed the same memo `view()` diffs against, so a repeated
prose frame costs zero bytes while a failed frame drops the memo and forces the
next repaint full. (A zero-height frame has no row to address and returns plain
swept text.) A host that cannot interpret CUP+EL must guard with `isEmpty()` and
paint its own plain empty state rather than forwarding the frame.

Because rows are written whole, styled rows round-trip exactly — wide glyphs
are never split and SGR bytes never land in the grid as literal glyph cells.
(The earlier cell-granular design projected rows into sugar-cellbuffer and
diffed them; its style transport could not carry palette SGR spellings, so it
corrupted styled frames after the first repaint. That dependency was retired
with the row-granular rewrite.)

**SSH bandwidth win:** over a slow link only changed rows ride the wire, which
greatly reduces per-frame data and the full-screen flicker of rewrite-based
rendering.

**Lineage caveat:** the memo is per-instance render state **carried through
clones**. If you fork a model and later switch which fork's frames you paint
onto the same terminal region, call `resetPreviousFrame()` on the fork you are
about to render — otherwise it diffs against its sibling's last frame. Same
rule after any out-of-band write to the list's screen area.

**Dumb and raw hosts:** intra-frame lines are separated by bare `\n` (the
frame tail is unterminated) and delta writes open with absolute CUP, assuming a
cooked, cursor-addressable terminal
(ONLCR on). If your stream is anything else — `TERM=dumb`, or a raw-mode pipe
where `opost`/`onlcr` are off (this repo's own `tools/ansi-view` staircase
incident is exactly that class) — render via `lines()` and terminate the rows
yourself with `\r\n`.

**Assistive hosts:** a delta frame is a fragment — changed rows plus absolute
cursor jumps — so screen readers, braille displays and text-extraction tools
see no stable reading order in it; only a host that interprets CUP/EL renders
it whole. To serve an assistive surface (or to capture frames for later
reading), take the two style-clear steps — `withLineStyle('')`, then
`withCurrentStyle('')` — and render with `lines()`, whose rows then carry no
delta bookkeeping and no styling at all; the alternatives are to call
`resetPreviousFrame()` before every paint so each frame is a full rewrite, or to
take `renderFrame()`, which paints the full frame on every call with no memo
bookkeeping at all. There is still deliberately no configuration-level "always
full frame" *mode* — no knob that changes how `view()` frames its output; those
three doors are the supported routes. When reading via `lines()`, guard with
`isEmpty()` or catch the `RuntimeException`: `lines()` is the throwing door,
and an empty list must not crash the reader — catch it and paint your own
empty state. Developer-facing refusals such as `itemAt()`'s out-of-bounds
error stay raw English on purpose (a host catch-and-display would show
English in every locale — prefer the `try*` doors on any localized surface).

## Cursor & navigation API

Beyond the fluent setters shown above, the navigation surface is (the lib
binds **no keys by default** — it is a renderer: the host maps Up/Down/
PageUp/PageDown/Home/End or installs the optional [`KeyMap`](#key-map) and
lets `handleKey()` do the mapping, and `v`/`v`-style letter chords are
`bubbles/list` baggage this port leaves outside):

- `withCursor(int $index)` — clamped to `0..count-1` (an out-of-range value lands on the nearest end; the setter always returns a fresh clone).
- `withCursorUp(int $n = 1)`/`withCursorDown(int $n = 1)` and the page helpers `withCursorPageUp(int $pages = 1)`/`withCursorPageDown(int $pages = 1)` — movement **saturates** at the list ends (`withCursorDown(PHP_INT_MAX)` lands on the last item, never wraps or overflows). By default a page spans `height` **items**, not displayed lines — a list of multi-line items pages visually faster. `withCursorToStart()`/`withCursorToEnd()` jump to the ends.
- `withPageUnit(PageUnit::items|PageUnit::rows)` — what one page budgets (sugar-treelist-011). The default `items` keeps the upstream semantic above (BC). `rows` budgets `height` **rendered rows** per page using the lib's own row math — the same per-item layout `lines()` paints — so a two-row item costs two rows and PageUp/PageDown land a viewport-full of rows away instead of a viewport-full of items. Phase-5 decision row: flipping the default to `rows` is breaking; the shipped choice is `items` + this knob. Caveat: a `rows`-mode mover lays items out through the same row math `lines()` paints, so on a viewport whose gutters consume every column it can throw `RuntimeException` (`list.no_content_width`) where the `items` movers are total — `view()` still degrades to the swept error frame instead of throwing.
- `cursorIndex()` — the cursor's **item** index (not a row position: with multi-line items, rows and items differ). `cursorItem()` — the cursor item's `\Stringable`; throws `RuntimeException` on an empty list. `tryCursorItem()` returns `null` instead, matching the `tryItemAt()`/`itemAt()` pair.
- `length()`, `isEmpty()`, `itemAt(int)`, `tryItemAt(int)`, `find(string|\Stringable)`, `tryFind(string|\Stringable)`, `itemIds()` — read-only item access (indices address the **visible** projection, so they follow the active filter). `find()` returns the `-1` sentinel for absence; `tryFind()` returns `null`, matching the `itemAt()`/`tryItemAt()` pair. `itemIds()` values are **lineage-local**: cloned models inherit the item-ID counter, so two Model forks can mint colliding IDs — treat them as in-model identity only, never as cross-session or persistence keys (sugar-treelist-027).
- `lines()` — the laid-out frame rows without any delta bookkeeping, styled exactly per configuration (clear `withLineStyle('')` + `withCurrentStyle('')` first for plain text); throws `RuntimeException` on an empty list, a zero viewport, or gutters whose reservation consumes every usable viewport column — nothing left, or fewer than `Model::MIN_CONTENT_WIDTH` (4) cells beside a real gutter reservation (`list.no_content_width` — narrow panes refuse loudly instead of painting silent blanks; sugar-treelist-039 widened the refusal from zero columns to the floor, because a 1–3-cell content column beside gutters is a wall of clipped slivers, not a list; a gutterless narrow viewport stays a render — that narrowness is the host's own choice, not a gutter eating the frame). Only that last refusal is localized: the empty-list and zero-viewport refusals are raw English, because `lines()` is a door into a log or a stack trace, not onto the screen. `eachLine()` is a generator-shaped wrapper over the same eager computation — it interleaves nothing; the old name `linesStream()` promised a stream and is a deprecated one-way alias (removal in 2.0.0).
- `view()` — full frame or row delta as described above. Together with `resetPreviousFrame()` it is one of only two members that mutate in place: `view()` updates the render memo, `resetPreviousFrame()` (void) drops it, which is why the immutability contract is scoped to item/configuration data. Unlike `lines()`, `view()` raises no refusal of its own — an empty list and a zero viewport each resolve to their own localized prose frame before `lines()` is reached — but it is not throw-free: an `\Error` (so a `\TypeError` too) escaping the frame build is a programmer error, logged as a last resort and **re-thrown** with its trace intact. Any other `Throwable` drops the memo and degrades to a prose frame, and what that frame says turns on one shipped discriminator, the private `Model::PROSE_REFUSAL_CODE` exception code: a refusal this library tagged with it (`list.no_content_width` is the only one today) is this lib's own frame copy and is painted verbatim, while anything else — a host callable's developer-facing text above all — is replaced by the neutral `list.render_failed` sentence and its real message goes to the logger, never to the screen. Either way the prose runs `Model::sweepForFrame` (the marked-frames sanitize plus the CR→LF fold), so a failure surfaces as readable text, never as a live escape channel; line breaks the message itself carries stay breaks. Install a `LoggerInterface` with `withLogger()` to receive a degraded failure at `warning` level; the deprecated `view(?LoggerInterface)` parameter still works and still overrides the carried logger at the call (sugar-treelist-043 — the parameter goes away in 2.0.0, `view()` does not). `lines()` keeps the opposite polarity and throws.
- `renderFrame()` — the PURE full-frame door: `view()` minus the delta memo (sugar-treelist-012). Every call returns the bytes a cold `view()` paints (the newline-joined rows for a list, the absolute CUP+EL stream for a prose frame, the swept message alone where there is no row to address), and none of `previousRows`/`prevWidth`/`prevHeight` is read or written — so the answer never depends on what was rendered before it, and the call never primes the delta path for the `view()` that follows. Same sink law as `view()`: an `\Error` escaping the frame build is logged and re-thrown with its trace, any other `Throwable` degrades to a prose frame. It takes no logger parameter, so the failure reports through the one `withLogger()` carried.

## Key map

`sugar-treelist` binds no keys by itself — but it now ships the table a
host would otherwise hand-roll (sugar-treelist-013). `KeyMap` is an
immutable value object over the six cursor actions, and
`Model::handleKey(KeyMsg)` reads the installed map and routes hits through
the same `withCursor*()` doors shown above.

| Action | Default keys | Door `handleKey()` calls |
| --- | --- | --- |
| `cursorUp` | `up`, `k` | `withCursorUp()` |
| `cursorDown` | `down`, `j` | `withCursorDown()` |
| `pageUp` | `pgup` (stored canonical `pageup`) | `withCursorPageUp()` |
| `pageDown` | `pgdn` (stored canonical `pagedown`) | `withCursorPageDown()` |
| `first` | `g` | `withCursorToStart()` |
| `last` | `G` | `withCursorToEnd()` |

- **Optional by construction.** A model carries no map until
  `withKeyMap(KeyMap::new())` installs one; `keyMap()` reads the slot back
  and `handleKey()` on an unmapped model is the identity. Adoption needs
  no consumer changes and forces none — the finding's constraint.
- **Rebind and disable at the VO doors.** `withKeys($action, ...$keys)`
  replaces one action's bindings (pass none to disable it);
  `withoutKeys($action)` disables; re-install the changed map with
  `withKeyMap()` (every `with*()` returns a new instance — the receiver is
  never touched). Unknown actions and inexpressible keys throw
  `InvalidArgumentException` at the door; the page doors keep honouring
  `withPageUnit()`, so a `pageUp` hit pages in whichever unit the model
  runs.
- **Matching is bare keys, case-aware.** A printable rune keeps its case
  (`g` → first, `G` → last); named keys match their `KeyType` value; the
  `esc`/`pgup`/`pgdn` shorthands resolve to canonical tokens at the door,
  and a lone space folds to `space`. `ctrl`/`alt` block every binding and
  `shift` blocks named keys — over a printable rune the case already
  carries the shift. Kitty auto-releases and auto-repeats never fire, so
  one held key cannot run the cursor away.
- **Disabled bindings pass through.** `KeyMap::new()->withoutKeys('cursorDown')`
  makes `j`/`down` unknown keys: `handleKey()` returns the model unchanged
  and the host stays free to bind them to something else.
- **Modifier chords are host-side.** The cursor map binds bare keys only;
  `withKeys('pageDown', 'ctrl+d')` throws. Map chords in the host's own
  switch (or a sugar-core `KeyBindings` registry) and call the cursor
  doors directly.
- **The loop stays host-side.** The map is data plus a pure matcher — no
  message dispatch, no `Cmd`, no queue. The filter/accept/quit half of
  upstream `list.KeyMap` (and the full `Update` loop) belongs to the host,
  exactly as [What this lib does NOT port](#what-this-lib-does-not-port)
  still says for everything beyond the cursor chords.
## Localisation

Seven strings are live `Lang::t()` lookups across the 17 shipped
locales under `lang/`: `list.no_items`, `list.zero_viewport`, and the two
no-matches sentences `list.no_matches` / `list.no_matches_query` (which tell a
filtered-to-zero projection from a truly-empty dataset, sugar-treelist-018; the
`_query` variant interpolates `{query}` from `filterQuery()`) are the prose
`view()` paints for those states — none of them is *raised* any more,
since `lines()` and `cursorItem()` refuse in raw English — while
`list.no_content_width` (the prefix/suffix reservations consumed every usable
viewport column, sugar-treelist-008/039) is the one string both raised and painted;
`list.render_failed` is the neutral sentence a degraded frame carries for a
foreign failure, and `list.render_truncated` takes the last row of an item whose
value did not fit its render window — see [Per-item render
budget](#per-item-render-budget); in practice the row budget trips that far more
often than the `MAX_ITEM_RENDER_BYTES` ceiling does. Regional codes ride the
file-name match — `zh-tw.php` for Traditional
Chinese, alongside `zh-cn.php`; an unlisted variant falls through the base→`en`
chain. Locale selection is the host application's concern; the
renderer only formats through `SugarCraft\TreeList\Lang`.

## License

MIT

## Credits & inspiration

Originally inspired by the Go [Charm](https://github.com/charmbracelet) ecosystem; SugarCraft is developed as a native PHP project.

Primary design source: [charmbracelet/bubbles/list](https://github.com/charmbracelet/bubbles/tree/main/list)
(the ported cursor/filter/render surface). Naming and tree-gutter context:
[treilik/bubblelister](https://github.com/treilik/bubblelister), the Go wrapper around
bubbles/list whose gutter vocabulary this component keeps.
