<?php

declare(strict_types=1);

namespace SugarCraft\Core;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\Msg\WorkerResultMsg;
use SugarCraft\Core\Util\Proc\WindowsPipes;

/**
 * Bounded-concurrency worker pool for CPU-bound tasks.
 *
 * Uses {@see proc_open()} subprocesses that communicate via serialized
 * callables written to stdin and results read from stdout. The pool
 * is non-blocking: I/O is driven by a ReactPHP event loop; omitting the loop
 * binds the pool to the shared `Loop::get()` — the instance a default `Program`
 * runs on, so pool and Program share one loop with no plumbing
 * (sugar-core-018).
 *
 * Task transport (sc-29, finding sugar-core-007): the ONLY task surface
 * is a serializable PHP callable — `[Foo::class, 'bar']`, an invokable
 * object, or similar. A `Closure` — directly or captured anywhere inside
 * the callable — cannot be serialized; such a dispatch() still returns a
 * promise, already REJECTED with a RuntimeException naming the
 * serialization failure, rather than throwing or hanging. The former
 * string-task channel (`dispatch('some_global')` → the child calls
 * `function_exists($name) && $name()`) is REMOVED: it handed every
 * globally-defined function to the child as an execution surface with no
 * relationship to the caller's code, and the autoloader leg below made
 * it redundant (class callables resolve in-child now). A string task
 * throws a named InvalidArgumentException at the door.
 *
 * The child bootstraps the library's own autoloader (path passed
 * explicitly via argv), merges the parent environment instead of
 * replacing it, and unserializes through a two-stage envelope so the
 * task's class allow-list travels WITH the task rather than being
 * guessed at.
 *
 * Pipe and timer hygiene (sc-30): stdin writes drain NON-BLOCKING against
 * a hard deadline instead of freezing the event loop once a payload
 * outruns the ~64 KiB kernel pipe; the 20 Hz stdout poll timer is armed
 * only while work is in flight and released when the pool drains, so a
 * created-and-forgotten pool costs nothing; and each worker keeps a
 * bounded stderr tail that failure rejections surface verbatim.
 *
 * Envelope decision and lifecycle honesty (sc-33): the serialize envelope
 * STAYS (see the verdict comment in handleWorkerLine) and the silent
 * __PHP_Incomplete_Class tail is converted into a named rejection; the
 * queue gains visible backpressure through a configurable outstanding-job
 * cap (DEFAULT_MAX_OUTSTANDING_JOBS, 0 = unbounded) that refuses at the
 * door rather than growing without end; a dead worker refills its slot
 * through an ITERATIVE guarded loop, not a death→spawn→death recursion;
 * and stop()'s reap ladder runs once over the whole pool, not once per
 * worker. The pool never retries a task — a settled job is settled.
 *
 * Original machinery: charmbracelet/bubbletea has no worker pool (its concurrency is
 * per-Cmd goroutines), so this is not a port — it offloads heavy
 * computation off the UI thread.
 *
 * Child lifetime is owned by the pool: {@see stop()} — which the destructor
 * also runs — closes each worker's stdin, waits a bounded grace, escalates
 * SIGTERM→SIGKILL (waking group-stopped children first), and reaps, so a
 * wedged task can delay shutdown by seconds but never forever: a child that
 * survives even the KILL rung is left unclosed on give-up — the same
 * skip-close trade {@see Program::terminateAndReap()} makes — because PHP
 * releases the handle at shutdown while a blind proc_close() would freeze
 * the live loop on the wedged child. No reachable rung leaves a worker
 * outliving the pool's wait.
 *
 * Kill-tree scope (sugar-core-042): the ladder signals the worker PROCESS
 * the pool spawned — proc_terminate() reaches that pid alone. A task that
 * itself spawns OS children (shell-outs, proc_open) leaves them OUTSIDE
 * the pool's kill-tree: they are the task's children, and tasks own their
 * children's cleanup — there is no setsid + group-kill rung today.
 */
final class WorkerPool
{
    private const DEFAULT_CONCURRENCY = 4;

    /** Seconds a worker gets to notice its closed stdin and exit on its own. */
    private const REAP_GRACE_SECONDS = 1.5;

    /** Seconds between SIGTERM and escalation to SIGKILL. */
    private const REAP_TERM_SECONDS = 1.0;

    /** Window to confirm a SIGKILL landed (9 cannot be caught; a leash, not a hope). */
    private const REAP_KILL_SECONDS = 1.0;

    /** Poll granularity for the reap ladder, in microseconds. */
    private const REAP_TICK_MICROS = 10_000;

    /**
     * sc-30: ceiling on how long a stdin write may drain before the worker
     * is declared dead. Bounded on purpose — the old blocking fwrite froze
     * the WHOLE event loop forever once a >64 KiB payload outran the pipe
     * buffer (the kernel pipe capacity) with a child that was not reading.
     */
    private const WRITE_DEADLINE_SECONDS = 10.0;

    /** sc-30: how much of a worker's stderr the pool keeps for failure reports. */
    private const STDERR_TAIL_BYTES = 4096;

    /**
     * sugar-core-011: ceiling for one unterminated stdout line. A child
     * that never writes a newline grows WorkerState::$buffer on every poll
     * and, before this cap, that growth was unbounded — a corrupt or
     * hostile worker could OOM the parent through the pipe alone. Past the
     * cap the frame is refused BY NAME and the worker takes the standard
     * death path ({@see guardUnterminatedLine()}). 8 MiB is generous
     * against legitimate serialized result frames while bounding
     * worst-case pool memory to cap x concurrency.
     */
    private const MAX_WORKER_LINE_BYTES = 8 * 1024 * 1024;

    /**
     * sugar-core-043: age bound for the opportunistic sweep of stranded
     * worker scripts at create time. A pool unlinks its own script in
     * releaseWorkerAfterReap(); only a parent SIGKILLed or aborted
     * mid-flight strands one, and such a corpse stops being anybody's
     * live file long before a day. 24h is deliberately generous: a
     * YOUNGER sc_worker_* may belong to a concurrent pool in another
     * process, and the sweep must spare it.
     */
    private const STALE_WORKER_SCRIPT_SECONDS = 24 * 60 * 60;

    /**
     * sc-33 (ASYNC-RC-17): soft cap on outstanding work — pending + queued.
     * The maps were unbounded, so a caller dispatching in a hot loop grew
     * memory and work the pool could never finish. Reaching the cap refuses
     * NEW dispatches at the door with a named exception (visible
     * backpressure); 0 disables the cap for hosts that own their bound.
     */
    public const DEFAULT_MAX_OUTSTANDING_JOBS = 1024;

