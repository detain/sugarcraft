<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Schema;

use SugarCraft\Code\Media\MediaKind;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Protocol\StoredTranscript;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Host\Runs\RunAddress;
use SugarCraft\Code\Tools\BuiltIn\AskUserTool;
use SugarCraft\Code\Workflows\WorkflowStep;

/**
 * The shapes several methods and events share, published once under the
 * schema's `$defs` and referenced by name ({@see Schema::ref()}).
 */
final class Definitions
{
    public const SESSION_ID = 'SessionId';
    public const PERMISSION_MODE = 'PermissionMode';
    public const SESSION_SUMMARY = 'SessionSummary';
    public const PENDING_ASK = 'PendingAsk';
    public const QUEUE_ENTRY = 'QueueEntry';
    public const SNAPSHOT = 'SessionSnapshot';
    public const SUBSCRIPTION = 'Subscription';
    public const ADMISSION = 'Admission';
    public const MEMORY_ENTRY = 'MemoryEntry';
    public const ENVELOPE = 'EventEnvelope';
    public const ERROR = 'Error';
    public const USAGE = 'Usage';
    public const BACKGROUND_SESSION = 'BackgroundSession';
    public const BACKGROUND_SHELL = 'BackgroundShell';
    public const SCHEDULE = 'Schedule';
    public const MEDIA_REF = 'MediaRef';
    public const CONTEXT_SOURCES = 'ContextSources';
    public const TRUST_PROMPT = 'TrustPrompt';
    public const WORKFLOW_RUN = 'WorkflowRun';
    public const WORKFLOW_STEP = 'WorkflowStep';
    public const MESSAGE_REFUSAL = 'MessageRefusal';

    private function __construct()
    {
    }

