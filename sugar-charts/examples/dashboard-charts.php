<?php

declare(strict_types=1);

/**
 * The Plot chart family rendered standalone (no layout scaffold).
 *
 * Every widget here is a terminal-sized chart: setSize(width, height) then
 * render() returns the painted cells as a string. These are the chart
 * primitives sugar-charts absorbed from sugar-dashboard's dashboard grid
 * widgets, shown with their own defaults so the output is reproducible
 * without a grid container.
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Charts\Plot\Chart\AreaChart;
use SugarCraft\Charts\Plot\Chart\Chart;
use SugarCraft\Charts\Plot\Chart\ChartDataPoint;
use SugarCraft\Charts\Plot\Chart\Donut;
use SugarCraft\Charts\Plot\Chart\FunnelChart;
use SugarCraft\Charts\Plot\Chart\GaugeChart;
use SugarCraft\Charts\Plot\Chart\Meter;
use SugarCraft\Charts\Plot\Chart\RadarChart;
use SugarCraft\Charts\Plot\Chart\SparkArea;
use SugarCraft\Charts\Plot\Chart\Sparkline;
use SugarCraft\Charts\Plot\Chart\SparklineArea;
use SugarCraft\Charts\Plot\Chart\SparklineBar;

echo "── Bar chart (Chart) ──────────────────────────────\n";
echo (new Chart([
    new ChartDataPoint('Mon', 12.0),
    new ChartDataPoint('Tue', 19.0),
    new ChartDataPoint('Wed', 7.0),
    new ChartDataPoint('Thu', 23.0),
    new ChartDataPoint('Fri', 15.0),
]))->setSize(46, 10)->render() . "\n\n";

echo "── Area chart (AreaChart) ─────────────────────────\n";
echo AreaChart::new([
    ['label' => 'cache hits', 'values' => [12, 18, 15, 26, 22, 31, 28]],
    ['label' => 'cache miss', 'values' => [4, 6, 3, 9, 7, 5, 8]],
])->setSize(46, 10)->render() . "\n\n";

echo "── Donut (Donut) ──────────────────────────────────\n";
echo Donut::new([
    ['label' => 'used', 'value' => 62.0],
    ['label' => 'cache', 'value' => 18.0],
    ['label' => 'free', 'value' => 20.0],
])->setSize(24, 12)->render() . "\n\n";

echo "── Radar (RadarChart) ─────────────────────────────\n";
echo RadarChart::new(['cpu', 'mem', 'net', 'io', 'gpu'], [
    ['label' => 'now', 'values' => [0.7, 0.5, 0.9, 0.3, 0.6]],
])->setSize(30, 20)->render() . "\n\n";

echo "── Funnel (FunnelChart) ───────────────────────────\n";
echo FunnelChart::new([
    ['label' => 'visitors', 'value' => 1200.0],
    ['label' => 'signups', 'value' => 420.0],
    ['label' => 'trials', 'value' => 180.0],
    ['label' => 'paid', 'value' => 40.0],
])->setSize(40, 10)->render() . "\n\n";

echo "── Gauge (GaugeChart) ─────────────────────────────\n";
echo GaugeChart::new(72.5)->setSize(40, 8)->render() . "\n\n";

echo "── Meter (Meter) ──────────────────────────────────\n";
echo Meter::new(0.64)->setSize(40, 3)->render() . "\n\n";

echo "── Sparkline family ───────────────────────────────\n";
$data = [4, 7, 2, 9, 6, 12, 8, 14, 10, 16, 9, 18, 13, 20];

$spark = Sparkline::new(width: 40);
$spark->pushAll($data);
echo "line:  " . str_replace("\n", "\n       ", rtrim($spark->render())) . "\n";

// SparklineBar's showBarGaps separator doubles the paint: width w renders
// 2w-1 cells, so withWidth(40) overflowed the 7-cell "bar:   " label to
// 86 cells at COLUMNS=80 (sugar-charts-016). 37 renders 73 and every row
// lands exactly on the 80-cell budget.
$bar = SparklineBar::new([4, 7, 2, 9, 6, 12, 8, 14, 10, 16, 9, 18, 13, 20])->withWidth(37);
echo "bar:   " . str_replace("\n", "\n       ", rtrim($bar->render())) . "\n";

$area = SparklineArea::new($data)->withWidth(40);
echo "area:  " . str_replace("\n", "\n       ", rtrim($area->render())) . "\n";

$sparkArea = SparkArea::new($data)->withHeight(4);
echo "fill:  " . str_replace("\n", "\n       ", rtrim($sparkArea->render())) . "\n";
