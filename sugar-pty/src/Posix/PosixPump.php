<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Posix;

use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\Contract\Pump as PumpContract;
use SugarCraft\Pty\Exception\PumpDeadlineExceededException;
use SugarCraft\Pty\Lang;
use SugarCraft\Pty\PumpOptions;
use SugarCraft\Pty\SignalForwarder;

/**
 * Byte pump that forwards stdin ↔ master PTY with back-pressure,
 * EOF grace, and optional idle / resize / child-exit callbacks.
 *
 * For Go parity this mirrors the pump leg of bubbletea's pty-driven
 * event loop; there is no upstream type named Pump.
 * Extracted from {@see \SugarCraft\SshServer\Transport\InProcessTransport}.
 *
 * @see creack/pty.Pump
 * @see portable-pty.Pump
 *
 * ## Caller-bounding contract
 *
 * A loop built on this pump carries no internal deadline; callers MUST
 * bound it. The exit conditions are all EVENT-driven — child exit, STDOUT
 * EPIPE, STDIN EOF + grace expiry — so a live-but-silent child paired with
 * an open, silent STDIN keeps the loop spinning forever. That is deliberate:
 * an interactive PTY session has no legitimate total runtime, and a
 * wall-clock baked into the pump would kill healthy sessions. The caller
 * owns the bound, and has four mechanisms:
 *
 * - run()'s `$exitDeadlineSec` — the bound for a caller that wants the
 *   child's whole output: the run lasts until the child exits, draining the
 *   master the entire time, and throws a typed
 *   {@see PumpDeadlineExceededException} if the child is still alive when it
 *   lapses. Fails loudly instead of hanging; nothing is killed.
 * - {@see PumpOptions::$pumpDeadlineUs} — opt-in per-iteration bound; on
 *   expiry the loop returns as if any other condition fired (child alive →
 *   run() answers -1; nothing is killed, no state destroyed).
 * - an {@see PumpOptions::$onIdle} callback that flips a caller flag and
 *   kills the child (the kill trips the child-exit condition).
 * - a supervisor process bounding the whole run (test-suite pattern:
 *   `sugar-pty/tests/Support/HangWatchdog` — inside the process a pump
 *   test can only hang, never fail).
 *
 * The same contract binds {@see MultiPump::run()} (which takes a resumable
 * `$pumpDeadlineUs` bound and an `$exitDeadlineSec` that throws the same
 * typed exception) and the {@see ReactPump} promise (bound by
 * `stop()`/cancellation, or by the same `$pumpDeadlineUs` option).
 *
 * ## Draining a live child
 *
 * A child that is still writing is never cut off by the stdin-EOF grace: the
 * grace window measures how long the child has been SILENT since stdin
 * closed, and every chunk read from the master or taken by STDOUT restarts
 * it. While STDOUT still owes bytes the master is not read, so the grace
 * cannot lapse then: a stalled reader is back-pressure, not silence. Before, it was
 * measured from the EOF itself, so a child mid-output (`seq 100000` with
 * stdin on /dev/null) lost its reader after the grace and the flush window,
 * the kernel's PTY buffer filled, and the child blocked in a tty write that
 * nobody would ever drain; a caller that then waited on the child hung with
 * it. A silent child (`sleep 5` ignoring VEOF) still ends the run at the
 * grace, as the kill-on-stdin-EOF supervisors rely on. A child that never
 * stops writing (`yes`) keeps the run going until it exits or a caller bound
 * fires, so a supervisor that must end the session at the grace however
 * chatty the child is sets {@see PumpOptions::$outputRestartsEofGrace} to
 * false ({@see PumpOptions::sshDefault()} does): the grace then runs from
 * the EOF, as it used to.
 */
final class PosixPump implements PumpContract
{
    /** pumpMasterToStdout(): the master read EOF (no slave fd is open). */
    private const MASTER_AT_EOF = -2;

    /** Buffered stdin bytes not yet written to master (partial-write remainder). */
    private string $pendingStdin = '';

    /**
     * Bytes read from the master that STDOUT has not taken yet (partial
     * fwrite). The mirror of {@see $pendingStdin} on the output side: the
     * loop stops reading the master while this is non-empty (back-pressure
     * instead of an unbounded in-RAM remainder) and re-arms on writability.
     */
    private string $pendingSink = '';

