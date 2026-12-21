<?php

declare(strict_types=1);

namespace SugarCraft\TreeList\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;
use SugarCraft\TreeList\KeyMap;

/**
 * The optional cursor key-map VO (sugar-treelist-013): defaults mirror
 * upstream list.KeyMap's cursor subset, rebind/disable are pure data
 * operations, and the matching rule is pinned key by key.
 */
final class KeyMapTest extends TestCase
{
    public function testDefaultsMirrorUpstreamCursorBindings(): void
    {
        $map = KeyMap::new();

        $this->assertSame(['up', 'k'], $map->keys('cursorUp'));
        $this->assertSame(['down', 'j'], $map->keys('cursorDown'));
        // Upstream binds the pgup/pgdn shorthand; the map stores the
        // canonical token those aliases resolve to.
        $this->assertSame(['pageup'], $map->keys('pageUp'));
        $this->assertSame(['pagedown'], $map->keys('pageDown'));
        $this->assertSame(['g'], $map->keys('first'));
        $this->assertSame(['G'], $map->keys('last'));

        foreach (KeyMap::ACTIONS as $action) {
            $this->assertTrue($map->isEnabled($action), $action . ' must ship enabled');
        }
    }

    #[DataProvider('defaultBindingRoutes')]
    public function testEachDefaultBindingRoutes(KeyMsg $msg, string $action): void
    {
        $map = KeyMap::new();

        $this->assertTrue($map->matches($action, $msg));
        $this->assertSame($action, $map->actionFor($msg));
    }

    /** @return iterable<string, array{KeyMsg, string}> */
    public static function defaultBindingRoutes(): iterable
    {
        yield 'up arrow'    => [new KeyMsg(KeyType::Up), 'cursorUp'];
        yield 'k rune'      => [new KeyMsg(KeyType::Char, rune: 'k'), 'cursorUp'];
        yield 'down arrow'  => [new KeyMsg(KeyType::Down), 'cursorDown'];
        yield 'j rune'      => [new KeyMsg(KeyType::Char, rune: 'j'), 'cursorDown'];
        yield 'pageup key'  => [new KeyMsg(KeyType::PageUp), 'pageUp'];
        yield 'pagedown key' => [new KeyMsg(KeyType::PageDown), 'pageDown'];
        yield 'g rune'      => [new KeyMsg(KeyType::Char, rune: 'g'), 'first'];
        // Both decodings of shift+g must reach `last`: the legacy rune-only
        // one and the Kitty rune-plus-flag one.
        yield 'G rune'           => [new KeyMsg(KeyType::Char, rune: 'G'), 'last'];
        yield 'G rune with flag' => [new KeyMsg(KeyType::Char, rune: 'G', shift: true), 'last'];
    }

    public function testUnknownKeyMatchesNothing(): void
    {
        $map = KeyMap::new();

        $x = new KeyMsg(KeyType::Char, rune: 'x');
        $this->assertNull($map->actionFor($x));
        foreach (KeyMap::ACTIONS as $action) {
            $this->assertFalse($map->matches($action, $x), $action . ' must not fire on x');
        }
    }

    public function testDisabledBindingPassesThrough(): void
    {
        $map = KeyMap::new()->withoutKeys('cursorDown');

        $this->assertFalse($map->isEnabled('cursorDown'));
        $this->assertSame([], $map->keys('cursorDown'));
        $this->assertFalse($map->matches('cursorDown', new KeyMsg(KeyType::Char, rune: 'j')));
        $this->assertFalse($map->matches('cursorDown', new KeyMsg(KeyType::Down)));
        $this->assertNull($map->actionFor(new KeyMsg(KeyType::Char, rune: 'j')));
        // Disabling one action leaves the rest of the map alone.
        $this->assertSame('cursorUp', $map->actionFor(new KeyMsg(KeyType::Char, rune: 'k')));
    }

    public function testCustomRebindWinsOverTheDefault(): void
    {
        $map = KeyMap::new()->withKeys('pageUp', 'u');

        $this->assertSame(['u'], $map->keys('pageUp'));
        $this->assertSame('pageUp', $map->actionFor(new KeyMsg(KeyType::Char, rune: 'u')));
        // Replacement, not append: the default key no longer fires.
        $this->assertNull($map->actionFor(new KeyMsg(KeyType::PageUp)));
    }

    public function testRebindCanonicalizesAliasesAndCase(): void
    {
        $map = KeyMap::new()
            ->withKeys('pageUp', 'pgup')
            ->withKeys('pageDown', 'PgDn')
            ->withKeys('first', 'esc');

        $this->assertSame(['pageup'], $map->keys('pageUp'));
        $this->assertSame(['pagedown'], $map->keys('pageDown'));
        $this->assertSame(['escape'], $map->keys('first'));
        $this->assertSame('pageUp', $map->actionFor(new KeyMsg(KeyType::PageUp)));
        $this->assertSame('pageDown', $map->actionFor(new KeyMsg(KeyType::PageDown)));
        $this->assertSame('first', $map->actionFor(new KeyMsg(KeyType::Escape)));
    }

