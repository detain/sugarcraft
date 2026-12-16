<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use SugarCraft\Charts\Plot\Chart\Chart;
use SugarCraft\Charts\Plot\Chart\ChartDataPoint;
use PHPUnit\Framework\TestCase;

/**
 * sugar-charts-STEP-09 (SC-MM09) wiring pin: renderDeltaFrame() was swept
 * as a dead symbol but is WIRED, not deleted — render()'s docblock
 * advertises that streaming hosts thread a ChartRenderContext through it,
 * which only holds once the method is public and callable without
 * reflection. These pins drive that advertised public call shape: the
 * chart-area dimensions default to the instance's own getters, so a host
 * passes only the frame bytes and the threaded context.
 */
final class ChartDeltaFrameWiringTest extends TestCase
{
    private function chart(int $valueA = 5): Chart
    {
        return Chart::new([
            new ChartDataPoint('A', $valueA),
            new ChartDataPoint('B', 3),
        ])->setSize(40, 15);
    }

    public function testFirstPublicFrameIsTheFullRender(): void
    {
        $chart = $this->chart();

        [$frame, $context] = $chart->renderDeltaFrame($chart->render());

        $this->assertSame($chart->render(), $frame, 'no history threaded: first frame emits full');
        $this->assertNotNull($context->previousFrame, 'the returned context carries the stored frame');
    }

    public function testThreadedSecondFrameIsADeltaSmallerThanTheFullFrame(): void
    {
        $chart = $this->chart();
        [$full, $context] = $chart->renderDeltaFrame($chart->render());

        [$delta, $next] = $chart->withDataPoints([
            new ChartDataPoint('A', 6),
            new ChartDataPoint('B', 3),
        ])->renderDeltaFrame($this->chart(6)->render(), context: $context);

        $this->assertLessThan(strlen($full), strlen($delta), 'threaded frame 2 is a delta');
        $this->assertNotNull($next->previousFrame, 'the chain keeps exactly one frame of history');
    }

    public function testExplicitDimensionsStillMatchTheDefaultedOnes(): void
    {
        $chart = $this->chart();
        $output = $chart->render();

        [$autoFrame, $autoCtx] = $chart->renderDeltaFrame($output);
        [$explicitFrame, $explicitCtx] = $chart->renderDeltaFrame(
            $output,
            (new \ReflectionMethod(Chart::class, 'getChartWidth'))->invoke($chart),
            (new \ReflectionMethod(Chart::class, 'getChartHeight'))->invoke($chart),
        );

        $this->assertSame($autoFrame, $explicitFrame, 'defaulted dims equal the instance getters');
        $this->assertSame($autoCtx->prevWidth, $explicitCtx->prevWidth);
        $this->assertSame($autoCtx->prevHeight, $explicitCtx->prevHeight);
    }
}
