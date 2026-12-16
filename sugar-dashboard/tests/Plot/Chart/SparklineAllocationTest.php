<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Plot\Chart\SparkArea;
use SugarCraft\Dashboard\Plot\Chart\SparklineArea;
use SugarCraft\Dashboard\Plot\Chart\SparklineBar;

/**
 * Allocation-carry + per-run SGR pins for the sparkline family.
 *
 * Findings sugar-dashboard-143 (every rebuild-wither dropped the setSize()
 * allocation — D-98/079 allocation-carry law) and sugar-dashboard-280 (per-
 * cell SGR re-emission; SparkArea's per-row hoist is the in-group shape).
 * The Canvas.php:365-368 dated pattern is the cited exemplar for the carry.
 */
final class SparklineAllocationTest extends TestCase
{
    /**
     * The finding-143 shape: a live-update path lays the chart out via
     * setSize(), then re-styles or re-data's it — the allocation must
     * survive the wither, not revert to the widthConstraint ?? count(data)
     * fallthrough. Each arm carries its expected innerSize because the
     * height knob legitimately moves the height leg.
     *
     * @return array<string, array{0: callable(SparklineArea): SparklineArea, 1: array{0:int,1:int}}>
     */
    private static function areaWithers(): array
    {
        $red = Color::hex('#FF0000');

        return [
            'withData' => [static fn (SparklineArea $s): SparklineArea => $s->withData([2.0, 3.0, 1.0, 4.0, 2.0, 5.0]), [3, 3]],
            'withWidth' => [static fn (SparklineArea $s): SparklineArea => $s->withWidth(9), [3, 3]],
            'withHeight' => [static fn (SparklineArea $s): SparklineArea => $s->withHeight(4), [3, 4]],
            'withShowLine' => [static fn (SparklineArea $s): SparklineArea => $s->withShowLine(false), [3, 3]],
            'withShowFill' => [static fn (SparklineArea $s): SparklineArea => $s->withShowFill(false), [3, 3]],
            'withLineColor' => [static fn (SparklineArea $s): SparklineArea => $s->withLineColor($red), [3, 3]],
            'withFillColor' => [static fn (SparklineArea $s): SparklineArea => $s->withFillColor($red), [3, 3]],
            'withMaxColor' => [static fn (SparklineArea $s): SparklineArea => $s->withMaxColor($red), [3, 3]],
            'withMinColor' => [static fn (SparklineArea $s): SparklineArea => $s->withMinColor($red), [3, 3]],
        ];
    }

    public function testAreaCarriesSetSizeAllocationThroughEveryWither(): void
    {
        $sized = SparklineArea::new(self::areaData())->setSize(3, 3);
        $this->assertSame([3, 3], $sized->innerSize(), 'setSize itself must report the allocation');

        foreach (self::areaWithers() as $name => [$wither, $expected]) {
            $next = $wither($sized);
            $this->assertSame($expected, $next->innerSize(), "{$name} dropped the setSize allocation");
            // The render must paint the 3-column box, not the 6-sample fallback.
            foreach (explode("\n", $next->render()) as $line) {
                $stripped = preg_replace('/\x1b\[[0-9;]*m/', '', $line);
                $this->assertSame(3, mb_strlen($stripped, 'UTF-8'), "{$name} rendered outside the allocated width");
            }
        }
    }

    public function testAreaPushThenStyleKeepsAllocation(): void
    {
        // The finding's live-update path: layout(area) -> withData(newSamples).
        $live = SparklineArea::new(self::areaData())->setSize(3, 3)->withData([7.0, 1.0, 9.0, 2.0, 8.0, 3.0, 6.0]);
        $this->assertSame([3, 3], $live->innerSize());
        $this->assertCount(3, explode("\n", $live->render()));
    }

    public function testBarCarriesSetSizeAllocationThroughEveryWither(): void
    {
        $red = Color::hex('#FF0000');
        $sized = SparklineBar::new(self::areaData())->setSize(3, 8);
        // width 3 + two 1-cell gaps = 5 total, height 8.
        $this->assertSame([5, 8], $sized->innerSize(), 'setSize itself must report the allocation');

        $withers = [
            'withData' => [static fn (SparklineBar $s): SparklineBar => $s->withData([2.0, 3.0, 1.0, 4.0, 2.0, 5.0]), [5, 8]],
            'withWidth' => [static fn (SparklineBar $s): SparklineBar => $s->withWidth(9), [5, 8]],
            'withHeight' => [static fn (SparklineBar $s): SparklineBar => $s->withHeight(4), [5, 4]],
            'withShowValues' => [static fn (SparklineBar $s): SparklineBar => $s->withShowValues(true), [5, 9]],
            'withColor' => [static fn (SparklineBar $s): SparklineBar => $s->withColor($red), [5, 8]],
            'withMaxColor' => [static fn (SparklineBar $s): SparklineBar => $s->withMaxColor($red), [5, 8]],
            'withMinColor' => [static fn (SparklineBar $s): SparklineBar => $s->withMinColor($red), [5, 8]],
            // Gaps off collapses the two gap legs but must still carry width 3.
            'withBarGaps' => [static fn (SparklineBar $s): SparklineBar => $s->withBarGaps(false), [3, 8]],
            'withSeparator' => [static fn (SparklineBar $s): SparklineBar => $s->withSeparator('|'), [5, 8]],
        ];

        foreach ($withers as $name => [$wither, $expected]) {
            $next = $wither($sized);
            $this->assertSame($expected, $next->innerSize(), "{$name} dropped the setSize allocation");
        }
    }

