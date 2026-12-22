<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use React\Promise\PromiseInterface;
use SugarCraft\Core\Msg;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\App\AssistantMsg;
use SugarCraft\Code\Backend;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\InteractiveTurn;
use SugarCraft\Code\Backend\ObservesReasoning;
use SugarCraft\Code\App\BackendToolEventsMsg;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Code\Attachments\WorkspaceWalk;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\ContextCategories;
use SugarCraft\Code\Context\Pruning\ContextLedger;
use SugarCraft\Code\Context\Pruning\PruningMode;
use SugarCraft\Code\Diagnostics\NoticeSink;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Events\ReasoningDelta;
use SugarCraft\Code\Events\SpendCapBreached;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\TodoUpdated;
use SugarCraft\Code\Events\TokenDelta;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolProgress;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Events\UsageUpdated;
use SugarCraft\Code\Host\ClientTools\ClientToolRegistry;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Memory\SecretRedactor;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Providers\EffortBudget;
use SugarCraft\Code\Providers\EffortGate;
use SugarCraft\Code\Providers\EffortKeyword;
use SugarCraft\Code\Providers\FallbackProvider;
use SugarCraft\Code\Providers\ProviderFailureKind;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Role;
use SugarCraft\Code\Background\ActiveSubagentsBlock;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Todo\TodoList;
use SugarCraft\Code\Todo\TodoReminder;
use SugarCraft\Code\Tools\BuiltIn\Todo;

/**
 * Runs one backend dispatch of a session's turn and says what happened in it
 * (roadmap O-2f, Appendix O §4.2 "Backend completion + inbox + generation
 * guard → `Host\TurnRunner`").
 *
 * EXTRACTED FROM CHAT, NOT BESIDE IT. This was the body of
 * `Chat::scheduleBackendCompletion()` and `::drainToolEventInbox()`: the
 * per-dispatch backend wiring (the spend cap paired with the dispatch, the
 * compactor config, the session id, the session's "always" grants), the four
 * callbacks a backend reports through, and the settle that turns the
 * backend's promise into the Msg the TUI folds. The logic never needed a
 * screen — only `Cmd::promise()` did — so it lives here, returns a thunk the
 * caller schedules ({@see start()}), and `Chat` wraps that thunk in a `Cmd`.
 *
 * THE INBOX STAYS. Every callback still appends `[generation, event]` to the
 * caller's shared `\ArrayObject`, in the backend's own order, because the TUI's
 * live pump drains it one entry per render and a second ordering authority
 * would let a finish land before its start. What is new is the SECOND
 * audience: {@see listen()}ers and the session's durable {@see EventLog}.
 *
 * THE FIRST WRITER OF THE EVENT LOG. A turn is bracketed by durable
 * `turn.started` and `turn.completed` events; between them the caller reports
 * each event as it FOLDS it ({@see recordToolStarted()},
 * {@see recordToolFinished()}, {@see recordEvent()}), because only then does
 * the row exist that the event names — by the identity
 * {@see TranscriptStore::identify()} gives it, the id the row is saved
 * under. Durable events are written to the log BEFORE a listener hears them,
 * so a broadcast can never get ahead of what a replay reads. Streaming deltas
 * stay ephemeral: never written, and only built at all when someone listens.
 *
 * A turn is keyed by the dispatch's {@see CancellationSource}, which is unique
 * per dispatch and which the caller already holds for the turn in flight — so
 * the runner adds no state to the model that uses it, and a token's turn
 * record goes when the token does. A token the runner never started (a test
 * driving a fold by hand, a Chat-native tool batch) records nothing.
 *
 * MUTABLE ON PURPOSE, like {@see \SugarCraft\Code\Agents\Live\AgentLiveRegistry}:
 * it is a live service (the turns in flight and the listeners), not a value.
 * Registered on {@see WorkspaceContext::service()} under its class name; a
 * Chat with none registered takes the one keyed to its own inbox
 * ({@see of()}), which every clone of that Chat shares.
 *
 * THE SESSION'S CONTEXT LEDGER (roadmap 2.2-2). What the turns have pruned
 * or summarised out of the model's view is session state, so it is kept
 * here between turns ({@see ledger()} / {@see saveLedger()}), handed to each
 * engine dispatch and taken back from its reply. Before this every turn
 * started from an empty ledger.
 *
 * THE SESSION'S TODO LIST (roadmap 3.C) is kept the same way
 * ({@see todos()} / {@see saveTodos()}). A `Todo` call runs in the turn's
 * forked child, so the runner reads the new list off the call's finished
 * frame as the live events arrive ({@see observeTodo()}) — the dock pane
 * shows it mid-turn — and saves it to the session's metadata. At dispatch it
 * re-shows the list to the model when {@see TodoReminder::due()} says so
 * (stale, or {@see TodoReminder::INTERVAL_STEPS} steps unseen), as a hidden
 * row that rides the reply's turn transcript into the history, so the row is
 * persisted where the model read it and the next request's prefix still hits
 * the cache.
 *
 * THE BACKGROUND WORK STILL OUT (roadmap 4.3-2) rides the same way: while a
 * background `Task` (or `/bg` session) this host owns is running, a dispatch
 * whose history does not already show the current list carries an
 * {@see ActiveSubagentsBlock} row, so a model that got only an `agent_id`
 * back still knows, turns later, what is running and that its result will
 * arrive on its own.
 *
 * NEVER FATAL TO THE TURN. The log is a second audience: a write that fails
 * (a locked database, a payload JSON cannot carry) drops that event — it is
 * not broadcast either, the {@see EventLog} contract — and a listener that
 * throws is detached. Neither can cost the user the reply.
 */
final class TurnRunner
{
    /** @var \WeakMap<object, self>|null */
    private static ?\WeakMap $owned = null;

    /**
     * The turns this runner started and has not yet closed.
     *
     * @var \WeakMap<CancellationSource, array{turnId: string, sessionId: ?string, mentionRoot: ?string, transcripts: ?TranscriptStore, spendCapped: bool, parked: ?array{0: Message, 1: bool}}>
     */
    private \WeakMap $turns;

