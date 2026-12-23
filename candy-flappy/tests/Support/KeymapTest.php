<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests\Support;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\KeyRepeatMsg;
use SugarCraft\Flappy\Support\Keymap;

/**
 * P4-3c: the shipped table, the actuation dispatcher, and the keys.json
 * loader's vocabulary doors.
 */
final class KeymapTest extends TestCase
{
    /** @var list<string> paths to clean in tearDown */
    private array $slotPaths = [];

    /** @var list<string> dirs to clean in tearDown */
    private array $slotDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->slotPaths as $path) {
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            }
        }
        foreach ($this->slotDirs as $dir) {
            @rmdir($dir);
        }
        $this->slotPaths = [];
        $this->slotDirs = [];
    }

    public function testShippedTableCarriesEveryVerbOfTheOldInlineGates(): void
    {
        $this->assertSame(Keymap::MAP, Keymap::table()->map());
        $this->assertSame(['space', 'enter', 'up', 'w'], Keymap::table()->tokens('flap'));
        $this->assertSame(['q', 'escape', 'ctrl+c'], Keymap::table()->tokens('quit'));
        $this->assertSame(['r'], Keymap::table()->tokens('restart'));
    }

    public function testTableIsMemoisedPerProcess(): void
    {
        $this->assertSame(Keymap::table(), Keymap::table());
    }

    public function testLoadWithoutPathReturnsTheGivenDefaultsUntouched(): void
    {
        $defaults = Keymap::table();
        $this->assertSame($defaults, Keymap::load(null, $defaults));
    }

    public function testAMissingFileIsTheDefaultsSilently(): void
    {
        $missing = $this->keymapSlotDir() . '/keys.json';
        $defaults = Keymap::table();
        $this->assertSame($defaults, Keymap::load($missing, $defaults));
    }

    public function testASymlinkedSlotIsRefusedAndNeverFollowed(): void
    {
        // lstat door: a planted keys.json -> <anything> is refused by
        // name, never read through.
        $dir = $this->keymapSlotDir();
        $target = $dir . '/elsewhere.json';
        file_put_contents($target, '{"flap":["q"]}');
        $this->slotPaths[] = $target;
        $slot = $dir . '/keys.json';
        symlink($target, $slot);
        $this->slotPaths[] = $slot;
        $defaults = Keymap::table();

        try {
            Keymap::load($slot, $defaults);
            $this->fail('a symlinked slot must be refused, not followed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not a regular file', $e->getMessage());
        }

        $this->assertSame(['space', 'enter', 'up', 'w'], $defaults->tokens('flap'));
    }

    public function testASyntaxBrokenFileSurfacesAsRuntimeExceptionNamingThePath(): void
    {
        // candy-flappy-006: the reader throws \JsonException on a
        // syntax error, which is NOT a RuntimeException — unwrapped it
        // escapes bin's catch (\RuntimeException) as a raw trace instead
        // of the warn-and-shipped-table route, and the load() docblock
        // promises RuntimeException for the unparseable case.
        $path = $this->writeSlot('{"flap": ["space"');
        $defaults = Keymap::table();

        try {
            Keymap::load($path, $defaults);
            $this->fail('a syntax-broken keys.json must surface as RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
            $this->assertStringContainsString($path, $e->getMessage());
        }

        // The shipped table rides untouched: the failure is the file's,
        // not the defaults'.
        $this->assertSame(['space', 'enter', 'up', 'w'], $defaults->tokens('flap'));
    }

    public function testAValidFileRebindsListedActionsAndKeepsTheRest(): void
    {
        $path = $this->writeSlot('{"flap":["j","k"]}');
        $bound = Keymap::load($path, Keymap::table());
        $this->assertSame(['j', 'k'], $bound->tokens('flap'));
        $this->assertSame(['q', 'escape', 'ctrl+c'], $bound->tokens('quit'), 'unlisted verbs ride the shipped table');
    }

    public function testAControlByteInATokenIsRefused(): void
    {
        $path = $this->writeSlot('{"flap":["' . '\u0001a' . '"]}');
        $this->expectException(RuntimeException::class);
        Keymap::load($path, Keymap::table());
    }

    public function testATokenWithAnInnerSpaceIsRefused(): void
    {
        $path = $this->writeSlot('{"flap":["s p"]}');
        $this->expectException(RuntimeException::class);
        Keymap::load($path, Keymap::table());
    }

    public function testAnOverLongTokenIsRefused(): void
    {
        $path = $this->writeSlot('{"flap":["' . str_repeat('a', 33) . '"]}');
        $this->expectException(RuntimeException::class);
        Keymap::load($path, Keymap::table());
    }

    public function testATypoKeynameIsRefusedByTheVocabularyDoor(): void
    {
        // candy-tetris-032 lesson: 'spce' would load "valid", bind
        // nothing, and strand the player — the door refuses it by name.
        $path = $this->writeSlot('{"flap":["spce"]}');
        $this->expectException(RuntimeException::class);
        Keymap::load($path, Keymap::table());
    }

    public function testTheShiftChordSpellingIsRefusedByTheVocabularyDoor(): void
    {
        // keys.json speaks plain keys and ctrl+ chords only; shift+… is
        // folded by the decoder, not bound by the user.
        $path = $this->writeSlot('{"flap":["shift+space"]}');
        $this->expectException(RuntimeException::class);
        Keymap::load($path, Keymap::table());
    }

    public function testADanglingCtrlPrefixIsRefused(): void
    {
        $path = $this->writeSlot('{"quit":["ctrl+"]}');
        $this->expectException(RuntimeException::class);
        Keymap::load($path, Keymap::table());
    }

    public function testUnlistedActionNamesAreAcceptedButInert(): void
    {
        // The loader is permissive about WHICH ids appear (naming an
        // undispatched verb is inert, not an error) — the tetris law.
        $path = $this->writeSlot('{"spin":["y"]}');
        $bound = Keymap::load($path, Keymap::table());
        $this->assertSame(['y'], $bound->tokens('spin'));
        $this->assertSame(['space', 'enter', 'up', 'w'], $bound->tokens('flap'));
    }

    public function testBareSpaceFlapsUnderTheShippedTable(): void
    {
        $this->assertTrue(Keymap::actuates(Keymap::table(), new KeyMsg(KeyType::Space), 'flap'));
    }

    public function testEnterUpAndWordFlapUnderTheShippedTable(): void
    {
        $keys = Keymap::table();
        $this->assertTrue(Keymap::actuates($keys, new KeyMsg(KeyType::Enter), 'flap'), 'M20: Enter flaps');
        $this->assertTrue(Keymap::actuates($keys, new KeyMsg(KeyType::Up), 'flap'));
        $this->assertTrue(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'w'), 'flap'));
    }

    public function testShiftedWordCharStillFlaps(): void
    {
        // m4: Shift+W arrives as Char rune 'W' — chordOf folds the shift.
        $this->assertTrue(
            Keymap::actuates(Keymap::table(), new KeyMsg(KeyType::Char, rune: 'W', shift: true), 'flap'),
        );
    }

    public function testShiftedSpaceStillFlaps(): void
    {
        // P4-3c deviation from the tetris fold: the old ctrl-only gate
        // answered Space regardless of shift, and the fold keeps it so.
        $this->assertTrue(
            Keymap::actuates(Keymap::table(), new KeyMsg(KeyType::Space, shift: true), 'flap'),
        );
    }

    public function testCtrlCQuitsAndCtrlOtherChordsStayInert(): void
    {
        $keys = Keymap::table();
        $this->assertTrue(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'c', ctrl: true), 'quit'));
        // m1: the plain table entries must NOT fire under ctrl...
        $this->assertFalse(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'q', ctrl: true), 'quit'));
        $this->assertFalse(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'w', ctrl: true), 'flap'));
        // ...n4: and Ctrl+Esc must not quit on a kitty-negotiated terminal.
        $this->assertFalse(Keymap::actuates($keys, new KeyMsg(KeyType::Escape, ctrl: true), 'quit'));
    }

    public function testAltChordsNeverActuateTheBareTokens(): void
    {
        // Chord-exact fleet law (P2-1): the old gate's Alt+Q quirk was
        // unintentional; the table closes it.
        $keys = Keymap::table();
        $this->assertFalse(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'q', alt: true), 'quit'));
        $this->assertFalse(Keymap::actuates($keys, new KeyMsg(KeyType::Space, alt: true), 'flap'));
    }

    public function testKeyReleaseAndRepeatNeverActuate(): void
    {
        // New law P4-3c: the old inline gates ran on the KeyMsg instanceof
        // alone, so a release could fire. Release/repeat never actuate.
        $keys = Keymap::table();
        $this->assertFalse(Keymap::actuates($keys, new KeyReleaseMsg(KeyType::Space), 'flap'));
        $this->assertFalse(Keymap::actuates($keys, new KeyRepeatMsg(KeyType::Space), 'flap'));
        $this->assertFalse(
            Keymap::actuates($keys, new KeyReleaseMsg(KeyType::Char, rune: 'c', ctrl: true), 'quit'),
            'the ctrl arm is press-only too — a released Ctrl+C must not quit twice',
        );
    }

    public function testReboundTokensActuateThroughTheDispatcher(): void
    {
        $keys = Keymap::table()->withOverride('flap', 'j');
        $this->assertTrue(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'j'), 'flap'));
        $this->assertFalse(Keymap::actuates($keys, new KeyMsg(KeyType::Char, rune: 'w'), 'flap'));
    }

    public function testACrossActionCollisionIsRefusedNamingBothIds(): void
    {
        // candy-flappy-006 (GAME-EXPLOIT-001): restart:["space"] passed every
        // per-action door and then silently starved flap under Game's fixed
        // dispatch (quit, then restart, then flap) — mid-flight Space
        // settled and killed the run. The merged-map walk refuses it, and
        // the message names BOTH ids so the player sees which pair to fix.
        $path = $this->writeSlot('{"restart":["space"]}');

        try {
            Keymap::load($path, Keymap::table());
            $this->fail('a token bound to two actions must be refused at load');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('"space"', $e->getMessage(), 'the refusal names the colliding token');
            $this->assertStringContainsString('"flap"', $e->getMessage(), 'the refusal names the shadowed action');
            $this->assertStringContainsString('"restart"', $e->getMessage(), 'the refusal names the shadowing action');
        }
    }

    public function testACollisionWrittenTheOtherWayIsRefusedToo(): void
    {
        // The walk is order-independent: binding the shipped restart key into
        // flap collides just as hard, and the message still names both ids.
        $path = $this->writeSlot('{"flap":["r"]}');

        try {
            Keymap::load($path, Keymap::table());
            $this->fail('flap:["r"] shadows the shipped restart binding and must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('"flap"', $e->getMessage());
            $this->assertStringContainsString('"restart"', $e->getMessage());
        }
    }

    public function testACaseFoldedCollisionIsRefusedAgainstTheCanonicalMap(): void
    {
        // The door walks the MERGED canonical map, not the raw file tokens:
        // "R" folds to 'r' and collides with the shipped restart binding —
        // a walk comparing the file's spelling would miss it.
        $path = $this->writeSlot('{"quit":["R"]}');

        try {
            Keymap::load($path, Keymap::table());
            $this->fail('a case-folded collision must be refused like its lowercase spelling');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('"quit"', $e->getMessage());
            $this->assertStringContainsString('"restart"', $e->getMessage());
        }
    }

    public function testAnInertIdCollidingWithAShippedTokenIsRefused(): void
    {
        // The permissive-id law says an undispatched id is INERT, not an
        // error — but an inert id wearing a real key is most likely a typo'd
        // action name shadowing the verb it means, so the collision door
        // covers the whole merged map. (An inert id on a free token stays
        // accepted: testUnlistedActionNamesAreAcceptedButInert.)
        $path = $this->writeSlot('{"spin":["space"]}');

        try {
            Keymap::load($path, Keymap::table());
            $this->fail('an inert id shadowing a shipped token must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('"flap"', $e->getMessage());
            $this->assertStringContainsString('"spin"', $e->getMessage());
        }
    }

    public function testADuplicateTokenWithinOneActionIsDedupedNotRefused(): void
    {
        // Within-action duplicates are the registry's own dedup (foldTokens),
        // not a stranding — dispatch still answers the action. This is the
        // behavior-unchanged arm: a door that refused same-action repeats
        // instead of cross-action pairs would redden it.
        $path = $this->writeSlot('{"flap":["space","space"]}');
        $bound = Keymap::load($path, Keymap::table());
        $this->assertSame(['space'], $bound->tokens('flap'));
    }

    private function keymapSlotDir(): string
    {
        $dir = sys_get_temp_dir() . '/flappy-keymap-' . bin2hex(random_bytes(6));
        if (!is_dir($dir)) {
            mkdir($dir, 0o700, true);
        }
        $this->slotDirs[] = $dir;

        return $dir;
    }

    private function writeSlot(string $contents): string
    {
        $path = $this->keymapSlotDir() . '/keys.json';
        file_put_contents($path, $contents);
        $this->slotPaths[] = $path;

        return $path;
    }
}
