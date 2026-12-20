<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use SugarCraft\Minesweeper\Board;
use SugarCraft\Minesweeper\Cell;
use SugarCraft\Minesweeper\Game;
use SugarCraft\Minesweeper\Renderer;
use PHPUnit\Framework\TestCase;

final class BoardTest extends TestCase
{
    public function testBlankBoardHasNoRevealedOrMineCells(): void
    {
        $b = Board::blank(5, 5, 3);
        $this->assertSame(5, $b->width);
        $this->assertSame(5, $b->height);
        $this->assertFalse($b->minesPlaced);
        foreach ($b->rows() as $row) {
            foreach ($row as $c) {
                $this->assertFalse($c->revealed);
                $this->assertFalse($c->mine);
            }
        }
    }

    public function testInvalidDimensionsThrow(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Board::blank(1, 5, 1);
    }

    public function testInvalidMineCountThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 5×5 grid = 25 cells; minimum 1 unmined cell required → cap at 24.
        Board::blank(5, 5, 25);
    }

    public function testFirstRevealAvoidsMinesNearCursor(): void
    {
        // Deterministic shuffle: use $rand that always returns $max
        // → equivalent to no-shuffle.
        $rand = static fn(int $max): int => $max;
        $b = Board::blank(5, 5, 5)->reveal(2, 2, $rand);
        // Center cell + its 8 neighbors must not be mined.
        for ($dy = -1; $dy <= 1; $dy++) {
            for ($dx = -1; $dx <= 1; $dx++) {
                $cell = $b->cell(2 + $dx, 2 + $dy);
                $this->assertNotNull($cell);
                $this->assertFalse($cell->mine, "expected (2,2)+($dx,$dy) safe");
            }
        }
    }

    public function testFirstRevealOnEmptyAreaFloodsRecursively(): void
    {
        // Board with no mines at all: everything should reveal in one click.
        $rand = static fn(int $max): int => 0;
        // We need at least 1 mine; place it in a corner the flood won't reach
        // before stopping at adjacency cells.
        $b = Board::blank(5, 5, 1)->reveal(2, 2, $rand);
        $revealedCount = 0;
        $unrevealed = 0;
        foreach ($b->rows() as $row) {
            foreach ($row as $c) {
                if ($c->revealed) $revealedCount++;
                else $unrevealed++;
            }
        }
        // The whole board minus the corner mine + adjacency border should reveal.
        $this->assertGreaterThan(15, $revealedCount);
    }

    public function testMarkerCyclesFlagQuestionThenClear(): void
    {
        // msw-28: `f` walks the three states in order; only the FLAG step
        // consumes a slot from the mine-count budget.
        $b = Board::blank(3, 3, 1);
        $b = $b->cycleMarker(1, 1);
        $this->assertTrue($b->cell(1, 1)->flagged);
        $this->assertFalse($b->cell(1, 1)->questioned);
        $this->assertSame(1, $b->flagCount());

        $b = $b->cycleMarker(1, 1);
        $this->assertFalse($b->cell(1, 1)->flagged, 'F hands off to ?');
        $this->assertTrue($b->cell(1, 1)->questioned);
        $this->assertSame(0, $b->flagCount(), 'the question mark is not a flag');

        $b = $b->cycleMarker(1, 1);
        $this->assertFalse($b->cell(1, 1)->questioned);
        $this->assertSame(0, $b->flagCount());
    }

    public function testFlagCountTrackedIncrementally(): void
    {
        $b = Board::blank(5, 5, 3);
        $this->assertSame(0, $b->flagCount());
        // The O(1) counter is exposed as a readonly field — asserting it
        // directly fails if flagCount() reverts to a per-call grid scan.
        $this->assertSame(0, $b->flaggedCount);

        $b = $b->cycleMarker(1, 1)->cycleMarker(2, 2);
        $this->assertSame(2, $b->flagCount());
        $this->assertSame(2, $b->flaggedCount);

        $b = $b->cycleMarker(1, 1);   // unflag
        $this->assertSame(1, $b->flagCount());
        $this->assertSame(1, $b->flaggedCount);
    }

    public function testFlagPlacementCapsAtTheMineCount(): void
    {
        // msw-17/-030 rule fidelity: once the flags equal the mines, another
        // flag is refused with the board identity (Game's changed-guard then
        // treats it as the dud press it is); un-flagging stays free, and the
        // room it opens is immediately usable again.
        $b = Board::blank(3, 3, 2)->cycleMarker(0, 0)->cycleMarker(1, 1);
        $this->assertSame(2, $b->flagCount(), 'sanity: at the cap');

        $capped = $b->cycleMarker(2, 2);
        $this->assertSame($b, $capped, 'placement past the cap must return the same board, untouched');
        $this->assertFalse($capped->cell(2, 2)->flagged, 'no ghost flag on the identity board');

        $freed = $b->cycleMarker(0, 0);
        $this->assertSame(1, $freed->flagCount(), 'un-flagging below the cap stays free');

        $again = $freed->cycleMarker(2, 2);
        $this->assertNotSame($freed, $again, 'the opened room accepts a new flag');
        $this->assertTrue($again->cell(2, 2)->flagged);
    }

    public function testQuestionMarkStepsStayFreeAtTheFlagCap(): void
    {
        // msw-28: the cap guards FLAGS, not the memo walk. At the cap a
        // flagged cell still converts to '?' (freeing its slot on arrival)
        // and a '?' still clears; only the plain→F step stays refused.
        $b = Board::blank(3, 3, 2)->cycleMarker(0, 0)->cycleMarker(1, 1);
        $this->assertSame(2, $b->flagCount(), 'sanity: at the cap');

        $questioned = $b->cycleMarker(0, 0);
        $this->assertNotSame($b, $questioned, 'F→? at the cap is not a dud');
        $this->assertTrue($questioned->cell(0, 0)->questioned);
        $this->assertSame(1, $questioned->flagCount(), 'the ? frees its slot on arrival');

        $room = $questioned->cycleMarker(2, 2);
        $this->assertTrue($room->cell(2, 2)->flagged, 'the freed slot is immediately usable');
        $this->assertSame(2, $room->flagCount(), 'back at the cap');

        $cleared = $room->cycleMarker(0, 0);
        $this->assertNotSame($room, $cleared, '?→plain at the cap is free too');
        $this->assertFalse($cleared->cell(0, 0)->questioned);
        $this->assertSame(2, $cleared->flagCount(), 'clearing a memo never touches the flag census');

        // And the cap still means cap: (0,0) is plain again, count is full.
        $this->assertSame($cleared, $cleared->cycleMarker(0, 0), 'plain→F re-refuses while at the cap');
    }

    public function testRevealClearsTheQuestionMark(): void
    {
        // A '?' is a memo about a HIDDEN cell; opening the cell retires the
        // memo (and the adjacency census never sees a revealed+questioned
        // pair — the loader refuses that state, so only reveal() may create
        // the transition and it must clear the flag).
        $b = Board::blank(3, 3, 1)->cycleMarker(1, 1)->cycleMarker(1, 1);
        $this->assertTrue($b->cell(1, 1)->questioned);
        $open = $b->reveal(1, 1, static fn (int $max): int => 0);
        $this->assertTrue($open->cell(1, 1)->revealed);
        $this->assertFalse($open->cell(1, 1)->questioned, 'the memo expires when the cell opens');
    }

    public function testOverFlaggedBoardReadsSignedRemainder(): void
    {
        // msw-17/-029: a hand-restored board carrying more flags than mines
        // reads the negative truth, never a false zero (interactive play
        // cannot reach this state — the cap above refuses it — so the board
        // is built through the public direct-construction boundary).
        $prior = \SugarCraft\Core\I18n\T::locale();
        \SugarCraft\Core\I18n\T::setLocale('en');
        try {
            $rows = [];
            $flags = 0;
            for ($y = 0; $y < 3; $y++) {
                $row = [];
                for ($x = 0; $x < 3; $x++) {
                    $mine = ($x === 1 && $y === 1) || ($x === 2 && $y === 2);
                    $flagged = !$mine && $flags < 3;
                    if ($flagged) {
                        $flags++;
                    }
                    $row[] = new Cell(mine: $mine, flagged: $flagged);
                }
                $rows[] = $row;
            }
            $over = Board::fromRows(3, 3, 2, $rows, minesPlaced: true, exploded: false, revealedCount: 0, flaggedCount: 3);
            $view = Renderer::render(new Game(board: $over));

            $this->assertStringContainsString('remaining: -1', $view, 'the classic counter goes negative');
            $this->assertStringNotContainsString('remaining: 0', $view, 'no false zero may saturate the over-flag state');
        } finally {
            \SugarCraft\Core\I18n\T::setLocale($prior);
        }
    }

    public function testFlagCountSurvivesSerializeRoundTrip(): void
    {
        $b = Board::blank(5, 5, 3)->cycleMarker(0, 0)->cycleMarker(4, 4);
        $restored = Board::fromLayoutString($b->layoutString());
        $this->assertSame(2, $restored->flagCount());
        $this->assertSame(2, $restored->flaggedCount);
    }

    public function testDenseBoardPlacesAllMinesWithSafeFirstClick(): void
    {
        // 3×3 with 8 mines: the full 3×3 safe zone around a center click would
        // leave zero candidates. The fallback must still place all 8 mines and
        // keep the clicked cell safe — before the fix, array_slice() silently
        // placed zero mines.
        $rand = static fn(int $max): int => 0;
        $b = Board::blank(3, 3, 8)->reveal(1, 1, $rand);

        $mines = 0;
        foreach ($b->rows() as $row) {
            foreach ($row as $c) {
                if ($c->mine) {
                    $mines++;
                }
            }
        }
        $this->assertSame(8, $mines, 'all requested mines must be placed');
        $this->assertFalse($b->cell(1, 1)->mine, 'first-clicked cell must never be a mine');
    }

    public function testFlaggedCellCannotReveal(): void
    {
        $rand = static fn(int $max): int => 0;
        $b = Board::blank(3, 3, 1)->cycleMarker(1, 1)->reveal(1, 1, $rand);
        $this->assertFalse($b->cell(1, 1)->revealed);
    }

    public function testRevealingMineExplodes(): void
    {
        // Force every "random" pick to keep the original ordering, then
        // reveal a corner that we know is in the candidate-list tail.
        $rand = static fn(int $max): int => 0;
        // Click at (0,0): mines placed in cells outside that 3×3.
        $b = Board::blank(3, 4, 1)->reveal(0, 0, $rand);
        $this->assertTrue($b->minesPlaced);
        $this->assertFalse($b->exploded);  // first click is always safe
        // Find the mined cell + reveal it.
        for ($y = 0; $y < $b->height; $y++) {
            for ($x = 0; $x < $b->width; $x++) {
                if ($b->cell($x, $y)->mine) {
                    $b = $b->reveal($x, $y, $rand);
                    break 2;
                }
            }
        }
        $this->assertTrue($b->exploded);
    }

    public function testWinDetection(): void
    {
        $rand = static fn(int $max): int => 0;
        $b = Board::blank(3, 3, 1)->reveal(0, 0, $rand);
        // Find the mine cell, flag it; reveal everything else.
        for ($y = 0; $y < 3; $y++) {
            for ($x = 0; $x < 3; $x++) {
                if (!$b->cell($x, $y)->mine && !$b->cell($x, $y)->revealed) {
                    $b = $b->reveal($x, $y, $rand);
                }
            }
        }
        $this->assertFalse($b->exploded);
        $this->assertTrue($b->isWon());
    }

    public function testChordClickRevealsNeighborsWhenSatisfied(): void
    {
        // Manually set up a 3×3 board where center (1,1) has adjacent=1,
        // one neighbor is flagged, and one neighbor is unrevealed safe.
        $rows = [];
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $row[] = new \SugarCraft\Minesweeper\Cell(false, false, false, 0);
            }
            $rows[] = $row;
        }
        // (1,1) center is revealed with adjacent=1 (satisfied)
        $rows[1][1] = new \SugarCraft\Minesweeper\Cell(false, true, false, 1);
        // (0,1) left neighbor is flagged (counts as the correct mine flag)
        $rows[1][0] = new \SugarCraft\Minesweeper\Cell(false, false, true, 0);
        // (2,1) right neighbor is unrevealed safe cell (should be revealed by chord)
        $rows[1][2] = new \SugarCraft\Minesweeper\Cell(false, false, false, 0);

        $board = Board::fromRows(3, 3, 1, $rows, true, false);

        // Chord on center (1,1) — it has adjacent=1 and exactly 1 neighbor flagged
        // → should reveal (2,1) but not (0,1) since it's already flagged.
        $next = $board->chord(1, 1);

        $this->assertTrue($next->cell(2, 1)->revealed, 'Unflagged neighbor should be revealed');
        $this->assertFalse($next->cell(0, 1)->revealed, 'Flagged neighbor stays unrevealed');
        // Center cell stays revealed (chord only reveals neighbors, not the center)
        $this->assertTrue($next->cell(1, 1)->revealed, 'Center cell stays revealed');
    }

    public function testChordDoesNothingWhenNotSatisfied(): void
    {
        // Board with center revealed number but NOT all adjacent mines flagged.
        $rows = [];
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $row[] = new \SugarCraft\Minesweeper\Cell(false, false, false, 0);
            }
            $rows[] = $row;
        }
        $rows[1][1] = new \SugarCraft\Minesweeper\Cell(false, true, false, 2);
        // Only 1 of 2 adjacent mines is flagged — not satisfied.
        $rows[1][0] = new \SugarCraft\Minesweeper\Cell(false, false, true, 0);

        $board = Board::fromRows(3, 3, 1, $rows, true, false);

        $next = $board->chord(1, 1);

        $this->assertFalse($next->cell(0, 1)->revealed);
        $this->assertFalse($next->cell(2, 1)->revealed);
    }

    public function testChordOnUnrevealedCellNoops(): void
    {
        $b = Board::blank(3, 3, 1);
        $this->assertSame($b, $b->chord(1, 1));
    }

    public function testChordOnZeroAdjacentNoops(): void
    {
        $rows = [];
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $row[] = new \SugarCraft\Minesweeper\Cell(false, false, false, 0);
            }
            $rows[] = $row;
        }
        $rows[1][1] = new \SugarCraft\Minesweeper\Cell(false, true, false, 0);

        $board = Board::fromRows(3, 3, 1, $rows, true, false);

        $this->assertSame($board, $board->chord(1, 1));
    }

    // ─── O(1) win detection via revealedCount ─────────────────────────────────

    public function testRevealedCountIncrementsOnFloodReveal(): void
    {
        $rand = static fn(int $max): int => 0;
        $b = Board::blank(5, 5, 1);
        $this->assertSame(0, $b->revealedCount);
        $b = $b->reveal(2, 2, $rand);
        $this->assertGreaterThan(0, $b->revealedCount);
    }

    public function testIsWonUsesO1RevealedCountCheck(): void
    {
        $rand = static fn(int $max): int => 0;
        $b = Board::blank(3, 3, 1)->reveal(0, 0, $rand);
        // Reveal all non-mine cells.
        for ($y = 0; $y < 3; $y++) {
            for ($x = 0; $x < 3; $x++) {
                if (!$b->cell($x, $y)->mine && !$b->cell($x, $y)->revealed) {
                    $b = $b->reveal($x, $y, $rand);
                }
            }
        }
        $this->assertFalse($b->exploded);
        $this->assertTrue($b->isWon());
        // O(1) check: revealedCount must equal total safe cells.
        $this->assertSame(3 * 3 - 1, $b->revealedCount);
    }

    public function testIsWonFalseBeforeAllCellsRevealed(): void
    {
        $rand = static fn(int $max): int => 0;
        $b = Board::blank(5, 5, 1)->reveal(0, 0, $rand);
        $this->assertFalse($b->isWon());
    }

    public function testChordIncrementsRevealedCount(): void
    {
        $rows = [];
        for ($y = 0; $y < 3; $y++) {
            $row = [];
            for ($x = 0; $x < 3; $x++) {
                $row[] = new \SugarCraft\Minesweeper\Cell(false, false, false, 0);
            }
            $rows[] = $row;
        }
        // Center revealed with adjacent=1, one neighbor flagged.
        $rows[1][1] = new \SugarCraft\Minesweeper\Cell(false, true, false, 1);
        $rows[1][0] = new \SugarCraft\Minesweeper\Cell(false, false, true, 0);

        $board = Board::fromRows(3, 3, 1, $rows, true, false, 1);
        $this->assertSame(1, $board->revealedCount);

        // Chord reveals all 7 unflagged neighbors → 1 + 7 = 8.
        $next = $board->chord(1, 1);
        $this->assertSame(8, $next->revealedCount);
    }

    // ─── Board serialization ─────────────────────────────────────────────────────

    public function testLayoutStringProducesString(): void
    {
        $b = Board::blank(5, 5, 3);
        $s = $b->layoutString();
        $this->assertIsString($s);
        $this->assertNotEmpty($s);
    }

    public function testFromLayoutStringRoundTrips(): void
    {
        $rand = static fn(int $max): int => 0;
        $original = Board::blank(5, 5, 3)->reveal(2, 2, $rand);

        $serialized = $original->layoutString();
        $restored = Board::fromLayoutString($serialized);

        $this->assertSame($original->width, $restored->width);
        $this->assertSame($original->height, $restored->height);
        $this->assertSame($original->mineCount, $restored->mineCount);
        $this->assertSame($original->minesPlaced, $restored->minesPlaced);
        $this->assertSame($original->exploded, $restored->exploded);
        $this->assertSame($original->revealedCount, $restored->revealedCount);

        // Check cells match.
        for ($y = 0; $y < $original->height; $y++) {
            for ($x = 0; $x < $original->width; $x++) {
                $oc = $original->cell($x, $y);
                $rc = $restored->cell($x, $y);
                $this->assertSame($oc->mine, $rc->mine);
                $this->assertSame($oc->revealed, $rc->revealed);
                $this->assertSame($oc->flagged, $rc->flagged);
                $this->assertSame($oc->adjacent, $rc->adjacent);
            }
        }
    }

    public function testFromLayoutStringInvalidPayloadThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Board::fromLayoutString('not valid json');
    }

    public function testFromLayoutStringPartialPayloadThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Board::fromLayoutString('{"w":5}');
    }

    public function testLayoutStringAfterFlagUnaffected(): void
    {
        $b = Board::blank(5, 5, 3)->cycleMarker(1, 1)->cycleMarker(2, 2);
        $s = $b->layoutString();
        $r = Board::fromLayoutString($s);
        $this->assertTrue($r->cell(1, 1)->flagged);
        $this->assertTrue($r->cell(2, 2)->flagged);
    }

    /**
     * Regression test: chord into a zero-adjacent neighbor must cascade
     * through the full empty pocket, not just reveal the single neighbor.
     *
     * Setup — 5×3 board, mines at (0,0) and (0,2):
     *   Row 0: [mine@flagged, adj=2, mine,  adj=0,  adj=0 ]
     *   Row 1: [adj=1,       revealed@adj=1, adj=1, adj=0,  adj=0 ]
     *   Row 2: [adj=0,       adj=1,        adj=0, adj=0,  adj=0 ]
     *
     * (1,1) is revealed with adj=1 and has exactly one flagged neighbor at (0,0).
     * (1,2) is an unrevealed safe cell with adj=0 — neither mine at (0,0) nor (0,2)
     * touches it. When chord(1,1) fires, floodReveal runs on (1,2), sees adj=0, and
     * cascades to its zero-adjacent neighbors including (2,2).
     *
     * This test fails before the flood-fill chord fix and passes after.
     */
    public function testChordCascadesIntoEmptyRegion(): void
    {
        // Build the 5×3 grid by hand with exact adjacent values.
        // Rows[y][x] — y=0 is top row; mines are at (0,0) and (0,2).
        // Cell (0,0): mine (flagged), so adj values of its neighbors are affected.
        // Cell (0,2): mine (unflagged), affects adj values too.
        $rows = [
            // y=0: two mines (one flagged), the rest clear.
            [new \SugarCraft\Minesweeper\Cell(true,  false, true,  0), new \SugarCraft\Minesweeper\Cell(false, false, false, 2), new \SugarCraft\Minesweeper\Cell(true,  false, false, 0), new \SugarCraft\Minesweeper\Cell(false, false, false, 0), new \SugarCraft\Minesweeper\Cell(false, false, false, 0)],
            // y=1: the satisfied revealed number; (1,2) is adj=0 zero-pocket.
            [new \SugarCraft\Minesweeper\Cell(false, false, false, 1), new \SugarCraft\Minesweeper\Cell(false, true,  false, 1), new \SugarCraft\Minesweeper\Cell(false, false, false, 1), new \SugarCraft\Minesweeper\Cell(false, false, false, 0), new \SugarCraft\Minesweeper\Cell(false, false, false, 0)],
            // y=2: the cascading zero-adjacent pocket.
            [new \SugarCraft\Minesweeper\Cell(false, false, false, 0), new \SugarCraft\Minesweeper\Cell(false, false, false, 1), new \SugarCraft\Minesweeper\Cell(false, false, false, 0), new \SugarCraft\Minesweeper\Cell(false, false, false, 0), new \SugarCraft\Minesweeper\Cell(false, false, false, 0)],
        ];

        // minesPlaced=true, exploded=false, revealedCount=1 (only (1,1) revealed).
        $board = Board::fromRows(5, 3, 2, $rows, true, false, 1);

        // Chord at (1,1): adj=1, one flagged neighbor → satisfied.
        $next = $board->chord(1, 1);

        // The immediate unflagged neighbor (1,2) must be revealed.
        $this->assertTrue($next->cell(1, 2)->revealed, 'Immediate neighbor must be revealed by chord');

        // A cell two steps deeper — (2,2) — must also be revealed (proves cascade,
        // not just single-cell reveal).
        $this->assertTrue($next->cell(2, 2)->revealed, 'Cascade must reach deeper empty-pocket cells');

        // revealedCount must grow beyond the pre-chord baseline of 1.
        $this->assertGreaterThan(1, $next->revealedCount, 'Cascade must reveal more than one cell');
    }

    // ─── Serialization hardening (Step 7) ─────────────────────────────────

    public function testFromLayoutStringRejectsShortRow(): void
    {
        // Row 0 has only 2 cells instead of the declared width 3. The cells
        // ride the WIRE shape (positional [mine, revealed, flagged, adjacent]):
        // json_encode'ing Cell objects instead would die on the per-cell shape
        // guard first and never exercise the row-count arm this test names.
        $payload = json_encode([
            'v' => 1, 'w' => 3, 'h' => 2, 'm' => 1,
            'p' => true, 'e' => false, 'r' => 0,
            'c' => [
                [[false, false, false, 0], [false, false, false, 0]],
                [[false, false, false, 0], [false, false, false, 0]],
            ],
        ]);
        $this->expectException(\InvalidArgumentException::class);
        Board::fromLayoutString($payload);
    }

    public function testFromLayoutStringRejectsWrongRowCount(): void
    {
        // Declares h=3 but only provides 2 rows — wire-shape cells, same
        // reason as the short-row refusal above.
        $payload = json_encode([
            'v' => 1, 'w' => 3, 'h' => 3, 'm' => 1,
            'p' => true, 'e' => false, 'r' => 0,
            'c' => [
                [[false, false, false, 0], [false, false, false, 0], [false, false, false, 0]],
                [[false, false, false, 0], [false, false, false, 0], [false, false, false, 0]],
            ],
        ]);
        $this->expectException(\InvalidArgumentException::class);
        Board::fromLayoutString($payload);
    }

    public function testFromLayoutStringRecomputesRevealedCount(): void
    {
        // Serialize a board, then tamper the 'r' field to a wrong value.
        $rand = static fn(int $max): int => 0;
        $original = Board::blank(5, 5, 3)->reveal(2, 2, $rand);
        $this->assertFalse($original->isWon());  // baseline: not won

        $serialized = $original->layoutString();
        $decoded = json_decode($serialized, true);
        // Inflate revealedCount to try to force a false win.
        $decoded['r'] = 999;
        $tampered = json_encode($decoded);

        $restored = Board::fromLayoutString($tampered);

        // The tampered value must be ignored; revealedCount reflects actual cell state.
        $this->assertSame($original->revealedCount, $restored->revealedCount);
        // isWon() must reflect reality, not the tampered counter.
        $this->assertSame($original->isWon(), $restored->isWon());
    }

    // ─── M1: constructor shape guard (fail-fast vs silent un-winnable board) ──

    /** @return list<list<\SugarCraft\Minesweeper\Cell>> */
    private static function grid(int $width, int $height): array
    {
        $rows = [];
        for ($y = 0; $y < $height; $y++) {
            $row = [];
            for ($x = 0; $x < $width; $x++) {
                $row[] = new \SugarCraft\Minesweeper\Cell(false);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public function testConstructorRejectsFewerRowsThanHeight(): void
    {
        // Audit probe: a 5×5-claim over 2×2 data used to be accepted, making
        // the win threshold unreachable (silently un-winnable) and revealing
        // outside the real data a no-op.
        $this->expectException(\InvalidArgumentException::class);
        Board::fromRows(5, 5, 3, self::grid(2, 2));
    }

    public function testConstructorRejectsShortRow(): void
    {
        $rows = self::grid(5, 5);
        $rows[3] = [new \SugarCraft\Minesweeper\Cell(false)];
        $this->expectException(\InvalidArgumentException::class);
        Board::fromRows(5, 5, 3, $rows);
    }

    public function testConstructorRejectsNonCellEntry(): void
    {
        $rows = self::grid(4, 4);
        $rows[2][1] = 'not a cell';
        $this->expectException(\InvalidArgumentException::class);
        Board::fromRows(4, 4, 3, $rows); // intentional wrong-type probe
    }

    public function testConstructorAcceptsExactShape(): void
    {
        $b = Board::fromRows(4, 3, 2, self::grid(4, 3), true, false, 0, 0);
        $this->assertSame(4, $b->width);
        $this->assertSame(3, $b->height);
    }

    // ─── LOW: layout-string version tag enforced on read ────────────────────────

    public function testFromLayoutStringRejectsForeignVersionTag(): void
    {
        $payload = json_decode(Board::blank(5, 5, 3)->layoutString(), true);
        $payload['v'] = 2;
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported board serialization version');
        Board::fromLayoutString(json_encode($payload));
    }

    public function testFromLayoutStringRejectsMissingVersionTag(): void
    {
        $payload = json_decode(Board::blank(5, 5, 3)->layoutString(), true);
        unset($payload['v']);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid board serialization');
        Board::fromLayoutString(json_encode($payload));
    }

    public function testFromLayoutStringStillAcceptsCurrentVersion(): void
    {
        $b = Board::blank(5, 5, 3);
        $r = Board::fromLayoutString($b->layoutString());
        $this->assertSame(5, $r->width);
        $this->assertSame(5, $r->height);
    }

    // ---- msw-34 (findings -066/-067): injected contracts enforced --------

    public function testRandomAnsweringAboveTheIndexIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Mine placement random() must answer an int in [0, 15]; got 16');
        Board::blank(5, 5, 5)->reveal(2, 2, static fn(int $max): int => $max + 1);
    }

    public function testRandomAnsweringNegativeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must answer an int in [0, 15]; got -1');
        Board::blank(5, 5, 5)->reveal(2, 2, static fn(int $max): int => -1);
    }

    public function testRandomAnsweringNonIntIsRefused(): void
    {
        // '0' would sail through a bare range check as a numeric string —
        // the contract names the TYPE, and the door enforces both halves.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must answer an int in [0, 15]; got string');
        Board::blank(5, 5, 5)->reveal(2, 2, static fn(int $max): string => '0');
    }

    public function testOversizedPayloadIsRefusedBeforeTheDecode(): void
    {
        // A well-formed JSON envelope padded past the budget: without the
        // pre-parse door this would be json_decode'd whole and only die at
        // the shape census after it. The exact message proves the ORDER.
        $huge = (string) json_encode(['v' => 1, 'pad' => str_repeat('a', 100 * 1024)], JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(Board::MAX_SERIALIZED_BYTES, strlen($huge), 'sanity: the fixture is over budget');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the byte budget');
        Board::fromLayoutString($huge);
    }

    public function testDensestHonestSaveRoundTripsInsideTheBudget(): void
    {
        // The budget comment re-derives BOTH honest worst cases every run;
        // this is the marker-free transcript's ceiling (msw-34's original
        // shape — every mine the ladder allows planted and hidden).
        $board = Board::blank(50, 50, 2499)->reveal(0, 0, static fn(int $max): int => 0);
        $wire = $board->layoutString();
        $this->assertLessThanOrEqual(Board::MAX_SERIALIZED_BYTES, strlen($wire), 'the honest worst case must fit the budget');
        $this->assertSame($wire, Board::fromLayoutString($wire)->layoutString());
    }

    public function testQuestionMarkRoundTripsOnAConditionalFifthSlot(): void
    {
        // msw-28 wire law: the memo rides a 5th slot ONLY where set, so a
        // board without memos serializes byte-identically to the pre-'?'
        // transcript and the dense flood board keeps its 22% headroom.
        $b = Board::blank(3, 3, 1)->cycleMarker(1, 1)->cycleMarker(1, 1);
        $this->assertTrue($b->cell(1, 1)->questioned);
        $wire = $b->layoutString();
        $decoded = json_decode($wire, true);
        $this->assertCount(5, $decoded['c'][1][1], 'the memo cell pays a 5-tuple');
        $this->assertCount(4, $decoded['c'][0][0], 'plain cells stay 4-tuples');
        $back = Board::fromLayoutString($wire);
        $this->assertTrue($back->cell(1, 1)->questioned);
        $this->assertFalse($back->cell(1, 1)->flagged);
        $this->assertSame($wire, $back->layoutString(), 'the wire is a fixed point');
    }

    public function testDensestAllQuestionedBoardFitsTheReDerivedDoor(): void
    {
        // msw-28 re-derived the pre-parse ceiling (64 KiB → 80 KiB): the
        // '?' is uncapped BY DESIGN — the F→? step frees its flag slot, so
        // a player can walk every hidden cell of a 50×50 board into a memo.
        // This fixture IS that reachable worst case (mine (0,0) flagged,
        // its three neighbors counting it, 2,496 memos at 25 bytes per
        // tuple = 67,651 B measured): the honest save must walk in the
        // front door, and the -34 defense still stands against bigger
        // crawls (100 KiB fixtures refuse in SaveTamper/BoardTest).
        $rows = [];
        for ($y = 0; $y < 50; $y++) {
            $row = [];
            for ($x = 0; $x < 50; $x++) {
                $row[] = match (true) {
                    $x === 0 && $y === 0 => new Cell(mine: true, flagged: true),
                    $x <= 1 && $y <= 1   => new Cell(mine: false, adjacent: 1, questioned: true),
                    default              => new Cell(mine: false, questioned: true),
                };
            }
            $rows[] = $row;
        }
        $board = Board::fromRows(50, 50, 1, $rows, minesPlaced: true, flaggedCount: 1);
        $wire = $board->layoutString();
        $this->assertLessThanOrEqual(Board::MAX_SERIALIZED_BYTES, strlen($wire), 'every questioned board the game can produce must fit the door');
        $this->assertSame($wire, Board::fromLayoutString($wire)->layoutString(), 'and round-trip through it');
    }
}