    /** @var array<int, \Closure(SessionEvent): void> */
    private array $listeners = [];

    /**
     * The context ledger of each session this runner ran a turn for, keyed
     * by session id ('' for a turn with none) — the copy a host that
     * persists nothing keeps between turns (roadmap 2.2-2). A persisting
     * host reads the store's instead, every dispatch, so a `/rewind`,
     * `/branch` or another process's save is never shadowed by this copy.
     *
     * @var array<string, ContextLedger>
     */
    private array $ledgers = [];

    /**
     * The todo list of each session this runner heard of, keyed like
     * {@see $ledgers} (roadmap 3.C) — what the dock pane reads without
     * touching the store from `view()`.
     *
     * @var array<string, TodoList>
     */
    private array $todos = [];

    /**
     * The last context snapshot measured for each session, keyed like
     * {@see $todos} (P-CTX.d) — what the context pane reads without touching
     * the prompt assembly from `view()`. Memory only, unlike the todo list:
     * a persisted stamp would outlive the transcript it described, so the
     * next launch measures fresh instead of serving a remembered size.
     *
     * @var array<string, ContextCategories>
     */
    private array $contexts = [];

    private int $nextListener = 0;

    /**
     * Where the "Active subagents" row's list comes from (roadmap 4.3-2), or
     * null for the default: the background supervisor bound into the turn's
     * `Task` tool ({@see activeSubagents()}).
     *
     * @var (\Closure(): list<array{id: string, name: string, agent: string, task: string, createdAt: int, background: bool}>)|null
     */
    private ?\Closure $activeSubagentSource = null;

    private function __construct(private readonly TranscriptProjector $projector)
    {
        $this->turns = new \WeakMap();
    }

    public static function new(?TranscriptProjector $projector = null): self
    {
        return new self($projector ?? TranscriptProjector::new());
    }

    /**
     * The runner belonging to $owner — the fallback a Chat with no
     * workspace-registered runner uses, keyed to its live inbox so every
     * clone of one Chat lineage shares it.
     */
    public static function of(object $owner): self
    {
        self::$owned ??= new \WeakMap();

        return self::$owned[$owner] ??= self::new();
    }

    /**
     * Read the "Active subagents" list from $source instead of the turn's
     * `Task` tool (roadmap 4.3-2) — a host that keeps its own background
     * supervisor, or a test. Null restores the default.
     *
     * @param (\Closure(): list<array{id: string, name: string, agent: string, task: string, createdAt: int, background: bool}>)|null $source
     */
    public function bindActiveSubagentSource(?\Closure $source): self
    {
        $this->activeSubagentSource = $source;

        return $this;
    }

    /**
     * The background sessions still running for the host that dispatches
     * through $backend, as {@see BackgroundSupervisor::ownedActiveSummaries()}
     * reports them: from the bound source, else from the supervisor the
     * engine's `Task` tool spawns through. A backend with neither has none.
     *
     * @return list<array{id: string, name: string, agent: string, task: string, createdAt: int, background: bool}>
     */
    public function activeSubagents(Backend $backend): array
    {
        if ($this->activeSubagentSource !== null) {
            return ($this->activeSubagentSource)();
        }
        if (!$backend instanceof EngineBackend) {
            return [];
        }
        foreach ($backend->tools() as $tool) {
            if ($tool instanceof \SugarCraft\Code\Tools\BuiltIn\TaskTool && ($supervisor = $tool->backgroundSupervisor()) !== null) {
                return $supervisor->ownedActiveSummaries();
            }
        }

        return [];
    }

    /** The projector the caller folds this runner's events through. */
    public function projector(): TranscriptProjector
    {
        return $this->projector;
    }

    /**
     * Hear every event this runner records — durable ones after the log
     * numbered them, ephemeral ones live. The protocol layer's broadcast
     * seam (Appendix O §6.4). Returns the closure that detaches it.
     *
     * @param \Closure(SessionEvent): void $listener
     * @return \Closure(): void
     */
    public function listen(\Closure $listener): \Closure
    {
        $key = $this->nextListener++;
        $this->listeners[$key] = $listener;

        return function () use ($key): void {
            unset($this->listeners[$key]);
        };
    }

    /** Whether anyone hears this runner's events. */
    public function hasListeners(): bool
    {
        return $this->listeners !== [];
    }

    /** The id of the turn $turn dispatched, or null when this runner did not start it. */
    public function turnIdOf(?CancellationSource $turn): ?string
    {
        return $turn === null ? null : ($this->turns[$turn]['turnId'] ?? null);
    }

    /**
     * $backend wired for ONE dispatch of a session's turn.
     *
     * - E20: the session's dollar ceiling is threaded DOWN into the engine
     *   that will spend it, as (ceiling, baseline) PAIRED with the dispatch —
     *   not installed at launch — so a `/budget` raised mid-session never
     *   applies retroactively to a turn already forked. A capability check
     *   rather than a `Backend` method: an echo backend has no steps to cap.
     * - Audit R1: the engine's per-turn App prices its skill budget against
     *   the SAME {@see CompactorConfig} the session compacts with. Null keeps
     *   the backend's own default, which is the session's default too.
     * - Step 0.13-a: the session this turn belongs to, read per dispatch so a
     *   `/resume`, `/branch` or tab switch is followed into the hooks'
     *   `sessionId` and the providers' session-affinity header.
     * - Roadmap 1.C-2: the "always allow (this session)" answers ride into
     *   this turn's gate as Allow rules, read per dispatch so a grant given
     *   mid-turn covers every later turn. They answer an Ask, never lift a
     *   Deny ({@see \SugarCraft\Code\Permissions\PermissionGate::withSessionRules()}).
     * -: the client-hosted proxies are appended HERE, at turn
     *   start, from the live registry — the roster a turn dispatches with is
     *   fixed then, which is what "a registration takes effect at the next
     *   turn" means. The append runs through {@see Bootstrap::filterToolSet()}
     *   like every other roster, so `disabledTools: ["client__..."]` removes
     *   them. The sink is the session host's own pair of hands on the parent
     *   side of the turn channel; with no registry or sink bound, a client
     *   proxy that still reaches this backend answers its caller's refusal,
     *   and the engine's no-sink reading answers one on the channel.
     */
    public static function backendForTurn(
        Backend $backend,
        ?float $maxCostUsd,
        float $spentUsd,
        ?CompactorConfig $compactorConfig,
        ?string $sessionId,
        SessionPermissionMemo $grants,
        ?ClientToolRegistry $clientTools = null,
        ?\Closure $clientCallSink = null,
        ?PolicyPathGrants $policyGrants = null,
    ): Backend {
        if (!$backend instanceof EngineBackend) {
            return $backend;
        }
        if ($maxCostUsd !== null) {
            $backend = $backend->withSpendCap($maxCostUsd, $spentUsd);
        }
        if ($compactorConfig !== null) {
            $backend = $backend->withCompactorConfig($compactorConfig);
        }
        if ($sessionId !== null) {
            $backend = $backend->withSessionId($sessionId);
        }
        if ($grants->patterns() !== [] && ($gate = $backend->permissionGate()) !== null) {
            $backend = $backend->withPermissionGate($gate->withSessionRules($grants->rules()));
        }
        if ($clientTools !== null && $clientTools->clientCount() > 0) {
            $backend = $backend->withTools([
                ...$backend->tools(),
                ...Bootstrap::filterToolSet($clientTools->proxies()),
            ]);
        }
        if ($clientCallSink !== null) {
            $backend = $backend->withClientCallSink($clientCallSink);
        }
        if ($policyGrants !== null) {
            $backend = $backend->withPolicyGrants($policyGrants);
        }

        return $backend;
    }

