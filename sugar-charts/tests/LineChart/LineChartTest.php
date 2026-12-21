<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\LineChart;

use SugarCraft\Charts\Canvas\Canvas;
use SugarCraft\Charts\Canvas\Graph;
use SugarCraft\Charts\Chart\Position;
use SugarCraft\Charts\LineChart\LineChart;
use PHPUnit\Framework\TestCase;

final class LineChartTest extends TestCase
{
    public function testZeroSizeIsEmpty(): void
    {
        $this->assertSame('', LineChart::new([1, 2, 3], 0, 0)->view());
    }

    public function testSinglePointPlotted(): void
    {
        $out = LineChart::new([5], 5, 3)->view();
        // A single sample plots at column 0.
        $rows = explode("\n", $out);
        $this->assertSame('*', substr($rows[count($rows) - 1], 0, 1));
    }

    public function testMonotonicSeriesRisesFromBottomLeft(): void
    {
        $out = LineChart::new([1, 2, 3, 4, 5, 6, 7, 8], 8, 4)->view();
        $rows = explode("\n", $out);
        $this->assertCount(4, $rows);
        // First column is the minimum (bottom row), last column is the max
        // (top row). With ASCII renderer, '*' should appear at (0, last)
        // and (width-1, 0).
        $this->assertSame('*', substr($rows[3], 0, 1));
        $top = $rows[0];
        $this->assertNotFalse(strpos($top, '*'));
    }

    public function testCustomPointRune(): void
    {
        $out = LineChart::new([1, 2], 4, 2)->withPoint('o')->view();
        $this->assertStringContainsString('o', $out);
        $this->assertStringNotContainsString('*', $out);
    }

