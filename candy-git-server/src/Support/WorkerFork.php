<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Support;

/**
 * Fork-per-request worker pool — owner ruling 8b (G-5/G-1 wave).
 *
 * The HTTP listener's scaffold era ran EVERY client on one loop
 * synchronously (finding 006's disclosure, S39): a long-poll push holding
 * a git child open delayed every other connection behind it. This pool is
 * the commissioned redesign: each accepted connection is OWNED by a forked
 * worker that runs to completion and exits, so one wedged request can
 * never stall its neighbours, and the parent's job shrinks to accept,
 * capacity, and reap.
 *
 * The shape deliberately mirrors the two park designs the child-lifetime
 * roster already carries (candy-top AsyncCommand, this lib's
 * BoundedCommand::run): bounded, WNOHANG-polled, and honest that cleanup
 * is the parent's contract, not the kernel's guarantee.
 *
 * Two per-worker bounds make the pool self-healing:
 *  - a DEATH PIPE (socketpair): the child's copy of the parent's write
 *    end observes EOF the moment the parent dies by ANY means — including
 *    SIGKILL, where nobody is left to send the worker a TERM at all (the
 *    parent's ladder in terminateAll() never ran). An orphaned worker
 *    therefore exits at its next select tick, releasing the client socket
 *    and every inherited descriptor.
 *  - ceiling: an absolute wall-clock bound on one request, enforced on
 *    BOTH sides. The worker arms pcntl_alarm itself and wakes on SIGALRM
 *    even mid-poll (stream_select returns early on signals) — that is the
 *    cooperative rung. GS-008 (2026-12-17): the same wall is enforced
 *    parent-side in reap(), which escalates a worker older than its
 *    ceiling on the TERM→KILL ladder, so the bound bites even on a worker
 *    whose own signal dispositions went deaf (a handler that re-arms or
 *    ignores SIGALRM used to make the ceiling a suggestion).
 *
 * GS-021 (2026-12-17): a stream_select FAILURE (false, not the 0 of a clean
 * timeout) is a third, non-cooperative death: the worker fares well on the
 * client socket, names the errno on STDERR and exits
 * self::POLL_FAILURE_EXIT_STATUS, so a poll error never reports itself as
 * the exit(0) of the two cooperative cues above.
 *
 * GS-020 adjudication (2026-12-17): the worker has no self-kill — it
 * never signals itself, with SIGKILL or anything else (probed: no
 * getmypid/posix_kill self-target in any revision of this class). Its
 * whole self-reap is the two cooperative cues above, each an exit(0);
 * the TERM→wait→KILL ladder is parent-side only (terminateAll, with
 * TERM_GRACE_SECONDS between rungs), and the death pipe is the dated
 * exception for the one case a ladder cannot cover: a SIGKILLed parent
 * has no one left to run it.
 *
 * Kill-tree boundary: terminateAll() signals THIS pool's direct children
 * only; a worker that itself spawned helpers (a git child through
 * StdioPipe) is responsible for reaping them on its own teardown paths —
 * the same contract the parent process never had.
 *
 * Windows has no fork; supported() answers false and the caller must stay
 * on the synchronous listener (the documented degraded mode, NOT a silent
 * single-threaded surprise).
 */
final class WorkerFork
{
    /** Seats (live workers) the pool hands out before it refuses. */
    public const DEFAULT_MAX_WORKERS = 64;

    /**
     * Absolute wall for ONE request inside a worker. Matches the
     * listener's write ceiling (HttpWire::ABSOLUTE_SECONDS): a worker
     * that cannot finish serving in that window is broken, and the wall
     * ends it rather than letting it inherit the connection forever.
     * GS-008 (2026-12-17): the wall is enforced twice — the worker's own
     * pcntl_alarm (cooperative: it writes the farewell and exits 0) and
     * the pool's parent-side escalation in reap() (uncooperative: TERM,
     * then KILL past the grace) — so a worker whose signal dispositions
     * went deaf still dies at the bound.
     */
    public const DEFAULT_CEILING_SECONDS = 300.0;

