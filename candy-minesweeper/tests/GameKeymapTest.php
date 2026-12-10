<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Lang;
use SugarCraft\Minesweeper\Support\Keymap;

/**
 * P4-3b: Game dispatches its gameplay verbs through the keymap. These
 * pins prove the routing is real (a retune moves the verb and RETIRES
 * the old key), the anchor ergonomics survive (plain q quits, Ctrl+C
 * quits immediately, modifier-typed keys steer like before, and the
 * case-critical S/L gates stay literal), and the map rides every clone.
 */
final class GameKeymapTest extends TestCase
{
    private static function game(?array $overrides = null): Game
    {
        $keys = Keymap::table();
        foreach ($overrides ?? [] as $id => $tokens) {
            $keys = $keys->withOverride($id, ...\is_string($tokens) ? [$tokens] : $tokens);
        }
        return Game::start(5, 5, 3, static fn(int $_max): int => 0, keys: $keys);
    }

    public function testDefaultMapSteersTheCursorLikeTheOldGatesDid(): void
    {
        $g = self::game();
        $g = $g->update(new KeyMsg(KeyType::Char, 'l'))[0];
        $g = $g->update(new KeyMsg(KeyType::Right))[0];
        $g = $g->update(new KeyMsg(KeyType::Char, 'j'))[0];
        $this->assertSame(2, $g->cursorX);
        $this->assertSame(1, $g->cursorY);
        $g = $g->update(new KeyMsg(KeyType::Home))[0];
        $this->assertSame(0, $g->cursorX, 'jumpStart rides the map');
        $g = $g->update(new KeyMsg(KeyType::End))[0];
        $this->assertSame(4, $g->cursorX, 'jumpEnd rides the map');
        $g = $g->update(new KeyMsg(KeyType::Up))[0];
        $this->assertSame(0, $g->cursorY, 'up clamps at the top edge');
    }

    public function testRetunedVerbMovesAndRetiresItsOldKey(): void
    {
        $g = self::game(['right' => 'x']);
        $g = $g->update(new KeyMsg(KeyType::Char, 'x'))[0];
        $this->assertSame(1, $g->cursorX, 'the retuned key actuates');
        $g = $g->update(new KeyMsg(KeyType::Char, 'l'))[0];
        $this->assertSame(1, $g->cursorX, 'the retired key is inert — overrides replace, never add');
        $g = $g->update(new KeyMsg(KeyType::Right))[0];
        $this->assertSame(1, $g->cursorX, 'and the retired verb takes its named key with it');
    }

    public function testReboundQuitSilencesTheDefaultKey(): void
    {
        $g = self::game(['quit' => 'x']);
        [, $cmd] = $g->update(new KeyMsg(KeyType::Char, 'q'));
        $this->assertNull($cmd, 'q no longer quits once quit answers to x');
        [, $cmd] = $g->update(new KeyMsg(KeyType::Escape));
        $this->assertNull($cmd, 'and Esc left the map with the replace');
        [, $cmd] = $g->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertEquals(Cmd::quit(), $cmd, 'the retuned key carries the whole quit contract');
    }

    public function testCtrlCStaysTheTerminalsOwnChordAboveTheMap(): void
    {
        $g = self::game();
        [, $cmd] = $g->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));
        $this->assertEquals(Cmd::quit(), $cmd, 'Ctrl+C quits on the spot, map or no map');
        // Even a player who retunes the CHORD verb keeps the interrupt:
        // 'chord' answers to x now, ctrl+c still exits, plain x chords.
        $g = self::game(['chord' => 'x']);
        [, $cmd] = $g->update(new KeyMsg(KeyType::Char, 'c', ctrl: true));
        $this->assertEquals(Cmd::quit(), $cmd);
    }

    public function testModifierTypedNamedKeysStillSteer(): void
    {
        // The anchor matched KeyType arms regardless of held modifiers
        // (alt+left steered the cursor); the modifier-free probe in
        // update() preserves that parity through the exact-chord registry.
        $g = self::game();
        $g = $g->update(new KeyMsg(KeyType::Char, 'l'))[0];
        $this->assertSame(1, $g->cursorX);
        $g = $g->update(new KeyMsg(KeyType::Left, alt: true))[0];
        $this->assertSame(0, $g->cursorX, 'alt+left still moves — the named key answers free of its modifiers');
    }

    public function testSaveAndLoadGatesStayLiteralCaseCriticalKeys(): void
    {
        $g = self::game();
        [, $cmd] = $g->update(new KeyMsg(KeyType::Char, 's'));
        $this->assertNull($cmd);
        $this->assertNull($g->notice, 'plain lowercase s is inert — it never saved by accident');
        [$saved, $cmd] = $g->update(new KeyMsg(KeyType::Char, 'S', shift: true));
        $this->assertNull($cmd);
        $this->assertNotNull($saved->notice, 'uppercase S hit the save gate (saved or save_failed, both announce)');
        [$loaded, $cmd] = $saved->update(new KeyMsg(KeyType::Char, 'L', shift: true));
        $this->assertNull($cmd);
        $this->assertNotNull($loaded->notice, 'uppercase L hit the load gate');
    }

    public function testTheMapRidesEveryClone(): void
    {
        $g = self::game(['right' => 'x']);
        $g = $g->withFrame(120, 40);
        $g = $g->update(new KeyMsg(KeyType::Char, 'x'))[0];
        $this->assertSame(1, $g->cursorX, 'the map survives a resize clone');
        $restarted = $g->update(new KeyMsg(KeyType::Char, 'r'))[0];
        $this->assertSame(0, $restarted->cursorX);
        $this->assertSame(Lang::t('ui.restarted'), $restarted->notice);
        // Restart is a mutate() clone — carry the retuned right across it.
        $moved = $restarted->update(new KeyMsg(KeyType::Char, 'x'))[0];
        $this->assertSame(1, $moved->cursorX, 'the rebind survives the restart board swap');
        $dead = $moved->update(new KeyMsg(KeyType::Char, 'l'))[0];
        $this->assertSame(1, $dead->cursorX, 'and still retires l afterwards');
    }
}
