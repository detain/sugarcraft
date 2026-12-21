<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Posix;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\SignalForwarder;
use SugarCraft\Pty\PtyException;

/**
 * ReactPHP-compatible byte pump — the event-loop counterpart to
 * {@see PosixPump}. Registers the PTY master (and optional host stdin)
 * with the React event loop via `Loop::addReadStream()` instead of a
 * blocking `stream_select` loop, so a ReactPHP application can multiplex
 * PTY I/O with timers, sockets, and other loop work.
 *
 * Back-pressure mirrors the sync pump on BOTH axes: while a stdin
 * remainder is parked (the master would-block), the stdin read watcher is
 * paused, so the park stays bounded at one chunk and flow control
 * propagates upstream instead of buffering in RAM — the loop-side port of
 * {@see PosixPump::run()}'s drain-time exclusion of stdin from the select
 * read set (its \$r build: \$draining drops \$stdinStream). The sink side
 * already mirrored it via holdMasterRead/resumeMasterRead; this is the
 * same law on the input side.
 *
 * Resolution semantics mirror {@see PosixPump::run()}: the returned promise
 * resolves with the child's exit code when it has exited (tail bytes are
 * drained from the master within `PumpOptions::$flushDeadlineSec`);
 * with `0` when there is no child to monitor and the master EOFs; and
 * with `-1` when a child was supplied but is still running at teardown
 * (stdin EOF grace elapsed, stdout EPIPE, or {@see stop()}) — the caller
 * must kill + wait(), same as the sync pump.
 *
 * Caller-bounding contract: the pump carries no internal deadline;
 * callers MUST bound. start() itself never blocks — control stays with the
 * caller — but the returned promise settles only on an event: bind it with
 * {@see stop()} / promise cancellation (the caller-flag exit), or with the
 * opt-in {@see PumpOptions::$pumpDeadlineUs} checked on every poll tick.
 *
 * Child-exit detection is a periodic-timer poll of the non-blocking
 * {@see Child::exited()} probe (at `PumpOptions::$selectTimeoutUs`
 * cadence, matching the sync pump's idle tick). A SIGCHLD handler is
 * deliberately NOT used: POSIX signal dispositions are process-global,
 * so installing one would conflict with user code / sugar-pty's own
 * SignalForwarder, and ext-pcntl is not guaranteed to be loaded.
 *
 * Naming follows the house `React*` prefix for event-loop adapters
 * (sugar-input `ReactInputDriver`, candy-sql `ReactMysqlConnection`).
 *
 * @see PosixPump   the blocking select-loop pump (unchanged)
 */
