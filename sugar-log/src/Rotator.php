<?php

declare(strict_types=1);

namespace SugarCraft\Log;

/**
 * Size-based rotation policy for a log file the Logger opened itself.
 *
 * Original SugarCraft: charmbracelet/log ships no rotator, and neither did
 * this library until plan step SL-ROT-1 (owner answer H: "size rotation on
 * write (keep N)"). The knob is a byte bound plus a number of generations
 * to keep; the Logger consults it before writing a record, so a file is
 * rotated once its bytes have reached the bound. The record that trips the
 * threshold lands in the fresh file, which means the rotated file may
 * overshoot the bound by at most one record - the bound is a "rotate at the
 * next write once you are this big" promise, not a hard ceiling.
 *
 * Naming follows the classic scheme the readers already understand: the
 * newest rotated generation is `path.1`, the one before it `path.2`, and so
 * on up to `keep` copies. Keeping zero copies truncates the file in place
 * instead of renaming, so the current file is always the only one.
 *
 * The rotate step is synchronous filesystem work (rename/unlink/ftruncate),
 * never a spawned child: {@see \SugarCraft\Log\Logger} drives it inline on
 * the write path, so the process never carries an unwaited helper.
 */
final class Rotator
{
    private function __construct(
        private readonly int $maxBytes,
        private readonly int $keep,
    ) {
    }

    /**
     * @param int $maxBytes byte bound that triggers a rotation (>= 1)
     * @param int $keep     generations to keep as `.1` .. `.keep` (>= 0)
     */
    public static function new(int $maxBytes, int $keep = 1): self
    {
        if ($maxBytes < 1) {
            throw new \InvalidArgumentException(Lang::t('rotator.non_positive_bytes', ['value' => (string) $maxBytes]));
        }

        if ($keep < 0) {
            throw new \InvalidArgumentException(Lang::t('rotator.negative_keep', ['value' => (string) $keep]));
        }

        return new self($maxBytes, $keep);
    }

    public function withMaxBytes(int $maxBytes): self
    {
        return self::new($maxBytes, $this->keep);
    }

    public function withKeep(int $keep): self
    {
        return self::new($this->maxBytes, $keep);
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    public function keep(): int
    {
        return $this->keep;
    }

    /**
     * Whether a file of $size bytes has reached the bound.
     */
    public function shouldRotate(int $size): bool
    {
        return $size >= $this->maxBytes;
    }

    /**
     * The filename of the $generation-th rotated copy of $path.
     */
    public static function generationPath(string $path, int $generation): string
    {
        return $path . '.' . $generation;
    }

    /**
     * Rotate $path: shift the kept generations down by one and move the
     * current file into `.1` (or truncate in place when keep is zero).
     *
     * Rotating a path that is not a file is a silent no-op: there is
     * nothing to keep. Failures to move a generation that does exist throw
     * RuntimeException; the Logger turns that into a stderr notice and
     * keeps writing rather than escalating an I/O problem into a crash.
     * When keep is zero the in-place truncate refuses paths that are not
     * regular files (planted symlinks included) with a RuntimeException —
     * the same fail-fast shape rule as the Logger write path (2026-12-15).
     */
    public function rotate(string $path): void
    {
        \clearstatcache(true, $path);

        if (!\is_file($path)) {
            return;
        }

        if ($this->keep === 0) {
            // [L-042] Truncate follows the write-path discipline: lstat first,
            // refuse anything not a regular file so a planted symlink is
            // never truncated through. The fopen can still race a swap (no
            // O_NOFOLLOW); the handle fstat recheck closes most of it, the
            // same disclosed residual as the read side.
            \clearstatcache(true, $path);
            $stat = @\lstat($path);
            if ($stat === false || !self::isRegularMode((int) $stat['mode'])) {
                throw new \RuntimeException(Lang::t('rotator.rotate_failed', ['path' => $path]));
            }

            $handle = @\fopen($path, 'r+b');

            if ($handle === false) {
                throw new \RuntimeException(Lang::t('rotator.rotate_failed', ['path' => $path]));
            }

            if (((int) (\fstat($handle)['mode'] ?? 0) & 0o170000) !== 0o100000) {
                \fclose($handle);

                throw new \RuntimeException(Lang::t('rotator.rotate_failed', ['path' => $path]));
            }

            \ftruncate($handle, 0);
            \fclose($handle);

            return;
        }

        for ($i = $this->keep; $i >= 1; --$i) {
            $generation = self::generationPath($path, $i);
            \clearstatcache(true, $generation);

            if (!\is_file($generation)) {
                continue;
            }

            if ($i === $this->keep) {
                if (!@\unlink($generation)) {
                    throw new \RuntimeException(Lang::t('rotator.rotate_failed', ['path' => $generation]));
                }

                continue;
            }

            if (!@\rename($generation, self::generationPath($path, $i + 1))) {
                throw new \RuntimeException(Lang::t('rotator.rotate_failed', ['path' => $generation]));
            }
        }

        if (!@\rename($path, self::generationPath($path, 1))) {
            throw new \RuntimeException(Lang::t('rotator.rotate_failed', ['path' => $path]));
        }
    }

    /**
     * Shared shape rule with Logger's write path: only plain regular files may
     * be truncated in place (LogReader::openNoFollow precedent, 2026-12-15).
     */
    private static function isRegularMode(int $mode): bool
    {
        return ($mode & 0o170000) === 0o100000;
    }
}
