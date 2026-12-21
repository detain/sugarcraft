<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Braille\DualSampleGraph;
use SugarCraft\Charts\Plot\Canvas\Canvas;
use SugarCraft\Charts\Plot\Chart\Area;
use SugarCraft\Charts\Plot\Chart\AreaChart;
use SugarCraft\Charts\Plot\Chart\Bar;
use SugarCraft\Charts\Plot\Chart\Bubble;
use SugarCraft\Charts\Plot\Chart\CandlestickChart;
use SugarCraft\Charts\Plot\Chart\Chart;
use SugarCraft\Charts\Plot\Chart\ChartDataPoint;
use SugarCraft\Charts\Plot\Chart\Donut;
use SugarCraft\Charts\Plot\Chart\DotMatrix;
use SugarCraft\Charts\Plot\Chart\Funnel;
use SugarCraft\Charts\Plot\Chart\FunnelChart;
use SugarCraft\Charts\Plot\Chart\Gauge;
use SugarCraft\Charts\Plot\Chart\GaugeChart;
use SugarCraft\Charts\Plot\Chart\GaugeCircle;
use SugarCraft\Charts\Plot\Chart\GaugeWithDetail;
use SugarCraft\Charts\Plot\Chart\HeatMapChart;
use SugarCraft\Charts\Plot\Chart\Heatmap;
use SugarCraft\Charts\Plot\Chart\Meter;
use SugarCraft\Charts\Plot\Chart\OHLC;
use SugarCraft\Charts\Plot\Chart\Partition;
use SugarCraft\Charts\Plot\Chart\Progress;
use SugarCraft\Charts\Plot\Chart\ProgressRing;
use SugarCraft\Charts\Plot\Chart\RadarChart;
use SugarCraft\Charts\Plot\Chart\SparkArea;
use SugarCraft\Charts\Plot\Chart\Sparkline;
use SugarCraft\Charts\Plot\Chart\SparklineArea;
use SugarCraft\Charts\Plot\Chart\SparklineBar;
use SugarCraft\Charts\Plot\Chart\Waterfall;
use SugarCraft\Charts\Plot\Chart\WaterfallBarType;
use SugarCraft\Charts\Plot\Chart\WordCloud;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Plot\Graph\Graph;
use SugarCraft\Charts\Plot\Plot;
use SugarCraft\Charts\Tests\Support\WellFormedSgr;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Well-formedness sweep over every render-capable Plot widget
 * (sugar-charts-004).
 *
 * The roster is the true one, 32 fixtures: all 28 `Plot\Chart\*` widgets,
 * `Plot\Graph\Graph`, `Plot\Plot`, `Plot\Braille\DualSampleGraph` and
 * `Plot\Canvas\Canvas`. The remaining render() owners under `src/Plot/`
 * are plumbing, not widgets: `Foundation\Item` is the contract itself,
 * and `Foundation\Buffer`, `Braille\BrailleCanvas` and
 * `Output\RenderBar` are composition helpers exercised through the
 * widget fixtures above.
 *
 * The Candlestick defect was invisible to width-only assertions: the row
 * stayed $N cells while its bytes carried split `ESC[38;2;...m` runs. This
 * sweep parses each render() output as escape sequences and fails on any
 * dangling ESC, split 38/48 prefix or half-written reset.
 *
 * The color capability is pinned to TrueColor for the whole sweep: under
 * NO_COLOR the renderers emit no SGR at all and the walk would pass
 * vacuously, so the gate must exercise the styled path on every host.
 */
final class AnsiWellFormednessSweepTest extends TestCase
{
    protected function setUp(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
    }

    protected function tearDown(): void
    {
        ColorMode::resetForTesting();
    }

