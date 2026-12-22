<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workspace;

/**
 * What stands on disk where a restore is about to write, and that no snapshot
 * of the files as they are now would hold: a file that has become ignored,
 * excluded or too large since the checkpoint, one a nested repository has
 * grown around, a directory in a file's place, or a file in a directory's.
 * To a comparison of snapshots each of them looks deleted, and a restore that
 * believed it would write over the only copy.
 *
 * They are saved by name, past the limits a turn's snapshot keeps to, since
 * only a restore that touches them asks. The limits here are wide enough for
 * a file that outgrew those, and stop a restore from copying a whole
 * dependency tree or disk image into the repository: past them, and for what
 * git cannot record at all, the answer is the reason to refuse the restore.
 */
final class UnrecordedFiles
{
    public const MAX_FILES = 1000;

    /** All of them together. */
    public const MAX_BYTES = 50 * 1024 * 1024;

    /** Paths a refusal names before it counts the rest. */
    public const NAMED = 5;

    private function __construct()
    {
    }

    /**
     * The files to save besides, as paths below $workTree, or why they cannot be.
     *
     * @param list<array{0: string, 1: string}> $changes `[status, path]` from the
     *        tree to be restored to the one a snapshot would record now
     * @return list<string>|string
     */
    public static function among(string $workTree, array $changes): array|string
    {
        $recorded = [];
        foreach ($changes as [$status, $path]) {
            if ($status === 'A') {
                $recorded[$path] = true;
            }
        }

        $files = [];
        $refused = [];
        $bytes = 0;
        $tooMuch = false;
        foreach ($changes as [$status, $path]) {
            if ($status !== 'D' && $status !== 'T') {
                continue;
            }
            $at = self::standingAt($workTree, $path);
            // A recorded file that only changed its type stands in the snapshot itself.
            if ($at === null || ($status === 'T' && !self::isDirectory($workTree . '/' . $at))) {
                continue;
            }
            foreach (self::filesOf($workTree, $at) as $file) {
                if (isset($recorded[$file]) || isset($files[$file])) {
                    continue;
                }
                $full = $workTree . '/' . $file;
                $bytes += is_link($full) ? 0 : (int) @filesize($full);
                $over = \count($files) >= self::MAX_FILES || $bytes > self::MAX_BYTES;
                if ($over || !self::recordable($full, $file)) {
                    $tooMuch = $tooMuch || $over;
                    $refused[$at] = true;
                    break;
                }
                $files[$file] = true;
            }
        }

        return $refused === []
            ? array_map(strval(...), array_keys($files))
            : 'these are in the way and cannot be saved first: ' . self::named(array_map(strval(...), array_keys($refused)))
                . ($tooMuch ? \sprintf(' (more than the %s files or %d MB that are saved for one restore)', number_format(self::MAX_FILES), self::MAX_BYTES >> 20) : '');
    }

    /**
     * $paths for a person to read, the first few by name.
     *
     * @param list<string> $paths
     */
    public static function named(array $paths): string
    {
        $more = \count($paths) - self::NAMED;

        return implode(', ', \array_slice($paths, 0, self::NAMED)) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }

    /**
     * What occupies $path: itself, or the first of its directories that is a
     * file or a link by now. Null when nothing does.
     */
    private static function standingAt(string $workTree, string $path): ?string
    {
        $at = '';
        foreach (explode('/', $path) as $segment) {
            $at .= ($at === '' ? '' : '/') . $segment;
            $full = $workTree . '/' . $at;
            if (!is_link($full) && !file_exists($full)) {
                return null;
            }
            if (!self::isDirectory($full)) {
                return $at;
            }
        }

        return $at;
    }

    /**
     * $at, or every file below it when it is a directory; an unreadable
     * directory is named itself, which nothing can record.
     *
     * @return iterable<string>
     */
    private static function filesOf(string $workTree, string $at): iterable
    {
        $full = $workTree . '/' . $at;
        if (!self::isDirectory($full)) {
            yield $at;

            return;
        }
        $entries = @scandir($full);
        if ($entries === false) {
            yield $at;

            return;
        }
        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                yield from self::filesOf($workTree, $at . '/' . $entry);
            }
        }
    }

    /** Whether git can hold $path: nothing of a repository's own, and no socket or pipe. */
    private static function recordable(string $full, string $path): bool
    {
        return !\in_array('.git', explode('/', $path), true)
            && (is_link($full) || (is_file($full) && is_readable($full)));
    }

    private static function isDirectory(string $full): bool
    {
        return is_dir($full) && !is_link($full);
    }
}
