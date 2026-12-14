<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Support;

use PHPUnit\Framework\Assert;
use SugarCraft\Core\Util\FileMode;

/**
 * Host-shaped filesystem fixtures for tests that run on POSIX and on native
 * Windows.
 *
 * Production path code answers in the host's own separator: on Windows
 * `realpath()` and the jails hand back `C:\a\b\c`, so a fixture spelling its
 * expectation `"$root/b/c"` asserts a POSIX-only premise. {@see native()} is
 * the identity on every host whose separator is `/`, so POSIX assertions are
 * unchanged. The gates skip ONLY on Windows, where the premise they name does
 * not exist; everywhere else they pass straight through.
 */
final class HostFs
{
    /** The path with every `/` spelled as this host's directory separator. */
    public static function native(string $path): string
    {
        return \strtr($path, '/', \DIRECTORY_SEPARATOR);
    }

    /**
     * Skip a test whose premise is POSIX permission bits (umask, `chmod 0600`
     * read back) where the host has none: on Windows `fileperms()` is
     * synthetic ({@see FileMode}), every file `0666` (or `0444` read-only) and
     * every directory `0777`.
     */
    public static function requireModeBits(): void
    {
        if (!FileMode::enforced()) {
            Assert::markTestSkipped('POSIX permission bits are synthetic on this Windows host');
        }
    }

    /**
     * symlink(), or skip where the host refuses it: Windows grants symlink
     * creation only to administrators or under Developer Mode.
     */
    public static function symlinkOrSkip(string $target, string $link): void
    {
        if (\PHP_OS_FAMILY === 'Windows' && !@\symlink($target, $link)) {
            Assert::markTestSkipped('symlink() is refused on this Windows host (it needs administrator rights or Developer Mode)');
        }
        if (\PHP_OS_FAMILY !== 'Windows') {
            Assert::assertTrue(\symlink($target, $link), "symlink fixture {$link}");
        }
    }
}
