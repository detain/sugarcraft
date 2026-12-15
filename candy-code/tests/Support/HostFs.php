<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\Assert;

/**
 * Host-shaped filesystem fixtures for tests that run on Linux and on native
 * Windows.
 *
 * WHY. Production path code answers in the host's own separator: on Windows
 * `realpath()` and the separator-aware jails hand back `C:\a\b\c`, so a
 * fixture that spells its expectation `"$root/b/c"` asserts a Linux-only
 * premise. {@see native()} spells the expectation the way the host does, and
 * is the identity on every host whose separator is `/`, so the Linux
 * assertions are byte-for-byte what they were.
 *
 * The gates below ({@see symlinkOrSkip()}, {@see requireModeBits()},
 * {@see requirePosixIdentity()}) skip ONLY on Windows, where the premise they
 * name does not exist; on every other host they pass through or fail, so a
 * Linux skip can never come from here and the {@see SuiteSkipRoster} floor
 * holds.
 */
final class HostFs
{
    /** The path with every `/` spelled as this host's directory separator. */
    public static function native(string $path): string
    {
        return \strtr($path, '/', \DIRECTORY_SEPARATOR);
    }

    /**
     * The path, or every string in the list, with each `\` spelled `/` on
     * Windows; the identity on every other host.
     *
     * For comparisons where one side is built `realpath($dir) . '/x'` and the
     * other is the host's own join: on Windows the two spell one path in
     * mixed separators, so both sides go through here. Git Bash's own
     * spelling of a drive, `/f/dev` (what `pwd` prints there), becomes
     * `F:/dev` too. String keys are spelled the same way as values. Off
     * Windows a backslash is an ordinary filename byte and is left alone.
     *
     * @template T of string|array<array-key, mixed>
     * @param T $path
     * @return T
     */
    public static function slashed(string|array $path): string|array
    {
        if (\DIRECTORY_SEPARATOR !== '\\') {
            return $path;
        }
        if (\is_string($path)) {
            return (string) \preg_replace_callback(
                '#(^|[\s\'"=(])/([a-zA-Z])(?=/|$)#m',
                static fn (array $m): string => $m[1] . \strtoupper($m[2]) . ':',
                \strtr($path, '\\', '/'),
            );
        }

        $out = [];
        foreach ($path as $key => $value) {
            $out[\is_string($key) ? self::slashed($key) : $key] = \is_string($value) || \is_array($value) ? self::slashed($value) : $value;
        }

        return $out;
    }

    /**
     * Create a symlink the test depends on, or skip where the host cannot.
     *
     * On Windows `symlink()` needs administrator rights or Developer Mode; an
     * ordinary account gets a "permission denied" warning and `false`, and a
     * test that carried on would judge a path with no link behind it. That
     * tests the wrong premise, so it skips instead.
     *
     * Only Windows may skip. On every other host a refused `symlink()` is a
     * broken fixture and fails the test; a Linux skip would also be off the
     * {@see SuiteSkipRoster}, which reds the run, so the Linux floor cannot
     * shrink through this helper.
     */
    public static function symlinkOrSkip(string $target, string $link): void
    {
        if (!self::symlinkIfAble($target, $link)) {
            Assert::markTestSkipped(
                'symlink() is refused on this Windows host (it needs administrator rights or Developer Mode)',
            );
        }
    }

    /**
     * The `assertTrue(symlink($target, $link))` a fixture asserts, with the
     * Windows refusal turned into a skip. On POSIX it is that one assertion,
     * so the suite's assertion count is unchanged there.
     */
    public static function assertSymlink(string $target, string $link, string $message = ''): void
    {
        if (\PHP_OS_FAMILY !== 'Windows') {
            Assert::assertTrue(\symlink($target, $link), $message);

            return;
        }
        self::symlinkOrSkip($target, $link);
    }

    /**
     * {@see symlinkOrSkip()} for a fixture built in `setUp()`, where only some
     * of the class's tests need the link: true once the link exists, false on
     * a Windows host that refuses it (the tests that need it then skip
     * themselves), and a failure on any other host.
     */
    public static function symlinkIfAble(string $target, string $link): bool
    {
        if (@\symlink($target, $link)) {
            return true;
        }

        if (\PHP_OS_FAMILY === 'Windows') {
            return false;
        }

        Assert::fail("symlink({$target}, {$link}) failed on a host that supports symlinks");
    }

