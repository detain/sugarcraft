<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Dashboard\Plot\Canvas\Canvas;
use SugarCraft\Dashboard\Plot\Canvas\CanvasPoint;
use SugarCraft\Dashboard\Plot\Chart\AreaPoint;
use SugarCraft\Dashboard\Plot\Chart\ChartDataPoint;
use SugarCraft\Dashboard\Plot\Chart\OHLCPoint;
use SugarCraft\Dashboard\Plot\Chart\Sparkline;
use SugarCraft\Dashboard\Plot\Chart\WaterfallItem;
use SugarCraft\Dashboard\Plot\Chart\WaterfallBarType;
use SugarCraft\Dashboard\Plot\Gradient101;
use SugarCraft\Dashboard\Plot\ProcRow\ProcRow;
use SugarCraft\Dashboard\Plot\RingBuffer;

/**
 * Rematerialization pins (owner ruling halt-4, 2026-12-10).
 *
 * The P3-11/P3-12 fusion collapsed real src/Plot declarations into
 * class_alias shims; this lane re-materialized 27 of them. These tests pin
 * the two properties the reversal must never lose:
 *
 * 1. IDENTITY — every re-materialized name now resolves to a declaration
 *    living under sugar-dashboard/src (a shim could never satisfy this).
 * 2. BEHAVIOUR — construction and a round-trip per representative type are
 *    byte-compatible with the canonical implementations, and interface /
 *    enum identity across the kept shims is preserved (Sparkline is still
 *    a canonical SizedItem; WaterfallItem still carries canonical enum
 *    cases), because Foundation/enum/trait names deliberately stayed
 *    class_alias shims.
 */
final class RematerializationTest extends TestCase
{
    /**
     * The 27 re-materialized Dashboard types (C1+C2+C3).
     *
     * @return list<string>
     */
    private static function rematerializedTypes(): array
    {
        return [
            // C1 — Canvas / Braille / root Plot family
            'SugarCraft\\Dashboard\\Plot\\Canvas\\Canvas',
            'SugarCraft\\Dashboard\\Plot\\Canvas\\CanvasPoint',
            'SugarCraft\\Dashboard\\Plot\\Canvas\\DrawingOps',
            'SugarCraft\\Dashboard\\Plot\\Braille\\BrailleCanvas',
            'SugarCraft\\Dashboard\\Plot\\Braille\\DualSampleGraph',
            'SugarCraft\\Dashboard\\Plot\\Plot',
            'SugarCraft\\Dashboard\\Plot\\RingBuffer',
            'SugarCraft\\Dashboard\\Plot\\DistanceFade',
            'SugarCraft\\Dashboard\\Plot\\Gradient101',
            // C2 — Chart value objects + sparkline family
            'SugarCraft\\Dashboard\\Plot\\Chart\\Sparkline',
            'SugarCraft\\Dashboard\\Plot\\Chart\\SparkArea',
            'SugarCraft\\Dashboard\\Plot\\Chart\\SparklineArea',
            'SugarCraft\\Dashboard\\Plot\\Chart\\SparklineBar',
            'SugarCraft\\Dashboard\\Plot\\Chart\\AreaPoint',
            'SugarCraft\\Dashboard\\Plot\\Chart\\ChartDataPoint',
            'SugarCraft\\Dashboard\\Plot\\Chart\\BubblePoint',
            'SugarCraft\\Dashboard\\Plot\\Chart\\OHLCPoint',
            'SugarCraft\\Dashboard\\Plot\\Chart\\Candlestick',
            'SugarCraft\\Dashboard\\Plot\\Chart\\FunnelStage',
            'SugarCraft\\Dashboard\\Plot\\Chart\\PartitionSegment',
            'SugarCraft\\Dashboard\\Plot\\Chart\\WaterfallItem',
            'SugarCraft\\Dashboard\\Plot\\Chart\\ChartRenderContext',
            // C3 — ProcRow telemetry family
            'SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcColumns',
            'SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcGraphTracker',
            'SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRow',
            'SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRowComposer',
            'SugarCraft\\Dashboard\\Plot\\ProcRow\\ProcRowPalette',
        ];
    }

    #[Test]
    public function testEveryRematerializedNameResolvesToItsOwnDashboardDeclaration(): void
    {
        $dashSrc = realpath(__DIR__ . '/../src') . '/';
        $names = self::rematerializedTypes();
        $this->assertCount(27, $names);

        foreach ($names as $fqn) {
            $this->assertTrue(class_exists($fqn), "missing type {$fqn}");
            $reflection = new \ReflectionClass($fqn);
            // A class_alias shim would reflect back the canonical name; a
            // re-materialized type must be its own declaration...
            $this->assertSame($fqn, $reflection->getName(), "{$fqn} is not its own declaration");
            // ...declared inside sugar-dashboard/src, not sugar-charts.
            $file = str_replace('\\', '/', (string) $reflection->getFileName());
            $this->assertStringStartsWith($dashSrc, $file, "{$fqn} declared outside dash src: {$file}");
        }
    }

