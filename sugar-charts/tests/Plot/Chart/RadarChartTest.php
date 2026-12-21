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
     * 20 → 30×30 grid), captured at the sugar-charts-STEP-17 tip
     * (md5 4780564e29e9ac93d0168b41109b3e76). Base64-chunked so trailing
     * row padding survives whitespace linting (DonutTest idiom).
     */
    private const SNAPSHOT_5X2 =
        'ICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgICAgICAg'
        . 'ICAgICAgICAgIAogICAgICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7Mjsx'
        . 'MDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7'
        . 'MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAgICAg'
        . 'ICAgICAgICAKICAgICAbWzM4OzI7MDsxNzA7MjU1beKXjxtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0gICAgICAgIBtbMzg7'
        . 'MjsxMDg7MTEyOzEzNG3ilIAbWzBtICAgICAgICAgICAgICAKICAgIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MDsx'
        . 'NzA7MjU1beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjswOzE3MDsyNTVt4pSAG1swbRtbMzg7MjswOzE3'
        . 'MDsyNTVt4pSAG1swbSAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0gG1szODsy'
        . 'OzEwODsxMTI7MTM0bcK3G1swbSAgICAgICAgICAgICAKICAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgG1szODsyOzA7MTcw'
        . 'OzI1NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MDsxNzA7'
        . 'MjU1beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0bWzM4OzI7MTA4OzExMjsx'
        . 'MzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsyNTU7MDs4NW3il48bWzBtICAbWzM4OzI7MTA4OzExMjsx'
        . 'MzRtwrcbWzBtICAgICAgICAgICAgCiAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgIBtbMzg7MjswOzE3MDsyNTVt4pSAG1sw'
        . 'bRtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtIBtbMzg7MjswOzE3MDsyNTVt4pSA'
        . 'G1swbRtbMzg7MjswOzE3MDsyNTVt4pePG1swbRtbMzg7MjsyNTU7MDs4NW3ilIAbWzBtICAgG1szODsyOzEwODsxMTI7MTM0bcK3'
        . 'G1swbSAgICAgICAgICAgCiAgICAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjswOzE3MDsyNTVt4pSAG1swbSAbWzM4'
        . 'OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gG1szODsyOzI1NTswOzg1beKUgBtbMG0bWzM4'
        . 'OzI7MjU1OzA7ODVt4pSAG1swbSAbWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgICAg'
        . 'ICAgICAgICAKICAgICAgIBtbMzg7MjswOzE3MDsyNTVt4pSAG1swbSAbWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7Mjsy'
        . 'NTU7MDs4NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0gG1szODsyOzI1NTswOzg1beKUgBtbMG0bWzM4OzI7MDsx'
        . 'NzA7MjU1beKUgBtbMG0gICAgICAgICAgICAgICAKICAgICAgIBtbMzg7MjswOzE3MDsyNTVt4pSAG1swbSAbWzM4OzI7MjU1OzA7'
        . 'ODVt4pePG1swbSAbWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbSAbWzM4OzI7MjU1OzA7ODVt4pSAG1swbSAbWzM4OzI7MDsxNzA7'
        . 'MjU1beKUgBtbMG0gICAgICAgICAgICAgIAogG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgG1szODsyOzEwODsxMTI7MTM0bcK3'
        . 'G1swbSAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzI1NTswOzg1beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtb'
        . 'MG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0beKU'
        . 'gBtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzI1NTswOzg1beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcb'
        . 'WzBtIBtbMzg7MjswOzE3MDsyNTVt4pSAG1swbSAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgICAgICAgICAKICAgICAgG1sz'
        . 'ODsyOzI1NTswOzg1beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjswOzE3MDsyNTVt4pePG1swbRtbMzg7'
        . 'MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4'
        . 'OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsyNTU7MDs4NW3il48bWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0gG1sz'
        . 'ODsyOzA7MTcwOzI1NW3ilIAbWzBtICAgICAgICAgICAgIAogICAbWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsxMDg7'
        . 'MTEyOzEzNG3ilIAbWzBtG1szODsyOzI1NTswOzg1beKXjxtbMG0gG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAbWzM4OzI7MDsx'
        . 'NzA7MjU1beKUgBtbMG0bWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbSAgG1szODsyOzI1NTswOzg1beKUgBtbMG0bWzM4OzI7MDsx'
        . 'NzA7MjU1beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0bWzM4OzI7MDsxNzA7MjU1beKUgBtbMG0bWzM4OzI7MDsxNzA7'
        . 'MjU1beKXjxtbMG0gICAgICAgICAgICAKIBtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0beKUgBtb'
        . 'MG0gIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MjU1OzA7ODVt4pSAG1swbSAbWzM4OzI7MTA4OzExMjsxMzRtwrcb'
        . 'WzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjswOzE3MDsyNTVt4pSAG1swbRtbMzg7MjswOzE3MDsyNTVt4pSAG1sw'
        . 'bRtbMzg7MjswOzE3MDsyNTVt4pSAG1swbRtbMzg7MjswOzE3MDsyNTVt4pSAG1swbSAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBt'
        . 'ICAbWzM4OzI7MTA4OzExMjsxMzRt4pSAG1swbRtbMzg7MjsxMDg7MTEyOzEzNG3ilIAbWzBtICAgICAgICAgIAogIBtbMzg7Mjsx'
        . 'MDg7MTEyOzEzNG3CtxtbMG0gICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzI1NTswOzg1beKUgBtbMG0gIBtbMzg7'
        . 'MjsxMDg7MTEyOzEzNG3ilIAbWzBtIBtbMzg7MjsyNTU7MDs4NW3ilIAbWzBtIBtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0gICAb'
        . 'WzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgICAgICAgICAKICAgG1szODsyOzEwODsxMTI7MTM0bcK3G1swbSAgIBtbMzg7Mjsy'
        . 'NTU7MDs4NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4'
        . 'OzExMjsxMzRt4pSAG1swbRtbMzg7MjsyNTU7MDs4NW3ilIAbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7'
        . 'MTEyOzEzNG3CtxtbMG0gICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgICAgICAgICAgCiAgICAbWzM4OzI7MTA4OzExMjsx'
        . 'MzRtwrcbWzBtICAgG1szODsyOzI1NTswOzg1beKUgBtbMG0gG1szODsyOzEwODsxMTI7MTM0beKUgBtbMG0bWzM4OzI7MjU1OzA7'
        . 'ODVt4pSAG1swbSAgICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgICAgICAgICAgIAogICAgIBtbMzg7MjsxMDg7MTEyOzEz'
        . 'NG3CtxtbMG0gICAbWzM4OzI7MjU1OzA7ODVt4pSAG1swbRtbMzg7MjsyNTU7MDs4NW3ilIAbWzBtICAgIBtbMzg7MjsxMDg7MTEy'
        . 'OzEzNG3CtxtbMG0gICAgICAgICAgICAgIAogICAgICAbWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0'
        . 'bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3CtxtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzI1NTswOzg1beKU'
        . 'gBtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtG1szODsyOzEwODsxMTI7MTM0bcK3G1swbRtbMzg7MjsxMDg7MTEyOzEzNG3C'
        . 'txtbMG0bWzM4OzI7MTA4OzExMjsxMzRtwrcbWzBtICAgICAgICAgICAgICAgCiAgICAgICAgICAbWzM4OzI7MTA4OzExMjsxMzRt'
        . '4pSAG1swbSAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAg'
        . 'ICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAgICAgICAgICAgICAgICAgICAg'
        . 'CiAgICAgICAgICAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAgICAgICAgICAKICAgICAgICAgICAg'
        . 'ICAgICAgICAgICAgICAgICAgCiAgICAgICAgICAgICAgICAgICAgICAgICAgICAgIAogICAgICAgICAgICAgICAgICAgICAgICAg'
        . 'ICAgICAKICAgICAgICAgICAgICAgICAgICAgICAgICAgICAg'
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
     * render() never draws the axis labels — showLabels has no consumer in
     * the class today, so the toggle is byte-inert. Pinned as-is (the seat
     * prose expected an observable label arm; the code has none).
     */
    public function testShowLabelsToggleIsCurrentlyInert(): void
    {
        $default = RadarChart::new(self::LABELS, self::SERIES)->render();
        $hidden = RadarChart::new(self::LABELS, self::SERIES)->withShowLabels(false)->render();

        $this->assertSame($default, $hidden);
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