<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Keys\Key;
use SugarCraft\Dashboard\Keys\KeyAction;
use SugarCraft\Dashboard\Keys\KeyMap;

/**
 * Tests for the KeyMap handler.
 */
final class KeyMapTest extends TestCase
{
    private function makeContent(): \SugarCraft\Dashboard\Foundation\Item
    {
        return new class implements \SugarCraft\Dashboard\Foundation\Item, \SugarCraft\Dashboard\Foundation\SizedItem {
            public function render(): string { return 'content'; }
            public function innerSize(): array { return [10, 1]; }
            public function setSize(int $w, int $h): \SugarCraft\Dashboard\Foundation\Sizer { return $this; }
        };
    }

    public function testNewFactory(): void
    {
        $km = KeyMap::new($this->makeContent());
        $this->assertInstanceOf(KeyMap::class, $km);
    }

    public function testOnRegistersAction(): void
    {
        $km = KeyMap::new($this->makeContent());
        $newKm = $km->on('q', fn(Key $k) => $this->makeContent());

        $this->assertNotSame($km, $newKm);
        $this->assertTrue($newKm->has('q'));
        $this->assertFalse($km->has('q'));
    }

    public function testOnWithCtrl(): void
    {
        $km = KeyMap::new($this->makeContent());
        $newKm = $km->on('c', fn(Key $k) => $this->makeContent(), ctrl: true);

        $this->assertTrue($newKm->has('c', ctrl: true));
        $this->assertFalse($newKm->has('c', ctrl: false));
    }

    public function testOnAnyRegistersGlobalAction(): void
    {
        $km = KeyMap::new($this->makeContent());
        $newKm = $km->onAny(fn(Key $k) => $this->makeContent());

        $this->assertTrue($newKm->hasGlobalActions());
        $this->assertFalse($km->hasGlobalActions());
    }

    public function testOffRemovesAction(): void
    {
        $km = KeyMap::new($this->makeContent())->on('x', fn(Key $k) => $this->makeContent());
        $removedKm = $km->off('x');

        $this->assertNotSame($km, $removedKm);
        $this->assertFalse($removedKm->has('x'));
    }

    public function testOffWithModifiers(): void
    {
        $km = KeyMap::new($this->makeContent())->on('z', fn(Key $k) => $this->makeContent(), ctrl: true);
        $removedKm = $km->off('z', ctrl: true);

        $this->assertFalse($removedKm->has('z', ctrl: true));
    }

    public function testHandleReturnsTrueWhenActionFound(): void
    {
        $hit = false;
        $km = KeyMap::new($this->makeContent())->on('a', function (Key $k) use (&$hit) {
            $hit = true;
            return $this->makeContent();
        });

        $content = $km->handle(new Key('a'));
        $this->assertNotSame($km, $content[0]);
        $this->assertTrue($content[1]);
        $this->assertTrue($hit);
    }

    public function testHandleReturnsFalseWhenNoAction(): void
    {
        $km = KeyMap::new($this->makeContent());
        $content = $km->handle(new Key('z'));
        $this->assertSame($km, $content[0]);
        $this->assertFalse($content[1]);
    }

    public function testHandleChecksGlobalActions(): void
    {
        $hit = false;
        $km = KeyMap::new($this->makeContent())->onAny(function (Key $k) use (&$hit) {
            $hit = true;
            return $this->makeContent();
        });

        $content = $km->handle(new Key('anything'));
        $this->assertTrue($content[1]);
        $this->assertTrue($hit);
    }

