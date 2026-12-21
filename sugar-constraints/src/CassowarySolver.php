<?php

declare(strict_types=1);

namespace SugarCraft\Constraints;

use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Constraints\Constraint\Fill;
use SugarCraft\Constraints\Constraint\Length;
use SugarCraft\Constraints\Constraint\Max;
use SugarCraft\Constraints\Constraint\Min;
use SugarCraft\Constraints\Constraint\Percentage;
use SugarCraft\Constraints\Constraint\Ratio;

/**
 * Cassowary-flavoured two-phase simplex solver — a REAL solver option.
 *
 * Owner directive (upstream plan, 2026-12): keep Cassowary as a real solver
 * option — "It is a feature, not a shim." The retired Big-M prototype that
 * "never converged" is replaced by a properly bounded two-phase simplex over
 * the linear-programming relaxation of the cell budget; {@see GreedySolver}
 * remains the default for ordinary callers and its integer ladder is
 * untouched.
 *
 * Formulation (S = axis span; one structural x_i >= 0 per constraint i):
 *   - sum row:      Σx_i + u = S    (u = untiled gap, cost GAP_COST)
 *   - Length(l):    x_i + d⁻ − d⁺ = l   (deviations cost PREFERENCE_COST)
 *   - Percentage:   same row shape, target (int) floor(S·n/100) — the SAME
 *                   floor derivation GreedySolver's default policy uses.
 *   - Ratio(a,b):   same row shape, target (int) floor(S·a/b).
 *   - Min(m):       x_i + s − g = m (shortfall s costs REQUIRED_COST;
 *                   growth g beyond the floor costs GROWTH_COST)
 *   - Max(m):       x_i − o + b = m (overflow o costs REQUIRED_COST;
 *                   below-cap room b costs GROWTH_COST)
 *   - Fill(w>0):    x_i − w·t + d⁻ − d⁺ = 0 (t is the free proportional
 *                   splitter: weights share the leftover proportionally)
 *   - Fill(0):      x_i + d⁻ − d⁺ = 0 (claims slack only, collapses to 0
 *                   under competition — same documented behavior as greedy)
 *
 * Cost hierarchy (why the tiling lands where it does): REQUIRED ≫ PREFERENCE
 * ≫ GAP ≫ GROWTH. Leaving cells untiled is never allowed to outrank honouring
 * a hard floor or cap; violating a floor or cap is never allowed to outrank
 * the gap; slack flows into Min/Max growth and Fill proportionals before the
 * gap, because GAP is cheaper per cell than leaving below-cap room unpaid.
 *
 * Determinism: Bland's rule in both phases (entering column = lowest-index
 * negative reduced cost; leaving row = lowest ratio, ties broken by lowest
 * basis index). Degenerate optima therefore settle on a stable simplex
 * vertex — reproducible run-to-run, but not necessarily GreedySolver's
 * fair split (see Divergences).
 *
 * Integerisation: floor of the optimal float per constraint, then
 * largest-remainder distribution of the still-untiled cells (fractional
 * parts descending, ties by lower constraint index). Float noise is
 * self-healing: every floored cell reclaims at most one whole cell. When the
 * LP leaves a gap, the emitted sizes sum to LESS than the span — this is
 * documented LayoutSolver exception 1 (under-constrained sets), not drift.
 *
 * Divergences from GreedySolver (choose Cassowary knowing these):
 *   - Degenerate optima: e.g. [Min(20), Min(30)] on a span of 100 admits a
 *     continuum of equal-cost splits; the simplex lands on a vertex
 *     ([70, 30]), where greedy's proportional ladder yields [40, 60].
 *   - Over-constrained sets degrade via the cheapest deviation vertex
 *     instead of greedy's proportional truncation ladder.
 *   - Percentage/Ratio always floor; greedy's opt-in roundSplit/compat/min-
 *     share knobs are not mirrored here.
 * Everything the fleet pins both solvers on — fraction sets with a Fill
 * absorber, Fill-eats-the-remainder, Min floors, Max caps, the documented
 * exception shapes — the simplex reproduces exactly (WidthSumInvariant-
 * SweepTest, CassowarySolverTest).
 *
 * Fails fast: a pivot cap of max(200, 50·(rows + columns)) raises
 * RuntimeException instead of ever returning partial state — the exact
 * silent-partial defect the retired prototype was infamous for.
 *
 * Cost profile (what a solve actually pays, stated plainly): the LP is
 * rebuilt from scratch on every call — the class is stateless, so there is
 * neither memoization nor a warm start between frames. Encoding is one
 * integer-indexed coefficient map per row (sc-S09); inside the pivot loop a
 * pivot costs one O(cols) scan of a maintained dual (reduced-cost) row plus
 * the elimination of the rows that actually touch the entering column
 * (sc-S10), never a fresh reduced-cost recompute over every row for every
 * column. Bland's rule is kept on purpose: it is the slowest entering
 * heuristic and this solver's only anti-cycling guarantee, and it is the
 * pivot cap that turns "slowest" into "bounded" rather than into a partial
 * answer. Worst case stays ~O(n³) in the number of constraints with those
 * constants — invisible for a pane set, but sugar-style reaches solve() once
 * per layout split whenever SUGARCRAFT_LAYOUT_SOLVER=cassowary sits in its
 * environment, so a host that opts in on a hot redraw path pays them per
 * frame.
 *
 * Rows are encoded through {@see Expression} (the package's linear-
 * expression value object): each row is assembled once as an
 * integer-indexed coefficient map and delivered through the single-
 * allocation {@see Expression::fromTerms()} seam (sc-S09), so the LP build
 * reads as algebra without paying a throwaway Expression per term.
 */
