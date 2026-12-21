<?php

declare(strict_types=1);

namespace SugarCraft\Pty;

use SugarCraft\Core\Concerns\Mutable;

/**
 * Readonly value object holding pump configuration for the PTY byte pump.
 *
 * For Go parity this mirrors the options object of bubbletea's
 * pty-driven event loop; there is no upstream type named PumpOptions.
 *
 * Defaults are pulled verbatim from the SSH-tested values in
 * InProcessTransport so there is zero behavioural drift on migration.
 * Those values live INLINE in InProcessTransport — it names no
 * constants — so the per-option notes below cite the class, never a
 * fabricated constant symbol (sugar-pty-028).
 */
final class PumpOptions
{
    use Mutable;

    /** Bytes per fread/fwrite chunk in the pump loop. */
    public const DEFAULT_CHUNK_BYTES = 4096;

    /**
     * stream_select poll interval — 50 ms keeps CPU near zero on idle
     * while staying snappy under typing-rate I/O.
     *
     * The inline select deadline of sugar-ssh-server's
     * InProcessTransport became DEFAULT_SELECT_TIMEOUT_US here.
     */
    public const DEFAULT_SELECT_TIMEOUT_US = 50000;

    /**
     * Final-flush window after the pump loop exits, before closing
     * the PTY. Drains any tail bytes the kernel buffered on the master
     * after the child exited or stdin EOF'd.
     *
     * {@see \SugarCraft\Pty\Posix\PosixPump} bounds its whole drain by
     * this window, including the final delivery of bytes STDOUT still owes:
     * what the sink has not taken when it lapses is dropped and counted in
     * {@see \SugarCraft\Pty\Posix\PosixPump::droppedBytes()}.
     *
     * The inline post-loop flush window of sugar-ssh-server's
     * InProcessTransport became DEFAULT_FLUSH_DEADLINE_SEC here.
     */
    public const DEFAULT_FLUSH_DEADLINE_SEC = 0.5;

    /**
     * Grace window after STDIN EOF for the child to notice (via VEOF /
     * SIGHUP) and exit on its own before the pump hands the live child
     * back to the caller to kill. 300 ms is comfortable for shells / cat /
     * well-behaved children; daemon-style children (sleep, non-tty-aware
     * loops) are handed back at the deadline. By default the window
     * measures the child's SILENCE: every chunk read from the master, and
     * every chunk STDOUT takes, restarts it, so a child still writing is
     * never cut off mid-output. {@see $outputRestartsEofGrace} = false
     * measures it from the EOF instead (the SSH kill-on-stdin-EOF policy).
     *
     * The inline stdin-EOF grace of sugar-ssh-server's
     * InProcessTransport became DEFAULT_STDIN_EOF_GRACE_SEC here.
     */
    public const DEFAULT_STDIN_EOF_GRACE_SEC = 0.3;

    /**
     * VEOF char (Ctrl+D, 0x04). In cooked-mode PTY this signals EOF
     * on the slave's stdin to the inner child.
     *
     * The inline VEOF byte of sugar-ssh-server's InProcessTransport
     * became DEFAULT_VEOF here.
     */
    public const DEFAULT_VEOF = "\x04";

    /** @param int<1, max> bytes per read from stdin/master */
    public readonly int $chunkBytes;

    /** @param int<1, max> stream_select timeout in microseconds */
    public readonly int $selectTimeoutUs;

    /** @param float<0, max> bound on the post-loop drain, final STDOUT delivery included */
    public readonly float $flushDeadlineSec;

    /** @param float<0, max> grace period after stdin closes before stopping pump */
    public readonly float $stdinEofGraceSec;

    /** VEOF character for isatty detection */
    public readonly string $veof;

