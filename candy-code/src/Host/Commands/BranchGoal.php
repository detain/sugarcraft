<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Goal\GoalState;

/**
 * What becomes of a live goal in a copy of the conversation it was set in.
 *
 * A goal goes on by itself, so starting one from a chat takes a named
 * approver. A copy would start a second one: made by anybody else, it does not
 * take the goal along.
 */
final class BranchGoal
{
    private function __construct()
    {
    }

    /** End the goal of session $copy, unless $context's sender may start one. The original keeps its own. */
    public static function settle(CommandContext $context, string $copy): void
    {
        if (!$context->onlyOwn()) {
            return;
        }
        $history = $context->transcripts->load($copy);
        $goal = GoalState::activeIn($history);
        if ($goal !== null) {
            $context->transcripts->save($copy, [...$history, $goal->withStatus(GoalState::CLEARED)->toMessage()]);
        }
    }
}
