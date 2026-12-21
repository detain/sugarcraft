<?php

declare(strict_types=1);

namespace SugarCraft\Input\Tests\Event;

use PHPUnit\Framework\TestCase;
use SugarCraft\Input\Event\KeyEvent;
use SugarCraft\Input\KeyModifier;

/**
 * Tests for KeyEvent static factory methods.
 */
final class KeyEventTest extends TestCase
{
    // --- plain() factory tests ---

    public function testPlainCreatesEventWithCharAndProvidedModifiers(): void
    {
        $modifiers = KeyModifier::none();
        $event = KeyEvent::plain('a', $modifiers);

        $this->assertSame('a', $event->key);
        $this->assertSame('a', $event->raw);
    }

    public function testPlainCreatesEventWithCtrlModifier(): void
    {
        $modifiers = KeyModifier::ctrl();
        $event = KeyEvent::plain('c', $modifiers);

        $this->assertSame('c', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::CTRL));
    }

    public function testPlainUsesProvidedModifiersNotNone(): void
    {
        $modifiers = KeyModifier::altShift();
        $event = KeyEvent::plain('x', $modifiers);

        $this->assertSame('x', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::ALT));
        $this->assertTrue($event->modifiers->includes(KeyModifier::SHIFT));
        $this->assertFalse($event->modifiers->includes(KeyModifier::CTRL));
    }

    public function testPlainRawMatchesKeyWhenOnlyCharProvided(): void
    {
        $event = KeyEvent::plain('Enter', KeyModifier::none());

        $this->assertSame('Enter', $event->key);
        $this->assertSame('Enter', $event->raw);
    }

    public function testPlainWithAltModifier(): void
    {
        $modifiers = KeyModifier::alt();
        $event = KeyEvent::plain('b', $modifiers);

        $this->assertSame('b', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::ALT));
    }

    public function testPlainWithShiftModifier(): void
    {
        $modifiers = KeyModifier::shift();
        $event = KeyEvent::plain('A', $modifiers);

        $this->assertSame('A', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::SHIFT));
    }

    public function testPlainWithCombinedModifiers(): void
    {
        $modifiers = KeyModifier::altCtrl();
        $event = KeyEvent::plain('d', $modifiers);

        $this->assertSame('d', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::ALT));
        $this->assertTrue($event->modifiers->includes(KeyModifier::CTRL));
    }

    // --- named() factory tests ---

    public function testNamedCreatesEventWithKeyAndModifiers(): void
    {
        $modifiers = KeyModifier::none();
        $event = KeyEvent::named('ArrowUp', $modifiers);

        $this->assertSame('ArrowUp', $event->key);
        $this->assertSame('', $event->raw);
    }

    public function testNamedCreatesEventWithCtrlModifier(): void
    {
        $modifiers = KeyModifier::ctrl();
        $event = KeyEvent::named('ArrowDown', $modifiers);

        $this->assertSame('ArrowDown', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::CTRL));
    }

    public function testNamedUsesProvidedRawWhenSpecified(): void
    {
        $modifiers = KeyModifier::alt();
        $raw = "\x1b[1;3A"; // Alt+ArrowUp in Kitty format
        $event = KeyEvent::named('ArrowUp', $modifiers, $raw);

        $this->assertSame('ArrowUp', $event->key);
        $this->assertSame($raw, $event->raw);
    }

    public function testNamedDoesNotFabricateBareEscForEmptyRaw(): void
    {
        $event = KeyEvent::named('Escape', KeyModifier::none(), '');

        $this->assertSame('Escape', $event->key);
        $this->assertSame('', $event->raw);
    }

    public function testNamedWithFunctionKey(): void
    {
        $event = KeyEvent::named('F1', KeyModifier::none());

        $this->assertSame('F1', $event->key);
        $this->assertSame('', $event->raw);
    }

    public function testNamedWithModifierAndComplexRaw(): void
    {
        $modifiers = KeyModifier::altCtrl();
        $raw = "\x1b[1;5D"; // Alt+Ctrl+ArrowLeft in Kitty format
        $event = KeyEvent::named('ArrowLeft', $modifiers, $raw);

        $this->assertSame('ArrowLeft', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::ALT));
        $this->assertTrue($event->modifiers->includes(KeyModifier::CTRL));
        $this->assertSame($raw, $event->raw);
    }

    public function testNamedWithShiftModifier(): void
    {
        $modifiers = KeyModifier::shift();
        $event = KeyEvent::named('Home', $modifiers);

        $this->assertSame('Home', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::SHIFT));
    }

    public function testNamedWithAltShiftModifiers(): void
    {
        $modifiers = KeyModifier::altShift();
        $raw = "\x1b[1;4A"; // Alt+Shift+ArrowUp
        $event = KeyEvent::named('ArrowUp', $modifiers, $raw);

        $this->assertSame('ArrowUp', $event->key);
        $this->assertTrue($event->modifiers->includes(KeyModifier::ALT));
        $this->assertTrue($event->modifiers->includes(KeyModifier::SHIFT));
        $this->assertSame($raw, $event->raw);
    }

    // ─── Modifier-defaulted factory tests (Step 9) ───────────────────────────

    public function testPlainWithoutModifierDefaultsToNone(): void
    {
        $event = KeyEvent::plain('a');

        $this->assertSame('a', $event->key);
        $this->assertSame('a', $event->raw);
        $this->assertSame(KeyModifier::NONE, $event->modifiers->value());
        $this->assertInstanceOf(KeyModifier::class, $event->modifiers);
    }

    public function testNamedWithoutModifierDefaultsToNone(): void
    {
        $event = KeyEvent::named('F1');

        $this->assertSame('F1', $event->key);
        $this->assertSame('', $event->raw);
        $this->assertSame(KeyModifier::NONE, $event->modifiers->value());
        $this->assertInstanceOf(KeyModifier::class, $event->modifiers);
    }

    // --- deprecated esc() alias tests (sugar-input-STEP-19) ---

    public function testDeprecatedEscAliasStillBuildsNamedEvent(): void
    {
        $event = KeyEvent::esc('ArrowUp');

        $this->assertSame('ArrowUp', $event->key);
        $this->assertSame(KeyModifier::NONE, $event->modifiers->value());
        $this->assertSame('', $event->raw);
    }

    public function testDeprecatedEscAliasPassesThroughModifiersAndRaw(): void
    {
        $modifiers = KeyModifier::alt();
        $raw = "\x1b[1;3A";
        $event = KeyEvent::esc('ArrowUp', $modifiers, $raw);

        $this->assertSame($raw, $event->raw);
        $this->assertTrue($event->modifiers->includes(KeyModifier::ALT));
    }

    public function testDeprecatedEscAliasCarriesDeprecatedDocblock(): void
    {
        $method = new \ReflectionMethod(KeyEvent::class, 'esc');
        $doc = (string) $method->getDocComment();

        $this->assertStringContainsString('@deprecated', $doc);
        $this->assertStringContainsString('2026-12-20', $doc);
        $this->assertStringContainsString('self::named()', $doc);
    }
}
