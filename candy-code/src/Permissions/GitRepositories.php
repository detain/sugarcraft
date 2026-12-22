<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Tools\Sandbox\JailPaths;
use SugarCraft\Core\Util\PathJail;

/**
 * Whose configuration git obeys in a directory of the project.
 *
 * A repository can name programs in its configuration (`core.fsmonitor`,
 * `diff.external`), and even `git status` runs them. The project's own
 * repository is the user's to trust. Another one is not: git takes any
 * directory with a `HEAD`, `objects` and `refs` in it for a repository, and
 * these are ordinary files that a clone can bring along.
 */
final class GitRepositories
{
    private function __construct()
    {
    }

    /**
     * Would git, started in $directory, use another repository than the one the
     * project at $root belongs to? Its linked worktrees and submodules keep
     * their git directory inside the project's, and are its own.
     */
    public static function isForeign(string $directory, string $root): bool
    {
        $used = self::used($directory, true);
        if ($used === null) {
            return false;
        }
        // A project that is itself a repository without a work tree.
        $own = self::used($root, false) ?? self::used($root, true);

        return $own === null || !PathJail::within($used, $own);
    }

    /**
     * The git directory git finds from $directory upwards, the shared one for a
     * linked worktree, or null when there is none.
     *
     * @param bool $bare whether a directory that is a git directory itself counts
     */
    private static function used(string $directory, bool $bare): ?string
    {
        $level = JailPaths::normalise($directory);
        while (true) {
            $prefix = rtrim($level, '/');
            if (file_exists($prefix . '/.git')) {
                return self::behind($prefix);
            }
            if ($bare && file_exists($prefix . '/HEAD')
                && (is_dir($prefix . '/objects') || file_exists($prefix . '/commondir'))) {
                return $level;
            }
            $parent = \dirname($level);
            if ($level === '' || $parent === $level) {
                return null;
            }
            $level = $parent;
        }
    }

    /** The git directory the `.git` in $directory is or names. */
    private static function behind(string $directory): string
    {
        $known = array_key_last(JailPaths::gitDirs($directory === '' ? '/' : $directory));
        if ($known !== null) {
            return $known;
        }
        // A submodule's `.git` names its directory, which does not name it back.
        $text = @file_get_contents($directory . '/.git', length: 4096);
        $named = preg_match('/^gitdir:\s*(.+)$/m', (string) $text, $match) === 1 ? trim($match[1]) : '.git';

        return JailPaths::normalise(str_starts_with($named, '/') ? $named : $directory . '/' . $named);
    }
}
