<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Diff;

/**
 * Repeat the preceding character N times using REP sequence
 * \x1b[N b.
 *
 * REP repeats the last printed character.  It requires N >= 1.
 * Buffer::diff() emits it for every qualifying run (run length >= 2);
 * whether the encoded stream carries the ESC[#b sequence or literal
 * repeats is decided at encode time by {@see RepeatGate::worth()}
 * (chafa's canvas-printer byte-arithmetic precedent).
 *
 * The constructor enforces the documented count >= 1 shape, which makes
 * the zero-count silent-drop branches in DiffEncoder::encodeRepeatRun()
 * and Buffer::applyDiff() unreachable-by-construction — an op that
 * encodes to nothing cannot be built. Those branches stay as defensive
 * only.
 *
 * @readonly
 */
final class RepeatRunOp extends DiffOp
{
    /**
     * @throws \InvalidArgumentException When $count < 1 (REP of zero is a
     *         no-op the wire has no lawful shape for).
     */
    public function __construct(
        public readonly string $rune,
        public readonly int $count,
        /** Declared span width to repeat at (0 treated as 1; any width>=2
         *  masks its partner columns on replay, same span law as SetCellOp). */
        public readonly int $width = 1,
    ) {
        if ($count < 1) {
            throw new \InvalidArgumentException(
                "RepeatRunOp count must be >= 1: {$count}"
            );
        }
    }
}
