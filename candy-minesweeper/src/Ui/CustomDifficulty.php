<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Ui;

use SugarCraft\Minesweeper\Lang;

/**
 * Board-shape validator + the backing store of the in-game custom-board
 * form: the picker's {@see CustomForm} collects the digits
 * and submits through {@see fromInput()}, so the player-specified rows,
 * columns and mine count of a custom game really are validated here —
 * the CLI positional door and the interactive door share one law.
 *
 * Vocabulary bridge: the CLI, README and every on-screen
 * shape speak WIDTH then HEIGHT; this object stores rows/cols.
 * rows = height, cols = width — the translation happens at those doors
 * ({@see CustomForm::submit()} and the bin), never in between.
 *
 * Validation enforces:
 *   - Minimum 2 rows and 2 columns
 *   - Maximum 50 rows and 50 columns
 *   - At least 1 mine, at most (rows × cols) − 9 (leaving a safe 3×3 on first click)
 *
 * Note on the advertised minimum: boards of fewer than 10 cells (2×2 … 3×3)
 * satisfy the side-length checks yet can never satisfy "1 … rows×cols−9
 * mines", so the validator refuses them with a dedicated minimum-area
 * message naming the 10-cell floor — never the mine-count blame, which for a derived
 * default (the CLI omits mines) would cite a count the player never typed.
 * The CLI door and this engine cap stay distinct by design:
 * Board's own invariant is the looser ≤ w·h−1, and the −9 safe-zone cap is
 * this form's product rule.
 */
final class CustomDifficulty
{
    public readonly int $rows;
    public readonly int $cols;
    public readonly int $mines;

    private function __construct(int $rows, int $cols, int $mines)
    {
        $this->rows = $rows;
        $this->cols = $cols;
        $this->mines = $mines;
    }

    /**
     * The default custom shape (the fleet factory spelling is
     * `new()`, and the forbidden-by-name `defaults()` earns its keep only
     * through real callers — the picker form seeds from this).
     */
    public static function new(): self
    {
        return new self(9, 9, 10);
    }

    /**
     * Build from raw input values. Throws on validation failure.
     *
     * @throws CustomDifficultyException the \InvalidArgumentException
     *         family, carrying which axis ('rows'/'cols'/'mines', or
     *         'area' when the sub-10-cell floor blames both sides at
     *         once) the shape broke on
     */
    public static function fromInput(int $rows, int $cols, int $mines): self
    {
        if ($rows < 2) {
            throw new CustomDifficultyException(Lang::t('custom.min_rows'), 'rows');
        }
        if ($cols < 2) {
            throw new CustomDifficultyException(Lang::t('custom.min_cols'), 'cols');
        }
        if ($rows > 50) {
            throw new CustomDifficultyException(Lang::t('custom.max_rows'), 'rows');
        }
        if ($cols > 50) {
            throw new CustomDifficultyException(Lang::t('custom.max_cols'), 'cols');
        }
        // The honest floor, stated as its own rule before any
        // mine logic — a sub-10-cell board cannot host a safe 3×3 plus a
        // mine, no matter what mine count (typed or derived) is offered.
        if ($rows * $cols < 10) {
            throw new CustomDifficultyException(Lang::t('custom.min_area'), 'area');
        }
        $maxMines = $rows * $cols - 9;
        if ($mines < 1) {
            throw new CustomDifficultyException(Lang::t('custom.min_mines'), 'mines');
        }
        if ($mines > $maxMines) {
            throw new CustomDifficultyException(Lang::t('custom.max_mines'), 'mines');
        }
        return new self($rows, $cols, $mines);
    }

    /**
     * Return a display label for the current settings — translated, and
     * WIDTH-first (the same order the CLI grammar, README and every
     * on-screen shape speak; this object's rows is the height, its cols
     * the width).
     */
    public function label(): string
    {
        return self::labelShape($this->cols, $this->rows, $this->mines);
    }

    /**
     * The single shape formatter: every surface that names
     * a board as "{width}×{height} · {mines} mines" routes here, so the
     * width-first convention and the translation cannot drift per-call.
     */
    public static function labelShape(int $width, int $height, int $mines): string
    {
        return Lang::t('custom.label', [
            'width'  => $width,
            'height' => $height,
            'mines'  => $mines,
        ]);
    }
}
