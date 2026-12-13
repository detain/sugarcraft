<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Pty\Concerns\LibcAccess;
use SugarCraft\Pty\Contract\MasterPty;

/**
 * Forwards host-side `SIGWINCH` (terminal resize) and optionally
 * `SIGCHLD` (child termination) into PTY-aware callbacks.
 *
 * Requires `ext-pcntl`. When pcntl is missing, `attach*()` methods
 * return `false` cleanly so callers can fall back to polling.
 *
 * Mirrors charmbracelet/x/xpty's `SignalForwarder` Go type — the
 * resize handler mirrors `signal.Notify(c, syscall.SIGWINCH)` plus
 * a goroutine that calls `pty.SetSize(GetWinsize())`.
 *
 * ## Async vs sync dispatch
 *
 * By default `SignalForwarder` flips `pcntl_async_signals(true)` so
 * handlers fire as soon as PHP gets control between opcodes. Callers
 * already running their own event loop with `pcntl_signal_dispatch()`
 * polling can pass `async: false` to keep dispatch sync.
 *
 * ## Lifecycle in long-lived processes
 *
 * POSIX signal dispositions are process-global, so this facade is
 * deliberately static — an "instance" would only be a fiction over
 * shared kernel state. The cost is that installed handlers and the
 * async-dispatch memo survive for the whole process: PHP-FPM workers,
 * ReactPHP daemons, and test suites that span many logical sessions
 * would leak one session's handlers into the next. Call {@see reset()}
 * with no arguments at session teardown to detach every handler this
 * class installed and undo `pcntl_async_signals(true)` if this class
 * enabled it.
 *
 * ## Reset restores SIG_DFL, not your previous handler
 *
 * There is no previous-handler slot to rewind: `pcntl_signal()` keeps
 * the callback PHP-side and the C disposition is simply replaced on
 * install. Attaching over a handler the host already owns discards it
 * irrecoverably, and {@see reset()} restores `SIG_DFL` — never whatever
 * ran before this class attached. A host application that already owns
 * SIGWINCH/SIGCHLD should not attach this class — read the size and
 * call `resize()` itself.
 */
final class SignalForwarder
{
    use LibcAccess;

    /** True once THIS class called `pcntl_async_signals(true)`. */
    private static bool $asyncEnabled = false;

    /**
     * Signal numbers with a handler currently installed by this class,
     * keyed by signo. Lets a no-argument {@see reset()} detach exactly
     * what was attached without guessing at dispositions owned by
     * other code in the process.
     *
     * @var array<int, true>
     */
    private static array $attached = [];

    /**
     * Variant of {@see attachSigwinch()} that targets a raw file
     * descriptor instead of a `MasterPty`. Calls
     * `SizeIoctl::setSizeViaLibc()` directly so callers holding a
     * plain `/dev/tty` fd can forward resize events without a PTY.
     *
     * `$sizeProvider` returns `array{cols:int, rows:int}`. Any
     * exception it throws is swallowed (signal handlers must not
     * propagate exceptions across the runtime). The provider may be
     * consulted twice per delivered signal — once to size the ioctl
     * and once to check for a resize that raced it — so keep it cheap
     * and side-effect free.
     *
     * @param callable(): array{cols:int, rows:int} $sizeProvider
     * @param callable(int, int): void|null $onResize if provided,
     *               called once with the last successfully applied
     *               `(cols, rows)` after a stable resize
     * @return bool false means NOT attached — either the host lacks
     *              pcntl/`SIGWINCH` or `pcntl_signal()` refused the
     *              install; callers then fall back to size polling.
     *              true means the handler is live.
     * @see attachSigwinch() the MasterPty-object twin of this fd variant
     */
    public static function attachSigwinchToFd(int $fd, callable $sizeProvider, ?callable $onResize = null, bool $async = true): bool
    {
        if (!self::pcntlReady() || !\defined('SIGWINCH')) {
            return false;
        }

        $handler = static function (int $signo) use ($fd, $sizeProvider, $onResize): void {
            try {
                $size = $sizeProvider();
                for ($round = 1; ; ++$round) {
                    $cols = (int) $size['cols'];
                    $rows = (int) $size['rows'];
                    $ws = \SugarCraft\Pty\SizeIoctl::pack($rows, $cols);
                    if (\SugarCraft\Pty\SizeIoctl::setSizeViaLibc(self::libc(), $fd, $ws) !== 0) {
                        return;
                    }
                    if ($round >= 2) {
                        break;
                    }
                    // The ioctl above can race a fresh terminal resize:
                    // re-read the provider and, if it drifted, spend the
                    // one remaining round on the latest size. Bounded at
                    // two applies — the kernel coalesces further
                    // SIGWINCHes, so this is best-effort at-least-once.
                    $after = $sizeProvider();
                    if ((int) $after['cols'] === $cols && (int) $after['rows'] === $rows) {
                        break;
                    }
                    $size = $after;
                }
                if ($onResize !== null) {
                    $onResize($cols, $rows);
                }
            } catch (\Throwable) {
                // Signal handlers must not throw — best-effort only.
            }
        };

        if (!@\pcntl_signal(SIGWINCH, $handler)) {
            return false;
        }
        self::$attached[SIGWINCH] = true;
        self::ensureAsync($async);
        return true;
    }

