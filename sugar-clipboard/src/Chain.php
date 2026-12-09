<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

use Closure;

use function fclose;
use function is_resource;
use function proc_close;

/**
 * The native-tool fallback chain: the copy commands a host credibly has.
 *
 * When OSC 52 cannot deliver ({@see Terminal} said Refused or Unknown, or the
 * caller wants belt-and-braces), this class walks platform copy tools in
 * preference order and stops at the first success. The matrix mirrors
 * sugar-core's {@code Util/Clipboard/Clipboard} candidate order exactly —
 * that clone is the one this library replaces, and the two must agree
 * byte-for-byte on what gets run, so the flip of the old util into a
 * delegate cannot change anyone's behavior. The divergences are sealed into
 * the seam record (see README): this chain additionally covers the
 * {@code TERM_PROGRAM=tmux} arm (tmux clients launched outside a tmux
 * session), and like candy-code's copy it escalates ONLY on a timeout — a
 * tool that exits fast with a failure needs no kill ladder.
 *
 * The laws this class owns:
 * - ONE TOOL, FIRST MATCH, BEST EFFORT. Nothing throws because a clipboard
 *   tool is missing; the outcome list IS the answer, and the caller decides
 *   what to announce. The empty-text case is empty hands: no spawn.
 * - NO SHELL, EVER. Candidates are argv arrays whose first element is a
 *   path resolved by the probe, so a PATH poisoned by an attacker cannot
 *   masquerade as a copy tool (an unclosed quote is no longer an injection).
 * - STDOUT/STDERR TO THE NULL DEVICE, NEVER PIPES. {@code xclip} and
 *   {@code wl-copy} daemonize to serve later pastes; a pipe they hold open
 *   would keep the deadline waiting for a child that already did its job.
 * - BOUNDED EVERYWHERE. Each attempt gets {@see self::TIMEOUT_SECONDS} to
 *   drain stdin and exit; a timed-out attempt rides TERM → KILL graces, and
 *   the close always happens exactly once on every path (child-lifetime
 *   accounting: spawn to close, no early return between).
 *
 * Determinism: both {@see withPathProbe()} and {@see withRunner()} are
 * seams. A probe supplies the binary map, a runner supplies the
 * (argv, text) → bool verdict — with a runner installed nothing is ever
 * spawned, which is how the suite pins the full ladder without a wall clock.
 */
final class Chain
{
    /** Seconds one attempt gets to drain stdin and exit (sugar-core parity). */
    public const TIMEOUT_SECONDS = 1.0;

    /** Seconds a timed-out attempt gets to honor SIGTERM. */
    public const TERMINATE_GRACE_SECONDS = 0.25;

    /** Seconds a SIGKILLed attempt gets to be reaped before we give up waiting. */
    public const KILL_GRACE_SECONDS = 0.25;

    /** Poll interval while waiting for a child to exit. */
    private const EXIT_POLL_MICROSECONDS = 5000;

    /** Bytes per stdin write while feeding the tool. */
    private const FEED_SLICE_BYTES = 65536;

    /** The Windows/WSL leg: PowerShell reads the clipboard text from stdin. */
    private const POWERSHELL_SET_CLIPBOARD = [
        'powershell.exe',
        '-NoProfile',
        '-NonInteractive',
        '-Command',
        'Set-Clipboard -Value ([Console]::In.ReadToEnd())',
    ];

    /** The environment keys the matrix reads (missing key means "off"). */
    private const ENVIRONMENT_KEYS = ['TMUX', 'TERM_PROGRAM', 'WAYLAND_DISPLAY', 'DISPLAY', 'WSL_INTEROP', 'WSL_DISTRO_NAME'];

    /**
     * @param array<string, string> $environment
     * @param Closure(string):?string $pathProbe
     * @param (Closure(array<int, string>, string): bool)|null $runner
     */
    private function __construct(
        private string $osFamily,
        private array $environment,
        private Closure $pathProbe,
        private ?Closure $runner,
        private float $timeoutSeconds,
        private float $terminateGraceSeconds,
        private float $killGraceSeconds,
    ) {
    }

