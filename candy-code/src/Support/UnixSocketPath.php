<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * A path a Unix socket can really have.
 *
 * The kernel takes a short one only ({@see limit()}), and PHP cuts a longer one
 * with no more than a notice: the socket then has another name than the one that
 * is looked for, and two sockets of one directory can end up with the same. So
 * whatever binds or connects to a socket of ours asks here for its path.
 *
 * The path that was wanted stands as long as it fits. One that does not becomes
 * a hash of itself, in the same directory if that fits, else in
 * `/tmp/candy-code-<uid>`, a directory held to the rule of {@see PrivateDir}.
 * Links in the directory are followed first, so whoever reaches it by another
 * name finds the same socket.
 *
 * Without ext-posix the owner of a directory cannot be checked, so there is no
 * short directory then: a path that needs it is refused.
 */
final class UnixSocketPath
{
    /** Where the short directory is: short itself, and on every POSIX system. */
    private const SHORT_ROOT = '/tmp';

    private const SHORT_DIR_PREFIX = 'candy-code-';

    private const SHORT_NAME = '/^[0-9a-f]{12}\.sock$/';

    /** How old a socket in the short directory is before {@see sweep()} asks whether anyone still listens. */
    public const STALE_SECONDS = 86_400;

    private const TYPE_MASK = 0o170000;

    private const TYPE_SOCKET = 0o140000;

    private const TYPE_DIRECTORY = 0o040000;

    private const WHAT_TO_DO = 'set TMPDIR (for `candy-code serve`: CANDY_CODE_SERVER_DIR) to a directory with a shorter path';

    /** {@see pinShortRootForTesting()} */
    private static ?string $shortRootForTesting = null;

    private static bool $uidKnownForTesting = true;

    private function __construct()
    {
    }

    /**
     * Have the short directory under $root in this process, so that a test leaves
     * the user's own alone, and $uidKnown false as if ext-posix were missing;
     * null ends both.
     */
    public static function pinShortRootForTesting(?string $root, bool $uidKnown = true): void
    {
        self::$shortRootForTesting = $root;
        self::$uidKnownForTesting = $root === null || $uidKnown;
    }

    /** The bytes a socket path may have: `sun_path` less the NUL that PHP ends it with. */
    public static function limit(string $osFamily = \PHP_OS_FAMILY): int
    {
        return $osFamily === 'Linux' ? 107 : 103;
    }

    /**
     * The path to use for the socket that would be called $wanted. Nothing is
     * created: who binds it calls {@see prepare()} first, and who sends a secret
     * to it asks {@see isTrusted()}.
     *
     * @throws \RuntimeException when no path is short enough
     */
    public static function for(string $wanted, ?int $limit = null): string
    {
        $limit ??= self::limit();
        // Windows has no such limit, and no short directory either.
        if (\DIRECTORY_SEPARATOR === '\\') {
            return $wanted;
        }
        $path = self::canonical($wanted);
        if (\strlen($path) <= $limit) {
            return \strlen($wanted) <= $limit ? $wanted : $path;
        }
        $shortDir = self::shortDir();
        foreach (\array_filter([\dirname($path), $shortDir]) as $directory) {
            $short = \rtrim($directory, '/') . '/' . self::shortName($wanted);
            if (\strlen($short) <= $limit) {
                return $short;
            }
        }

        throw new \RuntimeException(\sprintf(
            'no path for a socket is short enough here: %s has %d bytes and %d are possible; %s%s',
            $path,
            \strlen($path),
            $limit,
            self::WHAT_TO_DO,
            $shortDir === null ? ', or install the PHP extension posix' : '',
        ));
    }

    /**
     * $path, with the short directory made if it is in that one.
     *
     * @throws \RuntimeException when that directory is not this user's own
     */
    public static function prepare(string $path): string
    {
        if (self::isInShortDir($path)) {
            try {
                PrivateDir::ensure(\dirname($path), 'socket', self::uid());
            } catch (\RuntimeException $e) {
                throw new \RuntimeException($e->getMessage() . '. It is needed because the temporary or state directory has too long a path for a socket: remove what is there, or ' . self::WHAT_TO_DO, 0, $e);
            }
        }

        return $path;
    }

    /**
     * The short directory, made, or with its mode put right if it is this
     * user's own, or null when it can hold no socket of ours. A link is neither
     * followed nor replaced. A sandbox calls this before it lets a command write
     * to `/tmp`: only what is there can be kept from it.
     */
    public static function hold(): ?string
    {
        $directory = self::shortDir();
        if ($directory === null) {
            return null;
        }
        $stat = @\lstat($directory);
        if ($stat !== false && ($stat['mode'] & self::TYPE_MASK) === self::TYPE_DIRECTORY && $stat['uid'] === self::uid()) {
            @\chmod($directory, PrivateDir::MODE);
        }
        try {
            return PrivateDir::ensure($directory, 'socket', self::uid());
        } catch (\RuntimeException) {
            return null;
        }
    }

