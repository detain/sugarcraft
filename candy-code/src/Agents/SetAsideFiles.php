<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * The files a removed worktree held that exist nowhere else, kept in the run's
 * scratch directory under `worktree-files/` at their old relative paths, with
 * a note beside them that says which branch and commit the tree stood on.
 *
 * They are the only copy, so nothing here deletes one: they stay until a
 * resume of the run puts them back or the user removes them. The scratch sweep
 * passes over a directory that {@see holds()} some.
 *
 * The note is written before the first file moves, so a process that dies
 * halfway leaves files that can be put back.
 */
final class SetAsideFiles
{
    public const DIRECTORY = 'worktree-files';

    public const MAX_FILE_BYTES = 1024 * 1024;

    public const MAX_TOTAL_BYTES = 10 * 1024 * 1024;

    private const NOTE = 'worktree-files.json';

    private function __construct()
    {
    }

    /** Whether the scratch directory $scratch holds files of a removed worktree. */
    public static function holds(string $scratch): bool
    {
        return file_exists($scratch . '/' . self::DIRECTORY);
    }

    /**
     * What was noted about the removed worktree, or null when none was.
     *
     * @return array{branch: string, tip: string, bytes: int}|null
     */
    public static function note(string $scratch): ?array
    {
        $note = json_decode((string) @file_get_contents($scratch . '/' . self::NOTE), true);

        return \is_array($note) && \is_string($note['branch'] ?? null) && \is_string($note['tip'] ?? null) && \is_int($note['bytes'] ?? null)
            ? ['branch' => $note['branch'], 'tip' => $note['tip'], 'bytes' => $note['bytes']]
            : null;
    }

    /**
     * Note the tree and move $files out of it. Answers false, with every file
     * back in place, when there is already a set, a file is too large, they
     * are too large together, or something could not be written or moved.
     *
     * @param list<string> $files paths relative to $tree
     */
    public static function move(string $tree, array $files, string $scratch, string $branch, string $tip): bool
    {
        if (self::holds($scratch)) {
            return false;
        }
        $total = 0;
        foreach ($files as $file) {
            $stat = @lstat($tree . '/' . $file);
            if ($stat === false || $stat['size'] > self::MAX_FILE_BYTES) {
                return false;
            }
            $total += $stat['size'];
        }
        $note = json_encode(['branch' => $branch, 'tip' => $tip, 'bytes' => $total], \JSON_THROW_ON_ERROR);
        if ($total > self::MAX_TOTAL_BYTES || @file_put_contents($scratch . '/' . self::NOTE, $note) !== \strlen($note)) {
            return false;
        }
        foreach ($files as $file) {
            if (!self::rename($tree . '/' . $file, $scratch . '/' . self::DIRECTORY . '/' . $file)) {
                self::restore($tree, $scratch);

                return false;
            }
        }

        return true;
    }

    /**
     * Put the files back into $tree and drop the note. Answers false when one
     * had to stay behind, because the tree has something else at its place or
     * it could not be moved; the note then stays as well.
     */
    public static function restore(string $tree, string $scratch): bool
    {
        if (!self::moveInto($scratch . '/' . self::DIRECTORY, $tree)) {
            return false;
        }
        @unlink($scratch . '/' . self::NOTE);

        return true;
    }

    /** Move everything below $from to the same place below $to, over nothing; whether $from is gone. */
    public static function moveInto(string $from, string $to): bool
    {
        if (!is_dir($from) || is_link($from)) {
            return !file_exists($from) && !is_link($from);
        }
        $all = true;
        foreach (array_diff(@scandir($from) ?: [], ['.', '..']) as $name) {
            [$source, $target] = [$from . '/' . $name, $to . '/' . $name];
            $moved = is_dir($source) && !is_link($source) ? self::moveInto($source, $target) : self::rename($source, $target);
            $all = $moved && $all;
        }

        return $all && @rmdir($from);
    }

    /** Never over something that is already there. */
    private static function rename(string $from, string $to): bool
    {
        return !file_exists($to) && !is_link($to)
            && (is_dir(\dirname($to)) || @mkdir(\dirname($to), 0o700, true) || is_dir(\dirname($to)))
            && @rename($from, $to);
    }
}