final class ReactPump
{
    /**
     * Resolved lazily in {@see start()} — constructing a pump must not
     * instantiate the global loop. Loop::get() memoises the backend AND
     * registers a shutdown hook that runs it, so merely constructing a
     * pump would commit the whole process to an autodetected loop it may
     * never use.
     *
     * That backend is ExtUvLoop wherever ext-uv is installed, and libuv
     * builds a timer's deadline from a clock refreshed once per loop
     * ITERATION, so any timer is short by the idle since the last
     * refresh. This class arms at two kinds of site, exposed by different
     * things — only one of them is cured by keeping callbacks short:
     *
     * - The stdin-EOF grace and the post-child-exit flush deadline go in
     *   from inside callbacks ({@see onStdinEof()}, {@see onPollTick()}).
     *   What shortens those is time this iteration has already spent in
     *   callbacks, so "keep callbacks short" is the cure, and a shortened
     *   one-shot really does cut the grace/flush window.
     * - The housekeeping poll timer goes in from {@see start()}, which is
     *   NOT a callback. What shortens it is however long the CALLER idled
     *   first, and on a loop that has not run yet that is the whole span
     *   since `uv_loop_new()`. That is the second reason the lazy
     *   `$this->loop ??= Loop::get()` in start() earns its keep, beyond
     *   the shutdown-hook hygiene above: when start() is what CREATES the
     *   loop, the caller's idle happened before `uv_loop_new()` and costs
     *   the poll timer nothing. Measured on this class's shape (6s idle,
     *   master already readable, 5s periodic armed before the first
     *   run()): loop built after the idle, first tick 5.025s after the
     *   arm; loop built before it, 0.001s. What deferral cannot cure is a
     *   loop somebody else already created — then the stale span is the
     *   caller's and this pump has no say in it.
     *
     * Nor is the arm being pre-run a defence. start() registers the
     * master (and stdin) read streams ABOVE the arm, so the moment one is
     * readable the first poll returns early, the clock catches up, and
     * the overdue timer fires at once: Program::run()'s "before the
     * loop's first run(), with ANY other handle due sooner" row, and a
     * PTY master whose child is already writing is exactly that case.
     * With the master quiet the arm is the loop's earliest deadline, the
     * row above it applies, and the tick lands on time. Those two
     * outcomes are canonical-table rows that this class reproduces rather
     * than new cases, so their figures are not restated here — read them
     * off {@see \SugarCraft\Core\Program::run()}, which is where the
     * table lives.
     *
     * The 5.025s/0.001s pair in the bullet above is not a restatement of
     * them and is not in tension with this: the table varies WHERE a
     * timer is armed and how long the process idled first, never when the
     * loop was CONSTRUCTED relative to that idle. It has no row for the
     * deferral this class does, so that one figure has to be local. Same
     * rule for the periodic re-arm figures below.
     *
     * Only the FIRST tick is early: libuv re-arms the period against a
     * clock the poll has since refreshed (measured here, 0.5s periodic
     * after a 3s idle: ticks at 0.000 / 0.503 / 1.006 / 1.509s, against
     * 0.502 / 1.005 / 1.507 / 2.010s with no idle). Harmless for a pump —
     * but not a no-op: an early tick fires `PumpOptions::$onIdle` one
     * period ahead of schedule (see {@see onPollTick()}).
     * So this site is the one that misleads readers rather than the one
     * that breaks pumps.
     *
     * Program::run()'s rule — "keep callbacks short, and never arm a timer
     * after a long stretch of blocking work inside one" — covers the first
     * bullet, both of its clauses being about callbacks. The pre-run arm
     * in the second is a hazard that rule does not reach, which is what
     * this class's constructor `?LoopInterface` parameter is for: a caller
     * that can promise neither short callbacks nor a fresh loop should
     * hand the pump a clock-fresh one, as sugar-pty's own async tests do.
     * See {@see \SugarCraft\Core\Program::run()} for the measurements.
     */
    private ?LoopInterface $loop;

    private bool $running = false;

    private ?Deferred $deferred = null;

    /** Throwable that escaped a loop callback; finish() routes it to the reject channel. */
    private ?\Throwable $loopFailure = null;

    private ?MasterPty $master = null;

    private ?Child $child = null;

    private ?PumpOptions $opts = null;

    /** @var resource|null */
    private $masterStream;

    /** @var resource|null */
    private $stdinStream;

    /** @var resource|null */
    private $stdoutStream;

    /** @var (\Closure(string): void)|null */
    private ?\Closure $onData = null;

    private bool $masterWriteAttached = false;

    /** Whether the stdin read watcher is registered (false while back-pressure parks). */
    private bool $stdinReadAttached = false;

    private ?TimerInterface $pollTimer = null;

    /** stdin-EOF grace timer or post-child-exit flush timer. */
    private ?TimerInterface $deadlineTimer = null;

    /** Buffered stdin bytes not yet written to master (partial-write remainder). */
    private string $pendingStdin = '';

    /** Bytes read from the master that STDOUT has not taken yet. */
    private string $pendingSink = '';

    /**
     * Bytes this run read from the master but could not deliver to STDOUT
     * (write error, or a remainder still owed at teardown). Reset by start().
     */
    private int $droppedBytes = 0;

    private bool $sinkWriteAttached = false;

    private bool $masterReadHeld = false;

    /** Caller-visible blocking modes borrowed for one run() (restored by finish()). */
    private ?bool $masterWasBlocking = null;

