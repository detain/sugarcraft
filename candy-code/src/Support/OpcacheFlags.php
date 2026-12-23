<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use Composer\InstalledVersions;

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
 * neither is a home directory this user does not own.
 *
 * IT IS NAMED AFTER EVERYTHING THE COMPILED CODE DEPENDS ON ({@see
 * directoryName()}). PHP itself checks only the PHP build and each source
 * file's modification time, while the compiler replaces
 * `extension_loaded()`, `function_exists()` and `ini_get()` of a system
 * setting by their answers: code compiled before an extension was installed or
 * removed keeps saying what was true then, and can crash PHP.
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

    /**
     * What `opcache.enable_cli=1` would otherwise bring along from a php.ini
     * written for a web server, where these are harmless or wanted. Settings
     * not named here are left to that php.ini on purpose: the memory sizes,
     * `file_cache_only`, `blacklist_filename` (those files are just compiled
     * each time), `restrict_api` (candy-code calls none of those functions)
     * and `preload_user` (nothing is preloaded).
     */
    private const SETTINGS = [
        'opcache.enable_cli=1',
        // Would run the web application's code in this process, and end it
        // when that fails.
        'opcache.preload=',
        // An edited file is noticed, on its next use, however fast the edit.
        'opcache.validate_timestamps=1',
        'opcache.revalidate_freq=0',
        'opcache.file_update_protection=2',
        // `is_file()` on a cached file that was deleted would still say yes.
        'opcache.enable_file_override=0',
        // Two files included under one relative name are two files.
        'opcache.use_cwd=1',
        // Reflection of doc comments.
        'opcache.save_comments=1',
        // A damaged entry is compiled again, not run.
        'opcache.file_cache_consistency_checks=1',
        // Debug output goes to stderr, which is the user's screen.
        'opcache.log_verbosity_level=1',
    ];

    /** In every directory this class made, and locked (shared) by each process that uses it. */
    private const IN_USE = 'in-use';

    /** The names {@see directoryName()} makes, and the one a directory gets while it is deleted. */
    private const DIRECTORY = '/^\d+\.\d+\.[^\/]*-[0-9a-f]{16}(\.old)?$/D';

    /** How long a directory nothing was started with is kept: a user may go back and forth between two installs. */
    private const KEEP_SECONDS = 7 * 86400;

    private const TIDY_SECONDS = 86400;

    /** @var resource|null the lock {@see hold()} keeps until the process ends */
    private static mixed $held = null;

    private function __construct()
    {
    }

    /**
     * The php options for a PHP process candy-code starts, or none.
     *
     * None as well when this process was itself started with php options that
     * change what code compiles to (`-d extension=...`): the child will not
     * have them, and what it will have instead is not known here.
     *
     * @param string|null $home test seam; null asks {@see HomeDirectory::owned()}
     * @param int|null $uid test seam: the owner the directory must have
     *
     * @return list<string>
     */
    public static function forChild(?string $home = null, ?int $uid = null): array
    {
        return self::startedDifferently((string) @file_get_contents('/proc/self/cmdline')) ? [] : self::flags($home, $uid);
    }

    /**
     * Whether the php options in $commandLine (NUL-terminated words, as the
     * kernel gives them) make this process compile code differently from one
     * started without them.
     */
    public static function startedDifferently(string $commandLine): bool
    {
        $words = \array_slice(explode("\0", $commandLine), 1);
        while (($word = array_shift($words) ?? '') !== '' && $word[0] === '-' && !\in_array($word, ['-', '--', '-r', '-f'], true)) {
            if (!str_starts_with($word, '-d')) {
                return true; // -n, -c, -z: another configuration altogether
            }
            $setting = $word === '-d' ? (string) array_shift($words) : substr($word, 2);
            $name = trim(explode('=', $setting, 2)[0]);
            if (str_starts_with($name, 'opcache.') || $name === self::MARK) {
                continue; // no code depends on those
            }
            // Only the answers about system settings are compiled in. An
            // unknown name is `extension` or `zend_extension`, or no setting.
            $access = ini_get_all(null, true)[$name]['access'] ?? \INI_SYSTEM;
            if ($access === \INI_SYSTEM) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function flags(?string $home = null, ?int $uid = null): array
    {
        $optOut = getenv(self::OPCACHE_OPT_OUT_ENV);
        if (($optOut !== false && $optOut !== '' && $optOut !== '0')
            || \PHP_OS_FAMILY === 'Windows'
            || !\extension_loaded('Zend OPcache')
            || !self::isOn('opcache.enable')
            || self::inArchive()
        ) {
            return [];
        }

        $home ??= HomeDirectory::owned();
        // These would be read as ini syntax inside the option's value.
        if ($home === null || preg_match('/["$\\\\\x00-\x1f]/', $home) === 1) {
            return [];
        }
        $dir = $home . '/.candy-code/cache/opcache/' . self::directoryName();
        try {
            // Both levels: whoever may write the outer one can swap the inner.
            PrivateDir::ensure(\dirname($dir), 'compiled code cache', $uid);
            PrivateDir::ensure($dir, 'compiled code cache', $uid);
        } catch (\RuntimeException) {
            return [];
        }
        self::tidy($dir);

        $settings = [...self::SETTINGS, 'opcache.file_cache=' . $dir];
        foreach (['opcache.jit_buffer_size', 'opcache.huge_code_pages'] as $costly) {
            // On for the web server only, or already turned off here by the
            // process that started this one.
            if (!self::isOn('opcache.enable_cli') || !self::isOn($costly)) {
                $settings[] = $costly . '=0';
            }
        }
        $flags = [];
        foreach ($settings as $setting) {
            array_push($flags, '-d', $setting);
        }

        return $flags;
    }

    /**
     * The PHP version, for a reader, and a hash of what else the compiled code
     * depends on: the extensions and their versions, php's configuration, and
     * the installed build. The build because PHP compares modification times
     * only, and image and package builds give every version of a file the same
     * one. Composer's references tell builds apart where it recorded them; the
     * time the files were put in place, which no build can set, does so where
     * it did not.
     *
     * @param array<string, string|false>|null $extensions test seam: versions by name
     */
    public static function directoryName(?array $extensions = null): string
    {
        if ($extensions === null) {
            foreach (array_unique([...get_loaded_extensions(), ...get_loaded_extensions(true)]) as $extension) {
                $extensions[$extension] = phpversion($extension);
            }
        }
        ksort($extensions);

        $settings = [];
        foreach (ini_get_all(null, true) ?: [] as $name => $setting) {
            if ($setting['access'] === \INI_SYSTEM && !str_starts_with((string) $name, 'opcache.')) {
                $settings[$name] = $setting['global_value'];
            }
        }

        $composer = \dirname((string) (new \ReflectionClass(InstalledVersions::class))->getFileName()) . '/installed.php';
        $files = [];
        foreach ([$composer, __FILE__, php_ini_loaded_file(), ...explode(',', (string) php_ini_scanned_files())] as $file) {
            $stat = @stat(trim((string) $file));
            $files[] = [$file, $stat['ctime'] ?? null, $stat['mtime'] ?? null, $stat['size'] ?? null];
        }

        return \PHP_VERSION . '-' . substr(hash('sha256', serialize([$extensions, $settings, $files, InstalledVersions::getAllRawData()])), 0, 16);
    }

    /**
     * Say, for as long as this process lives, that it uses the directory it
     * was started with, so that no other process deletes it. For the processes
     * started with {@see forChild()}'s options, and {@see relaunch()} itself.
     */
    public static function hold(): void
    {
        $dir = self::setting('opcache.file_cache');
        if (self::$held !== null || $dir === '' || preg_match(self::DIRECTORY, basename($dir)) !== 1) {
            return;
        }
        // Not inherited: a shell that outlives this process uses no cache.
        $lock = @fopen($dir . '/' . self::IN_USE, 'ce');
        if ($lock !== false && flock($lock, \LOCK_SH | \LOCK_NB)) {
            self::$held = $lock;
        }
    }

    /**
     * Note that $dir is wanted, and once a day delete the directories an
     * update or a changed PHP left behind.
     */
    private static function tidy(string $dir): void
    {
        $marker = $dir . '/' . self::IN_USE;
        clearstatcache(true, $marker);
        $last = @filemtime($marker);
        if ($last !== false && $last > time() - self::TIDY_SECONDS) {
            return;
        }
        @touch($marker);
        foreach (@scandir(\dirname($dir)) ?: [] as $name) {
            $other = \dirname($dir) . '/' . $name;
            if ($other !== $dir && preg_match(self::DIRECTORY, $name) === 1 && PrivateDir::isPrivate($other)) {
                self::deleteUnused($other);
            }
        }
    }

    private static function deleteUnused(string $dir): void
    {
        $marker = $dir . '/' . self::IN_USE;
        clearstatcache(true, $marker);
        $last = @filemtime($marker);
        // No marker: not made by this class.
        if ($last === false || is_link($marker) || $last > time() - self::KEEP_SECONDS) {
            return;
        }
        $lock = @fopen($marker, 'ce');
        if ($lock === false || !flock($lock, \LOCK_EX | \LOCK_NB)) {
            return;
        }
        // Moved away first: a process that asks for this name from here on
        // makes itself a new directory instead of filling one that is going.
        if (!str_ends_with($dir, '.old')) {
            if (!@rename($dir, $dir . '.old')) {
                return;
            }
            $dir .= '.old';
        }
        // A link is unlinked, never followed.
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO),
            \RecursiveIteratorIterator::CHILD_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($entries as $entry) {
            $path = $entry->getPathname();
            if ($path !== $dir . '/' . self::IN_USE) {
                $entry->isDir() && !$entry->isLink() ? @rmdir($path) : @unlink($path);
            }
        }
        // The marker last: without it an interrupted deletion would never be
        // finished, because the rest would not be known as this class's.
        @unlink($dir . '/' . self::IN_USE);
        @rmdir($dir);
    }

    /**
     * An opcache setting this process was started with: a forked child has
     * turned its own cache off ({@see ForkedChild::enter()}), which says
     * nothing about a process it starts. Not `ini_get()`: compiled into the
     * cache, that would be the answer of the process that compiled it.
     */
    private static function setting(string $name): string
    {
        return (string) ((ini_get_all(null, true) ?: [])[$name]['global_value'] ?? '');
    }

    private static function isOn(string $name): bool
    {
        return !\in_array(strtolower(self::setting($name)), ['', '0', 'off', 'no', 'false'], true);
    }

    /**
     * Replace this process with the same command under these options. Returns
     * when there is no reason to, or no way: the caller goes on either way.
     * Same process id, same terminal.
     *
     * For any launch on a terminal, where a person is waiting for the first
     * frame. It comes before the command line is read, so `--help` or `doctor`
     * typed at a terminal starts over once as well. A scripted run, without a
     * terminal on either side, is left as it was started.
     */
    public static function relaunch(): void
    {
        if (get_cfg_var(self::MARK) !== false) {
            self::hold();

            return;
        }
        if (\PHP_SAPI !== 'cli' || !\function_exists('pcntl_exec')
            || !\function_exists('posix_isatty') || !posix_isatty(0) || !posix_isatty(1)
            // The user's own configuration has a cache.
            || self::setting('opcache.file_cache') !== ''
        ) {
            return;
        }
        $arguments = self::relaunchArguments((string) @file_get_contents('/proc/self/cmdline'), $_SERVER['argv'] ?? [], self::flags());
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