    /** Literal signal numbers: sugar-core does not require ext-pcntl and proc_terminate() takes the number directly. 9 and 15 are the same everywhere, but SIGCONT is not: 18 is the Linux x86/arm value ONLY — Darwin/BSD call SIGCONT 19 and SIGTSTP 18, so a hardcoded 18 would STOP a child instead of waking it there. The send site resolves \SIGCONT from ext-pcntl when it is loaded (CI's macOS cell loads it) and falls back to this literal only when it is not. Windows proc_terminate() ignores the number and terminates outright, exactly as it already does for 15 and 9. */
    private const SIGTERM = 15;
    private const SIGCONT = 18;
    private const SIGKILL = 9;

    /** @var array<int, WorkerState> */
    private array $workers = [];

    /** @var list<array{0: string, 1: callable|string}> */
    private array $queue = [];

    private readonly LoopInterface $loop;

    private int $concurrency;

    private readonly int $maxOutstandingJobs;

    private bool $started = false;

    /** @var TimerInterface|null */
    private ?TimerInterface $tickTimer = null;

    /** @var array<string, Deferred<WorkerResultMsg>> map: jobId => Deferred */
    private array $pending = [];

    /** sc-33: re-entry guard for the death-refill loop (ASYNC-RC-15). */
    private bool $refilling = false;

    private int $jobCounter = 0;

    /** Monotonic worker-id counter — never reuses ids after a worker's death. */
    private int $workerCounter = 0;

    public function __construct(
        ?LoopInterface $loop = null,
        int $concurrency = self::DEFAULT_CONCURRENCY,
        int $maxOutstandingJobs = self::DEFAULT_MAX_OUTSTANDING_JOBS,
    ) {
        // sugar-core-018: the loop is optional, Program's own door idiom
        // (Program.php:350) — omitting it binds the pool to the shared
        // Loop::get(), the loop Cmd::worker() drives inside a default Program.
        $this->loop = $loop ?? Loop::get();
        if ($maxOutstandingJobs < 0) {
            throw new \InvalidArgumentException(
                Lang::t('worker.cap_invalid', ['cap' => $maxOutstandingJobs])
            );
        }
        $this->concurrency = max(1, $concurrency);
        $this->maxOutstandingJobs = $maxOutstandingJobs;
    }

    public function concurrency(): int
    {
        return $this->concurrency;
    }

    /**
     * Enqueue a callable for execution in the worker pool.
     * Returns a promise that resolves with the worker's result when done.
     *
     * @param callable|non-empty-string $task Serializable callable — a static
     *                                         method array `[Class::class, 'm']`
     *                                         or an invokable object. Strings
     *                                         (the removed global-function
     *                                         channel) throw a named
     *                                         InvalidArgumentException;
     *                                         Closures reject the promise.
     * @return PromiseInterface<WorkerResultMsg>
     */
    public function dispatch(callable|string $task): PromiseInterface
    {
        if (is_string($task)) {
            // sc-29: the string channel is removed. Fail at the door with
            // the replacement contract in the message — before any Deferred
            // is parked, so nothing can hang on the refusal.
            throw new \InvalidArgumentException(Lang::t('worker.string_task_removed', ['name' => $task]));
        }

        if ($this->maxOutstandingJobs > 0
            && count($this->pending) + count($this->queue) >= $this->maxOutstandingJobs) {
            // sc-33 (ASYNC-RC-17): visible backpressure instead of silent
            // unbounded growth — a hot dispatch loop used to enlarge two
            // arrays the pool could never finish feeding. Refused BEFORE
            // any Deferred exists, so the caller keeps a clean handle on
            // reality; 0 disables the cap for hosts that own their bound.
            throw new \InvalidArgumentException(Lang::t('worker.queue_full', [
                'pending' => count($this->pending),
                'queue'   => count($this->queue),
                'cap'     => $this->maxOutstandingJobs,
            ]));
        }

        if (!$this->started) {
            $this->start();
        }

        // sc-30: a child that dies while parked is discovered HERE, at the
        // next use, not by a poll timer — the released tick deliberately
        // costs an idle pool nothing. Pruning the corpse first keeps both
        // promises the old eager poll made: the concurrency slot is freed
        // for a live replacement, and worker ids stay unique across death
        // (workerCounter never rewinds).
        $this->pruneDeadIdleWorkers();

        $jobId = (string) ++$this->jobCounter;
        $deferred = new Deferred();
        $this->pending[$jobId] = $deferred;

        if ($this->hasIdleWorker()) {
            $worker = $this->popIdleWorker();
            $this->sendToWorker($worker, $jobId, $task);
        } elseif (count($this->workers) < $this->concurrency) {
            $this->spawnWorker($jobId, $task);
        } else {
            $this->queue[] = [$jobId, $task];
        }

        // sc-30: the poll tick exists to advance IN-FLIGHT work. Arm it here
        // (idempotently) instead of for-good in start(): a pool that is
        // created and left alone — every example program that never calls
        // stop() — no longer burns a 20 Hz wake forever.
        $this->armTick();

        return $deferred->promise();
    }

    /**
     * Stop all workers and drain the queue.
     *
     * Every job that has not settled yet — running or queued — is REJECTED
     * with a RuntimeException naming the pool stop. Silently dropping the
     * pending promises would leave dispatch() callers awaiting a result that
     * can never arrive — fail loud, never hang.
     */
    public function stop(): void
    {
        if ($this->tickTimer !== null) {
            $this->loop->cancelTimer($this->tickTimer);
            $this->tickTimer = null;
        }

        // sc-32: the old stop() ran one FULL reap ladder per worker, serially
        // — four wedged workers meant up to 4 × (1.5 + 1 + 1) ≈ 14 s of dead
        // time in a destructor. The ladders are now concurrent: every stdin
        // closes first (all healthy children see EOF at once), then ONE
        // shared TERM→KILL ladder polls the whole set. Worst case is the
        // width of a single ladder regardless of pool size.
        $processes = [];
        foreach ($this->workers as $worker) {
            if ($worker->process !== null && is_resource($worker->process)) {
                $processes[] = $worker->process;
            }
            $this->closeWorkerStreams($worker);
        }
        // sugar-core-013: the ladder ANSWERS whether it reaped the set, and
        // the answer gates the close. On give-up — a child still running
        // after the KILL rung — proc_close is SKIPPED, not attempted: it has
        // no bound of its own and would hand stop()/__destruct to the wedged
        // child forever, the exact break of this class's "never forever"
        // promise that Program::terminateAndReap already solved with a
        // skip-close give-up. Nothing leaks in the skipped case:
        // releaseWorkerAfterReap below fcloses every pipe proc_close would
        // have invalidated, and allExited's polls already reaped the children
        // that DID exit (proc_get_status reaps internally), so the surviving
        // handles are PHP-shutdown's problem, never the event loop's.
        if ($this->reapAllBounded($processes)) {
            foreach ($processes as $process) {
                proc_close($process);
            }
        }
        // sc-32: script unlink + any still-open pipe fds go AFTER the reap
        // (see closeWorkerStreams) — proc_close has already invalidated the
        // pipes it made; this pass is the once-exact cleanup point.
        foreach ($this->workers as $worker) {
            $this->releaseWorkerAfterReap($worker);
        }
        $this->workers = [];
        $this->queue = [];

        $pending = $this->pending;
        $this->pending = [];
        foreach ($pending as $jobId => $deferred) {
            $deferred->reject(new \RuntimeException("Worker pool stopped before job {$jobId} completed"));
        }

        // A later dispatch() must flow through start() again to re-arm the tick
        // timer. Leaving $started true resurrected workers whose stdout was
        // never polled — jobs ran, promises never settled, and the child was
        // reaped only whenever the next stop/destruct came along (audit 2026-09-30).
        $this->started = false;
    }

