<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Msg;

use PHPUnit\Framework\Attributes\DataProvider;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Modifiers;
use SugarCraft\Core\Msg\KeyMsg;
use PHPUnit\Framework\TestCase;

final class KeyMsgTest extends TestCase
{
    public function testStringForPrintableChar(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'a');
        $this->assertSame('a', $msg->string());
    }

    public function testStringForNamedKey(): void
    {
        $msg = new KeyMsg(KeyType::Up);
        $this->assertSame('up', $msg->string());
    }

    public function testStringWithCtrlPrefix(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'c', ctrl: true);
        $this->assertSame('ctrl+c', $msg->string());
    }

    public function testStringWithAllModifiers(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'k', alt: true, ctrl: true, shift: true);
        $this->assertSame('ctrl+alt+shift+k', $msg->string());
    }

    public function testTextReturnsRuneForChar(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'x');
        $this->assertSame('x', $msg->text());
    }

    public function testTextEmptyForNamedKey(): void
    {
        $msg = new KeyMsg(KeyType::Enter);
        $this->assertSame('', $msg->text());
    }

    /**
     * The space-key arm of the ONE text() contract (sugar-core-054): the
     * decoder carries rune ' ' for KeyType::Space and text() answers the
     * rune verbatim, so the space is no longer dropped. code() still
     * answers the enum for callers after the physical key.
     */
    public function testTextAnswersSpaceRuneForSpaceKey(): void
    {
        $msg = new KeyMsg(KeyType::Space, ' ');
        $this->assertSame(' ', $msg->text());
        $this->assertSame(KeyType::Space, $msg->code());
        $this->assertSame('space', $msg->string());
    }

    /**
     * text() is the bare rune alias: a named key built with a stray rune
     * answers that rune (legal-with-note, see the ctor docblock).
     */
    public function testTextIsTheBareRuneAlias(): void
    {
        $msg = new KeyMsg(KeyType::Enter, 'x');
        $this->assertSame('x', $msg->text());
    }

    /**
     * sugar-core-077 in-group half: a control byte in the rune caret-
     * escapes in string() instead of echoing the raw byte. Ctrl+\ on the
     * legacy wire is byte 0x1C, so its label reads '^\\'.
     */
    #[DataProvider('controlRuneLabelProvider')]
    public function testStringCaretEscapesControlBytes(string $rune, string $label): void
    {
        $msg = new KeyMsg(KeyType::Char, $rune);
        $this->assertSame($label, $msg->string());
        $this->assertStringNotContainsString($rune, $msg->string(), 'the raw control byte must not be echoed');
    }

    /** @return iterable<string, array{0:string, 1:string}> */
    public static function controlRuneLabelProvider(): iterable
    {
        yield 'ctrl+backslash' => ["\x1c", '^\\'];
        yield 'ctrl+right-bracket' => ["\x1d", '^]'];
        yield 'ctrl+caret' => ["\x1e", '^^'];
        yield 'ctrl+underscore' => ["\x1f", '^_'];
        yield 'nul' => ["\x00", '^@'];
        yield 'ctrl+c' => ["\x03", '^C'];
        yield 'del' => ["\x7f", '^?'];
    }

    /**
     * The caret leg composes with the modifier prefixes: a producer that
     * DOES set ctrl (the kitty path) still reads ctrl+^\, and the legacy
     * ctrl=false chord keeps its honest un-prefixed label.
     */
    public function testCaretLegComposesWithModifierPrefix(): void
    {
        $this->assertSame('ctrl+^\\', (new KeyMsg(KeyType::Char, "\x1c", ctrl: true))->string());
        $this->assertSame('^\\', (new KeyMsg(KeyType::Char, "\x1c"))->string());
    }

    /** Printable runes and named keys keep their labels byte-for-byte. */
    public function testCaretEscapeLeavesPrintableTextAlone(): void
    {
        $this->assertSame('a', (new KeyMsg(KeyType::Char, 'a'))->string());
        $this->assertSame("\xc3\xa9", (new KeyMsg(KeyType::Char, "\u{00e9}"))->string());
        $this->assertSame('up', (new KeyMsg(KeyType::Up))->string());
    }

    /**
     * sugar-core-068: the degenerate combos are legal, pinned as such —
     * the ctor guards nothing, the label follows the type and text()
     * follows the rune (the legal-with-note contract in the ctor docblock).
     */
    public function testMeaninglessCombosAreLegalWithNote(): void
    {
        $enterWithRune = new KeyMsg(KeyType::Enter, 'x');
        $this->assertSame('enter', $enterWithRune->string());
        $this->assertSame('x', $enterWithRune->text());

        $charWithoutRune = new KeyMsg(KeyType::Char);
        $this->assertSame('', $charWithoutRune->string());
        $this->assertSame('', $charWithoutRune->text());
    }

    public function testCodeReturnsType(): void
    {
        $msg = new KeyMsg(KeyType::PageUp);
        $this->assertSame(KeyType::PageUp, $msg->code());
    }

    public function testModifiersBundlesFlags(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'a', alt: true, ctrl: false, shift: true);
        $mods = $msg->modifiers();
        $this->assertInstanceOf(Modifiers::class, $mods);
        $this->assertTrue($mods->alt);
        $this->assertFalse($mods->ctrl);
        $this->assertTrue($mods->shift);
    }

    /**
     * sugar-core-064: the bundle routes through Modifiers::of(), so the key
     * family and the mouse family answer through the same entry point.
     */
    public function testModifiersMatchesTheOfEntryPoint(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'a', alt: true, ctrl: true, shift: false);
        $this->assertEquals(
            Modifiers::of(shift: false, alt: true, ctrl: true),
            $msg->modifiers(),
        );
        $this->assertSame(
            Modifiers::ALT | Modifiers::CTRL,
            $msg->modifiers()->toBitfield(),
        );
    }

    public function testDefaultsHaveNoModifiers(): void
    {
        $msg = new KeyMsg(KeyType::Char, 'a');
        $this->assertFalse($msg->alt);
        $this->assertFalse($msg->ctrl);
        $this->assertFalse($msg->shift);
        $this->assertTrue($msg->modifiers()->isEmpty());
    }
}
