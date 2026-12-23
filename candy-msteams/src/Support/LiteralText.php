<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Support;

/**
 * Text as Teams shows it when nothing in it is markup.
 *
 * Teams documents no way to escape a character in markdown, so such text is sent in the `plain`
 * format, which it shows raw. A client may still turn an address into a link by itself; a
 * zero-width space in each keeps it from being one. A command in backticks is there to be copied,
 * so only what is surely an address is broken in it, and `README.md` stays as it is.
 */
final class LiteralText
{
    /** The key a face reads the format from, in the reply address of the one message. */
    public const FORMAT = 'textFormat';

    public static function of(string $text): string
    {
        $text = (string) \preg_replace(['~:(?=//)~', '/\bwww\.(?=\S)/i'], [":\u{200B}", "\$0\u{200B}"], $text);

        return (string) \preg_replace('/`[^`]*`(*SKIP)(*FAIL)|(?<=[\p{L}\p{N}])\.(?=\p{L}{2})/u', ".\u{200B}", $text);
    }

    /**
     * @param array<string,mixed> $ref
     *
     * @return array<string,mixed>
     */
    public static function address(array $ref): array
    {
        return [self::FORMAT => 'plain'] + $ref;
    }
}