    /**
     * Open one dispatch of a turn and return the thunk that runs it: a
     * `\Closure(): PromiseInterface<Msg>` the caller schedules (Chat hands it
     * to `Cmd::promise()`). The durable `turn.started` is written now, so it
     * precedes every event the turn can produce.
     *
     * The thunk resolves to an {@see AssistantMsg} when every event the turn
     * reported was already folded live, else to a {@see BackendToolEventsMsg}
     * carrying the rest; a failed turn resolves the same way around a UI-only
     * error row (audit 15b-03: the model did not say it, so it must not be
     * replayed to it as its own words next turn).
     *
     * @param list<Message> $history the session's history; only the rows the
     *        model may see are sent (audit 15b-03)
     * @param \ArrayObject<int, array{0: int, 1: object}> $inbox the caller's live
     *        inbox; every callback appends `[generation, event]` to it
     * @param bool $streaming whether token deltas are delivered live
     * @param (\Closure(string): void)|null $tokenObserver an embedder's extra
     *        raw-chunk sink, called after the inbox append
     * @param (\Closure(): bool)|null $reportObserverFailure whether a throwing
     *        observer is reported on `error_log` (read when it throws)
     * @param NoticeSink|null $notices the runtime-notice inbox whose per-turn
     *        budget this dispatch opens; null when the caller does not own
     *        that inbox's drain (E199)
     * @param AgentManager|null $agentManager whose projected sub-agent rows
     *        this dispatch clears
     * @param TranscriptStore|null $transcripts the session's store: its event
     *        log is written and its rows named; null records nothing durable
     * @param string|null $sessionId the session this turn belongs to, captured
     *        now so a session switch mid-turn cannot re-home its events
     * @param string|null $mentionRoot the root the `@` popup indexes; a turn
     *        that names it gets its index rewarm at the close (rank 43,
     *        CC4-REST, 2026-12-11); null leaves the close drop-only
     */
    public function start(
        Backend $backend,
        array $history,
        \ArrayObject $inbox,
        int $generation,
        CancellationSource $cancellation,
        bool $streaming = true,
        ?\Closure $tokenObserver = null,
        ?\Closure $reportObserverFailure = null,
        ?NoticeSink $notices = null,
        ?AgentManager $agentManager = null,
        ?TranscriptStore $transcripts = null,
        ?string $sessionId = null,
        ?string $mentionRoot = null,
    ): \Closure {
        // E199's wiring seam: ONE DISPATCH, ONE BUDGET. A tool-continuation
        // re-enters here and re-opens the budget, which is the rhythm
        // `beginTurn()`'s doc-block names: the cap protects what ONE engine
        // loop can push into the transcript between reads. Only the drain
        // OWNER passes a sink — arming from a hosted Chat nobody appointed
        // would re-open the budget underneath the owner's turn.
        $notices?->beginTurn();

        // ONE DISPATCH, ONE PROJECTION WINDOW. The mirror rows a delegated
        // run leaves in the parent's AgentManager describe beats of whatever
        // turn is about to run; rows from before it are ghosts by
        // construction. Rows of the turn that just settled survive until this
        // next dispatch, which is the point: between turns is where the
        // finished report gets read.
        $agentManager?->clearProjectedSubAgents();

        $this->open($cancellation, $history, $transcripts, $sessionId, $mentionRoot);

        // Only the rows the model may see (audit 15b-03): command echoes and
        // their output, notices and error strings live in the same list for
        // the transcript's sake and never go out as turns.
        $visible = Message::agentVisible($history);

        // The token seam: deltas go onto the shared inbox for the live pump;
        // $tokenObserver is an ADDITIONAL, optional sink, invoked after the
        // append so a throwing observer cannot cost the UI the delta it holds
        // — nor the rest of the turn. A broken observer is detached for the
        // remainder of THIS turn (it is a local of this call) and, when asked
        // for, reported once through error_log: quiet by default, because the
        // audience is the embedder whose sink threw, not the person at the
        // terminal, whose turn completes normally either way.
        $userSink = $tokenObserver;
        $onToken = !$streaming ? null : static function (string $delta) use ($inbox, $generation, &$userSink, $reportObserverFailure): void {
            if ($delta === '') {
                return;
            }
            $inbox[] = [$generation, new TokenDelta($delta)];
            if ($userSink === null) {
                return;
            }

            try {
                $userSink($delta);
            } catch (\Throwable $e) {
                $userSink = null;
                if ($reportObserverFailure !== null && $reportObserverFailure()) {
                    Log::channel(Log::CHAT, 'onToken observer threw, detaching it for this turn: ' . $e->getMessage());
                }
            }
        };

        $runner = $this;

        // C-PRV-3.c: the `ultrathink` keyword — one dispatch, one tier lift.
        // The LATEST typed row (the same shape the transcript settle reads:
        // user role, not uiOnly, user-visible, not a tool step) asks for the
        // top tier by name; the detector ignores the word inside code fences,
        // inline code, and mere mentions in longer words. The lift rides the
        // clone THIS dispatch uses: nothing is written to settings, and the
        // next turn starts from the configured tier again. Tool continuations
        // keep it for the whole turn — EngineBackend's step loop reads
        // $this->reasoningEffort on every request, and a re-dispatch
        // over the extended history still finds this same typed row as the
        // latest, so the tier re-derives identically. C-PRV-5.a's
        // EffortBudget::capToCeiling keeps the top tier's token spend legal
        // on every family that thinks. A pair that shapes nothing gets ONE
        // notice row instead — only on the first dispatch (the keyword row
        // last in history), and only through the sink the drain owner
        // handed in: an unarmed or absent sink keeps dropping (E199).
        if ($backend instanceof EngineBackend) {
            $typed = null;
            $typedIndex = -1;
            for ($i = \count($history) - 1; $i >= 0; $i--) {
                $row = $history[$i];
                if ($row instanceof Message
                    && $row->role === Role::User
                    && !$row->uiOnly
                    && $row->userVisible
                    && $row->stepId === null
                ) {
                    $typed = $row;
                    $typedIndex = $i;

                    break;
                }
            }

            if ($typed !== null && EffortKeyword::present($typed->content)) {
                if (EffortGate::verdict($backend->provider(), $backend->model())) {
                    $levels = EffortBudget::levels();
                    $backend = $backend->withReasoningEffort((string) $levels[\array_key_last($levels)]);
                } elseif ($typedIndex === \count($history) - 1) {
                    $named = $backend->provider();
                    if ($named instanceof FallbackProvider) {
                        $named = $named->primary();
                    }
                    $notices?->record(Lang::t('chat.effort.ultrathink_none', [
                        'provider' => $named->name(),
                        'model' => $backend->model(),
                    ]));
                }
            }
        }

        return static function () use ($runner, $backend, $visible, $history, $onToken, $cancellation, $generation, $inbox, $transcripts, $sessionId): PromiseInterface {
            // Roadmap 2.2-2: the session's context ledger rides into the
            // turn, so its first request is projected exactly as the last
            // turn's last one was — the cache-stable rewrite a prune bought
            // is kept rather than re-derived from the full history. Read
            // here, when the turn runs, not when it is queued; forgotten
            // first for every row the history no longer has.
            $carriesLedger = $backend instanceof EngineBackend;
            if ($carriesLedger) {
                // Roadmap 3.B-2: and following the configured pruning mode
                // wherever the session chose none, read per turn.
                $backend = $backend->withContextLedger(
                    $runner->ledger($transcripts, $sessionId)
                        ->syncAgainstHistory($history)
                        ->withDefaultMode(PruningMode::configured()),
                );
            }

            // Roadmap 3.C: the session's todo list, re-shown at the tail when
            // the history no longer shows it current (compaction took the
            // call that wrote it; it went stale) or the model has not seen it
            // for INTERVAL_STEPS steps. Engine turns only: the tool is the
            // engine's, and only an engine reply carries the turn transcript
            // the row is persisted through (below).
            $reminder = null;
            if ($carriesLedger) {
                $todos = $runner->todos($transcripts, $sessionId);
                if (TodoReminder::due($todos, $history)) {
                    $reminder = TodoReminder::row($todos);
                    $visible[] = $reminder;
                }
            }

            // Roadmap 4.3-2: the background work still out for this host —
            // a background `Task` returned only its id, so this row is how a
            // later turn knows it is running and that its result will come
            // on its own. The same rules as the reminder above: engine turns
            // only, sent when its bytes changed, persisted where it was read.
            $activeRow = null;
            if ($carriesLedger) {
                $active = $runner->activeSubagents($backend);
                if (ActiveSubagentsBlock::due($active, $history)) {
                    $activeRow = ActiveSubagentsBlock::row($active);
                    if ($activeRow !== null) {
                        $visible[] = $activeRow;
                    }
                }
            }

            // The permission events (1.C-2) share the inbox: a question has to
            // reach the screen in the turn's own event order, between the tool
            // events around it.
            $onEvent = static function (ToolStarted|ToolFinished|SpendCapBreached|\SugarCraft\Code\Events\MediaProgress|ToolProgress|SubAgentActivity|PermissionAsked|PermissionResolved|\SugarCraft\Code\Events\ContextLedgerChanged $event) use ($inbox, $generation, $runner, $cancellation): void {
                if ($event instanceof SpendCapBreached) {
                    $runner->markSpendCapped($cancellation);
                }
                // Roadmap 3.B-3: what the turn just took out of the model's
                // view becomes the session's as its frame arrives, so the
                // transcript dims the rows while the turn runs.
                if ($event instanceof \SugarCraft\Code\Events\ContextLedgerChanged) {
                    $runner->observeLedger($cancellation, $event);
                }
                // Roadmap 3.C: a `Todo` call's new list becomes the session's
                // as its frame arrives, so the pane follows the turn live.
                if ($event instanceof ToolFinished) {
                    $runner->observeTodo($cancellation, $event);
                }
                $inbox[] = [$generation, $event];
            };

            // E494: thinking, on the same inbox. No embedder seam and no
            // streaming gate: reasoning is display-only — it never enters the
            // history and never reaches the model — and a thought has no
            // non-incremental form to fall back to.
            $onReasoning = static function (string $delta) use ($inbox, $generation): void {
                if ($delta === '') {
                    return;
                }
                $inbox[] = [$generation, new ReasoningDelta($delta)];
            };

            // Roadmap 1.C-4: the turn's `step` / `usage` frames, in turn
            // order, for the live status bar and the soft-cancel arm.
            $onStep = static function (StepStarted|UsageUpdated $event) use ($inbox, $generation): void {
                $inbox[] = [$generation, $event];
            };

            // ASKED STRUCTURALLY, never by class name or arity sniffing: a
            // backend that can report thinking declares ObservesReasoning,
            // and one that can put a question to us declares InteractiveTurn
            // (the promise to answer every ASK the turn raises). A plain
            // backend is called with the four arguments it documents.
            //
            // A turn cancelled before it ran — while it waited for the
            // snapshot of its files — asks no backend anything, whatever that
            // backend makes of a token that is already spent.
            $promise = match (true) {
                $cancellation->isCancelled() => \React\Promise\reject(new \RuntimeException('Request cancelled')),
                $backend instanceof InteractiveTurn
                    => $backend->completeInteractive($visible, $onToken, $cancellation, $onEvent, $onReasoning, $onStep),
                $backend instanceof ObservesReasoning
                    => $backend->completeAsync($visible, $onToken, $cancellation, $onEvent, $onReasoning),
                default => $backend->completeAsync($visible, $onToken, $cancellation, $onEvent),
            };

            // Was the promise ALREADY settled when the dispatch above
            // returned? A probe attached to a settled react/promise fires
            // synchronously at attach time; a pending one fires only later,
            // after this factory has returned and the loop has resumed. That
            // difference is exactly the blocking fallback's signature
            // (EngineBackend without ext-pcntl runs the whole turn on the
            // loop thread): every tool event it queued arrived while the pump
            // and the framerate timer could not run, so the settle below is
            // an after-the-fact REPLAY, not a live tail. Stamping it lets
            // Chat pace the fold rows one frame apart instead of landing all
            // of them — the turn's whole tool story — in a single painted
            // frame (the user-visible "all rows at once" symptom).
            $settledInline = false;
            $promise->then(
                static function () use (&$settledInline): void {
                    $settledInline = true;
                },
                static function () use (&$settledInline): void {
                    $settledInline = true;
                },
            );
            $replay = $settledInline;

            // The permission events never ride a BackendToolEventsMsg: they
            // stay on the inbox for the live pump, which takes down a modal
            // whose question the turn's end settled (`cancelled`) — the settle
            // would otherwise drain that fact away with the turn and leave the
            // modal up over a question nobody is waiting on.
            $drain = static function () use ($inbox, $generation): array {
                $held = [];
                $rest = [];
                foreach ($inbox as $entry) {
                    if ($entry[1] instanceof PermissionAsked || $entry[1] instanceof PermissionResolved) {
                        $held[] = $entry;
                    } elseif ($entry[1] instanceof StepStarted || $entry[1] instanceof UsageUpdated
                        || $entry[1] instanceof \SugarCraft\Code\Events\ContextLedgerChanged) {
                        // Live-only (1.C-4): the settled reply carries the
                        // turn's real usage, and a finished turn has no step;
                        // nor a ledger change (3.B-3) — the reply carries the
                        // turn's whole ledger, saved below.
                        continue;
                    } else {
                        $rest[] = $entry;
                    }
                }
                $inbox->exchangeArray($rest);
                $events = self::drainInbox($inbox, $generation);
                $inbox->exchangeArray($held);

                return $events;
            };

            $settle = static function (Message $message, bool $failed) use ($runner, $drain, $generation, $cancellation, $transcripts, $sessionId, $carriesLedger, $reminder, $activeRow, $replay): Msg {
                // Roadmap 2.2-2: the ledger the turn ended with becomes the
                // session's, and leaves the reply — it is transport, and the
                // reply goes on to be a stored row.
                if ($carriesLedger && $message->contextLedger !== null) {
                    $runner->saveLedger($transcripts, $sessionId, $message->contextLedger);
                    $message = $message->withContextLedger(null);
                }
                // Roadmap 3.C: the todo reminder this dispatch sent goes into
                // the history at the place the model read it — ahead of the
                // turn's own rows — so it is a copy the next due() check sees
                // and the next request's cached prefix. A tool-free answer
                // may bring no transcript at all; it still carries its step
                // id, which is what lets the fold keep it as the turn's reply.
                // A failed turn has neither, and its next dispatch decides again.
                // The "Active subagents" row (4.3-2) rides the same way, after it.
                $dispatchRows = \array_values(\array_filter([$reminder, $activeRow]));
                if ($dispatchRows !== [] && !$failed && ($message->turnTranscript !== [] || $message->stepId !== null)) {
                    $message = $message->withTurnTranscript([...$dispatchRows, ...$message->turnTranscript]);
                }
                $events = $drain();
                if ($events === []) {
                    // Nothing left to fold: the reply lands next, so the turn
                    // closes now and its end follows every event it reported.
                    $runner->complete($cancellation, $message, $failed);

                    return new AssistantMsg($message, $generation);
                }

                // Events still to fold: the turn closes when the caller has
                // applied the last of them ({@see completeParked()}), so
                // `turn.completed` never lands above the tool rows it ended.
                $runner->park($cancellation, $message, $failed);

                return new BackendToolEventsMsg($events, $message, $generation, $cancellation, $replay);
            };

            return $promise->then(
                static fn (Message $msg): Msg => $settle($msg, false),
                // A turn that failed AFTER running tools still shows what
                // those tools did — otherwise the placeholders queued for
                // them would be the only trace and they never even render.
                static fn (\Throwable $e): Msg => $settle(
                    Message::assistant('_[error: ' . SecretRedactor::new()->redact($e->getMessage()) . ']_')
                        ->withUiOnly()
                        ->withError(kind: ProviderFailureKind::of($e)),
                    true,
                ),
            );
        };
    }

