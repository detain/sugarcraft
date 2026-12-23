# SugarConstraints

> Formerly published as `sugarcraft/candy-layout` (renamed 2026-10). <!-- @rename-keep -->
> Namespace changed: `SugarCraft\Layout\` → `SugarCraft\Constraints\`. <!-- @rename-keep -->

<!-- BADGES:BEGIN -->
[![CI](https://github.com/detain/sugarcraft/actions/workflows/ci.yml/badge.svg?branch=master)](https://github.com/detain/sugarcraft/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=sugar-constraints)](https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=sugar-constraints)
[![Packagist Version](https://img.shields.io/packagist/v/sugarcraft/sugar-constraints?label=packagist)](https://packagist.org/packages/sugarcraft/sugar-constraints)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%E2%89%A58.3-8892bf.svg)](https://www.php.net/)
<!-- BADGES:END -->

Constraint-based greedy layout solver for terminal grids: hand it a `Region`
and one `Constraint` per pane, get back sub-regions that tile the area in
whole cells. Why not just `int(0.3 * $width)` per pane? Because a resize must
answer six panes at once — floors, caps, proportional fills, and rounding
leftovers all interact, and hand-rolled arithmetic distributes them
differently on every code path. The solver centralises that decision, keeps it
integer-exact for realistic frames (extreme-magnitude inputs are carve-out 4
below), and is stateless: identical inputs give identical frames — no
ambient state, nothing cached between solves. A "cell" here is a terminal
character column: the library places boxes and never measures text — sizing a
string with CJK, emoji, or combining marks is the caller's problem, and
`sugar-core`'s `Width::of()` answers it.

## Install

```sh
composer require sugarcraft/sugar-constraints
```

## Quickstart

The classic two-pane sidebar — a fixed-width rail and a content pane that
absorbs whatever width is left. The runnable version ships as
[`examples/sidebar.php`](examples/sidebar.php).

```php
use SugarCraft\Constraints\Constraint\Constraint;   // note: class inside the Constraint\ namespace
use SugarCraft\Constraints\{Direction, GreedySolver, Region};

$solver = GreedySolver::new();

$rects = $solver->solve(Region::fromSize(100, 20), Direction::Horizontal, [
    Constraint::length(24),   // sidebar:  24
    Constraint::fill(1),      // content:  76
]);
```

`solve()` returns one positioned `Region` per constraint, in list order —
output `x`/`y` are absolute cell coordinates. The input region's origin is
already included, so paint each returned box at its `x`/`y` as it is. The input may itself be a sub-area: pass
`new Region($x, $y, $w, $h)` (say, a span inset by borders) and the walk
places panes within it. The constraint array must be a **list**: `solve()`
refuses keyed or sparse arrays at the boundary with `InvalidArgumentException`
("Constraints must be a list (sequential array of Constraint); got a keyed or
sparse array") — and `demandOf()` shares the same guard.

When `SugarCraft\Style\Layout\Constraint` is also in scope (sugar-style's own
class shares the final name), alias this lib's and call the factories through
the alias:

```php
use SugarCraft\Constraints\Constraint\Constraint as Cell;

$cellFill = Cell::fill(1);   // same object as Constraint::fill(1), unambiguous name
```

At width 10 there is not enough room for both: the fixed pane keeps what it
can take first and the elastic pane collapses — `[10, 0]`. That degradation
is silent by design (see [Degradation](#degradation)).

A tour of every constraint type in one 100-column row, with real outputs:

```php
$rects = $solver->solve(Region::fromSize(100, 20), Direction::Horizontal, [
    Constraint::length(20),      // 20 cells — survives here only because the set's Min and Fill catch the reclaim (ladder step 6)
    Constraint::min(10),         // floor: stays 10 — Fill and Max ate the slack
    Constraint::fill(1),         // gets 1 cell
    Constraint::percentage(30),  // 30% of the span: 30
    Constraint::ratio(1, 3),     // 1/3 of the span: 33
    Constraint::max(50),         // ceiling: greedy up to 50, took 6 here
]);                                  // widths 20,10,1,30,33,6 — sum 100
```

## Choosing a layout strategy

- One content flow that sizes itself (paragraphs, form fields): reach for
  `sugar-flexbox`.
- Several panes split and re-resolved on every resize: this solver.
- An IDE-style center with vertical side stacks: the `Dock\*` surface below.

The first is a different package; the last is a different surface of this one.
Cross-references only — nothing here depends on sugar-flexbox.

## Types

```
Direction (enum)                 canonical split axis for the whole stack: Horizontal | Vertical,
                                 other(). sugar-style's Layout consumes this enum (its own copy was removed).