    public function testRuneCaseIsSignificant(): void
    {
        $map = KeyMap::new();

        // g routes to first and G to last — neither may bleed into the other.
        $this->assertSame('first', $map->actionFor(new KeyMsg(KeyType::Char, rune: 'g')));
        $this->assertSame('last', $map->actionFor(new KeyMsg(KeyType::Char, rune: 'G')));
        $this->assertFalse($map->matches('first', new KeyMsg(KeyType::Char, rune: 'G')));
        $this->assertFalse($map->matches('last', new KeyMsg(KeyType::Char, rune: 'g')));
    }

    public function testModifierPressesDoNotFireBareBindings(): void
    {
        $map = KeyMap::new();

        $this->assertNull($map->actionFor(new KeyMsg(KeyType::Char, rune: 'j', ctrl: true)));
        $this->assertNull($map->actionFor(new KeyMsg(KeyType::Char, rune: 'k', alt: true)));
        $this->assertNull($map->actionFor(new KeyMsg(KeyType::Up, shift: true)));
    }

    public function testReleaseAndRepeatNeverFire(): void
    {
        $map = KeyMap::new();

        $this->assertNull($map->actionFor(new KeyReleaseMsg(KeyType::Char, rune: 'j')));
        $this->assertNull($map->actionFor(new KeyRepeatMsg(KeyType::Char, rune: 'j')));
    }

    public function testSpaceFoldsToOneKeyEitherDecoding(): void
    {
        $map = KeyMap::new()->withKeys('first', ' ');

        $this->assertSame(['space'], $map->keys('first'));
        $this->assertSame('first', $map->actionFor(new KeyMsg(KeyType::Char, rune: ' ')));
        $this->assertSame('first', $map->actionFor(new KeyMsg(KeyType::Space)));
    }

    public function testDeclarationOrderBreaksTies(): void
    {
        // One key bound to two actions: the earlier action in ACTIONS wins.
        $map = KeyMap::new()->withKeys('last', 'k');

        $this->assertSame('cursorUp', $map->actionFor(new KeyMsg(KeyType::Char, rune: 'k')));
        $this->assertTrue($map->matches('last', new KeyMsg(KeyType::Char, rune: 'k')));
    }

    #[DataProvider('unknownAction')]
    public function testUnknownActionIsRefusedAtEveryDoor(string $door): void
    {
        $map = KeyMap::new();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/unknown/i');

        match ($door) {
            'keys' => $map->keys('filter'),
            'isEnabled' => $map->isEnabled('filter'),
            'withKeys' => $map->withKeys('filter', 'x'),
            'withoutKeys' => $map->withoutKeys('filter'),
            'matches' => $map->matches('filter', new KeyMsg(KeyType::Char, rune: 'x')),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function unknownAction(): iterable
    {
        foreach (['keys', 'isEnabled', 'withKeys', 'withoutKeys', 'matches'] as $door) {
            yield $door => [$door];
        }
    }

    #[DataProvider('inexpressibleKey')]
    public function testInexpressibleKeysAreRefused(string $key, string $messageFragment): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches($messageFragment);

        KeyMap::new()->withKeys('cursorUp', $key);
    }

    /** @return iterable<string, array{string, string}> */
    public static function inexpressibleKey(): iterable
    {
        yield 'empty'          => ['', '/not bindable/'];
        yield 'unknown name'   => ['foo', '/not bindable/'];
        yield 'internal char'  => ['char', '/not bindable/'];
        yield 'control byte'   => ["\x01", '/not bindable/'];
        yield 'tab byte'       => ["\t", '/not bindable/'];
        yield 'over-long'      => [str_repeat('x', 41), '/not bindable/'];
        yield 'modifier chord' => ['ctrl+d', '/chord/'];
    }

    public function testWithDoorsAreImmutable(): void
    {
        $map = KeyMap::new();

        $rebound = $map->withKeys('cursorUp', 'i');
        $disabled = $map->withoutKeys('first');

        // S-X06: a new instance, receiver untouched.
        $this->assertNotSame($map, $rebound);
        $this->assertNotSame($map, $disabled);
        $this->assertSame(['up', 'k'], $map->keys('cursorUp'));
        $this->assertSame(['g'], $map->keys('first'));
        $this->assertSame(['i'], $rebound->keys('cursorUp'));
        $this->assertSame([], $disabled->keys('first'));
    }

    public function testWithKeysWithNoArgumentsDisables(): void
    {
        $map = KeyMap::new()->withKeys('last');

        $this->assertSame([], $map->keys('last'));
        $this->assertFalse($map->isEnabled('last'));
    }

    public function testDuplicateKeysFoldToOneBinding(): void
    {
        $map = KeyMap::new()->withKeys('cursorUp', 'k', 'K', 'k');

        // 'k' and 'K' are different runes; the repeated 'k' folds away.
        $this->assertSame(['k', 'K'], $map->keys('cursorUp'));
    }
}