    /**
     * Bytes the last {@see run()} read from the master but could not deliver
     * to STDOUT: the remainder still owed when the bounded drain hit its
     * deadline, or a chunk refused by a write error (EPIPE). Reset by every
     * run(). Read it through {@see droppedBytes()}.
     */
    private int $droppedBytes = 0;

    /**
     * Bytes the current {@see run()} has read from the master, reported by
     * {@see PumpDeadlineExceededException} so a deadline failure says how far
     * the child got. Reset by every run().
     */
    private int $readBytes = 0;

    /**
     * How many bytes the most recent {@see run()} read from the master and
     * then had to drop instead of delivering to STDOUT.
     *
     * The drain after the pump loop is bounded by
     * {@see PumpOptions::$flushDeadlineSec}: a sink that stops taking bytes
     * no longer holds run() hostage, and whatever it still owes at the
     * deadline is dropped and counted here. A write error (the reader is
     * gone) drops the refused chunk the same way. Every byte read from the
     * master is either delivered or counted, so with a recorder attached,
     * recorded output = delivered + droppedBytes(). Zero after a run that
     * delivered everything; reset at the start of each run().
     *
     * Original work: no upstream counterpart.
     */
    public function droppedBytes(): int
    {
        return $this->droppedBytes;
    }

    /**
     * Run the byte pump until pump conditions trigger: child exits,
     * STDOUT hits EPIPE, or STDIN reaches EOF and the post-EOF grace
     * window elapses.
     *
     * Does NOT block on {@see Child::wait()} when the child is still
     * alive — the caller is responsible for cleanup (kill / PTY close)
     * and the final wait() call. This keeps the supervisor in
     * sugar-ssh-server::InProcessTransport in control of the kill-on-stdin-
     * EOF policy: a long-running child (e.g. `/bin/sleep 5`) that
     * doesn't react to VEOF gets SIGHUP'd by the caller, not blocked
     * on inside the pump.
     *
     * @param MasterPty            $master
     * @param resource              $stdinStream  PHP stream resource (e.g. STDIN)
     * @param resource              $stdoutStream PHP stream resource (e.g. STDOUT)
     * @param Child|null            $child        null when no child to monitor (stdin→master only)
     * @param PumpOptions           $opts         pump configuration
     * @return int  the child's exit code if it has already exited
     *              by the time the pump returns; 0 if there is no
     *              child to monitor (stdin→master only); -1 if a
     *              child was supplied but is still running (caller
     *              must kill + wait()).
     *
     * Carries no internal deadline unless `$exitDeadlineSec` is given;
     * callers MUST bound — see the class docblock "Caller-bounding contract
     * ". When {@see PumpOptions::$pumpDeadlineUs} is set it acts as a
     * fourth, caller-supplied exit condition checked once per loop
     * iteration; expiry never kills the child and never closes the master.
     *
     * `$exitDeadlineSec` asks for the child's whole run instead: the stdin-EOF
     * grace no longer ends the loop while the child is alive, so the master
     * is drained until the child exits, and then the usual bounded flush
     * runs. If the child is still alive when the deadline lapses, the tail
     * produced so far is flushed, the stream modes are restored, and
     * {@see PumpDeadlineExceededException} is thrown. The child is left
     * running for the caller to kill and reap. EPIPE on STDOUT and an
     * earlier `pumpDeadlineUs` still end the run normally (-1 for a live
     * child).
     *
     * @param float|null $exitDeadlineSec seconds the child has to exit, from
     *                                    the start of this call; needs a
     *                                    child; null = no exit deadline
     *
     * @throws PumpDeadlineExceededException the child outlived `$exitDeadlineSec`
     * @throws \InvalidArgumentException     `$exitDeadlineSec` is not a finite
     *                                       number > 0, or there is no child
     *
     * @see portable-pty.Pump.Run()
     */
    public function run(
        MasterPty $master,
        $stdinStream,
        $stdoutStream,
        ?Child $child = null,
        ?PumpOptions $opts = null,
        ?float $exitDeadlineSec = null,
    ): int {
        if ($exitDeadlineSec !== null) {
            if ($child === null) {
                throw new \InvalidArgumentException(Lang::t('pump.exit_deadline_no_child'));
            }
            if (!\is_finite($exitDeadlineSec) || $exitDeadlineSec <= 0.0) {
                throw new \InvalidArgumentException(Lang::t('pump.exit_deadline_invalid', [
                    'value' => \var_export($exitDeadlineSec, true),
                ]));
            }
        }
        $opts ??= new PumpOptions();
        $startedAt = \microtime(true);
        $exitDeadlineAt = $exitDeadlineSec === null ? null : $startedAt + $exitDeadlineSec;
        // A remainder parked by a previous run() on this instance belongs to
        // that run's master, never this one.
        $this->pendingStdin = '';
        $this->pendingSink = '';
        $this->droppedBytes = 0;
        $this->readBytes = 0;

        // Non-blocking mode is CALLER state on caller-owned streams: the
        // pump borrows it for the duration of one run() and hands it back,
        // so a stream the pump touched is not silently left in a mode the
        // caller never chose.
        $masterStream = $master->stream();
        $masterWasBlocking = (bool) (\stream_get_meta_data($masterStream)['blocked'] ?? true);
        $stdinWasBlocking = (bool) (\stream_get_meta_data($stdinStream)['blocked'] ?? true);
        $stdoutWasBlocking = \is_resource($stdoutStream)
            && (bool) (\stream_get_meta_data($stdoutStream)['blocked'] ?? true);
        \stream_set_blocking($masterStream, false);
        \stream_set_blocking($stdinStream, false);

        // One deadline bounds the whole drain: the post-loop master read AND
        // the final delivery of whatever STDOUT still owes. Null until the
        // drain starts (an exception out of pump() skips straight to the
        // final delivery, which then gets a window of its own).
        $drainDeadline = null;
        $exitDeadlineLapsed = false;
        try {
            $exitDeadlineLapsed = $this->pump($master, $stdinStream, $stdoutStream, $child, $opts, $exitDeadlineAt);
            $drainDeadline = \microtime(true) + $opts->flushDeadlineSec;
            // The drain borrows STDOUT in non-blocking mode: a blocking
            // fwrite to a stalled reader would sit past the deadline, which
            // is exactly the unbounded flush this phase must not have.
            if ($stdoutWasBlocking) {
                @\stream_set_blocking($stdoutStream, false);
            }
            $this->flushMaster($master, $stdoutStream, $child, $opts, $drainDeadline);
        } finally {
            @\stream_set_blocking($masterStream, $masterWasBlocking);
            @\stream_set_blocking($stdinStream, $stdinWasBlocking);
            if ($this->pendingSink !== '') {
                // Last bounded delivery of the owed remainder; what STILL
                // does not fit by the deadline is dropped and counted, never
                // carried into the next run().
                $left = BoundedSinkFlush::flush(
                    $stdoutStream,
                    $this->pendingSink,
                    $drainDeadline ?? \microtime(true) + $opts->flushDeadlineSec,
                );
                $this->droppedBytes += \strlen($left);
                $this->pendingSink = '';
            }
            if ($stdoutWasBlocking && \is_resource($stdoutStream)) {
                @\stream_set_blocking($stdoutStream, true);
            }
        }

        if ($child === null) {
            return 0;
        }
        if ($exitDeadlineLapsed && $exitDeadlineSec !== null) {
            throw PumpDeadlineExceededException::forChild(
                $exitDeadlineSec,
                \microtime(true) - $startedAt,
                $this->readBytes,
                !$child->exited(),
            );
        }
        if ($child->exited()) {
            // exited() with a null code means the status died in someone
            // else's waitpid (Contract\Child::exitCode()'s documented null
            // leg). -1 = "not observed", the same unknown the still-running
            // leg reports; a 0 here would fabricate a clean exit.
            return $child->exitCode() ?? -1;
        }
        return -1;
    }

