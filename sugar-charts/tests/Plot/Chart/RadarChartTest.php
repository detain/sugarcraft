<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\RadarChart;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Tests\Support\WellFormedSgr;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;

/**
 * sugar-charts-STEP-17 (SC-MM17): RadarChart suite from zero.
 *
 * Byte snapshot of a fixed 5-label/2-series fixture, the auto-colour
 * rotation of `RadarChart::new()`, the coercion arms (gridLines 0,
 * maxValue 0, negative size) and the showGrid/showDots/showLabels
 * toggles. ColorMode is pinned to TrueColor in setUp so the SGR bytes
 * bake identically on every host (NO_COLOR hosts would otherwise render
 * the styled path away and the snapshot would pin nothing).
 *
 * The SC-HH02 sanitize ingress (UntrustedText::guard on axis labels and
 * series names) is pinned by PlotLabelInjectionTest; it is not re-pinned
 * here.
 */
final class RadarChartTest extends TestCase
{
    /** @var list<string> */
    private const LABELS = ['cpu', 'mem', 'net', 'io', 'gpu'];

    /**
     * Explicit colours on both series keep the byte snapshot independent
     * of the auto-colour rotation counter, so a rotation mutation reddens
     * only the rotation case (mutation-sanity acceptance).
     *
     * @var list<array{label: string, values: list<float>, color: string}>
     */
    private const SERIES = [
        ['label' => 'now', 'values' => [0.9, 0.4, 0.7, 0.2, 0.6], 'color' => '#FF0055'],
        ['label' => 'prev', 'values' => [0.3, 0.8, 0.5, 0.9, 0.2], 'color' => '#00AAFF'],
    ];

