<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\BarChart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\BarChart\Bar;
use SugarCraft\Charts\BarChart\BarChart;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * sugar-charts-STEP-108 (sugar-charts-005, sugar-charts-006): BarChart
 * honesty under pressure.
 *
 * - 005: the width/height budget silently sliced the tail of an
 *   over-capacity series — 10 bars in an 8-cell chart looked exactly
 *   like a 10-bar chart that happened to fit. `hiddenBars()` now names
 *   the drop and `view()` prints a right-aligned `+N more` corner note.
 * - 006: an over-long data label was hard-cut by `Width::truncate()`,
 *   so `1234567` in a 3-cell column painted `123` — a plausible wrong
 *   number. The cure prefers the compact SI form (`1.2M`) and falls
 *   back to the bare marker `…`; an unmarked numeric prefix is never
 *   printed.
 *
 * Every pin here is written against the DEFECT as well as the cure:
 * revert the disclosure hunk and the note tests go red, revert the
 * truncation hunk and the label tests print `123` and go red.
 */
final class BarChartHonestyTest extends TestCase
{
    /** @return list<array{string, float}> */
    private static function tenBars(): array
    {
        $bars = [];
        for ($i = 1; $i <= 10; $i++) {
            $bars[] = ['B' . $i, (float) ($i * 3)];
        }

        return $bars;
    }

    /** Rows of a rendered chart with SGR stripped. */
    private static function rows(string $out): array
    {
        return explode("\n", Ansi::strip($out));
    }

    // ─── sugar-charts-005: hidden-bar disclosure ────────────────────────

    public function testHiddenBarsIsNullWhenEveryBarFits(): void
    {
        $chart = BarChart::new([['a', 1.0], ['b', 2.0]], 10, 3);

        self::assertNull($chart->hiddenBars(), 'a chart that renders all its bars must not claim a drop');
        self::assertStringNotContainsString('more', $chart->view(), 'the note leaked into a fitting chart');
    }

    public function testHiddenBarsCountsTheVerticalTail(): void
    {
        // 8 cells, gap 0 at capacity → 8 bars render, 2 are sliced.
        $chart = BarChart::new(self::tenBars(), 8, 6);

        self::assertSame(2, $chart->hiddenBars());
    }

    public function testVerticalCapacitySliceDisclosesItsCount(): void
    {
        // Acceptance pin: 10 bars in an 8×6 chart — the hidden count is
        // visible in the output, not just reachable through the accessor.
        $rows = self::rows(BarChart::new(self::tenBars(), 8, 6)->view());

        self::assertSame(' +2 more', $rows[count($rows) - 1], 'capacity note is not the closing row');
        self::assertSame('BBBBBBBB', $rows[count($rows) - 2], 'the note displaced the label row');
        foreach ($rows as $row) {
            self::assertLessThanOrEqual(8, Width::of($row), "note row overruns the frame: [{$row}]");
        }
    }

    public function testHiddenBarsAgreesWithTheRenderedLabelRow(): void
    {
        // The accessor and the renderer are one budget: the label row
        // carries exactly count(bars) − hiddenBars() bars, at widths
        // where the slice does and does not fire.
        foreach ([8, 12, 20] as $w) {
            $chart = BarChart::new(self::tenBars(), $w, 6);
            $rows  = self::rows($chart->view());
            // The note row closes the frame only when something hid.
            $label = $rows[count($rows) - ($chart->hiddenBars() === null ? 1 : 2)];

            self::assertSame(
                10 - ($chart->hiddenBars() ?? 0),
                substr_count($label, 'B'),
                "hiddenBars() drifted from the render at width $w"
            );
        }
    }

    public function testCompactNoteFormWhenMoreDoesNotFit(): void
    {
        // 5 bars in a 3-cell chart: `+2 more` is 7 cells wide, so the
        // note degrades to `+2` rather than overflowing the frame.
        $five  = [['a', 1.0], ['b', 2.0], ['c', 3.0], ['d', 4.0], ['e', 5.0]];
        $rows = self::rows(BarChart::new($five, 3, 4)->view());

        self::assertSame(' +2', $rows[count($rows) - 1]);
    }

    public function testAccessorStaysHonestWhenEvenTheCompactNoteCannotFit(): void
    {
        // 1 cell wide: `+9` cannot be painted, and a note wider than the
        // chart would be its own overflow — so no note row, but the
        // accessor still names the loss.
        $chart = BarChart::new(self::tenBars(), 1, 4);

        self::assertSame(9, $chart->hiddenBars());
        self::assertStringNotContainsString('+', $chart->view());
    }

