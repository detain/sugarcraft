<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Chart;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\CandlestickChart;
use SugarCraft\Charts\Plot\Chart\Candlestick;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Tests\Support\WellFormedSgr;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Testing\Snapshot\Assertions;

final class CandlestickChartTest extends TestCase
{
    public function testNewCreatesDefaultInstance(): void
    {
        $chart = CandlestickChart::new();
        $this->assertInstanceOf(CandlestickChart::class, $chart);
    }

    public function testSetSizeReturnsSizerInterface(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->setSize(65, 15);
        $this->assertInstanceOf(\SugarCraft\Charts\Plot\Foundation\Sizer::class, $result);
    }

    public function testRenderReturnsNonEmptyString(): void
    {
        $chart = CandlestickChart::new()->setSize(65, 15);
        $rendered = $chart->render();
        $this->assertNotEmpty($rendered);
    }

    public function testRenderContainsBorderCharacters(): void
    {
        $chart = CandlestickChart::new()->setSize(65, 15);
        $rendered = $chart->render();
        $this->assertStringContainsString('╭', $rendered);
        $this->assertStringContainsString('╮', $rendered);
        $this->assertStringContainsString('╰', $rendered);
        $this->assertStringContainsString('╯', $rendered);
    }

    public function testWithCandle(): void
    {
        $chart = CandlestickChart::new();
        $candle = Candlestick::bullish('AAPL', 150.0, 155.0, 149.0, 153.0);
        $result = $chart->withCandle($candle);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testAddCandle(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->addCandle('AAPL', 150.0, 155.0, 149.0, 153.0);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithCandles(): void
    {
        $chart = CandlestickChart::new();
        $candles = [
            Candlestick::bullish('AAPL', 150.0, 155.0, 149.0, 153.0),
            Candlestick::bearish('AAPL', 153.0, 154.0, 150.0, 151.0),
        ];
        $result = $chart->withCandles($candles);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithShowGrid(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withShowGrid(false);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithShowVolume(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withShowVolume(true);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithShowLabels(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withShowLabels(false);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithPriceRange(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withPriceRange(100.0, 200.0);
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testCandlestickHelpers(): void
    {
        $bullish = Candlestick::bullish('AAPL', 150.0, 155.0, 149.0, 153.0);
        $this->assertTrue($bullish->isBullish());
        $this->assertEquals(150.0, $bullish->open);
        $this->assertEquals(155.0, $bullish->high);
        $this->assertEquals(149.0, $bullish->low);
        $this->assertEquals(153.0, $bullish->close);

        $bearish = Candlestick::bearish('AAPL', 153.0, 154.0, 150.0, 151.0);
        $this->assertFalse($bearish->isBullish());
    }

    public function testGetInnerSize(): void
    {
        $chart = CandlestickChart::new()->setSize(65, 15);
        $size = $chart->innerSize();
        $this->assertIsArray($size);
        $this->assertCount(2, $size);
        $this->assertEquals(65, $size[0]);
        $this->assertEquals(15, $size[1]);
    }

    public function testSmallDimensionsReturnEmpty(): void
    {
        $chart = CandlestickChart::new()->setSize(10, 5);
        $rendered = $chart->render();
        $this->assertSame('', $rendered);
    }

    public function testWithStyle(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withStyle('bold');
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithBullishColor(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withBullishColor(\SugarCraft\Core\Util\Color::hex('#00FF00'));
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithBearishColor(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withBearishColor(\SugarCraft\Core\Util\Color::hex('#FF0000'));
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    public function testWithWickColor(): void
    {
        $chart = CandlestickChart::new();
        $result = $chart->withWickColor(\SugarCraft\Core\Util\Color::hex('#0000FF'));
        $this->assertInstanceOf(CandlestickChart::class, $result);
    }

    /**
     * Regression test: withers must return a new instance with updated state,
     * not mutate a clone of a readonly property. Previously the clone-mutate
     * pattern `$clone->color = $color` threw "Cannot modify readonly property"
     * at runtime because constructor-promoted color params are readonly.
     */
    public function testWithersProduceNewInstancesWithUpdatedState(): void
    {
        $original = CandlestickChart::new()->setSize(65, 15);
        $candle = Candlestick::bullish('AAPL', 150.0, 155.0, 149.0, 153.0);
        $original = $original->withCandle($candle);

        $green = \SugarCraft\Core\Util\Color::hex('#00FF00');
        $red = \SugarCraft\Core\Util\Color::hex('#FF0000');

        $modified = $original
            ->withBullishColor($green)
            ->withBearishColor($red)
            ->withGridColor($green)
            ->withTextColor($red)
            ->withWickColor($green)
            ->withBackgroundColor($red)
            ->withShowGrid(false)
            ->withShowVolume(true)
            ->withShowLabels(false)
            ->withPriceRange(100.0, 200.0)
            ->withStyle('bold');

        // Original must be unchanged
        $this->assertNotSame($original, $modified);
        // Modified must have rendered (not throw)
        $rendered = $modified->render();
        $this->assertNotEmpty($rendered);
    }

    public function testCandlestickBorderCharacterArmsThroughChartBorderStyle(): void
    {
$candles = [
            Candlestick::bullish('Mon', 100.0, 110.0, 95.0, 108.0),
            Candlestick::bearish('Tue', 108.0, 112.0, 101.0, 103.0),
        ];
        $render = fn(string $style): string => (new CandlestickChart())->withCandles($candles)->withStyle($style)->render();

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
    public function testCandlestickPriceToYArmsThroughPriceAxisProjection(): void
    {
        $chart = (new CandlestickChart())->withPriceRange(100.0, 200.0);
        $project = new \ReflectionMethod(CandlestickChart::class, 'priceToY');

        $this->assertSame(0, $project->invoke($chart, 100.0, 11));
        $this->assertSame(10, $project->invoke($chart, 200.0, 11));
        $this->assertSame(5, $project->invoke($chart, 150.0, 11));
        $this->assertSame(3, $project->invoke($chart, 130.0, 11));

        $flat = (new CandlestickChart())->withPriceRange(50.0, 50.0);
        $this->assertSame(5, $project->invoke($flat, 50.0, 11), 'zero range centers on intval(height/2)');
        $this->assertSame(5, $project->invoke($flat, 999.0, 11));
    }

    /**
     * sugar-charts-004 regression: the four-candle repro fixture of
     * examples/dashboard-complex.php deterministically emitted split
     * `ESC[38` runs — the byte-counted substr_replace splices cut inside
     * the truecolor sequences earlier candles had already painted. The
     * clip sites now splice on cells (Width::truncateAnsi + dropAnsi), so
     * the row bytes parse as whole sequences and the dangling-prefix
     * pattern is gone. ColorMode is pinned to TrueColor so the styled
     * path is exercised on every host (NO_COLOR would make the walk
     * pass vacuously).
     */
    public function testReproFixtureNeverSplitsSgrSequences(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
        try {
            $rendered = $this->renderReproFixture();
        } finally {
            ColorMode::resetForTesting();
        }

        $this->assertStringNotContainsString("\x1b[38\x1b", $rendered, 'no split 38-prefix');
        $this->assertStringNotContainsString("\x1b[48\x1b", $rendered, 'no split 48-prefix');
        $this->assertStringContainsString("\x1b[38;2;", $rendered, 'the styled path really ran');
        WellFormedSgr::assert('CandlestickChart', $rendered);
    }

    /**
     * Byte-level golden for the repro fixture (sugar-charts-004 acceptance):
     * the whole painted frame is pinned, so any future drift in the
     * candlestick clipping — width or well-formedness — lands here first.
     */
    public function testReproFixtureGoldenBytes(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
        try {
            $rendered = $this->renderReproFixture();
        } finally {
            ColorMode::resetForTesting();
        }

        $this->assertNotEmpty($rendered);
        Assertions::assertGoldenAnsi(
            __DIR__ . '/../../fixtures/candlestick-complex.golden',
            $rendered,
        );
    }

    /**
     * CRITICAL-1 receipt (sugar-charts-STEP-04 round 1): rows are composed
     * as plain cells with a colour side channel, so a row's escape count is
     * bounded by its distinct colour runs — never by how many candles were
     * drawn over it. The pre-fix take/drop splice doubled the row's escapes
     * per overlapping candle (2^(n+1)-2), and the old 4-candle golden could
     * not see it: 30 ESC on a row still looked "small". At n=16 the same
     * fixture would have carried 131070 escapes on the fully overlapped row.
     *
     * The fixture alternates bullish/bearish candles whose wicks span the
     * whole price range, so every chart row carries n colour transitions.
     * The odd (bearish) candles have open != close yet project onto the
     * same row (priceToY is an int projection), the only way the
     * pre-existing inverted body range iterates — so the body splice site
     * is pinned with a real body glyph, not just the wick site.
     */
    public function testEscapeCountStaysLinearInCandleCount(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
        try {
            $totals = [];
            foreach ([4, 8, 16] as $n) {
                $rendered = $this->renderOverlappedChart($n);
                WellFormedSgr::assert("CandlestickChart n=$n", $rendered);

                // One open + one reset per colour run at most. Since SC-DD02
                // the field background is painted too: every transition closes
                // the open run and re-opens the field, so a candle slot costs
                // its glyph run (reset + bg + fg) plus the field gap that
                // follows it (reset + bg) — six escapes per candle, linear.
                foreach (explode("\n", $rendered) as $line) {
                    $this->assertLessThanOrEqual(
                        6 * $n + 8,
                        substr_count($line, "\x1b"),
                        "row escape count must stay bounded by colour runs at n=$n",
                    );
                }
                $totals[$n] = substr_count($rendered, "\x1b");
            }

            // Growth shape: doubling the candles may at most double the
            // escapes (plus frame chrome). The 2^(n+1)-2 blow-up put
            // esc(16) past 131k on one row alone against esc(4) ~ 114.
            $this->assertLessThanOrEqual(2 * $totals[8] + 16, $totals[16], 'esc(16) within 2x esc(8)');
            $this->assertLessThanOrEqual(2 * $totals[4] + 16, $totals[8], 'esc(8) within 2x esc(4)');

            // The body splice site is actually exercised: bearish bodies
            // (open != close projected to one row) paint '▓'.
            $this->assertStringContainsString('▓', $this->renderOverlappedChart(16));
        } finally {
            ColorMode::resetForTesting();
        }
    }

    /**
     * maxCandles is honoured (it used to be threaded through every wither
     * and silently ignored by render()): the chart draws the last N
     * candles, so a 16-candle chart capped at 4 renders byte-identically
     * to the 4-candle chart, and a cap of 0 paints no styled cell at all.
     */
    public function testMaxCandlesBoundsTheRenderedWindow(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
        try {
            $plain = CandlestickChart::new();
            // SC-DD02 made the palette paint, so both sides must carry the
            // same one: the bare ctor leaves every colour null while new()
            // ships the palette, and this claim is about the candle window.
            $capped = new CandlestickChart(
                maxCandles: 4,
                bullishColor: Color::hex('#A6E3A1'),
                bearishColor: Color::hex('#F38BA8'),
                wickColor: Color::hex('#CDD6F4'),
                gridColor: Color::hex('#45475A'),
                textColor: Color::hex('#CDD6F4'),
                backgroundColor: Color::hex('#1E1E2E'),
            );
            for ($i = 0; $i < 16; $i++) {
                $candle = $i % 2 === 0
                    ? new Candlestick(sprintf('c%02d', $i), 105.0, 115.0, 95.0, 105.0)
                    : new Candlestick(sprintf('c%02d', $i), 106.0, 115.0, 95.0, 104.0);
                if ($i < 4) {
                    $plain = $plain->withCandle($candle);
                }
                $capped = $capped->withCandle($candle);
            }
            $this->assertSame(
                $plain->setSize(50, 12)->render(),
                $capped->setSize(50, 12)->render(),
                'maxCandles renders the last N candles only',
            );

            $empty = (new CandlestickChart(maxCandles: 0))
                ->addCandle('c0', 105.0, 115.0, 95.0, 105.0)
                ->setSize(50, 12)
                ->render();
            $this->assertSame(0, substr_count($empty, "\x1b"), 'cap 0 paints no candle cells');
        } finally {
            ColorMode::resetForTesting();
        }
    }

    /**
     * n candles on a 50x12 frame, wicks spanning the full range, colours
     * alternating per candle (see testEscapeCountStaysLinearInCandleCount
     * for why the open/close pairings are chosen the way they are).
     */
    private function renderOverlappedChart(int $n): string
    {
        $chart = CandlestickChart::new();
        for ($i = 0; $i < $n; $i++) {
            $chart = $i % 2 === 0
                ? $chart->addCandle(sprintf('c%02d', $i), 105.0, 115.0, 95.0, 105.0)
                : $chart->addCandle(sprintf('c%02d', $i), 106.0, 115.0, 95.0, 104.0);
        }
        return $chart->setSize(50, 12)->render();
    }

    private function renderReproFixture(): string
    {
        return CandlestickChart::new()
            ->addCandle('09:30', 100.0, 108.0, 97.0, 105.0)
            ->addCandle('10:00', 105.0, 112.0, 103.0, 110.0)
            ->addCandle('10:30', 110.0, 111.0, 101.0, 104.0)
            ->addCandle('11:00', 104.0, 115.0, 102.0, 113.0)
            ->setSize(50, 12)
            ->render();
    }
}
