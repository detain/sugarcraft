<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Menu;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuItem;
use SugarCraft\Widgets\Menu\MenuOptions;
use SugarCraft\Widgets\Menu\MenuSelectedMsg;
use SugarCraft\Widgets\Menu\MenuStep;

/**
 * SW-MENU-1: the ten opt-in Menu modes, one section per mode, each set
 * against the default behavior it changes: separator skip, disabled skip,
 * leading-separator skip, bar walk, closed state, vim keys, toggle rows,
 * hover preview, the consumed-key result (step()), and the root title.
 */
final class MenuModesTest extends TestCase
{
    /**
     * File rows: 0 separator, 1 New, 2 Save (disabled), 3 separator,
     * 4 Recent (branch), 5 Quit.
     *
     * @return list<MenuItem>
     */
    private static function tree(): array
    {
        return [
            MenuItem::new('File', 'file', [
                MenuItem::separator(),
                MenuItem::new('New', 'cmd:new'),
                MenuItem::new('Save', 'cmd:save')->withEnabled(false),
                MenuItem::separator(),
                MenuItem::new('Recent', 'sub:recent', [
                    MenuItem::new('a.txt', 'cmd:a'),
                    MenuItem::new('b.txt', 'cmd:b'),
                ]),
                MenuItem::new('Quit', 'cmd:quit'),
            ]),
            MenuItem::new('View', 'view', [
                MenuItem::toggle('Files', 'pane:files', true),
                MenuItem::toggle('Git', 'pane:git'),
            ]),
            MenuItem::new('Help', 'help', [
                MenuItem::new('About', 'cmd:about'),
            ]),
        ];
    }

    private static function menu(?MenuOptions $options = null): Menu
    {
        return Menu::new(self::tree(), $options);
    }

    private static function key(KeyType $type, string $rune = ''): KeyMsg
    {
        return new KeyMsg($type, $rune);
    }

