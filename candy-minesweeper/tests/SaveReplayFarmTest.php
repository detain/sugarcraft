<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Lang;
use SugarCraft\Minesweeper\Stats;

/**
 * Findings candy-minesweeper-008 / -010: save-replay farming of the aggregate
 * ledger. 'L' sits above the over-gate and the slot snapshots a live board, so
 * a restored session can re-enter the win transition without playing — the
 * whole cycle here runs on production keys (Space opener, 'S' slot write, 'L'
 * read-back), never a hand-crafted envelope. Such a session now files nothing
 * at all: the load spends its record eligibility, and the brand is monotonic
 * per session, so a restart launders nothing either. The best-time half of the
 * law predates this lane and stays pinned in SaveTamperTest; the live control
 * arms here prove the suppression answers to the brand, not to winning.
 *
 * The save slot lives under the user config dir, so HOME and XDG_CONFIG_HOME
 * are sandboxed exactly as SaveTamperTest sandboxes them.
 */
final class SaveReplayFarmTest extends TestCase
{
    private ?string $savedHome;

    /** @var string|false */
    private string|false $savedXdg;

    private string $homeDir = '';

    protected function setUp(): void
    {
        $this->savedHome = getenv('HOME');
        $this->savedXdg = getenv('XDG_CONFIG_HOME');

        $this->homeDir = \sys_get_temp_dir() . '/candy-minesweeper-farm-' . \bin2hex(\random_bytes(6));
        \mkdir($this->homeDir, 0700);
        \putenv('HOME=' . $this->homeDir);
        \putenv('XDG_CONFIG_HOME=' . $this->homeDir . '/xdg-config');
        \mkdir($this->homeDir . '/xdg-config', 0700);
    }