    public function testSparkAreaCarriesSetSizeAllocationThroughEveryWither(): void
    {
        $values = self::areaData();
        $red = Color::hex('#FF0000');
        $sized = SparkArea::new($values)->setSize(4, 2);
        // innerSize reports the allocated width; the chart height is the
        // readonly constructor knob the mutable $height allocation never was.
        $this->assertSame([4, 3], $sized->innerSize(), 'setSize itself must report the allocation');

        $withers = [
            'withHeight' => static fn (SparkArea $s): SparkArea => $s->withHeight(2),
            'withColor' => static fn (SparkArea $s): SparkArea => $s->withColor($red),
            'withShowMinMax' => static fn (SparkArea $s): SparkArea => $s->withShowMinMax(true),
            'withGradient' => static fn (SparkArea $s): SparkArea => $s->withGradient(false),
        ];

        foreach ($withers as $name => $wither) {
            $next = $wither($sized);
            $this->assertSame(4, $next->innerSize()[0], "{$name} dropped the setSize width allocation");
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // Finding sugar-dashboard-280: per-run SGR, byte-stable stripped text
    // ═══════════════════════════════════════════════════════════════

    public function testAreaEmitsSgrPerRunNotPerCell(): void
    {
        $rendered = SparklineArea::new(self::areaData())->render();

        // The environment is color-capable (SparkAreaTest precedent), so the
        // escape legs are present at all.
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);

        // Count the colored cells in the stripped output: pre-hoist every one
        // of the 12 cells wrapped itself in an open/reset pair (24 escapes);
        // the run emitter merges the two adjacent same-fill pairs on the
        // bottom row, so the measured byte is 20 escapes — strictly fewer
        // than the 2-per-cell per-count, while the stripped text is identical.
        $stripped = preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);
        $coloredCells = mb_strlen(str_replace([' ', "\n"], '', $stripped), 'UTF-8');
        $this->assertSame(12, $coloredCells);
        $this->assertLessThan(2 * $coloredCells, substr_count($rendered, "\x1b["));

        // The plain-text (stripped) bytes are the byte-golden contract: the
        // hoist must not move a single visible character.
        $this->assertSame("   ░ █\n ░ ▇░█\n░▅░▓▄█", $stripped);
    }

    public function testBarEmitsSgrPerRunAndKeepsStableBytes(): void
    {
        $rendered = SparklineBar::new(self::areaData())->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);

        $stripped = preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);
        $this->assertSame(
            "          █\n          █\n      █   █\n      █   █\n  █   █   █\n  █   █ █ █\n  █   █ █ █\n  █ █ █ █ █",
            $stripped
        );

        // Gaps separate every same-color pair in this sample, so the bar's
        // run count equals its cell count: the hoist is byte-neutral here,
        // which is exactly what "byte golden stable" demands of a shape
        // where runs cannot merge.
        $coloredCells = mb_strlen(str_replace([' ', "\n"], '', $stripped), 'UTF-8');
        $this->assertSame(2 * $coloredCells, substr_count($rendered, "\x1b["));
    }

    public function testSparkAreaRowHoistStaysByteStable(): void
    {
        // The SparkArea exemplar already hoists per row (STEP-62 landed it
        // with the null-color guard); pin that the STEP-63 wither-carry did
        // not disturb its colored-row bytes.
        $rendered = SparkArea::new(self::areaData())->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
        $stripped = preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);
        $this->assertStringContainsString('▄', $stripped);
        // The 3-row render is rtrims'd, so the trailing empty row collapses:
        // two newline separators survive.
        $this->assertSame(2, substr_count($rendered, "\n"));
    }

    /**
     * @return list<float>
     */
    private static function areaData(): array
    {
        return [1.0, 4.0, 2.0, 5.0, 3.0, 6.0];
    }
}
