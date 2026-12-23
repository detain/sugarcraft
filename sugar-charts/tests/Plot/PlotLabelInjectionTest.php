<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Histogram\HistogramChart;
use SugarCraft\Charts\Interactive\InteractiveChart;
use SugarCraft\Charts\Plot\Chart\Area;
use SugarCraft\Charts\Plot\Chart\AreaPoint;
use SugarCraft\Charts\Plot\Chart\Bar;
use SugarCraft\Charts\Plot\Chart\Bubble;
use SugarCraft\Charts\Plot\Chart\BubblePoint;
use SugarCraft\Charts\Plot\Chart\Candlestick;
use SugarCraft\Charts\Plot\Chart\CandlestickChart;
use SugarCraft\Charts\Plot\Chart\Donut;
use SugarCraft\Charts\Plot\Chart\DotMatrix;
use SugarCraft\Charts\Plot\Chart\Funnel;
use SugarCraft\Charts\Plot\Chart\FunnelStage;
use SugarCraft\Charts\Plot\Chart\GaugeChart;
use SugarCraft\Charts\Plot\Chart\GaugeCircle;
use SugarCraft\Charts\Plot\Chart\GaugeWithDetail;
use SugarCraft\Charts\Plot\Chart\Heatmap;
use SugarCraft\Charts\Plot\Chart\HeatMapChart;
use SugarCraft\Charts\Plot\Chart\Meter;
use SugarCraft\Charts\Plot\Chart\Partition;
use SugarCraft\Charts\Plot\Chart\PartitionSegment;
use SugarCraft\Charts\Plot\Chart\Progress;
use SugarCraft\Charts\Plot\Chart\ProgressRing;
use SugarCraft\Charts\Plot\Chart\RadarChart;
use SugarCraft\Charts\Plot\Chart\SparkArea;
use SugarCraft\Charts\Plot\Chart\Sparkline;
use SugarCraft\Charts\Plot\Chart\SparklineArea;
use SugarCraft\Charts\Plot\Chart\SparklineBar;
use SugarCraft\Charts\Plot\Chart\Waterfall;
use SugarCraft\Charts\Plot\Chart\WaterfallItem;
use SugarCraft\Charts\Plot\Chart\WordCloud;
use SugarCraft\Charts\Plot\Graph\Graph;
use SugarCraft\Charts\Support\UntrustedText;

/**
 * Legend/label data is attacker-adjacent (series names come from files,
 * APIs and user input) - no frame may paint a byte of it verbatim (finding
 * sugar-dashboard-191). These probes carry a screen-clear, an OSC title
 * steal and a visible marker through every chart entry point: the marker
 * survives (sanitized text is still text), the escape sequences never do.
 *
 * Cell budgeting rides along (same finding family): wide CJK glyphs cost
 * CELLS, not codepoints - rows must hold their allocation exactly.
 *
 * SC-HH02 (sugar-charts-002) widens the sweep from the already-guarded
 * family-1/Donut set to the family-2 site set pinned in SITE_SET below —
 * the rostered Plot/Chart renderers plus InteractiveChart and
 * HistogramChart. Renderers outside that set (OHLC, Gauge, FunnelChart,
 * AreaChart, Chart) still take caller text raw; the rp1221d adjudication
 * booked those five ingress points to a follow-on seat. Each string
 * ingress in the site set is sanitized at its single choke (a value-object
 * constructor or the chart constructor/wither-rebuild) and pinned here;
 * the guard-roster census test re-derives which files actually call the
 * guard and fails if the code and the roster diverge in either direction.
 */
final class PlotLabelInjectionTest extends TestCase
{
    /** Screen clear + OSC palette/title steal + printable witness. */
    private const PAYLOAD = "\x1b[2J\x1b]0;PWN\x07WIT";