    /**
     * @param array<string, string>|null $environment defaults to a snapshot of the live process environment
     * @param (Closure(string):?string)|null $pathProbe defaults to a PATH walk
     * @param (Closure(array<int, string>, string): bool)|null $runner when set, replaces spawning entirely
     */
    public static function new(
        ?string $osFamily = null,
        ?array $environment = null,
        ?Closure $pathProbe = null,
        ?Closure $runner = null,
        ?float $timeoutSeconds = null,
        ?float $terminateGraceSeconds = null,
        ?float $killGraceSeconds = null,
    ): self {
        return new self(
            $osFamily ?? PHP_OS_FAMILY,
            $environment ?? self::snapshotEnvironment(),
            $pathProbe ?? self::locator(),
            $runner,
            $timeoutSeconds ?? self::TIMEOUT_SECONDS,
            $terminateGraceSeconds ?? self::TERMINATE_GRACE_SECONDS,
            $killGraceSeconds ?? self::KILL_GRACE_SECONDS,
        );
    }

    /**
     * Immutable copy with one or more fields replaced. Presence (not
     * null-ness) decides: {@see withoutRunner()} legitimately clears.
     *
     * @param array<string, mixed> $overrides
     */
    private function copyWith(array $overrides): self
    {
        $pick = static fn (string $key, mixed $current): mixed => array_key_exists($key, $overrides) ? $overrides[$key] : $current;

        return new self(
            (string) $pick('osFamily', $this->osFamily),
            (array) $pick('environment', $this->environment),
            $pick('pathProbe', $this->pathProbe),
            $pick('runner', $this->runner),
            (float) $pick('timeoutSeconds', $this->timeoutSeconds),
            (float) $pick('terminateGraceSeconds', $this->terminateGraceSeconds),
            (float) $pick('killGraceSeconds', $this->killGraceSeconds),
        );
    }

    public function withOsFamily(string $osFamily): self
    {
        return $this->copyWith(['osFamily' => $osFamily]);
    }

    /**
     * @param array<string, string> $environment
     */
    public function withEnvironment(array $environment): self
    {
        return $this->copyWith(['environment' => $environment]);
    }

    /**
     * @param Closure(string):?string $pathProbe
     */
    public function withPathProbe(Closure $pathProbe): self
    {
        return $this->copyWith(['pathProbe' => $pathProbe]);
    }

    /**
     * @param Closure(array<int, string>, string): bool $runner
     */
    public function withRunner(Closure $runner): self
    {
        return $this->copyWith(['runner' => $runner]);
    }

    public function withoutRunner(): self
    {
        return $this->copyWith(['runner' => null]);
    }

    public function withTimeoutSeconds(float $seconds): self
    {
        if ($seconds <= 0.0 || $seconds > 60.0) {
            throw new \InvalidArgumentException('a clipboard attempt timeout must be greater than 0 and at most 60 seconds; got ' . $seconds);
        }

        return $this->copyWith(['timeoutSeconds' => $seconds]);
    }

    public function withTerminateGraceSeconds(float $seconds): self
    {
        if ($seconds < 0.0 || $seconds > 30.0) {
            throw new \InvalidArgumentException('a terminate grace must be between 0 and 30 seconds; got ' . $seconds);
        }

        return $this->copyWith(['terminateGraceSeconds' => $seconds]);
    }

    public function withKillGraceSeconds(float $seconds): self
    {
        if ($seconds < 0.0 || $seconds > 30.0) {
            throw new \InvalidArgumentException('a kill grace must be between 0 and 30 seconds; got ' . $seconds);
        }

        return $this->copyWith(['killGraceSeconds' => $seconds]);
    }

    public function osFamily(): string
    {
        return $this->osFamily;
    }

    /**
     * @return array<string, string>
     */
    public function environment(): array
    {
        return $this->environment;
    }

    public function timeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    public function terminateGraceSeconds(): float
    {
        return $this->terminateGraceSeconds;
    }

    public function killGraceSeconds(): float
    {
        return $this->killGraceSeconds;
    }