    private ?bool $stdinWasBlocking = null;

    /** @var resource|null stdin resource kept past onStdinEof() for the mode restore. */
    private $stdinStreamOrig = null;

    /** Set once the child was observed as exited; drains tail bytes until finish. */
    private bool $flushing = false;

    /**
     * Absolute end of the post-child-exit flush window, set with
     * {@see $flushing}. finish() delivers the owed STDOUT remainder against
     * it, so the window is spent once, never twice; null = finish() opens a
     * fresh `flushDeadlineSec` window of its own (mirrors PosixPump::run()).
     */
    private ?float $flushDeadlineAt = null;

    /** Whether any master/stdin I/O happened since the last poll tick (idle detection). */
    private bool $sawIo = false;

    /**
     * Absolute wall-clock deadline for the caller-bound, computed once
     * in start() from {@see PumpOptions::$pumpDeadlineUs}. Null = unbounded
     * (the default, and the correct shape for an interactive session — the
     * pump carries no internal deadline; callers MUST bound).
     */
    private ?float $pumpDeadlineAt = null;

    private int $lastKnownCols = 0;

    private int $lastKnownRows = 0;

    public function __construct(?LoopInterface $loop = null)
    {
        $this->loop = $loop;
    }

    /**
     * Start pumping. Parameter order mirrors {@see PosixPump::run()};
     * `$stdinStream` and `$stdoutStream` are optional here so callers
     * can consume master output purely through `$onData` (e.g. feeding
     * a sugar-vterm Terminal) without wiring host stdio.
     *
     * The pump is single-flight: calling start() while a previous run
     * is still active throws.
     *
     * @param resource|null                 $stdinStream  host input forwarded to the master (null = output-only)
     * @param resource|null                 $stdoutStream sink for master output (null = callback-only)
     * @param (\Closure(string): void)|null $onData       fired with every chunk read from the master
     * @return PromiseInterface<int> resolves with the sync pump's exit-code
     *                               contract (see class doc); cancelling the
     *                               promise behaves like {@see stop()}.
     */
    public function start(
        MasterPty $master,
        $stdinStream = null,
        $stdoutStream = null,
        ?Child $child = null,
        ?PumpOptions $opts = null,
        ?\Closure $onData = null,
    ): PromiseInterface {
        if ($this->running) {
            throw new \RuntimeException('ReactPump::start() called while a pump is already running; call stop() first.');
        }
        if ($stdinStream !== null && !\is_resource($stdinStream)) {
            throw new \InvalidArgumentException('ReactPump::start() requires a resource (or null) $stdinStream');
        }
        if ($stdoutStream !== null && !\is_resource($stdoutStream)) {
            throw new \InvalidArgumentException('ReactPump::start() requires a resource (or null) $stdoutStream');
        }

        $opts ??= new PumpOptions();
        $this->loop ??= Loop::get();

        // Acquire the master stream BEFORE latching running: stream()
        // throws on a closed master, and a pump that latched running
        // first would stay un-restartable for its whole lifetime.
        $this->masterStream = $master->stream();

        $this->running = true;
        $this->master = $master;
        $this->child = $child;
        $this->opts = $opts;
        $this->stdinStream = $stdinStream;
        $this->stdoutStream = $stdoutStream;
        $this->onData = $onData;
        $this->pendingStdin = '';
        $this->pendingSink = '';
        $this->droppedBytes = 0;
        $this->sinkWriteAttached = false;
        $this->masterReadHeld = false;
        $this->flushing = false;
        $this->flushDeadlineAt = null;
        $this->sawIo = false;
        $this->pumpDeadlineAt = $opts->pumpDeadlineUs === null
            ? null
            : \microtime(true) + $opts->pumpDeadlineUs / 1_000_000;
        $this->masterWriteAttached = false;
        $this->stdinReadAttached = false;
        $this->deadlineTimer = null;
        $this->deferred = new Deferred(function (): void {
            // Promise cancellation == detach: same contract as stop().
            $this->stop();
        });

        // Non-blocking mode is caller state on caller streams: capture it
        // now; finish() hands it back.
        $this->masterWasBlocking = (bool) (\stream_get_meta_data($this->masterStream)['blocked'] ?? true);
        \stream_set_blocking($this->masterStream, false);
        $this->loop->addReadStream($this->masterStream, fn () => $this->guarded(fn () => $this->onMasterReadable()));

        if ($this->stdinStream !== null) {
            $this->stdinStreamOrig = $this->stdinStream;
            $this->stdinWasBlocking = (bool) (\stream_get_meta_data($this->stdinStream)['blocked'] ?? true);
            \stream_set_blocking($this->stdinStream, false);
            $this->loop->addReadStream($this->stdinStream, fn () => $this->guarded(fn () => $this->onStdinReadable()));
            $this->stdinReadAttached = true;
        }

        // Track last known PTY size so the poll tick can detect resize
        // and fire onResize — same mechanism as the sync pump's idle path.
        $this->lastKnownCols = 0;
        $this->lastKnownRows = 0;
        if ($opts->onResize !== null) {
            try {
                $size = $master->size();
                $this->lastKnownCols = $size['cols'];
                $this->lastKnownRows = $size['rows'];
            } catch (\Throwable) {
                // size() can fail if the FD is not a TTY; guard silently.
            }
        }

        // Idle/housekeeping tick at the sync pump's select-timeout cadence:
        // child-exit poll, onIdle, resize detection.
        $this->pollTimer = $this->loop->addPeriodicTimer(
            \max(0.001, $opts->selectTimeoutUs / 1_000_000),
            fn () => $this->guarded(fn () => $this->onPollTick()),
        );

        return $this->deferred->promise();
    }

