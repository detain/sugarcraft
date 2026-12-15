<?php

declare(strict_types=1);

namespace SugarCraft\Tetris\Tests;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\TickRequest;
use SugarCraft\Tetris\Bag;
use SugarCraft\Tetris\Board;
use SugarCraft\Tetris\Game;
use SugarCraft\Tetris\GravityMsg;
use SugarCraft\Tetris\LockDelayMsg;
use SugarCraft\Tetris\Piece;
use SugarCraft\Tetris\Score;
use SugarCraft\Tetris\Tetromino;
use SugarCraft\Tetris\VsGame;
use PHPUnit\Framework\TestCase;

final class GameTest extends TestCase
{
    private function deterministicGame(): Game
    {
        return Game::start(new Bag(static fn(int $_max): int => 0));
    }

    /** @return array<int, array<int, ?Tetromino>> */
    private function emptyGrid(): array
    {
        $grid = [];
        for ($row = 0; $row < Board::ROWS; $row++) {
            $grid[$row] = array_fill(0, Board::COLS, null);
        }
        return $grid;
    }

    /**
     * The guideline KICK-OUT slot (candy-tetris-022): a T piece rotating
     * into (5,15) rotation 1 rests on the (7,17) nub blocker with three of
     * the four center-diagonal corners filled — TL (5,15), BL (5,17),
     * BR (7,17) — but only ONE of them is a front (nub-side) corner: TR
     * (7,15) stays open, so the nub pair is incomplete and the guideline
     * scores this as a T-Spin Mini, never the full 400. The T's body
     * ((6,15),(6,16),(7,16),(6,17)) completes row 16, so the lock clears
     * exactly one line: a real kick-out single.
     *
     * @return array<int, array<int, ?Tetromino>>
     */
    private function tspinSlotGrid(): array
    {
        $rows = $this->emptyGrid();
        foreach ([14, 15, 16] as $row) {
            foreach ([0, 1, 2, 3, 4, 5, 8, 9] as $col) {
                $rows[$row][$col] = Tetromino::I;
            }
        }
        foreach ([0, 1, 2, 4, 5, 7, 8, 9] as $col) {
            $rows[17][$col] = Tetromino::I;
        }
        return $rows;
    }

    /**
     * The same seated rot-1 position, but as a FULL nub-pair pocket: the
     * TR (7,15) front corner joins the base slot's three so all four
     * center diagonals are filled — both nub-side corners included — and
     * the guideline pays the full award. Row 15 keeps a shelf escape at
     * (0,15) and row 16 is opened per test, so the pocket's clears are
     * controlled by each caller, never by the corner paint itself.
     *
     * @return array<int, array<int, ?Tetromino>>
     */
    private function tspinFullSlotGrid(): array
    {
        $rows = $this->tspinSlotGrid();
        $rows[15][7] = Tetromino::I;  // TR — second front corner
        $rows[15][0] = null;          // shelf escape: the filled TR must not complete row 15
        return $rows;
    }

    /**
     * A full T-Spin pocket the REAL key path can drive: a nub-down slot
     * below a right-facing fall corridor. Rows 11-14 keep cols 3-6 open so
     * the piece can pass; row 15 seals the corridor except (4,15),(5,15);
     * the final rot-2 seat at box (3,15) sees three filled corners around
     * its center (4,16) — TL (3,15), BL (3,17), BR (5,17) — with BOTH
     * rotation-2 front corners (the bottom pair) filled. The bar row 16
     * completes; the nub row 17 keeps its hole at col 6.
     *
     * @return array<int, array<int, ?Tetromino>>
     */
    private function tspinNubCorridorGrid(): array
    {
        $rows = $this->emptyGrid();
        foreach ([11, 12, 13, 14] as $row) {
            foreach ([0, 1, 2, 7, 8, 9] as $col) {
                $rows[$row][$col] = Tetromino::I;
            }
        }
        foreach ([0, 1, 2, 3, 6, 7, 8, 9] as $col) {
            $rows[15][$col] = Tetromino::I;
        }
        foreach ([0, 1, 2, 6, 7, 8, 9] as $col) {
            $rows[16][$col] = Tetromino::I;
        }
        foreach ([0, 1, 2, 3, 5, 7, 8, 9] as $col) {
            $rows[17][$col] = Tetromino::I;
        }
        return $rows;
    }

    private function key(string $which): KeyMsg
    {
        return match ($which) {
            'left' => new KeyMsg(KeyType::Left, ''),
            'right' => new KeyMsg(KeyType::Right, ''),
            'down' => new KeyMsg(KeyType::Down, ''),
            'up' => new KeyMsg(KeyType::Up, ''),
            default => new KeyMsg(KeyType::Char, $which),
        };
    }

    private function gravity(): GravityMsg
    {
        return new GravityMsg();
    }

    public function testStartSpawnsFirstPiece(): void
    {
        $g = $this->deterministicGame();
        $this->assertNotNull($g->piece);
        $this->assertFalse($g->over);
        $this->assertFalse($g->paused);
    }

    public function testInitReturnsTickClosure(): void
    {
        $g = $this->deterministicGame();
        $cmd = $g->init();
        $this->assertInstanceOf(\Closure::class, $cmd);
    }

    public function testStartArmsTheGravityChainOnce(): void
    {
        // The singleton guard: start() declares the chain in flight so no
        // input path can stack a second gravity tick on top of init()'s.
        $g = $this->deterministicGame();
        $this->assertTrue($g->gravityPending);
    }

    public function testQuitKeyDispatchesQuit(): void
    {
        // candy-tetris-054: live q is a two-step dance now — the first
        // press arms, the second leaves. (The menu postures — pause, the
        // help card, the over screen — and the ctrl+c chord still leave
        // on the first press; pinned in DestructiveInputTest.)
        $g = $this->deterministicGame();
        [$armed, $cmd] = $g->update($this->key('q'));
        $this->assertNull($cmd, 'a single stray q must not end the run');
        $this->assertSame('quit', $armed->armed);
        [, $cmd] = $armed->update($this->key('q'));
        $this->assertInstanceOf(\Closure::class, $cmd, 'the confirmed q must dispatch a quit Cmd');
    }

    public function testLeftKeyMovesPieceLeft(): void
    {
        $g = $this->deterministicGame();
        $startX = $g->piece->x;
        [$next] = $g->update($this->key('left'));
        $this->assertSame($startX - 1, $next->piece->x);
    }

    public function testRightKeyMovesPieceRight(): void
    {
        $g = $this->deterministicGame();
        $startX = $g->piece->x;
        [$next] = $g->update($this->key('right'));
        $this->assertSame($startX + 1, $next->piece->x);
    }

    public function testUpKeyRotatesPiece(): void
    {
        $g = $this->deterministicGame();
        $startRot = $g->piece->rotation;
        [$next] = $g->update($this->key('up'));
        $this->assertSame(($startRot + 1) % 4, $next->piece->rotation);
    }

    public function testGravityAdvancesPieceDownOneRow(): void
    {
        $g = $this->deterministicGame();
        $startY = $g->piece->y;
        [$next, $cmd] = $g->update($this->gravity());
        $this->assertSame($startY + 1, $next->piece->y);
        $this->assertInstanceOf(\Closure::class, $cmd, 'gravity must reschedule the next tick');
    }

    public function testHardDropDoesNotStackGravityTickWhilePending(): void
    {
        // CRIT regression (audit finding 1): the old hardDrop re-armed
        // gravity even though init()'s tick was still in flight, permanently
        // adding one timer per drop. The pending-singleton guard means the
        // lock reuses the tick already scheduled — Cmd must come back null.
        $g = $this->deterministicGame();
        $this->assertTrue($g->gravityPending, 'start() leaves one tick in flight');
        [$next, $cmd] = $g->update($this->key(' '));
        $this->assertNotSame($g->piece, $next->piece, 'piece locked + new piece spawned');
        $this->assertNull($cmd, 'a pending gravity tick must not be double-armed');
        $this->assertTrue($next->gravityPending, 'the guard keeps the chain alive exactly once');
    }

    public function testPauseTogglesAndIgnoresMovementUntilUnpaused(): void
    {
        $g = $this->deterministicGame();
        [$paused] = $g->update($this->key('p'));
        $this->assertTrue($paused->paused);

        $startX = $paused->piece->x;
        [$stillPaused] = $paused->update($this->key('left'));
        $this->assertSame($startX, $stillPaused->piece->x, 'paused game ignores movement');

        [$resumed] = $paused->update($this->key('p'));
        $this->assertFalse($resumed->paused);
    }

    public function testGameOverIgnoresMovementKeys(): void
    {
        $g = $this->deterministicGame();
        $over = $g->mutate(['over' => true]);
        [$samePiece1] = $over->update($this->key('left'));
        $this->assertSame($over->piece, $samePiece1->piece);
        [, $cmd] = $over->update($this->key('q'));
        $this->assertInstanceOf(\Closure::class, $cmd);
    }

    public function testRestartKeyStartsAFreshGameAtGameOver(): void
    {
        $g = $this->deterministicGame();
        $over = $g->mutate([
            'over'   => true,
            'score'  => new Score(points: 1234, lines: 7, level: 2),
        ]);
        [$fresh, $cmd] = $over->update($this->key('r'));
        $this->assertFalse($fresh->over);
        $this->assertSame(0, $fresh->score->points, 'restart must not carry the score');
        $this->assertSame(0, $fresh->score->lines);
        $this->assertSame(0, $fresh->score->level);
        $this->assertTrue($fresh->gravityPending, 'restart must re-claim the gravity slot');
        $this->assertInstanceOf(\Closure::class, $cmd, 'restart must re-arm the gravity chain');
        foreach ($fresh->board->rows() as $row) {
            foreach ($row as $cell) {
                $this->assertNull($cell, 'restart must start on an empty board');
            }
        }
    }

