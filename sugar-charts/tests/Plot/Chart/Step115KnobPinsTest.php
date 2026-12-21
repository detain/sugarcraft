<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\Area;
use SugarCraft\Charts\Plot\Chart\AreaPoint;
use SugarCraft\Charts\Plot\Chart\Bubble;
use SugarCraft\Charts\Plot\Chart\BubblePoint;
use SugarCraft\Charts\Plot\Chart\Candlestick;
use SugarCraft\Charts\Plot\Chart\CandlestickChart;
use SugarCraft\Charts\Plot\Chart\Donut;
use SugarCraft\Charts\Plot\Chart\DotMatrix;
use SugarCraft\Charts\Plot\Chart\FunnelChart;
use SugarCraft\Charts\Plot\Chart\Gauge;
use SugarCraft\Charts\Plot\Chart\GaugeChart;
use SugarCraft\Charts\Plot\Chart\Heatmap;
use SugarCraft\Charts\Plot\Chart\HeatMapChart;
use SugarCraft\Charts\Plot\Chart\OHLC;
use SugarCraft\Charts\Plot\Chart\Progress;
use SugarCraft\Charts\Plot\Chart\ProgressRing;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * SC-DD02 behavior pins for the knobs this step made live.
 *
 * The seat acceptance asks for a pin per knob that became observable; this
 * file carries the ones whose chart has no dedicated test of its own, so the
 * wiring cannot silently rot back to write-only. Colour pins go through the
 * constructors on purpose: CandlestickChart's colour withers rebuild with
 * `new self(...)` and drop the accumulated candles (the same state-drop hazard
 * the spark family carries), so a wither-built chart would render an empty
 * frame and pin nothing.
 */
final class Step115KnobPinsTest extends TestCase
{
    private static function strip(string $s): string
    {
        return (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);
    }

    private static function fg(string $hex): string
    {
        return Color::hex($hex)->toFg(ColorMode::profile());
    }

    private static function bg(string $hex): string
    {
        return Color::hex($hex)->toBg(ColorMode::profile());
    }

    // ─── allocation knobs: setSize() must reach the paint pass ───

    public function testGaugeHeightStacksThePaintedBar(): void
    {
        $gauge = Gauge::new(0.5);

        $this->assertCount(1, explode("\n", $gauge->setSize(20, 1)->render()));
        $this->assertCount(4, explode("\n", $gauge->setSize(20, 4)->render()));
    }

    public function testProgressHeightStacksThePaintedSegments(): void
    {
        $progress = Progress::new(0.5);

        $this->assertCount(2, explode("\n", $progress->setSize(20, 2)->render()));
        $this->assertCount(5, explode("\n", $progress->setSize(20, 5)->render()));
    }

    public function testDotMatrixIsClippedToTheAllocation(): void
    {
        $matrix = DotMatrix::new('AB');

        $roomy = explode("\n", $matrix->setSize(60, 20)->render());
        $tight = explode("\n", $matrix->setSize(8, 2)->render());

        $this->assertGreaterThan(count($tight), count($roomy), 'the allocation is a ceiling, not a floor');
        $this->assertCount(2, $tight);
        foreach ($tight as $line) {
            $this->assertSame(8, Width::string($line), 'every painted row fills the allocated cells');
        }
    }

    public function testProgressRingRadiusFollowsTheAllocation(): void
    {
        $ring = ProgressRing::new(0.5);

        $roomy = $ring->setSize(60, 60)->render();
        $tight = $ring->setSize(12, 8)->render();

        $this->assertGreaterThan(strlen(self::strip($tight)), strlen(self::strip($roomy)));
        foreach (explode("\n", self::strip($tight)) as $line) {
            $this->assertLessThanOrEqual(12, Width::string($line), 'the ring stays inside its allocation');
        }
    }

    public function testHeatMapChartHeightTruncatesThePaintedRows(): void
    {
        $heat = new HeatMapChart([[1.0, 2.0], [3.0, 4.0], [5.0, 6.0], [7.0, 8.0]]);

        $natural = count(explode("\n", $heat->setSize(30, 20)->render()));
        $this->assertSame(3, count(explode("\n", $heat->setSize(30, 3)->render())), 'the allocation truncates the painted rows');
        $this->assertGreaterThan(3, $natural, 'a roomy allocation paints the full grid');
    }

    public function testFunnelChartHeightTruncatesStagesAndHorizontalTransposes(): void
    {
        $stages = [
            ['label' => 'leads', 'value' => 100.0],
            ['label' => 'quals', 'value' => 80.0],
            ['label' => 'props', 'value' => 60.0],
            ['label' => 'wins', 'value' => 40.0],
        ];
        $funnel = FunnelChart::new($stages);

        $this->assertCount(3, explode("\n", $funnel->setSize(40, 3)->render()), 'a short box truncates the stage stack');
        $this->assertGreaterThan(3, count(explode("\n", $funnel->setSize(40, 20)->render())));

        $across = $funnel->withHorizontal(true)->setSize(40, 20)->render();
        $this->assertStringContainsString('leads', $across, 'the horizontal arm paints the stage labels');
        $this->assertNotSame(self::strip($funnel->setSize(40, 20)->render()), self::strip($across), 'the two arms draw different geometry');
    }