    /**
     * @return array<string, array{0: callable(): string}>
     */
    public static function provideWidgets(): array
    {
        $sparkData = [4, 7, 2, 9, 6, 12, 8, 14, 10, 16, 9, 18, 13, 20];
        $heat = [];
        for ($row = 0; $row < 6; ++$row) {
            $line = [];
            for ($col = 0; $col < 12; ++$col) {
                $line[] = (float) (($row * 12 + $col * 7) % 100);
            }
            $heat[] = $line;
        }

        return [
            'Area' => [static fn(): string => Area::sample()->setSize(46, 10)->render()],
            'AreaChart' => [static fn(): string => AreaChart::new([
                ['label' => 'cache hits', 'values' => [12, 18, 15, 26, 22, 31, 28]],
                ['label' => 'cache miss', 'values' => [4, 6, 3, 9, 7, 5, 8]],
            ])->setSize(46, 10)->render()],
            'Bar' => [static fn(): string => Bar::new('75%')->setSize(40, 3)->render()],
            'Bubble' => [static fn(): string => Bubble::sample()->setSize(46, 10)->render()],
            // The repro fixture of examples/dashboard-complex.php:38-44 —
            // four candles at 50x12 deterministically split ESC[38 runs
            // through the byte-counted substr_replace splices.
            'CandlestickChart' => [static function (): string {
                return CandlestickChart::new()
                    ->addCandle('09:30', 100.0, 108.0, 97.0, 105.0)
                    ->addCandle('10:00', 105.0, 112.0, 103.0, 110.0)
                    ->addCandle('10:30', 110.0, 111.0, 101.0, 104.0)
                    ->addCandle('11:00', 104.0, 115.0, 102.0, 113.0)
                    ->setSize(50, 12)
                    ->render();
            }],
            'Canvas' => [static fn(): string => Canvas::new(40, 8)
                ->drawLine(0, 2, 39, '─', Color::hex('#89B4FA'))
                ->setPixel(10, 4, '█', Color::hex('#F38BA8'), Color::hex('#45475A'))
                ->render()],
            'Chart' => [static fn(): string => (new Chart([
                new ChartDataPoint('Mon', 12.0),
                new ChartDataPoint('Tue', 19.0),
                new ChartDataPoint('Wed', 7.0),
                new ChartDataPoint('Thu', 23.0),
                new ChartDataPoint('Fri', 15.0),
            ]))->setSize(46, 10)->render()],
            'Donut' => [static fn(): string => Donut::new([
                ['label' => 'used', 'value' => 62.0],
                ['label' => 'cache', 'value' => 18.0],
                ['label' => 'free', 'value' => 20.0],
            ])->setSize(24, 12)->render()],
            'DotMatrix' => [static fn(): string => DotMatrix::new('42%')->setSize(30, 8)->render()],
            'DualSampleGraph' => [static fn(): string => DualSampleGraph::new(40, 6)
                ->withData(4, 7, 2, 9, 6, 12, 8, 14, 10, 16, 9, 18)
                ->withGradient([Color::rgb(243, 139, 168), Color::rgb(166, 227, 161)])
                ->render()],
            'Funnel' => [static fn(): string => Funnel::sample()->setSize(40, 10)->render()],
            'FunnelChart' => [static fn(): string => FunnelChart::new([
                ['label' => 'visitors', 'value' => 1200.0],
                ['label' => 'signups', 'value' => 420.0],
                ['label' => 'trials', 'value' => 180.0],
                ['label' => 'paid', 'value' => 40.0],
            ])->setSize(40, 10)->render()],
            'Gauge' => [static fn(): string => Gauge::new(0.5)->setSize(40, 3)->render()],
            'GaugeChart' => [static fn(): string => GaugeChart::new(72.5)->setSize(40, 8)->render()],
            'GaugeCircle' => [static fn(): string => GaugeCircle::new(0.66)->setSize(14, 14)->render()],
            'GaugeWithDetail' => [static fn(): string => GaugeWithDetail::new('CPU', 72.0, 100.0, 'load', 40)->setSize(40, 6)->render()],
            'Graph' => [static fn(): string => Graph::new()
                ->withData([1.0, 5.0, 3.0, 7.0, 2.0])
                ->withSeries("\x1b[38;2;255;100;100mCPU\x1b[0m", [2.0, 6.0, 4.0, 8.0, 3.0])
                ->withSeries('mem', [4.0, 2.0, 5.0, 1.0, 6.0])
                ->withLabels(['a', 'b', 'c', 'd', 'e'])
                ->setSize(40, 12)
                ->render()],
            'Heatmap' => [static fn(): string => Heatmap::new($heat)->setSize(40, 10)->render()],
            'HeatMapChart' => [static fn(): string => HeatMapChart::new($heat)->setSize(50, 10)->render()],
            'Meter' => [static fn(): string => Meter::new(0.64)->setSize(40, 3)->render()],
            'OHLC' => [static fn(): string => OHLC::new()
                ->addPoint('09:30', 100.0, 108.0, 97.0, 105.0)
                ->addPoint('10:00', 105.0, 112.0, 103.0, 110.0)
                ->addPoint('10:30', 110.0, 111.0, 101.0, 104.0)
                ->setSize(50, 12)
                ->render()],
            'Partition' => [static fn(): string => Partition::sample()->setSize(44, 10)->render()],
            'Plot' => [static fn(): string => Plot::new([12, 18, 15, 26, 22, 31, 28, 24, 30, 19], 40, 12)
                ->withColor(Color::hex('#A6E3A1'))
                ->render()],
            'Progress' => [static fn(): string => Progress::new(0.75)->setSize(40, 1)->render()],
            'ProgressRing' => [static fn(): string => ProgressRing::new(0.42)->setSize(9, 9)->render()],
            'RadarChart' => [static fn(): string => RadarChart::new(['cpu', 'mem', 'net', 'io', 'gpu'], [
                ['label' => 'now', 'values' => [0.7, 0.5, 0.9, 0.3, 0.6]],
            ])->setSize(30, 20)->render()],
            'SparkArea' => [static fn(): string => SparkArea::new($sparkData)->withHeight(4)->render()],
            'Sparkline' => [static fn(): string => Sparkline::new(40)
                ->pushAll(array_map(static fn($v): float => (float) $v, $sparkData))
                ->render()],
            'SparklineArea' => [static fn(): string => SparklineArea::new($sparkData)->withWidth(40)->render()],
            'SparklineBar' => [static fn(): string => SparklineBar::new($sparkData)->withWidth(37)->render()],
            'Waterfall' => [static fn(): string => Waterfall::new()
                ->addItem('Revenue', 1000.0, WaterfallBarType::Total)
                ->addItem('COGS', -400.0, WaterfallBarType::Negative)
                ->addItem('Opex', -250.0, WaterfallBarType::Negative)
                ->addItem('Profit', 350.0, WaterfallBarType::Total)
                ->setSize(50, 10)
                ->render()],
            'WordCloud' => [static fn(): string => WordCloud::new([
                ['word' => 'charts', 'weight' => 10.0],
                ['word' => 'terminal', 'weight' => 7.0],
                ['word' => 'braille', 'weight' => 4.0],
                ['word' => 'spark', 'weight' => 5.0],
                ['word' => 'gauge', 'weight' => 3.0],
            ])->setSize(44, 6)->render()],
        ];
    }

    #[DataProvider('provideWidgets')]
    public function testRenderParsesAsWellFormedSgr(callable $build): void
    {
        $output = $build();

        $this->assertNotSame('', $output, 'the fixture must actually paint something');
        WellFormedSgr::assert('Plot widget', $output);
    }
}
