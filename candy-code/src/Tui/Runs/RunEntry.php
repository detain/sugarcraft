<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\Code\Agents\Live\AgentLiveState;

/** One row of the run list: a run of this session, and how deep it was delegated. */
final readonly class RunEntry
{
    public function __construct(
        public AgentLiveState $state,
        /** 0 for a run the conversation started, 1 for one that run started, and so on. */
        public int $depth = 0,
    ) {
    }
}