    /**
     * Detach from the event loop: removes every read/write-stream
     * registration and cancels all timers, then resolves the pending
     * promise with the sync pump's exit-code contract. Idempotent —
     * safe to call from `finally` blocks after the pump already
     * finished on its own. A STDOUT remainder still owed at teardown is
     * delivered first, bounded by `PumpOptions::$flushDeadlineSec` (the
     * sync pump's drain window), so this call can take up to that long
     * against a slow reader; what does not fit counts in droppedBytes().
     */
    public function stop(): void
    {
        $this->finish();
    }

    /** Whether a started pump has not yet finished/stopped. */
    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * How many bytes the most recent run read from the master and then had
     * to drop instead of delivering to `$stdoutStream`: a chunk refused by a
     * write error (EPIPE), or the remainder STDOUT still owed when the pump
     * finished. Every byte read from the master is either delivered or
     * counted here, so with a recorder attached, recorded output =
     * delivered + droppedBytes(). Bytes handed only to `$onData` are never
     * counted. Reset by {@see start()}; read it once the promise settles.
     *
     * Same counter as {@see PosixPump::droppedBytes()}. Original work: no
     * upstream counterpart.
     */
    public function droppedBytes(): int
    {
        return $this->droppedBytes;
    }

    private function onMasterReadable(): void
    {
        if (!$this->running) {
            return;
        }
        // Null timeout: start() forced the master non-blocking, so the
        // mode-governed read returns at once on a would-block. The 0.05s
        // select default would park the shared loop 50 ms on every
        // spurious readiness; Expect's pull loop pairs the same two
        // (src/Expect.php:801).
        $bytes = $this->master->read($this->opts->chunkBytes, null);
        if ($bytes === null) {
            // Transient (would-block / EIO while flushing). During the
            // post-child-exit flush the sync pump breaks on the first
            // empty read once the child is gone — mirror that.
            if ($this->flushing) {
                $this->finish();
            }
            return;
        }
        if ($bytes === '') {
            // Genuine EOF — nothing more will ever arrive.
            $this->finish();
            return;
        }
        $this->sawIo = true;
        $this->restartEofGraceOnOutput();
        if ($this->opts->recorder !== null) {
            $this->opts->recorder->recordOutput($bytes);
        }
        if ($this->stdoutStream !== null) {
            $written = @\fwrite($this->stdoutStream, $bytes);
            if ($written === false) {
                // EPIPE — peer closed the read end; sync pump exits here too.
                $this->droppedBytes += \strlen($bytes);
                $this->finish();
                return;
            }
            if ($written < \strlen($bytes)) {
                // Short write: the remainder is OWED, not lost. Hold master
                // reads (back-pressure beats an unbounded in-RAM remainder)
                // and wait for stdout writability to finish the delivery.
                $this->pendingSink = (string) \substr($bytes, $written);
                $this->holdMasterRead();
                $this->attachSinkWrite();
            }
        }
        if ($this->onData !== null) {
            ($this->onData)($bytes);
        }
    }

