<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * How a run left its worktree, recorded beside the tree
 * ({@see WorktreeManager::markEnded()}). It decides nothing at the end of the
 * run: a tree anything was made in stays then, however the run ended. It
 * decides what the sweep may do once the tree is stale.
 */
enum WorktreeRunEnd: string
{
    /** The run delivered its report: the sweep may remove a tree whose commits have landed. */
    case Finished = 'finished';

    /**
     * The run stopped short (failed, cancelled, out of steps or time) and may
     * be resumed: only a tree nothing was made in is ever removed.
     */
    case Stopped = 'stopped';

    /** The run goes on in another process, which takes the tree over. */
    case Continuing = 'continuing';
}
