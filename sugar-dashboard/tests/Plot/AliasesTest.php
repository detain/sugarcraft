<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the P3-11c-dash delegation: the whole Plot family lives canonically in
 * sugar-charts; every name under sugar-dashboard/src/Plot is now a class_alias
 * shim that keeps old `use SugarCraft\Dashboard\Plot\...` spellings resolving
 * to the identical canonical class. Coverage of the chart behavior itself runs
 * in the sugar-charts suite (facade law: an alias surface ships the resolution
 * smoke-test only, never a re-test of canonical code).
 */
final class AliasesTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> label => [alias, canonical] */
    public static function aliasProvider(): array
    {
        return [
            'Braille/BrailleCanvas' => ['SugarCraft\\Dashboard\\Plot\\Braille\\BrailleCanvas', 'SugarCraft\\Charts\\Plot\\Braille\\BrailleCanvas'],
            'Braille/BrailleMatrix' => ['SugarCraft\\Dashboard\\Plot\\Braille\\BrailleMatrix', 'SugarCraft\\Charts\\Plot\\Braille\\BrailleMatrix'],
            'Braille/Bresenham' => ['SugarCraft\\Dashboard\\Plot\\Braille\\Bresenham', 'SugarCraft\\Charts\\Plot\\Braille\\Bresenham'],
            'Braille/DualSampleGraph' => ['SugarCraft\\Dashboard\\Plot\\Braille\\DualSampleGraph', 'SugarCraft\\Charts\\Plot\\Braille\\DualSampleGraph'],
            'Canvas/Canvas' => ['SugarCraft\\Dashboard\\Plot\\Canvas\\Canvas', 'SugarCraft\\Charts\\Plot\\Canvas\\Canvas'],
            'Canvas/CanvasPoint' => ['SugarCraft\\Dashboard\\Plot\\Canvas\\CanvasPoint', 'SugarCraft\\Charts\\Plot\\Canvas\\CanvasPoint'],
            'Canvas/DrawingOps' => ['SugarCraft\\Dashboard\\Plot\\Canvas\\DrawingOps', 'SugarCraft\\Charts\\Plot\\Canvas\\DrawingOps'],
            'Chart/Area' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Area', 'SugarCraft\\Charts\\Plot\\Chart\\Area'],
            'Chart/AreaChart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\AreaChart', 'SugarCraft\\Charts\\Plot\\Chart\\AreaChart'],
            'Chart/AreaPoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\AreaPoint', 'SugarCraft\\Charts\\Plot\\Chart\\AreaPoint'],
            'Chart/AxisLabelFormatter' => ['SugarCraft\\Dashboard\\Plot\\Chart\\AxisLabelFormatter', 'SugarCraft\\Charts\\Plot\\Chart\\AxisLabelFormatter'],
            'Chart/Bar' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Bar', 'SugarCraft\\Charts\\Plot\\Chart\\Bar'],
            'Chart/Bubble' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Bubble', 'SugarCraft\\Charts\\Plot\\Chart\\Bubble'],
            'Chart/BubblePoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\BubblePoint', 'SugarCraft\\Charts\\Plot\\Chart\\BubblePoint'],
            'Chart/Candlestick' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Candlestick', 'SugarCraft\\Charts\\Plot\\Chart\\Candlestick'],
            'Chart/CandlestickChart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\CandlestickChart', 'SugarCraft\\Charts\\Plot\\Chart\\CandlestickChart'],
            'Chart/Chart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Chart', 'SugarCraft\\Charts\\Plot\\Chart\\Chart'],
            'Chart/ChartBorderStyle' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartBorderStyle', 'SugarCraft\\Charts\\Plot\\Chart\\ChartBorderStyle'],
            'Chart/ChartDataPoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartDataPoint', 'SugarCraft\\Charts\\Plot\\Chart\\ChartDataPoint'],
            'Chart/ChartGridGeometry' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartGridGeometry', 'SugarCraft\\Charts\\Plot\\Chart\\ChartGridGeometry'],
            'Chart/ChartRenderContext' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartRenderContext', 'SugarCraft\\Charts\\Plot\\Chart\\ChartRenderContext'],
            'Chart/ChartType' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ChartType', 'SugarCraft\\Charts\\Plot\\Chart\\ChartType'],
            'Chart/Donut' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Donut', 'SugarCraft\\Charts\\Plot\\Chart\\Donut'],
            'Chart/DotMatrix' => ['SugarCraft\\Dashboard\\Plot\\Chart\\DotMatrix', 'SugarCraft\\Charts\\Plot\\Chart\\DotMatrix'],
            'Chart/Funnel' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Funnel', 'SugarCraft\\Charts\\Plot\\Chart\\Funnel'],
            'Chart/FunnelChart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\FunnelChart', 'SugarCraft\\Charts\\Plot\\Chart\\FunnelChart'],
            'Chart/FunnelStage' => ['SugarCraft\\Dashboard\\Plot\\Chart\\FunnelStage', 'SugarCraft\\Charts\\Plot\\Chart\\FunnelStage'],
            'Chart/Gauge' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Gauge', 'SugarCraft\\Charts\\Plot\\Chart\\Gauge'],
            'Chart/GaugeChart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\GaugeChart', 'SugarCraft\\Charts\\Plot\\Chart\\GaugeChart'],
            'Chart/GaugeCircle' => ['SugarCraft\\Dashboard\\Plot\\Chart\\GaugeCircle', 'SugarCraft\\Charts\\Plot\\Chart\\GaugeCircle'],
            'Chart/GaugeWithDetail' => ['SugarCraft\\Dashboard\\Plot\\Chart\\GaugeWithDetail', 'SugarCraft\\Charts\\Plot\\Chart\\GaugeWithDetail'],
            'Chart/HeatMapChart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\HeatMapChart', 'SugarCraft\\Charts\\Plot\\Chart\\HeatMapChart'],
            'Chart/Heatmap' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Heatmap', 'SugarCraft\\Charts\\Plot\\Chart\\Heatmap'],
            'Chart/HeatmapColorScale' => ['SugarCraft\\Dashboard\\Plot\\Chart\\HeatmapColorScale', 'SugarCraft\\Charts\\Plot\\Chart\\HeatmapColorScale'],
            'Chart/Meter' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Meter', 'SugarCraft\\Charts\\Plot\\Chart\\Meter'],
            'Chart/OHLC' => ['SugarCraft\\Dashboard\\Plot\\Chart\\OHLC', 'SugarCraft\\Charts\\Plot\\Chart\\OHLC'],
            'Chart/OHLCPoint' => ['SugarCraft\\Dashboard\\Plot\\Chart\\OHLCPoint', 'SugarCraft\\Charts\\Plot\\Chart\\OHLCPoint'],
            'Chart/Partition' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Partition', 'SugarCraft\\Charts\\Plot\\Chart\\Partition'],
            'Chart/PartitionSegment' => ['SugarCraft\\Dashboard\\Plot\\Chart\\PartitionSegment', 'SugarCraft\\Charts\\Plot\\Chart\\PartitionSegment'],
            'Chart/PriceAxisProjection' => ['SugarCraft\\Dashboard\\Plot\\Chart\\PriceAxisProjection', 'SugarCraft\\Charts\\Plot\\Chart\\PriceAxisProjection'],
            'Chart/Progress' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Progress', 'SugarCraft\\Charts\\Plot\\Chart\\Progress'],
            'Chart/ProgressRing' => ['SugarCraft\\Dashboard\\Plot\\Chart\\ProgressRing', 'SugarCraft\\Charts\\Plot\\Chart\\ProgressRing'],
            'Chart/RadarChart' => ['SugarCraft\\Dashboard\\Plot\\Chart\\RadarChart', 'SugarCraft\\Charts\\Plot\\Chart\\RadarChart'],
            'Chart/SparkArea' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparkArea', 'SugarCraft\\Charts\\Plot\\Chart\\SparkArea'],
            'Chart/Sparkline' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Sparkline', 'SugarCraft\\Charts\\Plot\\Chart\\Sparkline'],
            'Chart/SparklineArea' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparklineArea', 'SugarCraft\\Charts\\Plot\\Chart\\SparklineArea'],
            'Chart/SparklineBar' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparklineBar', 'SugarCraft\\Charts\\Plot\\Chart\\SparklineBar'],
            'Chart/SparklineScaling' => ['SugarCraft\\Dashboard\\Plot\\Chart\\SparklineScaling', 'SugarCraft\\Charts\\Plot\\Chart\\SparklineScaling'],
            'Chart/Waterfall' => ['SugarCraft\\Dashboard\\Plot\\Chart\\Waterfall', 'SugarCraft\\Charts\\Plot\\Chart\\Waterfall'],
            'Chart/WaterfallBarType' => ['SugarCraft\\Dashboard\\Plot\\Chart\\WaterfallBarType', 'SugarCraft\\Charts\\Plot\\Chart\\WaterfallBarType'],
            'Chart/WaterfallItem' => ['SugarCraft\\Dashboard\\Plot\\Chart\\WaterfallItem', 'SugarCraft\\Charts\\Plot\\Chart\\WaterfallItem'],
            'Chart/WordCloud' => ['SugarCraft\\Dashboard\\Plot\\Chart\\WordCloud', 'SugarCraft\\Charts\\Plot\\Chart\\WordCloud'],
            'DistanceFade' => ['SugarCraft\\Dashboard\\Plot\\DistanceFade', 'SugarCraft\\Charts\\Plot\\DistanceFade'],
            'Gradient101' => ['SugarCraft\\Dashboard\\Plot\\Gradient101', 'SugarCraft\\Charts\\Plot\\Gradient101'],
            'Graph/AxisPosition' => ['SugarCraft\\Dashboard\\Plot\\Graph\\AxisPosition', 'SugarCraft\\Charts\\Plot\\Graph\\AxisPosition'],
            'Graph/Graph' => ['SugarCraft\\Dashboard\\Plot\\Graph\\Graph', 'SugarCraft\\Charts\\Plot\\Graph\\Graph'],
            'Graph/GraphType' => ['SugarCraft\\Dashboard\\Plot\\Graph\\GraphType', 'SugarCraft\\Charts\\Plot\\Graph\\GraphType'],
            'Plot' => ['SugarCraft\\Dashboard\\Plot\\Plot', 'SugarCraft\\Charts\\Plot\\Plot'],
            'ProcRow/ProcColumns' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcColumns', 'SugarCraft\\Charts\\Plot\\ProcRow\\ProcColumns'],
            'ProcRow/ProcGraphTracker' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcGraphTracker', 'SugarCraft\\Charts\\Plot\\ProcRow\\ProcGraphTracker'],
            'ProcRow/ProcRow' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRow', 'SugarCraft\\Charts\\Plot\\ProcRow\\ProcRow'],
            'ProcRow/ProcRowComposer' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRowComposer', 'SugarCraft\\Charts\\Plot\\ProcRow\\ProcRowComposer'],
            'ProcRow/ProcRowPalette' => ['SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRowPalette', 'SugarCraft\\Charts\\Plot\\ProcRow\\ProcRowPalette'],
            'RingBuffer' => ['SugarCraft\\Dashboard\\Plot\\RingBuffer', 'SugarCraft\\Charts\\Plot\\RingBuffer'],
        ];
    }

    public function testProviderCoversEveryAbsorbedPlotClass(): void
    {
        $this->assertCount(64, self::aliasProvider());
    }

    #[DataProvider('aliasProvider')]
    public function testAliasResolvesToCanonicalTarget(string $alias, string $canonical): void
    {
        $this->assertTrue(
            class_exists($alias) || interface_exists($alias) || enum_exists($alias) || trait_exists($alias),
            'the old spelling ' . $alias . ' stopped resolving',
        );
        $this->assertTrue(
            class_exists($canonical) || interface_exists($canonical) || enum_exists($canonical) || trait_exists($canonical),
            'the canonical name ' . $canonical . ' is missing from sugar-charts',
        );
        $this->assertSame($canonical, (new \ReflectionClass($alias))->getName());
    }

    public function testProviderIsExactlyTheAliasSitesInSrc(): void
    {
        $root = dirname(__DIR__, 2);
        $prefix = $root . '/src/Plot/';
        $derived = [];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            // P3-11c-dash re-attempt (2026-12-09): the walk covers src/Plot alias
            // sites ONLY. The fusion-era dash Foundation shims under src/Foundation/**
            // (56775333c4, owner GAP-2 ruling) also ship class_alias lines, but their
            // 13-name roster is pinned fail-closed by tests/Foundation/
            // FoundationIdentityFusionTest — repeating it here would double-own the
            // same surface; they are deliberately out of scope for this provider.
            if (strpos($file->getPathname(), $prefix) !== 0) {
                continue;
            }
            if (!str_contains((string) file_get_contents($file->getPathname()), 'class_alias(')) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($prefix));
            $derived[] = str_replace('.php', '', $rel);
        }
        sort($derived);
        $expected = array_keys(self::aliasProvider());
        sort($expected);
        $this->assertSame(
            $expected,
            $derived,
            'src/Plot alias sites drifted from the pinned provider (add or remove rows deliberately)',
        );
    }
}