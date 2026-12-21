<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Graph\Graph;
use SugarCraft\Charts\Plot\Graph\GraphType;

final class GraphTest extends TestCase
{
    public function testNewCreatesDefaultInstance(): void
    {
        $graph = Graph::new();
        $this->assertInstanceOf(Graph::class, $graph);
    }

    public function testSetSizeReturnsSizerInterface(): void
    {
        $graph = Graph::new();
        $result = $graph->setSize(60, 20);
        $this->assertInstanceOf(\SugarCraft\Charts\Plot\Foundation\Sizer::class, $result);
    }

    public function testRenderReturnsNonEmptyString(): void
    {
        $graph = Graph::new()->setSize(60, 20);
        $rendered = $graph->render();
        $this->assertNotEmpty($rendered);
    }

    public function testRenderContainsBorderCharacters(): void
    {
        $graph = Graph::new()->setSize(60, 20);
        $rendered = $graph->render();
        $this->assertStringContainsString('╭', $rendered);
        $this->assertStringContainsString('╮', $rendered);
        $this->assertStringContainsString('╰', $rendered);
        $this->assertStringContainsString('╯', $rendered);
    }

    public function testWithData(): void
    {
        $graph = Graph::new();
        $result = $graph->withData([10, 20, 30, 40, 50]);
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testWithSeries(): void
    {
        $graph = Graph::new();
        $result = $graph->withSeries('Series 1', [10, 20, 30]);
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testWithLabels(): void
    {
        $graph = Graph::new();
        $result = $graph->withLabels(['Jan', 'Feb', 'Mar', 'Apr']);
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testWithValueRange(): void
    {
        $graph = Graph::new();
        $result = $graph->withValueRange(0, 100);
        $this->assertInstanceOf(Graph::class, $result);
    }

    // ─── D-93 (finding sugar-dashboard-185): range footguns ───────

    public function testWithValueRangeRejectsInvertedWindow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/inverted/');
        Graph::new()->withValueRange(100, 0);
    }

    public function testManualWindowSurvivesLaterSeries(): void
    {
        // The auto-rescale used to run inside withSeries and overwrite the
        // explicit window (including its +10% max padding arithmetic).
        $graph = Graph::new()->withValueRange(0, 10)->withSeries('a', [0, 500, 1000]);

        $ref = new \ReflectionProperty(Graph::class, 'maxValue');
        $this->assertSame(10.0, $ref->getValue($graph));

        $auto = Graph::new()->withSeries('a', [0, 500, 1000]);
        $this->assertEqualsWithDelta(1100.0, $ref->getValue($auto), 0.001);
    }

    public function testWithShowGrid(): void
    {
        $graph = Graph::new();
        $result = $graph->withShowGrid(false);
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testWithShowLegend(): void
    {
        $graph = Graph::new();
        $result = $graph->withShowLegend(false);
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testWithGraphType(): void
    {
        $graph = Graph::new();
        $result = $graph->withGraphType(GraphType::Bar);
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testWithStyle(): void
    {
        $graph = Graph::new();
        $result = $graph->withStyle('bold');
        $this->assertInstanceOf(Graph::class, $result);
    }

    public function testGetInnerSize(): void
    {
        $graph = Graph::new()->setSize(60, 20);
        $size = $graph->innerSize();
        $this->assertIsArray($size);
        $this->assertCount(2, $size);
        $this->assertEquals(60, $size[0]);
        $this->assertEquals(20, $size[1]);
    }

    public function testSmallDimensionsReturnEmpty(): void
    {
        $graph = Graph::new()->setSize(5, 5);
        $rendered = $graph->render();
        $this->assertSame('', $rendered);
    }

    /**
     * D-06 (CRITICAL): the six style withers rebuilt the object through
     * `new self(ctor-only)`, silently dropping every accumulated state — data,
     * series, labels, size, min/max, grid/legend flags. A card built as
     * Graph::new()->withData(...)->withSeries(...)->withLineColor(...) rendered
     * an EMPTY chart. Each wither must now carry the whole object forward:
     * legend entry and axis labels survive every one of them.
     */
    public function testStyleWithersPreserveAccumulatedState(): void
    {
        $base = Graph::new()
            ->setSize(60, 20)
            ->withData([10.0, 40.0, 70.0, 25.0])
            ->withLabels(['jan', 'feb', 'mar', 'apr'])
            ->withSeries('cpu', [5.0, 50.0, 90.0, 30.0]);

        $variants = [
            'withGraphType' => $base->withGraphType(GraphType::Bar),
            'withLineColor' => $base->withLineColor(\SugarCraft\Core\Util\Color::hex('#F38BA8')),
            'withGridColor' => $base->withGridColor(\SugarCraft\Core\Util\Color::hex('#A6E3A1')),
            'withTextColor' => $base->withTextColor(\SugarCraft\Core\Util\Color::hex('#CDD6F4')),
            'withBackgroundColor' => $base->withBackgroundColor(\SugarCraft\Core\Util\Color::hex('#11111B')),
            'withStyle' => $base->withStyle('bold'),
        ];

        foreach ($variants as $name => $graph) {
            $rendered = $graph->render();
            $this->assertStringContainsString('◆ cpu', $rendered, "{$name} dropped the series");
            $this->assertStringContainsString('jan', $rendered, "{$name} dropped the labels");
            $this->assertStringContainsString('●', $rendered, "{$name} dropped the plot");
            $this->assertSame([60, 20], $graph->innerSize(), "{$name} dropped the size");
        }
    }

    /** D-06: color-only withers change NOTHING but the SGR — geometry stays byte-identical. */
    public function testColorWithersLeaveGeometryIdentical(): void
    {
        $base = Graph::new()
            ->setSize(60, 20)
            ->withData([10.0, 40.0, 70.0, 25.0])
            ->withSeries('cpu', [5.0, 50.0, 90.0, 30.0]);

        $plain = self::stripSgr($base->render());
        $colored = self::stripSgr(
            $base
                ->withLineColor(\SugarCraft\Core\Util\Color::hex('#F38BA8'))
                ->withGridColor(\SugarCraft\Core\Util\Color::hex('#A6E3A1'))
                ->withTextColor(\SugarCraft\Core\Util\Color::hex('#F9E2AF'))
                ->withBackgroundColor(\SugarCraft\Core\Util\Color::hex('#11111B'))
                ->render()
        );
        $this->assertSame($plain, $colored);
    }

    /** D-06: the ctor fields are plain privates — immutability must hold from the outside. */
    public function testStyleFieldsRemainExternallyWriteProtected(): void
    {
        $graph = Graph::new();
        $this->expectException(\Error::class);
        /** @phpstan-ignore-next-line intentional external write */
        $graph->style = 'double';
    }

    private static function stripSgr(string $rendered): string
    {
        return (string) preg_replace('/\x1b\[[0-9;]*m/', '', $rendered);
    }

    /** SC-DD02: each graphType arm paints differently off the same data. */
    public function testGraphTypeArmsPaintDistinctly(): void
    {
        $base = Graph::new()->setSize(40, 10)->withData([10.0, 90.0]);
        $strip = static fn(string $s): string => (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);

        $line = $strip($base->render());
        $this->assertSame(1, substr_count($line, '●'), 'line paints the marker only');
        $this->assertStringNotContainsString('█', $line);
        $this->assertStringNotContainsString('▄', $line);

        $bar = $strip($base->withGraphType(GraphType::Bar)->render());
        $this->assertStringContainsString('█', $bar, 'bar fills a block column under the marker');

        $area = $strip($base->withGraphType(GraphType::Area)->render());
        $this->assertStringContainsString('▄', $area, 'area fills under the marker');

        $scatter = $strip($base->withGraphType(GraphType::Scatter)->render());
        $this->assertStringContainsString('○', $scatter, 'scatter marks points with open circles');
        $this->assertStringNotContainsString('●', $scatter);
    }

    /** SC-DD02: maxDataPoints windows the painted series to its newest tail. */
    public function testMaxDataPointsWindowsToTheNewestSamples(): void
    {
        $base = Graph::new()->setSize(40, 10)->withData([10.0, 20.0, 90.0]);
        $strip = static fn(string $s): string => (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);

        // Three samples spread across the plot: two markers land visibly
        // (the first column is underneath the Y-axis label), one with the
        // window narrowed to the last two.
        $this->assertSame(2, substr_count($strip($base->render()), '●'));

        $capped = new Graph(maxDataPoints: 2);
        $capped = $capped->setSize(40, 10)->withData([10.0, 20.0, 90.0]);
        $this->assertSame(1, substr_count($strip($capped->render()), '●'), 'the dropped head sample leaves the frame');

        // The axis keeps spanning the full data set (10..90 + padding = 98),
        // so the window cannot rescale the values it still shows.
        $this->assertStringContainsString('98.0', $strip($capped->render()));
    }

    /** SC-DD02: the graphType wiring needed a true baseline — the axis flip is gone. */
    public function testHighValuesPlotTowardTheTopRow(): void
    {
        $lines = explode("\n", (string) preg_replace('/\x1b\[[0-9;]*m/', '', Graph::new()->setSize(40, 10)->withData([0.0, 100.0])->render()));
        // Content rows start at index 1; the maxVal label row is the first.
        $markerRow = -1;
        for ($i = 1; $i < count($lines) - 1; $i++) {
            if (str_contains($lines[$i], '●')) {
                $markerRow = $i;
                break;
            }
        }
        $this->assertSame(1, $markerRow, 'the 100.0 sample lands on the top content row (110.0)');
    }}
