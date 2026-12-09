<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use SugarCraft\Clipboard\Chain;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * Hand copied text to the host's clipboard tool, alongside the OSC 52 write.
 *
 * OSC 52 alone is not enough on the setups a terminal agent actually runs in.
 * tmux's default `set-clipboard external` IGNORES an application's OSC 52 (it
 * only lets tmux itself set the outer terminal's clipboard), so a copy made
 * inside tmux went nowhere; many terminals also ship with OSC 52 writes off.
 * `tmux load-buffer -w -` is the documented way in: it fills a tmux paste
 * buffer AND forwards the text to the outer terminal through tmux's own
 * OSC 52. Outside tmux the platform tool is tried — the same ladder
 * sugar-clipboard's Chain plans (pbcopy, clip + powershell, wl-copy, xclip,
 * xsel, with the WSL host-clipboard leg first). The LADDER itself is no
 * longer hand-rolled here: CC5-CLIP (2026-12) adopted
 * {@see Chain::plan()} after sugar-clipboard became the law home, which
 * also fixes the divergence its README names — the tmux arm now gates on
 * TMUX *or* TERM_PROGRAM=tmux, not on TMUX alone. Only the spawn stays
 * local, because this seat must keep the containment-scrubbed child
 * environment and the Windows staged-stdin route; the library's own runner
 * inherits the full parent env and feeds a plain pipe.
 *
 * ONE TOOL, FIRST MATCH, BEST EFFORT. A copy is a convenience riding on a
 * mouse release: nothing here throws, a missing tool or a failed exit is
 * simply "not copied by this route" (the OSC 52 write went out regardless),
 * and the whole spawn is held to {@see TIMEOUT_SECONDS} with a TERM→KILL
 * ladder so a wedged X forward cannot freeze the TUI.
 *
 * STDOUT/STDERR GO TO /dev/null, NOT PIPES. `xclip` and `wl-copy` fork a
 * daemon that keeps serving the selection after the command returns; a
 * daemon holding our pipe's write end would make every drain wait out the
 * deadline. Only stdin is a pipe, and it is closed as soon as the text is in.
 */
final class SystemClipboard
{
    /** Wall-clock budget for one copy, spawn to reap. */
    public const TIMEOUT_SECONDS = 1.0;

    private const TERMINATE_GRACE_SECONDS = 0.25;

    private const KILL_GRACE_SECONDS = 0.25;

    private const EXIT_POLL_MICROSECONDS = 5_000;

    /**
     * Test seam: replaces the spawn. Receives the argv and the text, returns
     * whether the copy succeeded. Null runs the real tool.
     *
     * @var (\Closure(list<string>, string): bool)|null
     */
    private static ?\Closure $runner = null;

    /**
     * Test seam: replaces candidate DISCOVERY, not the spawn. {@see $runner}
     * stands in for one tool's spawn AFTER discovery found it; on a headless
     * host — CI, a bare ssh session — discovery legitimately finds nothing
     * (no TMUX, no DISPLAY, no WAYLAND_DISPLAY), so a flow test there never
     * reaches the runner at all. This seam stands in for the found list
     * itself. It widens no gate: production never sets it, and the real
     * {@see candidates()} still demands the env hint AND a located binary
     * before a spawn is ever aimed anywhere — that polarity is pinned in
     * `SystemClipboardTest::testAHeadlessHostDiscoversNothingForTheRealGate()`.
     *
     * @var list<list<string>>|null
     */
    private static ?array $candidatesOverride = null;

