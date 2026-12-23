<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Host;

/**
 * Why a transcript row is an answer the chat still has to see.
 *
 * The host puts the word on `message.created` as `chatReply` when a message from the chat was
 * taken first and answered later, so no return value carried the answer. A row without it belongs
 * to the transcript alone.
 */
enum ChatReply: string
{
    /** The finished row of a `!` line, however the command ended. */
    case ShellOutput = 'shell_output';

    /** The answer of a host command that waited in the queue. */
    case CommandOutput = 'command_output';

    /** The host's sentence for a message it took and then refused. */
    case Refused = 'refused';

    /** @param array<string,mixed> $row a `message.created` payload */
    public static function on(array $row): ?self
    {
        $word = $row['chatReply'] ?? null;

        return \is_string($word) ? self::tryFrom($word) : null;
    }
}
