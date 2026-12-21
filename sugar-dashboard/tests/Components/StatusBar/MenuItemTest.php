<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\StatusBar;

use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Dashboard\Components\StatusBar\MenuItem;
use PHPUnit\Framework\TestCase;

/**
 * First tests for StatusBar\MenuItem — the class shipped with zero test
 * references lib-wide.
 */
final class MenuItemTest extends TestCase
{
    public function testMenuItemImplementsItem(): void
    {
        $this->assertInstanceOf(Item::class, MenuItem::new('File'));
    }

    public function testNewRendersBareLabel(): void
    {
        $this->assertSame('File', MenuItem::new('File')->render());
    }

    public function testFactoryMatchesConstructorWithoutShortcut(): void
    {
        $this->assertSame(MenuItem::new('Help')->render(), (new MenuItem('Help'))->render());
    }

    public function testShortcutIsBracketedAfterLabel(): void
    {
        $item = new MenuItem('Save', 'Ctrl+S');
        $this->assertSame('Save [Ctrl+S]', $item->render());
    }

    public function testWithoutShortcutNoBracketsArePainted(): void
    {
        $item = new MenuItem('Save');
        $this->assertStringNotContainsString('[', $item->render());
        $this->assertSame('Save', $item->render());
    }

    public function testEmptyLabelRendersEmpty(): void
    {
        $this->assertSame('', MenuItem::new('')->render());
    }

    public function testEmptyLabelWithShortcutStillPaintsTheBracketGroup(): void
    {
        $this->assertSame(' [x]', (new MenuItem('', 'x'))->render());
    }

    public function testRenderIsStableAcrossCalls(): void
    {
        $item = new MenuItem('Quit', 'q');
        $this->assertSame($item->render(), $item->render());
    }
}
