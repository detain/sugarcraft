<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Tabs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Style\Style;
use SugarCraft\Widgets\Tabs\ScrollWindow;
use SugarCraft\Widgets\Tabs\TabSpan;
use SugarCraft\Widgets\Tabs\Tabs;
use SugarCraft\Widgets\Tabs\TabWidthPolicy;

/**
 * SW-W07: the `Tabs::strip()` preset and the marks-alone narrow-width
 * default. The preset is pinned byte-identical to the 8-setter chain the
 * three candy-code strips (session, settings, media-form) each copied by
 * hand — that chain is captured here as the fixture it replaces — and
 * `TabSpan::hitSpans()` is pinned to the `array_map` they each repeated.
 * The narrow default (sugar-widgets-009) draws the scroll marks alone
 * where the consumer guard used to, and the ClipActive opt-out restores
 * the historical clipped bytes.
 */
final class TabsStripTest extends TestCase
{
    /** @var list<string> */
    private const LABELS = ['Home', 'Profile', 'Settings'];

    /** The styles the candy-code shell theme feeds the strips. */
    private const DIVIDER = '#888888';


    private const ACTIVE = '#00ff00';

    private const INACTIVE = '#cccccc';

    private const MARK = '#666666';

    /**
     * The exact chain the three consumers write (sugar-widgets-008
     * fixture): the preset must be byte-identical to this, not a
     * re-interpretation of it.
     */
    private static function boilerplate(array $labels, int $width, int $active): Tabs
    {
        $mark = Style::new()->foreground(Color::hex(self::MARK));

        return Tabs::new($labels, $width)
            ->withDivider('│')
            ->withDividerStyle(Style::new()->foreground(Color::hex(self::DIVIDER)))
            ->withActiveStyle(Style::new()->foreground(Color::hex(self::ACTIVE))->bold()->reverse())
            ->withInactiveStyle(Style::new()->foreground(Color::hex(self::INACTIVE)))
            ->withLabelPadding(1, 1)
            ->withScrollMarks('‹', '›', $mark, separatorAfterLeft: false, separatorBeforeRight: false)
            ->withScrollWindow(ScrollWindow::FirstKeepingActive)
            ->withActive($active);
    }

    private static function preset(array $labels, int $width, int $active): Tabs
    {
        return Tabs::strip(
            $labels,
            $width,
            $active,
            Style::new()->foreground(Color::hex(self::DIVIDER)),
            Style::new()->foreground(Color::hex(self::ACTIVE))->bold()->reverse(),
            Style::new()->foreground(Color::hex(self::INACTIVE)),
            Style::new()->foreground(Color::hex(self::MARK)),
        );
    }

    public function testPresetIsByteIdenticalToTheConsumerBoilerplate(): void
    {
        foreach ([40, 20, 13, 9, 5] as $width) {
            foreach (array_keys(self::LABELS) as $active) {
                $where = "width {$width}, active {$active}";
                $this->assertSame(
                    self::boilerplate(self::LABELS, $width, $active)->view(),
                    self::preset(self::LABELS, $width, $active)->view(),
                    $where,
                );
                $this->assertSame(
                    self::spanTriples(self::boilerplate(self::LABELS, $width, $active)),
                    self::spanTriples(self::preset(self::LABELS, $width, $active)),
                    $where,
                );
            }
        }
    }

    public function testPresetFramesArePinned(): void
    {
        $bar = self::preset(self::LABELS, 40, 1);

        $this->assertSame(
            "\e[38;2;204;204;204m Home \e[0m\e[38;2;136;136;136m│\e[0m\e[1;7m\e[38;2;0;255;0m Profile \e[0m\e[38;2;136;136;136m│\e[0m\e[38;2;204;204;204m Settings \e[0m",
            $bar->view(),
        );
        $this->assertSame(1, $bar->active());
        $this->assertSame([[0, 0, 6], [1, 7, 16], [2, 17, 27]], self::spanTriples($bar));
    }

    public function testPresetCarriesTheStripChrome(): void
    {
        $bar = self::preset(self::LABELS, 40, 0);

        $this->assertSame('│', $bar->divider);
        $this->assertSame('‹', $bar->leftMark);
        $this->assertSame('›', $bar->rightMark);
        $this->assertFalse($bar->separatorAfterLeft);
        $this->assertFalse($bar->separatorBeforeRight);
        $this->assertSame(ScrollWindow::FirstKeepingActive, $bar->scrollWindow);
        $this->assertSame(TabWidthPolicy::MarksWhenClipped, $bar->widthPolicy);
    }

