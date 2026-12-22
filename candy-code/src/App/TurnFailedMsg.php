<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;

/**
 * Taking in $message failed: `update()` threw, and the model from before it
 * stands ({@see \SugarCraft\Code\Tui\ProgramExceptionGuard}).
 *
 * For a key press that is the end of it. But $message reported that a turn, or
 * one step of it, is over, and it is not delivered twice: the model would wait
 * for it forever, with every prompt queued behind it. So the turn is ended
 * here, as failed, if it is still the one $message belongs to.
 */
final class TurnFailedMsg implements Msg
{
    /** @param string $reason the failure, as one line for the transcript */
    public function __construct(
        public readonly AssistantMsg|BackendToolEventsMsg|BangShellResultMsg|CustomCommandExpandedMsg|GoalJudgedMsg|HistoryCompactedMsg|ToolResultsMsg|TurnHooksResolvedMsg $message,
        public readonly string $reason,
    ) {
    }

    /** For $message, or null when no turn waits for a message of its kind. */
    public static function for(Msg $message, string $reason): ?self
    {
        return match (true) {
            $message instanceof AssistantMsg,
            $message instanceof BackendToolEventsMsg,
            $message instanceof BangShellResultMsg,
            $message instanceof CustomCommandExpandedMsg,
            $message instanceof GoalJudgedMsg,
            $message instanceof HistoryCompactedMsg,
            $message instanceof ToolResultsMsg,
            $message instanceof TurnHooksResolvedMsg => new self($message, $reason),
            default => null,
        };
    }
}
