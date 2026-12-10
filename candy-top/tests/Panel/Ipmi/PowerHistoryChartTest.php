<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Panel\Ipmi;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Braille\DualSampleGraph;
use SugarCraft\Top\Panel\Gfx\TintedGraph;
use SugarCraft\Top\Panel\Ipmi\PowerHistory;
use SugarCraft\Top\Theme\ThemeConfig;
use SugarCraft\Top\View\Ink;

/**
 * Structural pins for the P3-11c rebuild: the Ipmi sparklines and the
 * watts history are now the canonical sugar-charts DualSampleGraph under
 * TintedGraph's identity-ramp channel, so the pins lock the contract
 * (windowing, percent mapping, odd-run padding, engine shape flags) and
 * the btop graph_bg underlay law — never the exact glyph bytes, which
 * are the engine's to move.
 */
final class PowerHistoryChartTest extends TestCase
{
    private const RESET = "\x1b[0m";

    private static function ink(): Ink
    {
        return Ink::new(ThemeConfig::new(), ColorProfile::TrueColor);
    }

    /** @return array<int, int> the percent samples the class law promises */
    private static function samples(array $values, float $low, float $high): array
    {
        $span = max(1e-9, $high - $low);
        $out = [];
        foreach ($values as $v) {
            $f = max(0.0, min(1.0, ($v - $low) / $span));
            $out[] = (int) round($f * 100);
        }

        return $out;
    }

    /** @return array<int, int> the window the class law promises */
    private static function window(array $values, int $width): array
    {
        return \array_slice($values, -2 * $width);
    }

    public function testTheSparkIsTheCanonicalEngineByteForByte(): void
    {
        $ink = self::ink();
        $values = [0.25, 0.5, 0.75, 1.0];
        $expected = TintedGraph::lines(
            DualSampleGraph::new(6, 1, DualSampleGraph::FAMILY_BRAILLE, false, true, 100, 0)
                ->withData(...self::samples($values, 0.0, 1.0)),
            $ink,
            'temp',
            true
        )[0];

        $this->assertSame($expected, PowerHistory::spark($ink, 6, $values, 0.0, 1.0, 'temp'));
    }

    public function testTheNewestSampleAnchorsTheRightEdgeNotTheRunLength(): void
    {
        $ink = self::ink();
        $values = [10.0, 20.0, 30.0];
        $classPath = PowerHistory::spark($ink, 4, $values, 0.0, 30.0, 'cpu');
        $explicitlyPadded = TintedGraph::lines(
            DualSampleGraph::new(4, 1, DualSampleGraph::FAMILY_BRAILLE, false, true, 100, 0)
                ->withData(0, 33, 67, 100),
            $ink,
            'cpu',
            true
        )[0];

        // The engine places samples against the right edge, so a bare
        // three-deep run and an explicitly zero-padded four-deep run
        // paint alike — padding would be dead law, and is not done.
        $this->assertSame($explicitlyPadded, $classPath);
        $this->assertSame([33, 67, 100], self::samples($values, 0.0, 30.0));
    }

    public function testAnEmptyWindowPaintsOnlyTheGraphBgUnderlay(): void
    {
        $ink = self::ink();
        $row = PowerHistory::spark($ink, 5, [], 0.0, 1.0, 'cpu');

        $this->assertStringContainsString($ink->fg('inactive_fg'), $row);
        $this->assertSame('⣀⣀⣀⣀⣀', preg_replace('/\x1b\[[0-9;]*m/', '', $row));
        $this->assertStringEndsWith(self::RESET, $row);
    }

    public function testAMidWindowCellDrawsDotsNotTheBaseline(): void
    {
        $ink = self::ink();
        $row = PowerHistory::spark($ink, 2, [0.5, 0.5], 0.0, 1.0, 'cpu');
        $plain = (string) preg_replace('/\x1b\[[0-9;]*m/', '', $row);

        // The exact glyph is the engine's (level-two dots on both halves);
        // the pin is that it is neither the baseline nor blank.
        $this->assertNotSame('⣀⣀', $plain);
        $this->assertNotSame('  ', $plain);
        $this->assertStringContainsString($ink->gradient('cpu', 50), $row);
    }

    public function testOldValuesFallOutOfTheTwoPerCellWindow(): void
    {
        $ink = self::ink();
        $this->assertSame(
            PowerHistory::spark($ink, 1, [0.0, 1.0], 0.0, 1.0, 'cpu'),
            PowerHistory::spark($ink, 1, [0.0, 0.0, 1.0], 0.0, 1.0, 'cpu')
        );
        $this->assertNotSame(
            PowerHistory::spark($ink, 1, [0.0, 0.0, 1.0], 0.0, 1.0, 'cpu'),
            PowerHistory::spark($ink, 1, [0.0, 0.0, 0.0], 0.0, 1.0, 'cpu'),
            'the window keeps the newest two samples, so the right edge is still live'
        );
    }

    public function testEveryShapeKeepsExactlyOneCellPerColumn(): void
    {
        $ink = self::ink();
        $strip = static fn (string $s): string => (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);

        for ($width = 1; $width <= 8; ++$width) {
            foreach ([0, 1, 2, 5, 9] as $count) {
                $values = [];
                for ($i = 0; $i < $count; ++$i) {
                    $values[] = $count === 0 ? 0.0 : $i / max(1, $count - 1);
                }
                $row = PowerHistory::spark($ink, $width, $values, 0.0, 1.0, 'cpu');
                $this->assertSame($width, Width::of($strip($row)), "spark width $width count $count");
            }
        }
    }

    public function testTheHistoryPaintsExactlyTheRequestedRows(): void
    {
        $ink = self::ink();
        $rows = PowerHistory::render($ink, 10, 4, range(0.0, 100.0, 5.0), 100.0);

        $this->assertCount(4, $rows);
        foreach ($rows as $row) {
            $this->assertSame(10, Width::of((string) preg_replace('/\x1b\[[0-9;]*m/', '', $row)));
            $this->assertStringEndsWith(self::RESET, $row);
        }
    }

    public function testDegenerateGeometryIsGuardedNotFatal(): void
    {
        $ink = self::ink();

        $this->assertSame('', PowerHistory::spark($ink, 0, [0.5], 0.0, 1.0, 'cpu'));
        $this->assertSame([], PowerHistory::render($ink, 4, 0, [0.5], 1.0));
        $this->assertSame([], PowerHistory::render($ink, 0, 2, [0.5], 1.0));
    }

    public function testTheMultiRowHistoryLeavesBlankRowsBlankNotUnderlaid(): void
    {
        // The graph_bg underlay law is the height-one sparkline's; the
        // multi-row history keeps btop's blank rows as blanks.
        $ink = self::ink();
        $rows = PowerHistory::render($ink, 3, 2, [], 1.0);

        $this->assertCount(2, $rows);
        foreach ($rows as $row) {
            $this->assertSame('   ', preg_replace('/\x1b\[[0-9;]*m/', '', $row));
        }
    }
}
