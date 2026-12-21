<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Chart\Funnel;
use SugarCraft\Charts\Plot\Chart\FunnelStage;
use SugarCraft\Charts\Plot\Chart\HeatMapChart;
use SugarCraft\Charts\Plot\Chart\Waterfall;
use SugarCraft\Charts\Plot\Chart\WaterfallItem;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Util\Width;
use SugarCraft\Testing\Snapshot\Assertions;

/**
 * sugar-charts-014 (SC-HH07): the family-2 renderers — Waterfall, Funnel,
 * HeatMapChart — drew their own chrome (title, label header, heat-scale ends)
 * as raw English literals while family-1 routes the same kind of string
 * through {@see \SugarCraft\Charts\Lang}. Mixed-language output breaks the
 * every-or-none i18n law, and Waterfall/Funnel had no `withTitle()` at all,
 * so a localized host had no route to the strings even to overwrite them.
 *
 * These pins hold both halves: the catalog answers in every locale, and the
 * untouched English bytes still match the goldens minted before the change.
 */
final class ChromeI18nTest extends TestCase
{
    private const NEW_KEYS = [
        'chart.waterfall.title',
        'chart.waterfall.label_header',
        'chart.funnel.title',
        'chart.heatmap.low',
        'chart.heatmap.high',
    ];

    protected function setUp(): void
    {
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        // The registry is process-wide; a leaked 'de' would poison the next
        // test file a ParaTest worker loads in this process.
        T::setLocale('en');
    }

    // ═══════════════════════════════════════════════════════════════
    // Roster: the keys exist in ALL 16 locales, not just the English one
    // ═══════════════════════════════════════════════════════════════

    public function testAllSixteenLocalesCarryTheChromeKeys(): void
    {
        $files = glob(__DIR__ . '/../lang/*.php');
        self::assertNotFalse($files);
        self::assertCount(16, $files, 'sixteen locale files expected');

        foreach ($files as $file) {
            /** @var array<string, string> $catalog */
            $catalog = require $file;
            foreach (self::NEW_KEYS as $key) {
                self::assertArrayHasKey($key, $catalog, basename($file) . ' missing ' . $key);
                self::assertNotSame('', trim((string) $catalog[$key]), basename($file) . ' carries an empty ' . $key);
            }
        }
    }

    public function testEnglishChromeStringsAreTheLegacyLiterals(): void
    {
        /** @var array<string, string> $en */
        $en = require __DIR__ . '/../lang/en.php';

        // The EN catalog must hand back the exact words the renderers used to
        // hard-code, or the byte-identity pins below are vacuous.
        self::assertSame('Waterfall Chart', $en['chart.waterfall.title']);
        self::assertSame('Label', $en['chart.waterfall.label_header']);
        self::assertSame('Funnel Chart', $en['chart.funnel.title']);
        self::assertSame('Low', $en['chart.heatmap.low']);
        self::assertSame('High', $en['chart.heatmap.high']);
    }

    // ═══════════════════════════════════════════════════════════════
    // EN output byte-identical pre/post at the default locale
    // ═══════════════════════════════════════════════════════════════

    public function testFunnelEnglishRenderIsByteIdenticalToItsGolden(): void
    {
        // The golden was minted off the pre-change renderer; a title row, a
        // re-centred line or a drifted stage slot reddens this.
        $bytes = self::funnel()->render();
        self::assertNotEmpty($bytes);
        Assertions::assertGoldenAnsi(__DIR__ . '/fixtures/funnel-probe.golden', $bytes);
    }

    public function testHeatMapChartEnglishRenderIsByteIdenticalToItsGolden(): void
    {
        $bytes = self::heatMap()->render();
        self::assertNotEmpty($bytes);
        Assertions::assertGoldenAnsi(__DIR__ . '/fixtures/heatmapchart-probe.golden', $bytes);
    }

    public function testWaterfallEnglishChromeIsTheLegacyCaptionAndHeader(): void
    {
        $render = self::waterfall(Waterfall::new())->render();

        // The byte-exact frame of this fixture is pinned by
        // WaterfallTest::testProbeFixtureBorderedRenderingGoldenBytes; the two
        // chrome strings are what this seat moved, so they are named here.
        self::assertStringContainsString('Waterfall Chart', $render);
        self::assertStringContainsString('Label', $render);
        self::assertStringNotContainsString('Wasserdiagramm', $render);
    }