    /**
     * Take everything this turn queued but the live pump never got to, and
     * leave the inbox empty.
     *
     * Called once per turn, when the backend's promise settles. Events
     * belonging to some OTHER generation are discarded rather than returned:
     * they can only be an aborted turn's, and the resolving turn's
     * {@see BackendToolEventsMsg} would carry them under the wrong stamp.
     *
     * Undrained {@see TokenDelta}s and {@see ReasoningDelta}s are discarded
     * outright, whatever their generation: {@see BackendToolEventsMsg}
     * carries tool lifecycle states, and the settled Message beside them
     * already contains every byte those deltas described — its content for
     * the one, its `reasoning` for the other.
     *
     * @param \ArrayObject<int, array{0: int, 1: object}> $inbox
     * @return list<ToolStarted|ToolFinished|SpendCapBreached|SubAgentActivity>
     */
    public static function drainInbox(\ArrayObject $inbox, int $generation): array
    {
        $events = [];
        foreach ($inbox as [$eventGeneration, $event]) {
            if ($eventGeneration === $generation
                && !$event instanceof TokenDelta
                && !$event instanceof ReasoningDelta) {
                $events[] = $event;
            }
        }
        $inbox->exchangeArray([]);

        return $events;
    }

    // ── the session's context ledger (roadmap 2.2-2) ───────────────────

