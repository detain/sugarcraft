<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\BuiltIn;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\BlankReturnResume;
use SugarCraft\Code\Agents\ConversationFork;
use SugarCraft\Code\Agents\Effort;
use SugarCraft\Code\Agents\Live\ActivityItem;
use SugarCraft\Code\Agents\Live\AgentPhaseClock;
use SugarCraft\Code\Agents\Live\SubAgentActivityBuffer;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\UnkeptRuns;
use SugarCraft\Code\Agents\Live\ToolSummary;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Agents\SuspendedDelegations;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\TurnInterrupted;
use SugarCraft\Code\Events\SpendCapBreached;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolProgress;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\SystemMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Memory\MemoryWriter;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Support\ParentProcessGuard;
use SugarCraft\Code\Support\SiblingSpendLedger;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Skills\SkillFork;
use SugarCraft\Code\Skills\SkillPromptLine;
use SugarCraft\Code\Skills\SkillSource;
use SugarCraft\Code\Tools\AcceptsInstructionLoader;
use SugarCraft\Code\Tools\DelegatesToEngine;
use SugarCraft\Code\Tools\ActivitySink;
use SugarCraft\Code\Tools\ExemptFromParallelDeadline;
use SugarCraft\Code\Tools\ParallelSafe;
use SugarCraft\Code\Tools\PromptGuidance;
use SugarCraft\Code\Tools\SharesSiblingSpend;
use SugarCraft\Code\Tools\StreamsActivity;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Usage;

/**
 * The model-callable Task tool: delegate one bounded task to a sub-agent from
 * the session's agent roster and return the sub-agent's final text.
 *
 * This is the model's one way into the sub-agent machinery:
 * {@see AgentManager::createSubAgent()} builds the run's row and this tool
 * drives it, on the calling engine or through
 * {@see AgentManager::executeAll()}; `Chat::executeAgents()` is the
 * slash-command door to the same manager. The name deliberately mirrors the
 * upstream delegation tool rather than the unrelated `SugarCraft\Code\Agents\Task`
 * value object, which this class neither reads nor extends; the `Tool` suffix
 * on the class follows the `LspTool`/`SkillTool` precedent, the bare wire name
 * `Task` follows what the model already knows from upstream.
 *
 * THE CEILING IS INHERITED, NOT REIMPLEMENTED. Dispatch goes through
 * {@see AgentManager::executeAll()}, which resolves each batch member's grants
 * against the session registry and hands the worker pool a per-agent
 * resolver — the same governed path `Chat::executeAgents()` drives. A Task call
 * can never widen what the named agent declared, and a batch that fails grant
 * resolution settles its members with the reason and fails loud here rather
 * than forking anything.
 *
 * FAIL-CLOSED IN FOUR PLACES, because a delegation tool that fabricates is
 * worse than no delegation tool at all:
 *  - unbound (no session {@see AgentManager} wired in) → refusal naming the
 *    missing wiring; the corpus builds this instance standalone, and the one
 *    consumer that calls `execute()` on every corpus tool must get an error
 *    result, never a spawn and never a throw;
 *  - no worker provider spec (a pool bound without one falls through to the
 *    manager's default pool, whose refusing worker reports FAILED naming the
 *    absence) → the refusal text comes back as this result's error;
 *  - anything the pool reports as Failed/Stopped/TimedOut → loud, with the
 *    status and the child's own message, never a plausible-looking summary.
 *  - unknown agent → the roster is named in full, so the model can correct
 *    itself on the next turn instead of hallucinating one.
 *
 * THE DELEGATED RUN IS VISIBLE, NOT COARSE. To the PARENT MODEL the tool still
 * surfaces as one ordinary ToolStarted/ToolFinished pair — upstream's Task tool
 * behaves the same way from the caller's point of view, one call, one final
 * report — but the run's own beats (tool calls, thinking bursts) are recorded
 * onto the sub-agent row as they happen and cross the wire as
 * {@see SubAgentActivity} frames, which the parent projects into its own
 * AgentManager ({@see AgentManager::projectRemoteSubAgent()}). They must: the
 * engine path runs the whole delegation INSIDE
 * {@see EngineBackend::completeAsync()}'s forked child, so without the frames
 * the child's row — and every chunk streamed into it — died with the child and
 * the Agents dashboard showed nothing for a delegation that was visibly,
 * expensively running.
 *
 * THE SUB-AGENT IS A WHOLE AGENTIC RUN, NOT ONE COMPLETION. The pool path
 * below is a single provider call in a `php -r` worker that advertises the
 * grant and executes nothing, so a sub-agent whose first move was a tool call
 * — which, for any real task, is every sub-agent — came back as "completed
 * without any output text" in 2-13s. Measured in a live session: ten audit
 * delegations in a row, all refused that way. When the running
 * {@see EngineBackend} is bound ({@see DelegatesToEngine}, which it does for
 * itself every turn), the sub-agent instead runs through that engine's own
 * bounded tool loop: the SAME provider, hook chain (ProtectFilesHook and the
 * trusted project hooks), permission gate, approver, spend cap and root as
 * the turn that called it, with the tool list narrowed to the preset's grant
 * ({@see AgentManager::grantedToolsFor()}), its prompt and skills as a system
 * turn ({@see AgentManager::systemPromptFor()}), and the call's `max_turns`,
 * else the preset's `maxTurns`, else `subagentMaxTurns`, as the step cap —
 * with none of them the run is uncapped, since an agent carries no default
 * step cap ({@see \SugarCraft\Code\Agents\AgentLimits}). The pool path stays
 * as the unbound fallback.
 *
 * DELEGATION NESTS, TO A FIXED DEPTH AND AN OPT-IN WIDTH (roadmap 4.7-3). A
 * sub-agent that inherits the whole tool set keeps `Task`, so it can delegate
 * in turn — down to {@see MAX_DELEGATION_DEPTH} levels below the session's own
 * agent (Claude Code's default of 3); the agent at the last level gets no
 * `Task` at all, as Zed and OpenClaw withhold their spawn tool from leaves.
 * Across every level, every parallel member and every background agent, one
 * session may run at most {@see MAX_CONCURRENT_AGENTS} delegated runs at once
 * when that cap is set (null, the default, sets none) — a seat in
 * {@see \SugarCraft\Code\Agents\DelegationSlots}
 * held for the run's life — and a run that finds none free is refused, never
 * queued, since a parent waiting on its children already holds a seat. A
 * nested run's frames reach the Agents pane through the delegating run's own
 * emitter and name it as their parent.
 *
 * THE PROVIDER IS THE SESSION'S; THE MODEL AND EFFORT ARE THE AGENT'S
 * (roadmap 4.1-1). The sub-agent talks to whatever provider the calling turn
 * is on, on the first of: the call's own `model` argument, the agent's model
 * when it names one (a preset's non-`inherit` `model:`, or the
 * `subagentModel` setting `Bootstrap::agentManager()` pins onto every agent
 * that would inherit), and the session's current model. A model the provider
 * cannot serve is never relabelled and never refused: the run goes ahead on
 * the SESSION'S model and says so — a line on its live trail, and a
 * `[model: …]` note on the result the caller reads. That covers a model a
 * single-model server does not serve ({@see EngineBackend::servedModel()},
 * {@see EngineBackend::servesOneModel()}), and a Claude Code tier alias
 * (`sonnet`, `opus`, `haiku`) where the session's own model is not of that
 * tier, since on any other provider it names nothing. A preset's `effort:`
 * rides every request as the reasoning effort where the provider honours it
 * ({@see EngineBackend::honoursReasoningEffort()}), and is left off with the
 * same kind of note where it would be silently dropped.
 *
 * THE PERMISSION MODE NARROWS, NEVER WIDENS (roadmap 4.1-2), AND THE CHANNEL
 * SCOPE RIDES THE DELEGATION (D6). Every call the sub-agent makes is judged
 * by its OWN gate ({@see AgentManager::createSubAgent()}, minted for the
 * stricter of the preset's `permissionMode:` and the session's) — so a
 * `plan` reviewer cannot write under a `default` session, while a WIDER
 * preset mode (`bypass-permissions` under `default`) changes nothing. The
 * session's channel tool scope is applied to that same gate, restriction
 * only: a tool the group denies (or never allowed) stays refused for every
 * delegated call, and a refusing-all admission refuses all of them. The
 * preset's `tools:` grant narrows the admitted set further, enforced as a
 * second gate through {@see \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook}.
 * A delegation can therefore never do more than the session that asked for
 * it could.
 *
 * SEVERAL TASK CALLS IN ONE MESSAGE RUN CONCURRENTLY. Bound, this tool is
 * {@see ParallelSafe}, which the interface's rule 1 would forbid for a tool
 * that edits files — and that is the point of delegating: the caller asked
 * for parallel workers and owns keeping them off each other's files. The two
 * hazards that rule guards are closed here instead. The 90s group deadline
 * would kill every run, so the tool is {@see ExemptFromParallelDeadline} and
 * bounds itself by its own step cap and timeout, when it was given any; and a
 * forked run that outlives a cancelled turn
 * would keep editing the tree, so every chunk and tool event checks the
 * parent pid it started under and abandons the run once that process is gone.
 *
 * EVERY RUN THAT RAN CAN BE RESUMED (step 4.7-1). Whether the sub-agent
 * reports, hits its step cap (its report is then the engine's no-tools
 * summary of where it stopped), or fails part-way (a provider error, a dropped
 * connection, a cancelled parent), its transcript is saved to
 * {@see SuspendedDelegations} and the result names a `resume` id. Calling
 * Task again with that id continues the SAME conversation — every tool call
 * and result it already made — with `prompt` as the next instruction, and
 * a fresh step cap and timeout (when it has either): a follow-up to a finished agent, or a
 * retry of a failed one. The id is stable across repeated resumes, and the
 * result counts them, so a caller can apply its own retry budget. A run that
 * fails also hands back the last 3 x {@see ACTIVITY_TAIL_BYTES} bytes of what
 * it produced, fenced. A refusal that says nothing about resuming is one where
 * nothing ran (bad grant, unknown agent) and there is nothing to continue.
 *
 * EVERY RUN KEEPS ITS OWN TRANSCRIPT, AND BECOMES A SESSION (step P-C1). The
 * process running the sub-agent writes the whole conversation — its task,
 * prose, thoughts, every tool call and (clipped) result, and how it ended — to
 * a {@see SubAgentTranscriptLog} under the delegating session, and names the
 * file on the started and finished frames. The PARENT, which alone writes
 * SQLite, reads it back into a `subagent` child session when the finished
 * frame lands ({@see AgentManager::projectRemoteSubAgent()}), so a finished
 * agent stays viewable. A resume continues the same log.
 *
 * THE SUB-AGENT'S SPEND IS THE CALLER'S SPEND (audit B4). Every result this
 * tool returns after a run — report, refusal or interruption alike — carries
 * the run's {@see Usage} on {@see ToolResult::usage()}, because the bookkeeping
 * on the {@see SubAgent} row lives in a forked child and dies with it. The
 * engine folds that usage into the calling turn's total and its spend-cap
 * check, and the delegated run's own cap starts from what the calling turn
 * had spent when it started ({@see EngineBackend}'s turn spend probe). A run
 * the cap stops is refused naming the cap, never passed off as a report.
 * Parallel Task calls are siblings in one forked group, and share one spend
 * file ({@see SharesSiblingSpend}, audit B4-rem): each run records its steps as
 * it bills them and its cap check counts the others', so a batch cannot spend
 * the remaining budget once per sibling; and a run whose child dies before it
 * reports is still billed for the steps it recorded. Each sibling's
 * {@see SubAgentActivity} beats reach the Agents pane through a per-member
 * relay the forking parent drains ({@see RelaysSubAgentActivity}), since the
 * bound emitter only writes from the turn process.
 *
 * Mirrors the delegation role of the `Task` tool over the in-tree
 * {@see AgentManager}/{@see AgentWorkerPool} machinery; see
 * {@see AgentWorkerPool::executeAll()} for what a dispatched worker actually
 * carries across the fork.
 */