    private function start(): void
    {
        // sc-30: the tick timer is armed/released by dispatch() and the
        // completion paths (armTick/releaseTickIfIdle), not here — see the
        // idle-20 Hz leak this removed. start() now only records liveness.
        $this->started = true;
    }

    /** Idempotent: (re-)arm the 20 Hz stdout poll while work is in flight. */
    private function armTick(): void
    {
        if ($this->tickTimer === null) {
            $this->tickTimer = $this->loop->addPeriodicTimer(0.05, function (): void {
                $this->tick();
            });
        }
    }

    /**
     * sc-30: once nothing is pending or queued, no response can arrive that
     * needs polling — release the timer. Idle pooled children stay alive and
     * silent; their death while parked is discovered at the next dispatch
     * (a write failure or feof takes the same death path), which is cheaper
     * than paying a perpetual 20 Hz wake for a fact with no observers.
     */
    private function releaseTickIfIdle(): void
    {
        if ($this->pending === [] && $this->queue === [] && $this->tickTimer !== null) {
            $this->loop->cancelTimer($this->tickTimer);
            $this->tickTimer = null;
        }
    }

    private function tick(): void
    {
        foreach ($this->workers as $worker) {
            $this->pollWorker($worker);
        }
    }

    private function pollWorker(WorkerState $worker): void
    {
        if (WindowsPipes::runtimeNeedsIt()) {
            $this->pollWorkerOnWindows($worker);
            return;
        }

        if (feof($worker->stdout)) {
            $this->handleWorkerDeath($worker, 'Worker process died unexpectedly');
            return;
        }

        $this->drainWorkerLines($worker);

        $chunk = fread($worker->stdout, 8192);
        if ($chunk !== false && $chunk !== '') {
            $worker->buffer .= $chunk;
            $this->drainWorkerLines($worker);
            $this->guardUnterminatedLine($worker);
        }
    }

    /**
     * {@see pollWorker()} for a Windows runtime, where a proc_open pipe ignores
     * stream_set_blocking(false): the plain fread() blocked the whole loop until
     * the worker wrote again, and an idle worker never does, so every pool on
     * Windows froze after its first answer. Only what fstat() reports waiting
     * is read, stderr is drained here because no stream watcher is armed for
     * it on Windows (see spawnWorker()), and since feof() is never reached
     * without a read that could block, death is the process having exited
     * with nothing left in its stdout pipe.
     */
    private function pollWorkerOnWindows(WorkerState $worker): void
    {
        $this->drainStderrOnWindows($worker);
        $this->drainWorkerLines($worker);

        $chunk = WindowsPipes::readAvailable($worker->stdout, 8192);
        if ($chunk !== '') {
            $worker->buffer .= $chunk;
            $this->drainWorkerLines($worker);
            $this->guardUnterminatedLine($worker);

            return;
        }

        if (!\is_resource($worker->stdout) || !(WindowsPipes::runningProbe($worker->process))()) {
            if (WindowsPipes::available($worker->stdout) === 0) {
                $this->handleWorkerDeath($worker, 'Worker process died unexpectedly');
            }
        }
    }

    /** Keep the bounded stderr tail fed from what is waiting, without blocking. */
    private function drainStderrOnWindows(WorkerState $worker): void
    {
        if ($worker->stderr === null || !\is_resource($worker->stderr)) {
            return;
        }
        while (($chunk = WindowsPipes::readAvailable($worker->stderr, 4096)) !== '') {
            $this->appendStderrTail($worker, $chunk);
        }
    }

    private function appendStderrTail(WorkerState $worker, string $chunk): void
    {
        $worker->stderrTail .= $chunk;
        $cap = self::STDERR_TAIL_BYTES;
        if (strlen($worker->stderrTail) > $cap) {
            $worker->stderrTail = substr($worker->stderrTail, -$cap);
        }
    }

    /**
     * Hand every complete line in the worker's buffer to handleWorkerLine().
     *
     * Audit rank 109: the old loop re-sliced the whole buffer once per line,
     * which is O(lines x buffer). A cursor walks the buffer instead, and the
     * consumed prefix is cut once per drain.
     */
    private function drainWorkerLines(WorkerState $worker): void
    {
        while ($worker->bufferOffset < strlen($worker->buffer)) {
            $pos = strpos($worker->buffer, "\n", $worker->bufferOffset);
            if ($pos === false) {
                break;
            }
            $line = substr($worker->buffer, $worker->bufferOffset, $pos - $worker->bufferOffset);
            $worker->bufferOffset = $pos + 1;
            $this->handleWorkerLine($worker, $line);
        }
        if ($worker->bufferOffset > 0) {
            $worker->buffer = (string) substr($worker->buffer, min($worker->bufferOffset, strlen($worker->buffer)));
            $worker->bufferOffset = 0;
        }
    }