    /**
     * $sessionId's context ledger as the next turn will start from it: the
     * stored one when $transcripts persists, else the one this runner kept
     * from the session's last turn, else an empty one.
     */
    public function ledger(?TranscriptStore $transcripts, ?string $sessionId): ContextLedger
    {
        if ($sessionId !== null && $transcripts?->persists() === true) {
            $stored = $transcripts->loadLedger($sessionId);
            if ($stored !== null) {
                // Held as well (3.B-3), for heldLedger(): the store stays
                // the copy this reads first, so holding shadows nothing.
                return $this->ledgers[$sessionId] = $stored;
            }
        }

        return $this->ledgers[$sessionId ?? ''] ?? ContextLedger::new();
    }

    /**
     * $sessionId's context ledger as this runner holds it, or null when it
     * holds none — the store is never read, so the transcript can call it
     * per frame (roadmap 3.B-3: the pruned / distilled badges). Held from
     * every save, a live `ledger` frame's included.
     */
    public function heldLedger(?string $sessionId): ?ContextLedger
    {
        return $this->ledgers[$sessionId ?? ''] ?? null;
    }

    /**
     * Apply a running turn's {@see \SugarCraft\Code\Events\ContextLedgerChanged}
     * to its session's ledger and keep it (roadmap 3.B-3, DCP §13.2 G) — the
     * mid-turn view of a `Prune`. Idempotent with the turn's settle, which
     * saves the turn's whole final ledger over it. A turn this runner did
     * not start changes nothing.
     */
    public function observeLedger(?CancellationSource $turn, \SugarCraft\Code\Events\ContextLedgerChanged $event): void
    {
        $state = $this->state($turn);
        if ($state === null) {
            return;
        }
        $sessionId = $state['sessionId'];
        $this->saveLedger($state['transcripts'], $sessionId, $this->ledger($state['transcripts'], $sessionId)->apply($event->delta));
    }

