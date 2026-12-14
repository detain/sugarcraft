<?php

declare(strict_types=1);

namespace SugarCraft\Code\Session;

use SugarCraft\Code\Support\PrivateDir;

/**
 * The judgment half of session store housekeeping: is the configured active
 * session directory actually usable, and if not, WHY — in one honest sentence.
 *
 * Housekeeping runs against a directory chosen from configuration (the store
 * lives beside the lock directory that {@see EnhancedSessionStore::lockDirectory()}
 * derives from it), and it deliberately never fails a launch over its own
 * business. A refusal here is therefore a returned diagnostic, not a thrown
 * exception: the caller announces and skips, exactly as the Bootstrap call
 * sites already treat their `pruneEmptySessions()` legs ("Housekeeping only;
 * a launch never fails over it").
 *
 * This class JUDGES and never REPAIRS. It creates nothing, chmods nothing, and
 * follows no symlink — a directory the operator tightened (0600, say) is ours
 * and stays exactly as found; a directory that grants access beyond its owner
 * is refused with the mode named, and fixing it is the operator's call, not a
 * housekeeping sweep's. {@see PrivateDir} is the minting half of the same
 * discipline (create-and-verify exactly 0700); the 0700 home an
 * {@see PrivateDir::ensure()} produces passes this check by construction, and
 * the check is the READ-side question that does not need the create side.
 *
 * `lstat()`, never `stat()`/`is_dir()`: a planted symlink must read as what it
 * is and be refused, not followed. The stat cache is cleared on every call so
 * an operator's `chmod` between housekeeping passes is seen.
 */
final class Housekeeping
{
    /** The mode a session home is minted at — see {@see PrivateDir::MODE}. */
    public const PRIVATE_MODE = 0o700;

    private const TYPE_MASK = 0o170000;

    private const TYPE_DIRECTORY = 0o040000;

    private const TYPE_SYMLINK = 0o120000;

    /** Group or world access bits; any of them makes the directory not ours alone. */
    private const FOREIGN_ACCESS_BITS = 0o077;

    private function __construct()
    {
    }

    /**
     * Why $dir cannot host an active session, one sentence, or null when it
     * can. Never throws, never creates, never repairs.
     */
    public static function checkActive(string $dir): ?string
    {
        if (trim($dir) === '') {
            return 'no active session directory is configured';
        }

        clearstatcache(true, $dir);
        $stat = @lstat($dir);
        if ($stat === false) {
            return \sprintf('active session directory %s does not exist', $dir);
        }

        $mode = (int) $stat['mode'];
        if (($mode & self::TYPE_MASK) === self::TYPE_SYMLINK) {
            return \sprintf('active session directory %s is a symbolic link, not a directory', $dir);
        }
        if (($mode & self::TYPE_MASK) !== self::TYPE_DIRECTORY) {
            return \sprintf('active session path %s exists and is not a directory', $dir);
        }

        $uid = \function_exists('posix_geteuid') ? \posix_geteuid() : null;
        if ($uid !== null && (int) $stat['uid'] !== $uid) {
            return \sprintf('active session directory %s is owned by uid %d, not by this user (uid %d)', $dir, (int) $stat['uid'], $uid);
        }
        if (\SugarCraft\Core\Util\FileMode::enforced() && ($mode & self::FOREIGN_ACCESS_BITS) !== 0) {
            return \sprintf('active session directory %s is mode %04o, which grants access beyond its owner', $dir, $mode & 0o7777);
        }
        if (!\is_writable($dir)) {
            return \sprintf('active session directory %s is not writable by this user', $dir);
        }

        return null;
    }

    /** Whether {@see self::checkActive()} would answer null for $dir. */
    public static function isActive(string $dir): bool
    {
        return self::checkActive($dir) === null;
    }
}