    public function testNegativeSizeRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LineChart::new([], -1, 5);
    }

    public function testFlatSeriesRendersHorizontalLine(): void
    {
        // Width=7 with 4 evenly-spaced points → cols 0, 2, 4, 6.
        // The intermediate cells (1, 3, 5) get '-' connectors.
        $out  = LineChart::new([3, 3, 3, 3], 7, 2)->view();
        $rows = explode("\n", $out);
        $this->assertSame('*-*-*-*', rtrim($rows[1]));
    }

    public function testWithAxesEmitsAxisRunes(): void
    {
        $out = LineChart::new([1, 5, 3, 7, 4], 20, 8)
            ->withAxes()
            ->withYLabels(['10', '5', '0'])
            ->withXLabels(['t0', 't4'])
            ->view();
        $this->assertStringContainsString('└', $out);
        $this->assertStringContainsString('─', $out);
        $this->assertStringContainsString('│', $out);
        $this->assertStringContainsString('10', $out);
    }

    public function testWithLineStyleSwapsAxisCorners(): void
    {
        $base = LineChart::new([1, 5, 3, 7, 4], 20, 8)
            ->withAxes()
            ->withYLabels(['10', '5', '0'])
            ->withXLabels(['t0', 't4']);

        // Setter stores the runeset and stays immutable (no get-prefix
        // accessor; the public readonly prop is the contract).
        $rounded = $base->withLineStyle(Graph::LINE_ROUNDED);
        $this->assertSame(Graph::LINE_ROUNDED, $rounded->lineStyle);
        $this->assertNull($base->lineStyle);

        // Default (LINE_THIN) is untouched: sharp corner, no arcs.
        $defaultOut = $base->view();
        $this->assertStringContainsString('└', $defaultOut);
        $this->assertStringNotContainsString('╰', $defaultOut);

        // Opted-in: arc at the axes intersection, thin runs elsewhere.
        $out = $rounded->view();
        $this->assertStringContainsString('╰', $out);
        $this->assertStringNotContainsString('└', $out);
        $this->assertStringContainsString('─', $out);
        $this->assertStringContainsString('│', $out);

        // The arc sits at the axis corner: the axis row opens with the
        // label gutter, then the corner glyph directly abutting the
        // X-axis run to the canvas edge (no stray cells).
        $this->assertMatchesRegularExpression('/^ *╰─+$/um', $out);
        $this->assertMatchesRegularExpression('/^ *└─+$/um', $defaultOut);
    }

    public function testWithDatasetRendersMultipleSeries(): void
    {
        $out = LineChart::new([1, 5, 3, 7, 4], 20, 6)
            ->withDataset('compare', [4, 2, 6, 1, 8])
            ->withDatasetPoint('compare', 'o')
            ->view();
        // Both default '*' and dataset 'o' appear somewhere in output.
        $this->assertStringContainsString('*', $out);
        $this->assertStringContainsString('o', $out);
    }

    public function testWithYRangeShorthand(): void
    {
        $chart = LineChart::new([5, 5, 5])->withYRange(0.0, 10.0);
        $this->assertSame(0.0, $chart->min);
        $this->assertSame(10.0, $chart->max);
    }

    public function testWithXRangeStoresBothEnds(): void
    {
        $chart = LineChart::new([1, 2, 3])->withXRange(0.0, 4.0);
        $this->assertSame(0.0, $chart->xMin);
        $this->assertSame(4.0, $chart->xMax);
    }

    public function testWithXYRangeAggregate(): void
    {
        $chart = LineChart::new([1, 2, 3])->withXYRange(0.0, 5.0, -1.0, 9.0);
        $this->assertSame(0.0,  $chart->xMin);
        $this->assertSame(5.0,  $chart->xMax);
        $this->assertSame(-1.0, $chart->min);
        $this->assertSame(9.0,  $chart->max);
    }

    public function testAutoAdjustRangeResetsAllRangeFields(): void
    {
        $chart = LineChart::new([1, 2, 3])
            ->withYRange(0.0, 10.0)
            ->withXRange(0.0, 4.0)
            ->autoAdjustRange();
        $this->assertNull($chart->min);
        $this->assertNull($chart->max);
        $this->assertNull($chart->xMin);
        $this->assertNull($chart->xMax);
    }

    public function testYLabelFormatterRendersTicks(): void
    {
        $chart = LineChart::new([0, 10, 5], 30, 8)
            ->withAxes()
            ->withYLabelFormatter(static fn (float $v) => number_format($v, 1), 3)
            ->withYRange(0.0, 10.0);
        $out = $chart->view();
        $this->assertStringContainsString('10.0', $out);
        $this->assertStringContainsString('0.0',  $out);
    }

    public function testXLabelFormatterRendersTicks(): void
    {
        $chart = LineChart::new([1, 2, 3, 4], 30, 8)
            ->withAxes()
            ->withXLabelFormatter(static fn (float $v) => 't' . (int) $v, 2)
            ->withXRange(0.0, 4.0);
        $out = $chart->view();
        $this->assertStringContainsString('t0', $out);
        $this->assertStringContainsString('t4', $out);
    }

    // ─── Legend Tests ──────────────────────────────────────────────────

    public function testWithLegendEnablesLegend(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true);
        $out = $chart->view();
        // Legend should contain the dataset label
        $this->assertStringContainsString('Series A', $out);
    }

    public function testWithLegendFalseDisablesLegend(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Should Not Appear', [3, 2, 1])
            ->withLegend(false);
        $out = $chart->view();
        // Legend should not appear when disabled
        $this->assertStringNotContainsString('Should Not Appear', $out);
    }

    public function testWithDatasetAutoAddsLegendItems(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withDataset('Series B', [1, 2, 3])
            ->withLegend(true);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
        $this->assertStringContainsString('Series B', $out);
    }

    public function testWithLegendPositionBottom(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withLegendPosition(Position::Bottom);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
    }

    public function testWithLegendPositionRight(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withLegendPosition(Position::Right);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
    }

    public function testWithLegendPositionTop(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withLegendPosition(Position::Top);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
    }

    public function testWithLegendPositionLeft(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withLegendPosition(Position::Left);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
    }

    public function testLegendShortFormAlias(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->legend(true)
            ->legendPos(Position::Bottom);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
    }

    public function testMultipleDatasetsWithCyclingColors(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withDataset('Series B', [1, 2, 3])
            ->withDataset('Series C', [2, 3, 1])
            ->withLegend(true);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
        $this->assertStringContainsString('Series B', $out);
        $this->assertStringContainsString('Series C', $out);
    }

    public function testFullLegendExampleFromDocumentation(): void
    {
        $dataA = [1, 3, 2, 4, 3, 5];
        $dataB = [5, 2, 4, 1, 3, 2];
        $chart = LineChart::new()
            ->withDataset('Series A', $dataA)
            ->withDataset('Series B', $dataB)
            ->withLegend(true)
            ->withLegendPosition(Position::Right);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
        $this->assertStringContainsString('Series B', $out);
    }

    public function testWithSizePreservesLegend(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withSize(30, 8);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
    }

    public function testWithAxesPreservesLegend(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 8)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withAxes(true);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
        $this->assertStringContainsString('└', $out);
    }

    public function testWithTitleAndLegend(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withLegend(true)
            ->withTitle('My Chart');
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
        $this->assertStringContainsString('My Chart', $out);
    }

    public function testFluentChainingWithLegend(): void
    {
        // CH-03: composed extras clip to the declared width; the two-series
        // top legend needs a 26-cell canvas to show both labels.
        $chart = LineChart::new([1, 2, 3], 26, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withDataset('Series B', [1, 2, 3])
            ->legend(true)
            ->legendPos(Position::Top)
            ->axes(true);
        $out = $chart->view();
        $this->assertStringContainsString('Series A', $out);
        $this->assertStringContainsString('Series B', $out);
    }

    // ─── push() Streaming Tests ───────────────────────────────────────────

    public function testPushAppendsValue(): void
    {
        $chart = LineChart::new([1, 2], 5, 4)->push(3.0);
        $this->assertSame([1, 2, 3.0], $chart->data);
    }

    public function testPushSlidesWindowWhenFull(): void
    {
        // Width=3, so window holds exactly 3 points.
        $chart = LineChart::new([1, 2], 3, 4)->push(3.0)->push(4.0);
        // Oldest point (1) should have been evicted.
        $this->assertSame([2, 3.0, 4.0], $chart->data);
    }

    public function testPushWindowOfOne(): void
    {
        $chart = LineChart::new([], 1, 4)->push(5.0)->push(6.0);
        // Only the newest value is kept.
        $this->assertSame([6.0], $chart->data);
    }

    // ─── withFill() Tests ───────────────────────────────────────────────

    public function testWithFillRendersAreaBelowCurve(): void
    {
        // When fill is on, the output should have more rune cells filled
        // vertically below each point compared to no-fill.
        $filled   = LineChart::new([1, 5, 2], 10, 5)->withFill(true)->view();
        $unfilled = LineChart::new([1, 5, 2], 10, 5)->withFill(false)->view();
        // Count non-space cells (filled output has more "filled" characters).
        $filledRunes   = preg_replace('/\s+/', '', $filled);
        $unfilledRunes = preg_replace('/\s+/', '', $unfilled);
        $this->assertGreaterThan(mb_strlen($unfilledRunes), mb_strlen($filledRunes));
    }

    public function testFillFalseRendersLineOnly(): void
    {
        $chart = LineChart::new([1, 2, 3], 10, 4)->withFill(false);
        $out = $chart->view();
        // Just verify it doesn't throw and produces output.
        $this->assertNotEmpty($out);
        $this->assertSame(false, $chart->fill);
    }

    public function testFillShortAlias(): void
    {
        $chart = LineChart::new([1, 2, 3], 10, 4)->fill(true);
        $this->assertSame(true, $chart->fill);
    }

    // ─── legendItems() Regression Test ──────────────────────────────────
    // Verifies that LineChart::legendItems() does NOT call Chart::copy()
    // which would fatal with ArgumentCountError (LineChart needs data/min/max/point).

    public function testLegendItemsAliasDoesNotFatalAndSetsItems(): void
    {
        $chart = LineChart::new([1, 2, 3], 20, 6)->legendItems([['label' => 'a', 'color' => 'red']]);

        // Assert it returns a LineChart (not a parent Chart from copy())
        $this->assertInstanceOf(LineChart::class, $chart);

        // Assert that withLegend()->view() renders without throwing
        $out = $chart->withLegend(true)->view();
        $this->assertNotEmpty($out);

        // Assert that legend label 'a' appears in output
        $this->assertStringContainsString('a', $out);
    }

    // ─── withUnicodeConnectors() Tests ─────────────────────────────────

    public function testUnicodeConnectorsMatchAsciiLayoutOnEveryBranch(): void
    {
        // Horizontal runs (dy=0) and both diagonal slopes in one fixture; the
        // Unicode view must be the ASCII view with connector runes swapped and
        // NOTHING else — same cells, same geometry, same data points. (The
        // same-column vertical branch went LIVE behind the `x2 < x1` guard in
        // v4-C2, but the public path never presents equal-x (recon census:
        // 35,990 adjacent pairs, 0 collisions) — pinned directly by the
        // reflection tests below.)
        $fixtures = [
            LineChart::new([1, 5, 5, 1], 7, 4), // diagonals + horizontal
            LineChart::new([3, 3, 3, 3], 7, 2), // pure horizontal run
        ];
        foreach ($fixtures as $chart) {
            $ascii = $chart->view();
            $uni   = $chart->withUnicodeConnectors()->view();
            $this->assertSame(
                strtr($ascii, ['|' => '│', '-' => '─', '/' => '╱', '\\' => '╲']),
                $uni,
                'Unicode mode must swap connector runes only, never cells or geometry',
            );
        }
    }

    public function testUnicodeConnectorsExactRows(): void
    {
        // Byte-pinned snapshot of the diagonal/horizontal chart.
        $rows = explode("\n", LineChart::new([1, 5, 5, 1], 7, 4)->withUnicodeConnectors()->view());
        $this->assertSame('  *─*', rtrim($rows[0], ' '));
        $this->assertSame(' ╱   ╲', rtrim($rows[2], ' '));
        // Byte-pinned snapshot of the flat chart (horizontal run only).
        $flat = explode("\n", LineChart::new([3, 3, 3, 3], 7, 2)->withUnicodeConnectors()->view());
        $this->assertSame('*─*─*─*', rtrim($flat[1], ' '));
    }

    public function testUnicodeConnectorsDefaultOffAndImmutable(): void
    {
        $chart = LineChart::new([1, 5, 5, 1], 7, 4);
        $this->assertFalse($chart->unicodeConnectors, 'flag must default OFF (GR-7)');

        $with = $chart->withUnicodeConnectors();
        $this->assertNotSame($chart, $with, 'wither must return a new instance');
        $this->assertTrue($with->unicodeConnectors);

        // Explicit false === default: the ASCII path never moved.
        $this->assertSame($chart->view(), $chart->withUnicodeConnectors(false)->view());
        $this->assertStringContainsString('\\', $chart->view(), 'default path stays ASCII');
        $this->assertStringNotContainsString('\\', $with->view());
        $this->assertStringContainsString('╲', $with->view());
    }

    // ─── drawConnector() vertical branch — reflection-pinned (v4-C2) ───

    public function testDrawConnectorVerticalPaintsAsciiColumnBothDirections(): void
    {
        // [v4-C2] The guard reorder (`x2 <= x1` → `x2 < x1`) makes the
        // documented same-column branch live; the public path still never
        // presents equal-x, so reach it directly (house precedent: B5 /
        // BufferHelperTest reflection reach-ins).
        $draw = new \ReflectionMethod(LineChart::class, 'drawConnector');
        $draw->setAccessible(true);

        $down = new Canvas(3, 7);
        $draw->invoke(null, $down, 1, 1, 1, 5, false); // y1 < y2
        $this->assertSame(
            [' ', ' ', '|', '|', '|', ' ', ' '],
            self::columnRunes($down, 1),
            'ASCII vertical must paint | strictly between the endpoint rows',
        );

        $up = new Canvas(3, 7);
        $draw->invoke(null, $up, 1, 5, 1, 1, false); // y1 > y2
        $this->assertSame(
            self::columnRunes($down, 1),
            self::columnRunes($up, 1),
            'step direction must not shift the painted cells',
        );
    }

    public function testDrawConnectorVerticalPaintsUnicodeColumnBothDirections(): void
    {
        // Unicode arm: same cells, '│' rune (Waveline::connectorRune sibling
        // mapping). Both step directions, mirroring the ASCII pin above.
        $draw = new \ReflectionMethod(LineChart::class, 'drawConnector');
        $draw->setAccessible(true);

        $down = new Canvas(3, 7);
        $draw->invoke(null, $down, 1, 1, 1, 5, true); // y1 < y2
        $this->assertSame(
            [' ', ' ', '│', '│', '│', ' ', ' '],
            self::columnRunes($down, 1),
            'Unicode vertical must paint │ strictly between the endpoint rows',
        );

        $up = new Canvas(3, 7);
        $draw->invoke(null, $up, 1, 5, 1, 1, true); // y1 > y2
        $this->assertSame(
            self::columnRunes($down, 1),
            self::columnRunes($up, 1),
            'step direction must not shift the painted cells',
        );
    }

    /**
     * Read column $x of a canvas top-to-bottom as a rune list — canonical
     * cell order regardless of paint/step direction.
     *
     * @return list<string>
     */
    private static function columnRunes(Canvas $canvas, int $x): array
    {
        $runes = [];
        for ($y = 0; $y < $canvas->height; $y++) {
            $runes[] = $canvas->cell($x, $y)->rune;
        }
        return $runes;
    }

    /**
     * Audit F4: re-calling withDataset() with an existing label used to
     * append a second legend entry (duplicate label) and shift the color
     * cycle. Replace semantics now: values swap, the legend slot keeps
     * its original color and position, only NEW labels consume a cycle.
     */
    public function testWithDatasetReplaceKeepsLegendSlot(): void
    {
        $chart = LineChart::new([], 20, 5)
            ->withDataset('Series A', [3, 2, 1])
            ->withDataset('Series B', [1, 2, 3])
            ->withDataset('Series A', [9, 8, 7]);

        self::assertSame(['Series A', 'Series B'], array_keys($chart->datasets));
        self::assertSame([9, 8, 7], $chart->datasets['Series A']);

        $legend = (new \ReflectionProperty(\SugarCraft\Charts\Chart\Chart::class, 'legendItems'));
        $legend->setAccessible(true);
        /** @var list<array{label: string, color: string}> $items */
        $items = $legend->getValue($chart);
        self::assertSame(['Series A', 'Series B'], array_column($items, 'label'));
        // lib-reviews-1103 M13: color-blind-safe palette reorder — the
        // cycle now leads blue/orange where it led red/green.
        self::assertSame(['blue', 'orange'], array_column($items, 'color'));
    }

    public function testWithDatasetAppendStillWalksColorCycle(): void
    {
        $chart = LineChart::new([], 20, 5)
            ->withDataset('Series A', [1])
            ->withDataset('Series A', [2])   // replace, no cycle cost
            ->withDataset('Series B', [3]);

        $legend = (new \ReflectionProperty(\SugarCraft\Charts\Chart\Chart::class, 'legendItems'));
        $legend->setAccessible(true);
        $items = $legend->getValue($chart);
        // lib-reviews-1103 M13: lead pair flipped from red/green to
        // blue/orange (deutan-safe).
        self::assertSame(['blue', 'orange'], array_column($items, 'color'));
    }

    // ─── sugar-charts-020 (SC-MM07): withLineStyle door ─────────────────────

    public function testLineStyleDoorRejectsPartialPresetAtTheSetter(): void
    {
        // A partial runeset used to surface mid-paint as an undefined-key
        // warning + TypeError inside Graph::drawXYAxis(). The door must
        // refuse it at ingestion instead: the fail() below only runs if
        // withLineStyle() returns, i.e. if a crash path to render remained.
        $chart = LineChart::new([1, 5, 3, 7, 4], 20, 8)->withAxes();
        try {
            $chart->withLineStyle(['h' => '—']);
            $this->fail('a partial lineStyle preset must be refused at the setter, not mid-render');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Graph::LINE_*', $e->getMessage());
            $this->assertStringContainsString('11', $e->getMessage());
        }
        // The rejected instance is untouched: the original still renders.
        $this->assertNull($chart->lineStyle);
        $this->assertStringContainsString('└', $chart->view());
    }

    public function testLineStyleDoorRejectsListShapeAndForeignKeys(): void
    {
        // The positional list shape the method once documented.
        try {
            LineChart::new([1, 2], 5, 3)->withLineStyle(['─', '│', '┌', '┐', '└', '┘']);
            $this->fail('a positional lineStyle list must be refused at the setter');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('keyed by rune name', $e->getMessage());
        }
        // Extra keys are as broken as missing ones: the preset shape is 11.
        $this->expectException(\InvalidArgumentException::class);
        LineChart::new([1, 2], 5, 3)->withLineStyle(array_merge(Graph::LINE_THIN, ['zz' => 'x']));
    }

    public function testLineStyleDoorGuardsEveryRuneThroughRuneCell(): void
    {
        // Full shape, but one rune occupies two display cells — refused by
        // the same Rune::cell door every other glyph ingress uses.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/exactly one cell/');
        LineChart::new([1, 2], 5, 3)->withLineStyle(array_merge(Graph::LINE_THIN, ['h' => 'ab']));
    }

    public function testLineStyleAliasSharesTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        LineChart::new([1, 2], 5, 3)->lineStyle(['h' => '—']);
    }
}
