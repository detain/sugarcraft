<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Posix;

use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\Exception\PumpDeadlineExceededException;
use SugarCraft\Pty\Lang;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Pty\PtyException;

/**
 * Supervises N master-PTY → stdout pumps from a single `stream_select`
 * so a host process (split-pane viewer, tmux-style supervisor, parallel
 * test harness) can demux output from many children without spinning a
 * pump-per-thread or polling each master in turn.
 *
 * Each session is master-output-only: bytes flow `master → stdoutSink`.
 * Stdin → master is the caller's responsibility (it knows which "pane"
 * has focus). That keeps the multiplexer small enough to reason about
 * and matches the existing {@see PosixPump} stdin model where the host
 * decides routing.
 *
 * @see \SugarCraft\Pty\Posix\MultiPump    — the multiplexer
 * @see examples/multi-pump.php            — live demo (two shells, tee'd to stdout)
 *
 * Designed so a stalled child never starves the others — the selector wakes for any
 * ready master and `tick()` only drains the ready set.
 *
 * ## Sink-mode law
 *
 * A sink's blocking mode is CALLER state, exactly as in {@see PosixPump}:
 * `tick()` borrows every live session's stdout sink in non-blocking mode for
 * the duration of one tick and hands the mode back. A stalled sink therefore
 * answers a short write — the remainder parks in `pendingSink` and the
 * writability arm drains it — instead of parking the whole multiplexer inside
 * one `fwrite()`. Without the borrow, a blocking sink whose reader stalls
 * (STDOUT behind a slow terminal, a per-pane buffer nobody drains, a network
 * socket to a backpressured peer) would starve every other session this class
 * exists to keep flowing. The master's mode is never touched: reads happen
 * only after select has established bytes are waiting.
 */
final class MultiPump
{
    /** Default idle timeout per `stream_select` round in microseconds. */
    public const DEFAULT_IDLE_TIMEOUT_US = 50_000;

    /** @var array<int, MultiPumpSession> */
    private array $sessions = [];

    private int $nextId = 0;

    /** Bytes read from every master since construction; run() reports its own share. */
    private int $readBytes = 0;

    /**
     * The {@see ReactPump}s the most recent {@see runAsync()} call started,
     * owned here so their liveness does not depend on react/promise's
     * internal `all()` cancellation queue (sugar-pty-027). Cleared when the
     * returned promise settles or is cancelled.
     *
     * @var list<ReactPump>
     */
    private array $asyncPumps = [];

    /**
     * Bytes read from a master that never reached a sink: an EPIPE write
     * failure or the final flush cutoff. Mirrors {@see PosixPump::$droppedBytes}
     * and {@see ReactPump::$droppedBytes}; the accounting law is the same —
     * at rest (every session done, nothing owed)
     * `readBytes() === delivered + droppedBytes()`.
     */
    private int $droppedBytes = 0;

    /**
     * Register a master / stdout-sink pair (and optional child handle)
     * for multiplexing. Returns a numeric session id that callers use
     * to {@see remove()} or look up the exit code in {@see run()}'s
     * return value.
     *
     * The master's blocking mode is deliberately NOT touched: every read
     * happens only after select (or the finite default read timeout) has
     * established there are bytes, so no flip is needed and the caller's
     * stream configuration survives the multiplexer.
     *
     * @param resource $stdoutSink  open writable stream — STDOUT, a
     *                              per-pane buffer, a network socket. Its
     *                              blocking mode is borrowed for the
     *                              duration of each `tick()` and restored;
     *                              see the sink-mode law in the class doc.
     */
    public function add(
        MasterPty $master,
        $stdoutSink,
        ?Child $child = null,
        ?PumpOptions $opts = null,
    ): int {
        if (!\is_resource($stdoutSink)) {
            throw new \InvalidArgumentException('MultiPump::add requires a resource $stdoutSink');
        }
        $id = $this->nextId++;
        $this->sessions[$id] = new MultiPumpSession(
            id: $id,
            master: $master,
            stdoutSink: $stdoutSink,
            child: $child,
            opts: $opts ?? new PumpOptions(),
        );
        return $id;
    }

    /**
     * Drop a session from the multiplexer. Does NOT close the master —
     * the caller owns its lifecycle. Returns false when the id is not
     * registered (idempotent, safe in finally blocks).
     */
    public function remove(int $id): bool
    {
        if (!isset($this->sessions[$id])) {
            return false;
        }
        unset($this->sessions[$id]);
        return true;
    }

