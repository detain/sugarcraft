<?php

declare(strict_types=1);

namespace SugarCraft\Table\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\QuitMsg;
use SugarCraft\Table\Column;
use SugarCraft\Table\Row;
use SugarCraft\Table\RowData;
use SugarCraft\Table\RowFirstMsg;
use SugarCraft\Table\RowLastMsg;
use SugarCraft\Table\RowNextMsg;
use SugarCraft\Table\RowSelectedMsg;
use SugarCraft\Table\RowPrevMsg;
use SugarCraft\Table\PageNextMsg;
use SugarCraft\Table\PagePrevMsg;
use SugarCraft\Table\ScrollByMsg;
use SugarCraft\Table\ScrollColumnMsg;
use SugarCraft\Table\ClearSortMsg;
use SugarCraft\Table\ClickRowMsg;
use SugarCraft\Table\SortColumnMsg;
use SugarCraft\Table\Table;
use SugarCraft\Table\TableKeyMap;
use SugarCraft\Table\TableStep;
use SugarCraft\Table\ToggleCheckMsg;

/**
 * The TEA update path: Table implements the Core Model contract, and the
 * intent surface behind step()/update() must land on EXACTLY the state the
 * imperative API produces — cursor travel, paging, column pan, viewport
 * scroll, check toggle and sort — while unrelated messages pass through
 * unconsumed. Behavior pins ride the transitions; a coercion pin covers the
 * clamps and the two documented throws; the equivalence test is the
 * byte-snapshot (imperative view() vs TEA view()).
 */
final class TableTeaUpdateTest extends TestCase
{
    private const REVERSE_OPEN = "\x1b[0;7m";

    private function fiveRowTable(): Table
    {
        return Table::fromColumns([
            Column::new('id', 'ID', 4)->withAlignLeft(),
            Column::new('name', 'Name', 10)->withAlignLeft(),
        ])->withRows([
            Row::new(RowData::from(['id' => '1', 'name' => 'n1'])),
            Row::new(RowData::from(['id' => '2', 'name' => 'n2'])),
            Row::new(RowData::from(['id' => '3', 'name' => 'n3'])),
            Row::new(RowData::from(['id' => '4', 'name' => 'n4'])),
            Row::new(RowData::from(['id' => '5', 'name' => 'n5'])),
        ]);
    }

    private function threeRowTable(): Table
    {
        return Table::fromColumns([
            Column::new('id', 'ID', 4)->withAlignLeft(),
            Column::new('name', 'Name', 10)->withAlignLeft(),
        ])->withRows([
            Row::new(RowData::from(['id' => '1', 'name' => 'n1'])),
            Row::new(RowData::from(['id' => '2', 'name' => 'n2'])),
            Row::new(RowData::from(['id' => '3', 'name' => 'n3'])),
        ]);
    }

    public function testTheTableIsAModel(): void
    {
        $this->assertInstanceOf(Model::class, $this->threeRowTable());
        $this->assertNull($this->threeRowTable()->init());
        $this->assertNull($this->threeRowTable()->subscriptions());
    }

    public function testUpdateReturnsTheNextTableAndTheSelectionAnnouncement(): void
    {
        // Round-1 pinned cmd() null on travel; the real review (MINOR-1)
        // ruled the announcement path: a selection that MOVES emits
        // RowSelectedMsg through the Cmd channel.
        [$next, $cmd] = $this->threeRowTable()->update(new KeyMsg(KeyType::Down));

        $this->assertInstanceOf(Table::class, $next);
        $this->assertNotNull($cmd);
        $msg = $cmd();
        $this->assertInstanceOf(RowSelectedMsg::class, $msg);
        $this->assertSame(1, $msg->selectedIndex);
        $this->assertSame(1, $next->selectedIndex());
    }

