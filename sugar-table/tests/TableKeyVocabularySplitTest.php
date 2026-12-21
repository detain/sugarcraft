<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Table\Column;
use SugarCraft\Table\PageNextMsg;
use SugarCraft\Table\PagePrevMsg;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\RowFirstMsg;
use SugarCraft\Table\RowLastMsg;
use SugarCraft\Table\RowNextMsg;
use SugarCraft\Table\RowPrevMsg;
use SugarCraft\Table\Table;
use SugarCraft\Table\TableKeyMap;

/**
 * ST-18 / sugar-table-008 pin: the imperative scroll roster (Table::KEY_*)
 * and the TEA cursor roster (TableKeyMap::CURSOR_*) are disjoint
 * vocabularies — no spelling serves both paths. KEY_HOME given to
 * handleScrollKey() scrolls; cursor motion from a string arrives only via
 * forName() and the CURSOR_* spellings.
 */
final class TableKeyVocabularySplitTest extends TestCase
{
    /**
     * 20 rows, viewport 5, cursor parked at row 10, window scrolled to sit
     * ON the cursor (10..14) — the one position where a HOME press has
     * visible scroll travel left under the ST-15 cursor-anchor law.
     */
    private function scrolledTable(): Table
    {
        $rows = [];
        for ($i = 0; $i < 20; $i++) {
            $rows[] = Row::new(RowData::from(['a' => (string) $i]));
        }

        return Table::fromColumns([Column::new('a', 'A', 4)])
            ->withRows($rows)
            ->withViewportHeight(5)
            ->withSelectedIndex(10)
            ->withScrollY(10);
    }

    /** @return array<string, string> constant name => spelling */
    private static function scrollRoster(): array
    {
        return [
            'KEY_ARROW_UP' => Table::KEY_ARROW_UP,
            'KEY_ARROW_DOWN' => Table::KEY_ARROW_DOWN,
            'KEY_PAGE_UP' => Table::KEY_PAGE_UP,
            'KEY_PAGE_DOWN' => Table::KEY_PAGE_DOWN,
            'KEY_HOME' => Table::KEY_HOME,
            'KEY_END' => Table::KEY_END,
        ];
    }

    /** @return array<string, string> constant name => spelling */
    private static function cursorRoster(): array
    {
        return [
            'CURSOR_UP' => TableKeyMap::CURSOR_UP,
            'CURSOR_DOWN' => TableKeyMap::CURSOR_DOWN,
            'CURSOR_PAGE_UP' => TableKeyMap::CURSOR_PAGE_UP,
            'CURSOR_PAGE_DOWN' => TableKeyMap::CURSOR_PAGE_DOWN,
            'CURSOR_HOME' => TableKeyMap::CURSOR_HOME,
            'CURSOR_END' => TableKeyMap::CURSOR_END,
        ];
    }

    public function testTheTwoRostersShareNoSpelling(): void
    {
        $scroll = \array_map('strtolower', self::scrollRoster());
        $cursor = \array_map('strtolower', self::cursorRoster());
        $this->assertSame([], \array_values(\array_intersect($scroll, $cursor)));
    }

    public function testScrollRosterKeepsItsSpellingsForInputCompatibility(): void
    {
        // The split is scoped in forName(), not by renaming the imperative
        // spellings — sugar-input's 'Home'/'ArrowUp' forms still fold (OG-4).
        $this->assertSame(
            ['arrowUp', 'arrowDown', 'pageUp', 'pageDown', 'home', 'end'],
            \array_values(self::scrollRoster()),
        );
    }

    public function testKeyHomeGivenToHandleScrollKeyScrolls(): void
    {
        $t = $this->scrolledTable();
        $this->assertSame(10, $t->scrollY());
        $this->assertSame(0, $t->scrollYForKey(Table::KEY_HOME));
        // Applied travel is cursor-anchored (ST-15): the window moves toward
        // the parked cursor at row 10 and stops with it on the bottom edge.
        $this->assertSame(6, $t->handleScrollKey(Table::KEY_HOME)->scrollY());
    }

    public function testScrollSpellingsNeverServeTheCursorPath(): void
    {
        foreach (self::scrollRoster() as $name => $spelling) {
            $this->assertNull(TableKeyMap::forName($spelling), $name);
            $this->assertNull(TableKeyMap::forName(\ucfirst($spelling)), $name);
        }
    }

    public function testCursorSpellingsNeverServeTheScrollPath(): void
    {
        $t = $this->scrolledTable();
        foreach (self::cursorRoster() as $name => $spelling) {
            $this->assertSame($t->scrollY(), $t->scrollYForKey($spelling), $name);
            $this->assertSame($t->scrollY(), $t->handleScrollKey($spelling)->scrollY(), $name);
        }
    }

    public function testCursorRosterResolvesToTheCursorIntents(): void
    {
        $this->assertInstanceOf(RowPrevMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_UP));
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_DOWN));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_PAGE_UP));
        $this->assertInstanceOf(PageNextMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_PAGE_DOWN));
        $this->assertInstanceOf(RowFirstMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_HOME));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_END));
    }
}
