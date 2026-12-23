<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Posix;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Pty\Contract\ExitWatchable;
use SugarCraft\Pty\Lang;

/**
 * Package-private trait shared by {@see \SugarCraft\Pty\Posix\PosixChild} and any other
 * sugar-pty handle that owns a `proc_open()` resource and needs to expose the
 * canonical waitpid-style lifecycle (`exited()`, `wait()`, `exitCode()`,
 * `pid()`). Its {@see self::onExit()} is the canonical implementation of
 * {@see \SugarCraft\Pty\Contract\ExitWatchable}; a using class that offers
 * the loop-waitable exit declares that contract.
 *
 * The lifecycle leg mirrors portable-pty's `Child` trait (`wait()`,
 * `try_kill()`); the capture order below is original work over PHP's
 * status shape — `running=false` triggers `exitcode` capture before
 * `proc_close()`. PHP's `proc_close()`
 * returns the wait-status; `-1` means the child was already reaped, which is
 * harmless and intentionally ignored here.
 *
 * Intended only for sugar-pty internal use; PHP has no real access control on
 * traits, so this is a doc-comment convention.
 *
 * @internal
 *
 * @see \SugarCraft\Pty\Posix\PosixChild
 * @see \SugarCraft\Pty\Posix\PosixProcess
 */
trait ChildPollTrait
{
    use \SugarCraft\Pty\Concerns\LibcAccess;

    /** @var resource|null */
    private $process;

    private ?int $exitCode = null;

    private const WNOHANG = 1;

    /**
     * Probe cadence of {@see onExit()}'s fallback poll, used only where
     * SIGCHLD cannot be delivered: close to the sync {@see wait()} loop's
     * 10 ms sleep, at effectively zero CPU. The value is pinned to
     * {@see \SugarCraft\Pty\Contract\ExitWatchable::DEFAULT_FALLBACK_POLL_SECONDS}
     * so the contract default and this implementation default cannot drift.
     */
    private const EXIT_FALLBACK_POLL_SECONDS = ExitWatchable::DEFAULT_FALLBACK_POLL_SECONDS;

    /**
     * Cadence of {@see onExit()}'s SIGCHLD disposition re-check on the signal
     * path. It reads the disposition only, never the child, and catches a
     * handler installed with a bare `pcntl_signal()` that nothing else would
     * see: without it the displaced listener never fires and its loop never
     * returns.
     */
    private const SIGCHLD_RECHECK_SECONDS = 1.0;

    /**
     * Try to reap an exited child via waitpid() FFI (non-blocking).
     *
     * Returns the exit code if the child has exited, null if still
     * running or FFI is unavailable (falls back to proc_get_status).
     *
     * WNOHANG is used so this never blocks — returns null immediately
     * if the child has not yet exited. Exit code: normally-exited =>
     * (status >> 8) & 0xFF; signal-terminated => 128 + (status & 0x7F).
     *
     * @internal
     *
     * @param int $pid the child process ID to wait on
     * @return int|null the exit code if the child has exited, null if still
     *                  running or FFI is unavailable
     */
    private function tryWaitpid(int $pid): ?int
    {
        static $libc = null;
        if ($libc === null) {
            try {
                $libc = self::libc();
            } catch (\Throwable) {
                return null;
            }
        }

        try {
            // Allocate int[1] array, pass addr of first element as int*.
            $statusArray = $libc->new('int[1]');
            $result = $libc->waitpid($pid, \FFI::addr($statusArray[0]), self::WNOHANG);
        } catch (\Throwable) {
            return null;
        }

        // result > 0 means the child has exited (returns the pid)
        // result === 0 means WNOHANG and child hasn't exited yet
        // result < 0 means error
        if ($result <= 0) {
            return null;
        }

        // $statusArray[0] is the int that waitpid wrote to. The raw
        // encoding is NOT the plain exit code: a normal exit rides the
        // HIGH byte (status == exit_code << 8), and a signal death puts
        // the signal number in the LOW byte (status & 0x7F) with the
        // high byte zero.
        // Convention: exit code for signal death is 128 + signal_number.
        $statusVal = (int)$statusArray[0];
        $signal = $statusVal & 0x7F;
        if ($signal !== 0) {
            // Signal-terminated: 128 + signal number.
            return 128 + $signal;
        }
        return ($statusVal >> 8) & 0xFF;
    }

