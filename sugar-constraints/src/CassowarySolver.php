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
 *                   under competition — same documented behaviour as greedy)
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
 * Rows are encoded through {@see Expression} (the package's linear-
 * expression value object) so the LP build reads as algebra, not as raw
 * coefficient arrays.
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
     * Build the LP: one row per constraint plus the hard sum row.
     *
     * @param list<Constraint> $constraints
     * @return array{0: list<string>, 1: list<array{expr: Expression, artificial: string}>, 2: array<string, float>}
     */
    private static function encode(array $constraints, int $span): array
    {
        $columns = [];
        $costs = [];
        $rows = [];

        // Structural x_i first, in constraint order — Bland's rule walks this
        // order, so the vertex a degenerate set settles on is stable.
        foreach ($constraints as $i => $c) {
            $columns[] = 'x' . $i;
            $costs['x' . $i] = 0.0;
        }
        $columns[] = 'u';
        $costs['u'] = self::GAP_COST;

        $sum = Expression::variable('u');
        foreach ($constraints as $i => $_) {
            $sum = $sum->plus(Expression::variable('x' . $i));
        }
        $rows[] = self::row($sum->withConstant(-$span), 'a0');

        foreach ($constraints as $i => $c) {
            $x = Expression::variable('x' . $i);
            match (true) {
                $c instanceof Length => self::preferenceRow($rows, $costs, $columns, $x, 'l' . $i, (float) $c->n),
                $c instanceof Percentage => self::preferenceRow($rows, $costs, $columns, $x, 'p' . $i, (float) floor($span * $c->n / 100)),
                $c instanceof Ratio => self::preferenceRow($rows, $costs, $columns, $x, 'r' . $i, (float) floor($span * $c->numerator / $c->denominator)),
                $c instanceof Min => self::floorRow($rows, $costs, $columns, $x, $i, (float) $c->n),
                $c instanceof Max => self::capRow($rows, $costs, $columns, $x, $i, (float) $c->n),
                $c instanceof Fill => self::fillRow($rows, $costs, $columns, $x, $i, $c->weight),
                default => throw new \InvalidArgumentException(
                    'Unsupported constraint type at index ' . $i . ': ' . get_debug_type($c)
                ),
            };
        }

        return [$columns, $rows, $costs];
    }

    /**
     * Length/Percentage/Ratio: x_i + d⁻ − d⁺ = target, deviations preferred.
     */
    private static function preferenceRow(
        array &$rows,
        array &$costs,
        array &$columns,
        Expression $x,
        string $tag,
        float $target
    ): void {
        $minus = 'dm' . $tag;
        $plus = 'dp' . $tag;
        $columns[] = $minus;
        $columns[] = $plus;
        $costs[$minus] = self::PREFERENCE_COST;
        $costs[$plus] = self::PREFERENCE_COST;
        $expr = $x->plus(Expression::variable($minus)->minus(Expression::variable($plus)))
            ->withConstant(-$target);
        $rows[] = self::row($expr, 'a' . count($rows));
    }

    /**
     * Min: x_i + s − g = m. Shortfall is a hard floor (REQUIRED); growth
     * beyond it is cheap but not free, so it only absorbs real slack.
     */
    private static function floorRow(
        array &$rows,
        array &$costs,
        array &$columns,
        Expression $x,
        int $i,
        float $m
    ): void {
        $short = 'ms' . $i;
        $grow = 'mg' . $i;
        $columns[] = $short;
        $columns[] = $grow;
        $costs[$short] = self::REQUIRED_COST;
        $costs[$grow] = self::GROWTH_COST;
        $expr = $x->plus(Expression::variable($short)->minus(Expression::variable($grow)))
            ->withConstant(-$m);
        $rows[] = self::row($expr, 'a' . count($rows));
    }

    /**
     * Max: x_i − o + b = m. Overflow is a hard cap (REQUIRED); below-cap
     * room is cheap, so the pane grows to the cap but never past it.
     */
    private static function capRow(
        array &$rows,
        array &$costs,
        array &$columns,
        Expression $x,
        int $i,
        float $m
    ): void {
        $over = 'mo' . $i;
        $below = 'mb' . $i;
        $columns[] = $over;
        $columns[] = $below;
        $costs[$over] = self::REQUIRED_COST;
        $costs[$below] = self::GROWTH_COST;
        $expr = $x->minus(Expression::variable($over))->plus(Expression::variable($below))
            ->withConstant(-$m);
        $rows[] = self::row($expr, 'a' . count($rows));
    }

    /**
     * Fill: x_i − w·t + d⁻ − d⁺ = 0 (w > 0), sharing one free splitter t
     * across all weighted fills so leftovers land proportionally. A
     * zero-weight Fill keeps only its deviation pair and collapses to 0
     * under competition — the documented zero-total-elastic exception.
     */
    private static function fillRow(
        array &$rows,
        array &$costs,
        array &$columns,
        Expression $x,
        int $i,
        int $weight
    ): void {
        $minus = 'dmf' . $i;
        $plus = 'dpf' . $i;
        $columns[] = $minus;
        $columns[] = $plus;
        $costs[$minus] = self::PREFERENCE_COST;
        $costs[$plus] = self::PREFERENCE_COST;
        $expr = $x->plus(Expression::variable($minus)->minus(Expression::variable($plus)));
        if ($weight > 0) {
            if (!isset($costs['t'])) {
                $columns[] = 't';
            }
            $costs['t'] = 0.0;
            $expr = $expr->minus(Expression::variable('t')->times($weight));
        }
        $rows[] = self::row($expr->withConstant(0.0), 'a' . count($rows));
    }

    /**
     * @return array{expr: Expression, artificial: string}
     */
    private static function row(Expression $expr, string $artificial): array
    {
        return ['expr' => $expr, 'artificial' => $artificial];
    }

    /**
     * Two-phase simplex: phase 1 drives artificials (infeasibility) out,
     * phase 2 minimises the real cost. Artificials never re-enter.
     *
     * @param list<string> $columns      structural variables, Bland order
     * @param list<array{expr: Expression, artificial: string}> $rows
     * @param array<string, float> $costs structural cost table
     * @return array<string, float> optimal value per variable
     */
    private static function optimize(array $columns, array $rows, array $costs): array
    {
        $tableau = [];
        $order = $columns;
        foreach ($rows as $row) {
            $artificial = $row['artificial'];
            if (!in_array($artificial, $order, true)) {
                $order[] = $artificial;
            }
            $coefs = $row['expr']->terms();
            $coefs[$artificial] = ($coefs[$artificial] ?? 0.0) + 1.0;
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
            $tableau[] = ['coefs' => $coefs, 'rhs' => $rhs, 'basis' => $artificial];
        }

        $eligible = array_fill_keys($columns, true);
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
            if (isset($eligible[$row['basis']]) && $eligible[$row['basis']] === false) {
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

        $values = array_fill_keys($order, 0.0);
        foreach ($tableau as $row) {
            $values[$row['basis']] = $row['rhs'];
        }
        return $values;
    }

    /**
     * Bland-rule simplex loop until no negative reduced cost remains.
     *
     * @param list<array{coefs: array<string,float>, rhs: float, basis: string}> $tableau
     * @param list<string> $order
     * @param array<string, float> $costs
     * @param array<string, bool> $eligible
     */
    private static function pivotToOptimum(array &$tableau, array $order, array $costs, array $eligible, int $cap, string $phase): void
    {
        $basisPos = array_flip($order);

        for ($pivot = 0;; $pivot++) {
            if ($pivot > $cap) {
                throw new \RuntimeException(
                    "CassowarySolver failed to converge within {$cap} pivots ({$phase})"
                );
            }

            $inBasis = array_column($tableau, 'basis');

            $enter = null;
            foreach ($order as $name) {
                if (($eligible[$name] ?? false) !== true || in_array($name, $inBasis, true)) {
                    continue;
                }
                $rc = $costs[$name] ?? 0.0;
                foreach ($tableau as $row) {
                    $coef = $row['coefs'][$name] ?? 0.0;
                    if ($coef !== 0.0) {
                        $rc -= ($costs[$row['basis']] ?? 0.0) * $coef;
                    }
                }
                if ($rc < -self::EPSILON) {
                    $enter = $name;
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
                    "CassowarySolver: unbounded column '{$enter}' ({$phase})"
                );
            }

            // Pivot: normalise the leaving row, then clear the column elsewhere.
            $p = $tableau[$leave]['coefs'][$enter];
            foreach ($tableau[$leave]['coefs'] as $name => $coef) {
                $tableau[$leave]['coefs'][$name] = $coef / $p;
            }
            $tableau[$leave]['rhs'] /= $p;
            $tableau[$leave]['basis'] = $enter;
            $pivotCoefs = $tableau[$leave]['coefs'];
            $pivotRhs = $tableau[$leave]['rhs'];

            foreach ($tableau as $r => &$row) {
                if ($r === $leave) {
                    continue;
                }
                $f = $row['coefs'][$enter] ?? 0.0;
                if ($f === 0.0) {
                    continue;
                }
                foreach ($pivotCoefs as $name => $coef) {
                    if ($name === $enter) {
                        continue;
                    }
                    $v = ($row['coefs'][$name] ?? 0.0) - $f * $coef;
                    if (abs($v) < 1.0e-12) {
                        unset($row['coefs'][$name]);
                    } else {
                        $row['coefs'][$name] = $v;
                    }
                }
                unset($row['coefs'][$enter]);
                $row['rhs'] -= $f * $pivotRhs;
            }
            unset($row);
        }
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