    /**
     * Every family-2 renderer the seat's site set names (relative to src/).
     *
     * @var list<string>
     */
    private const SITE_SET = [
        'Plot/Chart/Funnel.php',
        'Plot/Chart/FunnelStage.php',
        'Plot/Chart/Waterfall.php',
        'Plot/Chart/HeatMapChart.php',
        'Plot/Chart/Heatmap.php',
        'Plot/Chart/Meter.php',
        'Plot/Chart/GaugeChart.php',
        'Plot/Chart/GaugeCircle.php',
        'Plot/Chart/RadarChart.php',
        'Plot/Chart/Bubble.php',
        'Plot/Chart/Candlestick.php',
        'Plot/Chart/Area.php',
        'Plot/Chart/Bar.php',
        'Plot/Chart/Sparkline.php',
        'Plot/Chart/SparklineArea.php',
        'Plot/Chart/SparklineBar.php',
        'Plot/Chart/SparkArea.php',
        'Plot/Chart/ProgressRing.php',
        'Interactive/InteractiveChart.php',
        'Histogram/HistogramChart.php',
    ];

    /**
     * The site-set files that sanitize their own user text (call the guard).
     * The rest forward to a value-object choke or expose no text surface at
     * all — both legs are pinned below so the roster stays falsifiable.
     *
     * @var list<string>
     */
    private const GUARD_ROSTER = [
        'Plot/Chart/Bar.php',
        'Plot/Chart/Candlestick.php',
        // SC-HH07: withTitle() is a caption with no value-object choke to
        // forward it to, so Funnel/Waterfall sweep that one string at their
        // own wither — the same shape HistogramChart already carries below.
        'Plot/Chart/Funnel.php',
        'Plot/Chart/FunnelStage.php',
        'Plot/Chart/GaugeChart.php',
        // SC-DD02: the row/column label formats are Heatmap's first string
        // ingress, and they paint, so the census now counts it.
        'Plot/Chart/HeatMapChart.php',
        'Plot/Chart/Heatmap.php',
        'Plot/Chart/Meter.php',
        'Plot/Chart/RadarChart.php',
        'Plot/Chart/SparklineBar.php',
        'Plot/Chart/Waterfall.php',
        'Histogram/HistogramChart.php',
        'Interactive/InteractiveChart.php',
    ];

    /**
     * Site-set renderers whose label ingress is a value object outside the
     * set: the forwarder must NOT guard (the choke is once, downstream).
     *
     * @var array<string,string> forwarder basename => value-object basename
     */
    private const CHOKE_FORWARD = [
        'Funnel' => 'FunnelStage',
        'Waterfall' => 'WaterfallItem',
        'Bubble' => 'BubblePoint',
        'Area' => 'AreaPoint',
    ];

    /**
     * Renderers that expose no user-text ingress today (numeric data only).
     * They carry a render-cleanliness floor, not a label-injection pin.
     * Heatmap left this list when its label formats became live (SC-DD02).
     *
     * @var list<string>
     */
    private const TEXTLESS = ['GaugeCircle', 'Sparkline', 'SparklineArea', 'SparkArea', 'ProgressRing'];

    // ── family-1 / already-guarded set (pre-existing pins) ──────────────

    public function testGraphAxisLabelsNeverReachTheFrameAsEscapes(): void
    {
        $render = Graph::new()
            ->withData([1.0, 2.0, 3.0])
            ->withLabels(['a' . self::PAYLOAD, 'b', 'c'])
            ->setSize(40, 12)
            ->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('aWIT', $render, 'sanitized text stays visible');
    }

    public function testDonutCenterTextIsEscapedFreeAndRowExact(): void
    {
        $donut = Donut::new([
            ['value' => 50, 'color' => Color::hex('#AABBCC'), 'label' => 'A'],
            ['value' => 50, 'color' => Color::hex('#CCBBAA'), 'label' => 'B'],
        ])
            ->withSize(21)
            ->withShowPercentage(false)
            ->withCenterValue('x' . self::PAYLOAD);

        $render = $donut->render();
        $this->assertStringNotContainsString("\x1b[2J", $render);

        $rows = explode("\n", $render);
        foreach ($rows as $row) {
            if ($row === '') {
                continue;
            }
            $this->assertSame(21, Width::string($row), 'every donut row holds the allocation in CELLS');
        }
    }

