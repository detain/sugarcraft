<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * How an isolated run left its worktree, which decides what may happen to a
 * tree that is not empty ({@see WorktreeIsolation::leave()}).
 */
enum WorktreeRunEnd
{
    /** The run delivered its report: a tree that holds nothing but landed work can go. */
    case Finished;

    /**
     * The run stopped short (failed, cancelled, out of steps or time) and is
     * likely to be resumed: its tree stays unless it is unused, and the sweep
     * looks at it again once it is stale.
     */
    case Stopped;

    /** The run goes on in another process, which takes the tree over. */
    case Continuing;
}
