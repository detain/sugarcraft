<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Diff;

use SugarCraft\CellBuffer\Cell;

/**
 * Write one or more cells at the current cursor position using
 * direct character output (SGR transitions are separate SetStyleOp).
 *
 * The cursor advances by the cell widths (1 for normal, 2 for wide, N
 * for run-length spans). Encoded streams write each lead rune and trust its
 * declared width for the advance; width-0 continuation cells are grid-only
 * state and are never emitted.
 *
 * The constructor enforces the documented list<Cell> shape: a non-empty
 * list whose every element is a Cell. That makes an empty SetCellOp
 * unrepresentable, so the `$op->count() > 0` defensive checks in
 * DiffOptimiser and the zero-iteration write loop in
 * Buffer::applyDiff() are unreachable-by-construction. They stay as
 * defensive only.
 *
 * @readonly
 */
final class SetCellOp extends DiffOp
{
    /**
     * @param list<Cell> $cells Cells to write left-to-right
     *
     * @throws \InvalidArgumentException When $cells is empty, is not a
     *         list, or holds a non-Cell element.
     */
    public function __construct(
        /**
         * @deprecated the accessors are the canonical read surface (AGENTS.md
         * bare-accessor house law); these stay published readonly for
         * byte-compat with hand-built op streams. Use {@see self::cells()}.
         */
        public readonly array $cells,
    ) {
        if ($cells === []) {
            throw new \InvalidArgumentException(
                'SetCellOp cells must be a non-empty list of Cell instances'
            );
        }
        if (!array_is_list($cells)) {
            throw new \InvalidArgumentException(
                'SetCellOp cells must be a list (sequential integer keys from 0)'
            );
        }
        foreach ($cells as $i => $cell) {
            if (!$cell instanceof Cell) {
                throw new \InvalidArgumentException(
                    'SetCellOp cells must contain only Cell instances, got '
                    . get_debug_type($cell) . " at index {$i}"
                );
            }
        }
    }

    /** Cells to write, left-to-right. */
    public function cells(): array { return $this->cells; }

    /**
     * Number of cells in this op.
     *
     * The one `count()` in the family that is DERIVED, not a property
     * mirror: SetCellOp stores only the cell list, so this method IS its
     * size. Deliberate resolution of the count property-vs-method
     * collision (see {@see DiffOp}'s read-surface contract).
     */
    public function count(): int
    {
        return count($this->cells);
    }
}