    public function testMarkStyleDefaultsToUnstyled(): void
    {
        $bar = Tabs::strip(
            self::LABELS,
            40,
            0,
            Style::new()->foreground(Color::hex(self::DIVIDER)),
            Style::new()->bold(),
            Style::new(),
        );

        $this->assertNull($bar->markStyle);
    }

    public function testHitSpansMatchesTheConsumerArrayMap(): void
    {
        $bar = self::preset(self::LABELS, 40, 1);
        $manual = array_map(
            static fn(TabSpan $span): array => [$span->start, $span->end, $span->index],
            $bar->spans(),
        );

        $this->assertSame($manual, TabSpan::hitSpans($bar->spans()));
    }

    public function testHitSpansOfAnEmptyBarIsEmpty(): void
    {
        $this->assertSame([], TabSpan::hitSpans([]));
    }

    public function testHitSpansReportsStartEndIndexInThatOrder(): void
    {
        $bar = self::preset(self::LABELS, 40, 1);

        $this->assertSame([[0, 6, 0], [7, 16, 1], [17, 27, 2]], TabSpan::hitSpans($bar->spans()));
    }

    // ── narrow-width policy (sugar-widgets-009) ──────────────────────────────

    public function testDefaultNarrowBarShowsMarksNotClippedActive(): void
    {
        // ' Home ' (6 cells) cannot be drawn whole in width 5: the default
        // draws the mark alone, exactly what the consumer guard returned.
        $bar = self::preset(self::LABELS, 5, 0);

        $this->assertSame("\e[38;2;102;102;102m›\e[0m", $bar->view());
        $this->assertSame([], $bar->spans());
        $this->assertStringNotContainsString('Hom', $bar->view());
    }

    public function testDefaultNarrowBarWithBothMarks(): void
    {
        $bar = self::preset(['Home', 'Profile', 'Settings'], 5, 1);

        $this->assertSame("\e[38;2;102;102;102m‹\e[0m\e[38;2;102;102;102m›\e[0m", $bar->view());
        $this->assertSame([], $bar->spans());
    }

    public function testOptOutRestoresTheOldClippedBytes(): void
    {
        $clip = self::preset(self::LABELS, 5, 0)->withClipActiveAtNarrowWidth();

        $this->assertSame(
            "\e[1;7m\e[38;2;0;255;0m Hom\e[0m\e[38;2;102;102;102m›\e[0m",
            $clip->view(),
        );
        $this->assertSame([[0, 0, 4]], self::spanTriples($clip));
    }

    public function testPolicySetterRoundTrips(): void
    {
        $bar = self::preset(self::LABELS, 5, 0);

        $this->assertSame(TabWidthPolicy::MarksWhenClipped, $bar->widthPolicy);
        $this->assertSame(TabWidthPolicy::ClipActive, $bar->withWidthPolicy(TabWidthPolicy::ClipActive)->widthPolicy);
        $this->assertSame(
            TabWidthPolicy::MarksWhenClipped,
            $bar->withClipActiveAtNarrowWidth(false)->widthPolicy,
        );
        $this->assertNotSame($bar, $bar->withWidthPolicy(TabWidthPolicy::ClipActive));
    }

    public function testLoneOversizedTabStaysClipped(): void
    {
        // Nothing scrolls away, so marks would promise a scroll with
        // nowhere to go — the marks-alone frame is empty and the tab is
        // drawn clipped rather than the bar going blank.
        $bar = self::preset(['Wide label'], 5, 0);

        $this->assertSame(
            "\e[1;7m\e[38;2;0;255;0m Wid\e[0m\e[38;2;102;102;102m›\e[0m",
            $bar->view(),
        );
        $this->assertSame([[0, 0, 4]], self::spanTriples($bar));
    }

    /** @return list<array{int, int, int}> */
    private static function spanTriples(Tabs $tabs): array
    {
        return array_map(static fn(TabSpan $s): array => [$s->index, $s->start, $s->end], $tabs->spans());
    }
}