    /** Grace between SIGTERM and SIGKILL in terminateAll(). */
    public const TERM_GRACE_SECONDS = 1.0;

    /**
     * Exit status a worker leaves when its poll FAILED (GS-021). A failed
     * stream_select is an I/O error, not a clean idle, and the exit status
     * is the worker's only health signal to anything watching the wait.
     * Nothing inside the pool reads worker statuses (reap() only
     * collects), so the non-zero exit is inert to the parent and honest to
     * an external observer.
     */
    public const POLL_FAILURE_EXIT_STATUS = 1;

    private const POLL_SECONDS = 0.01;

    /** @var array<int, array{pipe: resource, started: float, termAt: float|null}> pid => per-worker state (parent side) */
    private array $workers = [];

    private int $peak = 0;

    private int $total = 0;

    public function __construct(
        private readonly int $maxWorkers = self::DEFAULT_MAX_WORKERS,
        private readonly float $ceilingSeconds = self::DEFAULT_CEILING_SECONDS,
    ) {
    }

    public static function supported(): bool
    {
        return \PHP_OS_FAMILY !== 'Windows'
            && \function_exists('pcntl_fork')
            && \function_exists('pcntl_signal')
            && \function_exists('pcntl_alarm')
            && \function_exists('pcntl_waitpid')
            && \function_exists('stream_socket_pair');
    }

    /**
     * Spawn a worker owning $client. $foreign are the parent's other live
     * descriptors (listener socket, other clients) which the child closes
     * IMMEDIATELY so a wedged-or-alive worker can never hold a port or
     * another client's stream open. $handler is a blocking pump: called
     * repeatedly in the child, returns false when the connection is done.
     *
     * @param callable(resource):bool $handler
     * @param list<resource> $foreign
     */
    public function fork(callable $handler, $client, array $foreign = []): bool
    {
        $this->reap();
        if (\count($this->workers) >= $this->maxWorkers) {
            return false;
        }

        $pair = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        if ($pair === false) {
            return false;
        }

        $pid = \pcntl_fork();
        if ($pid === -1) {
            @\fclose($pair[0]);
            @\fclose($pair[1]);

            return false;
        }

        if ($pid === 0) {
            // The child's copy of the PARENT-side write end must go before
            // anything else: held anywhere, the death pipe can never reach
            // EOF, and the worker is deaf to its parent's death.
            @\fclose($pair[1]);

            // The child ends HERE and never returns into parent code.
            $this->runWorker($pair[0], $client, $foreign, $handler);
            exit(0); // unreachable: runWorker exits
        }

        // Parent side: keep the death-pipe's write end open for exactly as
        // long as the worker is registered; close drops it to EOF.
        @\fclose($pair[0]);
        $this->workers[$pid] = ['pipe' => $pair[1], 'started' => \microtime(true), 'termAt' => null];
        $this->total++;
        $this->peak = \max($this->peak, \count($this->workers));

        return true;
    }