    public function testDonutWideGlyphsCostCellsNotCodepoints(): void
    {
        $render = Donut::new([
            ['value' => 50, 'color' => Color::hex('#AABBCC'), 'label' => 'A'],
            ['value' => 50, 'color' => Color::hex('#CCBBAA'), 'label' => 'B'],
        ])
            ->withSize(21)
            ->withShowPercentage(false)
            ->withCenterValue('日本語テキスト')
            ->render();

        $rows = explode("\n", $render);
        foreach ($rows as $row) {
            if ($row === '') {
                continue;
            }
            $this->assertSame(21, Width::string($row), 'a CJK run must not widen the hole row');
        }

        $centerRows = array_values(array_filter($rows, static fn(string $r): bool => str_contains($r, '日')));
        $this->assertNotEmpty($centerRows, 'the CJK run starts painting');
        foreach ($centerRows as $line) {
            $this->assertStringNotContainsString('テ', $line, 'the budget stops before the glyph it cannot fit');
        }
    }

    public function testPartitionSegmentLabelsArePaintedEscapedFree(): void
    {
        $root = (new PartitionSegment('r', 'Root', 20))
            ->withChildren([new PartitionSegment('x', 'X' . self::PAYLOAD, 10), new PartitionSegment('y', 'Y', 10)]);

        $render = Partition::new()->withRoot($root)->setSize(30, 10)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        foreach (explode("\n", $render) as $row) {
            if ($row === '') {
                continue;
            }
            $this->assertLessThanOrEqual(30, Width::string($row), 'no label may push a row past the allocation');
        }
    }

    public function testWordCloudWordsAreSanitizedAtEntry(): void
    {
        $render = WordCloud::new([
            ['word' => 'go' . self::PAYLOAD, 'weight' => 5],
            ['word' => 'safe', 'weight' => 3],
        ])->setSize(40, 12)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
    }

    public function testGaugeDetailAndLabelAreSanitizedAtTheConstructorChoke(): void
    {
        $gauge = (new GaugeWithDetail('L' . self::PAYLOAD, 50, 100, 'd' . self::PAYLOAD))
            ->setSize(40, 8);

        // The stored strings are already clean - and the render stays clean.
        $this->assertStringNotContainsString("\x1b[2J", $gauge->render());

        $withDetail = (new GaugeWithDetail('L', 50, 100, 'd'))->withDetail('D' . self::PAYLOAD);
        $this->assertStringNotContainsString("\x1b[2J", $withDetail->render());
    }

    public function testProgressSegmentLabelsAreSanitizedAtEntry(): void
    {
        $render = Progress::segmented([
            ['label' => 'a' . self::PAYLOAD, 'ratio' => 0.5],
            ['label' => 'b', 'ratio' => 0.5],
        ])->setSize(30, 3)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
    }

    public function testDotMatrixContentIsSanitizedAndRenderIsMemoized(): void
    {
        $matrix = DotMatrix::new('ok' . self::PAYLOAD);
        $render = $matrix->render();
        $this->assertStringNotContainsString("\x1b[2J", $render);

        // finding sugar-dashboard-194: one build per (content, style) key.
        $counter = new \ReflectionClass(DotMatrix::class);
        $before = $counter->getStaticPropertyValue('renderBuilds');

        $plain = DotMatrix::new('hi');
        $plain->render();
        $plain->render();
        $this->assertSame(1, $counter->getStaticPropertyValue('renderBuilds') - $before, 'second render is the memo');

        $grown = $plain->withCellSize(2);
        $grown->render();
        $grown->render();
        $this->assertSame(2, $counter->getStaticPropertyValue('renderBuilds') - $before, 'a style change rebuilds once');
    }

    // ── SC-HH02: family-2 renderers that paint their swept text ─────────

    public function testFunnelStageLabelIsSweptAndNeverPaintsEscapes(): void
    {
        // The seat's named acceptance probe: the stage label rides straight
        // into the funnel frame.
        $render = Funnel::new()->addStage(self::PAYLOAD, 100)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('WIT', $render, 'the swept witness still paints');
    }

    public function testHeatMapChartLabelsAreSweptAndNeverPaintEscapes(): void
    {
        $render = HeatMapChart::new([[1.0, 0.5]])
            ->withRowLabels([self::PAYLOAD])
            ->withColumnLabels([self::PAYLOAD])
            ->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('WIT', $render);
    }

    public function testBubblePointLabelIsSweptAndNeverPaintsEscapes(): void
    {
        $render = Bubble::new()->addPoint(self::PAYLOAD, 1.0, 1.0, 5.0)->withShowLabels(true)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('WIT', $render);
    }