    /**
     * @return array<string, string>
     */
    public static function snapshotEnvironment(): array
    {
        $values = [];
        foreach (self::ENVIRONMENT_KEYS as $key) {
            $values[$key] = (string) (getenv($key) ?: '');
        }

        return $values;
    }

    /**
     * A PATH-walk probe: resolves a bare binary name to the executable that
     * would actually run, or null when nothing credible exists.
     *
     * @param string|null $pathList defaults to the live PATH
     * @return Closure(string):?string
     */
    public static function locator(?string $pathList = null, bool $withWindowsExtensions = false): Closure
    {
        $directories = explode(PATH_SEPARATOR, $pathList ?? (string) (getenv('PATH') ?: ''));
        $extensions = $withWindowsExtensions ? ['', '.exe', '.com', '.bat', '.cmd'] : [''];

        return static function (string $binary) use ($directories, $extensions): ?string {
            if ($binary === '' || str_contains($binary, "\0")) {
                return null;
            }

            foreach ($extensions as $extension) {
                foreach ($directories as $directory) {
                    if ($directory === '') {
                        continue;
                    }

                    $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $binary . $extension;
                    if (is_file($candidate) && is_executable($candidate)) {
                        return $candidate;
                    }
                }
            }

            // A caller may probe with a full path; that resolves without a walk.
            if (str_contains($binary, '/') || str_contains($binary, '\\')) {
                return is_file($binary) && is_executable($binary) ? $binary : null;
            }

            return null;
        };
    }

    /**
     * The candidate ladder for this chain's inputs: every argv as it would run.
     *
     * @return list<list<string>>
     */
    public function candidates(): array
    {
        return self::plan($this->osFamily, $this->environment, $this->pathProbe);
    }

    /**
     * The pure matrix, exposed so callers (and the sibling clones' owners)
     * can reason about one row at a time.
     *
     * @param array<string, string> $environment
     * @param callable(string):?string $locate
     * @return list<list<string>>
     */
    public static function plan(string $osFamily, array $environment, callable $locate): array
    {
        $value = static fn (string $key): string => (string) ($environment[$key] ?? '');
        $candidates = [];
        $add = static function (string $binary, string ...$args) use (&$candidates, $locate): void {
            $path = $locate($binary);
            if ($path === null || $path === '') {
                return;
            }

            $candidates[] = array_merge([$path], $args);
        };

        // Inside tmux the load-buffer route is the ONLY credible native leg:
        // it feeds the tmux buffer, and tmux's own set-clipboard (when the
        // user configured it) is what actually reaches the outer terminal.
        // Everything after it would race that, so the ladder stops here —
        // sugar-core's law, preserved.
        if ($value('TMUX') !== '' || $value('TERM_PROGRAM') === 'tmux') {
            $add('tmux', 'load-buffer', '-w', '-');
            $add('tmux', 'load-buffer', '-');

            return $candidates;
        }

        switch ($osFamily) {
            case 'Darwin':
                $add('pbcopy');
                break;

            case 'Windows':
                $add('clip');
                $add(...self::POWERSHELL_SET_CLIPBOARD);
                break;

            default:
                // WSL: the Linux session's clipboard lives in the Windows
                // host, so PowerShell goes first even though wl-copy/xclip
                // may also be installed.
                if ($value('WSL_INTEROP') !== '' || $value('WSL_DISTRO_NAME') !== '') {
                    $add(...self::POWERSHELL_SET_CLIPBOARD);
                }

                if ($value('WAYLAND_DISPLAY') !== '') {
                    $add('wl-copy');
                }

                if ($value('DISPLAY') !== '') {
                    $add('xclip', '-selection', 'clipboard');
                    $add('xsel', '--clipboard', '--input');
                }

                break;
        }

        return $candidates;
    }

    /**
     * Walk the ladder; stop at the first success; hand back every outcome.
     *
     * @return list<Attempt>
     */
    public function copy(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $attempts = [];
        foreach ($this->candidates() as $argv) {
            $attempt = $this->run($argv, $text);
            $attempts[] = $attempt;
            if ($attempt->succeeded()) {
                return $attempts;
            }
        }

        return $attempts;
    }

