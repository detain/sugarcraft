<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Foundation;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Foundation\Style;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Foundation\DivergingScale;

/**
 * Pins for the diverging scale: range sanity, the three bands around the
 * center, and the symmetric ramp swatch rule.
 */
final class DivergingScaleTest extends TestCase
{
    public function testForRangeRefusesInvertedAndEmptySpans(): void
    {
        foreach ([[10.0, 0.0], [5.0, 5.0]] as [$min, $max]) {
            try {
                DivergingScale::forRange($min, $max);
                self::fail('expected refusal for min=' . $min . ' max=' . $max);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('requires min < max', $exception->getMessage());
            }
        }
    }

    public function testCenterSitsAtTheMidpoint(): void
    {
        self::assertSame(5.0, DivergingScale::forRange(0.0, 10.0)->center());
        self::assertSame(-1.0, DivergingScale::forRange(-4.0, 2.0)->center());
    }

    public function testRangeAccessorsRoundTrip(): void
    {
        $scale = DivergingScale::forRange(-2.5, 7.5);

        self::assertSame(-2.5, $scale->min());
        self::assertSame(7.5, $scale->max());
    }

    public function testTheThreeBandsDefaultToRedNeutralGreen(): void
    {
        $scale = DivergingScale::forRange(0.0, 10.0);

        self::assertSame($scale->lowStyle(), $scale->styleFor(4.0));
        self::assertSame($scale->midStyle(), $scale->styleFor(5.0));
        self::assertSame($scale->highStyle(), $scale->styleFor(6.0));

        $red = new Style(foreground: Color::rgb(200, 0, 0));
        $green = new Style(foreground: Color::rgb(0, 200, 0));

        self::assertSame($red->toAnsi(), $scale->lowStyle()->toAnsi());
        self::assertSame($green->toAnsi(), $scale->highStyle()->toAnsi());
        self::assertSame('', $scale->midStyle()->toAnsi());
    }

    public function testValuesOnTheCenterEdgeStayNeutral(): void
    {
        $scale = DivergingScale::forRange(0.0, 10.0);

        self::assertSame($scale->midStyle(), $scale->styleFor(5.0 + 1e-10));
        self::assertSame($scale->midStyle(), $scale->styleFor(5.0 - 1e-10));
    }

    public function testOutsideValuesClampToTheirSide(): void
    {
        $scale = DivergingScale::forRange(0.0, 10.0);

        self::assertSame($scale->lowStyle(), $scale->styleFor(-100.0));
        self::assertSame($scale->highStyle(), $scale->styleFor(100.0));
    }

    public function testStyleWithersReplaceOnlyTheirSlot(): void
    {
        $scale = DivergingScale::forRange(0.0, 10.0);
        $blue = new Style(foreground: Color::rgb(0, 0, 255));
        $retired = $scale->withLowStyle($blue);

        self::assertSame($blue, $retired->lowStyle());
        self::assertSame($blue, $retired->styleFor(1.0));
        self::assertSame($scale->midStyle(), $retired->midStyle());
        self::assertSame($scale->highStyle(), $retired->highStyle());

        self::assertSame($scale->lowStyle(), $scale->styleFor(1.0), 'the original keeps its colors');
    }

    public function testRampSpreadsSymmetricallyAroundTheCenter(): void
    {
        $scale = DivergingScale::forRange(0.0, 10.0);
        $low = $scale->lowStyle();
        $mid = $scale->midStyle();
        $high = $scale->highStyle();

        self::assertSame([$low, $high], $scale->ramp(2));
        self::assertSame([$low, $mid, $high], $scale->ramp(3));
        self::assertSame([$low, $mid, $mid, $high], $scale->ramp(4));
        self::assertSame([$low, $low, $mid, $high, $high], $scale->ramp(5));
        self::assertSame([$low, $low, $mid, $mid, $high, $high], $scale->ramp(6));
    }

    public function testRampRefusesSingleStepAndSmaller(): void
    {
        $scale = DivergingScale::forRange(0.0, 10.0);

        foreach ([1, 0, -3] as $steps) {
            try {
                $scale->ramp($steps);
                self::fail('expected refusal for steps=' . $steps);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('at least 2 steps', $exception->getMessage());
            }
        }
    }
}