final class CassowarySolver implements LayoutSolver
{
    /** Cost per untiled cell: cheaper than any violation, dearer than nothing. */
    private const GAP_COST = 1.0;

    /** Cost per cell a preference (Length/Percentage/Ratio/Fill) is missed by. */
    private const PREFERENCE_COST = 1000.0;

    /** Cost per cell a hard floor/cap is violated by — never chosen freely. */
    private const REQUIRED_COST = 1.0e6;

    /**
     * Cost per cell grown beyond a Min floor (or held below a Max cap).
     * Cheaper than a gap cell, so slack fills floors/caps first; nonzero, so
     * growth stops the moment the span is covered.
     */
    private const GROWTH_COST = 1.0e-4;

    /** Strict-inequality guard for reduced costs / pivot coefficients. */
    private const EPSILON = 1.0e-9;

    private const PIVOT_CAP_FACTOR = 50;

    private const PIVOT_CAP_FLOOR = 200;

    /**
     * Default factory — matches the LayoutSolver convention.
     */
    public static function new(): self
    {
        return new self();
    }

    /**
     * Named factory mirroring GreedySolver::greedy().
     */
    public static function cassowary(): self
    {
        return new self();
    }

    /**
     * Solve constraints against a region in the given direction.
     *
     * Same boundary refusals as {@see GreedySolver::solve()}: a keyed or
     * sparse array mis-aligns positional size bookkeeping, and an
     * unsupported constraint type must be named where it sits.
     *
     * @param list<Constraint> $constraints
     * @return list<Region>
     */
    public function solve(Region $region, Direction $dir, array $constraints): array
    {
        if ($constraints === []) {
            return [];
        }

        self::guardConstraintList($constraints);

        $span = $dir === Direction::Horizontal ? $region->width : $region->height;

        [$columns, $rows, $costs] = self::encode($constraints, $span);
        $values = self::optimize($columns, $rows, $costs);
        $sizes = self::integerize($constraints, $values, $span);

        return self::compose($region, $dir, $sizes);
    }