    public function testCursorTravelThroughKeyMessages(): void
    {
        $t = $this->threeRowTable();

        $step = $t->step(new KeyMsg(KeyType::Down));
        $this->assertTrue($step->consumed());
        $this->assertTrue($step->changed());
        $this->assertSame(1, $step->table()->selectedIndex());

        $back = $step->table()->step(new KeyMsg(KeyType::Up));
        $this->assertSame(0, $back->table()->selectedIndex());

        $vimDown = $t->step(new KeyMsg(KeyType::Char, 'j'));
        $this->assertSame(1, $vimDown->table()->selectedIndex());
        $vimUp = $t->step(new KeyMsg(KeyType::Char, 'k'));
        $this->assertSame(0, $vimUp->table()->selectedIndex());
    }

    public function testHomeEndAndGTravelToTheViewEdges(): void
    {
        $t = $this->threeRowTable()->withSelectedIndex(2);

        $home = $t->step(new KeyMsg(KeyType::Home));
        $this->assertSame(0, $home->table()->selectedIndex());
        $end = $t->step(new KeyMsg(KeyType::End));
        $this->assertSame(2, $end->table()->selectedIndex());

        $fromVim = $t->step(new KeyMsg(KeyType::Char, 'k'))->table()->step(new KeyMsg(KeyType::Char, 'G'));
        $this->assertSame(2, $fromVim->table()->selectedIndex());
    }

    public function testEndOnASingleRowViewIsConsumedAtTheTail(): void
    {
        $t = Table::fromColumns([Column::new('id', 'ID', 4)->withAlignLeft()])
            ->withRows([Row::new(RowData::from(['id' => '1']))]);

        $step = $t->step(new RowLastMsg());

        $this->assertTrue($step->consumed());
        $this->assertSame(0, $step->table()->selectedIndex());
    }

    public function testRowIntentsOnAnEmptyViewAreConsumedAndInert(): void
    {
        $t = Table::fromColumns([Column::new('id', 'ID', 4)->withAlignLeft()])->withRows([]);

        foreach ([new RowNextMsg(), new RowPrevMsg(), new RowFirstMsg(), new RowLastMsg()] as $intent) {
            $step = $t->step($intent);
            $this->assertTrue($step->consumed(), $intent::class . ' must be answered');
            $this->assertFalse($step->changed(), $intent::class . ' on an empty view must not pretend to move');
        }
    }

    public function testPageIntentsRouteThroughTheImperativePaging(): void
    {
        $t = $this->threeRowTable()->withPageSize(2);

        $next = $t->step(new PageNextMsg());
        $this->assertSame(1, $next->table()->currentPage());
        $prev = $next->table()->step(new PagePrevMsg());
        $this->assertSame(0, $prev->table()->currentPage());

        // Without pagination there is a single page: consumed, parked at 0.
        $plain = $this->threeRowTable()->step(new PageNextMsg());
        $this->assertTrue($plain->consumed());
        $this->assertSame(0, $plain->table()->currentPage());

        // The n/p runes ride the same intents.
        $rune = $this->threeRowTable()->withPageSize(2)->step(new KeyMsg(KeyType::Char, 'n'));
        $this->assertSame(1, $rune->table()->currentPage());
    }

    public function testArrowPageKeysAreCursorAndPageMotionNotViewportScroll(): void
    {
        $t = $this->threeRowTable()->withViewportHeight(2);

        // PageDown maps to the page intent: with no page size it is the last
        // page already, consumed with the viewport left alone (the ST-15
        // followCursor law keeps the cursor on screen, so a bare wheel-less
        // page intent must not strand it).
        $step = $t->step(new KeyMsg(KeyType::PageDown));
        $this->assertTrue($step->consumed());
        $this->assertSame(0, $step->table()->scrollY());
    }