    // ─── colour knobs ───

    public function testAreaFillColorPaintsTheFillRun(): void
    {
        $points = [new AreaPoint(label: 'a', value: 10.0), new AreaPoint(label: 'b', value: 20.0)];

        $one = (new Area(color: null, fillColor: Color::hex('#FF0000')))->withDataPoints($points)->setSize(40, 12);
        $two = (new Area(color: null, fillColor: Color::hex('#00FF00')))->withDataPoints($points)->setSize(40, 12);

        $this->assertStringContainsString(self::fg('#FF0000'), $one->render(), 'fillColor reaches the paint pass');
        $this->assertStringNotContainsString(self::fg('#00FF00'), $one->render());
        $this->assertStringContainsString(self::fg('#00FF00'), $two->render());
        $this->assertSame(self::strip($one->render()), self::strip($two->render()), 'colour moves no cell');
    }

    public function testCandlestickWickAndBackgroundColorsPaint(): void
    {
        $chart = (new CandlestickChart(wickColor: Color::hex('#FF0000'), backgroundColor: Color::hex('#123456')))
            ->addCandle('d1', 10.0, 15.0, 8.0, 12.0, 42.0)
            ->addCandle('d2', 12.0, 18.0, 11.0, 16.0, 90.0)
            ->setSize(50, 14);

        $this->assertStringContainsString(self::fg('#FF0000'), $chart->render(), 'wickColor colours the wick cells');
        $this->assertStringContainsString(self::bg('#123456'), $chart->render(), 'backgroundColor paints the field');

        $plain = (new CandlestickChart())
            ->addCandle('d1', 10.0, 15.0, 8.0, 12.0, 42.0)
            ->addCandle('d2', 12.0, 18.0, 11.0, 16.0, 90.0)
            ->setSize(50, 14)
            ->render();
        $this->assertStringNotContainsString(self::bg('#123456'), $plain, 'an unset backgroundColor paints no field');
        $this->assertStringNotContainsString(self::fg('#FF0000'), $plain, 'an unset wickColor falls back to the body colour');
        $this->assertSame(self::strip($plain), self::strip($chart->render()), 'colour rides the geometry');
    }

    public function testOhlcAndDonutBackgroundColorsPaint(): void
    {
        $ohlc = (new OHLC(backgroundColor: Color::hex('#123456')))
            ->addPoint('09:30', 10.0, 15.0, 8.0, 12.0)
            ->setSize(50, 14);
        $this->assertStringContainsString(self::bg('#123456'), $ohlc->render());

        $donut = new Donut(
            [['label' => 'a', 'value' => 1.0, 'color' => null], ['label' => 'b', 'value' => 2.0, 'color' => null]],
            backgroundColor: Color::hex('#ABCDEF'),
        );
        $this->assertStringContainsString(self::bg('#ABCDEF'), $donut->render(), 'the donut field paints its background on the blank cells');
        $this->assertStringNotContainsString("\x1b", (new Donut([['label' => 'a', 'value' => 1.0, 'color' => null]]))->render(), 'null background draws none');
    }

    // ─── feature knobs ───

    public function testAreaValueAndLegendRowsPaint(): void
    {
        $area = Area::new()->addPoint('mon', 10.0)->addPoint('tue', 20.0)->setSize(40, 12);

        $this->assertGreaterThan(
            count(explode("\n", $area->render())),
            count(explode("\n", $area->withShowValues(true)->render())),
            'showValues adds its numeric row',
        );
        $this->assertGreaterThan(
            count(explode("\n", $area->render())),
            count(explode("\n", $area->withShowLegend(true)->render())),
            'showLegend adds its key row',
        );
        $this->assertStringContainsString('█', $area->withShowLegend(true)->render());
    }

    public function testBubbleSizeGateAndLegendPaint(): void
    {
        $bubble = Bubble::new()
            ->withPoint(new BubblePoint(label: 'a', x: 10.0, y: 20.0, size: 9.0, category: 'alpha'))
            ->withPoint(new BubblePoint(label: 'b', x: 60.0, y: 70.0, size: 1.0, category: 'beta'))
            ->setSize(40, 12);

        $this->assertNotSame(
            self::strip($bubble->render()),
            self::strip($bubble->withShowSizes(false)->render()),
            'showSizes gates the size-scaled glyphs',
        );
        $this->assertStringContainsString('alpha', $bubble->withShowLegend(true)->render(), 'the legend keys the categories');
        $this->assertStringNotContainsString('alpha', $bubble->render(), 'the key is off by default');
    }

