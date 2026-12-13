<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\SessionTabStrip;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Width;

/**
 * Unit pins for the CC2-TABS session-strip drawer.
 *
 * Sibling of SettingsTabStripTest: the strip is the same sugar-widgets Tabs
 * frame (P2-2), so the widget-level laws are pinned once here at the unit
 * boundary while the Renderer suites pin the zone-splicing half.
 */
final class SessionTabStripTest extends TestCase
{
    public function testEmptyLabelsOrNoWidthRenderNothing(): void
    {
        self::assertSame(['', []], SessionTabStrip::render([], 0, 80, Theme::dark()));
        self::assertSame(['', []], SessionTabStrip::render(['A'], 0, 0, Theme::dark()));
    }

    public function testEveryTabFitsWithSeparatorsAndExactSpans(): void
    {
        [$line, $spans] = SessionTabStrip::render(['A', 'BB', 'C'], 0, 80, Theme::dark());

        self::assertSame(' A │ BB │ C ', Ansi::strip($line));
        self::assertSame([[0, 3, 0], [4, 8, 1], [9, 12, 2]], $spans);
    }

    public function testSpansIndexThePaintedColumns(): void
    {
        [$line, $spans] = SessionTabStrip::render(['Alpha', 'Beta'], 1, 80, Theme::dark());
        $plain = Ansi::strip($line);

        foreach ($spans as [$from, $to, $i]) {
            self::assertSame(' ' . ['Alpha', 'Beta'][$i] . ' ', mb_substr($plain, $from, $to - $from));
        }
    }

    public function testANarrowStripScrollsToKeepTheActiveTab(): void
    {
        $labels = ['One', 'Two', 'Three', 'Four', 'Five'];

        [$line, $spans] = SessionTabStrip::render($labels, 2, 14, Theme::dark());
        $plain = Ansi::strip($line);

        self::assertLessThanOrEqual(14, Width::string($plain));
        self::assertContains(2, array_column($spans, 2), 'the active tab is always painted');
        self::assertStringContainsString('Three', $plain);
    }

    public function testScrolledPastTheStartShowsALeadingMarkerAndOffsetsSpans(): void
    {
        [$line, $spans] = SessionTabStrip::render(['One', 'Two', 'Three', 'Four'], 3, 12, Theme::dark());
        $plain = Ansi::strip($line);

        self::assertStringStartsWith('‹', $plain);
        self::assertSame(1, $spans[0][0], 'spans start after the one-cell marker');
        self::assertSame(3, end($spans)[2]);
    }

    public function testTruncatedTailShowsATrailingMarker(): void
    {
        [$line, $spans] = SessionTabStrip::render(['One', 'Two', 'Three', 'Four'], 0, 12, Theme::dark());
        $plain = Ansi::strip($line);

        self::assertStringEndsWith('›', $plain);
        self::assertLessThan(4, count($spans));
    }

    public function testAWidthThatCannotHoldEvenOneTabCollapsesToTheMarksOnlyRow(): void
    {
        [$line, $spans] = SessionTabStrip::render(['Alpha', 'Beta', 'Gamma'], 1, 6, Theme::dark());

        self::assertSame([], $spans, 'a marks-only row carries nothing clickable');
        self::assertSame('‹›', Ansi::strip($line));
        self::assertLessThanOrEqual(6, Width::string($line));
    }

    public function testTheActiveTabIsStyledDifferentlyFromTheRest(): void
    {
        [$line] = SessionTabStrip::render(['A', 'B'], 1, 40, Theme::dark());

        self::assertNotSame(Ansi::strip($line), $line, 'styled output carries escapes');
        self::assertStringContainsString("\e[", $line);
    }
}