LayoutSolver (interface)         two methods: solve(Region, Direction, list<Constraint>) and demandOf(Region, Direction, list<Constraint>): int
  └─ GreedySolver (final)        the supported solver
  └─ CassowarySolver (final)     real two-phase simplex — the alternative solver option
Constraint (abstract class)      lives in the Constraint\ namespace, factories on Constraint
  └─ Length / Min / Max / Fill / Percentage / Ratio
Region                           x/y/width/height box — solver input AND output;
                                 withOrigin(int, int): Region translates without resizing
Dock\* (DockLayout/DockGeometry/DockSlot/Side)   standalone IDE-dock surface, no solver call
```

The static factories are instance-side only: `LayoutSolver::greedy()` through
the interface name is a PHP fatal (interface statics are bodyless) — construct
a concrete class.

## Constraint types

- `Constraint::length(int $n)` — fixed cell count. One exception: when a
  set has neither `Min` nor `Fill`, `Max`-clamp reclaims are shared with
  Length/Percentage/Ratio and inflate them (the **reclaim ladder** — step 6
  below).
- `Constraint::min(int $n)` — soft floor of `$n` cells. It takes **slack**
  (what the fixed reservation leaves over) directly only when the set has
  neither Fill nor Max, where on its own it absorbs the whole span. Otherwise
  it grows only from cells a Max clamp hands back, which it takes before Fill
  (proportional clamp under demand).
- `Constraint::max(int $n)` — ceiling, greedy: takes slack up to the cap, and its clamp pass can hand cells back to the rest of the set (ladder step 6).
- `Constraint::fill(int $weight = 1)` — proportional claim on the slack left
  after the **fixed reservation** (Length plus resolved Percentage/Ratio —
  step 2 below).
- `Constraint::percentage(int $n)` — `$n` of the solved-axis span,
  integer `0`–`100` inclusive (so 33⅓ is inexpressible; use `ratio(1, 3)`).
  The range is the input contract; sizes resolved on spans so huge that the
  `span × n` product overflows int64 fall under carve-out 4 below.
- `Constraint::ratio(int $numerator, int $denominator)` — `numerator/denominator`
  of the total span on
  the solved axis, reserved like a fixed size. It is **not** an aspect ratio:
  `solve()` is strictly single-axis, so `Ratio(2, 1)` makes a pane twice as
  *wide*, never height-locked to width.

The slack economy, per `GreedySolver`'s class docblock — which stays the
code-side mirror of this walk. The seven steps, condensed:

1. `Percentage` and `Ratio` resolve to absolute sizes against the span.
2. The **fixed reservation** sums: `Length` plus the step-1 sizes.
3. `Min` floors and `Max` ceilings are entered; if slack is smaller than the
   sum of floors, every `Min` clamps proportionally.
4. The remaining slack is distributed across `Fill` weights and, greedily up
   to each cap, `Max`.
5. When the set has neither `Fill` nor `Max`, the slack rides the `Min`s
   proportionally instead.
6. The **reclaim ladder**: the `Max`-clamp pass hands back over-allocated
   cells in the order Min → Fill → everything else, and only a set with no
   `Min` and no `Fill` lets "everything else" reach Length/Percentage/Ratio.
7. Demand above supply shrinks regions proportionally and hands the floor
   loss back one cell per shrunk region; a **well-constrained set** — one the
   walk finishes without gap or overflow — then tiles the span exactly.

In action: Fill and Max share the slack first (Max weighted by its cap, then
clamped to it); a `Min` takes slack directly only when there is neither. The
clamp pass then hands back what Maxes gave up: to the `Min` first when there
is one, then to `Fill`, and otherwise to the fixed sizes. That last rung is
how a "fixed" `length(10)` becomes 95 in
`[length(10), max(5)]@100 → [95, 5]`. Every one of these shapes is pinned in
`tests/SolverEdgeCaseTest.php` and swept for the sum law by
`tests/WidthSumInvariantSweepTest.php`.

**Rounding and overflow.** Sizes are whole cells, so `floor()` loses
fractions; the solver hands those cells back so the regions still tile the
span: slack residue rides the first Fill (or the first Max when no Fill is
present), Min-only slack rides the first Min, and with neither Fill nor Max
in the set a Percentage/Ratio shortfall of at most N−1 cells (N = their
count — the most N floored shares can lose) is reclaimed earliest-first.
With a Fill or Max, that shortfall rides the first Fill or Max along with the
rest of the slack. A larger gap is slack the constraints
never asked for and stays open. When fixed demand exceeds the span, regions
shrink proportionally and the floor loss is returned one cell per shrunk
region — silently, because a terminal resized below its fixed panes is a
normal runtime state, not an error. `withoutOverflowTruncation()` keeps every
region at its full base size instead (the layout runs off-grid).

## Solvers and policy toggles

| Entry | What it does |
| --- | --- |
| `GreedySolver::new()` | default policy: floor split, remainder to the FIRST region, proportional overflow truncation |
| `GreedySolver::greedy()` | byte-identical alias of `new()` (factory symmetry) |
| `GreedySolver::compat()` | sugar-panels `distribute()` parity bundle: round-split + remainder-to-last + non-truncating overflow |
| `GreedySolver::minShareFloor(int $cells = 1, int $reserveGap = 0, int $reserveLead = 0)` | dedicated construction door for the sequential min-share floor — the compat knobs arrive at the mode's truth (floor split, remainder to the LAST region, truncation on) rather than being inherited, for instances built engaged rather than retuned |
| `->withRoundSplit(bool $on = true)` | `round()` instead of `floor()` for Percentage/Ratio sizes |
| `->withRemainderToLast(bool $on = true)` | rounding remainder rides the LAST region instead of the first |
| `->withoutOverflowTruncation()` | on overflow every region keeps its full base size (off-grid) |
| `->withOverflowTruncation(bool $on = true)` | inverse knob: re-enables (or with `false`, disables again) proportional overflow truncation — `compat()` is the factory that starts non-truncating, so this is how a compat instance re-arms it |
| `new GreedySolver(bool $roundSplit = false, bool $remainderToLast = false, bool $truncateOverflow = true, int $minShare = 0, int $reserveGap = 0, int $reserveLead = 0)` | public six-named-arg constructor — a supported entry point (sugar-style's `SolverFactory` and `CassowarySolver` construct through it; the zero-arg call preserves the legacy defaults byte-for-byte). Negative `$minShare`/`$reserveGap`/`$reserveLead` throw `InvalidArgumentException`; all six fields are public readonly, so the resolved policy reads back off the instance |
| `->withMinShare(int $cells = 1, int $reserveGap = 0, int $reserveLead = 0)` | sequential "reserve ≥N cells (columns on the horizontal axis, rows on the vertical) per unplaced region" floor over Fill weights — reproduces sugar-panels's non-flex `distribute()` byte-for-byte. While engaged the floor ignores the compat knobs, so the mutator resets `roundSplit=false` + `remainderToLast=true` (the mode's truth) and leaves `truncateOverflow` alone; `GreedySolver::minShareFloor()` is the dedicated construction door with the same truth. It is its own proportional path: a set containing anything that is not `Fill` is refused with `InvalidArgumentException` ("Min-share floor supports only Fill constraints (proportional split); got …") on both axes |
| `GreedySolver::solveStatic(Region $area, Direction $dir, array $constraints)` | legacy no-instance entry for the pre-immutable default policy. Argument order matches `solve()` (reordered 2026-11 — repo grep found no external positional callers of the old transposed order); prefer an instance for the compat() toggles. |
| `CassowarySolver::new()/cassowary()` | the alternative solver: a real two-phase simplex (Bland's rule, largest-remainder integerisation) re-armed per the 2026-12 owner ruling — a feature, not a shim. Policy divergences from `GreedySolver` are pinned in `tests/CassowarySolverTest.php` |

The compat knobs exist for one reason: `sugar-panels` retired its hand-rolled
distribution helpers against this package while keeping its golden frames
byte-identical. Parity is pinned here by `tests/GreedySolverCompatTest.php`,
which encodes expected splits hand-computed from sugar-panels's
`distribute()`/`distributeFlex()` semantics — it runs this package only, not
the upstream golden suite; a full case sweep found
zero divergences. New code should use
the default policy — compat mode exists to reproduce a specific history, not
as a general recommendation.

`CassowarySolver`'s original Big-M simplex never converged (it hit the
1000-pivot cap on every call, including trivial layouts, and silently
returned wrong state; its Ratio path returned 0). It was rewritten from
scratch as a two-phase simplex: phase 1 drives structural artificials to zero
(no silent partial state — non-convergence now throws loudly at a pivot cap),
phase 2 minimises the tiling objective with Bland's anti-cycling rule, and the
rational vertex is integerised with largest-remainder distribution. The
objective encodes Min floors and Max caps as REQUIRED-cost rows, Length /
Percentage / Ratio targets as PREFERENCE-cost soft rows, Fill as a shared
free splitter, and the untiled gap as the cheapest variable — so every
constraint family the interface documents is now solved by real linear
programming — at real cost: probe-measured 2026-12-17 (PHP 8.3, CLI), one
solve of the two-constraint quickstart runs ~0.07 ms against
`GreedySolver`'s ~0.004 ms, and a ~210-constraint frame ~64 ms against
~0.17 ms, so re-solving every `WindowSizeMsg` through this route is a
deliberate trade. It stays a deliberate OPT-IN: GreedySolver remains the
default. Recorded policy divergences:

- degenerate all-Min slack settling at a simplex vertex instead of the greedy
  proportional split (pinned in `tests/CassowarySolverTest.php`);
- over-constrained sets degrading via the cheapest-deviation vertex (pinned);
- no Max-reclaim inflation ladder (pinned);
- `[percentage(33), percentage(33), percentage(33)]@100` splits `[34, 33, 33]`
  under greedy — the first region takes the rounding remainder — and
  `[33, 33, 33]` under cassowary, leaving one column untiled (both routes
  measured 2026-12-17).

## Tiling guarantee — and its five carve-outs

`solve()` tiles the region exactly for every well-constrained set: the widths
(or heights) sum to the region's total. Five deliberate exceptions:

1. **Under-constrained fixed-only sets keep their gap.** `[percentage(30)]@100`
   yields one 30-wide region and 70 untiled columns — the constraints never
   asked for more.
2. **`compat()` / `withoutOverflowTruncation()` runs off-grid on overflow by
   design:** `[length(60), length(60)]@100` yields 60+60 = 120.
3. **Zero total elastic demand keeps its gap.** `[fill(0)]@100` yields one
   0-wide region: a `Fill` weight of 0 is weightless, and with no positive-
   weight recipient the span is never absorbed — the slack stays untiled.
4. **Extreme-magnitude inputs ride float arithmetic.** The `span × n` /
   `span × numerator` products are unguarded, so beyond int64 they leave
   exact integer arithmetic: resolved sizes then carry IEEE-754 rounding,
   and a final cast that exceeds int64 makes `Region` construction throw a
   misleading negative-width `InvalidArgumentException` naming components the
   caller never passed (probe, 2026-11: `percentage(100)` on a
   `PHP_INT_MAX`-wide frame reported `width=-9223372036854775808`). Terminal
   frames never approach that scale; the behavior is documented, not
   guarded.
5. **A Max-only set keeps the shortfall of its caps.** Max is a ceiling, and
   when every member is a Max, nothing grows past its cap to take the slack:
   `[max(40), max(40)]@100` yields 40 and 40, leaving 20 columns untiled. Adding
   any Length, Percentage, Ratio, Fill or Min member absorbs the slack.

The first two are pinned in `tests/`; the last three are probe-measured, and
all five are called out on the
`LayoutSolver` interface docblock — check them before painting a pane
edge-to-edge off the sum law.

## Degradation

Over-constrained splits truncate **silently**: it is the ordinary state of a
TUI resized below its fixed panes, it recurs every frame, and a warning on the
default handler would print into the terminal the layout is drawing.
`GreedySolver::demandOf(Region, Direction, array): int` answers the
comparison for you — fixed sizes are exact, Percentage/Ratio resolve against
the span under the instance's rounding policy, Min floors sum, Max caps
ceiling, and Fill contributes 0; demand above the area's solved axis
(`area->width` / `area->height`) says the set cannot be satisfied whole.
Which pane lost what is still not tellable without duplicating the allocation
walk, so prefer `withoutOverflowTruncation()` (host-side clipping) when
collapse must be visible and distinguishable. Zero-area panes appear in the
output unflagged in both modes.

## Integration and performance

The solver is stateless — nothing to cache, and re-solving on every
`WindowSizeMsg` is the intended pattern (and what sugar-panels and candy-code's
Dock do). Measured envelope (2026-11, PHP 8.3.6 dev box, CLI): ~0.01 ms for
the six-constraint quickstart, ~0.15 ms for a dashboard-sized frame of ~210
constraints, and linear growth to 100k constraints (~95 ms for one solve) —
fixed-point divergence is structurally impossible because no relational
constraints survive the simplex retirement.
Every `DockLayout` slot mutator — `withSlotAdded()`, `withSlotRemoved()`,
`withSlotMovedTo()` — scans all docked slots, O(n) per call, so assembling or
dismantling a large stack is quadratic: a 1,500-slot add chain and its
removal chain each measured ~2 s here. Batch with `fromArray()` (a single
linear pass) or keep stacks human-sized.

The two unknown-pane mutators differ **deliberately**: `withSlotRemoved()` is
an idempotent no-op for an undocked id (teardown paths want "already gone" to
be success), while `withSlotMovedTo()` throws (a move of a never-docked pane
can only be a caller bug). For stack weights, `withStackWeightFor(side, paneId,
num, denom)` retargets by pane id — a removal that shifted the stack after the
caller last looked can never make a positional index weight the wrong slot —
and names the miss instead of trusting `0..count-1`.

## Expressivity limits

- **One constraint per region, no combination API.** "30% but never under
  20" and "grow with slack, floor 10, cap 50" cannot be expressed — there is
  no `andThen`/pairing between the six factories.
- **No caller-facing strength or priority vocabulary.** This port has no
  `REQUIRED`/`WEAK` or edit-constant concept on the public surface: every
  `Constraint` is an equal-rank input to one deterministic walk. The
  `CassowarySolver` route does carry an internal two-tier cost hierarchy —
  Min/Max encoded as REQUIRED-cost rows, Length/Percentage/Ratio as
  PREFERENCE-cost soft rows — but hosts cannot set strengths through it.
- **Floors are soft.** `Min` clamps proportionally under demand; `Length`
  truncates; the reclaim ladder can inflate "fixed" types (above).
- **No aspect-ratio lock** — `Ratio` is single-axis (above).
- **Dock sides: exact widths ride the center floor.** `withFixedColumns()`
  grants exact columns (below) but a fixed side that starves the center below
  `centerMinCols` is dropped by the degradation ladder — exactness never
  outranks the center's floor.
- **Spare cells go first-wins by list order, weight-blind** — a 101-span
  `[fill(1), fill(2)]` yields `[34, 67]`; the ordering of your list is part
  of the layout.
- **Half-height dock panes vanish on one-row frames** (the stack gap is a
  fixed row).
- **Non-goals (2026-12-17).** margin, a spacing `Spacer`, `Flex`, and
  `Constraint::Segment` are absent and unplanned — ratatui's frame-level
  margin/spacing/fill vocabulary has no counterpart here: the dock divider is
  the only gap primitive, the fixed stack row the only spacing, and the six
  factories above are the whole constraint type roster.

## Shared foundations

`sugar-constraints` is a **foundation package**, dependency-free with zero
runtime requires. Consumed by `sugar-style` (`Layout\Solver` routes every
split through it, env-selectable via `SolverFactory`), `sugar-panels`
(compat mode + min-share floor), `candy-code` (the `Dock\*` surface), and
`candy-sql` (dashboard page). `sugar-forms` requires it and exposes
`Form::withConstraints()`, but that knob is currently dormant — stored, never
solved. `sugar-widgets` does not consume it. The stable surface is the
`LayoutSolver::solve()` contract, the `Constraint` factories, and the
`Dock\*` API; `Expression` is live inside `CassowarySolver`'s simplex encode
path — every LP row is one Expression before tableau assembly — and still
`@internal`: fully immutable, never part of the supported surface, so no
downstream lib should depend on it. The 2026-11 freeze made `constant()` the
bare reader, moved the factory to `ofConstant()`, and made `withConstant()`
the fluent door.

`Region` here is deliberately distinct from `SugarCraft\CellBuffer\Region` in
sugar-cellbuffer (a leaf-package name collision that keeps sugar-constraints
dependency-free); sugar-style's `RegionBridge` converts between them.

## Dock layout

`SugarCraft\Constraints\Dock\*` is an original SugarCraft primitive (no
upstream mirror) for the classic IDE/TUI dock: a primary center pane with
optional left and right stacks, each stack holding zero or more pane slots
split vertically by rational weights. Everything is immutable — the solver's
flag mutators and the dock mutators alike return new instances via a
hand-rolled `mutate()` (the package is dependency-free, so no sugar-core
`Mutable` trait).

**Construction doors.** `DockSlot::new(string $paneId, int $weightNum = 1,
int $weightDenom = 1)` and `DockSlot::withWeight(int $num, int $denom)` both
run the same guard: a non-empty id and a weight numerator **and** denominator
of at least 1 — a value below that throws `InvalidArgumentException`.
`DockGeometry::new()` is the validating door for untrusted payloads (every
region must be a `Region`, every divider column an `[x => int, side => Side]`
row); the paint path's `@internal` `solved()` skips that scan because
`DockLayout::resolve()` built the bytes itself. `DockLayout::new()`'s default
column shares are the public consts `DEFAULT_SHARE_NUM = 1` /
`DEFAULT_SHARE_DENOM = 3` — thirds left and right.

```php
use SugarCraft\Constraints\Dock\{DockLayout, Side};
use SugarCraft\Constraints\Region;

