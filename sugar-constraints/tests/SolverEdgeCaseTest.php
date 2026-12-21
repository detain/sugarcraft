<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Constraints\CassowarySolver;
use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Constraints\Direction;
use SugarCraft\Constraints\GreedySolver;
use SugarCraft\Constraints\LayoutSolver;
use SugarCraft\Constraints\Region;

/**
 * Edge cases re-derived against the current tree: the scenarios the
 * retired-simplex era enumerated that the compat/min-share/default suites do
 * not yet pin — Max-at-available-space boundary, Fill weight overflow
 * (PHP_INT_MAX), mixed Percentage+Min tiling, Length-only slack behavior, plus
 * the interface and direct-construction back-compat promises. (CassowarySolver
 * is a real two-phase simplex again as of the 2026-12 re-arm ruling; the
 * era-history phrasing stays in the scenario names for provenance.)
 */
final class SolverEdgeCaseTest extends TestCase
{
    /**
     * Run the Cassowary path; the real simplex raises no notices, but the
     * E_USER_DEPRECATED swallow stays as belt-and-braces under failOnWarning.
     *
     * @param list<Constraint> $constraints
     * @return list<Region>
     */
    private function cassowarySolve(Region $region, Direction $dir, array $constraints): array
    {
        set_error_handler(static fn(): bool => true, E_USER_DEPRECATED);
        try {
            return (new CassowarySolver())->solve($region, $dir, $constraints);
        } finally {
            restore_error_handler();
        }
    }

    // ── Contract pins ────────────────────────────────────────────────────────

    public function testGreedySolverSatisfiesLayoutSolverContract(): void
    {
        $solver = GreedySolver::new();
        $this->assertInstanceOf(LayoutSolver::class, $solver);
        // The interface contract is solve() plus demandOf() (sc-S07 promoted
        // the appetite query onto it so an interface-typed host — sugar-style's
        // Layout\Solver, SolverFactory::fromEnvironment() — can ask it without
        // narrowing to a concrete solver). Interface Segregation still holds:
        // an implementer must not be forced to know or build the other concrete
        // solvers. The factories stay on the concrete classes and each class
        // keeps its own construction story — SC-03 retired the inverted
        // plumbing pair: the cassowary() factory that lived on GreedySolver
        // (handing out deprecated instances from the supported class) and the
        // greedy() factory that lived on CassowarySolver (the mirror image).
        $contract = new \ReflectionClass(LayoutSolver::class);
        $this->assertSame(
            ['solve', 'demandOf'],
            array_map(static fn(\ReflectionMethod $m): string => $m->getName(), $contract->getMethods()),
            'LayoutSolver must declare solve() and demandOf()'
        );
        $roster = [
            GreedySolver::class => ['solve', 'demandOf', 'new', 'greedy', 'compat'],
            CassowarySolver::class => ['solve', 'demandOf', 'new', 'cassowary'],
        ];
        foreach ($roster as $implementor => $methods) {
            foreach ($methods as $method) {
                $this->assertTrue(
                    (new \ReflectionClass($implementor))->hasMethod($method),
                    "{$implementor} must keep providing {$method}()"
                );
            }
        }
        foreach ([[GreedySolver::class, 'cassowary'], [CassowarySolver::class, 'greedy']] as [$implementor, $method]) {
            $this->assertFalse(
                (new \ReflectionClass($implementor))->hasMethod($method),
                "{$implementor}::{$method}() was retired by SC-03 (finding 013) and must stay retired"
            );
        }
    }

    public function testDirectConstructionStillSolves(): void
    {
        // CassowarySolver's class docblock promises legacy `new CassowarySolver()`
        // call-sites keep working; pin construction AND a real solve() through
        // that bare entry point (not just the factories). For this pure
        // Percentage+Min set the simplex's vertex coincides with GreedySolver's
        // ladder answer [30,70] — the equivalence holds here even though
        // policy divergences are recorded in CassowarySolverTest.
        $solver = new CassowarySolver();
        $this->assertInstanceOf(LayoutSolver::class, $solver);

        $constraints = [Constraint::percentage(30), Constraint::min(10)];
        $region = Region::fromSize(100, 24);

        $expected = (new GreedySolver())->solve($region, Direction::Horizontal, $constraints);
        $this->assertEquals(
            $expected,
            $this->cassowarySolve($region, Direction::Horizontal, $constraints),
            'bare-constructor Cassowary solve must stay equivalent to GreedySolver on this set'
        );
        $this->assertSame([30, 70], array_map(static fn(Region $r): int => $r->width, $expected));
    }

    // ── 6.1 scenario: mixed Percentage + Min ─────────────────────────────

    public function testPercentageWithMinMixedTilesRegionExactly(): void
    {
        // Percentage(30) reserves 30; Min(10) floors at 10 and, with no
        // Fill/Max present, absorbs the whole 60-cell slack proportionally
        // (its only peer is itself) → 70.
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(100, 10),
            Direction::Horizontal,
            [Constraint::percentage(30), Constraint::min(10)]
        );

