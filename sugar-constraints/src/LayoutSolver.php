<?php

declare(strict_types=1);

namespace SugarCraft\Constraints;

/**
 * Interface for constraint-based layout solvers.
 *
 * Solves a list of constraints against a region in the given direction,
 * returning a list of sub-regions. For a well-constrained set the returned
 * widths (or heights) tile the region's total dimension exactly. Five shapes
 * deliberately fall outside that guarantee:
 *  - an UNDER-CONSTRAINED set — nothing but fixed Length/Percentage/Ratio
 *    whose sum is below the region — leaves an untiled gap rather than
 *    inventing growth for constraints that asked for none;
 *  - a solver in compatibility mode ({@see GreedySolver::compat()},
 *    {@see GreedySolver::withoutOverflowTruncation()}) keeps every region at
 *    its full base size when demand exceeds the area, so the layout runs
 *    off-grid on purpose;
 *  - a set with zero total elastic demand — every `Fill` weight 0, so no
 *    positive-weight recipient exists to absorb the span — leaves the slack
 *    untiled (`[fill(0)]@100` resolves to one 0-wide region);
 *  - extreme-magnitude inputs — spans or sizes large enough that the
 *    `span × n` / `span × numerator` products overflow int64 (they are
 *    unguarded) — where resolved sizes ride IEEE-754 rounding and an
 *    overflowing final cast makes {@see Region} construction throw a
 *    misleading negative-width `InvalidArgumentException`. Documented, not
 *    guarded: terminal frames never approach that scale;
 *  - a Max-only set — every member a `Max` — whose caps sum below the region
 *    leaves the shortfall untiled (`[max(40), max(40)]@100` resolves to 40 and
 *    40); any Length, Percentage, Ratio, Fill or Min member absorbs it.
 *
 * Mirrors ratatui's layout constraint solving (divergence: Length can inflate
 * under the Max reclaim ladder — ratatui's never does; README Tiling
 * guarantee, ladder step 6).
 *
 * The contract is `solve()` plus the `demandOf()` appetite query. Construction
 * lives on the concrete classes
 * (`GreedySolver::new()`/`::greedy()`/`::compat()`, the opt-in
 * `CassowarySolver::new()`), so an implementer never has to know — or build —
 * any other solver. PHP interface methods are instance methods: the static
 * factories above are NOT part of this contract, and calling one through the
 * interface name (`LayoutSolver::greedy()`) is a fatal error, not a polymorphic
 * dispatch — always construct a concrete class.
 */
interface LayoutSolver
{
    /**
     * Solve constraints against a region in the given direction.
     *
     * @param Region $region      The available region to split.
     * @param Direction $dir    Horizontal or vertical split.
     * @param list<\SugarCraft\Constraints\Constraint\Constraint> $constraints  Ordered list of constraints.
     * @return list<Region>      Sub-regions in order.
     */
    public function solve(Region $region, Direction $dir, array $constraints): array;

    /**
     * The integer APPETITE of a constraint set against the area's solved axis
     * — Length at its exact size, Percentage/Ratio resolved against the span,
     * Min at its floor, Max at its cap, and Fill at 0 (it claims only slack, so
     * it is never left "unmet"). Demand above the axis says the set cannot be
     * satisfied whole: the tiling guarantee above is about to break, and which
     * pane lost what stays the per-frame question this one integer flags but
     * cannot split. Same boundary refusals as {@see solve()}.
     *
     * Solver-independent for the shapes both routes share: for a set of Length
     * and Percentage members the {@see GreedySolver} default policy and
     * {@see CassowarySolver} return the SAME integer, because Cassowary always
     * floors Percentage/Ratio exactly as greedy's default does. greedy's
     * opt-in rounding knobs (compat()/roundSplit) move its answer and have no
     * Cassowary counterpart — see the README Degradation section.
     *
     * @param Region $area      The frame whose solved axis is measured.
     * @param Direction $dir    Horizontal measures width, vertical height.
     * @param list<\SugarCraft\Constraints\Constraint\Constraint> $constraints  Ordered list of constraints.
     * @return int              Total demand along the axis.
     */
    public function demandOf(Region $area, Direction $dir, array $constraints): int;
}
