<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Support\PermissionAskRelay;

/**
 * An executor whose forked agents can put a permission question to somebody:
 * {@see AgentWorkerPool} opens a relay per fork when {@see questions()} says
 * where the questions go, and reads it while the agents run.
 */
interface AsksThroughRelay extends ExecutorInterface
{
    /** Where the questions of the run's forked agents go; null when nobody is there to answer them. */
    public function questions(): ?ForkedQuestions;

    /** In the forked child: every question of the agent goes over $relay from here on. */
    public function askOver(PermissionAskRelay $relay): void;
}
