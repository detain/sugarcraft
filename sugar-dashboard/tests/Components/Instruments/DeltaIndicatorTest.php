<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Instruments;

use SugarCraft\Charts\Plot\Foundation\Style;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Components\Instruments\DeltaIndicator;
use PHPUnit\Framework\TestCase;

final class DeltaIndicatorTest extends TestCase
{
    public function testDirectionReadsTheThresholdBand(): void
    {
        self::assertSame('rise', DeltaIndicator::new(2.0, 1.0)->direction());
        self::assertSame('fall', DeltaIndicator::new(1.0, 2.0)->direction());
        self::assertSame('neutral', DeltaIndicator::new(1.0, 1.0)->direction());
        self::assertSame('neutral', DeltaIndicator::new(2.0, 1.0)->withNeutralThreshold(2.0)->direction());
        self::assertSame('rise', DeltaIndicator::new(3.5, 1.0)->withNeutralThreshold(2.0)->direction());
    }

    public function testPercentIsSignedAgainstTheAbsoluteBaseline(): void
    {
        self::assertSame(10.0, DeltaIndicator::new(110.0, 100.0)->percent());
        self::assertSame(-10.0, DeltaIndicator::new(90.0, 100.0)->percent());
        self::assertSame(10.0, DeltaIndicator::new(-9.0, -10.0)->percent());
        self::assertNull(DeltaIndicator::new(5.0, 0.0)->percent());
    }

    public function testRenderPairsGlyphWithPercent(): void
    {
        $plain = static fn (DeltaIndicator $indicator): string => str_replace(
            [$indicator->riseStyle()->toAnsi(), $indicator->fallStyle()->toAnsi(), Ansi::reset()],
            '',
            $indicator->render(),
        );

        self::assertSame('▲ +10.0%', $plain(DeltaIndicator::new(110.0, 100.0)));
        self::assertSame('▼ -10.0%', $plain(DeltaIndicator::new(90.0, 100.0)));
        self::assertSame('– 0.0%', $plain(DeltaIndicator::new(100.0, 100.0)));
        self::assertSame('▲ n/a', $plain(DeltaIndicator::new(5.0, 0.0)));
    }

    public function testNeutralWithinTheBandStillShowsItsSize(): void
    {
        $plain = str_replace(
            [Ansi::reset()],
            '',
            DeltaIndicator::new(2.0, 1.0)->withNeutralThreshold(2.0)->withNeutralStyle(null)->render(),
        );

        self::assertSame('– 100.0%', $plain);
    }

    public function testDefaultStylesWrapGreenRiseAndRedFall(): void
    {
        $rise = DeltaIndicator::new(2.0, 1.0);
        $fall = DeltaIndicator::new(1.0, 2.0);

        self::assertStringStartsWith($rise->riseStyle()->toAnsi(), $rise->render());
        self::assertStringEndsWith(Ansi::reset(), $rise->render());
        self::assertStringStartsWith($fall->fallStyle()->toAnsi(), $fall->render());
        self::assertNotSame($rise->riseStyle()->toAnsi(), $fall->fallStyle()->toAnsi());
    }

    public function testStyleSlotsAreOverridableAndClearable(): void
    {
        $bold = new Style(foreground: Color::rgb(1, 2, 3), bold: true);
        $indicator = DeltaIndicator::new(2.0, 1.0)->withRiseStyle($bold);

        self::assertStringStartsWith($bold->toAnsi(), $indicator->render());

        $bare = $indicator->withRiseStyle(null);
        self::assertStringNotContainsString("\x1b[", $bare->render());
        self::assertNull($bare->riseStyle());
    }

    public function testNeutralHasNoStyleByDefault(): void
    {
        self::assertNull(DeltaIndicator::new(1.0, 1.0)->neutralStyle());
        self::assertStringNotContainsString("\x1b[", DeltaIndicator::new(1.0, 1.0)->render());
    }

    public function testDerivationsAreImmutable(): void
    {
        $original = DeltaIndicator::new(1.0, 1.0);
        $moved = $original->withCurrent(9.0);

        self::assertSame(1.0, $original->current());
        self::assertSame(9.0, $moved->current());
        self::assertNotSame($original, $moved);

        $withBaseline = $original->withPrevious(4.0);
        self::assertSame(1.0, $original->previous());
        self::assertSame(4.0, $withBaseline->previous());
    }

    public function testNegativeThresholdRefuses(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        DeltaIndicator::new(1.0, 1.0)->withNeutralThreshold(-0.5);
    }

    public function testWidthIgnoresSgrBytes(): void
    {
        $indicator = DeltaIndicator::new(110.0, 100.0);

        self::assertSame(8, $indicator->width());
    }
}