    public function testCandlestickVolumeLadderPaints(): void
    {
        $chart = (new CandlestickChart())
            ->addCandle('d1', 10.0, 15.0, 8.0, 12.0, 42.0)
            ->addCandle('d2', 12.0, 18.0, 11.0, 16.0, 90.0)
            ->setSize(50, 14);

        $this->assertCount(
            count(explode("\n", $chart->render())) + 1,
            explode("\n", $chart->withShowVolume(true)->render()),
            'showVolume paints one ladder row',
        );
    }

    public function testCandleCarriesVolumeThroughItsWither(): void
    {
        $candle = new Candlestick('d1', 10.0, 15.0, 8.0, 12.0);
        $this->assertNull($candle->volume);
        $this->assertSame(42.0, $candle->withVolume(42.0)->volume);
    }

    public function testGaugeChartValueAndLabelCaptionsPaint(): void
    {
        $withValue = new GaugeChart(value: 42.0, showValue: true);
        $this->assertStringContainsString('42', $withValue->render());
        $this->assertStringNotContainsString('42', (new GaugeChart(value: 42.0, showValue: false))->render(), 'showValue off blanks the caption');

        $labelled = new GaugeChart(value: 42.0, label: 'CPU', showLabel: true);
        $this->assertStringContainsString('CPU', $labelled->render(), 'showLabel paints the guarded label');
        $this->assertStringNotContainsString('CPU', (new GaugeChart(value: 42.0, label: 'CPU'))->render(), 'the label is off by default');
    }

    public function testHeatmapLabelFormatsPaintAndRejectBadSpecs(): void
    {
        $formatted = new Heatmap([[1.0, 2.0], [3.0, 4.0]], rowLabelFormat: 'R%d', colLabelFormat: 'C%d');
        $painted = self::strip($formatted->setSize(40, 10)->render());
        $this->assertStringContainsString('R0', $painted, 'rowLabelFormat paints the gutter');
        $this->assertStringContainsString('C0', $painted, 'colLabelFormat paints the header');
        $this->assertStringNotContainsString('R0', self::strip(Heatmap::new([[1.0, 2.0], [3.0, 4.0]])->setSize(40, 10)->render()), 'the default format paints no gutter text');

        $this->expectException(\InvalidArgumentException::class);
        new Heatmap([[1.0]], rowLabelFormat: '%d %d');
    }

    public function testHeatMapChartCellSizeAndScalePaint(): void
    {
        $data = [[1.0, 2.0], [3.0, 4.0]];
        $flat = new HeatMapChart($data);
        $big = new HeatMapChart($data, cellWidth: 3, cellHeight: 2);

        $this->assertGreaterThan(
            strlen(self::strip($flat->render())),
            strlen(self::strip($big->render())),
            'cellWidth/cellHeight scale the painted cells',
        );

        // The scale arm colours the ramp, so the pin rides the raw bytes with
        // both endpoints set (interpolateColor answers null otherwise); the
        // heat data is in the 0..1 range the class documents.
        $heat = [[0.1, 0.6], [0.9, 0.3]];
        $seq = new HeatMapChart(data: $heat, lowColor: Color::hex('#000000'), highColor: Color::hex('#FFFFFF'), scale: 'sequential');
        $div = new HeatMapChart(data: $heat, lowColor: Color::hex('#000000'), highColor: Color::hex('#FFFFFF'), scale: 'diverging');
        $this->assertNotSame($seq->render(), $div->render(), 'the scale knob changes the colour ramp values map through');
        $this->assertSame(self::strip($seq->render()), self::strip($div->render()), 'the scale recolours without moving a glyph');
    }

    public function testProgressSegmentSeparatorPaintsBetweenSegments(): void
    {
        $segments = [['label' => 'a', 'ratio' => 0.3, 'color' => null], ['label' => 'b', 'ratio' => 0.7, 'color' => null]];
        $joined = self::strip((new Progress($segments, segmentSeparator: '|'))->setSize(30, 1)->render());
        $plain = self::strip((new Progress($segments))->setSize(30, 1)->render());

        $this->assertStringContainsString('|', $joined, 'the separator paints between segments');
        $this->assertStringNotContainsString('|', $plain, 'the default separator adds nothing');
        $this->assertStringNotContainsString('|', substr($joined, -1), 'no separator trails the last segment');
        // The bar budget shrinks by the gap, so the row never grows past the
        // allocation it was given (flooring can still leave it a cell short,
        // which is the pre-existing segment-width behaviour).
        $this->assertLessThanOrEqual(Width::string($plain), Width::string($joined), 'the separator costs cells, it does not add them');
    }
}
