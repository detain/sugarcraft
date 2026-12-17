<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;

/**
 * Cross-class parity provider pair (sugar-dashboard-STEP-08, covers
 * sugar-dashboard-008/147).
 *
 * The re-materialized Plot family (owner ruling halt-4 2026-12-10) must stay
 * behaviorally identical to its sugar-charts canonical, and the two provider
 * legs here pin exactly that: one fixture table, two FQN roots. Every row is
 * driven through SugarCraft\Charts\Plot\* AND SugarCraft\Dashboard\Plot\* and
 * the outputs must match byte-for-byte. The pair is anti-drifted twice over:
 * the two providers must expose the same fixture table, and the parity legs
 * themselves compare live renders, not copies of expectations.
 *
 * Families whose behavior LEGITIMATELY differs (the Sparkline family, the
 * PartitionSegment/Partition type split) are deliberately NOT in this table;
 * their divergences are pinned in tests/Plot/Chart/ and in the difference-pin
 * legs of PlotSnapshotTest / PlotLabelInjectionTest.
 */
final class ChartsParityTest extends TestCase
{
    private const CHARTS_ROOT = 'SugarCraft\\Charts';
    private const DASHBOARD_ROOT = 'SugarCraft\\Dashboard';

    /**
     * The shared fixture table: label => [family key, opaque args].
     *
     * @return array<string, array{0: string, 1: array}>
     */
    public static function parityFixtures(): array
    {
        return [
            'plot-line' => ['plot', []],
            'ring-buffer-wrap' => ['ring', []],
            'distance-fade-matrix' => ['fade', []],
            'gradient-101-ramp' => ['gradient', []],
            'canvas-primitives' => ['canvas', []],
            'braille-raster' => ['braille', []],
            'dual-sample-graph' => ['dsg', []],
            'proc-columns-btop' => ['procColumns', []],
            'proc-palette-btop' => ['procPalette', []],
            'proc-row-vo' => ['procRow', []],
            'area-point-vo' => ['areaPoint', []],
            'chart-data-point-vo' => ['dataPoint', []],
            'bubble-point-vo' => ['bubble', []],
            'ohlc-point-vo' => ['ohlc', []],
            'candlestick-vo' => ['candlestick', []],
            'funnel-stage-vo' => ['funnelStage', []],
            'waterfall-item-vo' => ['waterfallItem', []],
        ];
    }

    /** @return array<string, array{0: string, 1: string, 2: array}> */
    public static function chartsParityProvider(): array
    {
        return self::withRoot(self::CHARTS_ROOT);
    }

    /** @return array<string, array{0: string, 1: string, 2: array}> */
    public static function dashboardParityProvider(): array
    {
        return self::withRoot(self::DASHBOARD_ROOT);
    }

    /**
     * The pair is a pair: both providers must hand out the same fixture
     * table under the same labels, differing only in the FQN root column.
     */
    public function testProviderPairIsTheSameFixtureTable(): void
    {
        $charts = self::chartsParityProvider();
        $dashboard = self::dashboardParityProvider();

        $this->assertSame(array_keys($charts), array_keys($dashboard), 'the provider legs drifted apart by label');
        foreach ($charts as $label => [$root, $family, $args]) {
            $this->assertSame(self::CHARTS_ROOT, $root);
            $this->assertSame(self::DASHBOARD_ROOT, $dashboard[$label][0]);
            $this->assertSame($family, $dashboard[$label][1], "fixture {$label} carries a different family per leg");
            $this->assertSame($args, $dashboard[$label][2], "fixture {$label} carries different args per leg");
        }
    }

    #[DataProvider('chartsParityProvider')]
    public function testParityRowMatchesItsDashboardCounterpart(string $root, string $family, array $args): void
    {
        $other = $root === self::CHARTS_ROOT ? self::DASHBOARD_ROOT : self::CHARTS_ROOT;

        $mine = self::renderThrough($root, $family, $args);
        $theirs = self::renderThrough($other, $family, $args);

        $this->assertNotSame('', $mine, 'a parity leg that renders nothing pins nothing');
        $this->assertSame($mine, $theirs, "family {$family} renders differently across the two FQN roots");
    }

    /**
     * Parity is behavioral, not aliasing: for the re-materialized families
     * the Dashboard FQN must be its OWN declaration (a class_alias shim would
     * make the parity legs tautological and would fail this leg).
     */
    public function testParityFamiliesAreDistinctDeclarationsNotAliases(): void
    {
        foreach (['Plot', 'RingBuffer', 'DistanceFade', 'Gradient101', 'Canvas\\Canvas', 'Braille\\BrailleCanvas', 'Braille\\DualSampleGraph', 'ProcRow\\ProcColumns', 'ProcRow\\ProcRow'] as $rel) {
            $charts = self::CHARTS_ROOT . '\\Plot\\' . $rel;
            $dashboard = self::DASHBOARD_ROOT . '\\Plot\\' . $rel;
            $this->assertNotSame(
                (new \ReflectionClass($charts))->getName(),
                (new \ReflectionClass($dashboard))->getName(),
                "{$dashboard} collapsed back onto the canonical name - parity would be vacuous",
            );
        }
    }