    /**
     * @param resource $deathPipe  child end of the parent-death pair
     * @param resource $client     the connection this worker owns
     * @param list<resource> $foreign parent descriptors to release
     * @param callable(resource):bool $handler
     */
    private function runWorker($deathPipe, $client, array $foreign, callable $handler): void
    {
        // Signal dispositions inherited as SIG_IGN are reset to default
        // by the exec boundary — but a fork has no exec. Arm what the
        // worker needs itself: the death check does not depend on a
        // handler; SIGTERM/SIGINT exit the worker for terminateAll() and
        // for terminal Ctrl-C storms that reached it directly.
        \pcntl_async_signals(true);
        $bye = static function (int $signal) use ($client): never {
            // GS-001: a worker cut by its own bound (ceiling alarm, TERM
            // ladder) used to vanish and leave the client staring at a bare
            // EOF — death invisible to the wire. Answer with a minimal
            // status line first. Best-effort ONE-SHOT write, deliberately
            // not HttpWire::writeAll(): a worker being torn down by its
            // own deadline must not re-enter a bounded-but-live write loop
            // on a socket the client may have stopped reading.
            self::farewell($client);
            exit(0);
        };
        \pcntl_signal(\SIGTERM, $bye);
        \pcntl_signal(\SIGINT, $bye);
        \pcntl_signal(\SIGALRM, $bye);
        // Ceiling first: even if the pump below wedges inside a blocking
        // call, this alarm ends the worker within the bound.
        \pcntl_alarm((int) \max(1, \ceil($this->ceilingSeconds)));

        foreach ($foreign as $fd) {
            if (\is_resource($fd)) {
                @\fclose($fd);
            }
        }
        @\stream_set_blocking($deathPipe, false);
        @\stream_set_blocking($client, false);

        // The handler ticks FIRST-ENTRY, then on every select expiry —
        // readable or timeout. Entry covers work that must not wait for
        // client bytes (and is a harmless no-op for the HTTP pump, whose
        // first fread on an empty socket just keeps buffering); timeout
        // ticks are what carry the idle-deadline check into a silent
        // connection, which never becomes readable. false from the
        // handler — or a client that reached EOF — ends the worker.
        $running = $handler($client) && self::connectionAlive($client);
        while ($running) {
            $read = [$client, $deathPipe];
            $write = null;
            $except = null;
            $ready = @\stream_select($read, $write, $except, 1);
            if ($ready === false) {
                // GS-021: a FAILED poll is not a clean idle. Two shapes
                // reach here — EINTR whose handler returned without exiting
                // (PHP's stream_select does not restart on EINTR) and a dead
                // descriptor (EBADF). A signal-triggered CLEAN shutdown
                // never does: TERM/INT/ALRM run $bye, which writes the
                // farewell and exits in signal context. So everything that
                // lands in this arm is an anomaly a client may still be
                // waiting on, and it owes the world three things: the 503
                // on step 3's channel (best-effort one-shot — delivered
                // whole or the peer is gone, both honest), an operator line
                // naming the errno (STEP-03 r1 N2: worker death was
                // invisible on STDERR), and a NON-ZERO exit so the health
                // signal stops lying — inert to the parent (reap() only
                // collects, nothing keys off worker statuses) and visible
                // to any watcher. The clean arms — handler-finished and
                // client-EOF — keep exit(0) and send NOTHING: a 503 on a
                // completed request would be its own defect.
                $fault = @\error_get_last();
                self::farewell($client);
                \fwrite(\STDERR, 'candy-git-server: worker poll failed: '
                    . ($fault['message'] ?? 'stream_select returned false without an error record') . "\n");
                exit(self::POLL_FAILURE_EXIT_STATUS);
            }
            foreach ($read as $stream) {
                if ($stream === $deathPipe) {
                    $probe = @\fread($deathPipe, 1);
                    if ($probe === false || ($probe === '' && @\feof($deathPipe))) {
                        // Parent gone (EOF on the death pipe): exit and
                        // release the client socket, the port would have
                        // been held otherwise. GS-001: farewell first —
                        // the client gets a parseable 503 instead of a
                        // truncated stream it cannot tell from a hang.
                        self::farewell($client);
                        exit(0);
                    }
                    continue;
                }
            }
            // Called on EVERY expiry: readable events serve traffic at the
            // earliest tick, and silent connections still face their
            // deadlines once per second.
            $running = $handler($client) && self::connectionAlive($client);
        }
        exit(0);
    }

    /** @param resource $stream */
    private static function connectionAlive($stream): bool
    {
        return \is_resource($stream) && !@\feof($stream);
    }