    /**
     * Skip a test whose premise is POSIX permission bits (umask, `chmod 0640`
     * read back, a `0555` directory refusing writes) where the host has none.
     *
     * On Windows `fileperms()` is synthetic ({@see \SugarCraft\Core\Util\FileMode}):
     * every file reads `0666`, or `0444` with the read-only attribute, and
     * every directory `0777`, so such a test can only assert Linux arithmetic
     * against numbers Windows never produces.
     */
    public static function requireModeBits(): void
    {
        if (!\SugarCraft\Core\Util\FileMode::enforced()) {
            Assert::markTestSkipped('POSIX permission bits are synthetic on this Windows host');
        }
    }

    /**
     * Assert $path carries the permission bits $expected where the host
     * enforces them. On Windows the bits are synthetic (see
     * {@see requireModeBits()}), so there the assertion narrows to "the entry
     * exists", and the rest of the test still runs instead of the whole test
     * being skipped. On POSIX this is exactly `assertSame($expected,
     * fileperms($path) & 0o777)`, one assertion on either host.
     */
    public static function assertModeBits(int $expected, string $path, string $message = ''): void
    {
        if (!\SugarCraft\Core\Util\FileMode::enforced()) {
            Assert::assertFileExists($path, $message);

            return;
        }
        Assert::assertSame($expected, fileperms($path) & 0o777, $message);
    }

    /**
     * {@see assertModeBits()} in the `'0600'` spelling: on POSIX exactly
     * `assertSame($expected, substr(sprintf('%o', fileperms($path)), -4))`,
     * so the setuid/setgid/sticky digit is still compared there; on Windows
     * (synthetic bits) "the entry exists". One assertion on either host.
     */
    public static function assertModeString(string $expected, string $path, string $message = ''): void
    {
        if (!\SugarCraft\Core\Util\FileMode::enforced()) {
            Assert::assertFileExists($path, $message);

            return;
        }
        Assert::assertSame($expected, \substr(\sprintf('%o', (int) \fileperms($path)), -4), $message);
    }

    /**
     * {@see assertModeBits()} for bits a child process reported back (an int,
     * or a `'0600'`-style string) rather than a path the test can stat. On
     * Windows they are synthetic, so the assertion narrows to "a mode of that
     * type was reported"; on POSIX it is exactly `assertSame($expected,
     * $reported)`. One assertion on either host.
     */
    public static function assertReportedModeBits(int|string $expected, mixed $reported, string $message = ''): void
    {
        if (!\SugarCraft\Core\Util\FileMode::enforced()) {
            Assert::assertSame(\get_debug_type($expected), \get_debug_type($reported), $message);

            return;
        }
        Assert::assertSame($expected, $reported, $message);
    }

    /**
     * Skip a test whose premise is POSIX user and group ids (`posix_geteuid()`,
     * `chown`, `chgrp`, root's override) where the host has no ext-posix.
     */
    public static function requirePosixIdentity(): void
    {
        if (!\function_exists('posix_geteuid') && \PHP_OS_FAMILY === 'Windows') {
            Assert::markTestSkipped('POSIX user and group ids do not exist on this Windows host');
        }
    }

    /**
     * The command line that runs the shell script at $script, for a backend
     * that hands a string command to the host shell.
     *
     * POSIX: the path itself, unchanged; `/bin/sh -c` honors the shebang.
     * Windows: the same string would reach `cmd.exe /s /c`, which has no idea
     * what a `.sh` file is and passes it to the file association, so the
     * script opens in whatever editor owns `.sh` instead of running. Name the
     * interpreter outright: Git for Windows' bash.exe, with the script spelled
     * in forward slashes (bash eats a bare backslash). Skips where no bash.exe
     * exists, so a test never falls back to the association.
     */
    public static function shellScript(string $script): string
    {
        if (\PHP_OS_FAMILY !== 'Windows') {
            return $script;
        }

        $bash = \SugarCraft\Code\Support\WindowsShell::bash();
        if ($bash === '') {
            Assert::markTestSkipped('running a .sh fixture on Windows needs Git for Windows\' bash.exe');
        }

        return '"' . $bash . '" "' . \strtr($script, '\\', '/') . '"';
    }
}
