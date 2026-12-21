<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\LineChart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Chart\Position;
use SugarCraft\Charts\LineChart\LineChart;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * SC-HH06 (covers sugar-charts-007/-013/-017): the LineChart legend is
 * routed through the same width-aware ChartExtras merge as every other
 * renderer — at a declared width of 10 the legend rows fit it (or a
 * `+N more` disclosure is present), and the swatch color survives the
 * composition instead of being stripped by the old hard clip.
 */
final class LineChartLegendWidthTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (['NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR'] as $key) {
            $this->envBackup[$key] = getenv($key);
        }
        putenv('CLICOLOR_FORCE=1');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }

    public function testStackedLegendRowAtTenWideFitsTheDeclaredWidth(): void
    {
        $chart = LineChart::new([1.0, 2.0, 3.0], 10, 4)
            ->withDataset('latency-p50', [1.0, 2.0, 3.0])
            ->withLegend()
            ->withLegendPosition(Position::Bottom);
        $rows = explode("\n", $chart->view());
        $legendRow = (string) end($rows);
        $plain = Ansi::strip($legendRow);

        $this->assertStringContainsString('█', $plain, 'the swatch is still drawn');
        $this->assertLessThanOrEqual(10, Width::string($plain), 'legend row ≤ declared width');
        $this->assertStringEndsWith('…', $plain, 'the budgeted label is marked, never hard-cut');
        $this->assertStringNotContainsString('latency-p50', $plain, 'no silent mid-word clip survives');
    }

    public function testSidecarLegendColumnIsBoundedAtTenWide(): void
    {
        // LineChart's default legend position is the Right sidecar: the
        // gutter stays an honest opt-in extension, but each sidecar row
        // is now budgeted to the declared width (≤ 10 + 1 + 10 cells).
        $chart = LineChart::new([1.0, 2.0, 3.0], 10, 4)
            ->withDataset('latency-p50', [1.0, 2.0, 3.0])
            ->withLegend();
        foreach (explode("\n", $chart->view()) as $row) {
            $this->assertLessThanOrEqual(21, Width::string($row), 'chart + gutter + budgeted legend column');
        }
        $plain = Ansi::strip($chart->view());
        $this->assertStringNotContainsString('latency-p50', $plain, 'the label is truncated at the width law');
        $this->assertStringContainsString('latency…', $plain, 'with the marker');
    }

    public function testComposedLegendRowKeepsItsSwatchColor(): void
    {
        // The old merge clipped stacked legend rows with Width::truncate,
        // which stripped the swatch SGR even from a row that already fit.
        $chart = LineChart::new([1.0, 2.0, 3.0], 40, 4)
            ->withDataset('alpha', [2.0, 1.0, 3.0])
            ->withLegend()
            ->withLegendPosition(Position::Bottom);
        $rows = explode("\n", $chart->view());
        $legendRow = (string) end($rows);

        $this->assertStringContainsString('alpha', $legendRow);
        $this->assertStringContainsString("\x1b[", $legendRow, 'the promise the swatch makes survives composition');
        $this->assertLessThanOrEqual(40, Width::string($legendRow));
    }

    public function testWideThreeSeriesLegendDisclosesInsteadOfOverflowing(): void
    {
        $chart = LineChart::new([1.0, 2.0, 3.0], 30, 4)
            ->withDataset('requests-per-second-p95', [2.0, 1.0, 3.0])
            ->withDataset('requests-per-second-p99', [1.0, 3.0, 2.0])
            ->withDataset('requests-per-second-max', [3.0, 2.0, 1.0])
            ->withLegend()
            ->withLegendPosition(Position::Bottom);
        $rows = explode("\n", $chart->view());
        $legendRow = (string) end($rows);
        $plain = Ansi::strip($legendRow);

        $this->assertLessThanOrEqual(30, Width::string($plain));
        $this->assertStringContainsString('+2 more', $plain, 'the dropped series are disclosed');
        $this->assertStringNotContainsString('requests-per-second-p9', $plain, 'never the hard-clip artifact');
    }

    public function testLabelDisclosuresChannelIsUnaffectedByTheLegendLaw(): void
    {
        // The legend fits via its own disclosure; the axis-label notes
        // channel keeps its separate meaning (CH-32) — a fitting legend
        // must not add phantom notes.
        $chart = LineChart::new([1.0, 2.0, 3.0], 30, 8)
            ->withDataset('alpha', [2.0, 1.0, 3.0])
            ->withLegend()
            ->withLegendPosition(Position::Bottom);
        $this->assertSame([], $chart->labelDisclosures());
    }
}
