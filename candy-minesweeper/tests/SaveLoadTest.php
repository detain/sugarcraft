<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Cmd;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Minesweeper\Board;
use SugarCraft\Minesweeper\Cell;
use SugarCraft\Minesweeper\Difficulty;
use SugarCraft\Minesweeper\Game;

/**
 * E3 (docs-fix-1023) MAJOR-1: the S/L savegame bindings — the wiring that
 * makes Board::layoutString()/fromLayoutString() reachable from production, plus the
 * 0600 AtomicJsonFile slot under $HOME/.config/candy-minesweeper/.
 *
 * HOME *and* XDG_CONFIG_HOME are sandboxed per test (both snapshotted BEFORE
 * any mutation, both restore forms handled — a restore that only ever writes
 * the set-form leaves the variable unset and poisons later tests that read the
 * developer's real HOME). Game::savePath() asks XDG first, so a HOME-only
 * sandbox is one-sided: on a runner that exports XDG_CONFIG_HOME the slot
 * escapes the temp dir, leaks across tests through the shared directory, and
 * answers non-null even when HOME is unset — which is exactly how the
 * 26.04-runner leg reddened this family while every developer box stayed
 * green. The sandbox must own the whole resolution chain.
 */
final class SaveLoadTest extends TestCase
{
    private ?string $savedHome;
    private string|false $savedXdg;
    private string $homeDir = '';
    private string $xdgDir = '';

    protected function setUp(): void
    {
        $this->savedHome = getenv('HOME');
        $this->savedXdg = getenv('XDG_CONFIG_HOME');
        $this->homeDir = sys_get_temp_dir() . '/candy-minesweeper-home-' . bin2hex(random_bytes(6));
        mkdir($this->homeDir, 0700, true);
        // Distinct from homeDir/.config so testXdgConfigHomeRedirectsTheSlot's
        // "HOME fallback is not written" leg stays a real assertion.
        $this->xdgDir = $this->homeDir . '/xdg-config';
        mkdir($this->xdgDir, 0700, true);
        putenv('HOME=' . $this->homeDir);
        putenv('XDG_CONFIG_HOME=' . $this->xdgDir);
    }

    protected function tearDown(): void
    {
        if ($this->savedHome === false) {
            putenv('HOME');
        } else {
            putenv('HOME=' . $this->savedHome);
        }
        if ($this->savedXdg === false) {
            putenv('XDG_CONFIG_HOME');
        } else {
            putenv('XDG_CONFIG_HOME=' . $this->savedXdg);
        }
        foreach ([$this->homeDir . '/.config', $this->xdgDir] as $configLeg) {
            $slotDir = $configLeg . '/candy-minesweeper';
            if (is_dir($slotDir)) {
                // FilesystemIterator, not glob: AtomicJsonFile's lock sidecar is a
                // dotfile, and glob('*') would miss it and leave the rmdir failing.
                foreach (new \FilesystemIterator($slotDir) as $residue) {
                    @unlink($residue->getPathname());
                }
                @rmdir($slotDir);
            }
            @rmdir($configLeg);
        }
        @rmdir($this->homeDir);
    }

    private static function press(KeyType $type, string $rune = ''): KeyMsg
    {
        return new KeyMsg($type, $rune);
    }

    /** @param Closure(int):int $rand */
    private static function liveGame(): Game
    {
        $g = Game::start(6, 6, 4, static fn(int $_max): int => 0);
        [$g, ] = $g->update(self::press(KeyType::Space));       // arms clock, places mines
        [$g, ] = $g->update(self::press(KeyType::Right));
        [$g, ] = $g->update(self::press(KeyType::Char, 'f'));   // a flag to carry along
        return $g;
    }

