# sugar-flexbox CALIBER_LEARNINGS

## [pattern:ssot-composition] — SSOT composition via wrapper classes

Viewport and Scrollbar are composed from the canonical sugar-forms classes
rather than reimplemented. The sugar-flexbox namespace (`SugarCraft\Flexbox`)
wraps `SugarCraft\Forms` types as immutable value objects. This keeps
sticker-level customisation options open without duplicating scroll/viewport
logic. (FBX-20: the lib formerly routed through the deprecated
`sugar-widgets` class_alias façade; the require and imports now name Forms
directly.)

- Viewport: `SugarCraft\Flexbox\Viewport` wraps `SugarCraft\Forms\Viewport\Viewport`
- Scrollbar: `SugarCraft\Flexbox\Scrollbar` wraps `SugarCraft\Forms\Scrollbar\Scrollbar`

Viewport sticky positioning (sticky headers/footers that appear/disappear
as the user scrolls) is implemented in the Viewport wrapper at
`sugar-flexbox/src/Viewport.php` via `withStickyHeader()` and
`withStickyFooter()`. The sticky middle-offset is clamped to prevent
over-scroll from pulling footer lines into the middle window.

- Lang class now extends `SugarCraft\Core\I18n\Lang` — `t()` method inherited from base; NAMESPACE and DIR are the only per-lib constants.

## [decision:wrap-border-removed] — FlexBox `wrap` and `border` removed from public API

FlexBox advertised `wrap` (items wrap to next line/column) and `border`
(box-draw frame) in its public API and README but never implemented them
in rendering. Per the remediation plan's "prefer removing unimplemented
advertised capabilities over shipping silent no-ops" guidance, both
`withWrap()` / `withBorder()` methods and the corresponding `$wrap` / `$border`
constructor parameters were removed from FlexBox. The README was updated to
remove the "Wrap" bullet. This keeps the API surface honest — no capability
is advertised without a working implementation.

## Buffer diffing

- Table renderer holds a `?Buffer $previousFrame`; on each render it diffs against the prior frame and emits only delta ops via `DiffEncoder`.
- Reset or re-emit in full on first paint, explicit `reset()`, and any change
  to the emitted width or height; on a shrink the diff runs against the
  previous frame on a union canvas so out-of-range cells erase rather than
  ghost. Diffing across these boundaries bare produces visual corruption.
- **Source:** step-27 ai/buffer-diff-consumers

## Performance characteristics

### FlexBox $measured array allocation (GC pressure)

`FlexBox::renderRow()` (lines 114-120) and `FlexBox::renderColumn()` (lines 195-201) create a `$measured` array on every render using `array_map()` with closures:

```php
$measured = \array_map(fn(FlexItem $item): array => [
    'item'   => $item,
    'width'  => $this->measureWidth($item),
    'height' => $this->measureHeight($item),
    'ratio'  => $item->ratio,
    'basis'  => $item->basis,
], $items);
```

This allocates a new array with closures on every render call, creating GC pressure for frequently-updated layouts. Could be cached if items haven't changed, but adds complexity for marginal gain. Document as known pattern — no immediate fix required.

### TableRenderer per-frame Cell minting (memory usage)

`TableRenderer::bufferFromOutput()` rebuilds the full grid every frame. For each row it calls `splitStyledLine()`, which returns the line as parallel arrays of grapheme clusters and their `Style`s (styles are attributed per cluster, never per UTF-8 byte), then mints one `Cell` per cluster — a wide cluster also consumes a continuation cell — and pads the row out to width with blank cells before `Buffer::fromGrid()` assembles the frame.

A 100×50 frame therefore mints roughly 5,000 short-lived `Cell` objects per frame. That is inherent to the cell-buffer diff model: the frame is rebuilt once, the `DiffEncoder` walk then emits only the cells that changed, and the steady-state cost stays proportional to what actually moved on screen.

> Historical note: this section documented a `$strippedPosToStyle` associative array built per line by `renderLine()`. Both were removed in the `splitStyledLine`/`bufferFromOutput` shape described above; the stale entry pointed future edits at code that no longer exists.

### Viewport scroll defaults

`Viewport::scrollLeft(int $n = 0)` and `Viewport::scrollRight(int $n = 0)` default to 0 (not 1) so a bare call forwards the delegate's own 0-sentinel and resolves to `horizontalStep` — a wrapper default of 1 silently defeated `withHorizontalStep()`, contradicting the README's scroll-verbs row. Pinned by `ViewportDelegatorTest::testNoArgScrollVerbsAdvanceTheConfiguredHorizontalStep`.

