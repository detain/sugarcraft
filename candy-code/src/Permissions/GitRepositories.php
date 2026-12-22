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
 * these are ordinary files that a clone can bring along. Where this class is
 * not as exact as git it must take more for a repository, never less.
 */
final class GitRepositories
{
    /** At most this many directories are looked at for one line. */
    private const MAX_DIRECTORIES = 500;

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
        $own = self::used($root, false);
        if ($own !== null) {
            return !PathJail::within($used, $own);
        }

        // A project that is itself a repository without a work tree. What lies
        // in it can be another one.
        return $used !== self::used($root, true);
    }

    /**
     * Can `cd` with these operands, from $root, in any order and more than once
     * as in a loop, lead to a directory where git would use another repository?
     * Yes also for an operand nobody can read and for too many directories.
     *
     * @param list<string> $operands
     */
    public static function foreignIsReachable(array $operands, string $root): bool
    {
        if (($operands[0] ?? '') === '-') {
            return true; // where the shell was before this line
        }
        $open = [self::lexical($root)];
        $seen = array_fill_keys($open, true);
        $home = (string) getenv('HOME');
        while ($open !== []) {
            $from = array_pop($open);
            $physical = realpath($from);
            if ($physical === false || self::isForeign($physical, $root)) {
                return true;
            }
            foreach ($operands as $operand) {
                // Back to where the line has been, when it has been anywhere else.
                if ($operand === '-' && \count($seen) > 1) {
                    continue;
                }
                if ($operand === '-' || str_contains($operand, "\0")
                    || preg_match('#^~[^/]#', $operand) === 1 || ($home === '' && str_starts_with($operand, '~'))
                    || ((string) getenv('CDPATH') !== '' && preg_match('#^(?:/|~|\.\.?(?:/|$))#', $operand) !== 1)) {
                    return true;
                }
                $targets = [str_starts_with($operand, '/') ? $operand : $from . '/' . $operand];
                if (str_starts_with($operand, '~')) {
                    $targets[] = $home . substr($operand, 1);
                }
                foreach ($targets as $target) {
                    // Bash counts a `..` from the name of a link, `cd -P` from where it led.
                    foreach ([self::lexical($target), realpath($target)] as $directory) {
                        if ($directory === false || isset($seen[$directory]) || !is_dir($directory)) {
                            continue;
                        }
                        if (\count($seen) >= self::MAX_DIRECTORIES) {
                            return true;
                        }
                        $seen[$directory] = true;
                        $open[] = $directory;
                    }
                }
            }
        }

        return false;
    }

    /** $path with its `.` and `..` taken by name, the links in it left alone. */
    private static function lexical(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return '/' . implode('/', $segments);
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
            // To git a HEAD that links to a missing `refs/heads/x` is a branch
            // without commits, and objects need not be a directory, or be here
            // at all when the environment or `commondir` says where they are.
            if ($bare && (is_link($prefix . '/HEAD') || file_exists($prefix . '/HEAD'))
                && (file_exists($prefix . '/objects') || file_exists($prefix . '/refs') || file_exists($prefix . '/commondir'))) {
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