    /**
     * msw-15 (candy-minesweeper-019): the dirty flag is defined against the
     * slot — saving or loading equals the board to it, which retires the
     * quit confirm; diverging from it arms the confirm again.
     */
    public function testSaveAndLoadRetireTheQuitConfirm(): void
    {
        $g = self::liveGame();
        $this->assertTrue($g->dirty, 'sanity: reveal + flag diverge from the slot');
        [$armed, $cmd] = $g->update(self::press(KeyType::Char, 'q'));
        $this->assertNull($cmd, 'sanity: unsaved ground asks first');

        [$saved, ] = $armed->update(self::press(KeyType::Char, 'S'));
        $this->assertFalse($saved->dirty, 'the slot now holds this exact board');
        $this->assertFalse($saved->confirmQuit, 'saving answers the confirm by declination');
        [, $quit] = $saved->update(self::press(KeyType::Char, 'q'));
        $this->assertEquals(Cmd::quit(), $quit, 'post-save q is lossless — immediate again');

        // Diverge again with a real flag on an unrevealed cell — the
        // liveGame() 'f' sits on cascade-opened ground (identity no-op per
        // msw-14), so the cursor must first walk to the frontier.
        $target = null;
        $rowsB = $saved->board;
        for ($y = 0; $y < 6 && $target === null; $y++) {
            for ($x = 0; $x < 6; $x++) {
                $cell = $rowsB->cell($x, $y);
                if ($cell !== null && !$cell->revealed && !$cell->flagged) {
                    $target = [$x, $y];
                    break 2;
                }
            }
        }
        $this->assertNotNull($target, 'sanity: a 6x6/4 save keeps unrevealed cells');
        $walker = $saved;
        while ($walker->cursorX !== $target[0]) {
            [$walker, ] = $walker->update(self::press($walker->cursorX < $target[0] ? KeyType::Right : KeyType::Left));
        }
        while ($walker->cursorY !== $target[1]) {
            [$walker, ] = $walker->update(self::press($walker->cursorY < $target[1] ? KeyType::Down : KeyType::Up));
        }
        $this->assertFalse($walker->dirty, 'sanity: cursor-only walking never dirties');
        [$dirtyAgain, ] = $walker->update(self::press(KeyType::Char, 'f'));
        $this->assertTrue($dirtyAgain->dirty, 'a fresh divergence re-arms the guard');
        [$armed2, ] = $dirtyAgain->update(self::press(KeyType::Escape));
        $this->assertTrue($armed2->confirmQuit);

        [$loaded, ] = $armed2->update(self::press(KeyType::Char, 'L'));
        $this->assertFalse($loaded->dirty, 'a load equals the slot');
        $this->assertFalse($loaded->confirmQuit, 'and the stale arming with it');
        [, $quit2] = $loaded->update(self::press(KeyType::Escape));
        $this->assertEquals(Cmd::quit(), $quit2, 'quit after a load discards nothing');
    }

    public function testSaveWritesTheSingleSlotUnderConfig(): void
    {
        // This pin is about the HOME fallback leg specifically; setUp sandboxes
        // XDG too, and XDG wins, so clear the preferred leg to reach ~/.config.
        putenv('XDG_CONFIG_HOME');
        $g = self::liveGame();
        [$g, ] = $g->update(self::press(KeyType::Char, 'S'));

        $path = Game::savePath();
        $this->assertNotNull($path, 'sanity: sandboxed HOME resolves');
        $this->assertSame(
            $this->homeDir . '/.config/candy-minesweeper/savegame.json',
            $path,
        );
        $this->assertFileExists($path);
        $this->assertSame(0600, fileperms($path) & 0777, 'savegame must be owner-only');
    }

    public function testLoadRestoresTheIdenticalBoardInAFreshGame(): void
    {
        $g = self::liveGame();
        [$g, ] = $g->update(self::press(KeyType::Char, 'S'));
        $savedBoard   = $g->board->layoutString();
        $savedCursorX = $g->cursorX;
        $savedCursorY = $g->cursorY;
        $savedElapsed = $g->elapsed();
        $this->assertNotNull($savedElapsed, 'sanity: live game carries a running clock');

        // A DIFFERENT game (other shape, virgin clock) receives the load.
        $h = Game::withDifficulty(Difficulty::Easy);
        [$h, ] = $h->update(self::press(KeyType::Char, 'L'));

        $this->assertSame($savedBoard, $h->board->layoutString(), 'board restores byte-identical');
        $this->assertSame($savedCursorX, $h->cursorX);
        $this->assertSame($savedCursorY, $h->cursorY);
        $this->assertNotNull($h->startedAt);
        $this->assertEqualsWithDelta($savedElapsed, $h->elapsed(), 0.25, 'clock resumes from the saved reading');
    }

    public function testLoadWorksOnAFinishedBoard(): void
    {
        $g = self::liveGame();
        [$g, ] = $g->update(self::press(KeyType::Char, 'S'));
        $savedBoard = $g->board->layoutString();

        // Hand-build an exploded board and load over it — 'L' sits above the
        // over-gate precisely so a lost game can step back to the save.
        $rows = [];
        for ($y = 0; $y < 4; $y++) {
            $row = [];
            for ($x = 0; $x < 4; $x++) {
                $row[] = new Cell($x === 0 && $y === 0, false, false, 0);
            }
            $rows[] = $row;
        }
        $dead = new Game(Board::fromRows(4, 4, 1, $rows, true, true, 0, 0), 0, 0, static fn(int $_max): int => 0);
        $this->assertTrue($dead->board->exploded, 'sanity: dead board fixture');

        [$loaded, ] = $dead->update(self::press(KeyType::Char, 'L'));
        $this->assertSame($savedBoard, $loaded->board->layoutString());
    }

