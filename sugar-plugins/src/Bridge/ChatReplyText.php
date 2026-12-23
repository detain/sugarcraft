<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use SugarCraft\Plugins\Host\ChatReply;

/**
 * An answer of the host, given at once or late (see {@see ChatReply}), as the text a chat gets. A
 * refusal is no such answer: it quotes the sender and goes out literally.
 *
 * A shell command prints what it likes, so its row goes out as one code block that nothing in it
 * can close. A direction mark in it is written out, since it would show the text in another order.
 * Long output is cut here: whole, it would fill a room with dozens of messages.
 */
final class ChatReplyText
{
    public const MAX_CHARS = 4000;

    public const MAX_LINES = 40;

    /**
     * @param \Closure(int, int): string $cutNote the line under a cut text, given the characters shown and in all
     *
     * @return string empty when there is nothing to show
     */
    public static function of(ChatReply $kind, string $content, TextGuard $safety, \Closure $cutNote): string
    {
        // Secrets go before the cut, which could leave half of one standing, and after the control
        // characters, which could hide one from the match.
        $text = \str_replace("\r\n", "\n", \mb_scrub($content, 'UTF-8'));
        $text = \trim($safety->outbound((string) \preg_replace('/[^\P{Cc}\n\t]+/u', '', $text)), "\n");
        if (\trim($text) === '') {
            return '';
        }
        $text = (string) \preg_replace_callback(
            '/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',
            static fn (array $mark): string => \sprintf('\u%04x', \mb_ord($mark[0], 'UTF-8')),
            $text,
        );

        $shown = \rtrim(\mb_substr(\implode("\n", \array_slice(\explode("\n", $text), 0, self::MAX_LINES)), 0, self::MAX_CHARS));
        $isCut = $shown !== \rtrim($text);
        $body = $kind === ChatReply::ShellOutput ? self::codeBlock($shown) : $shown;
        if (!$isCut) {
            return $body;
        }

        return $body . "\n" . $cutNote(\mb_strlen($shown), \mb_strlen($text));
    }

    /** $text in a fence. A zero-width space splits every run of three backticks, the only thing that ends one. */
    private static function codeBlock(string $text): string
    {
        return "```\n" . \preg_replace('/`(?=``)/', "`\u{200B}", $text) . "\n```";
    }
}
