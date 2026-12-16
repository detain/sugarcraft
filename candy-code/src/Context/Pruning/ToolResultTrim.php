<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Pruning;

use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\Message as TypedMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Soft-trims old, large tool results in the request projection, before
 * compaction has to summarise them (`contextPruning.toolResult*`).
 *
 * A result is trimmed when all of these hold:
 *  - it is older than the last {@see $keepUserTurns} real user prompts;
 *  - its call is not one of the last three assistant rows;
 *  - it is not in the first turn (the rows up to the second prompt, which
 *    include the first user message);
 *  - it is longer than {@see $minChars} characters and carries no image or
 *    document, which a rebuilt row would lose.
 * A trimmed result keeps its call id and error flag, so every call still pairs
 * with its result. Its content becomes a head, an elision marker and a tail
 * ({@see HeadTailClip}, the same cut the overflow rescue uses), or, past
 * {@see $placeholderChars}, one short line naming the tool and its size.
 *
 * The stored transcript is never changed: this runs on the projection. It is
 * a pure function of the rows, so two requests over the same rows trim the same
 * results to the same bytes. A result crosses the age line once per turn, so a
 * trimmed row changes the bytes of the prompt prefix once, when it is trimmed.
 */
final class ToolResultTrim
{
    /** Characters kept from the head of a trimmed result. */
    public const HEAD_CHARS = 1000;

    /** Characters kept from the tail of a trimmed result. */
    public const TAIL_CHARS = 500;

    /** The placeholder line {@see trimmed()} writes past the placeholder threshold. */
    public const PLACEHOLDER = '[%s output of %d characters elided to save context]';

    /** Assistant rows at the end of the conversation whose results are never trimmed. */
    public const PROTECTED_ASSISTANT_ROWS = 3;

    /** Matches `compaction.keepRecent`: the turns the model reads whole. */
    public const DEFAULT_KEEP_USER_TURNS = 10;

    /** A result this short is never touched, so small sessions read exactly as before. */
    public const DEFAULT_MIN_CHARS = 4000;

    /** Off by default: the head and tail already bound every trimmed result. */
    public const DEFAULT_PLACEHOLDER_CHARS = 0;

    private function __construct(
        public readonly int $keepUserTurns,
        public readonly int $minChars,
        public readonly int $placeholderChars,
    ) {
    }

    /**
     * @param int $keepUserTurns    results inside this many recent user turns are never trimmed; 0 turns the trim off
     * @param int $minChars         a result this long or shorter is left whole
     * @param int $placeholderChars a result longer than this becomes the placeholder line; 0 never does
     *
     * @throws \InvalidArgumentException on a negative count or a non-positive minimum
     */
    public static function new(
        int $keepUserTurns = self::DEFAULT_KEEP_USER_TURNS,
        int $minChars = self::DEFAULT_MIN_CHARS,
        int $placeholderChars = self::DEFAULT_PLACEHOLDER_CHARS,
    ): self {
        if ($keepUserTurns < 0) {
            throw new \InvalidArgumentException(sprintf('keepUserTurns must be 0 (off) or more; got %d.', $keepUserTurns));
        }
        if ($minChars < 1) {
            throw new \InvalidArgumentException(sprintf('minChars must be at least 1; got %d.', $minChars));
        }
        if ($placeholderChars < 0) {
            throw new \InvalidArgumentException(sprintf('placeholderChars must be 0 (off) or more; got %d.', $placeholderChars));
        }

        return new self($keepUserTurns, $minChars, $placeholderChars);
    }

    /** Whether any result can be trimmed at all. */
    public function enabled(): bool
    {
        return $this->keepUserTurns > 0;
    }

    /**
     * The call ids of the tool results in $rows that may be trimmed.
     *
     * @param list<TypedMessage> $rows
     * @return array<string, true>
     */
    public function eligible(array $rows): array
    {
        if (!$this->enabled()) {
            return [];
        }

        $prompts = [];
        $assistants = [];
        $openers = [];
        foreach ($rows as $index => $row) {
            if (self::isPrompt($row)) {
                $prompts[] = $index;
            } elseif ($row instanceof AssistantMessage) {
                $assistants[] = $index;
                foreach ($row->toolCalls() ?? [] as $call) {
                    if ($call instanceof ToolCall) {
                        $openers[$call->id()] = $index;
                    }
                }
            }
        }

        // Fewer than the protected count of assistant rows means every one of
        // them is "the last three": nothing is old enough to trim.
        if (\count($assistants) <= self::PROTECTED_ASSISTANT_ROWS || \count($prompts) < 2) {
            return [];
        }
        $protectedFrom = $assistants[\count($assistants) - self::PROTECTED_ASSISTANT_ROWS];
        $firstTurnEnd = $prompts[1];
        $total = \count($prompts);

        $eligible = [];
        $seen = 0;
        foreach ($rows as $index => $row) {
            if (self::isPrompt($row)) {
                $seen++;
            }
            if (!$row instanceof ToolResultMessage || $index < $firstTurnEnd) {
                continue;
            }
            if ($total - $seen < $this->keepUserTurns) {
                continue;
            }
            $opener = $openers[$row->toolCallId()] ?? null;
            if ($opener === null || $opener >= $protectedFrom) {
                continue;
            }
            $eligible[$row->toolCallId()] = true;
        }

        return $eligible;
    }

    /**
     * $message with its content trimmed under the thresholds, or $message
     * itself when nothing about it changes. $toolName names the placeholder.
     */
    public function trimmed(ToolResultMessage $message, ?string $toolName = null): ToolResultMessage
    {
        if ($message->imageBytes() !== null || $message->documentBytes() !== null) {
            return $message;
        }

        $content = $message->content();
        $length = mb_strlen($content);
        if ($length <= $this->minChars) {
            return $message;
        }

        if ($this->placeholderChars > 0 && $length > $this->placeholderChars) {
            $text = sprintf(self::PLACEHOLDER, $toolName ?? 'tool', $length);
        } else {
            $text = HeadTailClip::apply($content, self::HEAD_CHARS, self::TAIL_CHARS);
            if ($text === $content) {
                return $message;
            }
        }

        return new ToolResultMessage($message->toolCallId(), $text, $message->isError());
    }

    /** A real user prompt: not a `<turn-context>` row and not a conversation summary. */
    private static function isPrompt(TypedMessage $row): bool
    {
        return $row instanceof UserMessage
            && !TurnContextBlock::isTurnContext($row)
            && !CompressionBlock::isSummaryRow($row);
    }
}