    /** Number of sessions currently registered. */
    public function size(): int
    {
        return \count($this->sessions);
    }

    /** Whether session $id is registered. */
    public function has(int $id): bool
    {
        return isset($this->sessions[$id]);
    }

    /**
     * Cumulative bytes read from every managed master by the SYNC path
     * ({@see run()} / {@see tick()}) since construction. run()'s deadline
     * exception reports only the current call's share; this is the lifetime
     * total the caller can diff across runs. Bytes owed in a pendingSink are
     * already counted here (they were read); bytes that never reached a sink
     * are additionally reported by {@see droppedBytes()}.
     *
     * Original work: no upstream counterpart.
     */
    public function readBytes(): int
    {
        return $this->readBytes;
    }

    /**
     * Back-pressure leftovers: bytes already read from the master that sit
     * in the per-session `pendingSink` awaiting a writable sink. With an id,
     * that session's owed count; with null, the total across every session.
     * Before this counter existed, bytes a sink could not yet take were
     * visible only inside the multiplexer.
     *
     * Original work: no upstream counterpart.
     *
     * @throws \InvalidArgumentException when an explicit id is not registered
     */
    public function pendingBytes(?int $id = null): int
    {
        if ($id === null) {
            $total = 0;
            foreach ($this->sessions as $session) {
                $total += \strlen($session->pendingSink);
            }
            return $total;
        }
        $session = $this->sessions[$id] ?? null;
        if ($session === null) {
            throw new \InvalidArgumentException(
                "MultiPump::pendingBytes: no session {$id} registered"
            );
        }
        return \strlen($session->pendingSink);
    }

    /**
     * Bytes read from a master that never reached a sink: an EPIPE write
     * failure (the reader vanished mid-run) or the final flush cutoff after
     * the child exited. Same law as {@see PosixPump::droppedBytes()} and
     * {@see ReactPump::droppedBytes()} — recorded output = delivered +
     * dropped once every session is done and nothing is owed. The async
     * path keeps its own count on each ReactPump this method cannot see.
     *
     * Original work: no upstream counterpart.
     */
    public function droppedBytes(): int
    {
        return $this->droppedBytes;
    }

    /**
     * Run the multiplexer until every registered session is done
     * (child exited or master EOF'd). Returns a map of session-id →
     * exit code (null when there was no child or the child had not
     * captured an exit code at teardown).
     *
     * ## Caller-bounding contract
     *
     * Carries no internal deadline unless one is passed; callers MUST
     * bound. With both deadlines null the loop only finishes once every
     * session reaches its done state, so one live-but-silent child pins the
     * whole multiplexer forever. Two opt-in bounds, both measured from this
     * call:
     *
     * - `$pumpDeadlineUs` (microseconds) hands control back: on expiry run()
     *   returns the partial exit map WITHOUT marking anything done, sessions
     *   stay live and a later run() call resumes draining them. This is the
     *   supervisor's slice of a longer drive.
     * - `$exitDeadlineSec` (seconds) is the whole run's budget and fails
     *   loudly: if any session is still not done when it lapses, run() throws
     *   {@see PumpDeadlineExceededException} (deadline, elapsed time, bytes
     *   read from the masters during this call, whether a child is still
     *   running). Sessions stay registered, so the caller can kill, reap and
     *   remove them.
     *
     * If both are set, whichever lapses first decides. Nothing is ever killed.
     *
     * @param int<1, max>|null $pumpDeadlineUs  optional wall-clock bound for
     *                                          this drive of the loop, in
     *                                          microseconds from call time
     * @param float|null       $exitDeadlineSec optional seconds every session
     *                                          has to finish; null = none
     * @return array<int, int|null>
     *
     * @throws PumpDeadlineExceededException a session outlived `$exitDeadlineSec`
     * @throws \InvalidArgumentException     a deadline is not > 0 (or not finite)
     */
    public function run(?int $pumpDeadlineUs = null, ?float $exitDeadlineSec = null): array
    {
        if ($pumpDeadlineUs !== null && $pumpDeadlineUs <= 0) {
            throw new \InvalidArgumentException(
                "pumpDeadlineUs must be > 0 or null (unbounded); got {$pumpDeadlineUs}"
            );
        }
        if ($exitDeadlineSec !== null && (!\is_finite($exitDeadlineSec) || $exitDeadlineSec <= 0.0)) {
            throw new \InvalidArgumentException(Lang::t('multi.exit_deadline_invalid', [
                'value' => \var_export($exitDeadlineSec, true),
            ]));
        }
        $startedAt = \microtime(true);
        $readAtStart = $this->readBytes;
        $deadlineAt = $pumpDeadlineUs === null
            ? null
            : $startedAt + $pumpDeadlineUs / 1_000_000;
        $exitDeadlineAt = $exitDeadlineSec === null ? null : $startedAt + $exitDeadlineSec;

        while (!$this->allDone()) {
            $now = \microtime(true);
            if ($deadlineAt !== null && $now >= $deadlineAt) {
                break;
            }
            if ($exitDeadlineAt !== null && $now >= $exitDeadlineAt) {
                $live = 0;
                $childRunning = false;
                foreach ($this->sessions as $session) {
                    if ($session->isDone()) {
                        continue;
                    }
                    $live++;
                    if ($session->child !== null && !$session->child->exited()) {
                        $childRunning = true;
                    }
                }
                throw PumpDeadlineExceededException::forSessions(
                    (float) $exitDeadlineSec,
                    $now - $startedAt,
                    $this->readBytes - $readAtStart,
                    $childRunning,
                    $live,
                );
            }
            $this->tick();
        }

        return $this->exitMap();
    }