    /**
     * The exit code a finished proc_get_status() reports, in tryWaitpid()'s
     * convention: the plain code for a normal exit, 128 + signal for a
     * signal death. proc_get_status() reports exitcode -1 for a signal death
     * (only `signaled`/`termsig` carry it), so a child that died between a
     * tryWaitpid() that still saw it running and this poll, which then
     * consumed the status, used to be left with no code at all. Null when
     * the status was already reaped by another waitpid.
     *
     * @param array<string, mixed> $status
     */
    private static function statusExitCode(array $status): ?int
    {
        $code = (int) ($status['exitcode'] ?? -1);
        if ($code >= 0) {
            return $code;
        }
        if (($status['signaled'] ?? false) === true && (int) ($status['termsig'] ?? 0) > 0) {
            return 128 + (int) $status['termsig'];
        }
        return null;
    }

    /**
     * Sharp edge: a child reaped by a prior `waitpid` call may report
     * `exited() === true` while `exitCode() === null` (proc_get_status
     * sets exitcode to -1 for reaped children). Callers that need a
     * guaranteed numeric exit code should prefer `wait()`.
     */
    public function exited(): bool
    {
        if ($this->exitCode !== null) {
            return true;
        }
        if (!\is_resource($this->process)) {
            return true;
        }

        // Fast path: use waitpid FFI for sub-millisecond detection.
        $exitCode = $this->tryWaitpid($this->pid);
        if ($exitCode !== null) {
            $this->exitCode = $exitCode;
            return true;
        }

        // Fallback: proc_get_status poll.
        $status = \proc_get_status($this->process);
        if ($status['running'] === false) {
            $this->exitCode ??= self::statusExitCode($status);
            return true;
        }
        return false;
    }

    /**
     * @see portable-pty.Child.wait()
     *
     * CONTRACT: waitpid semantics — the poll loop below carries
     * no internal deadline; callers MUST bound. It exits only when the
     * child is reaped, so a child that never exits pins the caller
     * forever, exactly like an unbounded pump loop. The bounded
     * composition is the non-blocking {@see exited()} probe plus a
     * caller-side kill; tests additionally sit behind the
     * `sugar-pty/tests/Support/HangWatchdog` process backstop.
     */
    public function wait(): int
    {
        if ($this->exitCode !== null) {
            return $this->exitCode;
        }
        if (!\is_resource($this->process)) {
            // Closed with no code captured (the status died in another
            // waitpid): the same -1 "gone, code unknown" the end of wait()
            // reports, not a fabricated clean exit.
            return $this->exitCode ?? -1;
        }

        // Fast path: use waitpid FFI for sub-millisecond detection.
        $exitCode = $this->tryWaitpid($this->pid);
        if ($exitCode !== null) {
            $this->exitCode = $exitCode;
            \proc_close($this->process);
            $this->process = null;
            return $this->exitCode;
        }

        while (true) {
            // Try waitpid first on each iteration.
            $exitCode = $this->tryWaitpid($this->pid);
            if ($exitCode !== null) {
                $this->exitCode = $exitCode;
                break;
            }
            $status = \proc_get_status($this->process);
            if ($status['running'] === false) {
                $this->exitCode ??= self::statusExitCode($status);
                break;
            }
            // Tight polling: 10 ms sleep between proc_get_status checks.
            // This is intentional — waitpid FFI may be unavailable (ext-ffi
            // disabled) or may return null on the first call before the
            // child has exited. The fallback poll loop needs a small sleep
            // to avoid spinning the CPU at 100% while still detecting exit
            // within ~10 ms. This matches the granularity shells use for
            // $SECONDS-level polling.
            \usleep(10_000);
        }

        \proc_close($this->process);
        $this->process = null;
        // Darwin SIGINT-via-PTY can reap the zombie before tryWaitpid runs;
        // proc_get_status then reports running=false with exitcode=-1 and
        // $this->exitCode stays null. Match PHP's convention: -1 means
        // "process is gone but the exit code could not be captured".
        return $this->exitCode ?? -1;
    }

