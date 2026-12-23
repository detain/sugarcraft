<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Support;

/**
 * Notes when a file is opened while a callback runs, by standing in for PHP's
 * own `file` stream wrapper. A test can tell a /proc walk from an answer out of
 * a cache with it, and which came first, the reading or the note about it,
 * without measuring how long anything took.
 *
 * Only what `file_get_contents()` needs is here, so the code under test must be
 * loaded before: a class file cannot be included through it. `glob()` does not
 * go through stream wrappers and is not noted.
 */
final class FileReadRecorder
{
    /** @var list<float> when each file was opened, in hrtime seconds */
    private static array $opened = [];

    /** @var resource|null set by PHP on a wrapper instance */
    public $context;

    /** @var resource */
    private $file;

    /** @return list<float> when each file was opened while $callback ran */
    public static function during(callable $callback): array
    {
        self::$opened = [];
        self::standIn();
        try {
            $callback();
        } finally {
            \stream_wrapper_restore('file');
        }

        return self::$opened;
    }

    private static function standIn(): void
    {
        \stream_wrapper_unregister('file');
        \stream_wrapper_register('file', self::class);
    }

    public function stream_open(string $path, string $mode): bool
    {
        self::$opened[] = \hrtime(true) / 1_000_000_000;
        \stream_wrapper_restore('file');
        try {
            $file = @\fopen($path, $mode);
        } finally {
            self::standIn();
        }
        if ($file === false) {
            return false;
        }
        $this->file = $file;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        return \fread($this->file, $count);
    }

    public function stream_eof(): bool
    {
        return \feof($this->file);
    }

    /** @return array<int|string, int>|false */
    public function stream_stat(): array|false
    {
        return \fstat($this->file);
    }

    public function stream_close(): void
    {
        \fclose($this->file);
    }
}
