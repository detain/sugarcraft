<?php

declare(strict_types=1);

namespace SugarCraft\Tetris\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Tetris\Board;
use SugarCraft\Tetris\Piece;
use SugarCraft\Tetris\Tetromino;

/**
 * Pinned law of the P4-3a residual conversion (2026-12-10): the cell store
 * is ONE flat packed list (index = row * COLS + col) while every caller
 * keeps talking the nested row-of-lists shape. These pins hold the packed
 * representation itself — the store's shape, the index law, the derived
 * `rows()` view — plus behavior equivalence sweeps against a test-local
 * transcription of the ORIGINAL nested algorithm (pre-refactor code as the
 * oracle). The 688-test suite already shipped pins the game-level contract;
 * this file pins what only the representation can break.
 */
final class BoardPackedTest extends TestCase
{
    public function testTheCellStoreIsASingleFlatPackedList(): void
    {
        $store = $this->packedCellStore(new Board());

        $this->assertCount(Board::ROWS * Board::COLS, $store);
        $this->assertTrue(array_is_list($store), 'the packed store must be a list, not a keyed map');
        foreach ($store as $index => $cell) {
            $this->assertTrue(
                $cell === null || $cell instanceof Tetromino,
                'packed store carries only null/Tetromino at index ' . $index
            );
        }
    }

    public function testTheStorePropertyIsSolePackedStateAndEmptyBoardIsAllNull(): void
    {
        $reflection = new \ReflectionClass(Board::class);
        $properties = $reflection->getProperties();

        $this->assertCount(1, $properties, 'the packed Board holds exactly one property');
        $this->assertSame('packed', $properties[0]->getName());

        $store = $this->packedCellStore(new Board());
        $this->assertSame(array_fill(0, Board::ROWS * Board::COLS, null), $store);
    }

    public function testConstructorFlattensNestedInputInRowOrder(): void
    {
        $grid = $this->seededPatternGrid(31337, 40);
        $board = new Board($grid);
        $store = $this->packedCellStore($board);

        $flat = [];
        foreach ($grid as $row) {
            foreach ($row as $cell) {
                $flat[] = $cell;
            }
        }
        $this->assertSame($flat, $store);
    }

    public function testCellIndexLawIsRowStrideColsPlusColumn(): void
    {
        $expectedIndices = [
            'top-left' => [0, 0, 0],
            'top-right' => [Board::COLS - 1, 0, Board::COLS - 1],
            'bottom-left' => [0, Board::ROWS - 1, (Board::ROWS - 1) * Board::COLS],
            'bottom-right' => [Board::COLS - 1, Board::ROWS - 1, Board::ROWS * Board::COLS - 1],
            'mid' => [3, 7, 7 * Board::COLS + 3],
            'asymmetric' => [2, 1, 1 * Board::COLS + 2],
        ];

        foreach ($expectedIndices as $label => [$x, $y, $index]) {
            $grid = array_fill(0, Board::ROWS, array_fill(0, Board::COLS, null));
            $grid[$y][$x] = Tetromino::L;
            $board = new Board($grid);
            $store = $this->packedCellStore($board);

            $this->assertSame(Tetromino::L, $store[$index], $label . ' lands at row*COLS+col');
            $this->assertSame(
                array_fill(0, Board::ROWS * Board::COLS, null),
                $this->withoutCell($store, $index),
                $label . ' marker is the only filled cell'
            );
            $this->assertSame(Tetromino::L, $board->cellAt($x, $y), $label . ' reads back through cellAt');
            $this->assertTrue($board->isOccupied($x, $y), $label . ' reads occupied');
        }
    }

    public function testOutOfBoundsReadsKeepTheWallAndFloorContract(): void
    {
        $board = new Board($this->seededPatternGrid(4242, 30));

        foreach ([[-1, 0], [Board::COLS, 0], [0, -1], [0, Board::ROWS], [-1, -1], [Board::COLS, Board::ROWS]] as [$x, $y]) {
            $this->assertTrue($board->isOccupied($x, $y), "({$x},{$y}) stays occupied");
            $this->assertNull($board->cellAt($x, $y), "({$x},{$y}) reads null");
        }
    }

    public function testRowsIsSlicedFromThePackedStore(): void
    {
        $grid = $this->seededPatternGrid(909, 25);
        $board = new Board($grid);

        $this->assertSame($grid, $board->rows());
        $this->assertSame(array_chunk($this->packedCellStore($board), Board::COLS), $board->rows());
    }

