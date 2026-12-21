<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use SugarCraft\Constraints\CassowarySolver;
use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Constraints\Constraint\Fill;
use SugarCraft\Constraints\Constraint\Length;
use SugarCraft\Constraints\Constraint\Max;
use SugarCraft\Constraints\Constraint\Min;
use SugarCraft\Constraints\Constraint\Percentage;
use SugarCraft\Constraints\Constraint\Ratio;
use SugarCraft\Constraints\Direction;
use SugarCraft\Constraints\LayoutSolver;
use SugarCraft\Constraints\Region;

/**
 * Pins the real two-phase simplex (owner ruling 2026-12-13: Cassowary is a
 * feature, not a shim). Convergence, determinism, the documented interface
 * exceptions, and the recorded divergences from {@see
 * \SugarCraft\Constraints\GreedySolver}'s proportional policies.
 */
final class CassowarySolverTest extends TestCase
{
    public function testImplementsLayoutSolver(): void
    {
        $this->assertInstanceOf(LayoutSolver::class, CassowarySolver::new());
    }

    public function testNamedFactoryReturnsSelf(): void
    {
        $this->assertInstanceOf(CassowarySolver::class, CassowarySolver::cassowary());
        $this->assertInstanceOf(CassowarySolver::class, new CassowarySolver());
    }

    public function testSolveEmitsNoDeprecation(): void
    {
        // The owner ruling retired the shim; the env-var ROUTE deprecation
        // lives in sugar-style's SolverFactory, not here.
        $notices = [];
        set_error_handler(
            /** @return true */
            static function (int $errno, string $message) use (&$notices): bool {
                if ($errno === E_USER_DEPRECATED) {
                    $notices[] = $message;
                }
                return true;
            }
        );
        try {
            $solver = new CassowarySolver();
            $solver->solve(Region::fromSize(100, 24), Direction::Horizontal, [new Length(20)]);
            $solver->solve(Region::fromSize(100, 24), Direction::Horizontal, [new Fill(1)]);
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $notices, 'the real simplex must never warn');
    }

