<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Instruments;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\Sparkline as ChartSparkline;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Dashboard\Components\Instruments\Sparkline;

/**
 * The instrument delegates to the canonical charts sparkline; pins assert the
 * delegation contract and the window identity, never glyph bytes (glyph
 * selection is the charts seat's own pinned concern).
 */
final class SparklineTest extends TestCase
{
    public function testTheInstrumentCarriesTheSizedItemContract(): void
    {
        self::assertInstanceOf(SizedItem::class, Sparkline::new('cpu', 4));
    }

    public function testAnEmptyWindowRendersNothing(): void
    {
        self::assertSame('', Sparkline::new()->render());
    }

    public function testValuesAreForwardedToTheWrappedChart(): void
    {
        $delegate = Sparkline::new('cpu', 4)->withValues([1.0, 2.0]);

        self::assertSame(
            ChartSparkline::new(4)->pushAll([1.0, 2.0])->render(),
            $delegate->render(),
        );
    }

    public function testPushKeepsRollingSemanticsOfTheWrappedChart(): void
    {
        $delegate = Sparkline::new('cpu', 4)->push(1.0)->push(2.0);

        self::assertSame(
            ChartSparkline::new(4)->push(1.0)->push(2.0)->render(),
            $delegate->render(),
        );
    }

    public function testWithValuesReplacesTheWindowInsteadOfAccumulating(): void
    {
        $delegate = Sparkline::new('cpu', 4)->withValues([1.0, 2.0])->withValues([3.0, 4.0]);

        self::assertSame(
            ChartSparkline::new(4)->pushAll([3.0, 4.0])->render(),
            $delegate->render(),
        );
    }

    public function testSizingIsForwardedToTheWrappedChart(): void
    {
        $instrument = Sparkline::new('cpu', 4)->withValues([1.0, 2.0]);

        self::assertSame([4, 1], $instrument->innerSize());
        self::assertSame(
            ChartSparkline::new(2)->pushAll([1.0, 2.0])->render(),
            $instrument->withWidth(2)->render(),
        );
    }

    public function testDerivationsLeaveTheOriginalInstanceAlone(): void
    {
        $original = Sparkline::new('cpu', 4);
        $moved = $original->push(1.0);

        self::assertSame('', $original->render());
        self::assertSame(ChartSparkline::new(4)->push(1.0)->render(), $moved->render());
    }

    public function testTheTitleIsPureIdentity(): void
    {
        $untitled = Sparkline::new()->push(1.0);
        $titled = $untitled->withTitle('cpu');

        self::assertSame('', $untitled->title());
        self::assertSame('cpu', $titled->title());
        self::assertSame($untitled->render(), $titled->render());
    }
}