    /**
     * Shared driver: one code path, two FQN roots. Values are projected to
     * plain strings (never serialize()/var_export, whose payloads embed the
     * class name and would make every cross-family comparison false-red).
     *
     * @param array<mixed> $args
     */
    private static function renderThrough(string $root, string $family, array $args): string
    {
        $class = static fn(string $rel): string => $root . '\\Plot\\' . $rel;

        return match ($family) {
            'plot' => $class('Plot')::new([10.0, 20.0, 30.0, 40.0, 50.0, 60.0], 40, 12)->render(),
            'ring' => (static function () use ($class): string {
                $buffer = new ($class('RingBuffer'))(4);
                foreach ([1.0, 2.0, 3.0, 4.0, 5.0, 6.0] as $v) {
                    $buffer->push($v);
                }
                return implode(',', array_map(strval(...), $buffer->toArray()))
                    . '|' . $buffer->latest() . '|' . $buffer->oldest() . '|' . $buffer->capacity();
            })(),
            'fade' => (static function () use ($class): string {
                $out = '';
                for ($x = 0; $x <= 3; $x++) {
                    for ($y = 0; $y <= 3; $y++) {
                        $out .= $class('DistanceFade')::distance($x, $y);
                    }
                }
                return $out;
            })(),
            'gradient' => implode('|', array_map(
                static fn(Color $c): string => strtolower($c->toHex()),
                $class('Gradient101')::expand([Color::hex('#00FFFF'), Color::hex('#FF0000')]),
            )),
            'canvas' => $class('Canvas\Canvas')::new(10, 10)
                ->setPixel(2, 1, 'x')
                ->drawRect(1, 1, 6, 5, '-')
                ->drawCircle(5, 5, 3, 'o')
                ->render(),
            'braille' => $class('Braille\BrailleCanvas')::new(40, 12)
                ->setPoint(5, 5)
                ->setLine(0, 0, 39, 11)
                ->render(ColorProfile::NoTty),
            'dsg' => $class('Braille\DualSampleGraph')::new(20, 10)
                ->push(10, 90, 45, 60)
                ->render(ColorProfile::NoTty),
            'procColumns' => (static function () use ($class): string {
                $columns = $class('ProcRow\ProcColumns')::btop(78, true);
                return $columns->width() . '|' . json_encode($columns);
            })(),
            'procPalette' => json_encode($class('ProcRow\ProcRowPalette')::btop()),
            'procRow' => (static function () use ($class): string {
                $row = $class('ProcRow\ProcRow')::new(pid: 4242, name: 'php', cmd: 'php bin/x', threads: 3, user: 'my', cpu: 12.5, memPercent: 4.25);
                return implode('|', [$row->pid, $row->name, $row->cmd, $row->threads, $row->user, $row->cpu, $row->memPercent]);
            })(),
            'areaPoint' => (static function () use ($class): string {
                $p = new ($class('Chart\AreaPoint'))('web', 12.5, 3.0);
                return $p->label . '|' . $p->value . '|' . $p->y0;
            })(),
            'dataPoint' => (static function () use ($class): string {
                $p = new ($class('Chart\ChartDataPoint'))('db', 7.0);
                return $p->label . '|' . $p->value;
            })(),
            'bubble' => (static function () use ($class): string {
                $p = new ($class('Chart\BubblePoint'))('b', 1.0, 2.0, 3.0);
                return $p->label . '|' . $p->x . '|' . $p->y . '|' . $p->size;
            })(),
            'ohlc' => (static function () use ($class): string {
                $bull = $class('Chart\OHLCPoint')::bullish('T1', 10.0, 12.0, 9.0, 11.5);
                $bear = $class('Chart\OHLCPoint')::bearish('T2', 11.5, 12.0, 9.0, 10.0);
                return $bull->label . '|' . ($bull->isBullish() ? 'B' : 'b') . '|' . $bull->range() . '|' . $bull->bodySize()
                    . '|' . ($bear->isBullish() ? 'B' : 'b');
            })(),
            'candlestick' => (static function () use ($class): string {
                $c = new ($class('Chart\Candlestick'))('c1', 10.0, 12.0, 9.0, 11.0);
                return $c->label . '|' . $c->open . '|' . $c->high . '|' . $c->low . '|' . $c->close;
            })(),
            'funnelStage' => (static function () use ($class): string {
                $s = new ($class('Chart\FunnelStage'))('signup', 50.0);
                return $s->label . '|' . $s->value;
            })(),
            'waterfallItem' => (static function () use ($class): string {
                $i = $class('Chart\WaterfallItem')::total('sum', 42.0);
                return $i->label . '|' . $i->value . '|' . $i->type->name;
            })(),
            default => throw new \LogicException("unknown parity family {$family}"),
        };
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: array}>
     */
    private static function withRoot(string $root): array
    {
        $rows = [];
        foreach (self::parityFixtures() as $label => [$family, $args]) {
            $rows[$label] = [$root, $family, $args];
        }
        return $rows;
    }
}
