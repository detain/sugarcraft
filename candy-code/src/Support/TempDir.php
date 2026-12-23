<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * The temporary directory, as an absolute path.
 *
 * With a relative TMPDIR it is the one below the directory that candy-code was
 * started in. Background sessions and workspace hosts run in directories of
 * their own, so the relative path would mean another place to each of them.
 */
final class TempDir
{
    private static ?string $absolute = null;

    private function __construct()
    {
    }

    /**
     * Settle it, for this process and all it starts: to be called before
     * anything changes the directory.
     */
    public static function settle(): void
    {
        self::$absolute = null;
        $directory = \getenv('TMPDIR');
        if (\is_string($directory) && $directory !== '' && self::absolute($directory) !== $directory) {
            \putenv('TMPDIR=' . self::absolute($directory));
        }
        self::path();
    }

    /** PHP keeps the first answer of `sys_get_temp_dir()`, whatever TMPDIR says later, so that one is made absolute here. */
    public static function path(): string
    {
        $directory = \sys_get_temp_dir();

        return self::absolute($directory) === $directory ? $directory : self::$absolute ??= self::absolute($directory);
    }

    private static function absolute(string $directory): string
    {
        // Windows takes it from TEMP and TMP, and makes it absolute itself.
        if ($directory[0] === '/' || \DIRECTORY_SEPARATOR === '\\' || ($here = \getcwd()) === false) {
            return $directory;
        }

        return \realpath($here . '/' . $directory) ?: $here . '/' . $directory;
    }
}
