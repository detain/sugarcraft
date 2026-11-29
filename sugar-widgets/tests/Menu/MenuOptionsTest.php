<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Menu;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Widgets\Menu\MenuOptions;

/**
 * SW-MENU-1: the Menu opt-in mode flags: all off by default, all on in the
 * menu-bar profile, and every with*() setter immutable.
 */
final class MenuOptionsTest extends TestCase
{
    /** @return iterable<string, array{string, string}> setter => accessor */
    public static function modes(): iterable
    {
        yield 'separator skip' => ['withSkipSeparators', 'skipSeparators'];
        yield 'disabled skip' => ['withSkipDisabled', 'skipDisabled'];
        yield 'leading-separator skip' => ['withSkipLeadingSeparator', 'skipLeadingSeparator'];
        yield 'bar walk' => ['withBarWalk', 'barWalk'];
        yield 'closed state' => ['withClosable', 'closable'];
        yield 'vim keys' => ['withVimKeys', 'vimKeys'];
        yield 'toggle rows' => ['withToggleRows', 'toggleRows'];
        yield 'hover preview' => ['withHoverPreview', 'hoverPreview'];
        yield 'root title' => ['withRootTitle', 'rootTitle'];
    }

    #[DataProvider('modes')]
    public function testNewTurnsTheModeOff(string $setter, string $accessor): void
    {
        self::assertFalse(MenuOptions::new()->{$accessor}());
    }

    #[DataProvider('modes')]
    public function testMenuBarTurnsTheModeOn(string $setter, string $accessor): void
    {
        self::assertTrue(MenuOptions::menuBar()->{$accessor}());
    }

    #[DataProvider('modes')]
    public function testTheSetterTurnsOnlyItsModeOnAndLeavesTheOriginalUnchanged(string $setter, string $accessor): void
    {
        $off = MenuOptions::new();
        $on = $off->{$setter}();
        self::assertNotSame($off, $on);
        self::assertTrue($on->{$accessor}());
        self::assertFalse($off->{$accessor}());
        self::assertFalse($on->{$setter}(false)->{$accessor}());
        self::assertTrue($on->{$accessor}());

        foreach (self::modes() as [, $other]) {
            if ($other !== $accessor) {
                self::assertFalse($on->{$other}(), "$setter must not turn on $other");
            }
        }
    }

    public function testConstructorIsPrivate(): void
    {
        self::assertTrue((new \ReflectionClass(MenuOptions::class))->getConstructor()?->isPrivate());
    }
}
