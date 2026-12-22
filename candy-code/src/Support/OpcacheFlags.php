<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * Compiled PHP files kept on disk between processes (`opcache.file_cache`).
 *
 * A launch compiles some 660 files, about two thirds of the time until the
 * screen appears, and every background session and workspace host is a PHP
 * process of its own that compiles them again. PHP can keep the result on
 * disk, but reads that setting only as it starts. So it goes on the command
 * line of the processes candy-code starts ({@see forChild()}), and the
 * terminal UI starts itself again with it, once ({@see relaunch()}).
 *
 * THE DIRECTORY HOLDS CODE THAT WILL BE RUN, so it has to be this user's
 * alone ({@see PrivateDir}): one another user can write to is not used, and
 * neither is a home directory this user does not own. PHP compares every
 * entry with its source file's time, so an updated file is compiled again, and
 * keeps the entries of different PHP builds apart by itself.
 *
 * Everything here is a speed-up and nothing else: whatever is missing or
 * wrong, the answer is "no flags" and the launch goes on as it was.
 */
final class OpcacheFlags
{
    /** Set to anything but empty or `0`: no cache, no relaunch. */
    public const OPCACHE_OPT_OUT_ENV = 'CANDY_CODE_NO_OPCACHE';

    /**
     * Marks the process {@see relaunch()} started. On its command line rather
     * than in the environment, which every shell and agent would inherit.
     */
    private const MARK = 'candy_code.opcache_relaunch';

    private function __construct()
    {
    }

    /**
     * The php options for a PHP process candy-code starts, or none.
     *
     * @param string|null $home test seam; null asks {@see HomeDirectory::owned()}
     * @param int|null $uid test seam: the owner the directory must have
     *
     * @return list<string>
     */
    public static function forChild(?string $home = null, ?int $uid = null): array
    {
        $optOut = getenv(self::OPCACHE_OPT_OUT_ENV);
        if (($optOut !== false && $optOut !== '' && $optOut !== '0')
            || \PHP_OS_FAMILY === 'Windows'
            || !\extension_loaded('Zend OPcache')
            || self::inArchive()
        ) {
            return [];
        }

        $home ??= HomeDirectory::owned();
        // These would be read as ini syntax inside the option's value.
        if ($home === null || preg_match('/["$\\\\\x00-\x1f]/', $home) === 1) {
            return [];
        }
        $dir = $home . '/.candy-code/cache/opcache/' . \PHP_VERSION;
        try {
            // Both levels: whoever may write the outer one can swap the inner.
            PrivateDir::ensure(\dirname($dir), 'compiled code cache', $uid);
            PrivateDir::ensure($dir, 'compiled code cache', $uid);
        } catch (\RuntimeException) {
            return [];
        }

        $flags = ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache=' . $dir, '-d', 'opcache.validate_timestamps=1'];
        if (!filter_var(\ini_get('opcache.enable_cli'), \FILTER_VALIDATE_BOOL)) {
            // A php.ini may have the JIT on for its web server only. Turning
            // opcache on here must not turn that on as well.
            array_push($flags, '-d', 'opcache.jit_buffer_size=0');
        }

        return $flags;
    }

    /**
     * Replace this process with the same command under {@see forChild()}'s
     * options. Returns when there is no reason to, or no way: the caller goes
     * on either way. Same process id, same terminal.
     *
     * Only for a terminal UI, whose user is waiting for the first frame. A
     * scripted run is left as it was started.
     */
    public static function relaunch(): void
    {
        if (\PHP_SAPI !== 'cli' || !\function_exists('pcntl_exec')
            || !\function_exists('posix_isatty') || !posix_isatty(0) || !posix_isatty(1)
            // Already done, or the user's own configuration has a cache.
            || get_cfg_var(self::MARK) !== false || (string) \ini_get('opcache.file_cache') !== ''
        ) {
            return;
        }
        $arguments = self::relaunchArguments((string) @file_get_contents('/proc/self/cmdline'), $_SERVER['argv'] ?? [], self::forChild());
        if ($arguments !== null) {
            @pcntl_exec(\PHP_BINARY, $arguments);
        }
    }

    /**
     * What follows the php binary on the new command line: the options, then
     * the old command line. That one is read from the kernel because PHP does
     * not tell a script which options php itself was given, and a relaunch
     * that lost a `-d memory_limit` would be worse than a slow one. Null when
     * there are no options to add, or $commandLine cannot be the command line
     * of a script started with $argv (no /proc, as on macOS).
     *
     * @param string $commandLine NUL-terminated words
     * @param array<mixed> $argv
     * @param list<string> $options
     *
     * @return list<string>|null
     */
    public static function relaunchArguments(string $commandLine, array $argv, array $options): ?array
    {
        if ($options === [] || $argv === [] || !str_ends_with($commandLine, "\0")) {
            return null;
        }
        $words = explode("\0", substr($commandLine, 0, -1));
        if (\count($words) <= \count($argv) || \array_slice($words, -\count($argv)) !== array_values($argv)) {
            return null;
        }

        return ['-d', self::MARK . '=1', ...$options, ...\array_slice($words, 1)];
    }

    /** Whether candy-code runs from its phar, whose files opcache cannot keep on disk. */
    private static function inArchive(): bool
    {
        return \Phar::running(false) !== '' || str_starts_with(__FILE__, 'phar://');
    }
}
