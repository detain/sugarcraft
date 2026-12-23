<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Support;

/**
 * Text as Discord shows it when nothing in it is markup.
 *
 * A backslash takes the meaning from the character behind it and is not shown. The colon and the
 * dot count too: they carry bare links, invites, emoji and list numbers.
 */
final class LiteralText
{
    public static function of(string $text): string
    {
        return (string) \preg_replace('/[\\\\`*_~|<>#@\[\]():.+-]/', '\\\\$0', $text);
    }
}