$dock = DockLayout::new('chat')                 // center id; empty sides, 1/3 column shares
    ->withSlotAdded(Side::Left, 'files')
    ->withSlotAdded(Side::Left, 'git')
    ->withSlotAdded(Side::Right, 'term')
    ->withStackWeight(Side::Left, 0, 2, 1);     // files takes twice the rows of git

$geometry = $dock->resolve(Region::fromSize(100, 30));
$geometry->regionFor('files');                  // Region(0, 0, 32, 19)
$geometry->regionFor('git');                    // Region(0, 20, 32, 10)
$geometry->regionFor('chat');                   // Region(33, 0, 34, 30)
$geometry->dividerColumns();                    // [['x' => 32, 'side' => Side::Left], ...]
```

`$geometry->regions` iterates in insertion order — left stack, center, right
stack — but treat the pane ids as the only identity contract. Dropped panes
are ABSENT from `$geometry->regions` (the iterable tell), while `regionFor()`
answers the same `null` for them as for never-docked ids and degenerate
frames — compare against the input `DockLayout` to tell them apart.
To read the plan's intent rather than its result: `slots(Side)` lists the
docked `DockSlot`s in order, `columnShare(Side)` answers the effective
`num`/`denom` pair (the read-back door for clamps), and `isEmpty()` on the
geometry is true only for a degenerate frame.

**Degradation ladder.** `resolve()` never throws on small frames: a side
column is raised to `sideMinCols` only while the center keeps `centerMinCols`;
if no plan satisfies both floors, the side with fewer slots drops (ties drop
Left), then the remaining side, and finally the center takes the whole frame.
Degenerate (zero-width/height) frames resolve to empty geometry — the host
decides the fallback. The center region rides inside `$geometry->regions`
under its pane id. A side whose share floors to 0 columns (raise refused
while the center still meets its floor) intentionally keeps its divider and a
width-0 region — the frame stays exactly tiled; hide a side by removing all
of its slots.

**Shares.** Column shares are rational `[num, denom]` pairs (like candy-code's
`Tui/SplitLayout`, referenced but not depended on). `withColumnShare()`
**throws** on malformed rationals (numerator or denominator < 1) and **clamps**
requested magnitudes down under the pair rule — once the other side holds its
share, a tightened side caps at 1/2 minus that share, that is
(otherDenom − 2·otherNum) / (2·otherDenom), floored to whole columns. With the
default right share of 1/3 the left side caps at 1/6: on a 100-column frame
that floors to 16 columns, which `resolve()` then raises to the 20-column side
minimum while the center keeps its 24; on a 300-column frame the cap is 49.
Those 24/20 floors are the `withMinimums($centerMinCols, $sideMinCols)` pair —
the ladder reads them per frame.
The mutator stores the **effective** share — read `columnShare($side)` back to
observe a clamp that fired; hosts that would rather hear about it at the call
use `withColumnShareExact()`, which refuses a clamped request with
`InvalidArgumentException` naming the ceiling. The center stays the primary
surface. The comparison is an integer cross-product —
exact for realistic magnitudes; shares near `PHP_INT_MAX` overflow it into
float arithmetic and the ceiling can bind incorrectly, while `resolve()`
itself still degrades safely and never throws. The shipped creation default is thirds left+right, which
sums to 2/3 and predates the tightening ceiling. The ceiling is a mutator
policy: `fromArray()` restores persisted shares verbatim so round-trips are
lossless. Stack heights are split in exact integer arithmetic over the
weights' common denominator (no float ever decides a boundary row), so a
stack weight set whose scaled sum would exceed `PHP_INT_MAX` is refused with
`InvalidArgumentException` at the mutator or manifest that introduces it —
`resolve()` itself never throws.

**Fixed columns.** `withFixedColumns(Side, int $cols)` claims EXACTLY that many
columns for a side before the share pass — the "20 columns, always" sidebar the
share-only surface could not express (1/5 of 100 is 20, of 300 it is 49; fixed
20 is 20 on both frames). Share-driven sides split the reduced pool with their
rationals; the `sideMinCols` raise never touches a fixed side (a raise would
undo the declared exactness), and the center's floor still outranks exactness:
a fixed side that starves the center below `centerMinCols` is dropped by the
same degradation ladder that removes share-driven starvers. `$cols = 0`
returns the side to share-driven planning — the default, and the reason every
pre-existing shape resolves byte-identically. Fixed widths ride the version-2
manifest (`'fixed' => ['left' => n, 'right' => m]`); a share-driven dock keeps
emitting the byte-identical version-1 shape, and `fromArray` accepts both.

**Gutters.** The stack gap is one fixed row (internal constant). The divider
width is fixed at 1 column with no public configuration:
`DockLayout::__construct` is private, `new()` takes only the center pane id
(default: the neutral `'center'` — one app's vocabulary is not a library
fact; pass your own id explicitly) and hardcodes the divider, every `with*()`
preserves it, and `fromArray()` forces 1 — it is not part of the persisted
shape. The constructor guard refuses any other value, so no host can drift
from the persisted shape even through the private surface.

**Persistence.** `toArray()`/`fromArray()` ship an exact versioned shape:
`['version' => 1, 'center' => 'chat', 'sides' => ['left' => [['id' => …, 'weight' => [n, d]], …], 'right' => […]], 'columnShare' => ['left' => [1, 3], 'right' => [1, 3]], 'minimums' => [24, 20]]`
— that exact v1 shape while the dock is share-driven; a dock with fixed
columns emits version 2 plus a `'fixed' => ['left' => n, 'right' => m]` map.
`fromArray` accepts version 1 or 2 (missing or out-of-range `version` is
refused; an absent `fixed` key means `[0, 0]`, so every v1 blob round-trips
byte-identically).
Malformed manifests throw `InvalidArgumentException` naming the failed key —
including a slot id that collides with the center pane's (a pane has exactly
one home; `withSlotAdded()` refuses the same collision). `dividerCols` has no
public mutator and is not persisted.

## Development and tests

After `composer install`, the examples run directly: `php examples/sidebar.php`
walks the horizontal quickstart (fixed rail, elastic content, a crushed frame),
`php examples/vertical.php` runs the same walk on `Direction::Vertical` — where
a "cell" is one text row — and `php examples/dock.php` resolves the `Dock\*`
surface (center pane, weighted side stacks, and the small-frame ladder that
drops sides instead of throwing). The suite lives in `tests/`
(`vendor/bin/phpunit -c phpunit.xml`). Every fenced `php` block in this README
is executed by `tests/ReadmeSnippetsTest.php`, which also asserts
`examples/sidebar.php` prints the exact frames quoted here — the snippets
cannot rot.

## Credits & inspiration

Originally inspired by the [ratatui](https://github.com/ratatui/ratatui)
layout constraint system and Badros & Borning 2001, "The Cassowary Linear
Arithmetic Constraint Solving Algorithm" — this port now ships a real
two-phase simplex as the opt-in `CassowarySolver`, but still implements
neither the strength/priority vocabulary (see Expressivity limits);
SugarCraft is developed as a native PHP project.