    protected function tearDown(): void
    {
        if ($this->savedHome === false) {
            \putenv('HOME');
        } else {
            \putenv('HOME=' . $this->savedHome);
        }
        if ($this->savedXdg === false) {
            \putenv('XDG_CONFIG_HOME');
        } else {
            \putenv('XDG_CONFIG_HOME=' . $this->savedXdg);
        }

        if ($this->homeDir !== '' && \is_dir($this->homeDir)) {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->homeDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                if ($item->isDir()) {
                    @\rmdir($item->getPathname());
                } else {
                    @\unlink($item->getPathname());
                }
            }
            @\rmdir($this->homeDir);
        }
    }

    /**
     * A deterministic easy board (no shuffle randomness): mines land wherever
     * the injected zero-picker puts them, and the drive arms below reveal every
     * safe cell, so the outcome does not depend on which cells those are.
     */
    private static function seeded(): Game
    {
        return Game::withDifficulty(Difficulty::Easy, static fn (int $max): int => 0, stats: new Stats());
    }

    private static function send(Game $g, KeyMsg $msg): Game
    {
        [$next, ] = $g->update($msg);

        return $next;
    }

    private static function press(Game $g, string $rune): Game
    {
        return self::send($g, new KeyMsg(KeyType::Char, $rune));
    }

    /** Walk to a cell and press Space — the same reveal key a player uses. */
    private function walkSpace(Game $g, int $x, int $y): Game
    {
        while ($g->cursorX !== $x) {
            [$g, ] = $g->update(new KeyMsg($g->cursorX < $x ? KeyType::Right : KeyType::Left));
        }
        while ($g->cursorY !== $y) {
            [$g, ] = $g->update(new KeyMsg($g->cursorY < $y ? KeyType::Down : KeyType::Up));
        }

        return self::send($g, new KeyMsg(KeyType::Space));
    }

    /** Reveal every safe cell by walking to it and pressing Space. */
    private function driveAllSafe(Game $g): Game
    {
        // The snapshot only plans the walk; each step checks the LIVE board.
        // A cascade can open the remaining safe cells mid-scan, and once the
        // board is over the cursor keys are inert (only r, q and L route), so
        // walking toward an already-cleared cell after the win would spin the
        // test forever. SaveTamperTest's proven drive keeps its single-target
        // shape; ours must be re-checked per step because the opener cascade
        // can flood most of a fresh board in one press.
        $board = $g->board;
        for ($y = 0; $y < $board->height; ++$y) {
            for ($x = 0; $x < $board->width; ++$x) {
                $c = $board->cell($x, $y);
                if ($c !== null && !$c->mine && !$c->revealed
                    && !$g->board->exploded && !$g->board->isWon()
                    && $g->board->cell($x, $y)?->revealed === false) {
                    $g = $this->walkSpace($g, $x, $y);
                }
            }
        }

        return $g;
    }

    /** @return ?array{int, int} coordinates of the first mine on the board */
    private static function firstMine(Game $g): ?array
    {
        $board = $g->board;
        for ($y = 0; $y < $board->height; ++$y) {
            for ($x = 0; $x < $board->width; ++$x) {
                $c = $board->cell($x, $y);
                if ($c !== null && $c->mine) {
                    return [$x, $y];
                }
            }
        }

        return null;
    }

    public function testReWinningARestoredBoardAddsNothingToTheLedger(): void
    {
        $g = self::seeded();
        $g = self::send($g, new KeyMsg(KeyType::Space));
        $this->assertFalse($g->board->isWon(), 'sanity: the opener leaves the board live');

        $g = self::press($g, 'S');
        $this->assertSame(Lang::t('ui.saved'), $g->notice, 'sanity: the slot holds the live board');

        $g = $this->driveAllSafe($g);
        $this->assertTrue($g->board->isWon(), 'sanity: the first playthrough wins');
        $this->assertSame(1, $g->stats->gamesPlayed(Difficulty::Easy), 'a live win tallies');
        $this->assertSame(1, $g->stats->wins(Difficulty::Easy), 'and counts the win');

        // The farm: reload that mid-game save and simply win it a second time.
        $g = self::press($g, 'L');
        $this->assertTrue($g->restoredGame, 'sanity: the load branded the session');
        $g = $this->driveAllSafe($g);
        $this->assertTrue($g->board->isWon(), 'sanity: the replay wins again');

        $this->assertSame(1, $g->stats->gamesPlayed(Difficulty::Easy), 'the replay files no game');
        $this->assertSame(1, $g->stats->wins(Difficulty::Easy), 'the replay files no win');
        $this->assertEqualsWithDelta(100.0, $g->stats->winRate(Difficulty::Easy), 1e-9, 'the rate cannot move');
        $this->assertFalse($g->newBest, 'and never the badge');
    }

    public function testRestoredLossAddsNoGameEither(): void
    {
        $g = self::seeded();
        $g = self::send($g, new KeyMsg(KeyType::Space));
        $g = self::press($g, 'S');
        $this->assertSame(Lang::t('ui.saved'), $g->notice, 'sanity: the slot holds the live board');

        $g = self::press($g, 'L');
        $this->assertTrue($g->restoredGame, 'sanity: the load branded the session');

        $mine = self::firstMine($g);
        $this->assertNotNull($mine, 'sanity: the seeded board has a mine');
        $g = $this->walkSpace($g, $mine[0], $mine[1]);
        $this->assertTrue($g->board->exploded, 'sanity: stepping on the mine ends the game');

        $this->assertSame(0, $g->stats->gamesPlayed(Difficulty::Easy), 'a restored loss files no game');
        $this->assertSame(0, $g->stats->wins(Difficulty::Easy), 'and no win');
    }

    public function testRestartAfterLoadStillFilesNothing(): void
    {
        $g = self::seeded();
        $g = self::send($g, new KeyMsg(KeyType::Space));
        $g = self::press($g, 'S');
        $this->assertSame(Lang::t('ui.saved'), $g->notice, 'sanity: the slot holds the live board');

        $g = self::press($g, 'L');
        $this->assertTrue($g->restoredGame, 'sanity: the load branded the session');
        $g = self::press($g, 'r');
        $this->assertTrue($g->restoredGame, 'the brand survives restart — no laundering');

        $g = $this->driveAllSafe($g);
        $this->assertTrue($g->board->isWon(), 'sanity: the reseeded board is drivable to a win');

        $this->assertSame(0, $g->stats->gamesPlayed(Difficulty::Easy), 'restarting a restored session launders no tally');
        $this->assertSame(0, $g->stats->wins(Difficulty::Easy), 'and files no win');
    }

    public function testALiveLossStillCountsAsAGame(): void
    {
        $g = self::seeded();
        $g = self::send($g, new KeyMsg(KeyType::Space));

        $mine = self::firstMine($g);
        $this->assertNotNull($mine, 'sanity: the seeded board has a mine');
        $g = $this->walkSpace($g, $mine[0], $mine[1]);
        $this->assertTrue($g->board->exploded, 'sanity: stepping on the mine ends the game');

        $this->assertSame(1, $g->stats->gamesPlayed(Difficulty::Easy), 'a live loss still files its game');
        $this->assertSame(0, $g->stats->wins(Difficulty::Easy), 'as a loss');
    }
}