    /**
     * @param list<Attempt> $attempts
     */
    public static function succeeded(array $attempts): bool
    {
        foreach ($attempts as $attempt) {
            if ($attempt->succeeded()) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $argv
     */
    private function run(array $argv, string $text): Attempt
    {
        $slash = strrpos($argv[0], '/');
        $backslash = strrpos($argv[0], '\\');
        $cut = max($slash === false ? -1 : $slash, $backslash === false ? -1 : $backslash);
        $mechanism = $cut >= 0 ? substr($argv[0], $cut + 1) : $argv[0];

        if ($this->runner !== null) {
            return Attempt::new($mechanism, $argv, (bool) ($this->runner)($argv, $text));
        }

        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';

        /** @var resource|false $process */
        $process = @proc_open($argv, [
            0 => ['pipe', 'r'],
            1 => ['file', $nullDevice, 'w'],
            2 => ['file', $nullDevice, 'w'],
        ], $pipes);

        if (!is_resource($process)) {
            return Attempt::new($mechanism, $argv, false);
        }

        $deadline = hrtime(true) / 1e9 + $this->timeoutSeconds;

        $written = self::feed($pipes[0], $text, $deadline);
        fclose($pipes[0]);

        $exitCode = $written ? self::waitForExit($process, $deadline) : null;
        if ($exitCode === null) {
            $this->escalate($process);
        }

        // One close, after every path has settled the child.
        proc_close($process);

        return Attempt::new($mechanism, $argv, $exitCode === 0);
    }

    /**
     * Timeout ladder: SIGTERM, wait the grace; still alive, SIGKILL, wait
     * again. Best-effort both ways — the close afterwards never blocks.
     *
     * @param resource $process
     */
    private function escalate($process): void
    {
        proc_terminate($process);
        if ($this->awaitExit($process, $this->terminateGraceSeconds)) {
            return;
        }

        if (function_exists('posix_kill')) {
            $pid = (int) (proc_get_status($process)['pid'] ?? 0);
            if ($pid > 0) {
                posix_kill($pid, 9); // 9 is SIGKILL; pcntl is not a dependency.
            }
        }

        $this->awaitExit($process, $this->killGraceSeconds);
    }

    /**
     * @param resource $process
     */
    private function awaitExit($process, float $grace): bool
    {
        $deadline = hrtime(true) / 1e9 + $grace;
        while (true) {
            $status = proc_get_status($process);
            if ($status['running'] !== true) {
                return true;
            }

            if (hrtime(true) / 1e9 > $deadline) {
                return false;
            }

            usleep(self::EXIT_POLL_MICROSECONDS);
        }
    }

    /**
     * Feed stdin under one shared deadline without ever blocking past it.
     *
     * @param resource $stdin
     */
    private static function feed($stdin, string $text, float $deadline): bool
    {
        stream_set_blocking($stdin, false);

        $length = strlen($text);
        $offset = 0;
        while ($offset < $length) {
            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                return false;
            }

            $read = null;
            $write = [$stdin];
            $except = null;
            $ready = @stream_select($read, $write, $except, (int) $remaining, (int) (($remaining - (int) $remaining) * 1e6));
            if ($ready === false) {
                return false;
            }

            if ($ready === 0) {
                // The deadline, not a signal, decides this leg; loop and judge
                // the moment stream_select() can no longer be reached.
                continue;
            }

            $written = @fwrite($stdin, substr($text, $offset, self::FEED_SLICE_BYTES));
            if ($written === false) {
                return false;
            }

            $offset += $written;
        }

        return true;
    }

    /**
     * @param resource $process
     */
    private static function waitForExit($process, float $deadline): ?int
    {
        while (true) {
            $status = proc_get_status($process);
            if ($status['running'] !== true) {
                return (int) $status['exitcode'];
            }

            if (hrtime(true) / 1e9 > $deadline) {
                return null;
            }

            usleep(self::EXIT_POLL_MICROSECONDS);
        }
    }
}
