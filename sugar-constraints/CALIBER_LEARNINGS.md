# CALIBER_LEARNINGS: sugar-constraints

## Session Learnings

### 2026-05-28 — Cassowary + Greedy co-existence
Pattern: Extracted Cassowary + Greedy layout solvers into sugar-constraints in step-03. GreedySolver is golden-parity with sugar-style. Cassowary is simplified prototype — full simplex with Big-M method.
> **ERRATUM 2026-11-03:** Historical. The "full simplex with Big-M method"
> prototype was deleted 2026-07-10 (row below) — `CassowarySolver` is a
> delegating shim today, and the package's headline is greedy-first.
> Golden-parity pins now live in this lib's suite against **sugar-panels**'s
> own golden tests (compat mode); sugar-style consumes via `SolverFactory`
> rather than serving as the parity source.
> **ERRATUM 2026-12-13:** Historical again — the shim ended. `3543167db1`
> re-armed `CassowarySolver` as a real bounded two-phase simplex on the owner
> directive (upstream plan, 2026-12): "It is a feature, not a shim."
> GreedySolver remains the default; "delegating shim today" is no longer
> current truth.
Anti-pattern: None identified yet.
Source: step-03 ai/sugar-constraints-new

### 2026-07-10 — CassowarySolver hard-deprecated → GreedySolver
Anti-pattern (two shipped bugs in the Big-M simplex prototype):
  1. **Never converged** — `solveCore()` hit its 1000-pivot cap on EVERY call,
     including trivial pure-Length sets, then silently returned partial/garbage
     state (the fail-fast `throw` was commented out to avoid reddening tests).
     Bland's-rule pivot selection did not fix the cycling.
  2. **Ratio-returns-0** — the Ratio path produced 0 instead of the ratio size.
Fix: `CassowarySolver::solve()` now emits `E_USER_DEPRECATED` and delegates
WHOLLY to `GreedySolver` (which correctly supports every constraint type, so
delegation also FIXES the Ratio bug). Did NOT rewrite the simplex — too risky
for a foundation lib. Deleted the dead pivot loop + its helpers (Variable,
Relation, ConstraintDef, EditInfo, Tableau); kept `Expression` (still tested).
Only in-repo caller is sugar-style `SolverFactory` (env-gated), which
constructs but never calls `solve()`, so the deprecation is inert downstream.
Pattern: `expectDeprecation()` was REMOVED in PHPUnit 10 — assert deprecations
via a scoped `set_error_handler(..., E_USER_DEPRECATED)` that captures + swallows,
restored in `finally`. Keeps the suite green under `failOnWarning=true`.
Also: GreedySolver `applyMaxClamp()` divided by zero when every reclaim
recipient was `Fill(0)` (weight-sum 0) — guarded with an equal-shares fallback.
Region now rejects negative x/y/w/h (matches the constraint value-objects).
Source: ai/sugar-constraints-solver-deprecate
> **ERRATUM 2026-11-03:** "constructs but never calls solve(), so the
> deprecation is inert downstream" was FALSE as of the fix-lane audit:
> sugar-style's `Layout\Solver` calls `solve()` on every split when
> `SUGARCRAFT_LAYOUT_SOLVER=cassowary` selects it via `SolverFactory`, so the
> `E_USER_DEPRECATED` warning DOES fire downstream. The rest of the row stands.
> **ERRATUM 2026-12-13:** Historical. The delegation ended the same way:
> `3543167db1` re-armed this class as a real two-phase simplex on the owner
> directive (upstream plan, 2026-12, "It is a feature, not a shim") — `solve()`
> no longer delegates WHOLLY to `GreedySolver`; the two are now independent
> solvers with pinned divergences (tests/CassowarySolverTest.php). The rest of
> the row stands.

## 2026-09-22 — Dock layout primitive (src/Dock/*)

- **Leaf-package immutable-fluent without sugar-core.** composer.json requires
  only `php ^8.3`, so the `Mutable` trait is off the table: each Dock class
  hand-rolls `private function mutate(array $changes): self` as
  `new self(...array_merge(get_object_vars($this), $changes))` over a private
  promoted-readonly ctor (DockSlot is the exception: public readonly props +
  static guard, mirroring Region.php exposure). Pattern borrowed from
  sugar-style Style.php, pattern-only, never imported.
- **GreedySolver NOT reused.** Dock columns/rows are pure rational arithmetic
  (floor + residual-to-last); routing through constraint objects would add
  indirection with no expressive gain. Region is reused as the sole geometry VO.
- **Rational shares [num,denom]** echo candy-code Tui/SplitLayout in prose,
  not dependency. The 1/2 pair ceiling is a *mutator policy* of
  withColumnShare() (clamps, never throws) — deliberately NOT a state
  invariant, because new()-thirds (1/3+1/3 = 2/3 > 1/2) and verbatim
  fromArray() restore must both persist so toArray/fromArray round-trip
  identity holds. resolve() absorbs over-grown manifests via the ladder.
  > **ERRATUM 2026-11-03:** "(clamps, never throws)" is incomplete —
  > `withColumnShare()` THROWS `InvalidArgumentException` when the numerator
  > or denominator is below 1; only well-formed rationals get clamped down by
  > the pair-rule magnitude ceiling. `resolve()` itself stays throw-free.
- **Degradation ladder (deterministic):** raise short side to sideMinCols only
  while center keeps centerMinCols (Left first) → else drop side with fewer
  slots (ties drop Left) → drop remaining side → center-only whole frame;
  width/height ≤ 0 resolves to empty geometry, never throws.
- **PHP enum keys on arrays fatal** ("Cannot access offset of type Side on
  array") — maps keyed by Side iterate `[[Side::Left,$l],[Side::Right,$r]]`
  pairs or key by a string `self::key($side)` instead.
- Stack split: rows = height − (count−1) gap rows; non-last slots floor at
  their EXACT rational weight share (weights scaled to their LCM denominator,
  overflow-free mulDiv), LAST slot takes the residual — deterministic, and
  absurd frames yield zero-height Regions (allowed by Region). The original
  float split (`floor(rows * (w/total))`) mis-placed the boundary row on
  thousands of (height, weight) pairs — e.g. 3/5 + 1/1 at height 9 gave 2/6,
  not 3/5. Weight sets whose scaled sum overflows PHP_INT_MAX are refused in
  the constructor, so resolve() stays throw-free.
- **Unique home (review round-2 M1):** a slot id equal to `centerPaneId` was
  silently accepted, and resolve() culled one region via key collision. Fixed
  in depth: named early-exit guard in withSlotAdded(), key-path-named refusal
  in the fromArray() row loop, plus a constructor invariant covering every
  present/future introduction path (pinned through a scope-bound Closure —
  the static-analyst complaint there is a known Closure::bind false positive).
  centerPaneId has NO mutator, so the invariant cannot drift post-construction;
  withSlotMovedTo/withStackWeight cannot introduce ids. Lesson: dedupe guards
  must enumerate every name-space a shared key lives in, not only siblings.
- **Zero-col active side is accepted-by-design (review round-2 m1):** share
  floored to 0 + refused min-raise + feasible center leaves the side emitting
  its divider and a width-0 region (0 + 1 + 99 = width exact). Chosen over
  collapsing because the ladder must fire only for real center-starvation, and
  hosts already hide sides by removing slots. Pinned by
  testZeroColumnActiveSideKeepsDividerAndWidthZeroRegion.
Source: ai/sugar-constraints-dock