        $this->assertSame([30, 70], array_map(static fn(Region $r): int => $r->width, $rects));
        $this->assertSame([0, 30], array_map(static fn(Region $r): int => $r->x, $rects));
        $this->assertSame(100, array_sum(array_map(static fn(Region $r): int => $r->width, $rects)));
    }

    // ── 6.1 scenario: Max exactly equal to available space ───────────────

    public function testMaxExactlyEqualAvailableSpaceKeepsWholeSpan(): void
    {
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(50, 8),
            Direction::Horizontal,
            [Constraint::max(50)]
        );

        $this->assertCount(1, $rects);
        $this->assertSame(50, $rects[0]->width, 'Max(n) at slack == n must take the full span, not clamp below it');
    }

    public function testMaxAtBoundaryCompetingWithFillSharesSlackByWeight(): void
    {
        // Fill(1) + Max(50) over 50 cells: weights 1:50 → floor gives 0/49,
        // the whole remainder (1) lands on the first Fill.
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(50, 8),
            Direction::Horizontal,
            [Constraint::fill(1), Constraint::max(50)]
        );

        $this->assertSame([1, 49], array_map(static fn(Region $r): int => $r->width, $rects));
        $this->assertSame(50, array_sum(array_map(static fn(Region $r): int => $r->width, $rects)));
    }

    // ── 6.1 scenario: Fill weight sum overflow (very large weights) ──────

    public function testHugeFillWeightsStillTileExactly(): void
    {
        // PHP_INT_MAX + PHP_INT_MAX overflows the int sum into float; the
        // proportional pass must still round-trip to an exact tiling.
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(101, 5),
            Direction::Horizontal,
            [Constraint::fill(PHP_INT_MAX), Constraint::fill(PHP_INT_MAX)]
        );

        $this->assertSame([51, 50], array_map(static fn(Region $r): int => $r->width, $rects));
        $this->assertSame(101, array_sum(array_map(static fn(Region $r): int => $r->width, $rects)));
    }

    public function testExtremeWeightRatioCollapsesPeerToZeroWithoutCrash(): void
    {
        // Fill(PHP_INT_MAX) vs Fill(1): the tiny share floors to 0 and the
        // whole rounding remainder (1 cell) rides the first Fill → [100, 0].
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(100, 5),
            Direction::Horizontal,
            [Constraint::fill(PHP_INT_MAX), Constraint::fill(1)]
        );

        $this->assertSame([100, 0], array_map(static fn(Region $r): int => $r->width, $rects));
        $this->assertSame(100, array_sum(array_map(static fn(Region $r): int => $r->width, $rects)));
    }

    // ── 6.1 scenario: negative slack / exceed-area distribution ──────────

    public function testOverflowBeyondAreaNeverProducesNegativeWidths(): void
    {
        // Demand 150 over 100 → proportional truncation; every raw size is
        // floored against the 2/3 scale and none may go negative.
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(100, 4),
            Direction::Horizontal,
            [Constraint::length(60), Constraint::min(90)]
        );

        $widths = array_map(static fn(Region $r): int => $r->width, $rects);
        $this->assertSame([40, 60], $widths);
        $this->assertLessThanOrEqual(100, array_sum($widths));
        foreach ($widths as $width) {
            $this->assertGreaterThanOrEqual(0, $width);
        }
    }

    // ── honest behavior pin: Length-only layouts leave the slack as a gap ──

    public function testLengthOnlyLayoutLeavesTrailingGap(): void
    {
        // Step 3 guards: Min/Length are exact values and rounding reclamation
        // only corrects a diff within the N-1 floor-loss bound of the
        // Percentage/Ratio count (0 here). A 90-cell shortfall is
        // intentional slack — nothing may inflate the Length.
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(100, 3),
            Direction::Horizontal,
            [Constraint::length(10)]
        );

        $this->assertSame([10], array_map(static fn(Region $r): int => $r->width, $rects));
    }

    public function testVerticalMirrorOfPercentageMinEdge(): void
    {
        // The vertical path flips through the same horizontal pipeline; pin
        // that the mixed Percentage+Min sizes and the tiling survive the flip.
        // Height 60 → Percentage(30)=18, Min(10) absorbs the 32-cell slack → 42.
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(30, 60),
            Direction::Vertical,
            [Constraint::percentage(30), Constraint::min(10)]
        );

        $this->assertSame([18, 42], array_map(static fn(Region $r): int => $r->height, $rects));
        $this->assertSame([30, 30], array_map(static fn(Region $r): int => $r->width, $rects));
        $this->assertSame([0, 18], array_map(static fn(Region $r): int => $r->y, $rects));
        $this->assertSame(60, array_sum(array_map(static fn(Region $r): int => $r->height, $rects)));
    }

    // ── sum-to-total contract (LayoutSolver: sizes tile the region) ─────────

    /**
     * @param list<Region> $rects
     * @return list<int>
     */
    private static function widthsOf(array $rects): array
    {
        return array_map(static fn(Region $r): int => $r->width, $rects);
    }

    public function testQuartilePercentageSplitInOddWidthReclaimsEveryFloorCell(): void
    {
        // 4 x floor(24.75) = 96: the 3-cell floor loss is within the N-1 bound
        // for four segments, so it is reclaimed earliest-first. The old fixed
        // 2-cell cap skipped reclamation entirely and left a 3-column hole.
        $rects = GreedySolver::new()->solve(
            Region::fromSize(99, 1),
            Direction::Horizontal,
            array_fill(0, 4, Constraint::percentage(25)),
        );

        $this->assertSame([25, 25, 25, 24], self::widthsOf($rects));
        $this->assertSame([0, 25, 50, 75], array_map(static fn(Region $r): int => $r->x, $rects));
    }

    public function testLonePercentageBesideLengthKeepsItsSlack(): void
    {
        // A single Percentage cannot lose a whole cell to floor() (10.5 → 10),
        // so the 1-cell shortfall is slack the Length+Percentage pair never
        // claimed — the reclaim must not inflate the Percentage past its share.
        $rects = GreedySolver::new()->solve(
            Region::fromSize(21, 1),
            Direction::Horizontal,
            [Constraint::length(10), Constraint::percentage(50)],
        );

        $this->assertSame([10, 10], self::widthsOf($rects));
    }

    /**
     * @return array<string, array{int, list<int>, list<int>}>
     */
    public static function minOnlyProvider(): array
    {
        return [
            'two mins, 99 + 1 floor loss' => [100, [30, 40], [43, 57]],
            'three equal mins'           => [100, [10, 10, 10], [34, 33, 33]],
            'three unequal mins'         => [100, [20, 30, 25], [27, 40, 33]],
        ];
    }

    /**
     * @dataProvider minOnlyProvider
     * @param list<int> $mins
     * @param list<int> $expected
     */
    public function testMinOnlyProportionalSlackTilesTheArea(int $width, array $mins, array $expected): void
    {
        $rects = GreedySolver::new()->solve(
            Region::fromSize($width, 1),
            Direction::Horizontal,
            array_map(static fn(int $n) => Constraint::min($n), $mins),
        );

        $this->assertSame($expected, self::widthsOf($rects));
        $this->assertSame($width, array_sum(self::widthsOf($rects)));
    }

    public function testCompatMinOnlyRemainderStillGoesToLastRegion(): void
    {
        // Compat mode keeps its own remainder-to-last policy for Min slack.
        $rects = GreedySolver::compat()->solve(
            Region::fromSize(100, 1),
            Direction::Horizontal,
            [Constraint::min(30), Constraint::min(40)],
        );

        $this->assertSame([42, 58], self::widthsOf($rects));
    }

    public function testOverflowTruncationTilesTheAreaWithoutRaisingAnError(): void
    {
        // Demand 12 > width 10: each Length(3) scales to floor(2.5) = 2 (sum 8);
        // the 2-cell floor loss is handed back earliest-first. No PHP error is
        // raised — an over-constrained split is the normal state of a TUI
        // resized below its fixed panes (see the GreedySolver docblock).
        $errors = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = $errstr;
            return true;
        });
        try {
            $rects = GreedySolver::new()->solve(
                Region::fromSize(10, 1),
                Direction::Horizontal,
                array_fill(0, 4, Constraint::length(3)),
            );
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $errors);
        $this->assertSame([3, 3, 2, 2], self::widthsOf($rects));
        $this->assertSame([0, 3, 6, 8], array_map(static fn(Region $r): int => $r->x, $rects));
    }

    public function testOverflowTruncationResidualGoesLastFirstUnderRemainderToLast(): void
    {
        $rects = GreedySolver::new()->withRemainderToLast()->solve(
            Region::fromSize(10, 1),
            Direction::Horizontal,
            array_fill(0, 4, Constraint::length(3)),
        );

        $this->assertSame([2, 2, 3, 3], self::widthsOf($rects));
    }

    public function testOverflowTruncationSkipsZeroBaseRegions(): void
    {
        // Fill has no base size in the overflow branch; the residual goes to
        // the truncated fixed regions only, and the sizes still sum to 10.
        $rects = GreedySolver::new()->solve(
            Region::fromSize(10, 1),
            Direction::Horizontal,
            [Constraint::length(7), Constraint::fill(), Constraint::min(7)],
        );

        $this->assertSame([5, 0, 5], self::widthsOf($rects));
    }

    public function testOverflowTruncationSurvivesDemandPastPhpIntMax(): void
    {
        // Length(PHP_INT_MAX) + Length(5) sums past PHP_INT_MAX (a float), so
        // the exact integer path must step aside for the float scale instead
        // of handing intdiv() a float.
        $rects = GreedySolver::new()->solve(
            Region::fromSize(10, 1),
            Direction::Horizontal,
            [Constraint::length(PHP_INT_MAX), Constraint::length(5)],
        );

        $this->assertSame(10, array_sum(self::widthsOf($rects)));
        $this->assertSame([10, 0], self::widthsOf($rects));
    }
}