    /**
     * Run $with with error_log redirected to a capture file (a
     * first-wins shadow warning must be observable, not stderr folklore).
     */
    private function withErrorLogCaptured(callable $with): string
    {
        $file = tempnam(sys_get_temp_dir(), 'dashboard-keymap-log-');
        $previous = ini_get('error_log');
        ini_set('error_log', $file);
        try {
            $with();
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        $log = (string) file_get_contents($file);
        unlink($file);
        return $log;
    }

    public function testFirstRegistrationPerKeyWinsAndShadowWarns(): void
    {
        $calls = [];
        $km = KeyMap::new($this->makeContent())
            ->on('a', function (Key $k) use (&$calls) {
                $calls[] = 'first';
                return $this->makeContent();
            });

        $shadowed = null;
        $log = $this->withErrorLogCaptured(function () use ($km, &$calls, &$shadowed) {
            $shadowed = $km->on('a', function (Key $k) use (&$calls) {
                $calls[] = 'second';
                return $this->makeContent();
            });
        });

        // The shadowing is announced at the registration boundary, naming
        // the policy (finding sugar-dashboard-106: silent unreachable
        // duplicates were the bug, not the first-wins itself).
        $this->assertStringContainsString('shadowed', $log);
        $this->assertStringContainsString('first-wins', $log);

        [$content, $handled] = $shadowed->handle(new Key('a'));
        $this->assertTrue($handled);
        $this->assertSame(['first'], $calls); // the newcomer never fires

        // Introspection still sees the combination, and off() clears the
        // whole roster entry shadow and all.
        $this->assertTrue($shadowed->has('a'));
        $this->assertTrue($shadowed->off('a')->has('a') === false);
    }

    public function testOnAnyShadowWarnsAndFirstGlobalWins(): void
    {
        $calls = [];
        $km = KeyMap::new($this->makeContent())
            ->onAny(function (Key $k) use (&$calls) {
                $calls[] = 'g1';
                return $this->makeContent();
            });

        $chained = null;
        $log = $this->withErrorLogCaptured(function () use ($km, &$calls, &$chained) {
            $chained = $km->onAny(function (Key $k) use (&$calls) {
                $calls[] = 'g2';
                return $this->makeContent();
            });
        });

        $this->assertStringContainsString('shadowed', $log);
        $chained->handle(new Key('z'));
        $this->assertSame(['g1'], $calls);
    }

    public function testHasReturnsTrueForRegistered(): void
    {
        $km = KeyMap::new($this->makeContent())->on('b', fn(Key $k) => $this->makeContent());
        $this->assertTrue($km->has('b'));
        $this->assertFalse($km->has('b', ctrl: true));
    }

    public function testGetRegisteredKeys(): void
    {
        $km = KeyMap::new($this->makeContent())
            ->on('a', fn(Key $k) => $this->makeContent())
            ->on('b', fn(Key $k) => $this->makeContent())
            ->on('c', fn(Key $k) => $this->makeContent(), ctrl: true);

        $keys = $km->registeredKeys();
        // Key::toString() uppercases the key, so registered keys are uppercase
        $this->assertContains('A', $keys);
        $this->assertContains('B', $keys);
        $this->assertContains('Ctrl+C', $keys);
        $this->assertNotContains('C', $keys); // Ctrl+C registered, not plain C
    }

    // ─── Key grammar (finding sugar-dashboard-074) ────────────────

    public function testNamedArgsFormRegistersAndDispatches(): void
    {
        $km = KeyMap::new($this->makeContent())
            ->on('n', fn(Key $k) => $this->makeContent(), alt: true);

        $this->assertTrue($km->has('n', alt: true));
        $this->assertFalse($km->has('n'));

        [, $handled] = $km->handle(new Key('n', alt: true));
        $this->assertTrue($handled);
        [, $missed] = $km->handle(new Key('n'));
        $this->assertFalse($missed, 'named-args chords stay chord-exact');
    }

    public function testChordStringFormLandsOnTheSameBucketAsNamedArgs(): void
    {
        $chord = KeyMap::new($this->makeContent())->on('ctrl+alt+n', fn(Key $k) => $this->makeContent());
        $named = KeyMap::new($this->makeContent())->on('n', fn(Key $k) => $this->makeContent(), ctrl: true, alt: true);

        $this->assertTrue($chord->has('n', ctrl: true, alt: true));
        $this->assertSame($named->registeredKeys(), $chord->registeredKeys(), 'both grammars canonize to one spelling');

        [, $handled] = $chord->handle(new Key('n', ctrl: true, alt: true));
        $this->assertTrue($handled, 'the chord string fires — it used to store a dead CTRL+ALT+N bucket');
    }

    public function testChordWordsAndNamedFlagsUnion(): void
    {
        $km = KeyMap::new($this->makeContent())->on('ctrl+n', fn(Key $k) => $this->makeContent(), alt: true);

        $this->assertSame(['Ctrl+Alt+N'], $km->registeredKeys());
    }

    public function testChordFormIsCaseInsensitiveAndKeepsThePlusKeyReachable(): void
    {
        $km = KeyMap::new($this->makeContent())
            ->on('CTRL+SHIFT+Tab', fn(Key $k) => $this->makeContent())
            ->on('ctrl++', fn(Key $k) => $this->makeContent());

        $this->assertTrue($km->has('ctrl+shift+tab'));
        [, $handled] = $km->handle(new Key('Tab', ctrl: true, shift: true));
        $this->assertTrue($handled);

        [, $plus] = $km->handle(new Key('+', ctrl: true));
        $this->assertTrue($plus, "'ctrl++' is Ctrl+'+', not a malformed chord");
        $this->assertTrue($km->has('+', ctrl: true));
    }

    public function testOffAndHasSpeakTheChordGrammarToo(): void
    {
        $km = KeyMap::new($this->makeContent())->on('alt+m', fn(Key $k) => $this->makeContent());

        $this->assertTrue($km->has('alt+m'));
        $this->assertFalse($km->off('alt+m')->has('alt+m'));
    }

    public function testMalformedChordsRefuseAtTheRegistrationBoundary(): void
    {
        $km = KeyMap::new($this->makeContent());
        $refused = 0;
        foreach (['ctrl+', 'ctr+n', '+n', 'shift+'] as $chord) {
            try {
                $km->on($chord, fn(Key $k) => $this->makeContent());
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }

        $this->assertSame(4, $refused, 'a chord the grammar cannot parse must throw, never register a dead bucket');
    }

    public function testSetSizeReturnsSizer(): void
    {
        $km = KeyMap::new($this->makeContent());
        $sized = $km->setSize(80, 24);
        $this->assertInstanceOf(\SugarCraft\Dashboard\Foundation\Sizer::class, $sized);
    }

    public function testWithContentReturnsNewInstance(): void
    {
        $km = KeyMap::new($this->makeContent())->on('q', fn(Key $k) => $this->makeContent());
        $newContent = $this->makeContent();
        $newKm = $km->withContent($newContent);

        $this->assertNotSame($km, $newKm);
        $this->assertTrue($newKm->has('q'));
    }

    public function testRenderDelegatesToContent(): void
    {
        $km = KeyMap::new($this->makeContent());
        $this->assertSame('content', $km->render());
    }

    public function testGetInnerSizeFallsBackToContent(): void
    {
        $km = KeyMap::new($this->makeContent());
        $size = $km->innerSize();
        $this->assertSame([10, 1], $size);
    }
}
