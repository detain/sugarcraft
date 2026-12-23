<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Goal\GoalState;
use SugarCraft\Code\Message;

/**
 * What becomes of a live goal in a copy of the conversation it was set in, be
 * it a branch or an earlier state that is restored.
 *
 * A goal goes on by itself, so starting one from a chat takes a named
 * approver. A copy would start a second one, or one that had ended: made by
 * anybody else, it does not take the goal along.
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
        $ended = self::ended($history);
        if ($ended !== $history) {
            $context->transcripts->save($copy, $ended);
        }
    }

    /**
     * $history with its live goal ended, if it has one.
     *
     * @param list<Message> $history
     * @return list<Message>
     */
    public static function ended(array $history): array
    {
        $goal = GoalState::activeIn($history);

        return $goal === null ? $history : [...$history, $goal->withStatus(GoalState::CLEARED)->toMessage()];
    }
}