    /**
     * Non-blocking variant of {@see run()}: drives every registered
     * session through the React event loop (one {@see ReactPump} per
     * session, master → stdoutSink, no stdin — same output-only model
     * as the sync multiplexer) and returns a promise that resolves with
     * the same session-id → exit-code map once every child has exited /
     * every master has EOF'd.
     *
     * Sessions are marked done as their pumps resolve, so `allDone()` /
     * `has()` bookkeeping stays consistent with the sync path. Sessions
     * already done when runAsync() is called are skipped (their exit
     * codes still appear in the resolved map).
     *
     * The returned promise is owned by this class, not by react/promise's
     * internal `all()` cancellation queue: the pumps started here are
     * retained in {@see $asyncPumps} and the promise's canceller stops every
     * pump in that list. Cancelling the returned promise (or letting its last
     * follower cancel) therefore tears down every child pump
     * deterministically, and the pumps stay alive for the whole run because
     * this object holds them — not because of an upstream retention detail
     * that could change.
     *
     * @param LoopInterface|null $loop defaults to the global Loop::get()
     * @return PromiseInterface<array<int, int|null>>
     */
    public function runAsync(?LoopInterface $loop = null): PromiseInterface
    {
        // $loop stays null unless the caller injected one — ReactPump
        // resolves Loop::get() lazily in start(), so an all-done/empty
        // multiplexer never instantiates the global loop.
        $pumps = [];
        $promises = [];
        foreach ($this->sessions as $session) {
            if ($session->isDone()) {
                continue;
            }
            $pump = new ReactPump($loop);
            $pumps[] = $pump;
            $promises[] = $pump
                ->start(
                    $session->master,
                    stdoutStream: $session->stdoutSink,
                    child: $session->child,
                    opts: $session->opts,
                )
                ->then(static function (int $exit) use ($session): int {
                    $session->markDone();
                    return $exit;
                });
        }

        if ($promises === []) {
            return \React\Promise\resolve($this->exitMap());
        }

        // Own the pump list (sugar-pty-027): mirror it onto the instance so
        // this object — not react/promise's CancellationQueue — keeps every
        // ReactPump alive for the duration of the run, and clear it once the
        // run is over so a reused multiplexer never carries stale pumps.
        $this->asyncPumps = $pumps;
        $release = function () use (&$pumps): void {
            $pumps = [];
            $this->asyncPumps = [];
        };

        $deferred = new Deferred(function () use (&$pumps, $release): void {
            foreach ($pumps as $pump) {
                $pump->stop();
            }
            $release();
        });

        \React\Promise\all($promises)->then(
            function () use ($deferred, $release): void {
                $release();
                $deferred->resolve($this->exitMap());
            },
            static function (\Throwable $reason) use ($deferred, $release): void {
                $release();
                $deferred->reject($reason);
            },
        );

        return $deferred->promise();
    }

    /** @return array<int, int|null> session-id → exit code (null when no child / not captured) */
    private function exitMap(): array
    {
        $exits = [];
        foreach ($this->sessions as $id => $session) {
            $exits[$id] = $session->child?->exitCode();
        }
        return $exits;
    }