    /**
     * sugar-core-011: cap the unterminated stdout remainder. Called after
     * every append+drain in the poll paths — at that point $worker->buffer
     * holds only the partial line still waiting for its newline — so a
     * remainder past MAX_WORKER_LINE_BYTES can never become a legitimate
     * frame. The worker is refused by name through the standard death
     * path: pending job rejected, queue refilled, child reaped. Length and
     * a crc32 digest identify the frame; raw protocol bytes never ride
     * into an exception message (sc-29 doctrine, same redaction as
     * worker.malformed_response).
     */
    private function guardUnterminatedLine(WorkerState $worker): void
    {
        $length = strlen($worker->buffer);
        if ($length <= self::MAX_WORKER_LINE_BYTES) {
            return;
        }
        $this->handleWorkerDeath($worker, Lang::t('worker.line_too_long', [
            'cap'    => self::MAX_WORKER_LINE_BYTES,
            'length' => $length,
            'digest' => sprintf('%08x', crc32($worker->buffer)),
        ]));
    }
    private function handleWorkerLine(WorkerState $worker, string $line): void
    {
        if ($line === '' || $line === 'READY') {
            return;
        }

        // The peer is a local child process; allowed_classes is defense-in-depth
        // against pipe corruption. sc-29 widened the list to the library's own
        // throwable surface (the concrete Exception/* classes, matched EXACTLY —
        // PHP allow-lists are by-name, not by-lineage) so a task failure that
        // crosses back as a ProgramException arrives as the real class.
        //
        // ENVELOPE VERDICT (sc-33, closing the decision sc-29 deferred): the
        // serialize envelope STAYS. A JSON rewrite loses float bit-fidelity
        // and gains nothing a local child needs (no cross-language story, no
        // human inspection on a base64 pipe), while the two-stage allow-list
        // already gives task-side containment. The one silent failure mode
        // the shape had — a disallowed result class materialising as
        // __PHP_Incomplete_Class — dies below with a named rejection, so the
        // contract reads: results cross as scalars/arrays or as classes
        // named in the allow-list; anything else is a loud error, never a
        // half-object.
        $decoded = base64_decode($line, true);
        // The child always writes strict-mode-valid base64; a frame that
        // fails even base64_decode is corruption and must travel the SAME
        // redacted malformed path, not TypeError out of unserialize(false).
        $data = $decoded === false ? false : @unserialize($decoded, [
            'allowed_classes' => [
                \Throwable::class,
                \Exception::class,
                \Error::class,
                \RuntimeException::class,
                \InvalidArgumentException::class,
                \SugarCraft\Core\Exception\ProgramException::class,
                \SugarCraft\Core\Exception\RenderException::class,
                \SugarCraft\Core\Exception\TerminalException::class,
                \SugarCraft\Core\Exception\SemaphoreClosedException::class,
            ],
        ]);
        if (!is_array($data)) {
            // Raw protocol bytes never ride into an exception message
            // (sc-29): a response line embeds serialized user task data,
            // and exceptions travel to logs/UIs that must not see it.
            // Length + crc32 digest identify the frame without leaking
            // its contents.
            $result = new WorkerResultMsg(
                result: null,
                error: new \RuntimeException(Lang::t('worker.malformed_response', [
                    'length' => strlen($line),
                    'digest' => sprintf('%08x', crc32($line)),
                ])),
                workerId: $worker->id,
            );
            $this->resolveJob($worker, $result);
            return;
        }

        // sc-33: __PHP_Incomplete_Class is the shape a disallowed class took
        // through the old allow-list — silently half-materialised, dangerous
        // to touch, and invisible unless inspected. A substring probe over
        // the frame bytes would false-positive on any task that legitimately
        // RETURNS that text, so the check walks the unserialized values for
        // actual incomplete instances instead. The contract reads: results
        // cross as scalars/arrays or classes named in the allow-list;
        // anything else is a loud rejection, never a half-object.
        if (self::containsIncomplete($data['result'] ?? null) || self::containsIncomplete($data['error'] ?? null)) {
            $this->resolveJob($worker, new WorkerResultMsg(
                result: null,
                error: new \RuntimeException(Lang::t('worker.incomplete_result')),
                workerId: $worker->id,
            ));
            return;
        }

        $result = new WorkerResultMsg(
            result: $data['result'] ?? null,
            error: $data['error'] ?? null,
            workerId: $worker->id,
        );
        $this->resolveJob($worker, $result);
    }

