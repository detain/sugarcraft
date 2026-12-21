<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\SparklineBar;

/**
 * E731 round-85: SparklineBar carried no tests at all; this file pins the
 * resampling and width-resolution helpers it shares with SparklineArea
 * sibling via the SparklineScaling trait.
 */
final class SparklineBarTest extends TestCase
{
    public function testSparklineBarNormalizationArmsThroughSparklineScaling(): void
    {
        $resample = new \ReflectionMethod(SparklineBar::class, 'normalizeData');

        $up = SparklineBar::new([0.0, 1.0]);
        $this->assertSame([0.0, 1.0 / 3, 2.0 / 3, 1.0], $resample->invoke($up, 4));

        $down = SparklineBar::new([0.0, 1.0, 2.0, 3.0]);
        $this->assertSame([0.0, 2.0], $resample->invoke($down, 2));

        $exact = SparklineBar::new([5.0, 6.0]);
        $this->assertSame([5.0, 6.0], $resample->invoke($exact, 2));

        $this->assertSame([], $resample->invoke(SparklineBar::new([]), 4));
    }

    public function testSparklineBarWidthFallbackLegsThroughSparklineScaling(): void
    {
        $three = [1.0, 5.0, 3.0];
        $countLeg = SparklineBar::new($three)->render();
        $this->assertSame(
            $countLeg,
            SparklineBar::new($three)->withWidth(3)->render(),
            'a widthConstraint equal to the data count renders the count leg exactly'
        );
        $this->assertSame(
            $countLeg,
            SparklineBar::new($three)->setSize(3, 8)->render(),
            'an explicit size equal to the data count renders the count leg exactly'
        );
        $this->assertNotSame(
            $countLeg,
            SparklineBar::new($three)->withWidth(8)->render(),
            'a wider constraint upsamples the series'
        );
    }

    /**
     * SC-DD02: `setSize()` used to drop its height argument into a
     * write-only `$sizerHeight`; the bar series now reports the allocated
     * height through `innerSize()`.
     */
    public function testSizerHeightAllocationReachesTheLiveHeightStore(): void
    {
        $bar = SparklineBar::new([1.0, 2.0, 3.0]);

        // width 3 with the default one-cell gap separator between bars.
        $this->assertSame([5, 6], $bar->setSize(3, 6)->innerSize());
        $this->assertSame([5, 8], $bar->setSize(3, 8)->innerSize());
    }
}