    public function testHeatMapChartEnglishLegendEndsAreLowAndHigh(): void
    {
        $legend = self::legendLine(self::heatMap()->render());

        self::assertStringStartsWith('Low ', $legend);
        self::assertStringEndsWith('High', $legend);
    }

    // ═══════════════════════════════════════════════════════════════
    // withTitle() is observable on both renderers
    // ═══════════════════════════════════════════════════════════════

    public function testWaterfallWithTitleRendersTheCaptionInsideTheFrame(): void
    {
        $lines = explode("\n", self::waterfall(Waterfall::new()->withTitle('Q4 revenue'))->render());

        self::assertStringContainsString('Q4 revenue', $lines[0]);
        self::assertStringNotContainsString('Waterfall Chart', implode("\n", $lines));
        foreach ($lines as $i => $line) {
            self::assertSame(70, Width::string($line), "physical line $i must still measure the declared width");
        }
    }

    public function testWaterfallWithTitleNullKeepsTheLocalizedDefault(): void
    {
        self::assertSame(
            self::waterfall(Waterfall::new())->render(),
            self::waterfall(Waterfall::new()->withTitle(null))->render(),
            'null names the library caption, not an absent one',
        );
    }

    public function testWaterfallTitlePassesTheUntrustedTextDoor(): void
    {
        // Width::truncate() happens to drop SGR on its way past the cell
        // budget, so an escape byte alone cannot tell a guarded ingress from
        // an unguarded one. A control the cutter does not touch can: the
        // frame SC-HH01 pinned is exactly 15 lines x 70 cells, and a title
        // that never passed the door smuggles a real line break into it.
        $lines = explode("\n", self::waterfall(Waterfall::new()->withTitle("Q4\nrevenue"))->render());

        self::assertCount(15, $lines, 'a newline survived title ingress and split the frame');
        foreach ($lines as $i => $line) {
            self::assertSame(70, Width::string($line), "physical line $i is not the declared width");
        }
        self::assertStringContainsString('Q4 revenue', $lines[0], 'the flattened title must still read');

        // STEP-115 made Waterfall's palette live, so the frame itself now
        // emits SGR — the blanket "no ESC anywhere" probe is no longer the
        // right door check. Name the smuggled sequence instead: the guard
        // strips control bytes at ingress, so the chart's own runs can
        // never carry the injected red.
        $raw = self::waterfall(Waterfall::new()->withTitle("\x1b[31mred\x1b[0m"))->render();
        self::assertStringNotContainsString("\x1b[31m", $raw, 'a smuggled SGR sequence survived title ingress');
        self::assertStringContainsString('red', $raw, 'the guarded title text still reads');
    }

    public function testFunnelTitleRowIsOptInAndObservable(): void
    {
        $plain = self::funnel();
        $titled = $plain->withTitle('Pipeline');

        $lines = explode("\n", $titled->render());
        self::assertStringContainsString('Pipeline', $lines[0]);
        self::assertStringNotContainsString('Pipeline', $plain->render());
        // Everything under the new row is the legacy rendering, byte for byte.
        self::assertSame($plain->render(), substr(implode("\n", $lines), strlen($lines[0]) + 1));
        // The row is one more physical line than the bare stack, and the
        // natural size says so (an explicit setSize() stays authoritative).
        self::assertCount(count(explode("\n", $plain->render())) + 1, $lines);
        self::assertSame([50, 12], self::funnelStack()->withTitle('Pipeline')->innerSize());
        self::assertSame([50, 11], self::funnelStack()->innerSize());
        self::assertSame(
            $plain->innerSize(),
            $titled->innerSize(),
            'a declared size stays authoritative over the title row',
        );
    }

    public function testFunnelEmptyTitleClosesTheRowAgain(): void
    {
        self::assertSame(self::funnel()->render(), self::funnel()->withTitle('')->render());
    }

    public function testFunnelTitleIsGuardedAtIngress(): void
    {
        $render = self::funnel()->withTitle("Visitors\nLeads")->render();

        self::assertStringNotContainsString("Visitors\nLeads", $render, 'a newline survived title ingress and split the row');
    }

