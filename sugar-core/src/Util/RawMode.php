<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util;

use SugarCraft\Core\Lang;
use SugarCraft\Core\Util\Tty\PosixBackend;

/**
 * Portable raw-mode toggle for one stream's terminal device.
 *
 * Flips a tty between canonical (line-buffered, echoing) mode and raw
 * mode (one byte at a time, no echo) by shelling out to `stty` with the
 * device path resolved from the passed stream. The device flag is the
 * GNU coreutils spelling `-F`, probed first, with the BSD/macOS spelling
 * `-f` retried after it on non-Linux hosts: GNU stty documents only
 * `-F`/`--file` and rejects `-f` outright (measured on this box), while
 * stty(1) on BSD/macOS documents `-f file` and carries no `-F`
 * (man-page derivation — no BSD hardware claim). This is the
 * lightweight path for one-shot interactive CLIs (pickers, prompts)
 * that only need to read a handful of keys without standing up a full
 * event loop.
 *
 * Both methods guard on {@see TtyDetect::isAtty()} and are safe no-ops
 * when the stream is not a terminal (piped input, CI, tests) — they
 * never shell out in that case. On a real terminal every `stty`
 * invocation is checked: a missing or failing `stty` throws with a
 * named message rather than silently leaving the discipline untouched
 * (sugar-core-054: the old shell_exec result was discarded, so a host
 * without `stty` "enabled raw mode" while changing nothing).
 *
 * State preservation is exact: enable() captures the device's
 * `stty -g` snapshot first and disable() restores THAT — never
 * `stty sane`, which would overwrite the user's own terminal
 * settings with a generic guess. Calls nest by refcount: the
 * outermost enable() owns the snapshot, an inner enable() shares it,
 * and only the matching outermost disable() — the one whose refcount
 * reaches zero — restores; an inner disable() restores nothing and
 * cannot un-raw the layer above it (sugar-core-089: the class and
 * disable() docblocks used to state opposite contracts, and the code
 * followed the wrong one). A disable() without a matching enable()
 * touches nothing. A shutdown backstop restores any snapshot still
 * pending when the process exits without disable(), so a fatal in
 * consumer code cannot strand the terminal in raw mode.
 *
 * Signal generation is deliberately NOT disabled. Consumers of this
 * helper arm SIGINT as their cancel channel by design (the in-repo
 * picker runs a signal handler for exactly that reason); clearing
 * ISIG here would silently turn those Ctrl+C presses into bytes.
 *
 * Windows has no `stty`: the toggle is a documented no-op there, and
 * the console-API path belongs to the Tty backends (sc-02's story).
 *
 * Contrast with sugar-pty's `PosixTermios`: that is the FFI/termios
 * path which operates on an arbitrary PTY file descriptor and is far
 * heavier. Reach for RawMode when you only need the simple, portable
 * stty toggle and don't want the sugar-pty dependency.
 *
 * @see TtyDetect::isAtty()
 * @see \SugarCraft\Pty\Posix\PosixTermios
 */
final class RawMode
{
    /**
     * Snapshots taken by enable(), keyed by resolved device path.
     *
     * The outermost enable() of a nesting pair owns the entry: an inner
     * enable must not overwrite the pre-user-state snapshot with an
     * already-raw one, and the inner disable therefore restores
     * nothing — the entry lives until the matching outermost disable()
     * consumes it (sugar-core-089).
     *
     * @var array<string, string>
     */
    private static array $savedSnapshots = [];

    /**
     * Live enable() depth per resolved device path, parallel to
     * {@see self::$savedSnapshots}: an entry exists exactly while the
     * matching snapshot does, and disable() restores only when the
     * count returns to zero.
     *
     * @var array<string, int>
     */
    private static array $nestDepth = [];

    private static bool $backstopArmed = false;

    /**
     * Test override for the OS family that picks the stty device flag;
     * null reads the real {@see PHP_OS_FAMILY}.
     */
    private static ?string $osFamilyOverride = null;

    /**
     * Test seam replacing the stty child process; null runs the real
     * `exec`. Receives the full command line, answers
     * [trimmed stdout, exit status].
     *
     * @var (\Closure(string): array{0: string, 1: int})|null
     */
    private static ?\Closure $sttySeam = null;

    private function __construct()
    {
    }

