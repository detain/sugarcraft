<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Key;

use SugarCraft\Widgets\Key\Binding;
use SugarCraft\Widgets\Key\HelpRow;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use PHPUnit\Framework\TestCase;

final class BindingTest extends TestCase
{
    public function testMatchesNamedKey(): void
    {
        $b = new Binding(['up', 'k']);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Up)));
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Char, 'k')));
        $this->assertFalse($b->matches(new KeyMsg(KeyType::Char, 'j')));
    }

    public function testMatchesCtrlModifier(): void
    {
        $b = new Binding(['ctrl+c']);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Char, 'c', ctrl: true)));
        $this->assertFalse($b->matches(new KeyMsg(KeyType::Char, 'c')));
    }

    public function testDisabledNeverMatches(): void
    {
        $b = (new Binding(['q']))->disable();
        $this->assertFalse($b->matches(new KeyMsg(KeyType::Char, 'q')));
    }

    public function testWithHelpReturnsCopyWithLabel(): void
    {
        $b = new Binding(['q']);
        $b2 = $b->withHelp('q', 'quit');
        $this->assertNotSame($b, $b2);
        $this->assertSame('q',    $b2->help->key);
        $this->assertSame('quit', $b2->help->desc);
        $this->assertSame('',     $b->help->key); // original untouched
    }

    public function testHelpDefaults(): void
    {
        $h = new HelpRow();
        $this->assertSame('', $h->key);
        $this->assertSame('', $h->desc);
    }

    public function testSetKeysReplaces(): void
    {
        $b = new Binding(['up'], new HelpRow('↑', 'up'));
        $b2 = $b->setKeys(['k']);
        $this->assertSame(['k'], $b2->keys);
        $this->assertSame(['up'], $b->keys); // immutable
    }

    public function testSetHelpAlias(): void
    {
        $b = new Binding(['up']);
        $b2 = $b->setHelp('↑/k', 'move up');
        $this->assertSame('↑/k',     $b2->help->key);
        $this->assertSame('move up', $b2->help->desc);
    }

    public function testEnabledReflectsDisabledFlag(): void
    {
        $b = new Binding(['up']);
        $this->assertTrue($b->enabled());
        $disabled = $b->disable();
        $this->assertFalse($disabled->enabled());
    }

    public function testSetEnabledFlipsFlag(): void
    {
        $b = (new Binding(['up']))->disable();
        $on = $b->setEnabled(true);
        $this->assertTrue($on->enabled());
        $off = $on->setEnabled(false);
        $this->assertFalse($off->enabled());
    }

    public function testUnbindClearsKeys(): void
    {
        $b = new Binding(['up', 'k'], new HelpRow('↑/k', 'up'));
        $u = $b->unbind();
        $this->assertSame([], $u->keys);
        $this->assertSame('↑/k', $u->help->key);
    }

    public function testAnyMatchesAcrossBindings(): void
    {
        $up   = new Binding(['up', 'k']);
        $down = new Binding(['down', 'j']);
        $key  = new KeyMsg(KeyType::Down);
        $this->assertTrue(Binding::any($key, $up, $down));

        $j = new KeyMsg(KeyType::Char, 'j');
        $this->assertTrue(Binding::any($j, $up, $down));

        $other = new KeyMsg(KeyType::Char, 'x');
        $this->assertFalse(Binding::any($other, $up, $down));
    }

    public function testAnySkipsDisabled(): void
    {
        $down  = (new Binding(['down', 'j']))->disable();
        $other = new Binding(['x']);
        $j = new KeyMsg(KeyType::Char, 'j');
        $this->assertFalse(Binding::any($j, $down, $other));
    }

    public function testWithDisabledFactory(): void
    {
        $b = Binding::withDisabled(['?'], new HelpRow('?', 'help'));
        $this->assertFalse($b->enabled());
        $this->assertSame(['?'], $b->keys);
        $this->assertSame('?', $b->help->key);
        $this->assertFalse($b->matches(new KeyMsg(KeyType::Char, '?')));
    }

    public function testNewFactoryAcceptsDefaults(): void
    {
        $b = Binding::new();
        $this->assertSame([], $b->keys);
        $this->assertTrue($b->enabled());

        $c = Binding::new(keys: ['ctrl+c'], help: new HelpRow('ctrl+c', 'quit'));
        $this->assertTrue($c->matches(new KeyMsg(KeyType::Char, 'c', ctrl: true)));
    }

    public function testChordsFactoryUsesTheRegistryRule(): void
    {
        $b = Binding::chords(['Space', 'esc', 'a'], new HelpRow('␣', 'drop'));

        self::assertSame(['space', 'escape', 'a'], $b->keys);
        self::assertTrue($b->matches(new KeyMsg(KeyType::Char, ' ')));
        self::assertTrue($b->matches(new KeyMsg(KeyType::Char, 'A', shift: true)));
        self::assertFalse($b->matches(new KeyMsg(KeyType::Char, 'a', ctrl: true)));
        self::assertFalse($b->disable()->matches(new KeyMsg(KeyType::Char, ' ')));
    }

    public function testNewKeepsTheUpstreamStringRule(): void
    {
        $b = Binding::new(['a']);

        self::assertTrue($b->matches(new KeyMsg(KeyType::Char, 'a')));
        self::assertFalse($b->matches(new KeyMsg(KeyType::Char, 'A', shift: true)));
    }

    public function testChordsFactoryRejectsWhatTheRegistryRejects(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Binding::chords(['shift+a']);
    }

    public function testChordsFactoryRejectsANonStringKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Binding::chords([42]);
    }

    // sugar-widgets-034: the arrow glyphs a help screen renders are accepted
    // spellings that normalize to the word KeyMsg::string() emits, so the
    // label doubles as a live binding instead of a rune that matches nothing.
    public function testUpArrowGlyphNormalizesToUp(): void
    {
        $b = Binding::new(['↑']);
        $this->assertSame(['up'], $b->keys);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Up)));
    }

    public function testDownArrowGlyphNormalizesToDown(): void
    {
        $b = Binding::new(['↓']);
        $this->assertSame(['down'], $b->keys);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Down)));
    }

    public function testLeftArrowGlyphNormalizesToLeft(): void
    {
        $b = Binding::new(['←']);
        $this->assertSame(['left'], $b->keys);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Left)));
    }

    public function testRightArrowGlyphNormalizesToRight(): void
    {
        $b = Binding::new(['→']);
        $this->assertSame(['right'], $b->keys);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Right)));
    }

    // sugar-widgets-054: a bare space is the spacebar, not stray whitespace —
    // it used to trim() into the empty string and reject with a hint naming
    // printable characters.
    public function testBareSpaceNormalizesToSpace(): void
    {
        $b = Binding::new([' ']);
        $this->assertSame(['space'], $b->keys);
        $this->assertTrue($b->matches(new KeyMsg(KeyType::Space)));
    }
}
