<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util;

/**
 * Whether this host's POSIX permission bits mean anything.
 *
 * On Windows `fileperms()` is synthetic: every directory reads `040777` and
 * every writable file `0100666`, and `chmod($f, 0600)` only toggles the
 * read-only attribute, so the same `0100666` reads back. A gate that refuses
 * group/world bits therefore refuses EVERY Windows path, a fail-closed that
 * made candy-code refuse to launch at all ("cannot be established as yours").
 *
 * Every mode-bit gate asks this first and skips only its mode clause when it
 * answers false; type checks (symlink, regular file, directory) and owner
 * checks stay as they were. Owner-only access on Windows is the profile ACL's
 * job: the user's home and temp trees are private by default. Enforcing it
 * here would mean reading ACLs (GetSecurityInfo), not `fileperms()`.
 *
 * Original work: no upstream counterpart.
 */
final class FileMode
{
    private static ?bool $override = null;

    /** True when `fileperms()`/`lstat()` mode bits reflect real access control. */
    public static function enforced(): bool
    {
        return self::$override ?? \DIRECTORY_SEPARATOR !== '\\';
    }

    /**
     * Whether this process may look inside the directory $dir.
     *
     * Where mode bits are enforced that is the search (`x`) bit, which
     * `is_executable()` reads. On Windows `is_executable()` answers by file
     * EXTENSION (`.exe`, `.bat`, ...), so it is false for every directory, and
     * a gate built on it refused every directory there. The Windows question is
     * answered by the ACL instead: a directory this process may list is one it
     * can see into, and one whose ACL denies listing fails `opendir()`, so the
     * gate stays closed on a real denial.
     */
    public static function searchable(string $dir): bool
    {
        if (!\is_dir($dir)) {
            return false;
        }

        if (self::enforced()) {
            return \is_executable($dir);
        }

        $handle = @\opendir($dir);
        if ($handle === false) {
            return false;
        }
        \closedir($handle);

        return true;
    }

    /**
     * Pin the answer for a test (null restores host detection), so the
     * Windows arm of a gate is exercised on a POSIX CI runner and vice versa.
     *
     * @internal test seam; production code never calls this.
     */
    public static function overrideForTests(?bool $enforced): void
    {
        self::$override = $enforced;
    }
}
