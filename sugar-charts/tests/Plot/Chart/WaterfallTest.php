<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\Waterfall;
use SugarCraft\Charts\Plot\Chart\WaterfallItem;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Core\Util\Color;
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
     * SC-HH01 snapshot byte pin: the golden pins the exact frame BYTES of the
     * row-first layout. STEP-115 made Waterfall's seven colour knobs live, so
     * the default palette now wraps those bytes in SGR; the pin strips the
     * escapes before comparing, which keeps its intent — the row-first frame
     * lays out the cells it declares — while the colour itself is pinned by
     * testColorKnobsPaintTheirOwnRuns.
     */
    public function testProbeFixtureBorderedRenderingGoldenBytes(): void
    {
        $output = $this->renderProbeFixture();

        $this->assertNotEmpty($output);
        $this->assertMatchesRegularExpression(
            '/^(?:[^\x1b]|\x1b\[[0-9;]*m)*$/D',
            $output,
            'the only escapes the frame emits are SGR runs',
        );
        Assertions::assertGoldenAnsi(
            __DIR__ . '/../../fixtures/waterfall-probe.golden',
            preg_replace('/\x1b\[[0-9;]*m/', '', $output),
        );
    }

    /**
     * SC-DD02: the seven colour knobs are read by render(). Each paints its
     * own run, and a chart whose palette is all null (the bare constructor)
     * draws no SGR at all — the knob, not the glyph layout, decides colour.
     */
    public function testColorKnobsPaintTheirOwnRuns(): void
    {
        $items = [
            WaterfallItem::positive('gain', 500.0),
            WaterfallItem::negative('spend', -200.0),
            WaterfallItem::subtotal('sub', 100.0),
            WaterfallItem::total('Total', 300.0),
        ];

        $colorless = (new Waterfall())->withItems($items)->setSize(70, 15)->render();
        $this->assertStringNotContainsString("\x1b", $colorless, 'an all-null palette draws no SGR');

        $profile = ColorMode::profile();
        $sgr = static fn(string $hex): string => Color::hex($hex)->toFg($profile);
        $colored = Waterfall::new()->withItems($items)->setSize(70, 15)->render();
        foreach ([
            'positive' => '#A6E3A1',
            'negative' => '#F38BA8',
            'total' => '#89B4FA',
            'subtotal' => '#CBA6F7',
            'grid' => '#45475A',
            'text' => '#CDD6F4',
        ] as $name => $hex) {
            $this->assertStringContainsString($sgr($hex), $colored, "$name color must reach the paint pass");
        }

        $this->assertStringContainsString(
            Color::hex('#1E1E2E')->toBg($profile),
            $colored,
            'backgroundColor paints the blank plot cells',
        );

        $retinted = Waterfall::new()
            ->withPositiveColor(Color::hex('#FF0000'))
            ->withItems($items)
            ->setSize(70, 15)
            ->render();
        $this->assertStringContainsString($sgr('#FF0000'), $retinted, 'withPositiveColor repaints the bar');
        $this->assertStringNotContainsString(
            $sgr('#F38BA8') . '▓',
            $retinted,
            'the negative bar keeps its own colour run',
        );
        // Glyph layout is untouched by colour: stripping the runs gives the
        // same frame the colourless chart drew.
        $strip = static fn(string $s): string => (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);
        $this->assertSame(
            $strip($colorless),
            $strip($colored),
            'colour rides the frame without moving a cell',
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
        for ($col = 0, $byte = 0; $byte < strlen($line);) {
            if ($line[$byte] === "\x1b" && preg_match('/\x1b\[[0-9;]*[A-Za-z]/A', substr($line, $byte), $sgr) === 1) {
                // STEP-115: the frame carries SGR runs now. nextCluster is not
                // escape-aware — it walks one grapheme at a time and would
                // score the CSI bytes as cells — so a sequence is skipped here
                // rather than counted, keeping the column a CELL column.
                $byte += strlen($sgr[0]);
                continue;
            }
            $cluster = Width::nextCluster($line, $byte);
            if ($cluster === '│') {
                $seen++;
                if ($seen === 2) {
                    return $col;
                }
            }
            $byte += strlen($cluster);
            $col++;
        }

        return -1;
    }

    /**
     * SC-DD02: `maxItems` arrived through the constructor and was written but
     * never read, so a long series painted past its window. The cap now
     * windows the bars; the axis keeps spanning the full data set.
     */
    public function testMaxItemsWindowsThePaintedBars(): void
    {
        $items = [
            WaterfallItem::positive('aaa', 100.0),
            WaterfallItem::positive('bbb', 100.0),
            WaterfallItem::negative('ccc', -100.0),
            WaterfallItem::positive('ddd', 100.0),
            WaterfallItem::positive('eee', 100.0),
        ];

        // The label column paints at most one label per row, so the pin rides
        // the last item's label: uncapped, all five items are in the frame and
        // 'eee' still gets a slot; capped at two, no item past 'bbb' exists.
        $full = Waterfall::new()->withItems($items)->setSize(70, 15)->render();
        $this->assertStringContainsString('eee', $full, 'the uncapped frame reaches the last item');

        $capped = (new Waterfall(maxItems: 2))->withItems($items)->setSize(70, 15)->render();
        $this->assertStringContainsString('aaa', $capped);
        $this->assertStringContainsString('bbb', $capped);
        foreach (['ccc', 'ddd', 'eee'] as $label) {
            $this->assertStringNotContainsString($label, $capped, "maxItems=2 must not paint $label");
        }

        $lines = explode("\n", $capped);
        $this->assertCount(15, $lines, 'the capped frame still fills the declared rows');
        foreach ($lines as $i => $line) {
            $this->assertSame(70, Width::string($line), "capped physical line $i");
        }
    }
}
