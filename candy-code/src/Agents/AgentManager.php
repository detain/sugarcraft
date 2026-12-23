<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Commands\ShareCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Context\MemoryBlock;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Memory\AgentMemory;
use SugarCraft\McpClient\McpRouter;
use SugarCraft\Code\Permissions\ChannelToolScope;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Session\SessionStore;
use SugarCraft\Code\Skills\SkillListingSection;
use SugarCraft\Code\Skills\SkillMatcher;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Support\MediaStore;
use SugarCraft\Code\Support\SafeDelete;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\McpCallTool;
use SugarCraft\Code\Tools\BuiltIn\McpListTool;
use SugarCraft\Code\Tools\McpToolBridge;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Tool;

final class AgentManager
{
    /**
     * Tools every declared `tools` grant carries whenever the session offers
     * them (roadmap 4.6-2): `Team`, the task board a background teammate is
     * told to work through — claim, complete, repeat.
     *
     * WHY A GRANT DOES NOT NARROW IT. A grant lists what an agent may do to
     * the world; `Team` writes only the harness's own coordination state (the
     * board and mailbox under `~/.candy-code/teams`), never the project. Left
     * to the grant, every agent that declared one — the six built-in
     * definitions among them — could only report back and leave its lead to
     * do the bookkeeping, which is the shape teams exist to remove. So it
     * rides along with any grant ({@see resolveGrantedTools()}) and is
     * admitted per call ({@see grantRefusalFor()}), the way a parallel batch's
     * board is ({@see \SugarCraft\Code\Tools\Catalog\ToolCatalog::isMemberOnly()}).
     *
     * STILL REMOVABLE, AND ONLY ADDED WHEN OFFERED. A preset's
     * `disallowedTools: [Team]` keeps its agent off the board, and a session
     * whose registry has no `Team` (the operator disabled it, or an embedder
     * never built one) adds nothing — a coordination tool is not a grant a
     * run can be refused for lacking.
     *
     * @var list<string>
     */
    public const COORDINATION_TOOLS = [\SugarCraft\Code\Tools\BuiltIn\TeamTool::NAME];

    /**
     * The background-shell companions that come with any Bash grant
     * ({@see ridesWithBash()}); ShellSend comes only with an unscoped one.
     */
    public const SHELL_COMPANIONS = [
        \SugarCraft\Code\Tools\BuiltIn\ShellOutput::NAME,
        \SugarCraft\Code\Tools\BuiltIn\ShellStop::NAME,
    ];

    /** The most `tools` entries a refused call quotes back. */
    private const QUOTED_DECLARATIONS = 12;

    /**
     * How many FINISHED (complete, failed, stopped) sub-agents this manager
     * keeps once they have settled — audit AG-3.
     *
     * Without a cap the map only ever grew: every workflow stage and Task
     * delegation stayed in it with its full final output (often tens of KB)
     * for the life of the process, and {@see liveOutputs()} walks the whole
     * map on every frame, so a TUI left open running a workflow an hour got
     * both fatter and slower without bound. Nothing reads a finished row by
     * id after its batch returns — callers take the {@see AgentResult}s
     * {@see executeAll()} yields, and the Task tool holds its own SubAgent —
     * so old rows only feed the dashboard's recent-history views
     * ({@see liveOutput()}'s tail, the per-agent telemetry). 64 is far more
     * history than either shows while bounding the worst case to a few MB.
     * Pending and running rows are never counted or evicted: they are work
     * the user is still waiting on.
     */
    public const int RETAINED_TERMINAL_SUB_AGENTS = 64;

    /**
     * How long a background lane's transcripts outlive their last write: a
     * week, so a working day's lanes are there for the post-mortem after it
     * (about 300 KB a lane measured, so a busy day's 260 lanes cost about
     * 80 MB a day kept).
     */
    public const int LANE_RECORD_RETENTION_SECONDS = 7 * 86400;

    /**
     * The most a week of lane transcripts may hold together. A busy fleet can
     * write far more than the measured day, so past this the oldest lanes go
     * first, while a lane still being written or still in the background
     * session index (running, or its result not yet delivered) is never one.
     */
    public const int LANE_RECORDS_CAP_BYTES = 500 * 1024 * 1024;

    /**
     * The beat-name literal {@see \SugarCraft\Code\Workflows\WorkflowNarration}
     * narrates a whole workflow run under (the $name its beat() passes on
     * every frame — kept literal-synced by the end-to-end projection pin).
     * Unlike a roster name it cannot be spoofed into a visible row by a
     * user-picked agent name, so it is the ONE name
     * {@see projectRemoteSubAgent()} may build a minimal observing row for;
     * every other unknown name keeps the anti-spoof drop (f8b409285f7).
     */
    private const WORKFLOW_BEAT_NAME = 'workflow';

    /** @var array<string, Agent> */
    private array $agents = [];

    /** @var array<string, SubAgent> */
    private array $subAgents = [];

    /**
     * Telemetry of sub-agents evicted by {@see pruneTerminalSubAgents()},
     * keyed by agent name, so {@see tokensUsed()}, {@see costUsd()} and
     * {@see elapsedSeconds()} keep reporting the whole session after the rows
     * themselves are gone — the dashboard's cost column must not drop when an
     * old run is forgotten. Four scalars per agent name, so it stays small
     * however many runs pass through.
     *
     * @var array<string, array{tokens: int, cost: float, firstStart: ?int, lastEnd: ?int}>
     */
    private array $retiredTelemetry = [];

    /**
     * Ids inside {@see $subAgents} that are OBSERVED mirrors of a run living
     * in another process (the EngineBackend child running a TaskTool), written
     * only by {@see projectRemoteSubAgent()} and removed wholesale by
     * {@see clearProjectedSubAgents()}. Kept separate from the rows themselves
     * because a mirror is display state with no local lifecycle to drive:
     * stopping or re-timing it locally would LIE about a process this manager
     * does not own, and the next turn's clear must never touch rows this
     * process genuinely spawned.
     *
     * @var array<string, true>
     */
    private array $projectedSubAgentIds = [];

    private ?TeamManager $teamManager = null;

    /**
     * Step P-C1: where a finished delegated run becomes a `subagent` child
     * session — a resolver for the parent's session store, so the store opens
     * only when the first run finishes. Null (every manager but the launch's)
     * records nothing. @see recordChildSessionsIn()
     *
     * @var (\Closure(): (\SugarCraft\Code\Session\SessionStore|\SugarCraft\Code\Session\EnhancedSessionStore|null))|null
     */
    private ?\Closure $childSessionStore = null;

    /** @var array<string, true> by session id: the incognito sessions of a server ({@see keepNothingOf()}) */
    private array $unkept = [];

    /** The directory a run's transcript log must live under to be read back. */
    private ?string $transcriptRoot = null;

    /**
     * Child sessions this manager created, by the transcript log they were
     * read from — a resumed run continues the same log, so its finish
     * re-saves the same child rather than storing the conversation twice.
     *
     * @var array<string, string>
     */
    private array $childSessionsByLog = [];

    /** @var array<string, string> sub-agent id => child session id */
    private array $childSessionIds = [];

    /** @var array<string, true> agents whose withheld declarations are logged */
    private array $withheldGrants = [];

    /**
     * @param \Closure(PermissionMode): PermissionGate $permissionGateFactory Factory to create PermissionGate from PermissionMode
     * @param ?list<Tool> $toolRegistry The session's model-facing tool set —
     *        {@see \SugarCraft\Code\Cli\Bootstrap::tools()}'s return — from
     *        which {@see resolveGrantedTools()} selects the subset an agent's
     *        definition names. It is the CEILING and never a source: nothing
     *        below can hand a sub-agent a tool this array does not already
     *        contain, which is the same argument
     *        {@see \SugarCraft\Code\Cli\Bootstrap::filterToolSet()} rests on.
     *
     *        NULL, THE DEFAULT, IS NOT AN EMPTY REGISTRY. It means the caller
     *        supplied none, and no grant is resolved: {@see grantedToolsFor()}
     *        answers null ("no narrowing") and a sub-agent runs on its
     *        caller's own roster, so a caller that has no tool set (most test
     *        doubles in `tests/`) is not forced to invent one. An empty ARRAY
     *        is a different statement: a registry exists and offers nothing,
     *        so any declaration at all is refused.
     * @param ?list<Tool> $toolUniverse The CEILING that {@see $toolRegistry}
     *        was filtered FROM — the unfiltered built-in + MCP set, before
     *        `allowedTools`/`disabledTools` shrink it. It exists for exactly
     *        one distinction, and {@see resolveGrantedTools()} carries the
     *        whole argument: a declaration matching no registry entry is a
     *        SESSION NARROWING (intersect — the grant survives without the
     *        removed tool) when the unfiltered ceiling still has it, and a
     *        TYPO (refuse) when nothing ever had it. Null — every caller that
     *        cannot produce the ceiling — keeps the old all-or-nothing
     *        refusal: the behaviour that half the truth can support.
     * @param ?string $projectRoot The workspace root a sub-agent's tools
     *        resolve a relative path against — the session's `--root`. It is
     *        the default root of the agent's own grant check
     *        ({@see grantRefusalFor()}) when the caller hands in none, so a
     *        sub-agent's call is judged as the file the tool will open, the
     *        same as the main loop's (audit F-J3): `Deny Read(/proj/secret.txt)`
     *        also stops `secret.txt`, `./secret.txt` and a symlink to it, and a
     *        symlink cannot launder an `Allow`. Null — every caller that has no
     *        root, most test doubles — keeps the lexical-only matching, which
     *        judges a path by its spelling alone.
     */
    public function __construct(
        private ProviderInterface $provider,
        private SkillRegistry $skillRegistry,
        private ?AgentWorkerPool $workerPool = null,
        private ?\Closure $permissionGateFactory = null,
        private ?array $toolRegistry = null,
        private ?array $toolUniverse = null,
        private ?string $projectRoot = null,
    ) {}

    /**
     * Register an agent.
     */
    public function register(Agent $agent): void
    {
        $this->agents[$agent->name] = $agent;
    }

    /**
     * Launch-time notices for roster agents that name a tool THIS session
     * narrowed away — the operator-facing half of the ceiling decision, and the
     * notice-drain answer for user and foreign presets.
     *
     * A WARNING, never a refusal. `disabledTools: ["Bash"]` is a documented
     * configuration and a preset naming `Bash` is not the operator's mistake;
     * {@see resolveGrantedTools()} lets such a grant SURVIVE, narrowed, and
     * this method is what keeps the surviving-narrowing from being silent —
     * an operator watching a coder sub-agent decline to run commands has to
     * be able to learn why without reading the matcher source.
     *
     * The THIRD polarity is deliberately absent: a name the UNFILTERED
     * ceiling never had gets no warning here. It has no safe load-time
     * answer — the preset may never be run in this session — and its honest
     * moment is grant resolution, where {@see resolveGrantedTools()} refuses
     * it with the agent and the name in hand.
     *
     * Reports, does not police: malformed and non-string declarations are
     * SKIPPED, not thrown, because a launch notice must not become a new
     * startup crash class — the strict parse every real consumer runs
     * (`resolveGrantedTools()`, `grantRefusalFor()`) still refuses
     * those at the enforceable moment. Non-Tool entries in the universe are
     * likewise skipped here for the same reason; grant resolution throws on
     * them. With no registry or no universe there is nothing to compare, and
     * nothing is claimed: an empty list. An EMPTY registry is suppressed for
     * the same reason in a louder shape: a toolless session has already been
     * told so once, session-wide, at launch — echoing that verdict per agent
     * per declaration is noise that would bury the notice it echoes.
     *
     * Pull-based like {@see \SugarCraft\Code\Cli\Bootstrap}'s other
     * launch-notice collectors (refusedDirectories and friends): computed on
     * demand from the CURRENT roster rather than accumulated at register(),
     * so late registrations are reported and no stale notice outlives a
     * re-registered agent.
     *
     * @return list<string>
     */
    public function narrowedGrantWarnings(): array
    {
        if ($this->toolRegistry === null || $this->toolRegistry === [] || $this->toolUniverse === null) {
            return [];
        }

        $registryNames = [];
        foreach ($this->toolRegistry as $tool) {
            if ($tool instanceof Tool) {
                $registryNames[] = $tool->name();
            }
        }

        $ceilingNames = [];
        // What `--restricted` took is not the settings' doing, and is told at launch.
        foreach (\SugarCraft\Code\Cli\RestrictedTools::of(array_values($this->toolUniverse)) as $tool) {
            if ($tool instanceof Tool) {
                $ceilingNames[] = $tool->name();
            }
        }

        $notices = [];
        foreach ($this->agents as $agent) {
            foreach (['tools' => $agent->tools, 'disallowedTools' => $agent->disallowedTools] as $field => $declarations) {
                foreach ($declarations as $declaration) {
                    if (!is_string($declaration)
                        || PermissionRule::patternRejectionReason($declaration) !== null
                    ) {
                        continue; // the grant-time strict path owns those
                    }

                    if ($this->isNarrowedBySession($declaration, $registryNames, $ceilingNames)) {
                        $notices[] = Lang::t('agents.notice.grant_narrowed', [
                            'agent' => $agent->name,
                            'declaration' => $declaration,
                            'field' => $field,
                        ]);
                    }
                }
            }
        }

        return $notices;
    }

    /**
     * Does this parsed-clean declaration name something the SESSION removed,
     * rather than something that matched or never existed?
     *
     * @param list<string> $registryNames
     * @param list<string> $ceilingNames
     */
    private function isNarrowedBySession(string $declaration, array $registryNames, array $ceilingNames): bool
    {
        $namePattern = (new PermissionRule($declaration, PermissionAction::Allow))->toolNamePattern();

        foreach ($registryNames as $name) {
            if (PermissionRule::matchesToolName($namePattern, $name)) {
                return false; // the session still offers it — not narrowed
            }
        }

        foreach ($ceilingNames as $name) {
            if (PermissionRule::matchesToolName($namePattern, $name)) {
                return true; // the ceiling had it; policy removed it
            }
        }

        return false; // never existed — the grant-time refusal owns this one
    }

    /**
     * Get an agent by name.
     */
    public function get(string $name): ?Agent
    {
        return $this->agents[$name] ?? null;
    }

    /**
     * Get all agents.
     *
     * @return array<Agent>
     */
    public function all(): array
    {
        return array_values($this->agents);
    }

    /**
     * Get active agents.
     *
     * "Active" is what every renderer keys off — {@see
     * \SugarCraft\Code\Tui\Components\AgentDashboardPane::agentEntry()} and {@see
     * \SugarCraft\Code\Tui\Components\AgentDashboardPane::agentEntry()} both
     * map it onto the literal status string "working" — so an agent with a
     * live sub-agent is active here even when its registration says
     * otherwise. That derivation is what lets a roster be registered as idle
     * templates ({@see \SugarCraft\Code\Cli\Bootstrap::agentRoster()}) without
     * the launch painting a permanent strip of agents claiming to be working
     * on a session where nothing has been delegated yet.
     *
     * The derived case returns a `withActive(true)` COPY rather than mutating
     * the registration: the registration is the configured agent and outlives
     * any sub-agent, and callers that registered an agent as active still get
     * their own instance back untouched.
     *
     * @return array<Agent>
     */
    public function active(): array
    {
        $active = [];

        foreach ($this->agents as $agent) {
            if ($this->isWorking($agent->name)) {
                $active[] = $agent->isActive ? $agent : $agent->withActive(true);
                continue;
            }

            if ($agent->isActive) {
                $active[] = $agent;
            }
        }

        return $active;
    }

