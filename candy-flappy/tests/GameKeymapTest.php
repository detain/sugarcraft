<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Flappy\Bird;
use SugarCraft\Flappy\Game;
use SugarCraft\Flappy\Support\Keymap;

use SugarCraft\Flappy\Tests\Support\UsesHermeticConfig;

/**
 * P4-3c: Game actuates through the key table — defaults match the old
 * inline gates, a rebound table is honored, and bindings ride the r
 * restart onto the fresh board.
 */
final class GameKeymapTest extends TestCase
{
    use UsesHermeticConfig;

    public function testTheShippedTableFlapsOnEveryLegacyKey(): void
    {
        foreach ([
            'space' => new KeyMsg(KeyType::Space),
            'enter' => new KeyMsg(KeyType::Enter),
            'up' => new KeyMsg(KeyType::Up),
            'w' => new KeyMsg(KeyType::Char, rune: 'w'),
        ] as $label => $key) {
            [$game, ] = Game::start(static fn(int $maxInclusive): int => 0, $this->hermeticConfigDir())
                ->update($key);
            $this->assertTrue($game->started, $label . ' must flap through the table');
        }
    }

    public function testAReboundFlapKeyDrivesTheBirdAndRetiresTheOldOnes(): void
    {
        $rebound = Keymap::table()->withOverride('flap', 'j');

        [$live, ] = Game::start(static fn(int $maxInclusive): int => 0, $this->hermeticConfigDir(), $rebound)
            ->update(new KeyMsg(KeyType::Char, rune: 'j'));
        $this->assertTrue($live->started, 'the rebound key flaps');

        [$untouched, ] = Game::start(static fn(int $maxInclusive): int => 0, $this->hermeticConfigDir(), $rebound)
            ->update(new KeyMsg(KeyType::Char, rune: 'w'));
        $this->assertFalse($untouched->started, 'the displaced w token is inert');
        $this->assertNull($this->peekCmd($untouched, new KeyMsg(KeyType::Char, rune: 'w')), 'no quit smuggled in');
    }

    public function testBindingsRideTheRestartOntoTheFreshBoard(): void
    {
        $rebound = Keymap::table()->withOverride('flap', 'j');
        [$flapped, ] = Game::start(static fn(int $maxInclusive): int => 0, $this->hermeticConfigDir(), $rebound)
            ->update(new KeyMsg(KeyType::Char, rune: 'j'));
        $this->assertTrue($flapped->started);

        [$restarted, ] = $flapped->update(new KeyMsg(KeyType::Char, rune: 'r'));
        $this->assertFalse($restarted->started, 'r mints a fresh ready board (m30)');
        $this->assertSame($rebound, $restarted->bindings, 'the table rides the reset');

        [$second, ] = $restarted->update(new KeyMsg(KeyType::Char, rune: 'j'));
        $this->assertTrue($second->started, 'the rebound key still flaps on the fresh board');
    }

    public function testQuitStillActuatesThroughTheTableWhileTheBoardIsTooSmall(): void
    {
        // flappy-69: the tooSmall hold keeps q live — now as a table act.
        $small = new Game(
            bird: Bird::spawn(Game::BIRD_COL, Game::HEIGHT / 2.0),
            pipes: [],
            frameCols: 40,
            frameRows: 20,
        );
        [$held, $heldCmd] = $small->update(new KeyMsg(KeyType::Space));
        $this->assertFalse($held->started, 'flaps stay inert at tooSmall');

        [$quit, $quitCmd] = $small->update(new KeyMsg(KeyType::Escape));
        $this->assertNotNull($quitCmd, 'Esc quits through the table even at tooSmall');
    }

    private function peekCmd(Game $game, KeyMsg $key): mixed
    {
        [, $cmd] = $game->update($key);

        return $cmd;
    }
}