    /**
     * Inner pump loop. Exits when:
     *  - child exits,
     *  - STDOUT hits EPIPE (peer closed read end),
     *  - STDIN reached EOF AND the post-EOF grace window expired with no
     *    progress (child got VEOF + had stdinEofGraceSec to notice; the
     *    caller then kills it). Progress restarts the window: a chunk read
     *    from the master or taken by STDOUT, or a partial write of stdin
     *    bytes or the VEOF still queued behind a full master. So the window
     *    is "grace with no progress", never a cut-off mid-drain or
     *    mid-output. With {@see PumpOptions::$outputRestartsEofGrace} off
     *    only the stdin writes count. Not an exit condition at all when
     *    `$exitDeadlineAt` is set,
     *  - the optional caller-bound {@see PumpOptions::$pumpDeadlineUs}
     *    has lapsed (off by default; the loop itself carries no
     *    internal deadline and would otherwise spin while a silent child
     *    stays alive),
     *  - `$exitDeadlineAt` has lapsed with the child alive; reported by
     *    returning true so run() can throw once the streams are restored.
     *
     * @param resource $stdinStream
     * @param resource $stdoutStream
     * @return bool true when the loop ended because `$exitDeadlineAt` lapsed
     */
    private function pump(
        MasterPty $master,
        $stdinStream,
        $stdoutStream,
        ?Child $child,
        PumpOptions $opts,
        ?float $exitDeadlineAt = null,
    ): bool {
        $masterStream = $master->stream();
        $stdinClosed = false;
        $stdinClosedDeadline = 0.0;
        // VEOF bytes owed to the child once the queued stdin remainder
        // drains. They must follow every data byte, so they are never
        // written while $this->pendingStdin is non-empty.
        $veofOwed = '';
        // Whether output restarts the stdin-EOF grace (PumpOptions::
        // $outputRestartsEofGrace). Off, the grace runs from the EOF and
        // only stdin progress restarts it.
        $outputCounts = $opts->outputRestartsEofGrace;

        // Caller-supplied bound: absolute wall-clock deadline computed
        // once, checked at the top of every iteration. Overshoot is bounded
        // by one select tick (<= selectTimeoutUs). Expiry is an exit
        // condition, NOT a kill: flushMaster still runs so already-produced
        // tail bytes are not lost, and run() reports the live child as -1.
        $pumpDeadlineAt = $opts->pumpDeadlineUs === null
            ? null
            : \microtime(true) + $opts->pumpDeadlineUs / 1_000_000;

        // Track last known PTY size so we can detect resize on idle
        // ticks and fire onResize. This makes onResize work with
        // SignalForwarder-driven resize without requiring a callback
        // from MasterPty itself.
        $lastKnownCols = 0;
        $lastKnownRows = 0;
        if ($opts->onResize !== null) {
            try {
                $initialSize = $master->size();
                $lastKnownCols = $initialSize['cols'];
                $lastKnownRows = $initialSize['rows'];
            } catch (\Throwable) {
                // size() can fail if the FD is not a TTY; guard silently.
            }
        }

        while (true) {
            // The consumer's SignalForwarder handler only raises a flag
            // (sugar-pty-009): this iteration is where the queued resize
            // is actually applied — off the signal-delivery stack, once
            // per storm. Free when nothing is pending.
            SignalForwarder::drainResizes();

            if ($child !== null && $child->exited()) {
                return false;
            }

            if ($pumpDeadlineAt !== null && \microtime(true) >= $pumpDeadlineAt) {
                return false;
            }

            if ($exitDeadlineAt !== null && \microtime(true) >= $exitDeadlineAt) {
                return true;
            }

            // A lapsed grace does not end the run on its own: bytes the child
            // wrote while this loop was busy elsewhere (a slow recorder, a
            // slow sink, a descheduled process) may be waiting in the master,
            // and a child blocked on a full PTY counts as silent only if
            // nothing is there. So poll once without waiting, and leave only
            // if this pass makes no progress (checked at the bottom).
            //
            // Nor does it lapse while STDOUT still owes bytes (when output
            // counts): the master is not read then, so the child's silence
            // is unknown, and a stalled reader is back-pressure, not a child
            // that stopped writing. The grace restarts once the sink drains.
            $graceLapsed = $exitDeadlineAt === null
                && $stdinClosed
                && !($outputCounts && $this->pendingSink !== '')
                && \microtime(true) > $stdinClosedDeadline;
            $progress = false;
            $masterAtEof = false;

            // Back-pressure: while a write remainder is parked, stop reading
            // stdin (it would only grow the remainder) and watch the master
            // for WRITABILITY instead, so the remainder drains on its own.
            // Without the write set the remainder was retried only when stdin
            // next became readable -- a caller that wrote all of its input
            // and closed stdin left the tail undelivered forever.
            $draining = $this->pendingStdin !== '' || $veofOwed !== '';
            if ($this->pendingSink !== '') {
                // stdout clogged: hold off reading the master (and stdin —
                // flow control propagates) and watch the sink only.
                $r = [];
                $w = [$stdoutStream];
            } else {
                $r = ($stdinClosed || $draining) ? [$masterStream] : [$stdinStream, $masterStream];
                $w = $draining ? [$masterStream] : null;
            }
            $e = null;
            $ready = PosixMasterPty::retryOnEintr($r, $w, $e, 0, $graceLapsed ? 0 : $opts->selectTimeoutUs);

            if ($ready === false) {
                // A select FAILURE (not EINTR — retryOnEintr absorbs those)
                // is treated as a stop, not an error channel: the classic
                // cause is EBADF from a stream the caller closed mid-run.
                // run() still flushes and restores modes on this path.
                return false;
            }

            if ($ready === 0) {
                if ($graceLapsed) {
                    return false; // silent for the whole grace window
                }
                if ($opts->onIdle !== null) {
                    ($opts->onIdle)();
                }
                // Detect size change — the loop-head drain above ran
                // SignalForwarder's queued resize work, so master->resize()
                // has already written the new size to the kernel by now and
                // this size() call returns the updated dimensions.
                if ($opts->onResize !== null && $lastKnownCols !== 0) {
                    try {
                        $current = $master->size();
                        if ($current['cols'] !== $lastKnownCols || $current['rows'] !== $lastKnownRows) {
                            ($opts->onResize)((int) $current['cols'], (int) $current['rows']);
                            $lastKnownCols = $current['cols'];
                            $lastKnownRows = $current['rows'];
                        }
                    } catch (\Throwable) {
                        // size() can fail; guard silently.
                    }
                }
                continue;
            }

            if ($w !== null && \in_array($stdoutStream, $w, true) && $this->pendingSink !== '') {
                $written = @\fwrite($stdoutStream, $this->pendingSink);
                if ($written === false) {
                    return false; // EPIPE: the reader is gone
                }
                if ($written > 0) {
                    $this->pendingSink = (string) \substr($this->pendingSink, $written);
                    if ($stdinClosed && $outputCounts) {
                        // Delivery is progress as much as a master read: the
                        // child's output is still moving.
                        $stdinClosedDeadline = \microtime(true) + $opts->stdinEofGraceSec;
                        $progress = true;
                    }
                }
            }

            if ($w !== null && \in_array($masterStream, $w, true)) {
                if ($this->drainPendingStdin($master, $opts) > 0 && $stdinClosed) {
                    $stdinClosedDeadline = \microtime(true) + $opts->stdinEofGraceSec;
                    $progress = true;
                }
                if ($veofOwed !== '' && $this->pendingStdin === '') {
                    $before = \strlen($veofOwed);
                    $veofOwed = $this->writeVeof($masterStream, $veofOwed);
                    if (\strlen($veofOwed) < $before) {
                        $stdinClosedDeadline = \microtime(true) + $opts->stdinEofGraceSec;
                        $progress = true;
                    }
                }
            }

            foreach ($r as $stream) {
                if ($stream === $stdinStream && !$stdinClosed) {
                    if (!$this->pumpStdinToMaster($stdinStream, $master, $opts)) {
                        $stdinClosed = true;
                        $stdinClosedDeadline = \microtime(true) + $opts->stdinEofGraceSec;
                        // VEOF goes out only behind the last data byte.
                        $veofOwed = $this->pendingStdin !== ''
                            ? $opts->veof
                            : $this->writeVeof($masterStream, $opts->veof);
                    }
                } elseif ($stream === $masterStream) {
                    $read = $this->pumpMasterToStdout($master, $stdoutStream, $opts);
                    if ($read === self::MASTER_AT_EOF) {
                        $masterAtEof = true;
                    } elseif ($read < 0) {
                        return false;
                    }
                    if ($read > 0 && $stdinClosed && $outputCounts) {
                        // Output is progress: the child is working, not
                        // ignoring the end of input.
                        $stdinClosedDeadline = \microtime(true) + $opts->stdinEofGraceSec;
                        $progress = true;
                    }
                }
            }

            // The no-wait poll above found nothing to move: the child has
            // been silent for the whole grace window.
            if ($graceLapsed && !$progress) {
                return false;
            }

            // A child that closed its end of the tty but is still alive
            // leaves the master reading EOF (EIO) while select keeps reporting
            // it readable, so the loop would spin a core until the child
            // exits or a deadline lapses. Treat the pass as an idle tick: the
            // child-exit and deadline checks at the top still run every
            // selectTimeoutUs.
            if ($masterAtEof && !$progress) {
                if ($opts->onIdle !== null) {
                    ($opts->onIdle)();
                }
                \usleep($opts->selectTimeoutUs);
            }
        }
    }

