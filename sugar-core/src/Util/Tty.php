<?php

declare(strict_types=1);

namespace SugarCraft\Core\Util;

use SugarCraft\Pty\Contract\Termios;

/**
 * Minimal portable TTY façade.
 *
 * This class acts as a facade over the platform-specific TTY backends:
 *
 * - **PosixBackend** — Linux, macOS, BSD; shell-out to `stty`.
 * - **WindowsBackend** — Native Windows PHP via FFI to kernel32.dll.
 *
 * The backend is selected at construction time based on the environment
 * (WSL, Mintty, native Windows).  All downstream callers (Renderer,
 * InputReader, Program) continue to use this class without any changes;
 * the backend swap is entirely internal.
 *
 * ## Platform detection order
 *
 * WSL must be detected before native Windows because WSL sets
 * `$WSL_INTEROP` but also runs a real Linux kernel — we want the POSIX
 * code path.  Mintty must be detected before `stream_isatty()` because
 * mintty uses pipe stdin so `isatty()` returns false even though a PTY
 * is present.
 *
 * @see \SugarCraft\Core\Util\Tty\PosixBackend
 * @see \SugarCraft\Core\Util\Tty\WindowsBackend
 * @see \SugarCraft\Core\Util\Tty\EnvDetect
 */
final class Tty
{
    // Re-export Backend SIGNAL_* constants so callers don't need to import both.
    public const SIGNAL_INTERRUPT = Tty\Backend::SIGNAL_INTERRUPT;
    public const SIGNAL_RESIZE    = Tty\Backend::SIGNAL_RESIZE;

    /** @var \SugarCraft\Core\Util\Tty\Backend */
    private \SugarCraft\Core\Util\Tty\Backend $backend;

    /**
     * @param resource|null $stream  defaults to STDIN
     * @param Termios|null  $termios optional pre-built Termios; passed
     *                               through to {@see Tty\PosixBackend}
     *                               for raw-mode setup. Test seam — see
     *                               {@see \SugarCraft\Core\ProgramOptions::$termios}.
     */
    public function __construct($stream = null, ?Termios $termios = null)
    {
        $this->backend = self::backend($stream ?? STDIN, $termios);
    }

    /**
     * The single backend-selection truth (finding sugar-core-056).
     *
     * WHAT THIS USED TO BE, AND WHY IT CHANGED: there were TWO copies of the
     * decision — this class's `backend()` checked `DIRECTORY_SEPARATOR`
     * FIRST (so native Windows PHP launched from inside Git-Bash, which sets
     * MSYSTEM but is a '\\' process, got a WindowsBackend INSTANCE), while
     * `concreteBackendClass()` checked the WSL/Mintty/Cygwin env probes FIRST
     * (so the same process got PosixBackend for every STATIC call — openTty,
     * restoreLast, onResize, drainSignals). Two APIs, two truths, one
     * terminal. The env-first order is the documented intent (see "Platform
     * detection order" above), and PosixBackend::size()'s arms comment already
     * described exactly that shape ("Tty picks this backend there whenever
     * MSYSTEM is set, i.e. under Git Bash"). The duplicated arm also carried
     * a dead code path: the second separator-equality return was
     * unreachable — reaching it required NOT isWsl (arms 1/2 disagree only
     * when a probe is true) while the first arm already returned
     * WindowsBackend for every '\\' process whose isWsl was false. P2-verified
     * dead, then deleted with this rationale (sc-40).
     *
     * Both paths now derive their booleans from the environment and hand them
     * to {@see decideBackendClass()}, which carries the order law. That keeps
     * the order testable on any host: the matrix in
     * {@see \SugarCraft\Core\Tests\Util\Tty\BackendSelectionTest} drives the
     * divergent shape (native Windows + mintty) without a Windows box.
     *
     * @param resource $stream
     */
    private static function backend($stream, ?Termios $termios = null): \SugarCraft\Core\Util\Tty\Backend
    {
        $class = self::decideBackendClass(
            DIRECTORY_SEPARATOR === '\\',
            Tty\EnvDetect::isWsl(),
            Tty\EnvDetect::isMintty(),
            Tty\EnvDetect::isCygwin(),
            self::windowsConsoleAttached($stream, ...self::stdStreams()),
        );

        // WindowsBackend does not take a Termios — the sugar-pty contract is
        // POSIX-only in v1.
        if ($class === Tty\WindowsBackend::class) {
            return new Tty\WindowsBackend($stream);
        }

        return new Tty\PosixBackend($stream, $termios);
    }