    /**
     * Install a `SIGWINCH` handler that calls
     * `$sizeProvider()` and pipes the returned `[cols, rows]` into
     * `$pty->resize()`.
     *
     * `$sizeProvider` returns `array{cols:int, rows:int}` — typically
     * a thin wrapper over sugar-core's `Util\Tty` instance `size()`
     * method — `(new Tty(STDIN))->size()`; `size()` is NOT static. Any
     * exception it throws is swallowed (signal handlers must not
     * propagate exceptions across the runtime).
     *
     * @param callable(): array{cols:int, rows:int} $sizeProvider
     * @return bool false means NOT attached — either the host lacks
     *              pcntl/`SIGWINCH` or `pcntl_signal()` refused the
     *              install; callers then fall back to size polling.
     *              true means the handler is live.
     * @see creack/pty.InheritSize()
     * @see attachSigwinchToFd() the raw-fd twin for callers without a MasterPty
     */
    public static function attachSigwinch(MasterPty $master, callable $sizeProvider, bool $async = true): bool
    {
        if (!self::pcntlReady() || !\defined('SIGWINCH')) {
            return false;
        }

        $handler = static function (int $signo) use ($master, $sizeProvider): void {
            if ($master->isClosed()) {
                return;
            }
            try {
                $size = $sizeProvider();
                $master->resize((int) $size['cols'], (int) $size['rows']);
            } catch (\Throwable) {
                // Signal handlers must not throw — best-effort only.
            }
        };

        if (!@\pcntl_signal(SIGWINCH, $handler)) {
            return false;
        }
        self::$attached[SIGWINCH] = true;
        self::ensureAsync($async);
        return true;
    }

    /**
     * Install a `SIGCHLD` handler that calls `$reaper()` whenever
     * any child terminates. The reaper typically iterates known
     * {@see \SugarCraft\Pty\Contract\Child} instances and probes `proc_get_status()` on each.
     *
     * It replaces the loop's SIGCHLD handler, so a pending
     * {@see \SugarCraft\Pty\Posix\PosixChild::onExit()} listener would stop
     * hearing exits; attaching hands each such wait to its fallback poll.
     *
     * @param callable(): void $reaper
     * @return bool false means NOT attached — either the host lacks
     *              pcntl/`SIGCHLD` or `pcntl_signal()` refused the
     *              install; true means the handler is live.
     */
    public static function attachSigchld(callable $reaper, bool $async = true): bool
    {
        if (!self::pcntlReady() || !\defined('SIGCHLD')) {
            return false;
        }

        $handler = static function (int $signo) use ($reaper): void {
            try {
                $reaper();
            } catch (\Throwable) {
                // Signal handlers must not throw.
            }
        };

        if (!@\pcntl_signal(SIGCHLD, $handler)) {
            return false;
        }
        // This handler replaced any armed onExit() listener's: hand those
        // waits to their fallback poll so they still settle.
        Posix\SigchldOwner::checkDisplaced();
        self::$attached[SIGCHLD] = true;
        self::ensureAsync($async);
        return true;
    }

    /**
     * The terminal roster a host typically forwards to its child: INT,
     * TERM, HUP, TSTP, QUIT — mirroring xpty's
     * `signal.Notify(SIGINT, SIGTERM, SIGHUP, SIGTSTP, SIGQUIT)`.
     *
     * Computed, never a class constant: Windows PHP does not define
     * several of these, and a constant array referencing them would be
     * a compile-time fatal there. Only the signals this host actually
     * defines are listed — a narrow roster is still the honest answer.
     *
     * @return list<int>
     */
    public static function forwardableSignals(): array
    {
        $signals = [];
        foreach (['SIGINT', 'SIGTERM', 'SIGHUP', 'SIGTSTP', 'SIGQUIT'] as $name) {
            if (\defined($name)) {
                $signals[] = (int) \constant($name);
            }
        }

        return $signals;
    }

