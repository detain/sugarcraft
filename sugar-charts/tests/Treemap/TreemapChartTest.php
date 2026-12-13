<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Treemap;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Support\UntrustedText;
use SugarCraft\Charts\Treemap\TreemapChart;
use SugarCraft\Core\Util\Width;

use function array_map;
use function array_sum;
use function explode;
use function str_repeat;

final class TreemapChartTest extends TestCase
{
    /** @param list<array{label: string, value: int|float}> $items */
    private static function widths(array $items): array
    {
        return array_map(
            static fn(array $tile): int => $tile['w'],
            TreemapChart::new($items, 40, 10)->layout(),
        );
    }

    public function testTheLargestRemainderSplitConservesTheCanvasWidth(): void
    {
        $tiles = TreemapChart::new([
            ['label' => 'a', 'value' => 1],
            ['label' => 'b', 'value' => 1],
            ['label' => 'c', 'value' => 1],
        ], 10, 4)->layout();

        // exact 3.33.. each: floors [3,3,3], the one leftover cell rides the
        // FIRST tie (input order) — the load-bearing leg of apportionment.
        $this->assertSame([4, 3, 3], array_map(static fn(array $t): int => $t['w'], $tiles));
        $this->assertSame([0, 4, 7], array_map(static fn(array $t): int => $t['x'], $tiles));
        $this->assertSame(10, array_sum(array_map(static fn(array $t): int => $t['w'], $tiles)));
        foreach ($tiles as $tile) {
            $this->assertSame(0, $tile['y'], 'sliced columns start at the top');
            $this->assertSame(4, $tile['h'], 'every tile spans the full height');
        }
    }

    public function testEqualWeightsOnDivisibleWidthSplitEvenly(): void
    {
        $tiles = TreemapChart::new([
            ['label' => 'a', 'value' => 5],
            ['label' => 'b', 'value' => 5],
            ['label' => 'c', 'value' => 5],
            ['label' => 'd', 'value' => 5],
        ], 8, 2)->layout();

        $this->assertSame([2, 2, 2, 2], array_map(static fn(array $t): int => $t['w'], $tiles));
    }

    public function testTilesPreserveInputOrderAndCarryTheirData(): void
    {
        $tiles = TreemapChart::new([
            ['label' => 'alpha', 'value' => 3],
            ['label' => 'beta', 'value' => 1],
        ], 8, 5)->layout();

        $this->assertSame(['alpha', 'beta'], array_map(static fn(array $t): string => $t['label'], $tiles));
        $this->assertSame([3.0, 1.0], array_map(static fn(array $t): float => (float) $t['value'], $tiles));
        $this->assertSame([6, 2], array_map(static fn(array $t): int => $t['w'], $tiles));
    }

    public function testNonPositiveValuesAreDroppedAndWidthsRenormalise(): void
    {
        $tiles = TreemapChart::new([
            ['label' => 'live', 'value' => 1],
            ['label' => 'dead', 'value' => 0],
            ['label' => 'gone', 'value' => -4],
        ], 6, 3)->layout();

        $this->assertCount(1, $tiles, 'only the positive item survives');
        $this->assertSame('live', $tiles[0]['label']);
        $this->assertSame(6, $tiles[0]['w'], 'the survivor takes the whole canvas');

        $this->assertSame([], TreemapChart::new([
            ['label' => 'a', 'value' => 0],
        ], 9, 3)->layout());
    }

    public function testZeroWidthCanvasLaysOutNothing(): void
    {
        $chart = TreemapChart::new([['label' => 'a', 'value' => 1]], 0, 5);
        $this->assertSame([], $chart->layout());
        $this->assertSame('', $chart->view());
    }

    public function testMoreColumnsThanCellsStarveLaterTilesToZeroWidth(): void
    {
        $tiles = TreemapChart::new([
            ['label' => 'a', 'value' => 1],
            ['label' => 'b', 'value' => 1],
            ['label' => 'c', 'value' => 1],
        ], 2, 3)->layout();

        // floors [0,0,0], remainder 2 to fracs (all tie, input order): [1,1,0]
        $this->assertSame([1, 1, 0], array_map(static fn(array $t): int => $t['w'], $tiles));
        $this->assertSame(0, $tiles[2]['w'], 'the starved tile contributes no column at all');
    }

    public function testThePaintRanksBlockGlyphsByValueAndTruncatesLabelsToColumns(): void
    {
        $view = TreemapChart::new([
            ['label' => 'small', 'value' => 1],
            ['label' => 'big', 'value' => 3],
        ], 8, 3)->view();
        $lines = explode("\n", $view);

        $this->assertCount(3, $lines, 'one line per height row');
        // widths [2,6]; value ranks: big='█' (3), small='▓' (1). Row 0 carries
        // each label cell-truncated into its own column band, space-padded:
        // 'sm' + 'big   ' (the bands abut with no separator).
        $this->assertSame('smbig   ', $lines[0]);
        $this->assertSame('▓▓██████', $lines[1]);
        $this->assertSame('▓▓██████', $lines[2]);
    }

    public function testLabelsAreSweptForUntrustedBytesLikeEveryOtherIngress(): void
    {
        $hostile = "ok\0\x01bell";
        $tiles = TreemapChart::new([['label' => $hostile, 'value' => 1]], 6, 2)->layout();

        $this->assertSame(UntrustedText::guard($hostile), $tiles[0]['label']);
    }

    public function testMalformedItemsThrowLoudly(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('each treemap item needs a string label and a numeric value');
        /** @phpstan-ignore-next-line intentionally wrong shape */
        TreemapChart::new([['label' => 12, 'value' => 1]], 6, 2);
    }

    public function testNegativeDimensionsThrow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TreemapChart::new([['label' => 'a', 'value' => 1]], -1, 4);
    }

    public function testTheLayoutIsDeterministicAndSettersAreImmutable(): void
    {
        $items = [
            ['label' => 'a', 'value' => 7],
            ['label' => 'b', 'value' => 5],
            ['label' => 'c', 'value' => 4],
        ];
        $chart = TreemapChart::new($items, 11, 4);

        $this->assertSame($chart->layout(), $chart->layout(), 'two solves agree byte for byte');
        $before = $chart->layout();
        $grown = $chart->withItems([...$items, ['label' => 'd', 'value' => 9]]);
        $this->assertNotSame($chart, $grown);
        $this->assertSame($before, $chart->layout(), 'the original is untouched');
        $this->assertSame($chart->items, TreemapChart::new($items, 40, 10)->items);
        $this->assertNotSame($chart, $chart->withSize(12, 5));
    }

    public function testEveryPaintedLineFitsTheCanvasCells(): void
    {
        $chart = TreemapChart::new([
            ['label' => 'alpha', 'value' => 3],
            ['label' => 'beta gamma', 'value' => 2],
            ['label' => 'd', 'value' => 5],
        ], 7, 3)->view();

        foreach (explode("\n", $chart) as $line) {
            $this->assertLessThanOrEqual(7, Width::of($line));
        }
    }

    private function failTopRow(string $actual): string
    {
        $this->fail("unexpected top row label band: {$actual}");

        return $actual;
    }
}
