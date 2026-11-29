<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Menu;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Widgets\Menu\Menu;
use SugarCraft\Widgets\Menu\MenuItem;
use SugarCraft\Widgets\Menu\MenuItemKind;

/**
 * SW-MENU-1: the row kinds and the enabled and checked flags of a MenuItem,
 * and the kind rules that hold in every mode (a separator or a disabled row
 * is never opened or chosen; separators draw as a rule, toggles with a check
 * column).
 */
final class MenuItemKindTest extends TestCase
{
    public function testNewIsAnEnabledUncheckedItem(): void
    {
        $item = MenuItem::new('Open', 'open');
        self::assertSame(MenuItemKind::Item, $item->kind());
        self::assertTrue($item->isEnabled());
        self::assertFalse($item->isChecked());
        self::assertFalse($item->isSeparator());
        self::assertFalse($item->isToggle());
        self::assertTrue($item->isSelectable());
    }

    public function testSeparatorIsANeverSelectableRowWithNoLabelOrId(): void
    {
        $sep = MenuItem::separator();
        self::assertSame(MenuItemKind::Separator, $sep->kind());
        self::assertTrue($sep->isSeparator());
        self::assertSame('', $sep->label());
        self::assertNull($sep->id());
        self::assertFalse($sep->hasChildren());
        self::assertFalse($sep->isSelectable());
    }

    public function testToggleCarriesASanitizedLabelAnIdAndACheckedFlag(): void
    {
        $toggle = MenuItem::toggle("Files\npane", 'pane:files', true);
        self::assertSame(MenuItemKind::Toggle, $toggle->kind());
        self::assertTrue($toggle->isToggle());
        self::assertSame('Files pane', $toggle->label());
        self::assertSame('pane:files', $toggle->id());
        self::assertTrue($toggle->isChecked());
        self::assertTrue($toggle->isSelectable());
        self::assertFalse(MenuItem::toggle('Git')->isChecked());
    }

    public function testWithEnabledLeavesTheOriginalUnchanged(): void
    {
        $item = MenuItem::new('Save', 'save');
        $off = $item->withEnabled(false);
        self::assertNotSame($item, $off);
        self::assertFalse($off->isEnabled());
        self::assertFalse($off->isSelectable());
        self::assertTrue($item->isEnabled());
        self::assertTrue($off->withEnabled()->isEnabled());
    }

    public function testWithCheckedLeavesTheOriginalUnchanged(): void
    {
        $toggle = MenuItem::toggle('Git', 'pane:git');
        $on = $toggle->withChecked();
        self::assertTrue($on->isChecked());
        self::assertFalse($toggle->isChecked());
        self::assertFalse($on->withChecked(false)->isChecked());
        self::assertSame(MenuItemKind::Toggle, $on->kind());
    }

    public function testOtherSettersKeepKindEnabledAndChecked(): void
    {
        $toggle = MenuItem::toggle('Git', 'pane:git', true)->withEnabled(false);
        $renamed = $toggle->withLabel('Git log')->withId('pane:log')->withChildren([]);
        self::assertSame(MenuItemKind::Toggle, $renamed->kind());
        self::assertFalse($renamed->isEnabled());
        self::assertTrue($renamed->isChecked());
    }

    public function testASeparatorIsNeverChosenEvenWithEveryModeOff(): void
    {
        $m = Menu::new([MenuItem::separator(), MenuItem::new('A', 'a')]);
        self::assertSame([0], $m->cursor()->path(), 'with every mode off the cursor may rest on a separator');
        [$next, $cmd] = $m->update(new KeyMsg(KeyType::Enter));
        self::assertSame($m, $next);
        self::assertNull($cmd);
    }

    public function testADisabledLeafIsNeverChosenAndADisabledBranchNeverOpens(): void
    {
        $m = Menu::new([
            MenuItem::new('Save', 'save')->withEnabled(false),
            MenuItem::new('Recent', 'recent', [MenuItem::new('a')])->withEnabled(false),
        ]);
        [$next, $cmd] = $m->update(new KeyMsg(KeyType::Enter));
        self::assertSame($m, $next);
        self::assertNull($cmd);

        [$m] = $m->update(new KeyMsg(KeyType::Down));
        foreach ([KeyType::Enter, KeyType::Right] as $key) {
            [$next, $cmd] = $m->update(new KeyMsg($key));
            self::assertSame($m, $next);
            self::assertNull($cmd);
        }
    }

    public function testASeparatorDrawsAsARuleAsWideAsTheWidestLabel(): void
    {
        $m = Menu::new([MenuItem::new('A'), MenuItem::separator(), MenuItem::new('Longer')]);
        self::assertSame("> A\n  ──────\n  Longer", $m->view());
    }

    public function testAToggleDrawsItsCheckColumn(): void
    {
        $m = Menu::new([MenuItem::toggle('Files', 'f', true), MenuItem::toggle('Git', 'g')]);
        self::assertSame("> ✓ Files\n    Git", $m->view());
    }
}
