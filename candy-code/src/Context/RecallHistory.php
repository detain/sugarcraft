<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\ContextProjector;
use SugarCraft\Code\Message;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Which memory notes a conversation has already recalled, so the next recall
 * ({@see MemoryRecallBlock}) offers others.
 *
 * WHY. The ranking knows only the query, so a session whose turns ask alike
 * (every finished run opens one) was handed the same three notes each time:
 * four notes filled four fifths of the slots of one long session, while the
 * notes of the day were never shown.
 *
 * - A note in a `<turn-context>` row the model still reads is skipped. The
 *   rows are read as the request will carry them, through the session's
 *   ledger, so a note whose row was pruned, summarised or compacted away can
 *   be recalled again.
 * - A note recalled lately whose row is gone is ranked lower, by half for each
 *   of the last {@see RECENT} recalls it was in, not left out.
 *
 * Read off the rows alone, so a forked turn, a resumed session and a rewind all
 * get the same answer and there is no state to keep.
 */
final readonly class RecallHistory
{
    /** How many of the latest recalls lower a note's rank. */
    public const RECENT = 5;

    /**
     * @param array<string, true> $inContext note ids the model can still read
     * @param array<string, int>  $recent    note id => how many of the last recalls had it
     */
    private function __construct(
        private array $inContext,
        private array $recent,
    ) {
    }

    /** A conversation that recalled nothing. */
    public static function none(): self
    {
        return new self([], []);
    }

    /**
     * @param iterable<mixed> $messages the conversation, in either row shape
     * @param ?ContextLedger  $ledger   what its requests leave out, or null for nothing
     */
    public static function from(iterable $messages, ?ContextLedger $ledger = null): self
    {
        $rows = [];
        $recalls = [];
        foreach ($messages as $message) {
            $row = self::typed($message);
            if ($row === null) {
                continue;
            }
            $rows[] = $row;
            if (TurnContextBlock::isTurnContext($row)) {
                $ids = MemoryRecallBlock::idsIn($row->content());
                // A turn's later rows repeat its recall: one recall, not several.
                if ($ids !== [] && $ids !== ($recalls[array_key_last($recalls) ?? 0] ?? null)) {
                    $recalls[] = $ids;
                }
            }
        }
        if ($recalls === []) {
            return self::none();
        }

        $inContext = [];
        foreach ($ledger === null ? $rows : ContextProjector::new()->project($rows, $ledger)->messages as $row) {
            if (TurnContextBlock::isTurnContext($row)) {
                $inContext += array_fill_keys(MemoryRecallBlock::idsIn($row->content()), true);
            }
        }

        return new self($inContext, array_count_values(array_merge(...\array_slice($recalls, -self::RECENT))));
    }

    /** What to multiply $id's score by: 0 leaves the note out. */
    public function weight(string $id): float
    {
        return isset($this->inContext[$id]) ? 0.0 : 0.5 ** ($this->recent[$id] ?? 0);
    }

    /**
     * $message as the engine's row, or null when the projection does not need
     * it: only user rows and the calls a ledger block is anchored to matter.
     */
    private static function typed(mixed $message): ?TypedMessage
    {
        if ($message instanceof TypedMessage) {
            return $message;
        }
        if (!$message instanceof Message || $message->uiOnly) {
            return null;
        }
        if ($message->role === Role::User) {
            return new UserMessage($message->content);
        }
        $calls = [];
        foreach ($message->toolCalls as $call) {
            if ($call->id !== null) {
                $calls[] = new ToolCall($call->id, $call->name, $call->arguments);
            }
        }

        return $calls === [] ? null : new AssistantMessage('', $calls);
    }
}