    /**
     * Run $fn once, with the exit status, when this child exits.
     *
     * DRIVEN BY SIGCHLD where the runtime delivers it: the listener rides the
     * loop's own signal API ({@see LoopInterface::addSignal()}), so the loop
     * multiplexes it with every other SIGCHLD listener instead of this class
     * claiming the process-global disposition for itself. A delivered SIGCHLD
     * only queues a probe on the next loop tick; the probe asks this child
     * alone ({@see exited()}, a `waitpid(pid, WNOHANG)`), so a SIGCHLD from any
     * other child costs one probe and never reaps someone else's status.
     *
     * NO PERIODIC TIMER ON THE SIGNAL PATH. The child is not polled: the loop
     * sleeps until a SIGCHLD arrives. One probe runs on the next tick after the
     * listener is armed, because a SIGCHLD delivered before that was not heard.
     * The only timer is a one-shot, re-armed once a second, that reads the
     * SIGCHLD disposition and never the child (see below); with
     * $fallbackPoll false not even that one is armed.
     *
     * THE FALLBACK. A periodic {@see exited()} probe every $fallbackPollSec
     * takes over only where SIGCHLD cannot be delivered: no ext-pcntl (no
     * `SIGCHLD` constant), a loop whose `addSignal()` throws
     * \BadMethodCallException (StreamSelectLoop without pcntl), a second loop
     * while another loop carries onExit() listeners or owns the SIGCHLD
     * multiplexer (SIGCHLD has one process-global disposition, so only one
     * loop can hold it), or a SIGCHLD disposition no loop owns. That last case
     * is a handler installed
     * with `pcntl_signal()` directly, such as
     * {@see \SugarCraft\Pty\SignalForwarder::attachSigchld()}, or SIG_IGN:
     * arming the loop's listener would replace that handler, and the loop puts
     * SIG_DFL back, not the old handler, when its last listener goes.
     *
     * A handler installed AFTER this call replaces the loop's and silences the
     * listener. Each check compares the SIGCHLD disposition with the one this
     * listener armed under and, on a change, starts the fallback poll for it,
     * so $fn still runs. The check runs at once where this library's own hand
     * changes the disposition ({@see \SugarCraft\Pty\SignalForwarder::attachSigchld()},
     * {@see \SugarCraft\Pty\SignalForwarder::reset()} and every later
     * onExit() or waitAsync() call), and on the once-a-second
     * disposition re-check otherwise, so a handler installed with a bare
     * `pcntl_signal()` delays the exit report by up to about a second. Install
     * such a handler before calling onExit() to avoid that delay: this call
     * sees it and polls from the start. A displaced listener is left in place
     * rather than removed early, and when it goes the replacing handler is put
     * back, since the loop resets SIGCHLD to SIG_DFL on its last removal.
     *
     * EXACTLY ONCE. $fn never runs synchronously inside this call, even for a
     * child that has already exited: it runs on a loop tick or timer, with
     * {@see wait()} semantics (128 + signo for a signal death read through
     * the FFI probe; -1 when the code could not be captured). The listener or
     * timer is removed before $fn runs, so an exception $fn throws escapes
     * that tick of `$loop->run()` without a second call.
     *
     * The armed listener or timer keeps $loop running until $fn has run or the
     * returned closure is called, the same as a pending timer would.
     *
     * The antecedent is the blocking `wait()` of portable-pty's `Child`
     * trait; the callback shape is original work — the loop holds a
     * callback where Go parks a goroutine.
     *
     * @param callable(int):void $fn
     * @param float              $fallbackPollSec probe cadence in seconds, used
     *                                            only where SIGCHLD cannot be
     *                                            delivered
     * @param bool               $fallbackPoll    false arms no periodic probe:
     *                                            where SIGCHLD cannot be
     *                                            delivered, or once another
     *                                            handler displaces the listener,
     *                                            this child's exit goes unwatched
     *                                            and $fn does not run, so a
     *                                            caller with another exit
     *                                            signal (a PTY master's EOF)
     *                                            never polls; the once-a-second
     *                                            disposition re-check is not
     *                                            armed either, so no timer of
     *                                            any kind repeats
     * @return \Closure():void detaches $fn if it has not run yet (removes the
     *                         listener or timer); a no-op once $fn has run
     * @throws \InvalidArgumentException if $fallbackPollSec is not a finite
     *                                   number of seconds > 0
     */
    public function onExit(
        LoopInterface $loop,
        callable $fn,
        float $fallbackPollSec = self::EXIT_FALLBACK_POLL_SECONDS,
        bool $fallbackPoll = true,
    ): \Closure {
        if (!\is_finite($fallbackPollSec) || $fallbackPollSec <= 0.0) {
            throw new \InvalidArgumentException(Lang::t('child.on_exit_poll_invalid', [
                'seconds' => $fallbackPollSec,
            ]));
        }

        $settled = false;
        $probeQueued = false;
        /** @var int|null $signal */
        $signal = null;
        /** @var \Closure|null $listener */
        $listener = null;
        /** @var TimerInterface|null $timer */
        $timer = null;
        /** @var int|null $watchId this listener's SigchldOwner handover entry */
        $watchId = null;
        /** The SIGCHLD disposition right after the listener was armed. */
        $armedDisposition = null;
        /** @var TimerInterface|null $recheck the pending disposition re-check */
        $recheck = null;

        $disarm = static function () use (&$signal, &$listener, &$timer, &$watchId, &$armedDisposition, &$recheck, $loop): void {
            if ($watchId !== null) {
                SigchldOwner::unwatch($watchId);
                $watchId = null;
            }
            if ($recheck !== null) {
                $loop->cancelTimer($recheck);
                $recheck = null;
            }
            if ($listener !== null) {
                $current = self::sigchldDisposition();
                $loop->removeSignal($signal, $listener);
                $listener = null;
                SigchldOwner::release($loop);
                // The loop's last removal resets SIGCHLD to SIG_DFL, unaware
                // of a handler installed over its own: put that one back.
                if ($current !== null && $current !== $armedDisposition) {
                    \pcntl_signal($signal, $current);
                }
            }
            if ($timer !== null) {
                $loop->cancelTimer($timer);
                $timer = null;
            }
        };

        // The listener holds this handle, not $this: a pending onExit() must
        // not keep a kill-on-drop handle from being dropped.
        $handle = $this->exitWatchHandle();
        $probe = static function () use (&$settled, &$probeQueued, $disarm, $fn, $handle): void {
            $probeQueued = false;
            if ($settled || !$handle->exited()) {
                return;
            }
            $settled = true;
            $disarm();
            // exited() === true guarantees wait() returns without blocking:
            // the exit status is already captured (or the process handle is
            // gone), so this is reaping + cache-read only.
            $fn($handle->wait());
        };

        // A burst of SIGCHLDs collapses into one queued probe. The listener
        // only queues: with pcntl async signals it runs between two opcodes of
        // whatever code was executing, so $fn must not run from it.
        $queueProbe = static function () use (&$probeQueued, $loop, $probe): void {
            if ($probeQueued) {
                return;
            }
            $probeQueued = true;
            $loop->futureTick($probe);
        };

        $detach = static function () use (&$settled, $disarm): void {
            $settled = true;
            $disarm();
        };

        // A handler installed since earlier listeners were armed is seen here,
        // so they hand over to the poll before this call reads the disposition.
        SigchldOwner::checkDisplaced();

        if ($this->exited()) {
            $queueProbe();

            return $detach;
        }

        // Runs from SigchldOwner::checkDisplaced() and from the disposition
        // re-check below: it reads the disposition, never the child.
        $handover = static function () use (&$timer, &$watchId, &$armedDisposition, &$recheck, $loop, $probe, $fallbackPollSec, $fallbackPoll): void {
            if ($timer !== null || $watchId === null || self::sigchldDisposition() === $armedDisposition) {
                return;
            }
            // Another handler took SIGCHLD: the listener is deaf now.
            SigchldOwner::unwatch($watchId);
            $watchId = null;
            if ($recheck !== null) {
                $loop->cancelTimer($recheck);
                $recheck = null;
            }
            if ($fallbackPoll) {
                $timer = $loop->addPeriodicTimer($fallbackPollSec, $probe);
            }
        };

        // A bare pcntl_signal() passes none of the points checkDisplaced()
        // runs at, so a one-shot re-check, re-armed while the listener still
        // watches, is the only thing that sees it.
        $armRecheck = static function () use (&$armRecheck, &$recheck, &$watchId, $loop, $handover): void {
            $recheck = $loop->addTimer(self::SIGCHLD_RECHECK_SECONDS, static function () use (&$armRecheck, &$recheck, &$watchId, $handover): void {
                $recheck = null;
                $handover();
                if ($watchId !== null) {
                    $armRecheck();
                }
            });
        };

        $sigchld = self::deliverableSigchld($loop);
        if ($sigchld !== null) {
            // The listener also keeps $handover alive: SigchldOwner holds it
            // weakly, so a loop dropped with this listener armed is not pinned.
            $handler = static function () use ($queueProbe, $handover): void {
                $queueProbe();
            };
            try {
                $loop->addSignal($sigchld, $handler);
                $signal = $sigchld;
                $listener = $handler;
                SigchldOwner::claim($loop);
            } catch (\BadMethodCallException) {
                // The loop cannot deliver signals: fall through to the poll.
            }
        }

        if ($listener !== null) {
            $armedDisposition = self::sigchldDisposition();
            // With the fallback off a handover has no poll to start, so the
            // re-check would be a 1 Hz timer that can change nothing.
            if ($armedDisposition !== null && $fallbackPoll) {
                $watchId = SigchldOwner::watch($handover);
                $armRecheck();
            }
            $queueProbe();

            return $detach;
        }

        if ($fallbackPoll) {
            $timer = $loop->addPeriodicTimer($fallbackPollSec, $probe);
        }

        return $detach;
    }

