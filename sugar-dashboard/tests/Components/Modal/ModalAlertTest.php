<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Modal;

use PHPUnit\Framework\TestCase;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Components\Modal\Alert;
use SugarCraft\Dashboard\Components\Toast\Level;

/**
 * First suite for the Modal alert surface (finding sugar-dashboard-032:
 * grep 'Modal\Alert' tests/ returned zero, so the dead foregroundColor,
 * the unclipped over-long words and the innerSize/paint drift all shipped
 * unproven). Colors are asserted as SGR parameters with the profile pinned
 * to truecolor so the byte contract is exact, not environment-dependent.
 */
final class ModalAlertTest extends TestCase
{
    protected function setUp(): void
    {
        ColorMode::use(ColorProfile::TrueColor);
    }

    protected function tearDown(): void
    {
        ColorMode::use(null);
    }

    /**
     * The painted rows, without the closing reset the render appends.
     *
     * @return list<string>
     */
    private static function rows(string $rendered): array
    {
        $body = preg_replace('/\x1b\[0m\z/', '', $rendered) ?? $rendered;

        return explode("\n", $body);
    }

    private static function fg(string $hex): string
    {
        return Color::hex($hex)->toFg(ColorMode::profile());
    }

    private static function bg(string $hex): string
    {
        return Color::hex($hex)->toBg(ColorMode::profile());
    }

    public function testFactoryColorsReachPaintAsSgrParameters(): void
    {
        $rendered = Alert::new('msg')->render();

        $this->assertStringContainsString(
            "\x1b[38;2;59;130;246m",
            $rendered,
            'borderColor #3B82F6 must open as an SGR 38 truecolor parameter'
        );
        $this->assertStringContainsString(
            "\x1b[48;2;30;58;95m",
            $rendered,
            'backgroundColor #1E3A5F must open as an SGR 48 truecolor parameter'
        );
        $this->assertStringContainsString(
            "\x1b[38;2;229;231;235m",
            $rendered,
            'foregroundColor #E5E7EB must reach the paint — it was a dead knob'
        );
    }

    public function testEverySeverityFactoryPaintsItsOwnTriple(): void
    {
        $cases = [
            'info' => ['#3B82F6', '#1E3A5F', '#E5E7EB'],
            'warning' => ['#F59E0B', '#451A03', '#FEF3C7'],
            'error' => ['#EF4444', '#450A0A', '#FEE2E2'],
            'success' => ['#22C55E', '#052E16', '#DCFCE7'],
        ];

        foreach ($cases as $factory => [$borderHex, $bgHex, $fgHex]) {
            $rendered = Alert::{$factory}('msg')->render();
            $this->assertStringContainsString(self::fg($borderHex), $rendered, "Alert::$factory() border color must reach the paint");
            $this->assertStringContainsString(self::bg($bgHex), $rendered, "Alert::$factory() background color must reach the paint");
            $this->assertStringContainsString(self::fg($fgHex), $rendered, "Alert::$factory() foreground color must reach the paint");
        }
    }

    public function testForegroundColorOpensBeforeTheMessageText(): void
    {
        $rendered = Alert::error('boom')->render();

        $fgPos = strpos($rendered, self::fg('#FEE2E2'));
        $textPos = strpos($rendered, 'boom');
        $this->assertNotFalse($fgPos);
        $this->assertNotFalse($textPos);
        $this->assertLessThan(
            $textPos,
            $fgPos,
            'the message must sit inside the foreground span, not inherit the border color'
        );
    }

    public function testWithForegroundColorReachesPaint(): void
    {
        $rendered = Alert::new('plain')->withForegroundColor(Color::hex('#123456'))->render();

        $this->assertStringContainsString("\x1b[38;2;18;52;86m", $rendered);
    }

    public function testOverLongWordClipsToAllocation(): void
    {
        $alert = Alert::new(str_repeat('x', 120))->setSize(30, 10);

        foreach (self::rows($alert->render()) as $row) {
            $this->assertSame(30, Width::string($row), 'no painted row may exceed the allocation');
        }
    }

    public function testOverLongWideWordClipsToCellBudget(): void
    {
        // Double-width glyphs clip on the cell boundary, not the codepoint.
        $alert = Alert::warning(str_repeat('語', 40))->setSize(30, 10);

        foreach (self::rows($alert->render()) as $row) {
            $this->assertSame(30, Width::string($row));
        }
    }

    public function testNarrowWidthsNeverOverrunTheFrame(): void
    {
        $alert = Alert::warning('disk almost full, please clean up soon')->withTitle('Warning');

        foreach ([4, 6, 8, 10, 14, 20, 40] as $w) {
            $sized = $alert->setSize($w, 0);
            foreach (self::rows($sized->render()) as $row) {
                $this->assertSame($w, Width::string($row), "every row is exactly the allocation at width $w");
            }
            $this->assertSame($w, $sized->innerSize()[0], "innerSize width tracks the allocation at $w");
        }
    }

    public function testInnerSizeHeightMatchesWrappedRender(): void
    {
        $alert = Alert::error('the quick brown fox jumps over the lazy dog and keeps running far past forty columns')
            ->withTitle('System Error')
            ->setSize(40, 0);

        $this->assertSame(
            count(self::rows($alert->render())),
            $alert->innerSize()[1],
            'innerSize must report the very row count render() paints'
        );
    }

