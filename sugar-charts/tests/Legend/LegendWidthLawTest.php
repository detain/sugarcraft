<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Legend;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\BarChart\BarChart;
use SugarCraft\Charts\Chart\Position;
use SugarCraft\Charts\Legend\Legend;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * SC-HH06 (covers sugar-charts-007/-013/-017): the legend width law.
 *
 * A declared width is honored with WHOLE items first — items that do not
 * fit are dropped behind a localized `+N more` disclosure — and a
 * per-item budget closed with an ellipsis marker applies only when not
 * even one whole item plus the disclosure fits. No silent mid-word hard
 * clip, no dropped item without disclosure. The composition choke point
 * (ChartExtras) plumbs the chart width into the legend, so it never
 * receives a pre-overflowed line — and no longer strips the swatch SGR
 * from rows that already fit.
 */
final class LegendWidthLawTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        foreach (['NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR'] as $key) {
            $this->envBackup[$key] = getenv($key);
        }
        // The composition pins below assert the swatch SGR survives the
        // merge; arm the ladder so a hostile CI env cannot suppress it.
        putenv('CLICOLOR_FORCE=1');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
    }

    /** @return list<array{label: string, color: string}> */
    private static function longSeries(): array
    {
        return [
            ['label' => 'Requests per second (p95)', 'color' => 'red'],
            ['label' => 'Requests per second (p99)', 'color' => 'blue'],
            ['label' => 'Requests per second (max)', 'color' => 'green'],
        ];
    }

    /** @return list<array{label: string, color: string}> */
    private static function shortSeries(): array
    {
        return [
            ['label' => 'Requests/sec (p95)', 'color' => 'red'],
            ['label' => 'Requests/sec (p99)', 'color' => 'blue'],
            ['label' => 'Requests/sec (max)', 'color' => 'green'],
        ];
    }

    public function testThreeSeriesAtThirtyWideKeepWholeItemsAndDiscloseTheRest(): void
    {
        $out = Legend::new(self::shortSeries())
            ->withPosition(Position::Top)
            ->withWidth(30)
            ->view();
        $plain = Ansi::strip($out);

        $this->assertLessThanOrEqual(30, Width::string($plain), 'the strip must fit the declared width');
        $this->assertStringContainsString('+2 more', $plain, 'dropped series are disclosed');
        $this->assertStringContainsString('Requests/sec (p95)', $plain, 'the kept item renders whole');
        $this->assertStringNotContainsString('Requests/sec (p99)', $plain, 'a dropped item is never partially painted');
        $this->assertStringNotContainsString('Requests per second (p9', $plain, 'no mid-word hard clip');
    }

    public function testBudgetBranchMarksTruncationAndStillDiscloses(): void
    {
        $out = Legend::new(self::longSeries())
            ->withPosition(Position::Top)
            ->withWidth(30)
            ->view();
        $plain = Ansi::strip($out);

        $this->assertLessThanOrEqual(30, Width::string($plain));
        $this->assertStringContainsString('+2 more', $plain, 'the two dropped series are still disclosed');
        $this->assertStringNotContainsString('Requests per second (p9', $plain, 'never the acceptance artifact');
        $this->assertStringEndsNotWith(' ', $plain, 'no dangling gap after the last painted cell');
        // The budgeted label ends on the ellipsis marker, not a hard cut.
        $this->assertMatchesRegularExpression('/…\s*\+2 more$/u', $plain, 'marked truncation ahead of the disclosure');
    }

    public function testFittingLegendIsByteIdenticalToTheUnboundedRender(): void
    {
        $items = self::shortSeries();
        // The three 20-cell items plus two gaps span 64 cells; 70 is a
        // declared width they all fit into untouched.
        $this->assertSame(
            Legend::new($items)->withPosition(Position::Top)->view(),
            Legend::new($items)->withPosition(Position::Top)->withWidth(70)->view(),
            'a strip that already fits must not gain a disclosure or lose a byte',
        );
        // At 64 the law still holds — and 63 must already disclose.
        $this->assertStringNotContainsString('more', Legend::new($items)->withPosition(Position::Top)->withWidth(64)->view());
        $this->assertStringContainsString('+1 more', Legend::new($items)->withPosition(Position::Top)->withWidth(63)->view());
    }

    public function testSingleWideItemTakesMarkedBudget(): void
    {
        $out = Legend::new([['label' => str_repeat('x', 40), 'color' => 'red']])
            ->withWidth(10)
            ->view();
        $plain = Ansi::strip($out);

        $this->assertLessThanOrEqual(10, Width::string($plain));
        $this->assertStringEndsWith('…', $plain, 'the clip is marked, never silent');
        $this->assertStringNotContainsString('+0 more', $out, 'no bogus disclosure for nothing dropped');
    }

    public function testDegenerateWidthsNeverOverflow(): void
    {
        foreach (range(1, 5) as $w) {
            foreach ([Position::Top, Position::Bottom, Position::Left, Position::Right] as $pos) {
                $out = Legend::new(self::longSeries())->withPosition($pos)->withWidth($w)->view();
                foreach (explode("\n", $out) as $row) {
                    $this->assertLessThanOrEqual($w, Width::string($row), "position {$pos->name} at width {$w}");
                }
            }
        }
    }

    public function testSidecarRowsAreBudgetedToTheDeclaredWidth(): void
    {
        $out = Legend::new(self::longSeries())
            ->withPosition(Position::Right)
            ->withWidth(10)
            ->view();
        $lines = explode("\n", $out);
        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(10, Width::string($line));
            $this->assertStringEndsWith('…', Ansi::strip($line), 'every over-long sidecar row is marked, not hard-cut');
        }
    }

    public function testComposedLegendKeepsSwatchColorAndFitsTheWidth(): void
    {
        // The old ChartExtras merge hard-clipped stacked rows with
        // Width::truncate, which also stripped the swatch SGR from rows
        // that already fit. Both legs are pinned here.
        $chart = BarChart::new([['alpha', 3.0], ['beta', 1.0]], 40, 3)
            ->withLegend(true)
            ->withLegendPosition(Position::Bottom);
        $rows = explode("\n", $chart->view());
        $legendRow = (string) end($rows);

        $this->assertStringContainsString("\x1b[", $legendRow, 'the swatch color survives the merge');
        $this->assertStringContainsString('alpha', $legendRow);
        $this->assertStringContainsString('beta', $legendRow);

        $tight = BarChart::new([
            ['Requests per second (p95)', 3.0],
            ['Requests per second (p99)', 1.0],
            ['Requests per second (max)', 2.0],
        ], 30, 3)
            ->withLegend(true)
            ->withLegendPosition(Position::Bottom);
        $tightRows = explode("\n", $tight->view());
        $tightRow = (string) end($tightRows);

        $this->assertLessThanOrEqual(30, Width::string($tightRow), 'the composed strip never overflows the declared width');
        $this->assertStringContainsString('+2 more', Ansi::strip($tightRow));
        $this->assertStringNotContainsString('Requests per second (p9', $tightRow);
    }

    public function testDegradedItemsListTypoNamedSeriesWhileSwatchesStillRender(): void
    {
        $legend = Legend::new([
            ['label' => 'ok', 'color' => 'red'],
            ['label' => 'typo1', 'color' => 'orang'],
            ['label' => 'typo2', 'color' => 'bleu'],
        ]);
        $this->assertSame(['typo1', 'typo2'], $legend->degradedItems());
        $this->assertSame(3, substr_count($legend->view(), '█'), 'the swatches still render');
    }

    public function testDegradedItemsIsEmptyForResolvableColors(): void
    {
        $legend = Legend::new([
            ['label' => 'named', 'color' => 'blue'],
            ['label' => 'defaultish', 'color' => 'default'],
            ['label' => 'hex6', 'color' => '#ff8800'],
            ['label' => 'hex3', 'color' => 'abc'],
        ]);
        $this->assertSame([], $legend->degradedItems());
    }

    public function testStrictColorsRefusesUnknownColorAtTheDoor(): void
    {
        $legend = Legend::new([['label' => 'typo1', 'color' => 'orang']]);
        try {
            $legend->withStrictColors(true);
            $this->fail('strictColors must refuse an unknown color name');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('orang', $e->getMessage());
        }
        // Known names and hex pass the same door.
        $this->assertSame([], Legend::new([['label' => 'a', 'color' => 'red'], ['label' => 'b', 'color' => '#ff8800']])
            ->withStrictColors(true)
            ->degradedItems());
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function nonPositiveWidthProvider(): array
    {
        return ['zero' => [0], 'negative' => [-3]];
    }

    /**
     * @dataProvider nonPositiveWidthProvider
     */
    public function testWithWidthRejectsNonPositiveWidths(int $w): void
    {
        $this->expectException(InvalidArgumentException::class);
        Legend::new()->withWidth($w);
    }

    public function testShortAliasesDelegate(): void
    {
        $legend = Legend::new([['label' => 'a', 'color' => 'red']]);
        $this->assertSame(5, $legend->width(5)->width);
        $this->assertTrue($legend->strictColors()->strictColors);
        $this->assertNotSame($legend, $legend->width(5), 'withers stay immutable');
    }
}