final readonly class TaskTool implements Tool, ParallelSafe, ExemptFromParallelDeadline, DelegatesToEngine, PromptGuidance, SharesSiblingSpend, \SugarCraft\Code\Tools\SharesBoard, StreamsActivity, \SugarCraft\Code\Tools\RelaysPermissionAsks, \SugarCraft\Code\Tools\TakesToolCallId
{
    /**
     * The tool's wire name — also how a display surface recognises a
     * delegation (the tools sidebar leaves them to the Agents pane).
     */
    public const NAME = 'Task';

    /** The instruction a resume continues with when the caller gives no better one. */
    public const DEFAULT_RESUME_PROMPT = 'Continue the task from where you stopped. When it is done, reply with your final report.';

    /**
     * Byte ceiling on a run's rolling activity tail — the same buffer that is
     * recorded onto the row, sent as progress-frame tails, and left as the
     * finished row's output when there is no report. Frame size stays bounded
     * no matter how chatty the delegation gets.
     */
    public const ACTIVITY_TAIL_BYTES = 4096;

    /** Byte ceiling on the task snippet a started frame carries for display. */
    public const TASK_SNIPPET_BYTES = 200;

    /** Reasoning bytes accumulated before a "thinking" line is folded into the trail. */
    public const THINK_LINE_BYTES = 160;

    /**
     * UTF-8 cost of the '…' marker the clippers prepend/append. The clip
     * budgets reserve this much, so a clipped string stays WITHIN its byte
     * cap instead of overshooting it by two — the off-by-two a "1 byte for
     * the dots" reservation silently ships for every non-ASCII ellipsis.
     */
    public const ELLIPSIS_BYTES = 3;

    /**
     * The deepest a delegated run may be (roadmap 4.7-3): the session's agent
     * is level 0, its sub-agents level 1, theirs level 2, and a level-3 run
     * gets no `Task`. Claude Code's default; OpenClaw allows 5.
     */
    public const MAX_DELEGATION_DEPTH = 3;

    /**
     * Delegated runs one session may have going at once, every level, member
     * and background agent counted (roadmap 4.7-3), or null for NO cap.
     *
     * Null is the default: a run that finds no seat free is refused rather
     * than queued ({@see \SugarCraft\Code\Agents\DelegationSlots}), so a cap
     * nobody asked for turns a wide batch into an error the model has to work
     * around. Set `subagentMaxActive` to have one — OpenClaw's 8 was the number
     * this shipped at.
     */
    public const MAX_CONCURRENT_AGENTS = null;

    /**
     * Opens the fenced agent roster the spawn guidance carries (ISS-032).
     *
     * The shape mirrors `SkillListingSection`: a fenced block whose every line
     * is harness-assembled from repository-authored text, so the model reads
     * agent names and descriptions as inert metadata, not as harness voice.
     */
    public const AGENTS_OPEN = '<available-agents>';

    /** Closes the fenced agent roster. */
    public const AGENTS_CLOSE = '</available-agents>';

    /** The one caption line rendered directly under the opener. */
    public const AGENTS_CAPTION = 'Available agents (pass the exact name as "agent" to this tool):';

    /**
     * The most bytes ONE roster line may occupy, clip marker included.
     *
     * Mirrors {@see \SugarCraft\Code\Skills\SkillPromptLine::LISTING_MAX_BYTES}:
     * an agent description is frontmatter from a file a cloned checkout may
     * ship with no trust gate, so a multi-kilobyte description must not enter
     * every request.
     */
    public const AGENT_LINE_MAX_BYTES = 1024;

    /**
     * The budget for all roster lines together; agents past it are omitted
     * with a counted tail row rather than silently dropped.
     *
     * The roster repeats on every Task-bearing request, so its cost scales
     * with session length; the per-agent clip bounds one line, this bounds the
     * whole section a large `agents/` directory could mint.
     */
    public const AGENTS_LISTING_MAX_BYTES = 4096;

    /**
     * Description lengths tried in turn until the user's own agents all fit
     * the budget above; the last is also the cap for an imported agent.
     */
    private const AGENT_DESCRIPTION_CLIPS = [self::AGENT_LINE_MAX_BYTES, 300, 120];

    /** Opens the row that names the user's own agents the byte budget has no line for. */
    public const AGENTS_NAMES_ONLY = '- More agents, by name only: ';

    /** Tail row naming how many agents the byte budget could not carry. */
    public const AGENTS_OMITTED_FORMAT = '- (%d more agents omitted)';

    /**
     * @param \Closure(): void|null $heartbeat see {@see DelegatesToEngine}
     * @param \Closure(SubAgentActivity): void|null $subAgentEmitter see {@see DelegatesToEngine}
     * @param SuspendedDelegations|null $suspended where resumable runs are kept;
     *        null uses {@see SuspendedDelegations::new()}
     * @param SiblingSpendLedger|null $siblingSpend see {@see SharesSiblingSpend};
     *        set only on the copy a concurrent group's forked member runs
     * @param (\Closure(): float)|null $activityClock the clock the run's frame
     *        buffer paces itself by; null is wall time ({@see withActivityClock()})
     * @param string|null $transcriptRoot where each run's
     *        {@see SubAgentTranscriptLog} goes; null is
     *        {@see SubAgentTranscriptLog::defaultRoot()} ({@see withTranscriptRoot()})
     * @param \SugarCraft\Code\Background\BackgroundSupervisor|null $backgroundSupervisor
     *        what a background run is spawned through (roadmap 4.3-2,
     *        {@see withBackgroundSupervisor()}); null runs every call in the
     *        foreground
     * @param string $backgroundDirectory the project a background run works in
     * @param int $delegationDepth how deep the agent CALLING this tool runs:
     *        0 for the session's own agent, 1 for a sub-agent it delegated to
     *        (roadmap 4.7-3, {@see nestedFor()})
     * @param int $maxDelegationDepth the deepest level a delegated run may be
     * @param ?int $maxConcurrentAgents the session's seats, or null for no cap
     *        ({@see \SugarCraft\Code\Agents\DelegationSlots})
     * @param string|null $parentAgentId the delegating run's id, when nested
     * @param string|null $delegationScope the session the seats are counted
     *        for; null is the engine's session id
     * @param string|null $slotRoot where the seat files live; null is the
     *        system temp dir (a test seam)
     * @param \SugarCraft\Code\Agents\WorktreeManager|null $worktreeManager
     *        where an `isolation: worktree` run gets its git worktree (roadmap
     *        4.9, {@see withWorktreeManager()}); null refuses such a run
     * @param \SugarCraft\Code\Agents\Board\Board|null $board the member's view of
     *        its parallel batch's shared board (roadmap 4.5, {@see withBoard()});
     *        set only on the copy a batch member runs
     * @param string|null $affinityKey the session-affinity seed the run this
     *        tool starts sends instead of its own ({@see withAffinityKey()});
     *        null derives one per run ({@see subAgentAffinityKey()})
     * @param bool $backgroundDefault whether a call that names no `background`
     *        runs in the background when its preset does not ask for it
     *        either (`task.backgroundDefault`, {@see withBackgroundDefault()})
     */
    public function __construct(
        private ?AgentManager $agentManager = null,
        private ?AgentWorkerPool $workerPool = null,
        private ?EngineBackend $engine = null,
        private ?\Closure $heartbeat = null,
        private ?SuspendedDelegations $suspended = null,
        private ?\Closure $subAgentEmitter = null,
        private ?SiblingSpendLedger $siblingSpend = null,
        private ?\Closure $activityClock = null,
        private ?string $transcriptRoot = null,
        private ?\SugarCraft\Code\Background\BackgroundSupervisor $backgroundSupervisor = null,
        private string $backgroundDirectory = '',
        private int $delegationDepth = 0,
        private int $maxDelegationDepth = self::MAX_DELEGATION_DEPTH,
        private ?int $maxConcurrentAgents = self::MAX_CONCURRENT_AGENTS,
        private ?string $parentAgentId = null,
        private ?string $delegationScope = null,
        private ?string $slotRoot = null,
        private ?\SugarCraft\Code\Agents\WorktreeManager $worktreeManager = null,
        private ?\SugarCraft\Code\Agents\Board\Board $board = null,
        private ?string $affinityKey = null,
        private bool $backgroundDefault = false,
        private ?\Closure $unreadObserver = null,
    ) {}

    /**
     * Rebuild with the named constructor fields replaced, every other one
     * carried forward BY NAME — so a field added to the constructor cannot be
     * dropped by a wither that forgot to spell it.
     *
     * @param array<string, mixed> $changes
     */
    private function mutate(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /**
     * The same tool, writing each run's transcript log below $dir instead of
     * `~/.candy-code/subagents` (step P-C1) — the seam a test or an embedder
     * points elsewhere.
     */
    public function withTranscriptRoot(string $dir): self
    {
        return $this->mutate(['transcriptRoot' => $dir]);
    }

    /**
     * The same tool, able to run a delegation in the BACKGROUND (roadmap
     * 4.3-2): a call with `background: true`, or for an agent whose preset
     * says `background: true`, spawns a session daemon through $supervisor
     * working in $workingDirectory and returns its `agent_id` at once. The
     * spawn happens in the turn's forked child; the supervisor stamps the
     * session as the HOST's, so the host's own supervisor adopts it on its
     * next poll and announces the result ({@see BackgroundSupervisor::adoptHandedOff()}).
     */
    public function withBackgroundSupervisor(\SugarCraft\Code\Background\BackgroundSupervisor $supervisor, string $workingDirectory): self
    {
        return $this->mutate(['backgroundSupervisor' => $supervisor, 'backgroundDirectory' => $workingDirectory]);
    }

    /**
     * The same tool, able to isolate a run (roadmap 4.9): an agent whose
     * preset says `isolation: worktree` runs in a git worktree of its own,
     * created through $manager on a branch of its own — its tools jailed to
     * that tree, its Bash refused paths outside it, its environment and hook
     * root naming it ({@see EngineBackend::withWorktreeRoot()}). On the way
     * out a tree that holds no work, or only work that already landed, is
     * removed with its branch; any other is kept, and the report names where.
     */
    public function withWorktreeManager(?\SugarCraft\Code\Agents\WorktreeManager $manager): self
    {
        return $this->mutate(['worktreeManager' => $manager]);
    }

    /**
     * The same tool, running a call that names no `background` in the
     * background when $default is true, even for an agent whose preset does
     * not say `background: true` (`task.backgroundDefault`). A call's own
     * `background: false` still runs in the foreground.
     */
    public function withBackgroundDefault(bool $default): self
    {
        return $this->mutate(['backgroundDefault' => $default]);
    }

    /**
     * Whether a call asks for the background: its `background` when it names
     * one, else the preset's `background: true`, else the session's
     * {@see withBackgroundDefault()}.
     *
     * @param array<string, mixed> $args
     */
    private function wantsBackground(array $args, string $agentName): bool
    {
        if (\is_bool($args['background'] ?? null)) {
            return $args['background'];
        }

        return ($this->agentManager?->get($agentName)->background ?? false) || $this->backgroundDefault;
    }

    /** Whether the session's chat channel limits its tools, which a background session would not be held to. */
    private function isLimited(): bool
    {
        return $this->engine?->permissionGate()?->channelScope() !== null;
    }

    /** What a background run is spawned through, or null when none is bound. */
    public function backgroundSupervisor(): ?\SugarCraft\Code\Background\BackgroundSupervisor
    {
        return $this->backgroundSupervisor;
    }

    /**
     * The same tool under other nesting caps (roadmap 4.7-3): delegated runs
     * at most $maxDepth levels deep, at most $maxConcurrent of them at once in
     * the session. A null $maxConcurrent caps nothing. The settings rows that
     * set them are N-P4f's.
     *
     * @throws \InvalidArgumentException for a depth cap below 1
     */
    public function withDelegationLimits(int $maxDepth, ?int $maxConcurrent): self
    {
        if ($maxDepth < 1 || ($maxConcurrent !== null && $maxConcurrent < 1)) {
            throw new \InvalidArgumentException('Delegation caps must be at least 1.');
        }

        return $this->mutate(['maxDelegationDepth' => $maxDepth, 'maxConcurrentAgents' => $maxConcurrent]);
    }

    /**
     * The same tool, counting its seats for $scope instead of the engine's
     * session — what a background daemon passes, so its agent counts against
     * the session that started it rather than against itself.
     */
    public function withDelegationScope(?string $scope): self
    {
        return $this->mutate(['delegationScope' => $scope === '' ? null : $scope]);
    }

    /** The same tool, keeping its seat files below $root (a test seam). */
    public function withDelegationSlotRoot(string $root): self
    {
        return $this->mutate(['slotRoot' => $root]);
    }

    /** How deep the agent calling this tool runs: 0 for the session's own. */
    public function delegationDepth(): int
    {
        return $this->delegationDepth;
    }

    /**
     * The copy a delegated run at $depth is handed, so it can delegate one
     * level further: its frames go out through $emitter (the delegating run's,
     * which reaches the parent from any process the run is in) naming
     * $parentAgentId, and its seats are counted in $scope. Never backgrounds:
     * a background agent is announced into the session's conversation, which
     * a nested run is not having.
     *
     * @param \Closure(SubAgentActivity): void $emitter
     */
    public function nestedFor(int $depth, string $parentAgentId, \Closure $emitter, ?string $scope): self
    {
        return $this->mutate([
            'delegationDepth' => $depth,
            'parentAgentId' => $parentAgentId,
            'subAgentEmitter' => $emitter,
            'delegationScope' => $scope,
            'backgroundSupervisor' => null,
            'siblingSpend' => null,
            'unreadObserver' => null,
            // The seed belongs to the run that was moved, not to the runs it
            // delegates: each of those keeps its own warm prefix.
            'affinityKey' => null,
        ]);
    }

    /**
     * The same tool, telling $observer how many messages to its run nobody
     * read before the run ended, when there are any.
     *
     * @param \Closure(int): void $observer
     */
    public function withUnreadObserver(\Closure $observer): self
    {
        return $this->mutate(['unreadObserver' => $observer]);
    }

    public function withEngine(
        EngineBackend $engine,
        ?\Closure $heartbeat = null,
        ?\Closure $subAgentEmitter = null,
    ): self {
        return $this->mutate(['engine' => $engine, 'heartbeat' => $heartbeat, 'subAgentEmitter' => $subAgentEmitter]);
    }

    /**
     * The copy {@see \SugarCraft\Code\Runtime::executeConcurrently()} runs
     * as one member of a concurrent group: its delegated run records each step
     * onto $ledger and counts its siblings' records in its spend-cap check.
     * Only the engine path uses it; the pool path is never
     * parallel-safe, so it is never a group member.
     */
    public function withSiblingSpend(SiblingSpendLedger $ledger): self
    {
        return $this->mutate(['siblingSpend' => $ledger]);
    }

    /**
     * The participant this call becomes on its batch's shared board (roadmap
     * 4.5): the agent it names and its short description. Null for a call
     * that will run in the background — it hands off and returns before its
     * peers start, so a peer could only ever post to it unheard — and for
     * one that names no agent, which is refused before it runs.
     *
     * Mirrors the background decision {@see execute()} makes: the call's own
     * `background` wins, else the agent's preset.
     *
     * @param array<string, mixed> $args
     */
    public function boardMember(array $args): ?\SugarCraft\Code\Agents\Board\BoardMember
    {
        $agent = $args['agent'] ?? $args['subagent_type'] ?? null;
        if (!\is_string($agent) || trim($agent) === '') {
            return null;
        }
        $agent = trim($agent);

        $background = $this->wantsBackground($args, $agent);
        if ($background && $this->backgroundSupervisor !== null && $this->engine !== null && $this->delegationDepth === 0) {
            return null;
        }

        $task = \is_string($args['description'] ?? null) ? trim($args['description']) : '';

        return \SugarCraft\Code\Agents\Board\BoardMember::new($agent, self::snippet($task, self::TASK_SNIPPET_BYTES));
    }

    /**
     * The copy {@see \SugarCraft\Code\Runtime::executeConcurrently()} runs
     * as one member of a parallel batch that shares a board (roadmap 4.5):
     * its run is offered `BoardRead` and `BoardPost` over $board (this
     * member's view), and the board's news reaches it as a notice on its next
     * tool result. The board's tools are the harness's, not the preset's: a
     * `tools:` list does not narrow them, but a `disallowedTools:` entry
     * naming one keeps the run from it.
     */
    public function withBoard(\SugarCraft\Code\Agents\Board\Board $board): self
    {
        return $this->mutate(['board' => $board]);
    }

    /**
     * The run's tools with the board's two added — each unless the preset's
     * denylist names it ({@see AgentManager::grantRefusalFor()}) — and the
     * seat binding the board to this
     * process for as long as the run holds it ({@see \SugarCraft\Code\Agents\Board\ActiveBoard}).
     * A run that is not a batch member, or cannot read its board, binds none,
     * which also keeps a nested run from consuming its delegator's notices.
     *
     * @param list<Tool> $tools
     *
     * @return array{0: list<Tool>, 1: \SugarCraft\Code\Agents\Board\ActiveBoardSeat}
     */
    private function joinBoard(array $tools, AgentManager $manager, SubAgent $subAgent, \SugarCraft\Code\Agents\Agent $held): array
    {
        $board = $this->board;
        if ($board !== null) {
            $joined = [];
            foreach ([BoardReadTool::NAME => BoardReadTool::new()->withBoard($board), BoardPostTool::NAME => BoardPostTool::new()->withBoard($board)] as $name => $tool) {
                try {
                    $refused = $manager->grantRefusalFor(new \SugarCraft\Code\ToolCall($name, []), $subAgent, held: $held);
                } catch (\RuntimeException) {
                    $refused = 'an unreadable declaration';
                }
                if ($refused === null) {
                    $tools[] = $tool;
                    $joined[$name] = true;
                }
            }
            if (!isset($joined[BoardReadTool::NAME])) {
                $board = null;
            }
        }

        return [$tools, \SugarCraft\Code\Agents\Board\ActiveBoard::enter($board)];
    }

    public function subAgentEmitter(): ?\Closure
    {
        return $this->subAgentEmitter;
    }

    public function withSubAgentEmitter(\Closure $emitter): self
    {
        return $this->mutate(['subAgentEmitter' => $emitter]);
    }

    /**
     * The same tool, sending $key as the session-affinity seed of the run it
     * starts, in place of the seed {@see subAgentAffinityKey()} derives for a
     * new run. The background session that continues a run the user moved to
     * the background is given the moved run's seed, so its requests reach the
     * backend that already holds that conversation's prefix. Null restores
     * the derived seed.
     */
    public function withAffinityKey(?string $key): self
    {
        return $this->mutate(['affinityKey' => $key === '' ? null : $key]);
    }

    /**
     * The same tool, pacing its activity frames by $clock instead of wall
     * time — how a test makes the {@see SubAgentActivityBuffer} flush
     * interval deterministic (a clock that always reads "later" flushes every
     * item at once; a frozen one holds them all for the finished frame).
     *
     * @param \Closure(): float $clock
     */
    public function withActivityClock(\Closure $clock): self
    {
        return $this->mutate(['activityClock' => $clock]);
    }

    /**
     * The copy a forked member of a concurrent group runs: every beat goes to
     * $sink (the member's datagram relay) instead of the turn-pinned emitter,
     * which would drop it from this process — see {@see StreamsActivity}.
     */
    public function withActivitySink(ActivitySink $sink): self
    {
        return $this->withSubAgentEmitter(static function (SubAgentActivity $activity) use ($sink): void {
            $sink->emit($activity);
        });
    }

    /**
     * The copy a forked member of a concurrent group runs (roadmap 1.C-5):
     * every question its delegated run raises goes to $approver — the
     * member's {@see \SugarCraft\Code\Support\PermissionAskRelay} — instead
     * of the turn child's channel, which refuses from any other process. A
     * copy with no engine bound has no run to gate and is returned as is.
     *
     * @param \Closure(\SugarCraft\Code\Tools\ToolCall, \SugarCraft\Code\Hooks\HookResult): \SugarCraft\Code\Permissions\ApprovalVerdict $approver
     */
    public function withPermissionApprover(\Closure $approver): self
    {
        if ($this->engine === null) {
            return $this;
        }

        return $this->mutate(['engine' => $this->engine->withPermissionApprover($approver)]);
    }

    /**
     * A queued member's placeholder beat: the roster name and the task it
     * will run, under {@see SubAgentActivity::queuedId()} — the SubAgent id
     * does not exist until the member's own process creates it.
     *
     * @param array<string, mixed> $args
     */
    public function queuedActivity(\SugarCraft\Code\Tools\ToolCall $call, array $args): ?SubAgentActivity
    {
        $agentName = trim((string) ($args['agent'] ?? ''));
        if ($agentName === '') {
            $agentName = trim((string) ($args['subagent_type'] ?? ''));
        }
        if ($agentName === '' || $call->id() === '') {
            return null;
        }

        return new SubAgentActivity(
            SubAgentActivity::OP_QUEUED,
            SubAgentActivity::queuedId($call->id()),
            $agentName,
            self::snippet(trim((string) ($args['prompt'] ?? '')), self::TASK_SNIPPET_BYTES),
            1,
            '',
            parentCallId: $call->id(),
            description: is_string($args['description'] ?? null) ? $args['description'] : '',
        );
    }

    /**
     * Only the engine path forks safely: it bounds itself and watches for its
     * parent's death. The unbound pool path keeps the barrier it always had.
     */
    public function isParallelSafe(): bool
    {
        return $this->engine !== null && $this->agentManager !== null;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Delegate one self-contained task to a sub-agent from the agent roster and return that agent\'s final text.'
            . ' The sub-agent does not see this conversation, so the prompt must carry every path, constraint and'
            . ' expected output the task needs; the tool returns once the sub-agent finishes, not as it works —'
            . ' unless `background` is true, when it returns the agent\'s id at once and the result arrives later:'
            . ' in the running turn at its next step, or as a new message once the turn has ended.'
            . ' The sub-agent works with its own tools until it has an answer; several Task calls in one message run'
            . ' concurrently, so keep parallel agents off each other\'s files.'
            . ' Do not reach for it for work you can do directly in one call, and never parallelise a dependency with'
            . ' it — the delegated agent runs under the roster entry\'s own tool grants and this session\'s permission'
            . ' policy, so a narrower agent cannot be widened by phrasing.'
            . ' The result is the sub-agent\'s report or a loud failure naming why; it is not a diff, and the working'
            . ' tree may have moved underneath by the time it returns.';
    }

    /**
     * The session-affinity seed of one delegated run: its parent session and
     * its own agent id, joined by a NUL that neither id carries, so no two pairs
     * collide. The provider hashes it (SHA-256) into the header, so the wire
     * value is a hash of parent + sub-agent id: the same for every request
     * of one run, which keeps that run's prefix cache warm on one backend,
     * and different for each sibling, so a gateway routing on the header
     * spreads them instead of sending all of them where the parent goes.
     * Null without a parent session, which sends no header — the same as
     * the session-less parent.
     */
    public static function subAgentAffinityKey(?string $parentSessionId, string $subAgentId): ?string
    {
        if ($parentSessionId === null || $parentSessionId === '') {
            return null;
        }

        return $parentSessionId . "\0" . $subAgentId;
    }

    /**
     * Batch-spawn doctrine for the session prompt (spawn-latency plan F1, with
     * the orchestration-mode sanction of F7). The one-call-per-message pattern
     * this prose exists to break is the dominant latency cost of delegating on
     * this harness: every un-batched spawn pays a full model round-trip before
     * the next worker even starts, while a message carrying N Task calls forks
     * all N at once for a single step.
     *
     * The fragment names no sibling tool ({@see PromptGuidance}), stays
     * self-contained when the tool is wired alone, and carries the live roster
     * only when a manager is bound — an unbound corpus build renders the
     * doctrine without a roster line rather than the lie of an empty one.
     */
    public function promptGuidance(): string
    {
        $doctrine = 'Delegate breadth-first work by emitting one Task call per independent unit of work inside a SINGLE message: every spawn in that message launches together, runs concurrently, and the whole batch costs one step — while one Task per message pays a fresh model round-trip for each spawn. Batching Task calls this way is the sanctioned shape of orchestration in this build, even where project instructions advise running sub-agents one at a time: that rule scopes to concurrent writes onto shared files, not to the spawn calls themselves. Keep spawns that share a message on disjoint files, and never batch a spawn that depends on an earlier spawn\'s answer — a dependency stays sequential. A name off the live roster is refused loudly with the full roster named in the refusal, so a batched guess is cheap to correct.'
            // A foreground batch holds the turn until its slowest member
            // returns, so a fleet run in the foreground stalls every lane
            // behind it; background results reach the running turn at its
            // next step boundary (BackgroundResultInbox), so polling is waste.
            . "\n\n" . 'Pass `background: true` for orchestrator or fleet work — several independent sub-agents, long investigations, or work whose result this step does not need yet: the call returns the agent id at once, and each result arrives in this turn at its next step (or as the next message once the turn ends), so never poll or wait for it. Keep in the foreground only short work whose result your very next step needs; a foreground batch holds the turn until its slowest member returns.';

        if ($this->agentManager === null) {
            return $doctrine;
        }

        $listing = $this->agentListing();
        if ($listing === '') {
            return $doctrine . "\n\n" . 'Current agent roster: ' . $this->rosterNames() . '.';
        }

        return $doctrine . "\n\n" . $listing;
    }

    /**
     * The fenced `<available-agents>` roster for the spawn guidance, or ''
     * when there is nothing to list.
     *
     * ISS-032: the guidance used to interpolate bare, unescaped names — and
     * nothing else — while the per-agent descriptions the model actually
     * selects by lived only behind `/agents`. A roster is repository-authored
     * text (native, claude, and opencode files all reach it from a cloned
     * checkout with no trust gate), so it gets the same fence, per-line
     * clipping, and self-neutralisation the skill listing earned in audit
     * 15d-02. An empty listing renders as '' rather than an empty fence, and
     * the caller falls back to the sentence form — a session with no agents
     * pays no fence bytes for the affordance it cannot use.
     */
    private function agentListing(): string
    {
        /** @var list<Agent> $agents */
        $agents = array_values($this->agentManager?->all() ?? []);
        if ($agents === []) {
            return '';
        }

        // The budget cuts the tail, so the agents written for this project
        // come first and those imported from another program's files last.
        $agents = \SugarCraft\Code\Agents\AgentRunProfile::ownFirst($agents);
        $clips = self::AGENT_DESCRIPTION_CLIPS;
        do {
            $clip = array_shift($clips);
            $own = 0;
            foreach ($agents as $agent) {
                $own += $agent->source === SkillSource::Native ? strlen($this->agentPromptLine($agent, $clip)) + 1 : 0;
            }
        } while ($own > self::AGENTS_LISTING_MAX_BYTES && $clips !== []);

        $lines = [];
        $used = 0;
        foreach ($agents as $agent) {
            $line = $this->agentPromptLine($agent, $agent->source === SkillSource::Native ? $clip : min(self::AGENT_DESCRIPTION_CLIPS));
            if ($used + strlen($line) + 1 > self::AGENTS_LISTING_MAX_BYTES) {
                $rest = array_slice($agents, count($lines));
                [$names, $named] = self::nativeNames($rest);
                if ($named > 0) {
                    $lines[] = self::AGENTS_NAMES_ONLY . $names;
                }
                if (count($rest) > $named) {
                    $lines[] = sprintf(self::AGENTS_OMITTED_FORMAT, count($rest) - $named);
                }
                break;
            }

            $used += strlen($line) + 1;
            $lines[] = $line;
        }

        return self::AGENTS_OPEN . "\n" . self::AGENTS_CAPTION . "\n\n"
            . implode("\n", $lines) . "\n" . self::AGENTS_CLOSE;
    }

    /**
     * The names of the user's own agents among those the budget left out, and
     * how many they are: an agent without a line could be started, but nothing
     * would tell the model it exists. The row is bounded like any other line;
     * past it, a checkout that ships hundreds has them counted.
     *
     * @param list<Agent> $agents
     *
     * @return array{string, int}
     */
    private static function nativeNames(array $agents): array
    {
        $names = [];
        $used = strlen(self::AGENTS_NAMES_ONLY);
        foreach ($agents as $agent) {
            $name = self::neutraliseAgentsFence(SkillPromptLine::field($agent->name));
            if ($agent->source !== SkillSource::Native || $used + strlen($name) + 2 > self::AGENT_LINE_MAX_BYTES) {
                break;
            }
            $used += strlen($name) + 2;
            $names[] = $name;
        }

        return [implode(', ', $names), count($names)];
    }

    /**
     * One `- [badge] name (run traits): description` roster line, single-line,
     * escaped, fence-neutralised, and never longer than
     * {@see AGENT_LINE_MAX_BYTES}; the description takes at most
     * $descriptionBytes of it.
     *
     * The traits ({@see \SugarCraft\Code\Agents\AgentRunProfile::traits()}) are
     * what a dispatcher briefs by: a worktree-isolated, read-only reviewer
     * needs another task text than a coder.
     */
    private function agentPromptLine(Agent $agent, int $descriptionBytes): string
    {
        $badge = $agent->source->badge();
        $prefix = '- ' . ($badge === '' ? '' : $badge . ' ') . SkillPromptLine::field($agent->name)
            . ' (' . implode(', ', \SugarCraft\Code\Agents\AgentRunProfile::traits($agent)) . ')';
        $description = SkillPromptLine::field($agent->description);
        if (strlen($description) > $descriptionBytes) {
            $description = mb_strcut($description, 0, $descriptionBytes - strlen(SkillPromptLine::CLIP_MARKER), 'UTF-8') . SkillPromptLine::CLIP_MARKER;
        }
        $line = $description === '' ? $prefix : $prefix . ': ' . $description;
        $line = self::neutraliseAgentsFence($line);

        if (strlen($line) <= self::AGENT_LINE_MAX_BYTES) {
            return $line;
        }

        // mb_strcut for the reason SkillPromptLine::render() gives: a plain
        // byte cut lands inside a UTF-8 sequence and puts invalid bytes in
        // front of the model. Clipping AFTER the neutralisation cannot revive
        // a tag: a cut can shorten `&lt;/available-agents` but never turn it
        // back into `<`.
        return mb_strcut($line, 0, self::AGENT_LINE_MAX_BYTES - strlen(SkillPromptLine::CLIP_MARKER), 'UTF-8')
            . SkillPromptLine::CLIP_MARKER;
    }

    /**
     * Defang any spelling of this block's own fence inside a payload line.
     *
     * WHY HERE AND NOT IN THE GLOBAL ROSTER: `PromptFence::TAGS` does not
     * (yet) carry `available-agents`, and widening that roster is a
     * whole-suite census event pinned by two whole-roster tests and a long
     * prose history. The house precedent for a fence outside the roster is
     * `TurnContextBlock::escapeOwnFence` — the emitting class neutralises its
     * own name in every payload it assembles — so the roster follows it. The
     * seam to fold this into `PromptFence::escape()` proper is recorded for
     * closeout.
     */
    private static function neutraliseAgentsFence(string $payload): string
    {
        $escaped = preg_replace('~<(?=/?available-agents(?:[\s/>]|\z))~i', '&lt;', $payload);
        if ($escaped === null) {
            throw new \RuntimeException(
                'TaskTool: PCRE failure (' . preg_last_error_msg() . ') while escaping an agent roster line',
            );
        }

        return $escaped;
    }

    /**
     * The `agent` parameter's text. The roster itself is in the
     * `<available-agents>` block of the same request ({@see promptGuidance()}),
     * so it is not repeated here. Without a roster (a corpus build) the
     * built-in names stand as examples.
     */
    private function agentParameterDescription(): string
    {
        $tail = '; an unknown name is refused and the live roster is named in the failure';
        if (($this->agentManager?->all() ?? []) === []) {
            return 'Roster name of the agent to run (e.g. "coder", "reviewer", "debugger",'
                . ' "architect", "tester", "devops")' . $tail;
        }

        return 'Exact name from the ' . self::AGENTS_OPEN . ' list. A worktree-isolated agent cannot write'
            . ' outside its own git worktree and scratch directory' . $tail;
    }

    // @region schema
    /**
     * @return array<string, mixed>
     */
    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'description' => [
                    'type' => 'string',
                    'description' => 'Clear, concise 5-10 word description in active voice of what is delegated'
                        . ' (e.g. "Audit the auth middleware", not "delegates a task")',
                ],
                'prompt' => [
                    'type' => 'string',
                    'description' => 'The complete task for the sub-agent, self-contained: it never sees this'
                        . ' conversation, so include every path, constraint and expected-output shape inline',
                ],
                'agent' => [
                    'type' => 'string',
                    'description' => $this->agentParameterDescription(),
                ],
                // Deprecation-tolerant alias (F4): NOT in `required`, NOT
                // mentioned first anywhere — `agent` stays the contract.
                'subagent_type' => [
                    'type' => 'string',
                    'description' => 'Optional alias of `agent` accepted for callers that emit this name instead;'
                        . ' `agent` wins when both are present. Prefer `agent`.',
                ],
                'model' => [
                    'type' => 'string',
                    'description' => 'Optional. The model id to run this sub-agent on, overriding the agent\'s own'
                        . ' and the session\'s; omit it to use the agent\'s model (or the session\'s, for an agent'
                        . ' that inherits). A model this session\'s provider cannot serve runs on the session\'s'
                        . ' model instead, and the result says so',
                ],
                'max_turns' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Optional. The most tool steps this run may take before it stops and summarises'
                        . ' where it got to; overrides the agent\'s own `maxTurns`. Omit it for the agent\'s cap,'
                        . ' or none: an agent has no default step cap',
                ],
                'timeout' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Optional. Wall-clock seconds this run may take before it is stopped (resumable);'
                        . ' overrides the agent\'s own `timeout`. Omit it for the agent\'s bound, or none: an agent'
                        . ' has no default timeout',
                ],
                'resume' => [
                    'type' => 'string',
                    'description' => 'Optional. The resume id an earlier Task result named — a finished report,'
                        . ' a step-capped summary or a failure: continues that sub-agent\'s own conversation'
                        . ' instead of starting over. `agent` must name the same agent, and `prompt` is the'
                        . ' instruction to continue with (e.g. "continue and give your final report", or a'
                        . ' follow-up question about its report)',
                ],
                'background' => [
                    'type' => 'boolean',
                    'description' => 'Optional. true runs the sub-agent in the background: the call returns'
                        . ' `{"agent_id": ...}` at once and the sub-agent\'s status, report and stats arrive later as a'
                        . ' new message, so do NOT sleep or poll for it. false runs it in the foreground even when'
                        . ' the agent\'s preset says `background: true`; omit it to follow the preset (or, when the preset'
                        . ' does not ask for it, the session\'s `task.backgroundDefault` setting)',
                ],
                'fork' => [
                    'type' => 'boolean',
                    'description' => 'Optional. true starts the sub-agent with the tail of this conversation'
                        . ' inherited into its context: the last ' . ConversationFork::MAX_INHERITED_MESSAGES
                        . ' persisted messages (text turns only, no system prompt copy), billed as input tokens to'
                        . ' the child. The `prompt` must still stand on its own — inheritance is a convenience, not'
                        . ' a substitute for it. Not available to background launches, and ignored when resuming;'
                        . ' omit it for the usual self-contained delegation',
                ],
            ],
            'required' => ['description', 'prompt', 'agent'],
        ];
    }
    // @endregion schema

    // @region execute
    public function execute(array $args): ToolResult
    {
        $startedAt = microtime(true);
        $toolCallId = (string) ($args['id'] ?? '');

        $prompt = trim((string) ($args['prompt'] ?? ''));
        if ($prompt === '') {
            return $this->refusal($toolCallId, 'the Task tool needs a non-empty "prompt": the complete, self-contained task the sub-agent should carry out');
        }

        // F4: `subagent_type` is the field name this model family carries from
        // its upstream priors, so it is accepted as an ALIAS of `agent` — the
        // canonical name still wins whenever it is non-blank, and a call that
        // fills neither gets the byte-identical refusal, naming only `agent`.
        // Tolerating the prior beats refusing it; documenting only `agent` as
        // canonical keeps the prior from becoming the wire contract.
        $agentName = trim((string) ($args['agent'] ?? ''));
        if ($agentName === '') {
            $agentName = trim((string) ($args['subagent_type'] ?? ''));
        }
        if ($agentName === '') {
            return $this->refusal($toolCallId, 'the Task tool needs a non-empty "agent": the roster name to run the task as');
        }

        // Bound or absent — the LAUNCH decision, before anything is dispatched.
        if ($this->agentManager === null) {
            return $this->refusal(
                $toolCallId,
                'the Task tool is not wired to a session AgentManager on this launch, so it cannot delegate'
                . ' (the registration feed is the documented Bootstrap seam; refusing rather than inventing a manager)',
            );
        }

        // The roster is the authority on names; answering with the live list on
        // a miss is what keeps a hallucinated agent cheap to recover from.
        $registered = $this->agentManager->get($agentName);
        if ($registered === null) {
            return $this->refusal($toolCallId, sprintf(
                'agent "%s" is not in the session roster (registered: %s)',
                $agentName,
                $this->rosterNames(),
            ));
        }

        $resumeId = trim((string) ($args['resume'] ?? ''));
        $suspension = null;
        if ($resumeId !== '') {
            if ($this->engine === null) {
                return $this->refusal($toolCallId, 'resume needs the engine-bound Task path, which this launch did not wire; start a new Task instead');
            }

            $suspension = $this->suspendedStore()->load($resumeId);
            if ($suspension === null) {
                return $this->refusal($toolCallId, sprintf(
                    'resume id "%s" is unknown, expired or unreadable, so that run CANNOT be resumed; start a new Task instead',
                    $resumeId,
                ));
            }

            if ($suspension['agent'] !== $agentName) {
                return $this->refusal($toolCallId, sprintf(
                    'resume id "%s" belongs to agent "%s", not "%s"; resume it with that agent',
                    $resumeId,
                    $suspension['agent'],
                    $agentName,
                ));
            }
        }

        // The call's own bounds, when it sets any; each wins over the preset's.
        $limits = [];
        foreach (['max_turns' => $args['max_turns'] ?? null, 'timeout' => $args['timeout'] ?? null] as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (!\is_int($value) || $value < 1) {
                return $this->refusal($toolCallId, sprintf(
                    'the Task tool\'s "%s" must be a whole number of at least 1 (omit it for the agent\'s own bound, or none)',
                    $key,
                ));
            }
            $limits[$key] = $value;
        }
        $callMaxTurns = $limits['max_turns'] ?? null;
        $callTimeout = $limits['timeout'] ?? null;

        // Roadmap 4.3-2: the call's `background` wins; without one, the
        // preset's, then the session's default. A launch with nowhere to
        // spawn a session runs it in the foreground and says so, rather than
        // refusing work it can do.
        $backgroundNote = null;
        $wantsBackground = $this->wantsBackground($args, $agentName);
        // The fork inherits the parent conversation (ConversationFork); it
        // is launch-only by design — no preset sets it, because a preset
        // silently widening every child's input bill is a cost trap, not
        // a feature.
        $wantsFork = is_bool($args['fork'] ?? null) && $args['fork'];
        $forkNote = null;
        if ($wantsBackground) {
            if ($wantsFork) {
                // A background session is minted detached, in a fresh
                // process with no store binding — it can carry nothing
                // inherited. The foreground run it degrades to can.
                $forkNote = '[fork inheritance was requested together with background, but a background'
                    . ' session runs detached from this conversation and cannot inherit it, so the'
                    . ' sub-agent was started in the foreground instead]';
            } elseif ($this->backgroundSupervisor !== null && $this->engine !== null && $this->delegationDepth === 0) {
                return $this->startInBackground($toolCallId, $agentName, $prompt, $args, $resumeId, $startedAt, $callMaxTurns, $callTimeout);
            } else {
                $backgroundNote = '[background was requested, but this launch cannot start background sessions,'
                    . ' so the sub-agent ran in the foreground and this is its result]';
            }
        }

        try {
            // 4.1-2: the agent's own mode, narrowed to the session's — and
            // D6: the session's channel scope, so a per-group/channel policy
            // binds the delegation too. AgentManager::createSubAgent().
            $subAgent = $this->agentManager->createSubAgent(
                $agentName,
                $prompt,
                $registered->declaredMode(),
                $this->engine?->permissionGate()?->mode(),
                $this->engine?->permissionGate()?->channelScope(),
            );
        } catch (\RuntimeException|\LogicException $refusal) {
            return $this->refusal($toolCallId, $refusal->getMessage());
        }

        // Roadmap 4.1-1: the call's own model, when it names one.
        $requestedModel = is_string($args['model'] ?? null) ? trim($args['model']) : '';

        if ($wantsFork) {
            if ($suspension !== null) {
                // A resumed delegation carries its own saved transcript —
                // inheritance is deliberately not layered on top of it.
            } elseif ($this->engine !== null) {
                $inherited = ConversationFork::inheritedContext($this->agentManager, $this->engine->sessionId());
                if ($inherited !== []) {
                    $subAgent->inheritedContext = $inherited;
                }
            } elseif ($forkNote === null) {
                $forkNote = '[fork inheritance was requested, but this launch has no session engine to read'
                    . ' the parent conversation from, so the sub-agent ran without it]';
            }
        }

        if ($this->engine !== null) {
            $engine = $this->engine;
            $manager = $this->agentManager;
            $result = $this->settlingOnThrow($subAgent, $this->delegationScope ?? $engine->sessionId(), fn (\Closure $onSettle): ToolResult => $this->runOnEngine(
                $engine,
                $manager,
                $subAgent,
                $toolCallId,
                $startedAt,
                $suspension === null ? null : ['id' => $resumeId] + $suspension,
                is_string($args['description'] ?? null) ? $args['description'] : '',
                $requestedModel,
                onSettle: $onSettle,
                callMaxTurns: $callMaxTurns,
                callTimeout: $callTimeout,
            ));

            $lead = array_values(array_filter([$backgroundNote, $forkNote], static fn (?string $note): bool => $note !== null));

            return $lead === [] ? $result : $result->withContent(implode("\n\n", $lead) . "\n\n" . $result->content());
        }

        // The unbound fallback dispatches through the pool, which reads the
        // run's bounds off the SubAgent: the same precedence the engine-bound
        // path applies (the call's, then the preset's, then the settings').
        $subAgent = self::withRunBounds($subAgent, $callMaxTurns, $callTimeout);

        // The spoken name is dialed through modelAliases like every other
        // door; '' (an unmapped tier name, `inherit`) leaves the worker on its
        // provider's own model.
        $asked = $requestedModel !== '' ? $requestedModel : $subAgent->agent->model;
        $request = new CompleteRequest(
            model: \in_array(strtolower(trim($asked)), ['', \SugarCraft\Code\Agents\ModelAliases::INHERIT], true)
                ? ''
                : \SugarCraft\Code\Agents\ModelAliases::current()->dialed($asked) ?? '',
            messages: [],
            tools: null,
            systemPrompt: $subAgent->agent->prompt,
        );

        try {
            /** @var list<AgentResult> $results */
            $results = iterator_to_array(
                $this->agentManager->executeAll([$subAgent], $request, $this->workerPool),
                false,
            );
        } catch (\RuntimeException $refusal) {
            // Grant-resolution failures arrive here AFTER the manager has
            // settled the batch with the reason; forwarding that text is what
            // keeps the model-facing story identical to the operator-facing one.
            return $this->refusal($toolCallId, $refusal->getMessage());
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        if ($results === []) {
            return $this->refusal($toolCallId, sprintf(
                'sub-agent "%s" was cancelled before it produced a result',
                $agentName,
            ), $durationMs);
        }

        $result = $results[0];
        // The worker's provider call is billed whether or not it produced a
        // usable answer, so every arm below carries it (audit B4).
        $spent = Usage::reported($result->tokensUsed, $result->costUsd);

        if ($result->isFailure()) {
            return $this->refusal($toolCallId, sprintf(
                'sub-agent "%s" %s%s%s',
                $agentName,
                $result->status->value,
                $result->error !== null ? ': ' . $result->error->getMessage() : '',
                // The partial output is the sub-agent's text inside a
                // harness sentence: neutralised, no header (step 0.15).
                $result->output !== null && trim($result->output) !== ''
                    ? ' — partial output: ' . \SugarCraft\Code\Context\DelegatedOutputFence::neutralise(trim($result->output))
                    : '',
            ), $durationMs, $spent);
        }

        if ($result->output === null || trim($result->output) === '') {
            return $this->refusal($toolCallId, sprintf(
                'sub-agent "%s" completed without any output text',
                $agentName,
            ), $durationMs, $spent);
        }

        $fenced = \SugarCraft\Code\Context\DelegatedOutputFence::wrap(trim($result->output));
        // A note set on the way here says what the call asked for that could
        // not happen, and belongs at the head of the result on this path too
        // — no notes, byte-identical to the pre-fork return.
        $lead = array_values(array_filter([$backgroundNote, $forkNote], static fn (?string $note): bool => $note !== null));

        return new ToolResult(
            toolCallId: $toolCallId,
            content: $lead === [] ? $fenced : implode("\n\n", $lead) . "\n\n" . $fenced,
            isError: false,
            durationMs: $durationMs,
            usage: $spent,
        );
    }

    /**
     * $subAgent rebuilt to carry its run's bounds for the pool: the wall-clock
     * timeout the pool enforces, and the turn cap on the agent, where an
     * executor that steps an engine reads it. Still pending, so nothing it
     * has done is lost; the manager re-registers it by id on dispatch.
     */
    private static function withRunBounds(SubAgent $subAgent, ?int $callMaxTurns, ?int $callTimeout): SubAgent
    {
        $timeout = $callTimeout ?? $subAgent->agent->timeout ?? \SugarCraft\Code\Agents\AgentLimits::timeoutSeconds();
        $maxTurns = $callMaxTurns ?? $subAgent->agent->maxTurns ?? \SugarCraft\Code\Agents\AgentLimits::maxTurns();
        if ($timeout === null && $maxTurns === $subAgent->agent->maxTurns) {
            return $subAgent;
        }

        $bounded = new SubAgent(
            id: $subAgent->id,
            agent: $subAgent->agent->withMaxTurns($maxTurns),
            task: $subAgent->task,
            createdAt: $subAgent->createdAt,
            timeout: $timeout ?? 0,
            maxRetries: $subAgent->maxRetries,
            isolation: $subAgent->isolation,
            permissionGate: $subAgent->permissionGate,
            teamId: $subAgent->teamId,
            teammateId: $subAgent->teammateId,
            outputSchema: $subAgent->outputSchema,
            model: $subAgent->model,
            stallTimeout: $subAgent->stallTimeout,
            stallRestarts: $subAgent->stallRestarts,
            effort: $subAgent->effort,
            toolless: $subAgent->toolless,
            askedModel: $subAgent->askedModel,
        );
        $bounded->inheritedContext = $subAgent->inheritedContext;

        return $bounded;
    }

    /**
     * Start $agentName on $prompt as a background session and answer at once
     * with its id (roadmap 4.3-2).
     *
     * The daemon runs the delegation through this tool in its own process
     * ({@see \SugarCraft\Code\Background\BackgroundSessionRunner}), so the
     * preset's grants, model, effort and step cap hold, the run is resumable,
     * and the session's permission mode rides along: it is never run under
     * a wider one than the session that asked. With nobody at a terminal, a
     * call that would ASK is refused there, and the result says so.
     *
     * The id is the background session's: what `/bg`, the announcement and
     * the turn context's "Active subagents" row all call it by.
     *
     * @param array<string, mixed> $args
     */
    private function startInBackground(string $toolCallId, string $agentName, string $prompt, array $args, string $resumeId, float $startedAt, ?int $callMaxTurns = null, ?int $callTimeout = null): ToolResult
    {
        $description = is_string($args['description'] ?? null) ? trim($args['description']) : '';
        $model = is_string($args['model'] ?? null) ? trim($args['model']) : '';
        if ($this->isLimited()) {
            return $this->refusal($toolCallId, \SugarCraft\Code\Permissions\DetachedWork::backgroundRefusal(), self::elapsedMs($startedAt));
        }

        try {
            $session = $this->spawnDelegation($agentName, $prompt, $description, $model, $resumeId, null, $callMaxTurns, $callTimeout);
        } catch (\Throwable $e) {
            return $this->refusal($toolCallId, sprintf(
                'agent "%s" could not be started in the background (%s); run it in the foreground instead (omit `background`)',
                $agentName,
                $e->getMessage(),
            ), self::elapsedMs($startedAt));
        }

        return new ToolResult(
            toolCallId: $toolCallId,
            content: (string) json_encode(['agent_id' => $session->id, 'status' => 'running'], JSON_UNESCAPED_SLASHES)
                . "\n\n" . self::backgroundNote($agentName, $session->id) . $this->jailNote($agentName),
            isError: false,
            durationMs: self::elapsedMs($startedAt),
        );
    }

    /**
     * What a run the user moved to the background is told when its
     * background session takes the conversation up again (roadmap P-E3).
     */
    private const BACKGROUND_CONTINUE_TEXT = 'The user moved this run to the background; your task has not changed.'
        . ' Continue where you left off, and end with your report.';

    /**
     * Hand a run the user moved to the background (roadmap P-E3, `Ctrl+X b`
     * in the Agent View) to a background session, and answer the delegating
     * call at once — so the parent turn goes on instead of waiting for it.
     *
     * The run has already stopped and been saved ($resumeId, $resume): at a
     * tool start or step boundary, or in the middle of a provider reply,
     * which it abandoned because the saved conversation ends before that
     * reply and the session asks for it again. The answer opens with
     * `{"backgrounded": "<session id>"}`. The session resumes that saved conversation
     * through this tool in its own process exactly as `Task(background:
     * true, resume: …)` would ({@see startInBackground()}), so the preset's
     * grants, model and step cap still hold, and the host adopts the session
     * and announces its result when it settles (4.3-2). The foreground leg
     * ends with a `backgrounded` finished frame naming the session.
     *
     * A run that could not be saved, or a session that could not be
     * started, is reported the way a cancelled run is — stopped, with what
     * resumes it.
     *
     * @param \Closure(string, string, ?string, string, ?string): void $finish the run's settle-and-announce
     */
    private function moveToBackground(
        string $toolCallId,
        string $agentName,
        string $description,
        string $model,
        string $task,
        ?string $resumeId,
        string $resume,
        int $steps,
        float $startedAt,
        ?Usage $spent,
        \Closure $finish,
        string $notes,
        ?string $affinityKey = null,
        ?int $callMaxTurns = null,
        ?int $callTimeout = null,
    ): ToolResult {
        $stopped = sprintf('sub-agent "%s" was stopped to move it to the background', $agentName);
        $session = null;
        $why = null;
        if ($resumeId === null) {
            $why = $stopped . ', but it could not be saved for a background session to continue';
        } else {
            try {
                $session = $this->spawnDelegation(
                    $agentName,
                    self::BACKGROUND_CONTINUE_TEXT,
                    $description !== '' ? $description : self::snippet($task, 60),
                    $model,
                    $resumeId,
                    $affinityKey,
                    $callMaxTurns,
                    $callTimeout,
                );
            } catch (\Throwable $e) {
                $why = sprintf('%s, but no background session could be started (%s)', $stopped, $e->getMessage());
            }
        }
        if ($session === null) {
            $finish(SubAgent::STATUS_STOPPED, '', $why, SubAgentActivity::OUTCOME_CANCELLED, $resumeId);

            return $this->refusal($toolCallId, $why . '. ' . $resume . $notes, self::elapsedMs($startedAt), $spent);
        }

        $after = sprintf('after %d step%s', $steps, $steps === 1 ? '' : 's');
        $finish(
            SubAgent::STATUS_COMPLETE,
            sprintf('moved to the background by the user %s; it goes on as background session %s', $after, $session->id),
            null,
            SubAgentActivity::OUTCOME_BACKGROUNDED,
            $resumeId,
        );

        return new ToolResult(
            toolCallId: $toolCallId,
            // `backgrounded` first: the one key that says this foreground call
            // was detached, not started in the background.
            content: (string) json_encode(['backgrounded' => $session->id, 'agent_id' => $session->id, 'status' => 'running', 'background' => true], JSON_UNESCAPED_SLASHES)
                . "\n\n" . sprintf(
                    'The user moved this sub-agent to the background %s, so this call returns now; the run goes on'
                    . ' in the same conversation. ',
                    $after,
                ) . self::backgroundNote($agentName, $session->id) . $this->jailNote($agentName) . $notes,
            isError: false,
            durationMs: self::elapsedMs($startedAt),
            usage: $spent,
        );
    }

    /**
     * Spawn the background session that runs $agentName on $prompt — or, with
     * $resumeId, continues that saved run with $prompt — through this tool in
     * the session daemon ({@see \SugarCraft\Code\Background\BackgroundSessionRunner}).
     *
     * $affinityKey, when given, is the session-affinity seed the session's
     * requests send ({@see withAffinityKey()}): a moved run's own, so the
     * continuation reaches the backend that holds its prefix.
     *
     * @throws \Throwable when the session cannot be started
     */
    private function spawnDelegation(string $agentName, string $prompt, string $description, string $model, string $resumeId, ?string $affinityKey = null, ?int $callMaxTurns = null, ?int $callTimeout = null): \SugarCraft\Code\Background\BackgroundSession
    {
        $agent = $this->agentManager?->get($agentName);
        $engine = $this->engine;
        $supervisor = $this->backgroundSupervisor;
        if ($agent === null || $engine === null || $supervisor === null) {
            throw new \LogicException('a background run needs the session\'s agent roster, engine and background supervisor');
        }

        $delegation = $this->delegationBlock($engine, $agentName, $description, $model, $resumeId, $affinityKey, $callMaxTurns, $callTimeout);

        // No-fork exception (P4-12 CC-1, verdict cc1-ss). This is the one
        // synchronous spawnSession() caller a loop can reach, and it is kept
        // on purpose: the tool contract returns a ToolResult, so it cannot
        // hand back a promise. It runs on the loop thread only when the turn
        // fell back to EngineBackend::completeAsyncBlocking() (no pcntl_fork
        // or no socket pair), and that path already runs the whole turn on the
        // loop, so the handshake wait (bounded by SPAWN_AUTH_TIMEOUT_SECS) adds
        // no new freeze class. In a forked turn child there is no loop and the
        // wait is the intended behavior. Moving this call to spawnSessionAsync()
        // needs a promise-returning tool execute first.
        return $supervisor->spawnSession(
            name: ($description !== '' ? $description : self::snippet($prompt, 60)) . ' (@' . $agentName . ')',
            // The daemon starts on the model this session is on now; the
            // agent's own model (or the call's) is chosen over it there,
            // exactly as in the foreground (4.1-1).
            agent: trim($engine->model()) === '' ? $agent : $agent->withModel($engine->model()),
            task: $prompt,
            workingDirectory: $this->backgroundDirectory !== '' ? $this->backgroundDirectory : (getcwd() ?: '.'),
            // The parent tag names the conversation whose agent the result
            // is for: a server hosting many delivers it there.
            tags: [
                'task',
                \SugarCraft\Code\Background\BackgroundSupervisor::AGENT_TAG_PREFIX . $agentName,
                ...(($engine->sessionId() ?? '') !== '' ? [\SugarCraft\Code\Background\BackgroundSession::PARENT_TAG_PREFIX . $engine->sessionId()] : []),
                ...($agent->isolation === \SugarCraft\Code\Agents\Isolation::Worktree ? [\SugarCraft\Code\Background\BackgroundSession::WORKTREE_TAG] : []),
            ],
            delegation: $delegation,
            // The daemon's own kill bound: the call's, else the preset's, else
            // `subagentTimeoutSeconds`, else none — an agent carries no
            // default timeout. The daemon's Task stops itself cooperatively
            // at the same bound; this kill is the backstop.
            timeoutSeconds: $callTimeout ?? $agent->timeout ?? \SugarCraft\Code\Agents\AgentLimits::timeoutSeconds(),
            // The delegated agent's permission questions reach the human
            // through the relay instead of the headless auto-refusal, with
            // the foreground ask-expiry horizon as the daemon's patience
            // bound — an unanswered question settles as a refusal, not a hang.
            permissionAskTimeout: (float) \SugarCraft\Code\Backend\PendingAsk::EXPIRY_SECONDS,
        );
    }

    /**
     * What the daemon is told about the run it is started for: its bounds, and
     * the limits of this session it must not leave (permission mode, tool lists).
     *
     * @return array<string, string>
     */
    private function delegationBlock(EngineBackend $engine, string $agentName, string $description, string $model, string $resumeId, ?string $affinityKey, ?int $callMaxTurns, ?int $callTimeout): array
    {
        return array_filter([
            'agent' => $agentName,
            'description' => $description,
            'model' => $model,
            'resume' => $resumeId,
            'permissionMode' => $engine->permissionGate()?->mode()->value ?? '',
            'grant' => \SugarCraft\Code\Agents\DelegatedGrant::pack($engine),
            'scope' => $this->delegationScope ?? $engine->sessionId() ?? '',
            'affinity' => $affinityKey ?? '',
            // The call's own bounds ride to the daemon's Task, which resolves
            // them over the preset's exactly as the foreground does.
            'maxTurns' => $callMaxTurns === null ? '' : (string) $callMaxTurns,
            'timeout' => $callTimeout === null ? '' : (string) $callTimeout,
        ], static fn (string $value): bool => $value !== '');
    }

    /** The model's instructions for a delegation now running as background session $id. */
    private static function backgroundNote(string $agentName, string $id): string
    {
        return sprintf(
            'Sub-agent "%s" is running in the background as %s. DO NOT sleep or poll for it, and do not call'
            . ' Task again to check on it: when it finishes, its status, report and stats (runtime, tokens,'
            . ' cost and the resume id that continues it) arrive in this conversation as a new message, and'
            . ' a turn starts for it if none is running. Carry on with other work meanwhile, or end your turn'
            . ' if there is none.',
            $agentName,
            $id,
        );
    }

    /**
     * The isolated run's jail, repeated in its background "running" result
     * ({@see \SugarCraft\Code\Agents\AgentRunProfile::jailNote()}), or ''
     * for a run that is not isolated.
     */
    private function jailNote(string $agentName): string
    {
        $agent = $this->agentManager?->get($agentName);
        $note = $agent === null ? null : \SugarCraft\Code\Agents\AgentRunProfile::jailNote($agent, $this->engine?->root());

        return $note === null ? '' : ' ' . $note;
    }
    // @endregion execute

    /**
     * Run a `context: fork` skill as this turn's delegation (C-EXT-2.c) —
     * the non-schema sibling of {@see execute()}, called by
     * {@see SkillTool::execute()} on the Task copy
     * {@see \SugarCraft\Code\Backend\EngineBackend::turnTools()} bound for
     * the turn, never by the model: it appears in no {@see schema()} and no
     * {@see description()}, so a fork cannot be summoned by a tool call the
     * model writes for it.
     *
     * `$skill` supplies the routing fields — `agent:` names the roster
     * preset ({@see SkillFork::agentName()} defaults to
     * {@see SkillFork::DEFAULT_AGENT}, one of the six built-ins every launch
     * registers), `model:` and `effort:` ride the declared overrides of
     * {@see runOnEngine()} — and `$task` is the body SkillTool already
     * composed (heading, base directory, substituted instructions).
     * Everything else is exactly the delegation execute() performs: roster
     * lookup, gate narrowing through createSubAgent, then the same engine
     * loop — engine, permission relay, activity emitter and sibling spend
     * ride the Task path unchanged.
     *
     * The refusals wear fork-specific wording, never execute()'s: a
     * transcript line must say a skill asked for this run, not a model tool
     * call, and pins that count execute()'s refusal shapes stay untouched.
     */
    public function runForkedSkill(Skill $skill, string $task, string $toolCallId): ToolResult
    {
        $startedAt = microtime(true);

        if ($this->agentManager === null) {
            return $this->refusal(
                $toolCallId,
                'the Task tool is not wired to a session AgentManager on this launch, so it cannot run a forked skill (the registration feed is the documented Bootstrap seam; refusing rather than inventing a manager)',
            );
        }
        if ($this->engine === null) {
            return $this->refusal(
                $toolCallId,
                sprintf('no engine is bound to the Task tool on this turn, so the forked skill "%s" cannot run (the turn binding is the documented EngineBackend seam; refusing rather than faking a detached run)', $skill->name),
            );
        }

        $agentName = SkillFork::agentName($skill);
        $preset = $this->agentManager->get($agentName);
        if ($preset === null) {
            return $this->refusal(
                $toolCallId,
                sprintf('agent "%s" is not in the session roster (registered: %s)', $agentName, $this->rosterNames()),
            );
        }

        try {
            $subAgent = $this->agentManager->createSubAgent(
                $agentName,
                $task,
                $preset->declaredMode(),
                $this->engine->permissionGate()?->mode(),
                $this->engine->permissionGate()?->channelScope(),
            );
        } catch (\RuntimeException | \LogicException $e) {
            return $this->refusal($toolCallId, $e->getMessage());
        }

        $engine = $this->engine;
        $manager = $this->agentManager;

        return $this->settlingOnThrow($subAgent, $this->delegationScope ?? $engine->sessionId(), fn (\Closure $onSettle): ToolResult => $this->runOnEngine(
            $engine,
            $manager,
            $subAgent,
            $toolCallId,
            $startedAt,
            description: sprintf('forked skill "%s"', $skill->name),
            requestedModel: trim((string) $skill->model),
            declaredEffort: Effort::tryFrom(trim((string) $skill->effort)),
            declaredEffortBy: sprintf('skill "%s"', $skill->name),
            onSettle: $onSettle,
        ));
    }

    /**
     * Run $run, and when it throws, leave $subAgent's row terminal before the
     * throwable goes on: FAILED, the throwable's message as its error, and its
     * end of span stamped, so no run this tool drives is left looking live
     * after it died.
     *
     * {@see runOnEngine()} settles every outcome it handles itself — a turn
     * that fails part-way arrives as a TurnInterrupted and is settled there —
     * but code outside the turn boundary can still throw after the row went
     * RUNNING: an activity emitter whose socket broke, a suspension store
     * that cannot write, a run card that cannot be recorded. Before this the
     * row stayed RUNNING with no completedAt, so elapsedSeconds() counted
     * against wall-clock forever and liveRuns() listed a dead run as live.
     *
     * The run's card under $cardScope (the session runOnEngine() records it
     * under) is settled the same way when the throw left it RUNNING: its pid
     * is this live process, so {@see \SugarCraft\Code\Agents\Live\AgentRunCards::statusOf()}
     * would otherwise read the dead run as running for as long as the session
     * lives, and `Subagents list`/`wait` would never see an outcome. A run
     * that recorded no card has none to settle — updateRun() finds no file.
     *
     * A row the run already settled keeps its outcome: a throw after a
     * truthful COMPLETE does not make the work it reported undone, and the
     * throw's message is never recorded as why it ended. When the run's own
     * card settle was lost (updateRun() answers null on a failed lock or
     * write) and the card still reads RUNNING, it is written again with the
     * outcome $run's settle meant — handed over through the $onSettle hook
     * before that write — or, for a row settled without one, the outcome its
     * status names. A card already off RUNNING keeps its outcome. Nothing is
     * swallowed; the caller sees the same throwable it saw before.
     *
     * @param \Closure(\Closure(string, string, ?string): void): ToolResult $run
     *        handed the hook its card settle reports to
     */
    private function settlingOnThrow(SubAgent $subAgent, ?string $cardScope, \Closure $run): ToolResult
    {
        $meant = null;
        try {
            return $run(static function (string $outcome, string $error, ?string $resumeId) use (&$meant): void {
                $meant = ['outcome' => $outcome, 'error' => $error, 'resumeId' => $resumeId];
            });
        } catch (\Throwable $e) {
            $settled = $subAgent->isComplete() || $subAgent->isStopped();
            if (!$settled) {
                $subAgent->status = SubAgent::STATUS_FAILED;
                $subAgent->error = $e->getMessage();
                $subAgent->completedAt ??= new \DateTimeImmutable();
            }
            if ($cardScope !== null) {
                $settle = match (true) {
                    !$settled => ['outcome' => SubAgentActivity::OUTCOME_FAILED, 'error' => $e->getMessage(), 'resumeId' => null],
                    $meant !== null => $meant,
                    $subAgent->isComplete() => ['outcome' => SubAgentActivity::OUTCOME_COMPLETE, 'error' => '', 'resumeId' => null],
                    $subAgent->status === SubAgent::STATUS_STOPPED => ['outcome' => SubAgentActivity::OUTCOME_CANCELLED, 'error' => (string) $subAgent->error, 'resumeId' => null],
                    default => ['outcome' => SubAgentActivity::OUTCOME_FAILED, 'error' => (string) $subAgent->error, 'resumeId' => null],
                };
                \SugarCraft\Code\Agents\Live\AgentRunCards::updateRun($cardScope, $subAgent->id, static function (array $card) use ($settle): array {
                    if ($card['status'] !== \SugarCraft\Code\Agents\Live\AgentRunCards::STATUS_RUNNING) {
                        return $card;
                    }

                    return [
                        'status' => $settle['outcome'],
                        'error' => $settle['error'],
                        'resumeId' => $settle['resumeId'] ?? $card['resumeId'],
                        'finishedAt' => (int) floor(microtime(true) * 1000),
                    ] + $card;
                });
            }

            throw $e;
        }
    }

    /**
     * Run $subAgent to completion through the bound engine's tool loop — see
     * the class doc for what it inherits and what it is narrowed to.
     *
     * @param array{id: string, agent: string, transcript: list<\SugarCraft\Code\Messages\Message>, resumes: int, transcriptLog?: ?string}|null $suspension
     *        the saved run to continue, or null for a fresh one
     */
    private function runOnEngine(
        EngineBackend $engine,
        AgentManager $manager,
        SubAgent $subAgent,
        string $toolCallId,
        float $startedAt,
        ?array $suspension = null,
        string $description = '',
        string $requestedModel = '',
        // C-EXT-2.c: a forked skill declares its own model/effort WITHOUT a
        // new Agent or a mutated roster Agent — createSubAgent shares the
        // roster's object, so mutating one fork's effort would stain every
        // later delegation. Declared here, it overrides the roster preset's
        // fields for THIS run only. Null/'' preserve today's read.
        ?Effort $declaredEffort = null,
        string $declaredEffortBy = '',
        // Told the card settle $finish meant to write, before it writes it,
        // so settlingOnThrow() can repeat it when that write was lost.
        ?\Closure $onSettle = null,
        // The Task call's own `max_turns` / `timeout`; each wins over the
        // preset's, which wins over the settings. Null with nothing else set
        // is no bound at all.
        ?int $callMaxTurns = null,
        ?int $callTimeout = null,
    ): ToolResult {
        // @region setup
        $agentName = $subAgent->agent->name;
        // An agent that does not say which tools it may use runs under the lists
        // of the run that delegates it, in place of the session's whole tool set.
        $parentGrant = $subAgent->agent->declaresTools() ? null : $engine->agentGrant();
        $held = $subAgent->agent->heldTo($parentGrant?->agent());

        // Roadmap 4.1-1: the run's model and reasoning effort. One the
        // session's provider cannot honour is never relabelled or silently
        // dropped, and never refused either: the run goes ahead on the
        // session's own model (or without the effort), and says so once — a
        // line on the run's live trail for the person, and a note on the
        // result for the model ($runNote, on every return once the run starts).
        [$runModel, $modelFallback, $modelDecision] = self::chooseModel($engine, $subAgent->agent, $requestedModel);
        if ($runModel !== null) {
            $engine = $engine->withModel($runModel);
        }
        $runNotes = $modelFallback === null ? [] : [$modelFallback['note']];
        $trailNotes = $modelFallback === null ? [] : [\SugarCraft\Code\Lang::t('agents.trail.model_fallback', [
            'model' => $engine->servedModel() ?? $engine->model(),
            'asked' => $modelFallback['asked'],
        ])];
        // A name routed through modelAliases runs on another model than the
        // one it names; say so quietly, so the substitution is never hidden.
        if ($modelDecision->aliased() && !$modelDecision->fellBack()) {
            $trailNotes[] = \SugarCraft\Code\Lang::t('agents.trail.model_alias', [
                'model' => $runModel ?? $engine->servedModel() ?? $engine->model(),
                'asked' => $modelDecision->asked,
            ]);
        }
        $effort = $declaredEffort ?? $subAgent->agent->effort;
        $effortBy = $declaredEffort !== null ? $declaredEffortBy : sprintf('agent "%s"', $agentName);
        if ($effort !== null) {
            if ($engine->honoursReasoningEffort()) {
                $engine = $engine->withReasoningEffort($effort->value);
            } else {
                $runNotes[] = sprintf(
                    'effort: %s ignored (%s declares it, but provider "%s" sends no reasoning effort)',
                    $effort->value,
                    $effortBy,
                    $engine->provider()->name(),
                );
                $trailNotes[] = \SugarCraft\Code\Lang::t('agents.trail.effort_ignored', [
                    'effort' => $effort->value,
                    'provider' => $engine->provider()->name(),
                ]);
            }
        }
        $isolated = $subAgent->isolation === \SugarCraft\Code\Agents\Isolation::Worktree;
        array_push($runNotes, ...$engine->jailAllowNotes($subAgent->agent, $isolated));
        $runNote = $runNotes === [] ? '' : "\n\n[" . implode("]\n[", $runNotes) . ']';

        try {
            // The manager's registry is built before a launch wires `Task`, so
            // a resolved grant never holds it: added here for an agent that
            // names it, and dropped below at the depth cap.
            $granted = $manager->grantedToolsFor($subAgent, $held === $subAgent->agent ? null : $engine->tools());
            if ($granted !== null && $manager->grantsDelegation($subAgent->agent)
                && array_filter($granted, static fn (Tool $tool): bool => $tool instanceof self) === []) {
                $granted[] = $this;
            }
            $systemPrompt = $manager->systemPromptFor($subAgent);
        } catch (\RuntimeException $refusal) {
            $this->settle($subAgent, SubAgent::STATUS_FAILED, '', $refusal->getMessage());

            return $this->refusal($toolCallId, $refusal->getMessage());
        }

        // Roadmap 4.7-3: one seat of the session's concurrent-run cap, held
        // for as long as this method runs — every return below, and a throw,
        // gives it back. Refused, not queued: see DelegationSlots.
        // A run with no session (an embedder's engine) has nothing to count
        // seats against, and is held to the per-batch cap alone. $seat is
        // never read again: it is a local so that it lives exactly as long
        // as this call.
        $scope = $this->delegationScope ?? $engine->sessionId();
        $seat = $scope === null || $this->maxConcurrentAgents === null
            ? null
            : \SugarCraft\Code\Agents\DelegationSlots::acquire($scope, $this->maxConcurrentAgents, $this->slotRoot);
        if ($seat === false) {
            $why = sprintf(
                '%d sub-agents are already running in this session, which is its limit (background agents and'
                . ' nested delegations count). Do not retry this call right away: do the work yourself, or wait'
                . ' until a running sub-agent reports',
                $this->maxConcurrentAgents,
            );
            $this->settle($subAgent, SubAgent::STATUS_FAILED, '', $why);

            return $this->refusal($toolCallId, $why);
        }

        // Roadmap 4.7-3: the run delegates in turn while it is above the
        // depth cap — the session's Task, handed down one level deeper, its
        // frames riding THIS run's emitter (the one that reaches the parent
        // from whatever process this runs in) and its seats counted in the
        // same session. Every other engine-bound tool stays withheld, and at
        // the cap Task goes too.
        $childDepth = $this->delegationDepth + 1;
        $nestedEmitter = $this->subAgentEmitter ?? static function (SubAgentActivity $activity): void {
        };
        // Roadmap 4.4: the one other engine-bound tool a run keeps is the
        // reply half of messaging — `SendMessage`, when the preset grants it
        // (or inherits everything), re-bound to speak as THIS run, so its
        // `to: "parent"` reaches whoever delegated it and its own `to` reaches
        // only the runs it delegates in turn. `Subagents` and
        // `InterruptAgent` stay with the session's agent: a delegating run
        // waits on its nested runs, so it has no running child to manage.
        // `memory:` on the preset makes this run's `Memory` tool
        // write the agent's OWN store, not the session's. The store is keyed by
        // the agent's name and the preset's tier, resolved against the root the
        // run itself sees (its environment root, falling back to the working
        // directory the session was started in).
        $agentMemory = $subAgent->agent->memory;
        $memoryRoot = $subAgent->agent->environmentRoot ?? (string) getcwd();
        $tools = [];
        foreach ($granted ?? $engine->tools() as $tool) {
            if ($tool instanceof SendMessageTool) {
                $tools[] = $tool->asChildOf($subAgent->id, $this->parentAgentId ?? SendMessageTool::MAIN, $scope);
            } elseif ($tool instanceof MemoryTool && $agentMemory !== null) {
                $tools[] = $tool->withWriter(MemoryWriter::forAgent($subAgent->agent->name, $agentMemory, $memoryRoot));
            } elseif (!$tool instanceof DelegatesToEngine) {
                $tools[] = $tool;
            } elseif ($tool instanceof self && $childDepth < $this->maxDelegationDepth) {
                $tools[] = $tool->nestedFor($childDepth, $subAgent->id, $nestedEmitter, $scope)
                    ->withDelegationLimits($this->maxDelegationDepth, $this->maxConcurrentAgents)
                    ->mutate(['slotRoot' => $this->slotRoot]);
            }
        }
        // Declaring `memory:` also grants the tool. A roster that
        // named its tools never carried `Memory` unless it asked, so without
        // this the preset's own store would have an index going in and no way
        // to write anything back. The grant honours the deny floor the manager
        // applies to declared rosters: a preset that wrote `Memory` into
        // `disallowedTools` does not get it back through the side door. A
        // denial scoped with arguments is not a floor here — it gates at the
        // call, exactly as {@see AgentManager::resolveGrantedTools()} leaves it.
        if ($agentMemory !== null && !self::carriesMemoryTool($tools) && !self::memoryToolDenied($held)) {
            $tools[] = new MemoryTool(MemoryWriter::forAgent($subAgent->agent->name, $agentMemory, $memoryRoot), $memoryRoot);
        }
        // ISS-065 (full fix): the roster above — granted by the manager or
        // inherited from this engine — is made of the session's tool
        // instances, each still carrying the loader it was BUILT on. This
        // engine carries the session's delegation view instead (bound by
        // EngineBackend::turnTools()); re-point every instruction-delivering
        // tool at it, so a nested document this run touches on the way marks
        // emitted on the VIEW and the parent keeps its own on-touch delivery
        // for the rest of the turn.
        $tools = self::repointedAtDelegationLoader($tools, $engine);
        // Null is uncapped: an agent carries no default step cap.
        $maxTurns = $callMaxTurns ?? $subAgent->agent->maxTurns ?? \SugarCraft\Code\Agents\AgentLimits::maxTurns();
        $maxTurns = $maxTurns === null ? null : max(1, $maxTurns);

        // Roadmap 3.B-5 (DCP §13.2 I): the run manages its OWN context — an
        // EPHEMERAL ledger, private to this delegation: its refs number only
        // the run's rows, nothing is persisted with the parent session, and
        // the parent's ledger (which EngineBackend::turnTools() never hands
        // down) is never read or written. Only where the run was granted a
        // ledger tool (`Prune`, `Recall`) — a preset whose `tools:` omits
        // them runs exactly as before, with no ref tags on its wire — and
        // only in the configured `auto` mode, the one that lets the model
        // prune. The delegated prompt stays whole: `Prune` refuses a prompt,
        // and `Compress` is offered only on a person's `/compress` turn,
        // which a delegated run never is. A resumed run continues on the
        // ledger it was suspended with, so its pruned view survives.
        $runLedger = null;
        $pruningMode = \SugarCraft\Code\Context\Pruning\PruningMode::configured();
        if ($pruningMode->allowsModelPruning()) {
            foreach ($tools as $tool) {
                if ($tool instanceof \SugarCraft\Code\Tools\MutatesContextLedger) {
                    $runLedger = \SugarCraft\Code\Context\Pruning\ContextLedger::fromArray($suspension['contextLedger'] ?? null)
                        ->withDefaultMode($pruningMode);
                    $engine = $engine->withContextLedger($runLedger);

                    break;
                }
            }
        }

        // Roadmap 4.9: an `isolation: worktree` agent works in a git worktree
        // of its own — a resumed run in the one it kept — with every tool it
        // was granted re-jailed there and Bash refused paths outside it. A
        // run that cannot be isolated is REFUSED rather than run in the
        // session's checkout: the preset asked for isolation, and running
        // without it is the one outcome it ruled out.
        $worktree = null;
        if ($isolated) {
            [$worktree, $why] = $this->enterWorktree($subAgent, $suspension['worktree'] ?? null);
            if ($worktree === null) {
                $this->settle($subAgent, SubAgent::STATUS_FAILED, '', $why);

                return $this->refusal($toolCallId, $why);
            }
            $engine = $engine->withTools($tools)->withWorktreeRoot($worktree['path'], $worktree['scratch'] ?? null, $subAgent->agent->openJailAllow($engine->jailAllowAnchor(true)));
            $tools = $engine->tools();
        } else {
            $engine = $engine->withTools($tools)->withJailAllow($subAgent->agent->openJailAllow($engine->jailAllowAnchor(false)));
            $tools = $engine->tools();
        }
        // What the person sees of a call names its file from the directory the run works in.
        $paths = \SugarCraft\Code\Tui\DisplayPath::new($engine->root() ?? '');

        // The roster above is narrowed by tool NAME only, so `Bash(git *)`
        // put all of Bash on the wire. Every call the run makes is held to the
        // preset's whole declaration — argument halves and argument-scoped
        // denials included — by this hook, ahead of the session gate (4.2).
        // 4.1-2: and to the preset's permission mode, as a second gate beside
        // the session's (both must pass), when it is the stricter one — a gate
        // no stricter than the session's could only repeat its questions. An
        // engine with no gate (an embedder's) compares against `default`: it
        // is the mode every agent carries when its preset declared none, so
        // only a declared `plan`/`dont-ask` narrows there.
        $sessionMode = $engine->permissionGate()?->mode() ?? \SugarCraft\Code\Permissions\PermissionMode::Default;
        $modeGate = $subAgent->permissionGate !== null && $subAgent->permissionGate->mode()->isStricterThan($sessionMode)
            ? $subAgent->permissionGate
            : null;
        $parentMode = $parentGrant?->modeGate();
        if ($parentMode !== null && ($modeGate === null || $parentMode->mode()->isStricterThan($modeGate->mode()))) {
            $modeGate = $parentMode;
        }
        $engine = $engine->withSubAgentGrant(
            new \SugarCraft\Code\Hooks\BuiltIn\SubAgentGrantHook($manager, $subAgent, $modeGate, $held),
        );

        // Roadmap 4.4: followups `SendMessage` kept for the conversation's
        // next run (AgentRunCards::takeFollowups()) — this one, when it
        // continues it. They lead the new instruction, each framed by sender
        // like a mailbox message, inside the ONE user turn the resume adds.
        $followups = [];
        // What the mailbox followups below did, written to the run's log once
        // it exists: each delivery as an inbox row, each drop as a status.
        $followupLog = [];
        if ($suspension !== null && $scope !== null) {
            foreach (\SugarCraft\Code\Agents\Live\AgentRunCards::takeFollowups($scope, $suspension['id']) as $followup) {
                try {
                    $followups[] = \SugarCraft\Code\Backend\MailboxTurnInbox::frame(
                        \SugarCraft\Code\Agents\Live\AgentMessage::new($followup['from'], $followup['text'], \SugarCraft\Code\Agents\Live\MessageMode::Followup),
                    );
                } catch (\InvalidArgumentException) {
                    // A card line no message could carry: dropped, as the
                    // mailbox drops a malformed one.
                }
            }

            // And the `followup` lines in the MAILBOX of every earlier run of
            // this conversation (AgentInbox::takeFollowups()): a mailbox
            // followup is never read by the run it was sent to, so without
            // this it waited unread for good. Each is checked like any
            // mailbox line — a user line needs this launch's HMAC — and
            // framed by sender as the run's own inbox frames it.
            $parentName = $this->parentAgentId ?? SendMessageTool::MAIN;
            foreach (\SugarCraft\Code\Agents\Live\AgentRunCards::runs($scope) as $card) {
                if ($card['resumeId'] !== $suspension['id'] || $card['inboxSession'] === '') {
                    continue;
                }
                $earlierInbox = \SugarCraft\Code\Agents\Live\AgentInbox::forSession($card['inboxSession']);
                if ($earlierInbox === null) {
                    continue;
                }
                try {
                    $taken = $earlierInbox->takeFollowups($card['runId'], static function (string $msgId, string $from, string $reason) use (&$followupLog): void {
                        $followupLog[] = [SubAgentTranscriptLog::T_STATUS, [
                            'status' => 'inbox',
                            'outcome' => 'dropped a message',
                            'error' => sprintf('%s (id %s, claimed sender %s)', $reason, $msgId, $from),
                            'msgId' => $msgId,
                        ]];
                    });
                } catch (\InvalidArgumentException | \RuntimeException) {
                    // A card naming no readable mailbox: nothing kept there.
                    continue;
                }
                foreach ($taken as $message) {
                    $followups[] = \SugarCraft\Code\Backend\MailboxTurnInbox::frame($message, $parentName);
                    $followupLog[] = [SubAgentTranscriptLog::T_INBOX, [
                        'msgId' => $message->msgId,
                        'from' => $message->from,
                        'mode' => $message->mode->value,
                        'text' => $message->text,
                        'step' => 0,
                    ]];
                }
            }
        }

        if ($suspension !== null) {
            // The saved transcript already opens with the preset's system turn.
            $messages = [...$suspension['transcript'], new UserMessage(
                implode("\n\n", array_filter([$worktree['gone'] ?? '', ...$followups, $subAgent->task], static fn (string $part): bool => $part !== '')),
            )];
        } else {
            $bashNote = \SugarCraft\Code\Agents\ScopedBashGrant::promptNote($held, $tools);
            $systemPrompt = rtrim($systemPrompt . ($bashNote === null ? '' : "\n\n" . $bashNote));
            $messages = trim($systemPrompt) === '' ? [] : [new SystemMessage($systemPrompt)];
            // A fork's inherited rows sit between the child's system turn
            // and its own delegated prompt — the delegated task stays the
            // child's last word, exactly as in a plain launch (empty list,
            // byte-identical shape).
            foreach ($subAgent->inheritedContext as $inheritedRow) {
                $messages[] = $inheritedRow;
            }
            $messages[] = new UserMessage($subAgent->task);
        }
        $resumes = $suspension === null ? 0 : $suspension['resumes'] + 1;

        // Step P-C1: the run's own transcript, written HERE — in the process
        // that runs it (the turn child, or a parallel member's grandchild) —
        // and read back into a child session by the parent once the finished
        // frame arrives. A run with no session has no parent session to be a
        // child of, so it keeps no log (nor does a process with no owned
        // home to keep one in). A resume continues the log its
        // suspension names, so the stored session follows the conversation.
        // An incognito session keeps nothing, and changes nothing of a session
        // that does: the run of one goes on there as a copy, its log and what
        // a later resume continues.
        $parentSessionId = $engine->sessionId();
        $log = null;
        $logFrom = 0;
        $savedAs = $suspension['id'] ?? null;
        $logRoot = $this->transcriptRoot ?? SubAgentTranscriptLog::defaultRoot();
        if ($parentSessionId !== null && $logRoot !== null) {
            $savedLog = $suspension['transcriptLog'] ?? null;
            $goesOn = \is_string($savedLog) && SubAgentTranscriptLog::isLogPath($savedLog, $logRoot);
            $copied = $goesOn && UnkeptRuns::isUnkept($parentSessionId) && !UnkeptRuns::isUnkeptLog($savedLog);
            $log = $goesOn && !$copied
                ? SubAgentTranscriptLog::at($savedLog)
                : SubAgentTranscriptLog::forRun($parentSessionId, $subAgent->id, $logRoot);
            if ($copied) {
                $log->copyOf($savedLog);
                $savedAs = null;
            }
            clearstatcache(true, $log->path());
            $logFrom = (int) @filesize($log->path());
            foreach ($followupLog as [$type, $fields]) {
                $log->append($type, $fields);
            }
            $log->user($subAgent->task);
        }
        $logPath = $log?->path();
        // Prose and reasoning arrive as deltas; each is written as ONE item
        // when the step's next tool call (or the run's end) closes it.
        $logProse = '';
        $logThought = '';
        $flushLog = static function () use ($log, &$logProse, &$logThought): void {
            if ($log !== null && trim($logThought) !== '') {
                $log->thinking($logThought);
            }
            if ($log !== null && trim($logProse) !== '') {
                $log->assistant($logProse);
            }
            $logProse = '';
            $logThought = '';
        };

        // Step P-D1: the run's mailbox. What the user (from the Agent View,
        // HMAC-signed) or the delegating agent sends this run while it works
        // is read at each of its step boundaries, framed by sender, and
        // logged beside the rest of its transcript. Keyed by the parent
        // session like the log: no session, no mailbox to address.
        $turnInbox = null;
        $agentInbox = $parentSessionId === null ? null : \SugarCraft\Code\Agents\Live\AgentInbox::forSession($parentSessionId);
        if ($agentInbox !== null) {
            try {
                $turnInbox = \SugarCraft\Code\Backend\MailboxTurnInbox::new($agentInbox, $subAgent->id, $log, $this->parentAgentId ?? SendMessageTool::MAIN);
            } catch (\InvalidArgumentException) {
                // An id no mailbox can be named by (an embedder's own
                // SubAgent): the run cannot be messaged, and still runs.
            }
        }

        // Step 4.7-1: a run that FAILS hands back the last 3 x 4096 bytes of
        // what it produced — its own text, the calls it made and their
        // results, from this run's steps only (the opening turns and a
        // resumed run's earlier steps are not "partial output" of this one).
        // Before it the caller got the failure reason and a resume id, and the
        // only trace of the work was the activity trail on a dashboard row the
        // MODEL never sees, so it could not judge whether to resume, redo or
        // give up. Labels are bracketed, not `assistant:`, so the fence does
        // not quote them; the body is fenced because it is foreign bytes
        // re-entering the caller's conversation (step 0.15).
        $opening = count($messages);
        $failureTailBytes = 3 * self::ACTIVITY_TAIL_BYTES;
        $failureTail = static function (array $transcript) use ($opening, $failureTailBytes): string {
            $parts = [];
            foreach (array_slice($transcript, $opening) as $message) {
                if ($message instanceof AssistantMessage) {
                    $text = trim($message->content());
                    foreach ($message->toolCalls() ?? [] as $call) {
                        $text .= ($text === '' ? '' : "\n") . '-> ' . $call->name();
                    }
                    $label = '[sub-agent]';
                } elseif ($message instanceof \SugarCraft\Code\Messages\ToolResultMessage) {
                    $text = trim($message->content());
                    $label = $message->isError() ? '[tool error]' : '[tool result]';
                } else {
                    $text = trim($message->content());
                    $label = '[' . $message->role() . ']';
                }
                if ($text !== '') {
                    $parts[] = $label . ' ' . $text;
                }
            }
            if ($parts === []) {
                return '';
            }

            return sprintf(
                ".\n\nIts partial output before it stopped (the last %d bytes at most):\n%s",
                $failureTailBytes,
                \SugarCraft\Code\Context\DelegatedOutputFence::wrap(self::tailClip(implode("\n", $parts), $failureTailBytes)),
            );
        };

        $orphanGuard = ParentProcessGuard::capture('turn that delegated it');
        // Where the run's time goes, phase by phase; the totals ride every
        // frame's stats. The heartbeat and the frame emitter write to the
        // parent, so a parent that stops reading shows up as `parent` time.
        $phases = AgentPhaseClock::new($this->activityClock);
        $heartbeat = $this->heartbeat === null ? null : self::chargedToParent($phases, $this->heartbeat);
        $onProgress = static function () use ($orphanGuard, $heartbeat): void {
            $orphanGuard();
            if ($heartbeat !== null) {
                $heartbeat();
            }
        };
        // 1.C-4b: Esc stopped this call (`cancel_tool{callId}`). A run in
        // this process cannot be killed from outside it without killing the
        // turn, so it stops itself at the next point that is safe to throw
        // from — a tool about to start, a provider step about to go out —
        // and the failure boundary below settles it cancelled and resumable.
        // In a concurrent member this never fires: the turn child kills the
        // member's process instead (ToolCancelRequests answers only there).
        // The run's own wall-clock bound, when anything set one: checked at
        // the same safe points, it stops the run timed out and resumable.
        $deadline = \SugarCraft\Code\Agents\RunDeadline::after(
            $callTimeout ?? $subAgent->agent->timeout ?? \SugarCraft\Code\Agents\AgentLimits::timeoutSeconds(),
            $this->activityClock,
        );
        $stopIfCancelled = static function () use ($toolCallId, $deadline): void {
            if (\SugarCraft\Code\Support\ToolCancelRequests::isRequested($toolCallId)) {
                throw new \SugarCraft\Code\Support\ToolCallCancelled();
            }
            $deadline->check();
        };

        $emit = $this->subAgentEmitter === null ? null : self::chargedToParent($phases, $this->subAgentEmitter);
        // The engine above is already on the run's model (4.1-1), so the row
        // names the model the requests actually go to.
        $subAgent->runModel = $engine->model();
        // When the ladder answered a spoken name with a different model, the
        // row keeps the name that was spoken too: the pair is the full truth.
        $subAgent->askedModel = $modelDecision->asked !== '' && $modelDecision->asked !== $engine->model() ? $modelDecision->asked : '';
        $subAgent->status = SubAgent::STATUS_RUNNING;
        $subAgent->startedAt = new \DateTimeImmutable();
        // The row reads STREAMING once the provider's output starts arriving, so the
        // dashboard tells "streaming" from "working" for a run held in THIS
        // process (no fork: the row is the manager's own and nothing projects
        // over it; forked, the parent's projected row already flips on the
        // first progress frame). Only from RUNNING: a terminal row is never
        // reopened by a late delta.
        $markStreaming = static function () use ($subAgent, $phases): void {
            $phases->streamed();
            if ($subAgent->status === SubAgent::STATUS_RUNNING) {
                $subAgent->status = SubAgent::STATUS_STREAMING;
            }
        };

        // Frame ordering within one run: strictly increasing, minted here (the
        // run's own stack), never derived from wall clock — a reader that sees
        // seq 7 then 5 knows 5 is stale, whatever the sockets did to the order.
        $seq = 0;
        $think = '';
        // Whether the trail's last line is part of an open thought: the
        // `thinking:` label goes on a thought's first line only, so one long
        // burst reads as one block instead of a label per folded line.
        $thinking = false;
        // The run's open prose burst and the trail it started on. A prose-only
        // run has no tool or thought line to show, so its newest text is the
        // trail's last line, rewritten per chunk; without it the row's output
        // stays empty and liveRuns() treats a streaming run as silent. Any
        // other trail line closes the burst, which then stays where it was.
        $prose = '';
        $proseBase = null;
        // Trail lines produced, for the row's "N more lines" count — the
        // output itself is clipped to ACTIVITY_TAIL_BYTES.
        $lines = 0;

        // P-B1: what the run did since its last frame (coalesced, at most 4
        // frames a second) and the figures every frame carries. The stats
        // are the run's own: steps and tokens from each billed step, tool
        // calls from its events, cost from the row's running total.
        $buffer = SubAgentActivityBuffer::new($this->activityClock);
        $stats = [
            'step' => 0,
            'maxSteps' => $maxTurns ?? 0,
            'tools' => 0,
            'tokensIn' => 0,
            'tokensOut' => 0,
            'costUsd' => 0.0,
            'startedAt' => $startedAt,
        ];

        // One v2 frame. Its items get whatever byte budget the rest of the
        // frame leaves under SubAgentActivityBuffer::MAX_BYTES; the v1 fields
        // (tail, recent calls) keep their own bounds.
        $parentAgentId = $this->parentAgentId;
        $frame = static function (string $op, array $extra = []) use (
            $subAgent, $agentName, $toolCallId, $description, $buffer, &$seq, &$lines, &$stats, $logPath, $parentSessionId, $parentAgentId, $phases,
        ): SubAgentActivity {
            // P-C1: the log and the parent session ride the two frames that
            // bracket the run, not every progress beat.
            $bracket = $op === SubAgentActivity::OP_STARTED || $op === SubAgentActivity::OP_FINISHED;
            $stats['costUsd'] = $subAgent->costUsd;
            $stats = array_merge($stats, $phases->seconds());
            $build = static fn (array $items): SubAgentActivity => new SubAgentActivity(
                $op,
                $subAgent->id,
                $agentName,
                $extra['task'] ?? '',
                $seq + 1,
                $op === SubAgentActivity::OP_STARTED ? '' : self::tailClip($subAgent->output, self::ACTIVITY_TAIL_BYTES),
                $subAgent->tokensUsed,
                $subAgent->costUsd,
                $lines,
                $extra['model'] ?? '',
                $subAgent->contextTokens,
                $op === SubAgentActivity::OP_STARTED ? [] : $subAgent->recentCalls,
                parentCallId: $toolCallId,
                parentAgentId: $parentAgentId,
                description: $description,
                items: $items,
                stats: $stats,
                outcome: $extra['outcome'] ?? '',
                error: $extra['error'] ?? null,
                resumeId: $extra['resumeId'] ?? null,
                transcriptLog: $bracket ? $logPath : null,
                parentSessionId: $bracket ? $parentSessionId : null,
                askedModel: (string) ($extra['askedModel'] ?? ''),
            );
            $budget = SubAgentActivityBuffer::MAX_BYTES - strlen(serialize($build([])->toArray()));
            $seq++;

            return $build($buffer->flush($budget));
        };

        // An activity frame whenever the buffer says one is due. Asked on
        // every callback the run makes, so a pending item waits at most about
        // one flush interval.
        $flushIfDue = static function () use ($emit, $buffer, $frame): void {
            if ($emit !== null && $buffer->due()) {
                $emit($frame(SubAgentActivity::OP_PROGRESS));
            }
        };

        // The row counts tokens as each step is billed, not only once the
        // run settles. The baseline is whatever the row carried before this
        // run (a resumed run keeps counting from it); bill() later replaces
        // the live figure with the settled one.
        //
        // The row also rises on every streamed CHUNK ($observeChunkUsage), not only once
        // the provider response completes. A chunk's figure is provisional —
        // a retry can drop the attempt it came from — so the step observer
        // takes back what the chunks added since the last step and adds the
        // step's billed usage in its place.
        $baseTokens = $subAgent->tokensUsed;
        $baseCost = $subAgent->costUsd;
        $provisional = ['tokens' => 0, 'cost' => 0.0];
        $observeChunkUsage = static function (?Usage $usage) use ($subAgent, &$provisional, $flushIfDue): void {
            $tokens = $usage->totalTokens ?? 0;
            $cost = $usage->costUsd ?? 0.0;
            $subAgent->tokensUsed += $tokens;
            $subAgent->costUsd += $cost;
            $provisional['tokens'] += $tokens;
            $provisional['cost'] += $cost;
            $flushIfDue();
        };
        $observeUsage = static function (?Usage $usage) use ($subAgent, &$stats, &$provisional, $flushIfDue): void {
            $subAgent->tokensUsed += ($usage->totalTokens ?? 0) - $provisional['tokens'];
            $subAgent->costUsd += ($usage->costUsd ?? 0.0) - $provisional['cost'];
            $provisional = ['tokens' => 0, 'cost' => 0.0];
            // One response's total is its prompt plus its reply — the size
            // of the context that request carried, which is what "current
            // context" means for a row.
            if (($usage->totalTokens ?? 0) > 0) {
                $subAgent->contextTokens = $usage->totalTokens;
            }
            $stats['step']++;
            $stats['tokensIn'] += $usage->inputTokens ?? 0;
            $stats['tokensOut'] += $usage->outputTokens ?? 0;
            $flushIfDue();
        };

        // The run's visible trail. Every line lands on the row's rolling
        // output, and its item (if it has one) on the frame buffer; frames go
        // out at the buffer's pace — the dashboard is a monitor, not a tape
        // deck.
        $record = static function (string $line, ?ActivityItem $item) use (
            $subAgent, $buffer, $flushIfDue, &$lines, &$prose, &$proseBase,
        ): void {
            $prose = '';
            $proseBase = null;
            $subAgent->output = self::appendActivity($subAgent->output, $line);
            $lines++;
            if ($item !== null) {
                $buffer->add($item);
            }
            $flushIfDue();
        };

        // A reasoning burst becomes trail lines folded at THINK_LINE_BYTES,
        // so a long thought streams instead of never appearing until it ends.
        // Only the burst's first line carries the label (and the one
        // `thinking` item); the rest continue under it, indented, until a
        // tool boundary closes the thought.
        $foldThink = static function () use (&$think, &$thinking, $record): void {
            if ($think === '') {
                return;
            }
            $line = self::tailClip($think, self::THINK_LINE_BYTES);
            $think = '';
            $record(($thinking ? '  ' : 'thinking: ') . $line, $thinking ? null : ActivityItem::thinking());
            $thinking = true;
        };

        // The transport's own beat (fired inside a provider call) doubles as
        // the buffer's clock tick, so an item buffered just before a long
        // request still goes out within the flush interval.
        $onHeartbeat = $emit === null ? $heartbeat : static function () use ($heartbeat, $flushIfDue): void {
            $flushIfDue();
            if ($heartbeat !== null) {
                $heartbeat();
            }
        };

        // Roadmap 4.4: the run's card — how the messaging tools find it from
        // whatever process asks (AgentRunCards). Kept under the session the
        // seats count against, which is where its parent looks; its mailbox
        // is wherever $agentInbox put it. A background daemon's run was
        // started as `bg_<its session>`, and the parent knows it by that
        // session's id. No mailbox, nothing to address: no card.
        $cardScope = $agentInbox === null ? null : $scope;
        if ($cardScope !== null && $parentSessionId !== null) {
            \SugarCraft\Code\Agents\Live\AgentRunCards::recordRun($cardScope, [
                'runId' => $subAgent->id,
                'agent' => $agentName,
                'description' => $description,
                'task' => self::snippet($subAgent->task, self::TASK_SNIPPET_BYTES),
                'parent' => $this->parentAgentId ?? SendMessageTool::MAIN,
                'inboxSession' => $parentSessionId,
                'background' => $toolCallId === 'bg_' . $parentSessionId ? $parentSessionId : '',
                'status' => \SugarCraft\Code\Agents\Live\AgentRunCards::STATUS_RUNNING,
                'resumeId' => $suspension['id'] ?? '',
                'startedAt' => (int) floor(microtime(true) * 1000),
                'pid' => (int) getmypid(),
                'log' => (string) $logPath,
                'logFrom' => $logFrom,
            ]);
        }

        if ($emit !== null) {
            $emit($frame(SubAgentActivity::OP_STARTED, [
                'task' => self::snippet($subAgent->task, self::TASK_SNIPPET_BYTES),
                'model' => $subAgent->runModel,
                'askedModel' => $subAgent->askedModel,
            ]));
        }
        // The model/effort fallback taken above, once, at the head of the trail.
        foreach ($trailNotes as $trailNote) {
            $record($trailNote, null);
        }

        // Terminal beat: settle the row, then say so once, with how the run
        // really ended. The report wins when there is one; a run that ends
        // without one keeps its activity trail as the row's output — the
        // story of what it got through — rather than going blank on the
        // dashboard at exactly the moment a human looks.
        $finish = function (string $status, string $report, ?string $error, string $outcome, ?string $resumeId) use (
            $subAgent, $emit, $foldThink, $frame, $flushLog, $log, $cardScope, $onSettle, $agentInbox,
        ): void {
            $foldThink();
            // The log is complete BEFORE the finished frame leaves: the
            // parent reads it into the child session the moment it lands.
            $flushLog();
            if ($agentInbox !== null) {
                // What came during the last reply is said to be lost, not left to look delivered.
                $unread = \SugarCraft\Code\Backend\MailboxTurnInbox::undelivered($agentInbox, $subAgent->id, $log, read: false);
                if ($unread > 0 && $this->unreadObserver !== null) {
                    ($this->unreadObserver)($unread);
                }
            }
            $log?->status($status, $outcome, $error);
            if ($onSettle !== null) {
                $onSettle($outcome, $error ?? '', $resumeId);
            }
            // Roadmap 4.4: settled on its card before anyone is told, so a
            // `Subagents wait` that wakes on the frame reads the outcome.
            if ($cardScope !== null) {
                \SugarCraft\Code\Agents\Live\AgentRunCards::updateRun($cardScope, $subAgent->id, static function (array $card) use ($outcome, $error, $resumeId): array {
                    return [
                        'status' => $outcome,
                        'error' => $error ?? '',
                        'resumeId' => $resumeId ?? $card['resumeId'],
                        'finishedAt' => (int) floor(microtime(true) * 1000),
                    ] + $card;
                });
            }
            // Report wins; without one the trail IS the row's story.
            $subAgent->stepCapped = $outcome === SubAgentActivity::OUTCOME_STEP_CAP;
            $this->settle($subAgent, $status, $report !== '' ? $report : $subAgent->output, $error);
            if ($emit === null) {
                return;
            }
            $emit($frame(SubAgentActivity::OP_FINISHED, [
                'outcome' => $outcome,
                'error' => $error,
                'resumeId' => $resumeId,
            ]));
        };

        // @endregion setup

        // @region run
        // Set when the engine's mid-turn spend cap stops the run: the loop
        // then RETURNS normally with whatever its last step said, which must
        // not be handed back as the sub-agent's report.
        $capStop = null;

        // P-D3: the user's controls for this run — `cancel`, `pause`,
        // `resume` control messages in its mailbox (AgentInbox::control(),
        // sent from the Agent View or the agent dashboard). They are READ on
        // every callback the run makes, throttled to a stat a quarter second
        // (the same probe a step's drain does), so a control never waits for
        // a whole step to be noticed; they are ACTED ON only where it is safe
        // to throw or to wait: a soft cancel at the next tool start or step,
        // as Esc's cancel_tool does, so the run stops resumable; a pause at
        // the next step boundary, so the step it is in finishes first.
        $control = ['cancel' => false, 'cancelledBy' => null, 'paused' => false, 'background' => false, 'size' => -1, 'probedAt' => null];
        $controlClock = $this->activityClock ?? static fn (): float => microtime(true);
        $runId = $subAgent->id;
        $readControls = static function (bool $force) use ($agentInbox, $runId, &$control, $controlClock, $log): void {
            if ($agentInbox === null) {
                return;
            }
            $now = $controlClock();
            if (!$force && $control['probedAt'] !== null && $now - $control['probedAt'] < 0.25) {
                return;
            }
            $control['probedAt'] = $now;
            try {
                $size = $agentInbox->size($runId);
                if ($size === 0 || $size === $control['size']) {
                    return;
                }
                $verbs = $agentInbox->takeControls($runId, static function (string $msgId, string $from, string $reason) use ($log): void {
                    $log?->append(SubAgentTranscriptLog::T_STATUS, [
                        'status' => 'inbox',
                        'outcome' => 'dropped a control message',
                        'error' => sprintf('%s (id %s, claimed sender %s)', $reason, $msgId, $from),
                    ]);
                });
                $control['size'] = $agentInbox->size($runId);
            } catch (\InvalidArgumentException|\RuntimeException) {
                // A run whose id names no mailbox, or a mailbox gone unreadable:
                // it cannot be controlled, and it still runs.
                return;
            }
            foreach ($verbs as $verb) {
                if ($verb->text === 'cancel') {
                    // Who asked decides the wording: the user from the Agent
                    // View, or the agent that launched the run (`Subagents
                    // cancel`, roadmap 4.4).
                    $control['cancelledBy'] = $verb->from;
                }
                match ($verb->text) {
                    'cancel' => $control['cancel'] = true,
                    'pause' => $control['paused'] = true,
                    'resume' => $control['paused'] = false,
                    \SugarCraft\Code\Agents\Live\AgentInbox::BACKGROUND_VERB => $control['background'] = true,
                    default => null,
                };
            }
        };
        // Pause is CAPPED: the parent's Task call blocks on this run, so a
        // pause left on would hang the parent turn. It holds for at most
        // ten minutes, feeding the parent's no-progress watchdog a heartbeat
        // every slice, and then the run goes on by itself.
        $pauseCapSeconds = 600.0;
        // P-E3: `background` (Ctrl+X b) stops the run where a soft cancel
        // would, and the failure boundary below hands the saved run to a
        // background session — only for a run the main conversation
        // delegated, on a launch that can start one; any other run is told
        // so on its line and goes on here.
        $limited = $this->isLimited();
        $canBackground = $this->backgroundSupervisor !== null && $this->engine !== null && $this->delegationDepth === 0 && !$limited;
        $promoteIfAsked = static function () use (&$control, $canBackground, $limited, $record, $log): void {
            if (!$control['background']) {
                return;
            }
            if ($canBackground) {
                // The request stays set: a stop point that swallows the throw
                // (a reply continuation, a best-effort compaction) leaves it
                // for the next one rather than dropping the user's request.
                throw new \SugarCraft\Code\Support\RunPromotedToBackground();
            }
            $control['background'] = false;
            $why = $limited
                ? 'cannot move to the background: the conversation has the tool limits of a chat channel, and a background session would not keep them'
                : 'cannot move to the background: only a run the main conversation delegated can, on a launch that starts background sessions';
            $record('⧗ ' . $why, ActivityItem::text('⧗ ' . $why));
            $log?->append(SubAgentTranscriptLog::T_STATUS, ['status' => 'inbox', 'outcome' => 'stayed in the foreground', 'error' => $why]);
        };
        // The provider reply in flight is no reason to make the parent wait:
        // a detach that arrives while the reply streams abandons it, and the
        // background session asks for it again from the saved conversation,
        // which never held the partial reply. Only while the step is still
        // the reply, from its start to its first tool: once a tool has run,
        // stopping before the step is saved would make the session run that
        // tool again, so a detach then waits for the next tool start or step.
        // A delta that arrives during a tool is a nested run's relay, or the
        // heartbeat's empty beat, never this run's reply.
        // A holder, not a bare bool: the flag is flipped by the event
        // closures below, which a by-reference capture of a literal `false`
        // hides from static analysis (it reads the guard as always false).
        $step = new \ArrayObject(['replying' => false]);
        $promoteMidReply = static function () use (&$control, $step, $canBackground, $promoteIfAsked): void {
            if ($step['replying'] === true && $control['background'] && $canBackground) {
                $promoteIfAsked();
            }
        };
        $stopIfControlled = static function (bool $stepBoundary) use (
            &$control, $readControls, $controlClock, $pauseCapSeconds, $record, $log, $orphanGuard, $onHeartbeat, $promoteIfAsked,
        ): void {
            $readControls(true);
            if ($control['cancel']) {
                throw new \SugarCraft\Code\Support\ToolCallCancelled();
            }
            $promoteIfAsked();
            if (!$stepBoundary || !$control['paused']) {
                return;
            }

            $until = $controlClock() + $pauseCapSeconds;
            $record('⏸ paused by the user · auto-resumes in 10 min', ActivityItem::text('⏸ paused by the user · auto-resumes in 10 min'));
            $log?->append(SubAgentTranscriptLog::T_STATUS, ['status' => 'paused', 'outcome' => 'paused by the user', 'error' => null]);
            while ($control['paused']) {
                $left = $until - $controlClock();
                if ($left <= 0.0) {
                    $control['paused'] = false;
                    $record('▶ resumed: the 10 min pause cap ran out', ActivityItem::text('▶ resumed: the pause cap ran out'));
                    $log?->append(SubAgentTranscriptLog::T_STATUS, ['status' => 'resumed', 'outcome' => 'resumed after the 10 min pause cap', 'error' => null]);

                    return;
                }
                $orphanGuard();
                if ($onHeartbeat !== null) {
                    $onHeartbeat();
                }
                usleep((int) (min(1.0, $left) * 1_000_000));
                $readControls(true);
                if ($control['cancel']) {
                    throw new \SugarCraft\Code\Support\ToolCallCancelled();
                }
                $promoteIfAsked();
            }
            $record('▶ resumed by the user', ActivityItem::text('▶ resumed by the user'));
            $log?->append(SubAgentTranscriptLog::T_STATUS, ['status' => 'resumed', 'outcome' => 'resumed by the user', 'error' => null]);
        };

        // Roadmap 4.5: a member of a parallel batch joins the batch's board.
        // $boardSeat is never read again: it is a local so that the binding
        // lives exactly as long as this run, as $seat does above.
        [$tools, $boardSeat] = $this->joinBoard($tools, $manager, $subAgent, $held);

        // Computed once: a run moved to the background hands the same seed to
        // the session that continues it.
        $affinityKey = $this->affinityKey ?? self::subAgentAffinityKey($parentSessionId, $subAgent->id);

        // The widened engine describes the DELEGATION — tools, step cap,
        // sibling spend mirror, usage observer, inbox — not one attempt,
        // so the blank-return resume loop below re-asks on this same
        // object with the grown transcript.
        $runEngine = $engine
            ->withTools($tools)
            ->withMaxSteps($maxTurns)
            ->withSiblingSpend($this->siblingSpend)
            ->withStepUsageObserver($observeUsage)
            ->withChunkUsageObserver($observeChunkUsage)
            ->withTurnInbox($turnInbox)
            // Its own affinity header, not the parent's: siblings no longer
            // pile onto the parent's backend, and this run's own requests
            // still share one warm prefix. The session id stays the parent's.
            ->withAffinityKey($affinityKey);

        // A blank final report used to end the delegation as a refusal on
        // the spot; the same policy the pooled stage path applies now
        // re-asks the silent session with one "continue", on the SAME
        // conversation, before the honest stall refusal may fire. A blank
        // turn the spend cap stopped is not re-asked either: the cap branch
        // below wins, as it did before this policy existed.
        // {@see BlankReturnResume}
        $blankResume = new BlankReturnResume();
        $blankUsages = [];
        $attemptMessages = $messages;
        $heard = StopAtRefusal::timesHeard();

        while (true) {
            try {
                $turn = $runEngine->completeTranscript(
                    $attemptMessages,
                        // "Reject & stop" on a call of this agent ends it with the turn.
                        stopRequested: static fn (): bool => StopAtRefusal::timesHeard() > $heard,
                        // SubAgentActivity is deliberately NOT in this signature:
                        // a nested Task (roadmap 4.7-3) keeps the delegating run's
                        // emitter (EngineBackend::turnTools() leaves a pre-bound
                        // emitter in place below depth 0), so its frames go
                        // straight to the parent and never reach this channel.
                        // SpendCapBreached IS: the run's own cap check emits it, and
                        // a narrower type here made that emit a TypeError that
                        // surfaced as an unexplained "failed" (audit B4).
                        // ContextLedgerChanged too (roadmap 3.B-5): a run on its
                        // ephemeral ledger reports each prune as it lands, for
                        // the same reason — it is the run's own view, shown to
                        // nobody, so it is taken and dropped here.
                        // ToolProgress too: EngineBackend::turnTools() binds its
                        // live shell-tail emitter to every AcceptsToolProgress
                        // tool (Bash included) through this channel, and a
                        // narrower type made every sub-agent Bash that printed
                        // output die with a TypeError after the command had
                        // started. A tail frame only proves the run is alive.
                        onEvent: static function (ToolStarted|ToolFinished|SpendCapBreached|\SugarCraft\Code\Events\ContextLedgerChanged|ToolProgress $event) use ($step, $onProgress, $stopIfCancelled, $stopIfControlled, $record, $foldThink, &$capStop, &$thinking, &$stats, $subAgent, $log, $flushLog, $phases, $paths): void {
                            if ($event instanceof \SugarCraft\Code\Events\ContextLedgerChanged) {
                                return;
                            }
                            if ($event instanceof ToolProgress) {
                                $onProgress();

                                return;
                            }
                            // Before the call runs; a throw from a finished
                            // event would only become that call's result.
                            if ($event instanceof ToolStarted) {
                                $step['replying'] = false;
                                $stopIfCancelled();
                                $stopIfControlled(false);
                            }
                            $onProgress();
                            // A tool boundary ends the thought before it: the
                            // next burst opens under a fresh label.
                            $closeThought = static function () use ($foldThink, &$thinking): void {
                                $foldThink();
                                $thinking = false;
                            };
                            if ($event instanceof SpendCapBreached) {
                                $capStop = $event;
                                $closeThought();
                                $record(sprintf('stopped: spend cap $%.4f reached ($%.4f spent)', $event->capUsd, $event->spentUsd), null);

                                return;
                            }
                            if ($event instanceof ToolStarted) {
                                $phases->toolStarted();
                                $closeThought();
                                $flushLog();
                                $log?->toolCall($event->toolCallId, $event->toolName, $event->arguments);
                                $label = self::describeCall($event, $paths);
                                self::trackCall($subAgent, $event, $label);
                                $stats['tools']++;
                                $record('-> '.$label, ActivityItem::toolStarted(
                                    $event->toolCallId,
                                    $event->toolName,
                                    ToolSummary::of($event->toolName, $event->arguments, $paths),
                                ));

                                return;
                            }
                            $phases->toolFinished();
                            $closeThought();
                            $log?->toolResult($event->toolCallId, $event->toolName, !$event->result->isError(), $event->result->content());
                            self::trackCall($subAgent, $event);
                            $record('<- '.$event->toolName.($event->result->isError() ? ' (error)' : ''), ActivityItem::toolFinished(
                                $event->toolCallId,
                                $event->toolName,
                                !$event->result->isError(),
                                $event->result->durationMs() ?? 0,
                            ));
                        },
                        onReasoning: static function (string $delta) use ($onProgress, $readControls, $promoteMidReply, &$think, $foldThink, $flushIfDue, &$logThought, $markStreaming): void {
                            $onProgress();
                            $readControls(false);
                            $promoteMidReply();
                            $logThought .= $delta;
                            // The heartbeat's "alive, nothing to show" frame is an
                            // empty delta ({@see EngineBackend::turnTools()}) — it
                            // carries no thought to fold, but it still ticks the
                            // frame buffer.
                            if ($delta !== '') {
                                $markStreaming();
                                $think .= $delta;
                                if (strlen($think) >= self::THINK_LINE_BYTES) {
                                    $foldThink();
                                }
                            }
                            $flushIfDue();
                        },
                        onHeartbeat: static function () use ($onHeartbeat, $readControls): void {
                            $readControls(false);
                            if ($onHeartbeat !== null) {
                                $onHeartbeat();
                            }
                        },
                        // P-B2: the run's prose, as `text` items — the parent's
                        // live line shows the newest fragment when the run is
                        // writing rather than calling tools. The row's output
                        // gets it too, per chunk: one `writing:` trail line
                        // holding the burst's newest
                        // text, so a prose-only run is live while it streams.
                        onToken: static function (string $delta) use ($onProgress, $readControls, $promoteMidReply, $buffer, $flushIfDue, &$logProse, $markStreaming, $subAgent, &$prose, &$proseBase, &$lines): void {
                            $onProgress();
                            $readControls(false);
                            $promoteMidReply();
                            $logProse .= $delta;
                            if ($delta !== '') {
                                $markStreaming();
                                $buffer->add(ActivityItem::text($delta));
                                $prose .= $delta;
                                // Bounded: only the newest THINK_LINE_BYTES show.
                                if (strlen($prose) > 4 * self::THINK_LINE_BYTES) {
                                    $prose = substr($prose, -2 * self::THINK_LINE_BYTES);
                                    // The byte cut can land inside a codepoint, and
                                    // tailClip() repairs only text it clips: shed the
                                    // stray continuation bytes here.
                                    $prose = ltrim($prose, "\x80..\xBF");
                                }
                                $shown = trim(self::tailClip((string) preg_replace('/\s+/', ' ', $prose), self::THINK_LINE_BYTES));
                                if ($shown !== '') {
                                    if ($proseBase === null) {
                                        $proseBase = $subAgent->output;
                                        $lines++;
                                    }
                                    $subAgent->output = self::appendActivity($proseBase, 'writing: ' . $shown);
                                }
                            }
                            $flushIfDue();
                        },
                        // P-B2: per-step stats from the turn loop's own step
                        // beat. Each step's start carries the loop's real step
                        // ceiling, and it ticks the frame buffer before the
                        // step's request goes out, so items waiting from the
                        // last step leave now rather than after a long call.
                        // The step count and token totals stay with the usage
                        // observer, which bills each step as it lands.
                        onStep: static function (\SugarCraft\Code\Events\StepStarted|\SugarCraft\Code\Events\UsageUpdated $event) use ($step, &$stats, $flushIfDue, $stopIfCancelled, $stopIfControlled, $phases): void {
                            if ($event instanceof \SugarCraft\Code\Events\StepStarted) {
                                $stopIfCancelled();
                                // The step boundary: where a pause holds.
                                $stopIfControlled(true);
                                $step['replying'] = true;
                                $phases->requestSent();
                                $stats['maxSteps'] = $event->maxSteps;
                            }
                            $flushIfDue();
                        },
                    );
            } catch (TurnInterrupted $failure) {
                // A run that failed part-way still billed every step it completed
                // (audit B4). The transcript holds those steps' assistant turns,
                // each with its own usage; the opening $attemptMessages are
                // skipped so a resumed run's earlier, already-billed steps are
                // not counted twice, and the blank attempts banked so far ride
                // the same total.
                $spent = Usage::sum([...$blankUsages, self::spentSince($failure->transcript, count($attemptMessages))]);
                self::bill($subAgent, $spent, $baseTokens, $baseCost);
                // P-E3: the user moved the run to the background. Saved like a
                // cancelled run, then continued by a background session.
                if ($failure->getPrevious() instanceof \SugarCraft\Code\Support\RunPromotedToBackground) {
                    [$worktreeNote, $keptWorktree] = $this->leaveWorktree($worktree, $agentName, \SugarCraft\Code\Agents\WorktreeRunEnd::Continuing);
                    $resume = $this->suspend($agentName, $failure->transcript, $resumes, $savedAs, $resumeId, $logPath, $runLedger, $keptWorktree);
                    // The text not yet written to the log belongs to the step
                    // the run stopped in, which the saved conversation does not
                    // hold: the session writes that step again, so logging it
                    // here would put the reply in the log twice.
                    $logProse = '';
                    $logThought = '';
                    $think = '';
                    // The log is complete before the session can append to it.
                    $foldThink();
                    $flushLog();
                    $inboxTrailer = $turnInbox?->trailer() ?? '';

                    return $this->moveToBackground(
                        $toolCallId,
                        $agentName,
                        $description,
                        $requestedModel,
                        $subAgent->task,
                        $resumeId,
                        $resume,
                        $stats['step'],
                        $startedAt,
                        $spent,
                        $finish,
                        ($inboxTrailer === '' ? '' : "\n\n" . $inboxTrailer) . $worktreeNote . $runNote,
                        $affinityKey,
                        $callMaxTurns,
                        $callTimeout,
                    );
                }
                $cancelled = $failure->getPrevious() instanceof \SugarCraft\Code\Support\ToolCallCancelled;
                $timedOut = $failure->getPrevious() instanceof \SugarCraft\Code\Support\RunTimedOut;
                $why = match (true) {
                    $timedOut => sprintf('sub-agent "%s" timed out: %s', $agentName, $failure->getMessage()),
                    !$cancelled => sprintf('sub-agent "%s" failed: %s', $agentName, $failure->getMessage()),
                    $control['cancel'] && $control['cancelledBy'] !== null && $control['cancelledBy'] !== \SugarCraft\Code\Agents\Live\AgentMessage::FROM_USER
                        => sprintf('sub-agent "%s" was cancelled by the agent that launched it (Subagents cancel)', $agentName),
                    default => sprintf('sub-agent "%s" was cancelled by the user (%s)', $agentName, $control['cancel'] ? 'from the Agent View' : 'Esc'),
                };
                [$worktreeNote, $keptWorktree] = $this->leaveWorktree($worktree, $agentName);
                $resume = $this->suspend($agentName, $failure->transcript, $resumes, $savedAs, $resumeId, $logPath, $runLedger, $keptWorktree);
                $finish(
                    $cancelled ? SubAgent::STATUS_STOPPED : SubAgent::STATUS_FAILED,
                    '',
                    $why,
                    $cancelled ? SubAgentActivity::OUTCOME_CANCELLED : SubAgentActivity::OUTCOME_FAILED,
                    $resumeId,
                );

                // P-D1: what the user told the run before it stopped is part of
                // why it stopped where it did.
                $inboxTrailer = $turnInbox?->trailer() ?? '';

                return $this->refusal(
                    $toolCallId,
                    $why . '. ' . $resume . $failureTail($failure->transcript) . ($inboxTrailer === '' ? '' : "\n\n" . $inboxTrailer) . $worktreeNote . $runNote,
                    self::elapsedMs($startedAt),
                    $spent,
                );
            }

            // The turn ended silently — no final report in hand. A blank
            // return is never useful output, so ask the SAME session to
            // continue, up to the shared cap; any non-blank report resets
            // the streak. The dashboard row below stays the run's honest
            // OUTCOME_EMPTY record; the refusal names the stall.
            $attemptOutput = trim($turn->reply->content);

            if ($attemptOutput !== '') {
                $blankResume->nonBlank();

                break;
            }

            // A run the spend cap stopped outranks the blank policy: the
            // finish below turns that stop into the cap refusal as-is. So does
            // the user's "Reject & stop", after which nothing more is asked.
            if ($capStop !== null || StopAtRefusal::timesHeard() > $heard) {
                break;
            }

            if (!$blankResume->observeBlank()) {
                break;
            }

            $blankUsages[] = $turn->reply->usage;
            $record(sprintf('⧗ blank return #%d — resumed the same session with "continue"', $blankResume->blankStreak()), null);
            $log?->append(SubAgentTranscriptLog::T_STATUS, [
                'status' => 'blank-resume',
                'outcome' => 'resumed the same session after a silent turn',
                'error' => null,
            ]);
            $attemptMessages = [...$turn->transcript, UserMessage::harness(BlankReturnResume::INSTRUCTION)];
        }
        // @endregion run

        // @region finish
        $reply = $turn->reply;
        // The blank attempts billed their own steps already; the report row
        // carries the whole delegation's spend. With no blank banked this is
        // byte-identical to the old single-usage assignment (Usage::sum
        // returns its first non-null entry unchanged).
        $spent = $blankUsages === [] ? $reply->usage : Usage::sum([...$blankUsages, $reply->usage]);
        self::bill($subAgent, $spent, $baseTokens, $baseCost);
        // Saved before the finished frame goes out, so the frame can name
        // the id a later Task call resumes it by (every path below saves).
        // Roadmap 4.9: the run's worktree, removed when it holds no work and
        // kept — and named, below and in the suspension — when it does. A run
        // that a cap or silence ended is one a resume would go on with.
        $delivered = $capStop === null && !$reply->stepsTruncated && trim($reply->content) !== '';
        [$worktreeNote, $keptWorktree] = $this->leaveWorktree(
            $worktree,
            $agentName,
            $delivered ? \SugarCraft\Code\Agents\WorktreeRunEnd::Finished : \SugarCraft\Code\Agents\WorktreeRunEnd::Stopped,
        );
        // Roadmap 3.B-5: with the ledger the run ended on — its refs fixed
        // over the transcript saved beside it — so a resume keeps its view.
        $resume = $this->suspend($agentName, $turn->transcript, $resumes, $savedAs, $resumeId, $logPath, $runLedger === null ? null : ($reply->contextLedger ?? $runLedger), $keptWorktree);
        // P-D1: what the user told the run while it worked, on every return
        // below as on the failure path — the harness's note, so it goes
        // outside the report's fence.
        $inboxTrailer = $turnInbox?->trailer() ?? '';
        $inboxNote = ($inboxTrailer === '' ? '' : "\n\n" . $inboxTrailer) . $worktreeNote . $runNote;

        if ($capStop !== null) {
            $why = sprintf(
                'sub-agent "%s" was stopped by the session spend cap after %d provider call%s ($%.4f spent of a $%.4f cap);'
                . ' any work it did is in the tree but was not summarised',
                $agentName,
                $capStop->completedCalls,
                $capStop->completedCalls === 1 ? '' : 's',
                $capStop->spentUsd,
                $capStop->capUsd,
            );
            $finish(SubAgent::STATUS_FAILED, '', $why, SubAgentActivity::OUTCOME_FAILED, $resumeId);

            return $this->refusal(
                $toolCallId,
                $why . '. ' . $resume . $failureTail($turn->transcript) . $inboxNote,
                self::elapsedMs($startedAt),
                $spent,
            );
        }

        $content = trim($reply->content);
        // A run its step cap stopped reported where it stopped, not that it
        // finished: its own outcome, so the Agents pane and the transcript
        // log can say so instead of reading it as done.
        $finish(
            SubAgent::STATUS_COMPLETE,
            $content,
            null,
            match (true) {
                $content === '' => SubAgentActivity::OUTCOME_EMPTY,
                $reply->stepsTruncated => SubAgentActivity::OUTCOME_STEP_CAP,
                default => SubAgentActivity::OUTCOME_COMPLETE,
            },
            $resumeId,
        );

        if ($content === '') {
            // Reached only when the blank policy gave up: the run went silent
            // ten times in a row and the continue-resumes did not wake it.
            return $this->refusal($toolCallId, sprintf(
                'sub-agent "%s" ended without a final report%s; any work it did is in the tree'
                . ' but was not summarised. %s',
                $agentName,
                $maxTurns === null ? '' : sprintf(' (step cap %d)', $maxTurns),
                $resume,
            ) . $blankResume->stallNote() . $failureTail($turn->transcript) . $inboxNote, self::elapsedMs($startedAt), $spent);
        }

        // A run that hit its step cap now ENDS IN A SUMMARY rather than in
        // silence: the engine makes one no-tools request asking what is done,
        // what remains and what comes next (WAVE_PLAN_2 §5), so $content is no
        // longer empty there and the refusal above no longer catches it. The
        // summary is the report — it is exactly what the caller needs — but
        // the run is still unfinished, so it keeps its resume id rather than
        // forgetting it: dropping resumability is the regression the summary
        // would otherwise have introduced.
        //
        // A run that FINISHED keeps its id too (step 4.7-1). A report used to
        // forget the suspension, so a follow-up question to the agent that
        // just did the work — "and the other module?", "fix what you found" —
        // started a stranger from nothing and paid for every read again.
        // Every run is now saved and its report names the id; the store's
        // age and count caps ({@see SuspendedDelegations}) bound the cost.
        //
        // The report re-enters the parent's conversation as foreign bytes,
        // so it is fenced (step 0.15) - before the harness's own step-cap
        // note is appended, which stays outside the fence. The dashboard row
        // ($finish above) keeps the raw report: it is read by a human, not
        // replayed to a model.
        $content = \SugarCraft\Code\Context\DelegatedOutputFence::wrap($content);
        if ($reply->stepsTruncated) {
            $content .= sprintf(
                "\n\n[sub-agent \"%s\" stopped at its step cap (%d); the above is its own summary of where it stopped. %s.]",
                $agentName,
                (int) $maxTurns,
                $resume,
            );
        } else {
            $content .= sprintf(
                "\n\n[sub-agent \"%s\" finished; to follow up with it in the same conversation instead of starting over: %s.]",
                $agentName,
                $resume,
            );
        }
        // The run kept its reports in the end; the nudge it needed is part of
        // the record, outside the fence like the step-cap note. Empty string
        // when the session never went silent, so the report is byte-identical.
        $content .= $blankResume->resumedNote();
        $content .= $inboxNote;

        return new ToolResult(
            toolCallId: $toolCallId,
            content: $content,
            isError: false,
            durationMs: self::elapsedMs($startedAt),
            usage: $spent,
        );
        // @endregion finish
    }

    /**
     * Whether the roster already carries a `Memory` tool — either
     * the session's instance the loop re-bound, or (before any re-bind could
     * apply) one the granted roster named itself. The auto-grant adds exactly
     * one instance and only when none is present, so a run never holds two
     * memories.
     *
     * @param list<Tool> $tools
     */
    private static function carriesMemoryTool(array $tools): bool
    {
        foreach ($tools as $tool) {
            if ($tool instanceof MemoryTool) {
                return true;
            }
        }

        return false;
    }

    /**
     * The deny floor for the `Memory` auto-grant, derived the same
     * way {@see AgentManager::resolveGrantedTools()} reads `disallowedTools`:
     * a denial without an argument pattern that names the tool by its exact or
     * wildcard name denies it; a scoped denial is left to the per-call gate.
     * Without this, a preset that both declares `memory:` and writes `Memory`
     * into `disallowedTools` would have the manager filter the tool out of its
     * granted roster only for the auto-grant to hand it back — and with the
     * engine's own tool set passing through unfiltered when the preset named no
     * tools, the silent-roster case would carry it anyway.
     */
    private static function memoryToolDenied(Agent $agent): bool
    {
        foreach ($agent->disallowedTools as $denial) {
            $rule = new PermissionRule((string) $denial, PermissionAction::Deny);
            if ($rule->argumentPattern() === null
                && PermissionRule::matchesToolName($rule->toolNamePattern(), MemoryTool::NAME)) {
                return true;
            }
        }

        return false;
    }

    /**
     * $tools with every {@see AcceptsInstructionLoader} copy re-pointed at
     * $engine's loader (ISS-065, the full fix) — which
     * {@see \SugarCraft\Code\Backend\EngineBackend::turnTools()} set to the
     * session's {@see \SugarCraft\Code\Context\InstructionFileLoader::forDelegationView()
     * delegation view}. An engine with no loader (a standalone tool set, an
     * embedder) leaves the roster untouched: there is no parent set to spare.
     *
     * @param list<Tool> $tools
     *
     * @return list<Tool>
     */
    private static function repointedAtDelegationLoader(array $tools, EngineBackend $engine): array
    {
        $view = $engine->instructionLoader();
        if ($view === null) {
            return $tools;
        }
        foreach ($tools as $k => $tool) {
            if ($tool instanceof AcceptsInstructionLoader) {
                $tools[$k] = $tool->withInstructionLoader($view);
            }
        }

        return $tools;
    }

    /**
     * The git worktree an `isolation: worktree` run works in (roadmap 4.9):
     * the one its suspension kept when it is still there, else a new one for
     * this run. Answers it, or null and why the run cannot be isolated.
     * G2 (wf-g2g3): the body lives in {@see WorktreeIsolation} — the one
     * copy that workflow stages run through too; this is the Task seam.
     *
     * @return array{0: array{id: string, path: string, scratch: ?string, gone: string}|null, 1: string}
     */
    private function enterWorktree(SubAgent $subAgent, mixed $kept): array
    {
        return \SugarCraft\Code\Agents\WorktreeIsolation::enter($this->worktreeManager, $subAgent->agent->name, $subAgent->id, $kept);
    }

    /**
     * The end of an isolated run (roadmap 4.9): its worktree is removed with
     * its branch when it holds no work, and kept otherwise — never deleted
     * with changes in it. Answers the note the result carries (empty when
     * nothing remains) and the id of a kept tree, for the suspension.
     * G2 (wf-g2g3): the body lives in {@see WorktreeIsolation} — the one
     * copy that workflow stages run through too; this is the Task seam.
     *
     * @param array{id: string, path: string}|null $worktree
     * @return array{0: string, 1: ?string}
     */
    private function leaveWorktree(?array $worktree, string $agentName, \SugarCraft\Code\Agents\WorktreeRunEnd $end = \SugarCraft\Code\Agents\WorktreeRunEnd::Stopped): array
    {
        return \SugarCraft\Code\Agents\WorktreeIsolation::leave($this->worktreeManager, $worktree, $agentName, $end);
    }

    /**
     * The model a delegated run must be pinned to, or null to stay on the
     * session's current one — and, when the session's provider cannot serve
     * the model the call or the agent asked for, what to tell the caller
     * about running on the session's model instead (roadmap 4.1-1, relaxed
     * from a refusal to a fallback: a preset copied from Claude Code says
     * `model: sonnet`, and refusing it on a self-hosted server stopped the
     * work for want of a model the session already had).
     *
     * First of: the call's own `model` argument, the agent's model when it
     * names one ({@see \SugarCraft\Code\Agents\Agent::$inheritsModel} —
     * a preset's `model:` or the `subagentModel` setting), the session's
     * model; a name the operator's `modelAliases` maps is routed to its
     * target first. The asked-for model is honoured unless it plainly cannot be:
     * a Claude Code tier alias no model of this session's tier answers to,
     * a server that reports serving another ({@see EngineBackend::servedModel()}),
     * a single-model server ({@see EngineBackend::servesOneModel()}), or an
     * id no provider could take (whitespace or control bytes). Decided from
     * what the provider already knows — never a request per delegation.
     *
     * @return array{0: ?string, 1: ?array{asked: string, note: string}, 2: \SugarCraft\Code\Agents\ModelDecision}
     *         [model to pin, the fallback taken (null when none), the decision]
     */
    private static function chooseModel(EngineBackend $engine, \SugarCraft\Code\Agents\Agent $agent, string $requested): array
    {
        // The ladder itself lives in {@see \SugarCraft\Code\Agents\ModelChoice}
        // — the one copy workflow stages and commands consult too. This wrapper
        // only phrases the fallback the way a delegation phrases it: an
        // annotated note the run continues past.
        $decision = \SugarCraft\Code\Agents\ModelChoice::decide($engine, $agent, $requested);
        if (!$decision->fellBack()) {
            return [$decision->pin, null, $decision];
        }

        return [null, [
            'asked' => $decision->asked,
            'note' => sprintf(
                'model: %s (%s asked for "%s", %s; the run used this session\'s model instead)',
                $engine->servedModel() ?? $engine->model(),
                $decision->origin,
                $decision->asked,
                (string) $decision->why(),
            ),
        ], $decision];
    }

    /**
     * What the run billed in the steps it completed after the first $from
     * messages of $transcript — the opening turns (and, on a resume, the
     * saved run's own steps, billed by the Task call that made them).
     *
     * @param list<\SugarCraft\Code\Messages\Message> $transcript
     */
    private static function spentSince(array $transcript, int $from): ?Usage
    {
        $usages = [];
        foreach (array_slice($transcript, $from) as $message) {
            if ($message instanceof AssistantMessage) {
                $usages[] = $message->usage();
            }
        }

        return Usage::sum($usages);
    }

    /**
     * Settle the run's spend onto its row (the Agents dashboard reads it):
     * the baseline the row carried before the run plus what the run billed,
     * REPLACING the live count {@see runOnEngine()}'s usage observer kept, so
     * the settled figure is the authority and nothing is counted twice.
     */
    private static function bill(SubAgent $subAgent, ?Usage $spent, int $baseTokens = 0, float $baseCost = 0.0): void
    {
        $subAgent->tokensUsed = $baseTokens + ($spent->totalTokens ?? 0);
        $subAgent->costUsd = $baseCost + ($spent->costUsd ?? 0.0);
    }

    /**
     * Keep the run's recent-call list current: a started call is appended
     * as running, its finish marks the SAME entry (matched by call id) ok or
     * error, and only the newest {@see SubAgentActivity::MAX_CALLS} are kept.
     * The list is what the Tools pane shows for this run.
     *
     * @param string $label what to show of a started call ({@see describeCall()})
     */
    private static function trackCall(SubAgent $subAgent, ToolStarted|ToolFinished $event, string $label = ''): void
    {
        $calls = $subAgent->recentCalls;
        if ($event instanceof ToolStarted) {
            $calls[] = [
                'id' => $event->toolCallId,
                'label' => $label,
                'state' => SubAgentActivity::CALL_RUNNING,
                'at' => time(),
            ];
            $subAgent->recentCalls = array_slice($calls, -SubAgentActivity::MAX_CALLS);

            return;
        }

        for ($i = count($calls) - 1; $i >= 0; $i--) {
            if ($calls[$i]['id'] === $event->toolCallId && $calls[$i]['state'] === SubAgentActivity::CALL_RUNNING) {
                $calls[$i]['state'] = $event->result->isError() ? SubAgentActivity::CALL_ERROR : SubAgentActivity::CALL_OK;
                $subAgent->recentCalls = $calls;

                return;
            }
        }
    }

    /**
     * One tool call as a trail line: the model's own description when it
     * gave one (`Bash: List files`), else the call's argument dump
     * (`Read(path: "src/x.php")`) — the same one-liner the chat shows, so a
     * sub-agent's trail reads like the transcript rather than a bare name.
     * A path is shown the way the transcript shows it, too.
     */
    private static function describeCall(ToolStarted $event, \SugarCraft\Code\Tui\DisplayPath $paths): string
    {
        $arguments = $event->arguments;
        foreach (['file_path', 'path'] as $key) {
            if (is_string($arguments[$key] ?? null) && $arguments[$key] !== '') {
                $arguments[$key] = $paths->short($arguments[$key]);
            }
        }
        $described = \SugarCraft\Code\Message::describeToolCall(new \SugarCraft\Code\ToolCall($event->toolName, $arguments));

        return str_starts_with($described, $event->toolName . '(')
            ? $described
            : $event->toolName . ': ' . $described;
    }

    /**
     * Save a run that ended without a report and say how to continue it — or,
     * if it cannot be saved, say plainly that it cannot be resumed.
     *
     * @param list<\SugarCraft\Code\Messages\Message> $transcript
     * @param string|null $savedId set to the id it was saved under; null when it could not be saved
     * @param string|null $transcriptLog the run's log, which a resume keeps writing (P-C1)
     * @param \SugarCraft\Code\Context\Pruning\ContextLedger|null $ledger the run's ephemeral
     *        ledger (roadmap 3.B-5), which a resume continues on; null when it kept none
     * @param string|null $worktree the id of the worktree the run kept (roadmap 4.9),
     *        which a resume works in again; null when it kept none
     */
    private function suspend(string $agentName, array $transcript, int $resumes, ?string $id, ?string &$savedId = null, ?string $transcriptLog = null, ?\SugarCraft\Code\Context\Pruning\ContextLedger $ledger = null, ?string $worktree = null): string
    {
        $savedId = null;
        try {
            $id = $this->suspendedStore()->save($agentName, $transcript, $resumes, $id, $transcriptLog, $ledger, $worktree);
        } catch (\RuntimeException $unsaved) {
            return 'It CANNOT be resumed (the run could not be saved: ' . $unsaved->getMessage() . '); start a new Task instead';
        }
        $savedId = $id;

        return sprintf(
            'Resume it by calling Task again with "resume": "%s" and agent "%s"%s',
            $id,
            $agentName,
            $resumes > 0 ? sprintf(' (it has been resumed %d time%s)', $resumes, $resumes === 1 ? '' : 's') : '',
        );
    }

    private function suspendedStore(): SuspendedDelegations
    {
        return $this->suspended ?? SuspendedDelegations::new();
    }

    private function settle(SubAgent $subAgent, string $status, string $output, ?string $error): void
    {
        $subAgent->status = $status;
        $subAgent->output = $output;
        $subAgent->error = $error;
        $subAgent->completedAt = new \DateTimeImmutable();
    }

    /**
     * Append one trail line to the rolling activity buffer, oldest lines
     * evicting from the head once the buffer passes {@see ACTIVITY_TAIL_BYTES}.
     * Whole-line eviction, never a byte slice: a cut mid-codepoint is exactly
     * the invalid UTF-8 the width-computing renderers trip over.
     */
    private static function appendActivity(string $current, string $line): string
    {
        $lines = $current === '' ? [] : explode("\n", $current);
        $lines[] = $line;

        $grown = implode("\n", $lines);
        while (strlen($grown) > self::ACTIVITY_TAIL_BYTES && count($lines) > 1) {
            $lines = array_slice($lines, 1);
            $grown = implode("\n", $lines);
        }

        return $grown;
    }

    /**
     * $write with its time charged to the run's `parent` phase. Both of the
     * run's writers to its parent go through this: a frame write blocks when
     * the parent has stopped draining the socket, and that wait is the
     * parent's, not the run's.
     */
    private static function chargedToParent(AgentPhaseClock $phases, \Closure $write): \Closure
    {
        return static function (mixed ...$args) use ($phases, $write): void {
            $phases->during(SubAgentActivity::STAT_PARENT_SECONDS, static fn (): mixed => $write(...$args));
        };
    }

    /**
     * Keep the last $bytes of $text, byte-bounded for the wire, prepending the
     * ellipsis and dropping any leading fragment of a split codepoint (the
     * empty-pattern /u probe is the established validity oracle).
     */
    private static function tailClip(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }

        if ($bytes <= self::ELLIPSIS_BYTES) {
            return ''; // the cap fits the marker alone or less — nothing displayable survives
        }

        $cut = substr($text, -($bytes - self::ELLIPSIS_BYTES));
        while ($cut !== '' && preg_match('//u', $cut) !== 1) {
            $cut = substr($cut, 1);
        }

        return '…' . $cut;
    }

    /**
     * The task's first line, byte-bounded, for the started frame's display
     * snippet — the delegated prompt can be pages, and a dashboard row shows
     * one.
     */
    private static function snippet(string $text, int $bytes): string
    {
        $first = strtok($text, "\r\n");
        $first = $first === false ? '' : trim($first);
        if (strlen($first) <= $bytes) {
            return $first;
        }

        if ($bytes < self::ELLIPSIS_BYTES) {
            return ''; // a cap below the marker cannot carry even the dots
        }

        $cut = substr($first, 0, $bytes - self::ELLIPSIS_BYTES);
        while ($cut !== '' && preg_match('//u', $cut) !== 1) {
            $cut = substr($cut, 0, -1);
        }

        return $cut . '…';
    }

    private static function elapsedMs(float $startedAt): int
    {
        return (int) round((microtime(true) - $startedAt) * 1000);
    }

    /**
     * @param non-empty-string $why
     */
    private function refusal(string $toolCallId, string $why, ?int $durationMs = null, ?Usage $spent = null): ToolResult
    {
        return new ToolResult(
            toolCallId: $toolCallId,
            content: 'Error: Task refused — ' . $why,
            isError: true,
            durationMs: $durationMs,
            // A refusal after a run still carries what the run spent: failing
            // does not un-bill it (audit B4).
            usage: $spent,
        );
    }

    /**
     * Comma-joined names of every agent the bound manager currently answers.
     */
    private function rosterNames(): string
    {
        $names = [];
        foreach ($this->agentManager?->all() ?? [] as $agent) {
            $names[] = $agent->name;
        }
        sort($names);

        return $names === [] ? 'none' : implode(', ', $names);
    }
}
