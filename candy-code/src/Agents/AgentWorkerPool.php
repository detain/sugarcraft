<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use React\EventLoop\Loop;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Support\PermissionAskRelay;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Support\SafeDelete;
use SugarCraft\Code\Support\Log;

/**
 * Worker pool for parallel agent execution.
 *
 * Manages concurrent agent execution with an optional max limit (null, the
 * default, dispatches every agent at once), returning results as they complete
 * via a Generator. Coordinates execution through
 * an ExecutorInterface which handles the actual spawning mechanism.
 *
 * Mirrors charmbracelet/crush AgentWorkerPool implementation.
 */
final class AgentWorkerPool
{
    /**
     * @var array<string, SubAgent> Currently executing agents, keyed by agent id
     *
     * EXACTLY one entry per in-flight agent. executeAll()'s outer loop runs
     * until this drains, so any entry that no completion path can remove is a
     * permanent hang. A forked agent's child PID is tracked separately in
     * {@see $activePids} rather than by adding a second '__pid:<pid>:<id>' key
     * here: that second key made count() double-count (halving the effective
     * maxConcurrent) and, worse, left the two keys to be removed by two
     * different racing mechanisms — pcntl_wait() removed the pid key while only
     * a hasResult() poll that happened to land in the window between the child
     * writing its result file and the child actually dying could remove the
     * plain key. Lose that race (child killed, child crashed before writing, or
     * simply a poll that missed a short shutdown) and the plain key was
     * stranded in $active with no result file for hasResult() to ever match,
     * and executeAll() span forever.
     */
    private array $active = [];

    /**
     * @var array<string, int> agent id => forked child PID
     *
     * Only populated for agents started through pcntl_fork(); the synchronous
     * paths (injected executor, fork unavailable, fork failed) have no child to
     * reap and store their result inline.
     *
     * The key type is aspirational: PHP silently stores a numeric-string agent
     * id (executeAll() takes caller-supplied SubAgents, so '42' is legal) as an
     * int key, which is why every read of it casts back. See
     * {@see waitForCompletion()}.
     */
    private array $activePids = [];

    /**
     * The name under which each forked worker's background shells are
     * recorded, by worker pid, until {@see reapWorkerShells()} has run.
     *
     * @var array<int, string>
     */
    private array $shellScopes = [];

    /**
     * @var array<string, array{0: int, 1: float, 2: bool}> agent id =>
     *      [deadline as an hrtime(true) nanosecond reading, the bound in
     *      seconds that set it, whether the run's time budget (true) rather
     *      than the agent's own {@see SubAgent::$timeout} (false) set it]
     *
     * Armed for FORKED agents only, at dispatch ({@see armDeadline()}), and
     * checked by {@see waitForCompletion()} on every poll (audit WF-1). Before
     * this a stage had no wall-clock bound at all: `SubAgent::$timeout` was
     * written by every WorkflowEngine dispatch site and read by nothing, so an
     * agent blocked on a Bash command that never exits sat in the live pane
     * until the TUI was killed. The synchronous paths (injected executor, no
     * pcntl, failed fork) run inside the parent and cannot be interrupted
     * from here; they get only whatever bound their executor applies itself.
     * The default {@see ProcessExecutor} applies the agent's own
     * {@see SubAgent::$timeout} (audit WF-1-rem), so on a build without pcntl
     * or after a failed fork the same per-agent bound still holds — and the
     * run's time budget reaches it the same way: {@see executeInline()}
     * hands the executor the budget's remainder as the agent's timeout when
     * that is the tighter bound.
     *
     * hrtime, not time(): a wall clock stepped by NTP or by hand would fire a
     * deadline early or never.
     */
    private array $deadlines = [];

    /**
     * @var array<string, array{0: int, 1: float}> agent id =>
     *      [idle deadline as an hrtime(true) nanosecond reading, the silence
     *      bound in seconds that set it]
     *
     * The re-armable half of the same WF-1 machinery (Option A of the C7'
     * decision): armed beside the absolute deadline at dispatch for FORKED
     * agents whose {@see SubAgent::$stallTimeout} is positive, and RE-ARMED
     * by {@see pumpProgress()} every time a worker publishes new output
     * bytes. An agent that keeps making progress is therefore never expired
     * for silence however long the whole run takes; one that goes quiet for
     * the bound is expired with a distinct cause
     * ({@see AgentResult::$stalled}) so the restart budget is judged apart
     * from model retries. Cleared alongside {@see $deadlines} at every site.
     */
    private array $stallDeadlines = [];

    /**
     * Bytes of each running agent's progress file already mirrored into its
     * SubAgent::$output, keyed by agent id. Dropped with the file whenever it
     * is discarded: at dispatch and when the result is collected
     * ({@see discardProgress()}), so a recycled id starts from byte 0.
     *
     * @var array<string, int>
     */
    private array $progressOffsets = [];

    /**
     * Wall-clock budget, in seconds, for one {@see executeAll()} run as a
     * whole — set by {@see withTimeBudget()}; null means no run-level bound.
     *
     * This is the half of WF-1 a per-agent timeout cannot cover: a workflow's
     * `config.timeout` bounds a STAGE, and a parallel stage with more agents
     * than slots queues the extras, so "every agent finishes within N seconds
     * of its own dispatch" still lets the stage as a whole run for a multiple
     * of N. Each agent's deadline is the EARLIER of the two bounds, and an
     * agent still queued when the budget runs out is settled TimedOut without
     * ever being started.
     */
    private ?float $timeBudgetSeconds = null;

    /** The current run's budget deadline (hrtime ns), fixed when executeAll() starts. */
    private ?int $runDeadlineNs = null;

    /**
     * Pool-wide retry floor, set by {@see withMaxRetries()} from
     * {@see AgentPoolConfig::$maxRetries}: an agent is re-run up to the
     * HIGHER of this and its own {@see SubAgent::$maxRetries}.
     */
    private int $maxRetries = 0;

    /**
     * wf-impl P1-7: asked before a failed agent is re-run. Given the spend
     * of every attempt the agent has made so far (tokens, USD), it answers
     * null to allow the retry or the reason it may not start — the workflow
     * engine's token/cost ceiling. Null (the default) asks nothing.
     *
     * @var ?\Closure(int, float): ?string
     */
    private ?\Closure $retryGate = null;

    /** @var (\Closure(): bool)|null see {@see withStartCheck()} */
    private ?\Closure $startCheck = null;

    /** @var array<string, string> agent id => why the gate refused its retry */
    private array $retryGateRefusals = [];

    /**
     * @var array<string, array{attempts: int, tokens: int, cost: float, startedAt: ?\DateTimeImmutable, last: ?AgentResult, pending: bool, stalls: int}>
     *      agent id => the current executeAll() run's attempts at it
     *
     * Audit WF-1(b): a failed or timed-out agent is re-queued instead of
     * yielded while it has retries left. The attempts it spent are folded
     * into the ONE result the run finally yields for it ({@see foldAttempts()}),
     * because a failed attempt's tokens and cost were really spent and no
     * caller ever sees that attempt's own result. `last` and `pending` cover
     * a retry that is queued but never runs — the run was cancelled, a
     * fail-fast stage stopped, or the time budget ran out while it waited for
     * a slot: the last real attempt's result is what the run yields for it,
     * so every dispatched agent still yields exactly one result. `stalls`
     * counts the stall-expiry re-dispatches already GRANTED for this agent
     * in this run — the restart budget ({@see SubAgent::$stallRestarts}) is
     * spent from it and NEVER from the model-retry gate, so the two budgets
     * stay independent.
     */
    private array $attemptLog = [];

    /** @var array<string, SubAgent> Queued agents */
    private array $queue = [];

    /** @var array<string, bool> Agent IDs marked for cancellation */
    private array $cancelled = [];

    /** @var bool When true, stop executing remaining agents on first failure */
    private bool $stopOnFirstFailure = false;

    /** @var ExecutorInterface|null The executor used for agent invocations */
    private ?ExecutorInterface $executor = null;

    /** True when a custom executor was injected (not the default ProcessExecutor). */
    private readonly bool $customExecutor;

    /** True when cancelAll() was called; cleared at the start of each executeAll(). */
    private bool $wasCancelledByUser = false;

    /**
     * The single naming authority for a pool's private IPC directory under
     * `sys_get_temp_dir()`: {@see makeResultDirPath()} mints it, and
     * {@see \SugarCraft\Code\Support\ToolIpcFiles::sweepStalePoolDirs()}
     * reaps directories carrying it. The prefix lives here (not there) so the
     * creator cannot drift from the reaper's pattern silently — a rename on
     * either side reddens the reaper's name-shape pin.
     */
    public const RESULT_DIR_PREFIX = 'sc_pool_';

    /** Poll backoff for waitForCompletion() when nothing has completed yet (microseconds). */
    private const WAIT_POLL_INTERVAL_USEC = \SugarCraft\Core\Util\Proc\BoundedShutdown::POLL_INTERVAL_US;

    /**
     * {@see reapTerminatedWorkers()}'s bounded WNOHANG window: 20 attempts x
     * 5ms is a 100ms ceiling on how long a teardown may sit reaping, shared
     * across every worker it just signalled. Deliberately the same pair of
     * numbers as {@see \SugarCraft\Code\Backend\EngineBackend}'s
     * REAP_ATTEMPTS/REAP_POLL_MICROSECONDS, which exists for the same reason:
     * a signalled child is normally collected on the first attempt or two, and
     * the budget only bounds the cost of one that is slow to die.
     */
    private const REAP_ATTEMPTS = 20;

    private const REAP_POLL_MICROSECONDS = \SugarCraft\Core\Util\Proc\BoundedShutdown::POLL_INTERVAL_US;

    /**
     * How long {@see terminateWorker()} lets a cancelled worker's tree act on
     * SIGTERM before it SIGKILLs what is left. Spent only on a member that
     * ignores or traps the signal — a tree that dies on it ends the wait at
     * once — and on the caller's thread, so it is short: ScriptHook's and
     * StatusLineCommand's 0.5 s, not BoundedShutdown's 1.0 s default.
     */
    private const TERMINATE_GRACE_SECONDS = 0.5;

    /**
     * @var array<int, true> PIDs this pool signalled but has not yet confirmed
     * reaped, swept opportunistically at the very top of the next executeAll()
     * and drained for good by {@see __destruct()}.
     *
     * The sweep sits ABOVE executeAll()'s early returns, not below them:
     * cancelAll() is the main producer of entries here and it also SETS
     * wasCancelledByUser, so the very next executeAll() always takes the first
     * early return — a sweep placed after it could never, by construction, see
     * the children cancelAll() had just run out of budget on.
     *
     * cancelAll() and an abandoned generator (a caller that breaks out of the
     * executeAll() foreach — note that WorkflowEngine does NOT: it drains the
     * generator in full, and stopOnFirstFailure is handled inside executeAll()
     * by emptying the queue) both tear the run down while children are still
     * alive; nothing polls afterwards, so without this list every such teardown
     * left a permanent zombie. Mirrors
     * {@see \SugarCraft\Code\Backend\EngineBackend::$unreapedChildren}: a
     * tracked list rather than a blanket `pcntl_waitpid(-1, ...)`, because this
     * process contains other components (EngineBackend, Chat's parallel tool
     * calls, BackgroundSessionRunner, the executor's own proc_open()ed workers)
     * that wait on their OWN pids and check the returned pid — a blind sweep
     * would steal their exit statuses.
     */
    private array $unreapedChildren = [];

    /**
     * @var array<int, bool> PIDs whose tree kill is running on the event loop
     * ({@see ProcessContainment::killTreeAsync()}), each mapped to whether the
     * pool still has to reap it once the kill settles (true for a released
     * worker the bookkeeping no longer holds, false for one {@see cancel()}
     * leaves in $activePids for {@see waitForCompletion()} to settle).
     *
     * WHILE A PID IS HERE NOTHING REAPS IT — not the poll, not the sweep. The
     * async walk spans loop ticks and signals the pids it collected, and the
     * root's pid is only safe to signal while it is this process's unreaped
     * child: a zombie cannot be recycled, a reaped pid can.
     */
    private array $killsInFlight = [];

    /**
     * When the event loop last turned while this pool's run was suspended in
     * {@see idle()} (hrtime ns), or null if it never has — the pool's answer
     * to "is the loop driving me?". See {@see loopDriven()}.
     */
    private ?int $loopTickNs = null;

    /** Whether {@see idle()}'s loop probe is queued and has not run yet. */
    private bool $loopProbeArmed = false;

    /**
     * PID of the process whose forked turn runs on its own event loop
     * ({@see \SugarCraft\Code\Backend\LoopDrivenTurn}), or null. Set for the
     * whole turn, so every pool built inside that child, whatever its
     * constructor says, keeps its teardown synchronous. See {@see enterTurnOwnedLoop()}.
     */
    private static ?int $turnOwnedLoopPid = null;

    /**
     * How recent {@see $loopTickNs} must be for a teardown to count as running
     * on the loop. The TUI's workflow driver resumes the run every few
     * milliseconds, so a live loop is always well inside this; a loop that has
     * stopped (the TUI quit) falls out of it and the teardown goes back to the
     * synchronous kill rather than arming timers nothing will fire.
     */
    private const LOOP_FRESH_NS = 1_000_000_000;

    /** True once the sequential-fallback warning has been logged for this pool instance. */
    private bool $sequentialFallbackWarned = false;

    /**
     * Why this pool last ran an agent in the parent instead of forked, or null
     * when every dispatch so far was concurrent. Set by the first fallback of
     * either kind and kept; read through {@see fallbackReason()}.
     */
    private ?string $fallbackReason = null;

    /** @var bool Whether {@see warnForkFailed()} has already fired on this pool. */
    private bool $forkFailureWarned = false;

    /** The width this pool shares with others of its stage ({@see withSeats()}). */
    private ?AgentSeats $seats = null;

    /**
     * @var bool Force {@see forkProcess()} to report failure, for tests.
     *
     * The sibling of {@see $forcePcntlUnavailableForTesting} and set the same
     * way — by Reflection, because this class is `final`. A fork that FAILS
     * cannot be provoked honestly: it needs `RLIMIT_NPROC` exhausted or the
     * machine out of memory, and a test that arranged either would take the
     * whole box down with it rather than just this arm.
     */
    private bool $forceForkFailureForTesting = false;

    /**
     * @internal Test-only seam. When non-null, overrides pcntlForkAvailable()
     * so the sequential-fallback path can be exercised deterministically via
     * Reflection, without requiring an environment that actually lacks pcntl.
     */
    private ?bool $forcePcntlUnavailableForTesting = null;

    /**
     * Absolute path to this pool instance's private IPC directory.
     *
     * Result files used to live directly in sys_get_temp_dir() under a name
     * derived only from the agent id, so two processes (or two pools) running
     * the same agent id read and clobbered each other's results — exactly what
     * happened when sibling git worktrees ran their suites concurrently and
     * produced an intermittent FanOutResearchTest failure. It was also a
     * predictable path in a world-writable directory, i.e. a symlink-attack
     * target. One unpredictable 0700 directory per pool instance fixes both.
     */
    private string $resultDir;

    /**
     * PID that created $resultDir. Forked children inherit this object and run
     * destructors on exit(), so only the creating process may delete the
     * directory — otherwise a child would erase the very result file the
     * parent is still waiting to read.
     */
    private int $resultDirOwnerPid;