    /**
     * The handle a pending {@see onExit()} listener holds. A using class whose
     * destructor carries a duty returns a handle on the same child without it.
     *
     * @internal
     */
    protected function exitWatchHandle(): self
    {
        return $this;
    }

    /**
     * The current SIGCHLD disposition as `pcntl_signal_get_handler()` reads
     * it, or null where it cannot be read.
     */
    private static function sigchldDisposition(): mixed
    {
        if (!\defined('SIGCHLD') || !\function_exists('pcntl_signal_get_handler') || !\function_exists('pcntl_signal')) {
            return null;
        }

        return \pcntl_signal_get_handler((int) \constant('SIGCHLD'));
    }

    /**
     * Async variant of {@see wait()}: returns a ReactPHP promise that
     * resolves with the child's exit code without ever blocking the
     * event loop.
     *
     * Built on {@see onExit()}: SIGCHLD wakes the loop where the runtime
     * delivers it, and the child is not polled on that path (onExit()'s
     * once-a-second disposition re-check aside). $pollIntervalSec is the
     * cadence of onExit()'s fallback poll only, used where SIGCHLD cannot be
     * delivered (see onExit() for when that is).
     *
     * Multiple concurrent waitAsync() calls each get their own listener and
     * all resolve independently — the exit code is cached on first capture
     * so later resolutions are pure reads.
     *
     * Cancelling the returned promise detaches THAT call's listener (or
     * fallback timer) only — other pending waitAsync() promises keep
     * waiting — and rejects with a \RuntimeException. The child itself is
     * not signalled.
     *
     * @param LoopInterface|null $loop            defaults to the global Loop::get()
     * @param float              $pollIntervalSec fallback exit-probe cadence in seconds
     * @return PromiseInterface<int> resolves with the exit code ({@see wait()} semantics,
     *                               including -1 when the code could not be captured)
     */
    public function waitAsync(?LoopInterface $loop = null, float $pollIntervalSec = self::EXIT_FALLBACK_POLL_SECONDS): PromiseInterface
    {
        if ($pollIntervalSec <= 0.0) {
            throw new \InvalidArgumentException("pollIntervalSec must be > 0; got {$pollIntervalSec}");
        }

        if ($this->exited()) {
            return \React\Promise\resolve($this->wait());
        }

        // Resolve the loop only when a listener is actually needed — the
        // already-exited fast path must not instantiate the global loop.
        $loop ??= Loop::get();

        /** @var \Closure|null $detach */
        $detach = null;
        $deferred = new Deferred(static function (callable $resolve, callable $reject) use (&$detach): void {
            if ($detach !== null) {
                $detach();
                $detach = null;
            }
            $reject(new \RuntimeException('waitAsync() cancelled before the child exited'));
        });

        $detach = $this->onExit($loop, static function (int $code) use ($deferred): void {
            $deferred->resolve($code);
        }, $pollIntervalSec);

        return $deferred->promise();
    }

