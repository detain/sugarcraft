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