    private static function char(string $rune): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune);
    }

    /**
     * @param list<KeyType|Msg> $keys
     * @return array{0: Menu, 1: list<?\Closure>}
     */
    private static function feed(Menu $m, array $keys): array
    {
        $cmds = [];
        foreach ($keys as $key) {
            [$m, $cmd] = $m->update($key instanceof KeyType ? self::key($key) : $key);
            $cmds[] = $cmd;
        }
        return [$m, $cmds];
    }

    private static function selectedMsg(?\Closure $cmd): MenuSelectedMsg
    {
        self::assertNotNull($cmd);
        $msg = $cmd();
        self::assertInstanceOf(MenuSelectedMsg::class, $msg);
        return $msg;
    }

    // ---- default path ----------------------------------------------------

    public function testNewWithoutOptionsHasEveryModeOff(): void
    {
        self::assertEquals(MenuOptions::new(), Menu::new([])->options());
        self::assertEquals(MenuOptions::new(), self::menu()->options());
    }

    public function testWithEveryModeOffTheCursorRestsOnSeparatorsAndDisabledRows(): void
    {
        [$m] = self::feed(self::menu(), [KeyType::Right]);
        self::assertSame([0, 0], $m->cursor()->path(), 'a cascade opens on its first row, a separator');
        [$m] = self::feed($m, [KeyType::Down, KeyType::Down, KeyType::Down]);
        self::assertSame([0, 3], $m->cursor()->path(), 'Down steps onto the disabled row and the separator');
    }

    public function testWithOptionsLeavesTheOriginalUnchanged(): void
    {
        $m = self::menu();
        $o = $m->withOptions(MenuOptions::menuBar());
        self::assertNotSame($m, $o);
        self::assertEquals(MenuOptions::new(), $m->options());
        self::assertEquals(MenuOptions::menuBar(), $o->options());
        self::assertSame($m->cursor(), $o->cursor(), 'the cursor stays where it is');
    }

    // ---- mode 1: separator skip ------------------------------------------

    public function testSeparatorSkipLandsAnOpeningLevelPastSeparators(): void
    {
        $opts = MenuOptions::new()->withSkipSeparators();
        [$m] = self::feed(self::menu($opts), [KeyType::Right]);
        self::assertSame([0, 1], $m->cursor()->path());
        self::assertSame([0, 1], self::menu($opts)->openAt(0)->cursor()->path());
    }

    public function testSeparatorSkipMovesOverSeparatorsAndWraps(): void
    {
        $m = self::menu(MenuOptions::new()->withSkipSeparators())->openAt(0);
        [$m] = self::feed($m, [KeyType::Down]);
        self::assertSame([0, 2], $m->cursor()->path(), 'a disabled row is not a separator');
        [$m] = self::feed($m, [KeyType::Down]);
        self::assertSame([0, 4], $m->cursor()->path(), 'the separator at 3 is skipped');
        [$m] = self::feed($m, [KeyType::Down, KeyType::Down]);
        self::assertSame([0, 1], $m->cursor()->path(), 'the wrap skips the leading separator too');
        [$m] = self::feed($m, [KeyType::Up]);
        self::assertSame([0, 5], $m->cursor()->path());
    }

    public function testSeparatorSkipOnALevelOfOnlySeparatorsStaysPut(): void
    {
        $m = Menu::new([MenuItem::new('M', 'm', [MenuItem::separator(), MenuItem::separator()])], MenuOptions::new()->withSkipSeparators());
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([0, 0], $m->cursor()->path());
        [$next] = $m->update(self::key(KeyType::Down));
        self::assertSame($m, $next);
    }

    // ---- mode 2: disabled skip -------------------------------------------

    public function testDisabledSkipMovesOverDisabledRows(): void
    {
        $m = self::menu(MenuOptions::new()->withSkipDisabled())->openAt(0);
        self::assertSame([0, 0], $m->cursor()->path(), 'a separator is not a disabled row');
        [$m] = self::feed($m, [KeyType::Down, KeyType::Down]);
        self::assertSame([0, 3], $m->cursor()->path(), 'Save at 2 is skipped');
        [$m] = self::feed($m, [KeyType::Up]);
        self::assertSame([0, 1], $m->cursor()->path());
    }

    public function testDisabledSkipLandsAnOpeningLevelOnItsFirstEnabledRow(): void
    {
        $tree = [MenuItem::new('M', 'm', [MenuItem::new('Off')->withEnabled(false), MenuItem::new('On', 'on')])];
        self::assertSame([0, 0], Menu::new($tree)->openAt(0)->cursor()->path());
        self::assertSame([0, 1], Menu::new($tree, MenuOptions::new()->withSkipDisabled())->openAt(0)->cursor()->path());
    }

    // ---- mode 3: leading-separator skip ----------------------------------

    public function testLeadingSeparatorSkipLandsPastTheLeadingSeparatorOnly(): void
    {
        $opts = MenuOptions::new()->withSkipLeadingSeparator();
        [$m] = self::feed(self::menu($opts), [KeyType::Right]);
        self::assertSame([0, 1], $m->cursor()->path());

        [$up] = self::feed($m, [KeyType::Up]);
        self::assertSame([0, 0], $up->cursor()->path(), 'moving still steps onto separators');
        [$down] = self::feed($m, [KeyType::Down, KeyType::Down]);
        self::assertSame([0, 3], $down->cursor()->path());
    }

    public function testLeadingSeparatorSkipAppliesToTheRootLevelOfANewMenu(): void
    {
        $tree = [MenuItem::separator(), MenuItem::new('A', 'a')];
        self::assertSame([0], Menu::new($tree)->cursor()->path());
        self::assertSame([1], Menu::new($tree, MenuOptions::new()->withSkipLeadingSeparator())->cursor()->path());
        self::assertSame([1], Menu::new([], MenuOptions::new()->withSkipLeadingSeparator())->withItems($tree)->cursor()->path());
    }

    public function testWithOptionsReLandsACursorOnALeadingSeparator(): void
    {
        $m = Menu::new([MenuItem::separator(), MenuItem::new('A', 'a'), MenuItem::new('B', 'b')])
            ->withOptions(MenuOptions::menuBar());
        self::assertSame([1], $m->cursor()->path(), 'modes switched on later skip the leading separator');
        self::assertSame(['  ─', '> A', '  B'], explode("\n", $m->view()));
        self::assertNotNull($m->step(self::key(KeyType::Enter))->cmd(), 'Enter chooses A, not the rule');

        $leading = Menu::new([MenuItem::separator(), MenuItem::new('A', 'a')])
            ->withOptions(MenuOptions::new()->withSkipLeadingSeparator());
        self::assertSame([1], $leading->cursor()->path());
    }

    public function testWithOptionsReLandsACursorOnADisabledRow(): void
    {
        $m = Menu::new([MenuItem::new('Off', 'off')->withEnabled(false), MenuItem::new('On', 'on')])
            ->withOptions(MenuOptions::new()->withSkipDisabled());
        self::assertSame([1], $m->cursor()->path());

        [$open] = self::feed(self::menu()->openAt(0), [KeyType::Down, KeyType::Down]);
        self::assertSame([0, 2], $open->cursor()->path(), 'resting on the disabled Save row');
        self::assertSame([0, 0], $open->withOptions(MenuOptions::new()->withSkipDisabled())->cursor()->path(), 're-lands on the open level\'s landing row');
        $skips = MenuOptions::new()->withSkipDisabled()->withSkipSeparators();
        self::assertSame([0, 1], $open->withOptions($skips)->cursor()->path(), 'the landing row past the separator');
    }

    public function testWithOptionsKeepsACursorTheNewModesStillLetRest(): void
    {
        [$m] = self::feed(self::menu()->openAt(0), [KeyType::Down, KeyType::Down, KeyType::Down]);
        self::assertSame([0, 3], $m->cursor()->path(), 'on the separator after the leading rows');
        $o = $m->withOptions(MenuOptions::new()->withSkipLeadingSeparator());
        self::assertSame($m->cursor(), $o->cursor(), 'a later separator is not leading, so the cursor stays');
    }

    // ---- mode 4: bar walk ------------------------------------------------

    public function testBarWalkRightOnALeafOpensTheNextRootMenu(): void
    {
        $m = self::menu(MenuOptions::new()->withBarWalk())->openAt(0);
        [$m] = self::feed($m, [KeyType::Up]);
        self::assertSame([0, 5], $m->cursor()->path());

        [$m, $cmd] = $m->update(self::key(KeyType::Right));
        self::assertNull($cmd);
        self::assertSame([1, 0], $m->cursor()->path(), 'View opens on its first row');
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([2, 0], $m->cursor()->path());
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([0, 0], $m->cursor()->path(), 'Right wraps from the last root menu to the first');
    }

    public function testBarWalkLeftOnTheFirstLevelOpensThePreviousRootMenu(): void
    {
        $m = self::menu(MenuOptions::new()->withBarWalk())->openAt(0);
        [$m] = self::feed($m, [KeyType::Left]);
        self::assertSame([2, 0], $m->cursor()->path(), 'Left wraps from the first root menu to the last');
        [$m] = self::feed($m, [KeyType::Left]);
        self::assertSame([1, 0], $m->cursor()->path());
    }

    public function testBarWalkLeftOnADeeperLevelStillClosesThatLevel(): void
    {
        $m = self::menu(MenuOptions::new()->withBarWalk())->openAt(0);
        [$m] = self::feed($m, [KeyType::Down, KeyType::Down, KeyType::Down, KeyType::Down, KeyType::Right]);
        self::assertSame([0, 4, 0], $m->cursor()->path());
        [$m] = self::feed($m, [KeyType::Left]);
        self::assertSame([0, 4], $m->cursor()->path());
    }

    public function testBarWalkOnTheBarMovesWithoutOpening(): void
    {
        $tree = [MenuItem::new('File', 'file', [MenuItem::new('New')]), MenuItem::new('About', 'about')];
        $m = Menu::new($tree, MenuOptions::new()->withBarWalk());
        [$m] = self::feed($m, [KeyType::Left]);
        self::assertSame([1], $m->cursor()->path());
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([0], $m->cursor()->path(), 'Right on a root leaf walks the bar and opens nothing');
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([0, 0], $m->cursor()->path(), 'Right on a root branch still opens it');
    }

    public function testBarWalkWithNoOtherRestableRootReLandsTheSameCascade(): void
    {
        // candy-code's MenuCursor::openSibling() with one menu reopens it at its first selectable row.
        $file = MenuItem::new('File', 'f', [MenuItem::new('A', 'a'), MenuItem::new('B', 'b'), MenuItem::new('C', 'c')]);
        $m = Menu::new([$file], MenuOptions::new()->withBarWalk())->withDropdown();
        [$m] = self::feed($m, [KeyType::Enter, KeyType::Down, KeyType::Down]);
        self::assertSame([0, 2], $m->cursor()->path());
        [$left] = $m->update(self::key(KeyType::Left));
        self::assertSame([0, 0], $left->cursor()->path(), 'Left re-lands the only root cascade on its first row');
        [$right] = $m->update(self::key(KeyType::Right));
        self::assertSame([0, 0], $right->cursor()->path(), 'Right on a leaf re-lands it too');
        [$again] = $left->update(self::key(KeyType::Left));
        self::assertSame($left, $again, 'already on the landing row, the walk returns the same instance');

        $bar = Menu::new([$file], MenuOptions::new()->withBarWalk())->withDropdown();
        [$barLeft] = $bar->update(self::key(KeyType::Left));
        self::assertSame($bar, $barLeft, 'on the bar the lone root stays put');

        $opts = MenuOptions::new()->withBarWalk()->withSkipSeparators()->withSkipDisabled();
        $m = Menu::new([$file, MenuItem::separator(), MenuItem::new('Off', 'off')->withEnabled(false)], $opts)->openAt(0);
        [$m] = self::feed($m, [KeyType::Down]);
        self::assertSame([0, 1], $m->cursor()->path());
        [$left] = $m->update(self::key(KeyType::Left));
        self::assertSame([0, 0], $left->cursor()->path(), 'every other root row is skipped, so the walk re-lands the same cascade');
    }

    public function testBarWalkFromADropdownDeclinesARootThatOpensNothing(): void
    {
        // candy-code's MenuCursor::openSibling() kept the open menu when the
        // neighboring title had no dropdown; the walk must not close it onto the bar.
        $tree = [MenuItem::new('File', 'file', [MenuItem::new('New', 'new')]), MenuItem::new('About', 'about')];
        $m = Menu::new($tree, MenuOptions::new()->withBarWalk())->openAt(0);
        self::assertSame([0, 0], $m->cursor()->path());
        [$right] = $m->update(self::key(KeyType::Right));
        self::assertSame($m, $right, 'Right toward a root with no rows declines and keeps the dropdown open');
        [$left] = $m->update(self::key(KeyType::Left));
        self::assertSame($m, $left, 'Left wrapping onto a root with no rows declines too');
    }

    public function testWithoutBarWalkLeftOnTheFirstLevelReturnsToTheBar(): void
    {
        [$m] = self::feed(self::menu()->openAt(1), [KeyType::Left]);
        self::assertSame([1], $m->cursor()->path());
    }

    // ---- mode 5: closed state --------------------------------------------

    public function testClosedStateEscapeOnTheFirstLevelClosesTheMenu(): void
    {
        $m = self::menu(MenuOptions::new()->withClosable())->openAt(1);
        self::assertFalse($m->isClosed());
        self::assertTrue($m->isOpen());

        [$m, $cmd] = $m->update(self::key(KeyType::Escape));
        self::assertNull($cmd);
        self::assertTrue($m->isClosed());
        self::assertFalse($m->isOpen());
        self::assertSame([1], $m->cursor()->path());
        self::assertSame(0, $m->depth());
    }

    public function testClosedStateEscapeOnADeeperLevelClosesOnlyThatLevel(): void
    {
        $m = self::menu(MenuOptions::new()->withClosable())->openAt(0);
        [$m] = self::feed($m, [KeyType::Up, KeyType::Up, KeyType::Right, KeyType::Escape]);
        self::assertFalse($m->isClosed());
        self::assertSame([0, 4], $m->cursor()->path());
    }

    public function testClosedStateEscapeOnTheBarClosesTheMenu(): void
    {
        [$m] = self::feed(self::menu(MenuOptions::new()->withClosable()), [KeyType::Escape]);
        self::assertTrue($m->isClosed());
    }

    public function testAClosedMenuAnswersNoKeyUntilOpenAtReopensIt(): void
    {
        [$m] = self::feed(self::menu(MenuOptions::new()->withClosable()), [KeyType::Escape]);
        foreach ([KeyType::Up, KeyType::Down, KeyType::Right, KeyType::Enter, KeyType::Left, KeyType::Escape] as $key) {
            [$next, $cmd] = $m->update(self::key($key));
            self::assertSame($m, $next);
            self::assertNull($cmd);
        }
        $open = $m->openAt(2);
        self::assertFalse($open->isClosed());
        self::assertSame([2, 0], $open->cursor()->path());
        self::assertTrue($m->isClosed(), 'openAt leaves the original unchanged');
    }

    public function testClosedStateChoosingALeafClosesTheMenu(): void
    {
        [$m, $cmds] = self::feed(self::menu(MenuOptions::new()->withClosable())->openAt(2), [KeyType::Enter]);
        self::assertSame('cmd:about', self::selectedMsg($cmds[0])->id);
        self::assertSame([2, 0], self::selectedMsg($cmds[0])->path);
        self::assertTrue($m->isClosed());
    }

    public function testClosedStateAnEmptyTreeIsClosed(): void
    {
        self::assertTrue(Menu::new([], MenuOptions::new()->withClosable())->isClosed());
        self::assertFalse(Menu::new([])->isClosed(), 'without the mode a menu is never closed');
        self::assertTrue(self::menu(MenuOptions::new()->withClosable())->withItems([])->isClosed());
    }

    public function testClosedViewMarksNoRow(): void
    {
        $m = self::menu(MenuOptions::new()->withClosable())->closeAll();
        self::assertSame("  File ▸\n  View ▸\n  Help ▸", $m->view());
        self::assertSame(' File  View  Help', $m->withDropdown()->view());
    }

    public function testOpenAtOutsideTheRootLevelCloses(): void
    {
        self::assertTrue(self::menu(MenuOptions::new()->withClosable())->openAt(3)->isClosed());
        self::assertTrue(self::menu(MenuOptions::new()->withClosable())->openAt(-1)->isClosed());
    }

    public function testOpenAtRefusesARootRowTheSkipModesNeverRestOn(): void
    {
        $sep = Menu::new([MenuItem::new('A', 'a'), MenuItem::separator(), MenuItem::new('B', 'b')], MenuOptions::new()->withSkipSeparators());
        self::assertSame($sep, $sep->openAt(1));
        self::assertSame([2], $sep->openAt(2)->cursor()->path());

        $off = Menu::new([MenuItem::new('A', 'a'), MenuItem::new('X', 'x')->withEnabled(false)], MenuOptions::new()->withSkipDisabled());
        self::assertSame($off, $off->openAt(1));

        $closed = $off->withOptions($off->options()->withClosable())->closeAll();
        self::assertTrue($closed->openAt(1)->isClosed(), 'a refused openAt does not reopen a closed menu');

        self::assertSame([1], Menu::new([MenuItem::new('A', 'a'), MenuItem::separator()])->openAt(1)->cursor()->path(), 'without the skip modes a separator still opens');
    }

    public function testOpenAtAndCloseAllWithoutTheMode(): void
    {
        $m = self::menu()->openAt(1);
        self::assertSame([1, 0], $m->cursor()->path());
        self::assertTrue($m->isOpen());
        $shut = $m->closeAll();
        self::assertSame([1], $shut->cursor()->path(), 'every cascade closes, the root item stays');
        self::assertFalse($shut->isClosed());
        self::assertSame($shut, $shut->closeAll());
        self::assertSame([2], self::menu()->withItems([MenuItem::new('A'), MenuItem::new('B'), MenuItem::new('C')])->openAt(2)->cursor()->path(), 'a root leaf opens nothing');
    }

    public function testTurningTheClosedStateOffReopensAClosedMenu(): void
    {
        $closed = self::menu(MenuOptions::new()->withClosable())->closeAll();
        self::assertTrue($closed->isClosed());
        self::assertFalse($closed->withOptions(MenuOptions::new())->isClosed());
        self::assertFalse($closed->withOptions(MenuOptions::new())->withOptions(MenuOptions::new()->withClosable())->isClosed());
    }

    // ---- mode 6: vim keys ------------------------------------------------

    public function testVimKeysActAsTheirNamedKeys(): void
    {
        $m = self::menu(MenuOptions::new()->withVimKeys());
        [$m] = self::feed($m, [self::char('j')]);
        self::assertSame([1], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('k')]);
        self::assertSame([0], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('l')]);
        self::assertSame([0, 0], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('j')]);
        self::assertSame([0, 1], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('h')]);
        self::assertSame([0], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('o')]);
        self::assertSame([0, 0], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('q')]);
        self::assertSame([0], $m->cursor()->path());
    }

    public function testVimKeysChooseALeafWithO(): void
    {
        [, $cmds] = self::feed(self::menu(MenuOptions::new()->withVimKeys()), [self::char('k'), self::char('o'), self::char('o')]);
        self::assertSame('cmd:about', self::selectedMsg($cmds[2])->id);
    }

    public function testVimKeysAreCaseInsensitive(): void
    {
        [$m] = self::feed(self::menu(MenuOptions::new()->withVimKeys()), [self::char('J')]);
        self::assertSame([1], $m->cursor()->path());
    }

    public function testVimQClosesUnderTheClosedState(): void
    {
        $m = self::menu(MenuOptions::new()->withVimKeys()->withClosable())->openAt(0);
        [$m] = self::feed($m, [self::char('q')]);
        self::assertTrue($m->isClosed());
    }

    public function testWithoutTheModeAndForOtherCharsVimKeysAreIgnored(): void
    {
        $plain = self::menu();
        [$next] = $plain->update(self::char('j'));
        self::assertSame($plain, $next);

        $vim = self::menu(MenuOptions::new()->withVimKeys());
        [$next] = $vim->update(self::char('x'));
        self::assertSame($vim, $next);
        [$next] = $vim->update(new KeyMsg(KeyType::Char, 'j', ctrl: true));
        self::assertSame($vim, $next);
    }

    // ---- mode 7: toggle rows ---------------------------------------------

    public function testToggleRowsFlipTheRowAndKeepTheMenuOpen(): void
    {
        $opts = MenuOptions::new()->withToggleRows()->withClosable();
        $m = self::menu($opts)->openAt(1);
        [$next, $cmd] = $m->update(self::key(KeyType::Enter));

        $msg = self::selectedMsg($cmd);
        self::assertSame('pane:files', $msg->id);
        self::assertSame('Files', $msg->label);
        self::assertSame([1, 0], $msg->path);
        self::assertFalse($msg->checked);

        self::assertFalse($next->isClosed(), 'a toggle stays open even under the closed state');
        self::assertSame([1, 0], $next->cursor()->path());
        self::assertFalse($next->current()?->isChecked());
        self::assertTrue($m->current()?->isChecked(), 'the original tree is unchanged');

        [$again, $cmd] = $next->update(self::key(KeyType::Enter));
        self::assertTrue(self::selectedMsg($cmd)->checked);
        self::assertTrue($again->current()?->isChecked());
    }

    public function testToggleRowsFlipANestedRowAndKeepTheRestOfTheTree(): void
    {
        $tree = [MenuItem::new('View', 'view', [
            MenuItem::new('Panes', 'sub:panes', [MenuItem::toggle('Git', 'pane:git')]),
            MenuItem::new('Zoom', 'cmd:zoom'),
        ])];
        $m = Menu::new($tree, MenuOptions::new()->withToggleRows())->openAt(0);
        [$m, $cmd] = self::feed($m, [KeyType::Right, KeyType::Enter]);
        self::assertTrue(self::selectedMsg($cmd[1])->checked);
        self::assertTrue($m->items()[0]->children()[0]->children()[0]->isChecked());
        self::assertSame('Zoom', $m->items()[0]->children()[1]->label());
        self::assertSame('sub:panes', $m->items()[0]->children()[0]->id());
    }

    public function testWithoutToggleRowsAToggleIsAPlainLeaf(): void
    {
        $m = self::menu(MenuOptions::new()->withClosable())->openAt(1);
        [$next, $cmd] = $m->update(self::key(KeyType::Enter));
        $msg = self::selectedMsg($cmd);
        self::assertNull($msg->checked);
        self::assertTrue($next->isClosed(), 'a non-toggle choice closes under the closed state');
        self::assertTrue($next->items()[1]->children()[0]->isChecked(), 'nothing flips');
    }

    public function testToggleRowsLeaveOtherLeavesAlone(): void
    {
        $m = self::menu(MenuOptions::new()->withToggleRows())->openAt(2);
        [$next, $cmd] = $m->update(self::key(KeyType::Enter));
        self::assertSame($m, $next);
        self::assertNull(self::selectedMsg($cmd)->checked);
    }

    // ---- mode 8: hover preview -------------------------------------------

    private static function hovered(): Menu
    {
        $m = self::menu(MenuOptions::new()->withHoverPreview())->openAt(0)->hover([0, 4]);
        self::assertSame([0, 4], $m->preview());
        return $m;
    }

    public function testHoverPreviewsABranchWithoutEnteringIt(): void
    {
        $m = self::hovered();
        self::assertSame([0, 4], $m->cursor()->path());
        self::assertSame(1, $m->depth(), 'the previewed cascade is not entered');
        self::assertSame('Recent', $m->current()?->label());
        self::assertSame(
            "> File ▸   ────────\n"
            . "  View ▸   New\n"
            . "  Help ▸   Save\n"
            . "           ────────\n"
            . "         > Recent ▸   a.txt\n"
            . '           Quit       b.txt',
            $m->view(),
        );
    }

    public function testHoverPreviewInTheDropdownLayout(): void
    {
        $m = self::menu(MenuOptions::new()->withHoverPreview())->hover([1]);
        self::assertSame([1], $m->preview());
        self::assertSame(
            " File [View] Help\n"
            . "        ✓ Files\n"
            . '          Git',
            $m->withDropdown()->view(),
        );
    }

    public function testHoverOnALeafMovesTheCursorWithNoPreview(): void
    {
        $m = self::menu(MenuOptions::new()->withHoverPreview())->openAt(0)->hover([0, 5]);
        self::assertSame([0, 5], $m->cursor()->path());
        self::assertNull($m->preview());
    }

    public function testLeftAndEscapeEndThePreviewBeforeALevelCloses(): void
    {
        foreach ([KeyType::Left, KeyType::Escape] as $key) {
            [$m, $cmd] = self::hovered()->update(self::key($key));
            self::assertNull($cmd);
            self::assertNull($m->preview());
            self::assertSame([0, 4], $m->cursor()->path(), 'the level stays open');
        }
        $closable = self::menu(MenuOptions::new()->withHoverPreview()->withClosable())->openAt(0)->hover([0, 4]);
        [$m] = $closable->update(self::key(KeyType::Escape));
        self::assertFalse($m->isClosed());
        self::assertNull($m->preview());
    }

    public function testRightAndEnterEnterThePreview(): void
    {
        foreach ([KeyType::Right, KeyType::Enter] as $key) {
            [$m, $cmd] = self::hovered()->update(self::key($key));
            self::assertNull($cmd);
            self::assertNull($m->preview());
            self::assertSame([0, 4, 0], $m->cursor()->path());
        }
    }

    public function testMovingEndsThePreview(): void
    {
        [$m] = self::hovered()->update(self::key(KeyType::Down));
        self::assertNull($m->preview());
        self::assertSame([0, 5], $m->cursor()->path());
    }

    public function testHoverRefusesPathsTheCursorMayNotRestOn(): void
    {
        $m = self::menu(MenuOptions::new()->withHoverPreview())->openAt(0);
        foreach ([[], [9], [0, 0], [0, 2], [0, 1, 0], [0, 9], ['a']] as $path) {
            self::assertSame($m, $m->hover($path), 'path ' . json_encode($path));
        }
        $same = $m->hover([0, 1]);
        self::assertSame($same, $same->hover([0, 1]), 'hovering where the cursor already is changes nothing');
    }

    public function testHoverRefusesARowWhoseLevelIsNotOnScreen(): void
    {
        $bar = self::menu(MenuOptions::new()->withHoverPreview())->withDropdown();
        self::assertSame($bar, $bar->hover([0, 4]), 'File is neither open nor previewed');
        self::assertFalse($bar->isOpen());
        self::assertNull($bar->preview());

        $open = $bar->openAt(0);
        self::assertSame($open, $open->hover([0, 4, 0]), 'Recent is not previewed yet');
        self::assertSame($open, $open->hover([1, 0]), 'View is not open');

        $previewed = $open->hover([0, 4]);
        $inside = $previewed->hover([0, 4, 1]);
        self::assertSame([0, 4, 1], $inside->cursor()->path(), 'a row of the previewed cascade is on screen');

        $root = $open->hover([1]);
        self::assertSame([1], $root->cursor()->path(), 'the root level is always on screen');
        self::assertSame([1], $root->preview());
        [$left] = $root->update(self::key(KeyType::Left));
        self::assertFalse($left->isOpen(), 'ending the preview leaves no hover-opened level behind');
    }

    public function testHoverIsANoOpWithoutTheModeOrOnAClosedMenu(): void
    {
        $plain = self::menu()->openAt(0);
        self::assertSame($plain, $plain->hover([0, 4]));
        self::assertNull($plain->preview());

        $closed = self::menu(MenuOptions::new()->withHoverPreview()->withClosable())->closeAll();
        self::assertSame($closed, $closed->hover([0, 4]));
    }

    public function testTurningTheHoverPreviewOffEndsAPreview(): void
    {
        self::assertNull(self::hovered()->withOptions(MenuOptions::new())->preview());
        self::assertNull(self::hovered()->closeAll()->preview());
    }

    // ---- mode 9: consumed-key result -------------------------------------

    public function testStepReportsAKeyThatMovedTheMenu(): void
    {
        $m = self::menu();
        $step = $m->step(self::key(KeyType::Down));
        self::assertInstanceOf(MenuStep::class, $step);
        self::assertTrue($step->consumed());
        self::assertTrue($step->changed());
        self::assertSame([1], $step->menu()->cursor()->path());
        self::assertNull($step->cmd());
    }

    public function testStepTellsAKeyThatDidNothingFromAKeyThatWasNotHandled(): void
    {
        $m = self::menu();
        $noOp = $m->step(self::key(KeyType::Left));
        self::assertTrue($noOp->consumed(), 'Left on the bar is answered');
        self::assertFalse($noOp->changed());
        self::assertSame($m, $noOp->menu());

        $single = Menu::new([MenuItem::new('Only')]);
        self::assertTrue($single->step(self::key(KeyType::Down))->consumed());

        foreach ([
            self::key(KeyType::Tab),
            self::char('j'),
            new KeyReleaseMsg(KeyType::Down),
            new KeyMsg(KeyType::Down, ctrl: true),
            new KeyMsg(KeyType::Enter, alt: true),
            new WindowSizeMsg(80, 24),
        ] as $msg) {
            $step = $m->step($msg);
            self::assertFalse($step->consumed());
            self::assertFalse($step->changed());
            self::assertSame($m, $step->menu());
            self::assertNull($step->cmd());
        }
    }

    public function testStepOnAnEmptyOrClosedMenuConsumesNothing(): void
    {
        self::assertFalse(Menu::new([])->step(self::key(KeyType::Down))->consumed());
        $closed = self::menu(MenuOptions::new()->withClosable())->closeAll();
        self::assertFalse($closed->step(self::key(KeyType::Down))->consumed());
    }

    public function testStepCarriesTheSelectionCmdAndMatchesUpdate(): void
    {
        $m = self::menu()->openAt(2);
        $step = $m->step(self::key(KeyType::Enter));
        self::assertTrue($step->consumed());
        self::assertSame('cmd:about', self::selectedMsg($step->cmd())->id);

        foreach ([KeyType::Up, KeyType::Down, KeyType::Left, KeyType::Right, KeyType::Escape] as $key) {
            [$next] = $m->update(self::key($key));
            self::assertEquals($next, $m->step(self::key($key))->menu());
        }
    }

    public function testStepHonorsVimKeys(): void
    {
        self::assertTrue(self::menu(MenuOptions::new()->withVimKeys())->step(self::char('j'))->consumed());
    }

    // ---- mode 10: root title ---------------------------------------------

    public function testRootTitleRidesTheSelectionMessage(): void
    {
        $m = self::menu(MenuOptions::new()->withRootTitle())->openAt(0);
        [, $cmds] = self::feed($m, [KeyType::Up, KeyType::Up, KeyType::Right, KeyType::Down, KeyType::Enter]);
        $msg = self::selectedMsg($cmds[4]);
        self::assertSame('File', $msg->rootTitle);
        self::assertSame('b.txt', $msg->label);
        self::assertSame('cmd:b', $msg->id);
        self::assertSame([0, 4, 1], $msg->path);
    }

    public function testRootTitleOfARootLeafIsItsOwnLabel(): void
    {
        $m = Menu::new([MenuItem::new('About', 'cmd:about')], MenuOptions::new()->withRootTitle());
        [, $cmd] = $m->update(self::key(KeyType::Enter));
        self::assertSame('About', self::selectedMsg($cmd)->rootTitle);
    }

    public function testWithoutTheModeTheRootTitleIsNull(): void
    {
        [, $cmd] = self::menu()->openAt(2)->update(self::key(KeyType::Enter));
        $msg = self::selectedMsg($cmd);
        self::assertNull($msg->rootTitle);
        self::assertNull($msg->checked);
    }

    // ---- every mode on ---------------------------------------------------

    public function testTheMenuBarProfileDrivesLikeAnApplicationMenuBar(): void
    {
        $m = self::menu(MenuOptions::menuBar())->withDropdown()->openAt(0);
        self::assertSame([0, 1], $m->cursor()->path(), 'past the leading separator');
        [$m] = self::feed($m, [KeyType::Down]);
        self::assertSame([0, 4], $m->cursor()->path(), 'over the disabled row and the separator');
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([0, 4, 0], $m->cursor()->path());
        [$m] = self::feed($m, [self::char('h'), KeyType::Left]);
        self::assertSame([2, 0], $m->cursor()->path(), 'back out, then along the bar to Help');
        [$m] = self::feed($m, [self::char('l')]);
        self::assertSame([0, 1], $m->cursor()->path(), 'wraps to File past its separator');
        [$m] = self::feed($m, [KeyType::Right]);
        self::assertSame([1, 0], $m->cursor()->path(), 'Right on a leaf walks to View');
        [$m] = self::feed($m, [KeyType::Enter]);
        self::assertFalse($m->isClosed(), 'a toggle keeps the menu open');
        [$m, $cmds] = self::feed($m, [KeyType::Down, KeyType::Enter]);
        $msg = self::selectedMsg($cmds[1]);
        self::assertSame(['View', 'Git', 'pane:git', true], [$msg->rootTitle, $msg->label, $msg->id, $msg->checked]);
        [$m] = self::feed($m, [self::char('q')]);
        self::assertTrue($m->isClosed());
        self::assertFalse($m->step(self::key(KeyType::Down))->consumed());
    }
}