    public function __construct(
        /**
         * How many agents may be in flight at once, or null for no cap — the
         * queue drains straight into `$active` and every agent is dispatched.
         *
         * Null is the default so a pool built without an opinion runs the batch
         * its caller asked for; see
         * {@see \SugarCraft\Code\Agents\AgentPoolConfig::$maxConcurrent}, which
         * this mirrors and which `subagentMaxConcurrent` overrides.
         */
        private readonly ?int $maxConcurrent = null,
        ?ExecutorInterface $executor = null,
        /**
         * The provider spec handed to the DEFAULT executor this pool builds.
         *
         * Two parameters rather than one because they are not alternatives.
         * Injecting `$executor` sets `$customExecutor`, and that flag selects
         * a different dispatch path entirely — the synchronous in-parent one,
         * with no fork and no live progress ({@see startAgent()}). A caller who
         * only wants to say WHICH MODEL the default worker consults must be
         * able to do that without silently opting out of forking, which is
         * what passing a hand-built ProcessExecutor would do.
         *
         * Null means the default worker has no provider and will refuse rather
         * than fabricate — see
         * {@see ProcessExecutor::createLiveWorkerScript()}. WHAT THIS SAID:
         * nothing in `src/` passes this yet. WHAT IS TRUE NOW:
         * `Chat::executeAgents()`'s fallback pool passes the spec from
         * {@see AgentPoolConfig::$workerProvider} — but there it injects an
         * `executor:` too, and that executor carries the spec, so on the
         * Chat path THIS parameter is read only via {@see workerProvider()}
         * and {@see createDefaultExecutor()}, not consulted for the fork. The
         * site that does consult it is a pool built WITHOUT an injected
         * executor — the `WorkflowEngine` default pool, fed since the workflow-engine fix by
         * `Bootstrap::workflowEngine()` building it through `agentPoolConfig()`
         * and passing it as `pool:` (the seam formerly named in
         * `docs/WORKFLOWS.md` is closed), and this pool's own fork-path tests,
         * which use it to get a worker that actually answers. WHY THE NOTE
         * EARNS ITS PLACE: two parameters, two dispatch paths — reading the
         * wrong one as the live feed is the silent half-wiring this family
         * exists to prevent.
         *
         * @var ?array<string, mixed>
         */
        private readonly ?array $workerProvider = null,
        /**
         * An executor used INSTEAD of the one this pool would build itself,
         * on the FORKING path — the pool's default topology, unchanged.
         *
         * `$executor` and this are not spellings of the same thing, and the
         * difference is the whole reason both exist. `$executor` sets
         * {@see $customExecutor}, which routes dispatch synchronously into the
         * parent, and it does that for a good reason stated in
         * {@see startAgent()}: a PHPUnit mock does not survive `pcntl_fork()`.
         * That reason is a property of the OBJECT, not of the act of passing
         * one, and a real {@see ProcessExecutor} has the opposite property —
         * it is what the forking path was written for.
         *
         * MEASURED round 60, which is why this parameter exists at all: the
         * workflow live-pane suite needs a worker with a bounded, KNOWN live
         * phase, because it samples {@see \SugarCraft\Code\Agents\AgentManager::liveOutputs()}
         * on a 20ms timer and that accessor goes empty the moment the agent
         * completes. Driving it through `$workerProvider` with the offline
         * EchoProvider collapsed that window to well under one tick and the
         * suite failed 7 runs in 20; driving it through `$executor` deleted the
         * fork, and with it the progress publishing the suite exists to test.
         * There was no third way to say "fork, with THIS executor" — so this is
         * it.
         *
         * It does NOT weaken the rule {@see createDefaultExecutor()} states.
         * No construction of a pool alone can select the fabricating worker;
         * reaching it still means building a {@see ProcessExecutor} yourself
         * and asking for it by name, which nothing in `src/` does — pinned by
         * the scan in
         * {@see \SugarCraft\Code\Tests\Agents\ProcessExecutorTest}.
         *
         * Null everywhere in `src/` today, so no shipped path changes shape.
         */
        private readonly ?ExecutorInterface $forkedExecutor = null,
        /**
         * Whether a suspended run may stamp {@see $loopTickNs} to say its
         * event loop is turning, which lets a teardown arm its kill timers on
         * that loop (see {@see armLoopProbe()}).
         *
         * True for the TUI's workflow run: the loop outlives the run, so a
         * timer armed on it is always fired. False for a pool inside a forked
         * turn child (the Workflow tool's per-call pool): that turn runs on
         * its own loop (LoopDrivenTurn, P4-12 CC-1 e0), and the loop stops the
         * moment the turn returns, so a kill armed on it could still be
         * pending when the child exits, leaving the worker stopped and
         * unreaped. Such a pool keeps the synchronous kill it had before the
         * turn ran on the loop. {@see enterTurnOwnedLoop()} applies the same
         * rule to every pool in a turn child, including those built with the
         * default, so this flag is the Workflow tool's explicit spelling of it.
         */
        private readonly bool $probeLoop = true,
    ) {
        $this->executor = $executor;
        $this->customExecutor = $executor !== null;
        // The path is fixed at construction (not lazily on first write) because
        // forked children must derive the SAME path the parent polls; a lazily
        // randomised path would differ per process and hang the pool.
        $this->resultDir = self::makeResultDirPath();
        $this->resultDirOwnerPid = (int) getmypid();
    }

    /**
     * A clone (see withStopOnFirstFailure()) gets its own IPC directory so the
     * two instances never observe each other's results and neither destructor
     * removes files the other still owns.
     *
     * The child bookkeeping is dropped for the same reason, and it matters more
     * now that cancelAll() and __destruct() both kill and reap whatever
     * $activePids holds: a clone did not fork those children, so inheriting
     * them lets it kill and collect processes the ORIGINAL is still waiting on.
     * The original's waitForCompletion() then sees -1 for every one and settles
     * each agent Failed-status-unknowable, throwing away results that were
     * about to land. $unreapedChildren is cleared for the mirror reason — the
     * original's deferred sweep is the only thing entitled to collect them, and
     * two sweeps racing for the same pid is exactly the stolen-exit-status
     * hazard the tracked-list design exists to avoid. The clone also has a
     * fresh $resultDir the inherited children would never write into, so
     * carrying them over could not have worked in any case.
     */
    public function __clone(): void
    {
        $this->resultDir = self::makeResultDirPath();
        $this->resultDirOwnerPid = (int) getmypid();
        $this->activePids = [];
        $this->shellScopes = [];
        $this->unreapedChildren = [];
        // The original's in-flight kills and its loop probe are the
        // original's: the clone neither forked those children nor is it the
        // run the loop has been driving.
        $this->killsInFlight = [];
        $this->loopTickNs = null;
        $this->loopProbeArmed = false;
        // Deadlines belong to the children the original forked; the budget
        // itself is configuration and carries over (withTimeBudget() relies
        // on that).
        $this->deadlines = [];
        $this->stallDeadlines = [];
        $this->runDeadlineNs = null;
        // Per-run state, like the deadlines; the retry floor is configuration
        // and carries over.
        $this->attemptLog = [];
    }

    /**
     * Stop and collect this pool's forked workers, then remove its private IPC
     * directory — if this process created it.
     *
     * The teardown is here and not only in executeAll()'s reset because the
     * reset can physically never run for the pools that need it most: both
     * in-repo call sites build a pool, run it once, and drop it
     * (WorkflowEngine::executeParallelStage() constructs a fresh pool per
     * stage; Chat::executeAgents() does the same from AgentPoolConfig). A
     * caller that takes the \Generator those return and breaks out of it after
     * the first result leaves live children behind, and the pool then goes out
     * of scope — so without this the rmdir below would delete $resultDir out
     * from under children still trying to write into it, and nobody would ever
     * reap them: N zombies plus N orphaned `php -r` grandchildren for the life
     * of a TUI process that runs for hours.
     *
     * Safe in a destructor, and the try/catch is what makes that claim
     * unconditional rather than merely true of the two helpers. Neither of them
     * throws on its own (posix_kill is silenced, pcntl_waitpid is always
     * WNOHANG, and with nothing outstanding both are a single empty foreach) —
     * but "this helper does not throw" is not the same claim as "nothing throws
     * out of this destructor". The reap spends up to 100ms in usleep(), and
     * pcntl_async_signals(true) is unconditionally on in BOTH contexts a pool is
     * ever built in (sugar-core's Program run loop and WorkflowEngine::run()),
     * so any signal the host process handles in userland is delivered inside
     * that window and a handler that throws would surface its exception right
     * here. An exception leaving a destructor is an uncatchable fatal, and
     * during shutdown there is nothing left that could handle it anyway, so it
     * is swallowed: the teardown is best-effort cleanup with no caller to report
     * to. (No in-repo handler throws today — Program's SIGINT/SIGWINCH/SIGTSTP/
     * SIGCONT set state or send() a Msg, WorkflowEngine's SIGINT/SIGTERM already
     * catches \Throwable before exit(), sugar-pty's SignalForwarder forwards —
     * so this widens a window the pre-fix glob/@unlink loop already had, rather
     * than admitting a new class of hazard.)
     *
     * It runs AFTER the owner-pid guard on purpose — a forked child inherits
     * this object and runs destructors on exit(), and it must neither signal its
     * siblings nor steal their exit statuses.
     */
    public function __destruct()
    {
        if ($this->resultDirOwnerPid !== (int) getmypid()) {
            return;
        }

        try {
            // Never deferred to the loop here: a destructor can run after the
            // loop is gone for good (PHP's shutdown), when a timer would never
            // fire and a killTreeAsync() grace would have no shutdown sweep left
            // to end it — a tree that ignored its SIGTERM, stranded.
            $this->releaseForkedWorkers(mayDefer: false);
            $this->reapTerminatedWorkers();
        } catch (\Throwable) {
            // Swallowed deliberately — see above.
        }

        // The dispatch warning says a fork failed ONCE; this says how
        // many the latch hid. Placed before the resultDir early-return on
        // purpose — fork failures and a vanished result directory are
        // independent facts, and the total is the number an operator wants
        // even when there is nothing left to clean. The wording shares no
        // distinguishing substring with either dispatch sentence; the three
        // lines stay pairwise-tellable-apart, same doctrine that pins the
        // two dispatch arms against each other.
        if ($this->forkFailureCount > 0) {
            Log::sub(Log::AGENT_WORKER_POOL, sprintf(
                'teardown — this pool lost %d pcntl_fork() failure(s) over its '
                . 'life; the first was logged at dispatch, later ones were only counted.',
                $this->forkFailureCount,
            ));
        }

        if (!is_dir($this->resultDir)) {
            return;
        }

        foreach (glob($this->resultDir . '/*.result') ?: [] as $leftover) {
            @unlink($leftover);
        }
        foreach (glob($this->resultDir . '/*.progress') ?: [] as $leftover) {
            @unlink($leftover);
        }
        // (M-1) The creator stamp exists to license the reaper AFTER we are
        // gone; when we reach our own teardown we are demonstrably not gone,
        // so release it here — otherwise it would block the rmdir below and
        // leak a sentinel-bearing directory per pool. Only a plain file at the
        // marker name is ours to unlink (a planted link proves nothing), the
        // same rule {@see \SugarCraft\Code\Background\BackgroundSupervisor::releaseSentinelIfOwn()} follows.
        $marker = rtrim($this->resultDir, '/') . '/' . SafeDelete::SENTINEL;
        if (is_file($marker) && !is_link($marker)) {
            @unlink($marker);
        }
        @rmdir($this->resultDir);
    }

    /**
     * Execute all agents, yielding results as they complete.
     *
     * @param SubAgent[] $agents
     *
     * For each agent, this method builds a per-agent CompleteRequest using the
     * agent's ->task field as the user message.  This ensures that parallel
     * stages where each agent has a distinct prompt work correctly — a future
     * executor that reads $request->messages directly (rather than using the
     * agent's task field) would still receive the correct per-agent prompt.
     *
     * The $request parameter supplies shared fields (model, tools, systemPrompt,
     * temperature, maxTokens) that are common across all agents in the pool.
     *
     * `tools` is the one shared field that is NOT actually common: a tool grant
     * belongs to the AGENT that declared it, and copying one request's roster
     * onto every agent let whichever caller built the shared request govern the
     * whole batch. A caller that knows the per-agent grants — the only
     * one that does is {@see AgentManager::executeAll()}, which resolves each
     * declaration against the session registry — supplies `$toolGrantResolver`
     * and each per-agent request then carries THAT agent's own grant. Null,
     * the default, forwards `$request->tools` verbatim: every direct pool
     * caller (a hand-driven pool, a workflow stage whose manager is detached)
     * keeps exactly the behaviour it has today.
     *
     * @param ?\Closure(SubAgent): (?list<\SugarCraft\Code\Tools\Tool>) $toolGrantResolver
     * @param ?\Closure(SubAgent): (?string) $systemPromptResolver per-agent
     *        system prompt, resolved agent by agent like the grants; null
     *        (the default) forwards `$request->systemPrompt` verbatim.
     *
     *
     * @return \Generator<AgentResult>
     */
    public function executeAll(array $agents, CompleteRequest $request, ?\Closure $toolGrantResolver = null, ?\Closure $systemPromptResolver = null): \Generator
    {
        // Straggler children an earlier teardown ran out of reap budget on are
        // collected BEFORE the early returns below, never after: cancelAll()
        // both produces those stragglers and sets wasCancelledByUser, so the
        // executeAll() immediately following a cancel always takes the first
        // early return — a sweep below it would let every cancelled run's
        // leftovers survive an extra generation by construction. One WNOHANG
        // syscall per tracked pid, and nothing at all when the list is empty.
        $this->sweepUnreapedChildren();

        // If cancelAll() was called before this executeAll(), cancel all pending
        // agents before they are even queued. This makes cancelAll() effective
        // when called before executeAll() iteration begins.
        if ($this->wasCancelledByUser) {
            $this->wasCancelledByUser = false;
            return;
        }

        if ($agents === []) {
            return;
        }

        $this->queue = [];
        /** @var array<string, SubAgent> $runAgents every agent of this run, for re-queuing one that failed */
        $runAgents = [];
        foreach ($agents as $agent) {
            $this->queue[$agent->id] = $agent;
            $runAgents[$agent->id] = $agent;
        }
        $this->attemptLog = [];
        $this->active = [];
        // Any pid still tracked at this point belongs to an abandoned run — a
        // caller that broke out of the previous generator left its children
        // running. (No in-repo caller does: WorkflowEngine and Chat both drain
        // the generator in full, and both build a single-use pool, so this
        // reset covers REUSED pools only. The single-use case is covered by
        // __destruct().) Wiping the map alone would leave them alive AND
        // untracked, so hand them to the deferred sweep instead; the sweep
        // itself costs one WNOHANG syscall per straggler and buys back every
        // child the last teardown's bounded reap had to give up on.
        //
        // Bounded (100ms) like cancelAll()'s. The full 100ms is only reachable
        // while something is genuinely outstanding — either a child just
        // signalled here, or one still tracked in $unreapedChildren (which on a
        // build without ext-posix means a worker nobody could signal, running
        // out its full executor timeout and costing every executeAll() the
        // whole window until it dies). With nothing outstanding the first sweep
        // finds an empty list and returns at once.
        $this->releaseForkedWorkers();
        $this->reapTerminatedWorkers();
        $this->cancelled = [];
        // Fixed once per run, BEFORE anything is dispatched: the budget bounds
        // the run as a whole, queue time included (see $timeBudgetSeconds).
        $this->runDeadlineNs = $this->timeBudgetSeconds === null
            ? null
            : hrtime(true) + (int) round($this->timeBudgetSeconds * 1_000_000_000);

        $executor = $this->executor ?? $this->createDefaultExecutor();
        $this->seats?->join($this);

        while ($this->queue !== [] || $this->active !== []) {
            // Fill up to maxConcurrent slots; a null cap fills all of them. An
            // agent that ran inline is done before the next could start, so its
            // result goes to the caller first: whoever keeps a record of the
            // run would else lose a whole fill of finished agents to a kill.
            while ($this->queue !== []
                && !$this->hasInlineResult()
                && ($this->maxConcurrent === null || count($this->active) < $this->maxConcurrent)
                && $this->hasSeat()
            ) {
                if ($this->startCheck !== null && !($this->startCheck)()) {
                    $this->dropQueue();
                    break;
                }
                $agent = $this->maxConcurrent === null ? array_shift($this->queue) : $this->dequeueNext();
                if ($agent === null) {
                    break;
                }

                if (isset($this->cancelled[$agent->id])) {
                    // A queued retry dropped here keeps its pending entry, and
                    // the loop's tail yields its last real attempt.
                    unset($this->cancelled[$agent->id]);
                    continue;
                }

                // The run's budget ran out while this agent waited for a slot
                // (or before the run began). Starting it now would spend work
                // the stage no longer has time for, so it settles TimedOut
                // without running — on every dispatch path, not just the
                // forking one, because nothing has started yet. A queued
                // RETRY settles on the attempt that did run instead: that
                // failure is the agent's real outcome.
                if ($this->runDeadlineNs !== null && hrtime(true) >= $this->runDeadlineNs) {
                    $result = isset($this->attemptLog[$agent->id])
                        ? $this->abandonRetry($agent->id, 'the time budget ran out while the retry waited for a slot')
                        : $this->budgetSpentResult($agent);
                    yield $result;
                    $this->haltQueueAfter($result);
                    continue;
                }

                $this->beginAttempt($agent->id);
                $agent->attempt = $this->attemptLog[$agent->id]['attempts'];
                $this->active[$agent->id] = $agent;

                // Build a per-agent request from the agent's task field so that
                // each agent's executor receives its own prompt. This ensures
                // parallel stages with non-identical prompts work correctly —
                // a future executor that uses $request->messages directly (rather
                // than the agent's task field) would otherwise receive only the
                // first task's prompt for all agents.
                //
                // `tools` gets the SAME per-agent treatment, and for a sharper
                // reason than prompt fidelity: a grant is a statement about the
                // agent that declared it, so forwarding one shared roster let
                // whichever agent the caller built the request from govern the
                // whole batch. With a resolver the batch is governed
                // agent by agent; without one the shared field forwards
                // verbatim, which is what every direct pool caller has today.
                $agentTools = $toolGrantResolver === null
                    ? $request->tools
                    : $toolGrantResolver($agent);

                // Same discipline as the grant line above: a system
                // prompt is a statement about the agent that declared it, and
                // forwarding one shared prompt let whichever agent the caller
                // built the request from SPEAK for the whole batch. Without a
                // resolver the shared field forwards verbatim — every direct
                // pool caller keeps exactly the behaviour it has today.
                $agentSystemPrompt = $systemPromptResolver === null
                    ? $request->systemPrompt
                    : $systemPromptResolver($agent);

                $agentRequest = new CompleteRequest(
                    model: $request->model,
                    messages: [
                        // A fork's inherited rows ride ahead of the delegated
                        // prompt; an empty list leaves the request literally
                        // the pre-fork shape.
                        ...$agent->inheritedContext,
                        ['role' => 'user', 'content' => $agent->task],
                    ],
                    tools: $agentTools,
                    systemPrompt: $agentSystemPrompt,
                    temperature: $request->temperature,
                    maxTokens: $request->maxTokens,
                );

                // Start agent — try forking if available, fall back to sync
                $this->startAgent($agent, $agentRequest, $executor);
            }

            if ($this->active === []) {
                if ($this->queue !== [] && !$this->hasSeat()) {
                    // The other pools of the stage hold every seat.
                    $this->idle();
                    continue;
                }
                break;
            }

            // Wait for at least one to complete
            $completedId = $this->waitForCompletion();
            if ($completedId === null) {
                continue;
            }

            $result = $this->extractResult($completedId);
            if ($result !== null) {
                // Audit WF-1(b): a failure with retries left goes back on the
                // queue instead of being yielded — and so does not stop a
                // fail-fast batch either; only an agent's FINAL result does.
                $agent = $runAgents[$completedId] ?? null;
                $attempts = $this->attemptLog[$completedId]['attempts'] ?? 1;
                $log = $this->attemptLog[$completedId] ?? null;
                $priorTokens = $log === null ? 0 : $log['tokens'] + ($log['last']->tokensUsed ?? 0);
                $priorCost = $log === null ? 0.0 : $log['cost'] + ($log['last']->costUsd ?? 0.0);
                if ($agent !== null && $this->retryAllowed($agent, $result, $attempts, $this->runDeadlineNs, $priorTokens, $priorCost)) {
                    $this->recordFailedAttempt($completedId, $result);
                    $agent->output = '';
                    $this->queue[$completedId] = $agent;
                    continue;
                }

                $result = $this->settleAttempts($completedId, $result, $agent, $attempts);
                yield $result;

                $this->haltQueueAfter($result);
            }
        }

        // A result still on disk is of an agent that had ended when cancelAll()
        // dropped the bookkeeping, and that nobody had looked at since. Its work
        // is done: without its result a resumed run would do it again.
        foreach ($runAgents as $agent) {
            if ($this->hasDecodableResult($agent->id) && ($result = $this->extractResult($agent->id)) !== null) {
                yield $this->settleAttempts($agent->id, $result, $agent, $this->attemptLog[$agent->id]['attempts'] ?? 1);
            }
        }

        // Retries queued but never started: cancel() or cancelAll() dropped
        // them, or a fail-fast stage emptied the queue. Each still owes its
        // caller the one result it was dispatched for — its last attempt's.
        foreach ($this->attemptLog as $agentId => $log) {
            if ($log['pending']) {
                yield $this->abandonRetry((string) $agentId, 'the run was stopped before the retry could start');
            }
        }
    }