    private function onStdinReadable(): void
    {
        if (!$this->running) {
            return;
        }
        if ($this->pendingStdin !== '') {
            // A remainder is parked against a would-block master: reading
            // more now would grow the park one chunk per readable tick.
            // Pause until onMasterWritable drains it (PosixPump excludes
            // stdin from the read set while draining — same law, loop form).
            $this->pauseStdinRead();
            return;
        }
        $bytes = @\fread($this->stdinStream, $this->opts->chunkBytes);
        if ($bytes === false || $bytes === '') {
            if (\feof($this->stdinStream)) {
                $this->onStdinEof();
            }
            return;
        }
        $this->sawIo = true;
        $this->writeToMaster($bytes);
    }

    /**
     * Stdin EOF: stop watching stdin, send VEOF so a cooked-mode child
     * sees end-of-input, and give it {@see PumpOptions::$stdinEofGraceSec}
     * of silence to exit on its own before the pump tears down (resolving
     * -1 so the caller can enforce its kill policy — identical to the sync
     * pump). Every chunk read from the master or taken by STDOUT restarts
     * that window unless {@see PumpOptions::$outputRestartsEofGrace} is off.
     */
    private function onStdinEof(): void
    {
        $this->loop->removeReadStream($this->stdinStream);
        $this->stdinReadAttached = false;
        $this->stdinStream = null;
        // Short-write-safe: a bare fwrite dropped VEOF whenever the
        // master queue was momentarily full (would-block or partial
        // write), losing the end-of-input signal without a trace.
        // writeToMaster parks the remainder and re-arms on writable.
        $this->writeToMaster($this->opts->veof);
        if ($this->deadlineTimer === null) {
            $this->armEofGrace();
        }
    }

    /**
     * Arm the stdin-EOF grace timer. When output counts as progress
     * ({@see PumpOptions::$outputRestartsEofGrace}) a lapse while STDOUT
     * still owes bytes re-arms instead of finishing: master reads are held
     * then, so the child's silence is unknown, and a stalled reader is
     * back-pressure, not silence (mirrors PosixPump).
     */
    private function armEofGrace(): void
    {
        $this->deadlineTimer = $this->loop->addTimer(
            $this->opts->stdinEofGraceSec,
            function (): void {
                if ($this->opts->outputRestartsEofGrace && $this->pendingSink !== '' && $this->running) {
                    $this->armEofGrace();
                    return;
                }
                $this->finish();
            },
        );
    }

    /**
     * Output is progress, so the stdin-EOF grace restarts: it measures how
     * long the child has been silent, and a child still writing is never
     * cut off mid-output and left blocked on a full PTY (mirrors
     * PosixPump's "Draining a live child"). No-op before stdin EOF, while
     * flushing (the timer is the flush bound then), and when
     * {@see PumpOptions::$outputRestartsEofGrace} is off.
     */
    private function restartEofGraceOnOutput(): void
    {
        if ($this->flushing || $this->deadlineTimer === null || !$this->opts->outputRestartsEofGrace) {
            return;
        }
        $this->loop->cancelTimer($this->deadlineTimer);
        $this->armEofGrace();
    }

