<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

/**
 * What a transcript row answers in a chat, as the `chatReply` field of its
 * `message.created` event.
 *
 * Only on a row that answers a chat's text or command and that the plugin
 * which carried it learns of in no other way: a `!` line's output, and what
 * became of a message that waited in the queue. Without the field the plugin
 * could not tell such a row from any other, and the room would see nothing.
 */
enum ChatReply: string
{
    /** The finished row of a `!` line, however it ended. */
    case ShellOutput = 'shell_output';

    /** The answer of a host command that the call which sent it did not return. */
    case CommandOutput = 'command_output';

    /** Why something was not done, said after the message had been taken. */
    case Refused = 'refused';

    /** The field of `message.created` that carries it. */
    public const FIELD = 'chatReply';

    /**
     * The extra fact of a row that answers text sent with $approval; none for
     * text that was no chat's.
     *
     * @return array<string, string>
     */
    public function facts(?ChatApproval $approval): array
    {
        return $approval === null ? [] : [self::FIELD => $this->value];
    }
}