    /**
     * The integer APPETITE of the set — the LP's own row sums.
     *
     * {@see encode()} pins every constraint row to `x_i (± its deviations) =
     * target`, i.e. row constant −target, so the demand of the set is the sum
     * of those row targets. The hard sum row Σx_i + u = S is row 0 and is not a
     * constraint appetite, so it is skipped. Deriving the figure from the rows
     * the simplex actually builds — rather than a parallel arithmetic — means
     * the demand walk can never drift from the encode: Length/Min/Max ride
     * their literal n, Percentage/Ratio floor against the span (Cassowary
     * always floors, the same derivation {@see GreedySolver}'s DEFAULT policy
     * uses and the reason a length/percentage demand pin is solver-independent),
     * and Fill encodes 0 because it claims only slack. Same boundary refusals
     * as {@see solve()}: the list guard, then encode()'s index-named
     * unsupported-type throw. The demand walk is pure — it builds rows only to
     * read their constants, never pivots, and mutates no state.
     *
     * @param list<Constraint> $constraints
     */
    public function demandOf(Region $area, Direction $dir, array $constraints): int
    {
        self::guardConstraintList($constraints);

        $span = $dir === Direction::Horizontal ? $area->width : $area->height;

        [, $rows] = self::encode($constraints, $span);

        $demand = 0.0;
        for ($i = 1, $n = count($rows); $i < $n; $i++) {
            $demand -= $rows[$i]['expr']->constant();
        }

        return (int) $demand;
    }

    /**
     * Build the LP: one row per constraint plus the hard sum row.
     *
     * sc-S09: columns are integer-indexed ONCE here. Every name gets its
     * Bland-order index at first registration ({@see column()}), each row is
     * assembled as one prepared integer-keyed coefficient map of plain int
     * writes, and the map is handed to {@see Expression::fromTerms()} — so a
     * t-term row costs one Expression and t int-keyed writes, not t chained
     * throwaway merges on string keys. The name list keeps the exact order
     * the old name-keyed encode produced (structural x_i in constraint
     * order, then u, then per-row deviation pairs, then the shared splitter
     * t at its first weighted Fill, then the artificial columns), which is
     * what pins Bland's rule onto the same vertex.
     *
     * @param list<Constraint> $constraints
     * @return array{0: list<string>, 1: list<array{expr: Expression, artificial: int}>, 2: list<float>}
     */
    private static function encode(array $constraints, int $span): array
    {
        $columns = [];
        $costs = [];
        $indexOf = [];

        // Structural x_i first, in constraint order — Bland's rule walks this
        // order, so the vertex a degenerate set settles on is stable.
        foreach ($constraints as $i => $c) {
            self::column($columns, $costs, $indexOf, 'x' . $i, 0.0);
        }
        $gap = self::column($columns, $costs, $indexOf, 'u', self::GAP_COST);

        // Sum row Σx_i + u = S: x_i is column i and u the column right behind
        // them, so its coefficient map is one dense fill.
        $built = [
            ['coefs' => array_fill(0, $gap + 1, 1.0), 'constant' => -$span],
        ];

        foreach ($constraints as $i => $c) {
            match (true) {
                $c instanceof Length => self::preferenceRow($built, $costs, $columns, $indexOf, $i, 'l' . $i, (float) $c->n),
                $c instanceof Percentage => self::preferenceRow($built, $costs, $columns, $indexOf, $i, 'p' . $i, (float) floor($span * $c->n / 100)),
                $c instanceof Ratio => self::preferenceRow($built, $costs, $columns, $indexOf, $i, 'r' . $i, (float) floor($span * $c->numerator / $c->denominator)),
                $c instanceof Min => self::floorRow($built, $costs, $columns, $indexOf, $i, (float) $c->n),
                $c instanceof Max => self::capRow($built, $costs, $columns, $indexOf, $i, (float) $c->n),
                $c instanceof Fill => self::fillRow($built, $costs, $columns, $indexOf, $i, $c->weight),
                default => throw new \InvalidArgumentException(
                    'Unsupported constraint type at index ' . $i . ': ' . get_debug_type($c)
                ),
            };
        }

        // Artificial columns trail every structural one — the same sequence
        // the old optimize() append produced — and carry their +1 coefficient
        // straight in the prepared map, so the tableau never re-merges them.
        $rows = [];
        foreach ($built as $r => $row) {
            $artificial = self::column($columns, $costs, $indexOf, 'a' . $r, 0.0);
            $coefs = $row['coefs'];
            $coefs[$artificial] = 1.0;
            $rows[] = self::row(Expression::fromTerms($coefs, $row['constant']), $artificial);
        }

        return [$columns, $rows, $costs];
    }