    /**
     * Short-write-safe master write: buffers the remainder and drains it
     * via `addWriteStream` back-pressure instead of spinning.
     */
    private function writeToMaster(string $bytes): void
    {
        $toWrite = $this->pendingStdin . $bytes;
        $this->pendingStdin = '';

        $written = 0;
        $len = \strlen($toWrite);
        while ($written < $len) {
            $n = $this->master->write(\substr($toWrite, $written));
            if ($n <= 0) {
                $this->pendingStdin = \substr($toWrite, $written);
                if (!$this->masterWriteAttached) {
                    $this->masterWriteAttached = true;
                    $this->loop->addWriteStream($this->masterStream, fn () => $this->guarded(fn () => $this->onMasterWritable()));
                }
                // Flow control propagates upstream: stop pulling stdin while
                // the master owes bytes.
                $this->pauseStdinRead();
                break;
            }
            $written += $n;
        }

        // Recorder tap AFTER the write, same rationale as PosixPump: the
        // cassette must only carry bytes the child actually saw.
        if ($this->opts->recorder !== null && $written > 0) {
            $this->opts->recorder->recordInputBytes(\substr($toWrite, 0, $written));
        }
    }

    private function onMasterWritable(): void
    {
        if (!$this->running || $this->pendingStdin === '') {
            $this->detachMasterWrite();
            $this->resumeStdinRead();
            return;
        }
        $pending = $this->pendingStdin;
        $this->pendingStdin = '';
        $this->writeToMaster($pending);
        if ($this->pendingStdin === '') {
            $this->detachMasterWrite();
            // The park drained: stdin may be pulled again.
            $this->resumeStdinRead();
        }
    }

    /**
     * Un-register the stdin read watcher while a master-write remainder is
     * parked. Idempotent; a no-op once stdin EOFed (stream already gone).
     */
    private function pauseStdinRead(): void
    {
        if (!$this->stdinReadAttached || $this->stdinStream === null) {
            return;
        }
        $this->loop->removeReadStream($this->stdinStream);
        $this->stdinReadAttached = false;
    }

    /**
     * Re-arm the stdin read watcher after the park drains — the counterpart
     * of {@see pauseStdinRead()}, mirroring resumeMasterRead() on the sink
     * side. A no-op when stdin is not (or no longer) being pumped.
     */
    private function resumeStdinRead(): void
    {
        if ($this->stdinReadAttached || $this->stdinStream === null || !$this->running) {
            return;
        }
        $this->loop->addReadStream($this->stdinStream, fn () => $this->guarded(fn () => $this->onStdinReadable()));
        $this->stdinReadAttached = true;
    }

    private function attachSinkWrite(): void
    {
        if ($this->sinkWriteAttached || $this->stdoutStream === null) {
            return;
        }
        $this->sinkWriteAttached = true;
        $this->loop->addWriteStream($this->stdoutStream, fn () => $this->guarded(fn () => $this->onSinkWritable()));
    }

    private function detachSinkWrite(): void
    {
        if (!$this->sinkWriteAttached) {
            return;
        }
        $this->sinkWriteAttached = false;
        if ($this->stdoutStream !== null) {
            $this->loop->removeWriteStream($this->stdoutStream);
        }
    }

    /**
     * Back-pressure: while the sink remainder is owed, master reads are
     * held (watcher removed) so memory stays bounded by one chunk.
     */
    private function holdMasterRead(): void
    {
        if ($this->masterReadHeld || !$this->running) {
            return;
        }
        $this->masterReadHeld = true;
        $this->loop->removeReadStream($this->masterStream);
    }

    private function resumeMasterRead(): void
    {
        if (!$this->masterReadHeld) {
            return;
        }
        $this->masterReadHeld = false;
        if ($this->running) {
            $this->loop->addReadStream($this->masterStream, fn () => $this->guarded(fn () => $this->onMasterReadable()));
        }
    }

