<?php

declare(strict_types=1);

namespace SugarCraft\Tetris;

/**
 * The 10×20 Tetris playfield (the "well"), plus a 4-row hidden
 * buffer above it where new pieces spawn before they cross into
 * the visible area.
 *
 * Cells are stored packed (P4-3a residual, 2026-12-10): ONE flat
 * list of ROWS * COLS nullable {@see Tetromino} values addressed as
 * `y * COLS + x`. `null` = empty; a Tetromino value = locked-in
 * cell painted that piece's colour. The row-of-lists shape callers
 * pass to the constructor (and read back from `rows()`) is derived,
 * never stored — the packed store makes `isOccupied()` a single
 * index and keeps `place()` / `clearLines()` copying one array
 * instead of a grid of row arrays.
 * This shape is deliberately small and mutation-free: every
 * `place()` / `clearLines()` returns a brand-new Board.
 */
final class Board
{
    public const COLS = 10;
    public const VISIBLE_ROWS = 20;
    public const HIDDEN_ROWS  = 4;
    public const ROWS = self::VISIBLE_ROWS + self::HIDDEN_ROWS;

    /** @var list<?Tetromino> flat store, index = row * COLS + col */
    private array $packed;

    /**
     * @param list<list<?Tetromino>>|null $cells
     */
    public function __construct(?array $cells = null)
    {
        if ($cells !== null) {
            // Fail at the bad input, not far downstream (candy-tetris-074):
            // the docblock's list-shape was a faith contract, and a short
            // row surfaced as Undefined-array-key warnings from isOccupied
            // dozens of calls away from whoever built the grid. Every
            // in-repo producer is well-shaped — this guard exists for the
            // next one that isn't.
            if (count($cells) !== self::ROWS) {
                throw new \InvalidArgumentException(sprintf(
                    'board carries %d rows, expected exactly %d (HIDDEN_ROWS + VISIBLE_ROWS)',
                    count($cells),
                    self::ROWS,
                ));
            }
            foreach ($cells as $row => $cellsInRow) {
                if (!is_array($cellsInRow) || count($cellsInRow) !== self::COLS) {
                    throw new \InvalidArgumentException(sprintf(
                        'board row %d carries %s cells, expected exactly %d',
                        $row,
                        is_array($cellsInRow) ? (string) count($cellsInRow) : gettype($cellsInRow),
                        self::COLS,
                    ));
                }
            }
            $packed = [];
            foreach ($cells as $cellsInRow) {
                foreach ($cellsInRow as $cell) {
                    $packed[] = $cell;
                }
            }
            $this->packed = $packed;
            return;
        }
        $this->packed = array_fill(0, self::ROWS * self::COLS, null);
    }

    /**
     * Internal named constructor for stores already in packed shape.
     *
     * The public constructor speaks the callers' nested shape; `place()`
     * and `clearLines()` build packed stores directly and must not pay a
     * nested round-trip (plus the external guard's re-scan) on every
     * lock or clear.
     *
     * @param list<?Tetromino> $packed
     */
    private static function fromPacked(array $packed): self
    {
        $board = new self();
        $board->packed = $packed;

        return $board;
    }

    public function isOccupied(int $x, int $y): bool
    {
        if ($x < 0 || $x >= self::COLS || $y < 0 || $y >= self::ROWS) {
            return true; // walls + floor count as "occupied"
        }
        return $this->packed[$y * self::COLS + $x] !== null;
    }

    public function cellAt(int $x, int $y): ?Tetromino
    {
        if ($x < 0 || $x >= self::COLS || $y < 0 || $y >= self::ROWS) {
            return null;
        }
        return $this->packed[$y * self::COLS + $x];
    }

    /**
     * True iff every cell of `$piece` is in-bounds AND not already
     * occupied. Used both for "can the piece move here" and for
     * "did the new spawn collide on entry" (game-over check).
     */
    public function fits(Piece $piece): bool
    {
        foreach ($piece->cells() as [$x, $y]) {
            if ($this->isOccupied($x, $y)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Lock `$piece` into the board, returning a new Board with
     * those cells filled with the piece's Tetromino kind.
     */
    public function place(Piece $piece): self
    {
        $next = $this->packed;
        foreach ($piece->cells() as [$x, $y]) {
            if ($x < 0 || $x >= self::COLS || $y < 0 || $y >= self::ROWS) {
                continue;
            }
            $next[$y * self::COLS + $x] = $piece->kind;
        }
        return self::fromPacked($next);
    }

    /**
     * Clear any rows that are completely full. Returns
     * `[newBoard, $clearedCount]`. Cleared rows are dropped and
     * empty rows are inserted at the top (hidden buffer end) so
     * everything above falls down.
     *
     * @return array{0:self,1:int}
     */
    public function clearLines(): array
    {
        $remaining = [];
        $cleared = 0;
        for ($y = 0; $y < self::ROWS; $y++) {
            $start = $y * self::COLS;
            $full = true;
            for ($x = 0; $x < self::COLS; $x++) {
                if ($this->packed[$start + $x] === null) {
                    $full = false;
                    break;
                }
            }
            if ($full === true) {
                $cleared++;
            } else {
                for ($x = 0; $x < self::COLS; $x++) {
                    $remaining[] = $this->packed[$start + $x];
                }
            }
        }
        $next = array_merge(array_fill(0, $cleared * self::COLS, null), $remaining);
        return [self::fromPacked($next), $cleared];
    }

    /**
     * Drop `$piece` straight down until it can't fall any further.
     * Returns the resting position (without locking it in).
     */
    public function dropPiece(Piece $piece): Piece
    {
        // candy-tetris-050: the descent is one scan of the four cells, not
        // one Piece allocation per row. A cell's free prefix runs while the
        // square below it is free; the piece lands when the FIRST cell hits
        // something, so the descent is the MINIMUM prefix — exactly where
        // the old move-until-!fits loop stopped (offsets below that bound
        // keep every cell inside its own free run, so the whole-piece fits()
        // check agreed with it step for step, overlaps at rest included).
        $slack = PHP_INT_MAX;
        foreach ($piece->cells() as [$x, $y]) {
            $free = 0;
            while ($this->isOccupied($x, $y + $free + 1) === false) {
                $free++;
            }
            $slack = min($slack, $free);
        }

        return $slack === 0 ? $piece : $piece->moved(0, $slack);
    }

    /**
     * @return list<list<?Tetromino>>
     */
    public function rows(): array
    {
        // Derived view: the store is packed (see class docblock), so the
        // nested shape consumers iterate is sliced out on demand.
        return array_chunk($this->packed, self::COLS);
    }

    /**
     * True iff the board is completely empty (all cells null).
     * Used to detect a "perfect clear" — all lines cleared at once.
     */
    public function isPerfectClear(): bool
    {
        foreach ($this->packed as $cell) {
            if ($cell !== null) {
                return false;
            }
        }
        return true;
    }
}
