<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\PermissionModal\BodySection;
use SugarCraft\Code\Tui\PermissionModal\PermissionModalFrame;
use SugarCraft\Code\Tui\PermissionModal\PermissionText;
use SugarCraft\Code\Tui\PermissionModal\SectionShrink;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;

/**
 * CC-UXD-01 (owner ruling OD-4): the permission modal SHRINKS TO FIT — its
 * box may be at most rows - 2 tall, so a hostile request (long prompt body,
 * unbounded PtyRun step blocks) can never push the answer keys below the
 * viewport, where the overlay's blind bottom-clip used to drop them.
 *
 * This file drives {@see PermissionModalFrame} directly: the priority shrink
 * (sections give rows back in their order, the answers never) and the scroll
 * window over what still does not fit, for every budget shape, including the
 * degenerate ones the live caller cannot build but a future refactor could.
 * The same rule end-to-end, through a real Chat holding a pending permission
 * request, is pinned in {@see \SugarCraft\Code\Tests\RendererTest}.
 */
final class PermissionModalHeightTest extends TestCase
{
    private const INNER = 54;

    public function testTheHeightInvariantHoldsForEveryBudgetShape(): void
    {
        $top = ['title'];
        $body = self::rows('body', 9);
        $bottom = self::rows('answer', 5);

        foreach (range(1, 20) as $budget) {
            foreach (range(0, 12) as $scroll) {
                $view = self::compose($top, $body, $bottom, $budget, $scroll);
                self::assertLessThanOrEqual($budget, \count($view->rows), "budget {$budget}, scroll {$scroll}");
                self::assertGreaterThanOrEqual(0, $view->maxScroll);
            }
        }
    }

    public function testNothingChangesWhenEverythingFits(): void
    {
        $view = self::compose(['title'], self::rows('body', 3), self::rows('answer', 4), 8, 0);

        self::assertSame(['title', ...self::rows('body', 3), ...self::rows('answer', 4)], $view->rows);
        self::assertSame(0, $view->maxScroll, 'a body that fits has nothing to scroll');
    }

    public function testAnOverflowingBodyBecomesAWindowWithTheAnswersWholeBelowIt(): void
    {
        $body = self::rows('body', 10);
        $bottom = self::rows('answer', 4);

        $view = self::compose(['title'], $body, $bottom, 9, 0);

        self::assertCount(9, $view->rows);
        self::assertSame('title', $view->rows[0], 'the title stays when the window still has room beside it');
        self::assertSame(\array_slice($body, 0, 3), \array_slice($view->rows, 1, 3));
        self::assertStringContainsString('1–3 of 10', self::visible($view->rows[4]), 'the window says which lines it shows');
        self::assertSame($bottom, \array_slice($view->rows, 5), 'every answer row rides below the window');
        self::assertSame(7, $view->maxScroll);
        self::assertSame(2, $view->page, 'a page keeps one row of overlap');
    }

    public function testScrollingMovesTheWindowAndClampsAtTheEnd(): void
    {
        $body = self::rows('body', 10);

        $scrolled = self::compose([], $body, ['answer'], 5, 3);
        self::assertSame(\array_slice($body, 3, 3), \array_slice($scrolled->rows, 0, 3));
        self::assertStringContainsString('4–6 of 10', self::visible($scrolled->rows[3]));

        $past = self::compose([], $body, ['answer'], 5, 99);
        self::assertSame(\array_slice($body, 7, 3), \array_slice($past->rows, 0, 3), 'a scroll past the end shows the last rows');
    }

    public function testThePathologicalBudgetScrollsTheWholeFrame(): void
    {
        $bottom = self::rows('answer', 8);

        $view = self::compose(['title'], self::rows('body', 10), $bottom, 5, 0);

        self::assertSame('title', $view->rows[0], 'nothing can be pinned: the merged frame leads with the title');
        self::assertLessThanOrEqual(5, \count($view->rows));
        self::assertSame(15, $view->maxScroll, 'nineteen rows through a four-row window plus the scroll line');

        $seen = [];
        foreach (range(0, $view->maxScroll) as $scroll) {
            $frame = self::compose(['title'], self::rows('body', 10), $bottom, 5, $scroll);
            self::assertLessThanOrEqual(5, \count($frame->rows));
            foreach ($frame->rows as $row) {
                $seen[] = self::visible($row);
            }
        }

        foreach ([...self::rows('body', 10), ...self::rows('answer', 8)] as $row) {
            self::assertContains($row, $seen, "no row may hide at every scroll: {$row}");
        }
    }

    public function testABudgetOfOneKeepsASingleRowWithoutThrowing(): void
    {
        $view = self::compose(['title'], self::rows('body', 3), self::rows('answer', 3), 1, 0);

        self::assertCount(1, $view->rows);
        self::assertSame('title', $view->rows[0], 'the degenerate one-row window leads with the title; live budgets never go this small');
    }

    public function testWithRoomForOnlyOneBodyRowTheWholeFrameScrolls(): void
    {
        $bottom = self::rows('answer', 3);

        $view = self::compose(['title'], self::rows('body', 3), $bottom, 4, 0);

        self::assertLessThanOrEqual(4, \count($view->rows));
        self::assertGreaterThan(0, $view->maxScroll, 'a pinned bottom that steals the whole window sends the frame into the scroll');

        $seen = [];
        foreach (range(0, $view->maxScroll) as $scroll) {
            $frame = self::compose(['title'], self::rows('body', 3), $bottom, 4, $scroll);
            self::assertLessThanOrEqual(4, \count($frame->rows));
            foreach ($frame->rows as $row) {
                $seen[] = self::visible($row);
            }
        }

        foreach (['title', ...self::rows('body', 3), ...$bottom] as $row) {
            self::assertContains($row, $seen, "no row may hide at every scroll: {$row}");
        }

        self::assertStringContainsString('to scroll', implode(' ', $seen), 'the clipped frame advertises its scroll');
    }

