<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use SugarCraft\Code\Tools\Sandbox\JailPaths;

/**
 * The commit a checkout is on, read from git's own files: for a caller that
 * cannot wait for a git process.
 */
final class GitHead
{
    /** A ref file is one line; packed-refs grows with the repository. */
    private const REF_MAX_BYTES = 4096;

    private const PACKED_MAX_BYTES = 4 * 1024 * 1024;

    private function __construct()
    {
    }

    /**
     * The full object id at the HEAD of the checkout whose top directory is
     * $root, a linked worktree included, or null when it cannot be read there.
     */
    public static function of(string $root): ?string
    {
        // A linked worktree has its own HEAD, and its branches in the common directory.
        $dirs = array_keys(JailPaths::gitDirs($root));
        if ($dirs === []) {
            return null;
        }
        $head = trim((string) @file_get_contents($dirs[0] . '/HEAD', length: self::REF_MAX_BYTES));
        if (preg_match('~^ref: (refs/[^\s\\\\]+)$~D', $head, $m) !== 1) {
            return self::objectId($head);
        }
        if (str_contains($m[1], '..')) {
            return null;
        }
        foreach ($dirs as $dir) {
            $loose = self::objectId(trim((string) @file_get_contents($dir . '/' . $m[1], length: self::REF_MAX_BYTES)));
            if ($loose !== null) {
                return $loose;
            }
        }
        $packed = (string) @file_get_contents($dirs[\count($dirs) - 1] . '/packed-refs', length: self::PACKED_MAX_BYTES);

        return preg_match('~^([0-9a-f]+) ' . preg_quote($m[1], '~') . '$~m', $packed, $line) === 1 ? self::objectId($line[1]) : null;
    }

    private static function objectId(string $text): ?string
    {
        return preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $text) === 1 ? $text : null;
    }
}