    /**
     * The SIGCHLD number when $loop may own its delivery, else null.
     *
     * Only an untouched disposition (SIG_DFL) or one $loop itself installed
     * (its signal multiplexer) is taken. A multiplexer another loop installed
     * is refused, and so is any loop while a different one carries onExit()
     * listeners ({@see SigchldOwner}): arming a second loop would replace the
     * first loop's handler, and its last removeSignal() would put SIG_DFL back,
     * so the first loop would never hear its child exit. Under ext-uv or ext-ev
     * the loop installs its handler below PHP, so pcntl still reads SIG_DFL;
     * the owner record is what keeps a second loop off it there.
     */
    private static function deliverableSigchld(LoopInterface $loop): ?int
    {
        if (!\defined('SIGCHLD')) {
            return null;
        }
        $owner = SigchldOwner::current();
        if ($owner !== null && $owner !== $loop) {
            return null;
        }
        $signo = (int) \constant('SIGCHLD');
        if (!\function_exists('pcntl_signal_get_handler')) {
            return $signo;
        }
        $handler = \pcntl_signal_get_handler($signo);
        if ($handler === \SIG_DFL) {
            return $signo;
        }
        // react/event-loop's StreamSelectLoop installs [SignalsHandler, 'call'].
        if (\is_array($handler) && ($handler[0] ?? null) instanceof \React\EventLoop\SignalsHandler) {
            return $owner === $loop || self::loopHoldsSignals($loop, $handler[0]) ? $signo : null;
        }

        return null;
    }

