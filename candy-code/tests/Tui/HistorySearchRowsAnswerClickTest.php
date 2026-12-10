<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\HistorySearch;

/**
 * D23 (plan :203): the Ctrl+G history box's painted rows are click zones.
 *
 * Same contract as the folder picker — a painted-geometry twin and an
 * absolute click — except the hit list can be empty (the no-match line is
 * not a row) and the click NEVER wraps: it lands on the painted row exactly,
 * where the keys circle. Accept still belongs to Enter alone.
 */
final class HistorySearchRowsAnswerClickTest extends TestCase
{
    private const ROWS = ['one', 'two', 'three', 'four'];

    public function testPaintedRowsAreZoneLinesAndNothingElse(): void
    {
        $theme = Theme::byName('dark');
        $search = HistorySearch::open(self::ROWS, '', 0);

        $page = $search->render(40, 16, $theme);
        $lines = $search->rowZoneLines(40, 16, $theme);

        // open() reverses: newest-first is four, three, two, one — four rows,
        // one screen (body = 16 - 5).
        self::assertSame([0, 1, 2, 3], \array_keys($lines));
        foreach ($lines as $line) {
            self::assertStringContainsString($line, $page);
        }
    }

    public function testScrolledWindowKeepsOnlyPaintedRows(): void
    {
        $theme = Theme::byName('dark');
        $search = HistorySearch::open(self::ROWS, '', 0);
        for ($i = 0; $i < 3; $i++) {
            [$search] = $search->update(new KeyMsg(KeyType::Down));
        }
        self::assertSame(3, $search->selectedIndex());

        // body = max(1, 8 - 5) = 3; the window around row 3 of 4 is [1, 4).
        $lines = $search->rowZoneLines(40, 8, $theme);
        self::assertSame([1, 2, 3], \array_keys($lines));
        $page = $search->render(40, 8, $theme);
        foreach ($lines as $line) {
            self::assertStringContainsString($line, $page);
        }
    }

    public function testClickSelectsWithoutAction(): void
    {
        $search = HistorySearch::open(self::ROWS, '', 0);

        [$next, $action] = $search->updateClick(2);
        self::assertSame(2, $next->selectedIndex());
        self::assertNull($action, 'accept stays Enter; a click only moves the highlight');
        self::assertSame(0, $search->selectedIndex(), 'the original is untouched');
    }

    public function testClickNeverWraps(): void
    {
        $search = HistorySearch::open(self::ROWS, '', 0);
        for ($i = 0; $i < 3; $i++) {
            [$search] = $search->update(new KeyMsg(KeyType::Down));
        }

        [$next, $action] = $search->updateClick(0);
        self::assertSame(0, $next->selectedIndex(), 'the click lands on the painted row exactly');
        self::assertNull($action);
    }

    public function testClickOnTheSelectedRowIsIdentity(): void
    {
        $search = HistorySearch::open(self::ROWS, '', 0);

        [$next, $action] = $search->updateClick(0);
        self::assertSame($search, $next);
        self::assertNull($action);
    }

    public function testClickOutsideTheRowsIsRefused(): void
    {
        $search = HistorySearch::open(self::ROWS, '', 0);

        [$low] = $search->updateClick(-1);
        self::assertSame($search, $low);
        [$high] = $search->updateClick(4);
        self::assertSame($search, $high);
    }

    public function testNoMatchListCarriesNoRows(): void
    {
        $theme = Theme::byName('dark');
        $search = HistorySearch::open(self::ROWS, '', 0);
        [$search] = $search->update(new KeyMsg(KeyType::Char, 'z'));
        self::assertSame([], $search->matches());

        self::assertSame([], $search->rowZoneLines(40, 16, $theme));
        [$next] = $search->updateClick(0);
        self::assertSame($search, $next);
    }
}