    /**
     * Register-once column seam: the integer index of $name in the Bland
     * order, appended to the column list and cost line on first sight.
     *
     * @param list<string>       $columns
     * @param list<float>        $costs
     * @param array<string, int> $indexOf
     */
    private static function column(
        array &$columns,
        array &$costs,
        array &$indexOf,
        string $name,
        float $cost
    ): int {
        if (isset($indexOf[$name])) {
            return $indexOf[$name];
        }
        $index = count($columns);
        $columns[] = $name;
        $costs[$index] = $cost;
        $indexOf[$name] = $index;
        return $index;
    }

    /**
     * Length/Percentage/Ratio: x_i + d⁻ − d⁺ = target, deviations preferred.
     *
     * @param list<array{coefs: array<int, float>, constant: float}> $built
     * @param list<string>       $columns
     * @param list<float>        $costs
     * @param array<string, int> $indexOf
     */
    private static function preferenceRow(
        array &$built,
        array &$costs,
        array &$columns,
        array &$indexOf,
        int $i,
        string $tag,
        float $target
    ): void {
        $minus = self::column($columns, $costs, $indexOf, 'dm' . $tag, self::PREFERENCE_COST);
        $plus = self::column($columns, $costs, $indexOf, 'dp' . $tag, self::PREFERENCE_COST);
        $built[] = [
            'coefs' => [$i => 1.0, $minus => 1.0, $plus => -1.0],
            'constant' => -$target,
        ];
    }

    /**
     * Min: x_i + s − g = m. Shortfall is a hard floor (REQUIRED); growth
     * beyond it is cheap but not free, so it only absorbs real slack.
     *
     * @param list<array{coefs: array<int, float>, constant: float}> $built
     * @param list<string>       $columns
     * @param list<float>        $costs
     * @param array<string, int> $indexOf
     */
    private static function floorRow(
        array &$built,
        array &$costs,
        array &$columns,
        array &$indexOf,
        int $i,
        float $m
    ): void {
        $short = self::column($columns, $costs, $indexOf, 'ms' . $i, self::REQUIRED_COST);
        $grow = self::column($columns, $costs, $indexOf, 'mg' . $i, self::GROWTH_COST);
        $built[] = [
            'coefs' => [$i => 1.0, $short => 1.0, $grow => -1.0],
            'constant' => -$m,
        ];
    }

    /**
     * Max: x_i − o + b = m. Overflow is a hard cap (REQUIRED); below-cap
     * room is cheap, so the pane grows to the cap but never past it.
     *
     * @param list<array{coefs: array<int, float>, constant: float}> $built
     * @param list<string>       $columns
     * @param list<float>        $costs
     * @param array<string, int> $indexOf
     */
    private static function capRow(
        array &$built,
        array &$costs,
        array &$columns,
        array &$indexOf,
        int $i,
        float $m
    ): void {
        $over = self::column($columns, $costs, $indexOf, 'mo' . $i, self::REQUIRED_COST);
        $below = self::column($columns, $costs, $indexOf, 'mb' . $i, self::GROWTH_COST);
        $built[] = [
            'coefs' => [$i => 1.0, $over => -1.0, $below => 1.0],
            'constant' => -$m,
        ];
    }

    /**
     * Fill: x_i − w·t + d⁻ − d⁺ = 0 (w > 0), sharing one free splitter t
     * across all weighted fills so leftovers land proportionally. A
     * zero-weight Fill keeps only its deviation pair and collapses to 0
     * under competition — the documented zero-total-elastic exception.
     *
     * @param list<array{coefs: array<int, float>, constant: float}> $built
     * @param list<string>       $columns
     * @param list<float>        $costs
     * @param array<string, int> $indexOf
     */
    private static function fillRow(
        array &$built,
        array &$costs,
        array &$columns,
        array &$indexOf,
        int $i,
        int $weight
    ): void {
        $minus = self::column($columns, $costs, $indexOf, 'dmf' . $i, self::PREFERENCE_COST);
        $plus = self::column($columns, $costs, $indexOf, 'dpf' . $i, self::PREFERENCE_COST);
        $coefs = [$i => 1.0, $minus => 1.0, $plus => -1.0];
        if ($weight > 0) {
            // The splitter rides the shared t column; its −w coefficient is
            // one int write, replacing the old times()/minus() Expression
            // merge on string keys.
            $t = self::column($columns, $costs, $indexOf, 't', 0.0);
            // (float) keeps the map all-float: the pivot loop's strict
            // `!== 0.0` skips are type-sensitive, and the old Expression
            // chain produced float coefficients.
            $coefs[$t] = -(float) $weight;
        }
        $built[] = ['coefs' => $coefs, 'constant' => 0.0];
    }