> Historical note: this section documented the retired `int $n = 1` default ("1 not 0 for consistency with other navigation methods"). sugar-flexbox-STEP-01 (3e5f6368e4) changed both wrappers to 0; the stale entry argued against the shipped behavior.

## 2026-10-24 — Accessor-deprecation era (bare twins, ruling 3b)
- **[pattern:accessor-deprecation-era]** `Viewport::getWidth()`/`getHeight()` were renamed to the bare twins `width()`/`height()` (unclaimed — the mutators are `setWidth()`/`setHeight()`, no fluent collision), the legacy names kept as one-line `@deprecated` BC forwarders marked `REMOVED-IN: 2.0.0`; zero behavior change, zero removals this era. The bare twins still delegate through the wrapped widgets viewport's own `getWidth()`/`getHeight()` — the sugar-forms class behind that alias is a separate era (owner judgment pending), do not "fix" it from this lib. `tests/AccessorDeprecationTest.php` pins the era from four directions: live-object BC identity, forwarder shape, a discovery-first `src/` census, and the README table — a third deprecation without all rows goes red.

## 2026-11-13 — set* -> with* rename leg (FBX-06, ruling 3b amendment)
- **[decision:flexbox:fbx06-with-setters]** `Viewport::withContent()` / `withYOffset()` / `withXOffset()` are the instance setters; `setContent()` / `setYOffset()` / `setXOffset()` are `@deprecated` one-line forwarders (`REMOVED-IN: 2.0.0`, roster 19 pairs). The private static `withContent` BC seat plus the `__call` / `__callStatic` hooks were RETIRED to make room: `Viewport::withContent(...)` statically is now the engine's "non-static method" Error — use `Viewport::fromContent()`. The inner sugar-forms Viewport keeps `set*` (separate era; do not touch from this lib).

## 2026-11-17 — P1-14e justify, space distribution, wrap
- **[decision:flexbox:p114e-dashboard-tests-stay]** sugar-dashboard's `FlexLayoutTest::testWithJustifyCenter` and `testWithJustifySpaceBetween` (FlexLayoutTest.php:201-220) are deliberately NOT moved here. `FlexLayout` still reads `JustifyContent` on its live paths (FlexLayout.php:147, 294, 349, 433-438, 461-466, 574-576), and those two tests are the only callers of `FlexLayout::withJustify()`, so moving them would leave a public method with no test. Flexbox `JustifyTest` carries the exact-cell coverage; the dashboard pair goes with P3-12, when FlexLayout callers move to `FlexBox`.
- **[fact:dashboard-justify-is-a-noop]** Dashboard `JustifyContent` changes no rendered cell on any path: row lines are composed without `alignHorizontally()`, column lines are padded to full width before `alignHorizontally()` runs, and `distributeSpaceBetween/Around/Evenly` return their sizes unchanged. The `Justify` cases here are therefore new behaviour, not a port of rendered output. Wrap's behaviour source is FlexLayout.php:142 and 203-283; `JustifyContent.php` and `FlexWrap.php` hold names only.
- **[decision:flexbox:p114e-wrap-differs-from-dashboard]** Wrap is not a port of the dashboard's row wrap, and the differences are declared in README "Justify and wrap": a fitting set grows to the width (ratio-1 default) where the dashboard keeps natural widths; each wrapped line re-runs the ratio allocation and can truncate a natural-width item; a wrapped line is padded to the full width while a NoWrap line is not (pinned by `WrapTest::testAFittingWrappedBoxPadsWhereTheNoWrapLineStaysShort`); a wrapped box is padded to its height only under `Align::Stretch`, where the dashboard always pads.
- **[fact:flexbox:p114e-audit-citations]** Corrected citations for the P1-14e audit and plan entries (those files are untracked and not in this branch): sugar-dashboard `JustifyContent` cases are `JustifyContent.php:12-19` (all eight, the plan's `9-16` is wrong); `FlexWrap.php` is a 15-line enum with no behavior (`:10-14`); wrap behavior is `FlexLayout.php:142` (row wrap branch) and `FlexLayout.php:203-283` (`renderWrappedRow`); `sugar-flexbox/src/Flex/Align.php` is 26 lines, so the audit's `Align.php:11-29` ran past end of file (its docblock is `:7-20`).
- **[fact:flexbox:p114e-wrap-break-uses-drawn-gap]** `renderWrappedRow` decides each break with `effectiveGap()` for the line's own item count, the gap `renderRowLine` draws it with, not the raw `withGap()`. A raw gap wider than the box broke sets that fit on one line (gap 10, width 7, two 1-cell items wrapped to two lines). Pinned by `WrapTest::testTheBreakTestUsesTheGapTheLineIsDrawnWith`.