    /**
     * Whether the named agent has at least one sub-agent that has not reached
     * a terminal state.
     *
     * Pending counts as working: a sub-agent queued behind
     * {@see AgentWorkerPool}'s concurrency limit — when a cap is set; the
     * limit is opt-in — is work the user asked for
     * and is waiting on, and reporting it as idle would make a saturated pool
     * look like an empty one.
     */
    public function isWorking(string $agentName): bool
    {
        foreach ($this->subAgentsOf($agentName) as $subAgent) {
            if (!$subAgent->isComplete() && !$subAgent->isStopped()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Create and start a subagent.
     *
     * EVERY SUB-AGENT GETS ITS OWN MODE, NARROW-ONLY (roadmap 4.1-2). The
     * gate is built for the stricter of $permissionMode and $sessionMode
     * ({@see PermissionMode::stricterOf()}): a preset can ask for less than
     * the session that delegates to it allows, never more. This replaced a
     * session-wide seal that locked the FIRST sub-agent's mode for the rest of
     * the session and threw `LogicException` the moment a second preset
     * declared a different one — so two presets with different modes could
     * not both be delegated to, while nothing stopped the first from being
     * wider than the session. Narrowing per sub-agent keeps what the seal was
     * for (no delegation escalates the session) without that.
     *
     * AMENDMENT (owner ruling 2026-10-06): `bypass-permissions` inherits
     * DOWNWARD. When $sessionMode is bypass the child gets bypass regardless
     * of the preset's `permissionMode:` — the operator of a bypass session has
     * waived the prompts for the whole tree, and silently re-prompting inside
     * a sub-agent contradicts the mode's own contract. Every other session
     * mode keeps the narrow-only merge above, and tool GRANTS are unaffected
     * in both directions: a preset's `tools:` still bounds what its agent can
     * call, which is scoping rather than permission-mode policy.
     *
     * CHANNEL SCOPE RIDES THE DELEGATION (D6). A session admitted under a
     * per-group/channel tool policy carries that policy's scope on its gate;
     * passing the same {@see ChannelToolScope} here puts it on the sub-agent's
     * own gate, so a channel deny — or a refusing-all admission — binds
     * delegated calls exactly as it binds the session's. Null is an
     * unrestricted session: the child's gate then carries no channel opinion.
     * The scope is a restriction only; it never grants a tool the preset's
     * `tools:` lacks.
     *
     * @param PermissionMode|null $permissionMode The mode the agent asks for —
     *        a preset's `permissionMode:`. Null for one that names none: it
     *        runs in the session's, so what the session does unasked its
     *        agents do unasked too.
     * @param PermissionMode|null $sessionMode The mode of the session that
     *        delegates — the ceiling. Null when the caller has no session gate
     *        to name; the requested mode then stands as asked.
     * @param ChannelToolScope|null $sessionScope The D6 channel scope carried
     *        by the delegating session's gate, if any; see the paragraph above.
     */
    public function createSubAgent(string $agentName, string $task, ?PermissionMode $permissionMode = null, ?PermissionMode $sessionMode = null, ?ChannelToolScope $sessionScope = null): SubAgent
    {
        $agent = $this->get($agentName);
        if ($agent === null) {
            throw new \RuntimeException("Unknown agent: $agentName");
        }

        $mode = $permissionMode ?? $sessionMode ?? PermissionMode::Default;
        if ($sessionMode !== null) {
            // BYPASS INHERITS (owner ruling 2026-10-06): a bypass session's
            // children run bypass too, whatever their preset asks — the
            // narrow-only doctrine exists to stop a delegate ESCAPING a
            // session's limits, and bypass sets none to escape. Grants still
            // scope which tools the child holds.
            $mode = $sessionMode->isBypass()
                ? PermissionMode::BypassPermissions
                : $mode->stricterOf($sessionMode);
        }

        $gate = $this->createPermissionGate($mode, $sessionScope);

        $subAgent = new SubAgent(
            // The literal prefix is a NAMESPACE, not an entropy source —
            // uniqid('a') and uniqid('b') at one instant differ only in those
            // bytes and carry the same 13-hex microtime. The pid and the
            // more-entropy flag are what make two processes' ids distinct; the
            // id reaches disk through AgentWorkerPool::resultFile().
            id: uniqid('subagent_' . getmypid() . '_', true),
            agent: $agent,
            task: $task,
            permissionGate: $gate,
        );

        $this->subAgents[$subAgent->id] = $subAgent;
        // A Task run settles its SubAgent outside this manager, so the next
        // launch is where its finished row gets counted against the cap. The
        // row just added is pending and therefore never a candidate.
        $this->pruneTerminalSubAgents();

        return $subAgent;
    }

    /**
     * Materialise or advance the mirror row for one {@see SubAgentActivity}
     * frame — the display-side half of the fix for delegations that run
     * inside {@see \SugarCraft\Code\Backend\EngineBackend::completeAsync()}'s
     * forked child, whose own AgentManager writes die with that child.
     *
     * THE FRAMES ARE OBSERVED TRUTH, NOT A LIFECYCLE TO ENFORCE. Every guard
     * below drops a beat rather than throwing: a mirror's whole contract is to
     * show what the child last said, and a red parent over a display frame
     * would cost a working turn for a stale row. Concretely —
     *  - a started frame for a name this roster does not know cannot build a
     *    row (no Agent to hang it on) and is dropped — the single allowed
     *    exception being the reserved {@see self::WORKFLOW_BEAT_NAME} literal
     *    a workflow run narrates under, which hangs on a minimal observing
     *    Agent instead (never a roster registration);
     *  - a progress/finished frame for an id never started here is an orphan
     *    (frames from before the current turn's clear, or a child ahead of a
     *    dropped started frame) and is dropped;
     *  - any beat arriving after the row went terminal is ignored: terminal
     *    means the finished frame already landed, and sockets keep no promise
     *    about what a late reader sees.
     *
     * A `queued` beat (a Task member waiting for a delegation slot) makes a
     * PENDING row under its placeholder id; the member's `started` beat, which
     * names the same parent call, replaces it with the real run.
     *
     * Projection builds no {@see createSubAgent()} permission gate on purpose:
     * a mirror launches nothing, it reports a run the session's own engine
     * child already governed, so the row carries no PermissionGate.
     *
     * @return SubAgentActivity the beat as projected: $activity itself, or —
     *         for a finished run stored as a child session (step P-C1,
     *         {@see recordChildSessionsIn()}) — a copy naming that session, for
     *         the consumers after this one to carry on
     */
    public function projectRemoteSubAgent(SubAgentActivity $activity): SubAgentActivity
    {
        // Step P-C1: a finished run becomes a child session first, whatever
        // the mirror row below makes of the beat — a run whose started beat
        // was never seen still ran, and its log is still complete.
        if ($activity->op === SubAgentActivity::OP_FINISHED) {
            $childSessionId = $this->recordChildSession($activity);
            if ($childSessionId !== null) {
                $activity = $activity->withChildSessionId($childSessionId);
            }
        }

        if ($activity->op === SubAgentActivity::OP_STARTED || $activity->op === SubAgentActivity::OP_QUEUED) {
            $agent = $this->get($activity->name);
            if ($agent === null) {
                if ($activity->name !== self::WORKFLOW_BEAT_NAME) {
                    return $activity;
                }
                $agent = $this->workflowNarrationAgent($activity);
            }

            $queued = $activity->op === SubAgentActivity::OP_QUEUED;
            if (!$queued && $activity->parentCallId !== '') {
                $placeholder = SubAgentActivity::queuedId($activity->parentCallId);
                if (isset($this->projectedSubAgentIds[$placeholder])) {
                    unset($this->subAgents[$placeholder], $this->projectedSubAgentIds[$placeholder]);
                }
            }

            $row = new SubAgent(id: $activity->id, agent: $agent, task: $activity->task);
            if (!$queued) {
                $row->status = SubAgent::STATUS_RUNNING;
                $row->startedAt = new \DateTimeImmutable();
            }
            $row->output = $activity->tail;
            self::applyTotals($row, $activity);

            $this->subAgents[$row->id] = $row;
            $this->projectedSubAgentIds[$row->id] = true;

            return $activity;
        }

        $row = $this->subAgents[$activity->id] ?? null;
        if ($row === null || !isset($this->projectedSubAgentIds[$activity->id]) || !$row->isRunning()) {
            return $activity;
        }

        self::applyTotals($row, $activity);

        if ($activity->op === SubAgentActivity::OP_PROGRESS) {
            $row->output = $activity->tail;
            $row->status = SubAgent::STATUS_STREAMING;

            return $activity;
        }

        // OP_FINISHED. The frame says the run ended; what its tail carries is
        // the report or, when there was none, the trail the child kept. A v2
        // frame says HOW it ended (P-B1): failed and cancelled runs settle
        // FAILED/STOPPED with their reason, where every run used to settle
        // COMPLETE. A v1 frame carries no outcome and keeps that old reading.
        $row->output = $activity->tail;
        // A run moved to the background (P-E3) did not complete here: its
        // foreground leg STOPPED and a background session carries the work.
        $row->status = match ($activity->outcome) {
            SubAgentActivity::OUTCOME_FAILED => SubAgent::STATUS_FAILED,
            SubAgentActivity::OUTCOME_CANCELLED, SubAgentActivity::OUTCOME_BACKGROUNDED => SubAgent::STATUS_STOPPED,
            default => SubAgent::STATUS_COMPLETE,
        };
        if ($activity->error !== null && $row->status !== SubAgent::STATUS_COMPLETE) {
            $row->error = $activity->error;
        } elseif ($activity->outcome === SubAgentActivity::OUTCOME_BACKGROUNDED) {
            $row->error = 'moved to the background';
        }
        $row->stepCapped = $activity->outcome === SubAgentActivity::OUTCOME_STEP_CAP;
        $row->completedAt = new \DateTimeImmutable();

        return $activity;
    }

    /**
     * The minimal observing Agent a reserved-literal workflow beat hangs on:
     * a value shape the {@see SubAgent} row requires, NOTHING more. It is
     * deliberately never registered — no roster entry, no gate, no model or
     * tool surface — so the anti-spoof law (an arbitrary unknown name must
     * not mint a visible row) stays exactly intact for every other name. The
     * run's own label rides the beat itself (the workflow name in the started
     * frame's task; narration's description says "Workflow '<name>'") and
     * lands on the row through the ordinary projection build.
     */
    private function workflowNarrationAgent(SubAgentActivity $activity): Agent
    {
        return new Agent(
            name: self::WORKFLOW_BEAT_NAME,
            description: trim($activity->description) !== '' ? trim($activity->description) : 'workflow run',
            prompt: '',
            model: '',
            provider: '',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: false,
        );
    }

    /**
     * Store finished runs as `subagent` child sessions of the session that
     * delegated them (step P-C1, Appendix P §5.6): the row, the transcript
     * read back from the run's own log, and how it ended. $store resolves the
     * session store when the first run finishes; $transcriptRoot is the
     * directory a log a frame names must live under
     * ({@see \SugarCraft\Code\Agents\Live\SubAgentTranscriptLog::isLogPath()}).
     *
     * ONLY THE PARENT WRITES. {@see projectRemoteSubAgent()} runs in the
     * process that owns the screen, never in a forked turn child, so the
     * inherited PDO handle is never used across a fork.
     *
     * @param \Closure(): (\SugarCraft\Code\Session\SessionStore|\SugarCraft\Code\Session\EnhancedSessionStore|null) $store
     */
    public function recordChildSessionsIn(\Closure $store, ?string $transcriptRoot = null): void
    {
        $this->childSessionStore = $store;
        $this->transcriptRoot = $transcriptRoot;
    }

    /**
     * Session $sessionId is an incognito one: its runs are not stored, and
     * that this is so is no failure to tell of. An incognito launch binds no
     * store at all; a server has sessions of both kinds.
     */
    public function keepNothingOf(string $sessionId): void
    {
        $this->unkept[$sessionId] = true;
    }

    /** The child session run $subAgentId was stored as, or null. */
    public function childSessionIdOf(string $subAgentId): ?string
    {
        return $this->childSessionIds[$subAgentId] ?? null;
    }

    /**
     * The session store reader {@see recordChildSessionsIn()} bound, run
     * once — or null when nothing is bound. A conversation-inheriting fork
     * reads the parent transcript through this handle: the store a launch
     * records child sessions INTO is the only one its fork may honestly
     * inherit FROM, so the two paths can never disagree about what the
     * parent conversation is.
     */
    public function boundSessionStore(): SessionStore|EnhancedSessionStore|null
    {
        $reader = $this->childSessionStore;

        return $reader === null ? null : $reader();
    }

    /**
     * The child session $finished was stored as, or null when nothing could
     * be stored: no store bound, no parent session or log on the frame, a log
     * outside the transcript root, or a store that refused. A refusal is said
     * once on the notice channel — a run that is not stored is a run the user
     * cannot reopen — and never fails the projection.
     */
    private function recordChildSession(SubAgentActivity $finished): ?string
    {
        $log = $finished->transcriptLog;
        $parent = $finished->parentSessionId;
        if ($this->childSessionStore === null || $log === null || $parent === null || isset($this->unkept[$parent])
            || !\SugarCraft\Code\Agents\Live\SubAgentTranscriptLog::isLogPath($log, $this->transcriptRoot)) {
            return null;
        }

        try {
            $store = ($this->childSessionStore)();
            if ($store === null) {
                return null;
            }

            $childId = $this->childSessionsByLog[$log] ?? null;
            if ($childId === null) {
                $row = $this->subAgents[$finished->id] ?? null;
                $model = $row?->runModel !== null && $row->runModel !== '' ? $row->runModel : $finished->model;
                $label = trim($finished->description) !== '' ? trim($finished->description) : $finished->name;
                $childId = $store->createChildSession(
                    $parent,
                    \SugarCraft\Code\Session\SessionKind::Subagent,
                    $finished->name,
                    $finished->parentCallId === '' ? null : $finished->parentCallId,
                    $this->provider->name(),
                    $model,
                    "{$label} (@{$finished->name})",
                );
                $this->childSessionsByLog[$log] = $childId;
            }

            if ($store instanceof \SugarCraft\Code\Session\EnhancedSessionStore) {
                $store->saveTranscript(
                    $childId,
                    \SugarCraft\Code\Agents\Live\AgentTranscriptTail::messages(
                        \SugarCraft\Code\Agents\Live\AgentTranscriptTail::readAll($log),
                    ),
                );
            }
            $store->markSubAgentStatus($childId, match ($finished->outcome) {
                SubAgentActivity::OUTCOME_FAILED => 'failed',
                SubAgentActivity::OUTCOME_CANCELLED => 'cancelled',
                // P-E3: this leg was interrupted; a background session goes on.
                SubAgentActivity::OUTCOME_BACKGROUNDED => 'interrupted',
                default => 'complete',
            });
        } catch (\Throwable $unstored) {
            RuntimeNoticeSink::warn(Lang::t('agents.notice.child_not_stored', [
                'name' => $finished->name,
                'reason' => $unstored->getMessage(),
            ]));

            return null;
        }

        $this->childSessionIds[$finished->id] = $childId;
        // Nothing else on the row or the card names the other.
        \SugarCraft\Code\Agents\Live\AgentRunCards::updateRun(
            $parent,
            $finished->id,
            static fn (array $card): array => ['childSessionId' => $childId] + $card,
        );

        return $childId;
    }

    /**
     * Carry a beat's running totals onto its mirror row. They are totals,
     * not deltas, so the row simply takes them — but never lets them fall:
     * beats can arrive out of order, and an older one must not wind a
     * token count backwards.
     */
    private static function applyTotals(SubAgent $row, SubAgentActivity $activity): void
    {
        $row->tokensUsed = max($row->tokensUsed, $activity->tokensUsed);
        $row->costUsd = max($row->costUsd, $activity->costUsd);
        $row->outputLines = max($row->outputLines, $activity->lines);
        if ($activity->model !== '') {
            $row->runModel = $activity->model;
        }
        // The spoken name is not a total; it rides whenever the beat carries one.
        if ($activity->askedModel !== '') {
            $row->askedModel = $activity->askedModel;
        }
        // Not a total, so not max()'d: a context legitimately shrinks
        // (compaction), and the latest figure is the true one.
        if ($activity->contextTokens > 0) {
            $row->contextTokens = $activity->contextTokens;
        }
        // The whole recent list rides every beat; an empty one is a beat
        // from before the run called anything, never a reason to forget.
        if ($activity->calls !== []) {
            $row->recentCalls = $activity->calls;
        }
    }

    /**
     * Drop every mirror row, keeping the rows this process spawned itself.
     *
     * Called at the parent's turn dispatch, as the memory bound on mirror
     * rows: {@see pruneTerminalSubAgents()} skips them, so without this they
     * would pile up for the whole session. It decides nothing a view shows —
     * a mirror row is listed while its run works and for the agent-list
     * linger after it ended ({@see \SugarCraft\Code\Agents\Live\AgentLinger}),
     * and a run whose turn ended without its end is closed at that edge
     * ({@see \SugarCraft\Code\Agents\Live\OrphanedRuns}).
     */
    public function clearProjectedSubAgents(): void
    {
        foreach (array_keys($this->projectedSubAgentIds) as $id) {
            unset($this->subAgents[$id]);
        }

        $this->projectedSubAgentIds = [];
    }

    /** Whether row $id mirrors a run of a forked turn ({@see projectRemoteSubAgent()}). */
    public function isProjected(string $id): bool
    {
        return isset($this->projectedSubAgentIds[$id]);
    }

    /**
     * How many mirror rows this manager is currently showing.
     */
    public function projectedSubAgentCount(): int
    {
        return count($this->projectedSubAgentIds);
    }

    /**
     * The tools $subAgent's own declaration grants, resolved against this
     * session's registry exactly the way {@see executeAll()} resolves a batch
     * member, for a caller that runs the sub-agent itself rather than
     * through the worker pool — {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}'s
     * engine path. Null means "no narrowing" (no registry, or the agent
     * declared nothing), never "grant nothing".
     *
     * AN EMPTIED GRANT IS `[]` HERE, not the null the request-building paths
     * send. TaskTool reads null as "inherit the engine's whole tool set", so a
     * grant its own denylist (or `mcpServers` allowlist) empties — `tools:
     * ['Bash']` with `disallowedTools: ['Bash']` — would otherwise advertise
     * every session tool to the run. `[]` hands it nothing, and Runtime still
     * puts an empty roster on the wire as null (`$app->tools ?: null`), so the
     * provider request is the one {@see resolveGrantedTools()} measures.
     *
     * @param ?list<Tool> $offered the tools to grant from, for a sub-agent that
     *        inherits its parent's; null is the registry
     *
     * @return ?list<Tool>
     * @throws \RuntimeException on a grant that does not resolve — the same
     *         refusal a batch gets, so the in-process path cannot be the lax one.
     */
    public function grantedToolsFor(SubAgent $subAgent, ?array $offered = null): ?array
    {
        return $this->toolRegistry === null
            ? null
            : $this->resolveGrantedTools($subAgent->agent, emptiedAsAbsent: false, offered: $offered);
    }

    /**
     * $subAgent's own prompt with its granted skills spliced in — the assembly
     * {@see executeAll()} hands the pool, fail-closed on a skill this
     * session's registry does not resolve.
     *
     * @throws \RuntimeException on an unresolvable granted skill.
     */
    public function systemPromptFor(SubAgent $subAgent): string
    {
        return $this->resolveBatchSystemPrompts([$subAgent], null)[$subAgent->id] ?? $subAgent->agent->prompt;
    }

    /**
     * Create a PermissionGate from a PermissionMode using the configured factory,
     * or return a default gate if no factory is configured. The D6 channel scope
     * is applied here — AFTER the factory — so the configured factory's own
     * signature stays mode-only: a null scope leaves the gate byte-identical
     * (withChannelScope no-ops on null), and every gate minted on this path
     * enforces the delegating session's channel policy.
     */
    private function createPermissionGate(PermissionMode $mode, ?ChannelToolScope $scope = null): PermissionGate
    {
        if ($this->permissionGateFactory !== null) {
            return ($this->permissionGateFactory)($mode)->withChannelScope($scope);
        }

        // Default factory: create a basic gate with no custom rules
        return (new PermissionGate($mode))->withChannelScope($scope);
    }

    /**
     * Get a subagent by ID.
     */
    public function subAgent(string $id): ?SubAgent
    {
        return $this->subAgents[$id] ?? null;
    }

    /**
     * Every run this manager knows of — spawned here or mirrored from a
     * forked turn — in creation order.
     *
     * @return list<SubAgent>
     */
    public function runs(): array
    {
        return array_values($this->subAgents);
    }

    /**
     * A value that changes when anything a row or tile shows of a run does.
     * A workflow in this process writes its runs' output and figures between
     * messages, so a frame can only learn by looking whether what it drew
     * still stands. Asked on every clock tick, so it costs the same however
     * much the runs have written ({@see SubAgent::displayStamp()}).
     */
    public function displayStamp(): string
    {
        $stamp = '';
        foreach ($this->subAgents as $id => $run) {
            $stamp .= $id . '|' . $run->displayStamp() . "\n";
        }

        return $stamp;
    }

    /**
     * Every sub-agent spawned from a given registered agent.
     *
     * The live agent view renders one row per registered {@see Agent}, but
     * telemetry only exists on the {@see SubAgent}s that agent spawned, so
     * the per-agent accessors below all roll up through this.
     *
     * @return array<SubAgent>
     */
    public function subAgentsOf(string $agentName): array
    {
        return array_values(array_filter(
            $this->subAgents,
            fn(SubAgent $subAgent) => $subAgent->agent->name === $agentName,
        ));
    }

    /** Whether {@see elapsedSeconds()} is still counting: a run of the agent is under way. */
    public function isCounting(string $agentName): bool
    {
        foreach ($this->subAgentsOf($agentName) as $run) {
            if ($run->isCounting()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Wall-clock seconds the named agent has been working, spanning from the
     * earliest sub-agent start to the latest activity.
     *
     * The span (rather than a sum of per-sub-agent elapsed times) is what the
     * status line wants: sub-agents run concurrently via
     * {@see AgentWorkerPool}, so summing them would report several minutes of
     * "elapsed" for an agent that has been busy for thirty seconds.
     * Returns 0 when the agent has no started sub-agents, retained or retired.
     *
     * @param float|null $now see {@see SubAgent::elapsedSeconds()}
     */
    public function elapsedSeconds(string $agentName, ?float $now = null): int
    {
        $started = array_filter(
            $this->subAgentsOf($agentName),
            fn(SubAgent $subAgent) => $subAgent->startedAt !== null,
        );

        // Evicted runs still bound the span: the earliest start usually
        // belongs to a row the retention cap has already dropped.
        $earliest = $this->retiredTelemetry[$agentName]['firstStart'] ?? null;
        $latest = $this->retiredTelemetry[$agentName]['lastEnd'] ?? null;
        foreach ($started as $subAgent) {
            /** @var \DateTimeImmutable $startedAt */
            $startedAt = $subAgent->startedAt;
            $begin = $startedAt->getTimestamp();
            // A still-running sub-agent pins the end of the span to now, so
            // the display ticks up instead of freezing at the last completion.
            $end = $subAgent->completedAt?->getTimestamp() ?? (int) ($now ?? time());

            $earliest = $earliest === null ? $begin : min($earliest, $begin);
            $latest = $latest === null ? $end : max($latest, $end);
        }

        if ($earliest === null) {
            return 0;
        }

        return max(0, (int) $latest - (int) $earliest);
    }

    /**
     * Tokens consumed across every sub-agent spawned from the named agent.
     *
     * Note: no renderer reads this yet. The status line still shows hardcoded
     * zeros until W3.S5b swaps AgentDashboardPane::agentEntry() onto these
     * accessors — the numbers here are real, the display is not yet wired.
     */
    public function tokensUsed(string $agentName): int
    {
        return ($this->retiredTelemetry[$agentName]['tokens'] ?? 0) + array_sum(array_map(
            fn(SubAgent $subAgent) => $subAgent->tokensUsed,
            $this->subAgentsOf($agentName),
        ));
    }

    /**
     * Dollar cost accrued across every sub-agent spawned from the named agent.
     */
    public function costUsd(string $agentName): float
    {
        return ($this->retiredTelemetry[$agentName]['cost'] ?? 0.0) + array_sum(array_map(
            fn(SubAgent $subAgent) => $subAgent->costUsd,
            $this->subAgentsOf($agentName),
        ));
    }

    /**
     * The named agent's output buffer AS IT IS BEING PRODUCED — the public
     * "current live output buffer" accessor {@see \SugarCraft\Code\Renderer}'s
     * own class docblock records as the missing piece, and the one thing that
     * separates a renderer able to show a sub-agent working from one that can
     * only show its final result.
     *
     * The value is a snapshot, not a stream: the Task path
     * ({@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}) writes the run's
     * newest streamed text to {@see SubAgent::$output} per chunk and {@see executeAll()}
     * settles the out-of-process pool's output back onto the same field, so a
     * caller polling this between frames observes real incremental text. Pull
     * rather than push deliberately — every consumer in this codebase (the
     * transcript strip, {@see
     * \SugarCraft\Code\Tui\Components\AgentDashboardPane}, the split-pane
     * compositor) renders from a frame tick it already owns, and a push
     * callback would only invert that control flow.
     *
     * Sub-agents are joined newest-last in creation order, which is the order
     * {@see subAgentsOf()} preserves, so a tail-oriented reader (the dashboard
     * peeks the last few lines) sees the most recent activity.
     */
    public function liveOutput(string $agentName): string
    {
        $chunks = [];
        foreach ($this->subAgentsOf($agentName) as $subAgent) {
            if ($subAgent->output !== '') {
                $chunks[] = $subAgent->output;
            }
        }

        return implode("\n", $chunks);
    }

    /**
     * Every agent that is producing text RIGHT NOW, keyed by agent name, with
     * the silent and the finished ones omitted.
     *
     * This is the multi-agent shape the tmux/iTerm2 split-pane compositor
     * ({@see \SugarCraft\Code\Tui\Renderer::renderView()}) needs: it lays
     * several agents' live output out side by side, so it wants "who is
     * producing text right now", not one name at a time. Omitting the silent
     * ones is what keeps it from rendering a row of empty tiles — the exact
     * reason that compositor was deferred rather than wired.
     *
     * ## Two things this method used to get wrong, both measured
     *
     * It iterated {@see $agents} — the REGISTERED map, written only by
     * {@see register()} — so it could not see a workflow-spawned agent at all.
     * {@see \SugarCraft\Code\Workflows\WorkflowEngine::executeParallelStage()}
     * never registers: it builds ad-hoc `Agent`s named `$task->name ??
     * $task->agentType` and hands the `SubAgent`s straight to
     * {@see executeAll()}, which files them under {@see $subAgents} and nowhere
     * else. Registering a real roster and inserting a `SubAgent` named
     * `style-fixer` exactly as `executeAll()` does gave
     * `liveOutput(\'style-fixer\')` a full buffer while this method returned
     * `[]`. Neither shipped workflow names a parallel task after a roster
     * agent (`examples/workflows/lint-then-fix.yaml:41,49`,
     * `workflows/deep-research.php`'s four `Tasks::agent('researcher')` tasks), so the registered map was the
     * one place the answer could never be.
     *
     * And it had no liveness filter, while every other consumer of this data
     * goes through {@see active()}, which does. Nothing clears
     * {@see SubAgent::$output} — {@see drain()} settles the pool's final text
     * onto it — so a finished agent stayed in this map for the rest of the
     * session and a pane keyed off it would never have come down.
     *
     * So: derived from {@see $subAgents}, filtered with the same
     * `!isComplete() && !isStopped()` predicate {@see isWorking()} applies, and
     * grouped by the sub-agent's own agent name. Registration is now
     * irrelevant here, which also means a removed registration cannot strand an
     * entry: {@see removeSubAgent()} takes the sub-agent out of the map this
     * reads.
     *
     * Buffers are joined newest-last within an agent, matching
     * {@see liveOutput()}; unlike that one, this method sees only the
     * non-terminal sub-agents, because a raw-buffer accessor and an
     * is-it-happening accessor want different things.
     *
     * @return array<string, string> agent name => live output
     */
    public function liveOutputs(): array
    {
        $outputs = [];
        foreach ($this->subAgents as $subAgent) {
            if ($subAgent->isComplete() || $subAgent->isStopped() || $subAgent->output === '') {
                continue;
            }

            $name = $subAgent->agent->name;
            $outputs[$name] = isset($outputs[$name])
                ? $outputs[$name] . "\n" . $subAgent->output
                : $subAgent->output;
        }

        return $outputs;
    }

    /**
     * Every run producing text RIGHT NOW, in creation order — the per-run
     * shape of {@see liveOutputs()}, and the same predicate: not terminal,
     * output non-empty, registered or not.
     *
     * {@see liveOutputs()} keys by agent NAME, so a batch of Task calls to one
     * roster agent folded into a single split-pane tile holding every run's
     * text; the compositor lists these instead, one tile per run.
     *
     * @return list<SubAgent>
     */
    public function liveRuns(): array
    {
        return array_values(array_filter(
            $this->subAgents,
            fn(SubAgent $subAgent) => !$subAgent->isComplete() && !$subAgent->isStopped() && $subAgent->output !== '',
        ));
    }

    /**
     * The preset's tool bundle for the MAIN chat's backend: the
     * same resolution {@see createSubAgent()} runs for a delegated child,
     * including the per-preset MCP dispatcher scoping and the bridge filter —
     * one answer, one code path, so a preset cannot mean two different tool
     * sets depending on which side of the delegation boundary it lands on.
     *
     * NULL-LAW, identical to the sub-agent path: null means the agent said
     * nothing about tools and nothing about `mcpServers`, and the session's
     * own roster then stands UNTOUCHED. A non-null list is always an
     * intersection — this can never re-add a tool the session's own
     * `disabledTools` removed; widening is not on offer from either side
     * (narrow-only doctrine, the same one
     * {@see \SugarCraft\Code\Agents\PrimaryAgent::apply()} documents).
     *
     * AN EMPTIED GRANT IS `[]` HERE, as on {@see grantedToolsFor()}: a grant
     * the preset's own denylist (or `mcpServers` allowlist) empties — `tools:
     * ['Bash']` with `disallowedTools: ['Bash']` — is a narrowing to nothing,
     * not silence. {@see \SugarCraft\Code\Agents\PrimaryAgent::apply()}
     * reads null as "leave the launch roster standing", so a null here kept the
     * very tool the preset denies on the main chat. Runtime still sends an
     * empty roster on the wire as null (`$app->tools ?: null`).
     *
     * $sessionTools are the tools the main chat holds now, and the grant is
     * taken from them when given: the registry carries neither the tools a
     * launch wires afterwards (`Task`) nor their bound instances (`Workflow`
     * with its supervisor), so resolving against it alone took those away
     * from a preset that names them. A preset that only denies keeps the
     * session's tools minus what it denies.
     *
     * @param ?list<Tool> $sessionTools
     *
     * @return ?list<Tool>
     *
     * @throws \RuntimeException the same unresolved-grant refusal the
     *         delegated path raises — a typo'd `tools:` entry is refused
     *         whether the preset aims at a child or at the main chat.
     */
    public function toolsForPrimary(Agent $agent, ?array $sessionTools = null): ?array
    {
        $granted = $this->resolveGrantedTools($agent, emptiedAsAbsent: false, offered: $sessionTools);
        if ($granted !== null || $sessionTools === null) {
            return $granted;
        }
        $kept = $this->withoutDeniedTools($agent, $sessionTools);

        return \count($kept) === \count($sessionTools) ? null : $kept;
    }

    /**
     * Why $agent cannot be this session's primary agent, or null when it can:
     * its lists hold a malformed entry or name a tool that does not exist.
     */
    public function primaryGrantRefusal(Agent $agent): ?string
    {
        try {
            $this->toolsForPrimary($agent, $this->toolRegistry);
        } catch (\RuntimeException $refusal) {
            return AgentGrantRefused::reason($refusal);
        }

        return null;
    }

    /**
     * $tools minus the ones $agent's denylist names outright — the roster half
     * of a denylist for an agent that declares no `tools`, whose grant
     * resolves to "no narrowing". Argument-scoped denials stay with
     * {@see grantRefusalFor()}.
     *
     * @param list<Tool> $tools
     *
     * @return list<Tool>
     *
     * @throws \RuntimeException on a malformed or non-string entry
     */
    public function withoutDeniedTools(Agent $agent, array $tools): array
    {
        $this->namePatterns($agent, $agent->disallowedTools, 'disallowedTools');
        $denied = self::outrightDenials($agent);

        return $denied === [] ? $tools : \SugarCraft\Code\Tools\BuiltIn\Bash::fitToRoster(array_values(array_filter(
            $tools,
            static fn (Tool $tool): bool => array_filter(
                $denied,
                static fn (string $pattern): bool => PermissionRule::matchesToolName($pattern, $tool->name()),
            ) === [],
        )));
    }

    /** Whether $agent's `tools` list grants `Task`, so that it may delegate in turn. */
    public function grantsDelegation(Agent $agent): bool
    {
        $names = static fn (array $patterns): bool => array_filter(
            $patterns,
            static fn (string $pattern): bool => PermissionRule::matchesToolName($pattern, \SugarCraft\Code\Tools\BuiltIn\TaskTool::NAME),
        ) !== [];

        return $names($this->namePatterns($agent, $agent->tools, 'tools')) && !$names(self::outrightDenials($agent));
    }

    /**
     * The name patterns of $agent's denials that carry no argument half.
     *
     * @return list<string>
     */
    private static function outrightDenials(Agent $agent): array
    {
        $denied = [];
        foreach ($agent->disallowedTools as $denial) {
            $rule = new PermissionRule((string) $denial, PermissionAction::Deny);
            if ($rule->argumentPattern() === null) {
                $denied[] = $rule->toolNamePattern();
            }
        }

        return $denied;
    }

    /**
     * The tool objects an agent's DECLARATION names, or null when this manager
     * has no registry to resolve them against.
     *
     * WHY THIS EXISTS. `AgentDefinition::$defaultTools` reaches
     * {@see Agent::$tools} faithfully — {@see Agent::fromDefinition()} passes it
     * straight through — but a declaration is not a roster: every run path
     * ({@see grantedToolsFor()} for the Task path, {@see resolveBatchGrants()}
     * for {@see executeAll()}, {@see toolsForPrimary()} for the main chat)
     * needs the tool objects it names. Without this resolution a preset
     * declaring `['Read', 'Grep', 'Bash(git *)']` would reach the model with no
     * tools whatsoever while its system prompt described the ones it had —
     * EVERY provider gates its tool block on `$request->tools !== null`.
     *
     * WHY IT IS NOT `tools: $agent->tools`. The two sides speak different types.
     * A declaration is a STRING in {@see PermissionRule}'s pattern dialect; a
     * provider wants {@see Tool} OBJECTS and calls `->name()` on each
     * ({@see \SugarCraft\Code\Providers\ClaudeCodeProvider::complete()}) or
     * hands them to its own `formatTools()`. Passing the strings through would
     * fatal on `->name()` or serialise garbage.
     *
     * THE DIALECT IS PermissionRule's, NOT A SECOND ONE, for the reason that
     * class's doc-block gives at length: two glob dialects for tool names are
     * two things `mcp__git__*` can mean. The NAME half selects the tool;
     * {@see PermissionRule::matchesToolName()} is the same static
     * {@see \SugarCraft\Code\Cli\Bootstrap::filterToolSet()} already filters
     * the model-facing set with — one hop down, in the `toolSetUnder()`
     * predicate it delegates to; `filterToolSet()` itself holds no matcher. The ARGUMENT half of `Bash(git *)` cannot be
     * expressed on the wire at all — a tool schema has no place to say "only
     * git commands" — so it is NOT dropped here: it is enforced per call by
     * {@see grantRefusalFor()}, which is where the arguments exist.
     *
     * FAILS LOUD, NEVER OPEN. A declaration that resolves to nothing throws
     * rather than being skipped. Skipping is the tempting shape and it is this
     * bug wearing a different hat: a typo'd `Reed` would silently produce a
     * sub-agent with a smaller roster than its prompt claims, which is exactly
     * the failure this method was written to end. Same for a malformed pattern
     * and for a registry entry that is not a {@see Tool} — an instrument that
     * quietly ignores what it cannot parse has a hole shaped like the next
     * defect.
     *
     * A NARROWED GRANT SURVIVES; A NEVER-EXISTING TOOL REFUSES. This used to
     * refuse EVERY declaration that matched no registry entry — sound only
     * while `$toolRegistry` was the unfiltered ceiling, which the obvious
     * thing to pass is NOT: {@see \SugarCraft\Code\Cli\Bootstrap::tools()}
     * returns `filterToolSet($tools)`, already narrowed by the operator's own
     * `allowedTools`/`disabledTools`, and that method's doc-block names
     * `disabledTools: ["*"]` as the SUPPORTED way to ask for a toolless agent.
     * MEASURED on PHP 8.3.6 at review time by reflection against
     * `Bootstrap::tools()`'s eleven-tool ceiling: with `Bash` removed the
     * all-or-nothing refusal threw for FIVE of the six built-in presets (only
     * `architect` survives, being genuinely read-only); with the registry empty,
     * all six. A documented configuration turned into a crash, indistinguishable
     * in both message and severity from the typo this method exists to catch —
     * which is why wiring the grant was never the one-liner the backlog first
     * called it, and why the constructor now takes the ceiling as
     * `$toolUniverse` alongside the filtered `$toolRegistry`.
     *
     * WHAT IT DOES NOW, once `$toolUniverse` is supplied: an unresolved
     * declaration gets a second look against the unfiltered ceiling. A match
     * there means the shortfall is the SESSION's own narrowing — the grant
     * SURVIVES, narrowed: the declaration drops out of the unresolved set
     * (minusSessionNarrowing, not the registry's $matched marks) and contributes
     * no tool, because the operator removed that tool from every model in the
     * session and re-widening a sub-agent past `disabledTools` is the exact
     * fail-open this bundle exists to close. No match anywhere means the name
     * never existed: refused, loudly, because a typo'd `Reed` must not silently
     * shrink a roster. With `$toolUniverse` null the old refusal stands —
     * pinned by AgentManagerTest, both polarities, via
     * ::testAPolicyNarrowedRegistryIsIndistinguishableFromATypo (which now
     * passes on the narrowing half and still throws on the typo half).
     *
     * WHY NOT JUST INTERSECT WITHOUT THE CEILING: intersection against the
     * filtered set alone cannot tell the two cases apart — that
     * indistinguishability was the finding, and silently dropping typos is the
     * hole this method was born to close. Why not pass the UNFILTERED set as
     * the registry: sub-agent rosters would then ignore `disabledTools`, a
     * widening. Why not keep the crash: it punishes a configuration this
     * project documents as intentional. Passing both sets was
     * decided at round 61; the two rejected options are recorded there so the
     * argument does not have to be re-litigated from memory.
     *
     * ORDER IS THE REGISTRY'S, not the declaration list's: `Bootstrap::tools()`
     * documents its array as a wire order the model has learned, and a subset
     * that reshuffles it would hand two agents the same tools in two orders.
     * Iterating the registry outside also dedupes by construction, so
     * `['Bash', 'Bash(git *)']` yields one `Bash`, not two — and both
     * declarations are still marked resolved, which is a separate fact the
     * loop had to be corrected to get right.
     *
     * A preset's `mcpServers` allowlist removes bridges in addition to the
     * declarations: the allowlist narrows MCP entries by the preset's own server list
     * at this point, on the same resolved-then-removed footing as the denylist
     * — see the `instanceof McpToolBridge` block in the body.
     *
     * @param bool $emptiedAsAbsent true (every request-building caller) sends a
     *        grant its own denylist or server allowlist emptied as null, per the
     *        measurement at the return; false returns `[]` for a caller that
     *        reads null as "inherit everything" ({@see grantedToolsFor()},
     *        {@see toolsForPrimary()}).
     * @param ?list<Tool> $offered the tools to grant from; null is the registry
     * @return ?list<Tool>
     * @throws \RuntimeException When a declaration is malformed, resolves to no
     *         tool in the registry, or the registry holds a non-{@see Tool}.
     * @throws \RuntimeException When a non-empty `mcpServers` allowlist meets a
     *         bridge and holds a non-string entry ({@see McpRouter::serverAllowed()}).
     */
    private function resolveGrantedTools(Agent $agent, bool $emptiedAsAbsent = true, ?array $offered = null): ?array
    {
        if ($this->toolRegistry === null) {
            return null;
        }
        $offered ??= $this->toolRegistry;

        $patterns = $this->namePatterns($agent, $agent->tools, 'tools');
        if ($patterns === [] && $agent->mcpServers !== []) {
            // ISS-030: silence about `tools` is still silence, but a declared
            // `mcpServers` allowlist is NOT silence about MCP, and it used to
            // be read that way. The bridge filter lives in the loop below,
            // which a silent-tools preset never reached, so `mcpServers:
            // [docs]` with no `tools:` handed the delegated run EVERY bridge
            // in the registry — a documented narrowing that enforced nothing.
            // With no declarations there is nothing to match, nothing to deny,
            // and nothing to throw, so the answer is the full registry MINUS
            // the bridges its server allowlist refuses, on the same
            // resolved-then-removed footing the declared path enforces. An
            // EMPTY registry falls through to the null below: there is nothing
            // here to narrow, and a silent-tools run is still not an empty one.
            $allowed = [];
            foreach ($offered as $index => $tool) {
                if (!$tool instanceof Tool) {
                    throw new \RuntimeException(sprintf(
                        'Tool registry entry %s is a %s, not a %s, so a sub-agent grant cannot be resolved against it.',
                        var_export($index, true),
                        get_debug_type($tool),
                        Tool::class,
                    ));
                }

                if ($tool instanceof McpToolBridge
                    && !McpRouter::serverAllowed($tool->descriptor()->serverName, $agent->mcpServers)) {
                    continue;
                }

                $allowed[] = $this->scopeDispatchersFor($agent, $tool);
            }

            if ($offered !== []) {
                return $allowed;
            }
        }
        if ($patterns === []) {
            // NO DECLARATION IS NOT AN EMPTY GRANT, and the difference is
            // visible to the model. `Agent::fromArray()` defaults `tools` to
            // `[]` and several in-tree Agents are built with it literally, so
            // `[]` is "this agent says nothing about tools" far more often than
            // it is "this agent forbids all of them". Sending `tools: []` is
            // NOT the same request as sending none — see the measurement at
            // this method's return — so this returns null, the same `?:`
            // reading {@see \SugarCraft\Code\Runtime} already applies to
            // `App::$tools`.
            return null;
        }

        // DENY WINS, AND IT IS A CONJUNCTION RATHER THAN A SECOND PASS, for
        // the reason {@see \SugarCraft\Code\Cli\Bootstrap::filterToolSet()}
        // gives about the identical shape: both halves only ever REMOVE, so
        // there is no "first" and no "then" for a later stage to re-admit
        // anything in. `Agent::$disallowedTools` reaches this class from
        // {@see Agent::fromPreset()} (and from opencode's `permission:` block
        // through {@see ForeignAgentPresetRegistry}) and, until this method
        // existed, was consumed by NOTHING in `src/` — so a resolver that read
        // only `$tools` would have handed a preset the very tool its own
        // denylist refuses. That is a widening committed inside the fix for a
        // lie, which is the shape this whole item is about.
        // VALIDATED IN FULL, APPLIED IN PART, and the part is the whole point.
        //
        // An ARGUMENT-SCOPED denial cannot remove a tool from the roster. A
        // roster entry is a DECLARATION, and this project already decided what
        // an argument-scoped rule may do to one: {@see PermissionGate::refuses()}
        // states, and {@see PermissionRule::matches()}'s `$argumentsKnown`
        // branch enforces, that such a rule never settles a declaration in
        // either direction — it is "left to the call site that has them". Doing
        // otherwise here is not merely inconsistent, it is a functional bug I
        // shipped and then caught: `disallowedTools: ['Bash(git push*)']`
        // stripped the WHOLE `Bash` tool, so a `reviewer` granted `Bash(git *)`
        // could no longer run `git status` — the denial defeated the grant it
        // was meant to narrow. The per-call half in
        // {@see grantRefusalFor()} applies the full list, arguments and
        // all, which is where `Bash(git push*)` actually bites.
        $this->namePatterns($agent, $agent->disallowedTools, 'disallowedTools');

        $denied = self::outrightDenials($agent);

        $matched = array_fill_keys(array_keys($patterns), false);
        $granted = [];

        foreach ($offered as $index => $tool) {
            if (!$tool instanceof Tool) {
                throw new \RuntimeException(sprintf(
                    'Tool registry entry %s is a %s, not a %s, so a sub-agent grant cannot be resolved against it.',
                    var_export($index, true),
                    get_debug_type($tool),
                    Tool::class,
                ));
            }

            // EVERY matching pattern is marked, not just the first, and this
            // is not tidiness. `['Bash', 'Bash(git *)']` is a legitimate pair —
            // the first grants the tool, the second narrows a call — and
            // breaking out on the first hit left the second marked unresolved,
            // so a correct grant was refused with a message saying it matched
            // no tool. Found by the ordering test, not by reading this loop.
            $hit = false;
            foreach ($patterns as $i => $namePattern) {
                if (PermissionRule::matchesToolName($namePattern, $tool->name())) {
                    $matched[$i] = true;
                    $hit = true;
                }
            }

            if (!$hit && !\in_array($tool->name(), self::COORDINATION_TOOLS, true)
                && !self::ridesWithBash($tool->name(), $agent->tools, $agent->disallowedTools)) {
                continue;
            }

            // MARKED RESOLVED BEFORE THE DENY IS APPLIED, deliberately. A
            // declaration whose every match is denied DID resolve — policy
            // then removed it — and reporting it as "matches no tool this
            // session offers" would send the reader hunting for a typo in a
            // preset that is merely self-contradictory.
            foreach ($denied as $denyPattern) {
                if (PermissionRule::matchesToolName($denyPattern, $tool->name())) {
                    continue 2;
                }
            }

            // PER-PRESET MCP NARROWING, on the same resolved-then-
            // removed footing as the deny above. `AgentPreset::$mcpServers`
            // arrived with the preset ({@see Agent::fromPreset()}) and was
            // read by NOTHING in the sub-agent path until this line — the
            // field the design record called carried-but-enforced-nowhere. A
            // preset naming servers restricts its agent's roster to those
            // servers' bridges; naming NONE is absence, not denial, so the
            // empty list allows all — the exact law
            // {@see \SugarCraft\McpClient\McpRouter::serverAllowed()} states,
            // which is the single implementation consulted here (the router
            // filters a server map, this narrows one roster entry — same
            // membership, one spelling). Every built-in preset ships the
            // empty list, so declaring-nothing changes nothing.
            //
            // WHY `instanceof` AND NOT THE WIRE NAME: the membership test
            // reads `$descriptor->serverName`, the RAW `.mcp.json` key — the
            // same pair of raw spellings McpRouter compares. Parsing
            // `mcp__<sanitised>__` and matching a raw entry against a
            // sanitised segment is the sanitised-vs-raw bug class this repo already
            // filed, and a prefix string test would also accuse the
            // anonymous data-Tools ProcessExecutor rehydrates child-side,
            // which carry no server identity at all.
            //
            // LIST-TIME IS ENFORCEMENT HERE, honestly stated: a narrowed-
            // away bridge never reaches the provider request, and no
            // sub-agent path can execute past its roster — the Task path
            // runs on exactly the roster {@see grantedToolsFor()} returns,
            // and the fork worker advertises rehydrated doubles whose
            // `execute()` throws ("tool execution is a parent-side act")
            // and speaks no tool-call frame. {@see grantRefusalFor()},
            // which {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook}
            // asks on every call a Task run makes, stays the
            // declaration-level second layer.
            if ($tool instanceof McpToolBridge
                && !McpRouter::serverAllowed($tool->descriptor()->serverName, $agent->mcpServers)) {
                continue;
            }

            $granted[] = $this->scopeDispatchersFor($agent, $tool);
        }

        $unresolved = [];
        foreach ($matched as $i => $hit) {
            if (!$hit) {
                $unresolved[] = $agent->tools[$i];
            }
        }

        // With the ceiling in hand, a declaration the SESSION
        // narrowed away is a resolved grant whose tool is absent, and only a
        // name the ceiling never had is refused. Without it the all-or-nothing
        // throw below is the honest answer — the caller supplied a set it
        // cannot tell policy from typos against. Doc-block above.
        if ($unresolved !== [] && $this->toolUniverse !== null) {
            $unresolved = $this->minusSessionNarrowing($unresolved, $agent->name);
        }

        if ($unresolved !== []) {
            throw new AgentGrantRefused($agent->name, array_values($unresolved), sprintf(
                'Agent "%s" grants %s, which match no tool this session offers (%s). '
                . 'A grant that resolves to nothing is refused rather than dropped: dropping it '
                . 'would hand the sub-agent a smaller roster than its system prompt describes.',
                $agent->name,
                implode(', ', array_map(static fn(string $d): string => '"' . $d . '"', $unresolved)),
                $offered === []
                    ? 'the registry is empty'
                    : implode(', ', array_map(static fn(Tool $t): string => $t->name(), $offered)),
            ) . ($this->toolUniverse === null
                ? ''
                : ' None of them matches the unfiltered ceiling this session was narrowed from '
                  . 'either, so these names never existed rather than being disabled by policy.'));
        }

        // EMPTY AFTER THE DENY IS `null`, NOT `[]`, on the same argument the
        // no-declaration branch above makes: an agent whose whole grant its own
        // denylist removes wants NO tools, not an empty tool block.
        //
        // MEASURED at this commit rather than assumed, because a first draft of
        // this comment said the two spellings were indistinguishable to this
        // project's providers and that is FALSE for four of the six.
        // `OpenAIProvider` and `SglangProvider` each gate on
        // `$request->tools !== null` alone, and `CustomProvider` on that
        // conjoined with its own `supportsFunctionCalling` flag — so on all
        // three `[]` puts a present-but-empty `tools` key in the payload where
        // `null` omits the key. (This paragraph once said all THREE gated on
        // the null check "ALONE"; the conclusion holds, the word did not.) And
        // `ClaudeCodeProvider` turns `[]` into `allowedTools: ''`, an empty
        // allow-list rather than an absent one. Only `VertexProvider` gates on
        // `!== null && !== []` and cannot tell them apart. `BedrockProvider`
        // and `EchoProvider` never read the field at all. Re-derive rather
        // than trust this paragraph — it is a fact about six files this class
        // does not own, and it rots the day one of them changes:
        //
        //     /usr/bin/grep -n 'request->tools' src/Providers/*Provider.php
        //
        // The DECISION does not rest on the paragraph. It is pinned by
        // AgentManagerTest::testAFullyDeniedGrantIsNotReportedAsUnresolvable,
        // which reds if this returns `[]`. {@see grantedToolsFor()} and
        // {@see toolsForPrimary()} opt out: their callers read null as "no
        // narrowing", so they get the `[]`.
        // A Bash on the roster advertises background shells only when the
        // companions that read and end them are there too.
        $granted = \SugarCraft\Code\Tools\BuiltIn\Bash::fitToRoster($granted);

        return $granted === [] && $emptiedAsAbsent ? null : $granted;
    }

    /**
     * A preset that names `mcpServers` narrows the deferred
     * dispatchers exactly like it already narrows the bridges. The registry
     * holds the launch-wide `mcp_call`/`mcp_list` over the unrestricted
     * client, so handing a scoped agent the shared instance let it call
     * through to servers the preset never named — `setAgentPreset()` existed
     * with no production caller until {@see McpClient::forAgentPreset()}.
     * The swap keeps name, schema and description byte-identical and narrows
     * only the two things a scope can change: the frozen dispatched roster
     * `mcp_list` prints, and the client the call dials through (a
     * preset-bound clone, never a mutation of the shared launch client).
     * Enforcement lands on the granted INSTANCES — both consumers (the
     * in-process TaskTool roster and the parent-side worker-pool grants)
     * execute through exactly what this method returns, and the fork worker
     * runs nothing itself. A non-dispatcher tool, or an agent that
     * named no servers, passes through untouched.
     */
    private function scopeDispatchersFor(Agent $agent, Tool $tool): Tool
    {
        if ($agent->mcpServers === []) {
            return $tool;
        }

        return match (true) {
            $tool instanceof McpCallTool => $tool->scopedTo($agent->mcpServers),
            $tool instanceof McpListTool => $tool->scopedTo($agent->mcpServers),
            default => $tool,
        };
    }

    /**
     * Drop every unresolved declaration the UNFILTERED ceiling explains: a
     * name matching a tool there was removed from this session's registry by
     * `allowedTools`/`disabledTools` — a narrowing the operator asked for, not
     * a misspelling the preset author should hear about as a crash. What comes
     * back is what still has no explanation anywhere, and the caller refuses
     * exactly that set. The narrowing side of that split is not silent: the
     * same boundary an operator learns about a disabled tool at —
     * {@see narrowedGrantWarnings()} — reports it on request.
     *
     * A name this build ships but this run is not handed — `Task` on a
     * registry no launch puts it in, a tool wired only once it is configured,
     * `mcp__*` in a session without servers — is explained the same way: it exists, so it is not a typo, and the
     * agent runs without it. Those are not in the ceiling, so nothing else
     * reports them: one log line per agent.
     *
     * @param array<array-key, string> $unresolvedDeclarations validated
     *        declaration strings, keyed as {@see namePatterns()} keyed them
     * @return array<array-key, string> the declarations the ceiling cannot explain
     */
    private function minusSessionNarrowing(array $unresolvedDeclarations, string $agentName): array
    {
        // Beside the ceiling, the tools a launch builds only when they are
        // configured: a preset naming `WebSearch` on a launch with no search
        // backend names a real tool that is absent here, not a typo.
        $ceilingNames = [...$this->universeToolNames(), ...ToolCatalog::CONDITIONAL_BUILDS];
        $shippedNames = ToolCatalog::names();
        $withheld = [];

        foreach ($unresolvedDeclarations as $i => $declaration) {
            // Validated already: every entry here came out of namePatterns()
            // un-thrown, so the pattern parses and its name half is real.
            $namePattern = (new PermissionRule($declaration, PermissionAction::Allow))->toolNamePattern();

            foreach ($ceilingNames as $name) {
                if (PermissionRule::matchesToolName($namePattern, $name)) {
                    unset($unresolvedDeclarations[$i]);
                    continue 2;
                }
            }
            foreach ($shippedNames as $name) {
                if (PermissionRule::matchesToolName($namePattern, $name) || $namePattern === 'mcp__*') {
                    unset($unresolvedDeclarations[$i]);
                    $withheld[] = $declaration;
                    break;
                }
            }
        }

        if ($withheld !== [] && !isset($this->withheldGrants[$agentName])) {
            $this->withheldGrants[$agentName] = true;
            Log::sub(Log::AGENT_MANAGER, sprintf('agent "%s" runs without %s: this session does not offer that to it', $agentName, implode(', ', $withheld)));
        }

        return $unresolvedDeclarations;
    }

    /**
     * The names of the tools in {@see $toolUniverse}, validated the way the
     * registry loop validates its entries: a ceiling holding a non-{@see Tool}
     * would let a real tool go unexplained and turn every "never existed"
     * refusal into a false negative — the fail-open direction — so it throws
     * rather than being skipped. Only reached when a universe was supplied.
     *
     * @return list<string>
     */
    private function universeToolNames(): array
    {
        $names = [];

        foreach ((array) $this->toolUniverse as $index => $tool) {
            if (!$tool instanceof Tool) {
                throw new \RuntimeException(sprintf(
                    'Tool universe entry %s is a %s, not a %s, so a session narrowing cannot be '
                    . 'distinguished from a typo.',
                    var_export($index, true),
                    get_debug_type($tool),
                    Tool::class,
                ));
            }

            $names[] = $tool->name();
        }

        return $names;
    }

    /**
     * Why $subAgent's own declaration refuses $toolCall, or null when it
     * admits it — a verdict, not a thrown stop.
     *
     * THE ARGUMENT HALF OF A GRANT IS ENFORCED PER CALL, NEVER ON THE ROSTER.
     * The roster {@see resolveGrantedTools()} builds can only carry tool NAMES —
     * `Bash(git *)` puts the whole `Bash` tool on the wire, because a tool
     * schema has no field that says "git commands only". Handing a reviewer
     * preset the unconstrained `Bash` it never asked for would be a widening,
     * so the constraint is applied to the CALL, where the arguments finally
     * exist.
     *
     * PUBLIC BECAUSE THE TASK PATH NEEDS IT AS A VERDICT, NOT AN ABORT
     * (step 4.2). {@see \SugarCraft\Code\Tools\BuiltIn\TaskTool} narrows the
     * sub-agent's roster by tool NAME only, so the argument half of a grant —
     * `Bash(git *)` — and every argument-scoped denial —
     * `disallowedTools: ['Bash(git push*)']` — are left to this check.
     * {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook} asks it on
     * every PreToolUse of the delegated run and DENIES the call with the
     * returned reason, so the model is told why and the run continues — a
     * refused call is a tool result, not the end of the sub-agent.
     *
     * {@see PermissionRule} with {@see PermissionAction::Allow} is the matcher,
     * not a second one, and its `Allow` arm is the reason this is worth doing:
     * a shell subject is split on `[;&|\r\n]+` and every segment must match, so
     * `Bash(git *)` admits `git status` and refuses `git log && rm -rf /` —
     * where a bare `fnmatch('git *', ...)` over the whole command would admit
     * both.
     *
     * NOT THE PERMISSION GATE'S JOB, AND NOT A REPLACEMENT FOR IT. The gate
     * answers "does this SESSION's policy allow this call"; this answers "did
     * this AGENT ask for this capability". A sub-agent is subject to both, this
     * one first, and this one applies even when no gate is attached — a
     * declaration is the agent's own statement about itself and does not become
     * unenforceable because the caller owns no UI.
     *
     * AN AGENT WITH NO DECLARATION IS NOT POLICED BY THE GRANT. `Agent::$tools
     * === []` means the agent says nothing about tools
     * ({@see resolveGrantedTools()} has the argument), and reading silence as
     * "forbid everything" would refuse every call for every Agent built without
     * the field — which is most of them. `Agent::$disallowedTools` is the
     * opposite kind of statement and IS enforced on its own: a preset that
     * names a tool it refuses has said something, whether or not it also
     * enumerated what it wants.
     *
     * $root overrides the manager's own {@see $projectRoot} for the path
     * halves: the hook hands in the root the delegated run's tools actually
     * resolve against, which is the one a path grant has to be judged at.
     *
     * $held is the agent whose lists bind when $subAgent has none of its own
     * and is held to its parent's ({@see Agent::heldTo()}).
     *
     * @throws \RuntimeException when either list holds a malformed or
     *         non-string entry — never read as "no rule matched", because a
     *         malformed rule fails INERT ({@see namePatterns()}) — or when the
     *         `mcpServers` allowlist holds a non-string entry and the call is
     *         a bridge ({@see McpRouter::serverAllowed()})
     */
    public function grantRefusalFor(ToolCall $toolCall, SubAgent $subAgent, ?string $root = null, ?Agent $held = null): ?string
    {
        $agent = $held ?? $subAgent->agent;
        $declarations = $agent->tools;
        $denied = $agent->disallowedTools;
        $root ??= $this->projectRoot;

        // C6 (wf-impl): a run DECLARED toolless (a workflow task's
        // `tools: []`) is offered no tools at all; this is the per-call
        // backstop for a name that reaches it anyway. Its schema answer
        // channel is the one exception — it reports, it does not act.
        if ($subAgent->toolless && $toolCall->name !== StructuredOutputTool::NAME) {
            return sprintf('is refused: agent "%s" declares tools: [] (no tools)', $agent->name);
        }

        if ($declarations === [] && $denied === [] && $agent->mcpServers === []) {
            return null;
        }

        // Parsed for its side effect as well as its result: a malformed or
        // non-string entry in EITHER list throws out of here rather than being
        // treated as a rule that happens not to match.
        $this->namePatterns($agent, $declarations, 'tools');
        $this->namePatterns($agent, $denied, 'disallowedTools');

        // DENY IS CHECKED FIRST AND WITH `PermissionAction::Deny`, both on
        // purpose. First, because deny wins over the grant — the roster half of
        // this decision is the same conjunction. And with the Deny ACTION
        // because {@see PermissionRule::matchesShellSubject()} reads a shell
        // subject as a UNION for the restrictive actions and an INTERSECTION
        // for `Allow`: a denial must fire when ANY segment of a chain matches,
        // where a grant must require EVERY segment to.
        //
        // Both lists are matched WITH the root, for the session gate's reason
        // ({@see \SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook} hands
        // its gate the root too): `disallowedTools: ['Read(/proj/.env)']`
        // must stop `.env` and a symlink to it, and `tools: ['Write(src/*)']`
        // must not grant `src/link` when the link leaves `src/`. The same
        // union/intersection split covers paths: a denial fires on ANY
        // spelling, a grant needs the written AND the resolved one.
        foreach ($denied as $denial) {
            if ((new PermissionRule((string) $denial, PermissionAction::Deny))->matches($toolCall, true, $root)) {
                return sprintf(
                    'is refused by the denylist agent "%s" declares [%s]',
                    $agent->name,
                    implode(', ', array_map(static fn($d): string => (string) $d, $denied)),
                );
            }
        }

        if ($agent->mcpServers !== []) {
            // ISS-030, the per-call half: `resolveGrantedTools()` keeps a
            // refused bridge off the roster, and the roster is the wall on
            // every path that resolves one — but this method is the verdict
            // the SubAgentGrantHook asks on a name the harness may hand a run
            // from OUTSIDE its resolved roster (roadmap 4.5 member tools, and
            // any future rehydration that carries a bridge by name), so the
            // allowlist is consulted here too, on the same raw-serverName
            // footing: the bridge is found in the registry BY ITS WIRE NAME,
            // never parsed back out of it — the sanitised-vs-raw bug class.
            // A non-string allowlist entry throws through
            // {@see McpRouter::serverAllowed()} — fail-closed like the two
            // lists above, never read as "no rule matched".
            foreach ($this->toolRegistry ?? [] as $tool) {
                if (!$tool instanceof McpToolBridge || $tool->name() !== $toolCall->name) {
                    continue;
                }

                if (!McpRouter::serverAllowed($tool->descriptor()->serverName, $agent->mcpServers)) {
                    return sprintf(
                        'is refused by the MCP server allowlist agent "%s" declares [%s]',
                        $agent->name,
                        implode(', ', array_map(static fn($s): string => (string) $s, $agent->mcpServers)),
                    );
                }

                break;
            }
        }

        if ($declarations === []) {
            // A denylist WITHOUT a grant narrows nothing else: silence about
            // `tools` is still silence. See this method's doc-block.
            return null;
        }

        // A tool no launch carries (roadmap 4.5: the shared board of a
        // parallel Task batch) is handed to the run by the harness, not
        // chosen by the preset, so the `tools` grant — a list of what the
        // session offers — cannot name it and does not narrow it. The
        // denylist above still can: `disallowedTools: [BoardPost]` keeps a
        // preset off the board.
        if (\SugarCraft\Code\Tools\Catalog\ToolCatalog::isMemberOnly($toolCall->name)) {
            return null;
        }

        // A coordination tool rides along with every grant — see
        // COORDINATION_TOOLS; the denylist above still removes it.
        if (\in_array($toolCall->name, self::COORDINATION_TOOLS, true)) {
            return null;
        }

        // The shell companions ride with a Bash grant, and `Memory` with a
        // declared `memory:` store — both are put on the run's roster by
        // that grant ({@see ridesWithBash()}, TaskTool's memory auto-grant),
        // and a tool on the roster that this hook then refuses is the one
        // outcome neither side intends. The denylist above still removes them.
        if (self::ridesWithBash($toolCall->name, $declarations, $denied)
            || ($toolCall->name === \SugarCraft\Code\Tools\BuiltIn\MemoryTool::NAME && $agent->memory !== null)) {
            return null;
        }

        foreach ($declarations as $declaration) {
            $rule = new PermissionRule((string) $declaration, PermissionAction::Allow);
            if ($rule->matches($toolCall, true, $root) && !GitPatternLimit::exceeds($rule, $toolCall)) {
                return null;
            }
        }

        // One rule at a time, a line joining two granted commands matches
        // none of them; the scoped grant judges it part by part, and lets an
        // agent that may read files run the commands that only read.
        $command = $toolCall->name === 'Bash' ? ($toolCall->arguments['command'] ?? null) : null;
        $scoped = is_string($command) ? ScopedBashGrant::from($declarations, $denied, $agent->bashPatternsOnly) : null;
        if ($scoped !== null && $scoped->covers($command, $root)) {
            return null;
        }

        return sprintf(
            'is outside the tool grant agent "%s" declares [%s]%s',
            $agent->name,
            // An imported preset can name every tool; the model needs the shape.
            implode(', ', array_map(static fn($d): string => (string) $d, array_slice($declarations, 0, self::QUOTED_DECLARATIONS)))
                . (\count($declarations) > self::QUOTED_DECLARATIONS ? sprintf(' and %d more', \count($declarations) - self::QUOTED_DECLARATIONS) : ''),
            $scoped === null ? '' : ': ' . $scoped->refusal($command, $root),
        );
    }

    /**
     * Whether $toolName is a shell companion that a Bash grant in
     * $declarations brings along.
     *
     * `run_in_background` answers a shell id that only ShellOutput reads and
     * only ShellStop ends, so a grant of `Bash` without them handed the run a
     * shell it could start and never read: it ran unread until its lifetime
     * wall, and each attempt to read it was "Tool not found". ShellOutput and
     * ShellStop come with any Bash declaration, argument-scoped or not.
     * ShellSend types arbitrary keys into an interactive shell, which an
     * argument-scoped grant (`Bash(git *)`) never approved, so it comes only
     * with an unscoped `Bash`.
     *
     * A denylist that removes Bash itself (unscoped) takes its companions
     * with it, and one that names a companion keeps that one out.
     *
     * Public because a workflow stage resolves its own tools
     * ({@see \SugarCraft\Code\Workflows\WorkflowEngine}) and has to answer
     * this the same way.
     *
     * @param array<array-key, mixed> $declarations
     * @param array<array-key, mixed> $denials
     */
    public static function ridesWithBash(string $toolName, array $declarations, array $denials): bool
    {
        $scopedOk = \in_array($toolName, self::SHELL_COMPANIONS, true);
        if (!$scopedOk && $toolName !== \SugarCraft\Code\Tools\BuiltIn\ShellSend::NAME) {
            return false;
        }
        foreach ($denials as $denial) {
            try {
                $rule = new PermissionRule((string) $denial, PermissionAction::Deny);
            } catch (\Throwable) {
                continue;
            }
            if ($rule->argumentPattern() === null
                && (PermissionRule::matchesToolName($rule->toolNamePattern(), 'Bash') || PermissionRule::matchesToolName($rule->toolNamePattern(), $toolName))) {
                return false;
            }
        }
        foreach ($declarations as $declaration) {
            try {
                $rule = new PermissionRule((string) $declaration, PermissionAction::Allow);
            } catch (\Throwable) {
                continue;
            }
            if (PermissionRule::matchesToolName($rule->toolNamePattern(), 'Bash')
                && ($scopedOk || $rule->argumentPattern() === null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * One of an agent's pattern lists, validated, reduced to its tool-NAME
     * halves.
     *
     * One place {@see resolveGrantedTools()} and {@see grantRefusalFor()}
     * both go through for BOTH lists, so a pattern cannot be well-formed enough
     * to grant a tool and malformed at the moment a call arrives. Keys are
     * preserved so a caller can report WHICH entry failed against the original
     * array.
     *
     * "BOTH GO THROUGH IT FOR BOTH LISTS" IS NOT TRUE OF EVERY CALL, and the
     * sentence above said it flatly until this was measured.
     * {@see resolveGrantedTools()} returns early on a null registry and again on
     * an empty grant, BOTH above its `disallowedTools` parse — so an agent that
     * names a denylist and no grant reaches neither. Measured on PHP 8.3.6:
     * `tools: []` with `disallowedTools: ['Bash(rm -rf *']` resolves with NO
     * throw, where `tools: ['Bash']` with the same denylist throws.
     *
     * That matters because a malformed rule does not fail closed, it fails
     * INERT: `new PermissionRule('Bash(rm -rf *', Deny)` constructs, yields a
     * null argument pattern and a tool-NAME pattern of `Bash(rm -rf *`, and
     * matches nothing that exists. So on the registry-less path the two
     * calls in {@see grantRefusalFor()} are the ONLY validation a denylist
     * ever gets. They are pinned there by
     * AgentManagerTest::testAMalformedDenylistIsRefusedAtCallTimeWithNoRegistryAndNoGrant
     * and its `tools` sibling, one per call, after deleting either one was
     * measured green across the whole suite.
     *
     * @param array<int|string, mixed> $declarations
     * @param string $field The property being read, named in the failure text —
     *        `tools` and `disallowedTools` fail identically and a message that
     *        cannot say which one was read sends the reader to the wrong half of
     *        the preset.
     * @return array<int|string, string>
     * @throws \RuntimeException On a non-string or malformed pattern.
     */
    private function namePatterns(Agent $agent, array $declarations, string $field): array
    {
        $patterns = [];

        foreach ($declarations as $i => $declaration) {
            if (!is_string($declaration)) {
                throw new \RuntimeException(sprintf(
                    'Agent "%s" declares a %s entry of type %s at index %s; an entry is a %s pattern string.',
                    $agent->name,
                    $field,
                    get_debug_type($declaration),
                    var_export($i, true),
                    PermissionRule::class,
                ));
            }

            $reason = PermissionRule::patternRejectionReason($declaration);
            if ($reason !== null) {
                throw new \RuntimeException(sprintf(
                    'Agent "%s" declares the %s pattern "%s", which %s.',
                    $agent->name,
                    $field,
                    $declaration,
                    $reason,
                ));
            }

            $patterns[$i] = (new PermissionRule($declaration, PermissionAction::Allow))->toolNamePattern();
        }

        return $patterns;
    }

    /**
     * Execute multiple sub-agents in parallel via AgentWorkerPool.
     *
     * `$pool` lets a caller that already owns a call-scoped pool route through
     * this manager without losing that pool's settings: Chat builds one from
     * its AgentPoolConfig and WorkflowEngine builds one per parallel stage
     * from the workflow's maxConcurrent/stopOnFirstFailure. Before those two
     * call sites were routed here they called AgentWorkerPool::executeAll()
     * directly, so no SubAgent was ever registered and the telemetry
     * accessors above reported zeros for real work (5E item 6).
     * Omit it to fall back to the manager's own pool.
     *
     * EVERY BATCH MEMBER IS GOVERNED BY ITS OWN GRANT. This used to be
     * the fail-open this bundle's sequential sibling already closed: one
     * caller-built request carried one `tools` field, the pool forwarded it to
     * every agent, and `WorkflowEngine` builds that field from the stage's
     * FIRST task — so agents 2..n of a mixed batch ran under a sibling's
     * declaration. Each declaration is now resolved up-front against the
     * session registry and handed to the pool as a per-agent resolver.
     * Resolving BEFORE the pool dispatches anything is deliberate: a grant
     * that cannot resolve throws here, without a single sibling forked, the
     * same fail-before-dispatch the workflow stage applies to denylisted
     * tasks. With no registry the manager cannot resolve anything and the
     * caller's shared request forwards verbatim — the constructor's documented
     * escape hatch, not an accident of this path.
     *
     * THE FALLBACK (wf-impl C4): a manager with no registry used to forward
     * the caller's shared request — the FIRST task's list — to every member.
     * A caller that has already resolved each member's grant itself (the
     * workflow engine, which holds the session's tool set even when this
     * manager does not) hands that resolver in as `$fallbackGrantResolver`,
     * and it governs the batch exactly when this manager cannot. A manager
     * WITH a registry ignores it: its own pattern-aware resolution wins.
     *
     * @param SubAgent[] $agents
     * @param ?\Closure(SubAgent): (?list<\SugarCraft\Code\Tools\Tool>) $fallbackGrantResolver
     * @return \Generator<AgentResult>
     * @throws \RuntimeException When a batch member's grant cannot be
     *         resolved — BEFORE the pool dispatches anything.
     * @see P1.S10 for wiring AgentWorkerPool into Chat; callers migrating from Agent[] must now pass SubAgent[]
     */
    public function executeAll(array $agents, CompleteRequest $request, ?AgentWorkerPool $pool = null, ?\Closure $fallbackGrantResolver = null): \Generator
    {
        $pool ??= $this->workerPool ?? new AgentWorkerPool();

        // Register each sub-agent so it is trackable via subAgent().
        $batch = [];
        foreach ($agents as $agent) {
            assert($agent instanceof SubAgent, 'executeAll requires SubAgent[]');
            if ($agent->task === '') {
                throw new \InvalidArgumentException('SubAgent task cannot be empty');
            }
            $this->subAgents[$agent->id] = $agent;
            $batch[] = $agent->id;
        }

        // Keys the resolved roster by SubAgent id — null means "no registry,
        // no resolver", NOT "grant nothing". A failure here fails the WHOLE
        // batch before the pool forks anything; the members registered above
        // are settled with the reason that actually stopped them rather than
        // left pending-forever for isWorking(), which is the same hazard
        // settleAbandoned() exists to close.
        try {
            $toolGrants = $this->resolveBatchGrants($agents);
            $systemPrompts = $this->resolveBatchSystemPrompts($agents, $request->systemPrompt);
        } catch (\RuntimeException $failure) {
            $this->settleAbandoned(
                $batch,
                'Not dispatched: ' . rtrim($failure->getMessage(), '.') . '.',
            );

            throw $failure;
        }

        $toolGrantResolver = $toolGrants === null
            ? $fallbackGrantResolver
            : static function (SubAgent $agent) use ($toolGrants): ?array {
                if (!array_key_exists($agent->id, $toolGrants)) {
                    throw new \RuntimeException(sprintf(
                        'SubAgent "%s" reached the worker pool without a resolved grant; every batch member '
                        . 'must be governed by its own declaration, so it runs under nobody\'s rather than '
                        . 'a sibling\'s.',
                        $agent->id,
                    ));
                }

                return $toolGrants[$agent->id];
            };

        // Per-agent system prompt, resolved BEFORE dispatch for the same
        // reason the grants are — a batch member with an unresolvable skill
        // must stop the whole batch rather than run under a spliced-together
        // lie. Null map means "nothing declared anything", and the pool then
        // forwards the shared prompt verbatim.
        $systemPromptResolver = $systemPrompts === null
            ? null
            : static function (SubAgent $agent) use ($systemPrompts): ?string {
                if (!array_key_exists($agent->id, $systemPrompts)) {
                    throw new \RuntimeException(sprintf(
                        'SubAgent "%s" reached the worker pool without a resolved system prompt; every batch member '
                        . 'must speak with its own declaration, so it runs under nobody\'s rather than '
                        . 'a sibling\'s.',
                        $agent->id,
                    ));
                }

                return $systemPrompts[$agent->id];
            };

        try {
            yield from $this->drain($pool->executeAll($agents, $request, $toolGrantResolver, $systemPromptResolver));
        } finally {
            // The pool yields a result for every sub-agent it RAN, and none for
            // the ones it did not: withStopOnFirstFailure() empties the queue on
            // the first failure and cancelAll() empties it outright, so those
            // sub-agents are never dispatched and never settled by the loop
            // above. Left at `pending`, they make isWorking() -- and through it
            // active(), the status strip and the dashboard -- report the agent
            // as `[working]` for the rest of the session with nothing running.
            // A caller that abandons this generator mid-iteration leaves the
            // same wreckage, which is why this is a finally rather than a tail.
            $this->settleAbandoned($batch);
            // Only now, with every result of this batch already yielded and
            // mirrored, may its finished rows count against the cap: a batch
            // larger than the cap still hands its caller every result, and
            // drain() never finds its own row evicted mid-batch.
            $this->pruneTerminalSubAgents();
        }
    }

    /**
     * Mirror each pool result back onto the SubAgent this manager holds.
     *
     * Split out of {@see executeAll()} so its `finally` cannot swallow or
     * reorder the yields; the settling has to happen after the LAST one.
     *
     * @param \Generator<AgentResult> $results
     * @return \Generator<AgentResult>
     */
    private function drain(\Generator $results): \Generator
    {
        foreach ($results as $result) {
            $subAgent = $this->subAgents[$result->agentId] ?? null;
            if ($subAgent !== null) {
                // The pool executes out-of-process, so the SubAgent object held
                // here sees none of the run's streamed usage as it accrues.
                // Mirroring AgentResult's numbers back is
                // what keeps the telemetry accessors truthful on this path --
                // which is the only path Chat/WorkflowEngine actually take.
                $subAgent->startedAt ??= $result->startedAt;
                $subAgent->completedAt = $result->completedAt ?? $subAgent->completedAt;
                $subAgent->tokensUsed += $result->tokensUsed;
                $subAgent->costUsd += $result->costUsd;
                // Status and output, for the same reason and with sharper
                // consequences: without this mirror a pool-executed sub-agent
                // stays at `pending` with an empty buffer, so isWorking() (and
                // through it active(), the status strip and the dashboard)
                // reports a finished agent as still working for the rest of
                // the session, and liveOutput() never sees the text the child
                // actually produced.
                $subAgent->status = self::subAgentStatus($result->status);
                if ($result->output !== null) {
                    $subAgent->output = $result->output;
                }
                $subAgent->error ??= $result->error?->getMessage();
                // The spoken name the run judged in its own process, for
                // the row's model pair.
                if ($result->askedModel !== null && $subAgent->askedModel === '') {
                    $subAgent->askedModel = $result->askedModel;
                }
            }

            yield $result;
        }
    }

    /**
     * Settle every sub-agent of a batch the pool never reported on.
     *
     * `stopped` rather than `failed`: these tasks were cancelled or abandoned
     * before they ran, which is what stopSubAgent() already records for a task
     * the user killed — reporting them as failures would invent an outcome the
     * work never had. completedAt is stamped for the same reason that method
     * stamps it: elapsedSeconds() freezes the span on it, and a null there
     * counts against wall-clock forever.
     *
     * @param list<string> $batch
     * @param string $reason what the settling claims; the default is the
     *        cancellation wording every abandoned generator wants, and a
     *        caller stopping a batch for another reason (a grant that could
     *        not resolve) says its own rather than letting the members it
     *        never dispatched read as if the user had killed them.
     */
    private function settleAbandoned(array $batch, string $reason = 'Cancelled before completion.'): void
    {
        foreach ($batch as $id) {
            $subAgent = $this->subAgents[$id] ?? null;
            if ($subAgent === null || $subAgent->isComplete() || $subAgent->isStopped()) {
                continue;
            }

            $subAgent->status = SubAgent::STATUS_STOPPED;
            $subAgent->completedAt ??= new \DateTimeImmutable();
            $subAgent->error ??= $reason;
        }
    }

    /**
     * Every batch member's own system prompt, keyed by SubAgent id — or null
     * when no member declares anything, in which case the caller's shared
     * prompt forwards verbatim through the pool.
     *
     * WHY THIS EXISTS. The pool's dispatch loop rebuilt each member's
     * CompleteRequest from the caller's shared one, including `systemPrompt`
     * — so the per-agent prompts an agent declares never reached the batch
     * path. Two members with different roles ran with whichever prompt the
     * request-carrier wrote, the same sibling-governance defect the
     * tool-grant resolver above exists to end, one field over. The splice
     * is the one {@see systemPromptFor()} hands the Task path — the declared
     * prompt plus every granted skill — with the raw prompt rather than the composed systemPrompt(),
     * because env is the session's voice and the shared prompt keeps it;
     * see the DECLARED comment inside.
     *
     * THE MERGE IS ADDITIVE, BY DECISION. The Task path
     * ({@see systemPromptFor()}) passes no shared prompt — its engine owns
     * the rest of the run's request — but executeAll's
     * callers (Chat's batch turn, a workflow stage) carry session context in
     * that field that nothing else re-supplies. Dropping it would trade one
     * wrong prompt for a whole class of contextless runs. So a declaring
     * agent gets `shared . own + skills + listing` and a silent member keeps
     * the shared prompt byte-for-byte as before — with ONE lane D addition:
     * the session's fenced `<available-skills>` layer is appended to every
     * member after its bodies (silent ones too, it being a capability layer
     * rather than a declaration), which for an empty registry renders '' and
     * leaves this method's bytes exactly what they were — and, since
     * With the member's own `<agent-memory>` index appended just
     * under the listing whenever its preset declares a `memory:` tier and the
     * store has notes to list. A non-empty memory index counts as a
     * declaration exactly as the listing does. The null-map answer
     * moves with it: null now means "nothing declared anything AND nothing
     * there was to list", the only case where forwarding the shared prompt
     * verbatim loses no layer.
     *
     * FAILS CLOSED, BEFORE DISPATCH, LIKE THE GRANTS. A granted-but-missing
     * skill refuses the batch with the name in hand — the severity
     * choice applied at batch scale, for the same reason: a prompt that
     * advertises a skill body nobody will deliver is a prompt that lies.
     *
     * @param SubAgent[] $agents
     * @return ?array<string, ?string>
     * @throws \RuntimeException When a member's granted skill does not
     *         resolve, before the pool has forked anything.
     */
    private function resolveBatchSystemPrompts(array $agents, ?string $sharedPrompt): ?array
    {
        $prompts = [];
        $anyDeclared = false;

        foreach ($agents as $agent) {
            // THE RAW prompt, not systemPrompt(). That method composes the
            // session <env> block on top of the declaration — never empty,
            // which would classify every member as a declarer — and the pool
            // path has never carried env: its worker falls back to exactly
            // this same raw `prompt`. The per-agent law asks for the agent's OWN WORDS per
            // member; the env block is the session's words, and the shared
            // prompt the merge already keeps carries that side. Pinned by the
            // tests that reach this path.
            // Lane D: the discovered-skill listing rides EVERY member, so the
            // silent one too — it is a session capability layer, not a
            // declaration. A non-empty section therefore COUNTS as a
            // declaration for the null-map question below: forwarding the
            // shared prompt verbatim would silently drop the very layer this
            // line exists to deliver. With an empty registry the section is ''
            // and every byte below is the pre-lane-D shape, which is what the
            // verbatim-forward pins keep green.
            $section = $this->skillListingSection($agent->agent);

            // The member's OWN per-agent note index, declared by
            // its preset's `memory:` tier. Like the listing it counts as a
            // declaration when non-empty — forwarding the shared prompt
            // verbatim would drop the very layer it exists to deliver — and
            // it renders '' (never a stub fence) for an agent with no tier,
            // no store yet, or no readable notes, so a preset that declares
            // nothing keeps byte-identical prompts.
            $index = $agent->agent->memory === null ? '' : $this->agentMemoryIndex($agent->agent);

            if ($agent->agent->prompt === '' && $agent->agent->skillNames === []) {
                if ($section === '' && $index === '') {
                    $prompts[$agent->id] = $sharedPrompt;
                    continue;
                }

                $prompts[$agent->id] = self::appendPromptLayer(
                    self::appendPromptLayer($sharedPrompt ?? '', $index),
                    $section,
                );
                $anyDeclared = true;
                continue;
            }

            $anyDeclared = true;
            $own = $agent->agent->prompt;

            foreach ($agent->agent->skillNames as $skillName) {
                $skill = $this->skillRegistry->get($skillName);
                if ($skill === null) {
                    throw new \RuntimeException(sprintf(
                        'Agent "%s" is granted the skill "%s", which this session\'s SkillRegistry does '
                        . 'not resolve. The whole batch is refused before dispatch: a member running with '
                        . 'a prompt that advertises a skill it will never receive is the lie this refusal exists to end.',
                        $agent->agent->name,
                        $skillName,
                    ));
                }

                $own .= $skill->systemPromptContribution();
            }

            // Bodies first, memory index next, listing last: the
            // layer's own mandate text reads as an index over what follows it
            // in the same prompt only if the granted bodies are already above
            // — and the exclusion set makes the two halves disjoint anyway
            // (see skillListingSection()). The agent's own store sits between:
            // it is the agent's history, not a capability the session lists.
            $own = self::appendPromptLayer($own, $index);
            $own = self::appendPromptLayer($own, $section);

            $prompts[$agent->id] = ($sharedPrompt === null || $sharedPrompt === '')
                ? $own
                : $sharedPrompt . "\n\n" . $own;
        }

        return $anyDeclared ? $prompts : null;
    }

    /**
     * The fenced Level-1 `<available-skills>` listing for one sub-agent, or ''
     * when the session discovered nothing to list (skills QA, lane D).
     *
     * THE SAME LAYER THE MAIN CHAT SEES. Runtime::systemPromptSections()
     * renders it per turn for the session's own prompt; this is the sibling
     * call for sub-agent prompts, assembled through the SAME
     * {@see SkillListingSection::render()} so fence geometry can never drift
     * between the two carriers. Without it a sub-agent is told to consult its
     * granted bodies but never told what else exists — the `Skill` tool it
     * may hold (inherited grant, or a `tools:` list naming it) has no
     * discoverable targets, which is exactly the Level-1/Level-2 dead wire
     * sections 7 E1/E2 named for the main prompt.
     *
     * THE EXCLUSION MIRRORS RUNTIME'S, PER MEMBER: the names whose full bodies
     * this very prompt already folds (the batch-skill loop above) are dropped from
     * the one-line listing, so a skill is presented exactly once — as a body
     * where it was granted, as a line where it was not. It is per-member
     * because the grant is per-member; the walk itself is metadata-only
     * (registry entries are stage-1 manifests), so a batch pays one filtered
     * sort per declaration, no body reads.
     *
     * NOT GATED ON THE GRANT, deliberately, and the same way the main prompt
     * is not: Runtime lists discovered skills whether or not `disabledTools`
     * kept `Skill` out of the engine set. Whether this member may CALL the
     * tool is the preset's `tools:` contract, resolved at
     * {@see resolveGrantedTools()}; the listing is the session's statement of
     * what exists.
     */
    private function skillListingSection(Agent $agent): string
    {
        return SkillListingSection::render(
            (new SkillMatcher())->listForPrompt($this->skillRegistry, $agent->skillNames),
        );
    }

    /**
     * The fenced `<agent-memory>` index for one member whose preset declared
     * a `memory:` tier, or '' when there is nothing to list.
     *
     * FAILS OPEN, and that is the difference from the skill bodies above. A
     * granted-but-missing skill makes the prompt LIE about a body it will
     * never deliver, so the batch is refused; an agent's own note store is
     * additive history — its absence leaves a child that simply has no notes
     * yet, which is the honest state on a fresh checkout, an unreadable home,
     * or a tier whose directory was never created. The read path never
     * creates anything (AgentMemory's reader law), and no disk or permission
     * fault on the way to an optional layer may kill a delegation that was
     * otherwise accepted.
     */
    private function agentMemoryIndex(Agent $agent): string
    {
        try {
            $store = AgentMemory::readStore(
                $agent->memory,
                $agent->name,
                $agent->environmentRoot ?? (string) getcwd(),
            );
        } catch (\Throwable) {
            return '';
        }

        return $store === null ? '' : MemoryBlock::agentIndex($store, $agent->name);
    }

    /**
     * Layer a prompt segment under a blank-line separator, tolerating either
     * side being empty — the seam the batch splice needs because a silent
     * member's own words are exactly the empty string.
     */
    private static function appendPromptLayer(string $base, string $layer): string
    {
        if ($layer === '') {
            return $base;
        }

        return $base === '' ? $layer : $base . "\n\n" . $layer;
    }

    /**
     * Every batch member's own resolved grant, keyed by SubAgent id — or null
     * when this manager holds no registry and so has nothing to resolve
     * against (the caller's shared request then forwards verbatim, per
     * {@see executeAll()}).
     *
     * Split out so {@see executeAll()} can fail the batch BEFORE the pool
     * forks anything: iterating lazily inside the generator would fork the
     * siblings that came first and throw only after, stranding a partial
     * dispatch under a dead grant.
     *
     * @param SubAgent[] $agents
     * @return ?array<string, ?list<Tool>>
     * @throws \RuntimeException on any member's unresolvable declaration —
     *         straight from {@see resolveGrantedTools()}, whose message names
     *         the offending agent.
     */
    private function resolveBatchGrants(array $agents): ?array
    {
        if ($this->toolRegistry === null) {
            return null;
        }

        $grants = [];
        foreach ($agents as $agent) {
            $grants[$agent->id] = $this->resolveGrantedTools($agent->agent);
        }

        return $grants;
    }

    /**
     * Map the worker pool's {@see AgentStatus} onto {@see SubAgent}'s own
     * status vocabulary.
     *
     * The two enumerations exist because SubAgent predates AgentStatus and
     * carries string constants; they are not merged here because SubAgent's
     * set is a strict subset (it has no Queued) and collapsing Queued onto
     * `pending` is a decision this mapping should state rather than a rename
     * should hide. TimedOut folds onto `failed` for the same reason
     * {@see \SugarCraft\Code\Tui\Components\AgentDashboardPane::sessionStatus()}
     * folds it: from the caller's side a timeout is a failure that happens to
     * have a cause.
     */
    private static function subAgentStatus(AgentStatus $status): string
    {
        return match ($status) {
            AgentStatus::Pending, AgentStatus::Queued => SubAgent::STATUS_PENDING,
            AgentStatus::Running => SubAgent::STATUS_RUNNING,
            AgentStatus::Streaming => SubAgent::STATUS_STREAMING,
            AgentStatus::Completed => SubAgent::STATUS_COMPLETE,
            AgentStatus::Stopped => SubAgent::STATUS_STOPPED,
            AgentStatus::Failed, AgentStatus::TimedOut => SubAgent::STATUS_FAILED,
        };
    }

    /**
     * Stop a subagent.
     */
    public function stopSubAgent(string $id): void
    {
        $subAgent = $this->subAgent($id);
        if ($subAgent === null) {
            return;
        }

        $subAgent->status = SubAgent::STATUS_STOPPED;
        // Stopping ends the work span; leaving completedAt null would make
        // elapsedSeconds() tick up forever for an agent the user killed.
        $subAgent->completedAt ??= new \DateTimeImmutable();
    }

    /**
     * Forget one sub-agent.
     *
     * An explicit removal forgets the row's telemetry too — the caller asked
     * for it to be gone. The retention cap goes through
     * {@see retireSubAgent()} instead, which folds the row's numbers into the
     * per-agent roll-up first. A projected mirror's id is dropped from the
     * mirror set as well, so {@see projectedSubAgentCount()} cannot count a
     * row that no longer exists.
     */
    public function removeSubAgent(string $id): void
    {
        unset($this->subAgents[$id], $this->projectedSubAgentIds[$id]);
    }

    /**
     * Evict the oldest finished sub-agents beyond
     * {@see RETAINED_TERMINAL_SUB_AGENTS} (audit AG-3).
     *
     * Oldest means first-registered: the map keeps insertion order, and a
     * row's position is fixed when it is created. Projected mirror rows are
     * skipped — their lifetime is {@see clearProjectedSubAgents()}'s, which
     * already clears them at every turn dispatch.
     */
    private function pruneTerminalSubAgents(): void
    {
        $terminal = [];
        foreach ($this->subAgents as $id => $subAgent) {
            if (isset($this->projectedSubAgentIds[$id])) {
                continue;
            }

            if ($subAgent->isComplete() || $subAgent->isStopped()) {
                $terminal[] = (string) $id;
            }
        }

        $excess = count($terminal) - self::RETAINED_TERMINAL_SUB_AGENTS;
        for ($i = 0; $i < $excess; $i++) {
            $this->retireSubAgent($terminal[$i]);
        }
    }

    /**
     * Fold a finished sub-agent's telemetry into {@see $retiredTelemetry},
     * then remove it, so the roll-ups read the same before and after.
     */
    private function retireSubAgent(string $id): void
    {
        $subAgent = $this->subAgents[$id] ?? null;
        if ($subAgent === null) {
            return;
        }

        $name = $subAgent->agent->name;
        $ledger = $this->retiredTelemetry[$name] ?? ['tokens' => 0, 'cost' => 0.0, 'firstStart' => null, 'lastEnd' => null];
        $ledger['tokens'] += $subAgent->tokensUsed;
        $ledger['cost'] += $subAgent->costUsd;

        if ($subAgent->startedAt !== null) {
            $begin = $subAgent->startedAt->getTimestamp();
            // A terminal row without completedAt would tick against now in
            // elapsedSeconds(); retiring freezes it at the moment it left.
            $end = $subAgent->completedAt?->getTimestamp() ?? time();
            $ledger['firstStart'] = $ledger['firstStart'] === null ? $begin : min($ledger['firstStart'], $begin);
            $ledger['lastEnd'] = $ledger['lastEnd'] === null ? $end : max($ledger['lastEnd'], $end);
        }

        $this->retiredTelemetry[$name] = $ledger;
        $this->removeSubAgent($id);
    }

    // -------------------------------------------------------------------------
    // Team management
    // -------------------------------------------------------------------------

    /**
     * Set the team manager instance.
     */
    public function setTeamManager(TeamManager $teamManager): void
    {
        $this->teamManager = $teamManager;
    }

    /**
     * Get the team manager instance.
     */
    public function teamManager(): ?TeamManager
    {
        return $this->teamManager;
    }

    /**
     * Create a new team and register it.
     *
     * @throws \RuntimeException When no team manager is set
     * @throws \InvalidArgumentException When a team with the given ID already exists
     */
    public function createTeam(
        string $teamId,
        string $name,
        string $leadAgentId,
        ?TeamConfig $config = null,
    ): Team {
        if ($this->teamManager === null) {
            throw new \RuntimeException('TeamManager has not been set on AgentManager');
        }

        return $this->teamManager->createTeam($teamId, $name, $leadAgentId, $config);
    }

    /**
     * Fetch a team by its ID.
     *
     * @throws \RuntimeException When no team manager is set
     */
    public function team(string $teamId): ?Team
    {
        if ($this->teamManager === null) {
            throw new \RuntimeException('TeamManager has not been set on AgentManager');
        }

        return $this->teamManager->team($teamId);
    }

    /**
     * Check whether a team exists (is registered).
     *
     * @throws \RuntimeException When no team manager is set
     */
    public function hasTeam(string $teamId): bool
    {
        if ($this->teamManager === null) {
            throw new \RuntimeException('TeamManager has not been set on AgentManager');
        }

        return $this->teamManager->hasTeam($teamId);
    }

    /**
     * Unregister and return a team by ID.
     *
     * @throws \RuntimeException When no team manager is set
     */
    public function removeTeam(string $teamId): ?Team
    {
        if ($this->teamManager === null) {
            throw new \RuntimeException('TeamManager has not been set on AgentManager');
        }

        return $this->teamManager->removeTeam($teamId);
    }

    /**
     * Return all registered teams.
     *
     * @return Team[]
     * @throws \RuntimeException When no team manager is set
     */
    public function teams(): array
    {
        if ($this->teamManager === null) {
            throw new \RuntimeException('TeamManager has not been set on AgentManager');
        }

        return $this->teamManager->teams();
    }

    /**
     * Return the number of currently registered teams.
     *
     * @throws \RuntimeException When no team manager is set
     */
    public function teamCount(): int
    {
        if ($this->teamManager === null) {
            throw new \RuntimeException('TeamManager has not been set on AgentManager');
        }

        return $this->teamManager->teamCount();
    }

    /**
     * Sweep the per-session sub-agent files whose session is gone (roadmap
     * P-D1's retention remainder, Appendix P §5.6): every
     * `~/.candy-code/subagents/<session>/` (the runs' transcript logs, P-C1)
     * and `~/.candy-code/mailboxes/<session>/` (their mailboxes, P-D1) whose
     * session $sessionExists no longer finds. Run at launch, so the files
     * follow their session out — whether retention pruned it or the user
     * deleted it from the session picker — instead of outliving it forever.
     * The same walk reaches `~/.candy-code/background-results/<session>/`
     * (undelivered rows of {@see BackgroundResultInbox}): the inbox unlinks a
     * result only as a live session drains it, so a row addressed to a session
     * that never returns is residue by the very definition — it follows its
     * session out here, and anything younger than the grace is spared like
     * any other file, because a reconnecting session may still drain it.
     *
     * A background lane's transcripts are filed under its background session
     * id ({@see \SugarCraft\Code\Background\BackgroundSupervisor::isSessionId()}), which the conversation
     * store never holds, so the store cannot say when they are done with.
     * They are kept for {@see self::LANE_RECORD_RETENTION_SECONDS} after their
     * last write instead, so a day's lanes can still be examined the next day,
     * not only within the hour; the opted-in retention below shortens that
     * when it is shorter, and {@see self::LANE_RECORDS_CAP_BYTES} bounds them
     * all together: past it the oldest quiet lanes go first, and a lane in
     * $lanesInUse (default: the background session index,
     * {@see \SugarCraft\Code\Background\BackgroundSupervisor::indexedSessionIds()})
     * or written within the grace is never removed to make room.
     *
     * A directory is spared while anything in it is younger than
     * $graceSeconds: a session's row can trail its first sub-agent's files
     * (and another window may be writing them), and an hour is far past any
     * such gap. Symbolic links are never followed or removed, and only the
     * two-level layouts those writers make are walked.
     *
     * THE AGED LEG (review rv-devops-4): when the operator OPTED IN to
     * retention — `CANDY_CODE_SESSION_RETENTION_DAYS` positive, read through
     * {@see \SugarCraft\Code\Cli\Bootstrap::sessionRetentionDays()}, the
     * single parse of that setting — an artifact directory also goes once its
     * newest file is older than the window even though its session still
     * exists, and the media store ({@see MediaStore::sweepExpiredDirs()}) and
     * the share exports ({@see ShareCommand::sweepExpiredExports()}) are swept
     * by the same clock. With retention off — the default — none of that
     * happens and this method behaves exactly as it did before the leg: only
     * gone-session sub-agent trees are removed. Deleting an old session's
     * artifacts is what the opt-in paid for; a live session's media older than
     * the window is by the same ruling expired media, and the docs have said
     * since then that enabling retention ages history out.
     *
     * @param \Closure(string $sessionId): bool $sessionExists
     * @param string|null $home the `.candy-code` directory; null is where the
     *        writers put them ({@see Live\SubAgentTranscriptLog::defaultRoot()},
     *        {@see Live\AgentInbox::defaultRoot()},
     *        {@see BackgroundResultInbox::defaultRoot()})
     *
     * @param int|null $laneCapBytes the lanes' joint cap; null is {@see self::LANE_RECORDS_CAP_BYTES}
     * @param array<string, true>|null $lanesInUse lane ids never removed to make room; null reads the session index
     *
     * @return int artifact directories and export files removed
     */
    public static function pruneSessionArtifacts(
        \Closure $sessionExists,
        ?string $home = null,
        int $graceSeconds = 3600,
        ?int $now = null,
        ?int $laneCapBytes = null,
        ?array $lanesInUse = null,
    ): int {
        $now ??= time();
        $days = \SugarCraft\Code\Cli\Bootstrap::sessionRetentionDays();
        $roots = $home === null
            ? [
                Live\SubAgentTranscriptLog::defaultRoot(),
                Live\AgentInbox::defaultRoot(),
                BackgroundResultInbox::defaultRoot(),
            ]
            : [
                rtrim($home, '/') . '/' . Live\SubAgentTranscriptLog::DIR_NAME,
                rtrim($home, '/') . '/' . Live\AgentInbox::DIR_NAME,
                rtrim($home, '/') . '/' . BackgroundResultInbox::DIR_NAME,
            ];
        $laneWindow = $days > 0 ? min(self::LANE_RECORD_RETENTION_SECONDS, $days * 86400) : self::LANE_RECORD_RETENTION_SECONDS;

        $removed = 0;
        foreach ($roots as $index => $root) {
            // ROOTFIX: baseIsSane refuses '' and '/' — under root the is_dir
            // and uid checks wave '/' through (root owns it), and a mis-derived
            // home (HOME=/ plus any future owned() regression) must never aim
            // this sweep at the top of the tree.
            if ($root === null || is_link($root) || !is_dir($root) || !SafeDelete::baseIsSane($root)) {
                continue;
            }
            foreach (scandir($root) ?: [] as $session) {
                $dir = $root . '/' . $session;
                if ($session === '.' || $session === '..' || is_link($dir) || !is_dir($dir)) {
                    continue;
                }
                $newest = self::newestMtime($dir, 2);
                if ($newest > $now - $graceSeconds) {
                    continue;
                }
                if ($index === 0 && \SugarCraft\Code\Background\BackgroundSupervisor::isSessionId($session)) {
                    if ($newest <= $now - $laneWindow && self::removeTree($dir, 2, $root)) {
                        $removed++;
                    }
                    continue;
                }
                // A workflow run's stage-agent transcripts are not a session's:
                // they live as long as the run's record and go with it
                // ({@see \SugarCraft\Code\Workflows\WorkflowRunSidecars}),
                // so a failed run can still be examined the next day.
                $workflowRun = \SugarCraft\Code\Workflows\WorkflowRunId::isRun($session);
                if ((!$workflowRun && !$sessionExists($session)) || ($days > 0 && $newest <= $now - $days * 86400)) {
                    if (self::removeTree($dir, 2, $root)) {
                        $removed++;
                    }
                }
            }
        }

        $removed += self::capLaneRecords(
            $roots[0],
            $laneCapBytes ?? self::LANE_RECORDS_CAP_BYTES,
            $now - $graceSeconds,
            $lanesInUse ?? \SugarCraft\Code\Background\BackgroundSupervisor::indexedSessionIds(),
        );

        if ($days > 0) {
            $mediaRoot = $home === null ? null : rtrim($home, '/') . '/media';
            $exportsRoot = $home === null ? null : rtrim($home, '/') . '/exports';
            $removed += MediaStore::sweepExpiredDirs($days, $now, $mediaRoot);
            $removed += ShareCommand::sweepExpiredExports($days, $now, $exportsRoot);
        }

        return $removed;
    }

    /**
     * Remove the oldest quiet lane directories under $root until what the
     * lanes hold together is within $capBytes. A lane written after
     * $quietBefore, or named in $inUse, is never removed, even when that
     * leaves the total over the cap.
     *
     * @param array<string, true> $inUse
     *
     * @return int lane directories removed
     */
    private static function capLaneRecords(?string $root, int $capBytes, int $quietBefore, array $inUse): int
    {
        if ($root === null || is_link($root) || !is_dir($root) || !SafeDelete::baseIsSane($root)) {
            return 0;
        }

        $lanes = [];
        $total = 0;
        foreach (scandir($root) ?: [] as $session) {
            $dir = $root . '/' . $session;
            if (!\SugarCraft\Code\Background\BackgroundSupervisor::isSessionId($session) || is_link($dir) || !is_dir($dir)) {
                continue;
            }
            $bytes = self::treeBytes($dir, 2);
            $total += $bytes;
            $lanes[] = ['id' => $session, 'dir' => $dir, 'bytes' => $bytes, 'newest' => self::newestMtime($dir, 2)];
        }
        if ($total <= $capBytes) {
            return 0;
        }

        usort($lanes, static fn (array $a, array $b): int => [$a['newest'], $a['id']] <=> [$b['newest'], $b['id']]);
        $removed = 0;
        foreach ($lanes as $lane) {
            if ($total <= $capBytes) {
                break;
            }
            if ($lane['newest'] > $quietBefore || isset($inUse[$lane['id']])) {
                continue;
            }
            if (self::removeTree($lane['dir'], 2, $root)) {
                $total -= $lane['bytes'];
                $removed++;
            }
        }

        return $removed;
    }

    /** The bytes the regular files under $dir hold, $depth levels down, without following links. */
    private static function treeBytes(string $dir, int $depth): int
    {
        $bytes = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            $path = $dir . '/' . $entry;
            if ($entry === '.' || $entry === '..' || is_link($path)) {
                continue;
            }
            $bytes += is_dir($path) ? ($depth > 0 ? self::treeBytes($path, $depth - 1) : 0) : (int) @filesize($path);
        }

        return $bytes;
    }

    /** The newest mtime under $dir, $depth levels down, without following links. */
    private static function newestMtime(string $dir, int $depth): int
    {
        $newest = (int) @filemtime($dir);
        foreach (scandir($dir) ?: [] as $entry) {
            $path = $dir . '/' . $entry;
            if ($entry === '.' || $entry === '..' || is_link($path)) {
                continue;
            }
            $newest = max($newest, is_dir($path) && $depth > 0 ? self::newestMtime($path, $depth - 1) : (int) @filemtime($path));
        }

        return $newest;
    }

    /**
     * Remove $dir and what is in it, $depth levels down, under $base.
     *
     * A link is never FOLLOWED (unchanged), and since ROOTFIX it is also only
     * unlinked when it is provably ours: an escape-shaped entry — a symlink
     * resolving outside $base, or a dangling link that resolves nowhere —
     * aborts the whole tree rather than being pruned or silently survived.
     * Foreign shapes mean the tree is not what this sweep thinks it is; the
     * caller reports the dir as not removed.
     */
    private static function removeTree(string $dir, int $depth, string $base): bool
    {
        foreach (scandir($dir) ?: [] as $entry) {
            $path = $dir . '/' . $entry;
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!SafeDelete::deletable($path, $base)) {
                return false;
            }
            if (!is_link($path) && is_dir($path)) {
                if ($depth <= 0 || !self::removeTree($path, $depth - 1, $base)) {
                    return false;
                }
                continue;
            }
            @unlink($path);
        }

        return @rmdir($dir);
    }
}