    /**
     * Single iteration of the multiplexer: select across every live
     * master (and every owed sink), drain bytes from those that are
     * ready, fire idle callbacks otherwise. Returns the number of ready
     * masters that were drained on this tick (0 on idle / no live
     * sessions).
     *
     * Callback reach of the SYNC path: idle ticks deliver
     * {@see PumpOptions::$onIdle}, matching the single-session pumps. onResize / onChildExit are not
     * delivered by tick() — the size-diff observer lives in the pump loop;
     * a multiplexed caller wanting them drives runAsync() (one ReactPump
     * per session, hooks intact) or observes children around tick() itself.
     */
    public function tick(): int
    {
        // Borrow every live sink in non-blocking mode for this tick and hand
        // the caller's mode back on the way out — the sink-mode law in the
        // class doc. Every `@\fwrite` to a sink runs inside this window, so a
        // stalled sink answers a short write instead of parking tick().
        $borrowed = $this->armSinksNonBlocking();
        try {
            return $this->tickInner();
        } finally {
            $this->restoreSinks($borrowed);
        }
    }

    /**
     * The select/drain body of {@see tick()}, run with every live sink
     * borrowed in non-blocking mode by the public wrapper.
     */
    private function tickInner(): int
    {
        // Same contract as PosixPump/ReactPump: the SIGWINCH handler
        // flags, the tick applies the coalesced resize (sugar-pty-009).
        SignalForwarder::drainResizes();

        $live = [];
        $now = \microtime(true);
        foreach ($this->sessions as $session) {
            if ($session->isDone()) {
                continue;
            }

            // Watermark the first moment we noticed the child exited
            // so we can give the master a finite flush window. Without
            // this, an `echo hello` that finishes between `add()` and
            // the first `tick()` would be marked done before its bytes
            // are drained from the master buffer.
            if ($session->child !== null
                && $session->child->exited()
                && $session->childExitedAt() === null
            ) {
                $session->markChildExitedAt($now);
            }

            // Past the flush deadline → one LAST finite read so bytes that
            // landed inside the final window are not silently discarded,
            // then mark done so the loop can finish.
            if ($session->childExitedAt() !== null
                && $now - $session->childExitedAt() > $session->opts->flushDeadlineSec
            ) {
                if ($session->pendingSink !== '') {
                    // Whatever this last attempt could not push is gone for
                    // good — the session marks done right after — so it is
                    // counted dropped, not left owed.
                    $owed = $session->pendingSink;
                    $written = @\fwrite($session->stdoutSink, $owed);
                    $this->droppedBytes += \strlen($owed) - \max(0, (int) $written);
                    $session->pendingSink = '';
                }
                $tail = $session->master->read($session->opts->chunkBytes, 0.01);
                if ($tail !== null && $tail !== '') {
                    $this->readBytes += \strlen($tail);
                    if ($session->opts->recorder !== null) {
                        $session->opts->recorder->recordOutput($tail);
                    }
                    $written = @\fwrite($session->stdoutSink, $tail);
                    $this->droppedBytes += \strlen($tail) - \max(0, (int) $written);
                }
                $session->markDone();
                continue;
            }

            $live[] = $session;
        }
        if ($live === []) {
            return 0;
        }

        $r = [];
        $w = [];
        $masterByFd = [];
        $sinkByFd = [];
        $timeoutUs = self::DEFAULT_IDLE_TIMEOUT_US;
        foreach ($live as $session) {
            if ($session->opts->selectTimeoutUs < $timeoutUs) {
                $timeoutUs = $session->opts->selectTimeoutUs;
            }
            $stream = $session->master->stream();
            $masterByFd[(int) $stream] = $session;
            if ($session->pendingSink === '') {
                $r[] = $stream;
            } else {
                // Back-pressure: this session owes bytes to its sink; watch
                // writability and hold off reading its master.
                $w[] = $session->stdoutSink;
                $sinkByFd[(int) $session->stdoutSink] = $session;
            }
        }
        // retryOnEintr narrows the by-reference sets to the READY subset.
        $wArg = $w === [] ? null : $w;
        $e = null;
        $ready = PosixMasterPty::retryOnEintr($r, $wArg, $e, 0, $timeoutUs);

        if ($ready === false) {
            // stream_select FALSE is an error, not a timeout. Laundering it
            // through the idle arm armed the hooks, re-selected the same
            // broken set, and spun every caller to its deadline under a fake
            // "idle" story (EBADF from a mid-tick closed stream being the
            // classic cause). PosixMasterPty::read() fails loud on the
            // identical condition; tick() now does the same.
            $last = \error_get_last();
            throw new PtyException(Lang::t('multi.select_failed', [
                'detail' => (string) ($last['message'] ?? 'unknown select failure'),
            ]));
        }
        if ($ready === 0) {
            foreach ($live as $session) {
                // The idle arm delivers the same idle hook as the
                // single-session pumps. (It used to fire only the
                // since-removed keepalive hook — options carrying onIdle
                // silently no-op'd here while every other pump fired them.)
                if ($session->opts->onIdle !== null) {
                    ($session->opts->onIdle)();
                }
            }
            return 0;
        }

        $drained = 0;
        foreach ($r as $readyStream) {
            $session = $masterByFd[(int) $readyStream] ?? null;
            if ($session !== null) {
                $this->drainSession($session);
                $drained++;
            }
        }
        foreach ($wArg ?? [] as $readySink) {
            $session = $sinkByFd[(int) $readySink] ?? null;
            if ($session !== null && $session->pendingSink !== '') {
                $written = @\fwrite($session->stdoutSink, $session->pendingSink);
                if ($written === false) {
                    $this->droppedBytes += \strlen($session->pendingSink);
                    $session->pendingSink = '';
                    $session->markDone(); // sink reader is gone (M7 teardown)
                    continue;
                }
                if ($written > 0) {
                    $session->pendingSink = (string) \substr($session->pendingSink, $written);
                }
            }
        }
        return $drained;
    }