    private function onSinkWritable(): void
    {
        if (!$this->running || $this->pendingSink === '') {
            $this->detachSinkWrite();
            $this->resumeMasterRead();
            return;
        }
        $written = $this->stdoutStream === null ? false : @\fwrite($this->stdoutStream, $this->pendingSink);
        if ($written === false) {
            $this->droppedBytes += \strlen($this->pendingSink);
            $this->pendingSink = '';
            $this->detachSinkWrite();
            $this->finish();
            return;
        }
        if ($written > 0) {
            $this->pendingSink = (string) \substr($this->pendingSink, $written);
            $this->restartEofGraceOnOutput();
        }
        if ($this->pendingSink === '') {
            $this->detachSinkWrite();
            $this->resumeMasterRead();
        }
    }

    private function detachMasterWrite(): void
    {
        if ($this->masterWriteAttached) {
            $this->loop->removeWriteStream($this->masterStream);
            $this->masterWriteAttached = false;
        }
    }

    /**
     * Periodic housekeeping tick — the async analogue of the sync pump's
     * `stream_select` timeout branch: child-exit poll first, then
     * onIdle / resize detection when no I/O happened since
     * the previous tick.
     */
    private function onPollTick(): void
    {
        if (!$this->running) {
            return;
        }

        // The async analogue of PosixPump's loop-head drain: the
        // consumer's SignalForwarder handler only raises a flag
        // (sugar-pty-009), so this tick applies the coalesced resize.
        SignalForwarder::drainResizes();

        // Caller-bound: opt-in deadline checked once per poll tick
        // (cadence = selectTimeoutUs, so overshoot is at most one tick).
        // Expiry funnels through finish() — the same teardown every other
        // exit path uses, so the loop registrations can never leak — and
        // resolves with the live-child contract (-1): the bound hands
        // control back, it does not kill anything.
        if ($this->pumpDeadlineAt !== null && \microtime(true) >= $this->pumpDeadlineAt) {
            $this->finish();
            return;
        }

        if ($this->child !== null && !$this->flushing && $this->child->exited()) {
            $this->flushing = true;
            $this->flushDeadlineAt = \microtime(true) + $this->opts->flushDeadlineSec;
            // Child is gone: stop forwarding stdin, cancel any pending
            // stdin-EOF grace, and bound the tail drain by the flush
            // deadline (mirrors PosixPump::flushMaster()).
            if ($this->stdinStream !== null) {
                $this->loop->removeReadStream($this->stdinStream);
                $this->stdinStream = null;
            }
            if ($this->deadlineTimer !== null) {
                $this->loop->cancelTimer($this->deadlineTimer);
            }
            $this->deadlineTimer = $this->loop->addTimer(
                $this->opts->flushDeadlineSec,
                fn () => $this->finish(),
            );
            if ($this->opts->onChildExit !== null) {
                // null code = reaped by an external waitpid: report the
                // unknown (-1), never a fabricated clean exit (PTY-05).
                ($this->opts->onChildExit)($this->child->exitCode() ?? -1);
            }
            return;
        }

        if ($this->sawIo) {
            $this->sawIo = false;
            return;
        }

        if ($this->opts->onIdle !== null) {
            ($this->opts->onIdle)();
        }
        if ($this->opts->onResize !== null && $this->lastKnownCols !== 0) {
            try {
                $current = $this->master->size();
                if ($current['cols'] !== $this->lastKnownCols || $current['rows'] !== $this->lastKnownRows) {
                    ($this->opts->onResize)((int) $current['cols'], (int) $current['rows']);
                    $this->lastKnownCols = $current['cols'];
                    $this->lastKnownRows = $current['rows'];
                }
            } catch (\Throwable) {
                // size() can fail; guard silently.
            }
        }
    }

    /**
     * Run a loop callback under the teardown guard. A throwable escaping
     * a handler would otherwise reach ReactPHP's rethrow path, which
     * abandons run() WITHOUT any cleanup of this pump's watchers — every
     * stream and timer stays registered on the loop, the co-tenants never
     * get their loop back, and the start() Deferred settles never. Every
     * handle callback registers through guarded() instead (the resize leg
     * of onPollTick already did this by hand for the same reason).
     */
    private function guarded(\Closure $handler): void
    {
        if (!$this->running) {
            return;
        }
        try {
            $handler();
        } catch (\Throwable $e) {
            $this->fail($e);
        }
    }