    /**
     * Copy $text with the first clipboard tool this host offers.
     *
     * @return bool true when a tool accepted the text
     */
    public static function copy(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        foreach (self::candidates() as $argv) {
            if (self::run($argv, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The argv list to try, in order, for this environment. Each entry's
     * binary has already been located on PATH, so a spawn never targets a
     * missing program (PHP warns on that, and the suite fails on warnings).
     *
     * @return list<list<string>>
     */
    public static function candidates(): array
    {
        if (self::$candidatesOverride !== null) {
            return self::$candidatesOverride;
        }

        // sugar-clipboard owns the ladder (law home per its README); this
        // seat only supplies the OS family and the PATH locator. Windows
        // needs the extension walk (clip.exe, powershell.exe); everywhere
        // else a bare name is the whole story.
        return Chain::plan(
            PHP_OS_FAMILY,
            Chain::snapshotEnvironment(),
            Chain::locator(withWindowsExtensions: PHP_OS_FAMILY === 'Windows'),
        );
    }

    /**
     * @param (\Closure(list<string>, string): bool)|null $runner
     */
    public static function useRunnerForTesting(?\Closure $runner): void
    {
        self::$runner = $runner;
    }

    /**
     * Arm or clear the discovery override of {@see candidates()}.
     *
     * @param list<list<string>>|null $candidates
     */
    public static function useCandidatesForTesting(?array $candidates): void
    {
        self::$candidatesOverride = $candidates;
    }

    /**
     * @param list<string> $argv
     */
    private static function run(array $argv, string $text): bool
    {
        if (self::$runner !== null) {
            return (self::$runner)($argv, $text);
        }

        // Windows: a stdin pipe write blocks past 4 KiB and select() cannot
        // bound it, so the text rides a staged file descriptor instead.
        $win = WindowsPipes::runtimeNeedsIt();
        $staged = $win ? WindowsPipes::stageStdin($text) : null;
        if ($win && $staged === null) {
            return false;
        }
        $null = $win ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => $staged !== null ? ['file', $staged, 'r'] : ['pipe', 'r'],
            1 => ['file', $null, 'w'],
            2 => ['file', $null, 'w'],
        ];

        // Direct argv, never a shell string: the text goes in on stdin and no
        // byte of it is ever parsed as a command.
        $process = @proc_open($argv, $descriptors, $pipes, null, ProcessContainment::env());
        if (!\is_resource($process)) {
            if ($staged !== null) {
                @unlink($staged);
            }

            return false;
        }

        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $written = true;
        if ($staged === null) {
            $written = self::feed($pipes[0], $text, $deadline);
            fclose($pipes[0]);
        }

        // The exit code comes from the status poll, not proc_close(): once
        // proc_get_status() has observed the exit, proc_close() reports -1.
        $exitCode = $written ? self::waitForExit($process, $deadline) : null;
        if ($exitCode === null) {
            BoundedShutdown::escalate(
                static function (int $signal) use ($process): void {
                    ProcessContainment::terminate($process, $signal);
                },
                static fn (): bool => (proc_get_status($process)['running'] ?? false) !== true,
                self::TERMINATE_GRACE_SECONDS,
                self::KILL_GRACE_SECONDS,
            );
        }

        proc_close($process);
        if ($staged !== null) {
            @unlink($staged);
        }

        return $exitCode === 0;
    }

    /**
     * Write all of $text before $deadline without ever blocking on a child
     * that stopped reading.
     *
     * @param resource $stdin
     */
    private static function feed($stdin, string $text, float $deadline): bool
    {
        stream_set_blocking($stdin, false);
        $offset = 0;
        $length = \strlen($text);

        while ($offset < $length) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0.0) {
                return false;
            }

            $read = null;
            $write = [$stdin];
            $except = null;
            $seconds = (int) $remaining;
            $micros = (int) (($remaining - $seconds) * 1_000_000);

            if (@stream_select($read, $write, $except, $seconds, $micros) === false) {
                return false;
            }
            if ($write === []) {
                continue;
            }

            $n = @fwrite($stdin, substr($text, $offset, 65_536));
            if ($n === false) {
                return false;
            }
            $offset += $n;
        }

        return true;
    }

    /**
     * The child's exit code once it is gone, or null if $deadline passed first.
     *
     * @param resource $process
     */
    private static function waitForExit($process, float $deadline): ?int
    {
        while (true) {
            $status = proc_get_status($process);
            if (($status['running'] ?? false) !== true) {
                return (int) ($status['exitcode'] ?? -1);
            }

            if (microtime(true) >= $deadline) {
                return null;
            }

            usleep(self::EXIT_POLL_MICROSECONDS);
        }
    }
}