    /**
     * Forward host terminal signals into a child-facing callback —
     * xpty's other half: after signal.Notify comes cmd.Process.Signal.
     *
     * $deliver receives the signo and should call $child->kill($signo):
     * Contract\Child::kill takes any signo, and a child already reaped
     * answers its post-reap guard, so a late forward is a no-op rather
     * than a pid-reuse hazard. ROSTER-GATED: a request naming anything
     * outside forwardableSignals() (SIGWINCH and SIGCHLD belong to the
     * resize/reaper attaches above) refuses the WHOLE call with zero
     * installs — half a forwarding set is worse than none, because the
     * caller would believe every named signal rides. A refused install
     * midway rolls back everything this call armed (rollback-or-none).
     * The handler swallows $deliver throwables like every other attach
     * here, and reset() detaches the roster exactly like the rest.
     *
     * The roster is opt-in per subset: SIGHUP deserves a thought before
     * forwarding (the kernel already sends it to the foreground on
     * master hangup, and forwarding a host HUP can reach children in
     * other sessions), and TSTP stops children while the pump keeps
     * running — both are caller-visible decisions, which is why this
     * method takes a list instead of fixing one.
     *
     * @param callable(int): void $deliver
     * @param list<int>|null $signals roster subset; null = full roster
     * @return bool false means NOT attached: no pcntl, an empty roster
     *              on this host, an out-of-roster signal refused, or a
     *              refused install rolled back.
     */
    public static function forwardSignalsTo(callable $deliver, ?array $signals = null, bool $async = true): bool
    {
        if (!self::pcntlReady()) {
            return false;
        }

        $roster = self::forwardableSignals();
        $signals ??= $roster;
        if ($signals === []) {
            return false; // Host defines none of the roster.
        }

        foreach ($signals as $signo) {
            if (!\in_array($signo, $roster, true)) {
                return false; // Refuse the whole call, zero installs.
            }
        }

        $handler = static function (int $signo) use ($deliver): void {
            try {
                $deliver($signo);
            } catch (\Throwable) {
                // Signal handlers must not throw — best-effort only.
            }
        };

        $installed = [];
        foreach ($signals as $signo) {
            if (!@\pcntl_signal($signo, $handler)) {
                foreach ($installed as $done) {
                    self::reset($done);
                }

                return false;
            }
            $installed[] = $signo;
            self::$attached[$signo] = true;
        }

        self::ensureAsync($async);

        return true;
    }

    /**
     * Pump pending signals through to their handlers when async mode
     * is off. No-op if pcntl is missing.
     */
    public static function dispatch(): void
    {
        if (\function_exists('pcntl_signal_dispatch')) {
            @\pcntl_signal_dispatch();
        }
    }

    /**
     * Restore the default disposition for one or more signals — or,
     * called with NO arguments, perform a full lifecycle reset: detach
     * every handler this class installed and clear all static state.
     *
     * The full reset also flips `pcntl_async_signals(false)`, but only
     * when this class was the one to enable async dispatch — turning
     * it off unconditionally could break handlers installed by other
     * libraries in the same process. Targeted resets never touch the
     * async flag: other handlers may still rely on it.
     *
     * Long-lived processes (PHP-FPM workers, ReactPHP daemons, test
     * suites) should call `reset()` between logical sessions so one
     * session's handlers and async mode don't leak into the next.
     */
    public static function reset(int ...$signals): void
    {
        if (!self::pcntlReady()) {
            return;
        }

        if ($signals === []) {
            $signals = \array_keys(self::$attached);
            if (self::$asyncEnabled && \function_exists('pcntl_async_signals')) {
                \pcntl_async_signals(false);
            }
            self::$asyncEnabled = false;
        }

        foreach ($signals as $signo) {
            // Detach exactly what was attached: a signal absent from the
            // ledger belongs to the host, and SIG_DFL'ing it would
            // silently uninstall a handler this class never installed
            // (pcntl stores no previous handler to give back).
            if (!isset(self::$attached[$signo])) {
                continue;
            }
            @\pcntl_signal($signo, \SIG_DFL);
            unset(self::$attached[$signo]);
        }
    }

    /**
     * Signal numbers with a handler currently installed by this class.
     * Diagnostic companion to {@see reset()}.
     *
     * @return list<int>
     */
    public static function attachedSignals(): array
    {
        return \array_keys(self::$attached);
    }

    /**
     * True while this class has `pcntl_async_signals(true)` in effect.
     */
    public static function asyncEnabled(): bool
    {
        return self::$asyncEnabled;
    }

    /**
     * `true` if the host has `ext-pcntl` and the signal-handling
     * primitives needed to install handlers.
     */
    public static function pcntlReady(): bool
    {
        return \function_exists('pcntl_signal')
            && \function_exists('pcntl_signal_dispatch');
    }

    private static function ensureAsync(bool $async): void
    {
        if (!$async || self::$asyncEnabled) {
            return;
        }
        if (\function_exists('pcntl_async_signals')) {
            \pcntl_async_signals(true);
            self::$asyncEnabled = true;
        }
    }

    private function __construct() {}
}
