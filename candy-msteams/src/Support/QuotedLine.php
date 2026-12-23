<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

use CandyCode\Bundles\MsTeams\Lang;

/**
 * What somebody else wrote, as the one line of the prompt that says so.
 *
 * The model reads each line that opens with a name as that person's words. With a line break in
 * the text, or a colon in the name, one person could write a line for another.
 */
final class QuotedLine
{
    public const MAX_NAME = 64;

    /** What breaks a line, controls the terminal or turns the reading direction. */
    private const BREAKS = '/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u';

    /** The colon and the characters that look like one. */
    private const COLONS = '/[:\x{02D0}\x{02F8}\x{05C3}\x{2236}\x{A789}\x{FE13}\x{FE30}\x{FE55}\x{FF1A}]+/u';

    public static function of(string $author, string $text): string
    {
        $author = (string) \preg_replace(self::COLONS, ' ', (string) \preg_replace('/\p{C}+/u', ' ', self::oneLine($author)));
        $author = \trim(\mb_substr(\trim((string) \preg_replace('/\p{Z}+/u', ' ', $author)), 0, self::MAX_NAME));

        return ($author === '' ? Lang::t('channels.msteams.quote.someone') : $author) . ': ' . self::oneLine($text);
    }

    private static function oneLine(string $text): string
    {
        return \trim((string) \preg_replace(self::BREAKS, ' ', \mb_scrub($text, 'UTF-8')));
    }
}
