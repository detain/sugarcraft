<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use SugarCraft\Core\Util\Sanitize;

/**
 * Cuts a name somebody else chose down to one short, visible line.
 *
 * A display name reaches chat replies, the transcript and the model, so it must
 * not carry a line break, an escape sequence or invisible characters.
 */
final class OneLine
{
    /** The cleaned text, which is '' when nothing visible is left. */
    public static function of(string $text, int $maxCharacters): string
    {
        $text = Sanitize::untrusted(\mb_scrub($text, 'UTF-8'));
        $text = (string) \preg_replace('/[\s\p{Z}]+/u', ' ', $text);
        $text = (string) \preg_replace('/\p{C}+/u', '', $text);
        // Removing an invisible character can leave two spaces side by side.
        $text = \trim((string) \preg_replace('/ {2,}/', ' ', $text));

        return \rtrim(\mb_substr($text, 0, $maxCharacters, 'UTF-8'));
    }
}