    /**
     * Keep $ledger as $sessionId's: in this runner, and in the store when
     * $transcripts persists. The one writer of the session's ledger — a
     * settled turn's and a command's (`/sweep`, `/pruning`) both come here.
     */
    public function saveLedger(?TranscriptStore $transcripts, ?string $sessionId, ContextLedger $ledger): void
    {
        $this->ledgers[$sessionId ?? ''] = $ledger;
        if ($sessionId !== null && $transcripts?->persists() === true) {
            $transcripts->saveLedger($sessionId, $ledger);
        }
    }

    // ── the session's todo list (roadmap 3.C) ───────────────────────────

    /**
     * $sessionId's todo list: the one this runner holds, else the one the
     * store saved (then held), else an empty one. Held first because the
     * runner is the list's only writer; read at dispatch, never from `view()`.
     */
    public function todos(?TranscriptStore $transcripts, ?string $sessionId): TodoList
    {
        $key = $sessionId ?? '';
        if (isset($this->todos[$key])) {
            return $this->todos[$key];
        }
        if ($sessionId !== null && $transcripts?->persists() === true) {
            $stored = $transcripts->loadTodos($sessionId);
            if ($stored !== null) {
                return $this->todos[$key] = $stored;
            }
        }

        return TodoList::new();
    }

    /**
     * $sessionId's todo list as this runner holds it, or null when it holds
     * none — the store is never read, so the dock pane can call it per frame.
     */
    public function heldTodos(?string $sessionId): ?TodoList
    {
        return $this->todos[$sessionId ?? ''] ?? null;
    }

    /**
     * Keep $todos as $sessionId's: in this runner, and in the store's session
     * metadata when $transcripts persists. The one writer of the list.
     */
    public function saveTodos(?TranscriptStore $transcripts, ?string $sessionId, TodoList $todos): void
    {
        $this->todos[$sessionId ?? ''] = $todos;
        if ($sessionId !== null && $transcripts?->persists() === true) {
            $transcripts->saveTodos($sessionId, $todos);
        }
    }

    /**
     * $sessionId's context snapshot as this runner last measured it, or null
     * when nothing has been measured for it — the store is never consulted,
     * so the dock pane can call it per frame, exactly like {@see heldTodos()}.
     */
    public function heldContext(?string $sessionId): ?ContextCategories
    {
        return $this->contexts[$sessionId ?? ''] ?? null;
    }

    /**
     * Keep $context as $sessionId's snapshot (P-CTX.d's writer: Chat's
     * {@see \SugarCraft\Code\Chat::measureContextCmd()} pass). The latest
     * save wins the slot; a failed measurement never calls this, so the
     * pane keeps showing the previous stamp rather than an invented zero.
     */
    public function saveContext(?string $sessionId, ContextCategories $context): void
    {
        $this->contexts[$sessionId ?? ''] = $context;
    }

