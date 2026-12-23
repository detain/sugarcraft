<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Workflows\Queue\PlanQueue;
use SugarCraft\Code\Workflows\Queue\PlanQueueRow;
use SugarCraft\Code\Workflows\Queue\QueueWave;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixLoop;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixSpec;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixState;

use SugarCraft\Core\Util\AtomicJsonFile;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\AtomicFileWriter;
use SugarCraft\Code\Support\ForkedChild;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\PrivateDir;
use SugarCraft\Code\Support\ProcessTree;
use SugarCraft\Code\Context\EnvironmentBlock;
use SugarCraft\Code\Context\Utf8Scrub;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\AgentSeats;
use SugarCraft\Code\Agents\ForkedQuestions;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\EngineExecutor;
use SugarCraft\Code\Agents\ForksAskFreeAgents;
use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Agents\StagePreset;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\DelegatedPermissionGate;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Permissions\ToolDeclaration;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Util\PathGlob;

/**
 * Executes workflows sequentially, stage by stage.
 *
 * Coordinates with AgentWorkerPool to run agent tasks for each stage,
 * collecting results into a WorkflowResult. Handles context interpolation
 * so that `{{variable}}` tokens in prompts are replaced with context values,
 * `{{stageName.output}}` tokens reference prior stage outputs, and
 * `{{name.results}}` tokens reference one agent's output from any stage type
 * (see {@see RESULTS_CONTEXT_KEY} and {@see resultKey()}).
 *
 * Real interrupts (R28): when the pcntl extension is available, run()/
 * resume() install SIGINT/SIGTERM handlers for the duration of the
 * stage-execution loop in runFromWorkflow(). A genuine Ctrl-C or
 * `kill -TERM` during that loop calls pause() with whatever stages have
 * actually completed so far, then exits — so a real interrupt captures
 * genuine partial progress instead of losing the whole run silently.
 *
 * O1 resilience records: for a registry-backed run (run()/resume()) the
 * same pause record is ALSO refreshed after every stage that completes —
 * same serializer, same wire shape, same path. A SIGKILL or a dead machine
 * can then never lose a finished stage: resume() replays from the first
 * stage the record does not count. Clean terminals (completed, failed,
 * cancelled with no pause standing) withdraw it, so an undisturbed run
 * leaves exactly the trace it always left. The in-flight stage of a killed
 * run always re-runs — stage granularity is the contract, and the AUDIT
 * WF-2 rule holds: re-running a stage is recoverable, skipping one that
 * lied is not.
 *
 * P2 reconciliation: every record now carries the WRITER'S process identity
 * (`pid`, and the kernel start instant `pidStartedAt` where procfs can
 * answer). A record that a cooperative stop wrote is stamped clean and
 * reads exactly as it always did; a crash-class record (the O1 refresh is
 * the only writer that leaves one) is judged AT QUERY TIME, never polled —
 * status() reports the run as `orphaned` when its writer is verifiably
 * dead (pid-reuse defeated by the start instant) and `running` when the
 * writer is verifiably live elsewhere, where resume() refuses rather than
 * racing a second writer onto the same run. An orphaned record resumes
 * through the very same replay path a cooperative pause takes: the killed
 * stage's partial work is lost in both cases, and that was already the
 * pause contract.
 *
 * Remaining limitation: resume granularity is per-whole-stage only. If
 * the interrupt lands while a 'parallel' stage is mid-flight (see
 * executeParallelStage()), that stage's individual in-progress agent
 * results are NOT captured — the stage as a whole is simply absent from
 * the pause file, and resuming re-runs it from scratch. There is no
 * partial-credit resume for a PARALLEL sub-stage.
 *
 * Fork-safety: pcntl_signal() handlers are inherited across pcntl_fork(),
 * so if the signal arrives while a 'parallel' stage's AgentWorkerPool has
 * live forked children, those children re-enter the handler too. See
 * installInterruptHandlers() for how this is guarded (only the process
 * that installed the handler ever calls pause(); forked children just
 * exit under the signal convention, same as their pre-fix behaviour).
 * installInterruptHandlers()/restoreInterruptHandlers() also restore
 * pcntl_async_signals(), AND the SIGINT/SIGTERM dispositions that were in
 * effect before this run, to whatever they were before run()/resume() was
 * called — rather than leaking async-dispatch mode, or resetting a handler
 * the calling process installed, into the rest of that process once the run
 * finishes. That second half matters now that {@see \SugarCraft\Code\Chat}
 * dispatches run() inside a live TUI: sugar-core's `Program` installs its own
 * SIGINT closure for graceful shutdown, and resetting to `SIG_DFL` here left
 * an external `kill -INT` killing the process outright, so PHP's shutdown
 * sequence — and with it PosixBackend's destructor, which is what puts termios
 * back — never ran, leaving the terminal in raw mode inside the alt screen.
 *
 * Mirrors charmbracelet/crush WorkflowEngine implementation.
 */
final class WorkflowEngine implements WorkflowEngineInterface
{
    public const PAUSE_DIR = '.running';

    /**
     * O3: how long a stage waits for a contended host resource before it
     * fails loudly, when the task did not ask for a bound of its own.
     */
    private const DEFAULT_STAGE_LOCK_WAIT_SECONDS = 60;

    /**
     * S3: how many bytes of a captured stage's output reach downstream
     * prompts alongside the capture file's path. Bounded on purpose: the
     * point of capture is a stable prompt envelope, so the preview must not
     * reintroduce the unbounded dump it replaces.
     */
    public const CAPTURE_PREVIEW_BYTES = 2048;

    /** Lazily-built store for O3 resource locks, rooted beside the registry. */
    private ?StageResourceLocks $stageLocks = null;

    /**
     * The context entry that holds every agent's output by result name, for
     * `{{name.results}}` (AUDIT WF-3).
     *
     * A namespace of its own because results used to live beside the user's
     * run context, as `$context[<agent>]['results']`: `/workflow run three
     * coder=x` made `$context['coder']` a string, and the write crashed the
     * stage AFTER its agent had run, dropping that agent's tokens. A
     * `key=val` pair can still spell `@results=…`, so the run entry points
     * refuse every `@`-prefixed key ({@see refuseReservedContextKeys()})
     * rather than trusting the spelling to be unlikely. It lives inside the
     * context so the pause file carries it and a resumed run can still
     * interpolate the results of the stages it skipped.
     *
     * @see resultKey() for how each stage type names its agents.
     */
    public const RESULTS_CONTEXT_KEY = '@results';

    /**
     * The context entry holding the re-encoded JSON document of each
     * schema'd stage's output, keyed by result name, for the
     * `{{name.<pointer>}}` interpolation form (RFC 6901).
     *
     * Typed rows live in a map of their OWN — never in a suffixed slot of
     * the {@see RESULTS_CONTEXT_KEY} map — because result names are
     * arbitrary strings: a `from:`-template fan-out names its tasks by
     * file relative path, so a task named `a.json` exists, and one shared
     * map would let that task's text row impersonate or clobber task `a`'s
     * typed row. Separate namespaces make that collision unrepresentable.
     *
     * Values are JSON STRINGS like the text rows, not arrays: a string
     * survives the resume path's row filtering and the pause file's
     * json_encode carries it, so the typed map round-trips with no extra
     * machinery.
     *
     * @see jsonPointerValue() for how the rows are addressed.
     */
    public const TYPED_RESULTS_CONTEXT_KEY = '@typedResults';

    /**
     * P1-1: the context entry a `from:` fan-out hands each item's
     * interpolation — `{item: mixed, index: int}` — read ONLY by the item
     * pass of {@see interpolateContext()} (`{{item}}`, `{{item.<pointer>}}`,
     * `{{index}}`). `@`-prefixed, so no run context can shadow or forge it
     * ({@see refuseReservedContextKeys()}), and it only ever lives on a
     * per-item COPY of the context, never on the running one, so it never
     * reaches a pause record.
     */
    public const FAN_OUT_ITEM_CONTEXT_KEY = '@fanOutItem';

    /**
     * The names of an optional stage that failed, and in a closing stage of
     * those that never ran: what they would have answered reads as empty.
     */
    public const ABSENT_CONTEXT_KEY = '@absent';

    /**
     * P1-5: the plain context keys a `loop:` injects per round —
     * `{{round}}` (1-based), `{{previous}}` (the prior round's stage output,
     * from round 2), and with `accumulate:` `{{seen}}` (JSON list of every
     * dedup key seen so far) and `{{fresh}}` (JSON list of the items the
     * previous round added). They shadow same-named run-context keys only
     * while the loop runs.
     */
    private const LOOP_TOKENS = ['round', 'previous', 'seen', 'fresh'];

    /** Scan outcome of {@see scanVerdict()}: the pattern matched — reject. */
    private const VERDICT_REJECTED = 'rejected';
    /** Scan outcome: no match — the verdict stands. */
    private const VERDICT_CLEAN = 'clean';
    /** Scan outcome: the pattern could not compile — fail CLOSED, never clean. */
    private const VERDICT_INVALID = 'invalid';
    /** Scan outcome: the verifier asked a human — stop for a person, never re-dispatch. */
    private const VERDICT_ESCALATED = 'escalated';

    /**
     * The documented escalation marker: a line of the verifier's output that
     * starts (leading spaces/tabs allowed) with `ESCALATE:`. A question, not a
     * verdict — unlike a reject match it consumes no retries and re-dispatches
     * nothing; the stage fails once and the run stops for a human.
     */
    private const ESCALATION_PATTERN = '/^[ \t]*ESCALATE:/m';

    /**
     * The prefix every escalated-verifier failure reason carries, spelled
     * exactly as {@see self::scanVerdict()} builds it. The CLI surface
     * (`candy-code workflow`) keys its exit-3 mapping on this constant rather
     * than re-spelling the sentence: a verifier escalation is a stop FOR A
     * PERSON, not a plain stage failure, and the two must stay tellable apart from
     * outside the engine without parsing prose.
     */
    public const ESCALATION_MARKER = 'escalated: ';

    /**
     * Finished (or interrupted) runs this engine can still pause, keyed by the
     * NAME {@see run()} was called with — which is also the name
     * {@see WorkflowRegistry::load()} resolves.
     *
     * @var array<string, WorkflowResult>
     */
    private array $resultsByName = [];

    /**
     * The generated run ID ({@see generateWorkflowId()}, `<name>-<8 hex>`) of
     * each remembered run => its key in {@see $resultsByName}.
     *
     * THIS IS THE IDENTIFIER THE USER HAS. `/workflow run safe` prints
     * ``ID: `safe-252630d0` `` and the help text reads
     * `/workflow pause <workflowId>`, but this map's absence meant `pause`,
     * `resume` and `status` all keyed off the NAME — so measured on a real
     * launch, three of the five verbs rejected the only identifier the UI hands
     * out (`No result found for workflow 'safe-252630d0'`) and accepted one it
     * never prints. Both spellings resolve now; see {@see runKeyFor()} and
     * {@see pauseFileFor()} for the two directions.
     *
     * @var array<string, string>
     */
    private array $runKeysById = [];

    /**
     * Key in {@see $resultsByName} => the registry name that key's workflow can
     * be loaded from, for the pause file's `workflowPath` field.
     *
     * Separate from the key itself because they stop agreeing the moment a run is
     * RESUMED: a resumed run is remembered under its pause file's name, while the
     * string {@see WorkflowRegistry::load()} needs is the one the original
     * `/workflow run` used.
     *
     * @var array<string, string>
     */
    private array $loadPathsByKey = [];

    /** @var array<string, string> the reverse, for the run of a workflow that ended last */
    private array $latestKeyByPath = [];

    /**
     * SIGINT/SIGTERM dispositions as they were before each run installed its
     * own — one frame per live {@see runFromWorkflow()}, pushed by
     * {@see installInterruptHandlers()} and popped by
     * {@see restoreInterruptHandlers()}.
     *
     * A property rather than a return value for the same reason
     * {@see \SugarCraft\Core\Program::$prevSignalHandlers} is one: install and
     * restore are a matched pair around one stage-execution loop, and the value
     * has no meaning to anybody else.
     *
     * A STACK rather than one frame, because runs NEST: a STAGE can re-enter
     * `run()` on this same engine — the executor a stage dispatches to is
     * caller-supplied code, and it may. A single frame meant the inner restore
     * installed the OUTER run's handler (correct so far) and then cleared the
     * array, so the outer restore found nothing captured and fell back to
     * `SIG_DFL` — reinstating, one level in, the exact defect
     * {@see restoreInterruptHandlers()} exists to fix. Push/pop keeps each
     * run's frame with that run. Exercised by
     * `WorkflowEngineTest::testNestedRunsEachRestoreTheirOwnCallersSignalHandler()`.
     *
     * (This paragraph used to name `runFromPhp(callable)` as the nesting case.
     * It is not one: that callable is invoked to PRODUCE the Workflow, before
     * {@see runFromWorkflow()} is entered, so a `run()` it makes has already
     * finished by the time the outer run captures anything. Sequential, not
     * nested.)
     *
     * ⚠️ A STACK IS ONLY CORRECT FOR NESTING, and nesting stopped being the
     * only way two runs can be live. A nested run shares its parent's call
     * stack, so it necessarily finishes first and LIFO is exactly right.
     * INTERLEAVED runs do not: since `Chat::workflowRun()` drives a run from a
     * `\Fiber`, two runs can be live in two fibers, suspend at
     * {@see \SugarCraft\Code\Agents\AgentWorkerPool::idle()}, and finish in
     * an order with NO relationship to the order they started in. Each pop
     * then reinstates whichever frame happens to be on top — measured as the
     * second-most-recently-installed one, which with three overlapping runs is
     * not even the other run's — so the handler live during the overlap
     * belongs to a run that has already finished.
     *
     * That is not cosmetic, and it is not a leak either. Measured both ways:
     * the ORIGINAL disposition IS correctly restored once the last run exits
     * (push and pop are balanced 1:1, and the true pre-run frame sits at the
     * bottom), including when a suspended fiber is abandoned and collected —
     * PHP unwinds it, so the `finally` still runs. There is no
     * process-lifetime leak. But INSIDE the window, a delivered SIGINT was
     * observed to write a pause file for the run that had already ENDED —
     * `alpha.json`, with alpha's stages — and to discard the live run's
     * progress entirely before `exit(130)`. Wrong data persisted, not just a
     * stale closure. (Mitigating: raw mode clears `ISIG`, so an interactive
     * Ctrl-C is a byte rather than a signal — this needs an external
     * `kill -INT`/`-TERM`, or a caller not in raw mode.)
     *
     * {@see $liveRunOwners} refuses that case outright rather than trying to
     * make the stack interleave-safe; see there for why refusing is the right
     * answer and not merely the cheap one.
     *
     * @var list<array<int, callable|int>>
     */
    private array $previousSignalHandlers = [];

    /**
     * Optional observer invoked by {@see installInterruptHandlers()}'s handler
     * AFTER the cooperative pause record has been written and BEFORE the
     * process exits, receiving the partial result and the pause file path (or
     * null if the record could not be located) and returning the exit code.
     *
     * Null — the default — keeps the historical behaviour byte-identical:
     * `exit(130/143)` straight through the load-bearing shutdown sequence.
     * The headless `candy-code workflow` verb (W-1/D4) installs an observer
     * so a signal-pause can emit its machine document on stdout and exit 3;
     * nothing else in-tree sets it. Mutable-service precedent: same shape as
     * {@see setAgentManager()} — the engine is a service the caller wires.
     *
     * @var (\Closure(WorkflowResult, ?string): int)|null
     */
    private ?\Closure $signalPauseHandler = null;

    /**
     * The owner of every run currently live on this engine, innermost last —
     * the `\Fiber` it is executing in, or `null` for the main call stack.
     *
     * This is the state that tells NESTING (fine, and supported: see
     * {@see $previousSignalHandlers}) apart from INTERLEAVING (refused). A
     * nested run is entered from inside its parent, so it sees its own owner
     * already on this list and is allowed through. An interleaved run is
     * entered from a different fiber, sees a DIFFERENT owner, and is refused.
     *
     * WHY REFUSE RATHER THAN MAKE THE ENGINE RE-ENTRANT. The signal-handler
     * stack is the sharpest symptom but not the worst one. {@see run()} keys
     * {@see $resultsByName} by workflow NAME and {@see rememberResult()}
     * overwrites that slot unconditionally, so two live runs of ONE name
     * collapse into a single entry, last writer wins, while
     * {@see $runKeysById} maps BOTH distinct run IDs onto it. Measured
     * consequence: `/workflow pause <run-A-id>` — the exact id the transcript
     * printed for run A — writes a pause file recording run B's workflowId
     * and B's stage results, `status()` answers identically for both ids,
     * and run A becomes unreachable by any identifier at all. The interrupt
     * handler calls `rememberResult()` with the same key and collides the same
     * way.
     *
     * Making all of that genuinely concurrent is a design change with a
     * user-visible surface — which run does `/workflow pause <name>` mean? —
     * and it is not the change this item is. Refusing costs one error line and
     * leaves every existing single-run behaviour exactly as it was.
     *
     * The refusal is reachable from the TUI today, and only there. Measured:
     * WITHOUT the double-Escape a second `/workflow run` is queued behind the
     * `inFlight` latch and no second run starts. Double-Escape clears
     * `inFlight` without stopping the workflow (documented on
     * {@see \SugarCraft\Code\Chat::driveWorkflowFiber()}), and THEN the
     * second submit dispatches against a live first one. They now get told,
     * instead of quietly getting two runs that corrupt each other's
     * bookkeeping.
     *
     * Note also what has to be true for the first run to still be live:
     * {@see \SugarCraft\Code\Agents\AgentWorkerPool::idle()} is the ONLY
     * `Fiber::suspend()` in `src/`, and it is reached only from
     * `executeParallelStage()` on the FORKING executor. A workflow of
     * sequential/pipeline/verification stages suspends zero times and runs to
     * completion inside one `start()`, so it cannot be interleaved with
     * anything. Only the first run needs a parallel stage, though — the second
     * may be of any shape.
     *
     * @var list<?\Fiber>
     */
    private array $liveRunOwners = [];

    /**
     * The gate each run of {@see $liveRunOwners} is judged by, in the same
     * order. It is the run's from start to end: sessions of one server share
     * this engine, and each has a gate of its own, so what another session
     * hands over while a run is live is for the next one.
     *
     * @var list<?PermissionGate>
     */
    private array $runGates = [];

    /** The backend handed over while a run was live, which is bound when that run has ended. */
    private ?EngineBackend $nextBackend = null;

    /** The gate this engine was built with, for a session that has none. */
    private readonly ?PermissionGate $launchGate;

    /**
     * Every run whose stage loop is executing right now, keyed by a per-engine
     * sequence number, innermost (nested) last.
     *
     * AUDIT WF-2: {@see pause()} used to read only {@see $resultsByName}, which
     * {@see rememberResult()} fills after `run()` RETURNS — so the only thing
     * `/workflow pause <id>` could act on was a run that had already ended,
     * and pausing a name with a live run snapshotted the PREVIOUS run of that
     * name. A run is genuinely pausable while it is live: `Chat` drives it in
     * a `\Fiber` that suspends inside {@see AgentWorkerPool::idle()} while the
     * forked agents work, and `Chat::update()` runs in that gap. This map is
     * what that call finds.
     *
     * - `key` / `workflowId` / `loadPath`: the run's pause identity — the same
     *   three values {@see installInterruptHandlers()} closes over.
     * - `snapshot`: builds a {@see WorkflowResult} from the loop's LIVE
     *   context, stage results and totals (by reference, as the interrupt
     *   handler does), so a pause records exactly the stages that have
     *   finished.
     * - `stages` / `stage`: the workflow's stages and the place of the one that
     *   runs, for what a cancel would leave to do.
     * - `pauseRequested`: set by a live {@see pause()}; the stage loop reads it
     *   before starting each stage and stops with {@see WorkflowStatus::Paused}.
     * - `loopRound`: the round a looped queue map is in ({@see QueueWave::openRound()}),
     *   a review-fix loop's settled rounds, or those of an accumulate loop while its stage
     *   runs (the {@see restoredLoopRound()} shape), so a pause or kill resumes
     *   at the next round; unset once the loop stage settles.
     * - `within`: for an included run, the live run and the stage it is part of.
     * - `included`: what the included run of the stage in flight, now ended, had
     *   done ({@see includedProgress()}).
     *
     * Interleaving is still refused by {@see $liveRunOwners}, so at most one
     * chain of NESTED runs is ever in here.
     *
     * @var array<int, array{key: string, workflowId: string, loadPath: ?string, stages: array<array-key, mixed>, stage: int, snapshot: \Closure(WorkflowStatus): WorkflowResult, pauseRequested: bool, inputHashes: array<string, string>, dynamicWaves: array<array-key, mixed>, inputJoins: array<string, list<array{from: list<string>, as: string}>>, loopRound?: array{stage: string, stageIndex: int, hash: string, completedRounds: int, accumulator: array{items: list<mixed>, keys: list<string>, fresh: list<mixed>, dry: int}, shadowed: array<string, mixed>}, planHashes: array<string, string>, mapProgress?: ?array<string, mixed>, included: ?array<string, mixed>, within: ?array{token: int|string, stage: string, stageIndex: int, uses: string, start: array<string, mixed>}, itemJournal: ?ItemJournal}>
     */
    private array $liveRuns = [];

    /**
     * P1-8: the run IDs of Workflow-tool (model-authored plan) runs this
     * engine started or resumed — the keys whose record is KEPT at every
     * terminal (completed, failed, cancelled) instead of withdrawn, carries
     * `planRun: true`, and records a whole-declaration hash for every settled
     * stage ({@see planStageHash()}). Each maps to what the record repeats of
     * the context it was started with ({@see contextRecord()}).
     *
     * @var array<string, array{planContext: string, planContextKeys: array<string, string>}>
     */
    private array $planRuns = [];

    /** @var array<string, ?string> by plan run: the name its plan is saved under, null for one written in a call */
    private array $savedPlans = [];

    /** The session this engine starts runs for ({@see setSession()}). */
    private ?string $session = null;

    /**
     * The session that started each run, by the key its record is kept under:
     * a resumed run's is the one it was first started from, whoever resumes it.
     *
     * @var array<string, ?string>
     */
    private array $startedBy = [];

    /** P1-8: the prefix every Workflow-tool run ID starts with: `plan-<sha8 of the plan YAML>-<n>`. */
    public const PLAN_RUN_PREFIX = 'plan-';

    /** P1-8: the source name a stored plan is re-parsed under, the tool's own spelling. */
    public const PLAN_SOURCE = '(Workflow tool plan)';

    /** The error a stage the cancel interrupted carries ({@see cancelledRun()}). */
    public const CANCELLED_STAGE_ERROR = 'cancelled while it ran; what was still working was stopped';

    /** What a stage says that a soft cancel ({@see isStopping()}) left unfinished. */
    public const STOPPED_STAGE_ERROR = 'you stopped the run before all of it was done';

    /**
     * C11: how many workflows one run may span through `uses:` stages, outer
     * included — a -> b -> c is depth 3 and legal, the fourth node refuses.
     * The linter pre-checks the same bound statically; this is the runtime
     * door for plans assembled at run time.
     */
    public const MAX_USES_DEPTH = 3;

    /** Source of {@see $liveRuns} keys. */
    private int $liveRunSequence = 0;

    /**
     * The cancellation token of the OUTERMOST live run that was given one
     * ({@see run()}, {@see resume()}), or null. Engine state rather than a
     * parameter threaded through every stage helper, so a NESTED run — a
     * stage re-entering {@see run()} on the same call stack — is stopped by
     * the same Esc Esc as the run around it.
     */
    private ?CancellationSource $runCancellation = null;

    /** The token the live run was started with; {@see $runCancellation} is another one while its closing stages run. */
    private ?CancellationSource $startedWith = null;

    /** What the closing stages of a cancelled run have left; null until one is cancelled. */
    private ?ClosingTime $closingTime = null;

    /** How many runs of closing stages are open, one inside the other. */
    private int $closingRuns = 0;

    /** Whether {@see stopsBefore()} kept something of the outermost run's stage in flight from starting. */
    private bool $cutShort = false;

    /** When the live run was cancelled ({@see endedBeforeCancel()}). */
    private ?\DateTimeImmutable $cancelledAt = null;

    /** @var (\Closure(): int)|null the clock of {@see $closingTime}, hrtime() when null */
    private ?\Closure $closingClock = null;

    /**
     * The pools the current stage is dispatching on, held WEAKLY: a stage
     * pool is single-use and dropped when its stage returns, and a strong
     * reference here would keep its forked-worker bookkeeping and IPC
     * directory alive until the run ended. {@see cancelDispatchingPools()}
     * is what reads it.
     *
     * @var list<\WeakReference<AgentWorkerPool>>
     */
    private array $dispatchPools = [];

    /**
     * C11 include-compose: the names of the workflows whose stage loops this
     * engine is executing right now, outermost first — the uses-chain this
     * run is walking. {@see executeIncludedWorkflow()} refuses an include
     * whose name is already on it (a cycle) or whose addition would exceed
     * {@see MAX_USES_DEPTH} (depth), and sets it for the nested run so the
     * refusal sees the whole path, not just one hop. Engine state rather
     * than a loop parameter because a resume re-enters at a stage boundary
     * and rebuilds the chain by walking its outer stages again — the same
     * reason the pause-within-an-inner limitation is what it is.
     *
     * @var list<string>
     */
    private array $usesChain = [];

    /** The ID of the outermost run in flight: all an included run, which has no record, can be known by. */
    private string $outermostRunId = '';

    /** @var array<string, string> what `{{run.<member>}}` reads as ({@see RunTokens::MEMBERS}) */
    private array $runTokens = [];

    /**
     * Set for the one call of {@see runGuardedFromWorkflow()} that runs the
     * `always` stages of a run that is ending, and taken by it at once.
     *
     * @var array{captureId: string, status: string, error: string}|null
     */
    private ?array $closing = null;

    /** Whether the agent ceiling refused a dispatch of the stage in flight. */
    private bool $agentCeilingHit = false;

    /** @var array<string, string> stage name => why the file `{{<stage>.capture}}` names could not be written */
    private array $lostCaptures = [];

    /**
     * Whether the stages running now come from a plan written in a tool call
     * and not from a workflow the user saved ({@see CallPlanLimits}). Engine
     * state for the {@see $usesChain} reason: an included workflow is always a
     * saved one, whatever plan names it.
     */
    private bool $writtenInCall = false;

    /**
     * In a workflow the user saved: which of its words the caller of the run
     * handed over ({@see CallPlanLimits}). Null when the plan is the caller's.
     */
    private ?CallerWords $callerWords = null;

    /**
     * P0-3: the CPU count the default width is computed from; null asks
     * {@see CpuCount::detect()}. Injectable ({@see setCpuCount()}) so a test
     * pins the width a host-independent number.
     */
    private ?int $cpuCount = null;

    /**
     * P0-3 `config.maxAgents`: agents the OUTERMOST live run has dispatched
     * so far, every attempt counted (retries, stall restarts, loop rounds,
     * included workflows' agents). Engine state rather than a loop local for
     * the {@see $usesChain} reason: an included run shares its parent's
     * count, so the backstop is run-wide, not per include.
     */
    private int $agentsDispatched = 0;

    /** The outermost run's `config.maxAgents`; null outside a run. */
    private ?int $agentCeiling = null;

    /**
     * P1-6: the roster `preset:` names resolve against ({@see setAgentRoster()});
     * null falls back to the manager's.
     *
     * @var ?list<Agent>
     */
    private ?array $agentRoster = null;

    /** @var ?\Closure(): iterable<Agent> C5: the deferred roster ({@see setAgentRosterSource()}). */
    private ?\Closure $agentRosterSource = null;

    /** @var array<string, StagePreset> P1-6: presets resolved so far, by name */
    private array $stagePresets = [];

    /**
     * P1-7: what the OUTERMOST run has spent so far — seeded from a resumed
     * run's recorded totals, then every settled agent's tokens and USD
     * ({@see noteSettled()}), included workflows' agents too. Engine state
     * for the {@see $usesChain} reason: the ceiling is run-wide.
     */
    private int $spentTokens = 0;
    private float $spentCost = 0.0;

    /** P1-7: the outermost run's token ceiling — min(config.maxTokens, the external budget); null = none. */
    private ?int $tokenCeiling = null;

    /** P1-7: the outermost run's USD ceiling (config.maxCost); null = none. */
    private ?float $costCeiling = null;

    /**
     * What the user allows the run in all: the two ceilings above without what
     * is kept for the closing stages.
     *
     * @var array{tokens: ?int, cost: ?float}
     */
    private array $budget = ['tokens' => null, 'cost' => null];

    /** P1-7: the external per-run token budget the next outermost run takes ({@see runWorkflow()}, {@see run()}, {@see resume()}). */
    private ?int $externalTokenBudget = null;

    /**
     * P1-7: set when a dispatch (or a retry) was refused for the budget —
     * the refusal text. The stage loop then PAUSES the run instead of
     * failing it, so `resume` with a raised ceiling continues.
     */
    private ?string $budgetStop = null;

    /**
     * P2-2: the outermost run's announcements, in order — the stage
     * `announce:` lines and the engine's mandatory notices (truncation,
     * minSuccess casualties, budget stops, the agent ceiling).
     *
     * @var list<string>
     */
    private array $announcements = [];

    /**
     * P2-2: where announcements stream as they are made
     * ({@see setAnnouncementSink()}); null = collected on the result only.
     *
     * @var ?\Closure(string, array<string, mixed>): void
     */
    private ?\Closure $announcementSink = null;

    /**
     * The live map's ledger writer, set only while a run with a record
     * dispatches a map stage.
     */
    private ?LedgerWriter $ledgerWriter = null;

    /**
     * The outermost run's record while one of its `uses:` stages is in flight:
     * the included run keeps none, so what must survive a kill goes there.
     */
    private ?LedgerWriter $includingWriter = null;

    /**
     * Where the included run about to start stands in the run that includes it,
     * for its live slot; null when the outermost run keeps no record.
     *
     * @var ?array{token: int|string, stage: string, stageIndex: int, uses: string, start: array<string, mixed>}
     */
    private ?array $includeAt = null;

    /** @var list<string> the `uses:` stages the run is inside of */
    private array $includePath = [];

    /** @var array<array-key, array<string, mixed>> {@see QueueWave::included()} of the record this run resumed, each until its map takes it up */
    private array $includedWaves = [];

    /** @var ?\Closure(string): void see {@see setCheckpointObserver()} */
    private ?\Closure $checkpointObserver = null;

    /**
     * Fired once with the Workflow-tool run ID as soon as the run is claimed,
     * before any stage executes ({@see setRunStartedSink()}).
     *
     * @var ?\Closure(string, Workflow, ?string): void
     */
    private ?\Closure $runStartedSink = null;

    /** @var array<string, true> P2-2: mandatory notices already made this run, so a repeated refusal is announced once. */
    private array $announcedOnce = [];

    /** The operator's `modelAliases`, read once per outermost run (null: not read yet). */
    private ?ModelAliases $modelAliases = null;

    /** P2-2: the outermost run's id, for the sink's meta. */
    private string $announceRunId = '';

    /** P2-2: the stage the run is settling right now, for engine notices raised below the stage loop. */
    private ?string $announceStage = null;

    /**
     * P1-2: true while a `type: map` stage runs, so {@see dispatchOne()}
     * takes the pool's batch door (see there).
     */
    private bool $batchDispatch = false;

    /** The width all items of the running map stage share, whatever each of them starts. */
    private ?AgentSeats $stageSeats = null;

    /** P1-2: the pool's poll interval, used when every map item chain is waiting outside a Fiber. */
    private const MAP_IDLE_USEC = 5_000;

    /**
     * @param string $model    The model every stage's agent runs on. A workflow
     *        stage names an agent TYPE ('reviewer', 'coder'), never a model, so
     *        the model has to come from the run — and until this parameter
     *        existed it was the literal `claude-sonnet-4-6` written into all six
     *        `new Agent(...)` sites below. That was invisible while nothing
     *        constructed this class; the moment {@see
     *        \SugarCraft\Code\Cli\Bootstrap::chat()} does, a session on any
     *        other deployment would have had `/workflow run` dispatch its
     *        sub-agents at a model that session never selected. The old literals
     *        remain the defaults so a caller that does not care keeps today's
     *        behaviour.
     * @param string $provider The provider label those agents carry, same
     *        reasoning. {@see \SugarCraft\Code\Agents\ProcessExecutor} sends the
     *        MODEL to the worker and not this, so this one is what the agent
     *        reports about itself rather than what dispatch keys off.
     * @param PermissionGate|null $permissionGate The launch's safety gate, or
     *        null for an ungated engine. What it does here, EXACTLY, because a
     *        workflow can be authored by a cloned repository and an
     *        over-claimed gate is worse than an absent one:
     *
     *        1. Every {@see SubAgent} this engine builds carries it — or, for
     *           a stage whose preset declares a STRICTER mode, the narrowed
     *           gate {@see stageGate()} builds — so the field holds this
     *           launch's policy, never an unconditional `null`. The field IS enforcement on
     *           the forked path: when the pool runs a stage through
     *           {@see \SugarCraft\Code\Agents\EngineExecutor} (the
     *           `forkedExecutor` {@see \SugarCraft\Code\Cli\WorkflowEngineWiring}
     *           installs whenever a worker provider is configured),
     *           `EngineExecutor::run()` hands `SubAgent::$permissionGate` to
     *           {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook} as the
     *           preset's mode gate, and `AskFreeGrant::askRisk()` reads it
     *           too — exactly as {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}
     *           does for `Task`. Dropping the {@see stageGate()} population
     *           therefore drops the preset-declared stricter mode (P1-6) for
     *           every forked stage. On the paths that do not run a stage
     *           through `EngineExecutor` the field is carried but unread, which
     *           is why item 2 exists as well.
     *        2. Before any stage is dispatched — and, since a stage 5 refusal
     *           must not cost four stages of real work, before the FIRST stage
     *           of the run at all ({@see firstDeclarationRefusal()}) — every
     *           tool name the definition DECLARES is put to
     *           {@see PermissionGate::refuses()} and a refusal fails the stage.
     *           That is the one enforcement this layer performs on its own, and
     *           it is the one that answers the repository-authored case: a
     *           checked-in YAML naming a tool this session's mode refuses
     *           cannot dispatch it. {@see refuseDeniedTools()} states, per
     *           mode, which refusals are actually available — the set is
     *           narrower than "denied tools are refused", and under `auto` it
     *           is empty but for explicit Deny rules.
     *
     *        What it does NOT do, today: gate an individual tool call at the
     *        moment a model asks for one. Not because the gate is missing but
     *        because no such call exists on this path —
     *        {@see \SugarCraft\Code\Agents\ProcessExecutor}'s worker is still
     *        the P1.S5 simulation, so a pool-executed stage makes no provider
     *        request and issues no tool call at all. `Ask` is likewise not a
     *        refusal here: settling one needs the blocking prompt UI, which
     *        this engine has no channel to, so an Ask passes the declaration
     *        check and is left to whichever layer eventually owns the call.
     *
     *        And one corollary a reader of the two paragraphs above would
     *        otherwise assume the other way: whether a stage's DECLARED tool
     *        list is a capability boundary depends on the dispatch path.
     *        {@see \SugarCraft\Code\Agents\AgentWorkerPool::executeAll()}
     *        (AgentWorkerPool.php:648-667) builds each per-agent request with
     *        `tools: $toolGrantResolver($agent)` when the caller supplies a
     *        resolver, and with `tools: $request->tools` — the FIRST task's
     *        list — when it does not. The manager path takes the first
     *        branch: {@see AgentManager::executeAll()} resolves every batch
     *        member's declaration against the session registry before the
     *        pool forks anything, and hands the result down as that resolver,
     *        so a parallel agent that declared `[Read]` is handed its own
     *        grant rather than a sibling's — and
     *        {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook} holds
     *        every call it then makes to the same declaration. wf-impl C4
     *        closed the remaining branch: without a manager (or with one
     *        that has no registry) the engine resolves every task's grant
     *        itself and hands the pool that per-agent map, so no agent of a
     *        parallel stage runs on a sibling's list any more. Every grant
     *        is a subset of the checked union the pre-flight examined.
     *
     * @param ?string $environmentRoot The session's resolved project root -
     *        `--root`'s value as {@see \SugarCraft\Code\Cli\Bootstrap::chat()}
     *        resolved it, or null for an engine whose launch has none. It is
     *        carried to every per-stage `new Agent(...)` below as
     *        {@see \SugarCraft\Code\Agents\Agent::$environmentRoot}, which is
     *        what makes that agent's last-resort environment capture name the
     *        directory the stage's tools are jailed to rather than the process
     *        directory the launch happened to start in. THE ROOT, NOT A BLOCK
     *        — as originally written here, true of every render until
     *        cc-fix-1111 M-11 threaded the per-stage write signal: the P3.S6
     *        paragraph of {@see \SugarCraft\Code\Agents\Agent::systemPrompt()}
     *        measures what an attached block would change, and the build-out
     *        it anticipated has since landed. On the suppression leg — only
     *        while every dispatched result so far has POSITIVELY reported no
     *        write, {@see renderStagePrompt()} — the engine now passes an
     *        explicitly-marked capture so the render pays three live git polls
     *        instead of five; every other render stays the unmarked fallback
     *        exactly as pinned, and the first prompt of a run is byte-identical
     *        to what this engine emitted before M-11. Only the anchor of the
     *        capture moves; the volatile half is re-polled on every render
     *        either way. This closes a seam a phase
     *        close-review found between the two assemblers: the Runtime one
     *        captures at the session root and states that invariant in its
     *        own doc-block; these six sites read the process directory until
     *        this parameter carried the root to them. Null keeps the old
     *        behaviour exactly - a caller that does not care changes nothing.
     */
    public function __construct(
        private readonly WorkflowRegistry $registry = new WorkflowRegistry(),
        private readonly AgentWorkerPool $pool = new AgentWorkerPool(),
        private ?AgentManager $agentManager = null,
        private readonly string $model = 'claude-sonnet-4-6',
        private readonly string $provider = 'anthropic',
        private ?PermissionGate $permissionGate = null,
        private readonly ?string $environmentRoot = null,
        /**
         * The session's model-facing tool set — {@see Tool} instances, the
         * same `list<Tool>` {@see AgentManager} receives as its `$toolRegistry`
         * and for the same reason: a {@see CompleteRequest::$tools} entry must
         * be an OBJECT (every provider calls `->name()` or type-hints the
         * closure parameter as `Tool`), while a workflow task's `tools` is a
         * list of NAMES. {@see resolveRequestTools()} is the seam that turns
         * one into the other; without a registry the turn cannot be made, and
         * the request goes out with `tools: null` rather than with strings
         * that would fatal at the provider (E641).
         *
         * NULL, THE DEFAULT, IS NOT AN EMPTY REGISTRY — it mirrors the exact
         * semantics {@see AgentManager::__construct()} documents: null means
         * "the caller has no tool set" (every pre-wiring construction site,
         * test doubles included) and stages run toolless as they do today; an
         * empty array means "a registry exists and offers nothing", so any
         * declaration at all is unresolvable and refused loudly.
         */
        private readonly ?array $toolRegistry = null,
        /**
         * C6: the hook dispatcher this run announces stage lifecycle to
         * ({@see HookEvent::StageStarted()} and siblings). NULL, THE DEFAULT,
         * IS UNARMED: every announce site early-returns, so an engine built
         * without it behaves byte-identically to one built before C6 existed
         * — pinned, not asserted in prose. When present, the four lifecycle
         * events are dispatched inline and synchronously on the run's own
         * path; they are observe-only and cannot alter the run. The TUI seat
         * hands it over after construction — {@see bindHookDispatcher()}.
         */
        private ?HookDispatcher $hookDispatcher = null,
    ) {
        $this->stepScope = new StepScope();
        $this->launchGate = $permissionGate;
    }

    /**
     * M-11 (cc-fix-1111): the run-level write signal threaded through every
     * stage render of one run. TRI-STATE, mirroring the main loop's
     * Runtime::markWriteSinceLastRender step semantics exactly:
     * NULL (the reset value at run start) means no positive report yet, so
     * every render keeps the full five git subprocess polls — the first
     * prompt of a run is byte-identical to what the pre-M-11 engine emitted;
     * FALSE means every dispatched result so far positively reported "no
     * write happened and none was possible", which lets later renders
     * suppress exactly the two git diff sections (three polls, not five);
     * TRUE means some result ran or may have run a tool, and suppression
     * stays off until a later positive report parks it back to false.
     * The git branch/status/log half is re-polled on EVERY render either
     * way — the live-polled law ({@see \SugarCraft\Code\Tests\Providers\PromptStabilityTest})
     * is untouched; only the diff tail moves, the same lever the main chat
     * loop already ships. Freshness law quoted here per house discipline:
     * "a model reading a stale git status after its own edits is worse than
     * either cost" — which is why only POSITIVE reports move this field and
     * the register measured 399 ms total / 373 ms of it in the diff sections.
     */
    private ?bool $stageWriteSignal = null;

    /**
     * Render a stage agent's system prompt under the current write signal.
     *
     * M-11 (cc-fix-1111), register option (a): "thread per-stage
     * write-signal through AgentResult/complete frame OR take the
     * constant-false hoist for tool-less workers". The threading is live;
     * the signal is a self-report, never a structural guess (the hoist
     * variant was declined for deriving from worker STRUCTURE instead of
     * what the stage did — see the AgentResult::$requestedWrite docblock).
     * Suppression passes an explicitly-marked capture at the same root the
     * unmarked fallback would use ($this->environmentRoot ?? getcwd()), so
     * the static half and the three live-polled commands are identical
     * bytes; only the two diff sections are withheld, and only while every
     * report so far positively says nothing wrote.
     */
    private function renderStagePrompt(Agent $agent): string
    {
        if ($this->stageWriteSignal === false) {
            return $agent->systemPrompt(
                EnvironmentBlock::capture($this->environmentRoot ?? (string) getcwd(), $agent->model)
                    ->withWriteSinceLastRender(false)
            );
        }

        return $agent->systemPrompt();
    }

    /**
     * Fold one dispatched result's self-report into the run-level signal.
     * Only POSITIVE reports move it (null leaves the identity alone —
     * exactly the Runtime step semantics the main loop pins).
     */
    private function foldStageWriteSignal(AgentResult $result): void
    {
        if ($result->requestedWrite !== null) {
            $this->stageWriteSignal = $result->requestedWrite;
        }
    }

    /**
     * Every settled agent result passes here once: the M-11 write signal,
     * and (P1-7) the run's spend, which the budget ceiling is checked
     * against before the next dispatch.
     */
    private function noteSettled(AgentResult $result): void
    {
        $this->foldStageWriteSignal($result);
        // Whatever `minSuccess` says: a resume is to start it again.
        if (EngineExecutor::endedAtRefusal($result) && $this->isStopping()) {
            $this->cutShort = true;
        }
        $this->spentTokens += $result->tokensUsed;
        $this->spentCost += $result->costUsd;
        $this->agentObserver?->settledInParent($result);
        $this->includingWriter?->spent($this->spentSoFar());
    }

    /** @return array{dispatched: int, tokens: int, cost: float} what the run has used, for a line of its item journal */
    private function spentSoFar(): array
    {
        return ['dispatched' => $this->agentsDispatched, 'tokens' => $this->spentTokens, 'cost' => $this->spentCost];
    }

    /**
     * The model every stage's agent is dispatched on.
     */
    public function model(): string
    {
        return $this->model;
    }

    /**
     * The provider label every stage's agent carries.
     */
    public function provider(): string
    {
        return $this->provider;
    }

    /**
     * The gate the next run is judged by, or null when none was given. A live
     * run has its own ({@see $runGates}).
     */
    public function permissionGate(): ?PermissionGate
    {
        return $this->permissionGate;
    }

    /**
     * Attach the AgentManager that parallel-stage sub-agents register with.
     *
     * Not a `with*()` wither: WorkflowEngine is a mutable service (it caches
     * results in $resultsByName), and the manager is injected late by Chat --
     * which receives both collaborators independently -- rather than at
     * construction. Mirrors {@see AgentManager::setTeamManager()}.
     */
    public function setAgentManager(AgentManager $agentManager): void
    {
        $this->agentManager = $agentManager;

        // The stage grants are judged through the session's manager too
        // (W2-g): an executor bound before the manager arrived picks it up.
        $executor = $this->pool->forkedExecutor();
        if ($executor instanceof EngineExecutor && $executor->engine() !== null) {
            $executor->bind($executor->engine(), $agentManager);
        }
    }

    /**
     * P1-6: the agent roster a task's `preset: <name>` resolves against —
     * the list {@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()} builds
     * (built-ins < foreign < native project < native user presets), the same
     * tiers `Task` resolves names in. Without one the engine falls back to
     * its {@see AgentManager}'s roster; with neither, a plan naming a preset
     * is refused before anything is dispatched. Null clears it.
     *
     * @param ?iterable<Agent> $roster
     */
    public function setAgentRoster(?iterable $roster): void
    {
        $this->agentRoster = $roster === null ? null : array_values(is_array($roster) ? $roster : iterator_to_array($roster, false));
        $this->agentRosterSource = null;
    }

    /**
     * P1-6 / C5: {@see setAgentRoster()}, deferred — $source is called (once)
     * the first time a preset has to be resolved or named, so a host can wire
     * the session's roster (which reads preset files from disk) without
     * paying for it on a run that names no preset. A source that throws
     * leaves the engine with no roster, which refuses a preset run loudly.
     *
     * @param ?\Closure(): iterable<Agent> $source
     */
    public function setAgentRosterSource(?\Closure $source): void
    {
        $this->agentRosterSource = $source;
        $this->stagePresets = [];
    }

    /**
     * C5: the preset names a `preset:` may name on this engine — for
     * {@see WorkflowLinter::lint()}'s `$presetNames` — or null when the
     * engine has no roster at all (the lint then leaves the engine's
     * pre-flight to refuse). Sorted.
     *
     * @return ?list<string>
     */
    public function presetNames(): ?array
    {
        $roster = $this->presetRoster();
        if ($roster === null) {
            return null;
        }

        $names = [];
        foreach ($roster instanceof AgentManager ? $roster->all() : $roster as $agent) {
            if ($agent instanceof Agent) {
                $names[] = $agent->name;
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /**
     * C5: every preset name $workflow's tasks name, at any depth (stage,
     * agents, pipeline steps, verification, map steps) — empty when none
     * does, so a caller asks the roster only when it must.
     *
     * @return list<string>
     */
    public static function presetsNamedBy(Workflow $workflow): array
    {
        $names = [];
        $walk = static function (mixed $node) use (&$walk, &$names): void {
            if ($node instanceof WorkflowTask) {
                if ($node->preset !== null) {
                    $names[$node->preset] = true;
                }

                return;
            }
            if (is_array($node)) {
                foreach ($node as $child) {
                    $walk($child);
                }
            }
        };
        $walk($workflow->stages);

        return array_keys($names);
    }

    /** @return AgentManager|list<Agent>|null the roster presets resolve against, the deferred source called once */
    private function presetRoster(): AgentManager|array|null
    {
        if ($this->agentRoster === null && $this->agentRosterSource !== null) {
            $source = $this->agentRosterSource;
            $this->agentRosterSource = null;
            try {
                $roster = $source();
                $this->agentRoster = array_values(is_array($roster) ? $roster : iterator_to_array($roster, false));
            } catch (\Throwable) {
                $this->agentRoster = null;
            }
        }

        return $this->agentRoster ?? $this->agentManager;
    }

    /**
     * P1-6: resolve every `preset:` the workflow names and merge each preset
     * into its task, before the run dispatches anything. A field the task
     * sets itself wins: `tools` (when the task declares any), `model` (unless
     * the task leaves it unset or `inherit`), `effort`, `isolation`,
     * `maxTurns`, `timeout`. The preset's system prompt, `disallowedTools`
     * and permission mode have no task spelling and are applied where the
     * agent is built
     * ({@see stageAgent()}, {@see stageGate()}).
     *
     * @return Workflow|array{0: string, 1: string} the merged workflow, or
     *         [stage name, refusal] for an unknown preset / no roster.
     */
    private function applyPresets(Workflow $workflow): Workflow|array
    {
        $stages = $workflow->stages;
        $refusal = null;
        $changed = false;

        $walk = function (mixed &$node, string $stageName) use (&$walk, &$refusal, &$changed): void {
            if ($refusal !== null) {
                return;
            }
            if ($node instanceof WorkflowTask) {
                if ($node->preset === null) {
                    return;
                }
                try {
                    $preset = $this->resolveStagePreset($node->preset);
                } catch (\InvalidArgumentException $e) {
                    $refusal = [$stageName, "Stage '{$stageName}' preset \"{$node->preset}\": {$e->getMessage()}; nothing was dispatched"];

                    return;
                }
                $merged = self::mergePreset($node, $preset);
                if ($merged !== $node) {
                    $node = $merged;
                    $changed = true;
                }

                return;
            }
            if (is_array($node)) {
                foreach ($node as &$child) {
                    $walk($child, $stageName);
                }
                unset($child);
            }
        };

        foreach ($stages as &$stage) {
            if (is_array($stage)) {
                $walk($stage, (string) ($stage['name'] ?? 'unknown'));
            }
        }
        unset($stage);

        if ($refusal !== null) {
            return $refusal;
        }

        return $changed ? $workflow->withStages($stages) : $workflow;
    }

    /**
     * The stages of $workflow as a run hashes them for its record, with what
     * their presets add; as they are written when a preset cannot be resolved,
     * which the run itself will refuse. The presets a run in progress gave its
     * agents stay what they were: this only looks.
     *
     * @return list<mixed>
     */
    private function stagesAsRun(Workflow $workflow): array
    {
        $ofTheRun = $this->stagePresets;
        if ($this->usesChain === []) {
            // As at the start of a run: a preset edited since is another one.
            $this->stagePresets = [];
        }
        try {
            $merged = $this->applyPresets($workflow);
        } finally {
            $this->stagePresets = $ofTheRun;
        }

        return array_values((is_array($merged) ? $workflow : $merged)->stages);
    }

    /**
     * P1-6: one preset by name, against {@see setAgentRoster()}'s list or
     * the manager's roster, memoised for the engine's lifetime of this roster.
     *
     * @throws \InvalidArgumentException unknown preset / no roster
     */
    private function resolveStagePreset(string $name): StagePreset
    {
        if (isset($this->stagePresets[$name])) {
            return $this->stagePresets[$name];
        }

        $roster = $this->presetRoster();
        if ($roster === null) {
            throw new \InvalidArgumentException(
                'this engine has no agent roster to resolve presets against (the host that runs it must hand one over)'
            );
        }

        return $this->stagePresets[$name] = StagePreset::resolve($name, $roster);
    }

    /**
     * The plan a lint should judge: every `preset:` merged under its task the
     * way the run merges it, so the dry-run table and the tool and model
     * checks see what each step will really run as (a preset's tools and
     * model included), not the bare task. An unknown preset is left as
     * written — the linter's own preset check reports it.
     */
    public function lintView(Workflow $workflow): Workflow
    {
        if (self::presetsNamedBy($workflow) === []) {
            return $workflow;
        }
        $roster = $this->presetRoster();

        return $roster === null ? $workflow : self::withPresetsFrom($workflow, $roster);
    }

    /**
     * The context the Workflow-tool run $runId was last handed; null when no
     * such run has a stored plan here.
     *
     * @return ?array<array-key, mixed>
     */
    public function storedContext(string $runId): ?array
    {
        $stored = WorkflowRunId::isValid($runId) ? self::readOwnJson($this->planFilePath($runId)) : null;

        return $stored === null ? null : (is_array($stored['context'] ?? null) ? $stored['context'] : []);
    }

    /**
     * The plan, as YAML, the Workflow-tool run $runId was last handed.
     *
     * @throws WorkflowNotRunningException when there is none, or the run goes on in another directory, saying why
     */
    public function storedPlan(string $runId): string
    {
        self::refuseOtherIds($runId);
        $this->refusePruned($runId);
        $plan = self::readOwnJson($this->planFilePath($runId))['plan'] ?? null;
        if (!is_string($plan)) {
            throw new WorkflowNotRunningException("No Workflow-tool run found with ID '{$runId}' (no stored plan under " . $this->runRecordDirectory() . '); nothing was dispatched');
        }
        ResumableRuns::in($this->runRecordDirectory(), $this->environmentRoot)->refuseElsewhere($runId);

        return $plan;
    }

    /**
     * The name of the saved workflow whose run $runId is, one that left a
     * record {@see resume()} goes on with. For a caller that looks at the
     * workflow first; nothing is started or claimed.
     *
     * @throws WorkflowNotRunningException when there is nothing to go on with, saying why
     */
    public function savedWorkflowToResume(string $runId): string
    {
        if (!WorkflowRunId::isRun($runId)) {
            throw new WorkflowNotRunningException("'" . WorkflowRunId::printable($runId) . "' is not a run ID (they read plan-<8 hex>-<n>, or <workflow>-<8 hex> for a saved workflow's run); nothing was dispatched");
        }
        // A workflow may be called what an ID looks like; only the run is meant here.
        $data = $this->runToResume($runId) === $runId ? $this->savedRecord($runId) : null;
        if (!is_string($data['workflowPath'] ?? null)) {
            throw new WorkflowNotRunningException("No record of run '{$runId}' says which saved workflow it is of; nothing was dispatched");
        }

        return $data['workflowPath'];
    }

    /**
     * What {@see resume()} would carry of the saved workflow's run $runId and
     * where it would go on, and the context the run was started with. Nothing
     * is written or claimed.
     *
     * @param Workflow $workflow the saved workflow as its file is now
     * @return array{0: PlanResumePreview, 1: array<array-key, mixed>}
     * @throws WorkflowNotRunningException when an older record has a join whose declaration was edited
     */
    public function savedResumePreview(string $runId, Workflow $workflow): array
    {
        $data = $this->savedRecord($runId) ?? [];
        [$carry, $prior, $context] = $this->savedCredit($runId, $data, $workflow);
        $stages = $this->stagesAsRun($workflow);
        $names = array_map(static fn (mixed $stage): string => is_array($stage) ? (string) ($stage['name'] ?? 'unknown') : 'unknown', $stages);
        $prior = $this->countingIncluded($stages[$carry] ?? null, $prior, $context);
        $started = array_filter(
            $context,
            static fn (int|string $key): bool => !str_starts_with((string) $key, '@') && !in_array(strstr((string) $key, '.', true), $names, true),
            ARRAY_FILTER_USE_KEY,
        );

        return [
            new PlanResumePreview(
                $runId,
                $carry,
                count($stages),
                $names[$carry] ?? null,
                $prior['included']['repeats'] ?? null,
                PlanResumeInside::of($stages[$carry] ?? null, $prior, $data, $context),
                carriedInside: $prior['included']['carried'] ?? [],
            ),
            $started,
        ];
    }

    /** @return ?array<string, mixed> the record of the saved workflow's run $runId with what its items settled; null when it has none */
    private function savedRecord(string $runId): ?array
    {
        $file = $this->pauseFileFor($runId);
        $data = $file === null ? null : self::readOwnJson($file);

        return $file === null || $data === null || ($data['planRun'] ?? null) === true ? null : ItemJournal::fold($file, $data);
    }

    /** Whether the plan the run $runId was last handed is a workflow the user saved. */
    public function storedPlanIsSaved(string $runId): bool
    {
        return WorkflowRunId::isValid($runId) && (self::readOwnJson($this->planFilePath($runId))['saved'] ?? null) === true;
    }

    /** Why run $runId of the workflow whose file was called $name cannot go on, and what helps. */
    private static function withoutFile(string $runId, string $name): string
    {
        return "Workflow run {$runId} cannot go on: its workflow's file was called \"{$name}\", and no workflow has that name here any more. The run is kept: put the file back, or give it that name again, and resume then";
    }

    /**
     * What the user has to put right before run $runId, which could go on,
     * does so from here: it was started in another directory, or its
     * workflow's file is gone. Null when nothing is in the way.
     */
    public function resumeObstacle(string $runId): ?string
    {
        $directory = ResumableRuns::in($this->runRecordDirectory(), $this->environmentRoot)->elsewhere($runId);
        if ($directory !== null) {
            return ResumableRuns::thereNote($runId, $directory);
        }
        $file = $this->pauseFileFor($runId);
        $facts = $file === null ? [] : WorkflowRecordFacts::of($file) ?? [];
        $name = $facts[($facts['planRun'] ?? null) === true ? 'savedAs' : 'workflowPath'] ?? null;

        if (!is_string($name) || $this->registry->fileOf($name) !== null) {
            return null;
        }
        try {
            // Reads no file: only a workflow this process registered is left.
            $this->registry->load($name);
        } catch (WorkflowNotFoundException) {
            return self::withoutFile($runId, $name);
        } catch (\Throwable) {
            // The resume will say so.
        }

        return null;
    }

    /**
     * What plan run $runId goes on with when nobody hands it a plan: for a
     * workflow the user saved its file as it is now, as for a run of the shell
     * ({@see resumeSaved()}), for a plan written in a call the stored one.
     *
     * @return array{plan: string, workflow: Workflow, saved: ?string, edited: bool} the text, what it says, the name
     *         it is saved under, and whether that file is another one than the run had
     * @throws WorkflowNotRunningException when no plan is stored for it, or the workflow's file is gone
     * @throws WorkflowLoadException when the plan no longer parses
     */
    public function planToResume(string $runId): array
    {
        $plan = $this->storedPlan($runId);
        $stored = self::readOwnJson($this->planFilePath($runId)) ?? [];
        if (($stored['saved'] ?? null) !== true) {
            return ['plan' => $plan, 'workflow' => $this->registry->fromYamlString($plan, self::PLAN_SOURCE), 'saved' => null, 'edited' => false];
        }
        // One from before the name was stored: the plan's own name is the file's as a rule.
        $name = is_string($stored['savedAs'] ?? null) ? $stored['savedAs'] : $this->registry->fromYamlString($plan, self::PLAN_SOURCE)->name;
        $file = $this->registry->loadsPhp($name) ? null : $this->registry->yamlDefinition($name);
        if ($file === null) {
            throw new WorkflowNotRunningException(self::withoutFile($runId, $name));
        }

        return ['plan' => $file['text'], 'workflow' => $this->registry->fromYamlString($file['text'], $file['path']), 'saved' => $name, 'edited' => $file['text'] !== $plan];
    }

    /** Whether a user started plan run $runId, with `/workflow run` or the page's Run button, and not a model's `Workflow` call. */
    public function storedPlanIsByUser(string $runId): bool
    {
        return WorkflowRunId::isValid($runId) && (self::readOwnJson($this->planFilePath($runId))['byUser'] ?? null) === true;
    }

    /** @throws WorkflowNotRunningException when $runId is not the ID of a Workflow-tool run */
    private static function refuseOtherIds(string $runId): void
    {
        if (!WorkflowRunId::isValid($runId)) {
            throw new WorkflowNotRunningException("'" . WorkflowRunId::printable($runId) . "' is not a Workflow-tool run ID (they read plan-<8 hex>-<n>); nothing was dispatched");
        }
    }

    /**
     * What a plan run by this engine will meet, for {@see WorkflowLinter::lint()}.
     *
     * @param ?array<array-key, mixed> $context what the run is handed, null when that is not known
     * @param bool $contextIsFinal false for a look at the plan before its context is complete
     * @param int $carried how many leading stages a resume takes over ({@see resumePreview()})
     * @param bool $saved whether the plan is a workflow the user saved, not one written in a call
     * @param ?Workflow $workflow the plan, to tell which words of a saved one are the caller's
     * @param ?int $budget the tokens the call allows the run
     * @param list<int> $carriedInside the same for the workflows the first stage to run includes
     */
    public function surroundings(?array $context = null, bool $contextIsFinal = true, int $carried = 0, bool $saved = true, ?Workflow $workflow = null, ?int $budget = null, array $carriedInside = []): PlanSurroundings
    {
        $words = $saved && $workflow !== null ? CallerWords::in($workflow, array_map('strval', array_keys($context ?? []))) : null;

        return new PlanSurroundings($context, $contextIsFinal, $this->environmentRoot, $this->permissionGate, $this->stageEngine()?->hookDispatcher() ?? $this->hookDispatcher, $carried, $this->callPlanLimits(!$saved, $words), $budget, $carriedInside, $this->registry->fileOf(...));
    }

    /**
     * Why $workflow could put a permission question on this engine, or null
     * when none of its stages can: {@see PlanAskRisk}.
     *
     * @param ?string $spawnMode the permission mode the supervisor names to its daemons, null when it names none
     */
    public function askFreeReason(Workflow $workflow, ?string $spawnMode = null): ?string
    {
        $merged = function (Workflow $plan): Workflow {
            $applied = $this->applyPresets($plan);

            return $applied instanceof Workflow ? $applied : throw new \RuntimeException($applied[1]);
        };
        try {
            $workflow = $merged($workflow);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        return (new PlanAskRisk(
            array_values(array_filter($this->toolRegistry ?? [], static fn (mixed $tool): bool => $tool instanceof Tool)),
            $this->permissionGate,
            fn (WorkflowTask $task): ?PermissionGate => $this->narrowedFor($task, $this->permissionGate),
            fn (string $name): Workflow => $merged($this->registry->load($name)),
            $this->environmentRoot,
            $this->permissionGate === null ? null : DelegatedPermissionGate::foresee($this->permissionGate, $spawnMode),
        ))->reason($workflow);
    }

    /**
     * {@see lintView()} for a caller with a roster and no engine (the CLI
     * lint): each named preset merged under its task, an unknown one skipped.
     *
     * @param AgentManager|iterable<mixed> $roster
     */
    public static function withPresetsFrom(Workflow $workflow, AgentManager|iterable $roster): Workflow
    {
        $agents = $roster instanceof AgentManager ? $roster : (is_array($roster) ? $roster : iterator_to_array($roster, false));
        $presets = [];
        $changed = false;
        $walk = static function (mixed &$node) use (&$walk, &$presets, &$changed, $agents): void {
            if ($node instanceof WorkflowTask) {
                if ($node->preset === null) {
                    return;
                }
                if (!array_key_exists($node->preset, $presets)) {
                    try {
                        $presets[$node->preset] = StagePreset::resolve($node->preset, $agents);
                    } catch (\InvalidArgumentException) {
                        $presets[$node->preset] = null;
                    }
                }
                $preset = $presets[$node->preset];
                if ($preset !== null) {
                    $merged = self::mergePreset($node, $preset);
                    $changed = $changed || $merged !== $node;
                    $node = $merged;
                }

                return;
            }
            if (is_array($node)) {
                foreach ($node as &$child) {
                    $walk($child);
                }
                unset($child);
            }
        };

        $stages = $workflow->stages;
        foreach ($stages as &$stage) {
            $walk($stage);
        }
        unset($stage);

        return $changed ? $workflow->withStages($stages) : $workflow;
    }

    /**
     * What a lint needs to know about a model ask on this engine: null when
     * the name runs as written, else the model it really runs on and — when
     * that is a fallback rather than a `modelAliases` route — why. The same
     * {@see \SugarCraft\Code\Agents\ModelChoice} ladder the run consults,
     * so the dry-run table shows `sonnet → <session model>` exactly when the
     * run would substitute it.
     *
     * @return \Closure(string): ?array{runsOn: string, why: ?string}
     */
    public static function modelProbeFor(EngineBackend $engine, ?ModelAliases $aliases = null): \Closure
    {
        $aliases ??= ModelAliases::current();

        return static function (string $asked) use ($engine, $aliases): ?array {
            $asked = trim($asked);
            if ($asked === '' || $asked === ModelAliases::INHERIT) {
                return null;
            }
            $decision = \SugarCraft\Code\Agents\ModelChoice::resolveAsk($engine, $asked, '', $aliases);
            $session = $engine->servedModel() ?? $engine->model();
            if ($decision->fellBack()) {
                return ['runsOn' => $session, 'why' => $decision->why()];
            }
            $runsOn = $decision->pin ?? $session;

            return $runsOn === $asked ? null : ['runsOn' => $runsOn, 'why' => null];
        };
    }

    /** P1-6: a task with its preset merged under it — the task's own keys win. */
    private static function mergePreset(WorkflowTask $task, StagePreset $preset): WorkflowTask
    {
        $changes = [];
        // C6: only SILENCE takes the preset's tools — a written `tools: []`
        // is the task's own statement (no tools) and wins like any other key.
        if ($task->tools === [] && !$task->toolsSet && $preset->tools !== []) {
            $changes['tools'] = $preset->tools;
        }
        if (($task->model === null || $task->model === 'inherit') && $preset->model !== null) {
            $changes['model'] = $preset->model;
        }
        if ($task->effort === null && $preset->effort !== null) {
            $changes['effort'] = $preset->effort;
        }
        if ($task->isolation === null && $preset->isolation !== null) {
            $changes['isolation'] = $preset->isolation;
        }
        if ($task->maxTurns === null && $preset->maxTurns !== null) {
            $changes['maxTurns'] = $preset->maxTurns;
        }
        if ($task->timeout === null && $preset->timeout !== null) {
            $changes['timeout'] = $preset->timeout;
        }

        return $changes === [] ? $task : $task->with($changes);
    }

    /**
     * P1-6: the resolved preset a (merged) task runs as; null when it names none.
     *
     * @throws \LogicException when the run has not resolved the preset it names: the agent would run without its
     *         prompt, its denied tools and its permission mode, and nobody would be told
     */
    private function presetOf(WorkflowTask $task): ?StagePreset
    {
        if ($task->preset === null) {
            return null;
        }

        return $this->stagePresets[$task->preset] ?? throw new \LogicException(sprintf(
            'Stage \'%s\' preset "%s" was not resolved for this run, so its agent was not started',
            $this->announceStage ?? $task->name ?? $task->agentType,
            $task->preset,
        ));
    }

    /**
     * The Agent one stage task runs as. Its own system prompt is the
     * preset's body ('' without a preset — the request carries the rest),
     * and a preset's `disallowedTools`, `maxTurns` and permission mode ride
     * it so {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook} and
     * {@see EngineExecutor} honour them exactly as they do for `Task`.
     */
    private function stageAgent(WorkflowTask $task, string $prompt): Agent
    {
        $preset = $this->presetOf($task);

        return new Agent(
            name: $task->name ?? $task->agentType,
            description: $prompt,
            prompt: $preset->systemPrompt ?? '', // the session half is set via CompleteRequest
            model: $this->model,
            provider: $this->provider,
            tools: $task->tools,
            skillNames: [],
            hooks: [],
            isActive: true,
            disallowedTools: $preset->disallowedTools ?? [],
            permissionMode: $preset->permissionMode ?? PermissionMode::Default,
            maxTurns: $task->maxTurns ?? $preset?->maxTurns,
            environmentRoot: $this->environmentRoot,
            bashPatternsOnly: $preset?->agent->bashPatternsOnly ?? false,
            declaresDefaultMode: $preset?->agent->declaresDefaultMode ?? false,
            heldToStarter: $this->callPlanLimits()?->hold($task, $preset, $this->stepScope->label('')->stage) ?? false,
        );
    }

    /**
     * The lists a plan written in the call is held to, and a saved workflow
     * where its words are the caller's; null when nothing limits the caller.
     */
    private function callPlanLimits(?bool $writtenInCall = null, ?CallerWords $words = null): ?CallPlanLimits
    {
        $words = ($writtenInCall ?? $this->writtenInCall) ? null : $words ?? ($writtenInCall === null ? $this->callerWords : null);
        if ($words === null && !($writtenInCall ?? $this->writtenInCall)) {
            return null;
        }
        $executor = $this->pool->executor() ?? $this->pool->forkedExecutor();
        $author = $executor instanceof EngineExecutor ? $executor->engine()?->agentGrant() : null;

        return $author === null ? null : new CallPlanLimits($author, $words);
    }

    /**
     * P1-6: the permission gate a stage agent carries — the session's, or,
     * when its preset declares a STRICTER mode, the session's rules under
     * that mode (a bypass session's children stay bypass, the same ruling
     * {@see AgentManager::createSubAgent()} applies). Without a session gate
     * there is nothing to narrow and the field stays null.
     */
    private function stageGate(WorkflowTask $task): ?PermissionGate
    {
        return $this->narrowedFor($task, $this->runGate());
    }

    /** $gate in the mode the preset of $task declares, where that is the stricter one. */
    private function narrowedFor(WorkflowTask $task, ?PermissionGate $gate): ?PermissionGate
    {
        $preset = $this->presetOf($task);
        if ($preset === null || $gate === null) {
            return $gate;
        }

        $session = $gate->mode();
        $declared = $preset->agent->declaredMode();
        if ($declared === null || $session->isBypass() || !$declared->isStricterThan($session)) {
            return $gate;
        }

        return $gate->withMode($declared);
    }

    /**
     * The system prompt a stage request carries. Through a manager it is
     * the session's environment half only — the manager composes each
     * agent's own body on top ({@see AgentManager::executeAll()}). Without
     * one the request is the agent's whole prompt: its preset body (if any)
     * over that environment half, exactly {@see Agent::systemPrompt()}'s
     * layout. $environment reuses an already-rendered environment half, so
     * a fan-out pays the git polls once, not once per agent.
     */
    private function stageSystemPrompt(Agent $agent, ?string $environment = null): string
    {
        if ($agent->prompt === '') {
            return $environment ?? $this->renderStagePrompt($agent);
        }

        $environment ??= $this->environmentPrompt($agent);

        return $this->agentManager !== null ? $environment : $agent->prompt . "\n\n" . $environment;
    }

    /** The session (environment) half of a stage agent's system prompt, without any preset body. */
    private function environmentPrompt(Agent $agent): string
    {
        if ($agent->prompt === '') {
            return $this->renderStagePrompt($agent);
        }

        return $this->renderStagePrompt(new Agent(
            name: $agent->name,
            description: $agent->description,
            prompt: '',
            model: $agent->model,
            provider: $agent->provider,
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
            environmentRoot: $agent->environmentRoot,
        ));
    }

    /**
     * Pin the CPU count the default parallel width is computed from (P0-3:
     * an unset `maxConcurrent` runs `min(16, max(1, cpus - 2))` agents at
     * once). Null restores host detection. A mutable-service setter for the
     * {@see setAgentManager()} reason.
     */
    public function setCpuCount(?int $cpus): void
    {
        if ($cpus !== null && $cpus < 1) {
            throw new \InvalidArgumentException("setCpuCount() needs at least 1 CPU, got {$cpus}");
        }

        $this->cpuCount = $cpus;
    }

    /**
     * The width a parallel stage of $workflow runs at (P0-3): the explicit
     * `maxConcurrent` when one is set, null (no cap) for an explicit 0, and
     * {@see Workflow::defaultConcurrency()} of the host's CPUs when unset.
     */
    public function concurrencyFor(Workflow $workflow): ?int
    {
        if ($workflow->maxConcurrent === null) {
            return Workflow::defaultConcurrency($this->cpuCount ?? CpuCount::detect());
        }

        return $workflow->maxConcurrent <= 0 ? null : $workflow->maxConcurrent;
    }

    /**
     * The AgentManager parallel stages route through, or null when none is set.
     */
    public function agentManager(): ?AgentManager
    {
        return $this->agentManager;
    }

    /**
     * Point this engine's stages at the session's CURRENT backend, so every
     * stage agent runs that backend's real tool loop ({@see EngineExecutor}).
     *
     * Late and mutable for the same reason as {@see setAgentManager()}: the
     * pool is built once at launch, while Chat replaces its backend on a
     * provider switch — so Chat re-binds on every construction. A pool without
     * an EngineExecutor (a test double, an embedder's own) is left untouched.
     *
     * The session's AgentManager, when one is set, rides along: it is what
     * judges each stage call against the stage's own `tools:` declaration
     * ({@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook}).
     *
     * So does its permission gate: the one this engine was built with is the
     * launch's, and the session may have switched modes since.
     *
     * A live run keeps the backend it started on, whose gate judges what its
     * agents do: $engine is bound when that run has ended.
     */
    public function bindEngineBackend(EngineBackend $engine): void
    {
        $this->judgeBy($engine->permissionGate());
        if ($this->isRunning()) {
            $this->nextBackend = $engine;

            return;
        }
        $this->nextBackend = null;
        $executor = $this->pool->forkedExecutor();
        if ($executor instanceof EngineExecutor) {
            $executor->bind($engine, $this->agentManager);
        }
    }

    /**
     * Put the permission questions of the stages' agents through $questions;
     * null refuses them, as a run nobody watches does.
     */
    public function askThrough(?ForkedQuestions $questions): void
    {
        $executor = $this->pool->forkedExecutor();
        if ($executor instanceof EngineExecutor) {
            $executor->askThrough($questions);
        }
    }

    /** Whether a run is under way on this engine, which would refuse another. */
    public function isRunning(): bool
    {
        return $this->liveRunOwners !== [];
    }

    /**
     * Judge the runs that start from now on by $gate, null for the one this
     * engine was built with. A live run keeps the gate it started under.
     */
    public function judgeBy(?PermissionGate $gate): void
    {
        $this->permissionGate = $gate ?? $this->launchGate;
    }

    /** The gate of the run under way, or the next run's while there is none. */
    private function runGate(): ?PermissionGate
    {
        return $this->runGates === [] ? $this->permissionGate : $this->runGates[array_key_last($this->runGates)];
    }

    /**
     * Late and mutable for the same reason as {@see bindEngineBackend()}: the
     * session build site owns the hook chain and hands it over only after the
     * launch workspace closes, through {@see
     * \SugarCraft\Code\Hooks\HookManager::armWorkflow()}, before the engine's
     * first run. Null keeps the constructor's documented unarmed contract —
     * the engine announces nothing. The CLI verb seat never calls this, so a
     * headless run stays byte-identical to the shape it has always had.
     */
    public function bindHookDispatcher(?HookDispatcher $hookDispatcher): void
    {
        $this->hookDispatcher = $hookDispatcher;
    }

    /**
     * Load a workflow from the registry and execute it with the given context.
     *
     * The run's record is named for the workflow when that name is free, and
     * for the run otherwise ({@see takeRecordName()}): an earlier run that was
     * paused or killed stays resumable beside this one.
     *
     * @param string $workflowPath Workflow name (loaded from registry).
     * @param array  $context      Key-value pairs for {{variable}} interpolation.
     * @return WorkflowResult
     * @throws \InvalidArgumentException When a context key is reserved (starts with `@`).
     * @throws WorkflowNotFoundException When the workflow does not exist.
     * @throws WorkflowLoadException When the workflow cannot be loaded.
     */
    public function run(string $workflowPath, array $context = [], ?CancellationSource $cancellation = null, ?int $budgetTokens = null): WorkflowResult
    {
        self::refuseReservedContextKeys($context);
        $workflow = $this->registry->load($workflowPath);
        $runId = $this->generateWorkflowId($workflow);
        $key = $this->takeRecordName($workflowPath, $runId);
        try {
            $this->startedBy[$key] = $this->session;
            $result = $this->underBudget($budgetTokens, fn (): WorkflowResult => $this->underCancellation(
                $cancellation,
                fn(): WorkflowResult => $this->runFromWorkflow($workflow, $context, 0, $runId, $key, $workflowPath),
            ));
        } finally {
            if ($key === $workflowPath && WorkflowRunId::isRun($runId)) {
                WorkflowRunLease::release($this->runRecordDirectory(), $key);
            }
        }
        $this->rememberResult($key, $result, $workflowPath);

        return $result;
    }

    /**
     * What the record of a fresh run of $workflowPath is named: that, with the
     * lease on it taken, or $runId when another run's record has the name or is
     * about to. The lease answers for the time before a run's first write, in
     * which two starts at the same moment would both find the name free.
     */
    private function takeRecordName(string $workflowPath, string $runId): string
    {
        $record = $this->getPauseFilePath($workflowPath);
        $directory = \dirname($record);
        if (!WorkflowRunId::isRun($runId)) {
            // It would not make a safe file name, so there is only the one.
            return $workflowPath;
        }
        clearstatcache(true, $record);
        if ($this->liveRunFor($workflowPath) !== null || is_file($record) || WorkflowRunLease::isHeldHere($directory, $workflowPath)) {
            return $runId;
        }
        if (!is_dir($directory)) {
            @mkdir($directory, 0o700, true);
        }
        try {
            WorkflowRunLease::acquire($directory, $workflowPath);
        } catch (WorkflowNotRunningException) {
            return $runId;
        }
        clearstatcache(true, $record);
        if (is_file($record) || !WorkflowRunLease::isHeldHere($directory, $workflowPath)) {
            // Written by a run that gave the lease back since the first look,
            // or this took the very file that such a run was deleting.
            WorkflowRunLease::release($directory, $workflowPath);

            return $runId;
        }

        return $workflowPath;
    }

    /**
     * Run $run with $cancellation as the live run's token: while it runs, a
     * cancel kills every agent the current stage has in flight
     * ({@see cancelDispatchingPools()}), and the stage loop stops at its next
     * check with a {@see WorkflowStatus::Cancelled} result
     * ({@see runGuardedFromWorkflow()}).
     *
     * The PUSH half is what makes Esc Esc effective: while Chat handles the
     * keystroke the run's fiber is suspended inside the pool's idle poll, so
     * nothing on the run's stack can look at a flag until the stage's agents
     * finish on their own — which, for a stage running a model's tool loop,
     * is the whole stage. {@see AgentWorkerPool::cancelAll()} on the loop is
     * asynchronous since wave 10 (`killTreeAsync` with a grace), so calling
     * it from inside Chat's `update()` does not block the frame.
     *
     * A run nested inside a run that already has a token keeps the outer one.
     */
    private function underCancellation(?CancellationSource $cancellation, \Closure $run): WorkflowResult
    {
        if ($cancellation === null || $this->runCancellation !== null) {
            return $run();
        }

        $this->startedWith = $this->runCancellation = $cancellation;
        $this->cancelledAt = null;
        $detach = $cancellation->onCancel(function (): void {
            $this->cancelledAt = new \DateTimeImmutable();
            // After a soft cancel the closing stages may be under way: this is the second one.
            $this->closingTime?->end();
            $this->cancelDispatchingPools();
        });

        try {
            return $run();
        } finally {
            $detach->unsubscribe();
            $this->startedWith = $this->runCancellation = null;
            $this->closingTime = null;
            $this->dispatchPools = [];
        }
    }

    /**
     * Whether the cancelled stage had ended before the cancel, whole, and the
     * run had only not looked since: a resume then goes on after it. A command
     * says itself when it was stopped, and an agent's answer that came too late is
     * none ({@see givenBeforeCancel()}). A pipeline that broke off before its last
     * step is not whole.
     *
     * Not for the stages that have a record of their own for what is done in
     * them (items, agents beside each other, rounds, an included workflow), nor
     * for one with a `loop:`, which may have had more rounds to go.
     *
     * @param array<array-key, mixed> $stage
     */
    private function endedBeforeCancel(array $stage, string $stageType, StageResult $result): bool
    {
        if (!$result->isSuccess() || $this->cutShort || isset($stage['uses']) || is_array($stage['loop'] ?? null)) {
            return false;
        }

        return $stageType === 'command' || (in_array($stageType, ['stage', 'pipeline', 'verification'], true) && $result->agents !== []);
    }

    /**
     * $result, unless it is an answer to a cancelled run that was not surely given
     * before the cancel: one that is told to stop may still say something. When in
     * doubt whether an agent ended by itself it did not, and a resume asks it again.
     */
    private function givenBeforeCancel(AgentResult $result): AgentResult
    {
        if ($result->status !== AgentStatus::Completed || !$this->isCancelled()
            || ($result->completedAt !== null && $this->cancelledAt !== null && $result->completedAt < $this->cancelledAt)) {
            return $result;
        }

        return new AgentResult(
            agentId: $result->agentId,
            status: AgentStatus::Stopped,
            output: $result->output,
            error: new \RuntimeException('cancelled while it worked'),
            tokensUsed: $result->tokensUsed,
            costUsd: $result->costUsd,
            startedAt: $result->startedAt,
            completedAt: $result->completedAt,
            attempts: $result->attempts,
            stalled: $result->stalled,
            requestedWrite: $result->requestedWrite,
            askedModel: $result->askedModel,
        );
    }

    /** Whether the run was cancelled, or its closing stages after that. */
    private function isCancelled(): bool
    {
        if ($this->closingTime?->cancellation === $this->runCancellation) {
            $this->closingTime?->isOver();
        }

        return $this->runCancellation?->isCancelled() === true;
    }

    /**
     * Whether the user asked the run to stop once what is under way has ended
     * ({@see CancellationSource::cancelSoft()}). A closing stage and what it
     * includes run whole, as after a cancel.
     */
    private function isStopping(): bool
    {
        if ($this->runCancellation?->isSoftCancelled() !== true || $this->closingRuns > 0) {
            return false;
        }
        foreach ($this->liveRuns as $run) {
            $stage = $run['stages'][$run['stage']] ?? null;
            if (is_array($stage) && ClosingStages::isOne($stage)) {
                return false;
            }
        }

        return true;
    }

    /**
     * {@see isStopping()}, asked where one more item, round, agent or step of
     * the stage in flight would start: the stage is then not done, whatever it
     * makes of what it has.
     */
    private function stopsBefore(): bool
    {
        if (!$this->isStopping()) {
            return false;
        }

        return $this->cutShort = true;
    }

    /** $result as that of a stage the user's stop left unfinished: a resume goes on with it. */
    private static function leftUnfinished(StageResult $result): StageResult
    {
        return new StageResult(
            stageName: $result->stageName,
            status: WorkflowStatus::Cancelled,
            output: $result->output,
            error: $result->error ?? self::STOPPED_STAGE_ERROR,
            agents: $result->agents,
            startedAt: $result->startedAt,
            completedAt: $result->completedAt,
            optionalFailed: $result->optionalFailed,
        );
    }

    /**
     * End the closing stages of the run that was cancelled, also when they
     * have not begun: what a second cancel does, for whom the first has already
     * let go of the run.
     *
     * @param ?CancellationSource $of the token of the run that is meant, null for whichever runs
     * @return bool whether a cancelled run was still on its way to its end
     */
    public function endClosingStages(?CancellationSource $of = null): bool
    {
        if ($of !== null && $of !== $this->startedWith) {
            return false;
        }
        if ($this->closingTime === null && $this->runCancellation?->isCancelled() !== true || $this->closingTime?->isOver() === true) {
            return false;
        }
        $this->closingTime()->end();

        return true;
    }

    /** @param array<array-key, mixed> $stages the names of those no longer started */
    private function announceUnclosed(array $stages): void
    {
        if ($stages !== []) {
            $this->announce(
                'Closing stages not run: ' . implode(', ', array_map('strval', $stages)) . '. ' . ucfirst($this->closingTime?->reason() ?? 'the closing stages were cancelled too') . '.',
                'closing',
                null,
            );
        }
    }

    private function closingTime(): ClosingTime
    {
        return $this->closingTime ??= new ClosingTime($this->closingClock ?? static fn (): int => hrtime(true), ClosingStages::SECONDS_AFTER_CANCEL);
    }

    /**
     * The closing stages that still run when the live run is cancelled now,
     * those of an included workflow first.
     *
     * @param ?CancellationSource $of the token of the run that is meant, null for whichever runs
     * @return list<string>
     */
    public function closingStagesAfterCancel(?CancellationSource $of = null): array
    {
        if ($of !== null && $of !== $this->startedWith) {
            return [];
        }
        if ($this->runCancellation === null || $this->isCancelled() || $this->closingRuns > 0) {
            return [];
        }

        return array_merge(...array_map(
            static fn (array $run): array => ClosingStages::afterCancel($run['stages'], $run['stage']),
            array_reverse(array_values($this->liveRuns)),
        ));
    }

    /**
     * The clock that times the closing stages of a cancelled run, for a test.
     *
     * @param (\Closure(): int)|null $clock nanoseconds that only go up
     */
    public function setClosingClock(?\Closure $clock): void
    {
        $this->closingClock = $clock;
    }

    /**
     * Run the `always` stages of $workflow from place $from on: the run ends as
     * $ended whatever they do. They run as a run of their own inside this one,
     * without a record: the one on disk stays as the last finished stage left
     * it, so a kill in here loses nothing and a resume does not take them for
     * work that is done.
     *
     * @param array<array-key, mixed> $context
     * @param list<StageResult> $settled what the run did
     * @param array{captureId: string, status: string, error: string}|null $closing set when the stage that ended this run was a closing one itself
     */
    private function runClosingStages(Workflow $workflow, int $from, WorkflowStatus $ended, array $context, array $settled, string $runId, string $captureId, ?array $closing): ?WorkflowResult
    {
        $stages = ClosingStages::from($workflow->stages, $from);
        if ($stages === []) {
            return null;
        }
        $cancelled = $ended === WorkflowStatus::Cancelled;
        if ($cancelled && ($this->closingRuns > 0 || $this->closingTime?->isOver() === true)) {
            // The cancel was for the closing stages, of this run or of the one inside it.
            if ($this->closingRuns === 0) {
                $this->announceUnclosed(array_column($stages, 'name'));
            }

            return null;
        }
        $rows = array_column($settled, null, 'stageName');
        $captures = RunTokens::capturesRead([...$stages, ...WorkflowAnswer::reader($workflow)]);
        foreach ($workflow->stages as $at => $stage) {
            $name = (string) ($stage['name'] ?? 'unknown');
            if (isset($stages[$at])) {
                continue;
            }
            if (!array_key_exists($name . '.output', $context)) {
                $context[$name . '.output'] = '';
                $context = self::withAbsent($context, $workflow, $name);
            }
            if (!is_string($context[$name . '.capture'] ?? null)) {
                $context = $this->addCapturePath($context, $captures, $captureId, (int) $at, new StageResult($name, WorkflowStatus::Completed, ($rows[$name] ?? null)?->printed() ?? ''));
            }
        }

        [$budgetStop, $cancellation, $ignored] = [$this->budgetStop, $this->runCancellation, false];
        $this->budgetStop = null;
        if ($cancelled) {
            $this->runCancellation = $this->closingTime()->cancellation;
        }
        $detach = $cancelled ? $this->runCancellation?->onCancel($this->cancelDispatchingPools(...)) : null;
        $this->closingRuns++;
        $this->closing = $closing ?? ['captureId' => $captureId, 'status' => $ended->value, 'error' => ClosingStages::error($settled, $ended)];
        try {
            $last = $this->runGuardedFromWorkflow(
                $workflow->withStages($stages),
                $context,
                (int) array_key_first($stages),
                $runId,
                null,
                null,
                [],
                $ignored,
                false,
            );
            if ($closing === null && $this->isCancelled()) {
                $this->announceUnclosed(array_diff(array_column($stages, 'name'), array_column($last->stageResults, 'stageName')));
            }

            return $last;
        } finally {
            $this->closingRuns--;
            $detach?->unsubscribe();
            $this->budgetStop = $budgetStop;
            $this->runCancellation = $cancellation;
        }
    }

    /**
     * Let a closing stage spend what was kept of the run's budget, and never
     * more than the budget.
     *
     * @return array{tokens: ?int, cost: ?float, agents: ?int} the ceilings to put back
     */
    private function takeReserve(): array
    {
        $before = ['tokens' => $this->tokenCeiling, 'cost' => $this->costCeiling, 'agents' => $this->agentCeiling];
        [$this->tokenCeiling, $this->costCeiling] = [$this->budget['tokens'], $this->budget['cost']];
        if ($this->agentCeiling !== null) {
            $this->agentCeiling = max($this->agentCeiling, $this->agentsDispatched + ClosingStages::AGENTS);
        }

        return $before;
    }

    /** @param array{tokens: ?int, cost: ?float, agents: ?int}|null $before */
    private function giveBack(?array $before): void
    {
        if ($before !== null) {
            [$this->tokenCeiling, $this->costCeiling, $this->agentCeiling] = [$before['tokens'], $before['cost'], $before['agents']];
        }
    }

    /** Cancel every pool the current stage is still dispatching on. */
    private function cancelDispatchingPools(): void
    {
        foreach ($this->dispatchPools as $reference) {
            $reference->get()?->cancelAll();
        }
    }

    /**
     * Register $pool as one the current stage dispatches on, so a cancel
     * reaches its agents. A pool built AFTER the cancel — a pipeline's next
     * step — is cancelled before it dispatches anything, so its first
     * `executeAll()` returns at once rather than starting work the user
     * stopped.
     */
    private function dispatching(AgentWorkerPool $pool): AgentWorkerPool
    {
        if ($this->stageSeats !== null) {
            $pool = $pool->withSeats($this->stageSeats);
        }
        // P1-7: a retry is a dispatch too — with a ceiling set, the pool asks
        // before it re-runs a failed agent, and a refusal stops the run the
        // way a refused first dispatch does. After a soft cancel none starts.
        if ($this->tokenCeiling !== null || $this->costCeiling !== null || $this->runCancellation !== null) {
            $pool = $pool->withRetryGate(function (int $tokens, float $cost): ?string {
                if ($this->isStopping() || StopAtRefusal::holds($this->startedWith)) {
                    return 'the run was asked to stop';
                }
                $refusal = $this->budgetRefusal($tokens, $cost);
                if ($refusal !== null) {
                    $this->budgetStop ??= $refusal;
                    $this->announceOnce('budget', $refusal . '; a retry was not started and the run is paused');
                }

                return $refusal;
            });
        }

        if ($this->runCancellation === null) {
            return $pool;
        }

        $this->dispatchPools = array_values(array_filter(
            $this->dispatchPools,
            static fn(\WeakReference $reference): bool => $reference->get() !== null,
        ));
        $this->dispatchPools[] = \WeakReference::create($pool);

        if ($this->runCancellation->isCancelled()) {
            $pool->cancelAll();
        }

        return $pool;
    }

    /**
     * The result a cancelled run returns: the stages that settled, the last
     * of them marked {@see WorkflowStatus::Cancelled} when the cancel landed
     * while it ran — its agents were killed, so whatever it reports is not
     * the stage's work — and the run itself Cancelled.
     *
     * A pause requested before the cancel still stands, recording the
     * successful prefix, as it does for a run whose stage failed. A run that a
     * soft cancel ended ({@see isStopping()}) leaves such a record as well: what
     * was under way came to its end, and a resume goes on after it.
     *
     * @param \Closure(WorkflowStatus): WorkflowResult $snapshot
     * @param \Closure(): void $close runs the `always` stages still to come
     * @param list<StageResult> $stageResults by reference: the live list the snapshot reads
     */
    private function cancelledRun(
        \Closure $snapshot,
        \Closure $close,
        array &$stageResults,
        bool $stageInterrupted,
        string $interruptId,
        ?string $loadPath,
        bool $pauseWasRequested,
        bool &$pauseRequested,
    ): WorkflowResult {
        if ($stageInterrupted && $stageResults !== []) {
            $last = array_key_last($stageResults);
            $stage = $stageResults[$last];
            $stageResults[$last] = new StageResult(
                stageName: $stage->stageName,
                status: WorkflowStatus::Cancelled,
                output: $stage->output,
                error: $this->closingTime?->reason() ?? self::CANCELLED_STAGE_ERROR,
                agents: $stage->agents,
                startedAt: $stage->startedAt,
                completedAt: $stage->completedAt,
            );
        }

        $stopped = !$this->isCancelled();
        $close();
        $cancelled = $snapshot(WorkflowStatus::Cancelled);
        if ($stopped) {
            $cancelled = $cancelled->asStopped();
        }
        if ($pauseWasRequested || ($stopped && $loadPath !== null && !isset($this->planRuns[$interruptId]))) {
            $pauseRequested = true;
            $this->writePauseFile($interruptId, $cancelled, $loadPath, true);
        } elseif ($loadPath !== null) {
            $this->settleRecord($interruptId, $cancelled, $loadPath);
        }

        return $cancelled;
    }

    /**
     * Execute a workflow directly from a class name or callable that returns a Workflow.
     *
     * @param callable|string $workflowClass Fully-qualified class name or callable returning a Workflow.
     * @param array            $context       Key-value pairs for {{variable}} interpolation.
     * @return WorkflowResult
     * @throws \InvalidArgumentException When a context key is reserved (starts with `@`).
     * @throws WorkflowLoadException When the input cannot produce a Workflow.
     */
    public function runFromPhp(callable|string $workflowClass, array $context = []): WorkflowResult
    {
        self::refuseReservedContextKeys($context);

        // If it's callable (including anonymous functions), invoke it directly
        if (is_callable($workflowClass)) {
            $workflow = $workflowClass();
        } else {
            // Treat as a class name
            if (!class_exists($workflowClass)) {
                throw new WorkflowLoadException("Workflow class '{$workflowClass}' does not exist");
            }

            $workflow = $workflowClass;
            if (is_callable($workflow)) {
                $workflow = $workflow();
            }
        }

        if (!$workflow instanceof Workflow) {
            throw new WorkflowLoadException(
                "Workflow class must return a Workflow instance, got " . StageCondition::plainKind($workflow)
            );
        }

        return $this->runFromWorkflow($workflow, $context, 0, null);
    }

    /**
     * Execute a {@see Workflow} value the CALLER built — the model-authored
     * plan the `Workflow` tool parses with
     * {@see WorkflowRegistry::fromYamlString()} (roadmap 4.10-2) — through the
     * same stage loop, declaration checks and fail-fast rule as {@see run()}.
     *
     * What it deliberately leaves out, because the workflow has no registry
     * name to come back by:
     *  - no result is remembered and no pause file is written, so
     *    {@see pause()}/{@see resume()} do not apply — there is nothing
     *    `load()` could re-read;
     *  - no SIGINT/SIGTERM handlers (R28) are installed. Their only job is
     *    that pause file, and the tool runs this inside the forked turn child,
     *    where a handler's plain `exit()` would run PHP's shutdown over the
     *    copy of the TUI's object graph that child holds. A cancelled turn
     *    kills the child's process tree, stage agents included.
     *
     * Stage agents run on THIS engine's pool, so a caller that wants them on a
     * particular session engine builds the engine with its own pool — the
     * `Workflow` tool builds one per call — rather than re-binding a shared
     * one ({@see bindEngineBackend()} is a setter on the pool's executor, and
     * a re-bind would move every other run on that pool to a different
     * engine).
     *
     * @param array<string, mixed> $context Key-value pairs for {{variable}} interpolation.
     * @param ?int $budgetTokens P1-7: an external per-run token budget (the
     *        `Workflow` tool's `budget`, a user's "+500k"); the run's ceiling
     *        is the tighter of it and `config.maxTokens`. Null = none.
     * @throws \InvalidArgumentException When a context key is reserved (starts with `@`),
     *         or $budgetTokens is below 1.
     */
    public function runWorkflow(Workflow $workflow, array $context = [], ?CancellationSource $cancellation = null, ?int $budgetTokens = null): WorkflowResult
    {
        self::refuseReservedContextKeys($context);

        return $this->underBudget($budgetTokens, fn (): WorkflowResult => $this->underCancellation(
            $cancellation,
            fn (): WorkflowResult => $this->runFromWorkflow($workflow, $context, 0, null, interruptible: false),
        ));
    }

    /**
     * P1-8: run a Workflow-tool (model-authored) plan AS A RESUMABLE RUN.
     *
     * Everything {@see runWorkflow()} does, plus the record a registry run
     * keeps: the run gets the ID `plan-<sha8 of $planYaml>-<n>` (n = 1, 2, …,
     * each given out once, {@see WorkflowRunNumbers}), the plan YAML and the seed context are
     * stored beside the record (`<runId>.plan`, JSON, 0600) so
     * {@see resume()} — `/workflow resume <runId>` — can re-read it, and the
     * crash-safe per-stage record is written under `.running/` exactly as a
     * registry run's is. Unlike a registry run's, the record is KEPT at every
     * terminal, stamped completed/failed/cancelled/paused, so an edited plan
     * can resume a finished run ({@see resumePlan()}). Old runs are pruned
     * when a new one starts ({@see WorkflowRunRetention}).
     *
     * No SIGINT/SIGTERM handlers, for the reason {@see runWorkflow()} gives.
     *
     * @param array<string, mixed> $context
     * @param ?string $saved the name $planYaml is saved under as a workflow of the user's; null for a plan written in the call
     * @throws \InvalidArgumentException When a context key is reserved, or $budgetTokens is below 1.
     */
    public function runPlan(Workflow $workflow, string $planYaml, array $context = [], ?CancellationSource $cancellation = null, ?int $budgetTokens = null, ?string $saved = null): WorkflowResult
    {
        self::refuseReservedContextKeys($context);
        if ($budgetTokens !== null && $budgetTokens < 1) {
            throw new \InvalidArgumentException("a workflow token budget must be at least 1, got {$budgetTokens}");
        }

        $runId = $this->claimPlanRunId($planYaml, $context, $saved);
        WorkflowRunLease::acquire(\dirname($this->planFilePath($runId)), $runId);
        // Released on every way out, a throw before the run included, so a
        // failed start never leaves this process holding the run.
        try {
            $this->pruneRuns($runId);
            $this->runStartedSink?->__invoke($runId, $workflow, $this->startedBy[$runId] ?? null);

            return $this->underBudget($budgetTokens, fn (): WorkflowResult => $this->runPlanFrom($runId, $workflow, $context, 0, [], $cancellation, $saved !== null));
        } finally {
            WorkflowRunLease::release(\dirname($this->planFilePath($runId)), $runId);
        }
    }

    /**
     * P1-8: resume Workflow-tool run $runId with $workflow — the plan as it
     * stands now, possibly edited; null takes what {@see planToResume()} says,
     * which is what `/workflow resume <runId>` does.
     *
     * THE LONGEST-UNCHANGED-PREFIX RULE. Walking the plan's stages in order
     * against the record's settled rows (successes and `when:` skips, up to
     * the first failure), stage i is CARRIED — its recorded row, output and
     * context reused, nothing dispatched, no spend — while it has the same
     * name as row i and the same whole-declaration hash ({@see
     * planStageHash()}). The first stage that differs, was never settled, or
     * failed, and EVERY stage after it, run live, even a later one whose
     * declaration did not change: its inputs are the changed stage's
     * outputs, so its recorded answer can no longer be trusted. A context
     * that differs from the one the run was started (or last resumed) with
     * carries nothing at all — the declaration hash cannot see what a
     * `{{key}}` will render to. Null $context reuses the stored one. The
     * comparison is with the context the RECORD names as its own, not with the
     * stored one: the stored plan and context are replaced as soon as a resume
     * starts, the record only once something of the new run has settled, and a
     * kill between the two must not leave the old results looking like answers
     * to the new context.
     *
     * The run keeps its ID; its record and stored plan are rewritten. The
     * result's totals count only THIS call's spend (carried stages cost
     * nothing), and so does a token budget; {@see WorkflowResult::$stagesCarried}
     * says how many leading stages were carried. `config.maxTokens`, `maxCost`
     * and `maxAgents` hold for the ID: what every call before this one used
     * counts, whatever of it is carried, or a ceiling could be passed by
     * resuming often enough.
     *
     * @param ?array<string, mixed> $context
     * @param ?string $saved the name $planYaml is saved under as a workflow of the user's; not read when none is given
     * @throws WorkflowNotRunningException When $runId names no Workflow-tool run (unknown, or a saved workflow's
     *                                      run), it has no stored plan, or its writer is live in another process.
     * @throws WorkflowLoadException When the plan to run no longer parses.
     * @throws \InvalidArgumentException When a context key is reserved, or $budgetTokens is below 1.
     */
    public function resumePlan(string $runId, ?Workflow $workflow = null, ?string $planYaml = null, ?array $context = null, ?CancellationSource $cancellation = null, ?int $budgetTokens = null, ?string $saved = null): WorkflowResult
    {
        if ($budgetTokens !== null && $budgetTokens < 1) {
            throw new \InvalidArgumentException("a workflow token budget must be at least 1, got {$budgetTokens}");
        }
        self::refuseOtherIds($runId);

        $planFile = $this->planFilePath($runId);
        $stored = self::readOwnJson($planFile);
        $recordFile = $this->getPauseFilePath($runId);
        $data = self::readOwnJson($recordFile);

        if ($data !== null && ($data['planRun'] ?? null) !== true) {
            throw new WorkflowNotRunningException("'{$runId}' is a saved workflow's run, not a Workflow-tool run; resume it with /workflow resume. Nothing was dispatched");
        }
        $this->storedPlan($runId);
        if ($data !== null && self::recordNeedsLivenessJudgement($data) && !self::crashRecordIsOrphaned($data, $recordFile)) {
            throw new WorkflowNotRunningException(
                "Workflow '{$runId}' is live in another process (pid " . (int) ($data['pid'] ?? 0)
                . "), so its record cannot be resumed here; nothing was dispatched"
            );
        }
        // Before the stored plan is rewritten: a run that is executing has
        // no record until its first stage starts, and the lease is what
        // refuses a second driver in that window.
        WorkflowRunLease::acquire(\dirname($planFile), $runId);
        // Released on every way out: a plan that no longer parses or a
        // reserved key must not leave this process holding the run.
        try {
            // A prune may have held the lease between the read above and here.
            $this->refusePruned($runId);
            // This resume is the newest word on the run: an edit staged for a
            // daemon that never took it must not run after it.
            WorkflowResumeRequest::discard(\dirname($planFile), $runId);

            if ($planYaml === null || $workflow === null) {
                ['plan' => $planYaml, 'workflow' => $current, 'saved' => $saved] = $this->planToResume($runId);
                $workflow ??= $current;
            }
            $storedContext = is_array($stored['context'] ?? null) ? $stored['context'] : [];
            $context ??= $storedContext;
            self::refuseReservedContextKeys($context);

            if ($data !== null) {
                $data = $this->adoptOlderRecord(ItemJournal::fold($recordFile, $data), $recordFile, $stored['plan'], $storedContext);
            }
            [$carry, $prior, $changed] = $data === null ? [0, [], []] : $this->resumeCredit($workflow, $data, self::contextRecord($context));
            $prior['spentBefore'] = self::recordedSpend($data ?? []);
            $prior['editedFile'] = $saved !== null && $planYaml !== $stored['plan'] ? $saved : null;
            $runContext = $carry > 0 || isset($prior['loopRound']) || isset($prior['mapProgress'])
                ? [...array_diff_key(self::recordedContext($workflow, $data, $carry), array_flip($changed ?? [])), ...$context]
                : $context;

            $this->startedBy[$runId] = is_string($stored['session'] ?? null) ? $stored['session'] : null;
            // Judged by the plan and the context the rows were taken under.
            $this->handBackClaims($data ?? [], $prior, fn (): array => $this->planStages($stored['plan']) ?? $workflow->stages);

            $this->storePlan($runId, $planYaml, $context, $saved);
            $this->checkpoint('plan-stored');
            $this->planRuns[$runId] = self::contextRecord($context);
            $this->runStartedSink?->__invoke($runId, $workflow, $this->startedBy[$runId] ?? null);

            return $this->underBudget(
                $budgetTokens,
                fn (): WorkflowResult => $this->runPlanFrom($runId, $workflow, $runContext, $carry, $prior, $cancellation, $saved !== null),
            )->withStagesCarried($carry)->withTokensBefore($prior['spentBefore']['tokens']);
        } finally {
            WorkflowRunLease::release(\dirname($planFile), $runId);
        }
    }

    /**
     * Let go of the plan board rows the record $data still holds and a resume
     * that is seeded with $prior takes up no more.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $prior
     * @param \Closure(): array<array-key, mixed> $stages the declarations the rows were taken under
     */
    private function handBackClaims(array $data, array $prior, \Closure $stages): void
    {
        $waves = is_array($data['dynamicWaves'] ?? null) ? $data['dynamicWaves'] : [];
        if ($waves === []) {
            return;
        }
        $takenUnder = $stages();
        QueueWave::handBack(
            $waves,
            is_array($prior['dynamicWaves'] ?? null) ? $prior['dynamicWaves'] : [],
            $takenUnder,
            $this->environmentRoot,
            $this->finishedQueueItem($data['mapProgress'] ?? null, $takenUnder, self::withSanitizedResults(is_array($data['context'] ?? null) ? $data['context'] : [])),
        );
    }

    /**
     * The context the record $data holds, for a resume with $workflow that
     * carries its first $carry stages. What the finished stages after them had
     * answered is not in it: they run again, and one that is skipped this time
     * must not leave its old answer for a later stage to read.
     *
     * @param array<string, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function recordedContext(Workflow $workflow, array $data, int $carry): array
    {
        $context = self::withSanitizedResults(is_array($data['context'] ?? null) ? $data['context'] : []);
        $again = [];
        foreach (is_array($data['stageResults'] ?? null) ? \array_slice(array_values($data['stageResults']), $carry) : [] as $row) {
            if (is_array($row) && is_string($row['stageName'] ?? null)) {
                $again[$row['stageName']] = true;
            }
        }
        if ($again === []) {
            return $context;
        }
        $context = array_filter($context, static fn (int|string $key): bool => !isset($again[strstr((string) $key, '.', true) ?: '']), ARRAY_FILTER_USE_KEY);
        $names = $again;
        foreach ($workflow->stages as $stage) {
            if (is_array($stage) && isset($again[$stage['name'] ?? ''])) {
                $names += array_fill_keys(StageNames::of($stage), true);
            }
        }
        foreach ([self::RESULTS_CONTEXT_KEY, self::TYPED_RESULTS_CONTEXT_KEY, self::ABSENT_CONTEXT_KEY] as $key) {
            if (is_array($context[$key] ?? null)) {
                $context[$key] = array_diff_key($context[$key], $names);
            }
        }

        return $context;
    }

    /**
     * P1-8: the shared body of {@see runPlan()} and {@see resumePlan()}.
     *
     * @param array<string, mixed> $context
     * @param array<string, mixed> $prior
     */
    private function runPlanFrom(string $runId, Workflow $workflow, array $context, int $carry, array $prior, ?CancellationSource $cancellation = null, bool $saved = false): WorkflowResult
    {
        // A resume has named the context already; $context here is that one plus
        // the outputs of the stages it carries.
        $this->planRuns[$runId] ??= self::contextRecord($context);
        $this->writtenInCall = !$saved;
        $this->callerWords = $saved ? CallerWords::in($workflow, array_map('strval', array_keys($this->planRuns[$runId]['planContextKeys']))) : null;
        $pauseRequested = false;
        // A full closure for the by-reference out parameter (see resume()).
        // Interruptible only for a caller that owns the process lifecycle and
        // said so by installing a signal-pause observer (the daemon, the
        // headless verb): a SIGTERM there writes a clean, resumable pause
        // record instead of killing the run with nothing recorded.
        $interruptible = $this->signalPauseHandler !== null;
        $run = function () use ($runId, $workflow, $context, $carry, $prior, &$pauseRequested, $interruptible): WorkflowResult {
            return $this->runFromWorkflow($workflow, $context, $carry, $runId, $runId, $runId, $prior, $pauseRequested, interruptible: $interruptible);
        };
        try {
            $result = $this->underCancellation($cancellation, $run);
        } finally {
            $this->writtenInCall = false;
            $this->callerWords = null;
            WorkflowRunLease::release(\dirname($this->planFilePath($runId)), $runId);
        }
        $this->rememberResult($runId, $result, $runId);

        return $result;
    }

    /**
     * P1-8: how many leading stages of $workflow the record $data can carry
     * (the prefix rule — see {@see resumePlan()}), and the seed the stage loop
     * resumes from: the carried rows with their hashes, waves and joins, and
     * zero totals (a carried stage costs nothing this call).
     *
     * @param array<string, mixed> $data the decoded record
     * @param ?int $limit carry at most so many
     * @param bool $inFlight whether the stage after them may go on where it stopped
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function planPrefix(Workflow $workflow, array $data, ?int $limit = null, bool $inFlight = true): array
    {
        $rows = is_array($data['stageResults'] ?? null) ? array_values($data['stageResults']) : [];
        $hashes = is_array($data['planStageHashes'] ?? null) ? $data['planStageHashes'] : [];

        $stages = $this->stagesAsRun($workflow);
        $carried = [];
        foreach ($stages as $i => $stage) {
            $row = is_array($rows[$i] ?? null) ? $this->deserializeStageResult($rows[$i]) : null;
            $name = is_array($stage) ? (string) ($stage['name'] ?? '') : '';
            if ($i === $limit
                || $row === null
                || $row->stageName !== $name
                || (!$row->isSuccess() && $row->status !== WorkflowStatus::Skipped)
                || !is_string($hashes[$name] ?? null)
                || !hash_equals($hashes[$name], self::planStageHash($stage))
            ) {
                break;
            }
            $carried[] = $row;
        }

        // #26: a loop that was in flight after the carried prefix has no settled
        // row, but its settled rounds still resume it — so the seed is built
        // even when nothing carries.
        // Only the loop sitting directly after the carried prefix can resume: its
        // rounds were built on the outputs of stages that are all carried now.
        $loopRound = is_array($data['loopRound'] ?? null) ? $data['loopRound'] : null;
        if (!$inFlight || ($loopRound !== null && ($loopRound['stageIndex'] ?? null) !== count($carried))) {
            $loopRound = null;
        }
        // Item-level credit, same seat and same rule as #26 above: only the map
        // or parallel stage directly after the carried prefix can resume, and only
        // what it would do again unchanged (MapItemLedger::seed() has the guard).
        $mapProgress = is_array($data['mapProgress'] ?? null) ? $data['mapProgress'] : null;
        if (!$inFlight || ($mapProgress !== null && ($mapProgress['stageIndex'] ?? null) !== count($carried))) {
            $mapProgress = null;
        }
        // A queue map in flight holds rows under the claim its wave names, so
        // reading the board afresh would find none of them ready and leave them
        // claimed for good.
        $wave = $inFlight ? self::inFlightQueueWave($data, $stages[count($carried)] ?? null, $mapProgress) : [];
        // The workflow a `uses:` stage was running, at the same seat; its own
        // stages are judged when that stage starts ({@see includedCredit()}).
        $included = $inFlight && is_array($data['included'] ?? null) && ($data['included']['stageIndex'] ?? null) === count($carried) ? $data['included'] : null;
        if ($carried === [] && $loopRound === null && $mapProgress === null && $wave === [] && $included === null) {
            return [0, []];
        }

        $names = array_flip(array_map(static fn (StageResult $row): string => $row->stageName, $carried));
        $keep = static fn (mixed $map): array => is_array($map) ? array_intersect_key($map, $names) : [];

        return [count($carried), [
            'stageResults' => $carried,
            'totalTokens' => 0,
            'totalCost' => 0.0,
            'startedAt' => new \DateTimeImmutable(),
            'stageInputHashes' => $keep($data['stageInputHashes'] ?? null),
            'planStageHashes' => $keep($hashes),
            // A re-run stage re-expands its fan-out; only carried stages, and a
            // queue map in flight, keep their materialised lists.
            'dynamicWaves' => $keep($data['dynamicWaves'] ?? null) + $wave,
            'inputJoins' => $keep($data['inputJoins'] ?? null),
            'recordedResults' => [],
            'totalsCountRecordedRows' => true,
            'loopRound' => $loopRound,
            'mapProgress' => $mapProgress,
            'included' => $included,
        ]];
    }

    /**
     * What $stage, a `uses:` stage about to run with the values $start,
     * goes on from: $included is what the record kept of it
     * ({@see includedProgress()}). The rules are those of a plan
     * ({@see resumeCredit()}), so a stage of the included workflow that was
     * edited since runs again with all that follow it, and so does one that
     * reads a value which is another one now.
     *
     * @param array<array-key, mixed> $stage
     * @param array<string, mixed> $start
     * @return ?array{0: int, 1: array<string, mixed>, 2: array<array-key, mixed>, 3: ?string} the stages carried, the
     *         seed, the context and the run ID; null to start over
     */
    private function includedCredit(mixed $included, array $stage, int $stageIndex, Workflow $inner, array $start): ?array
    {
        $at = ['stage' => (string) ($stage['name'] ?? 'unknown'), 'stageIndex' => $stageIndex, 'uses' => $stage['uses'] ?? null];
        $data = is_array($included) ? ($included['record'] ?? null) : null;
        if (!is_array($data) || !is_string($data['planContext'] ?? null) || array_intersect_key($included, $at) != $at) {
            return null;
        }
        [$carry, $prior, $changed] = $this->resumeCredit($inner, $data, self::contextRecord($start));
        if ($prior === []) {
            return null;
        }

        return [
            $carry,
            $prior,
            [...array_diff_key(self::recordedContext($inner, $data, $carry), array_flip($changed ?? [])), ...$start],
            is_string($included['workflowId'] ?? null) && WorkflowRunId::isValid($included['workflowId']) ? $included['workflowId'] : null,
        ];
    }

    /**
     * What a resume with $workflow and $context carries of the record $data:
     * the unchanged prefix, cut where a stage reads a key the context gives
     * another value. The stage in flight goes on where it stopped unless a
     * changed key reaches what it does; a list it walks may change, since each
     * item is known by its own value.
     *
     * @param array<string, mixed> $data the present form of the record ({@see asPresentRecord()})
     * @param array{planContext: string, planContextKeys: array<string, string>} $now the context as {@see contextRecord()} names it
     * @return array{0: int, 1: array<string, mixed>, 2: ?list<string>} the stages carried, the seed they resume from, and the changed keys (null when the record cannot say which)
     */
    private function resumeCredit(Workflow $workflow, array $data, array $now): array
    {
        if ($data['planContext'] === $now['planContext']) {
            return [...$this->planPrefix($workflow, $data), []];
        }
        if (!is_array($data['planContextKeys'] ?? null)) {
            return [0, [], null];
        }
        $changed = ContextKeyReads::changed($data['planContextKeys'], $now['planContextKeys']);
        [$carry, $prior] = $this->planPrefix($workflow, $data);
        $stages = array_values($workflow->stages);
        for ($i = 0; $i < $carry; $i++) {
            if (is_array($stages[$i]) && ContextKeyReads::of($stages[$i], $changed) !== []) {
                return [...$this->planPrefix($workflow, $data, $i, false), $changed];
            }
        }
        $next = $stages[$carry] ?? null;
        $looped = isset($prior['loopRound']) || isset($next['loop']);
        if (is_array($next) && ContextKeyReads::of($next, $changed, items: $looped) !== []) {
            [$carry, $prior] = $this->planPrefix($workflow, $data, inFlight: false);
        }

        return [$carry, $prior, $changed];
    }

    /**
     * What {@see resumePlan()} with the same arguments would carry and where
     * it would go on; null when no plan is stored for $runId. Nothing is
     * written, claimed or refused.
     *
     * @param ?array<array-key, mixed> $context
     * @throws WorkflowNotRunningException without a $workflow, as {@see planToResume()} does
     * @throws WorkflowLoadException likewise
     */
    public function resumePreview(string $runId, ?Workflow $workflow = null, ?array $context = null): ?PlanResumePreview
    {
        $stored = WorkflowRunId::isValid($runId) ? self::readOwnJson($this->planFilePath($runId)) : null;
        if ($stored === null || !is_string($stored['plan'] ?? null)) {
            return null;
        }
        $workflow ??= $this->planToResume($runId)['workflow'];
        $storedContext = is_array($stored['context'] ?? null) ? $stored['context'] : [];
        $context ??= $storedContext;
        $stages = $this->stagesAsRun($workflow);
        $nameOf = static fn (int $i): ?string => is_array($stages[$i] ?? null) ? (string) ($stages[$i]['name'] ?? 'unknown') : null;
        $recordFile = $this->getPauseFilePath($runId);
        $data = self::readOwnJson($recordFile);
        if ($data === null) {
            return new PlanResumePreview($runId, 0, count($stages), $nameOf(0));
        }
        $data = $this->asPresentRecord(ItemJournal::fold($recordFile, $data), $stored['plan'], $storedContext);
        [$carry, $prior, $changed] = $this->resumeCredit($workflow, $data, self::contextRecord($context));
        $insideOf = fn (int $at, array $prior, array $handing): ?string => PlanResumeInside::of($stages[$at] ?? null, $this->countingIncluded($stages[$at] ?? null, $prior, $handing), $data, $context);
        $inside = $insideOf($carry, $prior, $context);
        $lost = [];
        $unmatched = [];
        $because = null;
        if ($changed !== []) {
            // The same resume had the context not changed, to name the difference.
            [$full, $fullPrior] = $this->planPrefix($workflow, $data);
            for ($i = $carry; $i < $full; $i++) {
                $lost[] = "`{$nameOf($i)}`";
            }
            $kept = $insideOf($full, $fullPrior, $storedContext);
            if ($kept !== null && ($full > $carry || $inside === null)) {
                $lost[] = "what `{$nameOf($full)}` had done";
            } elseif ($full === $carry) {
                $unmatched = PlanResumeInside::unmatched($stages[$carry] ?? null, $prior, $storedContext, $context);
            }
            $reads = $changed === null || !is_array($stages[$carry] ?? null) ? [] : ContextKeyReads::of($stages[$carry], $changed);
            if ($lost !== []) {
                $because = $reads === [] ? 'the context changed' : 'it reads the changed context key ' . implode(', ', array_map(static fn (string $key): string => "\"{$key}\"", $reads));
            }
        }
        $included = $this->countingIncluded($stages[$carry] ?? null, $prior, $context)['included'] ?? [];
        $because ??= $included['repeats'] ?? null;
        $hash = $data['planStageHashes'][$nameOf($carry) ?? ''] ?? null;
        if ($because === null && is_string($hash) && !hash_equals($hash, self::planStageHash($stages[$carry]))) {
            $because = 'its declaration changed';
        }

        return new PlanResumePreview($runId, $carry, count($stages), $nameOf($carry), $because, $inside, $changed ?? [], $lost, $changed !== null, $unmatched, $included['carried'] ?? []);
    }

    /**
     * $prior with how many stages of the workflow that $stage includes are
     * `carried`, there and one level down each, and of how many (`stages`),
     * whether anything was finished there (`begun`), and which finished stages
     * run again and why (`repeats`), beside what the record kept of it. Judged
     * as {@see includedCredit()} will, except that what earlier stages answer
     * is not known yet: a value made of that is taken as unchanged unless it is
     * written another way now.
     *
     * @param array<string, mixed> $prior
     * @param array<array-key, mixed> $context what $stage reads
     * @return array<string, mixed>
     */
    private function countingIncluded(mixed $stage, array $prior, array $context): array
    {
        $included = $prior['included'] ?? null;
        $record = $included['record'] ?? null;
        if (!is_array($stage) || !is_string($record['planContext'] ?? null) || ($included['uses'] ?? null) !== ($stage['uses'] ?? null) || ($included['stage'] ?? null) !== ($stage['name'] ?? null)) {
            return array_diff_key($prior, ['included' => 1]);
        }
        try {
            $inner = $this->registry->load($stage['uses']);
        } catch (\Throwable) {
            // The resume will say so.
            return array_diff_key($prior, ['included' => 1]);
        }
        $with = is_array($stage['with'] ?? null) ? $stage['with'] : [];
        $given = $this->givenAhead($with, $context);
        $now = self::contextRecord($given);
        $then = is_array($record['planContextKeys'] ?? null) ? $record['planContextKeys'] : [];
        foreach (array_diff_key($with, $given) as $key => $value) {
            $written = $included['with'][$key] ?? null;
            $now['planContextKeys'][(string) $key] = $written === null || $written === self::declarationIdentity($value) ? $then[$key] ?? '' : 'written another way';
        }
        if ($now['planContextKeys'] == $then) {
            $now['planContext'] = $record['planContext'];
        }
        [$carried, $seed, $changed] = $this->resumeCredit($inner, $record, $now);
        $inside = [...(is_array($record['context'] ?? null) ? $record['context'] : []), ...$given];
        $next = $this->stagesAsRun($inner)[$carried] ?? null;
        $deeper = $this->countingIncluded($next, $seed, $inside);

        $within = static fn (array $prior): ?string => PlanResumeInside::of($next, $prior, $record, $inside);
        $kept = $within($deeper);
        [$unchanged, $before] = $this->planPrefix($inner, $record);
        $finished = 0;
        foreach (is_array($record['stageResults'] ?? null) ? $record['stageResults'] : [] as $row) {
            $row = is_array($row) ? $this->deserializeStageResult($row) : null;
            if ($row === null || (!$row->isSuccess() && $row->status !== WorkflowStatus::Skipped)) {
                break;
            }
            $finished++;
        }
        $reads = is_array($next) ? ContextKeyReads::of($next, $changed ?? []) : [];
        $handed = 'what it is handed changed' . ($reads === [] ? '' : ' in ' . implode(', ', array_map(static fn (string $key): string => "\"{$key}\"", $reads)));
        $repeats = null;
        if ($carried < $finished) {
            $one = $finished - $carried === 1;
            $repeats = sprintf('%d finished stage%s of "%s" run%s again, since %s', $finished - $carried, $one ? '' : 's', $stage['uses'], $one ? 's' : '', $carried === $unchanged ? 'its file changed' : $handed);
        } elseif ($kept === null && $reads !== [] && $within($this->countingIncluded($next, $before, $record['context'] ?? [])) !== null) {
            $repeats = "what `{$next['name']}` of \"{$stage['uses']}\" had done runs again, since {$handed}";
        }
        $prior['included'] = [
            'carried' => [$carried, ...($deeper['included']['carried'] ?? [])],
            'stages' => count($inner->stages),
            // An item or an agent that failed is on the record, but nothing is lost with it.
            'begun' => $carried > 0 || $kept !== null,
            'repeats' => $repeats ?? $deeper['included']['repeats'] ?? null,
        ] + $included;

        return $prior;
    }

    /**
     * What `with:` $with hands over as far as $context says it before the run:
     * without the values that read what a stage answers or the run itself is.
     *
     * @param array<array-key, mixed> $with
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private function givenAhead(array $with, array $context): array
    {
        $given = [];
        foreach ($with as $key => $value) {
            $known = true;
            $parts = [$value];
            array_walk_recursive($parts, static function (mixed $part) use (&$known): void {
                $known = $known && !(is_string($part) && preg_match('/\{\{[^{}]*\.[^{}]*\}\}/', $part) === 1);
            });
            if ($known) {
                $given[$key] = $this->interpolateSeed($value, $context);
            }
        }

        return $given;
    }

    /**
     * What a plan run's record says the run has used, over all its calls.
     *
     * @param array<array-key, mixed> $data the folded record, or [] for none
     * @return array{dispatched: int, tokens: int, cost: float}
     */
    private static function recordedSpend(array $data): array
    {
        $number = static fn (string $key): int|float => is_int($data[$key] ?? null) || is_float($data[$key] ?? null) ? max(0, $data[$key]) : 0;

        return ['dispatched' => (int) $number('agentsDispatched'), 'tokens' => (int) $number('totalTokens'), 'cost' => (float) $number('totalCost')];
    }

    /**
     * The recorded wave of $stage, keyed by its name, when it is a queue map
     * the record stopped inside of and its fan-out is still the one declared,
     * or those taken inside it when it is a `uses:` stage; else []. A record that says how the run ended (failed, cancelled) left no
     * claim behind: that stage settled or released every row, and re-running it
     * takes the rows that are ready now.
     *
     * @param array<string, mixed> $data
     * @param ?array<string, mixed> $mapProgress
     * @return array<string, mixed>
     */
    private static function inFlightQueueWave(array $data, mixed $stage, ?array $mapProgress): array
    {
        $name = is_array($stage) ? (string) ($stage['name'] ?? '') : '';
        $waves = is_array($data['dynamicWaves'] ?? null) ? $data['dynamicWaves'] : [];
        $wave = $waves[$name] ?? null;
        if (!is_array($stage) || !in_array($data['status'] ?? null, [WorkflowStatus::Paused->value, WorkflowStatus::Running->value], true)) {
            return [];
        }
        if (isset($stage['uses'])) {
            return array_filter(QueueWave::included($waves), static fn (array $wave): bool => $wave['included'] === $name);
        }
        if (!isset($stage['from']['queue']) || !is_array($wave)) {
            return [];
        }
        // A record older than the wave's own identity has the item ledger's.
        $hash = $wave['fanOut'] ?? $mapProgress['hash'] ?? null;

        return is_string($hash) && $hash === FanOutIdentity::of($stage) ? [$name => $wave] : [];
    }

    /**
     * P1-8: the identity a plan resume compares — the WHOLE stage
     * declaration (tasks with every key, `when`, `loop`, `from`, `capture`,
     * …), stricter than the `cache:` door's {@see stageInputHash()} because a
     * plan's author edits any of it between calls. `announce` and `cache`
     * are presentation and opt-in switches, never identity. A declaration
     * that cannot be encoded hashes to '' — never equal, so never carried.
     *
     * @param array<string, mixed>|mixed $stage
     */
    private static function planStageHash(mixed $stage): string
    {
        if (!is_array($stage)) {
            return '';
        }
        unset($stage['announce'], $stage['cache']);

        try {
            return hash('sha256', json_encode($stage, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            return '';
        }
    }

    /**
     * $data with what an older version's record leaves to the stored plan
     * beside it, written back before that plan is replaced: the context the
     * run was started with, and the present name of its item ledger.
     *
     * @param array<string, mixed> $data the record
     * @param array<string, mixed> $storedContext
     * @return array<string, mixed> with a `planContext`
     */
    private function adoptOlderRecord(array $data, string $recordFile, string $storedPlan, array $storedContext): array
    {
        $adopted = $this->asPresentRecord($data, $storedPlan, $storedContext);
        if ($adopted !== $data) {
            // The mtime is the dead writer's heartbeat, not ours.
            $heartbeat = @filemtime($recordFile);
            AtomicJsonFile::new($recordFile)->withPermissions(0600)->write($adopted);
            $heartbeat === false || @touch($recordFile, $heartbeat);
        }

        return $adopted;
    }

    /**
     * {@see adoptOlderRecord()} without the write.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $storedContext
     * @return array<string, mixed>
     */
    private function asPresentRecord(array $data, string $storedPlan, array $storedContext): array
    {
        $ofStored = self::contextRecord($storedContext);
        if (!is_string($data['planContext'] ?? null)) {
            $data['planContext'] = $ofStored['planContext'];
        }
        if (!is_array($data['planContextKeys'] ?? null) && $data['planContext'] === $ofStored['planContext']) {
            $data['planContextKeys'] = $ofStored['planContextKeys'];
        }
        if (is_array($data['mapProgress'] ?? null)) {
            $data['mapProgress'] = FanOutIdentity::adoptPlan($data['mapProgress'], fn (): Workflow => $this->registry->fromYamlString($storedPlan, self::PLAN_SOURCE));
        }

        return $data;
    }

    /**
     * How a record names the context its results were made with: as a whole,
     * and key by key so a resume with another one can say what changed.
     *
     * @param array<array-key, mixed> $context
     * @return array{planContext: string, planContextKeys: array<string, string>}
     */
    private static function contextRecord(array $context): array
    {
        return ['planContext' => self::contextIdentity($context), 'planContextKeys' => ContextKeyReads::identities($context, static fn (mixed $value): string => hash('sha256', self::canonicalJson($value)))];
    }

    /** A value of the plan as it is written, its tokens unfilled. */
    private static function declarationIdentity(mixed $value): string
    {
        return hash('sha256', self::canonicalJson($value));
    }

    /** @param array<string, mixed> $context */
    private static function contextIdentity(array $context): string
    {
        return hash('sha256', self::canonicalJson($context));
    }

    /** P1-8: a JSON value with every object's keys sorted, so key order never reads as a change. */
    private static function canonicalJson(mixed $value): string
    {
        $sort = static function (mixed $v) use (&$sort): mixed {
            if (!is_array($v)) {
                return $v;
            }
            if (!array_is_list($v)) {
                ksort($v);
            }

            return array_map($sort, $v);
        };

        return (string) json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * P1-8: the directory this engine keeps run records in (`.running/` under
     * the registry's user tier) — capture files live in `<runId>.stages/`
     * under it ({@see stageCapturePath()}).
     */
    public function runRecordDirectory(): string
    {
        return $this->registry->workflowsPath() . '/' . self::PAUSE_DIR;
    }

    /** P1-8: where a plan run's stored plan lives — beside its record. */
    private function planFilePath(string $runId): string
    {
        return \dirname($this->getPauseFilePath($runId)) . '/' . $runId . '.plan';
    }

    /**
     * P1-8: claim the next `plan-<sha8>-<n>` for $planYaml by creating its
     * stored-plan file exclusively, then fill it.
     *
     * @param array<string, mixed> $context
     */
    private function claimPlanRunId(string $planYaml, array $context, ?string $saved, bool $byUser = false): string
    {
        $digest = substr(hash('sha256', $planYaml), 0, 8);
        $directory = \dirname($this->getPauseFilePath(self::PLAN_RUN_PREFIX . $digest . '-1'));
        PrivateDir::ensure($directory, 'workflow run records');

        // The file made here is what gives an ID its one owner. An older
        // version beside this one claims by it alone, and so does this one when
        // it cannot have the counter: a loaded host must not fail a start. The
        // number may be taken by the time it is used; the next one is not.
        $numbers = WorkflowRunNumbers::in($directory);
        $uncounted = null;
        for ($attempt = 0; ; $attempt++) {
            try {
                $number = $uncounted === null ? $numbers->next($digest) : $numbers->unclaimed($digest);
            } catch (\RuntimeException $uncounted) {
                $number = $numbers->unclaimed($digest);
            }
            $runId = self::PLAN_RUN_PREFIX . $digest . '-' . $number;
            $handle = @fopen($this->planFilePath($runId), 'x');
            if ($handle === false) {
                if ($attempt >= 100) {
                    throw new \RuntimeException("could not claim a run ID for this plan under {$directory}", previous: $uncounted);
                }
                continue;
            }
            fclose($handle);
            $this->startedBy[$runId] = $this->session;
            $this->storePlan($runId, $planYaml, $context, $saved, $byUser);

            return $runId;
        }
    }

    /**
     * Claim a durable run identity for $planYaml without starting it: the
     * stored plan and seed context land exactly as a foreground run writes
     * them, and the returned id is all a background worker needs to resume
     * the run by itself later (resumePlan() rebuilds the plan from the
     * stored bytes when handed the id alone). No run-started narration
     * fires — nothing is running yet, and a background dispatch has no
     * host turn to narrate into.
     *
     * @param array<string, mixed> $context
     */
    public function claimPlanRun(string $planYaml, array $context = [], ?string $saved = null, bool $byUser = false): string
    {
        $runId = $this->claimPlanRunId($planYaml, $context, $saved, $byUser);
        $this->pruneRuns($runId);

        return $runId;
    }

    /**
     * P1-8: (re)write a plan run's stored plan and seed context — what a
     * TUI resume re-reads and what the next resume's context is compared to.
     *
     * @param array<string, mixed> $context
     */
    private function storePlan(string $runId, string $planYaml, array $context, ?string $saved, bool $byUser = false): void
    {
        $this->savedPlans[$runId] = $saved;
        // The plan once more as a file to edit and hand back. It is written only
        // when the plan is another one: a resume that says nothing of the plan
        // must not undo an edit nobody has sent yet.
        $stored = self::readOwnJson($this->planFilePath($runId));
        $editable = WorkflowRunSidecars::editablePlanPath($this->runRecordDirectory(), $runId);
        if (($stored['plan'] ?? null) !== $planYaml || !is_file($editable)) {
            try {
                PrivateDir::ensure(\dirname($editable), 'workflow stage captures');
                AtomicFileWriter::write($editable, $planYaml, 0600);
            } catch (\RuntimeException) {
                // A convenience beside the stored plan, never a reason not to run.
            }
        }
        AtomicJsonFile::new($this->planFilePath($runId))
            ->withPermissions(0600)
            ->write([
                'runId' => $runId,
                'plan' => $planYaml,
                'context' => $context,
                // Absent or false: the plan was written in a call.
                'saved' => $saved !== null,
                'storedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
            // Said when the run is claimed, and kept by every resume.
            ] + ($saved === null ? [] : ['savedAs' => $saved]) + ($byUser || ($stored['byUser'] ?? null) === true ? ['byUser' => true] : []) + (($this->startedBy[$runId] ?? null) === null ? [] : ['session' => $this->startedBy[$runId]]));
    }

    /** @throws WorkflowNotRunningException when $runId was a run that has been pruned */
    private function refusePruned(string $runId): void
    {
        if (WorkflowRunNumbers::in($this->runRecordDirectory())->wasPruned($runId)) {
            throw new WorkflowNotRunningException(ucfirst(WorkflowRunRetention::prunedMessage($runId)));
        }
    }

    /**
     * Whether a live process, this one included, is executing run $runId of
     * the record directory $recordDirectory: it holds the run's lease, or it
     * signed the run's record, for a run of a version that took no lease or
     * whose lease could not be written.
     *
     * @param string $workflow a saved workflow's name, which its record may be filed under; '' for a plan run
     */
    public static function isDriven(string $recordDirectory, string $runId, string $workflow = ''): bool
    {
        if (WorkflowRunLease::liveHolder($recordDirectory, $runId, true) !== null) {
            return true;
        }
        [$record, $data] = self::recordOfRun($recordDirectory, $runId, $workflow);

        return $data !== null
            && self::recordNeedsLivenessJudgement($data)
            && !self::crashRecordIsOrphaned($data, $record);
    }

    /**
     * How run $runId, which nobody executes ({@see isDriven()}), was left by
     * its record: paused, or how it ended. Null when there is no record, or
     * the last it says is that the run works: its process died.
     *
     * @param string $workflow as for {@see isDriven()}
     */
    public static function leftAs(string $recordDirectory, string $runId, string $workflow = ''): ?WorkflowStatus
    {
        [, $data] = self::recordOfRun($recordDirectory, $runId, $workflow);
        if ($data === null || self::recordNeedsLivenessJudgement($data)) {
            return null;
        }
        $status = \is_string($data['status'] ?? null) ? WorkflowStatus::tryFrom($data['status']) : null;

        return $status === WorkflowStatus::Paused || $status?->isTerminal() === true ? $status : null;
    }

    /**
     * The record of run $runId, under its own name or its workflow's, and what
     * it says; null facts when there is none, or it is of another run.
     *
     * @return array{0: string, 1: ?array<string, mixed>}
     */
    private static function recordOfRun(string $recordDirectory, string $runId, string $workflow): array
    {
        $record = rtrim($recordDirectory, '/') . '/' . $runId . '.json';
        $data = WorkflowRecordFacts::of($record);
        if ($data === null && $workflow !== '' && !WorkflowRunId::isValid($runId)) {
            $record = rtrim($recordDirectory, '/') . '/' . $workflow . '.json';
            $data = WorkflowRecordFacts::of($record);
        }

        return [$record, $data !== null && ($data['workflowId'] ?? $runId) === $runId ? $data : null];
    }

    /**
     * Delete the old runs that need not be kept ({@see WorkflowRunRetention}),
     * now that run $current starts. That start never fails over an old run:
     * what cannot be deleted stays for the next one.
     */
    private function pruneRuns(string $current): void
    {
        $directory = $this->runRecordDirectory();
        try {
            WorkflowRunRetention::configured($directory, static fn (string $runId, string $workflow): bool => self::isDriven($directory, $runId, $workflow))
                ->prune($current, $this->session);
        } catch (\Throwable $e) {
            Log::channel(Log::APP, 'old workflow runs were not pruned: ' . $e->getMessage());
        }
    }

    /**
     * P1-8: one of this engine's own `.running/` files (a run record or a
     * stored plan) decoded, or null when it is absent or not a JSON object.
     *
     * @return ?array<string, mixed>
     */
    private static function readOwnJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * P1-7: run $run with $budgetTokens as the external token budget the
     * outermost run takes; the previous value comes back afterwards.
     *
     * @throws \InvalidArgumentException When $budgetTokens is below 1.
     */
    private function underBudget(?int $budgetTokens, \Closure $run): WorkflowResult
    {
        if ($budgetTokens !== null && $budgetTokens < 1) {
            throw new \InvalidArgumentException("a workflow token budget must be at least 1, got {$budgetTokens}");
        }

        $previous = $this->externalTokenBudget;
        $this->externalTokenBudget = $budgetTokens;
        try {
            return $run();
        } finally {
            $this->externalTokenBudget = $previous;
        }
    }

    /**
     * P2-2: stream every announcement as it is made — `$sink($line, $meta)`
     * with `$meta = ['kind' => announce|truncation|casualties|budget|ceiling|messages|command-retry|review-round|optional|closing|started-over|edited,
     * 'stage' => ?string, 'workflowId' => string]`. Called synchronously on
     * the run's own path; a sink that throws is the caller's bug and is
     * swallowed so it can never break the run. Null (the default) streams
     * nothing — the lines are still collected on
     * {@see WorkflowResult::$announcements}.
     *
     * @param ?\Closure(string, array<string, mixed>): void $sink
     */
    public function setAnnouncementSink(?\Closure $sink): void
    {
        $this->announcementSink = $sink;
    }

    /**
     * Tell the caller a run's ID, and the workflow it runs, the moment the ID
     * exists, while the run is still in flight. The ID otherwise reaches the caller only in the
     * final result, so a process killed mid-run (the model path exits 143 with
     * no pause record) would leave the user nothing to resume by. The plan is
     * stored at claim time, so the ID is resumable from this point on. A saved
     * workflow's run is announced too, a resumed one under the ID it had.
     *
     * @param ?\Closure(string, Workflow, ?string): void $sink the third argument is the session that started the
     *        run, a resumed one's first; null when it is not known
     */
    public function setRunStartedSink(?\Closure $sink): void
    {
        $this->runStartedSink = $sink;
    }

    /**
     * The session the runs started from now on belong to. It is written to
     * their record, stored plan and journal, and protects them from the
     * pruning of old runs while the session is open.
     */
    public function setSession(?string $sessionId): void
    {
        $this->session = $sessionId === '' ? null : $sessionId;
    }

    /**
     * Persist the current state of a workflow so it can be resumed later.
     *
     * Writes a pause file to `<workflowsPath>/.running/<name>.json` containing:
     * the stages that SUCCEEDED, the context, their stage results, the
     * token/cost totals, and timing. Three cases, one serializer
     * ({@see writePauseFile()}) for all of them and for the SIGINT/SIGTERM
     * handler:
     *
     *  - A LIVE run ({@see $liveRuns}) — `/workflow pause` while `Chat`'s
     *    workflow fiber is suspended between agent polls. The file is written
     *    at once from the stages that have finished, and the run is asked to
     *    stop: its stage loop checks before starting each stage, ends with
     *    {@see WorkflowStatus::Paused}, and rewrites the file with the final
     *    set. The stage in flight is NOT interrupted — it finishes, is
     *    recorded, and the next one is not started. If that stage fails,
     *    the run reports Failed and the file keeps the successful prefix, so
     *    a resume re-runs the failed stage. If it was the LAST stage, the run
     *    simply completed and the file is withdrawn: there is nothing left to
     *    resume.
     *  - A FINISHED run this engine remembers. A FAILED one is the recovery
     *    path — pause, fix the cause, resume — and resume re-runs the stage
     *    that failed. A COMPLETED one is still accepted (it records the run,
     *    and resuming it runs nothing and reports completed).
     *  - Neither: {@see WorkflowNotRunningException}.
     *
     * AUDIT WF-2: `stagesCompleted` used to be `count($result->stageResults)`,
     * which for a failed run INCLUDES the stage that failed — so resume
     * skipped it, fed an empty `{{b.output}}` downstream and reported success.
     * Only the successful prefix is counted and persisted now (the loop fails
     * fast, so successes are always a prefix).
     *
     * Of the stage in flight the file keeps the items of a map, the agents of a
     * parallel stage, the rounds of a loop and the finished stages of an
     * included workflow; a stage of any other kind starts over.
     *
     * EITHER IDENTIFIER WORKS: the workflow name/path {@see run()} was called
     * with, or the `<name>-<hash>` run ID the transcript printed for it.
     * {@see pauseFileFor()} says which record each of them means.
     *
     * @param string $workflowId The workflow name/path used when calling run(),
     *        or the run ID printed for that run.
     * @throws WorkflowNotRunningException When no live or finished run is found for this workflowId.
     */
    public function pause(string $workflowId): void
    {
        $token = $this->liveRunFor($workflowId);
        if ($token !== null) {
            $this->liveRuns[$token]['pauseRequested'] = true;
            $frame = $this->liveRuns[$token];
            $this->writePauseFile($frame['key'], ($frame['snapshot'])(WorkflowStatus::Paused), $frame['loadPath'], true);

            return;
        }

        $key = $this->runKeyFor($workflowId);
        if ($key === null) {
            throw new WorkflowNotRunningException(
                "No result found for workflow '{$workflowId}'. Run the workflow first before pausing."
            );
        }

        $result = $this->resultsByName[$key];
        $loadPath = $this->loadPathsByKey[$key] ?? null;
        if ($key === $loadPath && WorkflowRunId::isRun($result->workflowId) && self::isRecordOfAnotherRun($this->getPauseFilePath($key), $result->workflowId)) {
            // Another run has taken the name since this one ended.
            $key = $result->workflowId;
        }
        if (!$this->markPaused($key, $result->workflowId)) {
            $this->writePauseFile($key, $result, $loadPath, true);
        }
    }

    /**
     * Make a pause of the record that the ended run $runId of a saved workflow
     * left: what it knows of the finished stages and items is more than the
     * remembered result does. False when there is no such record.
     */
    private function markPaused(string $key, string $runId): bool
    {
        $file = $this->getPauseFilePath($key);
        $data = isset($this->planRuns[$key]) ? null : self::readOwnJson($file);
        if ($data === null || ($data['workflowId'] ?? null) !== $runId || !is_array($data['planStageHashes'] ?? null)) {
            return false;
        }
        // The rows of a plan board that a stage took which then failed are
        // settled or free again; under a pause they would read as still held.
        $finished = array_flip(array_column(is_array($data['stageResults'] ?? null) ? $data['stageResults'] : [], 'stageName'));
        $data['dynamicWaves'] = array_filter(
            is_array($data['dynamicWaves'] ?? null) ? $data['dynamicWaves'] : [],
            static fn (mixed $wave, int|string $name): bool => isset($finished[is_array($wave) && is_string($wave['included'] ?? null) ? $wave['included'] : $name]),
            ARRAY_FILTER_USE_BOTH,
        );
        AtomicJsonFile::new($file)->withPermissions(0600)->write([
            ...$data,
            'status' => WorkflowStatus::Paused->value,
            'pausedCleanly' => true,
            'pausedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ]);

        return true;
    }

    /**
     * Go on with a run that was paused, killed or cancelled, or that failed,
     * from its record.
     *
     * Accepts either identifier, for the reason {@see pause()} does — the run ID
     * the transcript printed, or the workflow name; {@see ResumableRuns} says
     * which run a name means.
     *
     * WHAT IS CARRIED is decided by the rule of a Workflow-tool run
     * ({@see resumePlan()}): the longest prefix of finished stages whose
     * declaration in the workflow file is still the one they ran under. The
     * stage in flight goes on where it stopped, unless it was edited.
     *
     * THE RESUMED RESULT IS ABSOLUTE, not resume-relative. The paused run's
     * successful stage results are deserialized and seed the resumed run, and
     * its token/cost totals and start time carry over, so the returned
     * {@see WorkflowResult} covers the whole run: its stage list, "Stages
     * completed", and totals are what the run as a whole did (AUDIT WF-2: the
     * paused half's tokens and cost used to vanish from the totals). Because
     * it is absolute, it is also remembered ({@see rememberResult()}) under
     * the pause file's name, so a later {@see pause()} or {@see status()}
     * of the resumed run answers for the resumed run rather than for the one
     * it was resumed from.
     *
     * THE RECORD GOES when the run has done all it had to
     * ({@see settleRecord()}). One that failed again keeps it, so it can be
     * resumed again; so does one that was refused before anything ran.
     *
     * An older record does not say how its stages were declared. Then the
     * stages to skip are the file's `stagesCompleted`, capped at the
     * successful prefix of its recorded `stageResults` when it records any —
     * a file written before WF-2 counted the failed stage too, and re-running
     * a stage is recoverable where skipping it is not. A file that records no
     * stage results (an older hand-written shape) is trusted for its count,
     * and the skipped stages are represented by results rebuilt from the
     * context's `<stage>.output` entries.
     *
     * @param string $workflowId The run ID or the workflow name.
     * @return WorkflowResult The final result after the resumed run completes, fails, or is paused again.
     * @throws WorkflowNotRunningException When there is no run to go on with ({@see runToResume()}), or the
     *                                      only file found is a crash record whose writer process
     *                                      is still live elsewhere, or another process is resuming
     *                                      it (refused so two processes never drive one run; an
     *                                      ORPHANED record resumes normally).
     * @throws WorkflowNotFoundException   When the workflow definition can no longer be loaded.
     */
    public function resume(string $workflowId, ?CancellationSource $cancellation = null, ?int $budgetTokens = null): WorkflowResult
    {
        $workflowId = $this->runToResume($workflowId);
        if (WorkflowRunId::isValid($workflowId) && is_file($this->planFilePath($workflowId))) {
            return $this->resumePlan($workflowId, cancellation: $cancellation, budgetTokens: $budgetTokens);
        }
        $pauseFile = $this->pauseFileFor($workflowId)
            ?? throw new WorkflowNotRunningException("No workflow run to resume was found with the ID or name '{$workflowId}'");

        $data = json_decode((string) file_get_contents($pauseFile), true);
        $data = is_array($data) ? $data : [];

        // P1-8: a Workflow-tool run has no registry name — it resumes from
        // the plan stored beside its record, under the prefix rule, and its
        // record is kept rather than consumed.
        if (($data['planRun'] ?? null) === true) {
            return $this->resumePlan(basename($pauseFile, '.json'), cancellation: $cancellation, budgetTokens: $budgetTokens);
        }

        // One driver, as for a plan run: until something of this resume has
        // settled, the record still reads as free to take.
        $recordKey = basename($pauseFile, '.json');
        // Not to be given back by a resume that is refused because the run is
        // live in this very process.
        $held = WorkflowRunLease::isHeldHere(\dirname($pauseFile), $recordKey);
        WorkflowRunLease::acquire(\dirname($pauseFile), $recordKey);
        try {
            return $this->resumeSaved($workflowId, $pauseFile, $cancellation, $budgetTokens);
        } finally {
            if (!$held) {
                WorkflowRunLease::release(\dirname($pauseFile), $recordKey);
            }
        }
    }

    /**
     * The ID of the run that {@see resume()} goes on with for $identifier, a
     * run ID or a workflow's name; $identifier itself for a damaged or an old
     * record that does not say whose it is. Nothing is started or claimed.
     *
     * @throws WorkflowNotRunningException when there is none, or it has nothing left to do; the message says why
     */
    public function runToResume(string $identifier): string
    {
        $directory = \dirname($this->getPauseFilePath($identifier));
        $live = $this->liveRunFor($identifier);
        if ($live !== null) {
            return $this->liveRuns[$live]['workflowId'];
        }
        $runs = ResumableRuns::in($directory, $this->environmentRoot);
        try {
            $runId = $runs->named($identifier);
        } catch (WorkflowNotRunningException $e) {
            if (isset($this->runKeysById[$identifier]) && $this->pauseFileFor($identifier) !== null) {
                // A damaged record of a run of this process.
                return $identifier;
            }
            $this->refusePruned($identifier);
            $last = $this->resultsByName[$this->runKeyFor($identifier) ?? ''] ?? null;
            if ($last !== null && self::isWhollyDone($last) && $runs->endOf($identifier) === null) {
                // One that ran without a journal, of which nothing else is left.
                throw new WorkflowNotRunningException("Workflow run {$last->workflowId} completed, so there is nothing left to do");
            }

            throw $e;
        }
        $this->refuseNothingLeft($runId);

        return $runId;
    }

    /**
     * The ID under which the run $identifier names can be resumed, or null
     * when it cannot be: it runs, it completed, or it left no record. For
     * whoever shows a run; {@see runToResume()} says what a name typed by the
     * user takes up, and why nothing.
     */
    public function resumableAs(string $identifier): ?string
    {
        $file = $this->liveRunFor($identifier) === null ? $this->pauseFileFor($identifier) : null;
        $facts = $file === null ? null : WorkflowRecordFacts::of($file);
        $runId = $facts['workflowId'] ?? null;

        return is_string($runId) && ResumableRuns::canResume($this->runRecordDirectory(), $runId, ($facts['planRun'] ?? null) === true ? '' : (string) ($facts['workflowPath'] ?? '')) ? $runId : null;
    }

    /** @throws WorkflowNotRunningException when run $runId completed and its workflow asks for nothing it has not done */
    private function refuseNothingLeft(string $runId): void
    {
        $file = $this->pauseFileFor($runId);
        $data = $file === null || (WorkflowRecordFacts::of($file)['status'] ?? null) !== WorkflowStatus::Completed->value ? null : self::readOwnJson($file);
        if ($data === null) {
            return;
        }
        if (($data['planRun'] ?? null) === true) {
            $preview = $this->resumePreview($runId);
            $left = $preview === null || $preview->carried < $preview->stages;
        } else {
            $workflow = $this->registry->load((string) ($data['workflowPath'] ?? ''));
            $left = $this->planPrefix($workflow, $data)[0] < count($workflow->stages);
        }
        if ($left) {
            return;
        }
        $failed = array_column(array_filter(is_array($data['stageResults'] ?? null) ? $data['stageResults'] : [], static fn (mixed $row): bool => is_array($row) && (($row['tolerated'] ?? false) === true || ($row['optionalFailed'] ?? 0) > 0)), 'stageName');

        throw new WorkflowNotRunningException("Workflow run {$runId} completed, so there is nothing left to do" . ($failed === []
            ? ''
            : ': what failed in ' . implode(', ', array_map(static fn (mixed $name): string => "'{$name}'", $failed)) . ' was optional and is not tried again unless you edit the stage'));
    }

    /** The body of {@see resume()} for a saved workflow's run, under its lease. */
    private function resumeSaved(string $workflowId, string $pauseFile, ?CancellationSource $cancellation, ?int $budgetTokens): WorkflowResult
    {
        // Read again: whoever held the lease before may have finished the run
        // and consumed its record, or left a newer one.
        $data = self::readOwnJson($pauseFile);
        if ($data === null && !is_file($pauseFile)) {
            throw new WorkflowNotRunningException("Workflow run '{$workflowId}' has been finished by another process meanwhile, so there is nothing left to do");
        }
        $data = ItemJournal::fold($pauseFile, $data ?? []);

        $workflowPath = $data['workflowPath'] ?? null;
        if (!is_string($workflowPath) || $workflowPath === '') {
            throw new WorkflowNotRunningException(
                "The pause record for workflow '{$workflowId}' is corrupt: missing 'workflowPath' field"
            );
        }

        // A crash-class record whose writer is still running is NOT a pause at
        // all: another process owns this run and its record. Resuming here would
        // start a second writer racing the first over the same file (and
        // double-dispatching any agent stages), so refuse loudly instead — the
        // orphaned case falls through to the ordinary replay path below.
        if (self::recordNeedsLivenessJudgement($data) && !self::crashRecordIsOrphaned($data, $pauseFile)) {
            throw new WorkflowNotRunningException(
                "Workflow '{$workflowId}' is live in another process (pid "
                . (int) ($data['pid'] ?? 0) . "), so its record '" . basename($pauseFile, '.json')
                . "' cannot be resumed here"
            );
        }

        try {
            $workflow = $this->registry->load($workflowPath);
        } catch (WorkflowNotFoundException $e) {
            throw new WorkflowNotFoundException(rtrim($e->getMessage(), '.') . '. ' . self::withoutFile($workflowId, $workflowPath));
        }
        [$stagesCompleted, $prior, $context] = $this->savedCredit($workflowId, $data, $workflow);
        $this->handBackClaims($data, $prior, fn (): array => $this->stagesAsRun($workflow));

        // The pause file's OWN name is the pause identity, not the string the
        // user typed: a second interrupt during this resumed run must land on the
        // same file rather than forking a second one under the other spelling.
        // And $loadPath is threaded separately so that file stays loadable — it
        // used to be written as whatever identifier resume() was called with,
        // which for a run ID is not a name load() can resolve.
        $pauseKey = basename($pauseFile, '.json');

        $this->startedBy[$pauseKey] = is_string($data['session'] ?? null) ? $data['session'] : null;
        $pauseRequested = false;
        $runId = is_string($data['workflowId'] ?? null) && $data['workflowId'] !== '' ? $data['workflowId'] : $workflowId;
        // A full closure, not `fn`: $pauseRequested is an OUT parameter, and
        // an arrow function would capture a copy of it.
        // (The closure is built OUTSIDE the budget wrapper's arrow function,
        // which would otherwise capture a by-value copy of the reference.)
        $resumeRun = function () use ($workflow, $context, $stagesCompleted, $runId, $pauseKey, $workflowPath, $prior, &$pauseRequested): WorkflowResult {
            return $this->runFromWorkflow(
                $workflow,
                $context,
                $stagesCompleted,
                $runId,
                $pauseKey,
                $workflowPath,
                $prior,
                $pauseRequested,
            );
        };
        $result = $this->underBudget($budgetTokens, fn (): WorkflowResult => $this->underCancellation($cancellation, $resumeRun));
        $this->rememberResult($pauseKey, $result, $workflowPath);

        // Withdrawn as the run ended ({@see settleRecord()}), or it could not
        // be: the run would read as still to be finished. An older version
        // beside this one, whose runs of a workflow share one record, may have
        // written its own since.
        $consumed = !$pauseRequested && self::isWhollyDone($result) && !self::isRecordOfAnotherRun($pauseFile, $result->workflowId);
        if ($consumed && is_file($pauseFile) && !@unlink($pauseFile) && is_file($pauseFile)) {
            throw new \RuntimeException(
                "Workflow '{$workflowId}' finished ({$result->status->value}) but its pause file "
                . "'{$pauseFile}' could not be removed, so it would still read as paused"
            );
        }
        if ($consumed) {
            @unlink(ItemJournal::pathFor($pauseFile));
        }

        return $result;
    }

    /**
     * What a resume of a saved workflow's run goes on from: by the rule of a
     * plan ({@see planPrefix()}), with the totals of the whole run, which a
     * plan's are not. A stage with `cache: true` that is not in the prefix
     * keeps its recorded answer to reuse ({@see cachedStageResult()}).
     *
     * A record from before saved runs kept their stages' declarations goes by
     * the positions of its stages ({@see priorProgress()}).
     *
     * @param array<string, mixed> $data the folded record
     * @return array{0: int, 1: array<string, mixed>, 2: array<array-key, mixed>} the stages carried, the seed, the context
     * @throws WorkflowNotRunningException when such an older record has a join whose declaration was edited
     */
    private function savedCredit(string $workflowId, array $data, Workflow $workflow): array
    {
        $context = self::withSanitizedResults(is_array($data['context'] ?? null) ? $data['context'] : []);
        [$skipped, $whole] = $this->priorProgress($data, $workflow, $context);
        $hashes = $data['planStageHashes'] ?? null;
        if (is_array($hashes) && array_diff_key($whole['recordedResults'], $hashes) === []) {
            [$carry, $prior] = $this->planPrefix($workflow, $data);
            $next = array_values($workflow->stages)[$carry]['name'] ?? '';
            $list = $data['dynamicWaves'][$next] ?? null;
            if ($list !== null && !isset($list['queueRun']) && !isset($whole['recordedResults'][$next])
                && in_array($data['status'] ?? null, [WorkflowStatus::Paused->value, WorkflowStatus::Running->value], true)
            ) {
                // The fan-out it stopped in walks the list it was walking. One
                // that failed reads its source again, as a plan's does.
                $prior['dynamicWaves'][$next] = $list;
            }

            return [
                $carry,
                [...$prior, ...array_diff_key($whole, ['stageResults' => 1, 'dynamicWaves' => 1, 'inputJoins' => 1, 'loopRound' => 1, 'mapProgress' => 1, 'included' => 1])],
                self::recordedContext($workflow, $data, $carry),
            ];
        }
        // C9L: a settled join is a decision already paid for. If the workflow
        // file was edited mid-pause so any recorded join stage's declaration
        // no longer matches the ledger the pause wrote, resuming would
        // re-decide it against the new shape — refuse the resume, loudly.
        $this->refuseEditedInputJoins($workflowId, $workflow, $whole);
        // The stages skipped are taken as the file has them, for the next resume too.
        foreach (\array_slice($this->stagesAsRun($workflow), 0, $skipped) as $stage) {
            $whole['planStageHashes'][(string) ($stage['name'] ?? 'unknown')] = self::planStageHash($stage);
        }

        return [$skipped, $whole, $context];
    }

    /**
     * How far a pause file's run got: the stage index to resume at, and the
     * prior progress to seed the resumed run with. See {@see resume()} for the
     * rules.
     *
     * @param array<string, mixed> $data    the decoded pause file
     * @param array<string, mixed> $context the pause file's context
     * @return array{0: int, 1: array{stageResults: list<StageResult>, totalTokens: int, totalCost: float, startedAt: \DateTimeImmutable, stageInputHashes: array<string, string>, dynamicWaves: array<array-key, mixed>, inputJoins: array<string, list<array{from: list<string>, as: string}>>, recordedResults: array<string, StageResult>, totalsCountRecordedRows: bool}}
     */
    private function priorProgress(array $data, Workflow $workflow, array $context): array
    {
        $recorded = is_numeric($data['stagesCompleted'] ?? null) ? max(0, (int) $data['stagesCompleted']) : 0;
        $rows = is_array($data['stageResults'] ?? null) ? array_values($data['stageResults']) : [];

        $succeeded = [];
        // C13: every settled recorded row — successes and C2 skips — keyed by
        // stage name, not just the positionally-skipped prefix. The skip stays
        // positional (skipping an unrecorded stage is not recoverable); this
        // map exists so the hash-gated cache can find a later stage's recorded
        // answer (a skip row can never serve one: cachedStageResult demands
        // a success).
        $recordedByName = [];
        foreach ($rows as $row) {
            $stage = is_array($row) ? $this->deserializeStageResult($row) : null;
            // C2: a recorded skip is a settled fact of the prefix, not a
            // break — the resume must neither re-dispatch nor re-decide the
            // stage; failures and cancellations still end the walk.
            if ($stage === null || (!$stage->isSuccess() && $stage->status !== WorkflowStatus::Skipped)) {
                break;
            }
            $succeeded[] = $stage;
            $recordedByName[$stage->stageName] = $stage;
        }

        $skip = $rows === [] ? $recorded : min($recorded, count($succeeded));
        $skip = min($skip, count($workflow->stages));
        $prior = array_slice($succeeded, 0, $skip);

        // Stages the file counts but does not record: stand-ins built from the
        // definition and the output the context kept, so the resumed result's
        // stage list still has one entry per stage the run has done.
        $stages = array_values($workflow->stages);
        for ($i = count($prior); $i < $skip; $i++) {
            $name = (string) ($stages[$i]['name'] ?? "stage-{$i}");
            $output = $context[$name . '.output'] ?? null;
            $prior[] = new StageResult(
                stageName: $name,
                status: WorkflowStatus::Completed,
                output: is_string($output) ? $output : null,
            );
        }

        $totalTokens = 0;
        $totalCost = 0.0;
        foreach ($prior as $stage) {
            $totalTokens += $this->sumTokens($stage);
            $totalCost += $this->sumCost($stage);
        }

        return [$skip, [
            'stageResults' => $prior,
            // The file's totals when it has them: they include what a failed
            // attempt spent, which is real spend even though its stage result is
            // not carried forward.
            'totalTokens' => is_numeric($data['totalTokens'] ?? null) ? (int) $data['totalTokens'] : $totalTokens,
            'totalCost' => is_numeric($data['totalCost'] ?? null) ? (float) $data['totalCost'] : $totalCost,
            'startedAt' => self::parseTime($data['startedAt'] ?? null) ?? new \DateTimeImmutable(),
            // C13 substrate pass-through: whatever hashes this file carries.
            // An old record has none, and an empty map is what the resumed
            // run seeds with — absence downstream is a cache miss, by law.
            'stageInputHashes' => is_array($data['stageInputHashes'] ?? null) ? $data['stageInputHashes'] : [],
            // C8 substrate, same law: the materialised wave lists ride the
            // pause file verbatim. A resume replays what this map records and
            // NEVER re-globs; a pre-C8 record carries none, which is exactly
            // the state where a fresh (unstarted) dynamic stage may expand.
            'dynamicWaves' => is_array($data['dynamicWaves'] ?? null) ? $data['dynamicWaves'] : [],
            // C9L substrate, same law: the recorded join declarations verbatim.
            // A pre-C9L record carries none — absence makes the resume-side
            // guard proceed (a missing ledger is "no claim made", not a broken
            // one; the join hazard predates the record, refusing old pauses
            // would buy zero safety for zero cost paid).
            'inputJoins' => is_array($data['inputJoins'] ?? null) ? $data['inputJoins'] : [],
            // P0-3: the dispatch count so far; a pre-P0-3 or hand-mangled
            // record restarts the count at zero (it can only be generous).
            'agentsDispatched' => is_int($data['agentsDispatched'] ?? null) && $data['agentsDispatched'] > 0
                ? $data['agentsDispatched']
                : 0,
            'recordedResults' => $recordedByName,
            // Whether the seed totals are the file's cumulative spend (which
            // was written in the same snapshot as the rows above, so it ALREADY
            // counts every recorded row) or a sum of the skipped prefix (which
            // counts only that prefix). The cache carry reads this to decide
            // whether a carried row's spend is already paid for. A record
            // carrying only one numeric total falls to the conservative side:
            // the carry adds, so a report may over-count but never deflate.
            'totalsCountRecordedRows' => is_numeric($data['totalTokens'] ?? null)
                && is_numeric($data['totalCost'] ?? null),
            // #26: an in-flight accumulate loop's settled rounds. An old record
            // has none, and null is what starts that loop from round 1.
            'loopRound' => is_array($data['loopRound'] ?? null) ? $data['loopRound'] : null,
            // Item-level map credit. An old record has none, and null is what
            // re-runs every item, exactly as before this feature existed.
            'mapProgress' => is_array($data['mapProgress'] ?? null) ? $data['mapProgress'] : null,
            // Likewise: without it a `uses:` stage in flight starts over.
            'included' => is_array($data['included'] ?? null) ? $data['included'] : null,
        ]];
    }

    /**
     * List all available workflows from the registry.
     *
     * @return array<string> List of workflow names.
     */
    public function listWorkflows(): array
    {
        return $this->registry->list();
    }

    /**
     * Return the current status of a workflow run.
     *
     * Accepts either identifier, for the reason {@see pause()} does. Answered
     * from, in order:
     *
     *  1. a LIVE run on this engine — {@see WorkflowStatus::Running}, or
     *     {@see WorkflowStatus::Paused} once a pause has been requested. First,
     *     because a live run is the newest truth: a resumed run's pause file
     *     still reads `paused` while the resume is executing.
     *  2. the pause file — its recorded status, with one reconciliation: an
     *     O1 crash record (stamped by its writer's process, without the
     *     cooperative marker) is judged at query time. A dead writer answers
     *     {@see WorkflowStatus::Orphaned} — resumable progress, honestly
     *     labeled, not a pause that was ever chosen; a writer still live
     *     elsewhere answers {@see WorkflowStatus::Running}. Cooperative and
     *     legacy (unsigned) records read exactly as they always have.
     *  3. a finished run this engine remembers — its final status, so a run
     *     that completed, failed, or finished a resume is no longer reported
     *     as whatever it last was on disk.
     *  4. the progress journal of a run that left no record: how it ended.
     *
     * AUDIT WF-2: this used to read only the pause file, so a live run, and a
     * finished one never paused, were "not found", while a resumed run that
     * had finished still read `paused` from the file resume() left behind.
     *
     * @param string $workflowId The run ID or the workflow name.
     * @return WorkflowStatus
     * @throws WorkflowNotRunningException When this engine has no live or remembered run and no pause file exists,
     *                                     or when a pause file exists but is corrupt (missing, non-string, or
     *                                     unrecognized status value).
     */
    public function status(string $workflowId): WorkflowStatus
    {
        $token = $this->liveRunFor($workflowId);
        if ($token !== null) {
            return $this->liveRuns[$token]['pauseRequested'] ? WorkflowStatus::Paused : WorkflowStatus::Running;
        }

        $pauseFile = $this->pauseFileFor($workflowId);

        if ($pauseFile === null) {
            $key = $this->runKeyFor($workflowId);
            if ($key !== null) {
                return $this->resultsByName[$key]->status;
            }
            $ended = ResumableRuns::in($this->runRecordDirectory(), $this->environmentRoot)->endOf($workflowId);
            if ($ended !== null) {
                return $ended;
            }
            $this->refusePruned($workflowId);

            throw new WorkflowNotRunningException(
                "No pause file found for workflow '{$workflowId}', and no run of it on this engine"
            );
        }

        $data = json_decode((string) file_get_contents($pauseFile), true);
        $data = is_array($data) ? $data : [];
        $statusValue = $data['status'] ?? null;

        if ($statusValue === null) {
            throw new WorkflowNotRunningException(
                "The pause record for workflow '{$workflowId}' is corrupt: missing 'status' field"
            );
        }

        // m10: the enum is string-backed and WorkflowStatus::from() narrows its
        // parameter to string, so a status written as any other JSON type (an
        // array, a bool, a number) raises a TypeError inside from(). A TypeError
        // is NOT a ValueError, so it would sail straight past the catch below
        // and crash the caller instead of being handled. Refuse it with the
        // same loud WorkflowNotRunningException contract every other corrupt
        // shape on this path already carries — a narrow type check, so genuine
        // engine Errors keep propagating untouched.
        if (!is_string($statusValue)) {
            throw new WorkflowNotRunningException(
                "The pause record for workflow '{$workflowId}' is corrupt: its 'status' is not text"
                . ' (expected one of the status names)'
            );
        }

        try {
            $recorded = WorkflowStatus::from($statusValue);
        } catch (\ValueError) {
            throw new WorkflowNotRunningException(
                "The pause record for workflow '{$workflowId}' is corrupt: invalid status value '{$statusValue}'"
            );
        }

        if (self::recordNeedsLivenessJudgement($data)) {
            return self::crashRecordIsOrphaned($data, $pauseFile)
                ? WorkflowStatus::Orphaned
                : WorkflowStatus::Running;
        }

        return $recorded;
    }

    /**
     * Where the run $identifier names (a run ID or a workflow name) stands,
     * from its progress journal: the stage in flight, its agents and the
     * whole run's spend, settled stages or not. {@see status()} says only
     * whether it runs. Null when the run left no journal (one from before
     * runs had them).
     */
    public function runProgress(string $identifier): ?WorkflowProgress
    {
        $token = $this->liveRunFor($identifier);
        if ($token !== null) {
            $runId = $this->liveRuns[$token]['workflowId'];
        } else {
            $file = $this->pauseFileFor($identifier);
            $key = $this->runKeyFor($identifier);
            $recorded = $file === null ? null : (self::readOwnJson($file)['workflowId'] ?? null);
            $runId = is_string($recorded) ? $recorded : ($key === null ? $identifier : $this->resultsByName[$key]->workflowId);
        }
        if (!WorkflowRunId::isRun($runId)) {
            return null;
        }
        $progress = WorkflowProgressTail::fromOldest(WorkflowProgressJournal::pathFor($this->runRecordDirectory(), $runId))->drain();
        if ($progress->isEmpty()) {
            return null;
        }

        // A killed run's journal still has agents that never ended.
        return $this->status($identifier) === WorkflowStatus::Running ? $progress : $progress->withoutRunning();
    }

    /**
     * Build the filesystem path to a workflow's pause file.
     *
     * Anchored to the REGISTRY's own user-tier directory rather than to
     * {@see HomeDirectory::path()}. The two agree for the default registry — it
     * expands `~/.candy-code/workflows/` through the same resolver — but they
     * stop agreeing the moment a caller points a registry somewhere else, and
     * this directory is not a cache: {@see resume()} reads `workflowPath` and
     * `context` back out of it and hands them to `load()`. A registry pointed at
     * a trusted directory that still paused into `~` under the stand-in home
     * (which is `sys_get_temp_dir()`, i.e. world-writable) would be resumable
     * from a file any local user could have written — the exact hazard
     * {@see \SugarCraft\Code\Cli\Bootstrap::workflowEngine()}'s docblock claims
     * this subsystem is held to. Deriving it from the registry is what makes
     * that claim structural instead of incidental.
     */
    private function getPauseFilePath(string $workflowId): string
    {
        if (str_contains($workflowId, '..') || str_contains($workflowId, '/')) {
            throw new \InvalidArgumentException('workflowId must not contain path separators or ..');
        }

        return $this->registry->workflowsPath() . '/' . self::PAUSE_DIR . '/' . $workflowId . '.json';
    }

    /**
     * Remember a run so {@see pause()} can find it under EITHER identifier.
     *
     * One method rather than three assignments at each of the two call sites,
     * because the two sites disagreeing about the keying is precisely the defect
     * this closes: {@see run()} keyed by NAME and the SIGINT handler keyed by the
     * composite run ID, so which spelling `/workflow pause` accepted depended on
     * how the run had ended.
     *
     * @param string      $key      the identifier this result is stored under —
     *                              the name for a fresh run, the pause file's own
     *                              name for a resumed one
     * @param string|null $loadPath the registry name {@see WorkflowRegistry::load()}
     *                              resolves, when there is one (a `runFromPhp()`
     *                              workflow has none)
     */
    private function rememberResult(string $key, WorkflowResult $result, ?string $loadPath): void
    {
        $this->resultsByName[$key] = $result;
        $this->runKeysById[$result->workflowId] = $key;

        if ($loadPath !== null) {
            $this->loadPathsByKey[$key] = $loadPath;
            $this->latestKeyByPath[$loadPath] = $key;
        }
    }

    /**
     * The {@see $resultsByName} key an identifier names, or null for one this
     * engine has no run for: a run ID means that run and no later one of its
     * workflow, a workflow's name the last of its runs to end here.
     */
    private function runKeyFor(string $identifier): ?string
    {
        $key = $this->runKeysById[$identifier] ?? null;
        if ($key !== null && ($this->resultsByName[$key] ?? null)?->workflowId === $identifier) {
            return $key;
        }
        $key = $this->latestKeyByPath[$identifier] ?? $identifier;

        return isset($this->resultsByName[$key]) ? $key : null;
    }

    /**
     * The pause file an identifier names, or null when there is none.
     *
     * What the records themselves say decides ({@see WorkflowRunRecords}),
     * because the identifier a user types comes from a transcript that may
     * belong to a previous process. {@see $runKeysById} only answers for a
     * record of a run of this process that says nothing, a damaged one.
     *
     * {@see getPauseFilePath()} refuses `/` and `..` in an identifier.
     */
    private function pauseFileFor(string $identifier): ?string
    {
        $file = WorkflowRunRecords::find(\dirname($this->getPauseFilePath($identifier)), $identifier);
        if ($file !== null && $this->isOutdatedFor($file, $identifier)) {
            return null;
        }
        $key = $this->runKeysById[$identifier] ?? null;
        if ($file !== null || $key === null) {
            return $file;
        }
        $byKey = $this->getPauseFilePath($key);

        return is_file($byKey) && !self::isRecordOfAnotherRun($byKey, $identifier) ? $byKey : null;
    }

    /**
     * Whether $file, the newest record of the workflow named $identifier, is
     * of a run that ended before the workflow was run again: the later run
     * completed and left no record, so this one is no answer for the name.
     */
    private function isOutdatedFor(string $file, string $identifier): bool
    {
        $facts = WorkflowRecordFacts::of($file) ?? [];
        $status = is_string($facts['status'] ?? null) ? WorkflowStatus::tryFrom($facts['status']) : null;
        if (($facts['workflowId'] ?? $identifier) === $identifier || $status?->isTerminal() !== true) {
            return false;
        }
        $key = $this->latestKeyByPath[$identifier] ?? null;
        $last = $key === null ? null : $this->resultsByName[$key] ?? null;

        return ($last !== null && $last->workflowId !== $facts['workflowId'] && $last->startedAt->getTimestamp() >= (int) strtotime((string) ($facts['startedAt'] ?? '')))
            || ResumableRuns::in(\dirname($file), $this->environmentRoot)->isOutdated($file);
    }

    /**
     * Serialize a StageResult to a plain array for JSON storage in pause files.
     *
     * @return array<string, mixed>
     */
    private function serializeStageResult(StageResult $sr): array
    {
        return [
            'stageName' => $sr->stageName,
            'status' => $sr->status->value,
            'output' => $sr->output,
            'error' => $sr->error,
            'agents' => array_map(
                fn(AgentResult $ar) => [
                    'agentId' => $ar->agentId,
                    'status' => $ar->status->value,
                    'output' => $ar->output,
                    'error' => $ar->error?->getMessage(),
                    'tokensUsed' => $ar->tokensUsed,
                    'costUsd' => $ar->costUsd,
                    'startedAt' => $ar->startedAt?->format(\DateTimeInterface::ATOM),
                    'completedAt' => $ar->completedAt?->format(\DateTimeInterface::ATOM),
                    'attempts' => $ar->attempts,
                ],
                $sr->agents,
            ),
            'startedAt' => $sr->startedAt->format(\DateTimeInterface::ATOM),
            'completedAt' => $sr->completedAt?->format(\DateTimeInterface::ATOM),
        ] + ($sr->tolerated ? ['tolerated' => true] : []) + ($sr->optionalFailed > 0 ? ['optionalFailed' => $sr->optionalFailed] : []);
    }

    /**
     * {@see serializeStageResult()}'s inverse, for seeding a resumed run. Null
     * for a row too damaged to stand for a stage (no name, unknown status).
     *
     * @param array<string, mixed> $row
     */
    private function deserializeStageResult(array $row): ?StageResult
    {
        $status = is_string($row['status'] ?? null) ? WorkflowStatus::tryFrom($row['status']) : null;
        if ($status === null || !is_string($row['stageName'] ?? null)) {
            return null;
        }

        $agents = [];
        foreach (is_array($row['agents'] ?? null) ? $row['agents'] : [] as $agent) {
            $agentStatus = is_array($agent) && is_string($agent['status'] ?? null)
                ? AgentStatus::tryFrom($agent['status'])
                : null;
            if ($agentStatus === null) {
                continue;
            }
            $agents[] = new AgentResult(
                agentId: (string) ($agent['agentId'] ?? ''),
                status: $agentStatus,
                output: is_string($agent['output'] ?? null) ? $agent['output'] : null,
                error: is_string($agent['error'] ?? null) ? new \RuntimeException($agent['error']) : null,
                tokensUsed: is_numeric($agent['tokensUsed'] ?? null) ? (int) $agent['tokensUsed'] : 0,
                costUsd: is_numeric($agent['costUsd'] ?? null) ? (float) $agent['costUsd'] : 0.0,
                startedAt: self::parseTime($agent['startedAt'] ?? null),
                completedAt: self::parseTime($agent['completedAt'] ?? null),
                // A pause file written before retries existed has no count:
                // every agent then ran once.
                attempts: is_int($agent['attempts'] ?? null) && $agent['attempts'] > 0 ? $agent['attempts'] : 1,
            );
        }

        return new StageResult(
            stageName: $row['stageName'],
            status: $status,
            output: is_string($row['output'] ?? null) ? $row['output'] : null,
            error: is_string($row['error'] ?? null) ? $row['error'] : null,
            agents: $agents,
            startedAt: self::parseTime($row['startedAt'] ?? null) ?? new \DateTimeImmutable(),
            completedAt: self::parseTime($row['completedAt'] ?? null),
            tolerated: ($row['tolerated'] ?? false) === true,
            optionalFailed: is_int($row['optionalFailed'] ?? null) ? max(0, $row['optionalFailed']) : 0,
        );
    }

    private static function parseTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The stages a run has DONE — the settled prefix of its results:
     * successes, with C2's recorded skips riding along.
     *
     * The loop fails fast, so settled rows are always a prefix and the first
     * failure ends it; a skip belongs in the prefix because its stage is a
     * settled fact of the run — re-running a stage on resume is recoverable,
     * but re-deciding a skip would let it run under outputs that changed
     * since the file was written.
     *
     * @return list<StageResult>
     */
    private static function completedStages(WorkflowResult $result): array
    {
        $done = [];
        foreach ($result->stageResults as $stage) {
            if ($stage->closing || (!$stage->isSuccess() && $stage->status !== WorkflowStatus::Skipped)) {
                break;
            }
            $done[] = $stage;
        }

        return $done;
    }

    /**
     * Write the pause file for $result under $key — the ONE serializer behind
     * a live pause, a finished-run pause, the stage loop's own stop, and the
     * SIGINT/SIGTERM handler, so the format cannot drift between them.
     *
     * Only the settled prefix — successes and recorded skips ({@see
     * completedStages()}) — is persisted, and `stagesCompleted` is its length,
     * so a resume re-runs a stage that failed instead of skipping it (AUDIT
     * WF-2). The totals are the run's whole spend, a failed attempt's included.
     *
     * $clean is the writer's declaration of HOW this record came to exist:
     * true when a cooperative stop (explicit pause, the stage loop's own
     * pause stop, a cancelled/failed run with pause standing, the signal
     * handler) reached the write on purpose, false for the O1 per-stage
     * refresh, which is written during ordinary progress and is therefore the
     * only shape a SIGKILL can leave behind. Such a record reads `running`
     * (older versions wrote `paused`), names the stage in flight as
     * `currentStage` and counts its spend so far. Every write also signs the
     * record with the writing process's identity (`pid`, plus `pidStartedAt`
     * where procfs can answer), so a later reader can tell three things
     * apart: a hand-written or cooperative record (no stamp or `pausedCleanly`
     * — read exactly as before), a crashed run's still-progress record
     * ({@see WorkflowStatus::Orphaned}), and a run whose writer is STILL live
     * elsewhere ({@see WorkflowStatus::Running} — never resumed from a second
     * process). Purely additive: a reader that ignores the keys sees the old
     * file.
     */
    private function writePauseFile(string $key, WorkflowResult $result, ?string $loadPath, bool $clean, ?WorkflowStatus $recordStatus = null): void
    {
        $completed = self::completedStages($result);
        $slotToken = $this->liveRunFor($key);
        $outermost = $slotToken !== null && $slotToken === array_key_first($this->liveRuns);
        // The stage in flight has spent too, and a resume pays for it. A plan
        // run's result knows its own call only, its record is the whole run's.
        $used = ['dispatched' => 0, 'tokens' => 0, 'cost' => 0.0];
        if ($outermost && ($recordStatus === null || isset($this->planRuns[$key]))) {
            $used = $this->spentSoFar();
        } elseif ($slotToken === null && isset($this->planRuns[$key])) {
            $recordFile = $this->getPauseFilePath($key);
            $used = self::recordedSpend(ItemJournal::fold($recordFile, self::readOwnJson($recordFile) ?? []));
        }

        $data = [
            // The RUN's own ID, not the key this was stored under: it is what the
            // transcript showed the user, and recording it is what lets a later
            // process resolve that spelling back to this file. `workflowPath` is
            // the loadable name, and the two are deliberately different fields —
            // writing the same string into both is what made a pause file taken
            // after a resume unloadable, since resume()'s identifier is an ID.
            'workflowId' => $result->workflowId,
            'workflowPath' => $loadPath ?? $key,
            // P1-8: a Workflow-tool run's record outlives its terminal and
            // says how it ended; a deliberate stop records a pause, and
            // ordinary progress that the run goes on.
            'status' => ($recordStatus ?? ($clean ? WorkflowStatus::Paused : WorkflowStatus::Running))->value,
            'stagesCompleted' => count($completed),
            'context' => $result->context,
            'stageResults' => array_map(
                fn(StageResult $sr) => $this->serializeStageResult($sr),
                $completed,
            ),
            'totalTokens' => max($result->totalTokens, $used['tokens']),
            'totalCost' => max($result->totalCost, $used['cost']),
            'startedAt' => $result->startedAt->format(\DateTimeInterface::ATOM),
            // When the record was written: a pause's own time.
            'pausedAt' => (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ];

        // Process identity + cooperative-stop marker (P2 orphan
        // reconciliation). The stamp is what lets status()/resume() tell a
        // crashed run's progress record from a paused one and from a record
        // whose writer is still working in another process; the heartbeat
        // age of this very file is the secondary bound. Absent on legacy
        // records, which keep their pre-P2 reading exactly.
        $writerPid = (int) \getmypid();
        $data['pid'] = $writerPid;
        $pidStartedAt = $writerPid > 0 ? BackgroundSupervisor::procStartTime($writerPid) : null;
        if ($pidStartedAt !== null) {
            $data['pidStartedAt'] = $pidStartedAt;
        }
        if ($clean) {
            $data['pausedCleanly'] = true;
        }
        // P1-8: the marker resume() branches on — a plan run is re-read from
        // its stored plan, never from the registry.
        if (isset($this->planRuns[$key])) {
            $data['planRun'] = true;
            $data = array_replace($data, $this->planRuns[$key], isset($this->savedPlans[$key]) ? ['savedAs' => $this->savedPlans[$key]] : []);
        }

        $currentStage = $slotToken === null || $clean ? null : ($this->liveRuns[$slotToken]['currentStage'] ?? null);
        if ($currentStage !== null) {
            $data['currentStage'] = $currentStage;
        }
        if (isset($this->startedBy[$key])) {
            $data['session'] = $this->startedBy[$key];
        }

        // C13 substrate, purely additive: the identity hashes of every stage
        // this live run has settled. Read from the slot, so every writer —
        // the O1 refresh, an explicit pause, the signal handler — persists
        // the same map. A run that is not live here (pause-after-finish) or
        // a pre-C13 resume seed simply omits the key: absence is a cache
        // miss, never a mis-read.
        $hashes = $slotToken === null ? [] : ($this->liveRuns[$slotToken]['inputHashes'] ?? []);
        if ($hashes !== []) {
            $data['stageInputHashes'] = $hashes;
        }
        // C8 substrate, same law: the materialised wave lists. A resume
        // replays what this map records; a run with no dynamic stage omits
        // the key entirely.
        $waves = $slotToken === null ? [] : ($this->liveRuns[$slotToken]['dynamicWaves'] ?? []);
        if ($waves !== []) {
            $data['dynamicWaves'] = $waves;
        }
        // C9L substrate, same law: the join DECLARATIONS (never payloads) of
        // every settled stage that joins. A resume whose edited YAML no longer
        // matches this ledger refuses (refuseEditedInputJoins); a run with no
        // joined stage omits the key entirely.
        $joins = $slotToken === null ? [] : ($this->liveRuns[$slotToken]['inputJoins'] ?? []);
        if ($joins !== []) {
            $data['inputJoins'] = $joins;
        }
        // The stages' whole-declaration hashes, the resume prefix rule's evidence
        // ({@see planPrefix()}). A saved workflow's record says that it has
        // them also while no stage is finished: older ones have none.
        $planHashes = $slotToken === null ? [] : ($this->liveRuns[$slotToken]['planHashes'] ?? []);
        if ($planHashes !== [] || ($slotToken !== null && !isset($this->planRuns[$key]))) {
            $data['planStageHashes'] = $planHashes;
        }
        // #26: an accumulate loop's settled rounds, while the loop is in flight.
        // Absent once the loop settles, so a finished stage never carries one.
        $loopRound = $slotToken === null ? null : ($this->liveRuns[$slotToken]['loopRound'] ?? null);
        if ($loopRound !== null) {
            $data['loopRound'] = $loopRound;
        }
        // The same for the workflow that a `uses:` stage in flight runs.
        $included = $slotToken === null ? null : $this->includedProgress($slotToken);
        if ($included !== null) {
            $data['included'] = $included;
        }
        // Item-level map credit, while a map stage is in flight. Absent once
        // the stage settles, so a finished stage never carries one.
        $mapProgress = $slotToken === null ? [] : ($this->liveRuns[$slotToken]['mapProgress'] ?? []);
        $journal = $slotToken === null ? null : ($this->liveRuns[$slotToken]['itemJournal'] ?? null);
        $journalBase = null;
        if ($mapProgress !== []) {
            $data['mapProgress'] = $mapProgress;
        }
        if ($journal !== null && ($mapProgress !== [] || ($outermost && $this->includingWriter !== null))) {
            $data['itemJournal'] = $journalBase = ItemJournal::newBase();
        }
        // P0-3: the run-wide dispatch count, so a resume keeps counting
        // against config.maxAgents instead of starting a fresh allowance.
        // Only a LIVE run's count is true, or the one a plan run's record had;
        // a run with none omits the key.
        $agents = $slotToken !== null ? $this->agentsDispatched : $used['dispatched'];
        if ($agents > 0) {
            $data['agentsDispatched'] = $agents;
        }

        // Audit M4: the pre-fix write ignored file_put_contents' return (a
        // failed pause silently lost the run) and wrote the live path
        // directly (a crash mid-write tore the file resume() needs).
        // AtomicJsonFile both throws on any failure and publishes by rename;
        // callers that must survive a lost pause — the signal handler does —
        // already wrap this in their own catch. 0600: the file holds the
        // workflow's accumulated context verbatim.
        $path = $this->getPauseFilePath($key);
        $file = AtomicJsonFile::new($path)->withPermissions(0600);
        self::withoutInterrupt(static function () use ($file, $data, $journal, $journalBase): void {
            try {
                $file->write($data);
            } catch (\JsonException) {
                // One byte that is not UTF-8 (a file name from a glob, a cell of a
                // plan board) must not cost the run its record: most writers of it
                // are best effort, so nobody would hear of it.
                array_walk_recursive($data, static function (mixed &$value): void {
                    $value = is_string($value) ? Utf8Scrub::clean($value) : $value;
                });
                $file->write($data);
            }
            if ($journalBase !== null) {
                $journal?->rebase($journalBase, is_array($data['mapProgress']['items'] ?? null) ? $data['mapProgress']['items'] : [], ItemJournal::claimedItems($data));
            } else {
                $journal?->drop();
            }
        });
    }

    /**
     * Do $write with SIGINT and SIGTERM held back until it is done. Their
     * handler writes the same record: on top of an unfinished write it would
     * wait for a lock that this very process holds, give up, and end the run
     * with neither of the two.
     */
    private static function withoutInterrupt(\Closure $write): void
    {
        $before = [];
        $held = function_exists('pcntl_sigprocmask') && pcntl_sigprocmask(\SIG_BLOCK, [\SIGINT, \SIGTERM], $before);
        try {
            $write();
        } finally {
            if ($held) {
                pcntl_sigprocmask(\SIG_SETMASK, $before);
            }
        }
    }

    /**
     * How far the workflow has got that the `uses:` stage in flight of the live
     * run $token runs, for the record of the outermost run: where it stands
     * (`stage`, `stageIndex`, `uses`), its `with:` as it was written, its run ID, and in `record` what
     * the record of a run of its own would say, with its own `included` when it
     * is itself inside a `uses:` stage. A stage that failed leaves the last word
     * of its included run here, for a resume. The items of a queue map are with
     * its wave ({@see QueueWave}), which the journal continues.
     *
     * @return ?array<string, mixed> null when no such stage has begun
     */
    private function includedProgress(int|string $token): ?array
    {
        foreach ($this->liveRuns as $inner => $run) {
            if (($run['within']['token'] ?? null) !== $token) {
                continue;
            }
            $result = ($run['snapshot'])(WorkflowStatus::Running);
            $stage = array_values($run['stages'])[$run['stage']] ?? null;

            return ['workflowId' => $run['workflowId'], 'record' => array_filter([
                'stageResults' => array_map($this->serializeStageResult(...), self::completedStages($result)),
                'stageInputHashes' => $run['inputHashes'],
                'planStageHashes' => $run['planHashes'],
                'dynamicWaves' => $run['dynamicWaves'],
                'inputJoins' => $run['inputJoins'],
                'loopRound' => $run['loopRound'] ?? null,
                'mapProgress' => isset($stage['from']['queue']) ? null : $run['mapProgress'],
                'included' => $this->includedProgress($inner),
            ]) + ['context' => $result->context] + $run['within']['start']] + array_intersect_key($run['within'], ['stage' => 1, 'stageIndex' => 1, 'uses' => 1, 'with' => 1]);
        }

        return $this->liveRuns[$token]['included'] ?? null;
    }

    /**
     * The record of a run that ended without a pause standing: rewritten as a
     * clean one that says how the run ended, so `/workflow status <runId>`
     * reads the truth and a resume has the finished stages to carry. A saved
     * workflow's that has done all it had to is withdrawn instead
     * ({@see isWhollyDone()}).
     * Best-effort for the same reason the O1 refresh is: a record write that
     * fails must not turn a finished run into a crash.
     */
    private function settleRecord(string $key, WorkflowResult $result, ?string $loadPath): void
    {
        if (!isset($this->planRuns[$key]) && self::isWhollyDone($result)) {
            $this->withdrawPauseRecord($key, $result->workflowId);

            return;
        }

        try {
            $this->writePauseFile($key, $result, $loadPath, true, $result->status);
        } catch (\Throwable) {
            // Ignored: the run's result is still returned whole.
        }
    }

    /** Whether nothing of the run is left: it completed, with no optional failure an edit could have done again. */
    private static function isWhollyDone(WorkflowResult $result): bool
    {
        return $result->isSuccess() && $result->optionalFailed() === 0;
    }

    /**
     * Withdraw the O1 per-stage resilience record of a saved workflow's run
     * that completed. A vanished
     * file is success: an explicit resume() may have consumed it in the
     * meantime, and the run's remembered result then carries the truth. So is
     * one that by now is another run's of the same workflow, as a version
     * whose runs share one record leaves it: that run needs it.
     */
    private function withdrawPauseRecord(string $key, string $runId): void
    {
        $pauseFile = $this->getPauseFilePath($key);
        if (self::isRecordOfAnotherRun($pauseFile, $runId)) {
            return;
        }

        if (is_file($pauseFile)) {
            @unlink($pauseFile);
        }
        @unlink(ItemJournal::pathFor($pauseFile));
    }

    /** Whether the record $file, which may be named for the workflow, was last written by a run other than $runId. */
    private static function isRecordOfAnotherRun(string $file, string $runId): bool
    {
        $owner = WorkflowRecordFacts::of($file)['workflowId'] ?? null;

        return is_string($owner) && $owner !== $runId;
    }

    /**
     * How stale the heartbeat (the pause file's own mtime, refreshed by every
     * O1 write) may be before a crash-class record whose writer we cannot
     * positively identify is judged orphaned rather than live.
     *
     * Two hours, because a live run legitimately writes nothing between stage
     * boundaries (a stage has no budget unless {@see
     * \SugarCraft\Code\Workflows\Workflow::$timeout} sets one). This window
     * governs ONLY the fallback where the writer's process start time could
     * not be compared (no procfs start-time answer); when `pidStartedAt` was
     * recorded and procfs answers, the comparison is exact and the window
     * never applies. A stage configured with a custom timeout longer than
     * this window can therefore only be trusted as live while pid + start
     * time verify; on platforms where they cannot, a very long live stage may
     * be misjudged orphaned — the misjudgement is safe in the resume-
     * allowed direction only because the writer's next stage-boundary refresh
     * simply re-stamps the record.
     */
    public const ORPHAN_HEARTBEAT_STALE_SECONDS = 7200;

    /**
     * Is this crash-class pause record (O1-shaped: pid stamped, no
     * `pausedCleanly` marker) the residue of a dead process, or is its
     * writer still at work?
     *
     * Liveness is checked AT QUERY TIME, on demand — never polled (E646).
     * The semantics mirror the private {@see \SugarCraft\Code\Agents\TaskList}
     * claim-release probe by reusing its two PUBLIC helpers rather than
     * copying them: a zombie is dead, and a recorded start time that procfs
     * can still read decides pid-reuse EXACTLY (a recycled pid starts later,
     * so it can never masquerade as the original writer). Only when no
     * start-time evidence exists anywhere does the heartbeat window decide,
     * erring toward "alive" while fresh — a record judged a little longer,
     * never one stolen from a writer still working.
     *
     * @param array<string,mixed> $data   Decoded pause record.
     * @param string              $pauseFile Path to the record (its mtime is the heartbeat).
     */
    private static function crashRecordIsOrphaned(array $data, string $pauseFile): bool
    {
        $pid = isset($data['pid']) && is_int($data['pid']) ? $data['pid'] : 0;
        $recordedStart = isset($data['pidStartedAt']) && is_int($data['pidStartedAt']) ? $data['pidStartedAt'] : null;

        $stat = $pid > 0 ? ProcessTree::stat($pid) : null;
        $observedStart = $pid > 0 ? BackgroundSupervisor::procStartTime($pid) : null;

        if ($stat !== null && ($stat['state'] === 'Z' || $stat['state'] === 'X')) {
            return true; // zombie / reaped-exit: will do no more work
        }

        if ($recordedStart !== null && $observedStart !== null) {
            return $observedStart !== $recordedStart; // exact, pid-reuse-proof
        }

        if ($pid <= 0) {
            return true; // unsigned crash record: no writer to be alive
        }

        $alive = \function_exists('posix_kill')
            ? (@\posix_kill($pid, 0) || \posix_get_last_error() === 1) // EPERM: alive, another uid
            : $stat !== null;

        if (!$alive) {
            return true;
        }

        // The stat cache must not hand back a pre-refresh mtime: in a
        // long-lived reader the cached value would over-age a live writer's
        // heartbeat exactly when no start-time proof is available.
        \clearstatcache(true, $pauseFile);
        $heartbeat = time() - (int) @filemtime($pauseFile);

        return $heartbeat > self::ORPHAN_HEARTBEAT_STALE_SECONDS;
    }

    /**
     * Does this decoded record claim a cooperative pause, or is it the raw
     * O1 progress shape a crash can leave? Cooperative and legacy (unsigned)
     * records keep their pre-P2 reading exactly; only stamped crash records,
     * `running` or (from older versions) `paused` without the marker, consult
     * {@see crashRecordIsOrphaned()} — and never inside a run this same
     * process has live ({@see liveRunFor()} answered first upstream).
     *
     * @param array<string,mixed> $data
     */
    private static function recordNeedsLivenessJudgement(array $data): bool
    {
        return ($data['status'] ?? null) === WorkflowStatus::Running->value
            || (($data['status'] ?? null) === WorkflowStatus::Paused->value
                && isset($data['pid'])
                && ($data['pausedCleanly'] ?? null) !== true);
    }

    /**
     * The {@see $liveRuns} key of the live run an identifier names — its pause
     * key or its run ID, or else its workflow's name, which is not the key of a
     * run that found the name taken — innermost first, or null when none is
     * live.
     */
    private function liveRunFor(string $identifier): ?int
    {
        $named = null;
        foreach (array_reverse($this->liveRuns, true) as $token => $frame) {
            if ($frame['key'] === $identifier || $frame['workflowId'] === $identifier) {
                return $token;
            }
            if ($named === null && $frame['loadPath'] === $identifier) {
                $named = $token;
            }
        }

        return $named;
    }

    /**
     * Execute a Workflow value object with the given context.
     *
     * Stages are executed sequentially in definition order. For each stage:
     *   1. Interpolate the prompt using context and prior stage outputs.
     *   2. Call AgentWorkerPool to run the agent task.
     *   3. Collect the result into stageResults[].
     *   4. On failure: mark workflow Failed and stop processing further stages.
     *
     * Parallel stages (P4.S11) and pipeline stages (P4.S12) are implemented.
     *
     * R28: for the duration of the loop below, SIGINT/SIGTERM handlers are
     * installed (when pcntl is available) so a real interrupt captures
     * whatever stages have actually finished via pause() before the
     * process exits — see installInterruptHandlers() and the class
     * docblock for the PARALLEL-sub-stage limitation that remains.
     *
     * @param Workflow         $workflow           The workflow definition to execute.
     * @param array            $context            Key-value pairs for {{variable}} interpolation.
     * @param int              $currentStageIndex  Index of the first stage to execute (0 = start fresh).
     * @param string|null      $workflowIdOverride Use this workflowId instead of generating a new one (for resume).
     * @param string|null      $pauseId            Identifier to pause() under if a real interrupt lands mid-run
     *                                              (the workflow name/path for run(), the pause file's own name
     *                                              for resume()). Defaults to the resolved workflowId.
     * @param string|null      $loadPath           The registry name this workflow can be re-loaded from, recorded
     *                                              in the pause file so resume() has something load() resolves.
     *                                              Null for a runFromPhp() workflow, which has no registry name.
     * @param array{stageResults?: list<StageResult>, totalTokens?: int, totalCost?: float, startedAt?: \DateTimeImmutable} $prior
     *                                              A resumed run's progress before this call (see
     *                                              priorProgress()), so the result is absolute. Empty for a fresh run.
     * @param bool             $pauseRequested     Out: whether a pause() was requested while this run was live —
     *                                              in which case the run rewrote or withdrew its own pause file.
     * @param bool             $interruptible      Whether the R28 SIGINT/SIGTERM handlers are installed for the
     *                                              loop. False only for {@see runWorkflow()}, whose run cannot be
     *                                              resumed and may be inside a forked turn child.
     * @return WorkflowResult
     */
    private function runFromWorkflow(
        Workflow $workflow,
        array $context,
        int $currentStageIndex,
        ?string $workflowIdOverride,
        ?string $pauseId = null,
        ?string $loadPath = null,
        array $prior = [],
        bool &$pauseRequested = false,
        bool $interruptible = true,
    ): WorkflowResult {
        // The concurrency gate sits HERE rather than inside
        // installInterruptHandlers(), even though the signal-handler stack is
        // the sharpest symptom: that method returns early on a build without
        // pcntl, and $resultsByName/$runKeysById are corrupted by interleaved
        // runs whether or not signals are available. This is also the single
        // funnel every entry point goes through — run(), runFromPhp() and
        // resume() all land here — so there is one place to keep correct.
        $this->enterRun();

        try {
            $result = $this->runGuardedFromWorkflow(
                $workflow,
                $context,
                $currentStageIndex,
                $workflowIdOverride,
                $pauseId,
                $loadPath,
                $prior,
                $pauseRequested,
                $interruptible,
            );
            // C6: the single run terminal for every entry point. Announced
            // here — not in a finally — so a throwing run announces nothing
            // (a crash is not a completion), while every RETURNED result,
            // including a pre-flight refusal, passes the natural-terminal
            // check inside the announce method. Nested `uses:` include runs
            // re-enter this funnel and announce their own completion.
            $this->announceWorkflowCompleted($result);

            return $result;
        } finally {
            // In a finally so a throwing run cannot strand its slot and wedge
            // the engine against every later run.
            array_pop($this->liveRunOwners);
            array_pop($this->runGates);
            if ($this->nextBackend !== null && !$this->isRunning()) {
                $this->bindEngineBackend($this->nextBackend);
            }
        }
    }

    /**
     * Refuse a run that would INTERLEAVE with one already live on this engine.
     *
     * See {@see $liveRunOwners} for the state and {@see $previousSignalHandlers}
     * for what interleaving breaks. Nested runs — same fiber, or both on the
     * main call stack — are allowed through untouched.
     *
     * @throws \RuntimeException When a run owned by a different fiber is live.
     */
    private function enterRun(): void
    {
        $current = \Fiber::getCurrent();

        foreach ($this->liveRunOwners as $owner) {
            if ($owner !== $current) {
                throw new \RuntimeException(
                    'A workflow is already running on this engine. '
                    . 'Wait for it to finish before starting another — this engine keeps one '
                    . 'result slot per workflow name and one signal-handler frame per run, so '
                    . 'two runs at once would overwrite each other\'s bookkeeping. '
                    . '(Esc Esc stops a run, but its agents take a moment to wind down.)'
                );
            }
        }

        // A run inside another one is part of it.
        $this->runGates[] = $this->runGate();
        $this->liveRunOwners[] = $current;
    }

    /**
     * {@see runFromWorkflow()}'s body, entered only once the concurrency gate
     * above has admitted this run.
     *
     * @param array<string, mixed> $context
     * @param array{stageResults?: list<StageResult>, totalTokens?: int, totalCost?: float, startedAt?: \DateTimeImmutable} $prior
     */
    private function runGuardedFromWorkflow(
        Workflow $workflow,
        array $context,
        int $currentStageIndex,
        ?string $workflowIdOverride,
        ?string $pauseId,
        ?string $loadPath,
        array $prior,
        bool &$pauseRequested,
        bool $interruptible = true,
    ): WorkflowResult {
        // A resumed run starts from the paused run's progress, so everything
        // it reports — stage list, totals, start time — covers the whole run
        // and a later pause of it records the right stage count (AUDIT WF-2).
        $startedAt = $prior['startedAt'] ?? new \DateTimeImmutable();
        $stageResults = $prior['stageResults'] ?? [];
        $totalTokens = $prior['totalTokens'] ?? 0;
        $totalCost = $prior['totalCost'] ?? 0.0;

        // Clone context so we don't mutate the caller's array
        $context = [...$context];
        $closing = $this->closing;
        $this->closing = null;
        $within = $this->includeAt;
        $this->includeAt = null;

        $resolvedWorkflowId = $workflowIdOverride ?? $this->generateWorkflowId($workflow);
        $interruptId = $pauseId ?? $resolvedWorkflowId;
        // The run's own, so that two runs of one saved workflow do not write over
        // the files that each other's agents were told to read.
        $captureId = $closing['captureId'] ?? (WorkflowRunId::isRun($resolvedWorkflowId) ? $resolvedWorkflowId : $interruptId);

        // P0-3: the OUTERMOST run owns the agent backstop; an included run
        // (usesChain non-empty) keeps counting against its parent's ceiling.
        // A resume continues the count its pause record carries.
        if ($this->usesChain === [] && $closing === null) {
            $this->outermostRunId = $resolvedWorkflowId;
            $this->runTokens = [
                'id' => $resolvedWorkflowId,
                'name' => $workflow->name,
                'status' => WorkflowStatus::Running->value,
                'error' => '',
                'dir' => \dirname(self::stageCapturePath(\dirname($this->getPauseFilePath($captureId)), $captureId, 0, 'stage')),
            ];
            $this->lostCaptures = [];
            // A plan's totals are of this call alone; its ceilings are not.
            $before = $prior['spentBefore'] ?? null;
            $this->agentsDispatched = $before['dispatched'] ?? $prior['agentsDispatched'] ?? 0;
            $this->agentCeiling = $workflow->maxAgents;
            $this->includedWaves = QueueWave::included($prior['dynamicWaves'] ?? []);
            // P1-6: presets are re-read per run, so an edited preset file
            // (or a re-wired roster) is what the next run uses.
            $this->stagePresets = [];
            // P1-7: the spend continues a resumed run's recorded totals; the
            // ceilings are this run's config (a resume re-reads the YAML, so
            // an edited maxTokens/maxCost is what it runs under) and the
            // external budget, whichever is tighter.
            $this->spentTokens = $before['tokens'] ?? $totalTokens;
            $this->spentCost = $before['cost'] ?? $totalCost;
            $budget = $this->externalTokenBudget;
            if ($budget !== null && $before !== null) {
                // The budget is this call's.
                $budget = min($budget, PHP_INT_MAX - $before['tokens']) + $before['tokens'];
            }
            $this->tokenCeiling = self::tighterCeiling($workflow->maxTokens, $budget);
            $this->costCeiling = $workflow->maxCost;
            // What is kept for the closing stages comes out of what is left to spend.
            $this->budget = ['tokens' => $this->tokenCeiling, 'cost' => $this->costCeiling];
            if ($this->tokenCeiling !== null) {
                $this->tokenCeiling -= ClosingStages::tokensKept($workflow, max(0, $this->tokenCeiling - $this->spentTokens));
            }
            if ($this->costCeiling !== null) {
                $this->costCeiling -= ClosingStages::costKept($workflow, max(0.0, $this->costCeiling - $this->spentCost));
            }
            $this->budgetStop = null;
            // P2-2: a fresh announcement list per outermost run.
            $this->announcements = [];
            $this->announcedOnce = [];
            $this->modelAliases = null;
            $this->announceRunId = $resolvedWorkflowId;
            $this->announceStage = null;
            if (is_string($prior['editedFile'] ?? null)) {
                $this->announce("The file of the workflow \"{$prior['editedFile']}\" was edited since this run last started; the run goes on with it as it is now.", 'edited', null);
            }
            if ($loadPath !== null && !isset($this->planRuns[$interruptId])) {
                // A plan run was announced when it was claimed.
                $this->runStartedSink?->__invoke($resolvedWorkflowId, $workflow, $this->startedBy[$interruptId] ?? null);
                $this->pruneRuns($resolvedWorkflowId);
            }
        }

        $outerTokens = $this->runTokens;

        // P1-6: resolve and merge every `preset:` before anything else looks
        // at the declarations — the permission pre-flight below must judge
        // the tools a preset contributes, and an unknown preset refuses here
        // with nothing dispatched (the shape a declaration refusal has).
        $merged = $this->applyPresets($workflow);
        if (is_array($merged)) {
            return new WorkflowResult(
                workflowId: $resolvedWorkflowId,
                status: WorkflowStatus::Failed,
                stageResults: [...$stageResults, new StageResult(
                    stageName: $merged[0],
                    status: WorkflowStatus::Failed,
                    error: $merged[1],
                    startedAt: new \DateTimeImmutable(),
                    completedAt: new \DateTimeImmutable(),
                )],
                context: $context,
                totalTokens: $totalTokens,
                totalCost: $totalCost,
                startedAt: $startedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }
        $workflow = $merged;

        // Whole-workflow pre-flight: a stage 5 that declares a refused tool
        // must not cost four stages of real agent work first. Reported as that
        // stage's failure rather than thrown — see preflightRefusal().
        $refusalResult = $closing !== null ? null : $this->preflightRefusal($workflow, $resolvedWorkflowId, $stageResults, $context, $totalTokens, $totalCost, $startedAt, $currentStageIndex, $this->countingIncluded(array_values($workflow->stages)[$currentStageIndex] ?? null, $prior, $context)['included']['carried'] ?? []);

        if ($refusalResult !== null) {
            return $refusalResult;
        }

        $previousAsyncSignals = !$interruptible ? null : $this->installInterruptHandlers(
            $interruptId,
            $resolvedWorkflowId,
            $loadPath,
            $startedAt,
            $context,
            $stageResults,
            $totalTokens,
            $totalCost,
        );

        // The live state a pause() can see while this loop runs — by reference,
        // exactly as the interrupt handler above captures it, so a snapshot holds
        // the stages that have FINISHED and nothing that is still in flight.
        // (A full closure, not `fn`: an arrow function captures by value.)
        // P2-2: the engine rides along (a static closure keeps class scope)
        // so every snapshot carries the run's announcements so far.
        $engine = $this;
        /** @var ?array<array-key, mixed> $lastContext what the closing stages left, once they ran */
        $lastContext = null;
        $snapshot = static function (WorkflowStatus $status) use (
            $resolvedWorkflowId,
            $startedAt,
            &$context,
            &$stageResults,
            &$totalTokens,
            &$totalCost,
            &$lastContext,
            $engine,
            $workflow,
            $closing,
        ): WorkflowResult {
            // First, because it may have something to announce.
            $answer = $closing !== null ? null : $engine->answerOf($workflow, $stageResults, $lastContext ?? $context, $status);

            return new WorkflowResult(
                workflowId: $resolvedWorkflowId,
                status: $status,
                stageResults: $stageResults,
                context: $context,
                totalTokens: $totalTokens,
                totalCost: $totalCost,
                startedAt: $startedAt,
                completedAt: new \DateTimeImmutable(),
                announcements: $engine->announcements,
                result: $answer,
            );
        };

        $liveToken = ++$this->liveRunSequence;
        $reserve = null;
        // The run ends as $ended: run what is still to come of its `always` stages.
        $close = function (WorkflowStatus $ended, int $from) use ($workflow, $closing, $captureId, $resolvedWorkflowId, &$context, &$stageResults, &$totalTokens, &$totalCost, &$lastContext): void {
            $last = $this->runClosingStages($workflow, $from, $ended, $context, $stageResults, $resolvedWorkflowId, $captureId, $closing);
            $lastContext = $last?->context;
            foreach ($last->stageResults ?? [] as $row) {
                $stageResults[] = $row->asClosing();
            }
            $totalTokens += $last->totalTokens ?? 0;
            $totalCost += $last->totalCost ?? 0.0;
        };

        try {
            $this->liveRuns[$liveToken] = [
                // A pause is for the run that is ending, not for its last stages.
                'key' => $closing === null ? $interruptId : "{$interruptId} closing",
                'workflowId' => $closing === null ? $resolvedWorkflowId : "{$resolvedWorkflowId} closing",
                'loadPath' => $loadPath,
                'stages' => $workflow->stages,
                'stage' => $currentStageIndex,
                'snapshot' => $snapshot,
                'pauseRequested' => false,
                // C13/C8 replay ledgers, seeded from the pause record; an old
                // record has neither and absence downstream is a cache miss.
                'inputHashes' => $prior['stageInputHashes'] ?? [],
                'dynamicWaves' => $prior['dynamicWaves'] ?? [],
                // C9L: seed so a RE-pause of this resumed run preserves the
                // first incarnation's join rows (lineage law, see refuse()).
                'inputJoins' => $prior['inputJoins'] ?? [],
                // P1-8: a plan run's carried whole-declaration hashes.
                'planHashes' => $prior['planStageHashes'] ?? [],
                // Item-level map credit: settled items carry on resume; an old
                // record has none and absence downstream is a full re-run.
                'mapProgress' => $prior['mapProgress'] ?? [],
                // How far the workflow that a `uses:` stage runs had got.
                'included' => $prior['included'] ?? null,
                'within' => $within,
                'itemJournal' => $loadPath === null ? null : new ItemJournal($this->getPauseFilePath($interruptId)),
            ];
            // Best effort: a record that cannot be written must not break the
            // run it protects, and the next refresh or an explicit pause tries
            // again. An included run has none; what it did goes on the record
            // of the outermost one.
            $refresh = function () use ($interruptId, $snapshot, $loadPath, $within): void {
                if ($loadPath === null) {
                    if ($within !== null) {
                        $this->includingWriter?->now();
                    }

                    return;
                }
                try {
                    $this->writePauseFile($interruptId, $snapshot(WorkflowStatus::Running), $loadPath, false);
                } catch (\Throwable) {
                    // The next write tries again.
                }
            };
            // The record's item ledger, spent by the first map or parallel dispatch.
            $mapLedgerSeed = is_array($prior['mapProgress'] ?? null) ? $prior['mapProgress'] : null;

            // M-11 (cc-fix-1111): one run, one signal register; reset at the
            // top so a fresh run (or a resume) starts with no positive
            // reports and its first render pays the full five polls.
            $this->stageWriteSignal = null;

            if ($closing === null) {
                unset($context[self::ABSENT_CONTEXT_KEY]);
            }
            $reading = [...$workflow->stages, ...WorkflowAnswer::reader($workflow)];
            $gathered = PointerSpread::gathered($reading);
            foreach ($stageResults as $row) {
                if ($row->tolerated) {
                    $context = self::withAbsent($context, $workflow, $row->stageName);
                }
                if (isset($gathered[$row->stageName])) {
                    $context = self::withGathered($context, $row->stageName, array_map(static fn (AgentResult $agent): array => ['result' => $agent, 'schema' => true], $row->agents), true);
                }
            }
            $capturesRead = RunTokens::capturesRead($reading);
            $context = $this->withCarriedCaptures($context, $capturesRead, $workflow, $stageResults, $captureId);
            if (RunTokens::reads($reading, 'dir')) {
                PrivateDir::ensure($this->runTokens['dir'], 'the workflow run directory');
            }

            foreach ($workflow->stages as $stageIndex => $stage) {
                // Skip stages that were already completed (resume support)
                if ($stageIndex < $currentStageIndex) {
                    continue;
                }

                $this->liveRuns[$liveToken]['stage'] = (int) $stageIndex;

                // Cancelled (Chat's Esc Esc) before this stage started — on the
                // run's very first tick, or between two stages: nothing more
                // is dispatched. Checked ahead of a pause, because a cancel is
                // the later and stronger of the two requests. A soft cancel
                // stops the run here too, unless the stage is a closing one.
                if ($this->isCancelled() || $this->isStopping()) {
                    return $this->cancelledRun(
                        $snapshot,
                        fn () => $close(WorkflowStatus::Cancelled, $stageIndex),
                        $stageResults,
                        false,
                        $interruptId,
                        $loadPath,
                        $this->liveRuns[$liveToken]['pauseRequested'],
                        $pauseRequested,
                    );
                }

                // A live pause() landed while the previous stage was in flight
                // (Chat's fiber was suspended in the pool): stop before starting
                // this one, and rewrite the file pause() wrote with the stage
                // that has finished since.
                if ($this->liveRuns[$liveToken]['pauseRequested']) {
                    $pauseRequested = true;
                    $paused = $snapshot(WorkflowStatus::Paused);
                    $this->writePauseFile($interruptId, $paused, $loadPath, true);

                    return $paused;
                }

                $stageStartedAt = new \DateTimeImmutable();
                $this->cutShort = false;
                $this->giveBack($reserve);
                $reserve = ClosingStages::isOne($stage) ? $this->takeReserve() : null;
                if (ClosingStages::isOne($stage)) {
                    StopAtRefusal::lift($this->startedWith);
                }
                $this->agentCeilingHit = false;
                $this->runTokens['status'] = $closing['status'] ?? (ClosingStages::onlyFrom($workflow->stages, (int) $stageIndex) ? WorkflowStatus::Completed : WorkflowStatus::Running)->value;
                $this->runTokens['error'] = $closing['error'] ?? ClosingStages::error($stageResults, WorkflowStatus::Running);

                $stageType = $stage['type'] ?? '';
                if (!in_array($stageType, Workflow::STAGE_TYPES, true)) {
                    throw new UnsupportedStageTypeException(
                        "Stage type '{$stageType}' is not supported. Only 'stage', 'parallel', 'pipeline', 'verification', 'map', 'command', and 'review-fix' are implemented."
                    );
                }

                // C2's when-guard, extracted verbatim by C4 to fund the loop's
                // do-head inside the DocFigure window (see skippedWhenRow).
                $skipped = $this->skippedWhenRow($stage, $context, $stageStartedAt);
                if ($skipped !== null) {
                    $stageResults[] = $skipped;
                    // P1-8: a skip is a settled fact a plan resume may carry.
                    if ($within !== null || $loadPath !== null) {
                        $this->liveRuns[$liveToken]['planHashes'][$skipped->stageName] = self::planStageHash($stage);
                    }
                    // C6 adjudication: a skipped stage never reached a
                    // dispatch, so it raises ONLY StageComplete — status
                    // carries the distinction — and no StageStarted. Round
                    // 0 says "no round ever ran".
                    $this->announceStageComplete($resolvedWorkflowId, $skipped->stageName, $skipped->status->value, 0);
                    continue;
                }

                // C13 opt-in: a `cache: true` stage whose record still matches
                // its declaration carries without dispatch — door defaults closed.
                $cached = $this->cachedStageResult($stage, $stageType, $prior);
                if ($cached !== null) {
                    // C6: a cache replay announces NOTHING — no dispatch
                    // happened this run, so neither StageStarted nor a settle
                    // event would be true. The replayed row still rides the
                    // workflow's own totals and its WorkflowComplete totals.
                    $context[$cached->stageName . '.output'] = ($stage['capture'] ?? false) !== false
                        ? $this->captureStageOutput($captureId, $stageIndex, $cached, ($stage['capture'] ?? false))
                        : $cached->output ?? '';
                    $context = $this->addCapturePath($context, $capturesRead, $captureId, $stageIndex, $cached);
                    if (isset($gathered[$cached->stageName])) {
                        $context = self::withGathered($context, $cached->stageName, array_map(static fn (AgentResult $agent): array => ['result' => $agent, 'schema' => true], $cached->agents), true);
                    }
                    $stageResults[] = $cached;
                    if (($prior['totalsCountRecordedRows'] ?? false) !== true) {
                        $totalTokens += $this->sumTokens($cached);
                        $totalCost += $this->sumCost($cached);
                        $this->spentTokens += $this->sumTokens($cached);
                        $this->spentCost += $this->sumCost($cached);
                    }
                    continue;
                }

                // C4: a `loop:` map (parse-normalized, so is_array is the
                // whole door) re-dispatches this stage until the clause holds
                // or max rounds ran. Non-looped stages never enter the do —
                // their body bytes and behavior are the pre-C4 ones.
                $loop = is_array($stage['loop'] ?? null) ? $stage['loop'] : null;
                $round = 1;
                // P1-5: a looped stage's per-round tokens ({{previous}},
                // {{seen}}, {{fresh}}, like {{round}}) shadow same-named
                // context keys only while the loop runs; the author's values
                // come back afterwards. `accumulate:` keeps its deduped set
                // here, and mirrors each settled round onto the live record
                // (`loopRound`) so a resume continues from the next round.
                $loopName = (string) ($stage['name'] ?? 'unknown');
                $accumulate = is_array($loop['accumulate'] ?? null) ? $loop['accumulate'] : null;
                $accumulator = ['items' => [], 'keys' => [], 'index' => [], 'fresh' => [], 'dry' => 0];
                $shadowed = [];
                $this->liveRuns[$liveToken]['currentStage'] = $loopName;
                // Not over the record of a loop this resume continues: its
                // settled rounds are on the live slot only once it runs.
                if ($loadPath !== null && !($stageIndex === $currentStageIndex && isset($prior['loopRound']))) {
                    $refresh();
                }
                /** @var list<AgentResult> $roundAgents every round's agents, for the loop's one result */
                $roundAgents = [];
                if ($loop !== null) {
                    foreach (self::LOOP_TOKENS as $token) {
                        if (array_key_exists($token, $context)) {
                            $shadowed[$token] = $context[$token];
                        }
                    }
                    if ($accumulate !== null) {
                        $context[StageCondition::LOOP_DRY_ROUNDS_CONTEXT_KEY] = 0;
                    }
                }
                // #26: a resumed accumulate loop picks up at the round after its
                // last settled one, with the set it had. The restored context
                // still holds the mid-loop tokens, so they are dropped here and
                // the author's shadowed values come from the record instead.
                $restoredLoop = $loop !== null && $accumulate !== null && $stageIndex === $currentStageIndex
                    ? self::restoredLoopRound($prior['loopRound'] ?? null, $stageIndex, $loopName, self::stageInputHash($stage, $stageType))
                    : null;
                // A restored loop that has no round left to run (its `max:` is spent, or its
                // `until:` already holds: the kill landed after the last round settled but
                // before the stage did) settles on the persisted set. Nothing re-dispatches.
                $restoredSettled = false;
                if ($restoredLoop !== null) {
                    $restoredAccumulator = [
                        'items' => $restoredLoop['accumulator']['items'],
                        'keys' => $restoredLoop['accumulator']['keys'],
                        'index' => array_fill_keys($restoredLoop['accumulator']['keys'], true),
                        'fresh' => $restoredLoop['accumulator']['fresh'],
                        'dry' => $restoredLoop['accumulator']['dry'],
                    ];
                    $restoredContext = $context;
                    foreach (self::LOOP_TOKENS as $token) {
                        unset($restoredContext[$token]);
                    }
                    $restoredContext[StageCondition::LOOP_DRY_ROUNDS_CONTEXT_KEY] = $restoredAccumulator['dry'];
                    $round = $restoredLoop['completedRounds'] + 1;
                    $accumulator = $restoredAccumulator;
                    $shadowed = $restoredLoop['shadowed'];
                    $context = $restoredContext;
                    // Carried on the live slot so a pause before this loop's
                    // next round still records the progress it resumed from.
                    $this->liveRuns[$liveToken]['loopRound'] = $restoredLoop;
                    $restoredSettled = $restoredLoop['completedRounds'] >= (int) $loop['max']
                        || StageCondition::evaluate($loop['until'], $this->withBudgetRemaining($restoredContext));
                    if ($restoredSettled) {
                        $stageResult = new StageResult(
                            stageName: $loopName,
                            status: WorkflowStatus::Completed,
                            startedAt: new \DateTimeImmutable(),
                            completedAt: new \DateTimeImmutable(),
                        );
                    }
                }
                // A looped queue map killed in round N holds round N's rows, so the
                // loop takes up at that round, not at round 1.
                $queueLoop = $loop !== null && $accumulate === null && $stageType === 'map' && isset($stage['from']['queue']);
                $openRound = $queueLoop && $stageIndex === $currentStageIndex
                    ? QueueWave::openRound($prior['loopRound'] ?? null, $loopName, $stageIndex, FanOutIdentity::of($stage))
                    : null;
                if ($openRound !== null) {
                    $round = $openRound['round'];
                    $shadowed = $openRound['shadowed'];
                }
                // do-while in shape: the body runs at least once, unless a restored loop has settled.
                while (true) {
                    if ($restoredSettled) {
                        break;
                    }
                    if ($loop !== null) {
                        $context['round'] = $round;
                        // Round 1 has no previous round: the token keeps
                        // whatever the context had (usually nothing, so it
                        // stays verbatim).
                        if ($round > 1) {
                            $context['previous'] = $context[$loopName . '.output'] ?? '';
                        }
                        if ($accumulate !== null) {
                            $context['seen'] = self::compactJson($accumulator['keys']);
                            $context['fresh'] = self::compactJson($accumulator['fresh']);
                        }
                    }
                    if ($queueLoop) {
                        $this->liveRuns[$liveToken]['loopRound'] = ['stage' => $loopName, 'stageIndex' => $stageIndex, 'hash' => FanOutIdentity::of($stage), 'round' => $round, 'shadowed' => $shadowed];
                    }
                    // C6: one StageStarted per dispatched ROUND, raised before
                    // any resource acquisition — a looped stage announces once
                    // per round, matching what the executor will see.
                    $this->announceStageStarted($resolvedWorkflowId, (string) ($stage['name'] ?? 'unknown'), $round);
                    $this->announceStage = (string) ($stage['name'] ?? 'unknown');
                    $this->stepScope->stage($this->announceStage, $round);

                    // Every agent the stage ran is recorded by the executor as each
                    // settles — an executor that throws AFTER one ran still bills it.
                    $dispatched = [];
                    $heldLocks = [];
                    $failedNames = null;
                    $votes = null;

                    try {
                        if ($stageType === 'map' && isset($stage['from']['queue'])) {
                            // Each round takes the rows ready when it starts.
                            $this->liveRuns[$liveToken]['dynamicWaves'] = QueueWave::forRound(
                                $this->liveRuns[$liveToken]['dynamicWaves'],
                                $stage,
                                $round,
                                $this->environmentRoot,
                                $this->finishedQueueItem($this->liveRuns[$liveToken]['mapProgress'] ?? null, [$stage], ['round' => $round - 1] + $context),
                            );
                        }

                        // O3: exclusive, sorted, bounded flocks on every declared
                        // resource BEFORE dispatch — full law: acquireStageResources().
                        $heldLocks = $this->acquireStageResources($stage, $stageType);

                        // C11: an include-compose stage runs a named workflow as
                        // its body; the registry already refused body+uses.
                        // C4: inside the do-body on purpose — a looped uses
                        // stage re-dispatches the included workflow per round.
                        if (array_key_exists('uses', $stage)) {
                            $stageResult = $this->executeRecordedInclude($stage, $context, $workflow, $stageStartedAt, $dispatched, $liveToken, $stageIndex, $loadPath === null ? null : fn () => $this->writePauseFile($interruptId, $snapshot(WorkflowStatus::Running), $loadPath, false));
                        } elseif ($stageType === 'stage') {
                            $stageResult = $this->executeStage($stage, $context, $dispatched, $workflow->timeout);
                        } elseif ($stageType === 'map' || $stageType === 'parallel') {
                            $stageResult = $this->executeLedgeredStage($stage, $context, $workflow, $dispatched, $failedNames, $liveToken, $stageIndex, $round, $mapLedgerSeed, $loadPath === null ? null : fn () => $this->writePauseFile($interruptId, $snapshot(WorkflowStatus::Running), $loadPath, false));
                        } elseif ($stageType === 'pipeline') {
                            $stageResult = $this->executePipelineStage($stage, $context, $dispatched, $workflow->maxConcurrent, $workflow->timeout);
                        } elseif ($stageType === 'command') {
                            $stageResult = $this->observedCommand($stage, $context, function (?CommandObservation $observed) use ($stage, $context, &$dispatched, $workflow, $stageStartedAt): StageResult {
                                return $this->executeCommandStage($stage, $context, $dispatched, $workflow->timeout, $stageStartedAt, observed: $observed);
                            });
                        } elseif ($stageType === 'verification') {
                            $stageResult = $this->executeVerificationStage($stage, $context, $dispatched, $workflow->timeout, null, $votes);
                        } else {
                            $stageResult = $this->executeRecordedReviewFix($stage, $context, $dispatched, $workflow, $liveToken, $stageIndex, $stageIndex === $currentStageIndex ? ($prior['loopRound'] ?? null) : null, $refresh);
                        }
                    } catch (\Throwable $e) {
                        $stageResult = new StageResult(
                            stageName: $stage['name'] ?? 'unknown',
                            status: WorkflowStatus::Failed,
                            error: $e->getMessage(),
                            agents: array_column($dispatched, 'result'),
                            startedAt: $stageStartedAt,
                            completedAt: new \DateTimeImmutable(),
                        );
                    } finally {
                        // O3: every lock this stage took goes back on every exit
                        // path — success, failure, throw, pause-request return.
                        $this->releaseStageResources($heldLocks);
                    }

                    // P1-5: fold this round's items into the accumulated set
                    // before anything reads the round — a round whose rows
                    // cannot be folded fails like any other failed round.
                    if ($accumulate !== null) {
                        $gatherNotice = null;
                        $stageResult = self::accumulateRound($stage, $stageType, $stageResult, $dispatched, $accumulate, $accumulator, $gatherNotice);
                        if ($gatherNotice !== null) {
                            $this->announce($gatherNotice, 'truncation', $loopName);
                        }
                        $context[StageCondition::LOOP_DRY_ROUNDS_CONTEXT_KEY] = $accumulator['dry'];
                    }

                    // This stage's output and its agents' results, for downstream
                    // interpolation — written here, once the stage has settled, so
                    // a live pause's snapshot never holds half a stage.
                    //
                    // S3: a captured stage hands downstream the capture file's
                    // PATH plus a bounded preview, not the whole dump — the file
                    // holds every byte for whoever needs detail, the prompt
                    // envelope stays cache-stable, and no reader inherits a
                    // length-truncation hazard. Uncaptured runs take the right
                    // side of the ternary: byte-identical to before S3.
                    $context[$stageResult->stageName . '.output'] = ($stage['capture'] ?? false) !== false && !$stageResult->isFailure()
                        ? $this->captureStageOutput($captureId, $stageIndex, $stageResult, ($stage['capture'] ?? false))
                        : $stageResult->output ?? '';
                    $context = $this->addCapturePath($context, $capturesRead, $captureId, $stageIndex, $stageResult);
                    $context = self::withResults($context, $dispatched);
                    if (isset($gathered[$stageResult->stageName])) {
                        $context = self::withGathered($context, $stageResult->stageName, $dispatched);
                    }
                    // P1-3: a minSuccess stage records its casualties for
                    // `{{<stage>.failed}}` — a JSON list (empty when none
                    // failed) under the `<stage>.failed` context key, beside
                    // `<stage>.output`, so it rides the pause record's
                    // context verbatim like the output does.
                    if ($failedNames !== null) {
                        $context[$stageResult->stageName . '.failed'] = json_encode($failedNames, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    }
                    // P1-4: a verifier panel's votes ride beside it the same
                    // way, as `{{<stage>.votes}}`.
                    if ($votes !== null) {
                        $context[$stageResult->stageName . '.votes'] = self::compactJson($votes);
                    }
                    // P0-3: every dispatch was reserved once up front; the
                    // retries and stall restarts the pool ran on top of that
                    // are counted as they settle, so the NEXT dispatch past
                    // the ceiling is refused.
                    foreach ($dispatched as $record) {
                        $this->agentsDispatched += max(0, $record['result']->attempts - 1);
                    }

                    $totalTokens += $this->sumTokens($stageResult);
                    $totalCost += $this->sumCost($stageResult);
                    $roundAgents = [...$roundAgents, ...$stageResult->agents];
                    $round++;

                    // #26: persist the settled rounds of an accumulate loop, so a
                    // kill or pause before the stage settles resumes at the next
                    // round with this set. Written best-effort, as the O1 refresh.
                    // A round that a cancel, a stop or its failure cut off is not one of
                    // them: its set is short, and the resume does that round again.
                    if ($accumulate !== null && $stageResult->isSuccess() && !$this->isCancelled() && !$this->cutShort) {
                        $this->liveRuns[$liveToken]['loopRound'] = [
                            'stage' => $loopName,
                            'stageIndex' => $stageIndex,
                            'hash' => self::stageInputHash($stage, $stageType),
                            'completedRounds' => $round - 1,
                            'accumulator' => [
                                'items' => $accumulator['items'],
                                'keys' => $accumulator['keys'],
                                'fresh' => $accumulator['fresh'],
                                'dry' => $accumulator['dry'],
                            ],
                            'shadowed' => $shadowed,
                        ];
                        $refresh();
                    }
                    if (!($loop !== null
                        && $round <= $loop['max']
                        && !$this->isCancelled()
                        && $this->budgetStop === null
                        && !StageCondition::evaluate($loop['until'], $this->withBudgetRemaining($context))
                        && !$this->stopsBefore())) {
                        break;
                    }
                }

                if ($loop !== null) {
                    if (!$this->cutShort && !$this->isCancelled()) {
                        unset($this->liveRuns[$liveToken]['loopRound']);
                    }
                    foreach (self::LOOP_TOKENS as $token) {
                        unset($context[$token]);
                    }
                    $context = $shadowed + $context;
                    unset($context[StageCondition::LOOP_DRY_ROUNDS_CONTEXT_KEY]);

                    // One row stands for every round, so it reports what they
                    // all spent (the run's totals counted each as it settled).
                    $stageResult = new StageResult(
                        stageName: $stageResult->stageName,
                        status: $stageResult->status,
                        output: $stageResult->output,
                        error: $stageResult->error,
                        agents: $roundAgents,
                        startedAt: $stageStartedAt,
                        completedAt: $stageResult->completedAt,
                    );

                    // P1-5: an accumulating loop's recorded result IS the
                    // accumulated set — the stage output, the typed row
                    // under the stage name (so `{{find.items/0/id}}`, pointer
                    // conditions and `from: {stage: find, pointer: /items}`
                    // all read it) and the row the pause file keeps.
                    if ($accumulate !== null && !$stageResult->isFailure()) {
                        $document = self::compactJson([
                            'items' => $accumulator['items'],
                            'keys' => $accumulator['keys'],
                            'rounds' => $round - 1,
                        ]);
                        $stageResult = new StageResult(
                            stageName: $stageResult->stageName,
                            status: $stageResult->status,
                            output: $document,
                            error: $stageResult->error,
                            agents: $stageResult->agents,
                            startedAt: $stageResult->startedAt,
                            completedAt: $stageResult->completedAt,
                        );
                        $context[$stageResult->stageName . '.output'] = ($stage['capture'] ?? false) !== false
                            ? $this->captureStageOutput($captureId, $stageIndex, $stageResult, ($stage['capture'] ?? false))
                            : $document;
                        $context = $this->addCapturePath($context, $capturesRead, $captureId, $stageIndex, $stageResult);
                        $typedRows = is_array($context[self::TYPED_RESULTS_CONTEXT_KEY] ?? null) ? $context[self::TYPED_RESULTS_CONTEXT_KEY] : [];
                        $typedRows[$stageResult->stageName] = $document;
                        $context[self::TYPED_RESULTS_CONTEXT_KEY] = $typedRows;
                    }
                }

                if ($this->cutShort && !$this->isCancelled()) {
                    $stageResult = self::leftUnfinished($stageResult);
                }
                if (($stage['optional'] ?? false) === true && $stageResult->isFailure()
                    && $this->canGoOnWithout($stageResult->error) && !$this->agentCeilingHit) {
                    $stageResult = $stageResult->asTolerated();
                    $context[$stageResult->stageName . '.output'] = '';
                    $context = $this->addCapturePath($context, $capturesRead, $captureId, $stageIndex, $stageResult);
                    $context = self::withAbsent($context, $workflow, $stageResult->stageName);
                    $this->announce("Stage '{$stageResult->stageName}' failed and is optional, so the run goes on without it: " . self::flatLine((string) $stageResult->error), 'optional', $stageResult->stageName);
                }
                $stageResults[] = $stageResult;

                // P2-2: the stage's own `announce:` template, interpolated now
                // that it has settled — its `{{<stage>.output}}`, pointers and
                // `{{<stage>.failed}}` are in scope. Settled stages only: a
                // skip or a cache carry announces nothing (they `continue`d).
                if (is_string($stage['announce'] ?? null) && trim($stage['announce']) !== '') {
                    try {
                        $line = trim($this->interpolateContext($stage['announce'], $context));
                    } catch (\RuntimeException $e) {
                        $line = $e->getMessage();
                    }
                    if ($line !== '') {
                        $this->announce($line, 'announce', $stageResult->stageName);
                    }
                }

                // C6: the settle event. The engine's own fail-fast predicate
                // (StageResult::isFailure() — the same one the fail-fast door
                // below consults) is the SOLE trigger, so every settled stage
                // raises exactly ONE of StageFail / StageComplete, never both
                // and never none. `round` is the round that settled it
                // ($round has just been incremented, so rounds-run == $round less 1).
                if ($stageResult->isFailure() || $stageResult->tolerated) {
                    $this->announceStageFail(
                        $resolvedWorkflowId,
                        $stageResult->stageName,
                        $stageResult->status->value,
                        $round - 1,
                        $stageResult->error ?? '',
                        $stageResult->tolerated,
                    );
                } else {
                    $this->announceStageComplete(
                        $resolvedWorkflowId,
                        $stageResult->stageName,
                        $stageResult->status->value,
                        $round - 1,
                    );
                }

                // C13 substrate: record WHAT THIS STAGE WAS ASKED to run —
                // the pre-interpolation prompt template plus model and
                // schema identity — so a future resume-side cache can match
                // a settled stage against a later run's declarations without
                // re-dispatching. Only successful settles are hashed: a
                // failed stage produced nothing cacheable, and an identity
                // for it would read as an invitation. Stored by stage name
                // on the live slot, so every writer of the pause record
                // (incremental, explicit, signal) carries the same map.
                //
                // A stage that a cancel cut off is not settled, also when it
                // reads as a success: killed agents leave no result that could
                // fail it. What is done in it stays on the record for a resume.
                $interrupted = $this->isCancelled();
                $cutOff = $interrupted && !$this->endedBeforeCancel($stage, $stageType, $stageResult);
                if ($stageResult->isSuccess() && !$cutOff) {
                    $this->liveRuns[$liveToken]['inputHashes'][$stageResult->stageName] = self::stageInputHash($stage, $stageType);
                    if ($within !== null || $loadPath !== null) {
                        $this->liveRuns[$liveToken]['planHashes'][$stageResult->stageName] = self::planStageHash($stage);
                    }
                    $joinRows = $this->stageJoinDeclarations($stage, $stageType);
                    if ($joinRows !== []) {
                        $this->liveRuns[$liveToken]['inputJoins'][$stageResult->stageName] = $joinRows;
                    }
                    if ($stageType === 'map' || $stageType === 'parallel') {
                        $this->liveRuns[$liveToken]['mapProgress'] = null;
                    }
                    $this->liveRuns[$liveToken]['included'] = null;
                }

                $this->liveRuns[$liveToken]['currentStage'] = null;
                // O1: refresh the resilience record with this stage counted.
                // Only registry-backed runs (a loadPath to resume from) and what
                // they include keep one, so runFromPhp()/runWorkflow() stay
                // byte-identical. Crash-class by construction: it is written in
                // the middle of ordinary progress, so it is the only shape a
                // SIGKILL can leave, and not a cooperative stop.
                if (!$stageResult->isFailure() && !$cutOff) {
                    $refresh();
                }

                // Cancelled WHILE this stage ran: its agents were killed
                // (underCancellation()), so the stage's result — a failure, or
                // a "success" missing the agents that died — is not its work,
                // and no later stage runs. The tokens it spent are still the
                // run's spend, counted above. After a soft cancel its agents came
                // to their end, so its row says itself what became of it.
                if ($interrupted && !$cutOff) {
                    continue;
                }
                if ($interrupted || ($stageResult->isFailure() && $this->isStopping())) {
                    return $this->cancelledRun(
                        $snapshot,
                        fn () => ClosingStages::afterCancel($workflow->stages, (int) $stageIndex) === [] ? null : $close(WorkflowStatus::Cancelled, $stageIndex + 1),
                        $stageResults,
                        $interrupted,
                        $interruptId,
                        $loadPath,
                        $this->liveRuns[$liveToken]['pauseRequested'],
                        $pauseRequested,
                    );
                }

                // P1-7: a stage that failed because the budget refused a
                // dispatch PAUSES the run rather than failing it: the record
                // keeps the successful prefix (the stage re-runs on resume),
                // so `resume` under a raised ceiling continues from here.
                if ($stageResult->isFailure() && $this->budgetStop !== null) {
                    $close(WorkflowStatus::Paused, $stageIndex + 1);
                    $paused = $snapshot(WorkflowStatus::Paused);
                    if ($loadPath !== null) {
                        $pauseRequested = true;
                        $this->writePauseFile($interruptId, $paused, $loadPath, true);
                    }

                    return $paused;
                }

                // Fail fast: stop processing on first stage failure
                if ($stageResult->isFailure()) {
                    $close(WorkflowStatus::Failed, $stageIndex + 1);
                    $failed = $snapshot(WorkflowStatus::Failed);

                    // The stage in flight when a pause was requested failed.
                    // The run did fail, and says so; the user's pause still
                    // stands, recording the successful prefix, so a resume
                    // re-runs the stage that failed.
                    if ($this->liveRuns[$liveToken]['pauseRequested']) {
                        $pauseRequested = true;
                        $this->writePauseFile($interruptId, $failed, $loadPath, true);
                    } elseif ($loadPath !== null) {
                        $this->settleRecord($interruptId, $failed, $loadPath);
                    }

                    return $failed;
                }
            }

            // Before the result is taken: it carries the announcements. An
            // included run is only a part of the run whose messages these are.
            $lost = $this->usesChain !== [] || $closing !== null ? [] : $this->agentObserver?->runCompleted(array_map(static fn (StageResult $settled): string => $settled->stageName, $stageResults)) ?? [];
            foreach ($lost as $line) {
                $this->announce($line, 'messages', null);
            }

            // A pause requested during the LAST stage has nothing left to stop:
            // the run completed. The file pause() wrote at request time is
            // withdrawn, or status would report a paused run with nothing to
            // resume and stages missing from it. A plan run keeps its record,
            // marked completed, so that an edited plan can resume it.
            $completed = $snapshot(WorkflowStatus::Completed);
            if ($this->liveRuns[$liveToken]['pauseRequested']) {
                $pauseRequested = true;
                $this->settleRecord($interruptId, $completed, $loadPath);
            } elseif ($loadPath !== null) {
                $this->settleRecord($interruptId, $completed, $loadPath);
            }

            return $completed;
        } finally {
            if ($within !== null && isset($this->liveRuns[$within['token']])) {
                // It stays there when this run did not finish: what is done is done.
                try {
                    $this->liveRuns[$within['token']]['included'] = $this->includedProgress($within['token']);
                } catch (\Throwable) {
                    // The run ends as it ended; a resume does the stage again.
                }
            }
            unset($this->liveRuns[$liveToken]);
            $this->giveBack($reserve);
            $this->runTokens = $outerTokens;

            if ($previousAsyncSignals !== null) {
                $this->restoreInterruptHandlers($previousAsyncSignals);
            }
        }
    }

    /**
     * C9: build a fan-in join payload and inject it into a COPY of the
     * interpolation context for one stage task.
     *
     * The join never persists into the running context: pause files carry no
     * `input` row, and a resumed run re-derives the same bytes from the same
     * recorded rows — the whole byte-stability story across pause/resume.
     * What the pause record DOES carry since C9L is the `inputJoins` ledger
     * ({@see refuseEditedInputJoins()}): the join DECLARATIONS of every
     * settled joined stage, so an edit to a declaration mid-pause REFUSES the
     * resume instead of silently re-deciding it. The payload itself is still
     * nothing-is-stored — always re-derived, never replayed. (The same
     * discipline {@see withSanitizedResults()} gives the typed map by
     * neutralizing hand-edited junk AT READ TIME; here a hand-edited
     * declaration cannot even reach read time.) The fixed name `input`
     * shadows a prior stage named `input` inside the joining stage's own
     * prompt only; downstream stages and the results map that survives the
     * stage keep the legacy meaning.
     *
     * Shapes ({@see \SugarCraft\Code\Workflows\TaskBuilder::trustedJoin()}
     * gated the vocabulary at load; this helper is the runtime half):
     * - `file-list`: present source rows joined by newlines — capture paths
     *   ride the rows themselves per the capture shape, so a file list IS the
     *   joined text. Every source missing degrades to a note line, NOT a
     *   refusal: a fan-in over optional producers must be able to say
     *   "nothing".
     * - `first`: the first present row verbatim.
     * - `all`: every present row under a `=== name ===` banner, declaration
     *   order, absent sources skipped.
     * - `results`: a JSON document keyed by source name whose members are the
     *   decoded typed rows ({@see TYPED_RESULTS_CONTEXT_KEY}) where present,
     *   falling back to the text row; the join's text row IS that JSON, so
     *   `{{input.results}}` and pointer paths like `{{input.a/b}}` agree (the
     *   dot names the row, the remainder is an RFC 6901 pointer) — mirroring
     *   how a schema'd stage's own text row already carries its raw JSON.
     *
     * `first`/`all`/`results` refuse loudly when EVERY named source is
     * missing: text conjured from nothing would let a `when:`-skipped source
     * ({@see skippedWhenRow()} — a skipped stage writes NOTHING to the
     * context) pass as if it had contributed. The refusal is raw English and
     * lands as a stage failure through the dispatch catch — parse cannot know
     * skips, only run can.
     *
     * @param array<array-key, mixed> $context
     * @param array{from: list<string>, as: string}|null $spec
     *
     * @return array<array-key, mixed>
     */
    private static function resolveStageInput(array $context, ?array $spec): array
    {
        if ($spec === null) {
            return $context;
        }

        /** @var array<string, string> $rows */
        $rows = [];
        /** @var array<string, mixed> $members */
        $members = [];
        $typedRows = $context[self::TYPED_RESULTS_CONTEXT_KEY] ?? null;
        if (!is_array($typedRows)) {
            $typedRows = [];
        }

        foreach ($spec['from'] as $name) {
            $row = $context[$name . '.output'] ?? null;
            if (!is_string($row)) {
                $textMap = $context[self::RESULTS_CONTEXT_KEY] ?? null;
                $row = is_array($textMap) ? ($textMap[$name] ?? null) : null;
            }

            if (!is_string($row)) {
                continue;
            }

            if ($spec['as'] === 'first' && $row === '' && isset($context[self::ABSENT_CONTEXT_KEY][$name]) && $name !== end($spec['from'])) {
                continue;
            }
            $rows[$name] = $row;

            if ($spec['as'] === 'results') {
                $typed = $typedRows[$name] ?? null;
                $decoded = is_string($typed) ? json_decode($typed, true) : null;
                $members[$name] = is_array($decoded) ? $decoded : $row;
            }
        }

        if ($rows === []) {
            if ($spec['as'] !== 'file-list') {
                throw new \RuntimeException(
                    'input join: every source is missing (' . implode(', ', $spec['from'])
                    . ') - joins read prior stages; a stage skipped by when: records nothing'
                );
            }

            $text = '[input: no sources joined]';
        } else {
            $text = match ($spec['as']) {
                'file-list' => implode("\n", $rows),
                'first' => $rows[array_key_first($rows)],
                'all' => implode("\n", array_map(
                    static fn (string $name, string $row): string => "=== {$name} ===\n{$row}",
                    array_keys($rows),
                    $rows
                )),
                default => (string) json_encode($members, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            };
        }

        $context['input'] = $text;

        $textMap = $context[self::RESULTS_CONTEXT_KEY] ?? null;
        if (!is_array($textMap)) {
            $textMap = [];
        }

        $textMap['input'] = $text;
        $context[self::RESULTS_CONTEXT_KEY] = $textMap;

        if ($spec['as'] === 'results') {
            $typedRows['input'] = $text;
            $context[self::TYPED_RESULTS_CONTEXT_KEY] = $typedRows;
        }

        return $context;
    }

    /**
     * C2: a `when:` clause that answers unsatisfied settles the stage as
     * Skipped WITHOUT dispatch — the row is a recorded fact, neither success
     * nor failure. Nothing is billed, no output key is written (downstream
     * reads see the stage as absent, which is the truth), no input hash is
     * recorded (a skip re-decides nothing), and the clause gate stands ahead
     * of the cache door: an unrun stage has nothing to replay.
     *
     * Extracted verbatim from {@see runGuardedFromWorkflow()} by C4, whose
     * loop do-head needs the window bytes; behavior is the moved code's.
     *
     * @param array<string, mixed> $stage
     * @param array<string, mixed> $context
     */
    private function skippedWhenRow(array $stage, array $context, \DateTimeImmutable $stageStartedAt): ?StageResult
    {
        $when = $stage['when'] ?? null;
        if (is_array($when) && !StageCondition::evaluate($when, $this->withRunRow($context))) {
            return new StageResult(
                stageName: (string) ($stage['name'] ?? ''),
                status: WorkflowStatus::Skipped,
                startedAt: $stageStartedAt,
                completedAt: $stageStartedAt,
            );
        }

        return null;
    }

    /**
     * Whether a run may go on after this failure of something optional: not
     * when it is ending anyway, nor when a verifier asks for a person.
     */
    private function canGoOnWithout(?string $error): bool
    {
        return $this->budgetStop === null && !$this->isCancelled() && !$this->isStopping()
            && !str_starts_with((string) $error, self::ESCALATION_MARKER);
    }

    /**
     * $context with how the run is doing under the name `run`, for a
     * condition: `{stage: run, pointer: /status, equals: failed}`. A stage of
     * that name keeps it.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private function withRunRow(array $context): array
    {
        $typed = is_array($context[self::TYPED_RESULTS_CONTEXT_KEY] ?? null) ? $context[self::TYPED_RESULTS_CONTEXT_KEY] : [];
        if (!isset($typed['run']) && !isset($context['run.output'])) {
            $context[self::TYPED_RESULTS_CONTEXT_KEY] = $typed + ['run' => self::compactJson($this->runTokens)];
        }

        return $context;
    }

    /**
     * What a run that ended as $ended has to say ({@see WorkflowAnswer}).
     *
     * @param list<StageResult> $rows
     * @param array<array-key, mixed> $context
     */
    private function answerOf(Workflow $workflow, array $rows, array $context, WorkflowStatus $ended): ?WorkflowAnswer
    {
        $completed = $ended === WorkflowStatus::Completed;
        if (!$completed && (!in_array($ended, [WorkflowStatus::Failed, WorkflowStatus::Cancelled], true) || !WorkflowAnswer::survivesFailure($workflow))) {
            return null;
        }
        $typed = is_array($context[self::TYPED_RESULTS_CONTEXT_KEY] ?? null) ? $context[self::TYPED_RESULTS_CONTEXT_KEY] : [];
        $spec = $workflow->result;
        if ($spec === null) {
            return WorkflowAnswer::ofLastStage($workflow, $rows, $typed);
        }

        // The answers themselves: a prompt may get only the head of a captured one.
        $said = [];
        foreach ($rows as $row) {
            if (!$row->tolerated && $row->status !== WorkflowStatus::Skipped) {
                $said[$row->stageName] = (string) $row->output;
            }
        }
        $token = is_string($spec) ? WorkflowAnswer::loneToken($spec) : null;
        if ($token !== null && $token[1] === 'output' && array_key_exists($token[0], $said)) {
            $spec = ['stage' => $token[0], 'pointer' => ''];
        } elseif ($token !== null && is_string($typed[$token[0]] ?? null) && !in_array($token[1], ['output', 'capture', 'failed', 'votes'], true)) {
            $hit = JsonPointer::resolveJson($typed[$token[0]], $token[1] === 'results' ? '' : $token[1]);
            if ($hit['found'] && $hit['value'] !== null) {
                return new WorkflowAnswer($hit['value']);
            }
        }
        if (is_string($spec)) {
            foreach ($workflow->stages as $stage) {
                $name = (string) ($stage['name'] ?? 'unknown');
                if (!array_key_exists($name, $said)) {
                    $context = self::withoutAnswerOf($context, $stage);
                }
                $context[$name . '.output'] = $said[$name] ?? '';
            }
            $run = $this->runTokens;
            $this->runTokens['status'] = $ended->value;
            $this->runTokens['error'] = ClosingStages::error($rows, $ended);
            try {
                $text = $this->interpolateContext($spec, $context);
            } finally {
                $this->runTokens = $run;
            }
            if (trim($text) !== '') {
                return new WorkflowAnswer($text);
            }
            $why = 'what it reads is empty';
        } else {
            $row = $typed[$spec['stage']] ?? null;
            $hit = is_string($row) ? PointerSpread::resolveJson($row, $spec['pointer']) : null;
            if ($hit !== null && $hit['found'] && $hit['value'] !== null) {
                if ($hit['missing'] > 0) {
                    $this->announce("The result leaves out {$hit['missing']} of {$hit['entries']} entries, which have nothing at \"{$spec['pointer']}\"", 'result', null);
                }

                return new WorkflowAnswer($hit['value']);
            }
            $text = $said[$spec['stage']] ?? '';
            if ($spec['pointer'] === '' && trim($text) !== '') {
                return new WorkflowAnswer($text);
            }
            $why = match (true) {
                trim($text) === '' => "stage '{$spec['stage']}' left no answer",
                $row === null => "stage '{$spec['stage']}' answered in plain text, which has nothing at \"{$spec['pointer']}\"",
                default => "the answer of stage '{$spec['stage']}' has nothing at \"{$spec['pointer']}\"",
            };
        }
        $this->announce("The run has no result: {$why}", 'result', null);

        return null;
    }

    /**
     * The whole-workflow pre-flight, extracted from
     * {@see runGuardedFromWorkflow()}'s head: a stage that declares a refused
     * tool must not cost four stages of real agent work first. See
     * firstDeclarationRefusal() for why the per-stage checks stay as well.
     * firstRejectMisuse() rides the same channel but is gate-independent:
     * a mis-anchored reject() is a placement bug, not a permission call, and
     * it must refuse under every configuration (firstDeclarationRefusal
     * abstains when there is no permission gate).
     *
     * Reported as that stage's failure rather than thrown, so the shape a
     * caller sees is the same one a refusal discovered inside the stage
     * produces -- a Failed WorkflowResult carrying the message on the
     * stage it belongs to. Nothing ran, so there are no agents on it and
     * no tokens or cost.
     *
     * @param list<StageResult> $stageResults
     * @param array<string, mixed> $context
     * @param list<int> $carriedInside how many stages the first one's included workflow has done, then the one inside that
     */
    private function preflightRefusal(
        Workflow $workflow,
        string $resolvedWorkflowId,
        array $stageResults,
        array $context,
        int $totalTokens,
        float $totalCost,
        \DateTimeImmutable $startedAt,
        int $firstStage = 0,
        array $carriedInside = [],
    ): ?WorkflowResult {
        $refusal = $this->firstDeclarationRefusal($workflow)
            ?? $this->firstRejectMisuse($workflow)
            ?? $this->firstConfigRefusal($workflow)
            ?? $this->commandLint()->firstRefusal($workflow, $firstStage)
            ?? $this->firstIncludedRefusal($workflow, firstStage: $firstStage, carriedInside: $carriedInside);

        if ($refusal === null) {
            return null;
        }

        [$refusedStageName, $refusalMessage] = $refusal;

        return new WorkflowResult(
            workflowId: $resolvedWorkflowId,
            status: WorkflowStatus::Failed,
            stageResults: [...$stageResults, new StageResult(
                stageName: $refusedStageName,
                status: WorkflowStatus::Failed,
                error: $refusalMessage,
                startedAt: new \DateTimeImmutable(),
                completedAt: new \DateTimeImmutable(),
            )],
            context: $context,
            totalTokens: $totalTokens,
            totalCost: $totalCost,
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * C11 include-compose: run a named workflow as this stage's body and
     * settle the WHOLE inner run into exactly one outer StageResult.
     *
     * The door order is the refusal order: cycle first (the same name on the
     * chain being walked), then depth (one node past {@see MAX_USES_DEPTH}
     * would start the inner run), then the load itself. Every refusal is a
     * raw-English throw — the stage loop's existing catch turns it into this
     * stage's Failed row carrying the message verbatim, which is the shape
     * the linter aims to pre-empt at lint time. A chain refusal names the
     * full attempted path (`a -> b -> c -> d`) because a two-name message
     * cannot locate the hop a long plan went wrong at.
     *
     * The inner run is NESTED on this fiber deliberately: null pauseId and
     * loadPath keep its live frame addressable only by its generated id, so
     * a user pause() can never select it and it writes no pause file of its
     * own; interruptible false means one signal-handler frame, the outer's.
     * Cancellation is shared state, not a parameter — $this->runCancellation
     * stops inner and outer alike (see its property note).
     *
     * What the inner run has done is on the record of the outermost one while
     * this stage is in flight and after it failed ({@see includedProgress()}),
     * so a resume goes on inside it: a finished inner stage is not run again,
     * and what its agents used is not counted a second time.
     *
     * @param array<string, mixed> $stage        The uses stage ('uses' string, 'with' string map).
     * @param array<string, mixed> $context      The OUTER run context — `with:` values interpolate here.
     * @param Workflow             $workflow     The workflow this stage belongs to (chain member).
     * @param int|string           $liveToken    The live run this stage belongs to.
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched gets the inner result as this stage's answer
     * @return StageResult One row: outer stage name, inner agents for the
     *         totals, and as output the inner workflow's `result:`, or one
     *         `name: status` line per inner stage when it declares none.
     */
    private function executeIncludedWorkflow(
        array $stage,
        array $context,
        Workflow $workflow,
        \DateTimeImmutable $stageStartedAt,
        array &$dispatched,
        int|string $liveToken,
        int $stageIndex,
    ): StageResult {
        /** @var string $includedName */
        $includedName = $stage['uses'];
        $chain = [...$this->usesChain, $workflow->name];

        if (in_array($includedName, $chain, true)) {
            throw new \RuntimeException(sprintf(
                'Workflow "%s" is already in this run\'s uses chain (%s); includes must not cycle.',
                $includedName,
                implode(' -> ', [...$chain, $includedName]),
            ));
        }

        if (count($chain) + 1 > self::MAX_USES_DEPTH) {
            throw new \RuntimeException(sprintf(
                'Include chain too deep: %s (maximum depth is %d).',
                implode(' -> ', [...$chain, $includedName]),
                self::MAX_USES_DEPTH,
            ));
        }

        $inner = $this->registry->load($includedName);

        // with: is the inner run's START context, interpolated in the OUTER
        // scope — {{b.output}} in a `with:` value reads the outer's settled
        // stages. Inner stage names never enter the outer context: what
        // comes back is the `result:` the inner workflow declares, or else
        // one "name: status" line for each of its stages.
        $innerContext = [];

        foreach (($stage['with'] ?? []) as $key => $value) {
            $innerContext[$key] = $this->interpolateSeed($value, $context);
        }
        $start = self::contextRecord($innerContext);

        $name = (string) ($stage['name'] ?? 'unknown');
        $credit = $this->includedCredit($this->liveRuns[$liveToken]['included'] ?? null, $stage, $stageIndex, $inner, $innerContext);
        [$carry, $prior, $innerContext, $innerId] = $credit ?? [0, [], $innerContext, null];
        $this->includeAt = $this->includingWriter === null ? null : [
            'token' => $liveToken, 'stage' => $name, 'stageIndex' => $stageIndex, 'uses' => $includedName, 'start' => $start,
            'with' => array_map(self::declarationIdentity(...), $stage['with'] ?? []),
        ];

        $previousChain = $this->usesChain;
        $this->usesChain = $chain;
        $previousPath = $this->includePath;
        $this->includePath[] = $name;
        $around = $this->stepScope->enterInclude();
        $writtenInCall = $this->writtenInCall;
        $callerWords = $this->callerWords;
        // What a plan of the caller's hands on is the caller's, every word.
        $this->callerWords = $writtenInCall
            ? CallerWords::in($inner, array_map('strval', array_keys($stage['with'] ?? [])))
            : ($callerWords === null ? null : CallerWords::in($inner, $callerWords->handedOn($stage['with'] ?? [], $this->stepScope->label('')->stage)));
        $this->writtenInCall = false;
        $innerPauseRequested = false;

        try {
            $innerResult = $this->runFromWorkflow(
                $inner,
                $innerContext,
                $carry,
                $innerId,
                null,
                null,
                $prior,
                $innerPauseRequested,
                false,
            );
        } finally {
            $this->includeAt = null;
            $this->includePath = $previousPath;
            $this->usesChain = $previousChain;
            $this->stepScope->leaveInclude($around);
            $this->writtenInCall = $writtenInCall;
            $this->callerWords = $callerWords;
        }

        if ($innerResult->status === WorkflowStatus::Completed && !$this->isCancelled()) {
            $this->liveRuns[$liveToken]['included'] = null;
        }
        // Said here, since the closing stages of the included run have run since.
        $this->cutShort = $innerResult->stopped;

        // Fold: every agent the inner run spent rides this one row, because
        // sumTokens()/sumCost() read the row's agents — dropping them would
        // silently under-bill the outer totals. Those of a carried stage are in
        // the totals of the call that ran them.
        $agents = [];
        $lines = [];
        $failedRow = null;

        foreach ($innerResult->stageResults as $at => $innerStage) {
            foreach ($at < $carry ? [] : $innerStage->agents as $agent) {
                $agents[] = $agent;
            }

            $lines[] = $innerStage->stageName . ': ' . $innerStage->status->value . ($innerStage->tolerated ? ' (optional)' : '');

            if ($failedRow === null && $innerStage->isFailure()) {
                $failedRow = $innerStage;
            }
        }

        $error = match ($innerResult->status) {
            WorkflowStatus::Completed => null,
            WorkflowStatus::Cancelled => sprintf('included workflow "%s" was cancelled', $includedName),
            // A nested frame the user cannot name cannot be paused; if one
            // ever comes back Paused, say so rather than folding it silently
            // into a generic failure. The budget stops both runs at once.
            WorkflowStatus::Paused => $this->budgetStop !== null ? sprintf('included workflow "%s" stopped: %s; the run is paused: raise the ceiling and resume', $includedName, $this->budgetStop) : sprintf('included workflow "%s" paused, which an inner run cannot do', $includedName),
            default => $failedRow !== null && $failedRow->error !== null
                ? sprintf('included workflow "%s" failed: %s', $includedName, $failedRow->error)
                : sprintf('included workflow "%s" failed', $includedName),
        };

        $output = implode("\n", $lines);
        if ($error === null && $inner->result !== null) {
            // What the workflow answers with stands for it, as an agent's answer does.
            $output = $innerResult->result?->text() ?? '';
            $dispatched[] = [
                'key' => $name,
                'result' => new AgentResult(agentId: '', status: AgentStatus::Completed, output: $output),
                'schema' => $innerResult->result?->isTyped() === true,
            ];
        }

        return new StageResult(
            stageName: $name,
            status: $error === null ? WorkflowStatus::Completed : WorkflowStatus::Failed,
            output: $output,
            error: $error,
            agents: $agents,
            startedAt: $stageStartedAt,
            completedAt: new \DateTimeImmutable(),
            optionalFailed: $innerResult->optionalFailed(),
        );
    }

    /**
     * C8: materialise a "from:" glob against the run's environment root.
     *
     * The glob is matched with the same {@see PathGlob} engine the permission
     * globs use, over paths RELATIVE to the environment root ("/" separators)
     * — a pattern like src/*.{php,js} fans out the session project's files,
     * never the directory the workflow YAML was loaded from. Stars keep the
     * matcher's fnmatch answer, which includes crossing "/" for a lone `*`:
     * `*.txt` sweeps the whole tree, so a wave that means one directory
     * spells the prefix (`src/*.txt`). Every match is a regular file, so an
     * empty result means nothing matched, not "a directory did".
     *
     * The list is sorted for determinism: the pause record names files in
     * this exact order, so a replayed stage builds the same fan-out. Patterns
     * that try to leave the root (absolute, or carrying a ".." segment) are
     * refused here rather than expanded into a surprising walk; a run with no
     * environment root, or a root that no longer exists, is refused too —
     * there is nothing to expand against. Symlinks are never followed: a link
     * is neither descended nor collected, and every match is re-checked
     * against the root's realpath before it fans out, so a name that would
     * resolve outside the root fails the expansion loudly.
     * Refusals throw: the engine loop's catch turns them into the loudly-
     * failed stage, never a silently-empty fan-out.
     *
     * @return list<string> relative paths of every matching file
     */
    private function expandFromGlob(string $pattern): array
    {
        $root = $this->environmentRoot;
        if ($root === null || $root === '') {
            throw new WorkflowLoadException('a from: stage needs an environment root to expand');
        }

        if ($pattern === '' || str_starts_with($pattern, '/')) {
            throw new WorkflowLoadException(
                "a from: glob must be a relative pattern, got \"{$pattern}\""
            );
        }

        if (preg_match('~(?:^|/)\.\.(?:/|$)~', $pattern) === 1) {
            throw new WorkflowLoadException(
                "a from: glob must not traverse above the environment root, got \"{$pattern}\""
            );
        }

        $compiled = PathGlob::compile($pattern);
        $root = rtrim($root, '/');
        $realRoot = realpath($root);

        if ($realRoot === false) {
            throw new WorkflowLoadException(
                "a from: stage needs an environment root that exists, got \"{$root}\""
            );
        }

        $matches = [];

        // Iterative walk, newest directory first off the stack — order does
        // not matter here because the result is sorted before it is returned.
        // An unreadable directory is skipped: the run either matches what it
        // can read or fails the "expanded no files" door loudly.
        $stack = [''];

        while ($stack !== []) {
            $dir = array_pop($stack);
            $entries = @scandir($root . ($dir === '' ? '' : '/' . $dir));

            if ($entries === false) {
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $relative = $dir === '' ? $entry : $dir . '/' . $entry;

                // A link is never followed: a directory symlink would let the
                // walk leave the root laterally (or storm it on a cycle), and
                // a file link is not the file its name claims to be.
                if (is_link($root . '/' . $relative)) {
                    continue;
                }

                if (is_dir($root . '/' . $relative)) {
                    $stack[] = $relative;
                    continue;
                }

                if (is_file($root . '/' . $relative) && PathGlob::matchCompiled($compiled, $relative) === true) {
                    $resolved = realpath($root . '/' . $relative);

                    if ($resolved === false || !str_starts_with($resolved, $realRoot . DIRECTORY_SEPARATOR)) {
                        throw new WorkflowLoadException(
                            "a from: expansion reached a path outside the environment root, got \"{$relative}\""
                        );
                    }

                    $matches[] = $relative;
                }
            }
        }

        sort($matches);

        return $matches;
    }

    /**
     * C13 opt-in carry: whether this stage's pause record already holds the
     * answer the declaration asks for (docs/WORKFLOWS.md `cache:` section).
     *
     * Three conditions, all required: the stage opted in (absent `cache:` is
     * the default OFF); the record carries a SUCCESSFUL row for the stage name
     * (the successful-prefix law in priorProgress keeps post-failure rows out);
     * and the identity hash recorded when that row settled still matches this
     * declaration's hash — same recipe, same single site (pre-interpolation
     * type/prompt/model/schema; the capture/cache keys are NOT material, so
     * flipping the opt-in alone never invalidates). hash_equals, and an absent
     * hash is never equal: forged, stale or missing means cache miss and a
     * plain re-dispatch. The caller carries the row WITHOUT dispatch, so no
     * spend is invented; whether to re-add the row's recorded spend is the
     * totalsCountRecordedRows decision at the call site.
     *
     * @param array<string, mixed> $stage
     * @param array<string, mixed> $prior
     */
    private function cachedStageResult(array $stage, string $stageType, array $prior): ?StageResult
    {
        if (($stage['cache'] ?? false) !== true) {
            return null;
        }

        $name = (string) ($stage['name'] ?? '');
        $cached = $prior['recordedResults'][$name] ?? null;
        $recordedHash = (string) ($prior['stageInputHashes'][$name] ?? '');
        if (!$cached instanceof StageResult || !$cached->isSuccess() || $cached->tolerated || $recordedHash === '') {
            return null;
        }

        return hash_equals($recordedHash, self::stageInputHash($stage, $stageType)) ? $cached : null;
    }

    /**
     * The O3 host-resource lock store. The directory lives BESIDE the
     * registry's workflows directory — production `~/.candy-code/locks`,
     * wherever a deliberately-trusted registry points, and the suite's temp
     * dir in tests. Never a per-lib path: these locks serialize the HOST,
     * across registries, engines and processes.
     */
    private function stageResourceLocks(): StageResourceLocks
    {
        return $this->stageLocks ??= new StageResourceLocks(
            \dirname($this->registry->workflowsPath()) . '/locks',
        );
    }

    /**
     * Every WorkflowTask whose dispatch belongs to this stage: the task list
     * for stage/parallel, both slots of a verification stage, and the nested
     * task lists of a pipeline. Entries that are not tasks are skipped — they
     * fail their own stage's validation a moment later.
     *
     * @param array<string, mixed> $stage
     * @return list<WorkflowTask>
     */
    private function collectStageTasks(array $stage, string $stageType): array
    {
        $candidates = [];

        if ($stageType === 'verification') {
            $candidates = [$stage['task'] ?? null, $stage['verifier'] ?? null];
        } elseif ($stageType === 'review-fix') {
            $candidates = array_column(ReviewFixSpec::stageTasks($stage), 1);
        } elseif ($stageType === 'map') {
            $candidates = array_column(self::mapStepTasks($stage), 1);
        } elseif ($stageType === 'pipeline') {
            foreach ($stage['stages'] ?? [] as $nested) {
                if (is_array($nested)) {
                    foreach ($nested['tasks'] ?? [] as $task) {
                        $candidates[] = $task;
                    }
                }
            }
        } elseif (is_array($stage['tasks'] ?? null)) {
            $candidates = $stage['tasks'];
        }

        $tasks = [];
        foreach ($candidates as $task) {
            if ($task instanceof WorkflowTask) {
                $tasks[] = $task;
            }
        }

        return $tasks;
    }

    /**
     * Acquire every distinct resource a stage declares. Each resource waits
     * the LONGEST bound its declaring tasks asked for (absent bounds fall to
     * {@see DEFAULT_STAGE_LOCK_WAIT_SECONDS}), and names are taken in sorted
     * order so concurrent engines converge instead of deadlocking. A timeout
     * releases what was already held and rethrows — the engine loop's catch
     * turns it into the loudly-failed stage. A stage that declares nothing
     * opens nothing: the pre-O3 path, byte-identical.
     *
     * @param array<string, mixed> $stage
     * @return list<resource>
     */
    private function acquireStageResources(array $stage, string $stageType): array
    {
        $waits = [];
        foreach ($this->collectStageTasks($stage, $stageType) as $task) {
            if ($task->resource === null) {
                continue;
            }

            // A map stage's templated resource is a PER-ITEM binding: the
            // item's locks resolve against the item context and are taken at
            // admission (see executeMapStage). Blanket-holding the literal
            // template text here would serialize the whole stage on a
            // nonsense name. Static names still blanket, byte-identical.
            if ($stageType === 'map' && str_contains($task->resource, '{{')) {
                continue;
            }

            $asked = $task->lockWaitSeconds ?? self::DEFAULT_STAGE_LOCK_WAIT_SECONDS;
            $waits[$task->resource] = max($asked, $waits[$task->resource] ?? 0);
        }

        if ($waits === []) {
            return [];
        }

        ksort($waits);

        $locks = $this->stageResourceLocks();
        $held = [];
        foreach ($waits as $resource => $waitSeconds) {
            try {
                $held[] = $locks->acquire($resource, (float) $waitSeconds);
            } catch (\Throwable $e) {
                $this->releaseStageResources($held);

                throw $e;
            }
        }

        return $held;
    }

    /**
     * Give back every lock a stage took. Success, failure, throw and the
     * cooperative-stop return all pass through here; a dead process's locks
     * go with its descriptors, which is what makes a crashed run self-clear.
     *
     * @param list<resource> $held
     */
    private function releaseStageResources(array $held): void
    {
        if ($held === []) {
            return;
        }

        $locks = $this->stageResourceLocks();
        foreach ($held as $handle) {
            $locks->release($handle);
        }
    }

    /**
     * The resource names a task declares for ONE map item. A whole-bare
     * `{{item.locks}}`-shaped template resolves to the TYPED value: a list
     * expands to one lock per element (stringified scalars, trimmed, empties
     * dropped, deduped, sorted), a scalar names one lock, and nothing
     * resolving to nothing means the item declares no lock. A prose template
     * interpolates to a single name, and a plain name passes through trimmed
     * — byte-identical to the static path. This is what lets
     * `resource: "{{item.locks}}"` serialize plan items mechanically instead
     * of collapsing the whole list into one JSON-blob name.
     *
     * @return list<string>
     */
    private function resolveResourceNames(WorkflowTask $task, array $itemContext): array
    {
        $template = $task->resource;
        if ($template === null) {
            return [];
        }

        $name = trim($template);
        if ($name === '') {
            return [];
        }

        if (!str_contains($name, '{{')) {
            return [$name];
        }

        $value = null;
        if (preg_match('/^\{\{\s*([^{}\s]+)\s*\}\}$/u', $name, $single) === 1) {
            $token = $single[1];
            $fanOut = is_array($itemContext[self::FAN_OUT_ITEM_CONTEXT_KEY] ?? null)
                ? $itemContext[self::FAN_OUT_ITEM_CONTEXT_KEY]
                : null;
            if ($token === 'index') {
                $value = $fanOut !== null ? (string) (int) ($fanOut['index'] ?? 0) : null;
            } elseif ($token === 'item' && $fanOut !== null) {
                $value = $fanOut['item'] ?? null;
            } elseif (str_starts_with($token, 'item.') && $fanOut !== null && array_key_exists('item', $fanOut)) {
                $leaf = JsonPointer::resolve($fanOut['item'], substr($token, 5));
                $value = $leaf['found'] ? $leaf['value'] : null;
            } else {
                $value = $itemContext[$token] ?? null;
            }
        } else {
            $value = $this->interpolateContext($name, $itemContext);
        }

        if (is_array($value) && array_is_list($value)) {
            $names = [];
            foreach ($value as $element) {
                if (is_array($element) || is_object($element)) {
                    continue;
                }
                $part = trim((string) $element);
                if ($part !== '') {
                    $names[$part] = true;
                }
            }
            $list = array_map('strval', array_keys($names));
            sort($list);

            return $list;
        }

        if ($value === null || is_bool($value)) {
            return [];
        }

        $text = is_array($value) || is_object($value) ? self::itemText($value) : (string) $value;
        $text = trim($text);

        return $text === '' ? [] : [$text];
    }

    /**
     * S3: write a captured stage's FULL output to the run-scoped capture
     * file, and return the text downstream stages see in its place: the
     * file's path, up to {@see CAPTURE_PREVIEW_BYTES} bytes of the output,
     * and — when the output was longer — a marked truncation naming the
     * file's size. The write publishes by rename, the same discipline as
     * the pause file: a reader never sees half a capture.
     *
     * With the `perItem` mode the envelope also lists one private capture
     * file per fan-out item, written under `<runId>.items/`.
     *
     * A failed capture write degrades LOUDLY — the returned context carries
     * the full dump plus the failure, because the stage's work must survive
     * the loss of the file the author asked for. 0600: the capture is the
     * agent's raw work product, the same trust class as the pause record.
     */
    public function captureStageOutput(string $interruptId, int $stageIndex, StageResult $stageResult, bool|string $captureMode = true): string
    {
        $output = $stageResult->output ?? '';
        $file = self::stageCapturePath(
            \dirname($this->getPauseFilePath($interruptId)),
            $interruptId,
            $stageIndex,
            $stageResult->stageName,
        );

        try {
            self::publishCapture($file, $output, $stageResult->stageName);
        } catch (\Throwable $e) {
            return $output . "\n[capture FAILED: {$e->getMessage()} — full output inline above instead]";
        }

        $preview = self::previewOf($output);
        $envelope = $preview === $output
            ? "[output captured to {$file}]\n{$output}"
            : "[output captured to {$file}]\n{$preview}\n"
                . '[…prompt preview only: the full ' . strlen($output) . ' bytes are in the file]';

        return $captureMode === 'perItem'
            ? self::appendItemCaptures($envelope, $file, $stageIndex, $stageResult)
            : $envelope;
    }

    /** @throws \Throwable when $output is not in $file afterwards */
    private static function publishCapture(string $file, string $output, string $stageName): void
    {
        PrivateDir::ensure(\dirname($file), 'workflow stage captures');

        $partial = $file . '.partial';
        if (@file_put_contents($partial, $output) === false) {
            throw new \RuntimeException("could not write the capture for stage '{$stageName}'");
        }

        @chmod($partial, 0600);

        if (!@rename($partial, $file)) {
            @unlink($partial);

            throw new \RuntimeException("could not publish the capture file for stage '{$stageName}'");
        }
    }

    /**
     * $context with `<stage>.capture`, the path of a file that holds the whole
     * output of a settled stage, when another stage reads it. A file that
     * cannot be written fails the stage that reads it, not the one whose work
     * it is: a resume writes it again.
     *
     * @param array<array-key, mixed> $context
     * @param array<string, true> $read {@see RunTokens::capturesRead()}
     * @return array<array-key, mixed>
     */
    private function addCapturePath(array $context, array $read, string $captureId, int $stageIndex, StageResult $stageResult): array
    {
        $name = $stageResult->stageName;
        if (!isset($read[$name]) || $stageResult->isFailure()) {
            return $context;
        }
        $file = self::stageCapturePath(\dirname($this->getPauseFilePath($captureId)), $captureId, $stageIndex, $name);
        unset($this->lostCaptures[$name], $context[$name . '.capture']);
        try {
            self::publishCapture($file, $stageResult->printed(), $name);
            $context[$name . '.capture'] = $file;
        } catch (\Throwable $e) {
            $this->lostCaptures[$name] = $e->getMessage();
        }

        return $context;
    }

    /**
     * The captures a resumed run reads of stages it does not run again: their
     * files are written from the record when they are gone, or when the plan
     * was edited to read them only now.
     *
     * @param array<array-key, mixed> $context
     * @param array<string, true> $read
     * @param list<StageResult> $settled
     * @return array<array-key, mixed>
     */
    private function withCarriedCaptures(array $context, array $read, Workflow $workflow, array $settled, string $captureId): array
    {
        if ($read === []) {
            return $context;
        }
        $places = array_flip(array_map(static fn (mixed $stage): string => is_array($stage) ? (string) ($stage['name'] ?? 'unknown') : '', array_values($workflow->stages)));
        foreach ($settled as $row) {
            $file = $context[$row->stageName . '.capture'] ?? null;
            if ($row->isSuccess() && isset($places[$row->stageName]) && (!is_string($file) || !is_file($file))) {
                $context = $this->addCapturePath($context, $read, $captureId, $places[$row->stageName], $row);
            }
        }

        return $context;
    }

    /**
     * `capture: perItem`: one file per fan-out item beside the stage file,
     * under `<runId>.items/` — the same publish-by-rename 0600 discipline.
     * The stage envelope is never lost; a per-item failure says so inside
     * it instead of replacing it. Items are keyed by position so a reader
     * can pair a file with the stage's own item order.
     */
    private static function appendItemCaptures(string $envelope, string $stageFile, int $stageIndex, StageResult $stageResult): string
    {
        if ($stageResult->agents === []) {
            return $envelope . "\n[per-item captures skipped: no agent items in this stage]";
        }

        $stagesDir = \dirname($stageFile);
        $itemsDir = \dirname($stagesDir) . '/' . basename($stagesDir, '.stages') . '.items';
        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stageResult->stageName) ?? $stageResult->stageName;

        try {
            PrivateDir::ensure($itemsDir, 'workflow item captures');

            $lines = [];
            foreach (array_values($stageResult->agents) as $position => $agent) {
                $file = $itemsDir . '/' . $stageIndex . '-' . trim($slug, '-.') . '-' . $position . '.json';
                $partial = $file . '.partial';
                if (@file_put_contents($partial, (string) ($agent->output ?? '')) === false) {
                    throw new \RuntimeException("could not write the item capture at position {$position}");
                }
                @chmod($partial, 0600);
                if (!rename($partial, $file)) {
                    @unlink($partial);

                    throw new \RuntimeException("could not publish the item capture at position {$position}");
                }
                $lines[] = '  ' . $position . ': ' . $file;
            }

            return $envelope . "\n[per-item captures in {$itemsDir}]\n" . implode("\n", $lines);
        } catch (\Throwable $e) {
            return $envelope . "\n[per-item capture FAILED: {$e->getMessage()} — the stage capture above is the full record]";
        }
    }

    /**
     * Where a captured stage's output lands: a run-scoped directory beside
     * the pause record — `<pause-dir>/<id>.stages/<index>-<stage-slug>.txt`.
     * Public so a reader (a test, a follow-up agent told the path) can
     * resolve the layout from the run's own facts, not from a second copy
     * of the naming rule. Capture files OUTLIVE the run's clean terminal:
     * withdrawal removes the pause record, not the work products — see
     * WORKFLOWS.md.
     */
    public static function stageCapturePath(string $pauseDir, string $interruptId, int $stageIndex, string $stageName): string
    {
        $slug = preg_replace('/[^A-Za-z0-9._-]+/', '-', $stageName) ?? $stageName;

        return $pauseDir . '/' . $interruptId . '.stages/' . $stageIndex . '-' . trim($slug, '-.') . '.txt';
    }

    /**
     * The bounded preview: a byte prefix of at most the limit, cut back to
     * the last whole UTF-8 character — the slice of a valid string can only
     * break at its tail.
     */
    private static function previewOf(string $output): string
    {
        if (strlen($output) <= self::CAPTURE_PREVIEW_BYTES) {
            return $output;
        }

        $bytes = substr($output, 0, self::CAPTURE_PREVIEW_BYTES);
        while ($bytes !== '' && preg_match('//u', $bytes) !== 1) {
            $bytes = substr($bytes, 0, -1);
        }

        return $bytes;
    }

    /**
     * C13 substrate: the stable identity of what a stage WAS ASKED to run —
     * its pre-interpolation prompt templates plus each task's model ask and
     * schema identity, hashed sha256 over a canonical array. Every
     * successful settle records it on the pause record
     * (`stageInputHashes`), and the opt-in `cache: true` door
     * ({@see cachedStageResult()}) compares it on resume: a recorded
     * success whose hash still matches the stage's declaration is carried
     * without re-dispatch. Stages without `cache: true` only record it.
     *
     * The recipe is the point: consumers pin its shape, so it lives here,
     * once, and widening it (tools, agent type, `from:`/`loop:` specs, …)
     * is a deliberate single-site decision, not an accident — it does not
     * cover them today, so `cache: true` on such a stage is the author's
     * stability assertion about its inputs.
     *
     * @param array<string, mixed> $stage
     */
    private static function stageInputHash(array $stage, string $stageType): string
    {
        $material = ['type' => $stageType, 'tasks' => []];

        // C11: an include-compose stage's identity is its SUBJECT NAME and
        // its with: templates (pre-interpolation, same policy as task
        // prompts). The inner workflow's own content is deliberately NOT in
        // the material — `cache: true` beside `uses:` is the author's
        // stability assertion about the include, and inner drift on disk is
        // invisible to this hash until the declaration itself changes.
        if (array_key_exists('uses', $stage)) {
            $material['uses'] = $stage['uses'];
            $material['with'] = $stage['with'] ?? [];
        }

        if ($stageType === 'command') {
            $material['command'] = array_values(array_map('strval', $stage['command'] ?? []));
            // Appended only when set, so every hash recorded before the key
            // existed still matches its stage.
            if (isset($stage['cwd'])) {
                $material['cwd'] = $stage['cwd'];
            }
        }

        $push = static function (mixed $task) use (&$material): void {
            if ($task instanceof WorkflowTask) {
                $row = [
                    'prompt' => $task->prompt,
                    'model' => $task->model,
                    'schema' => $task->outputSchema,
                ];
                // P1-6: a preset or effort changes what the stage was asked
                // to run, so it is identity — appended only when set, so every
                // hash recorded before P1-6 still matches its stage.
                if ($task->preset !== null) {
                    $row['preset'] = $task->preset;
                }
                if ($task->effort !== null) {
                    $row['effort'] = $task->effort->value;
                }
                $material['tasks'][] = $row;
            }
        };

        if ($stageType === 'verification') {
            $push($stage['task'] ?? null);
            $push($stage['verifier'] ?? null);
        } elseif ($stageType === 'review-fix') {
            foreach (ReviewFixSpec::stageTasks($stage) as [, $task]) {
                $push($task);
            }
            // The loop's own policy is identity too: a raised max or a new
            // blocking list asks for a different loop.
            $material['loop'] = array_intersect_key($stage, array_flip(['max', 'stall', 'blocking', 'onExhausted', 'budget']));
        } elseif ($stageType === 'map') {
            foreach (self::mapStepTasks($stage) as [, $task]) {
                $push($task);
            }
        } elseif ($stageType === 'pipeline') {
            foreach ($stage['stages'] ?? [] as $nested) {
                if (is_array($nested)) {
                    foreach ($nested['tasks'] ?? [] as $task) {
                        $push($task);
                    }
                }
            }
        } else {
            foreach ($stage['tasks'] ?? [] as $task) {
                $push($task);
            }
        }

        return hash('sha256', json_encode($material, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * C9L: the join DECLARATIONS of one stage — one row per task that carries
     * an `input:` spec, in task declaration order, each row the exact shape
     * {@see resolveStageInput()} consumes ({from: list<string>, as: string}).
     * A join-free stage yields the empty list, so it earns no ledger row.
     *
     * Only the declarations are ever stored: the JOIN PAYLOADS stay derived
     * at run time (the byte-stability law of resolveStageInput's doc-block —
     * pause files still carry no `input` row, and this ledger changes that
     * claim not at all: it says WHICH joins were decided, never WHAT they
     * joined to).
     *
     * @param array<string, mixed> $stage
     * @return list<array{from: list<string>, as: string}>
     */
    private function stageJoinDeclarations(array $stage, string $stageType): array
    {
        $rows = [];
        foreach ($this->collectStageTasks($stage, $stageType) as $task) {
            if ($task->input === null) {
                continue;
            }
            $rows[] = [
                'from' => array_values($task->input['from']),
                'as' => $task->input['as'],
            ];
        }

        return $rows;
    }

    /**
     * C9L: refuse a resume whose workflow file was EDITED mid-pause in a way
     * that changes a recorded join stage's `input:` declaration.
     *
     * The hazard (C9-FIX, of record): the C13 replay hash covers task/model/
     * schema material but NOT the join list, so a stage whose settled bytes
     * were joined from [a, b] could resume against an edited declaration
     * joining [a, c] — silently re-deciding a decision already paid for.
     * The pause record therefore carries an `inputJoins` ledger of every
     * settled join stage's declarations, and this guard compares the CURRENT
     * definition against it for every successful recorded stage.
     *
     * Rulings (all pinned by WorkflowPauseResumeTest):
     * - ABSENT ledger = pre-C9L record or join-free run: PROCEED. Absence is
     *   "no claim made", not a broken one; refusing old pauses would break
     *   live users' runs for zero safety gain (the hazard predates the ledger;
     *   protection begins at the first write).
     * - REORDER refuses: from-order is byte-significant in all four shapes
     *   (file-list joins in list order, `first` takes the first present,
     *   `all` banners in declaration order, `results` keys in list order).
     * - A removed join, an added join, an `as` spelling change, and a
     *   recorded stage VANISHING from the definition all refuse (the current
     *   declaration is the empty list, which mismatches a join-bearing row).
     * - Ledger rows for stages that are NOT recorded (pruned from the file)
     *   are tolerated: only recorded decisions are defended.
     * - The refusal is the resume-level WorkflowNotRunningException — loud,
     *   raw English, before any stage re-decides — mirroring the C8
     *   cannot-replay law for dynamic waves. A hand-edited ledger row cannot
     *   forge consent: any attacker who can rewrite the pause file can as
     *   well delete the key, which is the documented legacy pass; the guard
     *   defends YAML edits, not a compromised record.
     *
     * @param array{inputJoins: array<string, mixed>, recordedResults: array<string, StageResult>} $prior
     */
    private function refuseEditedInputJoins(string $workflowId, Workflow $workflow, array $prior): void
    {
        $ledger = $prior['inputJoins'];
        if ($ledger === []) {
            return;
        }

        $current = [];
        foreach ($workflow->stages as $stage) {
            $name = (string) ($stage['name'] ?? 'unknown');
            $rows = $this->stageJoinDeclarations($stage, (string) ($stage['type'] ?? ''));
            if ($rows !== []) {
                $current[$name] = $rows;
            }
        }

        foreach ($prior['recordedResults'] as $name => $row) {
            if (!$row->isSuccess()) {
                continue;
            }
            $expected = self::canonicalJoinLedgerRow($ledger[$name] ?? null);
            $declared = $current[$name] ?? [];
            if ($expected === [] && $declared === []) {
                continue;
            }
            if ($expected !== $declared) {
                throw new WorkflowNotRunningException(
                    "Workflow '{$workflowId}' cannot be resumed: stage '{$name}' has a recorded"
                    . " input join whose declaration no longer matches the pause record's ledger"
                    . ' — refusing to re-decide a recorded join stage against an edited workflow'
                );
            }
        }
    }

    /**
     * C9L: re-shape one ledger row (from the JSON-decoded file) into exactly
     * what stageJoinDeclarations() produces, so a strict !== comparison is
     * fair. Anything malformed canonicalises to the empty list — which
     * mismatches any join-bearing current declaration (fail-closed toward
     * refusal) and matches a stage that has no joins left (nothing to
     * re-decide).
     *
     * @return list<array{from: list<string>, as: string}>
     */
    private static function canonicalJoinLedgerRow(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $rows = [];
        foreach ($raw as $entry) {
            if (!is_array($entry) || !is_array($entry['from'] ?? null) || !is_string($entry['as'] ?? null)) {
                return [];
            }
            $from = [];
            foreach ($entry['from'] as $source) {
                if (!is_string($source)) {
                    return [];
                }
                $from[] = $source;
            }
            $rows[] = ['from' => $from, 'as' => $entry['as']];
        }

        return $rows;
    }

    /**
     * Execute a 'stage' type stage and return its StageResult.
     *
     * Builds a SubAgent from each of the stage's tasks and dispatches it
     * through {@see dispatchOne()}.
     *
     * A stage with several tasks (roadmap 4.10-1) runs them ONE AFTER ANOTHER,
     * in declaration order: each task after the first sees the previous one's
     * output as `{{prevResult}}` and every earlier task's as
     * `{{<name>.results}}`, all tasks share the stage's one wall-clock budget
     * (each gets what the ones before it left, as a pipeline's steps do), and
     * the first task that does not complete fails the stage without starting
     * the rest. Every task's declared tools are permission-checked before the
     * first one is dispatched. The stage's output is the tasks' outputs, one
     * per line, and it carries every task's agent so tokens and cost add up.
     * (This used to run `$tasks[0]` and silently drop the rest.)
     *
     * The agent's result is named by its task name, falling back to the STAGE
     * name — never to the agent type: two stages on the default `coder` agent
     * used to overwrite each other's `{{coder.results}}` (AUDIT WF-3). In a
     * multi-task stage an unnamed task falls back to `<stage>_<n>` (1-based),
     * as a parallel stage's agents do, so its tasks cannot overwrite each
     * other either.
     *
     * @param array $stage        Stage array from Workflow::$stages.
     * @param array $context      Current workflow context for interpolation.
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched Out: each agent this stage ran, as it settles.
     * @param ?int  $stageTimeout Workflow::$timeout — this stage's wall-clock budget, in seconds.
     * @return StageResult
     */
    private function executeStage(array $stage, array $context, array &$dispatched, ?int $stageTimeout, ?int $stageClock = null): StageResult
    {
        $stageName = $stage['name'] ?? 'unknown';
        $stageStartedAt = new \DateTimeImmutable();
        // P1-2: a map step shares its map stage's clock (one budget for the
        // whole stage); a top-level stage starts its own.
        $stageClock ??= hrtime(true);

        $tasks = array_values($stage['tasks'] ?? []);
        if (empty($tasks)) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                error: "Stage '{$stageName}' has no tasks",
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        $multi = count($tasks) > 1;
        $where = static fn (int $i): string => $multi
            ? "Stage '{$stageName}' task #" . ($i + 1)
            : "Stage '{$stageName}'";

        // Every task's declaration up front, for executePipelineStage()'s
        // reason: a refusal is knowable from the definition alone, so finding
        // it at task 3 would mean two tasks' worth of real work done first.
        foreach ($tasks as $i => $task) {
            if (!$task instanceof WorkflowTask) {
                return new StageResult(
                    stageName: $stageName,
                    status: WorkflowStatus::Failed,
                    error: $where($i) . ' is not a WorkflowTask',
                    startedAt: $stageStartedAt,
                    completedAt: new \DateTimeImmutable(),
                );
            }
            $this->refuseDeniedTools($task, $where($i));
        }

        $taskContext = $context;
        $outputs = [];
        $agents = [];
        $failed = null;

        /** @var WorkflowTask $task */
        foreach ($tasks as $i => $task) {
            if ($i > 0) {
                $taskContext['prevResult'] = $outputs[$i - 1];
            }

            // Interpolate prompt with context
            $interpolatedPrompt = $this->interpolateContext($task->prompt, self::resolveStageInput($taskContext, $task->input));

            // Build SubAgent
            $agent = $this->stageAgent($task, $interpolatedPrompt);

            $subAgent = new SubAgent(
                id: $stageName . ($multi ? '-' . ($i + 1) : '') . '-' . uniqid(getmypid() . '_', true),
                agent: $agent,
                task: $interpolatedPrompt,
                timeout: $this->agentTimeout($task->timeout, $stageTimeout),
                maxRetries: $task->retries ?? 0,
                stallTimeout: $task->stallTimeout ?? 0,
                stallRestarts: $task->restarts,
                isolation: $task->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
                outputSchema: $task->outputSchema,
                // The per-stage model, resolved here so a fallback is announced once per run.
                model: $this->stageModel($task, $agent),
                askedModel: $this->stageAskedModel($task, $agent),
                permissionGate: $this->stageGate($task),
                // P1-6: the task's reasoning effort (its own, or its preset's).
                effort: $task->effort,
                // C6: a declared `tools: []` runs with NO tools, on every executor.
                toolless: $task->declaresNoTools(),
                step: $this->stepScope->label($stageName, $multi ? 'task ' . ($i + 1) : '', task: $task->name),
            );

            // Build CompleteRequest
            $request = new CompleteRequest(
                model: $agent->model,
                messages: [
                    ['role' => 'user', 'content' => $interpolatedPrompt],
                ],
                tools: $this->resolveRequestTools($task->tools, $agent->disallowedTools),
                systemPrompt: $this->stageSystemPrompt($agent),
            );

            // Execute via pool, on what is left of the stage's budget
            $agentResult = $this->dispatchOne($subAgent, $request, $this->stagePool($stageTimeout, $stageClock));
            $record = [
                'key' => self::resultKey($task->name, $multi ? $stageName . '_' . ($i + 1) : $stageName),
                'result' => $agentResult,
                'schema' => $task->outputSchema !== null,
            ];
            $dispatched[] = $record;
            // M-11 (cc-fix-1111): fold this result's self-report before the
            // next render on this path pays for it.
            $this->noteSettled($agentResult);

            if (!$multi) {
                return $this->buildStageResult($stageName, $agentResult, $stageStartedAt);
            }

            $taskContext = self::withResults($taskContext, [$record]);
            $outputs[] = $agentResult->output ?? '';
            $agents[] = $agentResult;

            // Fail fast: a task that did not complete stops the stage.
            if ($agentResult->status !== AgentStatus::Completed) {
                $failed = $agentResult;
                break;
            }
        }

        return new StageResult(
            stageName: $stageName,
            status: $failed === null ? WorkflowStatus::Completed : WorkflowStatus::Failed,
            output: implode("\n", $outputs),
            error: $failed === null
                ? null
                : ($failed->error?->getMessage() ?? $where(count($agents) - 1) . ' did not complete'),
            agents: $agents,
            startedAt: $agents[0]->startedAt ?? $stageStartedAt,
            completedAt: $agents[count($agents) - 1]->completedAt ?? new \DateTimeImmutable(),
        );
    }

    /**
     * Execute a 'pipeline' type stage and return its StageResult.
     *
     * Chains nested stages sequentially, passing each stage's output as
     * `{{prevResult}}` to the next stage. Each nested stage also gets
     * `{{stageName.output}}` available for context interpolation.
     *
     * Each step's result is named by the step's task name, falling back to the
     * step's own name (which {@see WorkflowBuilder::pipeline()} sets to the task
     * name or agent type), and is visible as `{{name.results}}` to the steps
     * after it as well as to later stages.
     *
     * @param array $stage          Stage array from Workflow::$stages.
     * @param array $context        Current workflow context for interpolation.
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched Out: each step's agent, as it settles.
     * @param ?int  $maxConcurrent The workflow's concurrency width, carried for
     *                             call-site symmetry: a pipeline's steps run one
     *                             at a time by definition, so nothing here reads
     *                             it (the parallel executor resolves the
     *                             width through {@see concurrencyFor()}).
     * @param ?int  $stageTimeout  Workflow::$timeout — the budget for the whole
     *                             pipeline: each step gets what the steps
     *                             before it left, not a fresh allowance.
     * @return StageResult
     */
    private function executePipelineStage(array $stage, array $context, array &$dispatched, ?int $maxConcurrent, ?int $stageTimeout): StageResult
    {
        $stageName = $stage['name'] ?? 'unknown';
        $stageStartedAt = new \DateTimeImmutable();
        $stageClock = hrtime(true);

        $nestedStages = $stage['stages'] ?? [];
        if (empty($nestedStages)) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                error: "Pipeline stage '{$stageName}' has no nested stages",
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // Every step's declaration is checked BEFORE the first one is
        // dispatched: a refusal is knowable from the definition alone, so
        // discovering it at step 3 would mean two steps' worth of real agent
        // work done on the way to a stage that was always going to be refused.
        foreach ($nestedStages as $nestedStage) {
            $nestedTask = ($nestedStage['tasks'] ?? [])[0] ?? null;
            if ($nestedTask instanceof WorkflowTask) {
                $this->refuseDeniedTools(
                    $nestedTask,
                    "Pipeline stage '{$stageName}' step '" . ($nestedStage['name'] ?? 'unknown') . "'",
                );
            }
        }

        $prevResult = '';
        $allOutputs = [];
        $allAgents = [];
        $pipelineContext = $context;
        $anyFailure = false;
        $firstStartedAt = null;
        $lastCompletedAt = null;

        foreach ($nestedStages as $stepIndex => $nestedStage) {
            if ($allAgents !== [] && $this->stopsBefore()) {
                break;
            }
            $nestedStageName = $nestedStage['name'] ?? 'unknown';
            $nestedStartedAt = new \DateTimeImmutable();

            // Inject {{prevResult}} from previous stage output into context
            $pipelineContext['prevResult'] = $prevResult;

            // Interpolate the nested stage's prompt(s) with current pipeline context
            $nestedTasks = $nestedStage['tasks'] ?? [];
            if (empty($nestedTasks)) {
                $anyFailure = true;
                break;
            }

            /** @var WorkflowTask $task */
            $task = $nestedTasks[0];
            $interpolatedPrompt = $this->interpolateContext($task->prompt, self::resolveStageInput($pipelineContext, $task->input));

            // Build SubAgent for this pipeline stage
            $agent = $this->stageAgent($task, $interpolatedPrompt);

            $subAgent = new SubAgent(
                id: $stageName . '-' . $nestedStageName . '-' . uniqid(getmypid() . '_', true),
                agent: $agent,
                task: $interpolatedPrompt,
                timeout: $this->agentTimeout($task->timeout, $stageTimeout),
                maxRetries: $task->retries ?? 0,
                stallTimeout: $task->stallTimeout ?? 0,
                stallRestarts: $task->restarts,
                isolation: $task->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
                outputSchema: $task->outputSchema,
                // The per-stage model, resolved here so a fallback is announced once per run.
                model: $this->stageModel($task, $agent),
                askedModel: $this->stageAskedModel($task, $agent),
                permissionGate: $this->stageGate($task),
                // P1-6: the task's reasoning effort (its own, or its preset's).
                effort: $task->effort,
                // C6: a declared `tools: []` runs with NO tools, on every executor.
                toolless: $task->declaresNoTools(),
                step: $this->stepScope->label($stageName, step: (string) $nestedStageName, task: $task->name),
            );

            $request = new CompleteRequest(
                model: $agent->model,
                messages: [
                    ['role' => 'user', 'content' => $interpolatedPrompt],
                ],
                tools: $this->resolveRequestTools($task->tools, $agent->disallowedTools),
                systemPrompt: $this->stageSystemPrompt($agent),
            );

            $agentResult = $this->dispatchOne($subAgent, $request, $this->stagePool($stageTimeout, $stageClock));
            $record = [
                'key' => self::resultKey($task->name, $nestedStage['name'] ?? $stageName . '_' . ($stepIndex + 1)),
                'result' => $agentResult,
                'schema' => $task->outputSchema !== null,
            ];
            $dispatched[] = $record;
            // M-11 (cc-fix-1111): nested pipeline steps repeat the render —
            // fold first, then let the next step's prompt see the report.
            $this->noteSettled($agentResult);
            $pipelineContext = self::withResults($pipelineContext, [$record]);

            // Track timing
            if ($firstStartedAt === null) {
                $firstStartedAt = $agentResult->startedAt ?? $nestedStartedAt;
            }
            $lastCompletedAt = $agentResult->completedAt;

            // Update pipeline context with this nested stage's output
            $prevResult = $agentResult->output ?? '';
            $pipelineContext[$nestedStageName . '.output'] = $prevResult;
            $allOutputs[] = $prevResult;
            $allAgents[] = $agentResult;

            // Fail fast: stop on first failure
            if ($agentResult->status !== AgentStatus::Completed) {
                $anyFailure = true;
                break;
            }
        }

        $status = $anyFailure ? WorkflowStatus::Failed : WorkflowStatus::Completed;

        return new StageResult(
            stageName: $stageName,
            status: $status,
            output: implode("\n", $allOutputs),
            error: $anyFailure ? ($allAgents[count($allAgents) - 1]?->error?->getMessage() ?? 'Pipeline stage failed') : null,
            agents: $allAgents,
            startedAt: $firstStartedAt ?? $stageStartedAt,
            completedAt: $lastCompletedAt ?? new \DateTimeImmutable(),
        );
    }

    /**
     * Execute a 'verification' type stage and return its StageResult.
     *
     * Runs the task first, then runs the verifier with the task's output
     * available as {{prevResult}}. If the verifier returns failure (or
     * the task itself fails), the entire stage is marked failed.
     *
     * The task's result is named by its task name, falling back to the stage
     * name; the verifier's by its own task name, falling back to
     * `<stage>_verifier`. The verifier's prompt can already address the task's.
     *
     * A failing verifier's stage carries BOTH agents, so the task's tokens and
     * cost stay in the run's totals; its output and error are the verifier's.
     *
     * @param array $stage        Stage array from Workflow::$stages.
     * @param array $context      Current workflow context for interpolation.
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched Out: the task's and the verifier's agents, as each settles.
     * @param ?int  $stageTimeout Workflow::$timeout — one budget shared by the
     *                            task and its verifier.
     * @return StageResult
     */
    private function executeVerificationStage(array $stage, array $context, array &$dispatched, ?int $stageTimeout, ?int $stageClock = null, ?array &$votesOut = null): StageResult
    {
        $stageName = $stage['name'] ?? 'unknown';
        $stageStartedAt = new \DateTimeImmutable();
        // P1-2: a map step shares its map stage's clock (one budget for the
        // whole stage); a top-level verification stage starts its own.
        $stageClock ??= hrtime(true);

        $task = $stage['task'] ?? null;
        $verifier = $stage['verifier'] ?? null;

        if (!$task instanceof WorkflowTask || !$verifier instanceof WorkflowTask) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                error: "Verification stage '{$stageName}' must have both a 'task' and a 'verifier' WorkflowTask",
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // Both halves up front: a verifier whose declaration is refused would
        // otherwise be discovered only after the task it verifies had run.
        $this->refuseDeniedTools($task, "Verification stage '{$stageName}' task");
        $this->refuseDeniedTools($verifier, "Verification stage '{$stageName}' verifier");

        // Belt past the whole-workflow pre-flight: the task half produces work,
        // not a verdict, so a reject() anchored there is a placement bug that
        // must never cost a dispatch.
        if ($task->reject !== null) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                error: self::rejectMisuseMessage("Verification stage '{$stageName}' task slot"),
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }
        // P1-4: the same belt for a panel declared on the task slot.
        if ($task->declaresPanel()) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                error: self::panelMisuseMessage("Verification stage '{$stageName}' task slot"),
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // --- Run the task ---
        // C9: the join reads this task's own input: spec against the run context;
        // the helper returns a copy, so the persisted $context never carries it.
        $taskPrompt = $this->interpolateContext($task->prompt, self::resolveStageInput($context, $task->input));

        $taskAgent = $this->stageAgent($task, $taskPrompt);

        $taskSubAgent = new SubAgent(
            id: $stageName . '-task-' . uniqid(getmypid() . '_', true),
            agent: $taskAgent,
            task: $taskPrompt,
            timeout: $this->agentTimeout($task->timeout, $stageTimeout),
            maxRetries: $task->retries ?? 0,
            stallTimeout: $task->stallTimeout ?? 0,
            stallRestarts: $task->restarts,
            isolation: $task->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
            outputSchema: $task->outputSchema,
            // The per-stage model, resolved here so a fallback is announced once per run.
            model: $this->stageModel($task, $taskAgent),
            askedModel: $this->stageAskedModel($task, $taskAgent),
            permissionGate: $this->stageGate($task),
            // P1-6: the task's reasoning effort (its own, or its preset's).
            effort: $task->effort,
            // C6: a declared `tools: []` runs with NO tools, on every executor.
            toolless: $task->declaresNoTools(),
            step: $this->stepScope->label($stageName, 'task', task: $task->name),
        );

        $taskRequest = new CompleteRequest(
            model: $taskAgent->model,
            messages: [['role' => 'user', 'content' => $taskPrompt]],
            tools: $this->resolveRequestTools($task->tools, $taskAgent->disallowedTools),
            systemPrompt: $this->stageSystemPrompt($taskAgent),
        );

        $taskResult = $this->dispatchOne($taskSubAgent, $taskRequest, $this->stagePool($stageTimeout, $stageClock));
        $taskRecord = ['key' => self::resultKey($task->name, $stageName), 'result' => $taskResult, 'schema' => $task->outputSchema !== null];
        $dispatched[] = $taskRecord;
        // M-11 (cc-fix-1111): the verifier renders after this dispatch —
        // fold the task's report before that prompt is paid for.
        $this->noteSettled($taskResult);

        // Without the task's work, also when it was stopped, there is nothing to verify.
        if ($taskResult->status !== AgentStatus::Completed) {
            return $this->buildStageResult($stageName, $taskResult, $stageStartedAt);
        }

        // --- Run the verifier, injecting task output as {{prevResult}} ---
        $verifierContext = self::withResults($context, [$taskRecord]);
        $verifierContext['prevResult'] = $taskResult->output ?? '';

        // P1-4: a declared panel judges by quorum over N concurrent votes;
        // an undeclared verifier takes the single-verifier path below,
        // byte-identical to every pre-P1-4 stage.
        if ($verifier->declaresPanel()) {
            return $this->runVerifierPanel($stageName, $taskResult, $verifier, $verifierContext, $dispatched, $stageTimeout, $stageClock, $stageStartedAt, $votesOut);
        }

        $verifierPrompt = $this->interpolateContext($verifier->prompt, self::resolveStageInput($verifierContext, $verifier->input));

        $verifierAgent = $this->stageAgent($verifier, $verifierPrompt);

        $verifierRequest = new CompleteRequest(
            model: $verifierAgent->model,
            messages: [['role' => 'user', 'content' => $verifierPrompt]],
            tools: $this->resolveRequestTools($verifier->tools, $verifierAgent->disallowedTools),
            systemPrompt: $this->stageSystemPrompt($verifierAgent),
        );

        // --- Verdict-aware verifier loop ---
        //
        // A verifier's reject() pattern makes its own words actionable: after
        // a COMPLETED dispatch the output is scanned, and a MATCH rejects the
        // verdict — the stage then fails through the exact resume/retry
        // machinery a mechanical failure uses. The retry budget is shared:
        // every attempt counts against retries: N once, whether the pool
        // re-ran it mechanically or the engine re-dispatched after a rejected
        // verdict. A non-completed dispatch has no verdict to read (a dead
        // verifier speaks nothing), and with no reject pattern and no
        // ESCALATE: marker the scan reads CLEAN and the result feeds the
        // pre-verdict branches with a byte-identical outcome.
        $maxAttempts = 1 + ($verifier->retries ?? 0);
        $verifierAttempts = [];
        $attemptsUsed = 0;
        // First round carries the legacy `$verifier->retries ?? 0` verbatim;
        // later rounds may only spend what no attempt has spent yet, so
        // 1 + retries stays the ceiling across verdict and mechanical rounds.
        $maxRetriesForAttempt = $verifier->retries ?? 0;
        /** @var array{kind: string, reason: string}|null $verdict last scan */
        $verdict = null;

        do {
            // One construction site for every round: a fresh SubAgent id per
            // dispatch (attempt state is keyed by id), same task and gate.
            $verifierSubAgent = new SubAgent(
                id: $stageName . '-verifier-' . uniqid(getmypid() . '_', true),
                agent: $verifierAgent,
                task: $verifierPrompt,
                timeout: $this->agentTimeout($verifier->timeout, $stageTimeout),
                maxRetries: $maxRetriesForAttempt,
                stallTimeout: $verifier->stallTimeout ?? 0,
                stallRestarts: $verifier->restarts,
                isolation: $verifier->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
                outputSchema: $verifier->outputSchema,
                // The per-stage model, resolved here so a fallback is announced once per run.
                model: $this->stageModel($verifier, $verifierAgent),
                askedModel: $this->stageAskedModel($verifier, $verifierAgent),
                permissionGate: $this->stageGate($verifier),
                // P1-6: the task's reasoning effort (its own, or its preset's).
                effort: $verifier->effort,
                // C6: a declared `tools: []` runs with NO tools, on every executor.
                toolless: $verifier->declaresNoTools(),
                step: $this->stepScope->label($stageName, 'verifier', $verifierAttempts === [] ? null : count($verifierAttempts) + 1, task: $verifier->name),
            );
            $maxRetriesForAttempt = max(0, $maxAttempts - 1 - $attemptsUsed);

            $verifierResult = $this->dispatchOne($verifierSubAgent, $verifierRequest, $this->stagePool($stageTimeout, $stageClock));
            $attemptsUsed += $verifierResult->attempts;
            $verifierAttempts[] = $verifierResult;
            // Same key per attempt: the last settles into the results context,
            // the documented law for pool retries carried to verdict rounds.
            $dispatched[] = ['key' => self::resultKey($verifier->name, $stageName . '_verifier'), 'result' => $verifierResult, 'schema' => $verifier->outputSchema !== null];
            // M-11 (cc-fix-1111): verdict-retry rounds re-dispatch on the
            // same rendered request today; fold anyway so a future round
            // that re-renders sees the honest report (idempotent per round).
            $this->noteSettled($verifierResult);

            if ($verifierResult->status !== AgentStatus::Completed) {
                // A dead verifier speaks nothing: no verdict, no question —
                // the mechanical branches below handle it verbatim.
                $verdict = null;
                break;
            }

            $verdict = self::scanVerdict($verifier->reject, $verifierResult->output, $attemptsUsed, $verifier->rejectMinOccurrences);
        } while ($verdict['kind'] === self::VERDICT_REJECTED && $attemptsUsed < $maxAttempts);

        // A pattern that reaches the scan unable to compile (only possible
        // through a hand-built WorkflowTask — TaskBuilder::reject() refuses
        // such patterns at set time) fails CLOSED: a rule that never ran must
        // not read as a clean verdict.
        if ($verdict !== null && $verdict['kind'] === self::VERDICT_INVALID) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                output: $verifierResult->output,
                error: $verdict['reason'],
                agents: [$taskResult, ...$verifierAttempts],
                startedAt: $taskResult->startedAt ?? $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // The verifier asked a human. Same failure channel, one deliberate
        // mechanical difference: the verdict loop exits after THIS dispatch
        // (the while-condition continues only on VERDICT_REJECTED), so no
        // retry budget is consumed and nothing re-dispatches. The question
        // text rides StageResult->output, which the run records into its
        // context before checking for failure — so an escalated question
        // survives verbatim into the pause record a human will read.
        if ($verdict !== null && $verdict['kind'] === self::VERDICT_ESCALATED) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                output: $verifierResult->output,
                error: $verdict['reason'],
                agents: [$taskResult, ...$verifierAttempts],
                startedAt: $taskResult->startedAt ?? $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // Verifier mechanically failed, timed out or was stopped — the existing path, with
        // the task's agent kept on the result (it ran, its spend is real) and
        // now every verifier attempt's spend kept too.
        if ($verifierResult->status !== AgentStatus::Completed) {
            $failed = $this->buildStageResult($stageName, $verifierResult, $stageStartedAt);

            return new StageResult(
                stageName: $failed->stageName,
                status: $failed->status,
                output: $failed->output,
                error: $failed->error,
                agents: [$taskResult, ...$verifierAttempts],
                startedAt: $taskResult->startedAt ?? $stageStartedAt,
                completedAt: $failed->completedAt,
            );
        }

        // The last scan rejected the verdict and no attempt budget is left —
        // a failure like any other: the run stops, /workflow resume re-runs
        // this stage from scratch.
        if ($verdict !== null && $verdict['kind'] === self::VERDICT_REJECTED) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                output: $verifierResult->output,
                error: $verdict['reason'],
                agents: [$taskResult, ...$verifierAttempts],
                startedAt: $taskResult->startedAt ?? $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // Both succeeded — return combined output
        $combinedOutput = ($taskResult->output ?? '') . "\n" . ($verifierResult->output ?? '');
        $allAgents = [$taskResult, ...$verifierAttempts];

        return new StageResult(
            stageName: $stageName,
            status: WorkflowStatus::Completed,
            output: trim($combinedOutput),
            error: null,
            agents: $allAgents,
            startedAt: $taskResult->startedAt ?? $stageStartedAt,
            completedAt: $verifierResult->completedAt ?? new \DateTimeImmutable(),
        );
    }

    /**
     * P1-4: judge a verification task by a PANEL of independent verifier
     * votes instead of one verifier.
     *
     * All `votes` dispatches run concurrently on one pool, on what is left
     * of the stage budget; they are reserved against `config.maxAgents` as
     * one wave before any of them forks. Vote k interpolates `{{lens}}` as
     * `lenses[k]` when lenses are declared (otherwise the token stays
     * verbatim). Each vote is scanned like a single verifier
     * ({@see scanVerdict()}), and then:
     *
     * - an `ESCALATE:` line in ANY vote outranks everything — the stage
     *   fails for a human, the quorum is not consulted and no retry runs;
     * - a reject pattern that cannot compile fails the stage CLOSED;
     * - a vote REJECTS when its output matches `reject`, and also when it
     *   failed or timed out: a vote that could not attest the claim never
     *   counts toward the quorum;
     * - a vote that was stopped before it was cast is missing: it neither
     *   passes nor rejects and has no row in `$votesOut`, and a cancelled run
     *   that misses one has no verdict, whatever the others said;
     * - the verdict passes iff at least `quorum` votes did not reject.
     *
     * `retries` re-runs the WHOLE panel after a missed quorum (each vote
     * itself is dispatched with no retries of its own); the rejection reason
     * quotes every rejecting vote. `$votesOut` receives the last round's
     * `[{lens, rejected, output|data}]` for `{{<stage>.votes}}` — `data`
     * (the decoded document) when the verifier declares an outputSchema and
     * the vote's output decodes, `output` (its text) otherwise.
     *
     * @param array<array-key, mixed> $verifierContext the task-folded context, `prevResult` set
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @param ?list<array<string, mixed>> $votesOut
     */
    private function runVerifierPanel(
        string $stageName,
        AgentResult $taskResult,
        WorkflowTask $verifier,
        array $verifierContext,
        array &$dispatched,
        ?int $stageTimeout,
        int $stageClock,
        \DateTimeImmutable $stageStartedAt,
        ?array &$votesOut,
    ): StageResult {
        $votes = $verifier->votes;
        $quorum = $verifier->effectiveQuorum();
        $rounds = 1 + ($verifier->retries ?? 0);
        $baseKey = self::resultKey($verifier->name, $stageName . '_verifier');
        $label = static fn (int $k): string => 'vote ' . ($k + 1) . ($verifier->lenses !== null ? ' (' . $verifier->lenses[$k] . ')' : '');
        $allAttempts = [];

        for ($round = 1; $round <= $rounds; $round++) {
            $subAgents = [];
            $resultKeys = [];
            $defaultRequest = null;
            for ($k = 0; $k < $votes; $k++) {
                $voteContext = $verifierContext;
                if ($verifier->lenses !== null) {
                    $voteContext['lens'] = $verifier->lenses[$k];
                }
                $prompt = $this->interpolateContext($verifier->prompt, self::resolveStageInput($voteContext, $verifier->input));
                $agent = $this->stageAgent($verifier, $prompt);
                $defaultRequest ??= new CompleteRequest(
                    model: $agent->model,
                    messages: [['role' => 'user', 'content' => $prompt]],
                    tools: $this->resolveRequestTools($verifier->tools, $agent->disallowedTools),
                    systemPrompt: $this->stageSystemPrompt($agent),
                );
                $subAgent = new SubAgent(
                    id: $stageName . '-vote' . ($k + 1) . '-' . uniqid(getmypid() . '_', true),
                    agent: $agent,
                    task: $prompt,
                    timeout: $this->agentTimeout($verifier->timeout, $stageTimeout),
                    // The panel is the retry unit: `retries` re-runs all of it.
                    maxRetries: 0,
                    stallTimeout: $verifier->stallTimeout ?? 0,
                    stallRestarts: $verifier->restarts,
                    isolation: $verifier->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
                    outputSchema: $verifier->outputSchema,
                    model: $this->stageModel($verifier, $agent),
                    askedModel: $this->stageAskedModel($verifier, $agent),
                    permissionGate: $this->stageGate($verifier),
                    // P1-6: the task's reasoning effort (its own, or its preset's).
                    effort: $verifier->effort,
                    // C6: a declared `tools: []` runs with NO tools, on every executor.
                    toolless: $verifier->declaresNoTools(),
                    step: $this->stepScope->label($stageName, $label($k), $round === 1 ? null : $round, task: $verifier->name),
                );
                $subAgents[] = $subAgent;
                $resultKeys[$subAgent->id] = ['key' => $baseKey . '_' . ($k + 1), 'schema' => $verifier->outputSchema !== null];
            }

            $outcomes = $this->dispatchWave($subAgents, $resultKeys, $defaultRequest, $votes, $stageTimeout, $stageClock, $dispatched);

            $passes = 0;
            $rejections = [];
            $missing = 0;
            $escalation = null;
            $invalid = null;
            $voteRows = [];
            $outputs = [];
            foreach ($outcomes as $k => [$key, $result]) {
                if ($result !== null) {
                    $allAttempts[] = $result;
                }
                $text = $result->output ?? '';
                $outputs[] = $text;
                if ($result === null || $result->status === AgentStatus::Stopped) {
                    $missing++;
                    $rejections[] = $label($k) . ' was cancelled before it produced a result';
                    continue;
                }
                $rejected = true;
                if ($result->status !== AgentStatus::Completed) {
                    $rejections[] = $label($k) . ' ' . ($result->status === AgentStatus::TimedOut ? 'timed out' : 'failed')
                        . ($result->error !== null ? ': ' . self::oneLine($result->error->getMessage()) : '');
                } else {
                    $scan = self::scanVerdict($verifier->reject, $text, 1, $verifier->rejectMinOccurrences);
                    if ($scan['kind'] === self::VERDICT_ESCALATED) {
                        $escalation ??= str_replace('verifier asked', 'verifier ' . $label($k) . ' asked', $scan['reason']);
                        $rejected = false;
                    } elseif ($scan['kind'] === self::VERDICT_INVALID) {
                        $invalid ??= $scan['reason'];
                    } elseif ($scan['kind'] === self::VERDICT_REJECTED) {
                        $rejections[] = $label($k) . ' ' . preg_replace('/^verdict rejected: verifier output /', '', $scan['reason']);
                    } else {
                        $rejected = false;
                    }
                }
                if (!$rejected) {
                    $passes++;
                }
                $row = ['lens' => $verifier->lenses[$k] ?? null, 'rejected' => $rejected];
                $decoded = $verifier->outputSchema !== null ? json_decode($text, true) : null;
                $voteRows[] = is_array($decoded) ? $row + ['data' => $decoded] : $row + ['output' => $text];
            }
            $votesOut = $voteRows;
            $joined = implode("\n", $outputs);
            $settle = fn (WorkflowStatus $status, ?string $error, string $output): StageResult => new StageResult(
                stageName: $stageName,
                status: $status,
                output: $output,
                error: $error,
                agents: [$taskResult, ...$allAttempts],
                startedAt: $taskResult->startedAt ?? $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );

            // A question outranks every verdict and is never retried.
            if ($escalation !== null) {
                return $settle(WorkflowStatus::Failed, $escalation . ($round > 1 ? " [panel round {$round}]" : ''), $joined);
            }
            if ($invalid !== null) {
                return $settle(WorkflowStatus::Failed, $invalid, $joined);
            }
            if ($missing > 0 && $this->isCancelled()) {
                return $settle(WorkflowStatus::Failed, sprintf('the run was cancelled with %d of %d votes given', $votes - $missing, $votes), $joined);
            }
            if ($passes >= $quorum) {
                return $settle(WorkflowStatus::Completed, null, trim(($taskResult->output ?? '') . "\n" . $joined));
            }
            if ($round === $rounds) {
                return $settle(WorkflowStatus::Failed, sprintf(
                    'verdict rejected by the panel: %d of %d votes passed and the quorum is %d; %s%s',
                    $passes,
                    $votes,
                    $quorum,
                    implode('; ', $rejections),
                    $rounds > 1 ? " [failed on all {$rounds} panel rounds]" : '',
                ), $joined);
            }
        }

        // Unreachable: the last round always returns.
        throw new \LogicException('verifier panel settled no round');
    }

    /** A message as one control-free line, whole: an item's failure reason is read, not skimmed. */
    public static function flatLine(string $text): string
    {
        return trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }

    /** A message as one control-free line, clipped like a matched verdict line. */
    private static function oneLine(string $text): string
    {
        $line = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));

        return \SugarCraft\Core\Util\Width::clipCells($line, 160, '...');
    }

    /**
     * One concurrent wave of agents on a fresh pool sized $width, bounded by
     * what is left of the stage budget — the shape a parallel stage
     * dispatches with (stage pool, the shared pool's executor, worker
     * provider, forked executor and retry floor), reserved against
     * `config.maxAgents` as one block before anything forks. Each settled
     * agent is appended to $dispatched in DECLARATION order; the return
     * pairs every declared agent with its result (null: never produced one).
     *
     * @param list<SubAgent> $subAgents
     * @param array<string, array{key: string, schema: bool}> $resultKeys
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @return list<array{0: string, 1: ?AgentResult}>
     */
    private function dispatchWave(array $subAgents, array $resultKeys, CompleteRequest $defaultRequest, ?int $width, ?int $stageTimeout, int $stageClock, array &$dispatched, ?\Closure $grantResolver = null, ?\Closure $systemPromptResolver = null, ?\Closure $onSettled = null, bool $stoppable = false): array
    {
        $pool = new AgentWorkerPool(
            maxConcurrent: $width,
            executor: $this->pool->executor(),
            workerProvider: $this->pool->workerProvider(),
            forkedExecutor: $this->pool->forkedExecutor(),
        );
        $pool = $pool->withMaxRetries($this->pool->maxRetries());
        $pool = $this->dispatching($pool->withTimeBudget($this->remainingBudget($stageTimeout, $stageClock))->withStartCheck($stoppable ? fn (): bool => !$this->stopsBefore() : null));

        $this->reserveAgents(count($subAgents));
        $this->agentObserver?->dispatching($subAgents);

        $results = $this->agentManager !== null
            ? $this->agentManager->executeAll($subAgents, $defaultRequest, $pool, $grantResolver)
            : $pool->executeAll($subAgents, $defaultRequest, $grantResolver, $systemPromptResolver);

        $agentResults = [];
        foreach ($results as $agentResult) {
            $agentResult = $this->givenBeforeCancel($agentResult);
            $agentResults[] = $agentResult;
            $this->noteSettled($agentResult);
            $onSettled?->__invoke($agentResult);
        }
        $this->agentObserver?->dispatched($subAgents);
        $dispatched = [...$dispatched, ...self::recordsInDeclarationOrder($resultKeys, $agentResults)];

        return self::declaredOutcomes($resultKeys, $agentResults);
    }

    /**
     * Run one agent for a sequential, pipeline or verification stage.
     *
     * THROUGH THE MANAGER WHEN THERE IS ONE, as {@see executeParallelStage()}
     * already does: the live-agent pane and the status strip read
     * {@see AgentManager::liveOutputs()}, which only sees sub-agents the
     * manager dispatched. A stage run straight on the pool was invisible there
     * however much it streamed — so only parallel stages ever painted a tile.
     * Refusals propagate exactly as they do for a parallel stage.
     *
     * $pool is {@see stagePool()}'s budgeted clone of the shared pool, never
     * the shared pool itself, so the stage's remaining time bounds this
     * dispatch (WF-1).
     */
    private function dispatchOne(SubAgent $subAgent, CompleteRequest $request, AgentWorkerPool $pool): AgentResult
    {
        $this->reserveAgents(1);
        $this->agentObserver?->dispatching([$subAgent]);

        if ($this->agentManager === null) {
            // P1-2: inside a map stage every dispatch takes the pool's batch
            // door, the one whose startAgent() lets an injected
            // ForksAskFreeAgents executor fork an ask-free agent — so item
            // chains really overlap on the Workflow tool path, where the
            // single-agent door would run each one inline.
            if (!$this->batchDispatch) {
                return $this->givenBeforeCancel($pool->executeOne($subAgent, $request));
            }
            foreach ($pool->executeAll([$subAgent], $request) as $result) {
                return $this->givenBeforeCancel($result);
            }

            return new AgentResult(
                agentId: $subAgent->id,
                status: AgentStatus::Stopped,
                error: new \RuntimeException('cancelled before it produced a result'),
                completedAt: new \DateTimeImmutable(),
            );
        }

        foreach ($this->agentManager->executeAll([$subAgent], $request, $pool) as $result) {
            return $this->givenBeforeCancel($result);
        }

        return new AgentResult(
            agentId: $subAgent->id,
            status: AgentStatus::Stopped,
            error: new \RuntimeException('cancelled before it produced a result'),
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * P0-3 `config.maxAgents`: count $n dispatches against the run-wide
     * ceiling BEFORE any of them forks, or refuse them all. The throw lands
     * through the stage loop's catch as that stage's failure, so a stage
     * past the backstop dispatches nothing and the run stops there.
     *
     * @throws \RuntimeException "agent ceiling reached (N)" when $n more would cross it.
     */
    private function reserveAgents(int $n): void
    {
        // P1-7: the token/cost ceiling first — a dispatch that would START
        // past it does not start. The throw lands as this stage's failure,
        // and the stage loop turns a budget stop into a pause.
        $refusal = $this->budgetRefusal();
        if ($refusal !== null) {
            $this->budgetStop ??= $refusal;
            $this->announceOnce('budget', $refusal . '; the run is paused before this dispatch');

            throw new BudgetExhaustedException($refusal . '; the run is paused: raise the ceiling (config.maxTokens / config.maxCost, or the run\'s token budget) and resume');
        }

        if ($this->agentCeiling !== null && $this->agentsDispatched + $n > $this->agentCeiling) {
            $this->announceOnce('ceiling', sprintf(
                'agent ceiling reached (%d): %d agent%s dispatched and a stage needed %d more',
                $this->agentCeiling,
                $this->agentsDispatched,
                $this->agentsDispatched === 1 ? '' : 's',
                $n,
            ));
            $this->agentCeilingHit = true;
            throw new AgentCeilingReachedException(sprintf(
                'agent ceiling reached (%d): this run has dispatched %d agent%s and this stage needs %d more; '
                . 'raise config.maxAgents or narrow the fan-out',
                $this->agentCeiling,
                $this->agentsDispatched,
                $this->agentsDispatched === 1 ? '' : 's',
                $n,
            ));
        }

        $this->agentsDispatched += $n;
    }

    /**
     * P2-2: record one announcement and stream it to the sink (if any). The
     * sink is observe-only: whatever it throws is swallowed.
     */
    private function announce(string $line, string $kind, ?string $stage): void
    {
        $this->announcements[] = $line;
        $this->agentObserver?->announced($line, $kind, $stage);
        if ($this->announcementSink === null) {
            return;
        }

        try {
            ($this->announcementSink)($line, ['kind' => $kind, 'stage' => $stage, 'workflowId' => $this->announceRunId]);
        } catch (\Throwable) {
            // An announcement is narration; a broken listener never breaks the run.
        }
    }

    /** P2-2: a mandatory engine notice made at most once per run per $kind (a refusal can repeat across items/rounds). */
    private function announceOnce(string $kind, string $message): void
    {
        if (isset($this->announcedOnce[$kind])) {
            return;
        }
        $this->announcedOnce[$kind] = true;
        $stage = $this->announceStage;
        $this->announce($stage === null ? $message : "Stage '{$stage}': {$message}", $kind, $stage);
    }

    /**
     * P2-2 (no silent caps): a `from.max` that cut the list always says so.
     *
     * @param array{matched: int, dropped: list<string>} $expansion
     */
    private function announceTruncation(string $stageName, array $expansion, string $unit): void
    {
        $dropped = $expansion['dropped'] ?? [];
        if (!is_array($dropped) || $dropped === []) {
            return;
        }
        $matched = (int) ($expansion['matched'] ?? 0);
        $this->announce(sprintf(
            "Stage '%s': from.max kept %d of %d %s; %d dropped (listed in the stage output)",
            $stageName,
            $matched - count($dropped),
            $matched,
            $unit,
            count($dropped),
        ), 'truncation', $stageName);
    }

    /**
     * P2-2: a `minSuccess` stage's casualties always announce, met or not.
     *
     * @param list<array{0: string, 1: string}> $casualties
     * @param array{count?: int, percent?: int} $minSuccess
     */
    private function announceCasualties(string $stageName, array $casualties, int $total, int $required, array $minSuccess, string $unit): void
    {
        $names = array_map(static fn (array $c): string => self::flatLine("{$c[0]} ({$c[1]})"), array_slice($casualties, 0, 10));
        $more = count($casualties) - count($names);
        $this->announce(sprintf(
            "Stage '%s': %d of %d %s failed, minSuccess %s %s; failed: %s%s",
            $stageName,
            count($casualties),
            $total,
            $unit,
            WorkflowBuilder::minSuccessLabel($minSuccess),
            $total - count($casualties) >= $required ? 'met' : 'not met',
            implode(', ', $names),
            $more > 0 ? ", +{$more} more" : '',
        ), 'casualties', $stageName);
    }

    /**
     * A resumed item goes on at the step it was in, but not one that was
     * changed since: what was done for the old one says nothing of it.
     *
     * @param array<int, list<string>> $over {@see MapItemLedger::startedOver()}
     * @param list<?string> $keys
     * @return array<int, string> the note for the row of each
     */
    private function announceStartedOver(string $stageName, array $over, array $keys): array
    {
        if ($over === []) {
            return [];
        }
        $names = [];
        foreach (array_slice($over, 0, 10, true) as $i => $steps) {
            $names[] = ($keys[$i] ?? $stageName . '_' . ($i + 1)) . ' (' . implode(', ', $steps) . ')';
        }
        $this->announce(sprintf(
            "Stage '%s': %d unfinished item%s changed since the run stopped and start%s over; the steps done before run again: %s%s",
            $stageName,
            count($over),
            count($over) === 1 ? ' was' : 's were',
            count($over) === 1 ? 's' : '',
            self::flatLine(implode('; ', $names)),
            count($over) > count($names) ? '; +' . (count($over) - count($names)) . ' more' : '',
        ), 'started-over', $stageName);

        return array_map(static fn (array $steps): string => 'started over: the item was changed after the run had stopped in it; done for the old one: ' . implode(', ', $steps), $over);
    }

    /**
     * An item goes on when an `optional` step of it fails, or some agents of a
     * step with `minSuccess`; the run says so.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param list<?string> $keys
     */
    private function announceItemLosses(string $stageName, array $rows, array $keys): void
    {
        $failed = [];
        $lost = [];
        foreach ($rows as $i => $row) {
            foreach (is_array($row['steps'] ?? null) ? $row['steps'] : [] as $step => $said) {
                $item = $keys[$i] ?? $stageName . '_' . ($i + 1);
                if (MapItemLedger::isTolerated($said)) {
                    $failed[$step][] = "{$item} ({$said['error']})";
                } elseif (is_array($said) && ($said['status'] ?? null) === 'completed' && is_array($said['agents'] ?? null)) {
                    $gone = array_keys(array_filter($said['agents'], static fn (mixed $state): bool => $state !== 'completed'));
                    if ($gone !== []) {
                        $lost[$step][] = $item . ' (' . implode(', ', $gone) . ')';
                    }
                }
            }
        }
        foreach ($lost as $step => $items) {
            $this->announce(sprintf(
                "Stage '%s': the step '%s' lost agents in %d of %d items and went on with the others, as its minSuccess allows: %s%s",
                $stageName,
                $step,
                count($items),
                count($rows),
                self::flatLine(implode('; ', array_slice($items, 0, 10))),
                count($items) > 10 ? '; +' . (count($items) - 10) . ' more' : '',
            ), 'casualties', $stageName);
        }
        foreach ($failed as $step => $items) {
            $this->announce(sprintf(
                "Stage '%s': the optional step '%s' failed for %d of %d items, which went on without it: %s%s",
                $stageName,
                $step,
                count($items),
                count($rows),
                self::flatLine(implode(', ', array_slice($items, 0, 10))),
                count($items) > 10 ? ', +' . (count($items) - 10) . ' more' : '',
            ), 'optional', $stageName);
        }
    }

    /**
     * P1-7: why the next dispatch may not start — "budget exhausted (spent X
     * of Y tokens|USD)" — or null when it may. $pendingTokens/$pendingCost is
     * spend not yet folded into the run's total (a failed attempt a retry
     * would follow). Spent AT or past a ceiling refuses.
     */
    private function budgetRefusal(int $pendingTokens = 0, float $pendingCost = 0.0): ?string
    {
        $tokens = $this->spentTokens + $pendingTokens;
        if ($this->tokenCeiling !== null && $tokens >= $this->tokenCeiling) {
            $kept = (int) $this->budget['tokens'] - $this->tokenCeiling;

            return sprintf('budget exhausted (spent %d of %d tokens%s)', $tokens, $this->tokenCeiling, $kept > 0 ? "; {$kept} more are kept for the closing stages" : '');
        }

        $cost = $this->spentCost + $pendingCost;
        if ($this->costCeiling !== null && $cost >= $this->costCeiling) {
            $kept = (float) $this->budget['cost'] - $this->costCeiling;

            return sprintf('budget exhausted (spent %s of %s USD%s)', self::usd($cost), self::usd($this->costCeiling), $kept > 0.0 ? '; ' . self::usd($kept) . ' more are kept for the closing stages' : '');
        }

        return null;
    }

    /** P1-7: a USD figure with at least two and at most four decimals. */
    private static function usd(float $amount): string
    {
        $text = rtrim(sprintf('%.4F', $amount), '0');
        $decimals = strlen($text) - (int) strpos($text, '.') - 1;

        return $decimals < 2 ? sprintf('%.2F', $amount) : $text;
    }

    /** P1-7: the tighter of two optional token ceilings. */
    private static function tighterCeiling(?int $a, ?int $b): ?int
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }

    /**
     * P1-7: tokens still spendable under the run's ceiling, or null when the
     * run has no token ceiling. Never negative.
     */
    private function budgetRemaining(): ?int
    {
        return $this->tokenCeiling === null ? null : max(0, $this->tokenCeiling - $this->spentTokens);
    }

    /**
     * P1-7: $context with `@budgetRemaining` set when the run has a token
     * ceiling — what a loop's `until: {budgetBelow: N}` reads. Only the copy
     * handed to the condition carries it; the run context (and so the pause
     * record) never does.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private function withBudgetRemaining(array $context): array
    {
        $remaining = $this->budgetRemaining();
        if ($remaining !== null) {
            $context[StageCondition::BUDGET_REMAINING_CONTEXT_KEY] = $remaining;
        }

        return $context;
    }

    /**
     * C4: the per-agent grant resolver a stage hands the pool — each SubAgent
     * gets the grant ITS task declared, never a sibling's. A member missing
     * from the map is a wiring bug and refuses rather than running on
     * nobody's (or somebody else's) grant.
     *
     * @param array<string, ?list<Tool>> $grants SubAgent id => resolved grant
     * @return \Closure(SubAgent): ?list<Tool>
     */
    private static function grantResolver(array $grants): \Closure
    {
        return static function (SubAgent $agent) use ($grants): ?array {
            if (!array_key_exists($agent->id, $grants)) {
                throw new \RuntimeException(sprintf(
                    'SubAgent "%s" reached the stage pool without its own resolved tool grant; it is not run on a sibling\'s.',
                    $agent->id,
                ));
            }

            return $grants[$agent->id];
        };
    }

    /**
     * The shared pool, bounded by what is left of a stage's budget.
     *
     * AUDIT WF-1: `config.timeout` (Workflow::$timeout) is documented as the
     * per-stage timeout, and nothing read it — a stage had no wall-clock bound
     * at all. The remainder rather than the whole figure, so a pipeline's or a
     * verification stage's later steps get what the earlier ones left: the
     * bound is on the STAGE, and N steps each allowed the full figure would
     * let it run N times over. A budget that is already spent makes the pool
     * settle the next agent TimedOut without starting it.
     */
    private function stagePool(?int $stageTimeout, int $stageClock): AgentWorkerPool
    {
        return $this->dispatching($this->pool->withTimeBudget($this->remainingBudget($stageTimeout, $stageClock)));
    }

    /**
     * Seconds left of $stageTimeout since the hrtime(true) reading
     * $stageClock; null when the stage has no budget, which
     * {@see AgentWorkerPool::withTimeBudget()} reads as unbounded.
     */
    private function remainingBudget(?int $stageTimeout, int $stageClock): ?float
    {
        return $this->withinClosingTime($stageTimeout === null ? null : $stageTimeout - (hrtime(true) - $stageClock) / 1_000_000_000);
    }

    /** $seconds, or what the closing stages of a cancelled run have left when that is less. */
    private function withinClosingTime(?float $seconds): ?float
    {
        return $this->closingTime === null ? $seconds : min($seconds ?? \INF, $this->closingTime->secondsLeft());
    }

    /**
     * The model one stage agent dials: the task's `model:` (its own, or its
     * preset's) through the same ladder every door consults, decided HERE in
     * the parent so a fallback is announced once per asked name per run —
     * a 40-item map whose preset says `sonnet` makes one notice, not forty.
     * A name the session cannot serve runs on the session's model (null);
     * nothing refuses on model grounds. Without an engine-backed executor
     * there is nothing to judge against, and the ask rides through as is.
     */
    private function stageModel(WorkflowTask $task, Agent $agent): ?string
    {
        if ($task->model === null) {
            return null;
        }
        $decision = $this->stageDecision($task, $agent);
        if ($decision === null) {
            // No engine here to judge against (a process pool): the name is
            // still dialed through modelAliases, and an unmapped tier name or
            // `inherit` leaves the worker on its own default model.
            $this->modelAliases ??= ModelAliases::current();
            $dialed = $this->modelAliases->dialed($task->model);
            $notice = $this->modelAliases->tierNotice($task->model, self::stageOrigin($task));
            if ($notice !== null) {
                $this->announceOnce('model_fallback:' . strtolower(trim($task->model)), $notice);
            } elseif ($dialed !== null && $dialed !== trim($task->model)) {
                $this->announceAlias($task->model, $dialed);
            }

            return $dialed;
        }

        if ($decision->aliased() && !$decision->fellBack()) {
            $this->announceAlias($decision->asked, (string) ($decision->pin ?? $decision->via));
        }

        if ($decision->fellBack()) {
            $engine = $this->stageEngine();
            $this->announceOnce('model_fallback:' . strtolower($decision->asked), \SugarCraft\Code\Lang::t(
                $decision->via === null ? 'workflows.model_fallback' : 'workflows.model_fallback_mapped',
                [
                    'asked' => $decision->asked,
                    'origin' => $decision->origin,
                    'reason' => (string) $decision->why(),
                    'model' => $engine === null ? '' : ($engine->servedModel() ?? $engine->model()),
                ],
            ));
        }

        return $decision->pin;
    }

    /**
     * The model name the stage spoke, when the ladder answers it with another
     * model (a `modelAliases` target, or the session's own on a fallback);
     * '' when the spoken name is what runs. The stage's row pairs the two,
     * as a delegation's does.
     */
    private function stageAskedModel(WorkflowTask $task, Agent $agent): string
    {
        $decision = $task->model === null ? null : $this->stageDecision($task, $agent);
        $engine = $this->stageEngine();
        if ($decision === null && $task->model !== null) {
            $this->modelAliases ??= ModelAliases::current();

            return $this->modelAliases->dialed($task->model) !== trim($task->model) ? trim($task->model) : '';
        }
        if ($decision === null || $engine === null || $decision->asked === '') {
            return '';
        }

        return $decision->asked !== ($decision->pin ?? $engine->model()) ? $decision->asked : '';
    }

    /**
     * The ladder's decision for a stage's `model:`, or null when there is no
     * engine executor here to judge it against (the ask is then kept as is).
     */
    private function stageDecision(WorkflowTask $task, Agent $agent): ?\SugarCraft\Code\Agents\ModelDecision
    {
        $executor = $this->pool->executor() ?? $this->pool->forkedExecutor();
        if ($task->model === null || !$executor instanceof EngineExecutor || $executor->engine() === null) {
            return null;
        }

        $this->modelAliases ??= ModelAliases::current();

        return $executor->modelDecision($agent, $task->model, $this->modelAliases, $this->stageOrigin($task));
    }

    /** Where a stage's `model:` came from, as the notices name it. */
    private function stageOrigin(WorkflowTask $task): string
    {
        $preset = $this->presetOf($task);

        return $preset !== null && $preset->model !== null && trim($preset->model) === trim((string) $task->model)
            ? sprintf('preset "%s"', $task->preset)
            : sprintf('task "%s"', $task->name ?? $task->agentType);
    }

    /**
     * The quiet line a modelAliases substitution leaves on the run, once per
     * spoken name, the stage twin of a delegation's trail line: the stage
     * runs on another model than the one it names, and that is never hidden.
     */
    private function announceAlias(string $asked, string $model): void
    {
        $this->announceOnce('model_alias:' . strtolower(trim($asked)), \SugarCraft\Code\Lang::t('agents.trail.model_alias', [
            'model' => $model,
            'asked' => trim($asked),
        ]));
    }

    /** The engine the stage ladder judges against, or null when none is bound. */
    private function stageEngine(): ?\SugarCraft\Code\Backend\EngineBackend
    {
        $executor = $this->pool->executor() ?? $this->pool->forkedExecutor();

        return $executor instanceof EngineExecutor ? $executor->engine() : null;
    }

    /**
     * The wall-clock bound one stage agent carries, in seconds, 0 for none:
     * the task's own `timeout` (a preset's is merged into it), else the
     * stage budget, else `subagentTimeoutSeconds`. An agent carries no
     * default timeout, so with none of the three it runs unbounded.
     */
    private function agentTimeout(?int $taskTimeout, ?int $stageTimeout): int
    {
        return $taskTimeout ?? $stageTimeout ?? \SugarCraft\Code\Agents\AgentLimits::timeoutSeconds() ?? 0;
    }

    /**
     * Execute a 'parallel' type stage and return its StageResult.
     *
     * Builds SubAgents from all tasks in the stage, then runs them concurrently
     * via AgentWorkerPool::executeAll(). The workflow's maxConcurrent setting
     * controls how many agents run at once ({@see concurrencyFor()}): unset
     * runs the CPU-derived default width, an explicit 0 runs them all (P0-3).
     *
     * This method is part of the parallel() primitive implementation which spans
     * five files:
     *   - WorkflowEngine.php: executeParallelStage() orchestrates the parallel run
     *   - WorkflowBuilder.php: parallel() registers the stage; stopOnFirstFailure() configures it
     *   - Workflow.php: $stopOnFirstFailure property gates fail-fast behavior
     *   - WorkflowRegistry.php: parseStages() recognizes 'parallel' type stages
     *   - AgentWorkerPool.php: executeAll() runs agents concurrently; withStopOnFirstFailure() enables early termination
     *
     * Each agent's result is named by its task name, falling back to
     * `<stage>_<n>` (1-based, in declaration order), and is recorded in
     * DECLARATION order whatever order the agents finished in. An agent the
     * pool cancelled before it produced a result (stopOnFirstFailure) records
     * nothing.
     *
     * @param array    $stage   Stage array from Workflow::$stages.
     * @param array    $context Current workflow context for interpolation.
     * @param Workflow $workflow The workflow definition (provides maxConcurrent, stopOnFirstFailure).
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched Out: one entry per agent that settled.
     * @param ?array<array-key, mixed> $waveLedger C8 in/out: the live run's
     *     dynamic-wave record, keyed by stage name (a numeric-string stage name
     *     takes its native int key — PHP casts array keys, so the map is
     *     array-key-keyed by construction). A first expansion writes
     *     its MATERIALIZED list here (so pause writers persist it); a resume
     *     reads the recorded list back. Null means the caller keeps no
     *     ledger — expansion then happens fresh on every call.
     * @param ?list<string> $failedNames P1-3 out: on a `minSuccess:` stage,
     *     the result names of every casualty in declaration order (empty when
     *     none failed); untouched on a stage without the key.
     * @param ?array<string, mixed> $agentLedger In: a resumed run's stored
     *     ledger. Out: this pass's, for the pause writers ({@see ParallelAgentLedger}).
     * @return StageResult
     */
    private function executeParallelStage(array $stage, array $context, Workflow $workflow, array &$dispatched, ?array &$waveLedger = null, ?array &$failedNames = null, ?array &$agentLedger = null, int $stageIndex = 0, int $round = 1): StageResult
    {
        $stageName = $stage['name'] ?? 'unknown';
        $stageStartedAt = new \DateTimeImmutable();
        $stageClock = hrtime(true);

        $tasks = $stage['tasks'] ?? [];
        if (empty($tasks)) {
            return new StageResult(
                stageName: $stageName,
                status: WorkflowStatus::Failed,
                error: "Stage '{$stageName}' has no tasks",
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            );
        }

        // C8: a "from:" parallel stage swaps its single template task for a
        // runtime fan-out, expanded ONCE here at stage entry — a glob against
        // the workflow's environment root (C8), or a list read from a prior
        // stage's typed row or the run context (P1-1). The pause record keeps
        // the MATERIALIZED list — a resume replays that recorded list and
        // never re-derives it, because files or rows that changed mid-run
        // must fail the resume loudly rather than silently fork different
        // work from what was paused.
        $dynamic = isset($stage['from']);
        $chunk = null;
        // P0-3: the `[from: kept N of M …]` record an explicit `max:` leaves
        // on the stage output — a header line above it and the dropped list
        // below it; both empty when nothing was truncated.
        $fromNotice = ['', ''];
        // P1-1: the item each fanned-out task interpolates as {{item}},
        // parallel to $tasks (a glob item is its path).
        $itemValues = [];
        $isGlob = false;
        if ($dynamic) {
            $template = $tasks[0] ?? null;
            if (count($tasks) !== 1 || !$template instanceof WorkflowTask) {
                return new StageResult(
                    stageName: $stageName,
                    status: WorkflowStatus::Failed,
                    error: "Stage '{$stageName}' carries a from: fan-out without its single template task",
                    startedAt: $stageStartedAt,
                    completedAt: new \DateTimeImmutable(),
                );
            }

            $from = $stage['from'];
            $isGlob = isset($from['glob']);
            if ($isGlob) {
                $globbed = $this->expandGlobSource($stageName, $from, $waveLedger, $stageStartedAt);
                if ($globbed instanceof StageResult) {
                    return $globbed;
                }
                ['items' => $itemValues, 'names' => $names, 'paths' => $paths, 'chunk' => $chunk, 'notice' => $fromNotice] = $globbed;
                $this->announceTruncation($stageName, $globbed, 'files');

                if ($paths === []) {
                    return new StageResult(
                        stageName: $stageName,
                        status: WorkflowStatus::Failed,
                        error: "Stage '{$stageName}' expanded no files from \"{$from['glob']}\"",
                        startedAt: $stageStartedAt,
                        completedAt: new \DateTimeImmutable(),
                    );
                }
            } else {
                $expansion = $this->expandFromData($stageName, $from, $context, $waveLedger, $stageStartedAt);
                if ($expansion instanceof StageResult) {
                    return $expansion;
                }
                ['items' => $itemValues, 'names' => $names, 'chunk' => $chunk, 'notice' => $fromNotice] = $expansion;
                $this->announceTruncation($stageName, $expansion, 'items');

                // P1-1: an empty data list is "nothing to do", not a typo the
                // way an empty glob is — the stage completes with no agents
                // and an empty output, so a find → verify chain whose finder
                // found nothing flows on.
                if ($itemValues === []) {
                    if (is_array($stage['minSuccess'] ?? null)) {
                        $failedNames = [];
                    }

                    return new StageResult(
                        stageName: $stageName,
                        status: WorkflowStatus::Completed,
                        output: $fromNotice[0] . $fromNotice[1],
                        startedAt: $stageStartedAt,
                        completedAt: new \DateTimeImmutable(),
                    );
                }
            }

            // Every template field rides each item's task — the fan-out
            // used to drop stallTimeout, restarts and input on the floor.
            $tasks = array_map(
                static fn (?string $name): WorkflowTask => $template->with(['name' => $name]),
                $names,
            );
        }

        // Every task's declaration is checked before this method builds
        // anything. The reason is NOT that a refusal mid-loop could fork the
        // first two agents and then refuse the third: the build loop below
        // creates SubAgents only, and not one of them is dispatched until
        // executeAll() is reached, so a check inside it would fork nothing
        // either. The reason is symmetry with the other three stage types and
        // with firstDeclarationRefusal() -- one place per executor where the
        // whole stage's declaration is settled, ahead of any of its work, so
        // "refused stages dispatch nothing" holds for a caller that reaches
        // this method directly rather than through runFromWorkflow().
        foreach ($tasks as $task) {
            if ($task instanceof WorkflowTask) {
                $this->refuseDeniedTools($task, "Parallel stage '{$stageName}'");
            }
        }

        // Build a SubAgent for each task.  A $defaultRequest is created from the first
        // task to supply tools/systemPrompt for the pool, but AgentWorkerPool::executeAll()
        // builds a per-agent CompleteRequest using each agent's own task field, so
        // parallel stages with non-identical prompts work correctly.
        /** @var WorkflowTask $firstTask */
        $firstTask = $tasks[0];
        // C8: a fanned-out item interpolates against its own {{path}}; the
        // static spelling keeps the workflow context exactly as it was. Note
        // the array-plus direction: a context that already defines 'path'
        // wins, so an author-set path variable shadows the item's own path.
        $firstContext = $dynamic ? self::fanOutItemContext($context, $isGlob, $firstTask->name, $itemValues, 0) : $context;
        $firstInterpolated = $this->interpolateContext($firstTask->prompt, self::resolveStageInput($firstContext, $firstTask->input));

        $firstAgent = $this->stageAgent($firstTask, $firstInterpolated);

        $defaultRequest = new CompleteRequest(
            model: $firstAgent->model,
            messages: [
                ['role' => 'user', 'content' => $firstInterpolated],
            ],
            tools: $this->resolveRequestTools($firstTask->tools, $firstAgent->disallowedTools),
            systemPrompt: $this->stageSystemPrompt($firstAgent, $environment = $this->environmentPrompt($firstAgent)),
        );
        /** @var array<string, string> $agentPrompts P1-6: SubAgent id => its own system prompt (preset bodies differ per agent) */
        $agentPrompts = [];
        $anyPresetBody = false;

        $subAgents = [];
        /** @var array<string, ?list<Tool>> $agentGrants SubAgent id => that agent's OWN resolved grant (C4) */
        $agentGrants = [];
        /** @var array<string, array{key: string, schema: bool}> $resultKeys SubAgent id => result name + schema flag, in declaration order */
        $resultKeys = [];
        /** @var list<string> $asked what each agent is asked, in declaration order */
        $asked = [];
        $agentIndex = 0;
        foreach ($tasks as $task) {
            /** @var WorkflowTask $task */
            $agentIndex++;

            // C8: on a glob fan-out, {{path}} names the item; P1-1: every
            // fan-out item also carries {{item}}/{{index}}. Static stages
            // keep the workflow context exactly as it was.
            $itemContext = $dynamic
                ? self::fanOutItemContext($context, $isGlob, $task->name, $itemValues, $agentIndex - 1)
                : $context;

            $interpolatedPrompt = $this->interpolateContext($task->prompt, self::resolveStageInput($itemContext, $task->input));

            $agent = $this->stageAgent($task, $interpolatedPrompt);

            // C4 (wf-impl): EACH agent's own grant. resolveRequestTools() is
            // still the fail-loud gate on names the registry cannot type, run
            // for every task here at build time, before anything dispatches.
            // Its result is no longer discarded: the pool used to hand every
            // agent of the stage the FIRST task's list ($defaultRequest's),
            // so an agent declared `[Read]` beside a `[Read, Bash]` sibling
            // was put on the wire with Bash (and the reverse got none). The
            // map below is handed to the pool as its per-agent resolver.
            $agentGrant = $this->resolveRequestTools($task->tools, $agent->disallowedTools);

            $subAgent = new SubAgent(
                id: $stageName . '-' . $agentIndex . '-' . uniqid(getmypid() . '_', true),
                agent: $agent,
                task: $interpolatedPrompt,
                timeout: $this->agentTimeout($task->timeout, $workflow->timeout),
                maxRetries: $task->retries ?? 0,
                stallTimeout: $task->stallTimeout ?? 0,
                stallRestarts: $task->restarts,
                isolation: $task->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
                outputSchema: $task->outputSchema,
                // The per-stage model, resolved here so a fallback is announced once per run.
                model: $this->stageModel($task, $agent),
                askedModel: $this->stageAskedModel($task, $agent),
                permissionGate: $this->stageGate($task),
                // P1-6: the task's reasoning effort (its own, or its preset's).
                effort: $task->effort,
                // C6: a declared `tools: []` runs with NO tools, on every executor.
                toolless: $task->declaresNoTools(),
                step: $dynamic
                    ? $this->stepScope->itemLabel($stageName, $itemValues[$agentIndex - 1] ?? null, $task->name, $agentIndex - 1)
                    : $this->stepScope->label($stageName, count($tasks) > 1 ? 'task ' . $agentIndex : '', task: $task->name),
            );
            $subAgents[] = $subAgent;
            $asked[] = ParallelAgentLedger::identity($task, $interpolatedPrompt);
            $agentGrants[$subAgent->id] = $agentGrant;
            $agentPrompts[$subAgent->id] = $this->stageSystemPrompt($agent, $environment);
            $anyPresetBody = $anyPresetBody || $agent->prompt !== '';
            $resultKeys[$subAgent->id] = [
                'key' => self::resultKey($task->name, $stageName . '_' . $agentIndex),
                'schema' => $task->outputSchema !== null,
            ];
        }

        // Create a fresh pool scoped to this parallel stage so that workflow-level
        // settings (maxConcurrent, stopOnFirstFailure) do not mutate the shared
        // $this->pool instance. The pool's executor is preserved from $this->pool
        // via executor() so that custom executors (e.g., test mocks) are honoured.
        //
        // workerProvider() is carried across for the same reason and was NOT,
        // until this line existed. executor() is null for a pool that builds
        // its own executor, so a stage pool reconstructed from one silently
        // reverted to a default executor with no provider — and a default
        // executor without a provider REFUSES rather than answering
        // (ProcessExecutor::createLiveWorkerScript()). The failure shape was a
        // workflow whose sequential stages consulted a model and whose parallel
        // stages did not, with nothing logged to say so.
        // forkedExecutor() is carried for exactly the reason workerProvider()
        // is: it is pool state getExecutor() cannot answer for (that one reports
        // the SYNCHRONOUS custom executor), so a stage pool rebuilt without it
        // drops back to a self-built worker and the caller's choice of worker
        // silently applies to sequential stages only.
        // C8: "chunk" caps this stage's in-flight window — a ceiling, never
        // a floor: it can narrow the workflow width, never widen it.
        // P0-3: the workflow width is resolved once — explicit, explicit 0
        // (no cap, null here), or the CPU-derived default when unset.
        $width = $this->concurrencyFor($workflow);
        $concurrency = $dynamic && $chunk !== null
            ? ($width === null ? $chunk : min($width, $chunk))
            : $width;

        $pool = new AgentWorkerPool(
            maxConcurrent: $concurrency,
            executor: $this->pool->executor(),
            workerProvider: $this->pool->workerProvider(),
            forkedExecutor: $this->pool->forkedExecutor(),
        );
        // P1-3: a `minSuccess:` stage is exempt from stopOnFirstFailure —
        // cancelling every sibling on the first casualty would defeat the
        // tolerance the stage itself declares.
        $minSuccess = is_array($stage['minSuccess'] ?? null) ? $stage['minSuccess'] : null;
        if ($workflow->stopOnFirstFailure && $minSuccess === null) {
            $pool = $pool->withStopOnFirstFailure(true);
        }
        // The retry floor is pool state the constructor cannot carry, like
        // the two accessors above (audit WF-1(b)); each task's own `retries`
        // rides on its SubAgent.
        $pool = $pool->withMaxRetries($this->pool->maxRetries());
        // WF-1: the stage's budget bounds the whole fan-out, queue time
        // included — see stagePool() for why it is the remainder.
        $pool = $this->dispatching($pool->withTimeBudget($this->remainingBudget($workflow->timeout, $stageClock))->withStartCheck(fn (): bool => !$this->stopsBefore()));

        // A resumed stage runs the agents that have no result yet.
        $agentLedger = MapItemLedger::seed($agentLedger, $stageName, $stageIndex, $round, ParallelAgentLedger::FAN_OUT, $asked);
        $agentResults = [];
        $pending = [];
        /** @var array<string, int> $places SubAgent id => its index */
        $places = [];
        foreach ($subAgents as $index => $subAgent) {
            $places[$subAgent->id] = $index;
            $row = $agentLedger['items'][$index] ?? null;
            if ($row === null) {
                $pending[] = $subAgent;
            } else {
                $agentResults[] = ParallelAgentLedger::result($subAgent->id, $row);
            }
        }

        // Route the stage pool through the AgentManager when one is attached:
        // the manager registers each SubAgent and mirrors per-result usage back
        // onto it, which is what makes its elapsed/token/cost accessors (and so
        // the live agent status line) report real work for workflow-spawned
        // agents instead of zeros (section 5 E6). Exactly one of
        // the two paths runs -- the manager accumulates with `+=`, so iterating
        // the pool as well would double-count this stage's usage.
        // P0-3: the whole wave is reserved against config.maxAgents before
        // any of it forks — a wave that would cross the ceiling forks none.
        if ($pending !== []) {
            $this->reserveAgents(count($pending));
            if ($dynamic) {
                $this->agentObserver?->fanningOut($this->stepScope->within(), $stageName, array_map(static fn (int $i, WorkflowTask $task): ?string => StepLabel::itemName($itemValues[$i] ?? null, $task->name), array_keys($tasks), $tasks));
            }
            $this->agentObserver?->dispatching($pending);
        }

        // C4: every agent runs on its OWN declared grant — on the pool path
        // directly, and on the manager path as the fallback a registry-less
        // manager uses (one with a registry resolves the declarations itself).
        $grantResolver = self::grantResolver($agentGrants);
        $results = $pending === [] ? [] : ($this->agentManager !== null
            ? $this->agentManager->executeAll($pending, $defaultRequest, $pool, $grantResolver)
            : $pool->executeAll(
                $pending,
                $defaultRequest,
                $grantResolver,
                // P1-6: without a manager to compose them, each agent's own
                // preset body rides its own request; no preset, no resolver.
                $anyPresetBody ? static fn (SubAgent $a): ?string => $agentPrompts[$a->id] ?? null : null,
            ));

        // Collect all results from the generator
        foreach ($results as $agentResult) {
            $agentResult = $this->givenBeforeCancel($agentResult);
            $agentResults[] = $agentResult;
            // M-11 (cc-fix-1111): fold each wave member's self-report so the
            // NEXT stage's render sees whether anything in this wave wrote.
            // Before its row, which carries what the run has spent.
            $this->noteSettled($agentResult);
            $index = $places[$agentResult->agentId] ?? null;
            $row = $index === null ? null : ParallelAgentLedger::row($resultKeys[$agentResult->agentId]['key'], $index, $asked[$index], $agentResult);
            if ($row !== null) {
                $agentLedger['items'][$index] = $row;
                $this->ledgerWriter?->item($index, $row, $this->spentSoFar(), atOnce: true);
                $this->checkpoint('agent-recorded');
            }
        }
        $this->agentObserver?->dispatched($pending);
        $dispatched = [...$dispatched, ...self::recordsInDeclarationOrder($resultKeys, $agentResults)];

        // Build StageResult from all agent results
        $anyFailure = false;
        $allOutputs = [];
        foreach ($agentResults as $ar) {
            if ($ar->status !== AgentStatus::Completed) {
                $anyFailure = true;
            }
            $allOutputs[] = $ar->output ?? '';
        }

        $status = $anyFailure ? WorkflowStatus::Failed : WorkflowStatus::Completed;
        $error = $anyFailure ? self::parallelFailure($stageName, self::declaredOutcomes($resultKeys, $agentResults)) : null;
        $casualtyLine = '';

        // P1-3: judge the stage by its declared tolerance instead of "any
        // failure fails it". Zero casualties leaves every byte as it was.
        if ($minSuccess !== null) {
            $casualties = [];
            foreach (self::declaredOutcomes($resultKeys, $agentResults) as [$key, $outcome]) {
                if ($outcome === null) {
                    $casualties[] = [$key, 'cancelled'];
                } elseif ($outcome->status !== AgentStatus::Completed) {
                    $casualties[] = [$key, $outcome->status->value];
                }
            }
            $failedNames = array_column($casualties, 0);

            if ($casualties !== []) {
                $total = count($subAgents);
                $required = WorkflowBuilder::requiredSuccesses($minSuccess, $total);
                $succeeded = $total - count($casualties);
                $listed = implode(', ', array_map(static fn (array $c): string => "{$c[0]} ({$c[1]})", $casualties));
                $casualtyLine = sprintf("\n[%d of %d agents failed: %s]", count($casualties), $total, $listed);
                $this->announceCasualties($stageName, $casualties, $total, $required, $minSuccess, 'agents');

                if ($succeeded >= $required) {
                    $status = WorkflowStatus::Completed;
                    $error = null;
                } else {
                    $status = WorkflowStatus::Failed;
                    $error = sprintf(
                        'minSuccess %s not met: %d of %d agents succeeded and %d %s needed; failed: %s',
                        WorkflowBuilder::minSuccessLabel($minSuccess),
                        $succeeded,
                        $total,
                        $required,
                        $required === 1 ? 'was' : 'were',
                        $listed,
                    );
                }
            }
        }

        return new StageResult(
            stageName: $stageName,
            status: $status,
            output: $fromNotice[0] . implode("\n", $allOutputs) . $casualtyLine . $fromNotice[1],
            error: $error,
            agents: $agentResults,
            startedAt: $stageStartedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * Why a parallel stage failed: each failed agent by name with its reason,
     * and how many the stop kept from finishing.
     *
     * @param list<array{0: string, 1: ?AgentResult}> $outcomes
     */
    private static function parallelFailure(string $stageName, array $outcomes): string
    {
        $failed = [];
        $cancelled = 0;
        foreach ($outcomes as [$name, $result]) {
            if ($result === null || $result->status === AgentStatus::Stopped) {
                $cancelled++;
            } elseif ($result->status === AgentStatus::Failed || $result->status === AgentStatus::TimedOut) {
                $failed[] = $name . ' (' . self::oneLine($result->error?->getMessage() ?? $result->status->value) . ')';
            }
        }

        if ($failed === []) {
            return sprintf("Parallel stage '%s': %d of %d agents did not come to their end", $stageName, $cancelled, count($outcomes));
        }

        return sprintf("Parallel stage '%s': %d of %d agents failed: %s", $stageName, count($failed), count($outcomes), implode('; ', $failed))
            . ($cancelled > 0 ? sprintf('; %d cancelled', $cancelled) : '');
    }

    /**
     * Run a `type: review-fix` stage or map step: rounds of review (and fix)
     * until clean, through {@see ReviewFixLoop}. Every reviewer, judge and
     * fixer dispatch goes through the engine's own dispatch paths, so the
     * run's agent, token and cost ceilings stop it like any dispatch, and
     * each settled agent lands in $dispatched as it settles: a ceiling that
     * throws mid-loop still bills what ran. On settle $dispatched is replaced
     * by the loop's result document, the stage's typed row.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @param ?array<string, mixed> $resume a recorded {@see ReviewFixState}
     * @param ?\Closure(ReviewFixState): void $onRound
     */
    private function executeReviewFixStage(array $stage, array $context, array &$dispatched, ?int $stageTimeout, ?int $stageClock = null, ?array $resume = null, ?\Closure $onRound = null): StageResult
    {
        $stageName = (string) ($stage['name'] ?? 'unknown');
        $startedAt = new \DateTimeImmutable();
        $stageClock ??= hrtime(true);
        try {
            $spec = ReviewFixSpec::fromStage($stage);
        } catch (\InvalidArgumentException $e) {
            return new StageResult(stageName: $stageName, status: WorkflowStatus::Failed, error: "Review-fix stage '{$stageName}': {$e->getMessage()}", startedAt: $startedAt, completedAt: new \DateTimeImmutable());
        }
        foreach (ReviewFixSpec::stageTasks($stage) as [$slot, $task]) {
            $this->refuseDeniedTools($task, "Review-fix stage '{$stageName}' {$slot}");
        }

        $loop = new ReviewFixLoop(
            reviewWave: function (array $tasks, array $roundContext) use ($stageName, $stageTimeout, $stageClock, &$dispatched): array {
                return $this->dispatchTaskWave($stageName, $stageName . '_review', $tasks, $roundContext, $stageTimeout, $stageClock, $dispatched);
            },
            dispatch: function (WorkflowTask $task, array $roundContext, string $fallback) use ($stageName, $stageTimeout, $stageClock, &$dispatched): array {
                $records = [];
                // The fallback name is "<stage>_judge" or "<stage>_fix".
                $scope = $this->stepScope->fix($this->stepScope->label($stageName, substr($fallback, strlen($stageName) + 1), (int) ($roundContext['round'] ?? 1), task: $task->name));
                try {
                    $settled = $this->executeStage(['name' => $fallback, 'type' => 'stage', 'tasks' => [$task]], $roundContext, $records, $stageTimeout, $stageClock);
                } finally {
                    $this->stepScope->leave($scope);
                }
                $dispatched = [...$dispatched, ...$records];
                $record = $records[0] ?? null;
                $result = $record['result'] ?? new AgentResult(agentId: $fallback, status: AgentStatus::Failed, error: new \RuntimeException((string) ($settled->error ?? 'the agent did not run')));

                return [
                    $result,
                    self::withResults($roundContext, $records),
                    $record === null ? null : ['key' => $record['key'], 'output' => (string) ($result->output ?? ''), 'schema' => $record['schema']],
                ];
            },
            restoreFix: static fn (array $restored, array $row): array => self::withResults($restored, [[
                'key' => $row['key'],
                'result' => new AgentResult(agentId: $row['key'], status: AgentStatus::Completed, output: $row['output']),
                'schema' => $row['schema'],
            ]]),
            onRound: $onRound,
            announce: fn (string $line) => $this->announce($line, 'review-round', $stageName),
            shouldStop: fn (): ?string => match (true) {
                $this->isCancelled() => 'the run was cancelled',
                $this->stopsBefore() => 'you stopped the run',
                default => null,
            },
        );
        $outcome = $loop->run($stageName, $spec, $context, ReviewFixState::fromArray($resume));

        // The loop's agents are billed here and the document replaces their
        // rows, so the caller's per-record retry count must be paid now.
        $agents = array_column($dispatched, 'result');
        foreach ($agents as $agent) {
            $this->agentsDispatched += max(0, $agent->attempts - 1);
        }
        $document = self::compactJson($outcome['document']);
        $dispatched = [[
            'key' => $stageName,
            'result' => new AgentResult(agentId: $stageName . '-review-fix', status: AgentStatus::Completed, output: $document, startedAt: $startedAt, completedAt: new \DateTimeImmutable()),
            'schema' => true,
        ]];

        return new StageResult(
            stageName: $stageName,
            status: $outcome['completed'] ? WorkflowStatus::Completed : WorkflowStatus::Failed,
            output: $document,
            error: $outcome['error'],
            agents: $agents,
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * A top-level review-fix stage with its rounds on the run record: each
     * settled round rides the live `loopRound` slot and is written to the
     * record at once, so a kill or a budget pause resumes at the next
     * round with `{{history}}` intact instead of re-reviewing from round 1.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @param \Closure(): void $refresh writes the run record, if the run keeps one
     */
    private function executeRecordedReviewFix(array $stage, array $context, array &$dispatched, Workflow $workflow, int|string $liveToken, int $stageIndex, mixed $recorded, \Closure $refresh): StageResult
    {
        $name = (string) ($stage['name'] ?? 'unknown');
        $hash = self::stageInputHash($stage, 'review-fix');
        $resume = is_array($recorded) && ($recorded['stageIndex'] ?? null) === $stageIndex && ($recorded['stage'] ?? null) === $name
            && is_string($recorded['hash'] ?? null) && hash_equals($recorded['hash'], $hash) && is_array($recorded['reviewFix'] ?? null)
            ? $recorded['reviewFix'] : null;
        $onRound = function (ReviewFixState $state) use ($liveToken, $name, $stageIndex, $hash, $refresh): void {
            $this->liveRuns[$liveToken]['loopRound'] = ['stage' => $name, 'stageIndex' => $stageIndex, 'hash' => $hash, 'reviewFix' => $state->toArray()];
            $refresh();
            $this->checkpoint('round-recorded');
        };
        if ($resume !== null) {
            $this->liveRuns[$liveToken]['loopRound'] = ['stage' => $name, 'stageIndex' => $stageIndex, 'hash' => $hash, 'reviewFix' => $resume];
        }
        $result = $this->executeReviewFixStage($stage, $context, $dispatched, $workflow->timeout, null, $resume, $onRound);
        if (ReviewFixLoop::reachedVerdict($result->output)) {
            unset($this->liveRuns[$liveToken]['loopRound']);
        }

        return $result;
    }

    /**
     * One concurrent wave of tasks, each on its OWN tool grant and system
     * prompt (as a parallel stage's agents are), against $context. Returns
     * each task's result name and result, in declaration order. A task's key is
     * its place in the declaration, which its agent is numbered by.
     *
     * @param array<int, WorkflowTask> $tasks
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @param string $role what an agent of the wave is called: only a `reviewer` is in a round of its own loop
     * @param ?int $width how many run at once; null for all
     * @param ?\Closure(int, AgentResult): void $onSettled told each result as it lands, with its task's key
     * @return list<array{0: string, 1: ?AgentResult}>
     */
    private function dispatchTaskWave(string $stage, string $label, array $tasks, array $context, ?int $stageTimeout, int $stageClock, array &$dispatched, string $role = 'reviewer', ?int $width = null, ?\Closure $onSettled = null): array
    {
        /** @var array<string, int> $places SubAgent id => its task's key */
        $places = [];
        $subAgents = [];
        $resultKeys = [];
        $grants = [];
        $prompts = [];
        $anyPresetBody = false;
        $defaultRequest = null;
        foreach ($tasks as $i => $task) {
            $prompt = $this->interpolateContext($task->prompt, self::resolveStageInput($context, $task->input));
            $agent = $this->stageAgent($task, $prompt);
            $grant = $this->resolveRequestTools($task->tools, $agent->disallowedTools);
            $defaultRequest ??= new CompleteRequest(
                model: $agent->model,
                messages: [['role' => 'user', 'content' => $prompt]],
                tools: $grant,
                systemPrompt: $this->stageSystemPrompt($agent),
            );
            $subAgent = new SubAgent(
                id: $label . '-' . ($i + 1) . '-' . uniqid(getmypid() . '_', true),
                agent: $agent,
                task: $prompt,
                timeout: $this->agentTimeout($task->timeout, $stageTimeout),
                maxRetries: $task->retries ?? 0,
                stallTimeout: $task->stallTimeout ?? 0,
                stallRestarts: $task->restarts,
                isolation: $task->isolation ?? \SugarCraft\Code\Agents\Isolation::None,
                outputSchema: $task->outputSchema,
                model: $this->stageModel($task, $agent),
                permissionGate: $this->stageGate($task),
                effort: $task->effort,
                toolless: $task->declaresNoTools(),
                step: $this->stepScope->label($stage, $role . ' ' . ($i + 1), $role === 'reviewer' ? (int) ($context['round'] ?? 1) : null, task: $task->name),
            );
            $places[$subAgent->id] = $i;
            $subAgents[] = $subAgent;
            $grants[$subAgent->id] = $grant;
            $prompts[$subAgent->id] = $this->stageSystemPrompt($agent);
            $anyPresetBody = $anyPresetBody || $agent->prompt !== '';
            $resultKeys[$subAgent->id] = ['key' => self::resultKey($task->name, $label . '_' . ($i + 1)), 'schema' => $task->outputSchema !== null];
        }
        if ($defaultRequest === null) {
            return [];
        }

        return $this->dispatchWave(
            $subAgents,
            $resultKeys,
            $defaultRequest,
            $width,
            $stageTimeout,
            $stageClock,
            $dispatched,
            self::grantResolver($grants),
            $anyPresetBody ? static fn (SubAgent $a): ?string => $prompts[$a->id] ?? null : null,
            $onSettled === null ? null : static function (AgentResult $result) use ($places, $onSettled): void {
                if (isset($places[$result->agentId])) {
                    $onSettled($places[$result->agentId], $result);
                }
            },
            // The reviewers of a round belong to the round that is under way.
            $role === 'task',
        );
    }

    /**
     * A `type: parallel` step of one map item: its agents run at once and the
     * step settles when all have. It fails when one does, unless `minSuccess`
     * says how many are enough.
     *
     * @param array<array-key, mixed> $step
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @param array<array-key, mixed> $agentRows In: what an earlier pass recorded of its agents
     *        ({@see ParallelAgentLedger}); out: the same with this pass's. An agent that would be
     *        asked the same again is not.
     * @param \Closure(): void $onAgent told after each change of $agentRows
     * @param array<string, string> $states Out: agent name => how it ended
     */
    private function executeParallelStep(array $step, array $context, array &$dispatched, ?int $stageTimeout, int $stageClock, ?int $width, array &$agentRows, \Closure $onAgent, array &$states): StageResult
    {
        $name = (string) $step['name'];
        $startedAt = new \DateTimeImmutable();
        /** @var list<WorkflowTask> $tasks */
        $tasks = array_values($step['tasks']);
        $asked = [];
        $keys = [];
        $results = [];
        $known = $agentRows;
        $agentRows = [];
        foreach ($tasks as $i => $task) {
            $keys[$i] = self::resultKey($task->name, $name . '_' . ($i + 1));
            $asked[$i] = ParallelAgentLedger::identity($task, $this->interpolateContext($task->prompt, self::resolveStageInput($context, $task->input)));
            $row = ParallelAgentLedger::carried($known, $keys[$i], $asked[$i]);
            if ($row !== null) {
                $agentRows[$i] = $row;
                $results[$i] = ParallelAgentLedger::result($name . '-' . ($i + 1) . '-carried', $row);
            }
        }
        $wave = $this->dispatchTaskWave($name, $name, array_diff_key($tasks, $results), $context, $stageTimeout, $stageClock, $dispatched, 'task', $width, function (int $i, AgentResult $result) use (&$results, &$agentRows, $keys, $asked, $onAgent): void {
            $results[$i] = $result;
            $row = ParallelAgentLedger::row($keys[$i], $i, $asked[$i], $result);
            if ($row !== null) {
                $agentRows[$i] = $row;
                $onAgent();
            }
        });
        // One whose result came back under no id of the wave is matched by its place.
        $byName = array_column($wave, 1, 0);

        $agents = [];
        $said = [];
        $failed = [];
        foreach ($tasks as $i => $task) {
            $result = $results[$i] ?? $byName[$keys[$i]] ?? null;
            if ($result !== null) {
                $agents[] = $result;
            }
            if ($result?->isSuccess() === true) {
                $states[$keys[$i]] = 'completed';
                $said[] = $result->output ?? '';
                continue;
            }
            $states[$keys[$i]] = $result === null || $result->status === AgentStatus::Stopped || EngineExecutor::endedAtRefusal($result) ? 'cancelled' : 'failed';
            $failed[] = $keys[$i] . ' (' . self::oneLine($result?->error?->getMessage() ?? $states[$keys[$i]]) . ')';
        }
        $required = is_array($step['minSuccess'] ?? null) ? WorkflowBuilder::requiredSuccesses($step['minSuccess'], count($tasks)) : count($tasks);
        $error = null;
        if ($failed !== [] && ($this->isCancelled() || ($this->cutShort && in_array('cancelled', $states, true)) || count($said) < $required)) {
            $error = sprintf('%d of %d agents failed%s: %s', count($failed), count($tasks), isset($step['minSuccess']) ? " and {$required} must succeed" : '', implode('; ', $failed));
        }

        return new StageResult(
            stageName: $name,
            status: $error === null ? WorkflowStatus::Completed : WorkflowStatus::Failed,
            output: implode("\n", $said) . ($failed === [] ? '' : sprintf("\n[%d of %d agents failed: %s]", count($failed), count($tasks), implode('; ', $failed))),
            error: $error,
            agents: $agents,
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * P1-2: every task a `type: map` stage's steps declare, as
     * [label, task, is-verifier] — the label the run's diagnostics use
     * (`step 'refute'`, `step 'check' task|verifier`).
     *
     * @param array<array-key, mixed> $stage
     * @return list<array{0: string, 1: WorkflowTask, 2: bool}>
     */
    private static function mapStepTasks(array $stage): array
    {
        $tasks = [];
        foreach (is_array($stage['steps'] ?? null) ? $stage['steps'] : [] as $step) {
            if (!is_array($step)) {
                continue;
            }
            $label = "step '" . (string) ($step['name'] ?? 'unknown') . "'";
            if (($step['type'] ?? '') === 'verification') {
                if (($step['task'] ?? null) instanceof WorkflowTask) {
                    $tasks[] = ["{$label} task", $step['task'], false];
                }
                if (($step['verifier'] ?? null) instanceof WorkflowTask) {
                    $tasks[] = ["{$label} verifier", $step['verifier'], true];
                }

                continue;
            }
            if (($step['type'] ?? '') === 'review-fix') {
                foreach (ReviewFixSpec::stageTasks($step) as [$slot, $task]) {
                    $tasks[] = ["{$label} {$slot}", $task, false];
                }

                continue;
            }
            foreach (is_array($step['tasks'] ?? null) ? $step['tasks'] : [] as $i => $task) {
                if ($task instanceof WorkflowTask) {
                    $tasks[] = [$label . (($step['type'] ?? '') === 'parallel' ? ' agent #' . ($i + 1) : ''), $task, false];
                }
            }
        }

        return $tasks;
    }

    /**
     * A `type: command` stage or map step: one argv list run directly — no
     * shell, no model. WHY: the deterministic legs of a plan (queue sweeps,
     * census writers) were each costing a model booking just to press Enter
     * on a fixed command.
     *
     * {@see CommandStageRunner} has the rules: who may refuse the command, what
     * contains it and what it publishes. A map step passes $stageClock, because
     * its command may only use what the item's earlier steps left of the
     * stage's $timeout.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     */
    private function executeCommandStage(array $stage, array $context, array &$dispatched, ?int $timeout, ?\DateTimeImmutable $stageStartedAt = null, ?int $stageClock = null, ?CommandObservation $observed = null): StageResult
    {
        $name = (string) ($stage['name'] ?? 'command');
        ['argv' => $argv, 'cwd' => $cwd] = $this->commandOf($stage, $context);

        try {
            $options = CommandOptions::fromDeclaration($stage);
        } catch (\InvalidArgumentException $e) {
            return new StageResult(stageName: $name, status: WorkflowStatus::Failed, error: "Command '{$name}': {$e->getMessage()}", startedAt: $stageStartedAt ?? new \DateTimeImmutable(), completedAt: new \DateTimeImmutable());
        }

        $engine = $this->stageEngine();
        $executor = $this->pool->executor() ?? $this->pool->forkedExecutor();
        $limits = $this->callPlanLimits();
        $written = array_values(array_map('strval', is_array($stage['command'] ?? null) ? $stage['command'] : []));
        $result = (new CommandStageRunner(
            CommandStageRunner::shellFrom($this->toolRegistry, $this->environmentRoot),
            $this->runGate(),
            $engine?->hookDispatcher() ?? $this->hookDispatcher,
            $this->environmentRoot,
            $engine?->sessionId() ?? '',
            $this->model,
            $this->provider,
            $executor instanceof ForksAskFreeAgents ? $executor->whileForkedAgentsRun(...) : null,
            $limits?->bind($written, $this->stepScope->label('')->stage, is_string($stage['cwd'] ?? null) ? $stage['cwd'] : null, $this->environmentRoot, $argv, $this->stepScope->label($name)->step) === true ? $limits : null,
        ))->run(
            $name,
            $argv,
            $stageClock === null ? $this->withinClosingTime($timeout === null ? null : (float) $timeout) : $this->remainingBudget($timeout, $stageClock),
            $timeout,
            $this->runCancellation?->token(),
            $stageStartedAt,
            $options->timeout,
            $cwd,
            $options->retries,
            function (string $line, StageResult $failed) use ($name, $observed): void {
                $this->announce($line, 'command-retry', $name);
                $observed?->retried((string) ($failed->agents[0] ?? null)?->output, $failed->error);
            },
        );

        foreach ($result->agents as $agent) {
            $dispatched[] = [
                'key' => self::resultKey(null, $name),
                'result' => $agent,
                'schema' => CommandStageRunner::isDocument($agent->output),
            ];
        }

        return $result;
    }

    /**
     * What a command stage or step runs and where, for this $context.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @return array{argv: list<string>, cwd: ?string}
     */
    private function commandOf(array $stage, array $context): array
    {
        $resolve = fn (string $part): string => $this->interpolateContext($part, $context);

        return [
            'argv' => array_values(array_map($resolve, array_map('strval', is_array($stage['command'] ?? null) ? $stage['command'] : []))),
            'cwd' => is_string($stage['cwd'] ?? null) ? $resolve($stage['cwd']) : null,
        ];
    }

    /**
     * Run a command stage or step through $run and tell the run's observer
     * what was run and how each attempt ended, as an agent's executor does for
     * an agent.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @param \Closure(?CommandObservation): StageResult $run handed what to tell about a retry
     */
    private function observedCommand(array $stage, array $context, \Closure $run): StageResult
    {
        if ($this->agentObserver === null) {
            return $run(null);
        }
        $name = (string) ($stage['name'] ?? 'command');
        ['argv' => $argv, 'cwd' => $cwd] = $this->commandOf($stage, $context);
        $observed = $this->agentObserver->commandStarted($name, $this->stepScope->label($name, 'command'), $argv, $cwd);
        try {
            $result = $run($observed);
        } catch (\Throwable $e) {
            $observed->ended(false, '', $e->getMessage());

            throw $e;
        }
        $observed->ended($result->isSuccess(), (string) ($result->output ?? ($result->agents[0] ?? null)?->output), $result->error);

        return $result;
    }

    /**
     * P1-2: run a `type: map` stage — every `from:` item flows through the
     * stage's `steps` INDEPENDENTLY, with no barrier between steps: item A
     * can be in its third step while item B is still in its first.
     *
     * SCHEDULING. Up to the stage width ({@see concurrencyFor()}, narrowed
     * by `from.chunk`) item chains are in flight at once, each in its own
     * `\Fiber`, and their agents share that width ({@see AgentSeats}). A chain dispatches its steps one at a time through the
     * ordinary executors (a task step through {@see executeStage()}, a
     * verification step — vote panel included — through
     * {@see executeVerificationStage()}). Whenever a chain's agent is
     * waiting, the pool's {@see AgentWorkerPool::idle()} suspends the
     * chain's Fiber; this loop then resumes the next chain, so N chains poll
     * N agents round-robin, and a chain whose step settles starts its next
     * step at once — never waiting for the other items of the same step. A
     * new item is admitted the moment a chain finishes. When a whole pass
     * settles nothing, the loop yields once: to the caller's Fiber (the
     * TUI's workflow Fiber, which repaints) or, outside one, for the pool's
     * poll interval. A dispatch that runs inline (an injected executor that
     * does not fork the agent) never suspends, so its chain runs to its end
     * before the next is admitted — the same limit every inline stage has.
     * While the stage runs, single dispatches take the pool's batch door
     * ({@see $batchDispatch}) so an ask-free agent forks on the Workflow
     * tool path too.
     *
     * PER ITEM. The chain's context is the stage context plus the item
     * (`{{item}}`, `{{item.<pointer>}}`, `{{index}}`, and `{{path}}` for a
     * glob). Each step sees `{{prevResult}}` (the previous step of THIS
     * item; "" for the first), and `{{<step>.results}}`,
     * `{{<step>.output}}`, `{{<step>.<pointer>}}` and `{{<step>.votes}}` of
     * the steps this item already ran — item-scoped, never visible to other
     * items or later stages. A step's `when:` is judged against that same
     * item context; a skipped step records `{status: skipped}` and passes
     * `prevResult` through unchanged. The first failing step drops the item:
     * its remaining steps never run (they are absent from its row).
     *
     * RESULT. The stage output — and its typed row and `{{<stage>.results}}`
     * — is the JSON document `{"items":[{key, index, status, steps:{name:
     * {status, output, data?, votes?, error?}}, error?}…]}` (plus `matched`
     * and `dropped` when `from.max` cut the list). `key` is the item's
     * `from.key` leaf, its path for a glob, else null; `status` is
     * `completed`, `failed` or `cancelled` (never started, or stopped by a
     * cancel / fail-fast). Without `minSuccess` any failed item fails the
     * stage; with it the stage completes when enough items completed and
     * `{{<stage>.failed}}` lists the casualties (key, else `<stage>_<n>`).
     * `stopOnFirstFailure` (without `minSuccess`) admits no item after the
     * first casualty. An agent-ceiling refusal (`config.maxAgents`) admits
     * no further item and fails the stage whatever `minSuccess` says.
     *
     * Pause/resume is item-level: settled items ride the pause record as a
     * ledger and carry on resume without re-dispatch; an unfinished item
     * continues at its first step whose declaration is unchanged, and a
     * moved fan-out drops the ledger whole.
     *
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched Out: ONE record, the stage's own JSON row.
     * @param ?array<array-key, mixed> $waveLedger
     * @param ?list<string> $failedNames
     * @param array<string, mixed>|null $mapProgress In: a resumed run's stored
     *        item ledger ({@see MapItemLedger}); out: this pass's ledger, which
     *        a later resume replays.
     */
    private function executeMapStage(array $stage, array $context, Workflow $workflow, array &$dispatched, ?array &$waveLedger = null, ?array &$failedNames = null, ?array &$mapProgress = null, int $stageIndex = 0, int $round = 1): StageResult
    {
        $stageName = (string) ($stage['name'] ?? 'unknown');
        $stageStartedAt = new \DateTimeImmutable();
        $stageClock = hrtime(true);
        $fail = static fn (string $error, array $agents = []): StageResult => new StageResult(
            stageName: $stageName,
            status: WorkflowStatus::Failed,
            error: $error,
            agents: $agents,
            startedAt: $stageStartedAt,
            completedAt: new \DateTimeImmutable(),
        );

        $steps = $stage['steps'] ?? null;
        $from = $stage['from'] ?? null;
        if (!is_array($steps) || $steps === [] || !array_is_list($steps) || !is_array($from)) {
            return $fail("Map stage '{$stageName}' needs a from: source and at least one step");
        }

        // Every step's declaration before the first item runs: a refusal is
        // knowable from the definition, and finding it at item 40's third
        // step would mean 120 dispatches of work first.
        foreach ($steps as $i => $step) {
            $label = "Map stage '{$stageName}' step '" . (is_array($step) ? (string) ($step['name'] ?? '#' . ($i + 1)) : '#' . ($i + 1)) . "'";
            $type = is_array($step) ? ($step['type'] ?? '') : '';
            if ($type === 'stage') {
                $tasks = $step['tasks'] ?? null;
                if (!is_array($tasks) || count($tasks) !== 1 || !($tasks[0] ?? null) instanceof WorkflowTask) {
                    return $fail("{$label} must carry exactly one task");
                }
                $this->refuseDeniedTools($tasks[0], $label);
            } elseif ($type === 'verification') {
                if (!($step['task'] ?? null) instanceof WorkflowTask || !($step['verifier'] ?? null) instanceof WorkflowTask) {
                    return $fail("{$label} must have both a 'task' and a 'verifier' WorkflowTask");
                }
                $this->refuseDeniedTools($step['task'], "{$label} task");
                $this->refuseDeniedTools($step['verifier'], "{$label} verifier");
            } elseif ($type === 'command') {
                $cmd = is_array($step['command'] ?? null) ? $step['command'] : null;
                if ($cmd === null || $cmd === [] || !array_is_list($cmd)) {
                    return $fail("{$label} needs a non-empty command list");
                }
            } elseif ($type === 'parallel') {
                $tasks = $step['tasks'] ?? null;
                if (!is_array($tasks) || $tasks === [] || array_filter($tasks, static fn (mixed $task): bool => !$task instanceof WorkflowTask) !== []) {
                    return $fail("{$label} needs a list of WorkflowTasks");
                }
                foreach (array_values($tasks) as $at => $task) {
                    $this->refuseDeniedTools($task, "{$label} agent #" . ($at + 1));
                }
            } elseif ($type === 'review-fix') {
                try {
                    ReviewFixSpec::fromStage($step);
                } catch (\InvalidArgumentException $e) {
                    return $fail("{$label}: {$e->getMessage()}");
                }
                foreach (ReviewFixSpec::stageTasks($step) as [$slot, $task]) {
                    $this->refuseDeniedTools($task, "{$label} {$slot}");
                }
            } else {
                return $fail("{$label} is a '" . (is_string($type) ? $type : StageCondition::plainKind($type)) . "' step; a map step is a task, a type: verification sub-stage, a type: command step, a type: parallel list of agents or a type: review-fix loop");
            }
        }

        $isGlob = isset($from['glob']);
        if ($isGlob) {
            $expansion = $this->expandGlobSource($stageName, $from, $waveLedger, $stageStartedAt);
            if ($expansion instanceof StageResult) {
                return $expansion;
            }
            if ($expansion['paths'] === []) {
                return $fail("Stage '{$stageName}' expanded no files from \"{$from['glob']}\"");
            }
            $items = $expansion['items'];
            $keys = $expansion['names'];
        } elseif (isset($from['queue'])) {
            $expansion = $this->expandFromQueue($stageName, $from, $waveLedger, $stageStartedAt, ['fanOut' => FanOutIdentity::of($stage), 'round' => $round]);
            if ($expansion instanceof StageResult) {
                return $expansion;
            }
            $items = $expansion['items'];
            $keys = array_map(static fn (array $row): string => (string) $row['id'], $items);
        } else {
            $expansion = $this->expandFromData($stageName, $from, $context, $waveLedger, $stageStartedAt);
            if ($expansion instanceof StageResult) {
                return $expansion;
            }
            $items = $expansion['items'];
            $keys = [];
            foreach ($items as $item) {
                $leaf = isset($from['key']) && !isset($from['batch']) ? JsonPointer::resolve($item, (string) $from['key']) : ['found' => false, 'value' => null];
                $keys[] = $leaf['found'] ? FanOutSource::scalar($leaf['value']) : null;
            }
        }
        $truncation = $expansion['dropped'] === [] ? [] : ['matched' => $expansion['matched'], 'dropped' => $expansion['dropped']];
        $this->announceTruncation($stageName, $expansion, $isGlob ? 'files' : 'items');

        $minSuccess = is_array($stage['minSuccess'] ?? null) ? $stage['minSuccess'] : null;
        $count = count($items);
        $width = $this->concurrencyFor($workflow);
        $chunk = $expansion['chunk'];
        $concurrency = $chunk !== null ? ($width === null ? $chunk : min($width, $chunk)) : $width;
        $failFast = $workflow->stopOnFirstFailure && $minSuccess === null;

        /** @var array<int, array{row: array<string, mixed>, agents: list<AgentResult>, ceiling: ?string, configRefusal?: ?string}> $outcomes */
        $outcomes = [];
        $halt = false;
        // No item starts any more, and those in work go on to their end.
        $closed = false;
        $ceiling = null;
        $configRefusal = null;
        $running = [];
        $next = 0;
        // Item-level credit: keep a live ledger even on a first pass, so a
        // pause or crash mid-map carries the credit a later resume replays.
        // Settled items carry whole; partial rows stay in the ledger for the
        // item's chain to carry its unchanged settled steps.
        $stored = FanOutIdentity::adopt($mapProgress ?? $expansion['queue']['progress'] ?? null, $stage);
        $mapProgress = MapItemLedger::seed($stored, $stageName, $stageIndex, $round, FanOutIdentity::of($stage), $items);
        $notes = $this->announceStartedOver($stageName, MapItemLedger::startedOver($stored, $stageName, $stageIndex, $round, FanOutIdentity::of($stage), $items, $keys), $keys)
            // An item that did so in the call before, and was stopped again.
            + array_filter(array_map(static fn (array $row): ?string => MapItemLedger::isSettled($row) ? null : $row['note'] ?? null, $mapProgress['items']), is_string(...));
        foreach ($mapProgress['items'] as $idx => $stored) {
            if (MapItemLedger::isSettled($stored) && in_array($idx, $expansion['queue']['reopened'] ?? [], true)) {
                // The board says this row is to be done, so somebody reset it
                // since: it runs again whole.
                unset($mapProgress['items'][$idx]);
            } elseif (MapItemLedger::isSettled($stored)) {
                $outcomes[$idx] = ['row' => MapItemLedger::publishedRow($stored), 'agents' => [], 'ceiling' => null, 'configRefusal' => null];
            }
        }
        $itemIdentities = array_map(MapItemLedger::itemIdentity(...), $items);
        // An included queue map's items are kept with its wave, on the record
        // of the run that includes it.
        $claimId = $expansion['queue']['included'] ?? null;
        $including = $claimId === null ? null : array_key_first($this->liveRuns);
        $ledgerWriter = $including === null ? $this->ledgerWriter : $this->includingWriter;
        $keepItem = function (int $i, bool $atOnce = false) use (&$mapProgress, $claimId, $including, $ledgerWriter): void {
            if ($including !== null) {
                $this->liveRuns[$including]['dynamicWaves'][$claimId]['progress']['items'][$i] = $mapProgress['items'][$i];
            }
            $ledgerWriter?->item($i, $mapProgress['items'][$i], $this->spentSoFar(), (string) $claimId, $atOnce);
        };
        // A queue source writes the board back as items settle: done or
        // blocked per the item's outcome (and `settle:`), compare-and-swap.
        $queue = $expansion['queue'] ?? null;
        $queueRefusals = [];
        $settleRow = $queue === null ? null : function (int $i, array $outcome) use ($queue, $from, $context, $items, &$queueRefusals): void {
            $row = $outcome['row'];
            // Stopped, not failed: the run ran out of its allowance or was
            // cancelled under the item, or the stage halted between two of its
            // steps over another item. The row goes back to pending, for this
            // run's resume or any other runner, instead of reading blocked.
            $stopped = $row['status'] === 'cancelled' || $row['status'] !== 'completed'
                && ($outcome['ceiling'] !== null || $this->budgetStop !== null || $this->isCancelled() || $this->isStopping());
            $refusal = $stopped
                ? self::releaseQueueRows($queue, [(string) $items[$i]['id']])
                : $this->settleQueueRow($queue, $from, $context, $items, $i, $row);
            if ($refusal !== null) {
                $queueRefusals[] = $refusal;
            }
        };
        if ($queue !== null) {
            foreach ($queue['foreign'] as $i => $live) {
                if (isset($outcomes[$i])) {
                    continue;
                }
                // The row was written and the item's settle was not: its
                // steps, all recorded, are its outcome.
                $finished = !in_array($live?->status, [PlanQueue::DONE, PlanQueue::BLOCKED], true) ? null : MapItemLedger::finishedBySteps($mapProgress['items'][$i] ?? null, array_column($steps, null, 'name'), self::planStageHash(...));
                if ($finished !== null) {
                    $mapProgress['items'][$i] = $finished;
                }
                $outcomes[$i] = [
                    'row' => $finished !== null ? MapItemLedger::publishedRow($finished) : QueueWave::withheld($live, $keys[$i], $i, $mapProgress['items'][$i] ?? null),
                    'agents' => [],
                    'ceiling' => null,
                    'configRefusal' => null,
                ];
            }
            foreach ($outcomes as $i => $carried) {
                if ($carried['row']['status'] === 'completed' && !array_key_exists($i, $queue['foreign'])) {
                    // A carried item's row may still read running when the
                    // crash landed between the ledger and the board write.
                    $this->settleQueueRow($queue, $from, $context, $items, $i, $carried['row']);
                }
            }
        }
        if ($including !== null) {
            // What the items' lines continue.
            $this->liveRuns[$including]['dynamicWaves'][$claimId]['progress'] = $mapProgress;
            $ledgerWriter?->now();
        }
        // A templated `resource:` is a PER-ITEM binding: the declaring tasks'
        // names resolve against each item's context and are taken at
        // admission, held for the item's whole life, and given back when it
        // settles. The items' own fibers never touch flock — the parent pump
        // does, so a contended name defers admission instead of freezing the
        // process on a blocking lock between fibers.
        $lockTasks = array_values(array_filter(
            $this->collectStageTasks($stage, 'map'),
            static fn (WorkflowTask $task): bool => $task->resource !== null && str_contains($task->resource, '{{'),
        ));
        /** @var array<int, list<resource>> $itemLocks */
        $itemLocks = [];
        /** @var array<int, float> $blockedSince */
        $blockedSince = [];

        // A configuration refusal (an undeclared or denied tool) fails every
        // item the same way, so the first one stops admitting items: one
        // preset typo must not land N items' earlier steps first.
        $settle = function (int $i, array $outcome) use (&$outcomes, &$halt, &$ceiling, &$configRefusal, $failFast, &$mapProgress, $itemIdentities, $keepItem, $settleRow, $notes): void {
            if (isset($notes[$i])) {
                $outcome['row']['note'] = $notes[$i];
                if (isset($outcome['ledger'])) {
                    $outcome['ledger']['note'] = $notes[$i];
                }
            }
            $outcomes[$i] = $outcome;
            $mapProgress['items'][$i] = ['item' => $itemIdentities[$i]] + ($outcome['ledger'] ?? $outcome['row']);
            // Before the board is told: a row that reads done must never be
            // ahead of the record a resume carries the item from.
            $keepItem($i, $settleRow !== null);
            $this->checkpoint('item-recorded');
            if ($settleRow !== null) {
                $settleRow($i, $outcome);
            }
            $this->checkpoint('item-settled');
            if ($outcome['ceiling'] !== null) {
                $ceiling ??= $outcome['ceiling'];
                $halt = true;
            }
            if (($outcome['configRefusal'] ?? null) !== null) {
                $configRefusal ??= $outcome['configRefusal'];
                $halt = true;
            }
            if ($failFast && $outcome['row']['status'] !== 'completed') {
                $halt = true;
            }
        };
        $crashed = static fn (int $i, \Throwable $e): array => [
            'row' => ['key' => $keys[$i], 'index' => $i, 'status' => 'failed', 'steps' => new \stdClass(), 'error' => self::flatLine($e->getMessage())],
            'agents' => [],
            'ceiling' => $e instanceof AgentCeilingReachedException ? $e->getMessage() : null,
            'configRefusal' => $e instanceof StageConfigRefusal ? self::flatLine($e->getMessage()) : null,
        ];

        // Every settle path gives back the item's held resource locks before
        // the outcome is recorded; an item that never held locks costs
        // nothing here (release is idempotent).
        $settleTracked = function (int $i, array $outcome) use (&$itemLocks, $settle): void {
            if (isset($itemLocks[$i])) {
                $this->releaseStageResources($itemLocks[$i]);
                unset($itemLocks[$i]);
            }
            $settle($i, $outcome);
        };

        $this->agentObserver?->fanningOut($this->stepScope->within(), $stageName, array_map(StepLabel::itemName(...), $items, $keys));
        $previousBatch = $this->batchDispatch;
        $this->batchDispatch = true;
        $previousSeats = $this->stageSeats;
        $this->stageSeats = $width === null ? null : new AgentSeats($width);
        try {
            while ($next < $count || $running !== []) {
                while (!$halt && !$closed && $next < $count && ($concurrency === null || count($running) < $concurrency)) {
                    if ($this->isCancelled()) {
                        $halt = true;
                        break;
                    }
                    if (isset($outcomes[$next])) {
                        $next++;
                        continue;
                    }
                    if ($this->stopsBefore()) {
                        $closed = true;
                        break;
                    }
                    $i = $next;
                    if ($lockTasks !== []) {
                        $itemContext = self::fanOutItemContext($context, $isGlob, $isGlob ? $keys[$i] : null, $items, $i);
                        $admitNames = [];
                        $admitBound = 0;
                        foreach ($lockTasks as $lockTask) {
                            foreach ($this->resolveResourceNames($lockTask, $itemContext) as $lockName) {
                                $admitNames[$lockName] = true;
                            }
                            $admitBound = max($admitBound, $lockTask->lockWaitSeconds ?? self::DEFAULT_STAGE_LOCK_WAIT_SECONDS);
                        }
                        if ($admitNames !== []) {
                            $names = array_keys($admitNames);
                            sort($names);
                            $locks = $this->stageResourceLocks();
                            $admitLocks = [];
                            $refused = null;
                            foreach ($names as $lockName) {
                                try {
                                    $admitLocks[] = $locks->acquire($lockName, 0.0);
                                } catch (\Throwable) {
                                    $refused = $lockName;
                                    break;
                                }
                            }
                            if ($refused !== null) {
                                $this->releaseStageResources($admitLocks);
                                $now = microtime(true);
                                $blockedSince[$i] ??= $now;
                                if ($running !== []) {
                                    // Other items are draining; the next pump
                                    // pass re-probes this head for free.
                                    break;
                                }
                                if ($admitBound > 0 && $now - $blockedSince[$i] < (float) $admitBound) {
                                    usleep(self::MAP_IDLE_USEC);
                                    continue;
                                }
                                unset($blockedSince[$i]);
                                $next++;
                                $settleTracked($i, [
                                    'row' => [
                                        'key' => $keys[$i],
                                        'index' => $i,
                                        'status' => 'failed',
                                        'steps' => new \stdClass(),
                                        'error' => 'timed out waiting for stage resource lock ' . $refused . ' — waited ' . $admitBound . 's',
                                    ],
                                    'agents' => [],
                                    'ceiling' => null,
                                ]);
                                continue;
                            }
                            $itemLocks[$i] = $admitLocks;
                        }
                    }
                    unset($blockedSince[$i]);
                    $next++;
                    // Item-level resume: a stored failed/in-flight row hands its
                    // settled step rows to the chain, which skips the ones whose
                    // declarations are unchanged.
                    $priorSteps = MapItemLedger::priorSteps($mapProgress['items'][$i] ?? null);
                    // Per-step credit: the item's settled prefix reaches the
                    // ledger as each step, or review-fix round, settles.
                    $onStep = function (array $ledgerSteps) use (&$mapProgress, $i, $keys, $itemIdentities, $keepItem, $notes): void {
                        $mapProgress['items'][$i] = ['item' => $itemIdentities[$i], 'key' => $keys[$i], 'index' => $i, 'status' => 'running', 'steps' => $ledgerSteps] + (isset($notes[$i]) ? ['note' => $notes[$i]] : []);
                        $keepItem($i);
                    };
                    // A full closure: the chain must see $halt flip while it runs.
                    $fiber = new \Fiber(function () use ($steps, $context, $items, $keys, $i, $isGlob, $workflow, $stageClock, &$halt, $priorSteps, $onStep, $stageName, $round): array {
                        $this->stepScope->item($stageName, $items[$i], $keys[$i], $i, $round);

                        return $this->runMapItem($steps, $context, $items, $keys[$i], $i, $isGlob, $workflow->timeout, $stageClock, $halt, $priorSteps, $onStep, $this->concurrencyFor($workflow));
                    });
                    try {
                        $fiber->start();
                    } catch (\Throwable $e) {
                        $settleTracked($i, $crashed($i, $e));
                        continue;
                    }
                    if ($fiber->isTerminated()) {
                        $settleTracked($i, $fiber->getReturn());
                        continue;
                    }
                    $running[$i] = $fiber;
                }

                if ($running === []) {
                    if ($halt || $closed || $next >= $count) {
                        break;
                    }
                    continue;
                }

                $progressed = false;
                foreach ($running as $i => $fiber) {
                    try {
                        $fiber->resume();
                    } catch (\Throwable $e) {
                        unset($running[$i]);
                        $settleTracked($i, $crashed($i, $e));
                        $progressed = true;
                        continue;
                    }
                    if ($fiber->isTerminated()) {
                        unset($running[$i]);
                        $settleTracked($i, $fiber->getReturn());
                        $progressed = true;
                    }
                }

                $ledgerWriter?->tick();
                if (!$progressed && $running !== []) {
                    if (\Fiber::getCurrent() !== null) {
                        \Fiber::suspend();
                    } else {
                        usleep(self::MAP_IDLE_USEC);
                    }
                }
            }
        } finally {
            $this->batchDispatch = $previousBatch;
            $this->stageSeats = $previousSeats;
        }

        // Defensive: every admitted item settles through $settleTracked, but
        // a lock must never outlive the stage that took it.
        foreach ($itemLocks as $heldHandles) {
            $this->releaseStageResources($heldHandles);
        }
        // Claimed rows that never started go back to pending, so a stopped
        // stage does not hold their locks against every other runner. A
        // resume re-claims them from the recorded list.
        if ($queue !== null && $queue['claim']) {
            $unstarted = [];
            for ($i = 0; $i < $count; $i++) {
                if (!isset($outcomes[$i])) {
                    $unstarted[] = $keys[$i];
                }
            }
            $refusal = $unstarted === [] ? null : self::releaseQueueRows($queue, $unstarted);
            if ($refusal !== null) {
                $queueRefusals[] = $refusal;
            }
        }

        $rows = [];
        $agents = [];
        $casualties = [];
        for ($i = 0; $i < $count; $i++) {
            $outcome = $outcomes[$i] ?? [
                'row' => ['key' => $keys[$i], 'index' => $i, 'status' => 'cancelled', 'steps' => new \stdClass(), 'error' => 'not started: the stage stopped admitting items'],
                'agents' => [],
                'ceiling' => null,
            ];
            $rows[] = $outcome['row'];
            $agents = [...$agents, ...$outcome['agents']];
            if ($outcome['row']['status'] !== 'completed') {
                $name = $keys[$i] ?? $stageName . '_' . ($i + 1);
                $casualties[] = [$name, (string) ($outcome['row']['error'] ?? $outcome['row']['status'])];
            }
        }

        $this->announceItemLosses($stageName, $rows, $keys);
        $document = self::compactJson(['items' => $rows] + $truncation);
        $dispatched = [[
            'key' => $stageName,
            'result' => new AgentResult(
                agentId: $stageName . '-map',
                status: AgentStatus::Completed,
                output: $document,
                startedAt: $stageStartedAt,
                completedAt: new \DateTimeImmutable(),
            ),
            'schema' => true,
        ]];
        if ($minSuccess !== null) {
            $failedNames = array_column($casualties, 0);
            if ($casualties !== [] && $ceiling === null && $configRefusal === null) {
                $this->announceCasualties($stageName, $casualties, $count, WorkflowBuilder::requiredSuccesses($minSuccess, $count), $minSuccess, 'items');
            }
        }

        $status = WorkflowStatus::Completed;
        $error = null;
        $listed = implode('; ', array_map(static fn (array $c): string => "{$c[0]} ({$c[1]})", $casualties));
        if ($queueRefusals !== []) {
            // Loud by design: the board is shared with other writers, and a
            // write it refused must never pass as a settled row.
            $status = WorkflowStatus::Failed;
            $error = sprintf("Map stage '%s': the plan queue refused a write-back: %s", $stageName, implode('; ', $queueRefusals));
        } elseif ($ceiling !== null) {
            $status = WorkflowStatus::Failed;
            $error = $ceiling;
        } elseif ($configRefusal !== null) {
            $status = WorkflowStatus::Failed;
            $error = sprintf(
                "Map stage '%s' stopped admitting items: %s — a configuration error fails every item the same way (%d of %d items had started)",
                $stageName,
                $configRefusal,
                count($outcomes),
                $count,
            );
        } elseif ($casualties !== [] && $minSuccess === null) {
            $status = WorkflowStatus::Failed;
            $error = sprintf("Map stage '%s': %d of %d items failed: %s", $stageName, count($casualties), $count, $listed);
        } elseif ($casualties !== []) {
            $required = WorkflowBuilder::requiredSuccesses($minSuccess, $count);
            $succeeded = $count - count($casualties);
            if ($succeeded < $required) {
                $status = WorkflowStatus::Failed;
                $error = sprintf(
                    'minSuccess %s not met: %d of %d items succeeded and %d %s needed; failed: %s',
                    WorkflowBuilder::minSuccessLabel($minSuccess),
                    $succeeded,
                    $count,
                    $required,
                    $required === 1 ? 'was' : 'were',
                    $listed,
                );
            }
        }

        return new StageResult(
            stageName: $stageName,
            status: $status,
            output: $document,
            error: $error,
            agents: $agents,
            startedAt: $stageStartedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * P1-2: one map item's chain — its steps in order, on an item-scoped
     * context ({@see executeMapStage()} has the law). Runs inside the
     * item's Fiber; returns the item's row, every agent it billed, and the
     * agent-ceiling message when a dispatch was refused for the whole run.
     *
     * @param list<array<string, mixed>> $steps
     * @param array<array-key, mixed> $context
     * @param list<mixed> $items
     * @return array{row: array<string, mixed>, agents: list<AgentResult>, ceiling: ?string}
     */
    private function runMapItem(array $steps, array $context, array $items, ?string $key, int $index, bool $isGlob, ?int $stageTimeout, int $stageClock, bool &$halt, ?array $priorSteps = null, ?\Closure $onStep = null, ?int $width = null): array
    {
        $itemContext = self::fanOutItemContext($context, $isGlob, $isGlob ? $key : null, $items, $index);
        $prevResult = '';
        $stepRows = [];
        // The resume ledger's view of the same steps: each row plus its
        // declaration hash and typed-row key (MapItemLedger has the law).
        $ledgerSteps = [];
        $agents = [];
        $status = 'completed';
        $error = null;
        $ceiling = null;
        $configRefusal = null;

        foreach ($steps as $step) {
            $name = (string) $step['name'];
            if ($halt || $this->isCancelled()) {
                $status = 'cancelled';
                $error = "stopped before step '{$name}': the stage stopped admitting work";
                break;
            }

            if (is_array($step['when'] ?? null) && !StageCondition::evaluate($step['when'], $this->withRunRow($itemContext))) {
                $priorSteps = MapItemLedger::stepsStanding($priorSteps, count($ledgerSteps), $name, true);
                $stepRows[$name] = ['status' => 'skipped'];
                $ledgerSteps[$name] = $stepRows[$name];
                continue;
            }

            $stepHash = self::planStageHash($step);
            $priorSteps = MapItemLedger::stepsStanding($priorSteps, count($ledgerSteps), $name, false);
            $prior = MapItemLedger::carriedStep($priorSteps, $name, $stepHash);
            if ($prior !== null) {
                // The step's declaration is unchanged since a previous pass
                // settled it; its recorded row carries forward undispatched.
                $stepRows[$name] = MapItemLedger::publishedStep($prior);
                $ledgerSteps[$name] = $prior;
                $itemContext = MapItemLedger::restoreStep($itemContext, $name, $prior);
                if (MapItemLedger::isTolerated($prior)) {
                    $itemContext = self::withoutAnswerOf($itemContext, $step);
                }
                $prevResult = (string) ($prior['output'] ?? '');
                continue;
            }

            $itemContext['prevResult'] = $prevResult;
            $records = [];
            $votes = null;
            // A loop mid-way through its rounds resumes from the ledger's row;
            // each settled round goes to it as it lands.
            $rounds = MapItemLedger::recordedRounds($priorSteps, $name, $stepHash);
            $agentRows = MapItemLedger::recordedAgents($priorSteps, $name);
            $agentStates = [];
            // Whatever ran after this step was given what it answered then.
            $priorSteps = null;
            $onRound = function (ReviewFixState $state) use (&$rounds, $onStep, $ledgerSteps, $name, $stepHash): void {
                $rounds = $state->toArray();
                if ($onStep !== null) {
                    $onStep($ledgerSteps + [$name => ['status' => 'running', 'hash' => $stepHash, 'rounds' => $rounds]]);
                }
                $this->checkpoint('round-recorded');
            };
            $onAgent = function () use (&$agentRows, $onStep, $ledgerSteps, $name, $stepHash): void {
                $onStep?->__invoke($ledgerSteps + [$name => ['status' => 'running', 'hash' => $stepHash, 'agentRows' => $agentRows]]);
                $this->checkpoint('agent-recorded');
            };
            $stepType = (string) ($step['type'] ?? '');
            try {
                $result = match ($stepType) {
                    'verification' => $this->executeVerificationStage($step, $itemContext, $records, $stageTimeout, $stageClock, $votes),
                    'command' => $this->observedCommand($step, $itemContext, function (?CommandObservation $observed) use ($step, $itemContext, &$records, $stageTimeout, $stageClock): StageResult {
                        return $this->executeCommandStage($step, $itemContext, $records, $stageTimeout, null, $stageClock, $observed);
                    }),
                    'review-fix' => $this->executeReviewFixStage($step, $itemContext, $records, $stageTimeout, $stageClock, $rounds, $onRound),
                    'parallel' => $this->executeParallelStep($step, $itemContext, $records, $stageTimeout, $stageClock, $width, $agentRows, $onAgent, $agentStates),
                    default => $this->executeStage($step, $itemContext, $records, $stageTimeout, $stageClock),
                };
            } catch (\Throwable $e) {
                $result = new StageResult(
                    stageName: $name,
                    status: WorkflowStatus::Failed,
                    error: $e->getMessage(),
                    agents: array_column($records, 'result'),
                    completedAt: new \DateTimeImmutable(),
                );
                if ($e instanceof AgentCeilingReachedException) {
                    $ceiling = $e->getMessage();
                }
                if ($e instanceof StageConfigRefusal) {
                    $configRefusal = "step '{$name}': " . self::flatLine($e->getMessage());
                }
            }

            // The map is one stage to the run loop, which counts retries off
            // the records it is handed; a step's own are counted here, as
            // they settle, so the NEXT dispatch past the ceiling is refused.
            foreach ($records as $record) {
                $this->agentsDispatched += max(0, $record['result']->attempts - 1);
            }
            $agents = [...$agents, ...$result->agents];
            if ($stepType !== 'parallel') {
                $itemContext = self::withResults($itemContext, $records);
            }
            $itemContext[$name . '.output'] = $result->output ?? '';
            if ($votes !== null) {
                $itemContext[$name . '.votes'] = self::compactJson($votes);
            }

            $row = ['status' => $result->isFailure() ? 'failed' : 'completed', 'output' => $result->output ?? ''];
            $ledgerExtra = ['hash' => $stepHash];
            // The step's typed document: a task step's own, a verification
            // step's TASK (the work; the verdict is in `votes`/`status`).
            $primary = $stepType === 'parallel' ? null : $records[0] ?? null;
            if ($agentStates !== []) {
                $row['agents'] = $agentStates;
                $data = ParallelAgentLedger::typed($agentRows, $step['tasks']);
                if ($data !== []) {
                    $row['data'] = $data;
                }
                // What a resume would restore is what the next step reads.
                $itemContext = MapItemLedger::restoreStep($itemContext, $name, $row + ['agentRows' => $agentRows]);
            }
            if ($agentRows !== []) {
                $ledgerExtra['agentRows'] = $agentRows;
            }
            if ($primary !== null && $primary['schema'] && $primary['result']->status === AgentStatus::Completed) {
                $decoded = json_decode($primary['result']->output ?? '', true);
                if (is_array($decoded)) {
                    $row['data'] = $decoded;
                    $ledgerExtra['typedKey'] = $primary['key'];
                }
            }
            if ($votes !== null) {
                $row['votes'] = $votes;
            }

            if ($result->isFailure()) {
                // Whole, not clipped: the reason is usually one sentence, and
                // a clipped one has hidden the cause before.
                $row['error'] = self::flatLine((string) ($result->error ?? 'the step did not complete'));
                if (($step['optional'] ?? false) === true && $ceiling === null && $configRefusal === null && $this->canGoOnWithout($result->error)) {
                    $stepRows[$name] = ['status' => 'failed', 'output' => '', 'optional' => true, 'error' => $row['error']];
                    $ledgerSteps[$name] = $stepRows[$name] + ['hash' => $stepHash];
                    $itemContext[$name . '.output'] = '';
                    $itemContext = self::withoutAnswerOf($itemContext, $step);
                    $prevResult = '';
                    $onStep?->__invoke($ledgerSteps);
                    $this->checkpoint('step-recorded');
                    continue;
                }
                $stepRows[$name] = $row;
                if ($rounds !== null && !ReviewFixLoop::reachedVerdict($result->output)) {
                    $ledgerExtra['rounds'] = $rounds;
                }
                $ledgerSteps[$name] = $row + $ledgerExtra;
                $status = 'failed';
                $error = "step '{$name}' failed: " . $row['error'];
                break;
            }

            $stepRows[$name] = $row;
            $ledgerSteps[$name] = $row + $ledgerExtra;
            $prevResult = $result->output ?? '';
            // Per-step credit: the settled prefix reaches the ledger now, so a
            // crash before the item settles still carries these steps.
            if ($onStep !== null) {
                $onStep($ledgerSteps);
                $this->checkpoint('step-recorded');
            }
        }

        $row = ['key' => $key, 'index' => $index, 'status' => $status, 'steps' => $stepRows === [] ? new \stdClass() : $stepRows];
        if ($error !== null) {
            $row['error'] = $error;
        }
        $ledger = ['steps' => $ledgerSteps === [] ? new \stdClass() : $ledgerSteps] + $row;

        return ['row' => $row, 'ledger' => $ledger, 'agents' => $agents, 'ceiling' => $ceiling, 'configRefusal' => $configRefusal];
    }

    /**
     * C8 + P0-3: materialise a `from: {glob}` fan-out — or replay the list a
     * pause recorded for it — shared by the parallel and map executors.
     * Returns the stage's refusal, or the kept paths, the items and names made
     * of them (the same, unless `batch` puts several into one), the in-flight `chunk`,
     * the `[header, tail]` truncation notice and the raw `matched`/`dropped`
     * record (P1-2: a map stage records its cut inside its JSON output).
     *
     * @param array<string, mixed> $from
     * @param ?array<array-key, mixed> $waveLedger
     * @return StageResult|array{paths: list<string>, items: list<mixed>, names: list<?string>, chunk: ?int, notice: array{0: string, 1: string}, matched: int, dropped: list<string>}
     */
    private function expandGlobSource(string $stageName, array $from, ?array &$waveLedger, \DateTimeImmutable $stageStartedAt): StageResult|array
    {
        $fromNotice = ['', ''];
        $matched = 0;
        $dropped = [];
        $recorded = $waveLedger[$stageName] ?? null;
        if ($recorded === null) {
            $paths = $this->expandFromGlob((string) $from['glob']);
            $chunk = $from['chunk'];
            $max = $from['max'] ?? null;
            $matched = count($paths);
            $dropped = [];
            // P0-3: `max:` is the ONE sanctioned truncation — of the
            // sorted expansion, so the kept prefix is deterministic — and
            // it is recorded, never silent.
            if (is_int($max) && $matched > $max) {
                $dropped = array_slice($paths, $max);
                $paths = array_slice($paths, 0, $max);
            }

            // Judged BEFORE the ledger records anything: a resume of a
            // refused wave must re-glob the author's narrowed pattern,
            // not replay the list that was too wide.
            $ceilingRefusal = self::fanOutCeilingRefusal($stageName, count(FanOutSource::batches($paths, $from)), (string) $from['glob'], $stageStartedAt);
            if ($ceilingRefusal !== null) {
                return $ceilingRefusal;
            }

            if ($waveLedger !== null) {
                $waveLedger[$stageName] = ['paths' => $paths, 'chunk' => $chunk]
                    + (is_int($max) ? ['max' => $max, 'matched' => $matched, 'dropped' => $dropped] : []);
            }
            $fromNotice = self::fromTruncationNotice(count($paths), $matched, $max, $dropped);
        } else {
            $replayable = false;
            if (is_array($recorded)) {
                $replayable = isset($recorded['paths'])
                    && is_array($recorded['paths']) && array_is_list($recorded['paths'])
                    && (!array_key_exists('chunk', $recorded)
                        || $recorded['chunk'] === null || is_int($recorded['chunk']))
                    // P0-3: a truncation record is optional, but when
                    // present it is a whole one — or the replay refuses.
                    && (!array_key_exists('max', $recorded)
                        || (is_int($recorded['max'])
                            && is_int($recorded['matched'] ?? null)
                            && is_array($recorded['dropped'] ?? null)
                            && array_is_list($recorded['dropped'])
                            && array_filter($recorded['dropped'], static fn (mixed $d): bool => !is_string($d)) === []));
                if ($replayable) {
                    foreach ($recorded['paths'] as $candidate) {
                        if (!is_string($candidate) || $candidate === '') {
                            $replayable = false;
                            break;
                        }
                    }
                }
            }

            if (!$replayable) {
                return new StageResult(
                    stageName: $stageName,
                    status: WorkflowStatus::Failed,
                    error: "Stage '{$stageName}' resumed with a dynamic-wave record it cannot replay — refusing to re-glob over files that may have changed",
                    startedAt: $stageStartedAt,
                    completedAt: new \DateTimeImmutable(),
                );
            }

            $paths = $recorded['paths'];
            $chunk = $recorded['chunk'] ?? $from['chunk'];

            $ceilingRefusal = self::fanOutCeilingRefusal($stageName, count(FanOutSource::batches($paths, $from)), (string) $from['glob'], $stageStartedAt);
            if ($ceilingRefusal !== null) {
                return $ceilingRefusal;
            }
            $matched = count($paths);
            if (array_key_exists('max', $recorded)) {
                $fromNotice = self::fromTruncationNotice(count($paths), $recorded['matched'], $recorded['max'], $recorded['dropped']);
                $matched = $recorded['matched'];
                $dropped = $recorded['dropped'];
            }
        }

        $items = FanOutSource::batches($paths, $from);

        return [
            'paths' => $paths,
            'items' => $items,
            // A batch of files has no one path to be named by.
            'names' => isset($from['batch']) ? array_fill(0, count($items), null) : $paths,
            'chunk' => $chunk,
            'notice' => $fromNotice,
            'matched' => $matched,
            'dropped' => $dropped,
        ];
    }

    /**
     * A map or parallel stage dispatched with its item ledger on the live run
     * slot. The record's ledger ($seed) seeds ONE pass, the first such dispatch
     * after the resume point, and is spent by it: a later stage or a later round
     * of a looped one starts a fresh ledger, so a round never inherits the items
     * of the round before it.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $dispatched
     * @param ?list<string> $failedNames
     * @param ?array<string, mixed> $seed
     * @param-out null $seed
     * @param ?\Closure(): void $write rewrites the run record; null for a run that keeps none
     */
    private function executeLedgeredStage(array $stage, array $context, Workflow $workflow, array &$dispatched, ?array &$failedNames, int|string $liveToken, int $stageIndex, int $round, ?array &$seed, ?\Closure $write): StageResult
    {
        $this->liveRuns[$liveToken]['mapProgress'] = $seed;
        $seed = null;
        $previousWriter = $this->ledgerWriter;
        $journal = $this->liveRuns[$liveToken]['itemJournal'] ?? null;
        // What a writer knows of the items is this pass's: another stage's or
        // round's lines must not be continued.
        $journal?->detach();
        $this->ledgerWriter = match (true) {
            $write !== null && $journal !== null => new LedgerWriter($write, $journal),
            ($this->liveRuns[$liveToken]['within'] ?? null) !== null => $this->includingWriter?->ofIncluded(),
            default => null,
        };
        try {
            return $stage['type'] === 'parallel'
                ? $this->executeParallelStage($stage, $context, $workflow, $dispatched, $this->liveRuns[$liveToken]['dynamicWaves'], $failedNames, $this->liveRuns[$liveToken]['mapProgress'], $stageIndex, $round)
                : $this->executeMapStage($stage, $context, $workflow, $dispatched, $this->liveRuns[$liveToken]['dynamicWaves'], $failedNames, $this->liveRuns[$liveToken]['mapProgress'], $stageIndex, $round);
        } finally {
            $this->ledgerWriter = $previousWriter;
        }
    }

    /**
     * A `uses:` stage, with what the included run must not lose to a kill kept
     * on the record of the outermost one: its finished stages and the one in
     * flight ({@see includedProgress()}), its spend, as each agent settles, and
     * the rows its queue maps took with what their items did ({@see QueueWave}).
     * The rows are forgotten once the stage has ended; one that a budget or a
     * cancel stopped goes on with them.
     *
     * @param array<array-key, mixed> $stage
     * @param array<array-key, mixed> $context
     * @param ?\Closure(): void $write rewrites the run record; null for a run that keeps none
     */
    private function executeRecordedInclude(array $stage, array $context, Workflow $workflow, \DateTimeImmutable $stageStartedAt, array &$dispatched, int|string $liveToken, int $stageIndex, ?\Closure $write): StageResult
    {
        if ($this->usesChain !== []) {
            return $this->executeIncludedWorkflow($stage, $context, $workflow, $stageStartedAt, $dispatched, $liveToken, $stageIndex);
        }
        $journal = $this->liveRuns[$liveToken]['itemJournal'] ?? null;
        $journal?->detach();
        $this->includingWriter = $write === null || $journal === null ? null : new LedgerWriter($write, $journal);
        try {
            return $this->executeIncludedWorkflow($stage, $context, $workflow, $stageStartedAt, $dispatched, $liveToken, $stageIndex);
        } finally {
            $this->includingWriter = null;
            if ($this->budgetStop === null && !$this->isCancelled() && !$this->isStopping()) {
                $waves = $this->liveRuns[$liveToken]['dynamicWaves'];
                $this->liveRuns[$liveToken]['dynamicWaves'] = array_diff_key($waves, QueueWave::included($waves));
            }
        }
    }

    /**
     * #26: the persisted settled-rounds state of an accumulate loop, when it is
     * usable for the stage about to run: the same stage at the same index with
     * an unchanged declaration and a well-formed set of at least one settled
     * round. A spent `max:` or a met `until:` is still usable: the stage settles
     * on that set without dispatching (see the caller). Anything else is null,
     * and the loop starts from round 1 as it always did — a record written
     * before this state existed is that case.
     *
     * @return array{stage: string, stageIndex: int, hash: string, completedRounds: int, accumulator: array{items: list<mixed>, keys: list<string>, fresh: list<mixed>, dry: int}, shadowed: array<string, mixed>}|null
     */
    private static function restoredLoopRound(mixed $state, int $stageIndex, string $stageName, string $hash): ?array
    {
        if (!is_array($state)
            || ($state['stageIndex'] ?? null) !== $stageIndex
            || ($state['stage'] ?? null) !== $stageName
            || !is_string($state['hash'] ?? null)
            || !hash_equals($state['hash'], $hash)
            || !is_int($state['completedRounds'] ?? null)
            || $state['completedRounds'] < 1
            || !is_array($state['shadowed'] ?? null)
            || !is_array($state['accumulator'] ?? null)
        ) {
            return null;
        }
        $acc = $state['accumulator'];
        if (!is_array($acc['items'] ?? null)
            || !is_array($acc['keys'] ?? null)
            || !is_array($acc['fresh'] ?? null)
            || !is_int($acc['dry'] ?? null)
            || count($acc['items']) !== count($acc['keys'])
            || array_filter($acc['keys'], static fn (mixed $k): bool => !is_string($k)) !== []
        ) {
            return null;
        }

        return $state;
    }

    /**
     * P1-5: fold one settled round of a `loop.accumulate` stage into the
     * accumulator, returning the round's result (or a FAILED copy of it when
     * its rows cannot be folded).
     *
     * Contributing rows: every completed, schema'd agent of the round — all
     * of a parallel stage's (their arrays are unioned in declaration order),
     * a `tasks:` stage's, only the TASK of a verification stage (the
     * verifier's verdict is not the work), and of a map the answers of its
     * items ({@see PointerSpread::ofItems()}). Each must decode to JSON whose
     * `pointer` is an array; anything else fails the round loudly, as does a
     * round with no contributing row at all. A failed round folds nothing
     * and leaves the dry count where it was.
     *
     * Dedup is against everything SEEN (the reference's convergence rule):
     * an item's identity is its `key` leaf (string, number or bool) or, with
     * no `key`, the item itself (a scalar's text, else its compact JSON). A
     * round that adds no unseen identity increments the dry count; one that
     * adds anything resets it to 0.
     *
     * @param array<array-key, mixed> $stage
     * @param list<array{key: string, result: AgentResult, schema: bool}> $records
     * @param array{pointer: string, key?: string} $accumulate
     * @param array{items: list<mixed>, keys: list<string>, index: array<string, true>, fresh: list<mixed>, dry: int} $accumulator
     * @param ?string $notice what to announce of the round: the entries of a map that had no list
     */
    private static function accumulateRound(array $stage, string $stageType, StageResult $round, array $records, array $accumulate, array &$accumulator, ?string &$notice = null): StageResult
    {
        if (!$round->isSuccess()) {
            return $round;
        }

        $stageName = $round->stageName;
        $fail = static fn (string $error): StageResult => new StageResult(
            stageName: $stageName,
            status: WorkflowStatus::Failed,
            output: $round->output,
            error: $error,
            agents: $round->agents,
            startedAt: $round->startedAt,
            completedAt: $round->completedAt,
        );

        $taskKey = null;
        if ($stageType === 'verification' && ($stage['task'] ?? null) instanceof WorkflowTask) {
            $taskKey = self::resultKey($stage['task']->name, $stageName);
        }

        $pointer = $accumulate['pointer'];
        $keyPointer = $accumulate['key'] ?? null;
        $roundItems = [];
        $contributors = 0;
        foreach ($records as $record) {
            if (!$record['schema'] || $record['result']->status !== AgentStatus::Completed) {
                continue;
            }
            if ($taskKey !== null && $record['key'] !== $taskKey) {
                continue;
            }
            $contributors++;
            if ($stageType === 'map') {
                $gathered = PointerSpread::ofItems((array) json_decode($record['result']->output ?? '', true), $pointer);
                if ($gathered['list'] === null) {
                    return $fail("loop.accumulate: none of the {$gathered['entries']} completed items of stage '{$stageName}' has an array at \"{$pointer}\" in the typed answer of a step; point it at the list inside the answer and give that step an outputSchema");
                }
                if ($gathered['missing'] > 0) {
                    $notice = "Stage '{$stageName}': {$gathered['missing']} of {$gathered['entries']} entries have nothing at \"{$pointer}\" and add no item";
                }
                foreach ($gathered['list'] as $item) {
                    $roundItems[] = [$record['key'], $item];
                }
                continue;
            }
            $hit = PointerSpread::resolveJson($record['result']->output ?? '', $pointer);
            if (!$hit['found'] || !is_array($hit['value']) || !array_is_list($hit['value'])) {
                return $fail(
                    "loop.accumulate: agent '{$record['key']}' of stage '{$stageName}' answered "
                    . ($hit['found'] ? FanOutSource::kind($hit['value']) : 'nothing')
                    . " at \"{$pointer}\", not an array"
                );
            }
            foreach ($hit['value'] as $item) {
                $roundItems[] = [$record['key'], $item];
            }
        }
        if ($contributors === 0) {
            return $fail(
                "loop.accumulate: stage '{$stageName}' settled a round with no schema'd agent result to read \"{$pointer}\" from; "
                . 'give its agents an outputSchema'
            );
        }

        $fresh = [];
        foreach ($roundItems as $position => [$agent, $item]) {
            if ($keyPointer !== null) {
                $leaf = JsonPointer::resolve($item, $keyPointer);
                $identity = $leaf['found'] ? FanOutSource::scalar($leaf['value']) : null;
                if ($identity === null) {
                    return $fail(
                        "loop.accumulate: an item from agent '{$agent}' of stage '{$stageName}' has no string, number or bool key at \"{$keyPointer}\""
                    );
                }
            } else {
                $identity = FanOutSource::scalar($item) ?? self::compactJson($item);
            }
            if (isset($accumulator['index'][$identity])) {
                continue;
            }
            $accumulator['index'][$identity] = true;
            $accumulator['keys'][] = $identity;
            $accumulator['items'][] = $item;
            $fresh[] = $item;
        }

        $accumulator['fresh'] = $fresh;
        $accumulator['dry'] = $fresh === [] ? $accumulator['dry'] + 1 : 0;

        return $round;
    }

    /** Compact JSON (unescaped slashes and unicode, zero fractions kept) — the engine's one spelling of a JSON value in a prompt or a row. */
    private static function compactJson(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($json) ? $json : 'null';
    }

    /**
     * C8 + P1-1: one fan-out item's interpolation context. A glob item keeps
     * C8's `{{path}}` with its left-wins array-plus (a context `path`
     * variable shadows the item path, as it always has); every item —
     * glob or data — carries {@see FAN_OUT_ITEM_CONTEXT_KEY} for `{{item}}`,
     * `{{item.<pointer>}}` and `{{index}}`, which no context key can shadow.
     *
     * @param array<array-key, mixed> $context
     * @param list<mixed> $itemValues
     * @return array<array-key, mixed>
     */
    private static function fanOutItemContext(array $context, bool $isGlob, ?string $taskName, array $itemValues, int $index): array
    {
        if ($isGlob && $taskName !== null) {
            $context += ['path' => $taskName];
        }
        if (array_key_exists($index, $itemValues)) {
            $context[self::FAN_OUT_ITEM_CONTEXT_KEY] = ['item' => $itemValues[$index], 'index' => $index];
        }

        return $context;
    }

    /**
     * A `from: {queue}` map source, phase one (snapshot): the board's ready
     * rows are read ONCE at stage entry, claimed pending→running under a run
     * id of this stage's own, and recorded in $waveLedger with that id, so a
     * resume replays the same rows. {@see QueueWave} has the rules, and what
     * survives a kill at each step of them.
     *
     * An empty ready set is a stage with no items, not a failure.
     *
     * @param array<string, mixed> $from
     * @param ?array<array-key, mixed> $waveLedger
     * @param array<string, mixed> $tag what the record keeps beside the rows
     * @return StageResult|array{items: list<array<string, mixed>>, chunk: ?int, notice: array{0: string, 1: string}, matched: int, dropped: list<string>, queue: array{path: string, run: string, claim: bool, foreign: array<int, ?PlanQueueRow>, reopened: list<int>, included: ?string, progress: ?array<string, mixed>}}
     */
    private function expandFromQueue(string $stageName, array $from, ?array &$waveLedger, \DateTimeImmutable $startedAt, array $tag): StageResult|array
    {
        $fail = static fn (string $error): StageResult => new StageResult(
            stageName: $stageName,
            status: WorkflowStatus::Failed,
            error: $error,
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
        $root = $this->environmentRoot;
        if ($root === null || $root === '') {
            return $fail("Stage '{$stageName}' reads a plan queue, which needs an environment root");
        }
        // The jail's resolve, so a board reached through a link out of the
        // root is refused like any other read the root bounds.
        $real = \SugarCraft\Code\Tools\PathJail::resolve($root, (string) $from['queue']);
        if ($real === null || !is_file($real)) {
            return $fail("Stage '{$stageName}' reads plan queue \"{$from['queue']}\", which is not a file under the environment root");
        }
        $label = "plan queue \"{$from['queue']}\"";

        try {
            $claimId = $this->usesChain === [] ? null : QueueWave::includedClaim($this->runRecordDirectory(), $this->outermostRunId, $this->usesChain, $stageName);
            $recorded = $waveLedger[$stageName] ?? null;
            $record = function (array $wave) use (&$waveLedger, $stageName): void {
                if ($waveLedger !== null) {
                    $waveLedger[$stageName] = $wave;
                    $this->ledgerWriter?->now();
                }
            };
            $including = array_key_first($this->liveRuns);
            if ($claimId !== null && $including !== null) {
                // A map that is reached again in this run takes rows of its own.
                $recorded = $this->includedWaves[$claimId] ?? null;
                unset($this->includedWaves[$claimId]);
                $tag['included'] = (string) ($this->liveRuns[$including]['currentStage'] ?? '');
                $path = implode('/', $this->includePath);
                if ($recorded !== null && (array_intersect_key($recorded, $tag) != $tag || ($recorded['path'] ?? $path) !== $path)) {
                    $recorded = null;
                }
                // Named apart: a record of an older version does not say it.
                $tag['path'] = $path;
                $record = function (array $wave) use ($including, $claimId): void {
                    $this->liveRuns[$including]['dynamicWaves'][$claimId] = $wave;
                    $this->includingWriter?->now();
                };
            }
            $wave = $recorded !== null
                ? QueueWave::replay($real, $from, $recorded, $record)
                : QueueWave::take(
                    $real,
                    $from,
                    $tag,
                    $record,
                    $this->checkpoint(...),
                    $claimId,
                );
            if ($wave === null) {
                return $fail("Stage '{$stageName}' resumed with a queue record it cannot replay — refusing to re-read {$label}, which may have changed");
            }
        } catch (\Throwable $e) {
            return $fail("Stage '{$stageName}' could not read {$label}: " . self::flatLine($e->getMessage()));
        }

        $ceilingRefusal = self::fanOutCeilingRefusal($stageName, count($wave->items), $label, $startedAt, 'items');
        if ($ceilingRefusal !== null) {
            return $ceilingRefusal;
        }

        return [
            'items' => $wave->items,
            'chunk' => $from['chunk'] ?? null,
            'notice' => ['', ''],
            'matched' => count($wave->items),
            'dropped' => [],
            'queue' => ['path' => $real, 'run' => $wave->run, 'claim' => $wave->claim, 'foreign' => $wave->foreign, 'reopened' => $wave->reopened, 'included' => $including === null ? null : $claimId, 'progress' => $claimId !== null && is_array($recorded['progress'] ?? null) ? $recorded['progress'] : null],
        ];
    }

    /**
     * Hand claimed rows back to pending; the refusal sentence, or null.
     *
     * @param array{path: string, run: string, claim: bool, foreign: array<int, ?PlanQueueRow>, reopened: list<int>} $queue
     * @param list<string> $ids
     */
    private static function releaseQueueRows(array $queue, array $ids): ?string
    {
        if (!$queue['claim']) {
            return null;
        }
        try {
            PlanQueue::release($queue['path'], $ids, $queue['run']);

            return null;
        } catch (\Throwable $e) {
            return 'releasing ' . implode(', ', $ids) . ': ' . self::flatLine($e->getMessage());
        }
    }

    /**
     * Write one settled map item back to its plan row: done when the item
     * completed (and `settle.done.when` holds on its steps), blocked
     * otherwise, with the `settle.<state>.note` template interpolated over
     * the item's context. Returns the refusal sentence, or null when the row
     * settled — or was already settled, which a resumed item's carried row
     * finds.
     *
     * @param array{path: string, run: string, claim: bool, foreign: array<int, ?PlanQueueRow>, reopened: list<int>} $queue
     * @param array<string, mixed> $from
     * @param array<array-key, mixed> $context
     * @param list<mixed> $items
     * @param array<string, mixed> $row the item's published row
     */
    private function settleQueueRow(array $queue, array $from, array $context, array $items, int $index, array $row): ?string
    {
        if (!$queue['claim']) {
            return null;
        }
        $id = (string) ($items[$index]['id'] ?? '');
        [$state, $note, $cascade] = $this->queueRowOutcome($from, $context, $items, $index, $row);

        try {
            if (PlanQueue::settle($queue['path'], $id, $state, $note, $cascade, $queue['run'])) {
                return null;
            }
            $live = null;
            foreach (PlanQueue::load($queue['path']) as $candidate) {
                if ($candidate->id === $id) {
                    $live = $candidate;
                }
            }
            if ($live !== null && ($live->status === PlanQueue::DONE || $live->status === PlanQueue::BLOCKED)) {
                return null;
            }

            return "row {$id} is no longer this run's on the board (" . ($live === null ? 'gone' : PlanQueueRow::joinStatus($live->status, $live->note)) . ')';
        } catch (\Throwable $e) {
            return "row {$id}: " . self::flatLine($e->getMessage());
        }
    }

    /**
     * What the board is to say of one settled map item.
     *
     * @param array<string, mixed> $from
     * @param array<array-key, mixed> $context
     * @param list<mixed> $items
     * @param array<string, mixed> $row the item's published row
     * @return array{string, string, bool} the state, its note, and whether a block cascades
     */
    private function queueRowOutcome(array $from, array $context, array $items, int $index, array $row): array
    {
        $itemContext = self::fanOutItemContext($context, false, null, $items, $index);
        foreach (is_array($row['steps'] ?? null) ? $row['steps'] : [] as $name => $step) {
            if (is_array($step) && ($step['status'] ?? null) !== 'skipped') {
                $itemContext = MapItemLedger::restoreStep($itemContext, (string) $name, $step + ['typedKey' => (string) $name]);
            }
        }
        $state = ($row['status'] ?? null) === 'completed' ? PlanQueue::DONE : PlanQueue::BLOCKED;
        $when = $from['settle']['done']['when'] ?? null;
        if ($state === PlanQueue::DONE && is_array($when) && !StageCondition::evaluate($when, $itemContext)) {
            $state = PlanQueue::BLOCKED;
        }
        $template = $from['settle'][$state]['note'] ?? null;
        $note = is_string($template)
            ? self::flatLine($this->interpolateContext($template, $itemContext))
            : ($state === PlanQueue::BLOCKED && isset($row['error']) ? self::flatLine((string) $row['error']) : '');

        return [$state, $note, ($from['cascade'] ?? null) === 'skip'];
    }

    /**
     * The answer {@see QueueWave::handBack()} asks for each row of a wave:
     * what the board is owed for it when $ledger says its item finished, else
     * null.
     *
     * @param mixed $ledger the item ledger recorded beside the wave
     * @param array<array-key, mixed> $stages the declarations the wave was taken under
     * @param array<array-key, mixed> $context
     * @return \Closure(string, list<mixed>, int): ?array{string, string, bool}
     */
    private function finishedQueueItem(mixed $ledger, array $stages, array $context): \Closure
    {
        return function (string $name, array $items, int $index) use ($ledger, $stages, $context): ?array {
            foreach ($stages as $stage) {
                if (is_array($stage) && ($stage['name'] ?? null) === $name && is_array($stage['from'] ?? null) && is_array($stage['steps'] ?? null)) {
                    $row = MapItemLedger::finishedRow($ledger, $name, $index, $items[$index], $stage['steps'], self::planStageHash(...));

                    return $row === null ? null : $this->queueRowOutcome($stage['from'], $context, $items, $index, $row);
                }
            }

            return null;
        };
    }

    /**
     * The stages of a stored plan, or null when this version no longer parses it.
     *
     * @return ?array<array-key, mixed>
     */
    private function planStages(string $yaml): ?array
    {
        try {
            return $this->stagesAsRun($this->registry->fromYamlString($yaml, self::PLAN_SOURCE));
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * P1-1: materialise a DATA fan-out (`from: {stage, pointer}` or
     * `from: {context}`) — or replay the list a pause recorded for it.
     *
     * Fresh: the source must resolve to a JSON array (a list) — anything else
     * fails the stage loudly, naming what it found. With `key:` each item's
     * key leaf (a string, number or bool) dedups the list (first occurrence
     * wins, order kept) and names its task `<stage>_<key>`, sanitised to the
     * `[a-zA-Z_][a-zA-Z0-9_]*` result-name grammar (a collision after
     * sanitising takes `_2`, `_3`, …); an item without a scalar key leaf
     * fails the stage. Without `key:` items are neither deduped nor named
     * (their results fall back to `<stage>_<n>`). `max:` keeps the first N
     * (source order) and records the rest; the 4096 ceiling refuses. The
     * materialised list is written to $waveLedger BEFORE dispatch, exactly as
     * a glob expansion is, so a resume replays it and never re-reads the
     * source.
     *
     * @param array<string, mixed> $from
     * @param array<array-key, mixed> $context
     * @param ?array<array-key, mixed> $waveLedger
     * @return StageResult|array{items: list<mixed>, names: list<?string>, chunk: ?int, notice: array{0: string, 1: string}, matched: int, dropped: list<string>}
     */
    private function expandFromData(string $stageName, array $from, array $context, ?array &$waveLedger, \DateTimeImmutable $startedAt): StageResult|array
    {
        $fail = static fn (string $error): StageResult => new StageResult(
            stageName: $stageName,
            status: WorkflowStatus::Failed,
            error: $error,
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
        $sourceLabel = isset($from['stage'])
            ? "stage '{$from['stage']}' at \"{$from['pointer']}\""
            : "context '{$from['context']}'";

        $recorded = $waveLedger[$stageName] ?? null;
        if ($recorded !== null) {
            $replayable = is_array($recorded)
                && is_array($recorded['items'] ?? null) && array_is_list($recorded['items'])
                && is_array($recorded['names'] ?? null) && array_is_list($recorded['names'])
                && count($recorded['names']) === count($recorded['items'])
                && array_filter($recorded['names'], static fn (mixed $n): bool => $n !== null && (!is_string($n) || $n === '')) === []
                && (!array_key_exists('chunk', $recorded) || $recorded['chunk'] === null || is_int($recorded['chunk']))
                && (!array_key_exists('max', $recorded)
                    || (is_int($recorded['max'])
                        && is_int($recorded['matched'] ?? null)
                        && is_array($recorded['dropped'] ?? null)
                        && array_is_list($recorded['dropped'])
                        && array_filter($recorded['dropped'], static fn (mixed $d): bool => !is_string($d)) === []));
            if (!$replayable) {
                return $fail("Stage '{$stageName}' resumed with a dynamic-wave record it cannot replay — refusing to re-read {$sourceLabel}, which may have changed");
            }
            $ceiling = self::fanOutCeilingRefusal($stageName, count($recorded['items']), $sourceLabel, $startedAt, 'items');
            if ($ceiling !== null) {
                return $ceiling;
            }

            return [
                'items' => $recorded['items'],
                'names' => $recorded['names'],
                'chunk' => $recorded['chunk'] ?? $from['chunk'] ?? null,
                'notice' => array_key_exists('max', $recorded)
                    ? self::fromTruncationNotice($recorded['matched'] - count($recorded['dropped']), $recorded['matched'], $recorded['max'], $recorded['dropped'])
                    : ['', ''],
                'matched' => array_key_exists('max', $recorded) ? $recorded['matched'] : count($recorded['items']),
                'dropped' => array_key_exists('max', $recorded) ? $recorded['dropped'] : [],
            ];
        }

        if (isset($from['stage'])) {
            $typedRows = $context[self::TYPED_RESULTS_CONTEXT_KEY] ?? [];
            $row = is_array($typedRows) ? ($typedRows[$from['stage']] ?? null) : null;
            if (!is_string($row) && isset($context[self::ABSENT_CONTEXT_KEY][$from['stage']])) {
                $this->announce("Stage '{$stageName}': stage '{$from['stage']}' left no answer, so there are no items", 'optional', $stageName);
                $row = '[]';
                $from['pointer'] = '';
            }
            if (!is_string($row)) {
                return $fail(
                    "Stage '{$stageName}' fans out from stage '{$from['stage']}', which left no typed row to point into "
                    . "(a typed row is written under the result name '{$from['stage']}' by a schema'd task of that name, "
                    . 'by a loop.accumulate stage, or by a command that prints a JSON object or list)'
                );
            }
            $hit = PointerSpread::resolveJson($row, (string) $from['pointer']);
            $list = $hit['found'] ? $hit['value'] : null;
            $missing = $hit['found'] ? null : 'nothing' . ($hit['missing'] === 0 ? '' : " in any of the {$hit['missing']} entries it looked in");
            if ($hit['found'] && $hit['missing'] > 0) {
                $this->announce("Stage '{$stageName}': {$hit['missing']} of {$hit['entries']} entries have nothing at \"{$from['pointer']}\" and add no item", 'truncation', $stageName);
            }
        } else {
            $present = array_key_exists($from['context'], $context);
            $list = $present ? $context[$from['context']] : null;
            $missing = $present ? null : 'nothing (the run was handed no such key)';
        }
        $keyPointer = is_string($from['key'] ?? null) ? $from['key'] : null;
        $refusal = FanOutSource::refusal($stageName, $sourceLabel, $list, $missing, $keyPointer);
        if ($refusal !== null) {
            return $fail($refusal);
        }

        $items = [];
        $names = [];
        $labels = [];
        if ($keyPointer !== null) {
            $seen = [];
            $taken = [];
            foreach ($list as $item) {
                $key = (string) FanOutSource::scalar(JsonPointer::resolve($item, $keyPointer)['value']);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $items[] = $item;
                $names[] = self::itemTaskName($stageName, $key, $taken);
                $labels[] = $key;
            }
        } else {
            foreach ($list as $item) {
                $items[] = $item;
                $names[] = null;
                $labels[] = self::itemLabel($item);
            }
        }

        $chunk = $from['chunk'] ?? null;
        $max = $from['max'] ?? null;
        $matched = count($items);
        $dropped = [];
        if (is_int($max) && $matched > $max) {
            $dropped = array_slice($labels, $max);
            $items = array_slice($items, 0, $max);
            $names = array_slice($names, 0, $max);
        }

        $kept = count($items);
        if (isset($from['batch'])) {
            $items = FanOutSource::batches($items, $from);
            $names = array_fill(0, count($items), null);
        }

        // Judged BEFORE the ledger records anything, like the glob leg.
        $ceiling = self::fanOutCeilingRefusal($stageName, count($items), $sourceLabel, $startedAt, 'items');
        if ($ceiling !== null) {
            return $ceiling;
        }

        if ($waveLedger !== null) {
            $waveLedger[$stageName] = ['items' => $items, 'names' => $names, 'chunk' => $chunk]
                + (is_int($max) ? ['max' => $max, 'matched' => $matched, 'dropped' => $dropped] : []);
        }

        return [
            'items' => $items,
            'names' => $names,
            'chunk' => $chunk,
            'notice' => self::fromTruncationNotice($kept, $matched, $max, $dropped),
            'matched' => $matched,
            'dropped' => $dropped,
        ];
    }

    /**
     * P1-1: `<stage>_<key>` reduced to the `{{name.results}}` grammar —
     * every other byte becomes `_`, a leading digit gains a `_` — with
     * `_2`, `_3`, … appended when two keys sanitise to the same name.
     *
     * @param array<string, true> $taken in/out: names already handed out
     */
    private static function itemTaskName(string $stageName, string $key, array &$taken): string
    {
        $base = (string) preg_replace('/[^A-Za-z0-9_]/', '_', $stageName . '_' . $key);
        if (preg_match('/^[A-Za-z_]/', $base) !== 1) {
            $base = '_' . $base;
        }
        $name = $base;
        for ($n = 2; isset($taken[$name]); $n++) {
            $name = $base . '_' . $n;
        }
        $taken[$name] = true;

        return $name;
    }

    /** A key-less item's `dropped:` label: compact JSON (strings verbatim), clipped to one line. */
    private static function itemLabel(mixed $item): string
    {
        $text = str_replace(["\r", "\n"], ' ', self::itemText($item));

        return \SugarCraft\Core\Util\Width::clipCells($text, 120, '...');
    }

    /**
     * P0-3: the loud refusal for a fan-out wider than
     * {@see Workflow::FAN_OUT_CEILING}, or null when $count fits. Never a
     * truncation: cutting the list to fit would be a silent cap, and the
     * author's tool for a deliberate one is `from.max`.
     */
    private static function fanOutCeilingRefusal(string $stageName, int $count, string $source, \DateTimeImmutable $startedAt, string $unit = 'files'): ?StageResult
    {
        if ($count <= Workflow::FAN_OUT_CEILING) {
            return null;
        }

        return new StageResult(
            stageName: $stageName,
            status: WorkflowStatus::Failed,
            error: $unit === 'files'
                ? sprintf(
                    'Stage \'%s\' expanded %d files from "%s"; the per-stage fan-out ceiling is %d — narrow the glob or set from.max',
                    $stageName,
                    $count,
                    $source,
                    Workflow::FAN_OUT_CEILING,
                )
                : sprintf(
                    'Stage \'%s\' expanded %d items from %s; the per-stage fan-out ceiling is %d — set from.max',
                    $stageName,
                    $count,
                    $source,
                    Workflow::FAN_OUT_CEILING,
                ),
            startedAt: $startedAt,
            completedAt: new \DateTimeImmutable(),
        );
    }

    /**
     * P0-3 "no silent caps": the record a `from.max` truncation leaves on
     * its stage output, as `[header, tail]`. The header line goes ABOVE the
     * agents' output so a `capture: true` preview (the first 2 KiB) always
     * shows it; the tail — one `dropped:` line per cut path, in expansion
     * order — goes below, so with capture on the full list lives in the
     * capture file and without it the list rides the output. Both are empty
     * when nothing was dropped: an un-truncated wave's output is
     * byte-identical to a wave without `max:`.
     *
     * @param list<string> $dropped
     * @return array{0: string, 1: string}
     */
    private static function fromTruncationNotice(int $kept, int $matched, ?int $max, array $dropped): array
    {
        if ($dropped === []) {
            return ['', ''];
        }

        $header = sprintf(
            '[from: kept %d of %d matches (max: %d); %d dropped, listed at the end of this output]',
            $kept,
            $matched,
            (int) $max,
            count($dropped),
        );
        $tail = '';
        foreach ($dropped as $path) {
            $tail .= "\ndropped: " . $path;
        }

        return [$header . "\n", $tail];
    }

    /**
     * Turn a task's declared tool NAMES into the typed `?list<Tool>` a
     * {@see CompleteRequest} carries to a provider.
     *
     * ## THE DEFECT THIS ENDS (E641)
     *
     * Every `tools:` handoff into a CompleteRequest used to pass
     * {@see WorkflowTask::$tools} straight through — a `list<string>` of
     * names. That is the correct shape for {@see Agent::$tools} (a carrier of
     * declarations, resolved later by {@see AgentManager::resolveGrantedTools()}
     * or not at all) and the wrong shape for a provider request: every
     * provider either type-hints its `formatTools()` closure parameter as
     * {@see Tool} ({@see \SugarCraft\Code\Providers\OpenAIProvider}) or calls
     * `->name()` on each entry ({@see \SugarCraft\Code\Providers\ClaudeCodeProvider}).
     * A string reaching either is a fatal TypeError/`BadMethodCall`, and it
     * was latent only because the worker on this path never consulted a
     * provider. Resolving HERE, at the one boundary both shapes meet, makes
     * the illegal state unrepresentable downstream: after this method a
     * `CompleteRequest::$tools` is either null or a list of verified Tools.
     *
     * ## `[]` AND NULL MEAN THE SAME THING, AND `[]` NEVER TRAVELS
     *
     * {@see WorkflowTask::$tools} defaults to `[]`, so "task declares no
     * tools" arrives here as the empty list — far more often than as the
     * deliberate "grant exactly nothing" an empty array would otherwise read
     * as. How providers branch settles the question: every one of them gates
     * its tool block on `$request->tools !== null`, so a literal `[]` passes
     * the gate and goes on the wire as an empty `tools` parameter — a
     * different request than one with no `tools` at all (OpenAI rejects
     * `tools: []` outright; {@see \SugarCraft\Code\Providers\SglangProvider::defaultTopP()}
     * reads the two the same, but it is the only provider that does). This
     * engine therefore normalizes the empty declaration to null, the same
     * reading {@see AgentManager::resolveGrantedTools()} documents for the
     * delegation path ("NO DECLARATION IS NOT AN EMPTY GRANT") — the two
     * seams now answer the question identically.
     *
     * A DECLARED `tools: []` IS NOT THIS CASE (C6): it means "no tools", and
     * it travels as {@see SubAgent::$toolless}, not as an empty request list
     * — the request still carries null, and the executor withholds the
     * session's set on the flag ({@see WorkflowTask::declaresNoTools()}).
     *
     * ## REGISTRY-ORDER, EXACT-NAME, FAIL-LOUD
     *
     * Selection iterates the REGISTRY, not the declaration list: registry
     * order is the documented wire order (`Bootstrap::tools()`), and iterating
     * it dedupes `['Bash','Bash']` by construction. Unlike
     * {@see AgentManager::resolveGrantedTools()} this takes EXACT names, not
     * PermissionRule patterns: a workflow declaration is parsed by
     * {@see WorkflowRegistry::requireToolList()} as plain names, and a
     * `Bash(git *)`-style pattern cannot select a Tool here — argument-scoped
     * grants are enforced per call, one layer down, where arguments exist. So
     * a pattern-shaped declaration resolves to nothing and throws, which is
     * the loud answer; the quiet one (skipping it) is this same bug wearing
     * the typo's hat: the model would be offered a smaller roster than the
     * stage's prompt claims. An unresolved name throws rather than degrading,
     * and {@see runFromWorkflow()}'s per-stage catch already turns a
     * \Throwable into that stage's failed StageResult — same delivery shape
     * as {@see refuseDeniedTools()}.
     *
     * A Bash grant also brings the background-shell tools it needs, where the
     * registry has them ({@see AgentManager::ridesWithBash()}), and Bash is
     * fitted to what is there: a stage agent was otherwise told to read its
     * shell with a tool it did not have.
     *
     * @param list<string> $denials the stage agent's `disallowedTools`
     *
     * @return ?list<Tool> null when nothing is declared or nothing can be
     *                      resolved (no registry wired); otherwise one Tool
     *                      per declared name, in registry order.
     * @throws \RuntimeException When a declaration is not a non-empty string,
     *         names no tool in the registry, or the registry holds a non-{@see Tool}.
     */
    private function resolveRequestTools(array $taskTools, array $denials = []): ?array
    {
        if ($taskTools === []) {
            return null;
        }

        if ($this->toolRegistry === null) {
            // No registry supplied at all: the names cannot be typed, and the
            // alternative — shipping the raw strings — is the E641 fatal.
            // Toolless is the documented AgentManager reading of this state.
            return null;
        }

        // Each declaration by its tool-NAME half, so an argument-scoped grant
        // (`Bash(git *)`) puts `Bash` on the wire and the stage agent's
        // SubAgentGrantHook ({@see EngineExecutor}) holds every call to the
        // argument half — the same split Task's grants get
        // ({@see AgentManager::grantedToolsFor()}). A malformed pattern is
        // refused here, never read as a name that happens to match nothing.
        $declared = [];
        foreach ($taskTools as $tool) {
            if (!is_string($tool) || $tool === '') {
                throw new StageConfigRefusal(sprintf(
                    'A workflow task declares a tool that is not a non-empty tool name (%s); it cannot be resolved against the tool registry.',
                    StageCondition::plainKind($tool),
                ));
            }

            $declared[$tool] = self::declaredToolName($tool);
        }

        $resolved = [];
        $matched = [];
        foreach ($this->toolRegistry as $tool) {
            if (!$tool instanceof Tool) {
                throw new \RuntimeException(sprintf(
                    'The tool registry holds a non-%s entry (%s); a workflow tool grant cannot be built from it.',
                    Tool::class,
                    StageCondition::plainKind($tool),
                ));
            }

            // Every declaration that names this tool is marked, not only the
            // first: `["Bash(git *)", "Bash(awk *)"]` are two argument scopes
            // of one tool, and stopping at the first left the second
            // "unmatched" and refused a grant the linter had passed. The tool
            // itself goes on the wire once.
            $hit = false;
            foreach ($declared as $declaration => $namePattern) {
                if (PermissionRule::matchesToolName($namePattern, $tool->name())) {
                    $matched[$declaration] = true;
                    $hit = true;
                }
            }
            if ($hit || AgentManager::ridesWithBash($tool->name(), $taskTools, $denials)) {
                $resolved[] = $tool;
            }
        }

        foreach (array_keys($declared) as $name) {
            if (!isset($matched[$name])) {
                throw new StageConfigRefusal(sprintf(
                    'A workflow task declares tool "%s", which this session\'s tool registry does not contain. The stage cannot be dispatched with a smaller roster than its prompt describes.',
                    $name,
                ));
            }
        }

        return \SugarCraft\Code\Tools\BuiltIn\Bash::fitToRoster($resolved);
    }

    /**
     * The tool-name half of a `tools:` declaration — `Bash` for `Bash(git *)`,
     * the declaration itself for a bare name — through the one parser the
     * grant matcher uses ({@see PermissionRule}).
     *
     * @throws \RuntimeException on a malformed pattern, naming why.
     */
    public static function declaredToolName(string $declaration): string
    {
        $reason = PermissionRule::patternRejectionReason($declaration);
        if ($reason !== null) {
            throw new StageConfigRefusal(sprintf(
                'A workflow task declares the tool pattern "%s", which %s.',
                $declaration,
                $reason,
            ));
        }

        return (new PermissionRule($declaration, PermissionAction::Allow))->toolNamePattern();
    }

    /**
     * Refuse a task whose DECLARED tool list contains a tool this engine's
     * {@see PermissionGate} denies.
     *
     * The check a workflow definition can actually be held to. A stage names
     * its tools in the definition — `tools: [Bash, Write]` — and since a
     * workflow may be checked into a cloned repository, that list is untrusted
     * input describing capability the session's own policy may refuse. Denying
     * it here, before {@see AgentWorkerPool} is handed anything, is the one
     * evaluation this layer can make on its own: it needs no UI (unlike an
     * `Ask`) and no in-flight tool call (unlike per-call gating, which has
     * nothing to gate while ProcessExecutor's worker is a simulation — see the
     * constructor).
     *
     * Asked through {@see PermissionGate::refuses()}, which takes a
     * {@see ToolDeclaration} and is the gate's READ-ONLY entry point. Not
     * `evaluate()`, and the difference is not stylistic: `evaluate()` records
     * its Auto-mode outcome, and a name-only call classifies as safe, so the
     * first version of this method reset the session gate's consecutive-block
     * counter once per declared tool per stage — disarming the three-strike
     * escalation to `Ask` that is Auto mode's only route to a human decision.
     * See {@see ToolDeclaration} for the measured sequence.
     *
     * WHICH MODES CAN ACTUALLY REFUSE, measured per mode rather than asserted
     * (the table lives on {@see PermissionGate::refuses()}), because "the gate
     * refuses denied declarations" reads as more than it is:
     *
     * - `dont-ask` refuses every non-read-only declaration. The example the
     *   README cites, and the one the tests drive.
     * - `plan` refuses `Edit`, `Write` and `mcp__*`, but NOT `Bash`: Plan's
     *   write test for Bash reads the command's redirection out of the
     *   arguments, and a declaration has none.
     * - `auto` refuses nothing through its mode evaluator — the
     *   {@see \SugarCraft\Code\Permissions\SafetyClassifier} judges arguments,
     *   and a bare tool name is never dangerous to it. An explicit `Deny` RULE
     *   still refuses under `auto`, and that is the whole of it. Auto's real
     *   enforcement is per-call, at whichever layer runs the call.
     * - `default`, `accept-edits` and `bypass-permissions` refuse nothing; the
     *   first two `Ask`, which is deliberately not a refusal (below).
     *
     * Only `Deny` refuses. `Ask` is not a refusal because settling one requires
     * the blocking permission prompt, and an engine that treated "would have
     * asked" as "no" would make every write-capable stage unrunnable in
     * {@see \SugarCraft\Code\Permissions\PermissionMode::Default} — a policy
     * change dressed up as a safety check.
     *
     * The declaration carries the NAME only, so an argument-sensitive rule
     * (`Bash(rm *)`) cannot match here and is left to the call site that has
     * the arguments. A name-pattern rule (`Bash`, `Bash*`) does match.
     *
     * @throws \RuntimeException When any declared tool is denied, and when the
     *         declared list is not a list of non-empty strings at all. Both are
     *         thrown rather than returned: {@see runFromWorkflow()} already
     *         wraps every stage executor in a catch that turns a \Throwable
     *         into a failed StageResult carrying its message, so this reaches
     *         the user as the stage failure it is, on all four stage types,
     *         with no new plumbing.
     */
    private function refuseDeniedTools(WorkflowTask $task, string $where): void
    {
        $gate = $this->runGate();
        if ($gate === null) {
            return;
        }

        foreach ($task->tools as $tool) {
            // Refused, not skipped. The YAML loader cannot produce a non-string
            // tool name any more ({@see WorkflowRegistry::requireToolList()}),
            // but the PHP DSL's `->tools([42])` can, and silently dropping an
            // entry INSIDE a safety check is the failure mode with no upper
            // bound on how wrong it can be: the caller believes the list was
            // examined. CONTRIBUTING.md's "no silent failures" applies with
            // extra force here.
            if (!is_string($tool) || $tool === '') {
                throw new StageConfigRefusal(sprintf(
                    '%s declares a tool that is not a non-empty tool name (%s), so its permissions cannot be checked.',
                    $where,
                    StageCondition::plainKind($tool),
                ));
            }

            if ($gate->refuses(new ToolDeclaration(self::declaredToolName($tool)))) {
                throw new StageConfigRefusal(sprintf(
                    '%s declares tool "%s", which this session\'s permission mode (%s) denies.',
                    $where,
                    $tool,
                    // In a background run the mode may be another's than the user has before him.
                    $gate->mode()->value . ($gate->modeSource() === null ? '' : ', from ' . $gate->modeSource()),
                ));
            }
        }
    }

    /**
     * The FIRST declaration refusal anywhere in a whole workflow, or null when
     * nothing in it is refused.
     *
     * The per-stage checks below ({@see executeStage()},
     * {@see executePipelineStage()}, {@see executeVerificationStage()},
     * {@see executeParallelStage()}) each fire as their own stage starts, which
     * is one level too late for the argument they were introduced with: a
     * 5-stage workflow whose stage 5 declares a refused tool ran four stages'
     * worth of real agent work first. The reason a pipeline checks all of its
     * steps up front is the same reason a workflow must check all of its
     * stages up front — the refusal is knowable from the definition alone,
     * before anything is dispatched.
     *
     * The per-stage checks stay, and are not redundant: every stage executor is
     * a private method with its own build-then-dispatch sequence, and they are
     * what guarantees the property for a future caller that runs one stage
     * without coming through {@see runFromWorkflow()}. This is the earlier of
     * two nets, not a replacement for the tighter one.
     *
     * @return array{0: string, 1: string}|null The offending stage's name and
     *         the refusal message, so the caller can report it as that stage's
     *         failure rather than as a nameless workflow error.
     */
    private function firstDeclarationRefusal(Workflow $workflow): ?array
    {
        if ($this->runGate() === null) {
            return null;
        }

        foreach ($workflow->stages as $stage) {
            $stageName = $stage['name'] ?? 'unknown';
            $stageType = $stage['type'] ?? '';

            // Every WorkflowTask a stage of this type will dispatch, paired
            // with the label refuseDeniedTools() would have used for it, so
            // the up-front message is the same text the per-stage check emits.
            $checks = [];
            if ($stageType === 'stage') {
                // Every task, labelled as executeStage() labels it: checking
                // only the first let a later task's refused tool through until
                // its stage started, after the earlier stages had run.
                $tasks = array_values($stage['tasks'] ?? []);
                foreach ($tasks as $i => $task) {
                    $checks[] = [$task, count($tasks) > 1 ? "Stage '{$stageName}' task #" . ($i + 1) : "Stage '{$stageName}'"];
                }
            } elseif ($stageType === 'parallel') {
                foreach ($stage['tasks'] ?? [] as $task) {
                    $checks[] = [$task, "Parallel stage '{$stageName}'"];
                }
            } elseif ($stageType === 'pipeline') {
                foreach ($stage['stages'] ?? [] as $nested) {
                    $checks[] = [
                        ($nested['tasks'] ?? [])[0] ?? null,
                        "Pipeline stage '{$stageName}' step '" . ($nested['name'] ?? 'unknown') . "'",
                    ];
                }
            } elseif ($stageType === 'verification') {
                $checks[] = [$stage['task'] ?? null, "Verification stage '{$stageName}' task"];
                $checks[] = [$stage['verifier'] ?? null, "Verification stage '{$stageName}' verifier"];
            } elseif ($stageType === 'review-fix') {
                // Reviewers, judge and fixer alike: a slot this walk skips
                // would put its tools on the wire unchecked.
                foreach (ReviewFixSpec::stageTasks($stage) as [$slot, $task]) {
                    $checks[] = [$task, "Review-fix stage '{$stageName}' {$slot}"];
                }
            } elseif ($stageType === 'map') {
                foreach (self::mapStepTasks($stage) as [$label, $task]) {
                    $checks[] = [$task, "Map stage '{$stageName}' {$label}"];
                }
            }

            foreach ($checks as [$task, $where]) {
                if (!$task instanceof WorkflowTask) {
                    // A malformed stage is the stage executor's error to
                    // report, with the message it already has for it. Not
                    // this method's — pre-flight only answers the permission
                    // question.
                    continue;
                }

                try {
                    $this->refuseDeniedTools($task, $where);
                } catch (\RuntimeException $e) {
                    return [$stageName, $e->getMessage()];
                }
            }
        }

        return null;
    }

    /**
     * Whole-workflow pre-flight for what the definition and this session's
     * engine alone decide, on EVERY task and map step — not only the
     * permission question {@see firstDeclarationRefusal()} answers: a tool
     * the registry does not hold (or a malformed tool pattern), and an
     * `outputSchema` on a provider that cannot make the tool call the schema
     * is enforced through. Either fails every agent that reaches it, so a run
     * that would meet one refuses before anything is dispatched rather than
     * after earlier stages (or 40 map items' first steps) did real work.
     *
     * A model ask is resolved here too: a name the session cannot serve is
     * not a refusal, but its one fallback notice is made now, before the
     * first agent starts.
     *
     * @return array{0: string, 1: string}|null
     */
    private function firstConfigRefusal(Workflow $workflow): ?array
    {
        $executor = $this->pool->executor() ?? $this->pool->forkedExecutor();
        $engine = $executor instanceof EngineExecutor ? $executor->engine() : null;

        foreach (self::everyTask($workflow) as [$stageName, $task]) {
            try {
                $this->resolveRequestTools($task->tools);
            } catch (StageConfigRefusal $e) {
                return [$stageName, "Stage '{$stageName}': {$e->getMessage()} Nothing was dispatched."];
            }
            if ($task->outputSchema !== null && $engine !== null && !$engine->provider()->supportsFunctionCalling()) {
                return [$stageName, sprintf(
                    "Stage '%s' task \"%s\" declares an outputSchema, but its provider (%s) cannot make tool calls, so it cannot constrain the answer to a schema; nothing was dispatched",
                    $stageName,
                    $task->name ?? $task->agentType,
                    $engine->provider()->name(),
                )];
            }
            if ($task->model !== null) {
                $this->stageModel($task, $this->stageAgent($task, ''));
            }
        }

        return null;
    }

    /**
     * Judges a plan's commands by the guards {@see executeCommandStage()} would run them under.
     *
     * @param ?bool $writtenInCall false for an included workflow: the user saved it, so no author's lists hold it
     */
    private function commandLint(?bool $writtenInCall = null): PlanCommandLint
    {
        return new PlanCommandLint($this->runGate(), $this->stageEngine()?->hookDispatcher() ?? $this->hookDispatcher, $this->environmentRoot, $this->callPlanLimits($writtenInCall));
    }

    /**
     * Whole-workflow pre-flight for what a `uses:` stage's CHILD body holds.
     *
     * A bound typo, a refused tool, a mis-anchored reject or an unresolvable
     * name inside an included workflow used to surface only when the parent
     * reached that stage — after every earlier stage had already run. This
     * walks each `uses:` stage now: loads the child (registry tiers: the same
     * lookup the dispatch will perform, so a child that fails here fails
     * there), runs the three body checks on it, then descends into the
     * child's own `uses:` stages. The refusal is reported as the PARENT's
     * stage failure with the child's name in the message. A cyclic or too-
     * deep leg ends this walk instead of refusing here: those two doors are
     * property of the dispatch chain itself, and the runtime already refuses
     * them at the offending stage with the full path in the message. Here
     * they only bound the descent so the walk itself terminates.
     *
     * @param array<int, string> $chain Chain walked so far, nearest-last, as
     *                                  executeIncludedWorkflow() computes it.
     * @param int  $firstStage the stage this run starts from: the commands of
     *                         those before it have run
     * @param bool $reached    false inside a stage a `when:` may skip
     * @param bool $now        whether the first stage to run starts at once, with the files as they are
     * @param list<int> $carriedInside the same as $firstStage inside that stage, one level down each
     * @return array{0: string, 1: string}|null
     */
    private function firstIncludedRefusal(Workflow $workflow, array $chain = [], int $firstStage = 0, bool $reached = true, bool $now = true, array $carriedInside = []): ?array
    {
        $chain = [...$chain, $workflow->name];

        foreach (array_values($workflow->stages) as $index => $stage) {
            if (!is_array($stage) || !array_key_exists('uses', $stage)) {
                continue;
            }

            $stageName = (string) ($stage['name'] ?? 'unknown');
            $includedName = (string) $stage['uses'];

            if (in_array($includedName, $chain, true) || count($chain) + 1 > self::MAX_USES_DEPTH) {
                continue;
            }

            try {
                $inner = $this->registry->load($includedName);
            } catch (\Throwable $e) {
                return [$stageName, sprintf(
                    "Stage '%s': included workflow '%s' cannot be loaded: %s Nothing was dispatched.",
                    $stageName,
                    $includedName,
                    $e->getMessage(),
                )];
            }

            $runs = $reached && $index >= $firstStage && !is_array($stage['when'] ?? null);
            $inside = $index === $firstStage ? $carriedInside : [];
            $refusal = $this->firstDeclarationRefusal($inner)
                ?? $this->firstRejectMisuse($inner)
                ?? $this->firstConfigRefusal($inner)
                ?? ($runs ? $this->commandLint(false)->firstRefusal($inner, $inside[0] ?? 0, $now && $index === $firstStage) : null)
                ?? $this->firstIncludedRefusal($inner, $chain, $inside[0] ?? 0, $runs, $now && $index === $firstStage, array_slice($inside, 1));

            if ($refusal !== null) {
                return [$stageName, sprintf(
                    "Included workflow '%s': %s",
                    $includedName,
                    $refusal[1],
                )];
            }
        }

        return null;
    }

    /**
     * Every task a workflow's stages hold, at any depth (a stage's tasks, a
     * parallel stage's agents, pipeline and map steps, a verification
     * stage's task and verifier), paired with its top-level stage's name.
     *
     * @return \Generator<int, array{0: string, 1: WorkflowTask}>
     */
    private static function everyTask(Workflow $workflow): \Generator
    {
        $walk = static function (mixed $node, string $stageName) use (&$walk): \Generator {
            if ($node instanceof WorkflowTask) {
                yield [$stageName, $node];

                return;
            }
            if (is_array($node)) {
                foreach ($node as $child) {
                    yield from $walk($child, $stageName);
                }
            }
        };

        foreach ($workflow->stages as $stage) {
            if (is_array($stage)) {
                yield from $walk($stage, (string) ($stage['name'] ?? 'unknown'));
            }
        }
    }

    /**
     * Whole-workflow pre-flight for reject() placement — gate-independent by
     * design ({@see firstDeclarationRefusal()} abstains without a permission
     * gate; a mis-anchored reject is a declaration bug, not a permission call).
     *
     * reject() rejects a VERDICT, and only a verification stage's verifier
     * produces one, so it is legal exactly there. A [stage name, message]
     * pair in the shape firstDeclarationRefusal() reports, folded into the
     * same refusal channel by the run pre-flight.
     *
     * @return array{0: string, 1: string}|null
     */
    private function firstRejectMisuse(Workflow $workflow): ?array
    {
        foreach ($workflow->stages as $stage) {
            $stageName = $stage['name'] ?? 'unknown';
            $stageType = $stage['type'] ?? '';

            // P1-2: a map step is judged by the slot it fills — only the
            // verifier of a `type: verification` step renders a verdict.
            if ($stageType === 'map') {
                foreach (self::mapStepTasks($stage) as [$label, $task, $isVerifier]) {
                    if ($isVerifier) {
                        continue;
                    }
                    if ($task->reject !== null) {
                        return [$stageName, self::rejectMisuseMessage("Map stage '{$stageName}' {$label}")];
                    }
                    if ($task->declaresPanel()) {
                        return [$stageName, self::panelMisuseMessage("Map stage '{$stageName}' {$label}")];
                    }
                }

                continue;
            }

            if ($stageType === 'verification') {
                $task = $stage['task'] ?? null;
                if ($task instanceof WorkflowTask && $task->reject !== null) {
                    return [$stageName, self::rejectMisuseMessage("Verification stage '{$stageName}' task slot")];
                }
                if ($task instanceof WorkflowTask && $task->declaresPanel()) {
                    return [$stageName, self::panelMisuseMessage("Verification stage '{$stageName}' task slot")];
                }

                continue;
            }

            $declared = [];
            if ($stageType === 'stage' || $stageType === 'parallel') {
                $declared = $stage['tasks'] ?? [];
            } elseif ($stageType === 'review-fix') {
                $declared = array_column(ReviewFixSpec::stageTasks($stage), 1);
            } elseif ($stageType === 'pipeline') {
                foreach ($stage['stages'] ?? [] as $nested) {
                    foreach ($nested['tasks'] ?? [] as $nestedTask) {
                        $declared[] = $nestedTask;
                    }
                }
            }

            foreach ($declared as $task) {
                if ($task instanceof WorkflowTask && $task->reject !== null) {
                    return [$stageName, self::rejectMisuseMessage("Stage '{$stageName}' (type '{$stageType}')")];
                }
                if ($task instanceof WorkflowTask && $task->declaresPanel()) {
                    return [$stageName, self::panelMisuseMessage("Stage '{$stageName}' (type '{$stageType}')")];
                }
            }
        }

        return null;
    }

    /** P1-4: one refusal sentence for every illegal votes/lenses/quorum anchor. */
    private static function panelMisuseMessage(string $label): string
    {
        return "{$label}: votes, lenses and quorum convene a verifier panel and belong on the verifier slot of a verification stage";
    }

    /** One refusal sentence for every illegal reject() anchor. */
    private static function rejectMisuseMessage(string $label): string
    {
        return "{$label}: reject() rejects a verifier VERDICT and belongs on the verifier slot of a verification stage";
    }

    /**
     * Scan a verifier's completed output against its reject() pattern.
     *
     * POLARITY: a MATCH rejects — the pattern names the text that means
     * "not good enough" (e.g. '/REJECT/', '/\bNEEDS-FIX\b/i'). The reason
     * carries the pattern and the matched line so the operator sees WHY the
     * verdict was refused, in the same error field a mechanical failure uses.
     *
     * A pattern that cannot compile at scan time reports INVALID, never
     * CLEAN: a rule that did not run must not read as a pass. (The common
     * path cannot reach here with such a pattern — TaskBuilder::reject()
     * refuses it at set time; a hand-built DTO cannot slip silently.) A
     * hand-built occurrence threshold below 1 reports INVALID for the same
     * reason: a rule that can never read clean must not read as clean.
     *
     * `atLeast` is the occurrence threshold carried from reject(): the
     * verdict is rejected only when the pattern matches at least that many
     * times. 1 — the default — is the match-once behavior, reason string
     * byte-identical.
     *
     * ESCALATION OVERRIDES VERDICTS. An `ESCALATE:` line makes this report
     * VERDICT_ESCALATED BEFORE any reject rule is consulted — a question
     * outranks a verdict, and unlike a rejection it must never re-dispatch
     * (retrying a question only asks it again). A null $pattern means no
     * reject rule is set: the scan then checks for the marker and otherwise
     * reports CLEAN.
     *
     * @return array{kind: string, reason: string}
     */
    private static function scanVerdict(?string $pattern, ?string $output, int $attemptsUsed, int $atLeast = 1): array
    {
        $text = $output ?? '';

        if (preg_match(self::ESCALATION_PATTERN, $text, $asked, PREG_OFFSET_CAPTURE) === 1) {
            $line = self::matchedLine($text, (int) $asked[0][1]);
            $after = $attemptsUsed > 1 ? " [after {$attemptsUsed} attempts]" : '';

            return [
                'kind' => self::VERDICT_ESCALATED,
                'reason' => self::ESCALATION_MARKER . "verifier asked for a human decision on: \"{$line}\""
                    . ' [not retried — the run stops for a person; answer it, then /workflow resume'
                    . ' re-runs this stage]' . $after,
            ];
        }

        if ($pattern === null) {
            return ['kind' => self::VERDICT_CLEAN, 'reason' => ''];
        }

        if ($atLeast < 1) {
            return [
                'kind' => self::VERDICT_INVALID,
                'reason' => "verdict scan failed closed: reject occurrence threshold {$atLeast} is not a positive"
                    . ' number of matches [the stage cannot pass under a rule that can never read clean]',
            ];
        }

        $count = @preg_match_all($pattern, $text, $hits, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        if ($count === false) {
            return [
                'kind' => self::VERDICT_INVALID,
                'reason' => "verdict scan failed closed: reject pattern '{$pattern}' is not a valid PCRE: "
                    . TaskBuilder::pcreErrorText() . ' [the stage cannot pass under a rule that never ran]',
            ];
        }

        if ($count < $atLeast) {
            return ['kind' => self::VERDICT_CLEAN, 'reason' => ''];
        }

        $line = self::matchedLine($text, (int) ($hits[0][0][1] ?? 0));
        $attempts = $attemptsUsed > 1 ? " [failed on all {$attemptsUsed} attempts]" : '';
        // The threshold clause rides only the multi-occurrence form; the
        // default-1 reason stays byte-identical to the match-once wording.
        $threshold = $atLeast > 1 ? " {$count} of at least {$atLeast} matches" : '';

        return [
            'kind' => self::VERDICT_REJECTED,
            'reason' => "verdict rejected: verifier output matched {$pattern}{$threshold} on: \"{$line}\"{$attempts}",
        ];
    }

    /**
     * The control-char-free, length-clipped line of $output that contains
     * the match at $offset — safe to embed in a one-line stage error.
     */
    private static function matchedLine(string $text, int $offset): string
    {
        $lineStart = strrpos(substr($text, 0, max(0, $offset)), "\n");
        $rest = substr($text, $lineStart === false ? 0 : $lineStart + 1);
        $newline = strpos($rest, "\n");
        $line = $newline === false ? $rest : substr($rest, 0, $newline);

        // Control bytes (including the CR of CRLF pairs and terminal escapes'
        // own ESC) would corrupt the error line; they read as spaces here.
        $line = trim((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $line));
        $line = str_replace('"', '\\"', $line);

        $line = \SugarCraft\Core\Util\Width::clipCells($line, 160, '...');

        return $line === '' ? '(blank line)' : $line;
    }

    /**
     * Interpolate the strings inside a `with:` seed without reshaping it.
     *
     * A container seed (a list or an object) carries its shape into the
     * included run's start context — only the string leaves are token-
     * expanded, recursively; keys ride untouched (an interpolated key would
     * silently relocate the value). Scalars return as-is: the start context
     * accepts typed values, and a `3` seed reaching the inner run as int 3
     * is the truthful round-trip of what the author wrote.
     *
     * A string that is one token and nothing else hands a list or an object on
     * as such, so that the included workflow can fan out over it.
     *
     * @param mixed $value   A declaration-list value from a `with:` sub-map.
     * @param array $context The composing stage's run context.
     * @return mixed The seed with every string leaf interpolated.
     */
    private function interpolateSeed(mixed $value, array $context): mixed
    {
        if (is_array($value)) {
            $seed = [];

            foreach ($value as $key => $entry) {
                $seed[$key] = $this->interpolateSeed($entry, $context);
            }

            return $seed;
        }

        return is_string($value) ? self::containerOf($value, $context) ?? $this->interpolateContext($value, $context) : $value;
    }

    /**
     * The list or object that $text names when it is one token and nothing
     * else, looked up as {@see interpolateContext()} does; null for any other.
     *
     * @param array<array-key, mixed> $context
     */
    private static function containerOf(string $text, array $context): mixed
    {
        if (preg_match('/^\{\{([a-zA-Z_][a-zA-Z0-9_]*)(?:\.([A-Za-z0-9_~\/.\-]+))?\}\}$/D', trim($text), $token) !== 1) {
            return null;
        }
        [$name, $pointer] = [$token[1], $token[2] ?? null];
        $fanOut = $context[self::FAN_OUT_ITEM_CONTEXT_KEY] ?? null;
        if ($name === 'item' && is_array($fanOut) && array_key_exists('item', $fanOut)) {
            $value = $pointer === null ? $fanOut['item'] : JsonPointer::resolve($fanOut['item'], $pointer)['value'];
        } elseif ($pointer === null) {
            $value = $context[$name] ?? null;
        } else {
            $row = $context[self::TYPED_RESULTS_CONTEXT_KEY][$name] ?? null;
            $value = is_string($row) && $pointer !== 'results' && !isset($context["{$name}.{$pointer}"]) ? self::jsonPointerValue($row, $pointer) : null;
        }

        return is_array($value) || is_object($value) ? $value : null;
    }

    /**
     * Interpolate {{variable}}, {{name.results}}, {{name.<pointer>}}, and
     * {{stageName.output}} tokens in a string.
     *
     * - `{{item}}`, `{{item.<pointer>}}` and `{{index}}` (P1-1) resolve first,
     *   and only on a `from:` fan-out item, from
     *   {@see FAN_OUT_ITEM_CONTEXT_KEY}: the item (a string verbatim, any
     *   other value as compact JSON), an RFC 6901 leaf of it (same
     *   {@see JsonPointer} rules; a string verbatim, a scalar in its
     *   interpolated spelling, a container as compact JSON, a miss left
     *   verbatim) and its 0-based position. The item wins over a context
     *   key or result named `item`/`index`.
     * - `{{name.results}}` is replaced with one agent's output, from the
     *   {@see RESULTS_CONTEXT_KEY} map ({@see resultKey()} names its entries).
     * - `{{name.<pointer>}}` addresses the agent's typed JSON row (the
     *   {@see TYPED_RESULTS_CONTEXT_KEY} map) with an RFC 6901 pointer, so
     *   `{{build.summary}}` and `{{build.items/0/id}}` reach document
     *   leaves. The reserved tails `results` and `output` are not
     *   pointers — they belong to the dedicated forms below and are left
     *   for them, whichever way the run() ordering resolves.
     * - `{{stageName.capture}}` is the path of the file with that output, and
     *   `{{run.id}}`, `{{run.name}}` and `{{run.dir}}` are the run's own
     *   ({@see RunTokens}); a typed answer that has such a member wins.
     * - `{{stageName.output}}` is replaced with the output of a prior stage result.
     * - `{{variable}}` is replaced with $context['variable'].
     *
     * Substitution runs in that order. Every value is spliced in through a
     * placeholder after the last pass, so what an agent answered, a command
     * printed or the context holds is data: a `{{token}}` in it stays as it
     * is, whoever wrote it.
     *
     * An unresolved token is left as written. A bare `{{variable}}` whose
     * context value is an ARRAY (or a JSON-serializable object) renders as
     * compact JSON (P1-1: `context` may carry real lists now, and a prompt
     * that names one wants its contents, not the raw braces). Any other
     * non-string, non-number value — a bool, null, a resource — is still
     * left verbatim: a `runFromPhp()` caller can put anything in the
     * context, and a value reaching the replacement used to be a TypeError
     * that failed the stage — after the agents before it had run.
     *
     * @param string $text    The text containing interpolation tokens.
     * @param array  $context Current workflow context.
     * @return string Interpolated text.
     */
    private function interpolateContext(string $text, array $context): string
    {
        $results = $context[self::RESULTS_CONTEXT_KEY] ?? [];
        $results = is_array($results) ? $results : [];

        $typedRows = $context[self::TYPED_RESULTS_CONTEXT_KEY] ?? [];
        $typedRows = is_array($typedRows) ? $typedRows : [];

        // P1-1: lift the item tokens out before any other pass sees them.
        $spliced = [];
        $nonce = "\x00" . bin2hex(random_bytes(6)) . ':';
        $splice = static function (string $value) use ($nonce, &$spliced): string {
            $placeholder = $nonce . count($spliced) . "\x00";
            $spliced[$placeholder] = $value;

            return $placeholder;
        };
        $fanOut = $context[self::FAN_OUT_ITEM_CONTEXT_KEY] ?? null;
        if (is_array($fanOut) && array_key_exists('item', $fanOut)) {
            $text = (string) preg_replace_callback(
                '/\{\{(?:item(?:\.([A-Za-z0-9_~\/.\-]+))?|index)\}\}/',
                static function (array $matches) use ($fanOut, $splice): string {
                    if ($matches[0] === '{{index}}') {
                        $value = (string) (int) ($fanOut['index'] ?? 0);
                    } elseif (($matches[1] ?? '') === '') {
                        $value = self::itemText($fanOut['item']);
                    } else {
                        $hit = JsonPointer::resolve($fanOut['item'], $matches[1]);
                        if (!$hit['found']) {
                            return $matches[0];
                        }
                        $value = self::itemText($hit['value']);
                    }

                    return $splice($value);
                },
                $text,
            );
        }

        // P1-7: `{{budget.remaining}}` — tokens left under the run's ceiling.
        // Only a run WITH a token ceiling claims it; without one the token
        // falls through to the ordinary passes (verbatim, normally).
        $remaining = $this->budgetRemaining();
        if ($remaining !== null) {
            $text = str_replace('{{budget.remaining}}', (string) $remaining, $text);
        }

        $text = preg_replace_callback(
            '/\{\{([a-zA-Z_][a-zA-Z0-9_]*)\.results\}\}/',
            static function (array $matches) use ($results, $context, $splice): string {
                $value = self::interpolatable($results[$matches[1]] ?? null);

                return $value !== null ? $splice($value) : (isset($context[self::ABSENT_CONTEXT_KEY][$matches[1]]) ? '' : $matches[0]);
            },
            $text
        );

        $text = preg_replace_callback(
            '/\{\{([a-zA-Z_][a-zA-Z0-9_]*)\.([A-Za-z0-9_~\/.\-]+)\}\}/',
            function (array $matches) use ($typedRows, $context, $splice): string {
                if ($matches[2] === 'results' || $matches[2] === 'output') {
                    return $matches[0];
                }
                $own = $this->runTokenValue($matches[1], $matches[2], $typedRows, $context);
                if ($own !== null) {
                    return $splice($own);
                }
                // P1-3: `{{<stage>.failed}}` reads a minSuccess stage's
                // casualty list; only a stage that recorded one claims the
                // tail, so a typed row's own `failed` leaf still resolves.
                if ($matches[2] === 'failed' && is_string($context[$matches[1] . '.failed'] ?? null)) {
                    return $splice($context[$matches[1] . '.failed']);
                }
                // P1-4: `{{<stage>.votes}}` reads a verifier panel's votes
                // the same way — only a stage that convened one claims it.
                if ($matches[2] === 'votes' && is_string($context[$matches[1] . '.votes'] ?? null)) {
                    return $splice($context[$matches[1] . '.votes']);
                }
                $typed = $typedRows[$matches[1]] ?? null;
                if (!is_string($typed)) {
                    return isset($context[self::ABSENT_CONTEXT_KEY][$matches[1]]) ? '' : $matches[0];
                }
                $leaf = self::jsonPointerValue($typed, $matches[2]);
                if (is_bool($leaf)) {
                    return $leaf ? 'true' : 'false';
                }
                $value = is_array($leaf) ? self::itemText($leaf) : self::interpolatable($leaf);

                return $value === null ? $matches[0] : $splice($value);
            },
            $text
        );

        $text = preg_replace_callback(
            '/\{\{([a-zA-Z_][a-zA-Z0-9_]*)\.output\}\}/',
            static function (array $matches) use ($context, $splice): string {
                $value = self::interpolatable($context[$matches[1] . '.output'] ?? null);

                return $value === null ? $matches[0] : $splice($value);
            },
            $text
        );

        $text = preg_replace_callback(
            '/\{\{([a-zA-Z_][a-zA-Z0-9_]*)\}\}/',
            static fn (array $matches): string => self::interpolatable($context[$matches[1]] ?? null)
                ?? self::contextJson($context[$matches[1]] ?? null)
                ?? $matches[0],
            $text
        );

        return $spliced === [] ? $text : strtr($text, $spliced);
    }

    /**
     * What `{{run.<member>}}` or `{{<stage>.capture}}` reads as, or null when
     * the token is neither here.
     *
     * @param array<array-key, mixed> $typedRows
     * @param array<array-key, mixed> $context
     * @throws \RuntimeException when the file of a capture could not be written
     */
    private function runTokenValue(string $name, string $tail, array $typedRows, array $context): ?string
    {
        if ($name === 'run' && isset($this->runTokens[$tail])) {
            return isset($typedRows['run']) || isset($context['run.output']) ? null : $this->runTokens[$tail];
        }
        if ($tail !== 'capture' || (is_string($typedRows[$name] ?? null) && self::jsonPointerValue($typedRows[$name], $tail) !== null)) {
            return null;
        }
        if (isset($this->lostCaptures[$name])) {
            throw new \RuntimeException("{{{$name}.capture}} has no file: {$this->lostCaptures[$name]}; resume the run to write it again");
        }

        return is_string($context[$name . '.capture'] ?? null) ? $context[$name . '.capture'] : null;
    }

    /** $value as interpolated text, or null when it is not text a prompt can carry. */
    private static function interpolatable(mixed $value): ?string
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : null;
    }

    /**
     * P1-1: an array (or JSON-serializable object) context value as compact
     * JSON — the one spelling a list handed in as `context` takes in a
     * prompt. Null for anything else, so the caller leaves the token as is.
     */
    private static function contextJson(mixed $value): ?string
    {
        if (!is_array($value) && !$value instanceof \JsonSerializable && !$value instanceof \stdClass) {
            return null;
        }
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($json) ? $json : null;
    }

    /**
     * P1-1: a fan-out item (or a leaf of one) as prompt text — a string
     * verbatim, a bool as `true`/`false`, a number in its PHP string form
     * (what `{{stage.<pointer>}}` splices), anything else (containers, JSON
     * null) as compact JSON.
     */
    private static function itemText(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        return is_string($json) ? $json : '';
    }

    /**
     * The name an agent's output is recorded under for `{{name.results}}`:
     * its task's own name, else $fallback — the stage name for a sequential
     * stage or a verification task, the step name for a pipeline step,
     * `<stage>_verifier` for a verifier, `<stage>_<n>` for a parallel agent.
     *
     * AUDIT WF-3: the fallback used to be the agent TYPE, so every unnamed
     * stage on the default `coder` agent wrote the same `coder` entry.
     */
    private static function resultKey(?string $taskName, string $fallback): string
    {
        return $taskName !== null && $taskName !== '' ? $taskName : $fallback;
    }

    /**
     * $context with each record's output written into its
     * {@see RESULTS_CONTEXT_KEY} map, in record order — a later record with
     * the same name overwrites an earlier one, as a later stage's does.
     *
     * A record from a schema'd stage additionally stores its decoded
     * payload, re-encoded as a JSON string in the separate
     * {@see TYPED_RESULTS_CONTEXT_KEY} map keyed by the same result name,
     * so `{{name.<pointer>}}` can address leaves of the document. The text
     * row is written first and byte-identical either way, and the two maps
     * never share a slot: a dotted result name (fan-out tasks are named by
     * relative path) cannot impersonate or clobber another task's typed
     * row. A stage whose output the schema could not constrain (no schema,
     * or never valid JSON) simply gains no typed row, and pointer
     * references to it stay verbatim.
     *
     * @param array<array-key, mixed> $context
     * @param list<array{key: string, result: AgentResult, schema: bool}> $records
     * @return array<array-key, mixed>
     */
    private static function withResults(array $context, array $records): array
    {
        if ($records === []) {
            return $context;
        }

        $results = $context[self::RESULTS_CONTEXT_KEY] ?? [];
        $results = is_array($results) ? $results : [];
        $typed = $context[self::TYPED_RESULTS_CONTEXT_KEY] ?? [];
        $typed = is_array($typed) ? $typed : [];
        foreach ($records as $record) {
            $text = $record['result']->output ?? '';
            $results[$record['key']] = $text;
            if (!$record['schema']) {
                continue;
            }
            $decoded = json_decode($text, true);
            if (!is_array($decoded)) {
                continue;
            }
            $encoded = json_encode($decoded);
            if (is_string($encoded)) {
                $typed[$record['key']] = $encoded;
            }
        }
        $context[self::RESULTS_CONTEXT_KEY] = $results;
        if ($typed !== []) {
            $context[self::TYPED_RESULTS_CONTEXT_KEY] = $typed;
        }

        return $context;
    }

    /**
     * $context in which the stage $name and the agents in it have answered with
     * nothing, as opposed to a name that no stage has.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private static function withAbsent(array $context, Workflow $workflow, string $name): array
    {
        foreach ($workflow->stages as $stage) {
            if (is_array($stage) && ($stage['name'] ?? null) === $name) {
                return self::withoutAnswerOf($context, $stage);
            }
        }

        return $context;
    }

    /**
     * @param array<array-key, mixed> $context
     * @param array<array-key, mixed> $stage a stage or a map step
     * @return array<array-key, mixed>
     */
    private static function withoutAnswerOf(array $context, array $stage): array
    {
        $absent = is_array($context[self::ABSENT_CONTEXT_KEY] ?? null) ? $context[self::ABSENT_CONTEXT_KEY] : [];
        $names = array_fill_keys(StageNames::of($stage), true);
        $context[self::ABSENT_CONTEXT_KEY] = $absent + $names;
        foreach ([self::RESULTS_CONTEXT_KEY, self::TYPED_RESULTS_CONTEXT_KEY] as $key) {
            if (is_array($context[$key] ?? null)) {
                $context[$key] = array_diff_key($context[$key], $names);
            }
        }

        return $context;
    }

    /**
     * $context with a typed row for a parallel stage whose agents' answers a
     * later fan-out reads together: the array of them ({@see PointerSpread::gathered()}).
     *
     * @param array<array-key, mixed> $context
     * @param list<array{result: AgentResult, schema: bool}> $records
     * @param bool $keep leave a row that is there already: the record's, of which $records is a copy
     * @return array<array-key, mixed>
     */
    private static function withGathered(array $context, string $stage, array $records, bool $keep = false): array
    {
        $typed = is_array($context[self::TYPED_RESULTS_CONTEXT_KEY] ?? null) ? $context[self::TYPED_RESULTS_CONTEXT_KEY] : [];
        if ($keep && is_string($typed[$stage] ?? null)) {
            return $context;
        }
        unset($typed[$stage]);
        $answers = [];
        foreach ($records as $record) {
            $answer = $record['schema'] && $record['result']->status === AgentStatus::Completed ? json_decode((string) $record['result']->output, true) : null;
            if (is_array($answer)) {
                $answers[] = $answer;
            }
        }
        if ($answers !== []) {
            $typed[$stage] = self::compactJson($answers);
        }
        $context[self::TYPED_RESULTS_CONTEXT_KEY] = $typed;

        return $context;
    }

    /**
     * RFC 6901 JSON pointer lookup into a {@see TYPED_RESULTS_CONTEXT_KEY} row,
     * through the ONE resolver ({@see JsonPointer}) that `when:`/`until:`
     * pointer leaves, `from: {stage, pointer}` and `loop.accumulate` share,
     * so the four can never disagree about what a pointer addresses.
     *
     * Returns null for any miss — a missing member, a null leaf, or a row that
     * is not decodable JSON — so the caller leaves the `{{name.pointer}}`
     * reference verbatim and the typo shows.
     *
     * @return string|int|float|bool|array<array-key, mixed>|null the value, or null on miss
     */
    private static function jsonPointerValue(string $typedRow, string $pointer): string|int|float|bool|array|null
    {
        if (!is_array(json_decode($typedRow, true))) {
            return null;
        }
        $hit = JsonPointer::resolveJson($typedRow, $pointer);

        return $hit['found'] && (is_scalar($hit['value']) || is_array($hit['value'])) ? $hit['value'] : null;
    }

    /**
     * A parallel stage's results paired with the names they are recorded
     * under, in DECLARATION order.
     *
     * The pool yields in COMPLETION order (and not at all for an agent
     * stopOnFirstFailure cancelled), so `$agentResults[$i]` is not
     * `$tasks[$i]`'s: each result is matched by its SubAgent id. A result
     * whose id names no agent of this stage — an executor that did not echo
     * the id it was handed — takes the first name no result has claimed.
     *
     * @param array<string, array{key: string, schema: bool}> $resultKeys   SubAgent id => result name + schema flag, in declaration order
     * @param list<AgentResult> $agentResults
     * @return list<array{key: string, result: AgentResult, schema: bool}>
     */
    private static function recordsInDeclarationOrder(array $resultKeys, array $agentResults): array
    {
        $byId = [];
        $unmatched = [];
        foreach ($agentResults as $agentResult) {
            if (isset($resultKeys[$agentResult->agentId]) && !isset($byId[$agentResult->agentId])) {
                $byId[$agentResult->agentId] = $agentResult;
            } else {
                $unmatched[] = $agentResult;
            }
        }

        $records = [];
        foreach ($resultKeys as $id => $entry) {
            $agentResult = $byId[$id] ?? array_shift($unmatched);
            if ($agentResult !== null) {
                $records[] = ['key' => $entry['key'], 'result' => $agentResult, 'schema' => $entry['schema']];
            }
        }

        return $records;
    }

    /**
     * P1-3: every DECLARED agent of a parallel stage paired with its result,
     * or null when the pool never produced one (cancelled before it ran) —
     * matched by SubAgent id exactly as {@see recordsInDeclarationOrder()}
     * matches, so a casualty is named the way `{{name.results}}` names it.
     *
     * @param array<string, array{key: string, schema: bool}> $resultKeys
     * @param list<AgentResult> $agentResults
     * @return list<array{0: string, 1: ?AgentResult}>
     */
    private static function declaredOutcomes(array $resultKeys, array $agentResults): array
    {
        $byId = [];
        $unmatched = [];
        foreach ($agentResults as $agentResult) {
            if (isset($resultKeys[$agentResult->agentId]) && !isset($byId[$agentResult->agentId])) {
                $byId[$agentResult->agentId] = $agentResult;
            } else {
                $unmatched[] = $agentResult;
            }
        }

        $outcomes = [];
        foreach ($resultKeys as $id => $entry) {
            $outcomes[] = [$entry['key'], $byId[$id] ?? array_shift($unmatched)];
        }

        return $outcomes;
    }

    /**
     * Refuse a run context that would shadow the engine's own entries.
     *
     * Every `@`-prefixed key is reserved, not only {@see RESULTS_CONTEXT_KEY}:
     * `/workflow run <name> @results=x` would otherwise replace every
     * agent's recorded output with a string. {@see resume()} does not come
     * through here — its context is the pause file's, which legitimately
     * carries the results map ({@see withSanitizedResults()}).
     *
     * @param array<array-key, mixed> $context
     * @throws \InvalidArgumentException When a key starts with `@`.
     */
    private static function refuseReservedContextKeys(array $context): void
    {
        foreach (array_keys($context) as $key) {
            if (is_string($key) && str_starts_with($key, '@')) {
                throw new \InvalidArgumentException(
                    "Workflow context key '{$key}' is reserved: keys starting with '@' hold the engine's own "
                    . "state (agent results for {{name.results}} live under '" . self::RESULTS_CONTEXT_KEY . "'). "
                    . 'Rename the key.'
                );
            }
        }
    }

    /**
     * A pause file's context with its results map reduced to name => text
     * entries — the only shape {@see interpolateContext()} reads — so a
     * hand-edited or truncated file cannot put anything else there.
     *
     * @param array<array-key, mixed> $context
     * @return array<array-key, mixed>
     */
    private static function withSanitizedResults(array $context): array
    {
        if (!array_key_exists(self::RESULTS_CONTEXT_KEY, $context)) {
            return $context;
        }

        $results = $context[self::RESULTS_CONTEXT_KEY];
        $context[self::RESULTS_CONTEXT_KEY] = is_array($results)
            ? array_filter($results, static fn (mixed $v, int|string $k): bool => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH)
            : [];

        return $context;
    }

    /**
     * Build a StageResult from an AgentResult.
     */
    private function buildStageResult(string $stageName, AgentResult $agentResult, \DateTimeImmutable $startedAt): StageResult
    {
        $status = match ($agentResult->status) {
            AgentStatus::Completed => WorkflowStatus::Completed,
            AgentStatus::Failed, AgentStatus::Stopped, AgentStatus::TimedOut => WorkflowStatus::Failed,
            default => WorkflowStatus::Running,
        };

        return new StageResult(
            stageName: $stageName,
            status: $status,
            output: $agentResult->output,
            error: $agentResult->error?->getMessage(),
            agents: [$agentResult],
            startedAt: $agentResult->startedAt ?? $startedAt,
            completedAt: $agentResult->completedAt,
        );
    }

    /**
     * Sum tokens used by all agents in a stage.
     */
    private function sumTokens(StageResult $stage): int
    {
        $total = 0;
        foreach ($stage->agents as $agent) {
            $total += $agent->tokensUsed;
        }
        return $total;
    }

    /**
     * Sum cost incurred by all agents in a stage.
     */
    private function sumCost(StageResult $stage): float
    {
        $total = 0.0;
        foreach ($stage->agents as $agent) {
            $total += $agent->costUsd;
        }
        return $total;
    }

    /**
     * Generate a unique workflow ID.
     */
    private function generateWorkflowId(Workflow $workflow): string
    {
        return $workflow->name . '-' . bin2hex(random_bytes(4));
    }

    /**
     * Install real SIGINT/SIGTERM handlers for the duration of the stage-
     * execution loop in runFromWorkflow() (R28).
     *
     * A genuine Ctrl-C or `kill -TERM` on this process while it is blocked
     * inside a stage (e.g. waiting on AgentWorkerPool::executeOne()) is
     * otherwise fatal to the whole run: the default disposition kills the
     * process and every completed stage's output is lost, even though it
     * was already sitting in memory. Registering a handler here means the
     * handler runs with the *live* $context/$stageResults/$totalTokens/
     * $totalCost references from the calling loop, so it can snapshot
     * exactly what has really finished, hand that snapshot to pause() the
     * same way a cooperative pause would, and only then let the process
     * exit.
     *
     * Limitation (see class docblock): this only observes whole-stage
     * boundaries. A 'parallel' stage's individual agent results, if the
     * interrupt lands mid-stage, are not captured — the stage is simply
     * missing from the pause file and will be re-run in full on resume().
     *
     * No-op (returns null) when the pcntl extension is unavailable, so
     * behaviour on platforms without pcntl (e.g. Windows) is unchanged
     * from before this fix: a real interrupt still terminates the process
     * with no pause file, same as always.
     *
     * Fork-safety: pcntl_signal() dispositions are inherited across
     * pcntl_fork(). If the signal lands while a 'parallel' stage's
     * AgentWorkerPool has live forked children (see
     * AgentWorkerPool::startAgent()), every forked child independently
     * re-enters this same closure too. Only the process that originally
     * installed the handler (captured as $installPid below) owns
     * $stageResults/pause() for this run — a forked child re-running
     * pause() would race an unsynchronized file write against the true
     * parent and short-circuit its own exit(0) reaping path. The handler
     * below checks getmypid() against $installPid and, for any forked
     * child, leaves without touching pause() at all; only the parent
     * persists anything.
     *
     * THE TWO EXITS IN THAT HANDLER ARE DELIBERATELY DIFFERENT SHAPES, and
     * the difference is the point rather than an oversight:
     *
     *  - THE FORKED CHILD leaves through {@see ForkedChild::exitNow()}, which
     *    SIGKILLs itself and so runs no destructor and no shutdown function
     *    over the copy of this process's object graph it is holding. Nothing
     *    is lost by that: an AgentWorkerPool worker's entire IPC surface is
     *    `file_put_contents()` ({@see AgentWorkerPool::storeResult()} and
     *    {@see AgentWorkerPool::publishProgress()}), which is already in the
     *    kernel by the time it returns, so PHP's shutdown sequence has
     *    nothing of the child's left to flush. What it would run instead is
     *    somebody else's cleanup: every destructor and every
     *    `register_shutdown_function` callback in the inherited graph, N extra
     *    times — including {@see AgentWorkerPool::__destruct()}, whose
     *    `$resultDirOwnerPid` check is the only thing standing between a
     *    forked worker's shutdown and the deletion of the result directory
     *    the parent is still polling. (It is NOT PHPUnit's after-test hooks:
     *    an exiting child never returns into the runner, so those fire in the
     *    parent only. Measured — see
     *    {@see \SugarCraft\Code\Tests\Support\ForkedChildExitConventionTest}.)
     *    The cost is that the child now dies by signal, so a parent reading
     *    its wait status sees `wifsignaled()`/SIGKILL rather than exit code
     *    130/143; {@see AgentWorkerPool::workerDiedResult()} already reports
     *    that shape ("was killed by signal 9") and no in-repo caller branches
     *    on the code.
     *
     *  - THE INSTALLING PROCESS keeps a plain `exit()`, and MUST. It is not a
     *    fork: {@see \SugarCraft\Code\Chat::driveWorkflowFiber()} resumes
     *    `run()` inside a \Fiber on the live TUI's own ReactPHP loop, so the
     *    process that installs this handler is the process holding the
     *    raw-mode terminal. sugar-core's `PosixBackend::restore()` is
     *    PID-aware and THIS pid is the owner, so the plain exit's destructor
     *    chain is what puts the user's terminal back into cooked mode after
     *    Ctrl-C; a SIGKILL here would leave them typing blind. It is also
     *    what runs {@see \SugarCraft\Code\Cli\Bootstrap}'s
     *    `register_shutdown_function` hook, without which every MCP server
     *    this launch started is orphaned on every interrupt.
     *
     * @param string              $interruptId         Identifier used to correlate the pause file with this run.
     * @param string              $resolvedWorkflowId  The workflow ID the in-flight run is executing under.
     * @param string|null         $loadPath            The registry name the run can be re-loaded from, or null.
     * @param \DateTimeImmutable  $startedAt            When this run originally started.
     * @param array               $context      Reference to the live workflow context.
     * @param StageResult[]       $stageResults Reference to the live list of completed stage results.
     * @param int                 $totalTokens  Reference to the live running token total.
     * @param float               $totalCost    Reference to the live running cost total.
     * The SIGINT/SIGTERM dispositions in effect on the way in are captured into
     * {@see $previousSignalHandlers} for {@see restoreInterruptHandlers()} to put
     * back; see that method for why putting them back is not the same thing as
     * resetting them to the default.
     *
     * @return bool|null The previous pcntl_async_signals() setting to restore in
     *                    restoreInterruptHandlers() once this run finishes, or null
     *                    when handlers were not installed (pcntl unavailable).
     */
    private function installInterruptHandlers(
        string $interruptId,
        string $resolvedWorkflowId,
        ?string $loadPath,
        \DateTimeImmutable $startedAt,
        array &$context,
        array &$stageResults,
        int &$totalTokens,
        float &$totalCost,
    ): ?bool {
        if (!function_exists('pcntl_signal') || !function_exists('pcntl_async_signals')) {
            return null;
        }

        // Dispatch signal handlers without requiring an explicit
        // pcntl_signal_dispatch() tick, so a blocking call inside a stage
        // (e.g. a long HTTP request or sleep()) is interrupted promptly.
        // pcntl_async_signals() returns the PREVIOUS setting, which
        // restoreInterruptHandlers() uses to put the process back exactly
        // how it found it rather than unconditionally leaving async
        // dispatch on for the rest of the process's life.
        $previousAsyncSignals = pcntl_async_signals(true);

        // Captured BEFORE the handlers below overwrite them, so
        // restoreInterruptHandlers() can put back what the calling process had
        // rather than guessing that it had nothing. pcntl_signal_get_handler()
        // answers with the callable, or SIG_DFL/SIG_IGN as an int, and
        // pcntl_signal() accepts either form back — the same round trip
        // {@see \SugarCraft\Core\Program} does around its own handlers.
        $frame = [];
        if (function_exists('pcntl_signal_get_handler')) {
            foreach ([\SIGINT, \SIGTERM] as $signo) {
                $frame[$signo] = pcntl_signal_get_handler($signo);
            }
        }
        // Pushed even when it is empty (no pcntl_signal_get_handler()), so the
        // stack stays balanced with the pops in restoreInterruptHandlers() —
        // an unbalanced stack would have one run restoring another's frame.
        $this->previousSignalHandlers[] = $frame;

        $installPid = getmypid();

        $handler = function (int $signo) use (
            $interruptId,
            $resolvedWorkflowId,
            $loadPath,
            $startedAt,
            $installPid,
            &$context,
            &$stageResults,
            &$totalTokens,
            &$totalCost,
        ): void {
            // See the fork-safety note on installInterruptHandlers(): a
            // forked 'parallel'-stage child inherits this same handler. It
            // must not call pause() — that's the parent's job for this run —
            // and it must not run PHP's shutdown sequence over the copy of
            // the parent's object graph it is holding, so it leaves through
            // ForkedChild::exitNow() rather than a plain exit(). The code is
            // still computed and passed for the signal it stands for, but a
            // SIGKILLed process reports `wifsignaled()`, not this code; see
            // the doc-block for why that trade is the right one here and the
            // wrong one for the installing process below.
            if (getmypid() !== $installPid) {
                ForkedChild::exitNow($signo === \SIGINT ? 130 : 143);
            }

            // What was interrupted may have set an error handler that throws
            // ({@see \SugarCraft\Code\Tools\BuiltIn\Read} does), and it will
            // never take it away again. Left in place, the first warning of
            // anything below or of a shutdown function, also a silenced one,
            // would end this process with 255.
            set_error_handler(null);

            $partialResult = new WorkflowResult(
                workflowId: $resolvedWorkflowId,
                status: WorkflowStatus::Running,
                stageResults: $stageResults,
                context: $context,
                totalTokens: $totalTokens,
                totalCost: $totalCost,
                startedAt: $startedAt,
                completedAt: new \DateTimeImmutable(),
            );

            // Reuse the exact same serializer (writePauseFile()) a cooperative
            // pause uses, so the persisted file format never drifts between
            // the code paths — INCLUDING the identifier bookkeeping, which is
            // what the two sites used to disagree about: this one keyed the
            // result map by the run ID while run() keyed it by the name, so
            // whether `/workflow pause <id>` worked depended on how the run had
            // ended.
            try {
                $this->rememberResult($interruptId, $partialResult, $loadPath);
                $this->writePauseFile($interruptId, $partialResult, $loadPath, true);
            } catch (\Throwable) {
                // Best-effort: still exit below even if pause() itself
                // couldn't write (e.g. unwritable pause dir) — resuming
                // execution as though the signal never arrived would be
                // worse than exiting with nothing captured.
            }

            // DELIBERATELY a plain exit() and not ForkedChild::exitNow():
            // this branch only ever runs in the process that installed the
            // handler, which is the live TUI/CLI process itself. Its
            // shutdown sequence is load-bearing here — what hangs off it,
            // named exactly (v2 F-1(a)): sugar-core's PID-aware
            // PosixBackend::restore() puts termios back into cooked mode via
            // the destructor chain, and Bootstrap's MCP-server stop hook runs
            // as a register_shutdown_function callback. The DEC private-mode
            // releases (kitty keyboard pop, mouse off, alt-screen leave,
            // cursor show) are sugar-core's own: bin arms the library's
            // shutdown backstop before run() (armTerminalRelease — X-CORE1 /
            // OD-17 retired bin's hand-rolled $terminalWasRun guard, which
            // this comment used to credit), so this exit() still restores
            // through the single authoritative release path. See
            // installInterruptHandlers()'s doc-block.
            $pauseFilePath = null;
            try {
                $pauseFilePath = $this->getPauseFilePath($interruptId);
                $pauseFilePath = is_file($pauseFilePath) ? $pauseFilePath : null;
            } catch (\Throwable) {
                // The path is a courtesy for the observer; the record write
                // above is what matters, and its absence must not change
                // the exit — or block it.
            }
            if ($this->signalPauseHandler !== null) {
                // A caller that owns the process lifecycle (the headless CLI
                // verb, W-1/D4) decides the exit code — and may emit its
                // machine document to stdout first. Plain exit() semantics
                // below are unchanged for every other caller.
                exit((int) ($this->signalPauseHandler)($partialResult, $pauseFilePath));
            }

            exit($signo === \SIGINT ? 130 : 143);
        };

        pcntl_signal(\SIGINT, $handler);
        pcntl_signal(\SIGTERM, $handler);

        return $previousAsyncSignals;
    }

    /**
     * Install (or clear with null) an observer told the name of each point
     * between two durable writes as the run passes it: `plan-stored` (a
     * resume's), `queue-intended`, `queue-claimed`, `step-recorded`,
     * `item-recorded`, `item-settled`, `agent-recorded`, `round-recorded`. Each is a place a kill can land and a resume has an answer for ({@see
     * QueueWave}, {@see MapItemLedger}, {@see ParallelAgentLedger}, {@see
     * ReviewFixState}, {@see resumePlan()}); a test stops the
     * process there instead of guessing at the moment.
     *
     * @internal
     * @param ?\Closure(string): void $observer
     */
    public function setCheckpointObserver(?\Closure $observer): void
    {
        $this->checkpointObserver = $observer;
    }

    private function checkpoint(string $name): void
    {
        $this->checkpointObserver?->__invoke($name);
    }

    /**
     * Install (or clear with null) the observer the SIGINT/SIGTERM handler
     * consults on a cooperative pause — see {@see self::$signalPauseHandler}.
     * Call BEFORE the run that may be signalled; the handler reads the
     * property at signal time.
     *
     * @param (\Closure(WorkflowResult, ?string): int)|null $observer
     */
    public function setSignalPauseHandler(?\Closure $observer): void
    {
        $this->signalPauseHandler = $observer;
    }

    /** @var (\Closure(string, string, int, ?string, bool, list<array{stage: string, round: int}>): void)|null */
    private ?\Closure $progressSink = null;

    /**
     * Report every stage start and settle to $sink — `$sink($stage, $status,
     * $round, $error, $optional, $within)`, status `started` or the stage's settled
     * status, `$optional` for a failure the run goes on without, `$within` the
     * `uses:` stages around it — the
     * feed a {@see WorkflowProgressJournal} keeps for a host that cannot see
     * this engine (a run in the daemon). Null reports nothing.
     *
     * @param (\Closure(string, string, int, ?string, bool, list<array{stage: string, round: int}>): void)|null $sink
     */
    public function setProgressSink(?\Closure $sink): void
    {
        $this->progressSink = $sink;
    }

    /** Names the piece of the run each agent is, where the agent is built. */
    private readonly StepScope $stepScope;

    /** Who hears every agent dispatched and settled here in the parent; null for nobody. */
    private ?WorkflowAgentObserver $agentObserver = null;

    /**
     * Report this run's agents to $observer, in the engine and in the
     * executor that runs them ({@see EngineExecutor::attachObserver()}); null
     * detaches. Both seats are needed: the executor may run an agent in a
     * forked child, which can write what the agent did but never that it was
     * killed, so the engine writes the end of an agent that could not.
     */
    public function setAgentObserver(?WorkflowAgentObserver $observer): void
    {
        $this->agentObserver = $observer;
        foreach ([$this->pool->forkedExecutor(), $this->pool->executor()] as $executor) {
            if ($executor instanceof EngineExecutor) {
                $executor->attachObserver($observer);
            }
        }
    }

    /**
     * Put the SIGINT/SIGTERM dispositions, and the pcntl_async_signals()
     * setting, back to whatever was in effect before installInterruptHandlers()
     * ran — so neither the signal handlers nor the async-dispatch mode leak past
     * this run() into the rest of the calling process (e.g. the PHPUnit process
     * running this very test suite).
     *
     * RESTORED, not reset. This used to `pcntl_signal(SIGINT, SIG_DFL)`, which
     * is only equivalent when the caller had no handler of its own — and the
     * caller that matters does: sugar-core's `Program` installs a SIGINT closure
     * that flips `$running = false` and stops the loop, which is how a
     * `bin/candy-code` session shuts down gracefully and how PHP gets to run its
     * shutdown sequence at all — `SugarCraft\Core\Util\Tty\PosixBackend` puts
     * termios back from its DESTRUCTOR, which a process killed under SIG_DFL
     * never reaches. Since {@see \SugarCraft\Code\Chat} dispatches `/workflow run`
     * synchronously inside `Chat::update()`, resetting to the default here left
     * every session that ran one workflow dying on an external `kill -INT` with
     * the terminal still in raw mode inside the alt screen. Nothing in the TUI
     * noticed, because the raw mode it runs under clears ISIG and an
     * interactive Ctrl+C therefore arrives as a byte rather than as a signal at
     * all: `PosixBackend` delegates to sugar-pty's `TermiosFactory`, whose two
     * implementations are `SugarCraft\Pty\Posix\PosixTermios::makeRaw()`
     * (libc `cfmakeraw()`) and `SugarCraft\Pty\Posix\SttyTermios::makeRaw()`
     * (`stty raw -echo`) — both of which clear ISIG by definition. So this was
     * an external-signal-only defect, and the async half of the same
     * restoration was already correct, which is what made the broken half easy
     * to miss.
     *
     * @param bool $previousAsyncSignals The pcntl_async_signals() setting to
     *                                   restore, as returned by installInterruptHandlers().
     */
    private function restoreInterruptHandlers(bool $previousAsyncSignals): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        // This run's own frame. Popped, and a pop is correct because the only
        // other run that can be live on this engine is one NESTED inside this
        // one — which shares this call stack and has therefore already
        // restored and popped its own frame. Runs that could finish in the
        // other order (two fibers interleaving) are refused before they start;
        // see {@see $liveRunOwners}. Without that refusal this pop would hand
        // back the other run's frame and leave a Ctrl-C pausing the wrong
        // workflow.
        $frame = array_pop($this->previousSignalHandlers) ?? [];

        foreach ([\SIGINT, \SIGTERM] as $signo) {
            // SIG_DFL when nothing was captured: the only way that happens is a
            // build without pcntl_signal_get_handler(), where "what it was
            // before" is unknowable and the pre-fix behaviour is the honest
            // fallback.
            pcntl_signal($signo, $frame[$signo] ?? \SIG_DFL);
        }

        pcntl_async_signals($previousAsyncSignals);
    }

    /**
     * C6 lifecycle announces. Every one early-returns UNARMED (no
     * dispatcher), so an engine constructed without {@see $hookDispatcher}
     * cannot differ from a pre-C6 engine by a single observable byte — the
     * pin lives in WorkflowStageHookEventsTest. Dispatch is inline and
     * synchronous (E646-clean: no timers, no budgets); the verdict is
     * discarded by design — these events are observe-only, and the only
     * consumer today (the checkpoint-commit recipe in docs/HOOKS.md) acts on
     * the announce itself, never on a refusal.
     *
     * Each named helper is invoked from exactly ONE call site (the DocFigure
     * events-table arm derives its citation census from these), so the four
     * sites below are the whole lifecycle surface: the do-head round, the
     * C2 skip door, the post-record settle, and the runFromWorkflow choke.
     */
    private function announceStageStarted(string $workflowId, string $stageName, int $round): void
    {
        $this->progressSink?->__invoke($stageName, 'started', $round, null, false, $this->stepScope->within());
        if ($this->hookDispatcher === null) {
            return;
        }

        $this->hookDispatcher->dispatchStageStarted(
            $this->lifecycleHookContext($workflowId, ['stage' => $stageName, 'round' => $round]),
        );
    }

    private function announceStageComplete(string $workflowId, string $stageName, string $status, int $round): void
    {
        // A paused stage is repeated, and its messages with it.
        $lost = $status === WorkflowStatus::Paused->value ? [] : $this->agentObserver?->stageSettled($this->stepScope->within(), $stageName) ?? [];
        foreach ($lost as $line) {
            $this->announce($line, 'messages', $stageName);
        }
        $this->progressSink?->__invoke($stageName, $status, $round, null, false, $this->stepScope->within());
        if ($this->hookDispatcher === null) {
            return;
        }

        $this->hookDispatcher->dispatchStageComplete(
            $this->lifecycleHookContext($workflowId, [
                'stage' => $stageName,
                'status' => $status,
                'round' => $round,
            ]),
        );
    }

    private function announceStageFail(string $workflowId, string $stageName, string $status, int $round, string $error, bool $optional): void
    {
        $this->progressSink?->__invoke($stageName, $status, $round, $error, $optional, $this->stepScope->within());
        if ($this->hookDispatcher === null) {
            return;
        }

        $this->hookDispatcher->dispatchStageFail(
            $this->lifecycleHookContext($workflowId, [
                'stage' => $stageName,
                'status' => $status,
                'round' => $round,
                'error' => $error,
            ]),
        );
    }

    /**
     * The run-terminal adjudication, pinned in both polarities: the natural
     * terminals (`completed`, `failed` — a pre-flight refusal included, which
     * is a terminal that dispatched nothing) announce; `paused` and
     * `cancelled` do NOT, because both are resumable and announcing here
     * would double-count the completion when the resumed run reaches its own
     * natural terminal. Exceptions never reach this method — the choke calls
     * it only with a RETURNED result, so a crashed run announces nothing.
     */
    private function announceWorkflowCompleted(WorkflowResult $result): void
    {
        if ($this->hookDispatcher === null) {
            return;
        }

        if ($result->status !== WorkflowStatus::Completed && $result->status !== WorkflowStatus::Failed) {
            return;
        }

        $this->hookDispatcher->dispatchWorkflowComplete(
            $this->lifecycleHookContext($result->workflowId, [
                'status' => $result->status->value,
                'stages' => count($result->stageResults),
                'totalTokens' => $result->totalTokens,
                'totalCost' => $result->totalCost,
            ]),
        );
    }

    /**
     * TaskList's board-event shape (docs/HOOKS.md, *The team events*): a
     * fixed `toolName` token is what entry matchers filter on, the payload
     * rides `toolArgs` and its JSON mirror in `toolInput`. `sessionId`
     * carries the workflow run id — the same role teamId plays for boards.
     *
     * @param array<string,mixed> $payload
     */
    private function lifecycleHookContext(string $workflowId, array $payload): HookContext
    {
        $payload = ['workflow' => $workflowId] + $payload;

        return new HookContext(
            sessionId: $workflowId,
            toolName: 'Workflow',
            toolArgs: $payload,
            toolInput: json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            toolOutput: '',
            model: $this->model,
            provider: $this->provider,
            projectRoot: $this->environmentRoot ?? (getcwd() ?: ''),
        );
    }
}