    /**
     * TrueColor render() of the fixed fixture (5 labels, 2 series, size
     * 20 → 30×30 grid), recaptured at sugar-charts-STEP-115 when showLabels
     * became a live paint pass (md5 a13460f80e0cae967dc902f9a0ddf74e; the
     * STEP-17 capture was 4780564e29e9ac93d0168b41109b3e76). Base64-chunked
     * so trailing row padding survives whitespace linting (DonutTest idiom).
     */
    private const SNAPSHOT_5X2 =
        'ICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAbWzM4OzI7MTA4OzExMjsx'
        . 'MzRtwrcbWzBtICAgICAgICAgICAgICAgICAgIAogICAbWzM4OzI7MjA1OzIxNDsyNDRtaRtbMG0b'
        . 'WzM4OzI7MjA1OzIxNDsyNDRtbxtbMG0gG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7Mjsx'
        . 'MDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7'
        . 'MTM0bcK3G1swbSAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3'
        . 'G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtIBtb'
        . 'Mzg7MjsyMDU7MjE0OzI0NG1uG1swbRtbMzg7MjsyMDU7MjE0OzI0NG1lG1swbRtbMzg7MjsyMDU7'
        . 'MjE0OzI0NG10G1swbSAgICAgICAgICAgCiAgICAgG1szODsyOzA7MTcwOzI1NW3il48bWzBtG1sz'
        . 'ODsyOzA7MTcwOzI1NW3ilIAbWzBtICAgICAgICAbWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbSAg'
        . 'ICAgICAgICAgICAgCiAgICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzA7MTcwOzI1'
        . 'NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtb'
        . 'MG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0gG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgIBtb'
        . 'Mzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAgICAg'
        . 'ICAgICAgCiAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gIBtbMzg7MjswOzE3MDsyNTVt4pSA'
        . 'G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1sz'
        . 'ODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzA7MTcw'
        . 'OzI1NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3C'
        . 'txtbMG0bWzM4OzI7MjU1OzA7ODVt4pePG1swbSAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAg'
        . 'ICAgICAgICAgIAogIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAbWzM4OzI7MDsxNzA7MjU1'
        . 'beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbSAgG1szODsyOzEwODsxMTI7MTM0bcK3'
        . 'G1swbSAbWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKXjxtbMG0bWzM4'
        . 'OzI7MjU1OzA7ODVt4pSAG1swbSAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAgICAgICAg'
        . 'IAogICAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0g'
        . 'G1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtIBtbMzg7'
        . 'MjsyNTU7MDs4NW3ilIAbWzBtG1szODsyOzI1NTswOzg1beKUgBtbMG0gG1szODsyOzA7MTcwOzI1'
        . 'NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgICAgICAgICAgICAgCiAgICAgICAb'
        . 'WzM4OzI7MDsxNzA7MjU1beKUgBtbMG0gG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7'
        . 'MjU1OzA7ODVt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtIBtbMzg7MjsyNTU7MDs4'
        . 'NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtICAgICAgICAgICAgICAgCiAgICAgICAb'
        . 'WzM4OzI7MDsxNzA7MjU1beKUgBtbMG0gG1szODsyOzI1NTswOzg1beKXjxtbMG0gG1szODsyOzEw'
        . 'ODsxMTI7MTM0beKUgBtbMG0gG1szODsyOzI1NTswOzg1beKUgBtbMG0gG1szODsyOzA7MTcwOzI1'
        . 'NW3ilIAbWzBtICAgICAgICAgICAgICAKIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gIBtbMzg7'
        . 'MjsxMDg7MTEyOzEzNG3CtxtbMG0gG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsyNTU7'
        . 'MDs4NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0beKU'
        . 'gBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBt'
        . 'G1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsyNTU7MDs4NW3ilIAbWzBtG1szODsyOzEw'
        . 'ODsxMTI7MTM0bcK3G1swbSAbWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0gIBtbMzg7MjsxMDg7MTEy'
        . 'OzEzNG3CtxtbMG0gICAgICAgICAgCiAgICAgIBtbMzg7MjsyNTU7MDs4NW3ilIAbWzBtG1szODsy'
        . 'OzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKXjxtbMG0bWzM4OzI7MTA4OzEx'
        . 'MjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt'
        . 'wrcbWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MjU1OzA7ODVt4pePG1swbRtb'
        . 'Mzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtIBtbMzg7MjswOzE3MDsyNTVt4pSAG1swbSAgICAgICAg'
        . 'ICAgICAKICAgG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSA'
        . 'G1swbRtbMzg7MjsyNTU7MDs4NW3il48bWzBtIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gG1sz'
        . 'ODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0gIBtbMzg7Mjsy'
        . 'NTU7MDs4NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3i'
        . 'lIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3il48bWzBtICAg'
        . 'ICAgICAgICAgChtbMzg7MjsyMDU7MjE0OzI0NG1nG1swbRtbMzg7MjsyMDU7MjE0OzI0NG1wG1sw'
        . 'bRtbMzg7MjsyMDU7MjE0OzI0NG11G1swbSAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7'
        . 'MjsyNTU7MDs4NW3ilIAbWzBtIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzEx'
        . 'MjsxMzRtwrcbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAb'
        . 'WzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtG1szODsyOzA7MTcwOzI1NW3ilIAbWzBtIBtbMzg7'
        . 'MjsxMDg7MTEyOzEzNG3CtxtbMG0gIBtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtG1szODsyOzEw'
        . 'ODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MjA1OzIxNDsyNDRtbRtbMG0bWzM4OzI7MjA1OzIxNDsy'
        . 'NDRtZRtbMG0bWzM4OzI7MjA1OzIxNDsyNDRtbRtbMG0gICAgICAgCiAgG1szODsyOzEwODsxMTI7'
        . 'MTM0bcK3G1swbSAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MjU1OzA7ODVt4pSA'
        . 'G1swbSAgG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0gG1szODsyOzI1NTswOzg1beKUgBtbMG0g'
        . 'G1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAg'
        . 'ICAgICAgIAogICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgG1szODsyOzI1NTswOzg1beKU'
        . 'gBtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtb'
        . 'Mzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtG1szODsyOzI1NTswOzg1beKUgBtbMG0bWzM4OzI7MTA4'
        . 'OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgIBtbMzg7MjsxMDg7MTEy'
        . 'OzEzNG3CtxtbMG0gICAgICAgICAgICAKICAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAb'
        . 'WzM4OzI7MjU1OzA7ODVt4pSAG1swbSAbWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7Mjsy'
        . 'NTU7MDs4NW3ilIAbWzBtICAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAgICAgICAgICAg'
        . 'CiAgICAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgIBtbMzg7MjsyNTU7MDs4NW3ilIAbWzBt'
        . 'G1szODsyOzI1NTswOzg1beKUgBtbMG0gICAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgICAg'
        . 'ICAgICAgICAgCiAgICAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsx'
        . 'MzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3Ctxtb'
        . 'MG0bWzM4OzI7MjU1OzA7ODVt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7'
        . 'MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEy'
        . 'OzEzNG3CtxtbMG0gICAgICAgICAgICAgICAKICAgICAgICAgIBtbMzg7MjsxMDg7MTEyOzEzNG3i'
        . 'lIAbWzBtICAgICAgICAgICAgICAgICAgIAogICAgICAgIBtbMzg7MjsyMDU7MjE0OzI0NG1jG1sw'
        . 'bRtbMzg7MjsyMDU7MjE0OzI0NG1wG1swbRtbMzg7MjsyMDU7MjE0OzI0NG11G1swbSAgICAgICAg'
        . 'ICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAg'
        . 'ICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAgICAgICAgICAKICAgICAgICAg'
        . 'ICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgICAgICAgICAgIAogICAg'
        . 'ICAgICAgICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgICAgICAgICAg'
        . 'CiAgICAgICAgICAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAgICAg'
        . 'ICAgICA='
        ;

    protected function setUp(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
    }

    protected function tearDown(): void
    {
        ColorMode::resetForTesting();
    }

    public function testRenderMatchesPinnedByteSnapshot(): void
    {
        $rendered = RadarChart::new(self::LABELS, self::SERIES)->render();

        WellFormedSgr::assert('RadarChart', $rendered);
        $this->assertSame(base64_decode(self::SNAPSHOT_5X2, true), $rendered);
    }

