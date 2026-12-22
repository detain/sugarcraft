<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * How much disk one kept worktree takes.
 *
 * Measured once, when the tree is left, and remembered in the registry: the
 * launch that adds the figures up must not walk gigabytes of checkouts.
 */
final class WorktreeFootprint
{
    /** Kept trees above this together are worth one line at launch. */
    public const NOTICE_BYTES = 5 * 1024 ** 3;

    /** Entries looked at per tree; a larger tree reports what was counted so far. */
    private const MAX_ENTRIES = 300_000;

    private function __construct()
    {
    }

    /**
     * The disk space under $path in bytes, links not followed and unreadable
     * directories skipped, so the answer is a lower bound.
     */
    public static function measure(string $path, int $maxEntries = self::MAX_ENTRIES): int
    {
        $bytes = 0;
        $seen = 0;
        $pending = [$path];
        while (($directory = array_pop($pending)) !== null) {
            $handle = @opendir($directory);
            if ($handle === false) {
                continue;
            }
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (++$seen > $maxEntries) {
                    closedir($handle);

                    return $bytes;
                }
                $stat = @lstat($directory . '/' . $entry);
                if ($stat === false) {
                    continue;
                }
                // Allocated blocks where the platform reports them; Windows
                // answers -1 and the length stands in.
                $bytes += $stat['blocks'] >= 0 ? $stat['blocks'] * 512 : $stat['size'];
                if (($stat['mode'] & 0o170000) === 0o040000) {
                    $pending[] = $directory . '/' . $entry;
                }
            }
            closedir($handle);
        }

        return $bytes;
    }
}