    /**
     * @return array{expr: Expression, artificial: int}
     */
    private static function row(Expression $expr, int $artificial): array
    {
        return ['expr' => $expr, 'artificial' => $artificial];
    }

    /**
     * Two-phase simplex: phase 1 drives artificials (infeasibility) out,
     * phase 2 minimises the real cost. Artificials never re-enter.
     *
     * sc-S09: rows arrive with their artificial column already merged into
     * the integer-indexed coefficient map, so the tableau is built with zero
     * name-keyed writes; the simplex walks column indices and only the
     * returned value table is re-keyed by name for {@see integerize()}.
     *
     * @param list<string> $columns      every variable, Bland order (structural, then artificials)
     * @param list<array{expr: Expression, artificial: int}> $rows
     * @param list<float> $costs         cost per column index
     * @return array<string, float> optimal value per variable
     */
    private static function optimize(array $columns, array $rows, array $costs): array
    {
        $tableau = [];
        foreach ($rows as $row) {
            $rhs = -$row['expr']->constant();
            if ($rhs < 0.0) {
                // Every encoded target is non-negative by construction
                // (Region guards the span, constraints guard their own n),
                // so a negative right-hand side means an encoding defect —
                // refuse loudly rather than start on an infeasible basis.
                throw new \RuntimeException(
                    'CassowarySolver: row encoding produced a negative right-hand side'
                );
            }
            $tableau[] = ['coefs' => $row['expr']->terms(), 'rhs' => $rhs, 'basis' => $row['artificial']];
        }

        $order = array_keys($columns);

        $eligible = array_fill_keys($order, true);
        foreach ($rows as $row) {
            $eligible[$row['artificial']] = false;
        }

        $cap = max(
            self::PIVOT_CAP_FLOOR,
            self::PIVOT_CAP_FACTOR * (count($tableau) + count($order))
        );

        // Phase 1: minimise the artificial residual.
        $phaseOne = array_fill_keys($order, 0.0);
        foreach ($rows as $row) {
            $phaseOne[$row['artificial']] = 1.0;
        }
        self::pivotToOptimum($tableau, $order, $phaseOne, $eligible, $cap, 'phase 1');

        $residual = 0.0;
        foreach ($tableau as $row) {
            if (($eligible[$row['basis']] ?? true) === false) {
                $residual += $row['rhs'];
            }
        }
        if ($residual > 1.0e-7) {
            // Structurally unreachable — deviation pairs make every row
            // satisfiable at some x. Kept as the fail-fast door the old
            // prototype lacked.
            throw new \RuntimeException(
                'CassowarySolver: the constraint system has no feasible tiling within the span'
            );
        }

        // Phase 2: minimise the real preference/gap/growth costs.
        self::pivotToOptimum($tableau, $order, $costs, $eligible, $cap, 'phase 2');

        $values = array_fill_keys($columns, 0.0);
        foreach ($tableau as $row) {
            $values[$columns[$row['basis']]] = $row['rhs'];
        }
        return $values;
    }

