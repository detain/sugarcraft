<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Dashboard\Keys\Key;
use PHPUnit\Framework\TestCase;

/**
 * P5-7 (D6): the decoder half of the input model. KeyMap's documented
 * contract is that it "dispatches decoded input through handle()"; the lib
 * consumes the decoder core publishes (Core Msg KeyMsg), yet nothing
 * bridged the two until now. The bridge MUST agree with KeyMap::on()
 * spelling: on('tab') and on('Tab') already normalize to the same roster
 * key (Key builds it through the same toString()), and a printable rune
 * arrives with its shift already folded into the glyph.
 */
final class KeyFromKeyMsgTest extends TestCase
{
    public function testAPrintableCharDecodesToLowercaseRuneWithoutModifiers(): void
    {
        $key = Key::fromKeyMsg(new KeyMsg(KeyType::Char, 'q'));

        self::assertSame('q', $key->key);
        self::assertFalse($key->ctrl);
        self::assertFalse($key->alt);
        self::assertFalse($key->shift);
        self::assertSame('Q', $key->toString());
    }

    public function testAnUppercaseRuneKeepsTheGlyphAndNeverSetsShift(): void
    {
        $key = Key::fromKeyMsg(new KeyMsg(KeyType::Char, 'Q'));

        self::assertSame('Q', $key->key);
        self::assertFalse($key->shift);
        self::assertSame('Q', $key->toString());
    }

    public function testModifiersAreCarriedAcrossTheBridge(): void
    {
        $key = Key::fromKeyMsg(new KeyMsg(KeyType::Char, 't', ctrl: true));

        self::assertSame('t', $key->key);
        self::assertTrue($key->ctrl);
        self::assertSame('Ctrl+T', $key->toString());

        $both = Key::fromKeyMsg(new KeyMsg(KeyType::Char, 'x', alt: true, shift: true));
        self::assertSame('Alt+Shift+X', $both->toString());
    }

    public function testANamedKeyDecodesToItsValueType(): void
    {
        self::assertSame('Tab', Key::fromKeyMsg(new KeyMsg(KeyType::Tab))->toString());
        self::assertSame('Enter', Key::fromKeyMsg(new KeyMsg(KeyType::Enter))->toString());
        self::assertSame('Left', Key::fromKeyMsg(new KeyMsg(KeyType::Left))->toString());
        self::assertSame('F5', Key::fromKeyMsg(new KeyMsg(KeyType::F5))->toString());
        self::assertSame('PageUp', Key::fromKeyMsg(new KeyMsg(KeyType::PageUp))->toString());
    }

    public function testModifiersOnANamedKeyComposeInDeclarationOrder(): void
    {
        $shiftTab = Key::fromKeyMsg(new KeyMsg(KeyType::Tab, shift: true));

        self::assertTrue($shiftTab->shift);
        self::assertSame('Shift+Tab', $shiftTab->toString());
    }

    public function testTheSpaceCharRuneSurvivesAsTheSpaceGlyph(): void
    {
        $key = Key::fromKeyMsg(new KeyMsg(KeyType::Char, ' '));

        self::assertSame(' ', $key->key);
        self::assertSame(' ', $key->toString());
    }
}
