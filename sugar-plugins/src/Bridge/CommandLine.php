<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use SugarCraft\Plugins\Support\PromptFence;

/**
 * Whether the host may take a message for a command: a `!` line, which it runs
 * in a shell, or a slash command.
 *
 * It does so by how the text begins, and takes the rest literally. So a
 * bridge sends a command on its own: with other people's words in front of it
 * it would be a question to the model, and with changed characters in it
 * another command than the one that was typed.
 *
 * Only the host knows its command files, so this counts whatever could name
 * one: `/etc/hosts is wrong` is a command here, and prose to most hosts.
 * Unicode tag characters don't count, because the fence deletes them before
 * the host sees the text.
 */
final class CommandLine
{
    private function __construct()
    {
    }

    public static function is(string $text): bool
    {
        $text = PromptFence::stripUnicodeTags($text);

        return self::isShell($text) || \preg_match('~^(?:/[^\s/]|mcp\s+auth(?:\s|$))~', $text) === 1;
    }

    /** A `!` line is one line: a pasted block that begins with `!` is prose to the host. */
    public static function isShell(string $text): bool
    {
        $text = PromptFence::stripUnicodeTags($text);
        $command = \trim(\substr($text, 1));

        return \str_starts_with($text, '!') && $command !== '' && \strpbrk($command, "\r\n") === false;
    }

    /**
     * Whether $before and $text may go to the host as one prompt. A text that
     * begins like a command never may, also where it is none by itself: the
     * host trims what follows a lone `!`, so the next text would be run.
     */
    public static function joins(string $before, string $text): bool
    {
        foreach ([$before, $text] as $one) {
            if (\preg_match('~^[!/]~', PromptFence::stripUnicodeTags($one)) === 1 || self::is($one)) {
                return false;
            }
        }

        return !self::is($before . "\n\n" . $text);
    }
}