    /**
     * Whether $handler is $loop's own signal multiplexer: react/event-loop
     * keeps it in a private `$signals` property. A loop without one (a
     * wrapper, a foreign implementation) cannot be told apart from a second
     * loop, so it is treated as not holding it and takes the poll.
     *
     * The `$signals` name is the coupling: an upstream rename would drop
     * every poll onto the fallback path invisibly, so it is pinned by
     * tests/Posix/ReactLoopSignalsPinTest.php (sugar-pty-025).
     */
    private static function loopHoldsSignals(LoopInterface $loop, \React\EventLoop\SignalsHandler $handler): bool
    {
        for ($class = new \ReflectionClass($loop); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty('signals')) {
                $property = $class->getProperty('signals');
                if ($property->isStatic() || !$property->isInitialized($loop)) {
                    return false;
                }

                return $property->getValue($loop) === $handler;
            }
        }

        return false;
    }

    /**
     * Sharp edge: returns `null` when the child was reaped by a prior
     * `waitpid` call (proc_get_status exitcode is -1 for reaped
     * children). Use `wait()` for a guaranteed numeric return value.
     */
    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    /**
     * The pid `proc_open()` reported at spawn.
     */
    public function pid(): int
    {
        return $this->pid;
    }

    /**
     * Zombie-reaper safety net for the consuming class's `__destruct`.
     *
     * PHP traits do not compose `__destruct` cleanly with the consuming
     * class (the trait method is shadowed if the class declares its own).
     * Each consumer must therefore define its own `__destruct` that
     * delegates here.
     *
     * Suppression around `proc_get_status()` / `proc_close()` is deliberate:
     * destructors MUST NOT throw, and `proc_close()` returning `-1` for an
     * already-reaped child is expected (see class doc-comment).
     */
    protected function pollDestruct(): void
    {
        if (!\is_resource($this->process)) {
            return;
        }
        $status = @\proc_get_status($this->process);
        if (\is_array($status) && ($status['running'] ?? true) === false) {
            // Keep the code this status poll consumed: a handle that shares
            // this child (PosixChild::withKillOnDrop()) reads it after the
            // close below.
            $this->exitCode ??= self::statusExitCode($status);
            @\proc_close($this->process);
            $this->process = null;
        }
    }
}