    /**
     * Pure backend selection over the four detection booleans (the decision
     * function behind sc-40's single-truth fix).
     *
     * Order law: every POSIX-fronted environment (WSL, Mintty/MSYS2/Git-Bash,
     * Cygwin) beats the native-Windows separator arm, because each of them
     * can wrap a '\\' PHP process while still providing the POSIX pipe the
     * PosixBackend was written for; only an unequipped native Windows process
     * takes the FFI WindowsBackend.
     *
     * ONE exception outranks the order law: a native Windows process with a
     * real Windows console on one of its std streams ($windowsConsole). The
     * MSYS runtime exports MSYSTEM into every native child, so php.exe started
     * from Git Bash, or from VS Code's Git Bash terminal, read as "mintty"
     * while it sat on a ConPTY console with no `/dev/tty` and no `stty` —
     * PosixBackend's raw mode then threw "stty -g failed" out of
     * Program::run() (measured).
     * A real mintty pipe (no winpty) is not a console, so it keeps the POSIX
     * arm it was written for.
     *
     * @return class-string<Tty\Backend>
     */
    private static function decideBackendClass(bool $nativeWindows, bool $wsl, bool $mintty, bool $cygwin, bool $windowsConsole = false): string
    {
        if ($nativeWindows && $windowsConsole) {
            return Tty\WindowsBackend::class;
        }

        if ($wsl || $mintty || $cygwin) {
            return Tty\PosixBackend::class;
        }

        if ($nativeWindows) {
            return Tty\WindowsBackend::class;
        }

        return Tty\PosixBackend::class;
    }

    public function isTty(): bool
    {
        return $this->backend->isTty();
    }

    /**
     * Open the terminal itself, whatever stdin and stdout were redirected to:
     * `/dev/tty` on POSIX, `CONIN$` and `CONOUT$` on Windows.
     *
     * Null when there is none: on POSIX without a controlling terminal, on
     * Windows unless stdout or stderr is a console. A Windows process can have
     * a console nobody sees (a CI step, a service, a scheduled task), so that
     * the devices open says nothing about a user being there; what is not
     * detected is told at {@see Tty\WindowsBackend::openTty()}. A caller that
     * gets null must refuse and not wait for keys.
     *
     * @return array{0:resource,1:resource}|null input and output
     */
    public static function openTty(): ?array
    {
        $cls = self::concreteBackendClass();
        return $cls::openTty();
    }

    /** @return array{cols:int, rows:int} */
    public function size(): array
    {
        return $this->backend->size();
    }

    public function enableRawMode(): void
    {
        $this->backend->enableRawMode();
    }

    public function restore(): void
    {
        $this->backend->restore();
    }

    /**
     * Restore the pre-raw snapshot when a raw session left one live,
     * and otherwise save the current state for the next call to restore.
     *
     * Designed for use by panic handlers that need to restore the TTY
     * from altscreen/raw mode without holding a Tty instance.
     *
     * A live fd-0 raw session seeds the shared snapshot first-writer-wins
     * (PosixBackend::enableRawMode(), sugar-core-107; the sc-40 leg of
     * WindowsBackend::enableRawMode()), so the first call here restores
     * that true pre-raw state and clears the slot rather than saving.
     * Only with no raw session in the process history does the classic
     * two-call shape apply: the first call saves the current state, the
     * second restores it and clears it.
     */
    public static function restoreLast(): void
    {
        $cls = self::concreteBackendClass();
        $cls::restoreLast();
    }

    public function __destruct()
    {
        $this->restore();
    }

    public static function onResize(\Closure $onResize): bool
    {
        $cls = self::concreteBackendClass();
        return $cls::onResize($onResize);
    }

    /**
     * @return int|false bitmask of dispatched signals (SIGNAL_INTERRUPT | SIGNAL_RESIZE)
     */
    public static function drainSignals(): int|false
    {
        $cls = self::concreteBackendClass();

        return $cls::drainSignals();
    }

    /**
     * Return the fully-qualified name of the concrete backend class for
     * the current process environment.
     *
     * Delegates to the same {@see decideBackendClass()} the instance path
     * uses — that is the whole point (finding sugar-core-056): the static
     * and instance APIs can no longer disagree about which backend owns
     * this process.
     */
    private static function concreteBackendClass(): string
    {
        return self::decideBackendClass(
            DIRECTORY_SEPARATOR === '\\',
            Tty\EnvDetect::isWsl(),
            Tty\EnvDetect::isMintty(),
            Tty\EnvDetect::isCygwin(),
            self::windowsConsoleAttached(...self::stdStreams()),
        );
    }

    /**
     * Whether one of $streams is a Windows console handle (conhost or ConPTY).
     * PHP's Windows stream_isatty() asks GetConsoleMode, so a mintty pipe
     * answers false here and a Windows Terminal / VS Code console answers true.
     *
     * Every std stream is asked, not stdin alone: `something | program` from
     * Git Bash has a pipe there and its console on stdout, and judged by stdin
     * it got the POSIX arm, which has no /dev/tty to read the keys from.
     */
    private static function windowsConsoleAttached(mixed ...$streams): bool
    {
        return \PHP_OS_FAMILY === 'Windows' && self::anyTerminal(...$streams);
    }

    private static function anyTerminal(mixed ...$streams): bool
    {
        foreach ($streams as $stream) {
            if (\is_resource($stream) && @\stream_isatty($stream)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<mixed> the std streams this SAPI defines */
    private static function stdStreams(): array
    {
        $streams = [];
        foreach (['STDIN', 'STDOUT', 'STDERR'] as $name) {
            if (\defined($name)) {
                $streams[] = \constant($name);
            }
        }

        return $streams;
    }
}
