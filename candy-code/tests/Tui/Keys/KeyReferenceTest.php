<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Keys;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Keys\KeyBindings;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\KeyBinding;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tests\Commands\ResetsDerivedRuneSets;
use SugarCraft\Code\Tui\Keys\KeyReference;

/**
 * Production-wiring pins for the CC2-KEYS chord stack.
 *
 * Every assertion rides the REAL {@see KeyBindingRegistry} rows through
 * {@see KeyReference} — never a freshly built registry — because the whole
 * point of the bridge is that the shipped label list and the actuation
 * grammar cannot drift apart. A test that built its own KeyBindings would
 * stay green while production's labels quietly lost their chords.
 */
final class KeyReferenceTest extends TestCase
{
    use ResetsDerivedRuneSets;

    protected function setUp(): void
    {
        parent::setUp();
        KeyReference::reset();
        $this->resetDerivedRuneSets();
    }

    protected function tearDown(): void
    {
        KeyBindingRegistry::observeBuildsForTesting(null);
        KeyBindingRegistry::useOverrides([]);
        KeyBindingRegistry::resetDerived();
        KeyReference::reset();
        parent::tearDown();
    }

    public function testEveryChordedLiveRowActuatesThroughTheProductionStack(): void
    {
        $seen = 0;
        foreach (KeyBindingRegistry::live() as $binding) {
            $chord = KeyReference::chordForLabel($binding->keys);
            if ($chord === null) {
                continue;
            }
            $msg = KeyBinding::keyMsgFromId($chord);
            self::assertNotNull($msg, "chord {$chord} of row {$binding->id} must decode back to a press");
            self::assertTrue(
                KeyReference::presses($msg, $binding->id),
                "row {$binding->id} ({$binding->keys}) must actuate its own chord through the stack",
            );
            $seen++;
        }
        self::assertGreaterThan(100, $seen, 'the shipped roster must keep a broad single-chord surface');
    }

    public function testActionForResolvesToARowThatShipsTheSameChord(): void
    {
        // Duplicated labels are real (chat.send/chat.steer both ship Enter,
        // the Tab family ships one chord across three rows), so the pin is
        // chord-agreement with the declared winner, not a fixed id.
        $enter = new KeyMsg(KeyType::Enter);
        $resolved = KeyReference::actionFor($enter);
        self::assertNotNull($resolved);
        self::assertSame('enter', KeyReference::chordForLabel(KeyBindingRegistry::byId($resolved)?->keys ?? ''));

        $palette = KeyBinding::keyMsgFromId('ctrl+p');
        self::assertNotNull($palette);
        self::assertSame('chat.palette', KeyReference::actionFor($palette));
    }

    public function testStackMembershipIsExactlyTheChordedLiveRows(): void
    {
        $expected = [];
        foreach (KeyBindingRegistry::live() as $binding) {
            if (KeyReference::chordForLabel($binding->keys) !== null) {
                $expected[] = $binding->id;
            }
        }
        $actual = KeyReference::bindings()->actions();
        sort($expected);
        sort($actual);
        self::assertSame($expected, $actual);
    }

    public function testSequenceAndDualLabelsHaveNoChordAndNeverActuate(): void
    {
        self::assertNull(KeyBindingRegistry::byId('chat.cancel')?->chord());
        $escape = new KeyMsg(KeyType::Escape);
        self::assertFalse(KeyReference::presses($escape, 'chat.cancel'));
        self::assertFalse(KeyReference::binds($escape, 'chat.cancel'));
        self::assertFalse(KeyReference::binds($escape, 'chat.word-motion'));
    }

    public function testMalformedLabelsParseNull(): void
    {
        foreach (['Cmd+K', 'Ctrl+', '', '↑ / ↓', 'Alt+1…9', 'Esc Esc', 'Click tab'] as $label) {
            self::assertNull(KeyReference::chordForLabel($label), "label {$label} must not fabricate a chord");
        }
    }