    /**
     * Write as much of the parked stdin remainder as the master accepts now.
     *
     * Bytes that land are teed into the recorder exactly as the read path
     * tees them, so the cassette stays consistent with what the child saw.
     *
     * @return int bytes delivered by this call (0 when the master is still full)
     */
    private function drainPendingStdin(MasterPty $master, PumpOptions $opts): int
    {
        $written = 0;
        $total = \strlen($this->pendingStdin);
        while ($written < $total) {
            $n = $master->write(\substr($this->pendingStdin, $written));
            if ($n <= 0) {
                break;
            }
            $written += $n;
        }
        if ($written === 0) {
            return 0;
        }
        if ($opts->recorder !== null) {
            $opts->recorder->recordInputBytes(\substr($this->pendingStdin, 0, $written));
        }
        $this->pendingStdin = (string) \substr($this->pendingStdin, $written);
        return $written;
    }

    /**
     * Deliver (the rest of) the end-of-input sequence. A would-block or short
     * write leaves the remainder owed for the next writable tick; an outright
     * write error (false -- the slave side is gone) abandons it, since no
     * reader remains to receive it.
     *
     * @param resource $masterStream
     * @return string the VEOF bytes still owed ('' once delivered or abandoned)
     */
    private function writeVeof($masterStream, string $veof): string
    {
        if ($veof === '') {
            return '';
        }
        $n = @\fwrite($masterStream, $veof);
        if ($n === false) {
            return '';
        }
        return (string) \substr($veof, $n);
    }