    /**
     * Put the stream's terminal into raw mode: disable canonical input
     * and echo, switch output flow control off (`-ixon`), and deliver
     * each byte immediately (`min 1 time 0`).
     *
     * The device's `stty -g` snapshot is captured first and restored by
     * {@see disable()} (or by the shutdown backstop if the process ends
     * without a disable call). Nesting is refcounted: an inner enable()
     * shares the outermost snapshot instead of re-reading the device,
     * and only the matching outermost disable() restores (see the
     * class note).
     *
     * No-op when $stream is not a TTY (piped/CI input) or on Windows
     * (no stty; the console path lives in the Tty backends). On a TTY,
     * failure is loud: an unresolvable device path or a failing `stty`
     * throws rather than half-applying.
     *
     * @param resource $stream The interactive input stream (default STDIN)
     *
     * @throws \RuntimeException when the stream is a TTY but names no
     *                           stty-targetable device, or `stty` fails
     */
    public static function enable($stream = STDIN): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !TtyDetect::isAtty($stream)) {
            return;
        }
        $device = self::devicePath($stream);
        if ($device === null) {
            throw new \RuntimeException(Lang::t('raw_mode.stream_not_mappable', [
                'stream' => \is_resource($stream) ? \get_resource_type($stream) : \get_debug_type($stream),
            ]));
        }
        if (isset(self::$savedSnapshots[$device])) {
            // Nested enable: the outermost snapshot owns the entry, and
            // reading `stty -g` here would only capture the already-raw
            // discipline the outer enable installed. The recipe below is
            // re-applied idempotently; the depth is what the matching
            // disable() consumes.
            self::$nestDepth[$device]++;
        } else {
            self::$savedSnapshots[$device] = self::stty($device, '-g', expectAnswer: true);
            self::$nestDepth[$device] = 1;
            self::armBackstop();
        }
        // Literal recipe: this exact contiguous string is pinned by the
        // source-gate test. -ixon must be off so Ctrl+S (XOFF) arrives as
        // an ordinary byte (prompt libraries bind it for forward search).
        // ISIG deliberately stays enabled — see the class note above; the
        // recipe must never clear it.
        self::stty($device, '-icanon -echo -ixon min 1 time 0');
    }

    /**
     * Hand the device back the termios snapshot {@see enable()} took.
     *
     * Without a snapshot from a live enable() this changes NOTHING: the
     * old `stty sane` fallback destroyed the user's own terminal
     * settings on every teardown (sugar-core-054), and a generic guess
     * is still a guess. Nested enable()s share the outermost snapshot,
     * so only the last disable() — the one whose refcount reaches zero
     * and consumes the entry — restores; an inner disable() restores
     * nothing and leaves the outer layer raw (sugar-core-089).
     *
     * No-op when $stream is not a TTY or on Windows.
     *
     * @param resource $stream The interactive input stream (default STDIN)
     *
     * @throws \RuntimeException when the stream is a TTY but names no
     *                           stty-targetable device, or restoring the
     *                           snapshot fails
     */
    public static function disable($stream = STDIN): void
    {
        if (PHP_OS_FAMILY === 'Windows' || !TtyDetect::isAtty($stream)) {
            return;
        }
        $device = self::devicePath($stream);
        if ($device === null) {
            throw new \RuntimeException(Lang::t('raw_mode.stream_not_mappable', [
                'stream' => \is_resource($stream) ? \get_resource_type($stream) : \get_debug_type($stream),
            ]));
        }
        if (!isset(self::$savedSnapshots[$device])) {
            return;
        }
        if (--self::$nestDepth[$device] > 0) {
            // Inner disable: the outer enable()'s session is still live
            // and restoring now would un-raw it (sugar-core-089).
            return;
        }
        unset(self::$nestDepth[$device]);
        $snapshot = self::$savedSnapshots[$device];
        unset(self::$savedSnapshots[$device]);
        self::stty($device, $snapshot);
    }

    /**
     * The device path $stream's descriptor names, or null when it names
     * none that `stty` can target.
     *
     * Resolves the stream's file descriptor via the Tty seam and reads
     * the platform descriptor table (`/proc/self/fd`, `/dev/fd`).
     * Descriptor targets that are anonymous kernels objects
     * (`pipe:[123]`, `socket:[456]`) have no path to re-open and
     * produce null, as do streams with no descriptor at all. A tty
     * stream reaching null is a refusing host (no descriptor table);
     * callers throw with a named message rather than falling back to
     * the inherited controlling terminal — that fallback was the
     * original wrong-fd bug.
     */
    public static function devicePath($stream): ?string
    {
        $fd = PosixBackend::descriptorForStream($stream);
        if ($fd === null) {
            return null;
        }
        foreach (['/proc/self/fd', '/dev/fd'] as $table) {
            if (!\is_dir($table)) {
                continue;
            }
            $link = @\readlink($table . '/' . $fd);
            if (!\is_string($link) || $link === '' || $link[0] !== '/') {
                continue;
            }
            if (\str_contains($link, '[')) {
                // Anonymous kernel object — pipe/socket/anon_inode.
                return null;
            }
            return $link;
        }

        return null;
    }

    /**
     * @internal test seam; production code never calls this.
     *
     * Pretend the host family is $family when choosing the stty device
     * flag (null restores the real {@see PHP_OS_FAMILY} read), so the
     * BSD retry leg can be pinned on a GNU runner.
     */
    public static function armOsForTesting(?string $family): void
    {
        self::$osFamilyOverride = $family;
    }

    /**
     * @internal test seam; production code never calls this.
     *
     * Run $seam in place of the stty child process.
     */
    public static function armSttySeamForTesting(?\Closure $seam): void
    {
        self::$sttySeam = $seam;
    }

    /** Forget every seam and snapshot — the standard inter-test reset. */
    public static function resetForTesting(): void
    {
        self::$osFamilyOverride = null;
        self::$sttySeam = null;
        self::$savedSnapshots = [];
        self::$nestDepth = [];
    }

    /**
     * The stty device-flag spellings to try, in probe order.
     *
     * GNU coreutils stty takes `-F DEVICE`/`--file=DEVICE` only — `-f`
     * parses as a setting word and is rejected (measured on this box,
     * PHP 8.3.6). The BSD/macOS stty(1) manual documents the flag
     * lowercase as `-f file` and carries no `-F` (man-page derivation —
     * no BSD hardware claim). A Linux host is a GNU host, so it gets the
     * single `-F` spelling and its command bytes never change; everywhere
     * else GNU is probed first and the BSD spelling retried after a
     * rejection, so a host of either flavour works.
     *
     * @return non-empty-list<'-F'|'-f'>
     */
    private static function deviceFlags(): array
    {
        return (self::$osFamilyOverride ?? \PHP_OS_FAMILY) === 'Linux' ? ['-F'] : ['-F', '-f'];
    }

    /**
     * Run `stty` against one device and return stdout, throwing with a
     * named message on any failure (missing binary, non-zero exit, and —
     * when $expectAnswer — an empty answer). Mode-SET invocations legally
     * print nothing, so they pass $expectAnswer = false.
     *
     * The device flag is probed per {@see deviceFlags()}: a rejected read
     * under the GNU spelling gets one retry under the BSD spelling before
     * the failure is named.
     */
    private static function stty(string $device, string $mode, bool $expectAnswer = false): string
    {
        // Each setting is its own argv word (GNU stty rejects a single
        // combined settings string); every token is escaped individually.
        $tokens = \preg_split('/\s+/', $mode, -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $args = $tokens === [] ? '' : ' ' . \implode(' ', \array_map('\escapeshellarg', $tokens));
        $lastStatus = -1;
        foreach (self::deviceFlags() as $flag) {
            [$answer, $status] = self::runStty('stty ' . $flag . ' ' . \escapeshellarg($device) . $args . ' 2>/dev/null');
            if ($status === 0 && (!$expectAnswer || $answer !== '')) {
                return $answer;
            }
            $lastStatus = $status;
        }
        throw new \RuntimeException(Lang::t('raw_mode.stty_failed', [
            'mode' => $mode,
            'status' => (string) ($lastStatus === 0 ? 'empty' : $lastStatus),
        ]));
    }

    /**
     * Run one prepared stty command line and answer its trimmed stdout
     * with the exit status.
     *
     * exec() rather than shell_exec(): the exit status is the contract
     * and shell_exec discards it. Every argument is escaped per the
     * repo rule; the trailing stderr redirect keeps a failing stty's
     * chatter out of the user's screen — the exception names the mode
     * string and exit code, which is the actionable half.
     *
     * @return array{0: string, 1: int}
     */
    private static function runStty(string $command): array
    {
        if (self::$sttySeam !== null) {
            return (self::$sttySeam)($command);
        }
        $output = [];
        $status = -1;
        \exec($command, $output, $status);

        return [\trim(\implode("\n", $output)), $status];
    }

    /**
     * Restore any still-pending snapshot at process shutdown, once.
     *
     * Best-effort by design: a consumer fatal between enable() and
     * disable() would otherwise strand the user's shell in raw mode.
     * Failures during shutdown are swallowed — there is no caller left
     * to name them to, and the terminal is no worse off than without
     * the backstop.
     */
    private static function armBackstop(): void
    {
        if (self::$backstopArmed) {
            return;
        }
        self::$backstopArmed = true;
        $installPid = \getmypid();
        \register_shutdown_function(static function () use ($installPid): void {
            self::restoreAtShutdown($installPid);
        });
    }

    /**
     * Shutdown body of the backstop. A forked child inherits the shutdown
     * queue and exits through it, and the snapshots belong to the parent's
     * terminal, so a process other than the installing one restores nothing.
     */
    private static function restoreAtShutdown(int $installPid): void
    {
        if (\getmypid() !== $installPid) {
            return;
        }
        foreach (self::$savedSnapshots as $device => $snapshot) {
            unset(self::$savedSnapshots[$device]);
            // The snapshot travels as one word, unchanged from before
            // sugar-core-084; the flag probe gives the BSD spelling its
            // turn only where the GNU one was rejected. Best-effort: a
            // failure here is swallowed exactly as it always was.
            foreach (self::deviceFlags() as $flag) {
                [, $status] = @self::runStty('stty ' . $flag . ' ' . \escapeshellarg($device) . ' ' . \escapeshellarg($snapshot) . ' 2>/dev/null');
                if ($status === 0) {
                    break;
                }
            }
        }
    }
}
