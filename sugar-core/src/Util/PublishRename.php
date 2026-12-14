<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util;

/**
 * The second chance a publish rename gets on Windows.
 *
 * MoveFileEx refuses to replace a file that another handle holds open
 * without FILE_SHARE_DELETE, and PHP's own readers (file_get_contents,
 * fopen) open without it. Measured on Windows 11 / PHP 8.4: rename() over a
 * target held by fopen($target, 'rb') fails "Access is denied (code: 5)"
 * and succeeds once the reader closes. A reader holds the file for
 * milliseconds, so a short bounded retry turns a sporadic write failure
 * (a TUI and a `serve` sharing one store) into a short wait. POSIX rename
 * never fails that way, so there it answers false at once.
 */
final class PublishRename
{
    /** Backoff before each retry, in microseconds (about 0.6 s in all). */
    private const BACKOFF_MICROSECONDS = [5_000, 10_000, 20_000, 40_000, 80_000, 160_000, 300_000];

    private function __construct()
    {
    }

    /**
     * Retry a rename() that just failed; true once it succeeds. Call it
     * only after the first attempt failed, as `!@rename(...) && !retry(...)`.
     */
    public static function retry(string $from, string $to): bool
    {
        if (\DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }
        foreach (self::BACKOFF_MICROSECONDS as $wait) {
            if (!\is_file($from)) {
                return false;
            }
            \usleep($wait);
            if (@\rename($from, $to)) {
                return true;
            }
        }

        return false;
    }
}
