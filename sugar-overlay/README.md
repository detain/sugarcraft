# sugar-overlay

Modal/overlay compositing for PHP terminal UIs. Composite foreground
content over a background at any position with cell (column/row) offsets,
backdrop dimming, border chrome, animated transitions, mouse-zone
hit-testing and incremental diff output for efficient redraws.

## Features

- **Composite overlays** — place a modal, dialog or tooltip over existing
  terminal content by vertical and horizontal anchor, with column/row
  offsets from the anchor.
- **Positioning** — nine named anchors (TOP, RIGHT, BOTTOM, LEFT, CENTER,
  and the four corners). Placement is two-axis: `composite()` takes a
  vertical anchor and a horizontal anchor, and any case is valid on either
  axis — each axis reads only the component it cares about, so the nine
  cases project to three per axis: `RIGHT`, `TOP_RIGHT` and `BOTTOM_RIGHT`
  all seat the overlay on the right edge (see
  [Positioning](#positioning)).
- **Backdrop dimming** — darken the whole canvas except the overlay's own
  footprint by wrapping every non-empty background line in a truecolor dim
  pen (0–100% opacity). Styling inside a line that sets its own color later
  overrides the dim; the dim does not compound across stacked layers (two
  50% veils dim once, not twice).
- **Border chrome** — wrap the overlay in any sugar-style `Border`
  (normal, rounded, thick, double, …). Applied by `composite()` whenever a
  border is set.
- **Animations** — slide, fade and scale transitions with
  sugar-spring `CubicBezier` easing.
- **Z-index stacking** — `VeilStack` sorts layers and paints them
  bottom-to-top (`composite()` itself never reads the z-index).
- **Click-outside dismissal** — self-contained `sugar-mouse` hit-testing,
  no external manager needed.
- **Incremental diffing** — emit only the changed cells when a background
  is re-rendered at the same size (see
  [Buffer diffing](#buffer-diffing-and-rendersession)).

## Install

```bash
composer require sugarcraft/sugar-overlay
```

Every example below assumes the Composer autoloader is already required:
`require __DIR__ . '/vendor/autoload.php';` from a project script sitting
next to its `vendor/`, or the package-internal
`require __DIR__ . '/../vendor/autoload.php';` shape used by files inside
this library (its `examples/`, for instance).

## Quick Start

```php
<?php
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Veil;

$background = "Main application content\nLine two of content\nLine three of content\nLine four of content";
$modal      = "+----------------+\n|  Are you sure? |\n|  [Y] Yes  [N] No |\n+----------------+";

$veil   = Veil::new();
$output = $veil->composite($modal, $background, Position::CENTER, Position::CENTER);

echo $output;
```

The one-call form of that centered modal is `Veil::centered($modal,
$background)` — see [Backdrop Dimming](#backdrop-dimming).

`composite()` returns the full merged frame (or a diff — see
[Buffer diffing](#buffer-diffing-and-rendersession)). The background is
the canvas: an overlay wider or taller
than it is clipped to the canvas, and a background with no cells (the
empty string, or rows of zero width) offers no canvas at all, so the
overlay itself is returned as the frame.

## Positioning

Placement is decided by two anchors plus offsets:

```php
<?php
// composite(string $foreground, string $background,
//     Position $vertical, Position $horizontal, int $xOffset = 0, int $yOffset = 0): string
```

- `$vertical` pins the block's row: `TOP`-family cases to the first row,
  `BOTTOM`-family to the last, everything else vertically centered.
- `$horizontal` pins the block's column: `LEFT`-family to column 0,
  `RIGHT`-family to the last column, everything else horizontally
  centered.
- `$xOffset` / `$yOffset` shift from the anchor in columns/rows
  (`+` right/down, `-` left/up).

The canvas the anchors project against is the backdrop's measured
bounding box — widest line × line count — not your terminal's canvas. A
ragged backdrop centers against its longest row; if a modal must center
the SCREEN, pad or square the canvas to its true dimensions before
handing it over (consumers have converged on exactly this: pad the
canvas first).

Offsets are applied verbatim — they are never clamped, and can push part
of the block (or all of it) off the canvas. Fully off-canvas yields just
the dimmed backdrop; pushing further changes nothing. The axes are also
asymmetric at the anchor stage: an overlay taller than the backdrop paints
from the top row, while a too-wide overlay can drop whole columns on the
x-axis — a deliberate divergence (slide-in animations paint partial-width
rows), not upstream behavior.

A host that needs to know which canvas cells an overlay covers — to lift
click zones underneath it, say — can ask `coveredCells($foreground,
$background, $vertical, $horizontal)` BEFORE the paint: it returns the
clipped paint rect (the exact anchor arithmetic `composite()` runs) or null
when the overlay paints nothing. AFTER a paint, `lastCompositeRect()`
answers the same rect for the frame that just went out — the rect the
compositor folded from the very `resolvePlacement()` it painted with, so the
host never re-derives the anchor math (the splitLines/centering rules a
consumer copy-pasting this arithmetic would silently drift from). Ask it
without re-running `splitLines()` or `Position::CENTER->yOffset()`: the door
is the after-the-fact twin of `coveredCells()`. The rect's `x`/`y` are
**0-based** canvas cells — the paint space `composite()` indexes — while the
hit-test family below (`hit()`, `zoneRects()`, `lastZoneRect()`) is
**1-based**, so add one to each axis before intersecting a rect with zone
geometry; comparing them as-returned is off by one cell on both axes.
`zoneRects(afterMasking: true)` bridges that gap for you and answers the
**surviving spans** of backdrop zones the last composite clipped: a zone the
overlay splits keeps its left span, a zone it swallows whole drops out, and a
zone with any row the overlay never reaches rides those columns unchanged —
so a host that lifts zones out from under an overlay reads them back from the
lib instead of recomputing the placement by hand. And `overflowFor(...)` (same arguments) returns the
per-side overhang — `clippedLeft`/`clippedRight`/`clippedTop`/
`clippedBottom` in cells — or null when everything lands on-canvas:
measure before rendering a wide dialog on a narrow terminal instead of
discovering mangled borders after (`examples/overflow.php`).

Any of the nine `Position` cases is accepted on either axis; the case's
other-half is ignored on that axis. So `TOP` as the horizontal anchor
means "horizontally centered", and `LEFT` as the vertical anchor means
"vertically centered" — the four corner cases (`TOP_LEFT`, …) are the
shorthand that carries both halves at once.

```php
<?php
use SugarCraft\Overlay\{Position, Veil};

$bg = "..............................\n..............................\n..............................";
$fg = "[dialog]";

echo Veil::new()->composite($fg, $bg, Position::TOP, Position::RIGHT) . "\n";
echo Veil::new()->composite($fg, $bg, Position::CENTER, Position::CENTER, 1, -1) . "\n";
```

## Corner Positions

```php
<?php
use SugarCraft\Overlay\{Position, Veil};

$bg = "..............................\n..............................\n..............................";
$fg = "[info]";

echo Veil::new()->composite($fg, $bg, Position::BOTTOM_RIGHT, Position::BOTTOM_RIGHT) . "\n";
```

(Corner cases set both axes from one value; mixing `Position::BOTTOM`
for the vertical anchor with `Position::RIGHT` for the horizontal one
composites the same frame as `BOTTOM_RIGHT` on both axes.)

## Ragged Foregrounds

Each overlay row covers only its own cells. Beside a row shorter than the
widest one the backdrop shows through, which suits a free-form shape and
makes a dialog hard to read. `withOpaqueForeground()` turns the overlay
into one solid block by filling short rows with blanks:

```php
<?php
use SugarCraft\Overlay\{Position, Veil};

$bg = "......\n......";
$fg = "abcd\nef";

echo Veil::new()->composite($fg, $bg, Position::LEFT, Position::TOP) . "\n";
// abcd..
// ef....
echo Veil::new()->withOpaqueForeground()->composite($fg, $bg, Position::LEFT, Position::TOP) . "\n";
// abcd..
// ef  ..
```

The fill belongs to the overlay for `coveredCells()`, `lastCompositeRect()`
and `overflowFor()` too. Off by default.

## Backdrop Dimming

```php
<?php
use SugarCraft\Overlay\{Position, Veil};

$bg = "underlying text\nmore underlying\ntext underneath";
$fg = "[modal]";

$veil = Veil::new()->withBackdrop(50); // 50% dim
echo $veil->composite($fg, $bg, Position::CENTER, Position::CENTER) . "\n";
```

That pair — 50% backdrop, CENTER on both axes — is the modal recipe, so
it has a preset: `Veil::centered($fg, $bg, $dimmingPercent = 50,
$xOffset = 0, $yOffset = 0)`. It delegates to the call spelled above and
emits byte-identical output; it is shorthand, never a second path.

`withBackdrop(int $opacity)` takes 0–100 (clamped) and darkens every row
outside the overlay footprint: each non-empty background line is wrapped in
`\e[38;2;v;v;v…\e[39m` with `v = round(255 × (1 − opacity/100))`. Lines that
arrive pre-styled are no longer skipped — the wrap dims them too, though any
SGR inside the line that sets its own color afterwards still overrides the
pen for its span. The wrap sets only the foreground: text carrying its own
explicit background (SGR 48) keeps that background at full brightness under
the scrim, so pre-styled rows degrade unevenly rather than dimming as one.
The pen is a **darkening** convention that assumes a light default
foreground: on a terminal that renders dark text (the usual light-theme
setup) the gray pen brightens that text instead of dimming it. On a terminal
without 24-bit color pass its profile with `withColorProfile()`: the same
gray is then written as the nearest `38;5;n` or as one of the sixteen
palette slots, and not at all without color. During an
animation the scrim ramps with the transition —
the first frames are partially dimmed, full strength lands only with the
settled frame (see [Animations](#animations)).

### Scrim Modes

Those two limits are a choice now, not a constant:
`withBackdropMode(DimMode $mode)` picks **which pen** the armed scrim writes,
orthogonal to the percentage that arms it (sugar-overlay-021,
sugar-overlay-022).

| Mode | What the scrim emits | What it trades away |
|---|---|---|
| `DimMode::Foreground` | the `38;2;v;v;v` gray pen described above — the shipped default, byte for byte | brightens dark text on a light paper; leaves `48;…` backgrounds full-bright |
| `DimMode::Blend` | that pen **plus** every explicit background pen composited toward the default with the same arithmetic: `48;2;200;100;50` ships as `48;2;100;50;25` at 50% | it rewrites the backdrop's own SGR bytes, and base-16 backgrounds (`40`–`47`, `100`–`107`, `48;5;0`–`15`) ride on undimmed |
| `DimMode::Reverse` | `\e[47;7m…\e[27;49m` — the terminal swaps the two pens it already holds | it computes no color, so there is no ramp: the percentage only arms the scrim, never scales it |
| `DimMode::None` | nothing — the backdrop ships byte for byte | the whole depth cue (the `NO_COLOR` / pre-dimmed-canvas setting) |

`Blend` is the mode that reaches a striped backdrop: a table under a scrim used
to keep its stripes at full brightness while the prose around them dimmed, so
the loudest region survived the one layer meant to sit behind everything. An
xterm-256 index is re-quantized to the nearest index of its **own** family
instead of climbing to truecolor, so a 256-color host is never handed a pen it
cannot show. `Reverse` is the mode that cannot brighten dark text, because it
never names a color — it reads as a recession on a light paper and on a dark
one. The two are not combinable: one mode per veil.

Dims do not stack: the pen closest to the text wins, so when a second
scrim wraps an already-dimmed line the outer pen never reaches those
cells — the first dim to touch a cell governs and later veils cannot
darken it further. In a `VeilStack` this bites through ordering: a
content-less backdrop veil is usually added first, so its lighter dim
lands before the modal's heavier `withBackdrop()` ever sees those
cells, and the region reads at the backdrop's opacity, not the modal's.
Do not rely on stacked veils to reach a contrast target — dim once, at
the strength you need.

An **empty foreground over an armed scrim** is a full-screen shadow with no
modal and nothing to interact with — the state an exit animation reaches on
its last step. `composite()` and `centered()` announce it once per veil
lineage with an `E_USER_NOTICE`; `Veil::isEmpty($foreground)` is the door to
test before shipping the frame (a `VeilStack` dim layer is the same state on
purpose, so the stack's internal `place()` pass stays silent).

`composite()` anchors horizontally with a deliberate asymmetry: **the
left/right placement is never clamped**, so an overlay wider than the
canvas keeps its anchor-side edge and loses the far one (left cells kept,
right edge clipped at `LEFT`; the reverse at `RIGHT`). A
"shrink-to-fit-the-canvas" mode is a design decision this library does not
make for you. Vertically there is one clamp: **placement above row one is
pinned to row one**, so an overlay taller than the canvas and anchored
`BOTTOM` sits at the top row — the anchor tells you where the overlay
wanted to sit, not which of its edges survives.

## Animations

`animate()` steps a transition: progress `0.0` is the start state, `1.0`
the settled overlay. Values outside `0.0–1.0` saturate (they are clamped,
never extrapolated). Two different units are in play: progress (float
`0.0–1.0`) and the pen opacity it produces (integer percent `0–100`).
Pick a kind with `withAnimation()`; each kind
applies its default easing. At `0.0`, `FADE` and `SCALE` render no
foreground at all and the scrim is fully transparent; `SLIDE` parks the
block's full extent outside the anchored edge — a whole foreground-width of
columns at `LEFT`/`RIGHT`, a whole foreground-height of rows at
`TOP`/`BOTTOM` — so clipping paints nothing but the backdrop, never a
sliver. The fade pen and the scrim are emitted as truecolor `38;2` pens: a
16- or 256-color-only host ignores or requantizes them, so a fade can
read as an on/off step and a dim as a jump there — the motion is a
truecolor feature with a graceful, visible degradation.
**Gate it yourself if the step matters**: probe the terminal (sugar-colorprofile
ships the vocabulary) and skip `withAnimation()` on anything below truecolor —
the library does not consult the profile on its own, and that auto-tier is
deliberately deferred (sugar-overlay-052).

Fade rewrites the foreground's pen on every mid-animation tick, so a large
overlay re-tokenizes each frame — prefer `SLIDE` or `SCALE` when CPU-bound
on very large foregrounds.

| Kind | Default easing | Motion |
|---|---|---|
| `AnimationKind::SLIDE` | `CubicBezier::easeOut()` | enters from the anchored edge; `CENTER` on an axis contributes no displacement, so a slide anchored `CENTER` there animates only the scrim |
| `AnimationKind::FADE` | `CubicBezier::easeInOut()` | truecolor dim pen over the foreground, lifting to full brightness |
| `AnimationKind::SCALE` | `CubicBezier::easeOut()` | lines reveal from the middle outward (vertical, whole lines only) |

```php
<?php
use SugarCraft\Overlay\{Animation\AnimationKind, Position, Veil};

$bg = "..............................\n..............................\n..............................";
$fg = "[dialog box]";

// Each frame gets a FRESH veil: composite/animate state rides a shared
// RenderSession, so reusing one veil would emit deltas after step 0 —
// near-empty strings, not frames.
$frame = '';
for ($step = 0; $step <= 10; $step++) {
    $veil  = Veil::new()->withAnimation(AnimationKind::SLIDE);
    $frame = $veil->animate($fg, $bg, Position::TOP, Position::LEFT, $step / 10);
}
echo $frame . "\n"; // settled frame
```

For users who ask the platform for reduced motion, opt the veil out of
stepped transitions entirely:

```php
<?php
use SugarCraft\Overlay\{Animation\AnimationKind, Position, Veil};

// Apps read the platform preference from sugar-colorprofile's
// Probe::reducedMotion(); this env read is the zero-dep stand-in for it.
// Parse with filter_var, NOT a bare (bool) cast: PHP casts the STRING
// "false" to TRUE, so REDUCE_MOTION=false would invert the operator's
// declared preference (the exact bug sugar-colorprofile names in
// Probe::reducedMotion()). Only 1/true/yes/on read as reduced here, and
// 0/false/no/off/empty as NOT reduced. This stand-in is NARROWER than the
// fleet Probe, which reads ANY other non-empty spelling as reduced too.
$reduced = \filter_var($_ENV['REDUCE_MOTION'] ?? '', \FILTER_VALIDATE_BOOLEAN);
// sanity (not a runtime check — do not paste): filter_var('false', BOOLEAN) === false
$bg = "..............................\n..............................\n..............................";

$veil = Veil::new()->withAnimation(AnimationKind::FADE)->withReducedMotion($reduced);
echo $veil->animate("[dialog box]", $bg, Position::TOP, Position::LEFT, 0.3) . "\n";
// with the flag set, any progress paints the settled frame in one shot.
```

### Custom Easing

`withAnimation()` takes an `AnimationKind` preset (the table's default
curve) or a constructed instance — `Slide`, `Fade` and `Scale` all take
`?CubicBezier $easing = null` — and a carried instance's curve drives
`animate()` end to end: the content and the scrim ramp move on the SAME
eased progress. No manual apply()-then-composite detour is needed:

```php
<?php
use SugarCraft\Overlay\{Position, Veil};
use SugarCraft\Overlay\Animation\Slide;
use SugarCraft\Spring\Easing\CubicBezier;

$bg = str_repeat("..............................\n", 3);
$fg = "[dialog box]";

echo Veil::new()
    ->withAnimation(Slide::new(CubicBezier::easeInOutQuad()))
    ->animate($fg, $bg, Position::TOP, Position::LEFT, 0.8) . "\n";
```

For manual driving the pieces stay public: `Slide::applyFrame($fg,
$progress, $vertical, $horizontal)` returns the typed `AnimationFrame`
— fields `foreground`, `verticalOffset`, `horizontalOffset`. The array
form `apply()` still answers for 1.x source compatibility — it is the
legacy shape of the same frame, not a second computation; `Fade` and
`Scale` return the transformed foreground string directly (their
`apply()` takes `($foreground, $progress)`). The example steps to `0.8`
deliberately: at low progress the offsets still place the whole block
off-canvas, so a `composite()` of an early step paints nothing but the
backdrop.

## Z-Index and Stacking Order

`withZIndex()` is a **stack-order value, not a compositing parameter**:
`composite()` never reads it. Only `VeilStack` sorts by it — lowest first,
painted bottom-to-top — so z-index changes nothing until a stack reorders
your layers:

```php
<?php
use SugarCraft\Overlay\{Position, Veil, VeilStack};

$bg  = str_repeat("..............................\n", 4);
$fgA = "[panel A]";

// Same foreground, same canvas: zIndex cannot change a single composite().
$a = Veil::new()->withZIndex(0)->composite($fgA, $bg, Position::TOP, Position::LEFT);
$b = Veil::new()->withZIndex(99)->composite($fgA, $bg, Position::TOP, Position::LEFT);
echo ($a === $b ? 'identical' : 'different') . "\n"; // identical

// Inside a stack, higher z-index paints last (on top).
$stack = VeilStack::new()
    ->add(Veil::new()->withContent('[bottom]')->withZIndex(1))
    ->add(Veil::new()->withContent('[top]')->withZIndex(10));
echo $stack->composite($bg, Position::CENTER, Position::CENTER) . "\n";
```

(0 is a real z-index; it is the default. `maxZIndex()`/`minZIndex()`
return `null` only for an empty stack.)

## VeilStack

`VeilStack` is an immutable ordered collection of veils. Each veil paints
its own `withContent()` foreground onto the accumulated canvas in
z-index order; a veil with **no content** is a backdrop-only layer (its
`withBackdrop()` dims whatever is beneath it). Layers whose z-index ties
keep insertion order — `sorted()` relies on PHP's stable `usort` — so the
last-added tied layer paints last and lands on top.

```php
<?php
use SugarCraft\Overlay\{Position, Veil, VeilStack};

$background = str_repeat("base canvas line\n", 6);

$stack = VeilStack::new()
    ->add(Veil::new()->withBackdrop(40))                                   // z 0: dim layer
    ->add(Veil::new()->withContent('[panel]')->withZIndex(1))             // z 1: first paint
    ->add(Veil::new()->withContent('[modal]')->withZIndex(2));            // z 2: on top

echo $stack->composite($background, Position::CENTER, Position::CENTER) . "\n";
```

| Method | Description |
|---|---|
| `VeilStack::new()` | create an empty stack |
| `add(Veil $veil): self` | append a layer (returns a new stack) |
| `removeWhere(\Closure $predicate): self` | drop layers matching a test |
| `filter(\Closure $predicate): self` | keep layers matching a test |
| `clear(): self` | empty stack |
| `sorted(): array` | layers in z-index order (`@return list<Veil>`) |
| `all(): array` | layers in insertion order |
| `count(): int` / `isEmpty(): bool` | size |
| `maxZIndex(): ?int` / `minZIndex(): ?int` | z-range (`null` when empty) |
| `composite(string $background, Position $vertical, Position $horizontal, int $xOffset = 0, int $yOffset = 0): string` | paint all layers at one shared anchor |
| `compositeAll(string $background, int $xOffset = 0, int $yOffset = 0): string` | paint each layer at **its own** `withPosition()` anchor, plus a stack-wide nudge (`$xOffset`/`$yOffset` shift EVERY layer on top of its own offsets — the anchor stays per-veil) — see below |

Both passes feed every layer the **accumulated** canvas (later veils see
earlier veils, including their dimming) and run each veil
`withoutSession()` so stacked painting always emits full frames (the stack
never diffs — full frames are its architecture, not an oversight). The
member veils keep a NULL `lastFullFrame()` (the clones throw their frames
away): scan/hit-test the **returned canvas**, not the members' session
state. Per-layer `withAnimation()` is inert on both passes too — the
stack calls `composite()`, never `animate()` — while each layer's static
style (dims, border, zones) paints as usual. A stack
holds at most `VeilStack::MAX_LAYERS` (256) layers. `add()` throws
`OverflowException` past the cap, so one frame's paint walk stays
bounded however much the caller stacks up. Each mutator copies the whole
layer list (value semantics), so building a stack is O(n²) pointer copies
— negligible under the 256 cap, which is also what keeps a hostile
caller's per-frame rebuilds bounded.

The stack reads each veil's `content()` **verbatim** — it performs no
sweep of its own. Untrusted payloads must be swept per-veil with
`withUntrustedContent()` *before* `add()`; a forged zone sentinel that
reaches the stack survives into the composited frame and mints a phantom
hit-test zone with the attacker's chosen id (see
[Security](#security--untrusted-content)).

### Per-Veil Placement: withPosition()

`withPosition()` stores an anchor + offsets **on the veil**:
`withPosition(?Position $vertical, ?Position $horizontal, int $x = 0, int $y = 0): self`
`compositeAll()` reads them — `vPosition() ?? Position::CENTER` vertically,
`hPosition() ?? Position::CENTER` horizontally, plus
`positionX()`/`positionY()`. Passing `null` for an axis clears that
anchor back to the stack default; the offsets always take the given
values. `compositeAll()` also takes optional `int $xOffset = 0,
int $yOffset = 0` that nudge EVERY layer on top of its own per-veil
offsets — the anchor stays per-veil, the nudge is stack-wide.

```php
<?php
use SugarCraft\Overlay\{Position, Veil, VeilStack};

$background = str_repeat("base canvas line ................\n", 6);

$stack = VeilStack::new()
    ->add(Veil::new()->withContent('[status]')
        ->withPosition(Position::TOP, Position::RIGHT, 0, 1))
    ->add(Veil::new()->withContent('[help]')
        ->withPosition(Position::BOTTOM, Position::LEFT, 2, -1));

echo $stack->compositeAll($background) . "\n";
```

### One Placement Value: Placement and place()

Every door above spells the same thing — a vertical anchor, a horizontal
anchor and a cell offset — and they all route through one placement path.
`Placement` is that value, and `Veil::place()` is the door that takes it:
`composite()` builds a `Placement` from its positional arguments,
`Veil::centered()` uses `Placement::centered()`, and the stack passes read a
veil's stored placement. `withPlacement()` stores one on the veil (the same
storage `withPosition()` writes) and `placement()` reads it back, an unset axis
reading as `CENTER`.

```php
<?php
use SugarCraft\Overlay\{Placement, Position, Veil};

$background = str_repeat("base canvas line ................\n", 6);

$tooltip = Veil::new()->withPlacement(Placement::new(Position::TOP, Position::RIGHT, -1, 1));

echo $tooltip->place('[tip]', $background) . "\n";            // the veil's own placement
echo Veil::new()->place('[ok]', $background, Placement::centered(0, -1)) . "\n";
```

## ModalStack

A host with several dialogs needs one answer to "which one is live?":
`ModalStack` keeps modals in push order, routes keys to the top one, and
paints them bottom to top over the host's frame. A modal implements
`Modal` — `render(int $cols, int $rows): string` and
`handleKey(KeyMsg $msg): KeyStep`, answering `KeyStep::keep($next)` to
replace itself or `KeyStep::close()` to close itself. Each layer's look and
placement is a `Veil` (default: the `Veil::centered()` preset, a 50%
backdrop at CENTER/CENTER). The order is push order; `withZIndex()` is not
consulted here.

> Shape change (pre-1.0): `handleKey()` no longer returns a positional
> tuple. `Modal::handleKey()` answers a `KeyStep` and
> `ModalStack::handleKey()` a `StackStep` — two types where one array shape
> was destructured with opposite leading-null meanings (sugar-overlay-047).

```php
<?php
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Overlay\{KeyStep, Modal, ModalStack};

final class Confirm implements Modal
{
    public function render(int $cols, int $rows): string
    {
        return "[ delete? y/n ]";
    }

    public function handleKey(KeyMsg $msg): KeyStep
    {
        return $msg->type === KeyType::Escape ? KeyStep::close() : KeyStep::keep($this);
    }
}

$stack = ModalStack::new()->push(new Confirm());
echo $stack->top() !== null ? "a modal is live\n" : "no modal\n";
echo $stack->render(str_repeat("host frame ............\n", 5), 24, 5) . "\n";

$stack = $stack->handleKey(new KeyMsg(KeyType::Escape))->stack;   // Escape closes it
echo count($stack) . " modals\n";
```

## Auto-Size (Deprecated)

There is no fixed-width/height mode in sugar-overlay: an overlay has
always been measured from its own content (border chrome included).
`withAutoSize()` / `autoSize()` predate that reality, do nothing at all,
and are retained only so old call sites keep compiling. New code should
not call them; border chrome applies unconditionally (see below).

## Border Chrome

Wrap the overlay in a sugar-style `Border` — `composite()` renders the
bordered block and measures/anchors it as the foreground. The border is
applied **whenever one is set**; no other flag is involved:

```php
<?php
use SugarCraft\Overlay\{Position, Veil};
use SugarCraft\Style\Border;

$bg = "..............................\n..............................\n..............................";
$fg = "[confirmation]";

$veil = Veil::new()->withBorder(Border::rounded());
echo $veil->composite($fg, $bg, Position::CENTER, Position::CENTER) . "\n";
```

`sugar-style` `Border` exposes static factories — `Border::normal()`,
`Border::rounded()`, `Border::thick()`, `Border::double()`,
`Border::block()`, `Border::ascii()`, `Border::hidden()`,
`Border::markdownBorder()` — plus `Border::catalog()`, which returns the
catalogue of preset borders as an array rather than a single `Border` —
and the rendering itself is done by `sugar-style` `Style`.
`withBorder(null)` clears the chrome.

## Click-Outside Dismissal

Hit-testing is self-contained: mark interactive content with `mark()`,
composite, hand the rendered frame to `scan()`, and the returned instance
answers `hit()` / `isClickOutside()` for mouse events.

```php
<?php
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Core\{MouseButton, MouseAction};
use SugarCraft\Overlay\{Position, Veil};

$bg = "..............................\n..............................\n..............................";

$veil = Veil::new()->withClickOutsideDismiss(true);

// mark() BEFORE compositing: the zone box is extracted from where the
// markers actually land on the canvas, so scan the REAL rendered frame.
$buttons = $veil->mark('ok', '[OK]') . '  ' . $veil->mark('cancel', '[Cancel]');
$frame   = $veil->composite($buttons, $bg, Position::CENTER, Position::CENTER);

$scanned = $veil->scan($frame);

// Which zone covers each cell of the canvas? (hit() coordinates are 1-based.)
foreach (range(1, 3) as $row) {
    $line = '';
    foreach (range(1, 30) as $col) {
        $line .= substr($scanned->hit($col, $row)?->id ?? '.', 0, 1);
    }
    echo $line . "\n";
}

$click = new MouseMsg(x: 1, y: 1, button: MouseButton::Left, action: MouseAction::Press);
echo ($scanned->isClickOutside($click) ? 'dismiss' : 'inside') . "\n";
```

Notes:

- `scan()` returns a **new** instance carrying the zones of that frame
  (a re-scan never retro-changes other clones). Ordinary `with*()` clones
  made *after* the scan carry the zones forward — the scanner rides the
  clone — while the pre-scan original stays unscanned. `hit()` returns
  the `Zone` at a cell or `null`; `Zone::$id` is the public id. Both
  `hit()` and `isClickOutside()` are **1-based**. `isClickOutside()`
  forwards `MouseMsg::$x/$y` straight into `hit()`, and SGR mouse reports
  — what terminals emit and sugar-core's `InputReader` decodes — are
  already 1-based, so construct the message from the report as-is.
  Convert only if your own event source counts from zero, and **add** one
  in that case. Shifting blindly puts every edge click one cell off,
  and a click on the canvas border then self-dismisses the modal.
- The 1-based cell space is the hit-test family's contract; `coveredCells()`
  is the one measure-before-render door that answers in **0-based** paint
  cells instead. Bridge by adding one to its `x` and `y` before asking
  whether a covered cell hits a zone — pinned by
  `tests/CoordinateBasisContractTest.php`.
- `scan()` throws `InvalidArgumentException` when the frame carries two
  zones with the same id (`sugar-mouse` refuses ambiguous zones) — keep
  `mark()` ids unique per frame.
- `isClickOutside()` requires dismissal to be enabled: with the flag off
  it always answers `false`; with the flag on but no prior `scan()` it
  throws.
- `scan()` sees zones from its own render only — zones do not accumulate
  across frames; re-scan after each render you want to hit-test. When you
  are on the diffing path, the frames `composite()` returns after the
  first are deltas that carry **no zone markers**; scan
  `$veil->lastFullFrame()` instead (see below).

## Buffer Diffing and RenderSession

`composite()` is stateful through a `RenderSession`: the first frame (or
any frame whose canvas dimensions changed) is emitted in FULL and
remembered; later frames at the same dimensions are compared against the
remembered output and emitted as a **diff** — a frame-open home anchor
(`\e[1;1H`) plus cursor-move sequences touching only changed cells. An
unchanged re-composite emits nothing at all: the sugar-cellbuffer
`DiffEncoder` MM03 contract encodes the empty op list to zero bytes, and
the home-CUP anchor rides NON-EMPTY streams only.

Direct session drivers get one extra cold-start rule, now carried by the
type: `RenderSession::diff()` returns a `DiffResult` whose `outcome` is
`Full`, `Delta` or `ColdPrime`. A fresh session has no baseline, so its
`diff()` answers **`ColdPrime`** — nothing painted, nothing remembered,
the session left untouched; prime it with `rememberFull()` (or take the
`beginFullFrame()` gate) and print your own initial full frame, or frame
one stays invisible and the screen desyncs silently. Deltas are then
diffed against the remembered frame one, so a cell frame one painted and
a later frame leaves blank is properly erased. `Full` and `Delta` bytes
are always safe to paint — a no-change `Delta` ships zero bytes and
painting nothing is exactly right. If a `rememberFull()` grant is still
armed when `diff()` is called — the driver skipped the gate — `diff()`
honours it and answers **`Full`** with the whole frame, already
remembered. The gate itself is split in two: `isFullPending()` is a pure
probe (probing it twice always returns the same answer; a debug call can
never burn the one-shot grant), `beginFullFrame()` is the consuming door
(call it once per frame, right before choosing the full path). The old
side-effecting `shouldEmitFull()` remains as a deprecated consuming alias
that emits an `E_USER_DEPRECATED` notice.

That is bandwidth-correct for a terminal redraw loop and surprising in a
demo: to force a full frame, use a fresh `Veil::new()`, call
`withoutSession()` (a copy with a brand-new session), or
`resetPreviousFrame()` (clears the remembered frame in place). A frame
with no cells at all resets the session, so the next composite comes out
full again.

> **Warning — the session is shared and mutable.** All `with*()` clones
> carry the *same* `RenderSession` object by design: `with*()` changes
> appearance, not render state. Compositing through a clone advances the
> original's diff memory too (and vice versa). If two render paths share
> one veil value — e.g. you keep a base modal in the model and derive a
> `withContent()` variant each frame — they interleave into one delta
> chain. For an isolated pipeline call `withoutSession()`, or construct a
> fresh `Veil::new()` per pipeline. `resetPreviousFrame()` mutates through
> the same shared session: it invalidates for **every** clone.

Over an SSH link a full frame is what costs: the Quick Start's frame is
89 bytes undimmed (209 once a 50% scrim wraps every row), while a
one-character change diffs down to 14 bytes. A diff whose cursor position
could not be trusted is what `resetPreviousFrame()` exists to recover
from. (These three figures are pinned live by `tests/ReadmeByteFigureTest.php`
— change the fixture, change the prose.)

> **Warning — deltas carry no zone markers.** The cursor-move diff is
> paint only: the `mark()` envelopes live exclusively in the FULL frame.
> Hit-testing on the diffing path must scan `$veil->lastFullFrame()` —
> the complete frame behind the most recent emission, exposed on both
> `Veil` and `RenderSession` — never the string `composite()` just
> returned. Scanning a delta finds zero zones, so every click reads as
> "outside" and a dismissal-enabled modal self-closes from frame two.

### Implementation Notes

Extended color operands saturate before any arithmetic runs: a `38;5;n`
palette index is clamped to 0–255 and `38;2;r;g;b` components to 0–255
each, so a hostile `38;5;300` cannot push the grayscale-ramp formula
(38;5;232–255 is the grey ramp, not the 6×6×6 color cube) past the
`0xRRGGBB` range the cell model stores (unclamped, it would have run the
ramp to 688 per channel — a value no frame can round-trip).

## Wiring into a Program

Everything so far is string-in/string-out; a live terminal program needs
the one place render state LIVES. The rule is short: **the session rides
in the model, not in the view.** Hold exactly one `Veil` in program
state and return its `composite()` from `view()`/redraw each tick. The
fresh-`Veil::new()`-per-frame habit that keeps demo snippets honest is a
bandwidth trade in a redraw loop — every frame primes a full emit:
correct, but it pays the whole undimmed frame's cost each tick. The live
consumers show both sides: candy-code composites overlays through three files —
`src/Renderer.php` and `src/Tui/Renderer.php` paint modal frames, and
`src/Tui/Components/AgentDashboardPane.php` renders through `Veil`;
`src/Chat.php` names the same `Veil` slot the palette uses only as a
picker-site docblock `@see` cross-reference — its session picker is
composited by `Renderer::render()` — not a compositing file itself.
Today those three composite sites news a veil per paint,
so each modal frame is a full frame, safe-but-heavy. For a modal that
lives across ticks and pays per keystroke over SSH, hold the veil in
state instead. `sugar-overlay/examples/` are the executable references
that run without a TTY.

```php
<?php
use SugarCraft\Overlay\{Position, Veil};

$bg = str_repeat("..............................\n", 3);

// The model holds ONE veil; the view() pass composites through it.
$veil = Veil::new();

echo $veil->composite('[dialog v1]', $bg, Position::CENTER, Position::CENTER) . "\n";
// First paint: the full frame (the gate routes it whole, per the rule above).
echo $veil->composite('[dialog v2]', $bg, Position::CENTER, Position::CENTER) . "\n";
// Second paint: a diff — anchor plus the changed cells only.

$veil->resetPreviousFrame();
// A child process (editor, pager, shell command) just owned stdout: the
// cursor position the delta chain trusts is no longer trustworthy.

echo $veil->composite('[dialog v2]', $bg, Position::CENTER, Position::CENTER) . "\n";
// Next frame comes out FULL again — the chain resynchronises itself.
```

Two corollaries of the shared-session warning above: hit-testing on this
path scans `lastFullFrame()`, never the delta just returned (deltas carry
no zone markers), and anything derived from the model veil — a
`withContent()` variant per tick — renders through the SAME delta chain,
which is the point: one remembered frame, one screen.

### Holding Your Veil

The rule above — the session rides in the model — has a door that makes it
the easy shape: `OverlayDriver`. It holds ONE `Veil` (and through it one
`RenderSession` and one `SegmentMemo`) for its whole life, so the retention
the diff machinery exists to give you actually survives from tick to tick.
The contract is one sentence: **a new instance re-tokenizes the world.**
Mint a `Veil::new()` per frame and every paint primes a full emit and
re-segments the backdrop from scratch — correct, but you pay the whole
undimmed frame every tick. Hold one driver and the second paint of unchanged
content ships zero bytes and re-walks zero rows.

```php
<?php
use SugarCraft\Overlay\{OverlayDriver, Veil};

$bg = str_repeat("..............................\n", 3);

// Hold ONE driver across ticks; it owns the veil, its RenderSession and its
// SegmentMemo, so the second paint of the same content re-walks nothing.
$driver = OverlayDriver::new(Veil::new()->withBackdrop(50));

echo $driver->render('[dialog v1]', $bg) . "\n";  // first paint: the full frame
echo $driver->render('[dialog v1]', $bg) . "\n";  // identical re-paint: an empty delta
echo $driver->render('[dialog v2]', $bg) . "\n";  // changed content: a diff

$driver->resize();  // a child process owned stdout — resync
echo $driver->render('[dialog v2]', $bg) . "\n";  // next paint comes out full again
```

Configure the veil you want at `OverlayDriver::new()` (backdrop, border,
placement) and vary the CONTENT per `render()` call — that is the axis a
resident modal moves on each tick. To hit-test on the diffing path, scan
`lastScannableFrame()` (the remembered full frame), never the delta
`render()` returns. For an appearance change mid-flight, derive a clone off
`veil()` (`->withBackdrop(...)`): every `with*()` clone shares the same
session and memo, so the retention survives the swap. candy-code's three
composite sites still news a veil per paint (safe-but-heavy); rewriting them
to a resident driver is a consumer change tracked outside this library's
group.

## Security — Untrusted Content

The compositor is marker-sensitive: U+E000/U+E001 zone sentinels become
**real hit-test zones**, OSC 8 sequences become **live hyperlinks**, and
SGR pen bytes restyle cells — all read straight out of the foreground and
background strings. `composite()`/`withContent()` therefore pass content
through **verbatim** (so this library's own `mark()` zones survive), which
means text from any source you do not control — network payloads,
transcripts, other processes — must be swept by you before it enters the
pipeline. Use sugar-core's sanitizer, which strips control sequences and
sweeps the U+E000/U+E001 zone-sentinel arena — forged and legitimate —
while preserving image markers (U+E002 and above):

```php
<?php
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Overlay\{Position, Veil};

$bg      = str_repeat("..............................\n", 3);
$hostile = (string) ($_ENV['MODAL_BODY'] ?? "fallback text"); // text from wherever you do NOT trust it

// Direct composite path: sweep raw payloads BEFORE marking. This
// sweep strips every U+E000/U+E001 sentinel — yours included — so
// hit-test zones must be added by mark() after the sweep, never before.
echo Veil::new()->composite(Sanitize::untrustedForMarkedFrames($hostile), $bg, Position::CENTER, Position::CENTER) . "\n";

// Content/stack path: sweep AT SET TIME. The stack reads content()
// verbatim — an unswept veil added to a VeilStack mints zones from
// forged sentinels — so untrusted bodies go through withUntrustedContent().
$veil = Veil::new()->withUntrustedContent($hostile);
echo $veil->composite($veil->content(), $bg, Position::CENTER, Position::CENTER) . "\n";
```

The two sweeps differ deliberately:

- `Sanitize::untrustedForMarkedFrames()` serves terminal-bound **marked
  frames**: it neutralizes control sequences and sweeps the ENTIRE
  U+E000 arena — forged sentinels and your legitimate zone markers
  alike — while leaving sugar-image's U+E002+ image-marker band intact.
  Order therefore matters: sweep the raw payload first, then `mark()`.
- `withUntrustedContent()` serves **display content**: it applies
  `Sanitize::untrustedForDisplay()` plus `stripZoneSentinels()` and
  folds TAB to its measured four cells. The frames-channel sanitizer is
  wrong here because its contract KEEPS CR and TAB — and both are
  geometry lies downstream. A bare CR repaints over cells the width math
  has already counted, desyncing the diff model from the screen. And a
  TAB stops at the terminal's next 8-column tab stop while `Width`
  reports four cells, so every clip and anchor computed from the
  measured width cuts the row short or past its end.

The law, exactly: **sweep the raw payload at the boundary, then
`mark()`, then `composite()`/`animate()`.** Marked frames go through
`Sanitize::untrustedForMarkedFrames()`; untrusted bodies entering
content/stack paths go through `withUntrustedContent()`; mark() only
text you swept and assembled yourself, never raw payloads (a payload
that contains sentinels mints its own zones if you skip the sweep).
Both sweeps preserve sugar-image's U+E002+ image-marker band.
And the law covers **both** inputs to `composite()`: a backdrop that is
not host-owned is just as attacker-reachable as the payload — forged
sentinels in the background mint real zones too — so sweep backdrop
text through the same doors.

## Zone Markers and Presentation

`mark()` wraps content in `U+E000 id U+E001 … U+E000 /id U+E001`
envelopes. These cost ZERO columns everywhere in the
compositor — measurement, clipping, and anchoring all treat them like
escape sequences — but they are not invisible: the id characters are
printable bytes, and a host that forwards a marked frame straight to a
dumb pipe (or to a logger) sees the zone id as plain text between two
private-use codepoints — placeholder-box garbage where the zone sat. The split is by consumer:

- the **scanner** needs the envelopes — `scan($veil->lastFullFrame())`
  reads them before anything is stripped;
- the **terminal you own** rides them harmlessly (private-use band);
- **presentation channels** you do not control (logs, plain-text
  fallbacks, paste-through) must strip first:
  `Sanitize::stripZoneSentinels($frame)` removes exactly the
  U+E000/U+E001 pair and leaves everything else — image markers included
  — byte-for-byte, but the id text between a pair survives as printable
  garbage. To remove whole `U+E000 id U+E001` envelopes (id included),
  use the tag-aware sweep `SugarCraft\Mouse\Scan::strip($rendered)`.
  (The fleet's live call today is the weaker door, not this one:
  candy-code's `src/Tui/Renderer.php` transcript path strips sentinel
  **bytes only** via `Sanitize::stripZoneSentinels()`, exactly the
  pair-vs-envelope split above.)

If your app never hit-tests, opt out entirely with
`Veil::withoutZoneMarkers()`: `mark()` then returns the content
byte-for-byte (id validation still throws — bad ids stay loud) and the
frame carries no envelopes to strip anywhere.

## Accessibility

Dismissal by click is only the pointer half of a modal. `Veil` ships no
dismissal key handling — wire that keyboard half in your app: bind
Esc/Enter to the same dismiss action `isClickOutside()` answers, and keep
focus movement inside sugar-focus / sugar-navstack so the overlay's
buttons are reachable without a mouse. For stacked modals the keyboard
half is already shipped: `ModalStack` routes keys to the top `Modal` via
its `handleKey()`.

The geometry your keyboard layer needs is published, not private: the
clone returned by `scan()` answers `zoneRects()` — every zone in scan
order as `{id, x, y, w, h}` — and `lastZoneRect($id)` — one zone's rect in
the same 1-based cell space `hit()` uses. The focus-ring recipe: carry a
focused zone id in your model, advance it across Tab/arrows by walking
`zoneRects()`, and after each render draw the ring the host's own way (an
inverse span or thin box over that rect) from `lastZoneRect()`. `hit()` is
the click-side reading of the same rect, so pointer and keyboard agree on
one geometry by construction. When an overlay opens, announce it: the
**text** you emit (a title line) is the screen-reader cue; a
`withBorder()` frame is a sighted-user affordance that only adds
box-glyph noise for terminal screen readers, so never treat it as the
announcement — users who want the box itself gone have
`Border::hidden()` and `Border::ascii()` from sugar-style. Return focus to the underlying pane when it closes.

`NO_COLOR` gets the opposite treatment: the renderer never reads the
environment, because which colors to use is the host's choice, not the
compositor's. A host that honours `NO_COLOR` passes the profile it
negotiated for its own styles, `withColorProfile($profile)`, and under
`Ascii` or `NoTty` the scrim writes nothing in any mode.

For motion, call `withReducedMotion()` whenever the user has asked their
platform to reduce it. The fleet-standard read is sugar-colorprofile's
`Probe::reducedMotion()` — but it sees only the `REDUCE_MOTION` /
`PREFERS_REDUCED_MOTION` environment variables, and a desktop
accessibility toggle reaches a terminal process only when exported into
its environment, so offer an in-app setting as well. With the flag set,
`animate()` treats every progress as 1.0 and paints the settled frame in
one shot: no dim-pen sweep, no travel. Without it — ordinary animation —
the scrim ramps with the animation instead of snapping to full opacity
at frame one.

## API Reference

The tables below cover **all public methods** of each class — a roster
transcribed from the shipped `src/` surface, not a hand-typed count.
`VeilStack`'s table lives with its section in
[VeilStack](#veilstack).

### Veil

The immutable overlay model. Every `with*()` setter returns a new
instance; the instance also carries a private render session (see
[Buffer Diffing and RenderSession](#buffer-diffing-and-rendersession)).

| Method | Description |
|---|---|
| `Veil::new(): self` | default veil (this lib's own `::new()` house factory — upstream's headline `overlay.New()` is the `tea.Model` wrapper, deliberately not ported; see [Divergences from Upstream](#divergences-from-upstream)) |
| `Veil::centered(string $content, string $backdrop, int $dimmingPercent = 50, int $xOffset = 0, int $yOffset = 0): string` | one-shot CENTER/CENTER composite — the library in one static call |
| `withBackdrop(int $opacity): self` | backdrop dim percentage (clamped 0–100; a truecolor grey pen — never the faint attribute); dims never compound, so the first scrim to touch a cell governs (see [Scrim modes](#scrim-modes)) |
| `withBackdropMode(DimMode $mode): self` | which pen the armed scrim writes: `Foreground` (the default), `Blend`, `Reverse`, `None` |
| `backdropMode(): DimMode` | current scrim mode |
| `withColorProfile(ColorProfile $profile): self` | colors the scrim pen may use (default `TrueColor`); a profile without color writes no scrim |
| `colorProfile(): ColorProfile` | current color profile |
| `withOpaqueForeground(bool $enabled = true): self` | fill short overlay rows to the block's width so no backdrop shows beside them (see [Ragged Foregrounds](#ragged-foregrounds)) |
| `opaqueForeground(): bool` | whether short overlay rows are filled |
| `withAnimation(AnimationKind\|Fade\|Scale\|Slide\|null $animation): self` | attach a transition for `animate()` |
| `animation(): AnimationKind\|Fade\|Scale\|Slide\|null` | current animation |
| `withZIndex(int $zIndex): self` | stack rank for `VeilStack` (higher paints later, on top) |
| `zIndex(): int` | current rank (default 0) |
| `withClickOutsideDismiss(bool $enabled = true): self` | arm click-outside dismissal for `isClickOutside()` |
| `clickOutsideDismiss(): bool` | whether dismissal is armed |
| `withAutoSize(bool $enabled = true): self` | derive dimensions from bordered content (deprecated) |
| `autoSize(): bool` | whether auto-size is on |
| `withBorder(?Border $border): self` | wrap content in sugar-style border chrome |
| `border(): ?Border` | current border |
| `withPosition(?Position $vertical, ?Position $horizontal, int $x = 0, int $y = 0): self` | per-veil anchor for `VeilStack::compositeAll()` (null = follow the stack anchor) |
| `withPlacement(Placement $placement): self` | store a placement on the veil (same storage as `withPosition()`) |
| `placement(): Placement` | the stored placement, an unset axis reading as `CENTER` |
| `place(string $foreground, string $background, ?Placement $at = null): string` | the one placement door: `composite()` at a `Placement` (null = the veil's own) |
| `vPosition(): ?Position` / `hPosition(): ?Position` | the stored vertical / horizontal anchors |
| `positionX(): int` / `positionY(): int` | the stored x / y nudges |
| `withContent(string $content): self` | set the payload — **verbatim**, a documented trust boundary (see Security) |
| `withUntrustedContent(string $content): self` | set the payload through the display sweep (forged sentinels and SGR/OSC bytes neutralised) |
| `content(): string` | the payload as stored |
| `isEmpty(string $content): bool` | static foreground door: does the content paint zero cells (empty, newline-only, or ANSI-only)? |
| `withoutZoneMarkers(): self` | disable zone marker injection; `mark()`/`scan()` then degrade compatibly (no new zones emitted) |
| `withReducedMotion(bool $reduced = true): self` | accessibility flag: `animate()` treats every progress as the settled end |
| `composite(string $foreground, string $background, Position $vertical, Position $horizontal, int $xOffset = 0, int $yOffset = 0): string` | paint the overlay over the background (first call emits a full frame, later calls the cell diff) |
| `animate(string $foreground, string $background, Position $vertical, Position $horizontal, float $progress, int $xOffset = 0, int $yOffset = 0): string` | paint one transition step — progress clamped to 0.0–1.0; `NAN` and `+INF` settle to the finished frame, `-INF` to the start |
| `coveredCells(string $foreground, string $background, Position $vertical, Position $horizontal, int $xOffset = 0, int $yOffset = 0): ?array` | the clipped rect the next `composite()` will paint, as `array{x, y, w, h}` with **0-based** `x`/`y` (add one per axis to meet the 1-based `hit()` space) — `null` when nothing lands on the canvas |
| `overflowFor(string $foreground, string $background, Position $vertical, Position $horizontal, int $xOffset = 0, int $yOffset = 0): ?array` | the overhang the canvas will clip away, as `array{clippedLeft, clippedRight, clippedTop, clippedBottom}` — measure before rendering (empty background = `null`, no clipping) |
| `applyBorderChrome(string $content): string` | wrap content in the border (unchanged when no border is set) |
| `mark(string $id, string $content): string` | wrap content in zone sentinels for hit-testing |
| `scan(string $rendered): self` | record the zone geometry of a rendered frame (returns the scanned clone) |
| `hit(int $col, int $row): ?Zone` | which marked zone covers a terminal cell (after `scan()`) |
| `lastZoneRect(string $id): ?array` | the clipped rect zone `$id` actually painted |
| `zoneRects(bool $afterMasking = false): array` | every scanned zone's rect as a scan-ordered list of `{id,x,y,w,h}` — use `lastZoneRect($id)` for the id-keyed door; `afterMasking: true` answers the spans that SURVIVE the last composite's overlay (each zone clipped against `lastCompositeRect()`: split zones keep their left span, swallowed zones drop, un-covered rows ride whole) |
| `isClickOutside(\SugarCraft\Core\Msg\MouseMsg $mouse): bool` | click-outside dismissal verdict; throws if the veil was never scanned |
| `splitLines(string $text): array` | line split with the trailing-newline rule shared by `Lines::split()` |
| `maxLineWidth(array $lines): int` | widest display width across lines |
| `lineWidth(string $line): int` | display width of one line (ANSI-aware) |
| `lastFullFrame(): ?string` | the remembered full frame (`null` on a pristine session) |
| `lastCompositeRect(): ?array` | where the last `composite()`/`place()`/`animate()` painted, as `array{x, y, w, h}` with **0-based** `x`/`y` (the same space as `coveredCells()`) — `null` when it painted no cell, or before the first paint; the after-the-fact placement door (`zoneRects(afterMasking: true)` clips backdrop zones against it) |
| `resetPreviousFrame(): void` | forget the remembered frame (next `composite()` re-emits full) |
| `withoutSession(): self` | copy with a fresh render session — resets the remembered frame, preserves everything else |

### Placement

Immutable anchor pair plus offset, shared by every placement door.

| Method | Description |
|---|---|
| `Placement::new(Position $vertical = CENTER, Position $horizontal = CENTER, int $x = 0, int $y = 0): self` | anchors plus cell offset |
| `Placement::centered(int $x = 0, int $y = 0): self` | CENTER/CENTER with an optional nudge |
| `withAnchors(Position $vertical, Position $horizontal): self` / `withOffset(int $x, int $y): self` / `offsetBy(int $dx, int $dy): self` | new placement with the anchors or offset replaced / moved |

### ModalStack and Modal

| Method | Description |
|---|---|
| `ModalStack::new(): self` | empty stack |
| `push(Modal $modal, ?Veil $veil = null): self` | put a modal on top (default veil: 50% backdrop, centered); throws `OverflowException` past `MAX_LAYERS` |
| `pop(): self` / `top(): ?Modal` / `all(): list<Modal>` / `isEmpty(): bool` / `count(): int` | stack access, bottom to top |
| `handleKey(KeyMsg $msg): StackStep` | route a key to the top modal; `->stack` is the replacement, `->cmd` the host command |
| `render(string $background, int $cols, int $rows): string` | paint every layer bottom to top (full frames) |
| `Modal::render(int $cols, int $rows): string` / `Modal::handleKey(KeyMsg $msg): KeyStep` | the modal contract: `KeyStep::keep($next)` / `KeyStep::close()`, `closed()` reads the state |

### DimMode

Enum of scrim modes for `Veil::withBackdropMode()` — a marker with no methods;
the arithmetic lives behind the doors that read it. See
[Scrim modes](#scrim-modes).

| Case | Meaning |
|---|---|
| `DimMode::Foreground` | truecolor gray foreground pen blended toward black — the shipped default |
| `DimMode::Blend` | that pen plus explicit `48;…` backgrounds composited toward the default by the same factor |
| `DimMode::Reverse` | `47;7` … `27;49` palette-relative swap; no color math, one fixed strength |
| `DimMode::None` | passthrough: the backdrop ships as it arrived |

### Position

Enum of anchors: `TOP`, `RIGHT`, `BOTTOM`, `LEFT`, `CENTER`,
`TOP_RIGHT`, `BOTTOM_RIGHT`, `BOTTOM_LEFT`, `TOP_LEFT`.

| Method | Description |
|---|---|
| `yOffset(int $fgHeight, int $bgHeight): int` | vertical base offset of an overlay of `$fgHeight` rows inside `$bgHeight` rows (corner cases centre on the other axis) |
| `xOffset(int $fgWidth, int $bgWidth): int` | horizontal base offset (negative when the overlay is wider; centering truncates toward zero like upstream — ragged blocks fold at the clipped extent) |

### RenderSession

The remembered-frame bookkeeping behind `composite()`'s diff emission.
Owns no terminal: it answers *what to emit*, `sugar-cellbuffer` encodes it.

| Method | Description |
|---|---|
| `new RenderSession()` | pristine session (first frame is always full) |
| `isFullPending(int $width, int $height): bool` | pure probe: would the gate say "emit whole" right now (nothing remembered, geometry changed, or an armed grant)? Probing never changes the answer |
| `beginFullFrame(int $width, int $height): bool` | consuming gate: the same answer, taken — call once per frame |
| `shouldEmitFull(int $width, int $height): bool` | **deprecated** consuming alias of `beginFullFrame()` (`E_USER_DEPRECATED`) |
| `rememberFull(string $output, int $width, int $height): void` | store a full frame as the diff baseline |
| `lastFullFrame(): ?string` | the stored frame (`null` until first remember) |
| `rememberCompositeRect(?array $rect): void` | store the painted rect for the frame about to emit (called by `Veil::place()`; hosts read it back through `Veil::lastCompositeRect()`) |
| `lastCompositeRect(): ?array` | the last painted rect (`null` until a composite paints a cell, or after `reset()`) |
| `diff(string $output, int $width, int $height, callable $bufferFactory, ?callable $rowFactory = null): DiffResult` | typed emission: `Full`/`Delta` bytes are safe to paint; `ColdPrime` means no baseline — the call painted and remembered nothing (a no-change `Delta` ships zero bytes, MM03) |
| `reset(): void` | forget everything (next emit is full) |

### OverlayDriver

The session-owning resident driver (sugar-overlay-005): hold one across paints
so the `RenderSession` and `SegmentMemo` retention survives — a new instance
re-tokenizes the world. The mutable companion to the immutable `Veil`: no
`with*()` setters, configure the veil at `new()` and vary the content per
`render()`.

| Method | Description |
|---|---|
| `OverlayDriver::new(?Veil $veil = null): self` | resident driver over a configured veil (default `Veil::new()`) |
| `render(string $foreground, string $background): string` | composite one frame through the held veil (first paint full, later paints the cell diff; unchanged content ships zero bytes) |
| `lastScannableFrame(): ?string` | the remembered FULL frame to feed `Veil::scan()` — a delta carries no zone markers |
| `resize(): void` | forget the remembered frame so the next `render()` resynchronises full (the WindowSizeMsg / child-owned-stdout handler) |
| `veil(): Veil` | the veil this driver owns — `scan()`/`hit()` it after `render()` |

### DiffResult

The typed return of `RenderSession::diff()` (sugar-overlay-018): a
`DiffOutcome` case — `Full`, `Delta` or `ColdPrime` — beside the `bytes`
to emit with it (`''` on `ColdPrime`). `Veil::composite()` unwraps the
bytes itself; only direct session drivers match on the outcome.

### MarkedFrame

ANSI/zone-aware width algebra for a single line — the shared knife behind
clipping and the security sweep. Static; every method treats SGR/OSC runs
as zero-width and wide glyphs as one column plus a straddle blank.

| Method | Description |
|---|---|
| `measure(string $line): int` | display width (a TAB counts four columns; a bare CR counts zero yet repaints column 0) |
| `measureSegments(array $segments): int` | width of a pre-tokenised segment list |
| `take(string $line, int $max): string` | first `$max` columns, never cutting a wide glyph in half (the straddled cell is blanked, never emitted as `?`) |
| `takeSegments(array $segments, int $max): array` | segment-level take (used by the clip path) |
| `drop(string $line, int $skip): string` | everything past `$skip` columns |
| `dropSegments(array $segments, int $skip): array` | segment-level drop (zone replay rides the same rules) |
| `isolation(string $line): string` | line re-sequenced so its own SGRs cannot leak past its end |
| `isolationSegments(array $segments): string` | segment-level isolation |
| `segments(string $line): array` | tokenise a line into text / sgr / osc / zone segments |

### Lines

| Method | Description |
|---|---|
| `Lines::split(string $text): list<string>` | split on `\n` with the trailing-newline rule (a closing `\n` does not open an empty line) |

### Cluster

| Method | Description |
|---|---|
| `Cluster::next(string $s, int $pos): string` | the grapheme/escape cluster starting at `$pos` (byte-safe forward step used by the walkers) |

### SgrWalker

The SGR/OSC pen walker behind `MarkedFrame` — it folds the bytes between
`\e[` and `m` into a pen state so a styled run costs zero columns. Static.

| Method | Description |
|---|---|
| `fold(string $params, array $pen): array` | fold one SGR parameter string into the pen state `{fg, bg, attrs}`; pure — carry in, fresh state out |
| `legs(string $params): array` | split a parameter string into colon legs, each `[code, subParameters]`; an empty string folds to one reset leg |
| `extendedColor(array $operands, bool $colonForm): ?int` | resolve a `38`/`48` extended-color leg (mode 2 truecolor, mode 5 xterm-256) to 0xRRGGBB, or `null` when the leg is malformed |
| `channel(int $component): int` | clamp one color component into 0–255 (saturating, never bit-masked) |
| `ansiColorToHex(int $idx, bool $bright = false): int` | base-16 palette entry as packed 0xRRGGBB (bright black is the fixed 0x7f7f7f) |
| `xterm256ToHex(int $n): int` | xterm 256-color index as packed 0xRRGGBB (16–231 the 6×6×6 cube, 232–255 the grayscale ramp) |

### AnimationFrame

Typed render of one animation step: `public readonly string $foreground`
plus `int $verticalOffset` / `int $horizontalOffset` (constructor
promoted, defaults 0).

| Method | Description |
|---|---|
| `new AnimationFrame(string $foreground, int $verticalOffset = 0, int $horizontalOffset = 0)` | build one typed frame |
| `AnimationFrame::fromArray(array $frame): self` | adapt the legacy array shape returned by `Slide::apply()` (until the 2.0 flip) |

### Animations

`AnimationKind` is the enum `FADE` / `SLIDE` / `SCALE`. The classes accept
an optional `SugarCraft\Spring\Easing\CubicBezier` easing; `null` selects
each class's documented default curve (Fade eases in-out, Slide out,
Scale out).

| Method | Description |
|---|---|
| `Fade::new(?CubicBezier $easing = null)` / `Scale::new(...)` / `Slide::new(...)` | sugar-overlay-native factories (curve-optional constructors — `__construct` takes the same optional `CubicBezier`; the antecedents are tui-overlay's Easing/Slide, since bubbletea-overlay carries no animation layer) |
| `easedProgress(float $progress): float` | the curve applied to raw progress |
| `Fade::apply(string $foreground, float $progress): string` / `Scale::apply(string $foreground, float $progress): string` | the rendered foreground for one step — Fade returns `''` at progress 0 and the verbatim text at 1, Scale reveals centred line windows |
| `Slide::apply(string $foreground, float $progress, Position $vertical, Position $horizontal): array` | the legacy array shape (until the 2.0 flip): `{foreground, verticalOffset, horizontalOffset}` — the travel lives in the offsets, not in transformed text; use `applyFrame()` (next row) for the typed form |
| `Slide::applyFrame(string $foreground, float $progress, Position $vertical, Position $horizontal): AnimationFrame` | the typed travel door: text plus the vertical/horizontal cell offsets for one step |
| `Fade::opacity(float $progress): int` | the scrim percentage (0–100) at one step |

## Shared Foundations

Built on the monorepo's cell model: sugar-cellbuffer `Buffer` powers the
diff, sugar-mouse `Scanner`/`Mark` the hit-testing, sugar-spring
`CubicBezier` the easing, sugar-style `Border`/`Style` the chrome, and
sugar-core `Width` the terminal-column measurement.

### Related Packages

For neighbouring jobs, the better tool often lives next door:
`sugar-toast` owns transient self-expiring notices (a toast ends itself;
a veil waits for you), plain `sugar-style` `Border` chrome fits a frame
with nothing behind it to dim, and `candy-scriptui` dialogs carry form
mechanics — fields, focus, validation — that this library deliberately
paints around but does not own. Beyond that split, the `Composite()`
core mirrors the Go antecedent; where it deliberately does not, see
[Divergences from Upstream](#divergences-from-upstream). The backdrop
dim, animation, z-index stacking and hit-test layers above that core
have no antecedent counterpart at all — they are this lib's own
additions, and the pre-port pattern research that shaped them is kept
in `docs/research/libraries/sugar-overlay-research.md`.

## Divergences from Upstream

Added 2026-11-13, pinned by `CompositeDeltaLawTest` (sugar-overlay-079/080).
Two `Composite()` branches of the Go antecedent are deliberately not
mirrored:

- **Single-line frames composite; no raw passthrough.** Upstream returns
  the fg **raw** when neither side contains a newline, ignoring width and
  placement entirely. Here a single-line fg over a single-line bg is laid
  out like any other frame (`"HI"` over `"abcd"` yields `HIcd`, not `HI`) —
  an improvement over the antecedent, but a divergence hosts comparing
  against upstream output will see.
- **An empty fg still dims.** Upstream passes the bg **verbatim** when the
  fg is empty; here the backdrop ramp applies to every row, so an empty
  foreground over `withBackdrop(n)` (`n > 0`) ships a fully dimmed canvas.
  Pure pass-through holds only at opacity 0. Because that canvas is a
  full-screen shadow with nothing to dismiss, `composite()` and
  `centered()` say so — one `E_USER_NOTICE` per veil lineage
  (`Veil::isEmpty()` is the pre-flight door; see
  [Backdrop dimming](#backdrop-dimming)).

Beyond those two branches, upstream's headline `overlay.New(fgModel,
bgModel, …)` `tea.Model` wrapper is intentionally not ported: model
lifecycle rides the host program's sugar-core `Model`, and `ModalStack`
is this lib's own answer to stacking — so `Veil::new()` is the
compositor's house factory, not a mirror of `overlay.New()`.

## License

MIT — see [LICENSE](LICENSE).

## Credits

Design antecedent: rmhubbert/bubbletea-overlay (Go). sugar-overlay's
compositor semantics mirror that package's semantics, but sugar-overlay is
its own codebase, and the two unmirrored branches are listed under
[Divergences from Upstream](#divergences-from-upstream).
