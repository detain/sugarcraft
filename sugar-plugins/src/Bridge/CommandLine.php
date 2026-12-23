<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use SugarCraft\Core\Util\Sanitize;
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
 */
final class CommandLine
{
    /** The first line of a prompt of several texts. The host sees no command behind it, whatever they are. */
    private const TOGETHER = 'Messages sent together:';

    private function __construct()
    {
    }

    public static function is(string $text): bool
    {
        return self::isShell($text) || \preg_match('~^(?:/[^\s/]|mcp\s+auth(?:\s|$))~', self::asTheHostReads($text)) === 1;
    }

    /** A `!` line is one line: a pasted block that begins with `!` is prose to the host. */
    public static function isShell(string $text): bool
    {
        $text = self::asTheHostReads($text);
        $command = \trim(\substr($text, 1));

        return \str_starts_with($text, '!') && $command !== '' && \strpbrk($command, "\r\n") === false;
    }

    /**
     * Whether $text has to be a prompt of its own: a command, or what begins
     * like one, since that may be a slip.
     */
    public static function standsAlone(string $text): bool
    {
        return self::is($text) || \preg_match('~^[!/]~', self::asTheHostReads($text)) === 1;
    }

    /** @param non-empty-list<string> $texts as one prompt, which is no command if there are several */
    public static function together(array $texts): string
    {
        return \count($texts) === 1 ? $texts[0] : \implode("\n\n", [self::TOGETHER, ...$texts]);
    }

    /**
     * $text without what is gone before the host judges it: the fence deletes
     * Unicode tag characters, and the host trims a prompt and then deletes its
     * invisible formatting.
     */
    private static function asTheHostReads(string $text): string
    {
        return Sanitize::stripInvisibleFormatting(\trim(PromptFence::stripUnicodeTags($text)));
    }
}
