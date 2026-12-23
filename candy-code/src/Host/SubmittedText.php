<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Core\Util\Sanitize;

/**
 * What the host reads of a submitted text, before it judges whether that is a
 * shell line, a command or a prompt. Who decides that ahead of the host, as a
 * chat bridge does, has to read the text the same way.
 */
final class SubmittedText
{
    private function __construct()
    {
    }

    /**
     * @param int $removed Out: how many invisible characters were deleted.
     * @param-out int $removed
     */
    public static function read(string $text, ?int &$removed = null): string
    {
        return Sanitize::stripInvisibleFormatting(trim($text), $removed);
    }
}
