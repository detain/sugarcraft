<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Attachment;
use SugarCraft\Code\Context\PromptFence;
use SugarCraft\Code\Message;

/**
 * What a chat's sender put into words the host says itself: the result of
 * their `!` line, the answer to their command, the name of their file. A chat
 * plugin escapes a prompt, but these it can't: a shell needs the line as it
 * was typed, and the output is not there yet. So the history has them escaped,
 * and what is announced to the chat stays as it is.
 */
final class ChatRow
{
    private function __construct()
    {
    }

    /** $row as the history keeps it: escaped if the model reads it and a chat's sender caused it. */
    public static function kept(Message $row, ?ChatApproval $approval): Message
    {
        return $approval === null || $row->uiOnly ? $row : $row->withContent(PromptFence::escape($row->content));
    }

    /**
     * Every wire names an attachment to the model.
     *
     * @param list<Attachment> $attachments
     * @return list<Attachment>
     */
    public static function attachments(array $attachments, ?ChatApproval $approval): array
    {
        return $approval === null ? $attachments : self::named($attachments, PromptFence::escape(...));
    }

    /**
     * $attachments under the names $name makes of theirs.
     *
     * @param list<Attachment> $attachments
     * @param \Closure(string): string $name
     * @return list<Attachment>
     */
    public static function named(array $attachments, \Closure $name): array
    {
        return array_map(
            static fn (Attachment $one): Attachment => new Attachment($name($one->path), $one->type, $one->data, $one->mimeType, $one->skill),
            $attachments,
        );
    }
}
