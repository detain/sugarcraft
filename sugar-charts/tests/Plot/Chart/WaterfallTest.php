<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\Waterfall;
use SugarCraft\Charts\Plot\Chart\WaterfallItem;
use SugarCraft\Core\Util\Width;
use SugarCraft\Testing\Snapshot\Assertions;

/**
 * E731 round-85: Waterfall carried no tests at all; this file pins the
 * border characters its former private copy of the style helper (now
 * shared through ChartBorderStyle) contributes to the rendered frame.
 */
final class WaterfallTest extends TestCase
{
    public function testWaterfallBorderCharacterArmsThroughChartBorderStyle(): void
    {
$items = [
            WaterfallItem::positive('start', 1000.0),
            WaterfallItem::negative('spend', -400.0),
            WaterfallItem::positive('gain', 250.0),
        ];
        $render = fn(string $style): string => Waterfall::new()->withItems($items)->withStyle($style)->render();

        $double = $render('double');
        $this->assertStringContainsString('╔', $double);
        $this->assertStringNotContainsString('╭', $double);
                $this->assertStringNotContainsString('┌', $double);

        $this->assertStringNotContainsString('┏', $double);

        $bold = $render('bold');
        $this->assertStringContainsString('┏', $bold);
        $this->assertStringNotContainsString('╔', $bold);
        $this->assertStringNotContainsString('╭', $bold);

        $single = $render('single');
                $this->assertStringContainsString('┌', $single);

        $this->assertStringNotContainsString('╭', $single);
        $this->assertStringNotContainsString('╔', $single);
        $this->assertStringNotContainsString('┏', $single);

        $rounded = $render('rounded');
        $this->assertStringContainsString('╭', $rounded);
        $this->assertStringNotContainsString('╔', $rounded);

        $empty = $render('empty');
        foreach (['╔', '╭', '┌',  '┏'] as $corner) {
            $this->assertStringNotContainsString($corner, $empty, "empty style must not draw $corner");
        }

        $this->assertSame($rounded, $render('bogus'), 'unknown style falls through to rounded');
    }

    /**
     * SC-HH01: the probe fixture (Positive500/Negative200/Total300 in
     * 70x15) renders row-by-row — one bordered line per output row — so
     * the frame is exact by construction: every physical line measures
     * the declared cell width and the physical line count equals the
     * declared height. The old per-item "\n"-joined bar string broke
     * both (12 "lines" of wildly varying width for 15 declared rows);
     * reintroducing it reddens this pin (mutation-checked).
     */
    public function testProbeFixtureFrameIsExactlyDeclaredWidthAndHeight(): void
    {
        $lines = explode("\n", $this->renderProbeFixture());

        $this->assertCount(15, $lines, 'physical line count must equal declared height');
        foreach ($lines as $i => $line) {
            $this->assertSame(70, Width::string($line), "physical line $i must measure the declared width");
        }
    }

    /**
     * SC-HH01: the gridline label column is derived from the same
     * $labelWidth (8) as the header, so header, gridlines and data rows
     * all close their label column at the same right border cell.
     */
    public function testProbeFixtureGridlineRightBorderSharesHeaderColumn(): void
    {
        $lines = explode("\n", $this->renderProbeFixture());
        $headerColumn = self::secondBorderColumn($lines[1]);
        $this->assertSame(9, $headerColumn, 'header label column closes at cell 9');

        for ($i = 1; $i < count($lines) - 1; $i++) {
            $this->assertSame(
                $headerColumn,
                self::secondBorderColumn($lines[$i]),
                "line $i must share the header right border column"
            );
        }
    }

    /**
     * SC-HH01 snapshot byte pin: the bordered rendering is escape-free
     * by construction (Waterfall draws no SGR), so the golden pins the
     * exact frame bytes of the row-first layout.
     */
    public function testProbeFixtureBorderedRenderingGoldenBytes(): void
    {
        $output = $this->renderProbeFixture();

        $this->assertNotEmpty($output);
        $this->assertStringNotContainsString("\x1b", $output, 'the frame draws no SGR');
        Assertions::assertGoldenAnsi(
            __DIR__ . '/../../fixtures/waterfall-probe.golden',
            $output,
        );
    }

    private function renderProbeFixture(): string
    {
        return Waterfall::new()
            ->withItems([
                WaterfallItem::positive('Positive', 500.0),
                WaterfallItem::negative('Negative', -200.0),
                WaterfallItem::total('Total', 300.0),
            ])
            ->setSize(70, 15)
            ->render();
    }

    /**
     * Cell column of the second vertical border in a framed line — the
     * label column's right border. Width-aware walk: strpos would count
     * bytes against multibyte box glyphs.
     */
    private static function secondBorderColumn(string $line): int
    {
        $seen = 0;
        for ($col = 0, $byte = 0; $byte < strlen($line); $col++) {
            $cluster = Width::nextCluster($line, $byte);
            if ($cluster === '│') {
                $seen++;
                if ($seen === 2) {
                    return $col;
                }
            }
            $byte += strlen($cluster);
        }

        return -1;
    }
}
