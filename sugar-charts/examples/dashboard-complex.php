<?php

declare(strict_types=1);

/**
 * The advanced Plot chart family, rendered standalone (no layout scaffold).
 *
 * Companion to dashboard-charts.php: heatmaps, candlesticks, waterfall,
 * progress, partition and word cloud, each widget sized with setSize() and
 * painted by render(). All classes live under SugarCraft\Charts\Plot\Chart
 * after sugar-charts absorbed sugar-dashboard's chart family.
 */

require __DIR__ . '/../vendor/autoload.php';

use SugarCraft\Charts\Plot\Chart\CandlestickChart;
use SugarCraft\Charts\Plot\Chart\GaugeCircle;
use SugarCraft\Charts\Plot\Chart\HeatMapChart;
use SugarCraft\Charts\Plot\Chart\Partition;
use SugarCraft\Charts\Plot\Chart\Progress;
use SugarCraft\Charts\Plot\Chart\ProgressRing;
use SugarCraft\Charts\Plot\Chart\SparklineBar;
use SugarCraft\Charts\Plot\Chart\Waterfall;
use SugarCraft\Charts\Plot\Chart\WaterfallBarType;
use SugarCraft\Charts\Plot\Chart\WordCloud;

echo "── Heatmap (HeatMapChart) ─────────────────────────\n";
$heat = [];
for ($row = 0; $row < 6; ++$row) {
    $line = [];
    for ($col = 0; $col < 12; ++$col) {
        $line[] = (float) (($row * 12 + $col * 7) % 100);
    }
    $heat[] = $line;
}
echo HeatMapChart::new($heat)->setSize(50, 10)->render() . "\n\n";

echo "── Candlestick (CandlestickChart) ─────────────────\n";
$candles = CandlestickChart::new()
    ->addCandle('09:30', 100.0, 108.0, 97.0, 105.0)
    ->addCandle('10:00', 105.0, 112.0, 103.0, 110.0)
    ->addCandle('10:30', 110.0, 111.0, 101.0, 104.0)
    ->addCandle('11:00', 104.0, 115.0, 102.0, 113.0);
echo $candles->setSize(50, 12)->render() . "\n\n";

echo "── Waterfall (Waterfall) ──────────────────────────\n";
$waterfall = Waterfall::new()
    ->addItem('Revenue', 1000.0, WaterfallBarType::Total)
    ->addItem('COGS', -400.0, WaterfallBarType::Negative)
    ->addItem('Opex', -250.0, WaterfallBarType::Negative)
    ->addItem('Profit', 350.0, WaterfallBarType::Total);
echo $waterfall->setSize(50, 10)->render() . "\n\n";

echo "── Progress / ProgressRing ────────────────────────\n";
echo Progress::new(0.75)->setSize(40, 1)->render() . "\n";
echo ProgressRing::new(0.42)->setSize(9, 9)->render() . "\n\n";

echo "── GaugeCircle ────────────────────────────────────\n";
echo GaugeCircle::new(0.66)->setSize(14, 14)->render() . "\n\n";

echo "── Partition ──────────────────────────────────────\n";
echo Partition::sample()->setSize(44, 6)->render() . "\n\n";

echo "── WordCloud ──────────────────────────────────────\n";
echo WordCloud::new([
    ['word' => 'charts', 'weight' => 10.0],
    ['word' => 'terminal', 'weight' => 7.0],
    ['word' => 'braille', 'weight' => 4.0],
    ['word' => 'spark', 'weight' => 5.0],
    ['word' => 'gauge', 'weight' => 3.0],
])->setSize(44, 6)->render() . "\n\n";

echo "── SparklineBar (standalone, width 30) ────────────\n";
echo SparklineBar::new([3, 9, 5, 12, 7, 15, 4, 18])->withWidth(30)->render() . "\n";