    /**
     * The {@see TodoUpdated} a finished `Todo` call means, applied — kept as
     * the turn's session's list and saved — or null for any other event: a
     * different tool, a call that failed (the list did not change), a result
     * a hook replaced so it no longer carries the rendering, or a turn this
     * runner did not start. An applied list is also recorded as the session's
     * durable `todo.updated` event.
     */
    public function observeTodo(?CancellationSource $turn, ToolFinished $event): ?TodoUpdated
    {
        $state = $this->state($turn);
        if ($state === null || $event->toolName !== Todo::NAME || $event->result->isError()) {
            return null;
        }
        $todos = TodoList::parse($event->result->content());
        if ($todos === null) {
            return null;
        }

        $this->saveTodos($state['transcripts'], $state['sessionId'], $todos);
        $updated = new TodoUpdated($event->toolCallId, $todos, $state['sessionId']);

        // Roadmap 3.C (with O-6c): the new list is broadcast as the durable
        // `todo.updated`, so a web client's todo panel follows the turn live
        // and a reconnecting one replays the latest list. Recorded as the
        // frame arrives — ahead of the call's own `tool.finished`, which the
        // host records when it folds the row.
        $this->record($state, SessionEvent::new(SessionEvent::TODO_UPDATED, [
            'toolCallId' => $updated->toolCallId,
            'items' => $todos->toArray(),
        ], $state['sessionId'], $state['turnId']));

        return $updated;
    }

    /**
     * The mode switch an approved `PlanExit` (roadmap 5.7-2) asks for, read
     * off the turn that just ended in $history — or null when its latest
     * `PlanExit` result was not an approval, or it called none.
     *
     * The host applies it once the turn has ended and only while the session
     * is still in `plan`: a running turn keeps the gate it forked with
     * ({@see \SugarCraft\Code\Tools\BuiltIn\PlanExitTool::approval()}).
     * The walk stops at the turn's user prompt and at a mode-switch row, so
     * an approval an earlier turn already applied is never applied again.
     *
     * @param list<Message> $history
     */
    public static function approvedPlanExit(array $history): ?\SugarCraft\Code\App\PermissionModeToggledMsg
    {
        for ($i = \count($history) - 1; $i >= 0; $i--) {
            $row = $history[$i];
            if (!$row->uiOnly && $row->role === Role::User) {
                return null;
            }
            if ($row->role === Role::System && str_starts_with($row->content, \SugarCraft\Code\Chat::MODE_NOTICE_PREFIX)) {
                return null;
            }
            foreach (array_reverse($row->toolResults) as $result) {
                if (!$result instanceof \SugarCraft\Code\ToolResult || $result->name !== \SugarCraft\Code\Tools\BuiltIn\PlanExitTool::NAME) {
                    continue;
                }

                return \SugarCraft\Code\Tools\BuiltIn\PlanExitTool::approval(
                    $result->name,
                    new \SugarCraft\Code\Tools\ToolResult('', $result->isError() ? (string) $result->error : $result->result, $result->isError()),
                );
            }
        }

        return null;
    }

    // ── what the caller folded ─────────────────────────────────────────

    /**
     * `tool.started` for a call whose placeholder the caller just appended.
     */
    public function recordToolStarted(?CancellationSource $turn, ToolStarted $event, Message $placeholder): void
    {
        $state = $this->state($turn);
        if ($state === null) {
            return;
        }

        $this->record($state, $this->projector->toolStartedEvent(
            $event,
            $state['transcripts']?->identityOf($placeholder),
            $state['sessionId'],
            $state['turnId'],
        ));
    }

    /**
     * `tool.finished` for a call whose finished $row the caller just wrote,
     * named by the identity its save will keep.
     */
    public function recordToolFinished(?CancellationSource $turn, ToolFinished $event, Message $row, ?Message $replaced): void
    {
        $state = $this->state($turn);
        if ($state === null) {
            return;
        }

        $this->record($state, $this->projector->toolFinishedEvent(
            $event,
            $row,
            $this->identify($state, $row),
            $replaced === null ? null : $state['transcripts']?->identityOf($replaced),
            $state['sessionId'],
            $state['turnId'],
        ));
    }

    /**
     * Any other event the caller folded: a permission question or its
     * settlement, a delegated run's beat, the step and bill frames, the spend
     * cap, a streaming delta. Ephemeral ones are built only when someone
     * listens.
     */
    public function recordEvent(?CancellationSource $turn, object $event): void
    {
        $state = $this->state($turn);
        if ($state === null) {
            return;
        }
        $ephemeral = $event instanceof TokenDelta || $event instanceof ReasoningDelta || $event instanceof StepStarted
            || $event instanceof ToolProgress
            || ($event instanceof SubAgentActivity && !\in_array($event->op, [SubAgentActivity::OP_STARTED, SubAgentActivity::OP_FINISHED], true));
        if ($ephemeral && !$this->hasListeners()) {
            return;
        }
        if ($event instanceof SpendCapBreached) {
            $this->markSpendCapped($turn);
        }

        $projected = $this->projector->backendEvent($event, $state['sessionId'], $state['turnId']);
        if ($projected !== null) {
            $this->record($state, $projected);
        }
    }

    /**
     * Close a turn whose events were all folded: `assistant.completed` for
     * the reply (named by the identity of the row it lands as) and
     * `turn.completed`. A turn cancelled hard records only its end.
     *
     * Refreshing the `@`-mention index is the FIRST act of every close
     * (C-WEB-1.c): {@see MentionIndex} memoizes one `git ls-files` per root
     * per process, so without this a file the turn wrote would stay invisible
     * to the popup — and to the web `@` list, which answers through the same
     * memo — until the process restarted. It runs before the early returns
     * because a cancelled or failed turn's tools ran too, and what they wrote
     * deserves to show at the next `@` just the same. The forget stays the
     * first act; since CC4-REST (2026-12-11, rank 43) a close also DROPS the
     * {@see WorkspaceWalk} memo alongside it (the same turn-end refresh seam
     * the walk's own docblock advertises), and a turn that named its root
     * through start()'s $mentionRoot now has that bounded re-list PAID AT THE
     * CLOSE via {@see MentionIndex::prewarm()} — so the next `@` answers warm
     * instead of paying the first-`@` cost the paragraph above describes.
     *
     * @internal the settle calls this; a caller reaches it through {@see completeParked()}
     */
    public function complete(?CancellationSource $turn, Message $reply, bool $failed = false): void
    {
        $state = $this->state($turn);
        MentionIndex::forget();
        WorkspaceWalk::forget();
        if ($state !== null && is_string($state['mentionRoot'] ?? null)) {
            MentionIndex::prewarm($state['mentionRoot']);
        }
        if ($state === null) {
            return;
        }
        unset($this->turns[$turn]);

        if ($turn->isCancelled()) {
            $this->record($state, SessionEvent::new(SessionEvent::TURN_COMPLETED, [
                'stopReason' => SessionEvent::STOP_CANCELLED,
            ], $state['sessionId'], $state['turnId']));

            return;
        }

        $identity = $this->identify($state, $reply);
        if ($failed) {
            $this->record($state, SessionEvent::new(SessionEvent::TURN_COMPLETED, array_filter([
                'stopReason' => SessionEvent::STOP_ERROR,
                'error' => $reply->content,
                'messageId' => $identity[0] ?? null,
            ], static fn (mixed $value): bool => $value !== null), $state['sessionId'], $state['turnId']));

            return;
        }

        $this->record($state, $this->projector->assistantCompletedEvent($reply, $identity, $state['sessionId'], $state['turnId']));
        $this->record($state, SessionEvent::new(SessionEvent::TURN_COMPLETED, [
            'stopReason' => TranscriptProjector::stopReason($reply, $turn->isSoftCancelled(), $state['spendCapped']),
        ], $state['sessionId'], $state['turnId']));
    }