    /**
     * Drain remaining bytes from master after the pump loop exits, bounded
     * by `$flushDeadline` (STDOUT is non-blocking for the duration, so no
     * single write can outlast it). A remainder STDOUT still owes when the
     * deadline lapses, or when a write fails, is left in
     * {@see $pendingSink} for run()'s final bounded delivery and drop count.
     *
     * @param resource   $stdoutStream
     * @param float|null $flushDeadline absolute deadline; null = now + flushDeadlineSec
     */
    private function flushMaster(
        MasterPty $master,
        $stdoutStream,
        ?Child $child,
        PumpOptions $opts,
        ?float $flushDeadline = null,
    ): void {
        $flushDeadline ??= \microtime(true) + $opts->flushDeadlineSec;
        while (\microtime(true) < $flushDeadline) {
            if ($this->pendingSink !== '') {
                $this->pendingSink = BoundedSinkFlush::flush($stdoutStream, $this->pendingSink, $flushDeadline);
                if ($this->pendingSink !== '') {
                    return; // deadline reached or EPIPE: run() counts the rest
                }
                continue;
            }
            $tail = $master->read($opts->chunkBytes);
            if ($tail === null || $tail === '') {
                // Nothing to drain right now. Only sleep-and-retry while a
                // live child could still emit tail bytes. If there is no
                // child (stdin→master-only pump) or it has already exited,
                // no more output is coming — return immediately instead of
                // burning the whole flushDeadline in 20ms usleep() ticks.
                if ($child === null || $child->exited()) {
                    break;
                }
                \usleep(20_000);
                continue;
            }
            $this->readBytes += \strlen($tail);
            // Tee the tail like the main loop does: a child that exits before
            // the loop's first read hands ALL of its output to this drain.
            if ($opts->recorder !== null) {
                $opts->recorder->recordOutput($tail);
            }
            $written = @\fwrite($stdoutStream, $tail);
            if ($written === false) {
                $this->droppedBytes += \strlen($tail);
                return;
            }
            if ($written < \strlen($tail)) {
                $this->pendingSink = (string) \substr($tail, $written);
            }
        }
    }

