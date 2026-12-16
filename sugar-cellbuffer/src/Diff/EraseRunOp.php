<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Diff;

/**
 * Erase N characters starting at the current cursor position
 * using ECH (Erase Character) sequence \x1b[N X.
 *
 * ECH erases characters without moving the cursor, replacing them
 * with the terminal's default background / erase character.
 *
 * The constructor enforces the documented count >= 1 shape, which makes
 * the zero-count silent-drop branch in DiffEncoder::encodeEraseRun()
 * unreachable-by-construction — an op that encodes to nothing cannot be
 * built. That branch stays as defensive only.
 *
 * @readonly
 */
final class EraseRunOp extends DiffOp
{
    /**
     * @throws \InvalidArgumentException When $count < 1 (ECH of zero is a
     *         no-op the wire has no lawful shape for).
     */
    public function __construct(
        public readonly int $count,
    ) {
        if ($count < 1) {
            throw new \InvalidArgumentException(
                "EraseRunOp count must be >= 1: {$count}"
            );
        }
    }
}