    public function testPlaceWritesExactlyThePieceCellsAndLeavesTheSourceBoardUntouched(): void
    {
        $board = new Board($this->seededPatternGrid(2024, 15));
        $before = $this->packedCellStore($board);
        $piece = new Piece(Tetromino::J, 2, 1, 18);

        $placed = $board->place($piece);
        $store = $this->packedCellStore($placed);

        $this->assertSame($before, $this->packedCellStore($board), 'place() never mutates the source store');

        $expected = $this->oraclePlace($this->nestedFromStore($before), $piece);
        $this->assertSame($this->flatOfNested($expected), $store);
        $this->assertSame($expected, $placed->rows());
    }

    public function testEveryCellReadMatchesTheNestedOracleOnAnObstacleField(): void
    {
        $grid = $this->seededPatternGrid(4242, 35);
        $board = new Board($grid);

        for ($y = -1; $y <= Board::ROWS; $y++) {
            for ($x = -1; $x <= Board::COLS; $x++) {
                $this->assertSame($this->oracleOccupied($grid, $x, $y), $board->isOccupied($x, $y));
                $this->assertSame($this->oracleCell($grid, $x, $y), $board->cellAt($x, $y));
            }
        }
    }

    public function testFitsSweepMatchesTheNestedOracleAtEveryPosition(): void
    {
        foreach ([24601, 5150] as $seed) {
            $grid = $this->seededPatternGrid($seed, 30);
            $board = new Board($grid);
            for ($y = 0; $y < Board::ROWS; $y++) {
                if ($this->oracleRowFull($grid, $y) === false) {
                    continue;
                }
                $grid = $this->punchHole($grid, $y);
            }

            foreach (Tetromino::cases() as $kind) {
                for ($rotation = 0; $rotation < 4; $rotation++) {
                    for ($x = 0; $x < Board::COLS; $x++) {
                        foreach ([0, 1, 3, 11, 19, 20, 22, 23] as $pieceY) {
                            $piece = new Piece($kind, $rotation, $x, $pieceY);
                            $this->assertSame(
                                $this->oracleFits($grid, $piece),
                                $board->fits($piece),
                                $kind->value . " r{$rotation} at ({$x},{$pieceY})"
                            );
                        }
                    }
                }
            }
        }
    }

    public function testDropPieceSweepMatchesTheOldStepwiseDescent(): void
    {
        // The candy-tetris-050 min-prefix scan must agree, everywhere, with the
        // pre-050 move-until-fits loop over the same (oracle) nested field.
        foreach ([777, 1234] as $seed) {
            $grid = $this->seededPatternGrid($seed, 20);
            $board = new Board($grid);

            foreach (Tetromino::cases() as $kind) {
                for ($rotation = 0; $rotation < 4; $rotation++) {
                    for ($x = 0; $x < Board::COLS; $x++) {
                        $piece = new Piece($kind, $rotation, $x, 0);
                        $expected = $this->oracleDropStepwise($grid, $piece);
                        $actual = $board->dropPiece($piece);

                        $this->assertSame($expected->kind, $actual->kind);
                        $this->assertSame($expected->rotation, $actual->rotation);
                        $this->assertSame($expected->x, $actual->x);
                        $this->assertSame($expected->y, $actual->y);
                    }
                }
            }
        }
    }

    public function testClearLinesMatchesTheNestedOracleOnSeededFields(): void
    {
        for ($seed = 0; $seed < 60; $seed++) {
            $grid = $this->seededPatternGrid(1000 + $seed, $seed % 8 === 0 ? 100 : 40);
            $board = new Board($grid);

            [$clearedBoard, $count] = $board->clearLines();
            [$expectedGrid, $expectedCount] = $this->oracleClearRows($grid);

            $this->assertSame($expectedCount, $count, 'cleared count for seed ' . $seed);
            $this->assertSame($expectedGrid, $clearedBoard->rows(), 'resulting grid for seed ' . $seed);
        }
    }

    public function testFullBoardClearsEveryRowAndEmptiesThroughThePackedStore(): void
    {
        $grid = array_fill(0, Board::ROWS, array_fill(0, Board::COLS, Tetromino::Z));
        $board = new Board($grid);

        [$cleared, $count] = $board->clearLines();
        $this->assertSame(Board::ROWS, $count);
        $this->assertTrue($cleared->isPerfectClear());
        $this->assertSame(array_fill(0, Board::ROWS * Board::COLS, null), $this->packedCellStore($cleared));
    }