    public function testColumnPanIntentRoutesThroughScrollLeftRight(): void
    {
        $t = Table::fromColumns([
            Column::new('id', 'ID', 4)->withAlignLeft(),
            Column::new('name', 'Name', 10)->withAlignLeft(),
            Column::new('extra', 'Extra', 10)->withAlignLeft(),
        ])->withRows([
            Row::new(RowData::from(['id' => '1', 'name' => 'n1', 'extra' => 'e1'])),
            Row::new(RowData::from(['id' => '2', 'name' => 'n2', 'extra' => 'e2'])),
            Row::new(RowData::from(['id' => '3', 'name' => 'n3', 'extra' => 'e3'])),
        ])->withMaxTotalWidth(6);

        $right = $t->step(new ScrollColumnMsg(2));
        $this->assertTrue($right->changed());
        $this->assertSame(2, $right->table()->scrollX());

        $left = $right->table()->step(new ScrollColumnMsg(-1));
        $this->assertSame(1, $left->table()->scrollX());

        // Zero delta is answered and inert.
        $same = $t->step(new ScrollColumnMsg(0));
        $this->assertTrue($same->consumed());

        // The h/l runes pan one column each, the Left/Right arrows the same.
        $this->assertSame(1, $t->step(new KeyMsg(KeyType::Char, 'l'))->table()->scrollX());
        $this->assertSame(0, $t->step(new ScrollColumnMsg(1))->table()->step(new KeyMsg(KeyType::Char, 'h'))->table()->scrollX());
        $this->assertSame(1, $t->step(new KeyMsg(KeyType::Right))->table()->scrollX());
        $this->assertSame(0, $t->step(new ScrollColumnMsg(-1))->table()->scrollX(), 'pan left clamps at the data edge like the imperative');
    }

    public function testScrollByIsTheViewportOnlyPathAndClampsLikeTheImperative(): void
    {
        // Cursor 2 of 5, viewport 2: followCursor parks the window at 1.
        $t = $this->fiveRowTable()->withViewportHeight(2)->withSelectedIndex(2);

        $down = $t->step(new ScrollByMsg(1));
        $this->assertTrue($down->consumed());
        $this->assertSame(2, $down->table()->scrollY());

        // Raw travel to 5 would end at maxScrollY 3, but the ST-15 law
        // (window toward the cursor, never past it) pins the result at 2.
        $over = $t->step(new ScrollByMsg(10));
        $this->assertSame(2, $over->table()->scrollY());

        $up = $t->step(new ScrollByMsg(-1));
        $this->assertSame(1, $up->table()->scrollY());

        $deep = $t->step(new ScrollByMsg(-10));
        $this->assertSame(1, $deep->table()->scrollY());

        // Without a viewport maxScrollY is 0: consumed, scroll parked at 0.
        $noViewport = $this->threeRowTable()->step(new ScrollByMsg(5));
        $this->assertTrue($noViewport->consumed());
        $this->assertSame(0, $noViewport->table()->scrollY());
    }

    public function testWheelNotchesLandOnScrollBy(): void
    {
        // Cursor 2 of 5, viewport 2: window starts at 1 and the wheel rides
        // the ScrollBy clamps, so it travels toward the cursor and pins there.
        $t = $this->fiveRowTable()->withViewportHeight(2)->withSelectedIndex(2);

        $down = $t->step(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press));
        $this->assertTrue($down->consumed());
        $this->assertTrue($down->changed());
        $this->assertSame(2, $down->table()->scrollY());

