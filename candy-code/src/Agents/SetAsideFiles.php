<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

/**
 * The files a removed worktree held that exist nowhere else, kept in one place
 * per run ({@see WorktreeManager::setAsideBasePath()}) under `worktree-files/`
 * at their old relative paths, with a note beside them that says which branch
 * and commit the tree stood on.
 *
 * They are the only copy, so nothing here deletes one: they stay until a
 * resume of the run puts them back or the user removes them.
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

    /** Whether $place holds files of a removed worktree. */
    public static function holds(string $place): bool
    {
        return file_exists($place . '/' . self::DIRECTORY);
    }

    /** When the note was written, or null when there is none. */
    public static function notedAt(string $place): ?int
    {
        clearstatcache(true, $place . '/' . self::NOTE);
        $at = @filemtime($place . '/' . self::NOTE);

        return $at === false ? null : $at;
    }

    /**
     * What was noted about the removed worktree, or null when none was.
     *
     * `rebuildable` names the directories that went with the tree because a
     * command can build them again; what was changed in them is gone.
     *
     * @return array{branch: string, tip: string, bytes: int, rebuildable: list<string>}|null
     */
    public static function note(string $place): ?array
    {
        $note = json_decode((string) @file_get_contents($place . '/' . self::NOTE), true);

        return \is_array($note) && \is_string($note['branch'] ?? null) && \is_string($note['tip'] ?? null) && \is_int($note['bytes'] ?? null)
            ? [
                'branch' => $note['branch'],
                'tip' => $note['tip'],
                'bytes' => $note['bytes'],
                'rebuildable' => array_values(array_filter(\is_array($note['rebuildable'] ?? null) ? $note['rebuildable'] : [], \is_string(...))),
            ]
            : null;
    }

    /**
     * Note the tree and move $files out of it. Answers false, with every file
     * back in place, when there is already a set, a file is too large, they
     * are too large together, or something could not be written or moved.
     *
     * @param list<string> $files       paths relative to $tree
     * @param list<string> $rebuildable what goes with the tree and is only noted
     */
    public static function move(string $tree, array $files, string $place, string $branch, string $tip, array $rebuildable = []): bool
    {
        if (self::holds($place)) {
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
        $note = json_encode(
            ['branch' => $branch, 'tip' => $tip, 'bytes' => $total, 'rebuildable' => $rebuildable],
            // A directory's name is any bytes, and here it is only shown.
            \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE,
        );
        if ($total > self::MAX_TOTAL_BYTES
            || (!is_dir($place) && !@mkdir($place, 0o700, true) && !is_dir($place))
            || @file_put_contents($place . '/' . self::NOTE, $note) !== \strlen($note)
        ) {
            return false;
        }
        foreach ($files as $file) {
            if (!self::rename($tree . '/' . $file, $place . '/' . self::DIRECTORY . '/' . $file)) {
                self::restore($tree, $place);

                return false;
            }
        }

        return true;
    }

    /**
     * Put the files back into $tree and drop the note, and $place when
     * nothing else is in it. Answers false when one
     * had to stay behind, because the tree has something else at its place or
     * it could not be moved; the note then stays as well.
     */
    public static function restore(string $tree, string $place): bool
    {
        if (!self::moveInto($place . '/' . self::DIRECTORY, $tree)) {
            return false;
        }
        self::forget($place);

        return true;
    }

    /** Drop the note, and $place when nothing else is in it. */
    public static function forget(string $place): void
    {
        @unlink($place . '/' . self::NOTE);
        @rmdir($place);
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