    /**
     * @return array<string, array{0: Region, 1: Direction, 2: list<Constraint>, 3: list<int>}>
     */
    public static function tilingProvider(): array
    {
        return [
            'empty constraints' => [Region::fromSize(100, 24), Direction::Horizontal, [], []],
            'pure lengths horizontal' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Length(20), new Length(30), new Length(25)], [20, 30, 25]],
            'length + fill' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Length(20), new Fill(1)], [20, 80]],
            'three equal fills' => [Region::fromSize(90, 24), Direction::Horizontal,
                [new Fill(1), new Fill(1), new Fill(1)], [30, 30, 30]],
            'weighted fills split by largest remainder' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Fill(2), new Fill(1)], [67, 33]],
            'percentage pair' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Percentage(30), new Percentage(70)], [30, 70]],
            'ratio halves' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Ratio(1, 2), new Ratio(1, 2)], [50, 50]],
            'ratio third with fill absorbs remainder' => [Region::fromSize(30, 24), Direction::Horizontal,
                [new Ratio(1, 3), new Fill(1)], [10, 20]],
            'length under max cap' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Length(20), new Max(30)], [20, 30]],
            'length min fill' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Length(20), new Min(10), new Fill(1)], [20, 10, 70]],
            'min floors with fill absorbs remainder' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Min(10), new Min(20), new Fill(1)], [10, 20, 70]],
            'min floor grows to cap' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Min(30), new Max(40)], [60, 40]],
            'percentage with min no fill tiles the row' => [Region::fromSize(100, 24), Direction::Horizontal,
                [new Percentage(30), new Min(10)], [30, 70]],
            'thirds with fill remainder' => [Region::fromSize(100, 5), Direction::Horizontal,
                [new Ratio(1, 3), new Ratio(1, 3), new Ratio(1, 3), new Fill(1)], [33, 33, 33, 1]],
            'thirds odd width' => [Region::fromSize(101, 5), Direction::Horizontal,
                [new Ratio(1, 3), new Ratio(1, 3), new Ratio(1, 3), new Fill(1)], [33, 33, 33, 2]],
            'pure lengths vertical' => [Region::fromSize(80, 30), Direction::Vertical,
                [new Length(3), new Length(10), new Length(1)], [3, 10, 1]],
            'length fill vertical' => [Region::fromSize(80, 50), Direction::Vertical,
                [new Length(10), new Fill(1)], [10, 40]],
        ];
    }

    /**
     * @param list<Constraint> $constraints
     * @param list<int> $expected
     */
    #[DataProvider('tilingProvider')]
    public function testSolveTilesAsDocumented(Region $region, Direction $dir, array $constraints, array $expected): void
    {
        $solver = CassowarySolver::new();
        $regions = $solver->solve($region, $dir, $constraints);
        $axis = $dir === Direction::Horizontal ? 'width' : 'height';
        $this->assertCount(count($expected), $regions);
        foreach ($regions as $index => $r) {
            $this->assertSame($expected[$index], $r->{$axis}, "index {$index}");
        }
    }

    public function testMaxOnlyShortfallStaysUntiled(): void
    {
        // Documented interface exception 5: [Max(40), Max(40)] in 100 tiles
        // 40/40 and leaves 20 cells untiled.
        $regions = CassowarySolver::new()->solve(
            Region::fromSize(100, 24),
            Direction::Horizontal,
            [new Max(40), new Max(40)]
        );
        $this->assertSame([40, 40], array_map(static fn (Region $r): int => $r->width, $regions));
    }

    public function testUnderconstrainedLeavesTrailingGap(): void
    {
        // Documented interface exception 1: pure Length underfills — nothing
        // may inflate the fixed row to absorb the surplus.
        $regions = CassowarySolver::new()->solve(
            Region::fromSize(100, 24),
            Direction::Horizontal,
            [new Length(10)]
        );
        $this->assertCount(1, $regions);
        $this->assertSame(10, $regions[0]->width);
    }

    public function testMaxReclaimHandbackIsNotMirrored(): void
    {
        // Recorded divergence: GreedySolver's ladder step 6 lets a Length
        // inflate when the set carries a Max and no Min/Fill ([length(10),
        // max(5)]@100 -> [95, 5]). The simplex keeps Length at its preference
        // and leaves the surplus untiled ([10, 5]) — the row is never
        // overfilled either way; select GreedySolver when handback matters.
        $regions = CassowarySolver::new()->solve(
            Region::fromSize(100, 24),
            Direction::Horizontal,
            [new Length(10), new Max(5)]
        );
        $this->assertSame([10, 5], array_map(static fn (Region $r): int => $r->width, $regions));
    }

    public function testDegenerateMinOnlyGrowthSettlesAtASimplexVertex(): void
    {
        // Recorded divergence: GreedySolver splits the 50 surplus cells
        // proportionally (40/60); the simplex sees every split as the same
        // epsilon growth cost and settles at a Bland vertex instead. The
        // width-sum invariant still holds (70+30 == 100).
        $regions = CassowarySolver::new()->solve(
            Region::fromSize(100, 24),
            Direction::Horizontal,
            [new Min(20), new Min(30)]
        );
        $widths = array_map(static fn (Region $r): int => $r->width, $regions);
        $this->assertSame([70, 30], $widths);
        $this->assertSame(100, array_sum($widths));
    }

    public function testDeterministicAcrossRuns(): void
    {
        $solver = CassowarySolver::new();
        $constraints = [new Min(20), new Min(30), new Max(40), new Fill(2), new Percentage(10)];
        $first = $solver->solve(Region::fromSize(100, 24), Direction::Horizontal, $constraints);
        $second = $solver->solve(Region::fromSize(100, 24), Direction::Horizontal, $constraints);
        $this->assertEquals($first, $second);
    }

    public function testCompositionPreservesOriginAndCumulativeOffset(): void
    {
        $regions = CassowarySolver::new()->solve(
            new Region(5, 7, 100, 24),
            Direction::Horizontal,
            [new Length(20), new Min(10), new Fill(1)]
        );
        $this->assertEquals(
            [new Region(5, 7, 20, 24), new Region(25, 7, 10, 24), new Region(35, 7, 70, 24)],
            $regions
        );
    }

    public function testVerticalCompositionPreservesOriginAndCumulativeOffset(): void
    {
        $regions = CassowarySolver::new()->solve(
            new Region(3, 4, 80, 50),
            Direction::Vertical,
            [new Length(10), new Fill(1)]
        );
        $this->assertEquals(
            [new Region(3, 4, 80, 10), new Region(3, 14, 80, 40)],
            $regions
        );
    }

    public function testZeroWeightFillsCollapse(): void
    {
        // Documented interface exception 3: zero-total-elastic leaves slack
        // untiled (no positive-weight absorber exists).
        $regions = CassowarySolver::new()->solve(
            Region::fromSize(100, 24),
            Direction::Horizontal,
            [new Fill(0), new Fill(0)]
        );
        $this->assertSame([0, 0], array_map(static fn (Region $r): int => $r->width, $regions));
    }

    /**
     * @return array<string, array{0: array<array-key, Constraint>}>
     */
    public static function nonListConstraintShapes(): array
    {
        return [
            'string-keyed' => [['a' => new Length(10)]],
            'integer-keyed sparse' => [[0 => new Length(10), 2 => new Fill(1)]],
        ];
    }

    /**
     * @param array<array-key, Constraint> $constraints
     */
    #[DataProvider('nonListConstraintShapes')]
    public function testNonListConstraintArraysAreRefusedByName(array $constraints): void
    {
        // sugar-constraints-033: the sparse arm mirrors the greedy control at
        // SolverContractTest::testASparseConstraintArrayIsRefusedByName.
        // array_is_list() catches both shapes; a guard retune that
        // special-cased string keys would let the integer-keyed hole reach
        // the positional encode() bookkeeping. Mutation-proved 2026-12-16:
        // neutering the guard reddens both arms, the string-key retune reddens
        // the sparse arm only.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Constraints must be a list');

        /** @phpstan-ignore-next-line intentional non-list shapes for the guard */
        CassowarySolver::new()->solve(Region::fromSize(100, 24), Direction::Horizontal, $constraints);
    }

    public function testRejectsUnsupportedConstraintType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported constraint type at index 0');
        /** @phpstan-ignore-next-line intentional wrong type for the guard */
        CassowarySolver::new()->solve(Region::fromSize(100, 24), Direction::Horizontal, [new stdClass()]);
    }

    public function testPivotCapGuardIsDefined(): void
    {
        $reflection = new \ReflectionClass(CassowarySolver::class);
        $this->assertTrue($reflection->hasConstant('PIVOT_CAP_FACTOR'));
        $this->assertGreaterThan(0, (int) $reflection->getConstant('PIVOT_CAP_FACTOR'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function runtimeGuardShapes(): array
    {
        return [
            'negative right-hand side' => ['optimize', 'row encoding produced a negative right-hand side'],
            'infeasible residual' => ['optimize', 'has no feasible tiling within the span'],
            'pivot cap' => ['pivotToOptimum', 'failed to converge within'],
            'integerisation invariant' => ['integerize', 'integerisation invariant failed'],
        ];
    }

    /**
     * sugar-constraints-034: these four RuntimeException doors are
     * structurally unreachable through solve() — the deviation pairs keep
     * every encoding feasible and the sum row bounds every structural — so
     * no public input can drive them. Pin their shape in the established
     * reflection style of testPivotCapGuardIsDefined instead of silence: each
     * throw must stay inside the method whose docblock names it as the
     * fail-fast door. Deleting one, or quietly turning it into a return,
     * reddens this pin rather than passing unnoticed.
     */
    #[DataProvider('runtimeGuardShapes')]
    public function testUnreachableRuntimeExceptionGuardsKeepTheirShape(string $method, string $refusal): void
    {
        $reflection = new \ReflectionMethod(CassowarySolver::class, $method);
        $lines = file((string) $reflection->getFileName());
        $this->assertIsArray($lines);
        $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

        $this->assertStringContainsString('throw new \RuntimeException(', $body, "{$method}() must keep a RuntimeException door");
        $this->assertStringContainsString($refusal, $body, "{$method}() must keep the '{$refusal}' refusal");
    }

    /**
     * sugar-constraints-010 (sc-S10) shape pin: the pivot loop must keep the
     * basis map and the dual cost row it maintains, and must never go back to
     * re-deriving either from the tableau on every pivot. Behavioral pins
     * cannot catch that regression — a per-pivot array_column/in_array
     * re-scan returns identical tilings, which is exactly why it survived
     * here for a release — so it is pinned off the method body, in the
     * reflection idiom of testUnreachableRuntimeExceptionGuardsKeepTheirShape.
     */
    public function testPivotLoopKeepsItsMaintainedBasisMapAndDualRow(): void
    {
        $reflection = new \ReflectionMethod(CassowarySolver::class, 'pivotToOptimum');
        $lines = file((string) $reflection->getFileName());
        $this->assertIsArray($lines);
        $body = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));

        $this->assertStringNotContainsString('array_column(', $body, 'the basis must stay a maintained map, never a per-pivot array_column re-derive');
        $this->assertStringNotContainsString('in_array(', $body, 'basis membership must be an isset on that map, never a linear in_array scan');
        $this->assertStringContainsString('isset($basisPos[$idx])', $body, 'the entering scan must read basis membership off the name-position map');
        $this->assertStringContainsString('$basisPos[$row[\'basis\']]', $body, 'the leaving tie-break must read the same map');
        $this->assertStringContainsString('self::dualRow(', $body, 'the cost row is derived once per phase by dualRow()');
        $this->assertStringContainsString('$dual[$idx] < -self::EPSILON', $body, 'entering selection is one scan over the maintained dual row');
    }

    public function testOverconstrainedRowneverOverfills(): void
    {
        // Hard invariant across widths: the row never returns more cells than
        // it has. Over-constrained widths tile fully by truncating the
        // cheapest deviation set; widths beyond the combined preference total
        // stay under-constrained (documented gap exception 1 — fixed rows
        // never inflate to absorb surplus).
        $solver = CassowarySolver::new();
        foreach ([10, 11, 50, 99, 100, 120, 121, 137] as $width) {
            $regions = $solver->solve(
                Region::fromSize($width, 5),
                Direction::Horizontal,
                [new Length(60), new Length(60)]
            );
            $sum = array_sum(array_map(static fn (Region $r): int => $r->width, $regions));
            $this->assertLessThanOrEqual($width, $sum, "width {$width}");
            $this->assertSame(min($width, 120), $sum, "width {$width}");
            foreach ($regions as $r) {
                $this->assertLessThanOrEqual(60, $r->width, "width {$width} caps fixed rows at preference");
            }
        }
    }

    public function testDemandOfEqualsTheEncodedRowAppetites(): void
    {
        // sc-S07: demandOf() is DERIVED FROM THE LP'S OWN ROW SUMS, not a
        // parallel arithmetic. encode() pins each constraint row to
        // x_i (± deviations) = target, i.e. row constant −target (row 0 is the
        // hard sum row Σx_i + u = S and is not an appetite). Summing the
        // negated constraint-row constants must equal what demandOf reports —
        // if the derivation ever forks from the encode, this reddens.
        $constraints = [new Length(20), new Min(10), new Fill(1), new Percentage(30), new Ratio(1, 3), new Max(50)];
        $span = 100;

        $encode = new \ReflectionMethod(CassowarySolver::class, 'encode');
        [, $rows] = $encode->invoke(null, $constraints, $span);

        $rowSum = 0.0;
        for ($i = 1, $n = count($rows); $i < $n; $i++) {
            $rowSum -= $rows[$i]['expr']->constant();
        }

        $this->assertSame(143, (int) $rowSum, 'the tour rows encode 20+10+0+30+33+50 of appetite');
        $this->assertSame(
            (int) $rowSum,
            CassowarySolver::new()->demandOf(Region::fromSize($span, 1), Direction::Horizontal, $constraints),
            'demandOf() must be the encoded row sums'
        );
    }

    public function testDemandOfFloorsProportionalsLikeTheDefaultGreedyPolicy(): void
    {
        // Cassowary always floors Percentage/Ratio — the same derivation
        // GreedySolver's DEFAULT policy uses, and the reason a length/percentage
        // demand pin is solver-independent (pinned across both solvers in
        // SolverContractTest).
        $solver = CassowarySolver::new();
        $this->assertSame(
            50,
            $solver->demandOf(Region::fromSize(100, 1), Direction::Horizontal, [new Length(20), new Percentage(30)])
        );
        // 50 * 45 / 100 = 22.5 → floor 22.
        $this->assertSame(
            22,
            $solver->demandOf(Region::fromSize(50, 1), Direction::Horizontal, [new Percentage(45)])
        );
    }

    public function testDemandOfEmptyListIsZero(): void
    {
        $this->assertSame(
            0,
            CassowarySolver::new()->demandOf(Region::fromSize(100, 1), Direction::Horizontal, [])
        );
    }

    public function testDemandOfSharesTheListGuard(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Constraints must be a list');
        /** @phpstan-ignore-next-line intentional non-list shape for the guard */
        CassowarySolver::new()->demandOf(Region::fromSize(100, 1), Direction::Horizontal, ['a' => new Length(10)]);
    }

    public function testDemandOfRejectsUnsupportedTypeByIndex(): void
    {
        // Same refusal solve() raises (encode()'s default arm), located by index.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported constraint type at index 1');
        /** @phpstan-ignore-next-line intentional wrong type for the guard */
        CassowarySolver::new()->demandOf(Region::fromSize(100, 1), Direction::Horizontal, [new Length(10), new stdClass()]);
    }

    public function testDemandOfIsPureAndLeavesTheSolverUsable(): void
    {
        $solver = CassowarySolver::new();
        $constraints = [new Length(30), new Fill(1)];

        $first = $solver->demandOf(Region::fromSize(100, 1), Direction::Horizontal, $constraints);
        $second = $solver->demandOf(Region::fromSize(100, 1), Direction::Horizontal, $constraints);
        $this->assertSame($first, $second, 'demandOf() is a pure query');
        $this->assertSame(30, $first, 'Fill claims only slack, so it adds nothing to appetite');

        // The demand walk builds rows to read their constants but never pivots,
        // so a later solve() is unaffected.
        $solved = $solver->solve(Region::fromSize(100, 1), Direction::Horizontal, $constraints);
        $this->assertSame(100, array_sum(array_map(static fn (Region $r): int => $r->width, $solved)));
    }
}