    #[Test]
    public function testCanvasPointCarriesCoordinates(): void
    {
        $point = new CanvasPoint(3, 4);
        $this->assertSame(3, $point->x);
        $this->assertSame(4, $point->y);
    }

    #[Test]
    public function testAreaPointAndChartDataPointRoundTripFields(): void
    {
        $area = new AreaPoint('web', 12.5, 3.0);
        $this->assertSame('web', $area->label);
        $this->assertSame(12.5, $area->value);
        $this->assertSame(3.0, $area->y0);

        $data = new ChartDataPoint('db', 7.0);
        $this->assertSame('db', $data->label);
        $this->assertSame(7.0, $data->value);
    }

    #[Test]
    public function testOhlcPointFactoriesAndDerivedMaths(): void
    {
        $bull = OHLCPoint::bullish('T1', 10.0, 12.0, 9.0, 11.5);
        $this->assertTrue($bull->isBullish());
        $this->assertSame(3.0, $bull->range());
        $this->assertSame(1.5, $bull->bodySize());

        $bear = OHLCPoint::bearish('T2', 11.5, 12.0, 9.0, 10.0);
        $this->assertFalse($bear->isBullish());
    }

    #[Test]
    public function testWaterfallItemFactoriesKeepCanonicalEnumIdentity(): void
    {
        // WaterfallBarType deliberately stayed a class_alias shim, so the
        // dash spelling and the canonical enum are the SAME type; a case
        // built through the Dashboard name is canonical-identical.
        $item = WaterfallItem::total('sum', 42.0);
        $this->assertSame('sum', $item->label);
        $this->assertSame(42.0, $item->value);
        $this->assertSame(WaterfallBarType::Total, $item->type);
        $this->assertInstanceOf(\SugarCraft\Charts\Plot\Chart\WaterfallBarType::class, $item->type);
    }

    #[Test]
    public function testRingBufferPushesWrapsAndReports(): void
    {
        $buffer = new RingBuffer(3);
        $this->assertTrue($buffer->isEmpty());
        $buffer->push(1.0);
        $buffer->push(2.0);
        $buffer->push(3.0);
        $this->assertTrue($buffer->isFull());
        $buffer->push(4.0);
        $this->assertSame([2.0, 3.0, 4.0], $buffer->toArray());
        $this->assertSame(4.0, $buffer->latest());
        $this->assertSame(2.0, $buffer->oldest());
        $this->assertSame(3, $buffer->capacity());
    }

    #[Test]
    public function testGradient101ExpandsStopsToLookup(): void
    {
        $ramp = Gradient101::expand([Color::hex('#000000'), Color::hex('#FFFFFF')]);
        $this->assertCount(101, $ramp);
        $this->assertInstanceOf(Color::class, $ramp[0]);
        $this->assertSame('#000000', strtolower($ramp[0]->toHex()));
        $this->assertSame('#ffffff', strtolower($ramp[100]->toHex()));
    }

    #[Test]
    public function testSparklineRendersAndStaysACanonicalSizedItem(): void
    {
        $spark = Sparkline::new(10)->pushAll([1.0, 4.0, 2.0, 8.0, 5.0]);
        $rendered = $spark->render();
        $this->assertIsString($rendered);
        $this->assertNotSame('', $rendered);
        // Interface names stayed canonical shims: the dash copy still flows
        // into any slot typed against the canonical contract.
        $this->assertInstanceOf(SizedItem::class, $spark);
    }

    #[Test]
    public function testCanvasPixelRoundTripThroughRender(): void
    {
        $canvas = Canvas::new(8, 4)->setPixel(2, 1, 'x');
        $this->assertSame('x', $canvas->pixel(2, 1));
        $rendered = $canvas->render();
        $this->assertStringContainsString('x', $rendered);
        $this->assertInstanceOf(SizedItem::class, $canvas);
    }

    #[Test]
    public function testProcRowFactoryKeepsFieldsAndRefusesNonFinite(): void
    {
        $row = ProcRow::new(pid: 4242, name: 'php', cmd: 'php bin/x', threads: 3, user: 'my', cpu: 12.5, memPercent: 4.25);
        $this->assertSame(4242, $row->pid);
        $this->assertSame('php', $row->name);
        $this->assertSame(3, $row->threads);
        $this->assertSame(12.5, $row->cpu);
        $this->assertSame(4.25, $row->memPercent);

        $this->expectException(\InvalidArgumentException::class);
        ProcRow::new(pid: 1, name: 'x', cpu: NAN);
    }
}