    public function testRestartKeepsTheLockDelayWindow(): void
    {
        $g = Game::startWithLockDelay();
        // Carry a visible score into the game-over state so a dead 'r'
        // arm (which would return $this untouched) cannot pass by accident.
        $over = $g->mutate(['over' => true, 'score' => new Score(999, 3, 1)]);
        [$fresh] = $over->update($this->key('r'));
        $this->assertFalse($fresh->over);
        $this->assertSame(0, $fresh->score->points);
        $this->assertSame(Game::DEFAULT_LOCK_DELAY_MS, $fresh->lockDelayMs);
    }

    public function testRestartKeyIsInertWhileGameRuns(): void
    {
        $g = $this->deterministicGame();
        [$same, $cmd] = $g->update($this->key('r'));
        $this->assertSame($g->piece, $same->piece);
        $this->assertSame($g->board, $same->board);
        $this->assertNull($cmd);
    }

    public function testComboStartsAtZero(): void
    {
        $g = $this->deterministicGame();
        $this->assertSame(0, $g->combo);
        $this->assertFalse($g->backToBack);
    }

    public function testBackToBackStartsFalse(): void
    {
        $g = $this->deterministicGame();
        $this->assertFalse($g->backToBack);
    }

    public function testPerfectClearBonusConstant(): void
    {
        $this->assertSame(5000, Game::PERFECT_CLEAR_BONUS);
    }

    public function testB2BMultiplierConstant(): void
    {
        $this->assertSame(1.5, Game::B2B_MULTIPLIER);
    }

    public function testDefaultLockDelayConstants(): void
    {
        $this->assertSame(500, Game::DEFAULT_LOCK_DELAY_MS);
        $this->assertSame(15, Game::LOCK_DELAY_RESET_CAP);
    }

    public function testHoldKeyStoresPieceInHold(): void
    {
        $g = $this->deterministicGame();
        $this->assertNull($g->hold);
        $this->assertTrue($g->canHold);

        [$next] = $g->update($this->key('c'));

        // After holding, the piece should be stored and a new piece spawned
        $this->assertNotNull($next->hold);
        $this->assertSame($g->piece->kind, $next->hold);
        $this->assertFalse($next->canHold);
    }

    public function testHoldKeySwapWithExistingHold(): void
    {
        // Create a game with lock delay (500 ms) to allow piece to be held twice
        // Bag order with rand=0 is: O, T, S, Z, J, L, I
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500);
        $this->assertSame(Tetromino::O, $g->piece->kind, 'First piece should be O');

        // First hold: piece O goes to hold, new piece T spawns
        [$withHold] = $g->update($this->key('c'));
        $this->assertNotNull($withHold->hold);
        $this->assertSame(Tetromino::O, $withHold->hold, 'Held should be O');
        $this->assertSame(Tetromino::T, $withHold->piece->kind, 'Current piece should be T');
        $this->assertFalse($withHold->canHold);

        // Hard drop to lock the piece and re-enable hold
        // After lock, new piece S spawns (third from bag)
        [$dropped] = $withHold->update($this->key(' '));
        $this->assertTrue($dropped->canHold, 'Hold should be re-enabled after lock');
        $this->assertSame(Tetromino::S, $dropped->piece->kind, 'New piece after hard drop should be S');

