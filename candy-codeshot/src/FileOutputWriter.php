<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot;

use SugarCraft\Core\Util\Sanitize;

/**
 * Output writer that forwards chunks straight to a file handle as they
 * arrive. Standalone helper — the renderers return complete bytes and
 * never write through this class themselves.
 *
 * Honesty about durability: constructing this writer
 * opens the target with mode 'c' (write, create, NOT truncate-at-open),
 * verifies the handle against the caller's gate identity snapshot when one
 * is supplied, and only THEN truncates — so a refusal destroys nothing.
 * Truncation still lands at construction, before a single {@see write()}
 * call, for every accepted open: a failure in the middle of streaming
 * therefore still leaves a partial file on disk where the old content used
 * to be; nothing is restored. There is deliberately no
 * temp-file-plus-rename machinery here: the CLI's single write pass either
 * completes or reports a short-write RuntimeException, and callers that
 * need atomic replacement must provide it themselves. The refusal pre-checks
 * in {@see refuseUnopenablePath()} name common open failures before fopen()
 * emits its E_WARNING; they are diagnostics, not a confinement capability —
 * path confinement lives in the CLI jail (see the --unsafe-paths docs), and
 * this class cannot see over the caller's shoulder. What the caller CAN
 * hand over is the gate's lstat dev:ino snapshot: with it, a symlink or a
 * swapped file planted between the caller's gate and this open is refused
 * before the truncate; without it the writer behaves as it always has.
 *
 * Every failure message interpolates the path through
 * {@see displayablePath()}, so an exception's text is safe to embed in a
 * terminal frame or a log line at BUILD time — the sweep no longer relies
 * on each caller remembering the CLI display choke. The stored path itself
 * stays byte-exact; only the rendered message is swept.
 */
final class FileOutputWriter implements OutputWriter
{
    private string $path;

    /** @var resource|null */
    private $fp;