    /**
     * The rotation counter is captured by reference (`use (&$colorIndex)`)
     * so it carries across the array_map calls: auto-coloured series walk
     * the palette in order, and an explicitly coloured series does not
     * consume a slot. Both arms live in this one case so flipping the
     * counter reddens exactly this test.
     */
    public function testAutoColorRotationCarriesCycleIndexAcrossSeries(): void
    {
        // Only the last series is explicitly coloured: the first two take
        // palette slots 0 and 1 — a by-value counter would repeat slot 0.
        $lastColored = RadarChart::new(self::LABELS, [
            ['label' => 'a', 'values' => [0.8, 0.3, 0.6, 0.2, 0.5]],
            ['label' => 'b', 'values' => [0.2, 0.7, 0.3, 0.6, 0.4]],
            ['label' => 'c', 'values' => [0.5, 0.5, 0.5, 0.5, 0.5], 'color' => '#ABCDEF'],
        ])->render();
        $this->assertStringContainsString("\x1b[38;2;243;139;168m", $lastColored, 'slot 0 #F38BA8');
        $this->assertStringContainsString("\x1b[38;2;166;227;161m", $lastColored, 'slot 1 #A6E3A1');
        $this->assertStringContainsString("\x1b[38;2;171;205;239m", $lastColored, 'explicit #ABCDEF');
        $this->assertStringNotContainsString("\x1b[38;2;137;180;250m", $lastColored, 'explicit series consumes no slot');

        // All three auto: the cycle advances to slot 2 but not further.
        $allAuto = RadarChart::new(self::LABELS, [
            ['label' => 'a', 'values' => [0.8, 0.3, 0.6, 0.2, 0.5]],
            ['label' => 'b', 'values' => [0.2, 0.7, 0.3, 0.6, 0.4]],
            ['label' => 'c', 'values' => [0.5, 0.5, 0.5, 0.5, 0.5]],
        ])->render();
        $this->assertStringContainsString("\x1b[38;2;137;180;250m", $allAuto, 'slot 2 #89B4FA');
        $this->assertStringNotContainsString("\x1b[38;2;249;226;175m", $allAuto, 'slot 3 #F9E2AF not reached');
    }

    public function testShowGridFalseRemovesGridCircles(): void
    {
        $with = RadarChart::new(self::LABELS, self::SERIES)->render();
        $without = RadarChart::new(self::LABELS, self::SERIES)->withShowGrid(false)->render();

        $this->assertStringContainsString('·', $with, 'rings are drawn by default');
        $this->assertStringNotContainsString('·', $without);
        $this->assertStringContainsString('─', $without, 'axis spokes survive the grid toggle');
    }

    public function testShowDotsFalseRemovesVertexDots(): void
    {
        $with = RadarChart::new(self::LABELS, self::SERIES)->render();
        $without = RadarChart::new(self::LABELS, self::SERIES)->withShowDots(false)->render();

        $this->assertStringContainsString('●', $with, 'vertices are dotted by default');
        $this->assertStringNotContainsString('●', $without);
        $this->assertStringContainsString('─', $without, 'series lines survive the dot toggle');
    }

    /**
     * SC-DD02: showLabels() is a live paint pass — every axis caption lands
     * at its tip, and off keeps them all off. The captions are one SGR run
     * per cell, so the pins read the frame with colours stripped.
     */
    public function testShowLabelsPaintsTheAxisCaptions(): void
    {
        $with = Ansi::strip(RadarChart::new(self::LABELS, self::SERIES)->render());
        $without = Ansi::strip(RadarChart::new(self::LABELS, self::SERIES)->withShowLabels(false)->render());

        foreach (self::LABELS as $label) {
            $this->assertStringContainsString($label, $with, "axis caption '{$label}' paints");
            $this->assertStringNotContainsString($label, $without, "showLabels(false) keeps '{$label}' off");
        }

        $this->assertSame(
            substr_count($without, "\n"),
            substr_count($with, "\n"),
            'the toggle fills cells, it never adds a row'
        );
    }

    public function testGridLinesZeroSuppressesRingsWithoutDivisionError(): void
    {
        $rendered = RadarChart::new(self::LABELS, self::SERIES)->withGridLines(0)->render();

        $this->assertNotEmpty($rendered);
        $this->assertStringNotContainsString('·', $rendered, 'no ring loop iterations at 0 levels');
        $this->assertStringContainsString('─', $rendered, 'spokes are independent of gridLines');
    }

    public function testMaxValueZeroThrowsDivisionByZeroError(): void
    {
        $chart = RadarChart::new(self::LABELS, self::SERIES)->withMaxValue(0.0);

        $this->expectException(\DivisionByZeroError::class);
        $chart->render();
    }

    public function testNegativeSizeRendersClippedFrame(): void
    {
        $chart = RadarChart::new(self::LABELS, self::SERIES)->withSize(-5);

        // useSize -5 → grid is (-5+10)² = 5×5 cells; negative radii simply
        // fail the draw bounds checks, so the frame renders, clipped.
        $this->assertSame([5, 5], $chart->innerSize());
        $lines = explode("\n", $chart->render());
        $this->assertCount(5, $lines);
        foreach ($lines as $line) {
            $this->assertSame(5, Width::string(Ansi::strip($line)));
        }
    }
}