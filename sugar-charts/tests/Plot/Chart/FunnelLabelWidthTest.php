<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\Funnel;
use SugarCraft\Charts\Plot\Chart\FunnelStage;
use SugarCraft\Core\Util\Width;

/**
 * Pins the Funnel stage label slot to a CELL budget (finding
 * sugar-charts-008, seat sugar-charts-STEP-101).
 *
 * `renderFunnelMiddle()` budgeted half the row with
 * `mb_substr($label, 0, $contentWidth / 2, 'UTF-8')` and then centred the
 * assembled run with `mb_strlen()` — codepoints both times, so a CJK label
 * was handed twice the cells it was allotted and the stage row overflowed
 * the frame drawn around it. At the default 50 columns the first stage owns
 * a 46-cell box whose middle row is 1 + 2 + 1 + 42 + 1 + 2 + 1 = 50 cells;
 * that row must measure 50 whatever script its labels are in.
 */
final class FunnelLabelWidthTest extends TestCase
{
    /** The default funnel is 50 columns wide; the first stage fills it. */
    private const MIDDLE_ROW_CELLS = 50;

    /**
     * @param list<string> $labels
     *
     * @return list<string>
     */
    private static function lines(array $labels): array
    {
        $funnel = Funnel::new([
            new FunnelStage($labels[0], 1000),
            new FunnelStage($labels[1], 500),
        ]);

        return explode("\n", $funnel->render());
    }

    /**
     * @param list<string> $lines
     *
     * @return list<int>
     */
    private static function widths(array $lines): array
    {
        return array_values(array_map(static fn(string $l): int => Width::of($l), $lines));
    }

    public function testEveryRowWidthIsIndependentOfTheLabelScript(): void
    {
        $ascii = self::lines(['Visitors', 'Leads']);
        $wide = self::lines(['訪問者', '加入者']);

        $this->assertCount(count($ascii), $wide);
        $this->assertSame(
            self::widths($ascii),
            self::widths($wide),
            'a CJK stage label must not push its row past the frame the ASCII one sat in'
        );
    }

    public function testWidestStageMiddleRowFillsItsFrameExactly(): void
    {
        foreach ([['Visitors', 'Leads'], ['訪問者', '加入者']] as $labels) {
            $lines = self::lines($labels);
            $this->assertSame(self::MIDDLE_ROW_CELLS, Width::of($lines[2]), 'stage 1 middle row');
        }
    }

    public function testWideLabelIsCutToTheCellBudgetNotTheCodepointBudget(): void
    {
        // Stage 1 is 46 cells wide, so the label owns intdiv(46 - 4, 2) = 21
        // cells. 10 runes = 20 cells fit; 11 runes = 22 do not. The old
        // mb_substr cut kept 12 runes because it counted 12 < 21.
        $lines = self::lines([str_repeat('日', 12), 'Leads']);

        $this->assertStringNotContainsString(str_repeat('日', 11), $lines[2], 'the cut is in cells, not codepoints');
        $this->assertStringContainsString(str_repeat('日', 10), $lines[2], 'the widest whole-cell prefix is kept');
        $this->assertSame(self::MIDDLE_ROW_CELLS, Width::of($lines[2]), 'and the row still closes on its frame');
    }

    public function testWideLabelStillRidesTheStageColours(): void
    {
        $lines = self::lines(['訪問者', '加入者']);

        $this->assertStringContainsString('訪問者', $lines[2]);
        $this->assertMatchesRegularExpression('/\x1b\[/', $lines[2], 'the stage colours still ride the row');
    }
}