    /**
     * Bland-rule simplex loop until no negative reduced cost remains.
     *
     * sc-S10: the loop carries its two pieces of pivot-local state beside the
     * tableau so a pivot pays for the pivot and nothing else —
     *  - `$basisPos` keeps the current basis as a name⇒position map (column
     *    index ⇒ its position in the Bland order). Membership answers the
     *    entering scan in O(1) and the value is the leaving-row tie-break key,
     *    so one map drives both lookups; exactly one entry flips per pivot.
     *    sc-S09 registers columns in Bland order at encode, so a column's
     *    position is its index — the map stores it anyway, because the
     *    tie-break is defined on the Bland position rather than on whatever
     *    the key happened to be.
     *  - `$dual` is the reduced-cost row: derived once per phase by
     *    {@see dualRow()} and then eliminated like any other row, which is
     *    what lets entering selection be a single O(cols) walk of live costs
     *    instead of a from-scratch recompute over every row per column.
     *
     * @param list<array{coefs: array<int,float>, rhs: float, basis: int}> $tableau
     * @param list<int> $order       column indices, Bland order
     * @param array<int, float> $costs
     * @param array<int, bool> $eligible
     */
    private static function pivotToOptimum(array &$tableau, array $order, array $costs, array $eligible, int $cap, string $phase): void
    {
        $basisPos = [];
        foreach ($tableau as $row) {
            $basisPos[$row['basis']] = $row['basis'];
        }

        $dual = self::dualRow($tableau, $order, $costs);

        for ($pivot = 0;; $pivot++) {
            if ($pivot > $cap) {
                throw new \RuntimeException(
                    "CassowarySolver failed to converge within {$cap} pivots ({$phase})"
                );
            }

            $enter = null;
            foreach ($order as $idx) {
                if (($eligible[$idx] ?? false) !== true || isset($basisPos[$idx])) {
                    continue;
                }
                if ($dual[$idx] < -self::EPSILON) {
                    $enter = $idx;
                    break;
                }
            }

            if ($enter === null) {
                return;
            }

            $leave = null;
            $bestRatio = INF;
            $bestBasis = PHP_INT_MAX;
            foreach ($tableau as $r => $row) {
                $coef = $row['coefs'][$enter] ?? 0.0;
                if ($coef <= self::EPSILON) {
                    continue;
                }
                $ratio = $row['rhs'] / $coef;
                $pos = $basisPos[$row['basis']];
                if ($ratio < $bestRatio - 1.0e-9 || (abs($ratio - $bestRatio) <= 1.0e-9 && $pos < $bestBasis)) {
                    $bestRatio = $ratio;
                    $bestBasis = $pos;
                    $leave = $r;
                }
            }

            if ($leave === null) {
                // Defensive: the sum row bounds every structural.
                throw new \RuntimeException(
                    "CassowarySolver: unbounded column {$enter} ({$phase})"
                );
            }

            // Pivot: normalize the leaving row, then clear the column elsewhere.
            $exit = $tableau[$leave]['basis'];
            $p = $tableau[$leave]['coefs'][$enter];
            foreach ($tableau[$leave]['coefs'] as $idx => $coef) {
                $tableau[$leave]['coefs'][$idx] = $coef / $p;
            }
            $tableau[$leave]['rhs'] /= $p;
            $tableau[$leave]['basis'] = $enter;
            $pivotCoefs = $tableau[$leave]['coefs'];
            $pivotRhs = $tableau[$leave]['rhs'];

            // The one basis flip this pivot causes: the leaving row's old
            // column drops out, the entering column takes its place.
            unset($basisPos[$exit]);
            $basisPos[$enter] = $enter;

            // The dual row is eliminated with the same factor the rows that
            // touch the entering column get; its pivot coefficient is 1, so
            // the new basic column lands on exactly zero reduced cost.
            $dEnter = $dual[$enter];
            if ($dEnter !== 0.0) {
                foreach ($pivotCoefs as $idx => $coef) {
                    if ($idx === $enter) {
                        continue;
                    }
                    $dual[$idx] -= $dEnter * $coef;
                }
                $dual[$enter] = 0.0;
            }

            foreach ($tableau as $r => &$row) {
                if ($r === $leave) {
                    continue;
                }
                $f = $row['coefs'][$enter] ?? 0.0;
                if ($f === 0.0) {
                    continue;
                }
                foreach ($pivotCoefs as $idx => $coef) {
                    if ($idx === $enter) {
                        continue;
                    }
                    $v = ($row['coefs'][$idx] ?? 0.0) - $f * $coef;
                    if (abs($v) < 1.0e-12) {
                        unset($row['coefs'][$idx]);
                    } else {
                        $row['coefs'][$idx] = $v;
                    }
                }
                unset($row['coefs'][$enter]);
                $row['rhs'] -= $f * $pivotRhs;
            }
            unset($row);
        }
    }

