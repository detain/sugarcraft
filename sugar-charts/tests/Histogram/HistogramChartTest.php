<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Histogram;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Histogram\HistogramChart;

/**
 * Behaviour pins for the histogram family member: the binning contract
 * (explicit normalisation, closed final bin, clamping, deterministic auto
 * rule) and the painted shape. Behavioural asserts only — no goldens, so
 * the frozen digest family is untouched.
 */
final class HistogramChartTest extends TestCase
{
    public function testEmptyInputCountsNothingAndPaintsNothing(): void
    {
        $chart = HistogramChart::new([]);
        $this->assertSame([], $chart->counts());
        $this->assertSame([], $chart->ranges());
        $this->assertSame('', $chart->view());
    }

    public function testExplicitEdgesBinSamplesWithAClosedFinalBin(): void
    {
        $chart = HistogramChart::new([0, 5, 10])->withBinEdges([0, 5, 10]);
        // Edges [0,5,10] give TWO bins: [0,5) and the closed [5,10]. Interior
        // edge 5 rides the second bin (half-open left-correct); final edge 10
        // is owned by the closed last bin. Load-bearing legs of binOf().
        $this->assertSame([1, 2], $chart->counts());
        $this->assertSame([[0.0, 5.0], [5.0, 10.0]], $chart->ranges());
    }

    public function testSloppyEdgesAreNormalisedAndOutOfRangeSamplesClamp(): void
    {
        $chart = HistogramChart::new([20, -5, 1, 2])
            ->withBinEdges([5, 0, 5, 10]); // dedupe + sort -> [0,5,10]
        $this->assertSame([3, 1], $chart->counts());
        $chart2 = $chart->withSamples([20, 20, -5]);
        $this->assertSame([1, 2], $chart2->counts(), 'low clamps to bin 0, high to the last bin');
    }

    public function testAutoBinningFollowsTheDeterministicSqrtRule(): void
    {
        $samples = range(0, 9); // n=10 -> ceil(sqrt(10)) = 4 bins
        $chart = HistogramChart::new($samples);
        $this->assertCount(4, $chart->counts());
        $this->assertSame(10, array_sum($chart->counts()), 'counts always total the samples');
        $this->assertSame(9.0, $chart->ranges()[3][1], 'final edge is pinned exactly at max');
        $this->assertSame(
            [3, 2, 2, 3],
            $chart->counts(),
            'floor step 2.25 puts 0..2 in bin 0, 3..4 in bin 1, 5..6 in bin 2, 7..9 in the closed last bin',
        );
    }

    public function testFlatSamplesCollapseToASingleBin(): void
    {
        $chart = HistogramChart::new([3, 3, 3]);
        $this->assertSame([3], $chart->counts());
        $this->assertSame([[3.0, 3.0]], $chart->ranges());
    }

    public function testAnExplicitBinCountOverridesTheAutoRule(): void
    {
        $chart = HistogramChart::new(range(1, 6))->withBinCount(3);
        $this->assertSame([2, 2, 2], $chart->counts());
    }

    public function testThePaintScalesTheTallestBinToTheChartHeight(): void
    {
        $chart = HistogramChart::new([1, 1, 1, 2, 2])->withBinEdges([0, 2, 4]);
        $lines = explode("\n", $chart->view());
        $this->assertCount(10, $lines, 'default height rows');
        $this->assertSame('█ ', $lines[0], 'only the 3-sample bin reaches the top row');
        $this->assertSame('█ ', $lines[3], 'six rows tall for the 3-sample bin');
        $this->assertSame('██', $lines[6]);
        $this->assertSame('██', $lines[9], 'the two-sample bin keeps the bottom rows');
    }

    public function testTheTitleRidesAboveTheBarsAndEmptyInputStillCollapsesToTheTitle(): void
    {
        $chart = HistogramChart::new([1, 2, 3])->withTitle('scores');
        $lines = explode("\n", $chart->view());
        $this->assertSame('scores', $lines[0]);
        $this->assertSame('scores', $chart->withSamples([])->view());
    }

    public function testNonFiniteSamplesAreRefusedAtTheIngestionDoor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HistogramChart::new([1.0, NAN]);
    }

    public function testNonFiniteEdgesAreRefusedAtTheIngestionDoor(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HistogramChart::new([1, 2])->withBinEdges([0.0, INF]);
    }

    public function testNegativeDimensionsThrow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        HistogramChart::new([1])->withSize(-1, 5);
    }

    public function testWithSettersAreImmutable(): void
    {
        $chart = HistogramChart::new([1, 2, 3]);
        $this->assertNotSame($chart, $chart->withBinCount(2));
        $this->assertNotSame($chart, $chart->withTitle('t'));
        $this->assertNotSame($chart, $chart->withSize(10, 4));
        $this->assertSame([1, 2], $chart->withSamples([5, 6, 7])->counts());
        $this->assertSame([1, 2], $chart->counts(), 'the original is untouched');
    }
}