    public function testShiftFoldLawPinnedOnTheCanonicalGrammar(): void
    {
        // A legacy terminal cannot tell Shift+P from P, so shift folds away
        // over printable bases and survives only where the wire proves it.
        self::assertSame('p', KeyBindings::chordOf(new KeyMsg(KeyType::Char, 'P', shift: true)));
        self::assertSame('shift+tab', KeyBindings::chordOf(new KeyMsg(KeyType::Tab, '', shift: true)));
        self::assertSame('ctrl+shift+tab', KeyBindings::chordOf(new KeyMsg(KeyType::Tab, '', ctrl: true, shift: true)));
    }

    public function testLegacyLaneKeepsSupersetModifiersExactlyLikeThePreStackArmsDid(): void
    {
        $paletteWithAlt = new KeyMsg(KeyType::Char, 'p', alt: true, ctrl: true);
        self::assertFalse(KeyReference::presses($paletteWithAlt, 'chat.palette'));
        self::assertTrue(KeyReference::binds($paletteWithAlt, 'chat.palette'));
        $agentCycle = new KeyMsg(KeyType::Char, 'a', alt: true);
        self::assertFalse(KeyReference::binds($agentCycle, 'chat.palette'));
        self::assertTrue(KeyReference::binds($agentCycle, 'chat.agent-cycle'));
        self::assertFalse(KeyReference::binds($agentCycle, 'no.such.action'));
    }

    public function testOverridesRideUpstreamAtAliasPressNotInsideTheStack(): void
    {
        // r2 precedence law: rebinding chat.palette to Ctrl+J leaves the
        // stack answering the SHIPPED chord; the keystroke funnel
        // (App::handleKey -> aliasPress) does the rewrite BEFORE dispatch,
        // so a Ctrl+J press actuates the palette and a raw one never does.
        KeyReference::reset();
        KeyBindingRegistry::useOverrides(['chat.palette' => 'Ctrl+J']);
        KeyReference::reset();
        $this->resetDerivedRuneSets();

        $shaped = KeyBinding::keyMsgFromId('ctrl+p');
        self::assertNotNull($shaped);
        self::assertTrue(KeyReference::presses($shaped, 'chat.palette'));

        $pressed = new KeyMsg(KeyType::Char, 'j', ctrl: true);
        self::assertFalse(KeyReference::presses($pressed, 'chat.palette'));
        $rewritten = KeyBindingRegistry::aliasPress($pressed);
        self::assertNotNull($rewritten, 'the rune lane must alias Ctrl+J back to the shipped Ctrl+P');
        self::assertTrue(KeyReference::presses($rewritten, 'chat.palette'));
    }

    /**
     * A key asks {@see KeyReference::binds()} about nine actions, and each
     * miss used to build and translate the whole table: 4 ms a key, 75 ms for
     * a burst of 17.
     */
    public function testTypingBuildsTheBindingTableOnce(): void
    {
        $builds = 0;
        KeyBindingRegistry::observeBuildsForTesting(static function () use (&$builds): void {
            $builds++;
        });
        $chat = new Chat();
        for ($i = 0; $i < 20; $i++) {
            [$chat] = $chat->update(new KeyMsg(KeyType::Char, 'a'));
        }

        self::assertSame(str_repeat('a', 20), $chat->inputBuf);
        self::assertSame(1, $builds);
    }

    /** What the table is built from still reaches the next key. */
    public function testAChangedSettingAndAChangedLocaleReachTheNextLookup(): void
    {
        self::assertSame('Ctrl+P', KeyBindingRegistry::chordFor('chat.palette'));
        self::assertNull(KeyBindingRegistry::aliasPress(new KeyMsg(KeyType::Char, 'j', ctrl: true)));
        KeyBindingRegistry::useOverrides(['chat.palette' => 'Ctrl+J']);
        self::assertSame('Ctrl+J', KeyBindingRegistry::chordFor('chat.palette'));
        self::assertSame('p', KeyBindingRegistry::aliasPress(new KeyMsg(KeyType::Char, 'j', ctrl: true))?->rune);

        $english = KeyBindingRegistry::byId('chat.palette')?->description;
        $german = Lang::inLocale('de', static fn (): ?string => KeyBindingRegistry::byId('chat.palette')?->description);
        self::assertSame(Lang::inLocale('de', static fn (): string => Lang::t('keys.chat.palette')), $german);
        self::assertNotSame($english, $german);
        self::assertSame($english, KeyBindingRegistry::byId('chat.palette')?->description, 'and back');
    }
}
