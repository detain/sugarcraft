<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Support;

/**
 * Streams one payload into a writer sink in bounded chunks with a deadline.
 *
 * The receive and upload legs used to hand the entire request body to
 * `fwrite()` in one call, and `fwrite()` only guarantees "some bytes
 * written". A client that sends a `Content-Length` the size the body does
 * not back, or simply stops reading the socket mid-upload, left the server
 * blocked in a single unbounded write on a full pipe — the worker (or, on
 * the pre-fork inline path, the listener) sat there until the request
 * deadline killed it, and the half-written body had no accounting at all.
 *
 * This helper keeps the write honest on three axes:
 *  - it advances only what the sink accepted, so a stalled socket is
 *    accounted per attempt rather than blocking forever;
 *  - it checks the wall clock between chunks, so the caller's deadline
 *    bounds the write loop the same way `StatelessRpc::writeBounded()`
 *    bounds the child's stdin;
 *  - it never buffers a copy of the payload — the caller's string is
 *    sliced by `substr` per window, and a send that stalls mid-way simply
 *    stops at the last accepted offset.
 *
 * Mirrors the `writeBounded` discipline in Git/StatelessRpc.php, lifted to
 * the in-process HTTP side so the two legs of one negotiation share the
 * same law.
 */
final class PublishStream
{
    /**
     * Largest slice handed to one `fwrite` call. A pipe buffer is 64 KiB
     * on Linux; writing in windows no larger than that lets the kernel
     * drain one window before the next arrives, so a live reader keeps
     * the loop moving without the write ever sizing to the whole body.
     */
    public const CHUNK_BYTES = 32768;

    /** Microseconds between deadline checks — one syscall's worth of pause. */
    private const DEADLINE_SLICE_US = 25000;

    private function __construct()
    {
    }

    /**
     * Send the whole `$payload` or as much as the deadline allowed.
     *
     * @param resource $stream
     *
     * @return array{written: int, outcome: 'ok'|'stalled'|'broken'}
     *         `written` is the byte offset reached inside `$payload`;
     *         `ok` means the whole body is in the sink, `stalled` the
     *         deadline expired while the sink's buffer was full (the
     *         client stopped reading), and `broken` the socket died
     *         mid-send.
     */
    public static function send($stream, string $payload, float $deadlineAt): array
    {
        $offset = 0;
        $total = strlen($payload);
        while ($offset < $total) {
            if (microtime(true) >= $deadlineAt) {
                return ['written' => $offset, 'outcome' => 'stalled'];
            }
            $window = substr($payload, $offset, self::CHUNK_BYTES);
            $result = @fwrite($stream, $window);
            if ($result === false) {
                // A write error on a socket means the peer is gone; there
                // is no partial state to preserve beyond what we counted.
                return ['written' => $offset, 'outcome' => 'broken'];
            }
            if ($result === 0) {
                // The pipe is full and the peer is not draining it. Wait
                // one tick for it to recover, bounded by the same deadline
                // the loop already respects; a client that never comes
                // back burns the window, then we report honestly.
                usleep(self::DEADLINE_SLICE_US);
                continue;
            }
            $offset += $result;
        }
        return ['written' => $total, 'outcome' => 'ok'];
    }
}