    public function testPerfectClearMatchesTheNestedOracle(): void
    {
        $empty = new Board();
        $this->assertTrue($empty->isPerfectClear());

        $grid = $this->seededPatternGrid(606, 10);
        $grid[23][5] = Tetromino::T;
        $board = new Board($grid);
        $this->assertFalse($board->isPerfectClear());
        $this->assertFalse($this->oraclePerfectClear($grid));

        [$afterClear, $count] = $board->clearLines();
        $this->assertSame($this->oraclePerfectClear($this->oracleClearRows($grid)[0]), $afterClear->isPerfectClear());
        $this->assertSame($this->oracleClearRows($grid)[1], $count);
    }

    public function testPolicyLockSequenceDigestMatchesThePreRefactorImplementation(): void
    {
        // Scripted fills whose row-23 completion MUST clear (computed on BOTH
        // representations before shipping; see the lane report).
        $policy = [
            [Tetromino::I, 0, 0], [Tetromino::I, 0, 4], [Tetromino::I, 1, 6], [Tetromino::I, 1, 7],
            [Tetromino::O, 0, 3], [Tetromino::I, 1, 7], [Tetromino::I, 1, 6], [Tetromino::I, 0, 4],
            [Tetromino::I, 0, 0], [Tetromino::T, 0, 0], [Tetromino::I, 0, 6], [Tetromino::S, 0, 3],
            [Tetromino::Z, 0, 1], [Tetromino::I, 0, 2], [Tetromino::J, 0, 4], [Tetromino::L, 0, 2],
        ];

        $board = new Board();
        $placed = 0;
        $clearedTotal = 0;
        foreach ($policy as [$kind, $rotation, $spawnX]) {
            $piece = new Piece($kind, $rotation, $spawnX, 0);
            if (!$board->fits($piece)) {
                break;
            }
            $board = $board->place($board->dropPiece($piece));
            [$board, $cleared] = $board->clearLines();
            $clearedTotal += $cleared;
            $placed++;
        }

        $this->assertSame(16, $placed);
        $this->assertSame(1, $clearedTotal);
        $this->assertSame('7576b6f8aab7d6f87abbfcdf76f246e669137da4', $this->gridDigest($board));
    }

    public function testSeededRandomLockSequenceDigestsArePinned(): void
    {
        // LCG-driven games (no wall clock, no timers): the exact final grids
        // the pre-refactor nested store produced, sha1'd over '.'-or-kind.
        $runs = [
            [991, 'a38a238f390e1fe1015ec99b2daa5ae317ad3d6d'],
            [70707, '048f0b57a5ab42f287ae1c645dc8183ae21d533e'],
            [20261210, '9f95feb9fbc7a217b474ae8547b9b4729a7ff720'],
        ];

        foreach ($runs as [$gameSeed, $expectedDigest]) {
            $board = $this->runSeededLockGame($gameSeed);
            $this->assertSame($expectedDigest, $this->gridDigest($board), 'game digest drifted for seed ' . $gameSeed);
        }
    }

    // ---- packed-store access ------------------------------------------------

    /**
     * @return list<?Tetromino>
     */
    private function packedCellStore(Board $board): array
    {
        $property = new \ReflectionProperty(Board::class, 'packed');

        return $property->getValue($board);
    }

    /**
     * @param list<?Tetromino> $store
     * @return list<?Tetromino>
     */
    private function withoutCell(array $store, int $index): array
    {
        $store[$index] = null;

        return $store;
    }

    /**
     * @param list<?Tetromino> $store
     * @return list<?Tetromino>
     */
    private function flatOfNested(array $grid): array
    {
        $flat = [];
        foreach ($grid as $row) {
            foreach ($row as $cell) {
                $flat[] = $cell;
            }
        }

        return $flat;
    }

    /**
     * @param list<?Tetromino> $store
     * @return list<list<?Tetromino>>
     */
    private function nestedFromStore(array $store): array
    {
        return array_chunk($store, Board::COLS);
    }

    private function gridDigest(Board $board): string
    {
        $chars = '';
        foreach ($board->rows() as $row) {
            foreach ($row as $cell) {
                $chars .= $cell === null ? '.' : $cell->value;
            }
        }

        return sha1($chars);
    }

    private function runSeededLockGame(int $gameSeed): Board
    {
        $seed = $gameSeed;
        $lcg = static function () use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;

            return $seed;
        };

