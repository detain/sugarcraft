<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Hover\HoverOverlay;
use SugarCraft\Code\Tui\Hover\HoverTarget;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\View;
use SugarCraft\Style\Style;

/**
 * The hover highlight's splice: a background fill over exactly the target's
 * cells that keeps every color the run already had, re-asserted after any
 * reset inside the run, with the line either side byte-for-byte intact.
 */
final class HoverOverlayTest extends TestCase
{
    protected function setUp(): void
    {
        Style::setDefaultProfile(null);
        SessionSettings::reset();
        UiSettings::forget();
    }

    protected function tearDown(): void
    {
        Style::setDefaultProfile(null);
        SessionSettings::reset();
        UiSettings::forget();
    }

    public function testTheFillCoversExactlyTheTargetAndKeepsTheRunsOwnColors(): void
    {
        $theme = Theme::dark();
        $open = HoverOverlay::openSequence($theme);
        self::assertNotSame('', $open, 'a color profile paints the fill');

        $red = Style::new()->foreground($theme->shellError)->render('click');
        $line = 'ab ' . $red . ' cd';
        $out = HoverOverlay::apply($line, HoverTarget::new('x', 4, 8, 1, 1), $theme);

        self::assertSame(Ansi::strip($line), Ansi::strip($out), 'the text is untouched');
        self::assertSame(Width::string($line), Width::string($out), 'and so is the width');
        self::assertStringContainsString($open, $out);
        self::assertStringContainsString(substr($red, 0, (int) strpos($red, 'click')), $out, 'the run keeps its own foreground');
        self::assertStringStartsWith('ab ', $out);

        // After the run's own reset the fill is asserted again, so a styled
        // label lights end to end.
        $afterReset = strpos($out, "\e[0m", strpos($out, 'click'));
        self::assertNotFalse($afterReset);
        self::assertSame($open, substr($out, $afterReset + 4, strlen($open)), 'the fill is re-asserted after a reset inside the run');
    }

    public function testARowThatTintsItsOwnBackgroundStillLightsEndToEnd(): void
    {
        $theme = Theme::dark();
        $open = HoverOverlay::openSequence($theme);

        // The reviewer's probe: an extended-48 span inside the target used
        // to keep its own colour with no fill, leaving a visible gap.
        $line = "ab\e[48;5;22mCDEF\e[0mgh";
        $out = HoverOverlay::apply($line, HoverTarget::new('x', 1, 8, 1, 1), $theme);
        self::assertSame('abCDEFgh', Ansi::strip($out), 'the text is untouched');
        self::assertSame(Width::string($line), Width::string($out), 'and the width still agrees');

        foreach (["\e[48;5;22m", "\e[0m"] as $sgr) {
            $at = strpos($out, $sgr);
            self::assertNotFalse($at, "the fixture carries {$sgr}");
            self::assertSame($open, substr($out, $at + strlen($sgr), strlen($open)), 'the fill is re-asserted after ' . $sgr);
        }

        // The simple and bright families too, and a compound SGR that mixes
        // an attribute with its background.
        foreach (["\e[41m", "\e[107m", "\e[1;44m"] as $sgr) {
            $out = HoverOverlay::apply("x{$sgr}YZ\e[0m", HoverTarget::new('x', 1, 4, 1, 1), $theme);
            $at = strpos($out, $sgr);
            self::assertSame($open, substr($out, $at + strlen($sgr), strlen($open)), 'the fill wins over ' . $sgr);
        }

        // A 38-extended foreground whose arguments spell a background
        // number (44 sits in the 40-47 range) must not re-assert the fill:
        // the escape sets no background at all.
        $out = HoverOverlay::apply("x\e[38;5;44mY", HoverTarget::new('x', 1, 2, 1, 1), $theme);
        self::assertSame('xY', Ansi::strip($out));
        self::assertSame(1, substr_count($out, $open), 'the fill is asserted once, not again after the 38 escape');
    }

