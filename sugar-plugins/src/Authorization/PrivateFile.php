<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use SugarCraft\Core\Util\FileMode;
use SugarCraft\Plugins\Trust\PrivateBytes;

/**
 * Reads a file that holds credentials or decides who gets access, and refuses one
 * that anybody else could have read or changed.
 *
 * {@see PrivateBytes} asks a different question, whether somebody else could have
 * written the file: it accepts one that others can read, and it follows a symlink.
 * It is used here for the directory. The file itself must be a regular file, not a
 * link, that belongs to this process's user and that group and others cannot touch.
 */
final class PrivateFile
{
    public const MAX_BYTES = 1_048_576;

    /**
     * @param string $what what the file is, for the message, such as "the password file"
     * @param null|int $uid the uid that must own it; null for this process's own
     *
     * @throws PrivateFileException whose message names $what and never the path
     */
    public static function read(string $path, string $what, ?int $uid = null): string
    {
        $before = false;
        if ($path !== '' && !\str_contains($path, "\0")) {
            \clearstatcache(true, $path);
            $before = @\lstat($path);
        }
        if ($before === false) {
            throw new PrivateFileException("{$what} does not exist or cannot be reached");
        }
        if (($before['mode'] & 0o170000) === 0o120000) {
            throw new PrivateFileException("{$what} is a symbolic link; name the file itself");
        }
        self::check($before, $what, $uid ??= self::processUid());

        // The file has passed already, so what this finds is about its directory.
        if (PrivateBytes::refusal($path, $uid) !== null) {
            throw new PrivateFileException("the directory of {$what} can be changed by other users");
        }

        $handle = @\fopen($path, 'rb');
        if ($handle === false) {
            throw new PrivateFileException("{$what} cannot be read");
        }

        try {
            // The name could have been given to another file since the check, so the
            // open file is checked again; it can no longer be exchanged.
            $opened = \fstat($handle);
            if ($opened === false || $opened['ino'] !== $before['ino'] || $opened['dev'] !== $before['dev']) {
                throw new PrivateFileException("{$what} changed while it was being opened");
            }
            self::check($opened, $what, $uid);
            $bytes = \stream_get_contents($handle, self::MAX_BYTES + 1);
        } finally {
            \fclose($handle);
        }
        if ($bytes === false || \strlen($bytes) > self::MAX_BYTES) {
            throw new PrivateFileException("{$what} cannot be read or is too large");
        }

        return $bytes;
    }

    /** A secret kept alone in a file, without the line break an editor adds. */
    public static function secret(string $path, string $what): string
    {
        $secret = \rtrim(self::read($path, $what), "\r\n");
        if ($secret === '') {
            throw new PrivateFileException("{$what} is empty");
        }

        return $secret;
    }

    /**
     * This process's user id, or null where there is none (Windows). Without the
     * posix extension the owner of a file this process creates tells it.
     */
    public static function processUid(): ?int
    {
        if (\function_exists('posix_geteuid')) {
            return \posix_geteuid();
        }
        if (!FileMode::enforced()) {
            return null;
        }
        $probe = @\tmpfile();
        $stat = $probe === false ? false : \fstat($probe);
        if ($stat === false) {
            throw new PrivateFileException('cannot tell which user this process runs as');
        }

        return $stat['uid'];
    }

    /** @param array<array-key, int> $stat */
    private static function check(array $stat, string $what, ?int $uid): void
    {
        if (($stat['mode'] & 0o170000) !== 0o100000) {
            throw new PrivateFileException("{$what} is not a regular file");
        }
        if ($uid !== null && $stat['uid'] !== $uid) {
            throw new PrivateFileException("{$what} belongs to another user");
        }
        if (FileMode::enforced() && ($stat['mode'] & 0o077) !== 0) {
            throw new PrivateFileException("{$what} can be reached by other users; set its mode to 0600");
        }
    }
}