        $board = new Board();
        for ($i = 0; $i < 400; $i++) {
            $kind = Tetromino::cases()[$lcg() % 7];
            $rotation = $gameSeed === 20261210 ? $i % 4 : $lcg() % 4;
            $spawnX = $gameSeed === 20261210 ? 3 : 1 + $lcg() % 8;
            $piece = new Piece($kind, $rotation, $spawnX, 0);
            if (!$board->fits($piece)) {
                break;
            }
            $board = $board->place($board->dropPiece($piece));
            [$board, ] = $board->clearLines();
        }

        return $board;
    }

    // ---- deterministic field builders ----------------------------------------

    /**
     * @return list<list<?Tetromino>>
     */
    private function seededPatternGrid(int $fieldSeed, int $densityPercent): array
    {
        $seed = $fieldSeed;
        $lcg = static function () use (&$seed): int {
            $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;

            return $seed;
        };

        $grid = [];
        for ($y = 0; $y < Board::ROWS; $y++) {
            $row = [];
            for ($x = 0; $x < Board::COLS; $x++) {
                $row[] = $lcg() % 100 < $densityPercent
                    ? Tetromino::cases()[$lcg() % 7]
                    : null;
            }
            $grid[] = $row;
        }

        return $grid;
    }

    /**
     * @param list<list<?Tetromino>> $grid
     * @return list<list<?Tetromino>>
     */
    private function punchHole(array $grid, int $row): array
    {
        $grid[$row][Board::COLS - 1] = null;

        return $grid;
    }

    // ---- test-local transcription of the ORIGINAL nested algorithm ----------
    // (the pre-P4-3a code path, re-expressed over plain nested arrays so the
    // packed implementation can be diffed against its own ancestry)

    /**
     * @param list<list<?Tetromino>> $grid
     */
    private function oracleOccupied(array $grid, int $x, int $y): bool
    {
        if ($x < 0 || $x >= Board::COLS || $y < 0 || $y >= Board::ROWS) {
            return true;
        }

        return $grid[$y][$x] !== null;
    }

    /**
     * @param list<list<?Tetromino>> $grid
     */
    private function oracleCell(array $grid, int $x, int $y): ?Tetromino
    {
        if ($x < 0 || $x >= Board::COLS || $y < 0 || $y >= Board::ROWS) {
            return null;
        }

        return $grid[$y][$x];
    }

    /**
     * @param list<list<?Tetromino>> $grid
     */
    private function oracleFits(array $grid, Piece $piece): bool
    {
        foreach ($piece->cells() as [$x, $y]) {
            if ($this->oracleOccupied($grid, $x, $y)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<list<?Tetromino>> $grid
     * @return list<list<?Tetromino>>
     */
    private function oraclePlace(array $grid, Piece $piece): array
    {
        foreach ($piece->cells() as [$x, $y]) {
            if ($x < 0 || $x >= Board::COLS || $y < 0 || $y >= Board::ROWS) {
                continue;
            }
            $grid[$y][$x] = $piece->kind;
        }

        return $grid;
    }

    /**
     * @param list<list<?Tetromino>> $grid
     * @return array{0:list<list<?Tetromino>>,1:int}
     */
    private function oracleClearRows(array $grid): array
    {
        $remaining = [];
        $cleared = 0;
        foreach ($grid as $row) {
            $full = true;
            foreach ($row as $cell) {
                if ($cell === null) {
                    $full = false;
                    break;
                }
            }
            if ($full === true) {
                $cleared++;
            } else {
                $remaining[] = $row;
            }
        }
        $emptyRow = array_fill(0, Board::COLS, null);

        return [array_merge(array_fill(0, $cleared, $emptyRow), $remaining), $cleared];
    }

    /**
     * @param list<list<?Tetromino>> $grid
     */
    private function oracleRowFull(array $grid, int $y): bool
    {
        if ($y >= Board::ROWS) {
            return false;
        }
        foreach ($grid[$y] as $cell) {
            if ($cell === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<list<?Tetromino>> $grid
     */
    private function oracleDropStepwise(array $grid, Piece $piece): Piece
    {
        $candidate = $piece;
        while ($this->oracleFits($grid, $next = $candidate->moved(0, 1))) {
            $candidate = $next;
        }

        return $candidate;
    }

    /**
     * @param list<list<?Tetromino>> $grid
     */
    private function oraclePerfectClear(array $grid): bool
    {
        foreach ($grid as $row) {
            foreach ($row as $cell) {
                if ($cell !== null) {
                    return false;
                }
            }
        }

        return true;
    }
}
