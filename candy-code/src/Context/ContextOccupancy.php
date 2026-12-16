<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

/**
 * How many tokens the next request carries — the ONE figure the status bar,
 * the context pane's total and every compaction tier read
 * ({@see \SugarCraft\Code\Host\ContextMeter::occupancy()}).
 *
 * It is the whole request: system prompt, tool schemas and history. Before it
 * the status bar showed a history-only estimate scaled by a calibration factor
 * while the pane subtracted a pruned figure in another unit from it, so the two
 * disagreed by hundreds of thousands of tokens on one screen.
 *
 * $measured is true when the figure is anchored on a provider-counted request
 * ({@see ContextAnchor}) and only the rows since are estimated; false when it
 * is the estimate alone (before the first response, or after a rewrite of the
 * history the anchor no longer covers).
 */
final readonly class ContextOccupancy
{
    /**
     * @param int  $tokens     the next request's size
     * @param bool $measured   anchored on a provider count
     * @param int  $wireTokens the history's own estimate, pruned rows excluded
     */
    public function __construct(
        public int $tokens,
        public bool $measured,
        public int $wireTokens,
    ) {
    }
}
