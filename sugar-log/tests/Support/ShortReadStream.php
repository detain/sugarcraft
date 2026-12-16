<?php

declare(strict_types=1);

namespace SugarCraft\Log\Tests\Support;

/**
 * A read-through wrapper that answers one deliberately short read, then a
 * single empty answer, then behaves normally.
 *
 * Used by the LogTailWindow tests to prove the [SL-034] exact-read contract
 * at its truncation boundary: a stream that stops yielding bytes mid-window
 * must not be silently re-shaped into a wrong answer, and the window must
 * not consume more bytes than the budget asked for. Every real read is
 * counted, so tests can state the budget explicitly.
 */
final class ShortReadStream
{
    public const PROTOCOL = 'sugarlog-shortread';

    public static int $shortReads = 0;

    public static int $bytesRead = 0;

    public static int $firstChunkBytes = -1;

    /** @var resource|null */
    public $context;

    /** @var resource|null */
    private $inner = null;

    private bool $stalled = false;

    private bool $gaveEmpty = false;

    public static function register(string $path, int $firstChunkBytes): void
    {
        if (!\in_array(self::PROTOCOL, \stream_get_wrappers(), true)) {
            \stream_wrapper_register(self::PROTOCOL, self::class);
        }
        self::$shortReads = 0;
        self::$bytesRead = 0;
        self::$firstChunkBytes = $firstChunkBytes;
    }

    public static function unregister(): void
    {
        if (\in_array(self::PROTOCOL, \stream_get_wrappers(), true)) {
            \stream_wrapper_unregister(self::PROTOCOL);
        }
        self::$firstChunkBytes = -1;
    }

    public static function url(string $path): string
    {
        return self::PROTOCOL . '://' . $path;
    }

    private static function realPath(string $url): string
    {
        return \substr($url, \strlen(self::PROTOCOL) + 3);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        $inner = @\fopen(self::realPath($path), $mode);
        if ($inner === false) {
            return false;
        }
        $this->inner = $inner;

        return true;
    }

    public function stream_read(int $count): string|false
    {
        if ($this->inner === null) {
            return false;
        }

        if (self::$firstChunkBytes >= 0 && !$this->stalled) {
            // One interrupted answer: hand back fewer bytes than asked for.
            $this->stalled = true;
            self::$shortReads++;
            $chunk = \fread($this->inner, \min($count, self::$firstChunkBytes));
            if (\is_string($chunk)) {
                self::$bytesRead += \strlen($chunk);
            }

            return $chunk;
        }

        if ($this->stalled && !$this->gaveEmpty) {
            // The stream "appears exhausted" for one read — exactly what a
            // transient stall looks like before the file recovers.
            $this->gaveEmpty = true;

            return '';
        }

        $chunk = \fread($this->inner, $count);
        if (\is_string($chunk)) {
            self::$bytesRead += \strlen($chunk);
        }

        return $chunk;
    }

    public function stream_seek(int $offset, int $whence = \SEEK_SET): bool
    {
        return $this->inner !== null && \fseek($this->inner, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return $this->inner === null ? 0 : (int) \ftell($this->inner);
    }

    public function stream_eof(): bool
    {
        return $this->inner === null || \feof($this->inner);
    }

    /**
     * @return array<int|string,int>|false
     */
    public function stream_stat(): array|false
    {
        return $this->inner === null ? false : \fstat($this->inner);
    }

    /**
     * @return array<int|string,int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        return @\stat(self::realPath($path));
    }

    public function stream_close(): void
    {
        if ($this->inner !== null) {
            \fclose($this->inner);
            $this->inner = null;
        }
    }
}