    /**
     * The minimal HTTP answer a dying worker leaves on its client socket
     * (GS-001): a status line the client can parse instead of a half-open
     * stream that hangs or misreads a silent FIN. A ~150-byte head+body
     * fits any kernel send buffer, so one non-blocking fwrite is either
     * delivered whole or the peer is gone — both outcomes are honest.
     *
     * @param resource $client
     */
    private static function farewell($client): void
    {
        if (!\is_resource($client)) {
            return;
        }
        $body = "worker ended before the request completed\n";
        @\fwrite($client, "HTTP/1.1 503 Service Unavailable\r\n"
            . "Content-Type: text/plain\r\n"
            . 'Content-Length: ' . \strlen($body) . "\r\n"
            . "Connection: close\r\n"
            . "Server: CandyGitServer/1.0\r\n\r\n" . $body);
    }

    /**
     * Non-blocking collect of every worker that has exited, and the
     * parent-side rung of the ceiling (GS-008): a worker older than its
     * bound is put on the same TERM→KILL ladder terminateAll() runs, so
     * the wall bites even on a worker that stopped honouring signals.
     * Returns the count reaped; each reap also closes that worker's
     * death-pipe end, which is what lets a live worker see EOF if the
     * parent stops the pool.
     */
    public function reap(): int
    {
        $reaped  = 0;
        $now     = \microtime(true);
        $ceiling = \max(1.0, \ceil($this->ceilingSeconds));
        foreach (\array_keys($this->workers) as $pid) {
            $result = \pcntl_waitpid($pid, $status, \WNOHANG);
            if ($result === $pid) {
                @\fclose($this->workers[$pid]['pipe']);
                unset($this->workers[$pid]);
                $reaped++;
            } elseif ($result === -1) {
                // No such child (already collected elsewhere): drop the
                // bookkeeping and the pipe anyway; keeping it would wedge
                // capacity on a pid we can never wait for again.
                @\fclose($this->workers[$pid]['pipe']);
                unset($this->workers[$pid]);
            } elseif ($now - $this->workers[$pid]['started'] >= $ceiling) {
                // Past the wall. The cooperative alarm rung is the
                // worker's own business; this is the escalation for the
                // worker that did not take it — TERM once (termAt marks
                // the rung), then KILL after the same grace terminateAll
                // grants. Re-killing on later ticks is harmless: the
                // collect branch drops the seat the moment it exits.
                if ($this->workers[$pid]['termAt'] === null) {
                    @\posix_kill($pid, \SIGTERM);
                    $this->workers[$pid]['termAt'] = $now;
                } elseif ($now - $this->workers[$pid]['termAt'] >= self::TERM_GRACE_SECONDS) {
                    @\posix_kill($pid, \SIGKILL);
                }
            }
        }

        return $reaped;
    }

    /** Live workers right now (sweeps first). */
    public function live(): int
    {
        $this->reap();

        return \count($this->workers);
    }

    /**
     * Orderly end for every worker: TERM, bounded poll, KILL the
     * stragglers. Idempotent; safe on an empty pool.
     */
    public function terminateAll(): void
    {
        if ($this->workers === []) {
            return;
        }
        $until = \hrtime(true) + (int) (self::TERM_GRACE_SECONDS * 1e9);
        do {
            $this->reap();
            if ($this->workers === []) {
                return;
            }
            foreach (\array_keys($this->workers) as $pid) {
                @\posix_kill($pid, \SIGTERM);
            }
            \usleep((int) (self::POLL_SECONDS * 1e6));
        } while (\hrtime(true) < $until);

        $this->reap();
        foreach (\array_keys($this->workers) as $pid) {
            @\posix_kill($pid, \SIGKILL);
        }
        $killUntil = \hrtime(true) + (int) (2.0 * 1e9);
        do {
            $this->reap();
            if ($this->workers === []) {
                return;
            }
            \usleep((int) (self::POLL_SECONDS * 1e6));
        } while (\hrtime(true) < $killUntil);
        // Stragglers left after KILL+2 s are uninterruptible-sleep cases;
        // the death pipe guarantees they end the moment this process does.
        $this->reap();
    }

    /** Maximum simultaneous workers any run of this pool has held. */
    public function peakCount(): int
    {
        return $this->peak;
    }

    /** Total workers this pool has ever spawned. */
    public function totalSpawned(): int
    {
        return $this->total;
    }
}