    /**
     * OPTIONAL caller-bound for the pump loop, microseconds measured from the
     * moment the loop starts. Null (the default) means NO bound — the
     * pump-family contract: a loop built on {@see \SugarCraft\Pty\Posix\PosixPump::run()},
     * {@see \SugarCraft\Pty\Posix\MultiPump::run()} or the ReactPump promise
     * carries no internal deadline; callers MUST bound.
     *
     * When set, the deadline is checked once per loop iteration (PosixPump /
     * ReactPump poll tick), so the loop returns control at most one
     * `selectTimeoutUs` tick late. Expiry is an EXIT CONDITION, not a kill:
     * the child keeps running, the master stays open, the pump instance
     * keeps its buffers — exactly like the stdin-EOF grace expiry, the
     * caller inspects the return contract (-1 = still-running) and decides.
     *
     * The bound exists for non-interactive consumers (supervisors,
     * harnesses, batch record/replay); an interactive PTY session has no
     * legitimate total deadline and must leave this null.
     *
     * @param int<1, max>|null microseconds from loop start; null = unbounded
     */
    public readonly ?int $pumpDeadlineUs;

    /**
     * Called on each idle tick (stream_select returned 0). Use for
     * keepalive, polling, or any periodic housekeeping. Distinct from
     * {@see onResize}: the resize signal itself is consumed by the
     * consumer's {@see SignalForwarder}, and onResize only reports the
     * resulting size change observed on this same tick — it is a polled
     * observer riding the idle loop, never a signal hook.
     *
     * @var (\Closure(): void)|null
     */
    public readonly \Closure|null $onIdle;

    /**
     * Called with new dimensions (cols, rows) when the pump OBSERVES a
     * size change on an idle tick — PosixPump/ReactPump poll
     * {@see MasterPty::size()} between reads. It is a size-diff
     * observer, not a signal hook: the signal itself is consumed by the
     * consumer's SignalForwarder, and a session that opened at 0x0
     * (lastKnownCols === 0) never fires it until a size is established.
     * MultiPump::tick() does not deliver it at all.
     *
     * Since sugar-pty-009 the SignalForwarder handler only flags a
     * pending resize and the pump tick performs it through
     * {@see \SugarCraft\Pty\SignalForwarder::drainResizes()}, so the
     * change this hook observes was written by the loop, never by a
     * signal-delivery stack.
     * Null when no callback is registered.
     *
     * (PTY-18: was `onSigwinch` — the old name promised a signal it
     * never receives. The deprecated `onSigwinch` alias was removed in
     * P1-8e; register this hook with {@see withOnResize()}.)
     *
     * @var (\Closure(int, int): void)|null
     */
    public readonly \Closure|null $onResize;

    /**
     * Called when the child process exits.
     * Null when no callback is registered.
     *
     * @var (\Closure(int): void)|null
     */
    public readonly \Closure|null $onChildExit;

    /**
     * Optional tee target for stdin / master-output / resize events
     * so a higher-level CLI (candy-vcr's RecordCommand, debug taps,
     * crash bundlers) can capture a real PTY session without changing
     * pump semantics.
     *
     * Null = no recording overhead — every recorder call in
     * {@see \SugarCraft\Pty\Posix\PosixPump} is guarded behind a null
     * check so the pump loop is byte-identical to the pre-recorder
     * path when this is unset.
     *
     * `PosixPump` tees stdin and master-output bytes through it; the
     * `candy-vcr record` CLI consumes the cassettes it writes.
     *
     * @see \SugarCraft\Core\Recorder  the interface contract.
     */
    public readonly ?\SugarCraft\Core\Recorder $recorder;

