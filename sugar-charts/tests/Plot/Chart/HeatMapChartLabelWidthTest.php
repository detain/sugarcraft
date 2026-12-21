<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\HeatMapChart;
use SugarCraft\Core\Util\Width;

/**
 * Pins the HeatMapChart label slots to a CELL budget (findings
 * sugar-charts-009 / sugar-charts-008, seat sugar-charts-STEP-101).
 *
 * Both slots were `sprintf('%-Ns', mb_substr($label, 0, N, 'UTF-8'))`. That
 * pair is not width-aware twice over: `%-Ns` pads to N BYTES and
 * `mb_substr` cuts N CODEPOINTS, so '系列一' owned 6 cells where 'R2' owned
 * 2 and the two grid rows stopped sharing a left edge. The seat's probe
 * fixture is the pair of label sets below.
 */
final class HeatMapChartLabelWidthTest extends TestCase
{
    /** @var list<list<float>> */
    private const DATA = [[0.1, 0.5, 0.9], [0.8, 0.3, 0.6]];

    /** @var list<string> */
    private const WIDE_COLUMNS = ['日本', 'US', 'UK'];

    /** @var list<string> */
    private const WIDE_ROWS = ['系列一', 'R2'];

    /** @var list<string> */
    private const ASCII_COLUMNS = ['AB', 'CD', 'EF'];

    /** @var list<string> */
    private const ASCII_ROWS = ['GH', 'IJ'];

    /**
     * @param list<string> $columns
     * @param list<string> $rows
     */
    private static function chart(array $columns, array $rows): HeatMapChart
    {
        return HeatMapChart::new(self::DATA)
            ->withColumnLabels($columns)
            ->withRowLabels($rows);
    }

    /**
     * @param list<string> $lines
     * @return list<int>
     */
    private static function rowWidths(array $lines): array
    {
        return array_values(array_map(
            static fn(string $line): int => Width::of($line),
            // line 0 is the column-label header; the grid starts at line 1
            array_slice($lines, 1, count(self::DATA)),
        ));
    }

    public function testWideRowLabelsKeepEveryGridRowTheSameWidth(): void
    {
        $lines = explode("\n", self::chart(self::WIDE_COLUMNS, self::WIDE_ROWS)->render());
        $widths = self::rowWidths($lines);

        $this->assertSame(
            [$widths[0], $widths[0]],
            $widths,
            'every data row must occupy the same cell width whatever script its label is in'
        );
    }

    public function testLabelScriptDoesNotMoveAnyRowWidth(): void
    {
        $wide = explode("\n", self::chart(self::WIDE_COLUMNS, self::WIDE_ROWS)->render());
        $ascii = explode("\n", self::chart(self::ASCII_COLUMNS, self::ASCII_ROWS)->render());

        $this->assertSame(
            self::rowWidths($ascii),
            self::rowWidths($wide),
            'the CJK fixture must measure exactly what the ASCII fixture measures'
        );
        $this->assertSame(
            Width::of($ascii[0]),
            Width::of($wide[0]),
            'the column-label header must not widen with the label script either'
        );
    }

    public function testHeaderGutterAndSlotsHaveKnownCellGeometry(): void
    {
        $header = explode("\n", self::chart(self::WIDE_COLUMNS, self::WIDE_ROWS)->render())[0];

        // 4-cell row gutter + one 3-cell slot (2 cells of label + separator)
        // per column — the geometry a byte pad could never hold.
        $this->assertSame(4 + 3 * count(self::WIDE_COLUMNS), Width::of($header));
    }

    public function testWideLabelsAreCutToTheirSlotNotDropped(): void
    {
        $lines = explode("\n", self::chart(self::WIDE_COLUMNS, self::WIDE_ROWS)->render());

        $this->assertStringContainsString('日', $lines[0], 'the first CJK column label keeps its leading cell');
        $this->assertStringContainsString('US', $lines[0]);
        $this->assertStringContainsString('系', $lines[1], 'the first CJK row label keeps its leading cell');
        $this->assertStringContainsString('R2', $lines[2]);
    }
}
