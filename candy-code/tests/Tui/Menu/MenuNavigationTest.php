<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Menu;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Menu\MenuNode;
use SugarCraft\Code\Tui\Menu\MenuTree;
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuSelectedMsg;
use SugarCraft\Widgets\Menu\MenuStep;

/**
 * Every key at every depth of the bar's menu ({@see MenuBar::keyOn()} over
 * the sugar-widgets {@see Menu} that {@see MenuBar::openOn()} builds), plus
 * the hover preview ({@see MenuBar::hoverOn()}): movement wraps and skips,
 * right/left each carry their two meanings, escape pops exactly one level
 * per press.
 *
 * Ported from the unit tests of candy-code's own cursor and step classes,
 * deleted when the bar's state moved onto sugar-widgets' Menu: each test
 * keeps the name and the expectations of the one it replaces, read through the Menu
 * (its cursor path is `[title, ...rows]`, so {@see MenuBar::rowsOf()} is the
 * old cursor's `rows` and `path[0] + 1` its `menu`).
 */
final class MenuNavigationTest extends TestCase
{
    protected function setUp(): void
    {
        MenuBar::closeMenu();
    }

    protected function tearDown(): void
    {
        MenuBar::closeMenu();
    }

    /**
     * Menu 1 Session: new, ─, open (disabled), recent ▸ (a, b), quit.
     * Menu 2 Agent: [auto], models ▸ (fast, deep), stop.
     * Menu 3 View: panes ▸ (chat, dock ▸ (left, right)), theme.
     */
    private function cursorTree(): MenuTree
    {
        return MenuTree::new([
            MenuNode::submenu('sub:session', 'Session', [
                MenuNode::command('cmd:new', 'New'),
                MenuNode::separator(),
                MenuNode::command('cmd:open', 'Open', enabled: false),
                MenuNode::submenu('sub:recent', 'Recent', [
                    MenuNode::command('cmd:recent-a', 'Alpha'),
                    MenuNode::command('cmd:recent-b', 'Beta'),
                ]),
                MenuNode::command('cmd:quit', 'Quit'),
            ]),
            MenuNode::submenu('sub:agent', 'Agent', [
                MenuNode::command('cmd:auto', 'Auto'),
                MenuNode::submenu('sub:models', 'Models', [
                    MenuNode::command('cmd:fast', 'Fast'),
                    MenuNode::command('cmd:deep', 'Deep'),
                ]),
                MenuNode::command('cmd:stop', 'Stop'),
            ]),
            MenuNode::submenu('sub:view', 'View', [
                MenuNode::submenu('sub:panes', 'Panes', [
                    MenuNode::command('cmd:chat', 'Chat'),
                    MenuNode::submenu('sub:dock', 'Dock', [
                        MenuNode::command('cmd:dock-left', 'Left'),
                        MenuNode::command('cmd:dock-right', 'Right'),
                    ]),
                ]),
                MenuNode::command('cmd:theme', 'Theme'),
            ]),
        ]);
    }

    /** Feed one key and keep the next menu, as the bar's keyboard does. */
    private static function key(Menu $menu, string $key): Menu
    {
        return MenuBar::keyOn($menu, $key)->menu();
    }

    /** The 1-based title an open menu sits under (the old cursor's `menu`). */
    private static function title(Menu $menu): int
    {
        return $menu->cursor->path[0] + 1;
    }

    /** The id a step's choice names, or null when it chose nothing. */
    private static function chosenId(MenuStep $step): ?string
    {
        $cmd = $step->cmd();
        $msg = $cmd === null ? null : $cmd();

        return $msg instanceof MenuSelectedMsg ? $msg->id : null;
    }

    public function testClosedAndOpenStates(): void
    {
        $tree = $this->cursorTree();

        $closed = MenuBar::openOn($tree, 0);
        self::assertTrue($closed->isClosed());
        self::assertSame([], MenuBar::rowsOf($closed));

        $opened = MenuBar::openOn($tree, 1);
        self::assertFalse($opened->isClosed());
        self::assertSame(1, self::title($opened));
        // First selectable row: 0 here, but the opening walk must skip on a
        // dropdown that starts with a separator.
        self::assertSame([0], MenuBar::rowsOf($opened));
        self::assertSame([0, 0], $opened->cursor->path);

        self::assertTrue(MenuBar::openOn($tree, 0)->isClosed());
        self::assertTrue(MenuBar::openOn($tree, 4)->isClosed());
    }