    /**
     * Whether output counts as progress for the stdin-EOF grace.
     *
     * True (the default): the grace measures how long the child has been
     * silent. A chunk read from the master, or taken by a back-pressured
     * STDOUT, restarts it, and the grace cannot lapse while STDOUT still
     * owes bytes (the master is not read then, so silence is unknown). A
     * child that is still writing is drained to the end instead of being
     * left blocked on a full PTY. A child that never stops writing (`yes`)
     * then keeps the run going until it exits, EPIPE, or a caller bound
     * fires.
     *
     * False: the grace runs from the EOF and only stdin progress (a queued
     * remainder or the VEOF reaching the master) restarts it, so the run
     * ends at the grace however chatty the child is. That is the
     * kill-on-stdin-EOF policy {@see sshDefault()} keeps for
     * sugar-ssh-server, whose session pump has no other bound unless the
     * context carries a deadline.
     */
    public readonly bool $outputRestartsEofGrace;

    /**
     * @param int<1, max>                    $chunkBytes
     * @param int<1, max>                    $selectTimeoutUs
     * @param float<0, max>                  $flushDeadlineSec
     * @param float<0, max>                  $stdinEofGraceSec
     * @param null                          $removedKeepalive reserved slot, must stay null (see below)
     * @param (\Closure(): void)|null       $onIdle
     * @param (\Closure(int, int): void)|null $onResize
     * @param (\Closure(int): void)|null     $onChildExit
     * @param \SugarCraft\Core\Recorder|null $recorder
     * @param int<1, max>|null               $pumpDeadlineUs
     * @param null                          $removedOnSigwinch reserved slot, must stay null (see below)
     * @param bool                           $outputRestartsEofGrace
     *
     * `$removedKeepalive` holds the sixth slot the removed keepalive hook
     * used (P1-8e). Dropping the slot outright would shift onIdle,
     * onResize, onChildExit and the rest one place left, silently
     * rebinding a positional caller's closures to the wrong hook. Typed
     * `null`, the slot keeps a positional `null` binding as before and
     * turns a positional closure into a TypeError; register an idle
     * hook through `$onIdle` instead.
     *
     * `$removedOnSigwinch` holds the twelfth slot the removed
     * onSigwinch alias used, for the same reason: PHP silently drops an
     * extra positional argument to a user function, so without the slot a
     * positional resize closure there would be discarded and never fire.
     * Typed `null`, it turns that closure into a TypeError; register the
     * resize hook through `$onResize` instead.
     */
    public function __construct(
        int $chunkBytes = self::DEFAULT_CHUNK_BYTES,
        int $selectTimeoutUs = self::DEFAULT_SELECT_TIMEOUT_US,
        float $flushDeadlineSec = self::DEFAULT_FLUSH_DEADLINE_SEC,
        float $stdinEofGraceSec = self::DEFAULT_STDIN_EOF_GRACE_SEC,
        string $veof = self::DEFAULT_VEOF,
        null $removedKeepalive = null,
        ?\Closure $onIdle = null,
        ?\Closure $onResize = null,
        ?\Closure $onChildExit = null,
        ?\SugarCraft\Core\Recorder $recorder = null,
        ?int $pumpDeadlineUs = null,
        null $removedOnSigwinch = null,
        bool $outputRestartsEofGrace = true,
    ) {
        if ($pumpDeadlineUs !== null && $pumpDeadlineUs <= 0) {
            throw new \InvalidArgumentException(
                "pumpDeadlineUs must be > 0 or null (unbounded); got {$pumpDeadlineUs}"
            );
        }
        if ($chunkBytes < 1) {
            throw new \InvalidArgumentException("chunkBytes must be >= 1; got {$chunkBytes}");
        }
        if ($selectTimeoutUs < 1) {
            throw new \InvalidArgumentException("selectTimeoutUs must be >= 1; got {$selectTimeoutUs}");
        }
        if ($flushDeadlineSec < 0.0) {
            throw new \InvalidArgumentException("flushDeadlineSec must be >= 0; got {$flushDeadlineSec}");
        }
        if ($stdinEofGraceSec < 0.0) {
            throw new \InvalidArgumentException("stdinEofGraceSec must be >= 0; got {$stdinEofGraceSec}");
        }
        $this->chunkBytes = $chunkBytes;
        $this->selectTimeoutUs = $selectTimeoutUs;
        $this->flushDeadlineSec = $flushDeadlineSec;
        $this->stdinEofGraceSec = $stdinEofGraceSec;
        $this->veof = $veof;
        $this->onIdle = $onIdle;
        $this->onResize = $onResize;
        $this->onChildExit = $onChildExit;
        $this->recorder = $recorder;
        $this->pumpDeadlineUs = $pumpDeadlineUs;
        $this->outputRestartsEofGrace = $outputRestartsEofGrace;
    }

