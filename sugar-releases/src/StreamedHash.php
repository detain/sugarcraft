<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * Streaming digest helpers: hash bytes as they flow, never by holding them.
 *
 * A release phar in this fleet is well over a hundred megabytes, and the
 * memory_limit of a real terminal session is commonly 128M. Any verification
 * shape that slurps the whole artifact into a string is therefore a fatal at
 * the worst possible moment of a swap. These three entry points keep peak
 * memory bounded by PHP's own chunk buffers:
 *
 *  - {@see updateFromStream()} feeds a stream into an existing
 *    {@see \HashContext} (the `update` half of the pair) and reports how
 *    many bytes it consumed, or false when the stream broke.
 *  - {@see hashFromStream()} owns the whole cycle for one open stream (the
 *    `hash` half): init, pump, final. A stream that cannot be read answers
 *    null — fail-closed, so a caller's gate refuses rather than comparing
 *    against a digest of nothing.
 *  - {@see hashFromFile()} opens a path and delegates; it is the replacement
 *    for a bare `hash_file()` at the verify gate and carries the same
 *    lowercase-hex answer, with the same null-on-unreadable shape.
 *
 * All of them default to sha256, the algorithm the release sidecars publish.
 */
final class StreamedHash
{
    public const ALGORITHM = 'sha256';

    /**
     * Pump `$stream` into `$hash` until EOF. Returns the number of bytes fed
     * (0 on an already-exhausted stream) or false when a read failed — the
     * caller must treat false as "this digest is not trustworthy" and refuse.
     *
     * @param resource $stream
     */
    public static function updateFromStream(\HashContext $hash, mixed $stream): int|false
    {
        if (!\is_resource($stream)) {
            return false;
        }
        $total = 0;
        while (true) {
            $read = \hash_update_stream($hash, $stream);
            if ($read === false) {
                return false;
            }
            if ($read === 0) {
                return $total;
            }
            $total += $read;
        }
    }

    /**
     * Digest an open stream: the lowercase hex of everything it yields, or
     * null when any read failed. Peak memory stays bounded by PHP's internal
     * chunk size; no full-bytes-in-RAM step exists on this path.
     *
     * @param resource $stream
     */
    public static function hashFromStream(mixed $stream, string $algorithm = self::ALGORITHM): ?string
    {
        if (!\is_resource($stream)) {
            return null;
        }
        $context = \hash_init($algorithm);
        if (self::updateFromStream($context, $stream) === false) {
            // hash_final on a part-fed context still runs (it must not leak
            // the context), but its answer is discarded: a partial digest is
            // worse than none.
            \hash_final($context);

            return null;
        }

        return \hash_final($context);
    }

    /**
     * Digest the file at `$path` without holding it: null when the path
     * cannot be opened or read, the lowercase hex digest otherwise.
     */
    public static function hashFromFile(string $path, string $algorithm = self::ALGORITHM): ?string
    {
        $stream = @\fopen($path, 'rb');
        if ($stream === false) {
            return null;
        }
        try {
            return self::hashFromStream($stream, $algorithm);
        } finally {
            \fclose($stream);
        }
    }
}