        $pinned = $down->table()->step(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Press));
        $this->assertSame(2, $pinned->table()->scrollY());

        $up = $t->step(new MouseWheelMsg(0, 0, MouseButton::WheelUp, MouseAction::Press));
        $this->assertTrue($up->consumed());
        $this->assertSame(1, $up->table()->scrollY());

        $motion = $t->step(new MouseWheelMsg(0, 0, MouseButton::WheelDown, MouseAction::Motion));
        $this->assertFalse($motion->consumed());

        $otherButton = $t->step(new MouseWheelMsg(0, 0, MouseButton::Left, MouseAction::Press));
        $this->assertFalse($otherButton->consumed());
    }

    public function testSpaceTogglesTheCheckOnTheCursorRow(): void
    {
        $t = $this->threeRowTable()->withCheckMarks()->withSelectedIndex(1);

        $viaRune = $t->step(new KeyMsg(KeyType::Char, ' '));
        $this->assertTrue($viaRune->consumed());
        $this->assertCount(1, $viaRune->table()->checkedRows());

        $viaNamed = $t->step(new KeyMsg(KeyType::Space));
        $this->assertCount(1, $viaNamed->table()->checkedRows());

        $twice = $viaRune->table()->step(new ToggleCheckMsg());
        $this->assertCount(0, $twice->table()->checkedRows());
    }

    public function testClickRowIntentMovesTheCursorAndClamps(): void
    {
        $t = $this->threeRowTable();

        $step = $t->step(new ClickRowMsg(2));
        $this->assertTrue($step->consumed());
        $this->assertSame(2, $step->table()->selectedIndex());

        // Out-of-range clicks clamp exactly like withSelectedIndex().
        $over = $t->step(new ClickRowMsg(99));
        $this->assertSame(2, $over->table()->selectedIndex());

        // A raw click carries no resolved row: the map never invents one.
        $raw = $t->step(new MouseClickMsg(10, 4, MouseButton::Left, MouseAction::Press));
        $this->assertFalse($raw->consumed());
    }

    public function testSortIntentsRideTheExistingComparators(): void
    {
        $t = $this->threeRowTable();

        $sorted = $t->step(new SortColumnMsg('id'));
        $this->assertTrue($sorted->consumed());
        $sort = $sorted->table()->sortColumns();
        $this->assertCount(1, $sort);
        $this->assertSame('id', $sort[0]['key']);
        $this->assertTrue($sort[0]['asc']);

        // The toggle law: same key again flips direction (toggleSort).
        $flipped = $sorted->table()->step(new SortColumnMsg('id'));
        $this->assertFalse($flipped->table()->sortColumns()[0]['asc']);

        // Sort order must actually reorder the view through the comparator.
        $byName = $t->withRows([
            Row::new(RowData::from(['id' => '1', 'name' => 'zulu'])),
            Row::new(RowData::from(['id' => '2', 'name' => 'alpha'])),
        ])->step(new SortColumnMsg('name'));
        $view = $byName->table()->view();
        $this->assertLessThan(\strpos($view, 'zulu'), \strpos($view, 'alpha'), 'asc sort must put alpha first');

        $cleared = $byName->table()->step(new ClearSortMsg());
        $this->assertSame([], $cleared->table()->sortColumns());
    }

    public function testUnknownSortColumnThrowsLikeTheImperative(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->threeRowTable()->step(new SortColumnMsg('nope'));
    }

    public function testExplicitMissingCheckRowThrowsLikeTheImperative(): void
    {
        $this->expectException(\OutOfBoundsException::class);

        $this->threeRowTable()->withCheckMarks()->step(new ToggleCheckMsg(99));
    }

    public function testPassThroughMessagesAreNotConsumed(): void
    {
        $t = $this->threeRowTable();

        $release = $t->step(new KeyReleaseMsg(KeyType::Down));
        $this->assertFalse($release->consumed());
        $this->assertSame($t, $release->table());

        $chord = $t->step(new KeyMsg(KeyType::Down, '', false, true));
        $this->assertFalse($chord->consumed());

        $altChord = $t->step(new KeyMsg(KeyType::Char, 'j', true));
        $this->assertFalse($altChord->consumed());

        $shiftNamed = $t->step(new KeyMsg(KeyType::Down, '', false, false, true));
        $this->assertFalse($shiftNamed->consumed());

        $unmapped = $t->step(new KeyMsg(KeyType::F1));
        $this->assertFalse($unmapped->consumed());

        $foreign = $t->step(new QuitMsg());
        $this->assertFalse($foreign->consumed());
        $this->assertNull($foreign->cmd());
    }

    public function testIntentPassthroughIsIdentityAndReachesTheSameDispatch(): void
    {
        $t = $this->threeRowTable();
        $intent = new RowNextMsg();

        $viaEvent = $t->step(new KeyMsg(KeyType::Down));
        $viaIntent = $t->step($intent);

        $this->assertSame($viaEvent->table()->selectedIndex(), $viaIntent->table()->selectedIndex());
        $this->assertInstanceOf(RowNextMsg::class, TableKeyMap::resolve($intent));
        $this->assertSame($intent, TableKeyMap::resolve($intent));
    }

    public function testTheTeaPathProducesTheByteIdenticalFrameAsTheImperativePath(): void
    {
        $t = $this->threeRowTable();

        $teaView = $t->update(new KeyMsg(KeyType::Down))[0]->view();
        $imperativeView = $t->selectNext()->view();
        $this->assertSame($imperativeView, $teaView);

        // Literal byte pin: the reverse band opens exactly once, on the
        // cursor line, after a TEA cursor move.
        $lines = \explode("\n", $teaView);
        $selected = null;
        foreach ($lines as $line) {
            if (\str_contains($line, 'n2')) {
                $selected = $line;
            }
        }
        $this->assertNotNull($selected, 'the fixture must paint the row the intent targeted');
        $this->assertSame(1, \substr_count($selected, self::REVERSE_OPEN), 'one open of the reverse band for the whole row');
        foreach ($lines as $line) {
            if (!\str_contains($line, 'n2')) {
                $this->assertStringNotContainsString(self::REVERSE_OPEN, $line);
            }
        }
    }

    public function testStepAnswersTableStepWithTheSharedInstance(): void
    {
        $t = $this->threeRowTable();

        $untouched = $t->step(new QuitMsg());
        $this->assertInstanceOf(TableStep::class, $untouched);
        $this->assertSame($t, $untouched->table());
        $this->assertNull($untouched->cmd());

        $moved = $t->step(new RowNextMsg());
        $this->assertNotSame($t, $moved->table());
    }

    public function testCursorStringRosterResolvesThroughForNameOntoTheSameIntents(): void
    {
        $t = $this->threeRowTable();

        $mapped = TableKeyMap::forName(TableKeyMap::CURSOR_DOWN);
        $this->assertInstanceOf(RowNextMsg::class, $mapped);
        $this->assertSame(1, $t->step($mapped)->table()->selectedIndex());

        $this->assertInstanceOf(RowFirstMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_HOME));
        $this->assertInstanceOf(RowLastMsg::class, TableKeyMap::forName('CURSOREND'));
        $this->assertInstanceOf(PagePrevMsg::class, TableKeyMap::forName(TableKeyMap::CURSOR_PAGE_UP));
        $this->assertNull(TableKeyMap::forName('Enter'));
        // ST-18 split: the scroll roster is refused here and answered only
        // by handleScrollKey() — see TableKeyVocabularySplitTest.
        $this->assertNull(TableKeyMap::forName('home'));
    }


    public function testCursorTravelAnnouncesRowSelectedThroughTheCmdChannel(): void
    {
        $step = $this->threeRowTable()->step(new KeyMsg(KeyType::Down));

        $this->assertTrue($step->consumed());
        $msg = $step->cmd() === null ? null : ($step->cmd())();
        $this->assertInstanceOf(RowSelectedMsg::class, $msg);
        $this->assertSame(1, $msg->selectedIndex, 'the announcement carries the index that moved');
    }

    public function testTheAnnouncementFiresOnlyWhenTheNumberActuallyMoves(): void
    {
        // End on a single-row view clamps the cursor at 0: consumed, even a
        // fresh clone, but the selection never moved — nothing is announced.
        $single = Table::fromColumns([Column::new('id', 'ID', 4)->withAlignLeft()])
            ->withRows([Row::new(RowData::from(['id' => '1']))])
            ->step(new RowLastMsg());
        $this->assertTrue($single->consumed());
        $this->assertNull($single->cmd(), 'a clamped cursor that stays put emits nothing');

        // Scroll-by moves the viewport, never the cursor.
        $scrolled = $this->threeRowTable()->withViewportHeight(2)->step(new ScrollByMsg(1));
        $this->assertNull($scrolled->cmd());

        // A check toggle leaves the selection where it was.
        $checked = $this->threeRowTable()->withCheckMarks()->step(new ToggleCheckMsg());
        $this->assertNull($checked->cmd());
    }

    public function testEndToStartTravelAnnouncesTheLandingIndex(): void
    {
        $t = $this->threeRowTable()->withSelectedIndex(2);
        $step = $t->step(new RowFirstMsg());

        $this->assertSame(0, $step->table()->selectedIndex());
        $msg = $step->cmd() === null ? null : ($step->cmd())();
        $this->assertInstanceOf(RowSelectedMsg::class, $msg);
        $this->assertSame(0, $msg->selectedIndex);
    }
}