    /**
     * @param string $path output target
     * @param int|null $expectedDev dev from the caller's gate lstat snapshot
     * @param int|null $expectedIno ino from the caller's gate lstat snapshot
     *
     * @throws \RuntimeException when the path cannot be opened, when a
     *         supplied identity snapshot no longer matches the handle
     *         (refused BEFORE truncation), or the truncate itself fails
     */
    public function __construct(string $path, ?int $expectedDev = null, ?int $expectedIno = null)
    {
        $this->path = $path;
        // fopen() reports an unopenable path with an E_WARNING *before* it returns
        // false, so the refusal below used to arrive after the noise — under this library's
        // failOnWarning gate that made the honest door look like a defect, and in a log
        // pipeline it put a PHP warning ahead of the message that explains it. The shapes a
        // write-open can fail in are enumerable, so name them loudly here and leave fopen()
        // for the bytes. The === false guard stays as the fail-closed net for whatever the
        // pre-checks cannot see (a permission flip in between, a read-only remount, a
        // symlink racing out from under dirname()); a warning there is a real surprise.
        $this->refuseUnopenablePath($path);

        // Mode 'c' instead of the plain 'w' the early drafts used: 'w'
        // truncates whatever it lands on AT OPEN, so the identity refusal
        // below would already have destroyed the very bytes it exists to
        // protect. 'c' opens for writing without truncating; verification
        // runs first and only a passed check reaches ftruncate().
        $handle = fopen($path, 'c');
        if ($handle === false) {
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path));
        }

        if ($expectedDev !== null && $expectedIno !== null) {
            // fstat reads the REAL file behind the handle — the dev:ino the
            // caller's gate lstat-snapshotted must still agree, or something
            // was swapped (or linked) into the path inside the gate→open
            // window. Disclose: microseconds remain between the pre-checks
            // above and this open; the snapshot narrows the race to that
            // window, it does not abolish it — closing it fully needs an
            // open-time O_NOFOLLOW the portable stream API does not expose.
            $stat = fstat($handle);
            if ($stat === false
                || $stat['dev'] !== $expectedDev
                || $stat['ino'] !== $expectedIno
            ) {
                fclose($handle);
                throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path) . " (identity changed since the caller's gate)");
            }
        }

        if (!ftruncate($handle, 0)) {
            fclose($handle);
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path) . ' (truncate failed)');
        }
        rewind($handle);

        $this->fp = $handle;
    }

    /**
     * @throws \RuntimeException when no write-open on $path can possibly succeed
     */
    private static function refuseUnopenablePath(string $path): void
    {
        $directory = dirname($path);

        // fopen('c') follows symlinks just as 'w' did, and every check
        // below follows the link too — a path that IS a symlink would pass
        // all of them while truncating whatever it points at, anywhere the
        // process can write. The output directory being writable is no
        // defense when the victim lives outside it, so refuse the link
        // itself before anything dereferences it.
        if (is_link($path)) {
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path) . ' (path is a symbolic link)');
        }

        if (is_dir($path)) {
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path) . ' (path is a directory)');
        }

        if (!is_dir($directory)) {
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path)
                . ' (directory does not exist: ' . self::displayablePath($directory) . ')');
        }

        if (!is_writable($directory)) {
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path)
                . ' (directory is not writable: ' . self::displayablePath($directory) . ')');
        }

        if (file_exists($path) && !is_writable($path)) {
            throw new \RuntimeException('Failed to open file for writing: ' . self::displayablePath($path) . ' (file is not writable)');
        }
    }

    public function write(string $chunk): void
    {
        if ($this->fp === null) {
            throw new \LogicException('FileOutputWriter: write() called after close(): ' . self::displayablePath($this->path));
        }
        $written = fwrite($this->fp, $chunk);
        if ($written === false || $written !== strlen($chunk)) {
            throw new \RuntimeException('FileOutputWriter: short write to ' . self::displayablePath($this->path));
        }
    }

    /**
     * Push buffered bytes to disk. Unlike {@see write()}, flush() on an already
     * closed writer stays a silent no-op instead of raising — the asymmetry is
     * deliberate and narrower than it looks.
     *
     * Why write() is loud: a dropped post-close write means bytes the caller
     * intended to emit never land, and they land nowhere discoverable — the
     * only honest answer is a LogicException. Why flush() is quiet: closing a
     * stream already flushes it (fclose drains the buffer), so a late flush()
     * has no pending payload to lose; it is asking for completion of something
     * that is already true. That makes it safe to keep the call unconditional
     * in teardown-shaped code paths that cannot know whether close() already
     * ran — a throw there would turn a redundant call into a fatal during
     * destruction.
     *
     * The remaining failure mode stays reported: flush() over a LIVE handle
     * whose fflush() answers false raises.
     */
    public function flush(): void
    {
        if ($this->fp !== null && !fflush($this->fp)) {
            throw new \RuntimeException('FileOutputWriter: flush() failed on ' . self::displayablePath($this->path));
        }
    }

    public function __destruct()
    {
        // PHP cannot propagate an exception out of a destructor (it becomes a
        // fatal during shutdown), so the best-effort close here swallows the
        // loud close() failure. Callers who care about the final flush result
        // must call close() explicitly — that is the documented loud surface.
        try {
            $this->close();
        } catch (\RuntimeException) {
            // Disclosed by design: the explicit-close contract carries the error.
        }
    }

    public function close(): void
    {
        if ($this->fp !== null) {
            // fclose() returns false when the final flush
            // fails (disk full, mounted read-only mid-stream, hung device) —
            // silently nulling the handle reported a completed file that was
            // truncated on disk. Detach first so neither close() nor the
            // destructor can double-close the resource, then answer loudly.
            $handle = $this->fp;
            $this->fp = null;
            if (!fclose($handle)) {
                throw new \RuntimeException('FileOutputWriter: close() failed on ' . self::displayablePath($this->path));
            }
        }
    }

    /**
     * The form of a path that may appear inside a failure message: control
     * bytes, bidi overrides, and zero-width characters are swept away before
     * the exception text exists, so a thrown message is safe for a terminal
     * frame or a log line without the catcher re-sweeping it. Mirrors the
     * CLI display choke ({@see \SugarCraft\CodeShot\Lang}) at the source, and
     * is near-idempotent, so a choke that sweeps again changes nothing.
     */
    private static function displayablePath(string $path): string
    {
        return Sanitize::untrustedForDisplay($path);
    }
}