    /**
     * Returns true when every session has reached its `done` flag.
     * Sessions whose child has exited stay live until the flush
     * deadline lapses inside {@see tick()} — that's where the
     * post-child master drain happens.
     */
    public function allDone(): bool
    {
        foreach ($this->sessions as $session) {
            if (!$session->isDone()) {
                return false;
            }
        }
        return true;
    }

    private function drainSession(MultiPumpSession $session): void
    {
        if ($session->pendingSink !== '') {
            return; // handled by the writability arm
        }
        $bytes = $session->master->read($session->opts->chunkBytes);
        if ($bytes === null) {
            return;
        }
        if ($bytes === '') {
            // Master EOF — child is gone and there's nothing left to
            // tee. Mark done immediately; no point waiting for the
            // flush window when the kernel already returned 0.
            $session->markDone();
            return;
        }
        $this->readBytes += \strlen($bytes);
        if ($session->opts->recorder !== null) {
            $session->opts->recorder->recordOutput($bytes);
        }
        $written = @\fwrite($session->stdoutSink, $bytes);
        if ($written === false) {
            // The sink's reader is gone (EPIPE): tear this session down
            // instead of pumping the next session's bytes into nowhere.
            // The whole chunk is read-but-undelivered — counted, not lost.
            $this->droppedBytes += \strlen($bytes);
            $session->markDone();
            return;
        }
        if ($written < \strlen($bytes)) {
            $session->pendingSink = (string) \substr($bytes, $written);
        }
    }

    /**
     * Borrow every live session's stdout sink in non-blocking mode and
     * remember which ones we flipped, so {@see restoreSinks()} can hand the
     * caller's mode back. PosixPump's run() does the same capture-and-restore
     * for its single sink (src/Posix/PosixPump.php:223-231); this is that
     * discipline applied to the multiplexer's per-tick window.
     *
     * Sinks are de-duplicated by resource id: two sessions on one stream are
     * borrowed once and restored once.
     *
     * @return array<int, array{0: resource, 1: bool}> keyed by resource id,
     *                value = [sink, was it blocking before we touched it]
     */
    private function armSinksNonBlocking(): array
    {
        $borrowed = [];
        foreach ($this->sessions as $session) {
            if ($session->isDone()) {
                continue;
            }
            $sink = $session->stdoutSink;
            if (!\is_resource($sink)) {
                continue;
            }
            $rid = (int) \get_resource_id($sink);
            if (isset($borrowed[$rid])) {
                continue;
            }
            $wasBlocking = (bool) (\stream_get_meta_data($sink)['blocked'] ?? true);
            if ($wasBlocking) {
                @\stream_set_blocking($sink, false);
            }
            $borrowed[$rid] = [$sink, $wasBlocking];
        }
        return $borrowed;
    }

    /**
     * Put back the blocking mode {@see armSinksNonBlocking()} borrowed, for
     * every sink that was blocking when we found it. A sink closed during the
     * tick is skipped (no resource to flip).
     *
     * @param array<int, array{0: resource, 1: bool}> $borrowed
     */
    private function restoreSinks(array $borrowed): void
    {
        foreach ($borrowed as [$sink, $wasBlocking]) {
            if ($wasBlocking && \is_resource($sink)) {
                @\stream_set_blocking($sink, true);
            }
        }
    }
}