    /** @return array<string, Schema> name => schema, sorted by name */
    public static function all(): array
    {
        $relayedBy = Schema::string()->describe('Set by the serve gateway when another project root\'s workspace host answered; absent for a viewer token.');
        $streamed = Schema::object([
            'partId' => Schema::string(),
            'offset' => Schema::integer(0),
            'text' => Schema::string(),
            'truncated' => Schema::boolean(),
        ], ['partId', 'offset', 'text']);
        $defs = [
            self::SESSION_ID => Schema::string(128)->describe('A session id: letters, digits, ".", "_" and "-".'),
            self::PERMISSION_MODE => Schema::enum(\array_map(static fn (PermissionMode $mode): string => $mode->value, PermissionMode::cases())),
            self::SESSION_SUMMARY => Schema::object([
                'id' => Schema::ref(self::SESSION_ID),
                'name' => Schema::string()->nullable(),
                'provider' => Schema::string()->nullable(),
                'model' => Schema::string()->nullable(),
                'effort' => Schema::string()->nullable()->describe('The reasoning effort `/effort` turns, `auto` when none is set; null when the model has no such dial or the session is closed.'),
                'fast' => Schema::boolean()->nullable()->describe('Whether `/fast` is on; null when the model has no fast lane or the session is closed.'),
                // C-AGT-4.c: the session's chosen primary agent — the live
                // host's /agent use override, null when none is set. Like the
                // model override it is host-lifetime state: a closed host
                // reports null, because the choice never persists (C-AGT-4.b
                // law), and the next launch starts on the default again.
                'agent' => Schema::string()->nullable(),
                'kind' => Schema::string()->nullable(),
                'parentId' => Schema::string()->nullable(),
                'parentName' => Schema::string()->nullable()->describe('Only on a sub-agent row of `session.list {nested}`: the name of the session it ran for.'),
                'children' => Schema::object([
                    'total' => Schema::integer(0),
                    'running' => Schema::integer(0),
                ], ['total', 'running'])->describe('The runs the session started, at any depth (`session.children`). Only on rows of `session.list {runs}`.'),
                'cwd' => Schema::string()->nullable()->describe('The directory the session was started in, which is where it runs; null when none was recorded, and for a viewer token.'),
                'createdAt' => Schema::string()->nullable(),
                'updatedAt' => Schema::string()->nullable(),
                'turns' => Schema::integer(0)->nullable(),
                'preview' => Schema::string()->nullable(),
                // C-SES-2.c: the FTS5 body-match snippet, present only on a
                // row read through `session.list {query}` with the full-text
                // path answering; null everywhere else.
                'snippet' => Schema::string()->nullable(),
                // C-WEB-4.f: the git branch the session was OPENED on, read
                // off the row's git_branch. Session-start state, never live —
                // no serve loop runs git, and an agent `git checkout` after
                // the launch does not move it.
                'branch' => Schema::string()->nullable(),
                // C-AGT-6.e (R13): the open pull request for that branch with
                // the CI rollup folded into one word, served from
                // PrStatusCache's off-summary refresh path — null until a
                // watch-registered refresh lands, and always null when gh
                // cannot answer. `checks` is pass|fail|pending.
                'pr' => Schema::object([
                    'number' => Schema::integer(0),
                    'state' => Schema::string(),
                    'url' => Schema::string(),
                    'checks' => Schema::enum(['pass', 'fail', 'pending']),
                ], ['number', 'state', 'url', 'checks'])->nullable(),
                'open' => Schema::boolean(),
                'status' => Schema::enum(['closed', 'idle', 'busy', 'waiting_permission']),
                'permissionMode' => Schema::ref(self::PERMISSION_MODE)->nullable(),
                'spentUsd' => Schema::number(0)->nullable(),
                // The ≥ companion of spentUsd (SES-1 law): true means the
                // figure is a lower bound. Read off the row's sticky
                // cost_unpriced cache, so it holds for closed sessions too.
                'spendUnpriced' => Schema::boolean(),
                // C-SES-7.e: the archive tray state and the incognito state.
                // archived reads the row's archived_at; ephemeral is true
                // only while an incognito host is open (it leaves no row to
                // say so once closed — that is the point).
                'archived' => Schema::boolean(),
                'ephemeral' => Schema::boolean(),
                // The store's pin flag, read off the row and set by
                // session.pin. The listing itself stays newest-first, which
                // is what its cursor pages by: a client puts the pinned ones
                // on top, as the terminal's picker does.
                'pinned' => Schema::boolean(),
                'root' => Schema::string()->describe('Set by the serve gateway on a session another project root\'s workspace host answered for.'),
            ], ['id', 'open', 'status']),
            self::PENDING_ASK => Schema::object([
                'askId' => Schema::string(16),
                'toolCallId' => Schema::string(),
                'tool' => Schema::string(),
                'arguments' => Schema::map(Schema::any()),
                'reason' => Schema::string(),
                'source' => Schema::string()->describe('`gate`, `hook:<names>`, or `tool:<name>` for a question the call puts itself (`AskUser`, `PlanExit`)'),
                'mode' => Schema::string(),
                'options' => Schema::arrayOf(Schema::enum(['once', 'always', 'reject'])),
            // C-WEB-7.d: the question's own answers, distinct from the verdict
            // list above — one name each so a client never confuses them.
            'choices' => Schema::arrayOf(Schema::string(AskUserTool::MAX_OPTION_CHARS), AskUserTool::MAX_OPTIONS)->describe('AskUser\'s own choices, in order, the first recommended; answer one with `permission.respond` reply `once` and the choice as the note. Absent for every other ask.'),
                'alwaysScope' => Schema::map(Schema::string())->describe('What an `always` covers: `tool`, and `pattern`, the scope to show with it - a rule pattern, or words for this exact call or for every call of the tool. `saves` is there when `remember: "user"` can save it as a rule; without it, saving would only be refused. `edit` is there when a narrower scope can be granted instead: the text an editor starts from, to be sent back edited as `permission.respond` `pattern`. A server that leaves it out does not read that field and would grant the whole offer.'),
                'askToken' => Schema::string(64)->describe('On a question relayed from a background run only: the asking it is. A daemon re-asks a re-issued call under the same `askId` with a fresh token, so `permission.respond` must echo this one; an answer naming another is refused `ask_reissued`.'),
                'runOnly' => Schema::enum([true])->describe('On a question relayed from a background run: an `always` to it holds for that run alone, because the conversation that started it is not open here or the run works in another directory. Without it that conversation remembers the answer too.'),
                'policyScope' => Schema::object([
                    'files' => Schema::arrayOf(Schema::string()),
                    'dirs' => Schema::arrayOf(Schema::string()),
                    'globs' => Schema::arrayOf(Schema::string())->describe('The directory of each wildcard subject, and each subject that is itself a directory; only a directory grant over it answers one. A frame without this list carries no scope.'),
                ], ['files', 'dirs'])->describe('The canonical absolute subjects of a `protect-files` policy question, present only when the question can be answered per file or per directory for the session; `permission.respond` `scope` picks which list the always applies to (`file` records `files` and nothing else; only `dir` records `dirs`). Session grants only — never written to disk, so `remember: "user"` is refused for one.'),
                'diff' => Schema::string()->describe('The server-computed unified diff of the proposed call, confined to the session root and capped at 32 KiB (beyond it, an omitted note naming the change size, never silence); absent when the call has no previewable outcome. Has real file line numbers, unlike a client-minted snippet diff.'),
                'origin' => Schema::object([
                    'agentId' => Schema::string(),
                    'agentName' => Schema::string(),
                    'parentCallId' => Schema::string(),
                ], ['agentId'])->describe('The delegated run that asked, when a sub-agent\'s question was relayed; absent for the turn\'s own.'),
                'principalId' => Schema::string()->describe('In a session people of a chat are authorized in (`session.authorize`): in whose turn the question came up, by the `id` their platform knows them by. Whether they or anybody else may answer it is decided by the policy of whoever answers.'),
                'alwaysAsks' => Schema::string()->describe('Why `always` is not among the options, in words to show; absent when it is, and for the model\'s own questions.'),
                'askedAt' => Schema::integer(1)->describe('When the question was put, in epoch seconds of the server\'s clock.'),
                'expiresAt' => Schema::integer(1)->describe('From when an answer is refused `ask_expired` and the call is rejected, in epoch seconds of the server\'s clock; absent on a relayed question that waits without limit.'),
                'withheld' => Schema::enum([true])->describe('Set for a client without the `approve` scope, which is told that a question is open and of which tool: its arguments, reason, diff, choices and options are left out.'),
            ], ['askId', 'toolCallId', 'tool', 'arguments', 'options']),
            self::TRUST_PROMPT => Schema::object([
                'askId' => Schema::string(16),
                'kind' => Schema::enum(['trust'])->describe('The marker that makes a `permission.asked` payload a project-trust prompt — answered by `context.trust`; `permission.respond` never sees these (they are not in the turn\'s question registry).'),
                'target' => Schema::enum(['mcp', 'mcp-pin', 'hooks', 'commands', 'settings'])->describe('Which grant door this prompt is about — the project `.mcp.json` census verdict (`mcp`), a drifted MCP command needing re-approval (`mcp-pin`, which answers through the same list), lifecycle hooks, `` !`cmd` `` command shell forms, or the project settings layer. A grant lands the root in that door\'s `trustedProject*` list (see the census in `Bootstrap::pendingProjectTrust`).'),
                'root' => Schema::string(4096)->describe('The project root the prompt is about — the exact string the grant writes into that door\'s trusted list; `.` for a viewer token.'),
                'reason' => Schema::string()->describe('Why the prompt was put, for the panel line.'),
                'status' => Schema::enum(['asked', 'granted', 'rejected'])->describe('`asked` while open; one answer settles it for the process (the once-per-(root, target) law — the other targets\' prompts stay open beside it).'),
                'persisted' => Schema::boolean()->describe('True when the answer wrote the user-tier trust list; a session grant or a refusal leaves it false.'),
            ], ['askId', 'kind', 'target', 'root', 'status']),
            self::QUEUE_ENTRY => Schema::object([
                'queueId' => Schema::string(32),
                'text' => Schema::string(),
                'position' => Schema::integer(1),
            ], ['queueId', 'text', 'position']),
            self::SNAPSHOT => Schema::object([
                'sessionId' => Schema::ref(self::SESSION_ID),
                'status' => Schema::enum(['idle', 'busy', 'waiting_permission']),
                'turnId' => Schema::string(),
                'messages' => Schema::arrayOf(Schema::map(Schema::any()))->describe('Transcript rows, as they are saved, with `checkpoint: true` on each prompt `/rewind --to <id>` can go back to; a paged snapshot carries only its window.'),
                'totalMessages' => Schema::integer(0)->describe('Paged snapshots: every row the session holds.'),
                'oldestIndex' => Schema::integer(0)->describe('Paged snapshots: index of the first carried row in the full history; appending never shifts it.'),
                'hasMoreOlder' => Schema::boolean()->describe('Paged snapshots: older rows exist; ask session.get with beforeIndex = oldestIndex.'),
                'queued' => Schema::arrayOf(Schema::string()),
                'spentUsd' => Schema::number(0),
                // The snapshot side of the same SES-1 ≥ law (docs-fix-1023
                // S2): SessionSnapshot has emitted this key since the SES-1
                // weld while the schema never named it — a typed client could
                // not see the bit. Present only when true.
                'spendUnpriced' => Schema::boolean()->describe('True only when the session billed a model with no price on file; spentUsd is then a lower bound. Absent means priced.'),
                'spendCapUsd' => Schema::number(0)->describe('What the session may spend before the server refuses a turn. Absent means no cap.'),
                'ephemeral' => Schema::boolean()->describe('True for an incognito session: a client keeps nothing of what is typed into it. Absent means false.'),
                'lastSeq' => Schema::integer(0),
                'permissionMode' => Schema::ref(self::PERMISSION_MODE)->nullable(),
                'pendingAsks' => Schema::arrayOf(Schema::ref(self::PENDING_ASK)),
                'queue' => Schema::arrayOf(Schema::ref(self::QUEUE_ENTRY)),
                'contextTokens' => Schema::integer(0)->describe('How many tokens the next request carries; mid-turn, what the current step\'s request carried.'),
                'contextWindow' => Schema::integer(1)->describe('The model\'s context window in tokens.'),
                'contextWindowAssumed' => Schema::boolean()->describe('True when the provider reports no window and contextWindow is a guess.'),
                'step' => Schema::integer(0)->describe('Mid-turn only: the step the running turn is on.'),
                'maxSteps' => Schema::integer(0)->describe('Mid-turn only: the running turn\'s step ceiling.'),
                'turnStartedAt' => Schema::integer(0)->describe('Mid-turn only: when the running turn started, in epoch milliseconds.'),
                'stopping' => Schema::boolean()->describe('Mid-turn only: true once the running turn or workflow run was asked to stop at its next step boundary. Absent means false.'),
                'live' => $streamed->describe('Mid-turn only: the reply streamed since the last row, and the byte offset in its part where that text starts. The next assistant.delta continues it. `truncated` when its start was too long to carry.'),
                'reasoning' => $streamed->describe('Mid-turn only: the same for the reasoning; the next reasoning.delta continues it.'),
                'steps' => Schema::arrayOf(Schema::object([
                    'toolCallId' => Schema::string(),
                    'offset' => Schema::integer(0),
                    'text' => Schema::string(),
                    'reasoning' => Schema::string(),
                ], ['toolCallId', 'offset', 'text', 'reasoning']))->describe('Mid-turn only: what streamed ahead of the running turn\'s tool calls, in order. No saved row has it; the calls themselves are in `messages`. Each names the call it stands before and the byte offset its text starts at. The oldest are left out when they are too long to carry.'),
                'subagents' => Schema::arrayOf(Schema::map(Schema::any())),
                // The snapshot side of the G4-C subagent-row cap (CWPD-2):
                // SessionFeed trims rows past MAX_SUBAGENT_ROWS and names the
                // counter only while a trimmed row is still unfinished, so an
                // untrimmed snapshot stays byte-identical across servers that
                // do not count yet.
                'subagentsDropped' => Schema::integer(1)->describe('Subagent rows the display cap evicted that have not since reported a terminal beat; named only while that count is non-zero. Absent can mean nothing was trimmed, or that every trimmed row has since finished.'),
                'readOnly' => Schema::object([
                    'reason' => Schema::enum([StoredTranscript::ROOT_MISSING]),
                    'root' => Schema::string()->describe('The directory that is gone; absent for a viewer token.'),
                ], ['reason'])->describe('Present on a session nothing can be sent to because the directory it belongs to no longer exists: the saved rows, with no events to follow. Every method that would run it is refused session_root_missing.'),
            ], ['sessionId', 'status', 'messages', 'lastSeq', 'pendingAsks', 'queue']),
            self::SUBSCRIPTION => Schema::oneOf(
                Schema::object([
                    'reset' => Schema::enum([true]),
                    'snapshot' => Schema::ref(self::SNAPSHOT),
                    'throughSeq' => Schema::integer(0),
                    'pendingAsks' => Schema::arrayOf(Schema::ref(self::PENDING_ASK)),
                    'root' => $relayedBy,
                ], ['reset', 'snapshot', 'throughSeq', 'pendingAsks'])->describe('Caught up from a snapshot; live from throughSeq.'),
                Schema::object([
                    'fromSeq' => Schema::integer(1),
                    'throughSeq' => Schema::integer(0),
                    'pendingAsks' => Schema::arrayOf(Schema::ref(self::PENDING_ASK)),
                    'root' => $relayedBy,
                ], ['fromSeq', 'throughSeq', 'pendingAsks'])->describe('Replaying from fromSeq through throughSeq, then live.'),
            ),
            self::ADMISSION => Schema::object([
                'admitted' => Schema::enum(['started', 'queued', 'steered', 'pending', 'handled']),
                'turnId' => Schema::string(),
                'messageId' => Schema::string(),
                'steerId' => Schema::string(),
                'queuePosition' => Schema::integer(1),
                'queueId' => Schema::string(32),
            ], ['admitted']),
            self::MEMORY_ENTRY => Schema::object([
                'id' => Schema::string(),
                'type' => Schema::string(),
                'tags' => Schema::arrayOf(Schema::string()),
                'scope' => Schema::enum(['user', 'project', 'agent']),
                'content' => Schema::string(),
                'createdAt' => Schema::string(),
                'modifiedAt' => Schema::string(),
                'source' => Schema::enum(['home', 'repo'])->describe('Which store holds the note: the repository\'s .candy-code/memory/ or the home directory.'),
            ], ['id', 'scope', 'content', 'source']),
            self::ENVELOPE => Schema::object([
                'sessionId' => Schema::ref(self::SESSION_ID)->nullable(),
                'seq' => Schema::integer(1)->describe('Durable session events only; gap-free per session.'),
                'type' => Schema::string(),
                'ts' => Schema::integer(0)->describe('Milliseconds since the epoch.'),
                'turnId' => Schema::string(),
                'durable' => Schema::boolean(),
                'data' => Schema::map(Schema::any()),
                'root' => Schema::string()->describe('Set by the serve gateway on an event relayed from another project root\'s workspace host.'),
            ], ['sessionId', 'type', 'ts', 'durable', 'data']),
            self::ERROR => Schema::object([
                'code' => Schema::integer(),
                'message' => Schema::string(),
                'data' => Schema::object([
                    'kind' => Schema::string(),
                    'retryable' => Schema::boolean(),
                    'retryAfterMs' => Schema::integer(0),
                ], ['kind']),
            ], ['code', 'message', 'data']),
            self::MESSAGE_REFUSAL => Schema::enum(RunAddress::REFUSALS)->describe('Why a message to a run would reach nobody. workflow: it has steps, and they are messaged one by one; command: a command reads none; starting: a background run that has not begun; finished: over, with nothing kept that continues it; session_over: a /bg session that reported its result; fork_over: a fork, which goes on as a session of its own; no_mailbox: this run or this server keeps no mailbox.'),
            self::WORKFLOW_RUN => Schema::object([
                'runId' => Schema::string(),
                'name' => Schema::string(),
                'status' => Schema::string()->describe('running, how it ended (completed, failed, paused, stopped, …), or interrupted: its process went away without a word.'),
                'stages' => Schema::arrayOf(Schema::object([
                    'name' => Schema::string(),
                    'status' => Schema::string()->describe('pending, `started` while it works, then how it ended; interrupted when its process ended first.'),
                    'round' => Schema::integer(1),
                    'error' => Schema::string()->nullable(),
                    'optional' => Schema::boolean()->describe('True when the stage failed and the run went on without it; absent otherwise.'),
                ], ['name', 'status', 'round', 'error']))->describe('The declared stages, in order.'),
                'optionalFailed' => Schema::integer(1)->describe('How many optional stages failed so far, those of included workflows too; absent when none did.'),
            ], ['runId', 'name', 'status', 'stages'])->describe('One run of a workflow, saved or written by the model.'),
            self::WORKFLOW_STEP => Schema::object([
                'stepId' => Schema::string(),
                'kind' => Schema::enum([WorkflowStep::KIND_AGENT, WorkflowStep::KIND_COMMAND]),
                'stage' => Schema::string(),
                'topStage' => Schema::string()->describe('The stage of the run it counts to: `stage`, or for a step of an included workflow the stage that includes it.'),
                'topRound' => Schema::integer(1)->describe('The round of that stage it ran in.'),
                'item' => Schema::string()->nullable()->describe('The fan-out item it works on.'),
                'step' => Schema::string()->nullable()->describe('The nested step, when the stage has some.'),
                'role' => Schema::string()->describe('The part it plays in its step, as the plan language names it (`vote 2`, `reviewer 1`, `fix`); empty for the only agent of a step.'),
                'label' => Schema::string()->describe('stage, item, step and role on one line.'),
                'round' => Schema::integer(1)->describe('The round of the innermost loop it is in, which may be one inside the stage.'),
                'attempt' => Schema::integer(1),
                'agent' => Schema::string()->describe('What its task is called.'),
                'model' => Schema::string(),
                'status' => Schema::string()->describe('running, completed, failed, timed_out, stopped, or interrupted: it was running when its process ended.'),
                'tokens' => Schema::integer(0),
                'cost' => Schema::number(0),
                'startedAt' => Schema::integer(0)->nullable()->describe('Unix milliseconds, as endedAt.'),
                'endedAt' => Schema::integer(0)->nullable(),
                'error' => Schema::string()->nullable(),
                'hasTranscript' => Schema::boolean()->describe('workflow.transcript reads it.'),
                'acceptsMessages' => Schema::boolean()->describe('workflow.message reaches it now.'),
                'refusal' => Schema::ref(self::MESSAGE_REFUSAL)->nullable(),
                'optional' => Schema::boolean()->describe('True when it did not complete and the run went on without its stage; absent otherwise.'),
            ], ['stepId', 'kind', 'stage', 'topStage', 'topRound', 'item', 'step', 'role', 'label', 'round', 'attempt', 'agent', 'model', 'status', 'tokens', 'cost', 'startedAt', 'endedAt', 'error', 'hasTranscript', 'acceptsMessages', 'refusal'])->describe('One agent of a workflow run across all its attempts, or one command.'),
            self::BACKGROUND_SESSION => Schema::object([
                'bgId' => Schema::string(),
                'name' => Schema::string(),
                'task' => Schema::string(),
                'status' => Schema::enum(\array_map(static fn (BackgroundSessionStatus $status): string => $status->value, BackgroundSessionStatus::cases())),
                'agent' => Schema::string(),
                'model' => Schema::string(),
                'tags' => Schema::arrayOf(Schema::string()),
                'workingDirectory' => Schema::string(),
                'createdAt' => Schema::string(),
                'completedAt' => Schema::string()->nullable(),
                'tokensUsed' => Schema::integer(0),
                'costUsd' => Schema::number(0),
                // SES-1 ≥ law on the bg row: present ONLY when the daemon
                // billed an unpriced model, so costUsd is a lower bound
                // ({@see SessionSnapshot::shape()} carries the same bit on
                // the snapshot); absent means priced.
                'spendUnpriced' => Schema::boolean()->describe('True only when the session\'s model had no price on file; absent means the cost is an exact bill.'),
                'error' => Schema::string()->nullable(),
                'outputBytes' => Schema::integer(0)->describe('bg.output reads the output itself, from an offset.'),
                'forkedSessionId' => Schema::string()->nullable()->describe('The stored session a /fork session continues; null for /bg.'),
                'adopted' => Schema::boolean()->describe('Re-adopted at boot from an earlier server or TUI.'),
            ], ['bgId', 'name', 'task', 'status', 'createdAt', 'outputBytes', 'adopted'])->describe('A background (/bg) session; never its output.'),
            self::SCHEDULE => Schema::object([
                'name' => Schema::string(),
                'enabled' => Schema::boolean(),
                'kind' => Schema::enum(['task', 'heartbeat', 'loop'])->describe('`loop`: a session\'s /loop, which ends with the server.'),
                'bound' => Schema::boolean()->describe('False for a row that names no project: it never fires, and its prompt is left out.'),
                'everySeconds' => Schema::integer(1),
                'nextDue' => Schema::integer(0)->describe('Unix seconds.'),
                'prompt' => Schema::string(),
                'last' => Schema::object([
                    'action' => Schema::enum(['fired', 'error', 'skipped-foreign', 'skipped-busy', 'skipped-locked', 'skipped-stale']),
                    'at' => Schema::integer(0),
                ], ['action', 'at'])->nullable()->describe('What this server did when the row was last due; null when it was not since the server started.'),
                'busy' => Schema::object(['bgId' => Schema::string(), 'since' => Schema::integer(0)->nullable()], ['bgId'])->nullable()->describe('The run still going; the row does not fire again until it ends.'),
            ], ['name', 'enabled', 'kind', 'bound', 'everySeconds', 'nextDue', 'prompt', 'last', 'busy'])->describe('A repeating prompt.'),
            self::BACKGROUND_SHELL => Schema::object([
                'shellId' => Schema::string(),
                'label' => Schema::string(),
                'state' => Schema::enum(['running', 'finished', 'unknown']),
                'exitCode' => Schema::integer()->nullable(),
                'exitNote' => Schema::string()->nullable()->describe('Set when the shell settled without an ordinary exit code — its output sink hit the cap, the lifetime wall stopped it, or the exit record was unreadable.'),
                'expired' => Schema::boolean()->describe('True when the lifetime wall stopped the shell.'),
                'ageSeconds' => Schema::number(0),
                'interactive' => Schema::boolean()->describe('True when the row is an interactive (pty) shell — the tail pane and `shells.input` door apply; plain rows keep the read-only tail.'),
            ], ['shellId', 'label', 'state', 'expired', 'ageSeconds'])->describe('A background shell row from the launch\'s shell table, as the Shell tool started it; never its output — `shells.output` reads that.'),
            self::USAGE => Schema::object([
                'totalTokens' => Schema::integer(0),
                'inputTokens' => Schema::integer(0)->nullable(),
                'outputTokens' => Schema::integer(0)->nullable(),
                'cacheReadTokens' => Schema::integer(0)->nullable(),
                'cacheCreationTokens' => Schema::integer(0)->nullable(),
                'reasoningTokens' => Schema::integer(0)->nullable(),
                'costUsd' => Schema::number(0),
                // SES-1 disclosure on the live wire: the model a frame was
                // billed against when no price is on file, null otherwise.
                // Usage::toArray() has carried it since the ≥ law; naming it
                // here is what lets the web ≥ badge fire mid-turn instead of
                // only from the next snapshot (C-SES-2.c).
                'unpricedModel' => Schema::string()->nullable(),
            ]),
            self::MEDIA_REF => Schema::object([
                'artifactId' => Schema::string()->describe('MediaStore artifact id: the stored name minus its final extension.'),
                'kind' => Schema::enum(\array_map(static fn (MediaKind $kind): string => $kind->value, MediaKind::cases())),
                'path' => Schema::string()->describe('Server-local path to the stored file — a reference, never the bytes (Appendix C-7).'),
                'bytes' => Schema::integer(0)->describe('Size as the tool delivered it; 0 when the event carries only a path.'),
                'mime' => Schema::string()->describe('Media type inferred from the stored extension.'),
                'infotextDigest' => Schema::string()->describe('SHA-256 of the PNG infotext embedded in the artifact, when one was readable.'),
                'indexLabel' => Schema::string()->describe('Batch slot label, when a multi-artifact result names its rows.'),
            ], ['artifactId', 'kind', 'path', 'bytes', 'mime'])->describe('A media artifact a finished tool produced — identity and path only; bytes never ride the journal (Appendix C-7).'),
            self::CONTEXT_SOURCES => Schema::object([
                'instructionFiles' => Schema::arrayOf(Schema::object([
                    'path' => Schema::string(4096),
                    'bytes' => Schema::integer(0),
                    'tier' => Schema::enum(['project', 'personal']),
                    'entry' => Schema::string(64)->describe('What context.instructionRead and context.instructionWrite know the row by; absent for a document that is no file here (one fetched from a URL).'),
                ], ['path', 'bytes', 'tier']))->nullable()->describe('The documents the system prompt splices — names and sizes, never the text; null when this server could not price them.'),
                'memorySections' => Schema::arrayOf(Schema::ref(self::MEMORY_ENTRY))->describe('Every note of both stores across all scopes, the `memory.list` grouping rule (repo rows first).'),
                'skills' => Schema::arrayOf(Schema::object([
                    'name' => Schema::string(),
                    'tier' => Schema::string()->describe('Who put the file there — a SkillOrigin value, not the format.'),
                    'enabled' => Schema::boolean()->describe('False when the `disabledSkills` setting withheld it.'),
                ], ['name', 'tier', 'enabled']))->describe('The skills registry, as the prompt listing sees it.'),
                'mcp' => Schema::object([
                    'status' => Schema::string()->describe('The config-level verdict of the read-never-run census (`Bootstrap::mcpServerInventory`): trusted, refused, or absent. Nothing is started to answer this.'),
                    'error' => Schema::string()->nullable(),
                    'skipped' => Schema::arrayOf(Schema::string()),
                    'userStatus' => Schema::string()->describe('The USER tier\'s verdict from the same census — trusted, absent, or disabled; no containment or trust-list verdicts apply to the operator\'s own file.'),
                    'userError' => Schema::string()->nullable()->describe('Why the user file could not be read, in the same sentence the project tier uses; null when there was nothing to report.'),
                    'userSkipped' => Schema::arrayOf(Schema::string())->describe('Malformed entries the user file declared, mirrored from the project tier\'s `skipped`.'),
                    'servers' => Schema::arrayOf(Schema::object([
                        'name' => Schema::string(),
                        'transport' => Schema::string(),
                        'trust' => Schema::enum(['trusted'])->describe('Rows exist only while the file is trusted; the http entry\'s URL stays off the wire (the `server.hello` media restraint, restated).'),
                        'tier' => Schema::enum(['project', 'user'])->describe('Which file declared the row. A name the project tier declares never appears as a user row — the census shadows it, mirroring the launch\'s precedence.'),
                        'liveness' => Schema::object([
                            'up' => Schema::boolean()->nullable()->describe('Whether the started server reports its handshake complete; null only for a transport the client cannot answer for.'),
                            'tools' => Schema::integer(0)->describe('Tool count the client last saw — a remembered figure, never a fresh exchange.'),
                        ], ['up', 'tools'])->nullable()->describe('Read from the launch memo only (`Bootstrap::mcpLivenessSnapshot`), NEVER a probe — a process holding no client answers null on every row; a declared server that was never started stays null rather than being launched to be asked.'),
                    ], ['name', 'transport', 'trust', 'tier', 'liveness'])),
                ], ['status', 'error', 'skipped', 'userStatus', 'userError', 'userSkipped', 'servers'])->describe('The `.mcp.json` declarations as `candy-code mcp list` reads them — both tiers, minus per-entry details.'),
                'untrusted' => Schema::arrayOf(Schema::object([
                    'path' => Schema::string(4096),
                    'reason' => Schema::string(),
                ], ['path', 'reason']))->describe('Instruction paths the loader refused and why.'),
                'trusts' => Schema::arrayOf(Schema::ref(self::TRUST_PROMPT))->describe('This root\'s trust prompts — the launch census\' pending targets, measured here is where they are DISCOVERED: each one mints a row (once per root and target) and server-scopes it as `permission.asked`; the list also re-states rows this process already settled (a session grant that expires at next launch, a rejection that must not nag), so an empty list means nothing of this project is pending a grant.'),
                'breakdown' => Schema::object([
                    'window' => Schema::integer(0),
                    'sections' => Schema::arrayOf(Schema::object([
                        'label' => Schema::string(),
                        'stability' => Schema::string(),
                        'sections' => Schema::integer(0),
                        'bytes' => Schema::integer(0),
                        'tokens' => Schema::integer(0),
                    ], ['label', 'stability', 'sections', 'bytes', 'tokens']))->nullable(),
                    'toolCount' => Schema::integer(0)->nullable(),
                    'toolTokens' => Schema::integer(0)->nullable(),
                    'historyTokens' => Schema::integer(0),
                    'historyMessages' => Schema::integer(0),
                    'uiOnlyRows' => Schema::integer(0),
                    'largest' => Schema::arrayOf(Schema::object([
                        'index' => Schema::integer(1),
                        'role' => Schema::string(),
                        'tokens' => Schema::integer(0),
                        'preview' => Schema::string(),
                    ], ['index', 'role', 'tokens', 'preview'])),
                    'lastCache' => Schema::object(['read' => Schema::integer(0), 'prompt' => Schema::integer(0)], ['read', 'prompt'])->nullable(),
                    'sessionCache' => Schema::object(['read' => Schema::integer(0), 'prompt' => Schema::integer(0), 'replies' => Schema::integer(0)], ['read', 'prompt', 'replies'])->nullable(),
                    'pruning' => Schema::object([
                        'mode' => Schema::string(),
                        'sessionMode' => Schema::boolean(),
                        'outputs' => Schema::integer(0),
                        'outputTokens' => Schema::integer(0),
                        'files' => Schema::string()->nullable(),
                        'contextRows' => Schema::integer(0),
                        'contextRowTokens' => Schema::integer(0),
                        'block' => Schema::object([
                            'id' => Schema::integer(0),
                            'compressed' => Schema::integer(0),
                            'summary' => Schema::integer(0),
                        ], ['id', 'compressed', 'summary'])->nullable(),
                        'rows' => Schema::arrayOf(Schema::object([
                            'ref' => Schema::integer(0)->nullable(),
                            'tool' => Schema::string(),
                            'reason' => Schema::string(),
                            'by' => Schema::string(),
                            'tokens' => Schema::integer(0),
                        ], ['tool', 'reason', 'by', 'tokens'])),
                    ], ['mode', 'sessionMode', 'outputs', 'outputTokens', 'contextRows', 'contextRowTokens', 'rows'])->nullable(),
                    'cacheBreaks' => Schema::object([
                        'breaks' => Schema::integer(0),
                        'last' => Schema::object(['from' => Schema::integer(0), 'to' => Schema::integer(0)], ['from', 'to'])->nullable(),
                    ], ['breaks'])->nullable(),
                    // P-CTX.f: OPTIONAL members — older servers never send
                    // them and older clients never read them; every row below
                    // is the SAME measured tokens the per-layer rows carry,
                    // attributed by category ({@see \SugarCraft\Code\Context\ContextCategories}).
                    'categories' => Schema::arrayOf(Schema::object([
                        'key' => Schema::string()->describe('The {@see \SugarCraft\Code\Context\ContextCategory} case value — stable vocabulary; `label` is the translated display name.'),
                        'label' => Schema::string(),
                        'tokens' => Schema::integer(0)->nullable()->describe('Estimated tokens billed to this category, null when not measured — never a fabricated zero.'),
                        'share' => Schema::integer(0)->nullable()->describe('`tokens` as a whole percent of `window`; null exactly when `tokens` is.'),
                        'sub' => Schema::arrayOf(Schema::object([
                            'label' => Schema::string()->describe('Server name, document path, or `#<index> <role>` for a message row.'),
                            'tokens' => Schema::integer(0)->nullable(),
                            'bytes' => Schema::integer(0)->nullable()->describe('Set instead of `tokens` for instruction documents — priced by size, bodies never.'),
                            'personal' => Schema::boolean()->describe('True when the document came from the personal tier.'),
                            'note' => Schema::string()->nullable()->describe('Replaces the figures with the reason there are none (the never-sent MCP instructions row).'),
                        ], ['label', 'tokens', 'bytes', 'personal', 'note'])),
                    ], ['key', 'label', 'tokens', 'share', 'sub']))->describe('The `/context` `By category` block: every measured token attributed by owner. Summing law — all rows except `autocompact-buffer` and `free-space` equal `window` less the reservation and what is left; content + buffer + free-space is the window.'),
                    'buffer' => Schema::integer(0)->nullable()->describe('The autocompact reservation — room between where background compaction fires and the window end; 0 when compaction is off, null when this session reports no compaction config.'),
                    'mcpServers' => Schema::arrayOf(Schema::object([
                        'name' => Schema::string(),
                        'count' => Schema::integer(0),
                        'tokens' => Schema::integer(0),
                    ], ['name', 'count', 'tokens']))->nullable()->describe('The `mcp__<server>__*` bridges grouped per server — the MCP half of `toolTokens`, measured in the same single pass; null when the tool list is unknown.'),
                ], ['window', 'sections', 'toolCount', 'toolTokens', 'historyTokens', 'historyMessages', 'uiOnlyRows', 'largest', 'lastCache', 'sessionCache'])->describe('The `/context` figures ({@see \SugarCraft\Code\Context\ContextBreakdown}) — same measurement, same single writer.'),
            ], ['instructionFiles', 'memorySections', 'skills', 'mcp', 'untrusted', 'breakdown'])->describe('What the session\'s context is built from — structure for the panel `/context` prints as text.'),
        ];
        \ksort($defs);

        return $defs;
    }
}