    /**
     * @param resource $stdinStream
     * @return bool false if STDIN reached EOF (caller should handle)
     */
    private function pumpStdinToMaster(
        $stdinStream,
        MasterPty $master,
        PumpOptions $opts,
    ): bool {
        $bytes = @\fread($stdinStream, $opts->chunkBytes);
        if ($bytes === false || $bytes === '') {
            if (\feof($stdinStream)) {
                return false;
            }
            return true;
        }

        // Prepend any buffered remainder from a prior partial write.
        $toWrite = $this->pendingStdin . $bytes;
        $this->pendingStdin = '';

        // Flush loop: handle short writes by looping until all bytes are accepted.
        $written = 0;
        while ($written < \strlen($toWrite)) {
            $n = $master->write(\substr($toWrite, $written));
            if ($n <= 0) {
                // Would-block or error — buffer remainder for next iteration.
                $this->pendingStdin = \substr($toWrite, $written);
                break;
            }
            $written += $n;
        }

        // Recorder tap: tee stdin bytes into the recorder after
        // they've been written to master so a write failure leaves the
        // cassette consistent with what the child actually saw. Zero
        // overhead when recorder is null (single null-check per chunk).
        if ($opts->recorder !== null && $written > 0) {
            $opts->recorder->recordInputBytes(\substr($toWrite, 0, $written));
        }
        return true;
    }

