<?php

declare(strict_types=1);

namespace SugarCraft\MdView;

/**
 * File watching utility for auto-reload on change.
 *
 * Mirrors charmbracelet/glow's file watching behaviour.
 *
 * Poll contract: the pager's reload path runs ONE pump per session. The
 * fixed arm re-arms a `ReloadTickMsg` (MdViewModel::RELOAD_POLL_SECONDS)
 * per handled tick and drives a single-shot (dev, inode, mtime, size) probe
 * through this class; the adaptive arm (MdViewModel::withPollingWatch())
 * hands the sweep itself to SugarCraft\Async\PollingWatcher, whose bounded
 * backoff drives the same tick chain. Either way: no generator, no sleep
 * inside the loop, and nothing to cancel but the chain — dropping it
 * (quit, or an un-armed watch) stops the sweeping at the next boundary. An
 * earlier test-only exponential-backoff generator in this file was deleted
 * rather than wired; the fleet-grade backoff primitive that replaced it
 * lives in sugar-async, and mdview CONSUMES it (D25) instead of re-minting
 * its own.
 */
final class FileWatcher
{
    public function __construct(private readonly string $path) {}

    /**
     * Check if the file's mtime differs from the given baseline.
     *
     * Strict "!==": any differing timestamp reports a change, but a file
     * restored to its EXACT prior mtime is invisible here — a git checkout
     * that rewinds the timestamp to the value we already recorded returns
     * false. That restore case is covered by {@see pollTuple()}, which
     * compares the full (dev, inode, mtime, size) fingerprint instead of
     * mtime alone.
     */
    public function hasChangedSince(int $mtime): bool
    {
        // Scope the cache drop to THIS path (finding 091): a global
        // clearstatcache() in a hot poll would invalidate every other
        // cached stat the process holds.
        clearstatcache(true, $this->path);

        if (is_file($this->path) === false) {
            return false;
        }

        $currentMtime = @filemtime($this->path);

        return $currentMtime !== false && $currentMtime !== $mtime;
    }

    /**
     * Current (dev, inode, mtime, size) fingerprint of a file, or null when
     * the path is not a readable regular file. Baseline for {@see pollTuple()}.
     *
     * The device and inode ride along so a rename-onto-target (an editor
     * saving through a temp file) changes the fingerprint even when the
     * mtime and byte size are preserved. The pager's auto-reload sweep
     * takes one snapshot per tick without sleeping — a single-shot probe,
     * so the pump contract has nothing to bound here. The stat cache drop
     * is scoped to this path (finding 091).
     *
     * @return array{0:int, 1:int, 2:int, 3:int}|null
     */
    public static function snapshot(string $path): ?array
    {
        clearstatcache(true, $path);
        if (is_file($path) === false) {
            return null;
        }

        $stat = @stat($path);

        return $stat === false
            ? null
            : [(int) $stat['dev'], (int) $stat['ino'], (int) $stat['mtime'], (int) $stat['size']];
    }

    /**
     * One non-blocking change check against a (dev, inode, mtime, size)
     * baseline.
     *
     * Returns the NEW fingerprint when the file moved off the baseline (or
     * appeared where it was absent — baseline [0, 0, 0, 0]), null when
     * unchanged or still missing. This tuple law is the pager's whole
     * change story: the sweep that finds a differing tuple reloads. What
     * stays invisible is narrow — an in-place overwrite of the SAME inode
     * that preserves BOTH second-granularity mtime and byte size. A fresh
     * write that lands a new inode (an editor's temp-file rename onto the
     * target) is caught even when it preserves mtime and size.
     *
     * @param int $lastDev    baseline device id (0 with the absent sentinel)
     * @param int $lastInode  baseline inode number (0 with the absent sentinel)
     * @param int $lastMtime  baseline mtime (0 = "file assumed absent")
     * @param int $lastSize   baseline size in bytes (0 pairs with mtime 0)
     * @return array{0:int, 1:int, 2:int, 3:int}|null
     */
    public static function pollTuple(
        string $path,
        int $lastDev,
        int $lastInode,
        int $lastMtime,
        int $lastSize,
    ): ?array {
        $current = self::snapshot($path);
        if ($current === null) {
            return null;
        }

        return ($current[0] !== $lastDev
            || $current[1] !== $lastInode
            || $current[2] !== $lastMtime
            || $current[3] !== $lastSize) ? $current : null;
    }
}