    public function testAOneRowShortPaneReachesEveryCommandRowThroughTheScroll(): void
    {
        // The regression shape: a pane so short the answers fill it and the
        // command rows used to vanish with no scroll line and dead arrows.
        $bottom = self::rows('answer', 1);

        $view = self::compose(['title'], self::rows('body', 6), $bottom, 2, 0);

        self::assertLessThanOrEqual(2, \count($view->rows));
        self::assertGreaterThan(0, $view->maxScroll);

        $seen = [];
        foreach (range(0, $view->maxScroll) as $scroll) {
            foreach (self::compose(['title'], self::rows('body', 6), $bottom, 2, $scroll)->rows as $row) {
                $seen[] = self::visible($row);
            }
        }

        foreach (['title', ...self::rows('body', 6), ...$bottom] as $row) {
            self::assertContains($row, $seen, "the command rows must stay reachable: {$row}");
        }
    }

    public function testTheShrinkDropsTheNoteFirstThenCutsMiddlesThenProse(): void
    {
        $sections = [
            new BodySection(self::rows('cmd', 6), SectionShrink::Middle, 2),
            new BodySection(self::rows('note', 2), SectionShrink::Drop, 1, true),
            new BodySection(self::rows('hook', 6), SectionShrink::Tail, 4, true),
        ];

        // 6 + (1 + 2) + (1 + 6) = 16 rows; 13 rows of room drop just the note.
        $noteGone = PermissionModalFrame::flatten(self::shrink($sections, 13));
        self::assertSame([...self::rows('cmd', 6), '', ...self::rows('hook', 6)], $noteGone);

        // 10 rows: the note goes, then the command's middle down to its floor.
        $middle = PermissionModalFrame::flatten(self::shrink($sections, 10));
        self::assertCount(10, $middle);
        self::assertSame('cmd-1', $middle[0]);
        self::assertStringContainsString('more lines', self::visible($middle[1]));
        self::assertSame('cmd-6', $middle[2], 'the command keeps its tail, where `| sh` would be');
        self::assertSame(self::rows('hook', 6), \array_slice($middle, 4));

        // 6 rows: the hook's message gives up its end too, never the start.
        $prose = PermissionModalFrame::flatten(self::shrink($sections, 6));
        self::assertCount(6, $prose);
        self::assertSame('hook-1', $prose[4]);
        self::assertStringContainsString('5 more lines', self::visible($prose[5]));
    }

    public function testAKeptSectionIsNeverShrunk(): void
    {
        $sections = [new BodySection(self::rows('header', 5)), new BodySection(self::rows('hook', 5), SectionShrink::Tail, 4)];

        $shrunk = PermissionModalFrame::flatten(self::shrink($sections, 4));

        self::assertSame(self::rows('header', 5), \array_slice($shrunk, 0, 5), 'Keep sections stay whole; the window scrolls them');
    }

    public function testAMiddleCutTailNeverOpensOnAWrappedDiffRow(): void
    {
        $rows = ['-a', '-b', '+c', '+d', '+e', '+f long', PermissionText::DIFF_CONTINUATION . 'tail of f'];

        $shrunk = PermissionModalFrame::flatten(self::shrink([new BodySection($rows, SectionShrink::Middle, 3)], 4));

        self::assertContains('+f long', $shrunk, 'the line the tail ends on shows whole, not dropped');
        foreach ($shrunk as $at => $row) {
            if (str_starts_with($row, PermissionText::DIFF_CONTINUATION)) {
                self::assertGreaterThan(0, $at);
                self::assertStringNotContainsString('more lines', self::visible($shrunk[$at - 1]), 'the tail starts on a whole line, never on a continuation');
            }
        }
    }

    public function testTheMarkersFitTheInnerWidthOnANarrowModal(): void
    {
        $view = PermissionModalFrame::compose([], self::rows('body', 20), ['answer'], 4, 0, Theme::dark(), 12);
        foreach ($view->rows as $row) {
            self::assertLessThanOrEqual(12, Width::of(self::visible($row)));
        }

        $shrunk = PermissionModalFrame::flatten(PermissionModalFrame::shrink([new BodySection(self::rows('hook', 20), SectionShrink::Tail, 4)], 3, Theme::dark(), 12));
        self::assertLessThanOrEqual(12, Width::of(self::visible(end($shrunk) ?: '')));
    }

    // ---- helpers ----------------------------------------------------------

    /**
     * @param list<string> $top
     * @param list<string> $body
     * @param list<string> $bottom
     */
    private static function compose(array $top, array $body, array $bottom, int $budget, int $scroll): \SugarCraft\Code\Tui\PermissionModal\PermissionModalView
    {
        return PermissionModalFrame::compose($top, $body, $bottom, $budget, $scroll, Theme::dark(), self::INNER);
    }

    /**
     * @param list<BodySection> $sections
     *
     * @return list<BodySection>
     */
    private static function shrink(array $sections, int $room): array
    {
        return PermissionModalFrame::shrink($sections, $room, Theme::dark(), self::INNER);
    }

    /** @return list<string> */
    private static function rows(string $name, int $count): array
    {
        return array_values(array_map(static fn (int $i): string => $name . '-' . $i, range(1, $count)));
    }

    private static function visible(string $row): string
    {
        return Sanitize::untrusted($row);
    }
}