        // Second hold: piece S goes to hold, held piece O spawns
        [$swapped] = $dropped->update($this->key('c'));
        $this->assertSame(Tetromino::O, $swapped->piece->kind, 'Should swap to held piece O');
        $this->assertSame(Tetromino::S, $swapped->hold, 'Current piece S should now be held');
        $this->assertFalse($swapped->canHold);
    }

    public function testHeldPieceReEntersAtTheSpawnColumn(): void
    {
        // Bag order with rand=0 is: O, T, S, Z, J, L, I
        $g = $this->deterministicGame();
        [$held] = $g->update($this->key('c'));          // O stashed, T spawns
        [$dropped] = $held->update($this->key(' '));    // T locks, S spawns
        $this->assertTrue($dropped->canHold);

        // Walk S to the left wall, so the piece being replaced sits well away
        // from the spawn column.
        $atWall = $dropped;
        for ($i = 0; $i < Board::COLS; $i++) {
            [$atWall] = $atWall->update($this->key('left'));
        }
        $this->assertSame(0, $atWall->piece->x, 'fixture should park the live piece on the wall');

        [$swapped] = $atWall->update($this->key('c'));
        $this->assertSame(Tetromino::O, $swapped->piece->kind);
        $this->assertSame(
            (int) ((Board::COLS - 4) / 2),
            $swapped->piece->x,
            'a swapped-in piece re-enters centered like a fresh spawn, not on the column the replaced piece had walked to',
        );
        $this->assertSame(Tetromino::S, $swapped->hold, 'the displaced piece goes back into hold');
    }

    public function testHoldDisabledAfterHoldUntilLock(): void
    {
        $g = $this->deterministicGame();
        [$held] = $g->update($this->key('c'));
        $this->assertFalse($held->canHold);

        // Trying to hold again should not change anything
        [$stillSame] = $held->update($this->key('c'));
        $this->assertSame($held->piece, $stillSame->piece);
    }

    public function testHoldIgnoredWhilePaused(): void
    {
        // MAJ(5): 'c' used to mutate BEFORE the pause guard ran.
        $g = $this->deterministicGame();
        [$paused] = $g->update($this->key('p'));
        [$afterC] = $paused->update($this->key('c'));
        $this->assertSame($paused->piece, $afterC->piece, 'paused hold must not swap the piece');
        $this->assertNull($afterC->hold);
        $this->assertTrue($afterC->canHold);
    }

    public function testFirstHoldTopsOutWhenReplacementSpawnIsBlocked(): void
    {
        // MED(5): the empty-hold branch used to spawn with no fits() check.
        // Fill the spawn zone (cols 3-6, rows 4-5 — the VISIBLE top since
        // candy-tetris-093) so the replacement cannot fit — the hold must
        // top out instead of silently spawning inside junk.
        $rows = $this->emptyGrid();
        for ($row = Board::HIDDEN_ROWS; $row < Board::HIDDEN_ROWS + 2; $row++) {
            foreach ([3, 4, 5, 6] as $col) {
                $rows[$row][$col] = Tetromino::I;
            }
        }
        $g = $this->deterministicGame()
            ->mutate(['board' => new Board($rows), 'piece' => new Piece(Tetromino::T, 0, 5, 15)]);
        $this->assertFalse($g->over);
        [$result] = $g->update($this->key('c'));
        $this->assertTrue($result->over, 'holding into a blocked spawn zone must top out');
        $this->assertNotNull($result->hold, 'the current piece is still recorded as held');
    }

    // ------------------------------------------------------------------
    // Lock delay — real-time window (audit finding 8 half 1)
    // ------------------------------------------------------------------

    public function testLockDelayWindowOpensInsteadOfLockingOnGround(): void
    {
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::T, 0, 3, 22)]); // grounded: cells on floor row 23
        $this->assertSame(500, $g->lockDelayMs);

        [$waiting, $cmd] = $g->update($this->gravity());
        $this->assertSame($g->piece, $waiting->piece, 'a grounded piece with delay armed must wait');
        $this->assertIsInt($waiting->lockWindowGeneration);
        $this->assertFalse($waiting->gravityPending, 'the gravity chain parks while the window owns timing');
        $this->assertInstanceOf(\Closure::class, $cmd);

        $req = $cmd();
        $this->assertInstanceOf(TickRequest::class, $req);
        $this->assertSame(0.5, $req->seconds, 'the window is 500 ms of real time');
        $produced = ($req->produce)();
        $this->assertInstanceOf(LockDelayMsg::class, $produced);
        $this->assertSame($waiting->lockWindowGeneration, $produced->generation);

        [$locked, $rearm] = $waiting->update($produced);
        $this->assertNotSame($waiting->piece, $locked->piece, 'the matching generation locks the piece');
        $this->assertNull($locked->lockWindowGeneration, 'locking closes the window');
        $this->assertTrue($locked->gravityPending, 'the lock re-arms the parked gravity chain');
        $this->assertInstanceOf(\Closure::class, $rearm);
    }

    public function testLockDelayWindowIsRealTimeNotGravityUnits(): void
    {
        // MED(8): the old countdown ticked in GRAVITY units — 15 ticks was
        // ~12 s at level 0 and ~50 ms at max speed. The window is now fixed
        // wall-clock milliseconds regardless of gravity interval.
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::T, 0, 3, 22)]);
        [$waiting, $cmd] = $g->update($this->gravity());
        $req = $cmd();

        $gravitySeconds = $waiting->score->gravityIntervalUs() / 1e6; // 0.800016 at level 0
        $this->assertSame(800016, $waiting->score->gravityIntervalUs());
        $this->assertSame(0.5, $req->seconds);
        $this->assertLessThan($gravitySeconds, $req->seconds, 'lock window must not scale with gravity speed');
    }

    public function testMovementResetsLockDelayWindow(): void
    {
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::T, 0, 3, 22)]);
        [$waiting, $firstCmd] = $g->update($this->gravity());
        $this->assertNotNull($firstCmd, 'grounding opens the window');
        $gen1 = $waiting->lockWindowGeneration;

        [$afterLeft, $leftCmd] = $waiting->update($this->key('left'));
        $this->assertNotNull($leftCmd, 'a grounded successful move re-arms the full window');
        $this->assertSame($gen1 + 1, $afterLeft->lockWindowGeneration);
        $this->assertSame(1, $afterLeft->lockResets);

        [$afterRight, $rightCmd] = $afterLeft->update($this->key('right'));
        $this->assertNotNull($rightCmd);
        $this->assertSame($gen1 + 2, $afterRight->lockWindowGeneration);
        $this->assertSame(2, $afterRight->lockResets);
    }

    public function testLockDelayResetCapForcesLock(): void
    {
        // MED(8) infinity-spin cap: after 15 grounded resets no further input
        // re-arms — the live window generation locks the piece.
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::T, 0, 3, 22)]);
        [$state, $cmd] = $g->update($this->gravity());
        $liveGen = $state->lockWindowGeneration;

        $sequence = ['left', 'right']; // T at x 3↔2: every input is a grounded success
        $nullsAfterCap = 0;
        for ($i = 0; $i < 17; $i++) {
            [$state, $cmd] = $state->update($this->key($sequence[$i % 2]));
            if ($cmd === null) {
                $nullsAfterCap++;
            } else {
                $liveGen = $state->lockWindowGeneration;
            }
        }

        $this->assertSame(Game::LOCK_DELAY_RESET_CAP, $state->lockResets, 'reset budget clamps at 15');
        $this->assertSame(2, $nullsAfterCap, 'inputs 16 and 17 return no new timer');
        $this->assertSame(16, $liveGen, 'generation stopped advancing at the cap');

        [$locked] = $state->update(new LockDelayMsg($liveGen));
        $this->assertNotSame($state->piece, $locked->piece, 'the live window generation locks the piece');
    }

    /**
     * candy-tetris-021 (float-jiggle exploit): a piece perched on an
     * overhang edge alternates grounded (opens the window) and floated
     * (closed it WITHOUT counting a reset), so the 15-reset cap was
     * unreachable and the piece could be held forever. The float leg now
     * budgets its close like the grounded move-reset does: 16 nudge loops
     * over the edge must run the budget out and force the lock.
     */
    public function testOverhangNudgeLoopRunsIntoTheResetCapAndLocks(): void
    {
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::I, 1, 1, 16)]); // column 3, rows 16..19
        $rows = $g->board->rows();
        $rows[20][3] = Tetromino::I; // single-cell shelf: grounded at x=1, floated at x=0
        $g = $g->mutate(['board' => new Board($rows)]);

        [$state, $cmd] = $g->update($this->gravity());
        $this->assertNotNull($cmd, 'grounding on the shelf opens the window');
        $this->assertSame(0, $state->lockResets);

        $perchedBoard = $state->board;
        $lockedAt = null;
        for ($i = 0; $i < 32; $i++) { // 16 left↔right nudge loops
            [$state, $cmd] = $state->update($this->key($i % 2 === 0 ? 'left' : 'right'));
            if ($state->board !== $perchedBoard) {
                $lockedAt = $i + 1; // only a lock mutates the stack here
                break;
            }
        }

        $this->assertNotNull($lockedAt, 'the overhang nudge loop must end in a forced lock, not run forever');
        $this->assertSame(30, $lockedAt, 'the 15th float-close exhausts the budget and the next grounded input locks');
        $this->assertSame(0, $state->lockResets, 'the respawned piece starts a fresh budget');
        $this->assertFalse($state->over, 'the lock was a normal lock-and-spawn');
    }

    public function testAirborneInputClosesTheLockWindow(): void
    {
        // Moving off a surface cancels the armed window; the still-queued
        // stale LockDelayMsg is then inert (next test) and gravity resumes.
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['lockWindowGeneration' => 7, 'lockGeneration' => 7]); // spawn O is airborne at the visible top (-093)
        [$moved, $cmd] = $g->update($this->key('left'));
        $this->assertNull($moved->lockWindowGeneration, 'floating off the surface closes the window');
        $this->assertNull($cmd, 'gravity is still pending from start — no duplicate arm');
    }

    public function testStaleLockDelayGenerationIsInert(): void
    {
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::T, 0, 3, 22)]);
        [$waiting, $cmd] = $g->update($this->gravity());
        $this->assertNotNull($cmd);

        [$same, $sameCmd] = $waiting->update(new LockDelayMsg(999));
        $this->assertSame($waiting->piece, $same->piece, 'a stale generation must not lock the piece');
        $this->assertNull($sameCmd);
    }

    public function testLockDelayWindowSurvivesPause(): void
    {
        // Paused mid-window: the pending timer extends by one full window
        // instead of locking a frozen game out from under the player.
        $g = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500)
            ->mutate(['piece' => new Piece(Tetromino::T, 0, 3, 22)]);
        [$waiting, $cmd] = $g->update($this->gravity());
        $gen = $waiting->lockWindowGeneration;
        [$paused] = $waiting->update($this->key('p'));

        [$extended, $again] = $paused->update(new LockDelayMsg($gen));
        $this->assertInstanceOf(\Closure::class, $again, 'a paused window re-arms, it never locks');
        $this->assertSame($paused->piece, $extended->piece);
        $this->assertSame($gen, $extended->lockWindowGeneration);
    }

    // ------------------------------------------------------------------
    // Garbage rows — bottom-insert, content rides up (audit finding 6)
    // ------------------------------------------------------------------

    public function testAddGarbageShiftsExistingRowsUp(): void
    {
        // MED(6): garbage now enters at the BOTTOM and lifts existing content
        // up — the test name has finally become true. A full row at 20 rides
        // to 19; the garbage fills row 23 with a hole at column 3.
        $rows = $this->emptyGrid();
        for ($col = 0; $col < Board::COLS; $col++) {
            $rows[20][$col] = Tetromino::I;
        }
        $g = $this->deterministicGame()->mutate(['board' => new Board($rows)]);

        $result = $g->addGarbageRows(1, static fn(int $_max): int => 3);
        $resultRows = $result->board->rows();

        $this->assertCount(Board::ROWS, $resultRows, 'row count is preserved — nothing is destroyed');
        foreach ($resultRows[19] as $cell) {
            $this->assertNotNull($cell, 'the previously placed row must be lifted to row 19');
        }
        $this->assertNull($resultRows[23][3], 'the garbage row carries its hole at column 3');
        $this->assertSame(1, count(array_filter($resultRows[23], static fn($c) => $c === null)));
    }

    public function testAddGarbageLiftsTheActivePiece(): void
    {
        // An airborne piece rides the lift; a piece that cannot be lifted
        // (spawn row would leave the board) keeps its place instead.
        $rows = $this->emptyGrid();
        for ($col = 0; $col < Board::COLS; $col++) {
            $rows[20][$col] = Tetromino::I;
        }
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($rows),
            'piece' => new Piece(Tetromino::I, 1, 0, 10),
        ]);

        $lifted = $g->addGarbageRows(1, static fn(int $_max): int => 3);
        $this->assertSame(9, $lifted->piece->y, 'an airborne piece rides the garbage lift up one row');

        // The ceiling resident is hand-built at y=0 now that spawn sits at
        // the visible top (candy-tetris-093): a piece that cannot be lifted
        // keeps its row instead of teleporting off the board.
        $ceiling = $this->deterministicGame()->mutate([
            'board' => new Board($g->board->rows()),
            'piece' => new Piece(Tetromino::O, 0, 3, 0),
        ])->addGarbageRows(1, static fn(int $_max): int => 3);
        $this->assertSame(0, $ceiling->piece->y, 'a piece already at the ceiling keeps its row');
        $this->assertFalse($ceiling->over);

        // And the new spawn posture proves the -093 cure: a freshly
        // spawned piece rides the lift INTO view, it never had to be
        // rescued from invisibility.
        $spawned = $this->deterministicGame()->mutate(['board' => new Board($g->board->rows())])
            ->addGarbageRows(1, static fn(int $_max): int => 3);
        $this->assertSame(Board::HIDDEN_ROWS - 1, $spawned->piece->y, 'the visible-top spawn lifts one row');
    }

    public function testAddGarbageNeverDestroysBottomRows(): void
    {
        // The old top-insert silently deleted the bottom rows. Under the
        // lift design the bottom two full rows survive, pushed up one.
        $rows = $this->emptyGrid();
        for ($col = 0; $col < Board::COLS; $col++) {
            $rows[Board::ROWS - 2][$col] = Tetromino::I;
            $rows[Board::ROWS - 1][$col] = Tetromino::I;
        }
        $g = $this->deterministicGame()->mutate(['board' => new Board($rows)]);

        $result = $g->addGarbageRows(1, static fn(int $_max): int => 3);
        $resultRows = $result->board->rows();

        foreach ([Board::ROWS - 3, Board::ROWS - 2] as $row) {
            foreach ($resultRows[$row] as $cell) {
                $this->assertNotNull($cell, "content row survived the lift at row {$row}");
            }
        }
        $this->assertFalse($result->over);
    }

    public function testAddGarbageInsertsOneHolePerRow(): void
    {
        $g = $this->deterministicGame();
        // Use deterministic rand that returns 2 for the hole position
        $result = $g->addGarbageRows(2, static fn(int $_max): int => 2);
        $rows = $result->board->rows();

        // Each garbage row sits at the BOTTOM with exactly one hole.
        for ($b = Board::ROWS - 2; $b < Board::ROWS; $b++) {
            $holeCount = 0;
            $filledCount = 0;
            foreach ($rows[$b] as $col => $cell) {
                if ($cell === null) {
                    $holeCount++;
                    $this->assertSame(2, $col, "Hole should be at column 2 for row $b");
                } else {
                    $filledCount++;
                }
            }
            $this->assertSame(1, $holeCount, "Row $b should have exactly one hole");
            $this->assertSame(Board::COLS - 1, $filledCount, "Row $b should have COLS-1 filled cells");
        }
    }

    public function testAddGarbageTopsOutWhenStackOverflows(): void
    {
        $g = $this->deterministicGame();
        $rows = $g->board->rows();

        // Fill rows 0 and 1 (the topmost rows that would be displaced by 2
        // garbage rows) — the lift has nowhere to put them.
        for ($r = 0; $r < 2; $r++) {
            for ($col = 0; $col < Board::COLS; $col++) {
                $rows[$r][$col] = Tetromino::I;
            }
        }

        $boardWithTopRows = new Board($rows);
        $gWithTopRows = $g->mutate(['board' => $boardWithTopRows]);

        $result = $gWithTopRows->addGarbageRows(2, static fn(int $_max): int => 0);

        $this->assertTrue($result->over, 'garbage that would push content off the ceiling tops out');
        $this->assertSame($boardWithTopRows, $result->board, 'the refused garbage leaves the board untouched');
    }

    public function testAddGarbageThrowsWhenCountTooLarge(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->deterministicGame()->addGarbageRows(Board::ROWS);
    }

    public function testAddGarbageZeroOrNegativeCountIsNoOp(): void
    {
        $g = $this->deterministicGame();
        $originalBoard = $g->board;

        $resultZero = $g->addGarbageRows(0, static fn(int $_max): int => 0);
        $this->assertSame($originalBoard, $resultZero->board, 'addGarbageRows(0) should return same board');

        $resultNeg = $g->addGarbageRows(-5, static fn(int $_max): int => 0);
        $this->assertSame($originalBoard, $resultNeg->board, 'addGarbageRows(-5) should return same board');
    }

    public function testHardDropAwardsTwoPointsPerCell(): void
    {
        // Create a fresh game, manually position piece at y=0, then hard drop.
        // The board starts empty so no line clears happen.
        // Tetromino::O at rot 0 (height 2, cells at y=0,1) spawns at y=0.
        // It falls until bottom cell (y+1) hits floor at row 23 → lands at y=22.
        // Fall distance = 22 cells × 2 = 44 points.
        $g = $this->deterministicGame();
        $pieceAtY0 = new Piece(Tetromino::O, 0, 3, 0);
        $game = $g->mutate(['piece' => $pieceAtY0, 'score' => new Score()]);

        $startPoints = $game->score->points;
        [$dropped] = $game->update($this->key(' '));

        // Score increase = 2 × fall distance. Board is empty so no line-clear bonus.
        // O falls from y=0 to y=22 (floor) = 22 cells → 44 points.
        $this->assertSame(44, $dropped->score->points - $startPoints,
            'Hard drop must award 2 points per cell fallen (44 = 22 cells × 2)');
    }

    public function testSoftDropAwardsOnePointPerCell(): void
    {
        // Create a game and manually set piece at y=0, then soft drop one cell.
        // Verify 1 point is awarded when the move succeeds.
        $g = $this->deterministicGame();
        $pieceAtY0 = new Piece(Tetromino::T, 0, 3, 0);
        $game = $g->mutate(['piece' => $pieceAtY0, 'score' => new Score()]);

        $startPoints = $game->score->points;

        // Soft drop one cell - piece is at y=0, cell at y=1 is free (empty board)
        [$dropped] = $game->update($this->key('down'));
        $this->assertSame(1, $dropped->score->points - $startPoints,
            'Soft drop must award 1 point per cell successfully moved');
    }

    public function testTopOutIsDrivenThroughRealLockAndSpawn(): void
    {
        // Regression: the game-over branch of lockAndSpawn() was only ever
        // reached by hand-building over=true. Drive it for real: block the
        // spawn zone so the *next* piece cannot fit after the current one
        // locks. Fill cols 1-9 of the visible-top spawn rows (col 0 left
        // empty → neither row is full, so nothing clears on lock).
        $g = $this->deterministicGame(); // bag: O, T, ...
        $rows = $g->board->rows();
        for ($r = Board::HIDDEN_ROWS; $r < Board::HIDDEN_ROWS + 2; $r++) {
            for ($col = 1; $col < Board::COLS; $col++) {
                $rows[$r][$col] = Tetromino::I;
            }
        }
        $board = new Board($rows);
        // Park the current piece harmlessly on the floor (cols 1-2, rows 22-23)
        // so its lock completes no line and the spawn zone stays blocked.
        $current = new Piece(Tetromino::O, 0, 0, 22);
        $game = $g->mutate(['board' => $board, 'piece' => $current]);
        $this->assertFalse($game->over);

        // Hard drop → lockAndSpawn → next piece spawns into the blocked
        // visible-top rows (all of cols 1-9 filled) → real top-out.
        [$afterDrop, $cmd] = $game->update($this->key(' '));
        $this->assertTrue($afterDrop->over, 'spawning into a blocked zone must top-out via lockAndSpawn');
        $this->assertNull($cmd, 'a topped-out game schedules no further gravity tick');
    }

    public function testLineClearThroughLockAndSpawnUpdatesScore(): void
    {
        // End-to-end: complete a row by dropping a piece and assert the clear
        // propagates to Score (lines + points) via lockAndSpawn.
        $g = $this->deterministicGame();
        $rows = $g->board->rows();
        // Fill the floor row everywhere except cols 1-2 — exactly where an O
        // piece dropped from x=0 lands (O rot0 occupies cols x+1, x+2).
        for ($col = 0; $col < Board::COLS; $col++) {
            if ($col === 1 || $col === 2) {
                continue;
            }
            $rows[Board::ROWS - 1][$col] = Tetromino::I;
        }
        $board = new Board($rows);
        $o = new Piece(Tetromino::O, 0, 0, 0);
        $game = $g->mutate(['board' => $board, 'piece' => $o, 'score' => new Score()]);
        $this->assertSame(0, $game->score->lines);
        $this->assertSame(0, $game->score->points);

        [$after] = $game->update($this->key(' ')); // hard drop
        $this->assertSame(1, $after->score->lines, 'completing the floor row must clear exactly one line');
        $this->assertGreaterThan(0, $after->score->points, 'a line clear must award points');
    }

    public function testWallKickSelectsNonNaiveCandidateOnOccupiedBoard(): void
    {
        // Regression: SRS kick selection was only exercised on an empty board
        // (where the naive rotation always fits). Here the naive clockwise
        // rotation of a T collides with a locked block, and only the SRS
        // [-1,0] kick fits → the piece must shift left by one column.
        $g = $this->deterministicGame();
        $rows = $g->board->rows();
        $rows[12][5] = Tetromino::I; // blocks the naive rot-1 cell (5,12) only
        $board = new Board($rows);
        $t = new Piece(Tetromino::T, 0, 4, 10);
        $game = $g->mutate(['board' => $board, 'piece' => $t]);

        // Naive CW rotation (no kick) collides with the block.
        $this->assertFalse($game->board->fits($t->rotated(1)), 'naive CW rotation must collide with the block');

        // Rotate CW through the game: SRS must apply the [-1,0] wall kick.
        [$rotated] = $game->update($this->key('up'));
        $this->assertSame(1, $rotated->piece->rotation, 'piece must have rotated clockwise');
        $this->assertSame(3, $rotated->piece->x, 'SRS must apply the [-1,0] wall kick (x: 4 → 3)');
        $this->assertSame(10, $rotated->piece->y, 'the [-1,0] kick must not change y');
        $this->assertTrue($rotated->board->fits($rotated->piece), 'the kicked position must fit');
    }

    public function testComboCounterIncreasesOnConsecutiveClears(): void
    {
        // Build a game with combo=2 and verify it increments on next clear
        $g = $this->deterministicGame();
        $game = $g->mutate(['combo' => 2]);

        // Place a piece that will clear a line
        $rows = $game->board->rows();
        for ($col = 0; $col < Board::COLS; $col++) {
            if ($col === 1 || $col === 2) {
                continue;
            }
            $rows[Board::ROWS - 1][$col] = Tetromino::I;
        }
        $board = new Board($rows);
        $o = new Piece(Tetromino::O, 0, 0, 0);
        $game = $game->mutate(['board' => $board, 'piece' => $o, 'score' => new Score()]);

        [$after] = $game->update($this->key(' '));
        $this->assertSame(3, $after->combo, 'Combo should increment from 2 to 3 after a line clear');
    }

    public function testComboResetsToZeroOnNoClear(): void
    {
        // Build a game with combo=5
        $g = $this->deterministicGame();
        $game = $g->mutate(['combo' => 5]);

        // Hard drop without clearing any lines (place piece on empty area)
        $piece = new Piece(Tetromino::I, 0, 0, 0);
        $game = $game->mutate(['piece' => $piece]);

        [$after] = $game->update($this->key(' '));
        $this->assertSame(0, $after->combo, 'Combo should reset to 0 when no lines are cleared');
    }

    public function testHoldSwapFailsWhenHeldPieceDoesNotFit(): void
    {
        // Create a game where hold is active and hold contains a piece
        $g = $this->deterministicGame();

        // First hold to put something in hold
        [$withHold] = $g->update($this->key('c'));
        $this->assertNotNull($withHold->hold);

        // Now hard drop and spawn new piece, then fill the board so held piece won't fit
        [$dropped] = $withHold->update($this->key(' '));

        // Fill the VISIBLE-TOP spawn zone (rows 4-5, col 0 kept open) —
        // since candy-tetris-093 the spawn box sits there, so the old
        // hidden-rows fill would guard nothing.
        $rows = $dropped->board->rows();
        for ($r = Board::HIDDEN_ROWS; $r < Board::HIDDEN_ROWS + 2; $r++) {
            for ($col = 0; $col < Board::COLS; $col++) {
                if ($col !== 0) {  // Leave column 0 empty
                    $rows[$r][$col] = Tetromino::I;
                }
            }
        }
        $blockedBoard = new Board($rows);
        $game = $dropped->mutate(['board' => $blockedBoard]);

        // After hard drop, canHold is re-enabled (true)
        $this->assertTrue($game->canHold);

        // Now hold should swap with held piece, but the held O's spawn
        // cells (cols 4-5 of rows 4-5) sit inside the filled visible-top
        // zone. So the hold swap must fail (return the same game).
        [$result] = $game->update($this->key('c'));
        $this->assertSame($game->piece, $result->piece, 'Hold swap should fail when held piece cannot fit');
        $this->assertTrue($result->canHold, 'canHold should remain true after failed swap (unchanged state)');
    }

    public function testBackToBackAfterTetrisClear(): void
    {
        // Build a game with backToBack=false and clear a Tetris (4 lines)
        $g = $this->deterministicGame();

        // Set up 4 complete rows at the bottom
        $rows = $g->board->rows();
        for ($row = Board::ROWS - 4; $row < Board::ROWS; $row++) {
            for ($col = 0; $col < Board::COLS; $col++) {
                $rows[$row][$col] = Tetromino::I;
            }
        }
        $board = new Board($rows);

        // Place I piece to clear all 4 rows
        $i = new Piece(Tetromino::I, 0, 0, 0);
        $game = $g->mutate(['board' => $board, 'piece' => $i, 'backToBack' => false]);

        [$after] = $game->update($this->key(' '));
        $this->assertTrue($after->backToBack, 'Tetris clear should set backToBack=true');
    }

    public function testB2BBonusAppliedOnConsecutiveTetris(): void
    {
        // MED(9) de-vacuumed: exact arithmetic instead of "points > 0".
        // Same Tetris setup as testBackToBackAfterTetrisClear, but B2B is
        // already armed. The I from (0,0) rests with cells in row 19 (rows
        // 20-23 pre-filled): 18 cells fallen = 36 drop points.
        //   base tetris 1200 + b2b extra 1200*0.5=600 + combo 1*10=10 = 1846.
        $g = $this->deterministicGame();

        $rows = $g->board->rows();
        for ($row = Board::ROWS - 4; $row < Board::ROWS; $row++) {
            for ($col = 0; $col < Board::COLS; $col++) {
                $rows[$row][$col] = Tetromino::I;
            }
        }
        $board = new Board($rows);

        $i = new Piece(Tetromino::I, 0, 0, 0);
        $game = $g->mutate(['board' => $board, 'piece' => $i, 'backToBack' => true]);

        $startPoints = $game->score->points;
        [$after] = $game->update($this->key(' '));

        $pointsEarned = $after->score->points - $startPoints;
        $this->assertSame(1846, $pointsEarned,
            '36 drop + 1200 base + 600 back-to-back + 10 combo (level 0)');
        $this->assertSame(4, $after->score->lines, 'Should have cleared 4 lines');
    }

    public function testBackToBackSurvivesAQuietLock(): void
    {
        // Tetris Guideline: only line clears speak to the back-to-back chain.
        // A placement that clears nothing must leave an armed chain alone —
        // the pre-fix code reset it on every lock, silently discarding the
        // bonus the player had earned.
        $g = $this->deterministicGame();
        $game = $g->mutate(['backToBack' => true, 'piece' => new Piece(Tetromino::O, 0, 4, 0)]);

        [$after] = $game->update($this->key(' ')); // lands on an empty board: zero lines cleared

        self::assertSame(0, $after->score->lines, 'fixture premise: nothing was cleared');
        self::assertTrue($after->backToBack, 'a quiet lock must preserve an armed back-to-back chain');
    }

    public function testBackToBackBreaksOnNonDifficultClear(): void
    {
        // The other side of the guideline: a single plain (non-Tetris,
        // non-T-Spin) line clear DOES break an armed chain.
        $g = $this->deterministicGame();

        $rows = $g->board->rows();
        for ($col = 0; $col < Board::COLS; $col++) {
            if ($col === 1 || $col === 2) {
                continue; // the gap an O piece at x=0 fills (O occupies x+1, x+2)
            }
            $rows[Board::ROWS - 1][$col] = Tetromino::I;
        }
        $game = $g->mutate([
            'board' => new Board($rows),
            'piece' => new Piece(Tetromino::O, 0, 0, 0),
            'backToBack' => true,
        ]);

        [$after] = $game->update($this->key(' '));

        self::assertSame(1, $after->score->lines, 'fixture premise: exactly one line cleared');
        self::assertFalse($after->backToBack, 'a plain single clear must break back-to-back');
    }

    // ------------------------------------------------------------------
    // T-Spin semantics — last successful input was a rotation (findings 3/4)
    // ------------------------------------------------------------------

    public function testRotationFlagTracksSuccessfulInputs(): void
    {
        $g = $this->deterministicGame();
        $this->assertFalse($g->lastActionWasRotation, 'spawn starts with no rotation credit');
        [$afterUp] = $g->update($this->key('up'));
        $this->assertTrue($afterUp->lastActionWasRotation, 'a successful rotate arms the spin credit');
        [$afterMove] = $afterUp->update($this->key('left'));
        $this->assertFalse($afterMove->lastActionWasRotation, 'a later successful move disarms it');
    }

    public function testHumanKickOutSettlesAsMiniSpin(): void
    {
        // MAJ(3): rotation → settle → lock through the REAL key path. The
        // piece rotates at (5,12), gravity (not an input) settles it into the
        // slot at (5,15) rotation 1 with three center-diagonal corners
        // filled — but only one of them is a front corner: the kick-out
        // shape candy-tetris-022 demotes from full (450) to Mini. The flag
        // riding the gravity settle still earns the spin bonus (that was the
        // MAJ(3) bug), and the nub-pair gate keeps it honest: 40 line base
        // + 100 mini award + 10 first-clear combo, level 0, no B2B arm.
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($this->tspinSlotGrid()),
            'piece' => new Piece(Tetromino::T, 0, 5, 12),
            'score' => new Score(),
        ]);
        [$spun, $cmd] = $g->update($this->key('up'));
        $this->assertSame(1, $spun->piece->rotation);
        $this->assertTrue($spun->lastActionWasRotation);
        $this->assertNull($cmd, 'airborne rotation keeps the pending gravity tick');

        $startPoints = $spun->score->points;
        $state = $spun;
        for ($i = 0; $i < 30; $i++) {
            [$state, $cmd] = $state->update($this->gravity());
            if ($state->score->points !== $startPoints) {
                break;
            }
        }
        $this->assertSame(150, $state->score->points - $startPoints, 'a human kick-out settles as a Mini: 40+100+combo at level 0');
        $this->assertSame(1, $state->score->lines, 'the slot carve makes it a real spin single');
        $this->assertSame('T-SPIN MINI', $state->lastAward, 'the one-front pocket names itself a Mini');
        $this->assertFalse($state->backToBack, 'a mini that clears one line never arms back-to-back');
    }

    public function testHumanFullTSpinArmsBackToBackViaRealInputs(): void
    {
        // The full-award sibling of the kick-out pin, driven through the
        // real key path: rot 0 falls to (3,13), rotates right-facing in
        // the corridor, settles to box (3,15), rotates once more (nub
        // down) and locks there — three filled corners around the center
        // (4,16) with BOTH nub-side corners (BL, BR) painted, so the
        // nub-pair gate pays the full award. 40 + 400 + 10, level 0.
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($this->tspinNubCorridorGrid()),
            'piece' => new Piece(Tetromino::T, 0, 3, 12),
            'score' => new Score(),
        ]);
        [$state] = $g->update($this->gravity());
        $this->assertSame(13, $state->piece->y, 'rot 0 settles on the painted row-15 shelf');

        [$state] = $state->update($this->key('up'));
        $this->assertSame(1, $state->piece->rotation, 'the corridor takes the first rotation');
        for ($i = 0; $i < 30; $i++) {
            [$state] = $state->update($this->gravity());
            if ($state->piece !== null && $state->piece->y >= 15) {
                break;
            }
        }
        $this->assertSame(15, $state->piece->y, 'the right-facing piece rests with its nub in the row-17 hole');

        [$state] = $state->update($this->key('up'));
        $this->assertSame(2, $state->piece->rotation, 'the grounded rotation seats the nub-down spin');
        $this->assertTrue($state->lastActionWasRotation);

        $startPoints = $state->score->points;
        for ($i = 0; $i < 30; $i++) {
            [$state] = $state->update($this->gravity());
            if ($state->score->points !== $startPoints) {
                break;
            }
        }
        $this->assertSame(450, $state->score->points - $startPoints, 'a nub-pair-complete spin pays 40+400+combo at level 0');
        $this->assertSame('T-SPIN', $state->lastAward, 'the full pocket names itself T-SPIN');
        $this->assertTrue($state->backToBack, 'a full T-Spin that CLEARED arms back-to-back');
    }

    public function testMoveAfterRotationIsNotATSpin(): void
    {
        // Same slot, but the LAST successful input before settling is a move.
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($this->tspinSlotGrid()),
            'piece' => new Piece(Tetromino::T, 0, 5, 10),
            'score' => new Score(),
        ]);
        [$spun] = $g->update($this->key('up'));
        [$moved] = $spun->update($this->key('left'));
        $this->assertFalse($moved->lastActionWasRotation);

        $startPoints = $moved->score->points;
        $state = $moved;
        for ($i = 0; $i < 40; $i++) {
            [$state, $cmd] = $state->update($this->gravity());
            if ($state->score->points !== $startPoints) {
                break;
            }
        }
        $this->assertSame(0, $state->score->points - $startPoints, 'move-then-lock never earns T-Spin credit');
    }

    public function testAiRotateOnlyNeverTSpins(): void
    {
        // MAJ(4): the old delta-compare detector credited the AI's
        // un-synced rotation on an empty floor/wall corner as +400. The flag
        // is cleared before every AI lock, so the phantom is dead.
        // Review follow-up (round r90): the original shape armed nothing —
        // on a fresh game the flag is already false, so deleting the
        // applyAiMove clear went undetected. Same real-key arm as the human
        // pin (rotate at (5,12) succeeds and sets the flag), then the AI
        // lock must disarm it: without the clear this earns the +400.
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($this->tspinSlotGrid()),
            'piece' => new Piece(Tetromino::T, 0, 5, 12),
            'score' => new Score(),
        ]);
        [$armed] = $g->update($this->key('up'));
        $this->assertTrue($armed->lastActionWasRotation, 'real rotation arms the flag');

        $after = $armed->applyAiMove(0, 0);
        $this->assertFalse($after->lastActionWasRotation, 'applyAiMove clears the flag');
        // The AI drop threads the 6/7 shaft and lands the T as a PLAIN single
        // (row 16 completes): 40 line base + 10 first-clear combo = 50, and
        // crucially NOT the 400 spin bonus — applyAiMove performs no rotating
        // last action, so an AI lock can never be scored as spinning. Pre-fix
        // the bbox-corner read (5,14)/(8,14)/(5,18)/(8,18) filled three of the
        // four on this very board, so the same drop would have paid 450.
        $this->assertSame(
            50,
            $after->score->points - $armed->score->points,
            'AI placement pays only the line base, never the T-Spin bonus',
        );
    }

    public function testB2BTSpinRidesTheMultiplier(): void
    {
        // MED(7) implemented: README advertises B2B × T-Spin = base × 1.5.
        // At level 0 in the nub-pair-complete pocket (candy-tetris-022:
        // the kick-out slot would only be a Mini and a Mini never rides
        // the chain): 600 spin award (400 × 1.5) + 40 line base + 20
        // line-clear B2B extra (40 × 0.5) + 10 first-clear combo = 670.
        // The old shape never cleared a line and leaned on the farm gate
        // this commit closes; a real full TSS rides the same multiplier.
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($this->tspinFullSlotGrid()),
            'piece' => new Piece(Tetromino::T, 1, 5, 15), // pre-spun, grounded in the pocket
            'backToBack' => true,
            'lastActionWasRotation' => true,
            'score' => new Score(),
        ]);
        [$locked] = $g->update($this->gravity());
        $this->assertSame(670, $locked->score->points - $g->score->points,
            'back-to-back T-Spin Single = 600 award + 40 base + 20 b2b extra + 10 combo');
    }

    public function testBoundingBoxCornerJunkPaysNothing(): void
    {
        // C-1 farm guard: under the retired bbox-expansion rule these four
        // far blocks read as all-corners-filled and paid +400 (and armed
        // back-to-back) on a quiet lock. Under the guideline center-diagonal
        // rule the T at (5,14) rot1 sees ZERO corners around its (6,15)
        // center — nothing is earned. This test is red on the old detector.
        $rows = $this->emptyGrid();
        $rows[13][5] = Tetromino::I;
        $rows[13][8] = Tetromino::I;
        $rows[17][5] = Tetromino::I;
        $rows[17][6] = Tetromino::I;
        $rows[17][8] = Tetromino::I;
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($rows),
            'piece' => new Piece(Tetromino::T, 1, 5, 14),
            'lastActionWasRotation' => true,
            'score' => new Score(),
        ]);
        [$locked] = $g->update($this->gravity());
        $this->assertSame(0, $locked->score->points - $g->score->points,
            'rotation into uncredited junk earns no T-Spin award');
        $this->assertFalse($locked->backToBack, 'a non-spin cannot arm back-to-back');
    }

    public function testTSpinBonusWithoutAClearNeverArmsBackToBack(): void
    {
        // The guideline pays the nub-pair rotation bonus even on a quiet
        // lock, so the award survives; but ONLY a difficult CLEAR arms (or
        // keeps alive) a back-to-back chain. Under the pre-fix Game gate
        // this lock paid 400 AND armed b2b — the farming exploit this
        // commit closes. The pocket is the full nub-pair shape: a kick-out
        // would only earn its 100 here and prove nothing about arming.
        $rows = $this->tspinFullSlotGrid();
        $rows[16][0] = null; // escape cell outside the T's reach: row 16 can never complete
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($rows),
            'piece' => new Piece(Tetromino::T, 1, 5, 15),
            'lastActionWasRotation' => true,
            'score' => new Score(),
        ]);
        [$locked] = $g->update($this->gravity());
        $this->assertSame(400, $locked->score->points - $g->score->points,
            'the quiet nub-pair spin still earns its 400 award');
        $this->assertSame(0, $locked->score->lines, 'nothing cleared');
        $this->assertFalse($locked->backToBack, 'a clear-less spin never arms the chain');
    }

    public function testViewReturnsRendererOutput(): void
    {
        $g = Game::start();
        $view = $g->view();
        $this->assertIsString($view);
        $this->assertNotEmpty($view);
    }

    public function testGameSubscriptionsReturnsNull(): void
    {
        $g = Game::start();
        $this->assertNull($g->subscriptions());
    }

    public function testAddGarbageRowsWithZeroIsNoop(): void
    {
        $g = Game::start();
        $originalRows = $g->board->rows();
        $result = $g->addGarbageRows(0);
        $this->assertSame($originalRows, $result->board->rows());
    }

    public function testAddGarbageRowsNegativeIsNoop(): void
    {
        $g = Game::start();
        $originalRows = $g->board->rows();
        $result = $g->addGarbageRows(-5);
        $this->assertSame($originalRows, $result->board->rows());
    }

    public function testStaleGravityTickFromADeadChainGoesInert(): void
    {
        $game = $this->deterministicGame();

        // A tick armed under a different chain generation (e.g. the timer
        // still in flight when hard-drop topped out, before a restart
        // re-tagged the chain) must not consume or step the live board.
        [$after] = $game->update(new GravityMsg(7));

        $this->assertSame(
            $game->piece->y,
            $after->piece->y,
            'a stale-generation tick must not step gravity',
        );
        $this->assertTrue(
            $after->gravityPending,
            'a stale tick must not consume the live chain pending slot',
        );
    }

    public function testLockResetsCapClosesFreshWindowsOnGroundedGravity(): void
    {
        $game = Game::startWithLockDelay(new Bag(static fn(int $_m): int => 0));

        // Grounded piece, cap exhausted, no window open: the stated rule is
        // it locks, not that it receives another fresh window.
        $game = $game->mutate([
            'piece' => new Piece(Tetromino::T, 0, 3, 22), // resting on the floor (rows 22-23)
            'lockResets' => Game::LOCK_DELAY_RESET_CAP,
            'lockWindowGeneration' => null,
            'lockGeneration' => 5,
        ]);

        [$after] = $game->update($this->gravity());

        $this->assertSame(
            Board::HIDDEN_ROWS,
            $after->piece->y,
            'cap-exhausted grounded piece must lock and respawn at the visible top (candy-tetris-093), not open a fresh window',
        );
    }

    public function testLockResetsCapClosesFreshWindowsOnGroundedKeyMove(): void
    {
        $game = Game::startWithLockDelay(new Bag(static fn(int $_m): int => 0));
        $game = $game->mutate([
            'piece' => new Piece(Tetromino::T, 0, 4, 22), // grounded, one slot to shuffle left
            'lockResets' => Game::LOCK_DELAY_RESET_CAP,
            'lockWindowGeneration' => null,
            'lockGeneration' => 5,
        ]);

        [$after] = $game->update($this->key('left'));

        $this->assertSame(
            Board::HIDDEN_ROWS,
            $after->piece->y,
            'a successful grounded move past the cap must lock at the visible top (candy-tetris-093), not reopen the window',
        );
    }

    public function testAiRotationThatCannotFitNeverTeleportsThePiece(): void
    {
        // T rot0 at (0,10) fits (cells (1,10),(0,11),(1,11),(2,11)); its CW
        // turn additionally needs (1,12) — block exactly that cell. Pre-fix
        // applyAiMove rotated blindly, dropPiece could not move an already
        // overlapping piece, and lockAndSpawn PLACED the illegal shape,
        // silently overwriting the blocker. Post-fix the rotation is skipped
        // and the naive rot0 bar locks legally.
        $rows = $this->emptyGrid();
        $rows[12][1] = Tetromino::I; // blocks only the rot-1 exclusive cell
        $board = new Board($rows);

        $game = $this->deterministicGame()->mutate([
            'board' => $board,
            'piece' => new Piece(Tetromino::T, 0, 0, 10),
        ]);

        $after = $game->applyAiMove(0, 1);

        $this->assertSame(
            Tetromino::I,
            $after->board->cellAt(1, 12),
            'an illegal AI rotation must never overwrite locked cells',
        );
    }

    public function testInFlightTickFromBeforeARestartGoesInertOnTheFreshBoard(): void
    {
        // Hard-drop top-out returns the over state with no arm while the
        // gravity slot stays booked by a timer still in flight; 'r' hands a
        // fresh board over with that tick already flying. The restart bumps
        // the chain identity: the old-generation tick goes inert and the
        // fresh chain answers only its own generation.
        $game = $this->deterministicGame()->mutate(['over' => true]);

        [$fresh] = $game->update($this->key('r'));
        $this->assertFalse($fresh->over, 'r restarts from the over state');

        [$stale] = $fresh->update(new GravityMsg(0)); // tick armed pre-restart
        $this->assertSame(
            Board::HIDDEN_ROWS,
            $stale->piece->y,
            'the stale tick must not step the fresh board',
        );
        $this->assertTrue($stale->gravityPending, 'nor consume the fresh slot');

        [$stepped] = $fresh->update(new GravityMsg(1)); // the restart's own arm
        $this->assertSame(Board::HIDDEN_ROWS + 1, $stepped->piece->y, 'the fresh chain steps normally');
    }

    /**
     * candy-tetris-065: gravity got the epoch defense, the lock chain
     * did not — a restart used to mint a fresh `lockGeneration` space
     * while a superseded window's LockDelayMsg could still be in flight,
     * letting the fresh board's first window arm under a tag the dead
     * board's running tick already owned. The counter now carries across
     * restart: monotonic, never reset.
     */
    public function testRestartCarriesTheLockGenerationSpaceMonotonically(): void
    {
        $game = Game::startWithLockDelay(new Bag(static fn(int $_max): int => 0), 500);

        // Drive the dead board to its first grounded window: generation 1.
        $steps = 0;
        while ($game->lockWindowGeneration === null && $steps++ < 60) {
            [$game, ] = $game->update(new GravityMsg($game->gravityChain));
        }
        $this->assertSame(1, $game->lockWindowGeneration, 'the dead board spent generation 1');

        [$fresh] = $game->mutate(['over' => true])->update($this->key('r'));
        $this->assertSame(1, $fresh->lockGeneration, 'the restart carries the counter instead of re-minting the space');

        // Drive the fresh board to its own first window — it must arm
        // ABOVE the carried space, not inside it.
        $steps = 0;
        while ($fresh->lockWindowGeneration === null && $steps++ < 60) {
            [$fresh, ] = $fresh->update(new GravityMsg($fresh->gravityChain));
        }
        $this->assertSame(2, $fresh->lockWindowGeneration, 'the fresh board arms past the carried generation space');

        [$after, $cmd] = $fresh->update(new LockDelayMsg(1)); // the dead board's in-flight tick
        $this->assertNull($cmd, 'a stale lock tick may never close a live window');
        $this->assertSame(2, $after->lockWindowGeneration, 'the live window stays the only armed generation');
    }

    // ------------------------------------------------------------------
    // Bonus-name ladder + level-scaled arithmetic (findings 010/046)
    // ------------------------------------------------------------------

    /**
     * The bottom $height rows filled solid, optionally with one open
     * column (the shaft a vertical I threads). With $openCol null the
     * rows arrive already complete — the flat I resting on top of a full
     * wall is how the shipped 1846 B2B pin earns its Tetris, and the
     * resting piece guarantees leftovers, so it can never read PC.
     *
     * @return array<int, array<int, ?Tetromino>>
     */
    private function filledBottomRows(int $height, ?int $openCol = null): array
    {
        $rows = $this->emptyGrid();
        for ($row = Board::ROWS - $height; $row < Board::ROWS; $row++) {
            for ($col = 0; $col < Board::COLS; $col++) {
                if ($col === $openCol) {
                    continue;
                }
                $rows[$row][$col] = Tetromino::I;
            }
        }
        return $rows;
    }

    /**
     * Rows 22-23 filled except the two-cell well at columns 1-2 — the O
     * piece's perfect-clear shaft (both rows empty out completely below).
     *
     * @return array<int, array<int, ?Tetromino>>
     */
    private function wellGrid(): array
    {
        $rows = $this->emptyGrid();
        for ($col = 0; $col < Board::COLS; $col++) {
            if ($col === 1 || $col === 2) {
                continue;
            }
            $rows[22][$col] = Tetromino::I;
            $rows[23][$col] = Tetromino::I;
        }
        return $rows;
    }

    /**
     * Floor notch sized for the rotation-2 (nub-down) T at x = $gap:
     * row 22 open at $gap..$gap+2 (the flat row) and row 23 open only at
     * $gap+1 (the nub). The flanking row-23 cells are exactly the front
     * corners BL/BR of the T's center, and row 21 stays clear, so the
     * guideline read is a 2-corner FRONT touch — a Mini whose cleared
     * line count alone decides Mini vs promoted full spin.
     *
     * @return array<int, array<int, ?Tetromino>>
     */
    private function notchGrid(int $gap): array
    {
        $rows = $this->emptyGrid();
        for ($col = 0; $col < Board::COLS; $col++) {
            $rows[22][$col] = Tetromino::I;
            $rows[23][$col] = Tetromino::I;
        }
        $rows[22][$gap] = null;
        $rows[22][$gap + 1] = null;
        $rows[22][$gap + 2] = null;
        $rows[23][$gap + 1] = null;
        return $rows;
    }

    public function testQuietTetrisOnAFourthRowEarnsTheTetrisBadge(): void
    {
        // Ladder state 1 (finding 010): a 4-line clear with spin inputs off
        // must name itself plain TETRIS — the base rung every compound arm
        // of the Game match() is ordered against. Resting flat I on a
        // complete wall: leftovers in row 19 keep it out of PC territory.
        $game = $this->deterministicGame()->mutate([
            'board' => new Board($this->filledBottomRows(4)),
            'piece' => new Piece(Tetromino::I, 0, 0, 18), // row-19 span, grounded
            'lastActionWasRotation' => false,
        ]);
        [$locked] = $game->update($this->gravity());

        $this->assertSame(1210, $locked->score->points - $game->score->points,
            '1200 base + 10 combo, level 0, no spin credit');
        $this->assertSame('TETRIS', $locked->lastAward, 'a quiet 4-line clear is a TETRIS');
        $this->assertTrue($locked->backToBack, 'a Tetris arms back-to-back');
    }

    public function testTetrisThatEmptiesTheBoardEarnsTetrisPlusPC(): void
    {
        // Ladder state 2 (finding 010): the vertical I threads the shaft
        // and the LAST cells leave with all four rows — the compound name
        // TETRIS+PC, a README headline no test produced before this (a
        // rename or match-order swap would have shipped red in the docs
        // and green in CI).
        $game = $this->deterministicGame()->mutate([
            'board' => new Board($this->filledBottomRows(4, 1)),
            'piece' => new Piece(Tetromino::I, 3, 0, 20), // column 1, rows 20-23, grounded
            'lastActionWasRotation' => false,
        ]);
        [$locked] = $game->update($this->gravity());

        $this->assertSame(6210, $locked->score->points - $game->score->points,
            '1200 base + 5000 PC + 10 combo, level 0');
        $this->assertSame('TETRIS+PC', $locked->lastAward, 'a Tetris that empties the board compounds to TETRIS+PC');
    }

    public function testQuietDropIntoTheWellIsAPerfectClear(): void
    {
        // Ladder state 3 (finding 010): the same emptying finish played
        // with a plain drop — under the Tetris and spin rungs the match()
        // must name the bare clear PERFECT CLEAR.
        $game = $this->deterministicGame()->mutate([
            'board' => new Board($this->wellGrid()),
            'piece' => new Piece(Tetromino::O, 0, 0, 22), // covers cells (1-2, 22-23)
            'lastActionWasRotation' => false,
        ]);
        [$locked] = $game->update($this->gravity());

        $this->assertSame(2, $locked->score->lines - $game->score->lines, 'fixture premise: two lines went');
        $this->assertSame(5110, $locked->score->points - $game->score->points,
            '100 base + 5000 PC + 10 combo, level 0');
        $this->assertSame('PERFECT CLEAR', $locked->lastAward, 'a non-compound clear of the whole board is a PERFECT CLEAR');
    }

    public function testTwoCornerFrontMiniPromotesToFullTSpinAndCompoundsWithPC(): void
    {
        // Ladder state 4 (finding 010, promotion law): the notch credits
        // only the BL/BR front corners — a Mini by the 2-corner rule — but
        // it clears TWO lines, so the promotion gate fires: badge T-SPIN
        // (never T-SPIN MINI), award 400 (never 100), the empty board
        // compounds it to the rarest name T-SPIN+PC, and only the promoted
        // full spin — not the raw mini — may arm back-to-back.
        $game = $this->deterministicGame()->mutate([
            'board' => new Board($this->notchGrid(5)),
            'piece' => new Piece(Tetromino::T, 2, 5, 21), // flat row 22, nub (6,23)
            'lastActionWasRotation' => true,
        ]);
        [$locked] = $game->update($this->gravity());

        $this->assertSame(5510, $locked->score->points - $game->score->points,
            '100 base + 400 PROMOTED award + 5000 PC + 10 combo, level 0 (an un-promoted mini would pay 100)');
        $this->assertSame('T-SPIN+PC', $locked->lastAward, 'the promoted spin compounds with the perfect clear');
        $this->assertTrue($locked->backToBack, 'a promoted spin that cleared arms the chain');
    }

    public function testTwoCornerFrontMiniClearingOneLineStaysAMini(): void
    {
        // The promotion gate's other side: open one more cell in the flat
        // row (column $gap-1) and the spin clears a single line instead of
        // two — count < 2 keeps the Mini small: badge T-SPIN MINI, award
        // 100, and a mini never arms back-to-back.
        $rows = $this->notchGrid(5);
        $rows[22][4] = null;
        $game = $this->deterministicGame()->mutate([
            'board' => new Board($rows),
            'piece' => new Piece(Tetromino::T, 2, 5, 21),
            'lastActionWasRotation' => true,
        ]);
        [$locked] = $game->update($this->gravity());

        $this->assertSame(150, $locked->score->points - $game->score->points,
            '40 base + 100 MINI award + 10 combo, level 0 (a promoted full spin would pay 450 here)');
        $this->assertSame('T-SPIN MINI', $locked->lastAward, 'a one-line front mini keeps its modest name');
        $this->assertFalse($locked->backToBack, 'a mini never arms back-to-back');
    }

    public function testBonusLegsScaleWithOldLevelPlusOne(): void
    {
        // Finding 046: every exact arithmetic pin in this file sat at level
        // 0 — multiplier 1 — so the shipped old-level+1 law (Game.php pays
        // with the level AT WHICH THE CLEAR HAPPENED, not the post-clear
        // level the score object re-levels to) was one intdiv() slip away
        // from silently becoming new-level+1. Every leg runs at
        // lines=29/level=2 where the clear re-levels the score to 3: a
        // new-level law would pay x4 on the base and x4 on the PC bonus
        // for different totals than the pinned ones below.
        $levelled = new Score(0, 29, 2);

        $comboGrid = $this->emptyGrid();
        for ($col = 4; $col < Board::COLS; $col++) {
            $comboGrid[23][$col] = Tetromino::I;
        }
        $comboGrid[22][0] = Tetromino::I; // leftover so the single clear is no PC

        $legs = [
            'back-to-back extra' => [
                'board' => new Board($this->filledBottomRows(4)),
                'piece' => new Piece(Tetromino::I, 0, 0, 18),
                'backToBack' => true,
                'combo' => 0,
                'expected' => 5430, // 3600 base + 1800 extra + 30 combo
            ],
            'combo chain' => [
                'board' => new Board($comboGrid),
                'piece' => new Piece(Tetromino::I, 0, 0, 22), // row-23 span, grounded
                'backToBack' => false,
                'combo' => 5,
                'expected' => 300, // 120 base + 6x10x3 combo
            ],
            'perfect clear' => [
                'board' => new Board($this->wellGrid()),
                'piece' => new Piece(Tetromino::O, 0, 0, 22),
                'backToBack' => false,
                'combo' => 0,
                'expected' => 15330, // 300 base + 15000 PC + 30 combo
            ],
        ];
        foreach ($legs as $name => $leg) {
            $game = $this->deterministicGame()->mutate([
                'board' => $leg['board'],
                'piece' => $leg['piece'],
                'score' => $levelled,
                'backToBack' => $leg['backToBack'],
                'combo' => $leg['combo'],
                'lastActionWasRotation' => false,
            ]);
            [$locked] = $game->update($this->gravity());
            $this->assertSame($leg['expected'], $locked->score->points - $game->score->points,
                "the $name leg rides the level at which the clear happened (x3), not the re-levelled x4");
        }
    }

    public function testHumanTSpinAwardScalesWithOldLevelPlusOne(): void
    {
        // The spin-award leg of the same law on a FULL nub-pair pocket
        // (candy-tetris-022 shape, seated the way the B2B pin seats it):
        // the level-0 form pays 40 + 400 + 10 = 450, so at lines=29/
        // level=2 the lock must pay (40 + 400 + 10) x 3 = 1350. The first
        // gravity tick after the rotation locks the grounded piece, so
        // the total is a closed form.
        $g = $this->deterministicGame()->mutate([
            'board' => new Board($this->tspinFullSlotGrid()),
            'piece' => new Piece(Tetromino::T, 1, 5, 15),
            'lastActionWasRotation' => true,
            'score' => new Score(0, 29, 2),
        ]);
        $startPoints = $g->score->points;
        [$state] = $g->update($this->gravity());
        $this->assertSame(1350, $state->score->points - $startPoints,
            '40 base + 400 award + 10 combo, every leg x(old level + 1) = x3');
        $this->assertSame('T-SPIN', $state->lastAward, 'the nub-pair spin names itself T-SPIN at level 2 too');
    }

    // ------------------------------------------------------------------
    // candy-tetris-023 — absolute-deadline gravity scheduling
    // ------------------------------------------------------------------

    /** Level-0 gravity interval in seconds (48 frames x 16,667 µs). */
    private const GRAVITY_INTERVAL_S = 0.800016;

    /** Monotonic microseconds, same clock the model chains against. */
    private function nowUs(): float
    {
        return hrtime(true) / 1_000.0;
    }

    /**
     * Deliver one gravity tick stamped with $deadlineUs and unwrap the
     * re-arm Cmd into the TickRequest the loop would see.
     */
    private function arm(Game $game, ?float $deadlineUs): TickRequest
    {
        [, $cmd] = $game->update(new GravityMsg($game->gravityChain, $deadlineUs));
        $this->assertInstanceOf(\Closure::class, $cmd, 'the tick must re-arm the chain');
        $req = $cmd();
        $this->assertInstanceOf(TickRequest::class, $req);
        return $req;
    }

    public function testFreshArmsStampAFutureDeadlineOneIntervalAway(): void
    {
        $game = $this->deterministicGame();
        $init = $game->init();
        $this->assertInstanceOf(\Closure::class, $init);
        $req = $init();
        $this->assertInstanceOf(TickRequest::class, $req);
        $this->assertEqualsWithDelta(self::GRAVITY_INTERVAL_S, $req->seconds, 0.02);

        $msg = ($req->produce)();
        $this->assertInstanceOf(GravityMsg::class, $msg);
        $this->assertIsFloat($msg->deadlineUs, 'every arm stamps the deadline it waits for');
        $this->assertGreaterThan($this->nowUs(), $msg->deadlineUs, 'the deadline is in the future');
        $this->assertEqualsWithDelta($this->nowUs() + 800_016.0, $msg->deadlineUs, 20_000.0, 'one interval out');
    }

    public function testInjectedFrameCostShortensTheWaitButNeverMovesTheCadence(): void
    {
        // candy-tetris-023: the law in one test. A simulated slow render
        // — $late µs of update+cost already burned between the tick
        // firing and this re-arm — subtracts from the WAIT, never from
        // the CADENCE: the next deadline sits exactly one interval after
        // the one just delivered. Fall speed is game state, not machine
        // throughput.
        $intervalUs = 800_016.0;
        foreach ([0.0, 0.3 * $intervalUs, 0.5 * $intervalUs] as $late) {
            $now = $this->nowUs();
            $game = $this->deterministicGame();
            // The tick fired at its deadline $late microseconds ago.
            $req = $this->arm($game, $now - $late);
            $msg = ($req->produce)();
            $this->assertInstanceOf(GravityMsg::class, $msg);
            $this->assertSame(
                $now - $late + $intervalUs,
                $msg->deadlineUs,
                'the next deadline is prev+interval exactly — frame cost never shifts the cadence',
            );
            $this->assertEqualsWithDelta(
                self::GRAVITY_INTERVAL_S - $late / 1_000_000,
                $req->seconds,
                0.02,
                "the burned {$late} µs are absorbed out of the wait",
            );
        }
    }

    public function testAnOverdueArmDropsTheStaleTickInsteadOfBurstingCatchUp(): void
    {
        // A whole interval (and more) gone by the time the handler arms:
        // the overdue slot is skipped outright — the wait rebases to a
        // fresh full interval, never 0 and never a fast-forward cascade.
        $game = $this->deterministicGame();
        $req = $this->arm($game, $this->nowUs() - 2_000_000.0);
        $this->assertEqualsWithDelta(
            self::GRAVITY_INTERVAL_S,
            $req->seconds,
            0.02,
            'a stale deadline rebases to a full fresh interval — no burst, no instant re-fire',
        );
        $msg = ($req->produce)();
        $this->assertInstanceOf(GravityMsg::class, $msg);
        $this->assertGreaterThan($this->nowUs(), $msg->deadlineUs, 'the rebased deadline is in the future');
    }

    public function testASpawnAfterGravityLockStartsItsChainOnAFreshBaseline(): void
    {
        // The lock ends the piece's virtual chain: the spawned piece was
        // born NOW, so its first descent waits a FULL interval even
        // though the tick that locked it arrived 0.5 intervals late.
        $intervalUs = 800_016.0;
        $game = $this->deterministicGame()->mutate(['piece' => new Piece(Tetromino::O, 0, 3, 22)]); // grounded
        $req = $this->arm($game, $this->nowUs() - 0.5 * $intervalUs);
        $this->assertEqualsWithDelta(
            self::GRAVITY_INTERVAL_S,
            $req->seconds,
            0.02,
            'spawn resets the baseline — chaining the dead piece here would fire half a frame after the new piece appeared',
        );
    }

    public function testAMovingPieceChainsWhileAPausedHeartbeatRebaselines(): void
    {
        $intervalUs = 800_016.0;
        $game = $this->deterministicGame();
        $stamp = $this->nowUs() - 0.5 * $intervalUs;

        // Airborne descent: the next deadline chains off the stamp, so
        // the absorbed lateness shows up as a shortened wait.
        $moving = $this->arm($game, $stamp);
        $msg = ($moving->produce)();
        $this->assertInstanceOf(GravityMsg::class, $msg);
        $this->assertSame($stamp + $intervalUs, $msg->deadlineUs, 'descent chains the virtual deadline exactly');
        $this->assertEqualsWithDelta(0.5 * self::GRAVITY_INTERVAL_S, $moving->seconds, 0.03, 'the burned half-interval is subtracted from the wait');

        // While paused no piece descends; the heartbeat is a baseline,
        // never a chain — pause must not accrue catch-up debt against
        // resume.
        $paused = $game->mutate(['paused' => true]);
        $beat = $this->arm($paused, $stamp);
        $this->assertEqualsWithDelta(self::GRAVITY_INTERVAL_S, $beat->seconds, 0.03, 'the paused heartbeat waits a full fresh interval');
    }

    // ------------------------------------------------------------------
    // candy-tetris-016: the 'a' flip — the SRS tables' 0↔2 transitions
    // stopped being dead code.
    // ------------------------------------------------------------------

    public function testTheFlipKeyWalksEveryRotationStateThroughTheKickPath(): void
    {
        foreach ([0, 1, 2, 3] as $from) {
            $game = $this->deterministicGame()->mutate([
                'piece' => new Piece(Tetromino::T, $from, 3, 10),
            ]);

            [$flipped] = $game->update($this->key('a'));

            self::assertSame(
                ($from + 2) % 4,
                $flipped->piece->rotation,
                "the flip must land two quarters away from state $from",
            );
            self::assertTrue($flipped->lastActionWasRotation, 'a flip is a rotation for T-Spin purposes');
        }
    }

    public function testTheFlipRefusesWhenTheNaiveHalfTurnDoesNotFit(): void
    {
        // The shipped 180 transitions carry only the naive offset: a flip
        // that does not fit is REFUSED, never smuggled through by a fake
        // kick (the table stays honest until real 180 kicks ship).
        $game = $this->deterministicGame()->mutate([
            'piece' => new Piece(Tetromino::I, 0, 0, 11),
        ]);
        $rot2Row = (function (Piece $p): int {
            foreach ($p->cells() as [, $y]) {
                return $y;
            }
            throw new \LogicException('empty piece');
        })(new Piece(Tetromino::I, 2, 0, 11));

        $rows = $game->board->rows();
        $rows[$rot2Row][1] = Tetromino::O;
        $blocked = $game->mutate(['board' => new Board($rows)]);

        [$same] = $blocked->update($this->key('a'));

        self::assertSame(0, $same->piece->rotation, 'a blocked flip must leave the piece alone');
        self::assertSame($blocked->board->rows(), $same->board->rows());
    }

    public function testTheVersusFlipReachesThePlayerSeatOnly(): void
    {
        $match = VsGame::start();
        [$after] = $match->update(new KeyMsg(KeyType::Char, 'a'));

        self::assertSame(2, $after->player->piece->rotation);
        self::assertSame(0, $after->computer->piece->rotation, 'human keys never steer the computer');
    }
}