    /**
     * The dual (reduced-cost) row against the starting basis:
     * `c[j] − Σ_r c[basis(r)] · a[r][j]` for every column.
     *
     * Accumulated row by row instead of column by column, so the build costs
     * the tableau's non-zeros rather than cols × rows — while every column
     * still receives its subtractions in tableau order, which is term for term
     * the figure the per-pivot recompute it replaces produced for its own
     * first scan. The phase therefore opens on the same entering column.
     *
     * @param list<array{coefs: array<int,float>, rhs: float, basis: int}> $tableau
     * @param list<int> $order       column indices, Bland order
     * @param array<int, float> $costs
     * @return array<int, float> reduced cost per column index
     */
    private static function dualRow(array $tableau, array $order, array $costs): array
    {
        $dual = [];
        foreach ($order as $idx) {
            $dual[$idx] = $costs[$idx] ?? 0.0;
        }

        foreach ($tableau as $row) {
            $basisCost = $costs[$row['basis']] ?? 0.0;
            if ($basisCost === 0.0) {
                continue;
            }
            foreach ($row['coefs'] as $idx => $coef) {
                $dual[$idx] -= $basisCost * $coef;
            }
        }

        return $dual;
    }

    /**
     * Floor each structural, then hand the still-untiled cells (the LP's
     * fractional parts, never the gap) to the largest remainders first.
     *
     * @param list<Constraint> $constraints
     * @param array<string, float> $values
     * @return list<int>
     */
    private static function integerize(array $constraints, array $values, int $span): array
    {
        $floors = [];
        $fracs = [];
        foreach ($constraints as $i => $_) {
            $v = max(0.0, $values['x' . $i] ?? 0.0);
            $floors[$i] = (int) floor($v);
            $fracs[$i] = $v - floor($v);
        }

        $tiled = $span - max(0.0, $values['u'] ?? 0.0);
        $rem = (int) round($tiled) - array_sum($floors);
        if ($rem < 0 || $rem > count($floors)) {
            // Noise this large means the LP landed off the polytope —
            // fail loudly rather than emit a lying tiling.
            throw new \RuntimeException(
                'CassowarySolver: integerisation invariant failed'
            );
        }

        $order = array_keys($floors);
        usort($order, static function (int $a, int $b) use ($fracs): int {
            return $fracs[$b] <=> $fracs[$a] ?: $a <=> $b;
        });
        for ($k = 0; $k < $rem; $k++) {
            $floors[$order[$k]]++;
        }

        return array_values($floors);
    }

    /**
     * Lay the integer sizes out along the axis, preserving input order
     * (greedy's vertical path transposes through the same horizontal walk;
     * this direct composition is byte-equivalent to it).
     *
     * @param list<int> $sizes
     * @return list<Region>
     */
    private static function compose(Region $region, Direction $dir, array $sizes): array
    {
        $rects = [];
        $offset = 0;
        foreach ($sizes as $size) {
            $rects[] = $dir === Direction::Horizontal
                ? new Region($region->x + $offset, $region->y, $size, $region->height)
                : new Region($region->x, $region->y + $offset, $region->width, $size);
            $offset += $size;
        }
        return $rects;
    }

    /**
     * Boundary precondition mirroring GreedySolver's: positional size
     * bookkeeping requires a list, so refuse keyed or sparse arrays loudly
     * instead of mis-aligning constraints against their sizes.
     *
     * @param array<array-key, mixed> $constraints
     */
    private static function guardConstraintList(array $constraints): void
    {
        if (array_is_list($constraints) === false) {
            throw new \InvalidArgumentException(
                'Constraints must be a list (sequential array of Constraint); got a keyed or sparse array'
            );
        }
    }
}