    /**
     * Close a turn {@see start()}'s settle parked behind events the caller
     * still had to fold — called once the last of them is applied, or when
     * the caller drops them as superseded.
     */
    public function completeParked(?CancellationSource $turn): void
    {
        $state = $this->state($turn);
        if ($state === null || $state['parked'] === null) {
            return;
        }

        [$reply, $failed] = $state['parked'];
        $this->complete($turn, $reply, $failed);
    }

    /** @internal see {@see start()}'s settle */
    public function park(CancellationSource $turn, Message $reply, bool $failed): void
    {
        if (isset($this->turns[$turn])) {
            $state = $this->turns[$turn];
            $state['parked'] = [$reply, $failed];
            $this->turns[$turn] = $state;
        }
    }

    /** @internal noted from the backend's own callback, so it survives the settle drain */
    public function markSpendCapped(?CancellationSource $turn): void
    {
        if ($turn !== null && isset($this->turns[$turn])) {
            $state = $this->turns[$turn];
            $state['spendCapped'] = true;
            $this->turns[$turn] = $state;
        }
    }

    /**
     * @param list<Message> $history
     * @param string|null $mentionRoot the root to rewarm when this turn closes
     */
    private function open(CancellationSource $turn, array $history, ?TranscriptStore $transcripts, ?string $sessionId, ?string $mentionRoot): void
    {
        $state = [
            'turnId' => 't_' . bin2hex(random_bytes(8)),
            'sessionId' => $sessionId,
            'mentionRoot' => $mentionRoot,
            'transcripts' => $sessionId !== null && $transcripts?->persists() === true ? $transcripts : null,
            'spendCapped' => false,
            'parked' => null,
        ];
        $this->turns[$turn] = $state;

        // The prompt this dispatch answers: the newest row the user typed and
        // the model is sent (a hidden harness row is not one).
        $prompt = null;
        for ($i = \count($history) - 1; $i >= 0; $i--) {
            $row = $history[$i] ?? null;
            if ($row instanceof Message && $row->role === Role::User && !$row->uiOnly && $row->userVisible && $row->stepId === null) {
                $prompt = $row;
                break;
            }
        }
        $identity = $prompt === null ? null : $this->identify($state, $prompt);

        $this->record($state, SessionEvent::new(SessionEvent::TURN_STARTED, array_filter([
            'turnId' => $state['turnId'],
            'messageId' => $identity[0] ?? null,
        ], static fn (mixed $value): bool => $value !== null), $sessionId, $state['turnId']));
    }

    /**
     * @return array{turnId: string, sessionId: ?string, mentionRoot: ?string, transcripts: ?TranscriptStore, spendCapped: bool, parked: ?array{0: Message, 1: bool}}|null
     */
    private function state(?CancellationSource $turn): ?array
    {
        return $turn === null ? null : ($this->turns[$turn] ?? null);
    }

    /**
     * @param array{turnId: string, sessionId: ?string, transcripts: ?TranscriptStore} $state
     * @return array{0: string, 1: int}|null
     */
    private function identify(array $state, Message $row): ?array
    {
        if ($state['transcripts'] === null || $state['sessionId'] === null) {
            return null;
        }

        try {
            return $state['transcripts']->identify($state['sessionId'], $row);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Record a session event that no turn of this runner produced — the
     * prompt's own `message.created` (roadmap O-2g), written by
     * {@see TurnController::recordMessagesCreated()} before the turn starts —
     * through the same log-then-broadcast path the turn's events take, so a
     * listener hears it and a replay reads it under one seq.
     *
     * Returns the event as heard (a durable one stamped with the seq the log
     * gave it), or null when a durable event could not be written and so was
     * not broadcast either. A store that persists nothing, or no session id,
     * logs nothing and still broadcasts, as a turn's events do.
     */
    public function announce(SessionEvent $event, ?TranscriptStore $transcripts, ?string $sessionId): ?SessionEvent
    {
        return $this->record([
            'sessionId' => $sessionId,
            'transcripts' => $sessionId !== null && $transcripts?->persists() === true ? $transcripts : null,
        ], $event);
    }

    /**
     * Log a durable event (first), then tell the listeners.
     *
     * @param array{sessionId: ?string, transcripts: ?TranscriptStore} $state
     * @return SessionEvent|null the event as broadcast; null when a durable write failed
     */
    private function record(array $state, SessionEvent $event): ?SessionEvent
    {
        if ($event->isDurable()) {
            $log = $state['transcripts']?->events();
            if ($log !== null && $state['sessionId'] !== null) {
                try {
                    $event = $event->withSeq($log->append($state['sessionId'], $event->type, $event->payload(), $event->ts));
                } catch (\Throwable) {
                    // Not written, so not broadcast either (EventLog's
                    // contract): a listener must never get ahead of a replay.
                    return null;
                }
            }
        }

        foreach ($this->listeners as $key => $listener) {
            try {
                $listener($event);
            } catch (\Throwable) {
                unset($this->listeners[$key]);
            }
        }

        return $event;
    }
}
