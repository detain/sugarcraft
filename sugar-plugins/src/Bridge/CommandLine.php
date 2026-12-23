<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

/**
 * Whether the host takes a message for a command: a `!` line, which it runs
 * in a shell, or a slash command.
 *
 * It does so by how the text begins, and takes the rest literally. So a
 * bridge sends a command on its own: with other people's words in front of it
 * it would be a question to the model, and with changed characters in it
 * another command than the one that was typed.
 */
final class CommandLine
{
    private function __construct()
    {
    }

    public static function is(string $text): bool
    {
        return self::isShell($text) || \preg_match('~^/\p{L}[\p{L}\p{M}\p{N}_:-]*(?=\s|$)~u', $text) === 1;
    }

    /** A `!` line is one line: a pasted block that begins with `!` is prose to the host. */
    public static function isShell(string $text): bool
    {
        return \str_starts_with($text, '!') && \trim(\substr($text, 1)) !== '' && \strpbrk(\trim(\substr($text, 1)), "\r\n") === false;
    }
}