    public function testCellsOutsideTheTargetAndOtherRowsAreByteIdentical(): void
    {
        $theme = Theme::dark();
        $body = "first row\nsecond row here\nthird";
        $out = explode("\n", HoverOverlay::apply($body, HoverTarget::new('x', 1, 6, 2, 2), $theme));

        self::assertSame('first row', $out[0]);
        self::assertSame('third', $out[2]);
        self::assertStringEndsWith(' row here', Ansi::strip($out[1]));
        self::assertStringEndsWith(' here', $out[1], 'the tail after the run is the original bytes');
    }

    public function testWideGlyphsAtEitherEdgeKeepTheLineAligned(): void
    {
        $theme = Theme::dark();
        $line = 'a界b界c';
        foreach ([[2, 3], [3, 4], [2, 5], [4, 6]] as [$x0, $x1]) {
            $out = HoverOverlay::apply($line, HoverTarget::new('x', $x0, $x1, 1, 1), $theme);
            self::assertSame(Width::string($line), Width::string($out), "cells {$x0}..{$x1} keep the line width");
        }

        $whole = HoverOverlay::apply($line, HoverTarget::new('x', 2, 3, 1, 1), $theme);
        self::assertSame($line, Ansi::strip($whole), 'a target covering a whole wide glyph keeps it');
    }

    public function testABorderedRowLightsInsideItsFrame(): void
    {
        $theme = Theme::dark();
        $line = 'x │ tool row │ y';
        $out = HoverOverlay::apply($line, HoverTarget::new('toolcall:1', 3, 14, 1, 1), $theme);
        $open = HoverOverlay::openSequence($theme);

        $lit = substr($out, (int) strpos($out, $open));
        self::assertStringStartsWith($open . ' tool row ', $lit, 'the fill starts inside the left frame cell');
        self::assertStringContainsString("\e[0m│", $out, 'and the right frame cell is outside it');
    }

    public function testWhereTheProfileDropsColorTheRunIsUnderlined(): void
    {
        Style::setDefaultProfile(ColorProfile::Ascii);
        $theme = Theme::dark();

        $open = HoverOverlay::openSequence($theme);
        $out = HoverOverlay::apply('hello world', HoverTarget::new('x', 1, 5, 1, 1), $theme);

        self::assertStringContainsString('4', $open, 'an underline, not a color');
        self::assertStringContainsString($open . 'hello', $out);
    }

    public function testScreenReaderModePaintsNothing(): void
    {
        SessionSettings::apply(['screenReader' => true]);
        UiSettings::forget();

        $body = 'hello world';
        self::assertSame($body, HoverOverlay::apply($body, HoverTarget::new('x', 1, 5, 1, 1), Theme::dark()));
    }

    public function testNoTargetHandsBackTheSameView(): void
    {
        $view = new View('hello');

        self::assertSame($view, HoverOverlay::onView($view, null, Theme::dark()));
        $lit = HoverOverlay::onView($view, HoverTarget::new('x', 1, 2, 1, 1), Theme::dark());
        self::assertNotSame($view, $lit);
        self::assertSame('hello', Ansi::strip($lit->body));
    }

    public function testTheFillKeepsTheChromeTextLegibleInEveryTheme(): void
    {
        foreach (Theme::builtInNames() as $name) {
            $theme = Theme::byName($name);
            self::assertSame($theme->shellSeparator, $theme->hoverFill(), "{$name}: hover paints the contrast-projected row fill");

            foreach (['shellForeground', 'shellPrimary', 'shellWarning', 'shellSuccess', 'shellError', 'shellInfo'] as $token) {
                self::assertGreaterThanOrEqual(
                    Theme::CONTRAST_MIN,
                    Theme::contrast($theme->{$token}, $theme->hoverFill()),
                    "{$name}: {$token} stays legible on the hover fill",
                );
            }
        }
    }
}