    public function testAreaPointLabelIsSweptAndNeverPaintsEscapes(): void
    {
        $render = Area::new()->addPoint(self::PAYLOAD, 5.0)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('WIT', $render);
    }

    public function testBarContentAndBordersAreSweptAndPaintedClean(): void
    {
        $render = Bar::new(self::PAYLOAD)->withBorders(self::PAYLOAD, self::PAYLOAD)->setSize(40, 1)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('WIT', $render);
    }

    public function testSparklineBarSeparatorIsSweptAndNeverPaintsEscapes(): void
    {
        $render = SparklineBar::new([1.0, 2.0, 3.0])->withSeparator(self::PAYLOAD)->render();

        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
        $this->assertStringContainsString('WIT', $render);
    }

    public function testInteractiveChartEntryLabelsAreSweptAndNeverPaintEscapes(): void
    {
        $model = new class {
            public function view(): string
            {
                return 'body';
            }
        };

        $view = InteractiveChart::new($model, 1, [self::PAYLOAD], 0)->view();

        $this->assertStringNotContainsString("\x1b[2J", $view);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $view);
        $this->assertStringContainsString('WIT', $view);
    }

    public function testHistogramChartTitleIsSweptAndNeverPaintsEscapes(): void
    {
        $view = HistogramChart::new([1, 2, 3, 4, 5])->withTitle(self::PAYLOAD)->view();

        $this->assertStringNotContainsString("\x1b[2J", $view);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $view);
        $this->assertStringContainsString('WIT', $view);
    }

    // ── SC-HH02: value-object choke — stored text is swept at construction ─

    public function testFunnelStageStoresSweptLabel(): void
    {
        $this->assertSame('WIT', (new FunnelStage(self::PAYLOAD, 10.0))->label);
    }

    public function testWaterfallItemStoresSweptLabelAndChartRendersClean(): void
    {
        $this->assertSame('WIT', (new WaterfallItem(self::PAYLOAD, 10.0))->label);

        $chart = Waterfall::new()->addItem(self::PAYLOAD, 100.0)->setSize(60, 12);
        $render = $chart->render();
        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
    }

    public function testBubblePointSweepsLabelAndCategory(): void
    {
        $point = new BubblePoint(self::PAYLOAD, 1.0, 2.0, 3.0, null, self::PAYLOAD);

        $this->assertSame('WIT', $point->label);
        $this->assertSame('WIT', $point->category);
    }

    public function testAreaPointStoresSweptLabel(): void
    {
        $this->assertSame('WIT', (new AreaPoint(self::PAYLOAD, 5.0))->label);
    }

    public function testCandlestickSweepsLabelAndChartRendersClean(): void
    {
        $this->assertSame('WIT', (new Candlestick(self::PAYLOAD, 1.0, 2.0, 0.5, 1.5))->label);

        $render = CandlestickChart::new()->addCandle(self::PAYLOAD, 1.0, 2.0, 0.5, 1.5)->render();
        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
    }

    public function testMeterGlyphIsSweptAtTheWitherChoke(): void
    {
        $meter = Meter::new(0.5)->withGlyph(self::PAYLOAD);

        $this->assertSame('WIT', $meter->glyph());
        $render = $meter->render();
        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
    }

    public function testGaugeChartLabelIsSweptAtTheConstructorChoke(): void
    {
        $gauge = new GaugeChart(value: 50.0, showLabel: true, label: self::PAYLOAD);

        // GaugeChart's label is attacker-adjacent: it must already be swept
        // in storage, and the paint pass (showLabel, SC-DD02) never sees a
        // raw byte.
        $this->assertSame('WIT', $this->readProp($gauge, 'label'));
        $this->assertStringNotContainsString("\x1b[2J", $gauge->render());
    }

    public function testRadarChartLabelsAndSeriesAreSweptAtTheConstructorChoke(): void
    {
        $radar = RadarChart::new(
            [self::PAYLOAD, 'B'],
            [['label' => self::PAYLOAD, 'values' => [0.4, 0.6], 'color' => null]],
        );

        $this->assertSame(['WIT', 'B'], $this->readProp($radar, 'labels'));
        $series = $this->readProp($radar, 'series');
        $this->assertSame('WIT', $series[0]['label']);

        $render = $radar->render();
        $this->assertStringNotContainsString("\x1b[2J", $render);
        $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render);
    }

    // ── SC-HH02: text-less renderers — a render-cleanliness floor ────────

    public function testTextlessRenderersExposeNoUserTextAndPaintNoRawEscapes(): void
    {
        // Heatmap, GaugeCircle, Sparkline, SparklineArea, SparkArea and
        // ProgressRing take numeric data only — there is no string ingress to
        // sanitize today. This floor fails if one ever ships without a guard:
        // each render must be non-empty (it painted) and free of the payload's
        // control bytes.
        $surfaces = [
            'Heatmap' => Heatmap::new([[0.1, 0.9], [0.5, 0.7]])->render(),
            'GaugeCircle' => GaugeCircle::new(0.5)->render(),
            'Sparkline' => Sparkline::new(10)->pushAll([1.0, 2.0, 3.0])->render(),
            'SparklineArea' => SparklineArea::new([1.0, 2.0, 3.0])->render(),
            'SparkArea' => SparkArea::new([1.0, 2.0, 3.0])->render(),
            'ProgressRing' => ProgressRing::new(0.5)->render(),
        ];

        foreach ($surfaces as $name => $render) {
            $this->assertNotSame('', $render, "{$name} painted nothing — the floor would be vacuous");
            $this->assertStringNotContainsString("\x1b[2J", $render, "{$name} leaked a raw screen clear");
            $this->assertStringNotContainsString("\x1b]0;PWN\x07", $render, "{$name} leaked an OSC title steal");
        }
    }

    // ── SC-HH02: guard-roster census ─────────────────────────────────────

    public function testGuardRosterMatchesTheSanitizeCensusScan(): void
    {
        $guardRe = '/UntrustedText::guard(?:Items)?\(/';

        $found = [];
        foreach (self::SITE_SET as $rel) {
            $src = (string) file_get_contents(self::libRoot() . '/src/' . $rel);
            if (preg_match($guardRe, $src) === 1) {
                $found[] = $rel;
            }
        }

        $expected = self::GUARD_ROSTER;
        $foundSorted = $found;
        sort($foundSorted);
        sort($expected);

        $this->assertSame(
            $expected,
            $foundSorted,
            'the family-2 guard census diverged from the roster the seat pins'
        );
    }

    public function testForwardingRenderersGuardOnceDownstreamNotTwice(): void
    {
        // Funnel/Waterfall/Bubble/Area forward their label to a value object;
        // the sweep must live in exactly one place — the value-object ctor —
        // so no forwarder guards a LABEL twice. A withTitle() caption is the
        // one string a forwarder owns outright (SC-HH07): it has no choke
        // downstream to sweep it, so its guard call is allowed and is pinned
        // below to sit on a title line and nowhere else.
        foreach (self::CHOKE_FORWARD as $forwarder => $choke) {
            $fwd = (string) file_get_contents(self::libRoot() . '/src/Plot/Chart/' . $forwarder . '.php');
            foreach (preg_grep('/UntrustedText::guard/', explode("\n", $fwd)) ?: [] as $guardLine) {
                $this->assertStringContainsString(
                    '$title',
                    $guardLine,
                    "{$forwarder} guards a string besides its own title caption — the {$choke} choke already swept that one"
                );
            }

            $obj = (string) file_get_contents(self::libRoot() . '/src/Plot/Chart/' . $choke . '.php');
            $this->assertMatchesRegularExpression(
                '/UntrustedText::guard/',
                $obj,
                "{$choke} lost the single ingress guard for {$forwarder} labels"
            );
        }
    }

    public function testGuardIsIdempotentOnCleanText(): void
    {
        // The sweep must be byte-identical on ordinary labels so hosts passing
        // clean data (and the roundtrip pins across the suite) see no change.
        foreach (['Visitors', '売上', 'groupA', 'AAPL'] as $clean) {
            $this->assertSame($clean, UntrustedText::guard($clean));
            $this->assertSame(UntrustedText::guard($clean), UntrustedText::guard(UntrustedText::guard($clean)));
        }
    }

    // ── helpers ───────────────────────────────────────────────────────────

    private static function libRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    private function readProp(object $obj, string $name): mixed
    {
        $ref = new \ReflectionProperty($obj, $name);
        $ref->setAccessible(true);

        return $ref->getValue($obj);
    }
}