    /**
     * Latch the escaping throwable and funnel the pump through the full
     * teardown so the promise rejects with the real cause and the loop is
     * handed back empty.
     */
    private function fail(\Throwable $e): void
    {
        $this->loopFailure = $e;
        if ($this->running) {
            $this->finish();
            return;
        }
        // finish() itself threw mid-teardown (running already false, the
        // promise still unsettled): settle it — a caller must never await
        // a pump that cannot die.
        if ($this->deferred !== null) {
            $deferred = $this->deferred;
            $this->deferred = null;
            $deferred->reject($this->failureForPromise());
        }
    }

    private function failureForPromise(): PtyException
    {
        $failure = $this->loopFailure;
        \assert($failure !== null);

        return $failure instanceof PtyException
            ? $failure
            : new PtyException('ReactPump aborted inside a loop callback: ' . $failure->getMessage(), 0, $failure);
    }

    /**
     * Tear down every loop registration and settle the promise. All
     * exit paths funnel here so a stopped/finished pump can never leak
     * a read stream, write stream, or timer into the loop. A callback
     * that threw mid-loop (see {@see fail()}) rejects with the cause
     * instead of resolving with the exit-code contract.
     */
    private function finish(): void
    {
        if (!$this->running) {
            return;
        }
        $this->running = false;

        $this->loop->removeReadStream($this->masterStream);
        if ($this->stdinStream !== null) {
            $this->loop->removeReadStream($this->stdinStream);
            $this->stdinStream = null;
        }
        $this->stdinReadAttached = false;
        $this->detachMasterWrite();
        $this->detachSinkWrite();
        if ($this->pendingSink !== '' && $this->stdoutStream !== null) {
            // Last bounded delivery of the owed remainder, the same window
            // PosixPump::run() gives its drain: a slow reader still gets
            // flushDeadlineSec to take it (an already-spent post-exit window
            // leaves one attempt). What STILL does not fit is dropped and
            // counted, never carried into the next run().
            $left = BoundedSinkFlush::flush(
                $this->stdoutStream,
                $this->pendingSink,
                $this->flushDeadlineAt ?? \microtime(true) + $this->opts->flushDeadlineSec,
            );
            $this->droppedBytes += \strlen($left);
            $this->pendingSink = '';
        }
        $this->masterReadHeld = false;
        if ($this->masterWasBlocking !== null) {
            @\stream_set_blocking($this->masterStream, $this->masterWasBlocking);
            $this->masterWasBlocking = null;
        }
        if ($this->stdinWasBlocking !== null && \is_resource($this->stdinStreamOrig)) {
            @\stream_set_blocking($this->stdinStreamOrig, $this->stdinWasBlocking);
        }
        $this->stdinWasBlocking = null;
        $this->stdinStreamOrig = null;
        if ($this->pollTimer !== null) {
            $this->loop->cancelTimer($this->pollTimer);
            $this->pollTimer = null;
        }
        if ($this->deadlineTimer !== null) {
            $this->loop->cancelTimer($this->deadlineTimer);
            $this->deadlineTimer = null;
        }

        if ($this->loopFailure !== null) {
            // A callback threw: the exit-code probe may itself be the thing
            // that broke, so skip it and settle with the cause.
            $deferred = $this->deferred;
            $this->deferred = null;
            $deferred?->reject($this->failureForPromise());
            $this->loopFailure = null;
            return;
        }

        if ($this->child === null) {
            $result = 0;
        } elseif ($this->child->exited()) {
            // exited-but-null = external reap won the race; the promise
            // carries the unknown (-1), matching PosixPump (PTY-05).
            $result = $this->child->exitCode() ?? -1;
        } else {
            $result = -1;
        }

        $deferred = $this->deferred;
        $this->deferred = null;
        $deferred?->resolve($result);
    }
}