    public function testIconCellsAreCountedInHeight(): void
    {
        // 18 one-cell words span 35 columns: one bare line inside the
        // default 40-cell width (36 text columns), but the '✖ ' icon
        // prefix tips it onto a second line — the exact drift the old
        // innerSize() hid by wrapping the message WITHOUT the icon.
        $alert = Alert::error(implode(' ', range('a', 'r')));

        $this->assertSame(2, $alert->innerSize()[1], 'the icon prefix must be counted in the measured height');
        $this->assertCount(2, self::rows($alert->render()));
    }

    public function testUncoloredAlertPaintsPlainRows(): void
    {
        $rendered = (new Alert('bare message'))->setSize(20, 0)->render();

        $this->assertStringNotContainsString("\x1b[38", $rendered, 'null colors must collapse to no SGR at all');
        $this->assertStringNotContainsString("\x1b[48", $rendered);
        $this->assertStringContainsString('bare message', $rendered);
        $this->assertStringEndsWith(Ansi::reset(), $rendered, 'the stream still closes clean');
    }

    public function testWithersPreserveTheOtherKnobs(): void
    {
        $alert = Alert::info('first')->withTitle('T');
        $rendered = $alert->withMessage('second')->render();

        $this->assertStringContainsString('second', $rendered);
        $this->assertStringNotContainsString('first', $rendered);
        $this->assertStringContainsString('T', $rendered, 'withMessage must carry the title');
        $this->assertStringContainsString(self::fg('#3B82F6'), $rendered, 'withMessage must carry the border color');
        $this->assertStringContainsString(self::fg('#E5E7EB'), $rendered, 'withMessage must carry the foreground color');
    }

    public function testSetSizeIsImmutable(): void
    {
        $alert = Alert::new('x');
        $sized = $alert->setSize(30, 5);

        $this->assertNotSame($alert, $sized);
        $this->assertSame([40, 1], $alert->innerSize(), 'the unsized original keeps the 40-column default');
        $this->assertSame([30, 1], $sized->innerSize());
    }

    public function testEmptyMessageStillPaintsOneRow(): void
    {
        $alert = Alert::success('')->setSize(20, 0);

        $this->assertSame(1, $alert->innerSize()[1]);
        $this->assertCount(1, self::rows($alert->render()));
    }

    // ═══════════════════════════════════════════════════════════════
    // The severity VO (finding sugar-dashboard-041): factories carry their
    // Level, withLevel re-styles through it, and the palette it paints is
    // the same table the toast family reads.
    // ═══════════════════════════════════════════════════════════════

    public function testFactoriesCarryTheirLevel(): void
    {
        $this->assertSame(Level::Info, Alert::new('m')->level(), 'the default preset is the info leg');
        $this->assertSame(Level::Info, Alert::info('m')->level());
        $this->assertSame(Level::Warning, Alert::warning('m')->level());
        $this->assertSame(Level::Error, Alert::error('m')->level());
        $this->assertSame(Level::Success, Alert::success('m')->level());
    }

    public function testBareCtorAlertCarriesNoLevel(): void
    {
        $this->assertNull((new Alert('bare'))->level(), 'an unstyled ctor alert answers no severity');
    }

    public function testWithLevelRestylesThroughTheVo(): void
    {
        $alert = Alert::info('msg')->withLevel(Level::Error);

        $this->assertSame(Level::Error, $alert->level());
        $this->assertSame(Alert::error('msg')->render(), $alert->render(), 'the VO leg paints exactly the preset');
    }

    public function testWithLevelCoercesTheStringSpelling(): void
    {
        $alert = Alert::error('msg')->withLevel('warning');

        $this->assertSame(Level::Warning, $alert->level());
        $this->assertSame(Alert::warning('msg')->render(), $alert->render(), 'the string leg lands on the same bytes');
    }

    public function testWithLevelCarriesTitleAndBorderChar(): void
    {
        $alert = Alert::info('msg')->withTitle('Heads up')->withBorderChar('!')->withLevel(Level::Warning);

        $this->assertStringContainsString('Heads up', $alert->render());
        $this->assertStringContainsString('!', $alert->render());
        $this->assertStringNotContainsString('│', $alert->render());
        $this->assertStringContainsString('⚠', $alert->render(), 'the severity icon swapped with the level');
    }

    public function testWithLevelRejectsUnknownSpelling(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Alert::info('msg')->withLevel('banana');
    }

    public function testFactoryPaletteIsTheSharedVoTable(): void
    {
        // The presets and the VO palette are one table, not two vocabularies
        // that can drift: each factory paints its level's [bg, fg, border].
        foreach (Level::cases() as $level) {
            [$bg, $fg, $border] = $level->palette();
            $rendered = Alert::{$level->value}('msg')->render();

            $this->assertStringContainsString(self::fg($border), $rendered, "{$level->value} border from the shared table");
            $this->assertStringContainsString(self::bg($bg), $rendered, "{$level->value} background from the shared table");
            $this->assertStringContainsString(self::fg($fg), $rendered, "{$level->value} foreground from the shared table");
        }
    }
}
