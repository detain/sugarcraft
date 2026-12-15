<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Constraints\Constraint\Constraint;
use SugarCraft\Constraints\Constraint\Fill;
use SugarCraft\Constraints\Constraint\Length;
use SugarCraft\Constraints\Constraint\Min;
use SugarCraft\Constraints\Constraint\Max;
use SugarCraft\Constraints\Constraint\Percentage;
use SugarCraft\Constraints\Constraint\Ratio;
use SugarCraft\Constraints\Direction;
use SugarCraft\Constraints\GreedySolver;
use SugarCraft\Constraints\Region;
use SugarCraft\Constraints\CassowarySolver;

final class GreedySolverTest extends TestCase
{
    private static function region(int $x, int $y, int $w, int $h): Region
    {
        return new Region($x, $y, $w, $h);
    }

    // ── Length constraints ─────────────────────────────────────────────────

    public function testPureLengthHorizontal(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::length(30), Constraint::length(25)]
        );

        $this->assertCount(3, $rects);
        $this->assertEquals(self::region(0, 0, 20, 24), $rects[0]);
        $this->assertEquals(self::region(20, 0, 30, 24), $rects[1]);
        $this->assertEquals(self::region(50, 0, 25, 24), $rects[2]);
    }

    public function testPureLengthVertical(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 80, 30),
            Direction::Vertical,
            [Constraint::length(3), Constraint::length(10), Constraint::length(1)]
        );

        $this->assertCount(3, $rects);
        $this->assertEquals(self::region(0, 0, 80, 3), $rects[0]);
        $this->assertEquals(self::region(0, 3, 80, 10), $rects[1]);
        $this->assertEquals(self::region(0, 13, 80, 1), $rects[2]);
    }

    public function testLengthOverflowTruncates(): void
    {
        // Total length 120 > area 80, should truncate proportionally
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 80, 24),
            Direction::Horizontal,
            [Constraint::length(60), Constraint::length(60)]
        );

        $this->assertCount(2, $rects);
        // 60:60 ratio = 40:40 in 80 width
        $this->assertSame(40, $rects[0]->width);
        $this->assertSame(40, $rects[1]->width);
    }

    // ── Min constraints ────────────────────────────────────────────────────

    public function testPureMinHorizontal(): void
    {
        // [min(20), min(30), min(25)] = 75 reserved, slack=25 in 100.
        // Proportional distribution: 20→26, 30→40, 25→33 = 99; the 1-cell
        // floor loss goes to the first Min so the sizes tile the area.
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::min(20), Constraint::min(30), Constraint::min(25)]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(27, $rects[0]->width);
        $this->assertSame(40, $rects[1]->width);
        $this->assertSame(33, $rects[2]->width);
    }

    public function testMinTruncation(): void
    {
        // Total mins 100 > area 50, should truncate proportionally
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 50, 24),
            Direction::Horizontal,
            [Constraint::min(60), Constraint::min(40)]
        );

        $this->assertCount(2, $rects);
        // 60:40 ratio in 50 width = 30:20
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(20, $rects[1]->width);
    }

    /**
     * Regression: an all-`min(0)` layout with positive slack and no Fill/Max to
     * absorb it reached the "distribute slack across Min proportionally" branch
     * with a zero weight-sum ($reservedMinSum === 0), throwing DivisionByZeroError
     * at GreedySolver.php:151. Sibling of the guard added in PR #1258. The guard
     * falls back to EQUAL shares of the slack; produced sizes must not crash and
     * must still tile the region exactly (sum invariant).
     *
     * @dataProvider minZeroSlackProvider
     * @param Constraint[] $constraints
     * @param int[] $expected
     */
    public function testMinZeroSlackNoCrashAndSumInvariant(
        Region $area,
        array $constraints,
        Direction $dir,
        array $expected
    ): void {
        $rects = (GreedySolver::new())->solve($area, $dir, $constraints);

        $sizes = array_map(
            static fn(Region $r): int => $dir === Direction::Horizontal ? $r->width : $r->height,
            $rects
        );
        $total = $dir === Direction::Horizontal ? $area->width : $area->height;

        $this->assertSame($expected, $sizes, self::describeConstraints($constraints));
        // Sum invariant: produced sizes tile the full region — no cell lost/gained.
        $this->assertSame($total, array_sum($sizes), self::describeConstraints($constraints));
    }

    /**
     * @return array<string, array{Region, Constraint[], Direction, int[]}>
     */
    public static function minZeroSlackProvider(): array
    {
        return [
            'min(0)+length(5) @ w20 horizontal' => [
                new Region(0, 0, 20, 24),
                [Constraint::min(0), Constraint::length(5)],
                Direction::Horizontal,
                [15, 5],
            ],
            'min(0)+length(5) @ h20 vertical' => [
                new Region(0, 0, 24, 20),
                [Constraint::min(0), Constraint::length(5)],
                Direction::Vertical,
                [15, 5],
            ],
            'min(0) @ w10 horizontal' => [
                new Region(0, 0, 10, 24),
                [Constraint::min(0)],
                Direction::Horizontal,
                [10],
            ],
            'min(0) @ h10 vertical' => [
                new Region(0, 0, 24, 10),
                [Constraint::min(0)],
                Direction::Vertical,
                [10],
            ],
            'min(0)+min(0) @ w10 horizontal' => [
                new Region(0, 0, 10, 24),
                [Constraint::min(0), Constraint::min(0)],
                Direction::Horizontal,
                [5, 5],
            ],
            'min(0)+min(0) @ h10 vertical' => [
                new Region(0, 0, 24, 10),
                [Constraint::min(0), Constraint::min(0)],
                Direction::Vertical,
                [5, 5],
            ],
            // Odd slack across two min(0) recipients exercises the rounding
            // remainder path — leftover cell goes to the first recipient.
            'min(0)+min(0) @ w11 horizontal odd slack' => [
                new Region(0, 0, 11, 24),
                [Constraint::min(0), Constraint::min(0)],
                Direction::Horizontal,
                [6, 5],
            ],
        ];
    }

    // ── Fill constraints ────────────────────────────────────────────────────

    public function testPureFillHorizontalEqualWeight(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 90, 24),
            Direction::Horizontal,
            [Constraint::fill(), Constraint::fill(), Constraint::fill()]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(30, $rects[1]->width);
        $this->assertSame(30, $rects[2]->width);
    }

    public function testPureFillVerticalEqualWeight(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 80, 50),
            Direction::Vertical,
            [Constraint::fill(), Constraint::fill()]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(25, $rects[0]->height);
        $this->assertSame(25, $rects[1]->height);
    }

    public function testFillWeightedDistribution(): void
    {
        // Weights 1:2:3 = 6 total parts, area=60
        // 1-part=10, 2-parts=20, 3-parts=30
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 60, 24),
            Direction::Horizontal,
            [Constraint::fill(1), Constraint::fill(2), Constraint::fill(3)]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(10, $rects[0]->width);
        $this->assertSame(20, $rects[1]->width);
        $this->assertSame(30, $rects[2]->width);
    }

    public function testFillWithLengthAndMin(): void
    {
        // Length(20) + Min(10) + Fill(1) in 100-width area
        // Fixed: 20. Slack for min+fill: 100-20-10=70
        // fill gets all slack = 70.
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::min(10), Constraint::fill(1)]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(20, $rects[0]->width);
        $this->assertSame(10, $rects[1]->width);
        $this->assertSame(70, $rects[2]->width);
    }

    // ── Mixed constraints ──────────────────────────────────────────────────

    public function testThreePaneDashboard(): void
    {
        // Header 3, body min 10 (fills), status 1 — vertical split of 30-height area
        $rows = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 30),
            Direction::Vertical,
            [Constraint::length(3), Constraint::min(10), Constraint::length(1)]
        );

        $this->assertCount(3, $rows);
        $this->assertEquals(self::region(0, 0, 100, 3), $rows[0]);
        $this->assertEquals(self::region(0, 3, 100, 26), $rows[1]);
        $this->assertEquals(self::region(0, 29, 100, 1), $rows[2]);
    }

    public function testThreeColumnLayout(): void
    {
        // Length(20) + Min(20) + Fill(1) horizontal within body row
        $body = new Region(0, 3, 100, 26);
        $cols = (GreedySolver::new())->solve(
            $body,
            Direction::Horizontal,
            [Constraint::length(20), Constraint::min(20), Constraint::fill(1)]
        );

        $this->assertCount(3, $cols);
        $this->assertEquals(self::region(0, 3, 20, 26), $cols[0]);
        $this->assertEquals(self::region(20, 3, 20, 26), $cols[1]);
        $this->assertEquals(self::region(40, 3, 60, 26), $cols[2]);
    }

    // ── Edge cases ─────────────────────────────────────────────────────────

    public function testEmptyConstraints(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            []
        );
        $this->assertSame([], $rects);
    }

    public function testSingleConstraint(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(50)]
        );
        $this->assertCount(1, $rects);
        $this->assertEquals(self::region(0, 0, 50, 24), $rects[0]);
    }

    // ── Percentage constraints ────────────────────────────────────────────────

    public function testPurePercentageHorizontal(): void
    {
        // Percentage(30) of 100 = 30
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::percentage(30), Constraint::percentage(70)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(70, $rects[1]->width);
    }

    public function testPercentageWithLength(): void
    {
        // Length(20) + Percentage(50) in 100 area
        // Percentage = 50 (50% of total area = 50).
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::percentage(50)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(20, $rects[0]->width);
        $this->assertSame(50, $rects[1]->width);
    }

    public function testPercentageWithFill(): void
    {
        // Percentage(30) + Fill in 100 area
        // Percentage = 30 (30% of 100). Fill gets remainder = 70.
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::percentage(30), Constraint::fill(1)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(70, $rects[1]->width);
    }

    // ── Ratio constraints ────────────────────────────────────────────────────

    public function testPureRatioHorizontal(): void
    {
        // Ratio(1, 3) of 90 = 30; Ratio(2, 3) of 90 = 60
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 90, 24),
            Direction::Horizontal,
            [Constraint::ratio(1, 3), Constraint::ratio(2, 3)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(60, $rects[1]->width);
    }

    public function testRatioWithLength(): void
    {
        // Length(10) + Ratio(1, 2) in 100 area
        // Fixed: 10. Remaining: 90. Ratio(1, 2) = 50% of total = 50.
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(10), Constraint::ratio(1, 2)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(10, $rects[0]->width);
        $this->assertSame(50, $rects[1]->width);
    }

    // ── Max constraints ─────────────────────────────────────────────────────

    public function testMaxClampsWhenOver(): void
    {
        // Length(20) + Max(30) in 100 area
        // Max greedily takes slack (80), clamp to 30; reclaimed goes to Length
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::max(30)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(70, $rects[0]->width); // 20 + reclaimed 50
        $this->assertSame(30, $rects[1]->width); // clamped from 80
    }

    public function testMaxClampGoesToFill(): void
    {
        // Length(20) + Max(10) + Fill in 100 area
        // Max gets 80, clamps to 10 (reclaims 70), goes to Fill
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::max(10), Constraint::fill(1)]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(20, $rects[0]->width);
        $this->assertSame(10, $rects[1]->width); // clamped
        $this->assertSame(70, $rects[2]->width); // 70 + reclaimed
    }

    public function testMaxClampRedistributesToFill(): void
    {
        // Length(30) + Max(20) + Fill(1) in 100 area
        // Fill gets slack (3) + reclaimed (47) = 50
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(30), Constraint::max(20), Constraint::fill(1)]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(30, $rects[0]->width); // fixed
        $this->assertSame(20, $rects[1]->width); // clamped
        $this->assertSame(50, $rects[2]->width); // 3 + 47 reclaimed
    }

    public function testMaxWithPercentageNoFillNoMin(): void
    {
        // Percentage(50) + Max(30) in 100 area — no Fill, no Min
        // Max gets 50, clamps to 30 (reclaims 20), goes to Percentage
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::percentage(50), Constraint::max(30)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(70, $rects[0]->width); // 50 + reclaimed 20
        $this->assertSame(30, $rects[1]->width); // clamped
    }

    public function testMultipleMaxClampNoRecipients(): void
    {
        // Two Max constraints in 100 area, no Fill/Min
        // Max(10) gets 33, clamps to 10 (reclaims 23)
        // Max(20) gets 66, clamps to 20 (reclaims 46)
        // No eligible recipients for reclaimed → stays unused
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::max(10), Constraint::max(20)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(10, $rects[0]->width); // clamped
        $this->assertSame(20, $rects[1]->width); // clamped
    }

    public function testMaxClampReclaimedSpaceGoesToMin(): void
    {
        // Length(20) + Min(10) + Max(5) in 50 area
        // Max gets 30 (50-20), clamps to 5 (reclaims 25), goes to Min
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 50, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::min(10), Constraint::max(5)]
        );

        $this->assertCount(3, $rects);
        // Min receives reclaimed space: 10 + 25 = 35 (but capped by total)
        $this->assertGreaterThanOrEqual(10, $rects[1]->width);
        $this->assertSame(5, $rects[2]->width); // clamped
    }

    public function testMaxClampNoReclaimedSpaceReturnsOriginal(): void
    {
        // Length(30) + Max(80) in 100 area
        // Max gets 70, doesn't exceed max(80) so no clamp
        // $reclaimed would be 0, early return at line 237
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(30), Constraint::max(80)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(70, $rects[1]->width); // 70 is within max(80), no clamp
    }

    public function testMaxClampRoundingRemainderToMin(): void
    {
        // Min(7) + Min(7) + Max(15) in 28 area
        // All mins get 7 exactly = 14, Max gets 14
        // Total = 28, no rounding needed
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 28, 24),
            Direction::Horizontal,
            [Constraint::min(7), Constraint::min(7), Constraint::max(15)]
        );

        $this->assertCount(3, $rects);
        $total = $rects[0]->width + $rects[1]->width + $rects[2]->width;
        $this->assertSame(28, $total);
    }

    // ── Min shortage (slack < 0) ───────────────────────────────────────────

    public function testMinShortageTruncatesProportionally(): void
    {
        // Two mins totaling 150 but only 80 available
        // slack = 80 - 0 - 150 = -70 < 0
        // Scale mins proportionally: 80/150 = 0.533
        // Min(100) → floor(100 * 0.533) = 53, Min(50) → floor(50 * 0.533) = 26
        // Total = 53 + 26 = 79 (1 lost to rounding)
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 80, 24),
            Direction::Horizontal,
            [Constraint::min(100), Constraint::min(50)]
        );

        $this->assertCount(2, $rects);
        // Both should be less than their requested mins due to shortage
        $this->assertLessThan(100, $rects[0]->width);
        $this->assertLessThan(50, $rects[1]->width);
        // Total might be 79 or 80 depending on rounding
        $total = $rects[0]->width + $rects[1]->width;
        $this->assertGreaterThanOrEqual(78, $total);
    }

    // ── Factory methods ────────────────────────────────────────────────────

    public function testFactoryGreedy(): void
    {
        $solver = GreedySolver::greedy();
        $this->assertInstanceOf(GreedySolver::class, $solver);
    }

    public function testFactoryNew(): void
    {
        $solver = GreedySolver::new();
        $this->assertInstanceOf(GreedySolver::class, $solver);
    }

    // ── LayoutSolver interface ──────────────────────────────────────────

    public function testSolverImplementsLayoutSolver(): void
    {
        $solver = GreedySolver::new();
        $this->assertInstanceOf(\SugarCraft\Constraints\LayoutSolver::class, $solver);
    }

    public function testInstanceSolve(): void
    {
        $solver = GreedySolver::new();
        $rects = $solver->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(30), Constraint::fill(1)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(30, $rects[0]->width);
        $this->assertSame(70, $rects[1]->width);
    }

    /**
     * The deliberately kept deprecation-shape pin (sc-S12,
     * sugar-constraints-024): the ONLY test in this lib's suite that still
     * calls the deprecated solveStatic(). It holds the contract the
     * @deprecated tag promises — identical output to GreedySolver::new() plus
     * solve() — and re-pins the tag itself, so retiring the entry point or
     * dropping the marker without migrating this test goes red. New tests
     * must use the instance form.
     */
    public function testStaticAndInstanceProduceSameOutput(): void
    {
        $constraints = [Constraint::length(20), Constraint::min(10), Constraint::fill(1)];
        $region = new Region(0, 0, 100, 24);

        $entry = new \ReflectionMethod(GreedySolver::class, 'solveStatic');
        $this->assertTrue($entry->isStatic(), 'solveStatic() must stay callable without an instance.');
        $doc = (string) $entry->getDocComment();
        $this->assertStringContainsString('@deprecated', $doc, 'the legacy entry must carry the @deprecated tag.');
        $this->assertStringContainsString('new()', $doc, 'the tag must name the GreedySolver::new() replacement.');
        $this->assertStringContainsString('solve()', $doc, 'the tag must name the solve() replacement.');

        $staticRects = GreedySolver::solveStatic($region, Direction::Horizontal, $constraints);
        $instanceRects = (GreedySolver::new())->solve($region, Direction::Horizontal, $constraints);

        $this->assertCount(count($staticRects), $instanceRects);
        foreach ($staticRects as $i => $r) {
            $this->assertEquals($r->width, $instanceRects[$i]->width);
            $this->assertEquals($r->height, $instanceRects[$i]->height);
        }
    }

    // ── Rounding ─────────────────────────────────────────────────────────

    public function testRoundingDistributesToFill(): void
    {
        // 3 fills on 100 area = 33.33 each → sum would be 99.99
        // Rounding remainder goes to first Fill
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::fill(1), Constraint::fill(1), Constraint::fill(1)]
        );

        $this->assertCount(3, $rects);
        $total = $rects[0]->width + $rects[1]->width + $rects[2]->width;
        $this->assertSame(100, $total); // Exact total
    }

    // ── applyMaxClamp edge cases ────────────────────────────────────────────

    public function testMaxClampReclaimedSpaceGoesToLength(): void
    {
        // Length(30) + Max(5) in 80 area
        // Max greedily takes 50, clamps to 5 (reclaims 45), goes to Length
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 80, 24),
            Direction::Horizontal,
            [Constraint::length(30), Constraint::max(5)]
        );

        $this->assertCount(2, $rects);
        // Length gets the reclaimed space: 30 + 45 = 75
        $this->assertSame(75, $rects[0]->width);
        $this->assertSame(5, $rects[1]->width);
    }

    public function testMaxClampReclaimedSpaceGoesToPercentage(): void
    {
        // Percentage(50) + Max(10) in 100 area
        // Percentage = 50. Max gets 50, clamps to 10 (reclaims 40), goes to Percentage
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::percentage(50), Constraint::max(10)]
        );

        $this->assertCount(2, $rects);
        // Percentage gets reclaimed space: 50 + 40 = 90
        $this->assertSame(90, $rects[0]->width);
        $this->assertSame(10, $rects[1]->width);
    }

    public function testMaxClampReclaimedSpaceGoesToRatio(): void
    {
        // Ratio(1, 2) + Max(10) in 100 area
        // Ratio = 50. Max gets 50, clamps to 10 (reclaims 40), goes to Ratio
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::ratio(1, 2), Constraint::max(10)]
        );

        $this->assertCount(2, $rects);
        // Ratio gets reclaimed space: 50 + 40 = 90
        $this->assertSame(90, $rects[0]->width);
        $this->assertSame(10, $rects[1]->width);
    }

    public function testMaxClampNoRecipientsStaysUnused(): void
    {
        // Two Max constraints only - reclaimed space stays unused
        // This exercises the early return when no recipients exist
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::max(10), Constraint::max(20)]
        );

        $this->assertCount(2, $rects);
        // Both clamped to their max values
        $this->assertSame(10, $rects[0]->width);
        $this->assertSame(20, $rects[1]->width);
    }

    public function testMaxClampWithRoundingRemainder(): void
    {
        // Test rounding remainder distribution to first recipient
        // Create a scenario where reclaimed space doesn't divide evenly
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::length(30), Constraint::max(15), Constraint::fill(1)]
        );

        $this->assertCount(3, $rects);
        // Verify total equals region width
        $total = $rects[0]->width + $rects[1]->width + $rects[2]->width;
        $this->assertSame(100, $total);
    }

    // ── Non-zero origin regression (Steps 1-2) ─────────────────────────────────

    /**
     * Verifies Step 1 fix: vertical layout with non-zero origin must not double-count
     * the region's x/y when computing internal layout positions.
     *
     * Region(5,7,80,30) + [length(3),length(10),length(1)] Vertical
     * → rects (5,7,80,3), (5,10,80,10), (5,20,80,1)
     * The running y chain (7→10→20) and fixed x (always 5) are both asserted.
     */
    public function testVerticalLayoutNonZeroOrigin(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(5, 7, 80, 30),
            Direction::Vertical,
            [Constraint::length(3), Constraint::length(10), Constraint::length(1)]
        );

        $this->assertCount(3, $rects);
        // x is the region's origin x — never offset by internal accumulation
        $this->assertSame(5, $rects[0]->x);
        $this->assertSame(5, $rects[1]->x);
        $this->assertSame(5, $rects[2]->x);
        // y chain: starts at region origin y=7, runs as heights accumulate
        $this->assertSame(7, $rects[0]->y);
        $this->assertSame(10, $rects[1]->y);  // 7 + 3
        $this->assertSame(20, $rects[2]->y);   // 10 + 10
        // widths are the region's width (80), heights are the constraint sizes
        $this->assertSame(80, $rects[0]->width);
        $this->assertSame(80, $rects[1]->width);
        $this->assertSame(80, $rects[2]->width);
        $this->assertSame(3, $rects[0]->height);
        $this->assertSame(10, $rects[1]->height);
        $this->assertSame(1, $rects[2]->height);
    }

    /**
     * Verifies horizontal layout x-chain accumulation from a non-zero region origin.
     *
     * Region(5,7,100,24) + [length(20),length(30),length(25)] Horizontal
     * → rects (5,7,20,24), (25,7,30,24), (55,7,25,24)
     * The running x chain (5→25→55) and fixed y (always 7) are both asserted.
     */
    public function testHorizontalLayoutNonZeroOrigin(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(5, 7, 100, 24),
            Direction::Horizontal,
            [Constraint::length(20), Constraint::length(30), Constraint::length(25)]
        );

        $this->assertCount(3, $rects);
        // y is the region's origin y — never offset
        $this->assertSame(7, $rects[0]->y);
        $this->assertSame(7, $rects[1]->y);
        $this->assertSame(7, $rects[2]->y);
        // x chain: starts at region origin x=5
        $this->assertSame(5, $rects[0]->x);
        $this->assertSame(25, $rects[1]->x);   // 5 + 20
        $this->assertSame(55, $rects[2]->x);  // 25 + 30
        // all same height as region
        $this->assertSame(24, $rects[0]->height);
        $this->assertSame(24, $rects[1]->height);
        $this->assertSame(24, $rects[2]->height);
    }

    // ── Rounding reclamation (Steps 3-4) ───────────────────────────────────────

    /**
     * Percentage(33)x3 @ 100 loses 1px to floor() rounding.
     * Step 3 fix must reclaim it so sum === 100.
     */
    public function testPercentageRoundingReclaimed(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::percentage(33), Constraint::percentage(33), Constraint::percentage(33)]
        );

        $this->assertCount(3, $rects);
        $total = $rects[0]->width + $rects[1]->width + $rects[2]->width;
        $this->assertSame(100, $total, 'Three percentage(33) in width 100 must sum to exactly 100 after rounding reclaim');
    }

    /**
     * Ratio(1,3)x3 @ 100 loses 1px to floor() rounding (each is 33).
     * Step 3 fix must reclaim it so sum === 100.
     */
    public function testRatioRoundingReclaimed(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::ratio(1, 3), Constraint::ratio(1, 3), Constraint::ratio(1, 3)]
        );

        $this->assertCount(3, $rects);
        $total = $rects[0]->width + $rects[1]->width + $rects[2]->width;
        $this->assertSame(100, $total, 'Three ratio(1,3) in width 100 must sum to exactly 100 after rounding reclaim');
    }

    // ── applyMaxClamp div-by-zero guard (all-Fill-0 recipients) ─────────────

    /**
     * Max reclaim onto all-zero-weight Fill recipients used to divide by zero
     * (weight-sum 0). The guard falls back to EQUAL shares.
     *
     * [max(20), fill(0), fill(0)] @ 90: Max greedily grabs the slack (90) then
     * clamps to 20, reclaiming 70. Both recipients are Fill(0) → 70 splits
     * equally into 35 + 35, and the sum invariant still holds.
     */
    public function testMaxWithAllZeroWeightFillsDistributesEqualShares(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 90, 24),
            Direction::Horizontal,
            [Constraint::max(20), Constraint::fill(0), Constraint::fill(0)]
        );

        $this->assertCount(3, $rects);
        $this->assertSame(20, $rects[0]->width); // clamped to its Max
        $this->assertSame(35, $rects[1]->width); // equal share of reclaimed
        $this->assertSame(35, $rects[2]->width); // equal share of reclaimed
        $this->assertSame(90, $rects[0]->width + $rects[1]->width + $rects[2]->width);
    }

    // ── Pure Ratio (the value the pre-re-arm CassowarySolver simplex returned 0 for) ─

    /**
     * Ratio distributes correctly through GreedySolver. The CassowarySolver
     * simplex was re-armed (2026-12) with a real two-phase solver; its own
     * Ratio pins live in CassowarySolverTest.
     */
    public function testPureRatioDistributesCorrectly(): void
    {
        $rects = (GreedySolver::new())->solve(
            new Region(0, 0, 100, 24),
            Direction::Horizontal,
            [Constraint::ratio(1, 2), Constraint::ratio(1, 2)]
        );

        $this->assertCount(2, $rects);
        $this->assertSame(50, $rects[0]->width);
        $this->assertSame(50, $rects[1]->width);
        $this->assertSame(100, $rects[0]->width + $rects[1]->width);
    }

    // ── Randomized sum-invariant sweep ───────────────────────────────────────

    /**
     * For a large sweep of random constraint mixes that each include at least
     * one positive-weight Fill (so all slack is absorbed) and keep reserved
     * space small (so there is never overflow), the produced sizes must tile
     * the region exactly — their widths sum to the region width.
     */
    public function testRandomizedSumInvariant(): void
    {
        mt_srand(20260710);
        $iterations = 250;

        for ($iter = 0; $iter < $iterations; $iter++) {
            $total = mt_rand(40, 240);
            $constraints = [];

            // 0-4 small "reserved" constraints — bounded so reserved < total.
            $reservedCount = mt_rand(0, 4);
            for ($k = 0; $k < $reservedCount; $k++) {
                $constraints[] = match (mt_rand(0, 3)) {
                    0 => Constraint::length(mt_rand(0, 6)),
                    1 => Constraint::min(mt_rand(0, 6)),
                    2 => Constraint::percentage(mt_rand(0, 10)),
                    default => Constraint::ratio(1, mt_rand(8, 16)),
                };
            }
            // Always at least one positive-weight Fill to absorb the remainder.
            $fillCount = mt_rand(1, 3);
            for ($k = 0; $k < $fillCount; $k++) {
                $constraints[] = Constraint::fill(mt_rand(1, 4));
            }

            $rects = (GreedySolver::new())->solve(
                new Region(0, 0, $total, 24),
                Direction::Horizontal,
                $constraints
            );

            $sum = array_sum(array_map(static fn($r) => $r->width, $rects));
            $this->assertCount(count($constraints), $rects, "iter {$iter}");
            $this->assertSame(
                $total,
                $sum,
                "Widths must sum to total ({$total}) on iteration {$iter} with "
                . count($constraints) . ' constraints'
            );
        }
    }

    // ── Zero / degenerate region ─────────────────────────────────────────────

    /**
     * A zero-sized region is degenerate but legal (0 is non-negative): every
     * sub-rect collapses to width 0 and nothing throws.
     */
    public function testZeroWidthRegionProducesZeroSizedRects(): void
    {
        $rects = (GreedySolver::new())->solve(
            Region::fromSize(0, 0),
            Direction::Horizontal,
            [Constraint::fill(1), Constraint::length(5), Constraint::percentage(50)]
        );

        $this->assertCount(3, $rects);
        foreach ($rects as $r) {
            $this->assertSame(0, $r->width);
            $this->assertSame(0, $r->x);
        }
    }

    /**
     * Verifies the tiling/sum invariant: for any layout that fits (no overflow,
     * no min-shortage), the sum of all constraint widths equals the region width.
     * Excludes overflow truncation and min-shortage cases by design.
     *
     * @dataProvider greedyTilingProvider
     */
    public function testGreedyOutputTilesRegionExactly(Region $region, array $constraints, Direction $dir): void
    {
        $rects = (GreedySolver::new())->solve($region, $dir, $constraints);
        $this->assertNotEmpty($rects, 'Non-empty constraint list must produce at least one rect');

        $axis = $dir === Direction::Horizontal ? 'width' : 'height';
        $total = array_sum(array_map(fn($r) => $r->$axis, $rects));
        $this->assertSame(
            $dir === Direction::Horizontal ? $region->width : $region->height,
            $total,
            "Sum of {$axis}s must equal region {$axis} for " . self::describeConstraints($constraints)
        );
    }

    /** @return array<string, array{Region, Constraint[], Direction}> */
    public static function greedyTilingProvider(): array
    {
        return [
            'pure-length fitting exactly' => [
                new Region(0, 0, 100, 24),
                [Constraint::length(20), Constraint::length(30), Constraint::length(25), Constraint::length(25)],
                Direction::Horizontal,
            ],
            'pure-fill equal-weight' => [
                new Region(0, 0, 90, 24),
                [Constraint::fill(), Constraint::fill(), Constraint::fill()],
                Direction::Horizontal,
            ],
            'percentage-only no rounding gap' => [
                new Region(0, 0, 100, 24),
                [Constraint::percentage(25), Constraint::percentage(25), Constraint::percentage(25), Constraint::percentage(25)],
                Direction::Horizontal,
            ],
            'percentage-only rounding reclaim (Step 3)' => [
                new Region(0, 0, 100, 24),
                [Constraint::percentage(33), Constraint::percentage(33), Constraint::percentage(33)],
                Direction::Horizontal,
            ],
            'ratio-only' => [
                new Region(0, 0, 90, 24),
                [Constraint::ratio(1, 3), Constraint::ratio(2, 3)],
                Direction::Horizontal,
            ],
            'length plus fill' => [
                new Region(0, 0, 100, 24),
                [Constraint::length(20), Constraint::fill(1)],
                Direction::Horizontal,
            ],
            'length plus fill vertical' => [
                new Region(0, 0, 80, 50),
                [Constraint::length(10), Constraint::fill(1)],
                Direction::Vertical,
            ],
            'mixed length/min/fill' => [
                new Region(0, 0, 100, 24),
                [Constraint::length(20), Constraint::min(10), Constraint::fill(1)],
                Direction::Horizontal,
            ],
        ];
    }

    /**
     * Helper to describe constraint list for readable test failure messages.
     *
     * @param Constraint[] $constraints
     */
    private static function describeConstraints(array $constraints): string
    {
        $names = array_map(fn($c) => $c::class, $constraints);
        return '[' . implode(', ', $names) . ']';
    }
}