    /**
     * Whether nobody but this user can have put the socket at $path: what is
     * outside the short directory has a private one of its own. A socket of
     * another user may be left from when the directory was open to all.
     */
    public static function isTrusted(string $path): bool
    {
        if (!self::isInShortDir($path)) {
            return true;
        }
        if (self::uid() === null || !PrivateDir::isPrivate(\dirname($path), self::uid())) {
            return false;
        }
        $stat = @\lstat($path);

        return $stat === false || $stat['uid'] === self::uid();
    }

    /** Whether $path is what {@see for()} makes of $wanted, under whatever limit. */
    public static function isFor(string $path, string $wanted): bool
    {
        return $path === $wanted
            || $path === self::canonical($wanted)
            || (\basename($path) === self::shortName($wanted) && \in_array(\dirname($path), [\dirname($wanted), \dirname(self::canonical($wanted)), self::shortDir()], true));
    }

    /**
     * The name that PHP gave the socket when an earlier candy-code asked for
     * $wanted as it stood, or null when that was not cut, or lies outside its directory.
     */
    public static function cut(string $wanted, ?int $limit = null): ?string
    {
        $cut = \substr($wanted, 0, $limit ?? self::limit());

        return $cut !== $wanted && \strlen($cut) > \strlen(\dirname($wanted)) + 1 ? $cut : null;
    }

    /**
     * Remove the sockets a killed process left in the short directory: those
     * that are old and that nobody listens on. Returns how many.
     */
    public static function sweep(int $olderThanSeconds = self::STALE_SECONDS): int
    {
        $directory = self::shortDir();
        if (\DIRECTORY_SEPARATOR === '\\' || $directory === null || !PrivateDir::isPrivate($directory, self::uid())) {
            return 0;
        }
        $removed = 0;
        foreach (@\scandir($directory) ?: [] as $name) {
            $path = $directory . '/' . $name;
            $stat = \preg_match(self::SHORT_NAME, $name) === 1 ? @\lstat($path) : false;
            if ($stat === false || ($stat['mode'] & self::TYPE_MASK) !== self::TYPE_SOCKET || \time() - $stat['mtime'] < $olderThanSeconds) {
                continue;
            }
            $client = @\stream_socket_client('unix://' . $path, $errno, $error, 0.2);
            if ($client !== false) {
                \fclose($client);
            } elseif ($errno === self::connectionRefused() && @\unlink($path)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** The error of a connect that nobody listens for; ext-sockets, which has a constant for it, may be missing. */
    public static function connectionRefused(string $osFamily = \PHP_OS_FAMILY): int
    {
        return $osFamily === 'Linux' ? 111 : 61;
    }

    /**
     * The short directory, there or not, or null when there can be none. A
     * sandbox that lets a command write to `/tmp` keeps it out of this one.
     */
    public static function shortDir(): ?string
    {
        $uid = self::uid();

        return $uid === null ? null : self::shortDirPrefix() . $uid;
    }

    private static function shortDirPrefix(): string
    {
        return (self::$shortRootForTesting ?? self::SHORT_ROOT) . '/' . self::SHORT_DIR_PREFIX;
    }

    private static function shortName(string $wanted): string
    {
        return \substr(\hash('sha256', self::canonical($wanted)), 0, 12) . '.sock';
    }

    /** $wanted from the root on, with the links in its directory followed when that is there. */
    private static function canonical(string $wanted): string
    {
        $directory = \realpath(\dirname($wanted));
        if ($directory === false) {
            return \str_starts_with($wanted, '/') ? $wanted : \getcwd() . '/' . $wanted;
        }
        // macOS: /tmp and /var are links into /private, which only makes the path longer.
        foreach (['/tmp', '/var'] as $link) {
            if (\str_starts_with($directory . '/', '/private' . $link . '/') && \realpath($link) === '/private' . $link) {
                $directory = \substr($directory, \strlen('/private'));
            }
        }

        return \rtrim($directory, '/') . '/' . \basename($wanted);
    }

    /** Without a uid whatever could be the short directory of anyone. */
    private static function isInShortDir(string $path): bool
    {
        return self::uid() === null
            ? \str_starts_with(\dirname($path), self::shortDirPrefix())
            : \dirname($path) === self::shortDir();
    }

    private static function uid(): ?int
    {
        return self::$uidKnownForTesting && \function_exists('posix_geteuid') ? \posix_geteuid() : null;
    }
}
