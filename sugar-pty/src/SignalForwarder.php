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
 * Design antecedent: the resize recipe creack/pty documents — a
 * `signal.Notify(ch, syscall.SIGWINCH)` listener whose loop applies the
 * host size to the master with `Setsize()`. charmbracelet/x/xpty has no
 * `SignalForwarder` type; the name is this lib's own.
 *
 * ## Async vs sync dispatch
 *
 * By default `SignalForwarder` flips `pcntl_async_signals(true)` so
 * handlers fire as soon as PHP gets control between opcodes. Callers
 * already running their own event loop with `pcntl_signal_dispatch()`
 * polling can pass `async: false` to keep dispatch sync.
 *
 * ## Resize work runs off the signal path
 *
 * The `SIGWINCH` handlers installed here do exactly one thing: raise a
 * dirty flag. The resize itself — consult `$sizeProvider`, apply
 * `TIOCSWINSZ`, report the pair to `$onResize` — is performed by
 * {@see drainResizes()}, which {@see dispatch()} runs after it has
 * pumped the handlers and which every pump-family loop calls at the
 * head of its tick.
 *
 * That is not ceremony, it is the storm defence. On arm64 Darwin the
 * fixed-arg `ioctl` cdef in {@see \SugarCraft\Pty\SizeIoctl::setSizeViaLibc()}
 * always fails and falls through to a `stty(1)` `proc_open` — so a
 * handler that resized inline turned a window drag (dozens of
 * `SIGWINCH`es per second) into a process-spawn storm on the
 * signal-delivery stack, with a `catch (\Throwable)` over the evidence.
 * Deferred, N signals collapse into the one flag and the next drain
 * performs AT MOST ONE resize work unit for all of them; it also reads
 * the size only once the storm has settled, which is what the old
 * bounded two-round apply loop was reaching for and could not deliver.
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
     * The resize work unit the live `SIGWINCH` handler queues, captured
     * at attach time. `SIGWINCH` owns one process-wide disposition, so
     * there is one job slot: a later attach replaces the handler and
     * this closure together. Null means no handler is installed.
     */
    private static ?\Closure $winchWork = null;

    /** Raised by the `SIGWINCH` handler; cleared by {@see drainResizes()}. */
    private static bool $winchDirty = false;

    /** True while a drain runs, so a nested drain cannot double-apply. */
    private static bool $draining = false;

    /**
     * Cumulative count of resize work units run since the last full
     * {@see reset()} — the counted seam the storm pins read. The handler
     * never moves it; only {@see drainResizes()} does.
     */
    private static int $resizeWorkUnits = 0;

    /**
     * Named resize failures, keyed by the leg that failed
     * (`sizeProvider`, `apply`, `onResize`). The first occurrence of a
     * leg warns once; later occurrences only raise `count`, so a storm
     * cannot shout. This is what replaced the silent catch-all.
     *
     * @var array<string, array{count: int, message: string}>
     */
    private static array $resizeFailures = [];

    /**
     * Variant of {@see attachSigwinch()} that targets a raw file
     * descriptor instead of a `MasterPty`. Calls
     * `SizeIoctl::setSizeViaLibc()` directly so callers holding a
     * plain `/dev/tty` fd can forward resize events without a PTY.
     *
     * `$sizeProvider` returns `array{cols:int, rows:int}`. The handler
     * installed here never calls it: the signal only flags a resize
     * pending, and the next {@see drainResizes()} consults the provider
     * exactly ONCE, applies `TIOCSWINSZ` once and reports the pair. Keep
     * the provider cheap and side-effect free — it runs on the pump tick.
     *
     * A failure in any leg no longer disappears. It is recorded under
     * its leg name in {@see resizeFailures()} (counted, warned once) and
     * the drain moves on; `$onResize` is skipped whenever the apply
     * itself failed, so a caller never hears about a size the kernel
     * refused.
     *
     * @param callable(): array{cols:int, rows:int} $sizeProvider
     * @param callable(int, int): void|null $onResize if provided,
     *               called once by the drain that performed the resize,
     *               with the `(cols, rows)` that was applied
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

        // The work unit. It runs inside drainResizes() and nowhere else:
        // this closure is the ONLY thing in the class that reaches
        // SizeIoctl — and so the only thing that can spawn stty(1) on
        // the Darwin fallback path.
        self::$winchWork = static function () use ($fd, $sizeProvider, $onResize): void {
            try {
                $size = $sizeProvider();
            } catch (\Throwable $e) {
                self::recordResizeFailure('sizeProvider', $e->getMessage());

                return;
            }

            $cols = (int) $size['cols'];
            $rows = (int) $size['rows'];

            try {
                $rc = SizeIoctl::setSizeViaLibc(self::libc(), $fd, SizeIoctl::pack($rows, $cols));
            } catch (\Throwable $e) {
                self::recordResizeFailure('apply', $e->getMessage());

                return;
            }

            if ($rc !== 0) {
                // Used to be a bare `return` in the dark: a doomed ioctl
                // is precisely the evidence a resize bug hunt needs.
                self::recordResizeFailure('apply', "ioctl(TIOCSWINSZ) on fd {$fd} returned rc={$rc}");

                return;
            }

            if ($onResize !== null) {
                try {
                    $onResize($cols, $rows);
                } catch (\Throwable $e) {
                    self::recordResizeFailure('onResize', $e->getMessage());
                }
            }
        };

        $handler = static function (int $signo): void {
            // Async-signal context: raise the flag and get out. No size
            // lookup, no ioctl, no callback, no child process.
            self::$winchDirty = true;
        };

        if (!@\pcntl_signal(SIGWINCH, $handler)) {
            self::$winchWork = null;

            return false;
        }
        self::$attached[SIGWINCH] = true;
        self::ensureAsync($async);
        return true;
    }

    /**
     * Install a `SIGWINCH` handler that flags a pending resize — the
     * `$sizeProvider()` call and the `$master->resize()` it feeds run on the
     * next {@see drainResizes()} (or {@see dispatch()}), never on the signal stack.
     *
     * `$sizeProvider` returns `array{cols:int, rows:int}` — typically
     * a thin wrapper over sugar-core's `Util\Tty` instance `size()`
     * method — `(new Tty(STDIN))->size()`; `size()` is NOT static.
     *
     * The handler only flags the resize; the provider is consulted and
     * `$master->resize()` is called by the next {@see drainResizes()},
     * once per storm rather than once per signal. A provider that throws
     * therefore never reaches the master: the failure is recorded under
     * `sizeProvider` in {@see resizeFailures()} and the drain returns.
     * The same drain skips a master that closed between the signal and
     * the work — the provider is not consulted for a dead descriptor.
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

        self::$winchWork = static function () use ($master, $sizeProvider): void {
            // Checked here, at work time, not in the handler: the master
            // can close between the signal and the drain.
            if ($master->isClosed()) {
                return;
            }

            try {
                $size = $sizeProvider();
            } catch (\Throwable $e) {
                self::recordResizeFailure('sizeProvider', $e->getMessage());

                return;
            }

            try {
                $master->resize((int) $size['cols'], (int) $size['rows']);
            } catch (\Throwable $e) {
                self::recordResizeFailure('apply', $e->getMessage());
            }
        };

        $handler = static function (int $signo): void {
            self::$winchDirty = true;
        };

        if (!@\pcntl_signal(SIGWINCH, $handler)) {
            self::$winchWork = null;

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
     * TERM, HUP, TSTP, QUIT. The set is this lib's own pick of the signals
     * a terminal session cares about — the recorded upstream `signal.Notify`
     * example arms SIGWINCH alone, so no upstream roster of exactly these
     * five is claimed here.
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
     * Forward host terminal signals into a child-facing callback — the
     * other half of the Go pattern: after `signal.Notify` comes the
     * os/exec-side `Process.Signal` call.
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
     * is off, then perform whatever resize work those handlers queued.
     * No-op if pcntl is missing.
     *
     * A host running `pcntl_async_signals(true)` does not need this call
     * for the flag to be raised — it needs it (or a plain
     * {@see drainResizes()}, which the pump-family loops run every tick)
     * for the resize to actually be APPLIED.
     */
    public static function dispatch(): void
    {
        if (\function_exists('pcntl_signal_dispatch')) {
            @\pcntl_signal_dispatch();
        }

        self::drainResizes();
    }

    /**
     * Run the resize work the `SIGWINCH` handler has queued — at most
     * ONE work unit per call, however many signals arrived since the
     * last one. Returns the number of work units run (0 or 1).
     *
     * The flag is cleared BEFORE the work starts, so a `SIGWINCH` that
     * lands mid-apply re-raises it and is picked up by the next drain
     * instead of being swallowed behind a spawn.
     */
    public static function drainResizes(): int
    {
        if (!self::$winchDirty || self::$winchWork === null || self::$draining) {
            return 0;
        }

        self::$winchDirty = false;
        self::$draining = true;
        ++self::$resizeWorkUnits;

        try {
            (self::$winchWork)();
        } catch (\Throwable $e) {
            // Last line of defence, and it is not the old silent one: a
            // work unit that throws outside its own legs is named and
            // counted, and the loop that drained it survives. A resize
            // must never take a pump down.
            self::recordResizeFailure('drain', $e->getMessage());
        } finally {
            self::$draining = false;
        }

        return 1;
    }

    /** True when a `SIGWINCH` arrived whose resize work has not run. */
    public static function resizePending(): bool
    {
        return self::$winchDirty;
    }

    /**
     * Resize work units run since the last full {@see reset()}. The
     * handler never moves this counter — only {@see drainResizes()} can,
     * which is what makes it the seam a storm pin counts through.
     */
    public static function resizeWorkUnits(): int
    {
        return self::$resizeWorkUnits;
    }

    /**
     * Named resize failures, keyed by leg (`sizeProvider`, `apply`,
     * `onResize`, `drain`), each holding the first message seen for that
     * leg and how often it failed.
     *
     * @return array<string, array{count: int, message: string}>
     */
    public static function resizeFailures(): array
    {
        return self::$resizeFailures;
    }

    /**
     * Record a failed resize leg: warn once per leg name, count every
     * occurrence. Called from the drain, never from a signal handler.
     */
    private static function recordResizeFailure(string $leg, string $message): void
    {
        if (isset(self::$resizeFailures[$leg])) {
            ++self::$resizeFailures[$leg]['count'];

            return;
        }

        self::$resizeFailures[$leg] = ['count' => 1, 'message' => $message];
        @\trigger_error(
            "sugar-pty: SIGWINCH resize failed in '{$leg}': {$message}",
            \E_USER_WARNING,
        );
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
     *
     * Detaching `SIGCHLD` ends with a
     * {@see \SugarCraft\Pty\Posix\SigchldOwner::checkDisplaced()} nudge: an
     * armed `onExit()` owner whose handler the SIG_DFL restore displaced
     * learns of it on the spot, so the invariant between this class's
     * `$attached` ledger and the owner ledger is carried by the code, not
     * by convention.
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
            self::$winchWork = null;
            self::$winchDirty = false;
            self::$resizeWorkUnits = 0;
            self::$resizeFailures = [];
        }

        $detachedSigchld = false;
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
            if (\defined('SIGCHLD') && $signo === SIGCHLD) {
                $detachedSigchld = true;
            }
            if (\defined('SIGWINCH') && $signo === SIGWINCH) {
                // The handler is gone, so nothing can raise the flag
                // again: drop the queued job with it, or a later drain
                // would resize against a disposition nobody owns.
                self::$winchWork = null;
                self::$winchDirty = false;
            }
        }

        if ($detachedSigchld) {
            // The SIG_DFL restore replaced whatever disposition owned
            // SIGCHLD: run the owner ledger's handovers now, so a
            // displaced onExit() listener starts its fallback poll on the
            // strength of this call, not at its next slow re-check.
            Posix\SigchldOwner::checkDisplaced();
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