    public function testHorizontalCapacityDisclosesItsCount(): void
    {
        // Acceptance pin, horizontal path: one row per bar, so the
        // height is the capacity — 10 bars in a 4-row chart hide 6.
        $chart = BarChart::new(self::tenBars(), 20, 4)->withHorizontal();
        $rows  = self::rows($chart->view());

        self::assertSame(6, $chart->hiddenBars());
        self::assertSame('             +6 more', $rows[count($rows) - 1]);
    }

    public function testHorizontalFullCapacityCarriesNoNote(): void
    {
        $chart = BarChart::new([['a', 1.0], ['b', 2.0]], 20, 2)->withHorizontal();

        self::assertNull($chart->hiddenBars());
        self::assertCount(2, self::rows($chart->view()));
    }

    // ─── sugar-charts-006: data-label truncation ────────────────────────

    public function testWideValueLabelTakesTheCompactSIForm(): void
    {
        // Acceptance pin: 1234567 in a 12-wide chart — two bars put the
        // column at 5 cells, too narrow for `1234567`, roomy for `1.2M`.
        $chart = BarChart::new([new Bar('A', 1234567.0), new Bar('B', 900.0)], 12, 4)->withDataLabels();
        $top   = self::rows($chart->view())[0];

        self::assertStringContainsString('1.2M', $top);
        self::assertStringNotContainsString('123', $top, 'unmarked numeric prefix shipped instead of the SI form');
    }

    public function testNarrowValueLabelDegradesToTheMarkerAlone(): void
    {
        // 4 bars in 12 cells → 2-cell columns: even `1.2M` cannot fit,
        // so the cell prints `…` alone — never a truncated number.
        $chart = BarChart::new(
            [new Bar('A', 1234567.0), new Bar('B', 900.0), new Bar('C', 5.0), new Bar('D', 7.0)],
            12,
            4
        )->withDataLabels();
        $top = self::rows($chart->view())[0];

        self::assertSame('…  …  5  7', $top);
    }

    public function testCustomFormatterTextIsNeverRewrittenToSI(): void
    {
        // The caller owns the formatter's bytes: an over-long custom
        // label degrades to the marker, it does not get reformatted.
        $chart = BarChart::new([new Bar('A', 1234567.0), new Bar('B', 900.0)], 12, 4)
            ->withDataLabels()
            ->withDataLabelFormatter(static fn(Bar $b, int $i): string => sprintf('%.0f', $b->value));
        $top = self::rows($chart->view())[0];

        self::assertStringContainsString('…', $top);
        self::assertStringNotContainsString('1.2M', $top, 'the renderer overrode the caller-owned formatter');
        self::assertStringNotContainsString('123', $top);
    }

    public function testHorizontalValueLabelTakesTheCompactSIForm(): void
    {
        // Acceptance pin, horizontal path: B's bar leaves a 3-cell
        // budget; `1000000` does not fit, `1M` does.
        $rows = self::rows(BarChart::new(
            [new Bar('A', 1234567.0), new Bar('B', 1000000.0)],
            20,
            3
        )->withHorizontal()->withShowLabels(false)->withDataLabels()->view());

        self::assertStringEndsWith(' 1M', $rows[1]);
        self::assertStringNotContainsString('100', $rows[1], 'unmarked numeric prefix on the horizontal path');
    }

    public function testHorizontalValueLabelDegradesToTheMarker(): void
    {
        // 18 of 20 cells painted → room 1: `1111110` and even `1.1M`
        // cannot fit, so the trailing token is `…` alone.
        $rows = self::rows(BarChart::new(
            [new Bar('A', 1234567.0), new Bar('B', 1111110.0)],
            20,
            3
        )->withHorizontal()->withShowLabels(false)->withDataLabels()->view());

        self::assertStringEndsWith(' …', $rows[1]);
        self::assertStringNotContainsString('111', $rows[1]);
    }

    public function testFittingValueLabelsAreUntouched(): void
    {
        // The cure must not spend a cell on a label that already fits.
        $chart = BarChart::new([new Bar('A', 42.0), new Bar('B', 7.5)], 20, 4)->withDataLabels();
        $top   = self::rows($chart->view())[0];

        self::assertStringContainsString('42', $top);
        self::assertStringContainsString('7.5', $top);
        self::assertStringNotContainsString('…', $top);
    }
}
