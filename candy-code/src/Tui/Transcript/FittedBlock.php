<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

use SugarCraft\Core\SgrState;

/**
 * One transcript block as the pane fitter leaves it: every row wrapped or
 * cut to the pane width and SGR-balanced, starting from the default style
 * state ({@see FittedBlockMemo}).
 *
 * The line count is kept beside the text so a caller that lays blocks out
 * (a scroll window, a prefix sum of heights) never has to count newlines in
 * a block it already fitted.
 */
final class FittedBlock
{
    /**
     * @param string   $text  the fitted rows joined by "\n"
     * @param int      $lines how many rows $text holds (at least 1)
     * @param SgrState $exit  the style state after the last row, which the
     *                        next block's rows inherit; shared, never changed
     * @param bool     $headSensitive whether a row was over-wide, so that its
     *                        fit (cut or wrapped) depends on the frame's set of
     *                        tool-row heads
     */
    public function __construct(
        public readonly string $text,
        public readonly int $lines,
        public readonly SgrState $exit,
        public readonly bool $headSensitive = false,
    ) {
    }
}