    public function testOpeningSkipsAheadToTheFirstSelectableRow(): void
    {
        $tree = MenuTree::new([
            MenuNode::submenu('sub:pad', 'Pad', [
                MenuNode::separator(),
                MenuNode::command('cmd:only', 'Only'),
            ]),
        ]);

        self::assertSame([1], MenuBar::rowsOf(MenuBar::openOn($tree, 1)));
    }

    public function testDownSkipsSeparatorsAndDisabledRowsAndWraps(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);

        $menu = self::key($menu, 'down');
        self::assertSame([3], MenuBar::rowsOf($menu), 'separator and disabled row are skipped');

        $menu = self::key($menu, 'down');
        self::assertSame([4], MenuBar::rowsOf($menu));

        $menu = self::key($menu, 'down');
        self::assertSame([0], MenuBar::rowsOf($menu), 'movement wraps around the panel');
    }

    public function testUpWrapsAndSkipsBackwards(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);

        $menu = self::key($menu, 'up');
        self::assertSame([4], MenuBar::rowsOf($menu), 'up from the first row lands on the last');

        $menu = self::key($menu, 'up');
        self::assertSame([3], MenuBar::rowsOf($menu));

        $menu = self::key($menu, 'up');
        self::assertSame([0], MenuBar::rowsOf($menu), 'up skips the disabled row and the separator');
    }

    public function testVimLettersMirrorTheArrows(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);

        self::assertSame(MenuBar::rowsOf(self::key($menu, 'down')), MenuBar::rowsOf(self::key($menu, 'j')));
        self::assertSame(MenuBar::rowsOf(self::key($menu, 'up')), MenuBar::rowsOf(self::key($menu, 'k')));
        self::assertSame(MenuBar::rowsOf(self::key($menu, 'right')), MenuBar::rowsOf(self::key($menu, 'l')));
        self::assertSame(MenuBar::rowsOf(self::key($menu, 'left')), MenuBar::rowsOf(self::key($menu, 'h')));
    }

    public function testRightOnASubmenuRowEntersIt(): void
    {
        $menu = self::key(MenuBar::openOn($this->cursorTree(), 1), 'down');
        self::assertSame([3], MenuBar::rowsOf($menu));

        $step = MenuBar::keyOn($menu, 'right');
        self::assertSame([3, 0], MenuBar::rowsOf($step->menu()), 'the child opens at its first row');
        self::assertNull(self::chosenId($step));
        self::assertNull($step->menu()->preview(), 'entering is not a preview');
    }

    public function testRightOnALeafOpensTheNextMenu(): void
    {
        $tree = $this->cursorTree();
        $menu = MenuBar::openOn($tree, 1);

        $step = MenuBar::keyOn($menu, 'right');
        self::assertSame(2, self::title($step->menu()));
        self::assertSame([0], MenuBar::rowsOf($step->menu()));

        $last = self::key(MenuBar::openOn($tree, 3), 'down');
        self::assertSame([1], MenuBar::rowsOf($last), 'Theme is a leaf row');
        self::assertSame(1, self::title(self::key($last, 'right')), 'the bar wraps');
    }

    public function testLeftPopsAnEnteredSubmenuAndAtMenuDepthOpensThePrevious(): void
    {
        $entered = self::key(self::key(MenuBar::openOn($this->cursorTree(), 1), 'down'), 'right');
        self::assertSame([3, 0], MenuBar::rowsOf($entered));

        $popped = self::key($entered, 'left');
        self::assertSame([3], MenuBar::rowsOf($popped));
        self::assertSame(1, self::title($popped), 'left inside a child stays in the same menu');

        $previous = self::key($popped, 'left');
        self::assertSame(3, self::title($previous), 'left at menu depth walks the bar backwards');
        self::assertSame([0], MenuBar::rowsOf($previous));
    }

    public function testEnterChoosesALeafAndOpensASubmenu(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);

        $choice = MenuBar::keyOn($menu, 'enter');
        self::assertSame('cmd:new', self::chosenId($choice));
        // The old cursor left the closing to the caller (MenuBar closed it on
        // every non-toggle choice); the menu-bar modes close it themselves.
        self::assertTrue($choice->menu()->isClosed(), 'choosing a command closes the menu');

        $submenuPress = MenuBar::keyOn(self::key($menu, 'down'), 'enter');
        self::assertNull(self::chosenId($submenuPress));
        self::assertSame([3, 0], MenuBar::rowsOf($submenuPress->menu()));
    }

    public function testEscapePopsExactlyOneLevelPerPress(): void
    {
        $deep = MenuBar::openOn($this->cursorTree(), 3);
        foreach (['enter', 'down', 'right'] as $key) {
            $deep = self::key($deep, $key);
        }
        self::assertSame([0, 1, 0], MenuBar::rowsOf($deep));

        $one = self::key($deep, 'escape');
        self::assertSame([0, 1], MenuBar::rowsOf($one));
        self::assertFalse($one->isClosed());

        $two = self::key($one, 'escape');
        self::assertSame([0], MenuBar::rowsOf($two));

        $three = self::key($two, 'escape');
        self::assertTrue($three->isClosed(), 'at depth one escape closes the menu');
    }

    public function testDepthTwoNavigationTouchesOnlyTheInnermostPanel(): void
    {
        $dock = MenuBar::openOn($this->cursorTree(), 3);
        foreach (['enter', 'down', 'right'] as $key) {
            $dock = self::key($dock, $key);
        }
        self::assertSame([0, 1, 0], MenuBar::rowsOf($dock));
        self::assertSame([2, 0, 1, 0], $dock->cursor->path);

        $moved = self::key($dock, 'down');
        self::assertSame([0, 1, 1], MenuBar::rowsOf($moved));

        $wrapped = self::key($moved, 'down');
        self::assertSame([0, 1, 0], MenuBar::rowsOf($wrapped), 'wrap happens inside the dock panel only');

        self::assertSame('cmd:dock-left', self::chosenId(MenuBar::keyOn($wrapped, 'enter')));
    }

    public function testHoverHighlightsAndExpandsWithoutEntering(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 2);

        $hovered = MenuBar::hoverOn($menu, [1]);
        self::assertNotNull($hovered);
        self::assertSame([1], MenuBar::rowsOf($hovered), 'hover does not deepen the cursor');
        self::assertNotNull($hovered->preview(), 'a submenu row previews its child');

        $onLeaf = MenuBar::hoverOn($menu, [2]);
        self::assertNotNull($onLeaf);
        self::assertSame([2], MenuBar::rowsOf($onLeaf));
        self::assertNull($onLeaf->preview());
    }

    public function testMovementDropsTheHoverPreview(): void
    {
        $hovered = MenuBar::hoverOn(MenuBar::openOn($this->cursorTree(), 2), [1]);
        self::assertNotNull($hovered);

        $moved = self::key($hovered, 'down');
        self::assertNull($moved->preview());
        self::assertSame([2], MenuBar::rowsOf($moved));
    }

    public function testHoverIgnoresRowsTheCursorMayNotRestOn(): void
    {
        $tree = $this->cursorTree();
        $menu = MenuBar::openOn($tree, 1);

        self::assertNull(MenuBar::hoverOn($menu, [1]), 'a separator cannot be hovered');
        self::assertNull(MenuBar::hoverOn($menu, [2]), 'a disabled row cannot be hovered');
        self::assertNull(MenuBar::hoverOn($menu, [9]), 'a path off the tree cannot be hovered');
        self::assertNull(MenuBar::hoverOn($menu, []), 'hovering the bar itself is not a row move');
        self::assertNull(MenuBar::hoverOn(MenuBar::openOn($tree, 0), [0]), 'nothing hovers a closed menu');
    }

    public function testKeysAreCaseInsensitive(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);

        self::assertSame(MenuBar::rowsOf(self::key($menu, 'down')), MenuBar::rowsOf(self::key($menu, 'DOWN')));
        self::assertTrue(self::key($menu, 'ESCAPE')->isClosed());
    }

    public function testUnboundAndNoSelectableRowCasesLeaveTheCursorAlone(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);

        foreach (['x', ''] as $key) {
            $step = MenuBar::keyOn($menu, $key);
            self::assertSame($menu, $step->menu());
            self::assertFalse($step->consumed(), "'{$key}' is not the menu's key, so it falls through");
        }

        $dead = MenuTree::new([
            MenuNode::submenu('sub:dead', 'Dead', [
                MenuNode::command('cmd:no', 'No', enabled: false),
            ]),
        ]);
        $stuck = MenuBar::openOn($dead, 1);
        self::assertSame([0], MenuBar::rowsOf($stuck), 'a dropdown of dead rows still opens on row zero');
        self::assertSame($stuck, self::key($stuck, 'down'));
        self::assertNull(self::chosenId(MenuBar::keyOn($stuck, 'enter')), 'a disabled row is never chosen');

        // Deliberate change from the retired MenuCursor, which handed back
        // the same cursor here and so let Down/Enter fall through to the
        // dashboard or picker behind the open menu (the bug 4 symptom). An
        // open menu owns its keys even when it has nowhere to move.
        foreach (['down', 'up', 'enter'] as $key) {
            self::assertTrue(MenuBar::keyOn($stuck, $key)->consumed(), "'{$key}' on a dead dropdown is the menu's, not the pane's behind it");
        }
    }

    public function testWalkingTowardATitleWithNoRowsMovesOntoThatTitle(): void
    {
        // Reported difference from the retired MenuCursor::openSibling(),
        // which declined a neighbor with an empty dropdown and kept the open
        // menu. sugar-widgets' bar walk is not changed in this step: it moves
        // the cursor onto that title on the bar, so the dropdown closes and
        // the key is the menu's (it changed the menu), never swallowed.
        $tree = MenuTree::new([
            MenuNode::submenu('sub:a', 'A', [MenuNode::command('cmd:x', 'X')]),
            MenuNode::submenu('sub:b', 'B', []),
        ]);
        $menu = MenuBar::openOn($tree, 1);

        foreach (['right', 'left'] as $key) {
            $step = MenuBar::keyOn($menu, $key);
            self::assertTrue($step->changed(), "'{$key}' toward an empty title moves the cursor");
            self::assertTrue($step->consumed());
            self::assertFalse($step->menu()->isClosed());
            self::assertSame([1], $step->menu()->cursor->path, 'the cursor rests on the empty title on the bar');
            self::assertSame([], MenuBar::rowsOf($step->menu()), 'no dropdown is open');
        }
    }

    public function testHoverRefusesAPathThroughADisabledSubmenu(): void
    {
        // Deliberate change from the retired MenuCursor, which checked only
        // the final row: every level of a hovered path must be selectable,
        // so a disabled submenu's children cannot be reached by pointing.
        $tree = MenuTree::new([
            MenuNode::submenu('sub:top', 'Top', [
                MenuNode::submenu('sub:off', 'Off', [
                    MenuNode::command('cmd:inner', 'Inner'),
                ], enabled: false),
                MenuNode::command('cmd:on', 'On'),
            ]),
        ]);
        $menu = MenuBar::openOn($tree, 1);

        self::assertNull(MenuBar::hoverOn($menu, [0, 0]), 'an enabled row under a disabled submenu cannot be hovered');
        self::assertNotNull(MenuBar::hoverOn($menu, [1]), 'an enabled sibling still can');
    }

    public function testKeysOnAClosedCursorAreInert(): void
    {
        $closed = MenuBar::openOn($this->cursorTree(), 0);

        foreach (['down', 'up', 'right', 'left', 'enter', 'escape'] as $key) {
            $step = MenuBar::keyOn($closed, $key);
            self::assertSame($closed, $step->menu(), $key . ' cannot resurrect a closed menu');
            self::assertFalse($step->consumed(), $key . ' falls through a closed menu');
        }
    }

    public function testAMoveCarriesTheNextMenuAndNoChoice(): void
    {
        $menu = MenuBar::openOn($this->cursorTree(), 1);
        $step = MenuBar::keyOn($menu, 'down');

        self::assertSame([3], MenuBar::rowsOf($step->menu()));
        self::assertNull($step->cmd());
        self::assertNull(MenuBar::chosen($step), 'a move chooses nothing');
    }

    public function testAChoiceCarriesTheChosenRow(): void
    {
        $step = MenuBar::keyOn(self::key(MenuBar::openOn($this->cursorTree(), 1), 'up'), 'enter');

        self::assertSame('cmd:quit', self::chosenId($step));
    }

    public function testAKeyAfterAFoldWalksThePaintedTitles(): void
    {
        // Opened before any frame, the menu navigates the full five-title
        // tree; a narrow frame then records a `»` fold. The next key must
        // walk the titles that frame PAINTED, as the click zones do.
        MenuBar::openMenu(1);
        MenuBar::render(
            App::new(new EchoProvider(), 'test-model')->withChat((new Chat(history: [Message::user('hi')]))->withSize(30, 20)),
            30,
        );
        $painted = MenuBar::tree()->menus;
        self::assertLessThan(5, count($painted), 'fixture: 30 columns fold the bar');
        self::assertSame(MenuBar::MORE_MENU_ID, $painted[count($painted) - 1]->id, 'fixture: the fold is the last title');

        self::assertTrue(MenuBar::handleKey('left')->consumed());
        self::assertSame(count($painted), MenuBar::activeMenu(), 'left from the first title wraps to the `»` title');
        self::assertNotNull(MenuBar::tree()->node(MenuBar::path()), 'the cursor names a row of the painted tree');
    }

    public function testADownPastAFoldShortenedPanelFallsThroughAndKeepsTheCursor(): void
    {
        // Opened on the full tree, the cursor sits on row four of title
        // three; the fold makes title three the `»` title, whose panel has
        // three rows. The row is stale: Down is not the menu's to answer, and
        // the cursor is not reset to the `»` panel's first row.
        MenuBar::openMenu(3);
        for ($i = 0; $i < 3; $i++) {
            MenuBar::handleKey('down');
        }
        self::assertSame([2, 3], MenuBar::path(), 'fixture: row four of title three');
        self::narrowFrame();
        self::assertSame(3, count(MenuBar::tree()->rows([2])), 'fixture: the folded panel has three rows');

        self::assertFalse(MenuBar::hover(MenuBar::MENU_ITEM_ZONE_PREFIX . '9'), 'a hover onto no row is refused');
        self::assertSame([2, 3], MenuBar::path(), 'a refused hover keeps the stale cursor');

        $step = MenuBar::handleKey('down');

        self::assertFalse($step->consumed(), 'down from a row the folded panel lacks falls through');
        self::assertSame([2, 3], MenuBar::path(), 'the stale cursor stays where it was');
    }

    public function testEscapeAfterAFoldShedTheOpenTitleClosesTheMenu(): void
    {
        MenuBar::openMenu(5);
        self::narrowFrame();
        self::assertLessThan(5, count(MenuBar::tree()->menus), 'fixture: the fold shed title five');

        self::assertTrue(MenuBar::handleKey('escape')->consumed(), 'escape is the open menu\'s key');
        self::assertSame(0, MenuBar::activeMenu());
    }

    public function testRightAfterAFoldShedTheOpenTitleWalksFromItsPosition(): void
    {
        MenuBar::openMenu(5);
        self::narrowFrame();
        $titles = count(MenuBar::tree()->menus);

        self::assertTrue(MenuBar::handleKey('right')->consumed(), 'right is the open menu\'s key');
        self::assertSame((5 % $titles) + 1, MenuBar::activeMenu(), 'the shed index walks on, wrapping over the painted titles');
        self::assertNotNull(MenuBar::tree()->node(MenuBar::path()), 'the cursor names a row of the painted tree');
    }

    private static function narrowFrame(): void
    {
        MenuBar::render(
            App::new(new EchoProvider(), 'test-model')->withChat((new Chat(history: [Message::user('hi')]))->withSize(30, 20)),
            30,
        );
    }
}