    public function testSaveIsBlockedAfterGameOver(): void
    {
        // Won fixture: every safe cell already revealed on a 3×3/1 board.
        $rows = [];
        $revealed = 0;
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $mine = $x === 2 && $y === 2;
                $row[] = new Cell($mine, !$mine, false, 0);
                if (!$mine) {
                    $revealed++;
                }
            }
            $rows[] = $row;
        }
        $g = new Game(Board::fromRows(3, 3, 1, $rows, true, false, $revealed, 0), 0, 0, static fn(int $_max): int => 0);
        $this->assertTrue($g->board->isWon(), 'sanity: won board fixture');

        [$g, ] = $g->update(self::press(KeyType::Char, 'S'));

        $path = Game::savePath();
        $this->assertNotNull($path);
        $this->assertFileDoesNotExist($path, 'a finished game must never overwrite the slot');
    }

    public function testLoadWithoutAFileKeepsTheCurrentGame(): void
    {
        $g = self::liveGame();
        [$next, ] = $g->update(self::press(KeyType::Char, 'L'));
        // M05: the refusal keeps the exact game state but rides a fresh
        // instance carrying the toast — 'quiet' meant silent, and silence
        // was the defect the notice channel exists to fix.
        $this->assertNotSame($g, $next, 'refusal now announces on a fresh instance');
        $this->assertSame($g->board, $next->board, 'missing savegame must not touch the board');
        $this->assertSame(\SugarCraft\Minesweeper\Lang::t('ui.no_save'), $next->notice);
    }

    public function testTamperedAndForeignVersionsAreRefused(): void
    {
        $g = self::liveGame();
        [$g, ] = $g->update(self::press(KeyType::Char, 'S'));
        $path = Game::savePath();
        $this->assertNotNull($path);

        foreach ([
            'garbage inner board' => '{"v":1,"board":"<<not json>>","cursorX":0,"cursorY":0,"elapsed":1.0}',
            'future envelope'     => '{"v":2,"board":' . json_encode($g->board->layoutString()) . ',"cursorX":0,"cursorY":0}',
        ] as $label => $raw) {
            file_put_contents($path, $raw);
            [$refused, ] = $g->update(self::press(KeyType::Char, 'L'));
            $this->assertNotSame($g, $refused, "$label must announce on a fresh instance");
            $this->assertSame($g->board, $refused->board, "$label must not touch the board");
            $this->assertSame(\SugarCraft\Minesweeper\Lang::t('ui.load_refused'), $refused->notice);
        }
    }

    public function testSaveAndLoadDegradeQuietlyWithoutHome(): void
    {
        // savePath() asks XDG_CONFIG_HOME first, so "without HOME" is only a
        // no-path state when the preferred leg is absent too.
        putenv('HOME');       // unset for this test only; tearDown restores the snapshot
        putenv('XDG_CONFIG_HOME');

        $g = self::liveGame();
        $this->assertNull(Game::savePath());
        [$saved, ] = $g->update(self::press(KeyType::Char, 'S'));
        $this->assertNotSame($g, $saved, 'save failure now announces');
        $this->assertSame($g->board, $saved->board, 'save without HOME is a state no-op, not a crash');
        $this->assertSame(\SugarCraft\Minesweeper\Lang::t('ui.save_failed'), $saved->notice);
        [$loaded, ] = $g->update(self::press(KeyType::Char, 'L'));
        $this->assertNotSame($g, $loaded, 'load failure now announces');
        $this->assertSame($g->board, $loaded->board, 'load without HOME is a state no-op, not a crash');
        $this->assertSame(\SugarCraft\Minesweeper\Lang::t('ui.no_save'), $loaded->notice);
    }

    /**
     * The point of the feature: a game saved by one process restores inside a
     * FRESH PHP process. The child unserializes through the same library code
     * path 'L' uses and prints the board hash over a pipe — no shell, bounded
     * with a hard deadline, HOME passed through explicitly.
     */
    public function testCrossProcessSaveRoundTrip(): void
    {
        $g = self::liveGame();
        [$g, ] = $g->update(self::press(KeyType::Char, 'S'));
        $parentHash = hash('sha256', $g->board->layoutString());

        $autoload = realpath(__DIR__ . '/../vendor/autoload.php');
        $this->assertIsString($autoload, 'sanity: linked vendor/autoload.php exists');
        $code = 'require $argv[1];'
            . '$p = json_decode(file_get_contents($argv[2]), true);'
            . 'echo hash("sha256", \SugarCraft\Minesweeper\Board::fromLayoutString($p["board"])->layoutString());';

        $proc = proc_open(
            [PHP_BINARY, '-r', $code, $autoload, Game::savePath() ?? ''],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['HOME' => $this->homeDir, 'PATH' => (string) getenv('PATH')],
        );
        $this->assertIsResource($proc);
        $this->assertIsResource($pipes[0]);
        $this->assertIsResource($pipes[1]);
        $this->assertIsResource($pipes[2]);
        fclose($pipes[0]);

        $deadline = microtime(true) + 10.0;
        $out = '';
        $err = '';
        while (microtime(true) < $deadline) {
            $read = [$pipes[1], $pipes[2]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) === false) {
                break;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 4096);
                if ($chunk === false || $chunk === '') {
                    // Pipe reached EOF — the child is done writing.
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $out .= $chunk;
                } else {
                    $err .= $chunk;
                }
            }
            $status = proc_get_status($proc);
            if (!$status['running'] && $out !== '') {
                break;
            }
        }

        if (proc_get_status($proc)['running']) {
            proc_terminate($proc);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), "child load exited non-zero: $err");
        $this->assertSame($parentHash, $out, 'a fresh process restores the exact saved board');
    }

    public function testXdgConfigHomeRedirectsTheSlot(): void
    {
        // m02: XDG_CONFIG_HOME replaces the ~/.config leg wholesale, and the
        // slot under it round-trips exactly like the default location.
        $savedXdg = getenv('XDG_CONFIG_HOME');
        $xdgDir = sys_get_temp_dir() . '/candy-minesweeper-xdg-' . bin2hex(random_bytes(6));
        mkdir($xdgDir, 0700, true);
        putenv('XDG_CONFIG_HOME=' . $xdgDir);
        $slot = $xdgDir . '/candy-minesweeper/savegame.json';
        try {
            $this->assertSame($slot, Game::savePath(), 'XDG_CONFIG_HOME replaces the ~/.config leg');

            [$g, ] = self::liveGame()->update(self::press(KeyType::Char, 'S'));
            $this->assertFileExists($slot, 'the save lands in the XDG slot');
            $this->assertFileDoesNotExist($this->homeDir . '/.config/candy-minesweeper/savegame.json', 'the HOME fallback is not written when XDG wins');

            [$h, ] = self::liveGame()->update(self::press(KeyType::Char, 'L'));
            $this->assertSame($g->board->layoutString(), $h->board->layoutString(), 'the XDG slot round-trips');
        } finally {
            if ($savedXdg === false) {
                putenv('XDG_CONFIG_HOME');
            } else {
                putenv('XDG_CONFIG_HOME=' . $savedXdg);
            }
            $dir = $xdgDir . '/candy-minesweeper';
            if (is_dir($dir)) {
                foreach (new \FilesystemIterator($dir, \FilesystemIterator::SKIP_DOTS) as $leftover) {
                    @unlink((string) $leftover);
                }
                @rmdir($dir);
            }
            @rmdir($xdgDir);
        }
    }

    public function testARelativeXdgConfigHomeNeverSteersTheSlot(): void
    {
        // msw-31 (finding -064): the docblock promises an absolute path.
        // XDG_CONFIG_HOME=cfg must be IGNORED — the slot resolves under
        // HOME, never relative to whatever directory the process happens
        // to boot in.
        $savedXdg = getenv('XDG_CONFIG_HOME');
        putenv('XDG_CONFIG_HOME=cfg');
        try {
            $this->assertSame(
                $this->homeDir . '/.config/candy-minesweeper/savegame.json',
                Game::savePath(),
                'a relative XDG leg falls through to HOME/.config',
            );

            self::liveGame()->update(self::press(KeyType::Char, 'S'));
            $this->assertFileExists($this->homeDir . '/.config/candy-minesweeper/savegame.json', 'the save lands under HOME');
            $this->assertFileDoesNotExist('cfg/candy-minesweeper/savegame.json', 'the CWD-relative leg is never written');
        } finally {
            putenv('XDG_CONFIG_HOME=' . (string) $savedXdg);
            $stray = getcwd() . '/cfg';
            if (is_dir($stray . '/candy-minesweeper')) {
                @unlink($stray . '/candy-minesweeper/savegame.json');
                @unlink($stray . '/candy-minesweeper/savegame.json.lock');
                @rmdir($stray . '/candy-minesweeper');
                @rmdir($stray);
            }
        }
    }
}
