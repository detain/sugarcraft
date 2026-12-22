<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Session\EnhancedSessionStore;

/**
 * Which prompt of a session each `/rewind` checkpoint was taken for.
 *
 * COUNTING CANNOT SAY. A checkpoint is taken once per dispatched prompt, but
 * the transcript holds other user rows: a `!cmd` result is one the model
 * reads, and a command's echo is one it does not. A client that counted user
 * rows back from the end rewound past the prompt it was pointed at. So the
 * checkpoint itself names its prompt's row.
 *
 * It also names the rows of the prompts before it. A restored transcript is
 * rebuilt from the checkpoint's own copy of each message, whose identity may
 * never have been written into it (a row minted in this process has none until
 * a reload); given a new one, the prompts still standing after a rewind would
 * match no older checkpoint.
 */
final class CheckpointPrompts
{
    /** The `[id, ref]` of the prompt a checkpoint was taken for. */
    public const PROMPT_KEY = 'promptRow';

    /** The `[id, ref]` of each prompt inside a checkpoint's messages, by position. */
    public const EARLIER_KEY = 'promptRows';

    private function __construct()
    {
    }

    /**
     * $state naming its prompts: the ones among its messages and, when it is
     * taken for one, $prompt.
     *
     * @param array<string, mixed> $state a checkpoint state, its messages still objects
     * @return array<string, mixed>
     */
    public static function stamp(EnhancedSessionStore $store, string $sessionId, array $state, ?Message $prompt = null): array
    {
        $earlier = [];
        foreach (\is_array($state['messages'] ?? null) ? array_values($state['messages']) : [] as $position => $row) {
            if ($row instanceof Message && self::isPrompt($row)) {
                $earlier[$position] = $store->assignIdentity($sessionId, $row);
            }
        }
        if ($earlier !== []) {
            $state[self::EARLIER_KEY] = $earlier;
        }
        if ($prompt !== null) {
            $state[self::PROMPT_KEY] = $store->assignIdentity($sessionId, $prompt);
        }

        return $state;
    }

    /**
     * $messages, rebuilt from a checkpoint's $state, with its prompts under the
     * identities they had when it was taken.
     *
     * @param list<Message> $messages
     * @param array<string, mixed> $state
     * @return list<Message>
     */
    public static function reidentified(array $messages, array $state): array
    {
        foreach (\is_array($state[self::EARLIER_KEY] ?? null) ? $state[self::EARLIER_KEY] : [] as $position => $identity) {
            $row = $messages[$position] ?? null;
            if ($row !== null && self::isPrompt($row) && \is_string($identity[0] ?? null) && \is_int($identity[1] ?? null)) {
                $messages[$position] = $row->withIdentity($identity[0], $identity[1]);
            }
        }

        return array_values($messages);
    }

    /**
     * The live checkpoints a prompt of $history can be rewound to, newest
     * first. `steps` is what `/rewind n` counts to reach it.
     *
     * A checkpoint saved before checkpoints named their prompt is matched by
     * the draft it kept: the nearest earlier prompt with exactly that text. One
     * that matches nothing (its prompt was compacted away, or was rewritten
     * before it was sent) is left out: `/rewind n` still reaches it.
     *
     * @param list<Message> $history
     * @return list<array{index: int, steps: int, messageId: string, prompt: string, createdAt: string, state: array<string, mixed>}>
     */
    public static function of(EnhancedSessionStore $store, string $sessionId, array $history): array
    {
        $prompts = [];
        foreach ($history as $row) {
            $id = $row instanceof Message && self::isPrompt($row) ? ($store->identityOf($row)[0] ?? null) : null;
            if ($id !== null) {
                $prompts[] = [$id, $row->content];
            }
        }

        $found = [];
        $before = \count($prompts);
        foreach ($store->checkpointHeads($sessionId) as $steps => $head) {
            $named = $head['state'][self::PROMPT_KEY][0] ?? null;
            $draft = \is_string($head['state']['inputBuf'] ?? null) ? trim($head['state']['inputBuf']) : '';
            for ($i = $before - 1; $i >= 0; $i--) {
                [$id, $text] = $prompts[$i];
                if ($named !== null ? $id === $named : $draft !== '' && trim($text) === $draft) {
                    $found[] = [
                        'index' => $head['index'],
                        'steps' => $steps + 1,
                        'messageId' => $id,
                        'prompt' => $text,
                        'createdAt' => $head['created_at'],
                        'state' => $head['state'],
                    ];
                    $before = $i;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The ids of the prompts of $history a rewind can go back to; none when
     * nothing persists or the store cannot say.
     *
     * @param list<Message> $history
     * @return list<string>
     */
    public static function rewindable(TranscriptStore $transcripts, string $sessionId, array $history): array
    {
        $store = $transcripts->store();
        try {
            return $store === null ? [] : array_column(self::of($store, $sessionId, $history), 'messageId');
        } catch (\Throwable) {
            return [];
        }
    }

    /** Whether the newest checkpoint of $sessionId was taken for the row $messageId. */
    public static function isNewest(EnhancedSessionStore $store, string $sessionId, string $messageId): bool
    {
        return ($store->checkpointHeads($sessionId, 1)[0]['state'][self::PROMPT_KEY][0] ?? null) === $messageId;
    }

    /** The prompt among the rows a dispatch commits: the last one the user wrote. */
    public static function promptOf(Message ...$rows): ?Message
    {
        $prompts = array_filter($rows, self::isPrompt(...));

        return $prompts === [] ? null : $prompts[array_key_last($prompts)];
    }

    private static function isPrompt(Message $row): bool
    {
        return $row->role === Role::User && !$row->uiOnly && $row->userVisible;
    }
}