    // ═══════════════════════════════════════════════════════════════
    // The catalog answers: localized hosts see their own chrome
    // ═══════════════════════════════════════════════════════════════

    public function testWaterfallChromeFollowsTheLocale(): void
    {
        T::setLocale('de');
        $lines = explode("\n", self::waterfall(Waterfall::new())->render());

        self::assertStringContainsString('Wasserdiagramm', $lines[0]);
        // 'Beschriftung' is 12 cells in an 8-cell column: cut to the column,
        // and the frame SC-HH01 pinned stays exactly 70 cells wide.
        self::assertStringContainsString('Beschrif', $lines[1]);
        self::assertStringNotContainsString('Beschriftung', $lines[1]);
        foreach ($lines as $i => $line) {
            self::assertSame(70, Width::string($line), "physical line $i overran the declared width under de");
        }
    }

    public function testFunnelDefaultTitleFollowsTheLocale(): void
    {
        T::setLocale('de');

        self::assertStringContainsString('Trichterdiagramm', explode("\n", self::funnel()->withTitle()->render())[0]);
    }

    public function testHeatMapChartLegendEndsFollowTheLocale(): void
    {
        T::setLocale('de');
        $legend = self::legendLine(self::heatMap()->render());
        self::assertStringStartsWith('Niedrig ', $legend);
        self::assertStringEndsWith('Hoch', $legend);

        T::setLocale('ja');
        $legend = self::legendLine(self::heatMap()->render());
        self::assertStringStartsWith('低 ', $legend);
        self::assertStringEndsWith('高', $legend);
    }

    public function testAWideRuneTitleCannotOverrunTheFrame(): void
    {
        // The caption is no longer ASCII-only, and the padding math used to
        // count bytes: 10 CJK cells are 30 bytes, so the old line wrote 30
        // cells of padding maths against a 70-cell box.
        $title = 'ウォーターフォールチャート';
        $lines = explode("\n", self::waterfall(Waterfall::new()->withTitle($title))->render());

        self::assertStringContainsString('ウォーターフォール', $lines[0]);
        foreach ($lines as $i => $line) {
            self::assertSame(70, Width::string($line), "physical line $i overran the declared width under a wide-rune title");
        }

        T::setLocale('ja');
        foreach (explode("\n", self::waterfall(Waterfall::new())->render()) as $i => $line) {
            self::assertSame(70, Width::string($line), "physical line $i overran the declared width under the ja caption");
        }
    }

    // ═══════════════════════════════════════════════════════════════
    // Fixtures — the same literals the goldens were minted from
    // ═══════════════════════════════════════════════════════════════

    private static function funnel(): Funnel
    {
        return Funnel::new([
            new FunnelStage('Visitors', 10000.0),
            new FunnelStage('Leads', 2500.0),
            new FunnelStage('Sales', 900.0),
        ])->setSize(50, 12);
    }

    /**
     * The same stages without a declared size, so innerSize() answers with
     * its own natural math.
     */
    private static function funnelStack(): Funnel
    {
        return Funnel::new([
            new FunnelStage('Visitors', 10000.0),
            new FunnelStage('Leads', 2500.0),
            new FunnelStage('Sales', 900.0),
        ]);
    }

    private static function heatMap(): HeatMapChart
    {
        return HeatMapChart::new([[0.1, 0.5, 0.9], [0.4, 0.2, 0.7]])
            ->withRowLabels(['a', 'b'])
            ->withColumnLabels(['x', 'y', 'z']);
    }

    private static function waterfall(Waterfall $waterfall): Waterfall
    {
        return $waterfall
            ->withItems([
                WaterfallItem::positive('Positive', 500.0),
                WaterfallItem::negative('Negative', -200.0),
                WaterfallItem::total('Total', 300.0),
            ])
            ->setSize(70, 15);
    }

    /**
     * The heat legend is the render's last physical line, SGR stripped — the
     * scale swatches between the two ends carry color, the words do not.
     */
    private static function legendLine(string $render): string
    {
        $lines = explode("\n", $render);

        return preg_replace('/\x1b\[[0-9;]*m/', '', (string) end($lines)) ?? '';
    }
}
