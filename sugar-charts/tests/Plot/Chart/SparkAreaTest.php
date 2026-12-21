<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\SparkArea;

/**
 * SC-DD02: SparkArea kept a write-only `$height` beside the `chartHeight` the
 * renderer paints, so `setSize()` changed nothing at all. The allocation now
 * lands on `chartHeight`.
 */
final class SparkAreaTest extends TestCase
{
    public function testSizerHeightAllocationReachesThePaintedChartHeight(): void
    {
        $area = SparkArea::new([1.0, 2.0, 3.0]);

        $this->assertSame([9, 2], $area->setSize(9, 2)->innerSize());
        $this->assertCount(
            2,
            explode("\n", $area->setSize(9, 2)->render()),
            'the painted row count follows the allocated height',
        );
    }

    public function testHeightAllocationIsClampedToThePaintableRange(): void
    {
        $area = SparkArea::new([1.0, 2.0, 3.0]);

        $this->assertSame([9, 4], $area->setSize(9, 99)->innerSize(), 'the ceiling is four rows');
        $this->assertSame([9, 1], $area->setSize(9, 0)->innerSize(), 'the floor is one row');
    }

    public function testWidthAllocationSurvivesTheHeightRebuild(): void
    {
        $sized = SparkArea::new([1.0, 2.0, 3.0])->withShowMinMax(true)->setSize(11, 4);

        $this->assertSame([11, 4], $sized->innerSize());
        $this->assertSame(
            4,
            $sized->withShowMinMax(false)->innerSize()[1],
            'a later wither rebuild keeps the height allocation',
        );
    }

    /** SC-DD02: the gradient knob shades the fill rows instead of one flat block. */
    public function testGradientArmShadesTheFillRows(): void
    {
        $area = SparkArea::new([1.0, 3.0, 2.0, 4.0]);
        $strip = static fn(string $s): string => (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);

        $gradient = explode("\n", $strip($area->render()));
        $solid = explode("\n", $strip($area->withGradient(false)->render()));

        $this->assertCount(count($solid), $gradient, 'the gradient arm paints the same rows');
        $this->assertNotSame($solid, $gradient, 'gradient and solid are observably different paints');
        $flat = implode('', $solid);
        $this->assertStringNotContainsString('▁', $flat, 'the solid arm keeps its flat block');
        $this->assertStringNotContainsString('▆', $flat);
        $ramped = implode('', $gradient);
        $this->assertStringContainsString('▁', $ramped, 'the gradient arm fades from a light top row');
        $this->assertStringContainsString('▆', $ramped, 'to a heavy bottom row');
        foreach ($gradient as $i => $row) {
            $this->assertSame(
                substr_count($solid[$i], '▄'),
                substr_count($row, '▁') + substr_count($row, '▂') + substr_count($row, '▃')
                    + substr_count($row, '▄') + substr_count($row, '▅') + substr_count($row, '▆')
                    + substr_count($row, '▇') + substr_count($row, '█'),
                "gradient row $i fills exactly where the solid one did",
            );
        }
    }}