    /**
     * SSH-session-tuned preset — historically the values hardcoded in
     * InProcessTransport. Those values BECAME the class defaults, so every
     * numeric field equals its `DEFAULT_*` constant. The one difference
     * from `new self()` is {@see $outputRestartsEofGrace} = false: an SSH
     * session keeps its kill-on-stdin-EOF policy, so a child that goes on
     * printing after the client closed its input is still handed back at
     * the grace for the transport to kill.
     *
     * @see \SugarCraft\SshServer\Transport\InProcessTransport
     */
    public static function sshDefault(): self
    {
        return (new self())->withOutputRestartsEofGrace(false);
    }

    public function withChunkBytes(int $v): self
    {
        return $this->mutate(['chunkBytes' => $v]);
    }

    public function withSelectTimeoutUs(int $v): self
    {
        return $this->mutate(['selectTimeoutUs' => $v]);
    }

    public function withFlushDeadlineSec(float $v): self
    {
        return $this->mutate(['flushDeadlineSec' => $v]);
    }

    public function withStdinEofGraceSec(float $v): self
    {
        return $this->mutate(['stdinEofGraceSec' => $v]);
    }

    /** See {@see $outputRestartsEofGrace}. */
    public function withOutputRestartsEofGrace(bool $v): self
    {
        return $this->mutate(['outputRestartsEofGrace' => $v]);
    }

    /**
     * Replace the EOF byte (default \x04). Named after the termios
     * spelling of the concept; the backing property is `$veof`.
     */
    public function withVEOF(string $v): self
    {
        return $this->mutate(['veof' => $v]);
    }

    public function withOnIdle(?\Closure $v): self
    {
        return $this->mutate(['onIdle' => $v]);
    }

    /**
     * Register the polled size-diff observer. See the {@see onResize}
     * docblock: it fires on an idle tick after the consumer's
     * SignalForwarder has resized the master — and never on a session
     * that opened at 0x0 until a real size is established.
     */
    public function withOnResize(?\Closure $v): self
    {
        return $this->mutate(['onResize' => $v]);
    }

    public function withOnChildExit(?\Closure $v): self
    {
        return $this->mutate(['onChildExit' => $v]);
    }

    /**
     * Attach (or detach) a tee target for stdin / output / resize events.
     * Returns a new {@see PumpOptions} — never mutates `$this`.
     *
     * CAVEAT mirrored from the README ("Recording sessions"): the
     * recorder in the example below, `SugarCraft\Vcr\Recorder`, lives
     * in **sugarcraft/candy-vcr**, a DEV-ONLY dependency of this
     * package — apps copying the pattern must
     * `composer require sugarcraft/candy-vcr` first. The interface
     * type here, `SugarCraft\Core\Recorder`, ships with sugar-core.
     *
     * Consumers chain it like:
     * `new PumpOptions()->withRecorder(\SugarCraft\Vcr\Recorder::open(...))`.
     */
    public function withRecorder(?\SugarCraft\Core\Recorder $v): self
    {
        return $this->mutate(['recorder' => $v]);
    }

    /**
     * Attach (or detach) the optional pump-loop caller-bound.
     * Returns a new {@see PumpOptions} — never mutates `$this`.
     *
     * @param int<1, max>|null $v microseconds from loop start; null = unbounded
     */
    public function withPumpDeadlineUs(?int $v): self
    {
        return $this->mutate(['pumpDeadlineUs' => $v]);
    }
}