    /**
     * Does this unserialized value hide a __PHP_Incomplete_Class anywhere
     * inside it? Structures deeper than the cap are treated as containing
     * one (reject): the walk bound is a hard guarantee, not a hint.
     */
    private static function containsIncomplete(mixed $value, int $depth = 0): bool
    {
        if (is_object($value)) {
            return get_class($value) === '__PHP_Incomplete_Class';
        }
        if (!is_array($value)) {
            return false;
        }
        if ($depth >= 64) {
            return true;
        }
        foreach ($value as $item) {
            if (self::containsIncomplete($item, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    private function resolveJob(WorkerState $worker, WorkerResultMsg $result): void
    {
        $jobId = $worker->currentJobId;
        $worker->currentJobId = null;

        if ($jobId !== null && isset($this->pending[$jobId])) {
            $deferred = $this->pending[$jobId];
            unset($this->pending[$jobId]);
            if ($result->error !== null) {
                $deferred->reject($result->error);
            } else {
                $deferred->resolve($result);
            }
        }

        // Reconcile the queue on ANY completion — error or success. The worker
        // is free either way, and nothing else pairs idle workers with queued
        // jobs: tick() only polls stdout, so gating the hand-off on success
        // stalled everything queued behind a failing job forever (audit 2026-09-30).
        if ($this->hasQueuedJob()) {
            [$nextJobId, $nextTask] = array_shift($this->queue);
            $this->sendToWorker($worker, $nextJobId, $nextTask);
        } else {
            $worker->idle = true;
            $this->workers[$worker->id] = $worker;
        }

        // sc-30: this is the drain point — if the job we just settled (and
        // any hand-off above) left nothing in flight, the poll is no longer
        // doing anything.
        $this->releaseTickIfIdle();
    }

    /**
     * @param callable|string $task
     */
    private function sendToWorker(WorkerState $worker, string $jobId, callable|string $task): void
    {
        $worker->idle = false;
        $worker->currentJobId = $jobId;

        try {
            // Two-stage envelope (sc-29): the OUTER array is scalars only —
            // the child unserializes it with allowed_classes=false — and it
            // carries both the task blob and the EXACT class list the task
            // needs. An allow-list cannot be decided after the objects it
            // guards have already been instantiated, so the parent (which
            // holds the real callable) computes the list from that callable
            // instead of the child guessing.
            $payload = [
                'v'        => 1,
                'callable' => base64_encode(serialize($task)),
                'allowed'  => self::taskClasses($task),
            ];
            $serialized = base64_encode(serialize($payload));
        } catch (\Throwable $e) {
            // \Throwable, not \Error: serialize() of a Closure (directly, or
            // captured inside an object/array callable) throws \Exception
            // ("Serialization of 'Closure' is not allowed"). Catching only
            // \Error let that escape dispatch() synchronously with the job's
            // Deferred already parked in $pending — a promise nobody could
            // ever settle — fail loud, never hang.
            //
            // The WORKER is healthy — nothing reached its stdin — so this is
            // a job failure, not a worker death: reject through resolveJob(),
            // which also hands the free worker the next queued job.
            $this->resolveJob($worker, new WorkerResultMsg(
                result: null,
                error: new \RuntimeException('Task serialization failed: ' . $e->getMessage(), 0, $e),
                workerId: $worker->id,
            ));
            return;
        }

        // P1-1: the payload goes through the worker's queued Writer, so dispatch()
        // never blocks the loop. Bytes the child's pipe refuses wait in that
        // writer and drain as the child reads. A child that hands off no bytes
        // across a full WRITE_DEADLINE_SECONDS window is declared dead with a
        // named error: bounded, diagnosable, and the promise settles either way.
        // The window restarts on progress, so a slow child that keeps draining
        // is not killed for the size of its payload.
        $writer = $this->stdinWriter($worker);
        $data = $serialized . "\n";
        $length = strlen($data);
        $handedBefore = $writer->handedOff();
        $this->clearWriteDeadline($worker);
        $writer->onDrain(function () use ($worker): void {
            $this->clearWriteDeadline($worker);
        });
        $writer->onError(function () use ($worker, $jobId): void {
            $this->handleWorkerDeath($worker, 'Failed to write to worker stdin' . $this->stderrDetail($worker), $jobId);
        });
        $writer->write($data);
        // The window opens after the synchronous hand-off, so bytes the pipe
        // took at dispatch count as the baseline, not as progress inside the
        // window. A write that killed the worker has already released the
        // writer, which is why the guard checks it is still the live one.
        if ($writer->pendingBytes() > 0 && $worker->writer === $writer) {
            $this->armWriteDeadline($worker, $writer, $jobId, $handedBefore, $writer->handedOff(), $length);
        }
    }

    /**
     * The queued writer for this worker's current stdin. Rebuilt when the
     * stdin resource is replaced; the previous writer is released first.
     */
    private function stdinWriter(WorkerState $worker): Writer
    {
        if ($worker->writer === null || $worker->writer->stream() !== $worker->stdin) {
            $worker->writer?->release();
            $worker->writer = new Writer($worker->stdin);
            $worker->writer->attach($this->loop);
        }
        return $worker->writer;
    }

    private function clearWriteDeadline(WorkerState $worker): void
    {
        if ($worker->writeDeadline !== null) {
            $this->loop->cancelTimer($worker->writeDeadline);
            $worker->writeDeadline = null;
        }
    }

    /**
     * Arm one stall window for a stdin write. When it fires with bytes still
     * pending, the window is re-armed if the writer handed off anything since
     * `$handedAtWindowStart`; otherwise the worker is declared dead. The
     * progress baseline advances each window, so a steadily draining child
     * is never killed, while a silent one is bounded to two windows at most.
     */
    private function armWriteDeadline(
        WorkerState $worker,
        Writer $writer,
        string $jobId,
        int $handedBefore,
        int $handedAtWindowStart,
        int $length,
    ): void {
        $worker->writeDeadline = $this->loop->addTimer(
            self::WRITE_DEADLINE_SECONDS,
            function () use ($worker, $writer, $jobId, $handedBefore, $handedAtWindowStart, $length): void {
                $worker->writeDeadline = null;
                if ($writer->pendingBytes() === 0) {
                    return;
                }
                $handedNow = $writer->handedOff();
                if ($handedNow > $handedAtWindowStart) {
                    $this->armWriteDeadline($worker, $writer, $jobId, $handedBefore, $handedNow, $length);
                    return;
                }
                $this->handleWorkerDeath($worker, Lang::t('worker.stdin_write_timeout', [
                    'seconds'   => self::WRITE_DEADLINE_SECONDS,
                    'written'   => $handedNow - $handedBefore,
                    'total'     => $length,
                ]) . $this->stderrDetail($worker), $jobId);
            },
        );
    }

    /**
     * The classes an unserialize of this callable needs, exactly.
     *
     * `[Class::class, 'm']` arrays are pure strings — they instantiate
     * nothing (the method resolves via the autoloader at CALL time, not
     * at unserialize time). Only object-carrying callables (invokables,
     * `[$obj, 'm']`) materialise a class during unserialize, and then it
     * is exactly that one object's class. Computing this from the REAL
     * callable at the trusted parent end is what lets the child keep an
     * `allowed_classes` list without inventing one.
     *
     * @return list<string>
     */
    private static function taskClasses(callable $task): array
    {
        if (is_object($task)) {
            return [get_class($task)];
        }
        if (is_array($task) && is_object($task[0])) {
            return [get_class($task[0])];
        }
        return [];
    }

    /**
     * Absolute path of this library's autoloader, handed to every worker
     * child as argv[1] (sc-29). The child's whole class-visibility surface
     * comes from here: without it, a task naming ANY library class died
     * in-child with a bare "Class not found". dirname(__DIR__) is the
     * library root because this file lives in src/ — cwd-independent.
     */
    private static function autoloadPath(): string
    {
        return dirname(__DIR__) . '/vendor/autoload.php';
    }

    private function handleWorkerDeath(WorkerState $worker, string $reason, ?string $jobIdOverride = null): void
    {
        $jobId = $jobIdOverride ?? $worker->currentJobId;

        // sc-30: the child's stderr used to be drained and thrown away, so a
        // fatal in the worker reached the caller as 'died unexpectedly' with
        // zero diagnosis. The bounded tail rides into the rejection now.
        // Drain synchronously BEFORE reading the tail: death is detected on
        // the stdout feof, and a last-second stderr write may still be
        // sitting unread in the pipe — the watcher and the poll race.
        if (WindowsPipes::runtimeNeedsIt()) {
            $this->drainStderrOnWindows($worker);
        } elseif ($worker->stderr !== null && is_resource($worker->stderr)) {
            while (true) {
                $chunk = @fread($worker->stderr, 4096);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $worker->stderrTail .= $chunk;
                $cap = self::STDERR_TAIL_BYTES;
                if (strlen($worker->stderrTail) > $cap) {
                    $worker->stderrTail = substr($worker->stderrTail, -$cap);
                }
            }
        }
        $detail = $this->stderrDetail($worker);
        $this->closeWorker($worker);
        unset($this->workers[$worker->id]);

        if ($jobId !== null && isset($this->pending[$jobId])) {
            $deferred = $this->pending[$jobId];
            unset($this->pending[$jobId]);
            $deferred->reject(new \RuntimeException($reason . $detail));
        }

        if ($this->hasQueuedJob()) {
            // sc-33 (ASYNC-RC-15): refill ITERATIVELY. The old shape was one
            // shift + one spawnWorker, and spawnWorker's failure path came
            // back through handleWorkerDeath — recursion as deep as the
            // queue. This loop drains one job per pass with no nesting:
            // each iteration either puts a job on a fresh worker (which may
            // itself die and re-enter — the guard below keeps that re-entry
            // from draining twice, it only settles its own job) or the
            // spawn self-rejects and the queue moves on. The loop
            // terminates because every pass removes an element from
            // $this->queue.
            if (!$this->refilling) {
                $this->refilling = true;
                try {
                    while ($this->hasQueuedJob() && count($this->workers) < $this->concurrency) {
                        [$nextJobId, $nextTask] = array_shift($this->queue);
                        $this->spawnWorker($nextJobId, $nextTask);
                    }
                } finally {
                    $this->refilling = false;
                }
            }
        }

        $this->releaseTickIfIdle();
    }

    /**
     * Settle one parked job as a failure without touching workers or the
     * queue (sc-33): the spawn-failure door needs the reject, not the death
     * cascade — and the cascade was the recursion this removal ends.
     */
    private function rejectJob(string $jobId, string $reason): void
    {
        if (isset($this->pending[$jobId])) {
            $deferred = $this->pending[$jobId];
            unset($this->pending[$jobId]);
            $deferred->reject(new \RuntimeException($reason));
        }
    }

    /**
     * The kept stderr tail of one worker, formatted for a failure message
     * ('' when the child was silent). Bounded by STDERR_TAIL_BYTES at the
     * source, so this string has a ceiling.
     */
    private function stderrDetail(WorkerState $worker): string
    {
        $tail = trim($worker->stderrTail);
        return $tail === '' ? '' : ' (worker stderr: ' . $tail . ')';
    }

    /**
     * sugar-core-015: the HOME floor the worker seed falls back to when the
     * parent itself has no usable HOME. POSIX keeps the historical '/tmp'
     * byte-for-byte; Windows has no /tmp, so the floor walks USERPROFILE →
     * TEMP → TMP (empty/whitespace counts as absent) and falls back to
     * PHP's own temp dir. The $windows flag is a parameter, not an env or
     * constant read inside the walk, so a single host can pin both
     * platforms' answers.
     */
    private static function seedHomeFloor(array $env, bool $windows): string
    {
        if (!$windows) {
            return '/tmp';
        }

        foreach (['USERPROFILE', 'TEMP', 'TMP'] as $key) {
            $value = trim((string) ($env[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return sys_get_temp_dir();
    }

    /**
     * Launch a child, register it, and hand it the job it was launched for.
     * Returns false only when no child exists to serve the job — in which
     * case the job has already been rejected (sc-33: the return feeds the
     * iterative refill loop in handleWorkerDeath, never a recursive one).
     */
    private function spawnWorker(string $currentJobId, callable|string $task): bool
    {
        $workerId = $this->workerCounter++;

        $scriptPath = $this->createWorkerScript();
        if ($scriptPath === false) {
            // sc-33 (ASYNC-RC-15): settle this job directly. The old shape
            // called handleWorkerDeath() — which pulls the NEXT queued job
            // and spawns again — so a persistent script failure recursed
            // once per queued job (stack depth = queue length, with every
            // intermediate spawn attempt also burning a worker id). The
            // death handler now loops; a failed spawn here simply rejects
            // its own job and lets that loop take the next bite.
            $this->rejectJob($currentJobId, 'Failed to create worker script');
            return false;
        }

        // MERGE, not replace (sc-29): proc_open's env array is the child's
        // WHOLE environment, so the old ['HOME' => ...] literal stripped
        // PATH (and everything else) — any task that shelled out or
        // resolved a binary died in-child with no clue why. getenv() hands
        // us the parent's actual block; HOME keeps a floor because some
        // harnesses run with it unset and PHP's own startup wants it. The
        // floor itself is platform-aware (sugar-core-015): '/tmp' on POSIX,
        // exactly as before, and the USERPROFILE → TEMP → TMP walk on
        // Windows, where /tmp never existed to begin with.
        $env = getenv();
        if (($env['HOME'] ?? '') === '') {
            $env['HOME'] = self::seedHomeFloor($env, PHP_OS_FAMILY === 'Windows');
        }

        $process = proc_open(
            [PHP_BINARY, $scriptPath, self::autoloadPath()],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            null,
            $env,
            ['bypass_shell' => true],
        );

        if (!is_resource($process)) {
            @unlink($scriptPath);
            $this->rejectJob($currentJobId, 'Failed to start worker process');
            return false;
        }

        // sc-30: every pipe stays NON-BLOCKING. The old re-block of stdin fed
        // the freeze fixed in sendToWorker(); stdout/stderr were already
        // non-blocking for the poll read side.
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }

        $stdin = $pipes[0];
        $stdout = $pipes[1];
        $stderr = $pipes[2];

        $worker = new WorkerState(
            id: $workerId,
            process: $process,
            stdin: $stdin,
            stdout: $stdout,
            stderr: $stderr,
        );
        $worker->scriptPath = $scriptPath;

        // sc-30: the stderr drain kept the 64 KiB pipe from ever backing up
        // (a child that wrote to stderr would freeze on its own write, which
        // is how pool death used to look) but discarded everything it read.
        // Now the bytes land in a bounded keep-last tail on the state, and
        // handleWorkerDeath surfaces it — child fatal text is finally visible
        // to whoever owns the promise.
        //
        // Not on Windows: select() there cannot be trusted with a proc_open
        // pipe and the watcher's fread() would block the loop on an empty
        // one; pollWorkerOnWindows() drains stderr on the poll tick instead.
        if (!WindowsPipes::runtimeNeedsIt()) {
            $this->loop->addReadStream($stderr, function ($stream) use ($worker): void {
                $chunk = fread($stream, 4096);
                if ($chunk !== false && $chunk !== '') {
                    $this->appendStderrTail($worker, $chunk);
                }
                if (feof($stream)) {
                    $this->loop->removeReadStream($stream);
                }
            });
        }

        $this->workers[$workerId] = $worker;

        $this->sendToWorker($worker, $currentJobId, $task);

        // sc-33: true means 'a child was launched for this job' — the job
        // itself may still fail over the pipe (that is the death path's
        // business); the refill loop only needs to know the slot exists.
        return true;
    }

    private function createWorkerScript(): string|false
    {
        $code = <<<'PHP'
<?php
// Worker child for SugarCraft\Core\WorkerPool (sc-29 contract): one
// base64 envelope per stdin line, one base64 response per stdout line.
// argv[1] is the library autoloader the parent names — required FIRST,
// before anything else touches a class: a task naming any library class
// died in-child with a bare "Class not found" until this line existed.
// Translations use the FULLY-QUALIFIED \SugarCraft\Core\Lang::t(): a nowdoc
// carries no imports, so the bare Lang::t that once stood here fatalled the
// rejection paths and swallowed the very worker.* message they were meant
// to surface (sugar-core-STEP-08).
$autoload = isset($argv[1]) && is_file($argv[1]) ? $argv[1] : null;
if ($autoload !== null) {
    require $autoload;
}
$fd = fopen('php://fd/0', 'rb');
if ($fd === false) {
    exit(1);
}
stream_set_timeout($fd, -1);
while (!feof($fd)) {
    $line = fgets($fd);
    if ($line === false || $line === '') {
        break;
    }
    $line = rtrim($line, "\n");
    if ($line === '') {
        continue;
    }
    $decoded = base64_decode($line, true);
    if ($decoded === false) {
        $response = base64_encode(serialize(['result' => null, 'error' => new \RuntimeException('Invalid base64 input')]));
        echo $response . "\n";
        fflush(STDOUT);
        continue;
    }
    // Outer envelope: scalars only, so allowed_classes=false is the
    // COMPLETE policy for this stage — nothing object-shaped may be
    // constructed before we have read (and honoured) the allow-list.
    $envelope = @unserialize($decoded, ['allowed_classes' => false]);
    if (!is_array($envelope) || ($envelope['v'] ?? null) !== 1
        || !isset($envelope['callable']) || !is_string($envelope['callable'])
        || !isset($envelope['allowed']) || !is_array($envelope['allowed'])) {
        $response = base64_encode(serialize(['result' => null, 'error' => new \RuntimeException('Malformed worker envelope')]));
        echo $response . "\n";
        fflush(STDOUT);
        continue;
    }
    try {
        $inner = base64_decode($envelope['callable'], true);
        if ($inner === false) {
            throw new \RuntimeException(\SugarCraft\Core\Lang::t('worker.task_encoding_invalid'));
        }
        // The task object materialises ONLY from the class list the
        // parent computed from the real callable — not from a guess,
        // and not unlimited. (The string-task/function_exists channel
        // that once lived here is removed; closures were never
        // serializable and array/object callables resolve through the
        // autoloader.)
        $callable = unserialize($inner, ['allowed_classes' => $envelope['allowed']]);
        if (!is_callable($callable)) {
            throw new \RuntimeException(\SugarCraft\Core\Lang::t('worker.payload_not_callable'));
        }
        $result = $callable();
        // sc-33 contract at both ends: values cross as scalars/arrays, or
        // as classes the PARENT allow-list names. A user class returned by
        // a task arrives parent-side as an incomplete instance and is
        // rejected there by name — never half-materialised.
        $response = base64_encode(serialize(['result' => $result, 'error' => null]));
    } catch (\Throwable $e) {
        $response = base64_encode(serialize(['result' => null, 'error' => $e]));
    }
    echo $response . "\n";
    fflush(STDOUT);
}
exit(0);
PHP;

        $this->sweepStaleWorkerScripts();

        $path = tempnam(sys_get_temp_dir(), 'sc_worker_');
        if ($path === false) {
            return false;
        }
        $written = file_put_contents($path, $code);
        if ($written === false) {
            @unlink($path);
            return false;
        }
        chmod($path, 0700);
        return $path;
    }

    /**
     * sugar-core-043: the temp scripts live in the SHARED system temp dir
     * and the only unlink is releaseWorkerAfterReap() in the owning
     * process, so a parent SIGKILLed mid-flight strands its script there
     * forever. Sweep opportunistically on create: match the pool's own
     * tempnam prefix, spare anything younger than the age bound (a live
     * concurrent pool's script survives), and keep the sweep unable to
     * change create()'s outcome — every filesystem call is guarded and a
     * failed glob simply sweeps nothing.
     */
    private function sweepStaleWorkerScripts(): void
    {
        $cutoff = time() - self::STALE_WORKER_SCRIPT_SECONDS;
        $candidates = @glob(sys_get_temp_dir() . '/sc_worker_*');
        if (!is_array($candidates)) {
            return;
        }
        foreach ($candidates as $path) {
            if (!is_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($path);
            }
        }
    }

    private function hasIdleWorker(): bool
    {
        foreach ($this->workers as $worker) {
            if ($worker->idle && $worker->currentJobId === null) {
                return true;
            }
        }
        return false;
    }

    /**
     * Drop parked workers whose child has died. One non-blocking read per
     * idle stdout is what sets PHP's EOF flag — feof() alone only reports a
     * previously-seen EOF — so the probe read doubles as the liveness test,
     * and any real bytes it catches are pushed back onto the worker buffer
     * untouched (idle-with-pending is protocol-wise impossible; if it ever
     * happens the bytes die with the corpse, which is the honest outcome).
     */
    private function pruneDeadIdleWorkers(): void
    {
        foreach ($this->workers as $id => $worker) {
            if (!$worker->idle || $worker->currentJobId !== null || $worker->stdout === null) {
                continue;
            }
            if (!is_resource($worker->stdout)) {
                $this->closeWorker($worker);
                unset($this->workers[$id]);
                continue;
            }
            $windows = WindowsPipes::runtimeNeedsIt();
            $probe = $windows ? WindowsPipes::readAvailable($worker->stdout, 4096) : @fread($worker->stdout, 4096);
            if ($probe !== false && $probe !== '') {
                $worker->buffer = $probe . substr($worker->buffer, $worker->bufferOffset);
                $worker->bufferOffset = 0;
            }
            $gone = $windows
                ? $probe === '' && !(WindowsPipes::runningProbe($worker->process))()
                : feof($worker->stdout);
            if ($gone) {
                $this->closeWorker($worker);
                unset($this->workers[$id]);
            }
        }
    }

    private function popIdleWorker(): WorkerState
    {
        foreach ($this->workers as $worker) {
            if ($worker->idle && $worker->currentJobId === null) {
                $worker->idle = false;
                return $worker;
            }
        }
        throw new \RuntimeException(Lang::t('worker.no_idle_worker'));
    }

    private function hasQueuedJob(): bool
    {
        return count($this->queue) > 0;
    }

    private function closeWorker(WorkerState $worker): void
    {
        $this->closeWorkerStreams($worker);
        if ($worker->process !== null && is_resource($worker->process)) {
            // Closing stdin above is the polite "leave" for a healthy worker —
            // its read loop hits EOF and exits. A worker wedged INSIDE a task
            // never notices, so bound the wait and escalate; without this the
            // bare proc_close() handed the event loop (or PHP shutdown via
            // __destruct) to whoever the task was, forever.
            // sugar-core-013: skip the blind close on give-up — see stop().
            if ($this->reapAllBounded([$worker->process])) {
                proc_close($worker->process);
            }
        }
        $this->releaseWorkerAfterReap($worker);
    }

    /**
     * Release the resources the pool polls: the stderr watcher and the
     * child's STDIN write end.
     *
     * sc-32 keeps STDOUT/STDERR read ends OPEN here, and the temp script
     * unlink is deferred past the reap, because of what stream-close timing
     * does to a child still in its boot window (measured): a pooled child
     * whose script file is unlinked before PHP finished opening it dies with
     * exit code 1, and a child that finishes its task and echoes the response
     * into a stdout pipe that has lost its last reader takes a shutdown
     * flush fatal (exit 255). Both deaths land inside the grace window and
     * would be reported as phantom 'died unexpectedly' rejections — the pool
     * would be killing children it is trying to let exit politely. proc_close()
     * closes the remaining pipes itself, so nothing leaks; the watcher must
     * still go NOW (a dead child's stderr on a live loop is a busy fd), and
     * a chatty child could in theory fill the unread 64 KiB stderr buffer
     * during the bounded ladder — those children are one TERM away anyway.
     *
     * Only a live stderr pipe was ever registered; a synthetic WorkerState
     * (spawn failed before any pipe existed) carries null. Stock React
     * loops cast that null to key 0 and unset unconditionally — but their
     * readStreams are keyed by PHP resource ID (≥1, never fd), so key 0
     * cannot hold any registration and the pre-guard cast was a silent
     * no-op. The guard is prophylaxis: it forecloses fd-keyed/custom
     * LoopInterface implementations and closed-resource-ID-reuse shapes
     * where the collision WOULD be live.
     */
    private function closeWorkerStreams(WorkerState $worker): void
    {
        $worker->writer?->release();
        $worker->writer = null;
        $this->clearWriteDeadline($worker);
        if ($worker->stderr !== null && is_resource($worker->stderr)) {
            $this->loop->removeReadStream($worker->stderr);
        }

        if ($worker->stdin !== null && is_resource($worker->stdin)) {
            @fclose($worker->stdin);
        }
    }

    /**
     * Final release of one worker's leftovers AFTER proc_close (sc-32): the
     * temp script is unlinked only once the child can no longer be inside
     * its open, and the surviving stdout/stderr resources are closed
     * defensively (proc_close has invalidated them; the is_resource guard
     * makes the call a no-op in that normal case and a leak-plug in any
     * exotic one, e.g. the sc-30 deadline test's swapped-stdin worker).
     */
    private function releaseWorkerAfterReap(WorkerState $worker): void
    {
        if ($worker->stdout !== null && is_resource($worker->stdout)) {
            @fclose($worker->stdout);
        }
        if ($worker->stderr !== null && is_resource($worker->stderr)) {
            @fclose($worker->stderr);
        }
        if ($worker->scriptPath !== null && is_file($worker->scriptPath)) {
            @unlink($worker->scriptPath);
        }
    }

    /**
     * Grace-poll, SIGTERM, poll, SIGCONT+SIGKILL — the bounded reap ladder.
     *
     * A per-package copy of the tree's house pattern (sugar-forms
     * BoundedReaper — candy-code, sugar-video and sugar-dashboard folded their
     * copies onto this package's {@see Util\Proc\BoundedShutdown}):
     * sugar-core is a foundation library
     * and may not depend on any of them for one helper. After this returns
     * true, the child is exited on every path the ladder can reach, so the
     * caller's proc_close() reaps rather than waits; after false the ladder
     * gave up on a still-running child and the caller MUST skip its close —
     * proc_close() has no bound of its own (sugar-core-013).
     */
    /**
     * One bounded TERM→KILL ladder over a SET of children (sc-32): the whole
     * set shares each rung's budget instead of paying a fresh ladder per
     * worker. The poll only ever touches children still running, so healthy
     * exits shrink the set immediately and the TERM/KILL rungs are aimed at
     * whoever is actually left.
     *
     * @param list<resource> $processes
     *
     * @return bool true when every child exited inside the ladder's budget;
     *               false on give-up — at least one child is still running
     *               and the caller must not proc_close() it (sugar-core-013).
     */
    private function reapAllBounded(array $processes): bool
    {
        if ($processes === []) {
            return true;
        }

        if ($this->allExited($processes, self::REAP_GRACE_SECONDS)) {
            return true;
        }

        foreach ($processes as $process) {
            if (proc_get_status($process)['running']) {
                @proc_terminate($process, self::SIGTERM);
            }
        }
        if ($this->allExited($processes, self::REAP_TERM_SECONDS)) {
            return true;
        }
        foreach ($processes as $process) {
            if (proc_get_status($process)['running']) {
                // SIGCONT rung before the KILL (sugar-core-013): a group-
                // stopped child (self-SIGSTOP, job control) never RUNS its
                // pending TERM while it sleeps in TASK_STOPPED, and whether
                // a bare KILL lands on a stopped task is a kernel courtesy
                // the ladder must not depend on (measured to land on Linux;
                // ptraced/stopped shapes and other kernels differ). Waking
                // first puts every rung back in reach; if the woken child
                // STILL survives the KILL, the final allExited answers false
                // and the callers take the skip-close give-up.
                @proc_terminate($process, \defined('SIGCONT') ? \SIGCONT : self::SIGCONT);
                @proc_terminate($process, self::SIGKILL);
            }
        }

        return $this->allExited($processes, self::REAP_KILL_SECONDS);
    }

    /**
     * Poll the whole set until every child is gone or the rung budget ends.
     *
     * proc_get_status() reaps internally once the child is gone, so a false
     * 'running' here means proc_close() cannot block afterwards. 'running'
     * is read without a `??` fallback on purpose: every call site hands in
     * a resource that is closed only after the ladder finishes, and
     * proc_get_status() on a live resource always answers the fixed-shape
     * array — the race this poll lives through is exit-not-yet-observed
     * (running stays true), never a missing offset.
     */
    private function allExited(array $processes, float $seconds): bool
    {
        $deadline = microtime(true) + $seconds;
        do {
            $running = false;
            foreach ($processes as $process) {
                if (proc_get_status($process)['running']) {
                    $running = true;
                    break;
                }
            }
            if (!$running) {
                return true;
            }
            usleep(self::REAP_TICK_MICROS);
        } while (microtime(true) < $deadline);

        // Fresh snapshot under its own name, not a repeat of the loop's
        // expression: the tick budget expired and a child may have exited
        // inside exactly that window, so this answer must be re-read.
        foreach ($processes as $process) {
            if (proc_get_status($process)['running']) {
                return false;
            }
        }
        return true;
    }

    public function __destruct()
    {
        $this->stop();
    }
}