    /**
     * @param resource $stdoutStream
     * @return int bytes read from the master (0 when nothing was there),
     *             -1 if STDOUT hit EPIPE (caller should exit pump), or
     *             {@see self::MASTER_AT_EOF} when the master read EOF
     */
    private function pumpMasterToStdout(
        MasterPty $master,
        $stdoutStream,
        PumpOptions $opts,
    ): int {
        $bytes = $master->read($opts->chunkBytes);
        if ($bytes === '') {
            return self::MASTER_AT_EOF;
        }
        if ($bytes === null) {
            return 0;
        }
        $this->readBytes += \strlen($bytes);
        // Recorder tap: record output BEFORE the fwrite to stdout
        // so a partial-write at exit doesn't leave the cassette ahead
        // of what the terminal actually saw — better to over-record
        // than to under-record (a torn frame still replays as bytes;
        // a missing chunk replays as a hole).
        if ($opts->recorder !== null) {
            $opts->recorder->recordOutput($bytes);
        }
        $written = @\fwrite($stdoutStream, $bytes);
        if ($written === false) {
            $this->droppedBytes += \strlen($bytes);
            return -1; // EPIPE: the reader is gone
        }
        if ($written < \strlen($bytes)) {
            // Short write: the remainder is OWED, not lost. Back-pressure
            // (empty $r, stdout in $w) keeps it bounded until the sink
            // catches up.
            $this->pendingSink = (string) \substr($bytes, $written);
        }
        return \strlen($bytes);
    }

    // Design note — SIGWINCH detection lives in the consumer:
    //
    // Real terminal-resize events are detected and propagated by the
    // consumer's {@see SignalForwarder::attachSigwinch} wiring. Its
    // handler only flags the resize (sugar-pty-009); the dimensions are
    // piped into `MasterPty::resize()` by {@see SignalForwarder::drainResizes()},
    // which this loop calls at the head of every iteration — so the
    // resize work never runs on the signal-delivery stack, and a storm
    // of signals costs one apply. The pump loop fires
    // {@see PumpOptions::$onIdle} on every idle tick — that is the
    // correct hook for keepalive / polling, not `onResize`. The pump
    // itself is reusable outside interactive-session contexts (e.g.
    // piping a non-tty command into a recording).
}