    /**
     * Whether the stage this pool shares a width with has room for one more
     * agent. With its time spent a queued agent is settled, not started, and
     * needs none.
     */
    private function hasSeat(): bool
    {
        return $this->seats === null
            || $this->seats->free()
            || ($this->runDeadlineNs !== null && hrtime(true) >= $this->runDeadlineNs);
    }

    /** Whether an agent that ran in this process has a result nobody has taken yet. */
    private function hasInlineResult(): bool
    {
        foreach (array_diff_key($this->active, $this->activePids) as $agent) {
            if ($this->hasResult($agent->id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Empty the queue after a failed result when stopOnFirstFailure is set.
     *
     * One helper for both producers of a yielded result — a completed agent
     * and a queued one whose run budget ran out — so a budget timeout stops a
     * fail-fast batch exactly as any other failure does.
     */
    private function haltQueueAfter(AgentResult $result): void
    {
        if (!$this->stopOnFirstFailure || !$result->isFailure()) {
            return;
        }

        $this->dropQueue();
    }

    private function dropQueue(): void
    {
        foreach (array_keys($this->queue) as $queuedId) {
            $this->cancelled[$queuedId] = true;
        }
        $this->queue = [];
    }

    /**
     * How many times an agent may be re-run after a failed attempt: its own
     * {@see SubAgent::$maxRetries} (a workflow task's `retries`) or the
     * pool-wide floor, whichever is higher.
     */
    private function retriesFor(SubAgent $agent): int
    {
        return max(0, $agent->maxRetries, $this->maxRetries);
    }

    /**
     * Whether an agent that has just made its $attempts-th attempt and
     * produced $result runs again (audit WF-1(b)).
     *
     * Failed and TimedOut attempts are retried — an agent killed at its own
     * timeout gets a fresh one each attempt — but a Stopped one is not: that
     * is a cancellation, and re-running what the user stopped would undo the
     * cancel. Nothing is retried once the run was cancelled or its time
     * budget is spent: a retry started then would be killed, or never
     * started, at once, and the attempt that really ran is the more useful
     * result.
     *
     * The two budgets are independent (Option A of the C7' decision): a
     * STALLED expiry spends only the agent's restart budget
     * ({@see SubAgent::$stallRestarts}), and stall re-dispatches are
     * subtracted from the model-retry gate so an agent that went silent
     * never steals retries from a later model failure. When no stall was
     * ever granted the subtraction is zero and the comparison is the
     * original one, byte for byte.
     */
    private function retryAllowed(SubAgent $agent, AgentResult $result, int $attempts, ?int $deadlineNs, int $priorTokens = 0, float $priorCost = 0.0): bool
    {
        if (!$result->isFailure() || $result->status === AgentStatus::Stopped) {
            return false;
        }

        if ($this->wasCancelledByUser) {
            return false;
        }

        $stallsUsed = $this->attemptLog[$agent->id]['stalls'] ?? 0;
        $withinBudget = $result->stalled
            ? $stallsUsed < max(0, $agent->stallRestarts)
            : ($attempts - $stallsUsed) <= $this->retriesFor($agent);

        if (!$withinBudget) {
            return false;
        }

        if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
            return false;
        }

        if ($this->retryGate !== null) {
            $refusal = ($this->retryGate)($priorTokens + $result->tokensUsed, $priorCost + $result->costUsd);
            if ($refusal !== null) {
                $this->retryGateRefusals[$agent->id] = $refusal;

                return false;
            }
        }

        return true;
    }

    /**
     * Why a FAILED final result was not retried, for its error message — or
     * null when there is nothing to add: the agent succeeded, was cancelled,
     * or never asked for retries (whose results stay exactly as they were).
     */
    private function notRetriedReason(SubAgent $agent, AgentResult $result, int $attempts, ?int $deadlineNs): ?string
    {
        $retries = $this->retriesFor($agent);
        if (!$result->isFailure() || $result->status === AgentStatus::Stopped || $retries === 0) {
            return null;
        }

        if ($attempts > $retries) {
            return sprintf('failed on all %d attempts', $attempts);
        }

        if ($this->wasCancelledByUser) {
            return sprintf('not retried after attempt %d of %d: the run was cancelled', $attempts, $retries + 1);
        }

        if ($deadlineNs !== null && hrtime(true) >= $deadlineNs) {
            return sprintf('not retried after attempt %d of %d: the time budget was spent', $attempts, $retries + 1);
        }

        if (isset($this->retryGateRefusals[$agent->id])) {
            return sprintf('not retried after attempt %d of %d: %s', $attempts, $retries + 1, $this->retryGateRefusals[$agent->id]);
        }

        return null;
    }

    /** Count one dispatch of an agent in the current run's {@see $attemptLog}. */
    private function beginAttempt(string $agentId): void
    {
        if (!isset($this->attemptLog[$agentId])) {
            $this->attemptLog[$agentId] = [
                'attempts' => 1,
                'tokens' => 0,
                'cost' => 0.0,
                'startedAt' => null,
                'last' => null,
                'pending' => false,
                'stalls' => 0,
            ];

            return;
        }

        $this->attemptLog[$agentId]['attempts']++;
        $this->attemptLog[$agentId]['pending'] = false;
    }

    /**
     * Remember a failed attempt that is about to be retried. The attempt
     * before it (if any) moves into the running totals; this one is kept
     * whole as `last`, in case the retry never runs ({@see abandonRetry()}).
     */
    private function recordFailedAttempt(string $agentId, AgentResult $result): void
    {
        $log = &$this->attemptLog[$agentId];
        if ($log['last'] !== null) {
            $log['tokens'] += $log['last']->tokensUsed;
            $log['cost'] += $log['last']->costUsd;
        }
        if ($result->stalled) {
            $log['stalls'] = ($log['stalls'] ?? 0) + 1;
        }
        $log['last'] = $result;
        $log['startedAt'] ??= $result->startedAt;
        $log['pending'] = true;
    }

    /** An agent's final result, carrying every earlier attempt's spend. */
    private function settleAttempts(string $agentId, AgentResult $result, ?SubAgent $agent, int $attempts): AgentResult
    {
        $log = $this->attemptLog[$agentId] ?? null;
        if ($log === null || $log['last'] === null) {
            return $agent === null
                ? $result
                : self::foldAttempts($result, 1, 0, 0.0, null, $this->notRetriedReason($agent, $result, $attempts, $this->runDeadlineNs));
        }

        return self::foldAttempts(
            $result,
            $attempts,
            $log['tokens'] + $log['last']->tokensUsed,
            $log['cost'] + $log['last']->costUsd,
            $log['startedAt'],
            $agent === null ? null : $this->notRetriedReason($agent, $result, $attempts, $this->runDeadlineNs),
        );
    }

    /**
     * The result for an agent whose retry was queued but never started: its
     * last real attempt, with the reason the retry did not happen.
     */
    private function abandonRetry(string $agentId, string $reason): AgentResult
    {
        $log = $this->attemptLog[$agentId];
        $this->attemptLog[$agentId]['pending'] = false;
        /** @var AgentResult $last recorded by recordFailedAttempt(), which is what made the entry pending */
        $last = $log['last'];

        return self::foldAttempts(
            $last,
            $log['attempts'],
            $log['tokens'],
            $log['cost'],
            $log['startedAt'],
            sprintf('not retried after attempt %d: %s', $log['attempts'], $reason),
        );
    }

    /**
     * $result with the spend of the attempts before it added in, its start
     * moved back to the first attempt's, and $note appended to a failure's
     * message. A single attempt with nothing to note is returned untouched,
     * so an agent that was never retried yields exactly what it always did.
     */
    private static function foldAttempts(
        AgentResult $result,
        int $attempts,
        int $priorTokens,
        float $priorCost,
        ?\DateTimeImmutable $firstStartedAt,
        ?string $note,
    ): AgentResult {
        if ($attempts === 1 && $note === null) {
            return $result;
        }

        $error = $result->error;
        if ($note !== null) {
            $error = new \RuntimeException(
                ($error === null ? 'AgentWorkerPool: agent ' . $result->agentId . ' failed' : $error->getMessage())
                . ' [' . $note . ']',
            );
        }

        return new AgentResult(
            agentId: $result->agentId,
            status: $result->status,
            output: $result->output,
            error: $error,
            tokensUsed: $result->tokensUsed + $priorTokens,
            costUsd: $result->costUsd + $priorCost,
            startedAt: $firstStartedAt ?? $result->startedAt,
            completedAt: $result->completedAt,
            attempts: $attempts,
            stalled: $result->stalled,
        );
    }

    /**
     * Run one agent synchronously, inside the caller, bounded by the run's
     * time budget as well as by its own timeout.
     *
     * The pool cannot interrupt an inline run, so it hands the bound to the
     * executor instead: when the budget's remainder is tighter than the
     * agent's own {@see SubAgent::$timeout}, the executor is given a copy of
     * the agent carrying that remainder as its timeout, which every shipped
     * executor enforces itself — {@see ProcessExecutor} kills its worker at
     * it, {@see EngineExecutor} stops at the next progress event past it.
     * Before this the budget only decided whether an inline agent started;
     * once started it ran to its own timeout, however little of the stage's
     * time was left. Whole seconds, rounded up, because that is the unit of
     * SubAgent::$timeout. A TimedOut result that the budget caused says so,
     * like the forking path's {@see expireWorker()}.
     */
    private function executeInline(ExecutorInterface $executor, SubAgent $agent, CompleteRequest $request, ?int $deadlineNs): AgentResult
    {
        if ($deadlineNs === null) {
            return $executor->execute($agent, $request);
        }

        $remaining = ($deadlineNs - hrtime(true)) / 1_000_000_000;
        if ($remaining <= 0) {
            return $this->budgetSpentResult($agent);
        }

        $bound = max(1, (int) ceil($remaining));
        if ($agent->timeout > 0 && $agent->timeout <= $bound) {
            return $executor->execute($agent, $request);
        }

        $result = $executor->execute(self::withTimeout($agent, $bound), $request);
        // The budget caused a TimedOut only if the budget is actually spent:
        // the bound is ceil(remaining), so a run the bound stopped returns at
        // or past the deadline. One that times out sooner (its own failure,
        // or an executor that settles TimedOut at once) keeps its own error —
        // attributing it to a budget with time left was a wrong report, and
        // made the wording depend on how long the earlier work had taken.
        if ($result->status !== AgentStatus::TimedOut || hrtime(true) < $deadlineNs) {
            return $result;
        }

        return new AgentResult(
            agentId: $result->agentId,
            status: AgentStatus::TimedOut,
            output: $result->output,
            error: new \RuntimeException(sprintf(
                'AgentWorkerPool: agent %s ran past the %s s time budget it was dispatched under and was stopped.',
                $agent->id,
                self::formatSeconds((float) $this->timeBudgetSeconds),
            )),
            tokensUsed: $result->tokensUsed,
            costUsd: $result->costUsd,
            startedAt: $result->startedAt,
            completedAt: $result->completedAt,
        );
    }

    /**
     * $agent with a different timeout and nothing else changed — every
     * constructor argument is carried, so the executor sees the same agent.
     * Only the executor reads the copy; results, live output and telemetry
     * still go to the caller's SubAgent, matched by id.
     */
    private static function withTimeout(SubAgent $agent, int $timeout): SubAgent
    {
        $copy = new SubAgent(
            id: $agent->id,
            agent: $agent->agent,
            task: $agent->task,
            createdAt: $agent->createdAt,
            timeout: $timeout,
            maxRetries: $agent->maxRetries,
            isolation: $agent->isolation,
            permissionGate: $agent->permissionGate,
            teamId: $agent->teamId,
            teammateId: $agent->teammateId,
            // The G3 schema and the S2 model ask are part of WHAT the run is,
            // not how long it gets: dropping them made a budget-bounded stage
            // silently run unconstrained and off its asked model.
            outputSchema: $agent->outputSchema,
            model: $agent->model,
            // The stall ask rides too: it is part of how long the run is
            // allowed to be silent, and the every-argument law above says a
            // rebuild that drops it is a lie by omission.
            stallTimeout: $agent->stallTimeout,
            stallRestarts: $agent->stallRestarts,
            // The P1-6 effort and the C6 toolless flag ride too. Dated
            // 2026-12-11 (PS-PROBE): a budget-bounded stage silently lost its
            // declared reasoning effort — the same drop the two notes above
            // refuse, caught only on a loaded CI leg because the rebuild
            // branch runs when the budget's remainder is the tighter bound.
            effort: $agent->effort,
            toolless: $agent->toolless,
            askedModel: $agent->askedModel,
            step: $agent->step,
        );
        $copy->attempt = $agent->attempt;

        return $copy;
    }

    /**
     * Execute a single agent and return its result.
     *
     * WITH A {@see $forkedExecutor} THIS FORKS, exactly as {@see executeAll()}
     * does for a batch of one. That executor is the engine-backed one
     * ({@see EngineExecutor}), whose run is a whole agentic loop measured in
     * minutes, and a `/workflow` sequential stage calls this from a Fiber in
     * the TUI process: executed inline it froze the screen for the whole
     * stage, while the forking path runs it in a child and yields to the Fiber
     * on every poll ({@see waitForCompletion()}). Every other construction
     * keeps the direct call it always made. The request is forwarded verbatim —
     * the per-agent rebuild in executeAll() yields the same user turn, tools
     * and system prompt a single-agent caller already put on it.
     *
     * Either way a failed agent is retried exactly as {@see executeAll()}
     * retries one, and the result returned is its final attempt's, carrying
     * the spend of every attempt (audit WF-1(b)).
     */
    public function executeOne(SubAgent $agent, CompleteRequest $request): AgentResult
    {
        // A budget already spent refuses before any path runs, so not even
        // the executor's construction is paid for. A budget that remains
        // bounds the run itself: the forking path kills at it, the inline
        // path hands it to the executor ({@see executeInline()}).
        if ($this->timeBudgetSeconds !== null && $this->timeBudgetSeconds <= 0) {
            return $this->budgetSpentResult($agent);
        }

        if ($this->forkedExecutor !== null && !$this->customExecutor) {
            foreach ($this->executeAll([$agent], $request) as $result) {
                return $result;
            }

            return new AgentResult(
                agentId: $agent->id,
                status: AgentStatus::Stopped,
                error: new \RuntimeException('cancelled before it produced a result'),
                startedAt: $agent->startedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        $executor = $this->executor ?? $this->createDefaultExecutor();
        // The budget is a remainder handed over by the caller, so this call is
        // where its clock starts — for the first attempt and any retry alike.
        $deadlineNs = $this->timeBudgetSeconds === null
            ? null
            : hrtime(true) + (int) round($this->timeBudgetSeconds * 1_000_000_000);

        // The same retry rule executeAll() applies (audit WF-1(b)), inline:
        // there is no queue to put the agent back on, so it is simply run again.
        $log = ['attempts' => 0, 'tokens' => 0, 'cost' => 0.0, 'startedAt' => null];
        while (true) {
            $agent->attempt = ++$log['attempts'];
            $result = $this->executeInline($executor, $agent, $request, $deadlineNs);
            if (!$this->retryAllowed($agent, $result, $log['attempts'], $deadlineNs, $log['tokens'], $log['cost'])) {
                return self::foldAttempts(
                    $result,
                    $log['attempts'],
                    $log['tokens'],
                    $log['cost'],
                    $log['startedAt'],
                    $this->notRetriedReason($agent, $result, $log['attempts'], $deadlineNs),
                );
            }

            $log['tokens'] += $result->tokensUsed;
            $log['cost'] += $result->costUsd;
            $log['startedAt'] ??= $result->startedAt;
        }
    }

    /**
     * Number of agents currently executing.
     */
    public function activeCount(): int
    {
        return count($this->active);
    }

    /**
     * The width cap this pool was built with, or null when it dispatches every
     * agent it is given at once.
     */
    public function cap(): ?int
    {
        return $this->maxConcurrent;
    }

    /**
     * Agents submitted but not yet dispatched because the cap is full. Always
     * 0 for an uncapped pool, which drains its queue straight into dispatch.
     */
    public function queuedCount(): int
    {
        return count($this->queue);
    }

    /**
     * Why agents are running sequentially in the parent rather than forked, or
     * null while every dispatch has been concurrent. Names the cause the
     * operator can act on: no pcntl, or a fork that failed.
     */
    public function fallbackReason(): ?string
    {
        return $this->fallbackReason;
    }

    /**
     * Take the next submission for a freed seat when a width cap queues work:
     * the highest-priority waiter goes first, and equal priorities keep their
     * submission order (the first strictly-greater match wins, so the scan is
     * a stable priority-first drain). Uncapped batches never reach here —
     * they dispatch the whole queue in submission order through
     * {@see array_shift()}, where priority is inert by construction (no cap,
     * no contention). Retried submissions re-queue at the tail and keep their
     * own priority. There is no aging: a normal-priority waiter can be passed
     * over indefinitely while higher-priority work keeps arriving, which is
     * the documented cost of opting into priority lanes.
     */
    private function dequeueNext(): SubAgent
    {
        $bestKey = null;
        foreach ($this->queue as $key => $agent) {
            if ($bestKey === null || $agent->priority > $this->queue[$bestKey]->priority) {
                $bestKey = $key;
            }
        }

        $agent = $this->queue[$bestKey];
        unset($this->queue[$bestKey]);

        return $agent;
    }

    /**
     * Number of agents waiting to execute.
     */
    public function queueSize(): int
    {
        return count($this->queue);
    }

    /**
     * Cancel a specific agent by ID.
     *
     * If the agent is queued, it is removed from the queue.
     * If the agent is running on the forking path, its worker is killed
     * together with every process it started ({@see terminateWorker()}) and
     * it settles {@see AgentStatus::Stopped}. A synchronous dispatch is
     * already over by the time anything can call this — it ran inside the
     * caller — so there the executor's own cancel() is all there is.
     */
    public function cancel(string $agentId): void
    {
        if (isset($this->queue[$agentId])) {
            unset($this->queue[$agentId]);
            return;
        }

        if (isset($this->active[$agentId])) {
            $this->cancelled[$agentId] = true;
            // Only set on the injected-executor path; on the default path the
            // executor lives inside the forked child, so the signal below is the
            // only cancellation channel the parent has.
            $this->executor?->cancel($agentId);
            $this->terminateWorker($agentId);
        }
    }

    /**
     * Cancel all pending and running agents.
     *
     * Sets an internal flag so that a subsequent executeAll() call that has
     * not yet dispatched any agents will return immediately without running
     * anything. Every worker is signalled, but the result that one had written
     * by then is kept, and the executeAll() under way still yields it.
     */
    public function cancelAll(): void
    {
        $this->wasCancelledByUser = true;

        foreach (array_keys($this->queue) as $queuedId) {
            $this->cancelled[$queuedId] = true;
        }
        $this->queue = [];

        $this->executor?->cancelAll();

        // Signal every forked worker before dropping the bookkeeping — clearing
        // $active alone would orphan the children, leaving them running against
        // a pool nobody is reading any more.
        $this->releaseForkedWorkers();
        $this->active = [];

        // ...and then collect them. Nothing polls after cancelAll(), so a
        // signalled-but-unwaited child is a permanent zombie: one per worker,
        // in a TUI that lives for hours. Bounded (100ms total) so a child that
        // is slow to die costs a deferred reap rather than a frozen caller. A
        // worker whose kill went to the loop is reaped by that kill's own
        // chain instead (see terminatePid()), so on the loop this returns at
        // once.
        $this->reapTerminatedWorkers();
    }

    /**
     * Configure stopOnFirstFailure behavior for this pool instance.
     *
     * Called by WorkflowEngine::executeParallelStage() when the workflow has
     * $stopOnFirstFailure=true.  The flag is checked inside executeAll() after
     * each agent result is collected to cancel remaining queued agents on failure.
     *
     * Implementation chain: WorkflowBuilder::stopOnFirstFailure() -> WorkflowEngine
     * reads Workflow::$stopOnFirstFailure -> calls withStopOnFirstFailure() here ->
     * executeAll() checks $this->stopOnFirstFailure when yielding results.
     *
     * NOTE: This is an extension beyond the base 6-method spec — not in the
     * charmbracelet/crush AgentWorkerPool contract.
     */
    public function withStopOnFirstFailure(bool $stop): self
    {
        $clone = clone $this;
        $clone->stopOnFirstFailure = $stop;
        return $clone;
    }

    /**
     * A pool whose every {@see executeAll()} run (and {@see executeOne()}) is
     * bounded by $seconds of wall-clock time in total; null removes the bound.
     *
     * Each forked agent is killed — with every process it started — at the
     * EARLIER of its own {@see SubAgent::$timeout} and this budget, and an
     * agent still queued when the budget runs out settles TimedOut without
     * starting. An agent run inline (an injected executor, no pcntl, a
     * failed fork) is handed the budget's remainder as its timeout when that
     * is tighter than its own ({@see executeInline()}), so its executor stops
     * it there. A budget of zero or less is already spent. Called by
     * {@see \SugarCraft\Code\Workflows\WorkflowEngine} with what is left
     * of a stage's `config.timeout` (audit WF-1).
     *
     * A clone, like {@see withStopOnFirstFailure()}: the engine's shared pool
     * stays unbounded, and each dispatch gets a pool carrying its own stage's
     * remainder.
     */
    public function withTimeBudget(?float $seconds): self
    {
        $clone = clone $this;
        $clone->timeBudgetSeconds = $seconds;
        return $clone;
    }

    /**
     * A pool that starts an agent only while $seats has room, next to its own
     * width: several pools handed the same seats share one width. A clone,
     * like {@see withTimeBudget()}.
     */
    public function withSeats(?AgentSeats $seats): self
    {
        $clone = clone $this;
        $clone->seats = $seats;
        return $clone;
    }

    /**
     * A pool that re-runs every failed or timed-out agent up to $retries
     * times — or up to the agent's own {@see SubAgent::$maxRetries}, when
     * that is higher. The pool-wide half of the retry rule:
     * {@see AgentPoolConfig::$maxRetries} reaches a pool through here. 0 (the
     * default) leaves each agent to its own count; a negative value is 0.
     *
     * A retried agent goes back on the queue (inline, on {@see executeOne()}'s
     * direct path), each attempt gets its own timeout, and every attempt
     * shares the run's time budget. A cancelled agent is never retried, and
     * nothing is retried once the budget is spent. The run yields ONE result
     * per agent, its final attempt's, with every attempt's tokens and cost
     * folded in and {@see AgentResult::$attempts} counting them.
     *
     * A clone, like {@see withTimeBudget()}.
     */
    public function withMaxRetries(int $retries): self
    {
        $clone = clone $this;
        $clone->maxRetries = max(0, $retries);
        return $clone;
    }

    /**
     * wf-impl P1-7: a pool that asks $gate before re-running a failed agent
     * (see {@see $retryGate}); a refusal settles the agent on the attempt
     * that ran, its error naming why it was not retried. Null removes it.
     * A clone, like {@see withTimeBudget()}.
     *
     * @param ?\Closure(int, float): ?string $gate
     */
    public function withRetryGate(?\Closure $gate): self
    {
        $clone = clone $this;
        $clone->retryGate = $gate;
        $clone->retryGateRefusals = [];
        return $clone;
    }

    /**
     * A pool that asks $mayStart before each agent it takes off the queue:
     * false drops what waits there, as a failure does with
     * {@see withStopOnFirstFailure()}, and leaves the running ones to their
     * end. Null removes it. A clone, like {@see withTimeBudget()}.
     *
     * @param (\Closure(): bool)|null $mayStart
     */
    public function withStartCheck(?\Closure $mayStart): self
    {
        $clone = clone $this;
        $clone->startCheck = $mayStart;

        return $clone;
    }

    /**
     * The pool-wide retry floor {@see withMaxRetries()} set. Public for the
     * reason {@see workerProvider()} is: WorkflowEngine rebuilds a pool per
     * parallel stage and must carry this across.
     */
    public function maxRetries(): int
    {
        return $this->maxRetries;
    }

    /**
     * Returns the executor instance used by this pool.
     */
    public function executor(): ?ExecutorInterface
    {
        return $this->executor;
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    //
    // `protected`, NOT overridable. This banner used to say "overridable for
    // testing" and that was never true: the class is `final` (see the class
    // declaration), so no subclass can exist to override any of them, and
    // nothing in `src/`, `tests/` or `bin/` extends it. Thirteen methods sat
    // under a promise the type system forbids — five of them added by the
    // progress-publishing work without anyone re-reading the heading.
    //
    // `protected` rather than `private` is kept deliberately, for the one
    // thing it still buys: these are the seam a future non-final variant
    // would specialise, and demoting them to `private` would be a silent
    // narrowing of that option. Tests reach them through the public surface
    // or through reflection, never by subclassing. If you drop `final`, this
    // comment is what you have to update first.
    // -------------------------------------------------------------------------

    /**
     * Start an agent execution.
     *
     * When a custom executor is injected (e.g., for testing), runs synchronously
     * in the same process. When using the default ProcessExecutor, forks a child
     * process for true parallelism. The pool's concurrency management (dispatch
     * up to maxConcurrent, result collection, cancellation) is identical either way.
     *
     * ## FOUR DISPATCH PATHS, ONE OF WHICH IS LIVE
     *
     * Only the `pcntl_fork()` path publishes progress. It runs
     * {@see runStreaming()}, which mirrors each `Streaming` chunk into the
     * agent's progress file for {@see pumpProgress()} to pick up — the whole
     * mechanism behind the live split pane. The other three (an injected
     * `customExecutor`, a build without `pcntl`, and a failed `fork()`) call
     * `$executor->execute()` SYNCHRONOUSLY IN THE PARENT.
     *
     * Two consequences, and the second is the one that matters:
     *
     *  1. No progress is published, so `AgentManager::liveOutputs()` stays
     *     empty and the pane shows nothing for the agent.
     *  2. The parent is inside `execute()` for its whole duration, so the
     *     ReactPHP loop does not turn and {@see idle()} — the only
     *     `Fiber::suspend()` in `src/` — is never reached. Measured on the
     *     shipped workflow shapes: a parallel stage on the FORKING executor
     *     suspends ~111k times over a run; the same stage on an injected
     *     executor suspends ZERO times. So making the parent's `execute()`
     *     publish would write a file nothing gets a chance to read: there is
     *     no repaint to feed until the call returns, by which point
     *     `AgentManager::drain()` has settled the final text anyway.
     *
     * That is why this is documented rather than "fixed" by routing the
     * synchronous paths through `executeStream()`. Doing so would buy no
     * visible output while changing the interface method every injected
     * executor must implement — the pool's own tests inject mocks that stub
     * `execute()`. The blocking is the defect; publishing is not the fix for
     * it, and an asynchronous in-parent executor is its own change.
     *
     * ONE INJECTED EXCEPTION (workflow-update P2-1): an injected executor
     * implementing {@see ForksAskFreeAgents} is asked per agent, and an agent
     * it clears takes the `pcntl_fork()` path exactly as a non-injected pool's
     * would — live progress included. The `Workflow` tool's EngineExecutor
     * clears the agents whose tools cannot put a permission question.
     *
     * USER-FACING because the README tells you to inject an
     * `ExecutorInterface` to reach a real model — which silently opts you out
     * of the live pane. Stated under *Limitations* there too, so the person
     * who follows that advice is told before they wonder.
     */
    protected function startAgent(SubAgent $agent, CompleteRequest $request, ExecutorInterface $executor): void
    {
        // Every dispatch starts from a clean progress file, whichever path it
        // then takes, and BEFORE the work rather than after it.
        //
        // A child that is killed or crashes never gets to tidy up, and an
        // agent id is stable across a retry — so a stale tail left by an
        // earlier dispatch of the same id on this pool would be mirrored by
        // the first pumpProgress() as THIS run's live output: a pane showing
        // the answer to a question that is no longer being asked. Clearing it
        // in the parent's post-fork branch instead would race the child's
        // first append.
        $this->discardProgress($agent->id);

        // If a custom executor was injected, run synchronously.
        // PHPUnit mocks do not survive pcntl_fork across process boundaries.
        // The agent stays in $this->active until waitForCompletion extracts its result.
        //
        // P2-1: unless the injected executor clears THIS agent for forking
        // ({@see ForksAskFreeAgents}); then it takes the forking path below,
        // bookkeeping and all, and is told which dispatch it actually got.
        $askFree = $this->customExecutor && $executor instanceof ForksAskFreeAgents ? $executor : null;
        if ($this->customExecutor) {
            $why = $askFree === null ? 'an injected executor runs inline' : $askFree->forkRefusal($agent, $request);
            if ($why === null && !$this->pcntlForkAvailable()) {
                $why = 'pcntl_fork() is unavailable in this process';
            }
            if ($why !== null) {
                $askFree?->recordDispatch($agent, false, $why);
                $result = $this->executeInline($executor, $agent, $request, $this->runDeadlineNs);
                $this->storeResult($agent->id, $result);
                // Do NOT unset from active here — waitForCompletion handles removal
                return;
            }
        } elseif (!$this->pcntlForkAvailable()) {
            // Using the default ProcessExecutor without pcntl — sequential.
            $this->warnSequentialFallback();
            $result = $this->executeInline($executor, $agent, $request, $this->runDeadlineNs);
            $this->storeResult($agent->id, $result);
            // Do NOT unset from active here — waitForCompletion's sync-result
            // check (hasResult()) handles removal, same as the customExecutor
            // path above. Removing it here instead would drop the agent from
            // $active before executeAll()'s outer loop ever calls
            // waitForCompletion()/extractResult() for it, silently discarding
            // the result it just stored.
            return;
        }

        // Fork for true parallelism.
        $shellScope = \bin2hex(\random_bytes(8));
        $questions = $this->questions();
        $relay = $questions === null ? null : PermissionAskRelay::open();
        $pid = $this->forkProcess();
        if ($pid === -1) {
            $relay?->close();
            // Fork failed — execute synchronously. Same reasoning as above:
            // leave the agent in $active for waitForCompletion() to reap.
            $this->warnForkFailed();
            $askFree?->recordDispatch($agent, false, 'pcntl_fork() failed');
            $result = $this->executeInline($executor, $agent, $request, $this->runDeadlineNs);
            $this->storeResult($agent->id, $result);
            return;
        }

        if ($pid === 0) {
            if ($relay !== null && $executor instanceof AsksThroughRelay) {
                $executor->askOver($relay);
            }
            $this->runForkedChild($agent, $request, $executor, $shellScope);
        }
        $this->shellScopes[$pid] = $shellScope;
        if ($relay !== null) {
            $questions?->forked($agent, $relay);
        }

        $this->trackForkedChild($agent, $pid);
        $askFree?->recordDispatch($agent, true, null);
    }

    /**
     * The forked child's whole life: run the agent, store its result, leave.
     */
    private function runForkedChild(SubAgent $agent, CompleteRequest $request, ExecutorInterface $executor, string $shellScope): never
    {
        // Child process: execute, store the result, and leave. Three
        // things bear on HOW it leaves.
        //
        // 1. RAW TTY. An inherited raw-mode Tty's destructor clobbering
        //    the real terminal on the way out is fixed at the ROOT in
        //    sugar-core's PosixBackend::restore() (PID-aware; see #1406).
        // 2. EXIT STATUS. waitForCompletion() reports an agent from the
        //    reap when no result file arrived, so the status IS read by
        //    the parent — which is why a clean exit(0) after
        //    storeResult() beats ForkedChild::exitNow()'s self-SIGKILL
        //    here: the signal would describe a death on the success
        //    path. (This comment used to claim the parent never reads
        //    the exit code AND that the path was unreachable from
        //    bin/candy-code; both halves went stale — the parent reaps,
        //    and the pool fork path is wired. The old claim's own
        //    lesson: a justification that names a reader which does not
        //    exist, or denies one that does, prices the next fix wrong.)
        // 3. OUTPUT BUFFERS. The child inherits the parent's ob_*
        //    stack. At a normal exit(), shutdown FLUSHES those buffers —
        //    and the child shares the parent's stdout, so a level still
        //    holding the parent's un-emitted bytes would print them
        //    again from the wrong process: the class of accident the exit-path fix
        //    closed for the runner. Drain the levels without flushing
        //    (the BackgroundSessionRunner exitWorker() shape) before
        //    exiting clean.
        //
        // Nothing here catches: ProcessExecutor::checkBackpressure() throws
        // at >=80% machine memory used (PHPD-01) and spawnWorker() throws when proc_open() fails,
        // both BEFORE any result is written. The child then fatals on the
        // uncaught exception and this agent's only completion evidence is
        // its exit status — no signal, no crash, just a child that ends
        // without a result file. That is the 100%-reproducible shape of the
        // hang waitForCompletion() now closes by settling on the reap:
        // whatever the child fails to say for itself, the parent reports
        // from the exit status.
        LaunchContext::beginAgentShells($shellScope);
        try {
            $this->storeResult($agent->id, $this->runStreaming($executor, $agent, $request));
        } finally {
            // After the result, so a slow stop can never cost it: this child
            // may be at its deadline. Its shells end with it because their
            // rows do: nothing carries them to the parent.
            LaunchContext::endAgentShells();
        }

        while (\ob_get_level() > 0) {
            \ob_end_clean();
        }

        exit(0);
    }

    /**
     * Kill the background shells a finished or killed worker left. They run
     * in sessions of their own and may already have been orphaned, so
     * killTree() cannot be relied on to have reached them.
     */
    private function reapWorkerShells(int $pid): void
    {
        $scope = $this->shellScopes[$pid] ?? null;
        unset($this->shellScopes[$pid]);
        if ($scope !== null) {
            LaunchContext::reapAgentShells($scope);
        }
    }

    /**
     * The parent's half of a fork: own the child's pid, arm its deadline.
     */
    private function trackForkedChild(SubAgent $agent, int $pid): void
    {
        // Parent: remember which child owns this agent so waitForCompletion()
        // can reap exactly that PID. The agent already occupies its single
        // $active slot (added by executeAll() before dispatch) — adding a
        // second, differently-keyed entry here is what used to strand agents in
        // $active forever; see the $active docblock.
        $this->activePids[$agent->id] = $pid;
        $this->armDeadline($agent);

        // Dispatch time, so a worker that dies without writing a result still
        // yields a *timed* AgentResult (see workerDiedResult()). Only set when
        // nothing else has: SubAgent::$startedAt means "when execution actually
        // began", and AgentManager stamps it on the paths it drives itself.
        $agent->startedAt ??= new \DateTimeImmutable();
    }

    /**
     * Run one agent in the CHILD, publishing its partials as they arrive and
     * returning the terminal result.
     *
     * `executeStream()` rather than `execute()` because the two differ only in
     * whether the caller is told about the `Streaming` messages the worker was
     * already sending — `execute()` accumulates them into a local `$buffer`
     * that nothing outside that stack frame ever sees. Across a fork, "nothing
     * outside that stack frame" includes the entire parent process, which is
     * why a running sub-agent had no observable output at all.
     *
     * The LAST result wins: `ProcessExecutor::executeStream()` is documented to
     * end on a terminal one (complete, error, timeout, or a worker that died),
     * and `Streaming` results carry a chunk rather than an outcome. A generator
     * that somehow yielded nothing at all leaves the child with no result file,
     * which {@see waitForCompletion()} already reports from the exit status.
     */
    private function runStreaming(
        ExecutorInterface $executor,
        SubAgent $agent,
        CompleteRequest $request,
    ): AgentResult {
        $last = null;

        foreach ($executor->executeStream($agent, $request) as $result) {
            if ($result->status === AgentStatus::Streaming) {
                $this->publishProgress($agent->id, $result->output ?? '');
                continue;
            }

            $last = $result;
        }

        return $last ?? new AgentResult(
            agentId: $agent->id,
            status: AgentStatus::Failed,
            error: new \RuntimeException('Worker produced no terminal result'),
            startedAt: $agent->startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * Wait for at least one child process to complete.
     *
     * Returns the agent ID of the completed agent, or null if no agent
     * completed this cycle.
     */
    protected function waitForCompletion(): ?string
    {
        // Before the reap, so a child that finishes this cycle still has its
        // last partial mirrored — and so a caller that renders between polls
        // has something to render. See pumpProgress().
        $this->pumpProgress();
        $this->questions()?->poll();

        // Forked agents settle on the reap, never on a result-file poll. Tying
        // removal to the child's exit is what makes this total: the child is
        // guaranteed to exit exactly once, whereas its result file may never
        // appear at all (crash, OOM, SIGKILL, cancellation), and a waiter that
        // needed that file to show up is precisely what hung the pool.
        if ($this->activePids !== [] && function_exists('pcntl_waitpid')) {
            foreach ($this->activePids as $agentId => $pid) {
                // PHP coerces numeric-string array keys to int, so an agent
                // whose caller-supplied id is '42' comes back out of this
                // foreach as int(42) — and every consumer below is typed
                // string, under declare(strict_types=1). Cast once, here.
                $agentId = (string) $agentId;

                // cancel() is killing this worker on the loop: its walk still
                // signals the root by pid, so the root is not reaped (and its
                // deadline not re-fired) until that kill has settled.
                if (isset($this->killsInFlight[$pid])) {
                    continue;
                }

                $status = 0;
                // waitpid on OUR pid rather than pcntl_wait() for any child:
                // this pool runs inside a process that proc_open()s children of
                // its own (the executor's workers, tool calls, MCP servers), and
                // a bare pcntl_wait() would reap those too — stealing the exit
                // status their proc_close() is waiting on.
                $reaped = pcntl_waitpid($pid, $status, WNOHANG);
                if ($reaped === 0) {
                    // Still running — the only non-terminal answer, unless the
                    // agent has run out of time (WF-1).
                    if ($this->deadlinePassed($agentId)) {
                        return $this->expireWorker($agentId, $pid);
                    }

                    continue;
                }

                // $reaped === -1 means the child is gone but unwaitable: some
                // other waiter got there first. A SIGCHLD handler set to SIG_IGN
                // has the kernel auto-reap every child (sugar-pty's
                // SignalForwarder can install exactly that), and so does any
                // blanket wait() elsewhere in the process. Treating -1 as "not
                // yet" would strand this agent in $active with nothing left able
                // to remove it — the precise shape of permanent hang this waiter
                // exists to rule out — so it settles the agent too, with a
                // result that admits the exit status is unknowable.
                $this->reapWorkerShells($pid);
                $this->questions()?->ended($agentId);
                $agent = $this->active[$agentId] ?? null;
                $wasCancelled = isset($this->cancelled[$agentId]);
                unset(
                    $this->activePids[$agentId],
                    $this->active[$agentId],
                    $this->deadlines[$agentId],
                    $this->stallDeadlines[$agentId],
                    $this->cancelled[$agentId],
                );

                // The child left no readable result. Synthesize the failure
                // rather than returning an agent id that extractResult() will
                // decline: executeAll() yields one result per agent it
                // dispatched, and a silent drop here would report a killed
                // sub-agent as though it had never run. An agent cancel()
                // killed says so, rather than leaving the user to decode a
                // signal number (see terminateWorker()).
                if (!$this->hasDecodableResult($agentId)) {
                    $this->storeResult(
                        $agentId,
                        $wasCancelled
                            ? $this->cancelledResult($agentId, $agent)
                            : $this->workerDiedResult($agentId, $reaped === $pid ? $status : null, $agent),
                    );
                }

                return $agentId;
            }
        }

        // Synchronous paths (injected executor, fork unavailable, fork failed)
        // wrote their result inline and have no child to reap.
        foreach ($this->active as $agentId => $agent) {
            if (isset($this->activePids[$agentId])) {
                continue;
            }

            if ($this->hasResult($agent->id)) {
                unset($this->active[$agentId]);
                return $agent->id;
            }
        }

        // Nothing completed this cycle — idle briefly before the caller polls
        // again. Without this, the WNOHANG reap above turns executeAll()'s outer
        // loop into a hot CPU spin while forked children are still running.
        $this->idle();

        return null;
    }

    /**
     * Give up the CPU for one poll interval — to the event loop when there is
     * one, to the kernel otherwise.
     *
     * ## Why this is the seam that unfroze the TUI
     *
     * This is the ONLY point at which the parent process is idle while agents
     * run: everything above it is a WNOHANG reap or a `file_exists()`, and the
     * blocking `stream_select()` is in the CHILD. So it is also the only place
     * a synchronous `$engine->run()` can hand control back to anything.
     *
     * {@see \SugarCraft\Code\Chat::workflowRun()} runs the whole workflow
     * inside a `\Fiber` for exactly this reason. A fiber suspends its entire
     * call stack, however deep — `Chat` → `WorkflowEngine::run()` →
     * `executeParallelStage()` → `AgentManager::executeAll()` → here — and
     * resumes it where it stopped, which is what turns a call chain nobody was
     * going to rewrite into generators into a cooperatively scheduled one. The
     * `usleep()` it replaces is what the ReactPHP loop does with the interval
     * instead: repaint the frame.
     *
     * `Fiber::getCurrent()` rather than a constructor flag, because whether
     * suspending is legal is a property of the CALL, not of the pool: the same
     * pool instance is driven from a fiber by the TUI and from plain
     * synchronous code by `bin/` and by tests, and a fiber-less
     * `Fiber::suspend()` is a `FiberError`.
     *
     * A suspension is a yield, not a sleep: the driver resumes on its own
     * timer, so the poll interval is the driver's, not
     * {@see WAIT_POLL_INTERVAL_USEC}.
     */
    protected function idle(): void
    {
        // P2-1: the parent is waiting on children that cannot beat the
        // caller's heartbeat themselves (it is pid-bound), so it beats here.
        if ($this->activePids !== [] && $this->executor instanceof ForksAskFreeAgents) {
            $this->executor->whileForkedAgentsRun();
        }

        if (\Fiber::getCurrent() !== null) {
            if ($this->probeLoop && !self::loopOwnedByTurn()) {
                $this->armLoopProbe();
            }
            \Fiber::suspend();

            return;
        }

        // Verdict for AUD row 49 (P4-12 CC-1): this sleep is off the TUI loop in
        // production. The TUI reaches the pool through Chat::workflowRun(), a
        // Fiber stepped from a loop timer, and a forked turn child runs its turn
        // in a Fiber under LoopDrivenTurn, so both take the Fiber branch above.
        // The fiber-less callers are direct synchronous ones (bin/, tests, and
        // App::dispatchSkill, which has no production caller). The no-fork
        // blocking turn (EngineBackend::completeAsyncBlocking) runs its whole
        // turn on the TUI loop with no Fiber of its own; if a pool wait is
        // reached there, this sleep runs on that loop. This verdict did not
        // trace a fiber-less route from completeAsyncBlocking into idle(), so
        // that reach is conditional, not established. Either way the whole turn
        // already blocks that loop, so the sleep would add no new freeze.
        // Accepted residual (AUD 12.1 A4, row 49), not a wait the loop can host.
        usleep(self::WAIT_POLL_INTERVAL_USEC);
    }

    /**
     * Mark this process as a forked turn child whose turn runs on its own
     * event loop, so a teardown inside it never arms its kill timers there.
     *
     * WHY A PROCESS MARK AND NOT A FLAG ON EACH POOL. The turn's workflow and
     * agent runs build their own pools (WorkflowEngine's stage pools,
     * AgentManager's default), and those do not carry the Workflow tool's
     * `probeLoop: false`. The turn's loop stops the moment the turn returns, so
     * a kill armed on it could still be in its grace when the child exits,
     * leaving the worker running and unreaped. A synchronous kill finishes before
     * the turn returns, which is what the mark buys.
     *
     * Called by {@see \SugarCraft\Code\Backend\LoopDrivenTurn::run()}, which
     * undoes it with {@see leaveTurnOwnedLoop()} in its finally.
     */
    public static function enterTurnOwnedLoop(): void
    {
        self::$turnOwnedLoopPid = (int) getmypid();
    }

    /** Undo {@see enterTurnOwnedLoop()}. */
    public static function leaveTurnOwnedLoop(): void
    {
        self::$turnOwnedLoopPid = null;
    }

    /**
     * Whether this process is a forked turn child that {@see enterTurnOwnedLoop()}
     * marked. A probe armed on that loop would only be read by a kill the
     * turn's return outlives.
     */
    private static function loopOwnedByTurn(): bool
    {
        return self::$turnOwnedLoopPid === (int) getmypid();
    }

    /**
     * Queue one `futureTick()` that stamps {@see $loopTickNs} — run only if
     * the event loop actually turns while this run is suspended.
     *
     * WHY A PROBE AND NOT `\Fiber::getCurrent()`. A Fiber says a CALLER is
     * cooperatively scheduling the run; it does not say that caller is the
     * event loop. The TUI's workflow Fiber is resumed from a loop timer
     * ({@see \SugarCraft\Code\Chat::driveWorkflowFiber()}), but a Fiber can
     * equally be resumed by a plain `while` loop that never runs the event
     * loop at all — and a teardown that armed killTreeAsync()'s timers there
     * would wait for ticks that never come, leaving a worker that ignores
     * SIGTERM running and unreaped. The tick either runs or it does not, and that is exactly the
     * question. One probe at a time; a WeakReference so a queued tick never
     * keeps a dropped pool alive.
     */
    private function armLoopProbe(): void
    {
        if ($this->loopProbeArmed) {
            return;
        }
        $this->loopProbeArmed = true;

        $pool = \WeakReference::create($this);
        Loop::get()->futureTick(static function () use ($pool): void {
            $self = $pool->get();
            if ($self === null) {
                return;
            }
            $self->loopProbeArmed = false;
            $self->loopTickNs = hrtime(true);
        });
    }

    /**
     * Whether a teardown right now runs on a live event loop — the TUI thread,
     * where a synchronous tree kill freezes the frame, the keyboard and the
     * stream (audit R3) — rather than in synchronous code (`bin/`, a plain
     * `foreach` over executeAll(), a test) where nothing else is waiting.
     *
     * True when {@see armLoopProbe()}'s tick ran within {@see LOOP_FRESH_NS},
     * in the process that owns this pool: covers both a teardown inside the
     * loop-driven run itself (a deadline, a reused pool's reset) and one from
     * an ordinary loop callback while that run is suspended (a cancel()).
     */
    private function loopDriven(): bool
    {
        return $this->loopTickNs !== null
            && $this->resultDirOwnerPid === (int) getmypid()
            && hrtime(true) - $this->loopTickNs <= self::LOOP_FRESH_NS;
    }

    /**
     * Record when a just-forked agent runs out of time: the earlier of its
     * own {@see SubAgent::$timeout} from now and the run's budget deadline.
     * A non-positive timeout means the agent itself carries no bound (the
     * run's budget, if any, still applies).
     */
    private function armDeadline(SubAgent $agent): void
    {
        $deadline = null;
        $seconds = 0.0;
        $byBudget = false;

        if ($agent->timeout > 0) {
            $deadline = hrtime(true) + $agent->timeout * 1_000_000_000;
            $seconds = (float) $agent->timeout;
        }

        if ($this->runDeadlineNs !== null && ($deadline === null || $this->runDeadlineNs < $deadline)) {
            $deadline = $this->runDeadlineNs;
            $seconds = (float) $this->timeBudgetSeconds;
            $byBudget = true;
        }

        if ($deadline !== null) {
            $this->deadlines[$agent->id] = [$deadline, $seconds, $byBudget];
        }

        // The stall deadline is armed independently: an agent may carry an
        // idle bound with no absolute one at all, and must still expire when
        // it goes silent.
        if ($agent->stallTimeout > 0) {
            $this->stallDeadlines[$agent->id] = [
                hrtime(true) + $agent->stallTimeout * 1_000_000_000,
                (float) $agent->stallTimeout,
            ];
        }
    }

    private function deadlinePassed(string $agentId): bool
    {
        $deadline = $this->deadlines[$agentId] ?? null;
        $now = hrtime(true);

        if ($deadline !== null && $now >= $deadline[0]) {
            return true;
        }

        $stall = $this->stallDeadlines[$agentId] ?? null;
        if ($stall !== null && $this->questions()?->isAsking($agentId) === true) {
            // Silent because it waits for a person: its silence counts from the answer on.
            $this->stallDeadlines[$agentId][0] = $now + (int) ($stall[1] * 1_000_000_000);

            return false;
        }

        return $stall !== null && $now >= $stall[0];
    }

    /** Where the forked agents of this pool put their permission questions; null when nobody is there to answer. */
    private function questions(): ?ForkedQuestions
    {
        return !$this->customExecutor && $this->forkedExecutor instanceof AsksThroughRelay ? $this->forkedExecutor->questions() : null;
    }

    /**
     * Kill a forked agent that ran out of time — or ran out of speech, its
     * re-armable idle bound having gone unrenewed since its last published
     * progress byte — and settle it TimedOut, carrying the distinct cause on
     * {@see AgentResult::$stalled}.
     *
     * {@see ProcessContainment::killTree()}, like {@see terminateWorker()}
     * but straight to SIGKILL — an overrun is not a request to wind down. The
     * reason a stage overruns is almost always a process the
     * agent STARTED — a Bash command that never exits runs in its own
     * session (setsid), so signalling the forked PHP child alone leaves that
     * command running for nobody, which is the hang this bound exists to end.
     * The tree walk freezes and kills the child and every descendant.
     *
     * killTree() does not reap, so the root is collected here over the same
     * bounded window a teardown uses; one that is somehow still not gone goes
     * to the deferred sweep rather than blocking the poll. On a live event
     * loop the walk and that reap run over loop ticks instead
     * ({@see killOnLoop()}, audit R3): this runs inside the TUI's workflow
     * Fiber, on the loop's thread.
     *
     * A child that wrote its result in the instant before the kill keeps it:
     * the work finished, and a decodable result is the only evidence of that.
     */
    private function expireWorker(string $agentId, int $pid): string
    {
        $absolute = $this->deadlines[$agentId] ?? null;
        $stall = $this->stallDeadlines[$agentId] ?? null;
        $now = hrtime(true);
        $absoluteFired = $absolute !== null && $now >= $absolute[0];
        // When both bounds fire on the same poll the outer one is the honest
        // cause: the agent ran out of time, not merely out of speech.
        $stalled = !$absoluteFired && $stall !== null && $now >= $stall[0];

        $this->questions()?->ended($agentId);
        $agent = $this->active[$agentId] ?? null;
        unset(
            $this->deadlines[$agentId],
            $this->stallDeadlines[$agentId],
            $this->activePids[$agentId],
            $this->active[$agentId],
        );

        if ($this->loopDriven()) {
            // On the TUI's loop (audit R3): the walk and the reap run in loop
            // ticks and the agent settles now. killTreeAsync() SIGSTOPs the
            // root before it returns, so the result-file check below sees
            // exactly what the synchronous kill would have let it see.
            $this->unreapedChildren[$pid] = true;
            $this->killOnLoop($pid, 0.0, reapAfter: true);
        } else {
            ProcessContainment::killTree($pid);
            $this->reapWorkerShells($pid);

            $status = 0;
            $reaped = 0;
            for ($attempt = 0; $attempt < self::REAP_ATTEMPTS; $attempt++) {
                $reaped = pcntl_waitpid($pid, $status, WNOHANG);
                if ($reaped !== 0) {
                    break;
                }

                usleep(self::REAP_POLL_MICROSECONDS);
            }
            if ($reaped === 0) {
                $this->unreapedChildren[$pid] = true;
            }
        }

        if (!$this->hasDecodableResult($agentId)) {
            $this->storeResult($agentId, new AgentResult(
                agentId: $agentId,
                status: AgentStatus::TimedOut,
                output: null,
                error: $stalled
                    ? new \RuntimeException(sprintf(
                        'AgentWorkerPool: agent %s went silent for %s s without publishing progress and was killed, together with every process it started.',
                        $agentId,
                        self::formatSeconds($stall[1]),
                    ))
                    : new \RuntimeException(sprintf(
                        $absolute[2]
                            ? 'AgentWorkerPool: agent %s ran past the %s s time budget it was dispatched under and was killed, together with every process it started.'
                            : 'AgentWorkerPool: agent %s ran past its %s s timeout and was killed, together with every process it started.',
                        $agentId,
                        self::formatSeconds($absolute[1]),
                    )),
                startedAt: $agent?->startedAt,
                completedAt: new \DateTimeImmutable(),
                stalled: $stalled,
            ));
        }

        return $agentId;
    }

    /**
     * The result for an agent the run's budget ran out on before it started.
     * No startedAt: it never did.
     */
    private function budgetSpentResult(SubAgent $agent): AgentResult
    {
        return new AgentResult(
            agentId: $agent->id,
            status: AgentStatus::TimedOut,
            output: null,
            error: new \RuntimeException(sprintf(
                'AgentWorkerPool: the stage\'s time budget (%s s) was spent before agent %s could start, so it never ran.',
                self::formatSeconds(max(0.0, (float) $this->timeBudgetSeconds)),
                $agent->id,
            )),
            startedAt: null,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /** "30" for a whole number of seconds, "12.5" otherwise. */
    private static function formatSeconds(float $seconds): string
    {
        return rtrim(rtrim(sprintf('%.1f', $seconds), '0'), '.');
    }

    /**
     * Stop a forked worker AND every process it started (audit F-E2-rem,
     * WF-1-rem).
     *
     * {@see ProcessContainment::killTree()}, the walk the deadline path
     * ({@see expireWorker()}) and the engine's turn teardown use. This used to
     * be a single `posix_kill($pid, SIGTERM)` to the forked PHP child, and the
     * child is never where the work is: an engine-run stage
     * ({@see EngineExecutor}) runs Bash commands `setsid`-wrapped into their
     * OWN session and process group, plus the engine's own turn forks below
     * it, and the default worker's `php -r` process is `setsid`-wrapped too.
     * Signalling the root left all of them reparented to init and running —
     * a cancelled stage's `rm` loop, migration or `git push` finished anyway,
     * for nobody. The walk freezes the root, collects every descendant, and
     * signals each one and every process group they lead (never this
     * process's own group, which the forked worker shares).
     *
     * SIGTERM FIRST, with a {@see TERMINATE_GRACE_SECONDS} grace, then
     * SIGKILL for whatever is left — unlike the deadline path's straight
     * SIGKILL, because a cancel is a request, not an overrun: a command that
     * traps SIGTERM (a dev server, a script with a cleanup trap) gets its
     * chance to tidy up, and anything that handles it is SIGCONTed so a frozen
     * member can act on it. The worker itself installs no SIGTERM handler
     * (the one it inherits from a workflow run leaves through
     * `ForkedChild::exitNow()`), so the root normally dies on the first
     * signal; the grace is spent only on a member that ignores it, and the
     * wait ends the moment the whole set is gone. What the signal number used
     * to tell a user ("you cancelled this") is said outright now:
     * {@see waitForCompletion()} settles an agent {@see cancel()} marked as
     * {@see AgentStatus::Stopped} with a cancellation message.
     *
     * killTree() does not reap. This only kills — it never touches
     * $active/$activePids, so cancel() leaves the agent in place for
     * waitForCompletion() to reap and settle. (cancelAll() drops the
     * bookkeeping itself, because it tears the whole run down and nothing
     * polls afterwards; it hands the pids to {@see $unreapedChildren}
     * instead.) Without /proc or ext-posix's getpgrp, killTree() degrades to
     * the same SIGTERM-then-SIGKILL ladder against the root alone; without
     * ext-posix it does nothing, exactly like the guarded posix_kill() it
     * replaces. On a live event loop the grace runs over loop ticks
     * instead of on the caller's thread ({@see terminatePid()}, audit R3).
     */
    private function terminateWorker(string $agentId): void
    {
        $pid = $this->activePids[$agentId] ?? null;
        if ($pid === null) {
            return;
        }

        $this->terminatePid($pid, reapAfter: false);
    }

    /**
     * {@see terminateWorker()}'s kill, on whichever thread it is safe to spend.
     *
     * ON THE EVENT LOOP (audit R3 residual) — the TUI process, where the
     * workflow Fiber runs this pool and a cancel arrives from a key press —
     * the synchronous killTree() would hold the loop for up to
     * {@see TERMINATE_GRACE_SECONDS} of usleep() polling for a member that
     * ignores SIGTERM, plus escalate()'s own wait after the 9. So there it is
     * {@see killOnLoop()}: the same SIGTERM, and the grace and the 9 on loop
     * ticks.
     *
     * OFF THE LOOP — `bin/`, a plain foreach over executeAll(), a destructor —
     * it stays the synchronous killTree(): nothing else is waiting on the
     * thread, and there may be no loop turning to end an async grace.
     *
     * $reapAfter: whether the pool must reap the pid itself once the kill
     * settles (a released worker), rather than leave it to
     * {@see waitForCompletion()} (a cancel()led one still in $activePids). A
     * pid whose loop kill is already running is not killed twice; it only
     * picks up the reap.
     */
    private function terminatePid(int $pid, bool $reapAfter, bool $mayDefer = true): void
    {
        if (isset($this->killsInFlight[$pid])) {
            $this->killsInFlight[$pid] = $this->killsInFlight[$pid] || $reapAfter;

            return;
        }

        if ($mayDefer && $this->loopDriven()) {
            $this->killOnLoop($pid, self::TERMINATE_GRACE_SECONDS, $reapAfter);

            return;
        }

        ProcessContainment::killTree($pid, self::TERMINATE_GRACE_SECONDS);
        $this->reapWorkerShells($pid);
    }

    /**
     * Kill $pid's tree on the event loop and, if asked, reap it there too:
     * {@see ProcessContainment::killTreeAsync()}, then
     * {@see ProcessContainment::reapAsync()} over the same bounded window
     * {@see reapTerminatedWorkers()} spends in usleep(). A pid still not
     * collected after that window stays in {@see $unreapedChildren} for the
     * next sweep, exactly as a synchronous give-up does.
     *
     * The pid sits in {@see $killsInFlight} until the kill settles, which is
     * what stops the poll and the sweep from reaping a root the ladder is still
     * signalling by pid. The whole tree has its SIGTERM when killTreeAsync()
     * returns, and nobody in it stays stopped.
     */
    private function killOnLoop(int $pid, float $termGraceSeconds, bool $reapAfter): void
    {
        $this->killsInFlight[$pid] = $reapAfter;
        $loop = Loop::get();

        ProcessContainment::killTreeAsync($pid, $loop, $termGraceSeconds)->then(
            function () use ($pid, $loop): void {
                $reap = $this->killsInFlight[$pid] ?? false;
                unset($this->killsInFlight[$pid]);
                $this->reapWorkerShells($pid);
                if (!$reap) {
                    return;
                }

                ProcessContainment::reapAsync(
                    [$pid],
                    self::REAP_ATTEMPTS * self::REAP_POLL_MICROSECONDS / 1_000_000,
                    self::REAP_POLL_MICROSECONDS / 1_000_000,
                    $loop,
                )->then(function (array $left) use ($pid): void {
                    if ($left === []) {
                        unset($this->unreapedChildren[$pid]);
                    }
                });
            },
        );
    }

    /**
     * Move every tracked forked worker onto the deferred-reap list, after
     * asking it to stop.
     *
     * All three callers (cancelAll(), executeAll()'s reset of a previous run's
     * leftovers, and __destruct()) drop $activePids, which is the only record
     * the pool keeps of its children — so the signal and the hand-off have to
     * happen together or the children become unstoppable and unreapable in the
     * same statement.
     *
     * $mayDefer false forces the synchronous kill even on the loop — the
     * destructor's spelling ({@see terminatePid()}).
     */
    private function releaseForkedWorkers(bool $mayDefer = true): void
    {
        // By pid, not by agent id: a numeric-string agent id comes back out of
        // this foreach as int, and terminateWorker() is typed string (see
        // waitForCompletion()).
        foreach ($this->activePids as $agentId => $pid) {
            $this->questions()?->ended((string) $agentId);
            $this->unreapedChildren[$pid] = true;
            $this->terminatePid($pid, reapAfter: true, mayDefer: $mayDefer);
        }

        $this->activePids = [];
        $this->deadlines = [];
        $this->stallDeadlines = [];
    }

    /**
     * Collect the children {@see releaseForkedWorkers()} just signalled, over a
     * bounded WNOHANG window shared by all of them.
     *
     * Never an unflagged pcntl_waitpid(): killTree() signals nothing without
     * ext-posix, which is not guaranteed, and in exactly that build nothing signalled
     * the children at all — a blocking wait would then hang the caller on a
     * worker that is still happily running out its own timeout.
     */
    private function reapTerminatedWorkers(): void
    {
        for ($attempt = 0; $attempt < self::REAP_ATTEMPTS; $attempt++) {
            $this->sweepUnreapedChildren();
            // A child whose kill is running on the loop is reaped by that
            // kill's own chain (killOnLoop()); sleeping here for it would put
            // back the very loop block the async kill exists to remove.
            if (array_diff_key($this->unreapedChildren, $this->killsInFlight) === []) {
                return;
            }

            usleep(self::REAP_POLL_MICROSECONDS);
        }
    }

    /**
     * One non-blocking pass over the children an earlier teardown ran out of
     * budget on, so a straggler from run N is collected at run N+1 instead of
     * sitting as a zombie for the life of the process.
     *
     * Deliberately does not sleep or retry: anything still running here gets
     * looked at again next run. See {@see $unreapedChildren} for why this walks
     * a tracked list rather than calling pcntl_waitpid(-1, ...).
     */
    private function sweepUnreapedChildren(): void
    {
        if (!function_exists('pcntl_waitpid')) {
            return;
        }

        $status = 0;
        foreach (array_keys($this->unreapedChildren) as $pid) {
            // Its loop kill may still be signalling it by pid (killsInFlight).
            if (isset($this->killsInFlight[$pid])) {
                continue;
            }
            // 0 means "still running, nothing reaped yet"; $pid means reaped;
            // -1 means unwaitable (already reaped, or never ours) — both of the
            // latter are terminal.
            if (pcntl_waitpid($pid, $status, WNOHANG) !== 0) {
                unset($this->unreapedChildren[$pid]);
            }
        }
    }

    /**
     * Whether a result file exists AND parses back into an AgentResult.
     *
     * {@see hasResult()} is file_exists(), which a child SIGKILLed between
     * file_put_contents()'s open(O_TRUNC) and its write() satisfies with a
     * 0-byte file. Gating the synthesis below on mere existence would then skip
     * it, extractResult() would return null, and executeAll() would yield
     * *nothing at all* for an agent it dispatched — the same "an agent settles
     * without a result" defect the synthesis exists to close, just through a
     * narrower window. Decoding is the only honest test of "a result arrived".
     *
     * Non-destructive on purpose: the caller's own extractResult() still needs
     * the file.
     */
    private function hasDecodableResult(string $agentId): bool
    {
        if (!$this->hasResult($agentId)) {
            return false;
        }

        $data = @file_get_contents($this->resultFile($agentId));
        if (!is_string($data) || $data === '') {
            return false;
        }

        $decoded = json_decode($data, true);

        return is_array($decoded) && $this->arrayToResult($decoded) !== null;
    }

    /**
     * The result for a forked agent {@see cancel()} killed before it wrote one
     * of its own: {@see AgentStatus::Stopped}, the status a cancellation has
     * everywhere else (AgentManager maps it to `stopped`), timed like
     * {@see workerDiedResult()}.
     */
    private function cancelledResult(string $agentId, ?SubAgent $agent): AgentResult
    {
        return new AgentResult(
            agentId: $agentId,
            status: AgentStatus::Stopped,
            output: null,
            error: new \RuntimeException(
                'AgentWorkerPool: agent ' . $agentId . ' was cancelled; its worker and every process it '
                . 'started were killed before it wrote a result.'
            ),
            startedAt: $agent?->startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * Terminal result for a forked worker that exited without leaving a
     * readable one.
     *
     * The wait status is decoded into the message because "the sub-agent
     * produced nothing" and "the sub-agent was killed by SIGKILL" are very
     * different things to a user staring at a failed workflow stage. A null
     * $status means the child was reaped by someone else (see
     * waitForCompletion()), so no status was ever ours to read.
     *
     * completedAt is stamped because every other AgentResult in the library
     * carries one: {@see AgentManager::drain()} mirrors the pair onto the
     * SubAgent, and a terminal result with both timestamps null makes
     * {@see AgentResult::durationMs()} and SubAgent::elapsedSeconds() report a
     * flat 0s in the status strip and the dashboard. startedAt comes from the
     * SubAgent, stamped at dispatch by {@see startAgent()} — the reap is the
     * moment we learned the worker was dead, which is the most this path can
     * honestly claim about when it actually died.
     */
    private function workerDiedResult(string $agentId, ?int $status, ?SubAgent $agent = null): AgentResult
    {
        // No function_exists() guards on the pcntl_w*() family: the only caller
        // is inside a function_exists('pcntl_waitpid') branch, and pcntl is one
        // extension — if waitpid is loaded, so is the rest of it.
        if ($status === null) {
            $reason = 'is gone, but its exit status had already been collected by another '
                . 'waiter (a SIGCHLD handler, or a wait() elsewhere in this process), so how '
                . 'it died is unknowable';
        } elseif (pcntl_wifsignaled($status)) {
            $reason = 'was killed by signal ' . pcntl_wtermsig($status);
        } elseif (pcntl_wifexited($status)) {
            $reason = 'exited with code ' . pcntl_wexitstatus($status);
        } else {
            // Unreachable in practice — a WNOHANG wait without WUNTRACED only
            // ever returns an exited-or-signalled status — but a status neither
            // macro claims must still produce a terminal result rather than an
            // undefined $reason.
            $reason = 'exited abnormally';
        }

        return new AgentResult(
            agentId: $agentId,
            status: AgentStatus::Failed,
            output: null,
            error: new \RuntimeException(
                'AgentWorkerPool: worker process for agent ' . $agentId . ' ' . $reason
                . ' before writing a result.'
            ),
            startedAt: $agent?->startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * Store result to a temp file for inter-process communication.
     *
     * Uses JSON rather than serialize() — the result is a plain DTO (a status
     * enum, scalars, and an optional error message), so there is no need for
     * unserialize()'s arbitrary-class instantiation on the read side, which is
     * a latent security smell even when the file is one we wrote ourselves.
     *
     * If json_encode() still fails despite resultToArray() sanitizing
     * non-finite floats (belt-and-suspenders for any future field that isn't
     * JSON-safe), we must NOT skip the write: hasResult()/waitForCompletion()
     * key entirely off file_exists(), so a skipped write leaves the agent
     * stuck in $active forever and executeAll()'s outer loop never
     * terminates — a silent infinite hang, strictly worse than the busy-spin
     * this IPC mechanism replaced. Fall back to a minimal failure payload
     * (all-scalar, always JSON-safe) so the pool always makes progress.
     */
    protected function storeResult(string $agentId, AgentResult $result): void
    {
        $this->ensureResultDir();
        $file = $this->resultFile($agentId);
        $json = json_encode($this->resultToArray($result), JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            $json = json_encode([
                'agentId' => $agentId,
                'status' => AgentStatus::Failed->value,
                'output' => null,
                'errorMessage' => 'AgentWorkerPool: failed to encode agent result to JSON for IPC.',
                'tokensUsed' => 0,
                'costUsd' => 0.0,
                'startedAt' => null,
                'completedAt' => null,
            ]);
        }

        file_put_contents($file, $json === false ? '' : $json);
    }

    /**
     * Check if a result file exists.
     */
    protected function hasResult(string $agentId): bool
    {
        return file_exists($this->resultFile($agentId));
    }

    /**
     * Read and delete the result file for a completed agent.
     */
    protected function extractResult(string $agentId): ?AgentResult
    {
        $file = $this->resultFile($agentId);
        if (!file_exists($file)) {
            return null;
        }

        $data = file_get_contents($file);
        @unlink($file);
        // The result supersedes every partial that led to it, and
        // AgentManager::drain() is about to write it onto the SubAgent.
        $this->discardProgress($agentId);

        if ($data === false || $data === '') {
            return null;
        }

        $decoded = json_decode($data, true);
        if (!is_array($decoded)) {
            return null;
        }

        return $this->arrayToResult($decoded);
    }

    /**
     * Path to the temp result file for an agent, inside this pool instance's
     * private IPC directory.
     *
     * The agent id is hashed rather than passed through basename(): the id is
     * caller-supplied, and basename() was only ever incidental sanitisation —
     * it still lets through names that collide with siblings ('.result') or
     * that are not valid filenames. A hash is total, collision-free in
     * practice, and identical in the parent and in a forked child.
     */
    protected function resultFile(string $agentId): string
    {
        return $this->resultDir . '/' . hash('sha256', $agentId) . '.result';
    }

    /**
     * Path to the append-only file a forked worker streams its partial output
     * through, alongside {@see resultFile()} and in the same private dir.
     */
    protected function progressFile(string $agentId): string
    {
        return $this->resultDir . '/' . hash('sha256', $agentId) . '.progress';
    }

    /**
     * Append one chunk of a running agent's output. Called in the CHILD.
     *
     * Append-only and unbuffered, because the reader is a live TUI: the point
     * is that a partial answer is visible before the whole one exists. A
     * parent that reads mid-write sees a truncated tail, which is the correct
     * thing for a progress pane to show and is corrected by the next poll —
     * so no locking, whose cost would be paid on every chunk to prevent a
     * flicker.
     */
    protected function publishProgress(string $agentId, string $chunk): void
    {
        if ($chunk === '') {
            return;
        }

        $this->ensureResultDir();
        @file_put_contents($this->progressFile($agentId), $chunk, FILE_APPEND);
    }

    /**
     * Mirror every running agent's published progress onto the SubAgent this
     * pool holds. Called in the PARENT, once per poll.
     *
     * ## Why this exists at all
     *
     * `SubAgent::$output` had exactly one writer on the pool path:
     * {@see AgentManager::drain()}, which settles the FINAL text when a result
     * arrives — and sets the status terminal in the same breath. So a
     * pool-executed sub-agent was, at every instant of its life, either
     * running with an empty buffer or finished. Anything filtering for "is
     * producing text right now" — which is precisely what
     * {@see AgentManager::liveOutputs()} does, and through it the split-pane
     * compositor's activation policy — could therefore never see one, no
     * matter how long the agent ran or how much it said.
     *
     * That is why making `/workflow run` asynchronous was necessary but not
     * sufficient for the pane to appear: a frame that painted mid-run would
     * have had nothing to paint. This is the other half.
     *
     * The file is stat'd every poll and read only when its length has changed
     * since the last poll, so a poll with no growth costs one stat. A poll that
     * sees a change verifies the mirror before it extends it: the whole file is
     * read, its first {@see $progressOffsets} bytes are compared with the
     * buffer, and only then are the bytes past them appended. That is what
     * mirrors an in-place rewrite which grows the file. The offset is tied to
     * the buffer (see the invariant in the body) and is dropped with the file
     * at dispatch and when the result is collected.
     *
     * Declared behaviour change (2026-11-16): a same-size in-place rewrite of
     * bytes that were already mirrored is not mirrored. It leaves the length
     * unchanged, so a poll that stats the file sees nothing to verify. The
     * shrink to zero resets the mirror at once, and only a poll that observes
     * size 0 runs that reset. A file shrunk to zero and regrown between two
     * polls is rebuilt or extended by the prefix comparison, so the buffer is
     * never joined to bytes that differ from the mirror. The one exception is a
     * regrow to exactly the mirrored length with no poll observing size 0. A
     * stat cannot tell that from a same-size in-place rewrite, so it falls under
     * the same trade-off and is not mirrored until the length next changes.
     *
     * Cost of the verification: a poll that sees growth reads the whole file,
     * not only the appended bytes. The earlier tail read only the appended
     * bytes, but it could not see a growing rewrite, and no cheaper check can:
     * detecting a changed byte requires reading it.
     */
    protected function pumpProgress(): void
    {
        foreach ($this->activePids as $agentId => $_pid) {
            $agent = $this->active[(string) $agentId] ?? null;
            if ($agent === null || $agent->isComplete() || $agent->isStopped()) {
                continue;
            }

            $id = (string) $agentId;
            $path = $this->progressFile($id);

            // Stat first. PHP caches stat results for the last file touched,
            // so the cache is cleared for this path before reading its size.
            clearstatcache(true, $path);
            $size = @filesize($path);
            if ($size === false) {
                continue;
            }

            // The mirror invariant: $agent->output holds the first $offset bytes
            // of the progress file, where $offset is the length the mirror was
            // last built from. When the file and the buffer both still have that
            // length there is nothing to do, and that is the only case in which
            // an in-place rewrite goes unseen (the declared same-size trade-off).
            $offset = $this->progressOffsets[$id] ?? 0;
            $mirrored = \strlen($agent->output);
            if ($size === $offset && $mirrored === $offset) {
                continue;
            }

            // Shrunk to zero: drop the mirror and the offset at once, so a
            // regrowth before the next poll is rebuilt from byte 0 and not joined
            // to the old buffer. Reading an empty file would not tell this case
            // apart from an unreadable one.
            if ($size === 0) {
                $agent->output = '';
                unset($this->progressOffsets[$id]);
                continue;
            }

            // Any other change is verified against the whole file. Growth alone
            // cannot tell an append from a rewrite that grew the file, so the
            // mirrored prefix is compared before any new bytes are taken from it.
            $full = self::readProgressRange($path, 0, $size);
            if ($full === '') {
                // Unreadable, or truncated to zero between the stat and the read.
                // A read that is short but not empty is not this case: it is
                // mirrored below as the file's current content. The buffer is
                // still the first $offset bytes of the file as of its last build,
                // so the offset stays. Dropping it would make the next readable
                // poll look like a rebuild, and report a change (status and stall
                // deadline) for bytes that did not change.
                continue;
            }

            $intact = $mirrored === $offset
                && \strlen($full) >= $offset
                && ($offset === 0 || substr_compare($full, $agent->output, 0, $offset) === 0);
            if ($intact) {
                $delta = (string) substr($full, $offset);
                if ($delta === '') {
                    continue;
                }

                // `.=` on a buffer the pump owns reuses it in place.
                $agent->output .= $delta;
            } else {
                $agent->output = $full;
            }
            $this->progressOffsets[$id] = \strlen($full);

            // Only now, and only for an agent that has actually said
            // something: `pending` is what settleAbandoned() distinguishes a
            // never-dispatched task by, and `streaming` is what every
            // liveness-aware reader means by "working".
            $agent->status = SubAgent::STATUS_STREAMING;

            // Progress is speech: a worker that publishes new bytes renews
            // its idle bound, so only a SILENT agent ever expires for it
            // (Option A of the C7' decision — no new timers, the bound is
            // just a timestamp the next poll compares against).
            if ($agent->stallTimeout > 0) {
                $this->stallDeadlines[(string) $agentId] = [
                    hrtime(true) + $agent->stallTimeout * 1_000_000_000,
                    (float) $agent->stallTimeout,
                ];
            }
        }
    }

    /**
     * The $length bytes of a progress file from $offset, or '' when it cannot
     * be opened or read. Only {@see pumpProgress()} calls this, and only for a
     * range it has just stat'd. A read that returns fewer bytes than statted
     * (the file was truncated after the stat, to a non-zero length) returns
     * those bytes, and pumpProgress() mirrors them as the file's content at
     * that read; it does not wait for the next poll.
     */
    private static function readProgressRange(string $path, int $offset, int $length): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }

        try {
            if (fseek($handle, $offset) !== 0) {
                return '';
            }
            $chunk = fread($handle, $length);
        } finally {
            fclose($handle);
        }

        return \is_string($chunk) ? $chunk : '';
    }

    /** Drop one agent's progress file; its result supersedes it. */
    protected function discardProgress(string $agentId): void
    {
        @unlink($this->progressFile($agentId));
        unset($this->progressOffsets[$agentId]);
    }

    /**
     * Build an unpredictable, process-qualified path for a pool's IPC directory.
     *
     * The random suffix is what defeats the symlink/pre-creation attack the old
     * fixed path invited; the PID keeps the name self-describing when a stale
     * directory has to be tracked down by hand.
     */
    private static function makeResultDirPath(): string
    {
        try {
            $suffix = bin2hex(random_bytes(8));
        } catch (\Throwable) {
            // random_bytes() only fails when the CSPRNG is unavailable; a
            // unique-but-guessable name is still better than a shared one.
            $suffix = str_replace('.', '', uniqid('', true));
        }

        return sys_get_temp_dir() . '/' . self::RESULT_DIR_PREFIX . getmypid() . '_' . $suffix;
    }

    /**
     * Create this pool's private IPC directory on first write.
     *
     * 0700 keeps agent output (which can contain anything the model produced)
     * out of other local users' reach and stops them planting symlinks for us
     * to write through. Called from storeResult() only — the read-side helpers
     * work off the path alone, so merely polling for a result never litters
     * temp with directories.
     */
    private function ensureResultDir(): void
    {
        if (is_dir($this->resultDir)) {
            return;
        }

        // Concurrent forked children race to create the shared directory; the
        // loser's mkdir() fails but the directory it needed now exists.
        if (!@mkdir($this->resultDir, 0700, true) && !is_dir($this->resultDir)) {
            throw new \RuntimeException(
                'AgentWorkerPool: could not create the IPC directory ' . $this->resultDir
            );
        }

        $this->stampResultDirSentinel();
    }

    /**
     * (M-1) License the startup reaper over this pool's IPC directory.
     *
     * A killed daemon (SIGKILL, a fatal under the destructor) never runs the
     * teardown below, and the `sc_pool_*` directories were consequently in NO
     * sweep — the flat-file sweep in
     * {@see \SugarCraft\Code\Support\ToolIpcFiles} only knows payload FILES,
     * and its directory sibling only knew `bg_*` daemons. The creator stamp is
     * the same authority the bg reaper demands: a forged name/uid/age cannot
     * make a foreign directory pruneable, only this write can.
     *
     * The CONTENT is the owner's kernel start time (`/proc` field 22, empty
     * when procfs cannot answer), not a bare touch: the pid baked into the
     * directory name is recyclable, so the reaper needs (pid, startTicks)
     * identity — the {@see \SugarCraft\Code\Support\Daemonize::isSameProcess()}
     * idiom — to refuse a live owner's idle directory. Racing forked children
     * all hold the same inherited {@see $resultDirOwnerPid}, so a re-stamp
     * writes the same bytes; idempotence is by construction.
     *
     * Best-effort by design: a directory that cannot be stamped still works
     * for its owner (whose destructor cleans it); it only forfeits the
     * courtesy of the posthumous reap, which is exactly the pre-fix state.
     */
    private function stampResultDirSentinel(): void
    {
        $marker = rtrim($this->resultDir, '/') . '/' . SafeDelete::SENTINEL;
        if (is_file($marker)) {
            return;
        }

        $startTicks = ProcessTree::stat($this->resultDirOwnerPid)['startTicks'] ?? null;
        @file_put_contents($marker, (string) ($startTicks ?? ''));
    }

    /**
     * Whether pcntl_fork() is available in this process.
     *
     * Factored out (rather than calling function_exists('pcntl_fork') inline)
     * so a test can force the sequential-fallback path deterministically via
     * the forcePcntlUnavailableForTesting seam, without requiring a real
     * environment that lacks the pcntl extension.
     */
    protected function pcntlForkAvailable(): bool
    {
        if ($this->forcePcntlUnavailableForTesting !== null) {
            return !$this->forcePcntlUnavailableForTesting;
        }

        return function_exists('pcntl_fork');
    }

    /**
     * `pcntl_fork()`, behind a seam so the failure arm can be driven.
     *
     * Factored out for exactly the reason {@see pcntlForkAvailable()} was, and
     * with more need: "pcntl is missing" can at least be simulated by claiming
     * it is, whereas "the fork failed" is a kernel resource verdict. Without
     * this seam {@see startAgent()}'s `-1` branch was unreachable from any
     * test, which is a large part of how it went so long emitting nothing.
     *
     * @return int the child PID in the parent, 0 in the child, -1 on failure
     */
    private function forkProcess(): int
    {
        if ($this->forceForkFailureForTesting) {
            return -1;
        }

        return \SugarCraft\Code\Support\ForkedChild::forkProcess();
    }

    /**
     * How many `pcntl_fork()` calls this pool has actually lost.
     *
     * The once-per-pool warning answers "is this install degrading?"; this
     * answers "how many dispatches did this pool lose its concurrency to?".
     * The two events are different counts — a pool that forks into a wall of
     * EAGAIN logs one line and reports N here.
     */
    public function forkFailureCount(): int
    {
        return $this->forkFailureCount;
    }

    private int $forkFailureCount = 0;

    /**
     * Report, once per pool, that a `pcntl_fork()` actually FAILED.
     *
     * A FAILED FORK AND AN ABSENT `pcntl` ARE DIFFERENT EVENTS, and until this
     * existed they were indistinguishable to the operator: both degrade to
     * sequential execution in the parent, and only one of them said so. The
     * distinction is the actionable part. A build without `pcntl` is a static
     * fact about the installation, fixed by installing an extension, and it
     * will be true for every pool in every run. A fork that returns -1 is a
     * runtime resource verdict — `EAGAIN` for `RLIMIT_NPROC`, `ENOMEM` for
     * memory — which may clear by itself, may be caused by this application's
     * own concurrency, and tells the operator to look at limits rather than at
     * packages. That is why the errno is named rather than merely the outcome.
     *
     * `error_log()` AND NOT THE MID-SESSION TRANSCRIPT SEAM, under the rule the
     * two tool-call parsers' class doc-blocks state — a notice reaches
     * {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::warn()} if and
     * only if the emitter did not produce what the caller asked for. The answer
     * is NO here, checked at the arm rather than assumed: {@see startAgent()}'s
     * `-1` branch falls straight through to `$executor->execute($agent,
     * $request)` and `storeResult()`, byte for byte what the
     * `pcntlForkAvailable()` arm above it does, so the agent still runs and its
     * result is still stored and reaped. What is lost is CONCURRENCY, which is
     * not an action the model can take and not a row worth re-sending to it on
     * every subsequent turn. Same answer as {@see warnSequentialFallback()},
     * same reasoning, different event.
     *
     * ONCE PER POOL, matching the sibling and for the sibling's reason: the
     * alternative is one line per dispatched agent, and a pool that has run out
     * of processes is precisely the one about to dispatch many. The cost is
     * that a fork failure which clears and later recurs is logged only the
     * first time; the TOTAL is surfaced two ways now: the accessor
     * {@see forkFailureCount()} answers a caller that is still running, and
     * one closing `error_log()` line from `__destruct()` answers the case the
     * accessor never could — a pool whose last dispatch was also its last
     * observer, which used to die with its fork failures counted by nobody.
     * The census pairing was the blocker, not the want: this site ships in
     * the same commit as its StderrEmitterCensusTest roster bump, the rule
     * that closed the latch gap in the first place.
     */
    private function warnForkFailed(): void
    {
        // Counted per event, BEFORE the once-per-pool latch: the
        // latch governs the log line, never the counter.
        $this->forkFailureCount++;
        $this->fallbackReason = 'pcntl_fork() failed; the agent ran sequentially in the parent';

        if ($this->forkFailureWarned) {
            return;
        }

        $this->forkFailureWarned = true;

        // Guarded rather than called bare: this arm is reachable through the
        // testing seam on a build where `pcntl_fork()` itself was never called,
        // and `pcntl_strerror(0)` reports "Success", which is the one thing
        // this line must not say.
        $errno = \function_exists('pcntl_get_last_error') ? pcntl_get_last_error() : 0;

        Log::sub(Log::AGENT_WORKER_POOL, sprintf(
            'pcntl_fork() FAILED (%s) — this agent, and any later one that '
            . 'hits the same failure, runs sequentially in the parent instead of concurrently. '
            . 'Unlike a build without pcntl this is a runtime resource limit and may clear on '
            . 'its own; if it does not, raise the process limit (RLIMIT_NPROC) or lower '
            . 'maxConcurrent, currently %s.',
            $errno === 0 ? 'no errno was reported' : pcntl_strerror($errno) . ' (errno ' . $errno . ')',
            $this->maxConcurrent === null ? 'unlimited' : (string) $this->maxConcurrent,
        ));
    }

    /**
     * Log a visible warning the first time this pool falls back to
     * sequential (non-parallel) execution because pcntl_fork() is
     * unavailable. Only fires once per pool instance — subsequent agents
     * hitting the same fallback path would otherwise spam the log.
     *
     * DELIBERATELY STILL `error_log()` AND NOT THE MID-SESSION TRANSCRIPT SEAM,
     * and this class was on the notice routing's list of three emitters to route, so
     * the reason is recorded rather than left as an omission. The rule the two
     * tool-call parsers' class doc-blocks state — a notice goes to
     * {@see \SugarCraft\Code\Diagnostics\RuntimeNoticeSink::warn()} if and
     * only if the emitter did not produce what the caller asked for — answers
     * NO here, and it is checkable at the one call site rather than a matter of
     * taste: {@see startAgent()}'s `pcntlForkAvailable()` arm falls straight
     * through to `$executor->execute($agent, $request)` and `storeResult()`,
     * so every agent still runs and every result is still stored and reaped.
     * THE CITATION WAS `executeOne()` AND THAT WAS WRONG — that method is two
     * lines, `$this->executor ?? $this->createDefaultExecutor()` then
     * `$executor->execute(…)`, and contains neither arm. A reader who followed
     * it would have found no evidence for the argument above and concluded the
     * reasoning was stale. Both fallback arms live in {@see startAgent()}.
     * What the caller loses is CONCURRENCY, not an action. A seam row is a
     * `Role::System` message re-sent to the model on every subsequent turn, and
     * "your agents ran one after another" is neither something the model can
     * act on nor something the user cannot infer from the wall clock.
     *
     * WHAT WOULD CHANGE THE ANSWER: an agent that does not run at all. Neither
     * arm does that, which is why neither is on the seam.
     *
     * WHAT THIS PARAGRAPH USED TO SAY: it pointed at "the DEFERRED FINDING
     * recorded against the `pcntl_fork() === -1` arm in {@see startAgent()},
     * which degrades to the same sequential execution and warns about NOTHING,
     * not even on stderr." WHAT IS TRUE NOW: that arm warns —
     * {@see warnForkFailed()} — and the finding is closed. WHY THE SENTENCE
     * STILL EARNS ITS PLACE: the two arms remain a matched pair that a reader
     * will compare, and the comparison is the argument. They reach the same
     * fallback by different causes, they answer the routing rule the same way
     * for the same reason, and their messages differ only where the operator's
     * remedy differs. A future change that moves one onto the seam and leaves
     * the other here has almost certainly got the rule wrong.
     */
    protected function warnSequentialFallback(): void
    {
        $this->fallbackReason ??= 'pcntl_fork() is unavailable in this process; agents run sequentially in the parent';
        if ($this->sequentialFallbackWarned) {
            return;
        }

        $this->sequentialFallbackWarned = true;
        Log::sub(Log::AGENT_WORKER_POOL,
            'pcntl_fork() is unavailable — falling back to '
            . 'sequential (non-parallel) agent execution. Install/enable the '
            . 'pcntl extension to restore concurrent agent execution.'
        );
    }

    /**
     * Convert an AgentResult to a JSON-safe plain array for IPC.
     *
     * The ?Throwable $error field cannot round-trip through JSON as-is, so
     * only its message survives — sufficient for isFailure() semantics and
     * for surfacing the failure reason, without resurrecting an arbitrary
     * exception class via unserialize().
     *
     * costUsd is sanitized to null when non-finite (NAN/INF/-INF): unlike
     * serialize(), json_encode() has no representation for non-finite floats
     * and returns false for the whole payload if one slips through, which
     * (before this guard) silently skipped the result-file write entirely and
     * hung the pool forever. arrayToResult()'s `?? 0.0` coalesces the null
     * back to a safe default on the read side.
     */
    private function resultToArray(AgentResult $result): array
    {
        return [
            'agentId' => $result->agentId,
            'status' => $result->status->value,
            'output' => $result->output,
            'errorMessage' => $result->error?->getMessage(),
            'tokensUsed' => $result->tokensUsed,
            'costUsd' => is_finite($result->costUsd) ? $result->costUsd : null,
            'startedAt' => $result->startedAt?->format('U.u'),
            'completedAt' => $result->completedAt?->format('U.u'),
            // Audit WF-1(b)'s retry count and C7' Option A's distinct stall
            // cause both ride the IPC frame: a settled TimedOut that lost
            // 'attempts' would misreport how many runs produced it, and one
            // that lost 'stalled' would silently recolor a went-silent expiry
            // as an ordinary timeout at the parent's read-back.
            'attempts' => $result->attempts,
            'stalled' => $result->stalled,
            // The per-stage write signal is only meaningful to the parent if
            // it survives the frame: dropped here, every forking-path result
            // read back "unknown" and the grant gate lost its view of what
            // the child actually did. Null means the executor never spoke.
            'requestedWrite' => $result->requestedWrite,
            // The asked-for model spelling rides the same channel: dropped
            // here, a forking-path result could not say what was requested
            // versus what the ladder answered.
            'askedModel' => $result->askedModel,
        ];
    }

    /**
     * Reconstruct an AgentResult from the array produced by resultToArray().
     *
     * Returns null when the decoded payload is missing a recognizable status
     * — treated the same as a corrupt/unreadable result file.
     */
    private function arrayToResult(array $decoded): ?AgentResult
    {
        $status = is_string($decoded['status'] ?? null) ? AgentStatus::tryFrom($decoded['status']) : null;
        if ($status === null) {
            return null;
        }

        $errorMessage = $decoded['errorMessage'] ?? null;

        return new AgentResult(
            agentId: (string) ($decoded['agentId'] ?? ''),
            status: $status,
            output: $decoded['output'] ?? null,
            error: is_string($errorMessage) ? new \RuntimeException($errorMessage) : null,
            tokensUsed: (int) ($decoded['tokensUsed'] ?? 0),
            costUsd: (float) ($decoded['costUsd'] ?? 0.0),
            startedAt: $this->parseTimestamp($decoded['startedAt'] ?? null),
            completedAt: $this->parseTimestamp($decoded['completedAt'] ?? null),
            // Both legs carry what the frame now ships; a legacy or corrupt
            // frame missing either key falls back to the pre-C7 shape
            // (single attempt, ordinary timeout) rather than inventing one.
            attempts: max(1, (int) ($decoded['attempts'] ?? 1)),
            stalled: (bool) ($decoded['stalled'] ?? false),
            // Tri-state: a legacy or corrupt frame without the key means
            // "the executor never spoke", exactly as null does in-process.
            requestedWrite: array_key_exists('requestedWrite', $decoded) && is_bool($decoded['requestedWrite'])
                ? $decoded['requestedWrite']
                : null,
            askedModel: array_key_exists('askedModel', $decoded) && is_string($decoded['askedModel'])
                ? $decoded['askedModel']
                : null,
        );
    }

    /**
     * Parse a 'U.u'-formatted timestamp string back into a DateTimeImmutable.
     */
    private function parseTimestamp(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('U.u', $value);
        return $parsed !== false ? $parsed : null;
    }

    /**
     * The provider spec this pool hands to the default executor it builds.
     *
     * Public because a caller that RECONSTRUCTS a pool has to carry it over,
     * and one does: {@see \SugarCraft\Code\Workflows\WorkflowEngine} builds
     * a fresh pool per parallel stage so stage-level maxConcurrent does not
     * mutate the shared instance. That reconstruction already carried
     * {@see getExecutor()} across; without this it silently dropped the
     * provider, so a workflow's parallel stage would talk to no model while
     * its sequential stages talked to one — a divergence with no error and no
     * log line, visible only as an agent that answers nothing.
     *
     * WHAT SAID: latent until something sets a provider, which nothing in
     * `src/` does yet. WHAT IS TRUE NOW: `Chat::executeAgents()`'s
     * fallback pool is built with this spec from
     * {@see AgentPoolConfig::$workerProvider}, and the read-back is proven by
     * the fork round-trip in `AgentWorkerPoolTest`. WHAT THIS SAID: the
     * engine-side consumer — {@see \SugarCraft\Code\Workflows\WorkflowEngine}
     * rebuilding a stage pool from this accessor — was still fed a null
     * answer, because `Bootstrap::workflowEngine()` constructed the engine
     * without a `pool:`. WHAT IS TRUE NOW: it passes `pool:`, so the
     * reconstruction inherits the launch's spec and that seam is closed. WHY
     * THIS EARNS ITS PLACE: the reconstruction path reads THIS accessor, so
     * both feeds inherit their provider only while this read-back stays
     * honest — a live guarantee now, not one left for whoever wires it to
     * discover.
     *
     * @return ?array<string, mixed>
     */
    public function workerProvider(): ?array
    {
        return $this->workerProvider;
    }

    /**
     * The executor this pool runs on its FORKING path, if a caller supplied one.
     *
     * Exists for the same reason {@see workerProvider()} does, and closes the
     * same hole one seam wider: {@see \SugarCraft\Code\Workflows\WorkflowEngine}
     * rebuilds a pool per parallel stage, and a field it cannot read is a field
     * that stage pool silently loses. `getExecutor()` cannot stand in — it
     * answers for {@see $customExecutor}, the SYNCHRONOUS path, and handing this
     * object to that parameter would delete the fork the caller chose it for.
     */
    public function forkedExecutor(): ?ExecutorInterface
    {
        return $this->forkedExecutor;
    }

    /**
     * Build the pool's own executor when none was injected.
     *
     * Forwards {@see $workerProvider} and NOTHING else, deliberately: the
     * simulation opt-in is not plumbed through here, so no construction of a
     * pool can select a fabricating worker. The only way to reach that script
     * is to build a {@see ProcessExecutor} directly and ask for it, which is
     * what the executor's own tests do and what nothing in `src/` does.
     *
     * {@see $forkedExecutor} is that "build it yourself" route arriving on the
     * forking path rather than the synchronous one; it is a caller's object,
     * not a selection this method makes, which is why the sentence above still
     * holds with it in place.
     */
    private function createDefaultExecutor(): ExecutorInterface
    {
        return $this->forkedExecutor ?? new ProcessExecutor(workerProvider: $this->workerProvider);
    }
}
