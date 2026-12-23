<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Schema;

use SugarCraft\Code\Host\BackgroundEvents;
use SugarCraft\Code\Host\ChatReply;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\SessionEvent as E;
use SugarCraft\Code\Host\TranscriptProjector;
use SugarCraft\Code\Protocol\EventType;
use SugarCraft\Code\Protocol\Schema\Definitions as D;
use SugarCraft\Code\Providers\ProviderFailureKind;

/**
 * The `data` of every `candy-code.v1` event type (roadmap O-3c). Every type
 * in {@see EventType::CATALOGUE} has a row, and `ProtocolSchemaDriftTest`
 * checks the events a real session produces against them.
 */
final class EventSchemas
{
    /** @var array<string, Schema>|null */
    private static ?array $all = null;

    private function __construct()
    {
    }

    /** @return array<string, Schema> type => data schema, sorted by type */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    public static function data(string $type): ?Schema
    {
        return self::all()[$type] ?? null;
    }

    /** @return array<string, Schema> */
    private static function build(): array
    {
        $row = ['messageId' => Schema::string(), 'ref' => Schema::integer(0)];
        $delta = Schema::object([
            'text' => Schema::string(),
            'partId' => Schema::string(),
            'offset' => Schema::integer(0)->describe('Byte offset into the part; a gap means a delta was dropped.'),
        ], ['text', 'partId', 'offset']);
        // The P-B v2 beat ({@see \SugarCraft\Code\Events\SubAgentActivity::toArray()}).
        $subagent = Schema::object([
            'v' => Schema::integer(1),
            'id' => Schema::string(),
            'op' => Schema::string(),
            'name' => Schema::string()->nullable(),
            'task' => Schema::string()->nullable()->describe('The delegated prompt; carried on started only.'),
            'seq' => Schema::integer(0),
            'tail' => Schema::any(),
            'tokens' => Schema::integer(0),
            'cost' => Schema::number(0),
            'lines' => Schema::integer(0),
            'model' => Schema::string(),
            'context' => Schema::integer(0),
            'calls' => Schema::arrayOf(Schema::object([
                'id' => Schema::string(),
                'label' => Schema::string(),
                'state' => Schema::string(),
                'at' => Schema::integer(),
            ], ['id', 'label', 'state'])),
            'parentCallId' => Schema::string()->nullable(),
            'parentAgentId' => Schema::string()->nullable(),
            'description' => Schema::string(),
            'items' => Schema::arrayOf(Schema::map(Schema::any())),
            'stats' => Schema::map(Schema::number()),
            'outcome' => Schema::any(),
            'error' => Schema::string()->nullable(),
            'resumeId' => Schema::string()->nullable(),
            'transcriptLog' => Schema::string()->nullable(),
            'parentSessionId' => Schema::string()->nullable(),
            'childSessionId' => Schema::string()->nullable(),
            'workflowRunId' => Schema::string()->nullable(),
            'workflowJournal' => Schema::string()->nullable(),
        ], ['id', 'op']);
        $summary = Schema::ref(D::SESSION_SUMMARY);

        $schemas = [
            E::MESSAGE_CREATED => Schema::object([
                ...$row,
                'role' => Schema::string(),
                'kind' => Schema::string(),
                'content' => Schema::string(),
                'createdAt' => Schema::integer(0),
                'uiOnly' => Schema::boolean()->describe('True on a row the model never reads: the echo of a command and its answer. Absent means false.'),
                'error' => Schema::boolean()->describe('True when the row reports a failure. Absent means false.'),
                'checkpoint' => Schema::boolean()->describe('True on a prompt `/rewind --to <messageId>` can go back to. Absent means false.'),
                'createdSessionId' => Schema::ref(D::SESSION_ID)->nullable()->describe('On the row that reports a finished `/handoff`: the session it opened, null when it opened none.'),
                ChatReply::FIELD => Schema::enum(\array_column(ChatReply::cases(), 'value'))->describe('Only on a row that answers text or a command a chat plugin of this server sent, and that its call did not answer: `shell_output` is how a `!` line ended, `command_output` what a host command answered later, `refused` why the host did not do something it had already taken.'),
            ], ['messageId', 'role', 'content']),
            E::SESSION_STATUS => Schema::object([
                'status' => Schema::enum(['idle', 'busy', 'waiting_permission']),
            ], ['status']),
            E::TURN_STARTED => Schema::object(['turnId' => Schema::string(), 'messageId' => Schema::string()], ['turnId']),
            E::TURN_STEP => Schema::object([
                'step' => Schema::integer(0),
                'maxSteps' => Schema::integer(0),
                'context' => Schema::map(Schema::any())->nullable(),
            ], ['step', 'maxSteps']),
            E::TURN_STOPPING => Schema::object(['turnId' => Schema::string()->describe('Absent when a workflow run holds the session.')]),
            E::TURN_STEERED => Schema::object(['turnId' => Schema::string(), 'steerId' => Schema::string()], ['steerId']),
            E::TURN_QUEUED => Schema::object([
                'queueId' => Schema::string(32),
                'text' => Schema::string(),
                'position' => Schema::integer(1),
            ], ['queueId', 'text', 'position']),
            E::TURN_DEQUEUED => Schema::object([
                'queueId' => Schema::string(32),
                'text' => Schema::string(),
                'reason' => Schema::enum(['sent', 'removed']),
            ], ['queueId', 'reason']),
            E::TURN_COMPLETED => Schema::object([
                'stopReason' => Schema::enum([E::STOP_END_TURN, E::STOP_MAX_STEPS, E::STOP_LENGTH, E::STOP_CANCELLED, E::STOP_SPEND_CAP, E::STOP_LOOP_GUARD, E::STOP_ERROR]),
                'error' => Schema::string(),
                'errorKind' => Schema::enum(\array_column(ProviderFailureKind::cases(), 'value'))->describe('What a failed provider call asks of the user: set up the access, shorten the conversation, wait, or check the model. Absent when nothing classified the failure.'),
                'messageId' => Schema::string(),
            ], ['stopReason']),
            E::ASSISTANT_DELTA => $delta,
            E::REASONING_DELTA => $delta,
            EventType::ASSISTANT_NARRATION => Schema::object([
                'partId' => Schema::string(),
                'tail' => Schema::string(4096),
                'offset' => Schema::integer(0)->describe('Byte offset into the part where the tail starts; the next delta continues at offset + its byte length.'),
            ], ['partId', 'tail']),
            E::ASSISTANT_COMPLETED => Schema::object([
                ...$row,
                'content' => Schema::string(),
                'reasoning' => Schema::string(),
                'lengthStopped' => Schema::boolean(),
                'stepsTruncated' => Schema::boolean(),
                'usage' => Schema::ref(D::USAGE),
            ], ['content', 'lengthStopped', 'stepsTruncated']),
            E::TOOL_STARTED => Schema::object([
                ...$row,
                'toolCallId' => Schema::string(),
                'name' => Schema::string(),
                'arguments' => Schema::map(Schema::any()),
                'withheld' => Schema::boolean()->describe('True for a client without the approve scope, whose arguments are left out until the call has run.'),
            ], ['toolCallId', 'name']),
            E::TOOL_FINISHED => Schema::object([
                ...$row,
                'toolCallId' => Schema::string(),
                'name' => Schema::string(),
                'isError' => Schema::boolean(),
                'durationMs' => Schema::integer(0),
                'arguments' => Schema::map(Schema::any())->describe('What the call ran with, when it is at most 8 KiB encoded; for a client that was not told when it started.'),
                'content' => Schema::string()->describe('At most 256 KiB; tool.output reads the rest.'),
                'truncated' => Schema::boolean(),
                'diff' => Schema::string(),
                'denial' => Schema::object(['kind' => Schema::string(), 'reason' => Schema::string()], ['kind']),
                'media' => Schema::arrayOf(Schema::ref(D::MEDIA_REF), TranscriptProjector::MAX_EVENT_MEDIA_REFS)->describe('Artifact refs from the session media store — paths only, never bytes (Appendix C-7).'),
                'mediaTruncated' => Schema::boolean(),
                'replaces' => Schema::string(),
            ], ['toolCallId', 'name', 'isError', 'content']),
            E::TOOL_PROGRESS => Schema::object([
                'toolCallId' => Schema::string(),
                'name' => Schema::string(),
                'seq' => Schema::integer(1)->describe('Frames of this call so far, from 1; a client keeps the highest it has seen.'),
                'tail' => Schema::string()->describe('The last tailBudget bytes of output, replaced wholesale each frame — never a delta to stitch.'),
                'truncated' => Schema::boolean()->describe('True once bytes fell out of the ring.'),
                'tailBudget' => Schema::integer(0)->describe('Byte cap the tail obeys.'),
            ], ['toolCallId', 'name', 'seq', 'tail', 'truncated', 'tailBudget']),
            E::TOOL_CLIENT_CALL => Schema::object([
                'callId' => Schema::string()->describe('Answer tools.client.result with this; the first accepted result settles the call.'),
                'registrationId' => Schema::string()->describe('The registration that owns the name; clients whose current registration is not this one ignore the event.'),
                'name' => Schema::string()->describe('The full proxy name, `client__` prefix included.'),
                'arguments' => Schema::map(Schema::any())->describe('The model-supplied arguments, validated against the registered inputSchema.'),
                'deadlineAt' => Schema::integer(0)->describe('Wall-clock milliseconds by which the answer must land; after it the call settles as an error.'),
            ], ['callId', 'registrationId', 'name', 'arguments', 'deadlineAt']),
            E::PERMISSION_REQUESTED => Schema::ref(D::PENDING_ASK),
            E::PERMISSION_RESOLVED => Schema::object([
                'askId' => Schema::string(),
                'reply' => Schema::enum(['once', 'always', 'reject']),
                'note' => Schema::string()->describe('The words given with the answer; only for a client with the approve scope.'),
                'cancelled' => Schema::boolean(),
                'scope' => Schema::enum(['file', 'dir']),
                'pattern' => Schema::string()->describe('The narrower scope an `always` was given for, in place of the offered one; only for a client with the approve scope.'),
                'byUser' => Schema::boolean()->describe('true on a reject a person made; absent on one the program made (a timeout, no approver) and on one whose client did not say.'),
            ], ['askId']),
            E::SUBAGENT_STARTED => $subagent,
            E::SUBAGENT_PROGRESS => $subagent,
            E::SUBAGENT_FINISHED => $subagent,
            E::WORKFLOW_PROGRESS => Schema::object([
                'runId' => Schema::string(),
                'run' => Schema::ref(D::WORKFLOW_RUN),
                'steps' => Schema::arrayOf(Schema::ref(D::WORKFLOW_STEP), HostRuns::STEPS_PER_PAGE),
            ], ['runId', 'run', 'steps']),
            E::USAGE_UPDATED => Schema::object([
                'step' => Schema::integer(0),
                'usage' => Schema::ref(D::USAGE)->nullable(),
                'turnUsage' => Schema::ref(D::USAGE)->nullable(),
            ], ['step']),
            E::SPEND_CAP_BREACHED => Schema::object([
                'calls' => Schema::integer(0),
                'spent' => Schema::number(0),
                'cap' => Schema::number(0),
            ], ['calls', 'spent', 'cap']),
            E::COMPACTION_COMPLETED => Schema::object([
                'kind' => Schema::enum(['llm', 'heuristic', 'truncate']),
                'before' => Schema::integer(0),
                'after' => Schema::integer(0),
                'savedPct' => Schema::number(0),
            ], ['kind', 'before', 'after']),
            E::TRANSCRIPT_REWRITTEN => Schema::object([
                'reason' => Schema::enum([E::REWRITE_CLEAR, E::REWRITE_REWIND, E::REWRITE_COMPACT]),
            ], ['reason']),
            E::TODO_UPDATED => Schema::object([
                'toolCallId' => Schema::string(),
                'items' => Schema::arrayOf(Schema::object([
                    'content' => Schema::string(),
                    'status' => Schema::enum(\SugarCraft\Code\Todo\TodoStatus::values()),
                ], ['content', 'status'])),
            ], ['items']),
            // C-CTX-2.d: the live-only pair. `generation` is the settle's turn
            // generation, so a client holding an older suggestion can tell a
            // replacement from a straggler; `text` is already the
            // single-line safe form (TitleService::sanitizeSuggestion).
            E::PROMPT_SUGGESTED => Schema::object([
                'text' => Schema::string(),
                'generation' => Schema::integer(0),
            ], ['text', 'generation']),
            E::CONTEXT_CHANGED => Schema::object([
                'reason' => Schema::string()->describe('What moved it: settle, compaction, model, or the name of the context-changing command (rules, memory, init).'),
                'contextTokens' => Schema::integer(0)->describe('With reason "settle": how many tokens the next request carries.'),
                'contextWindow' => Schema::integer(1)->describe('With reason "model" or "settle": the context window of the model the session now runs, in tokens.'),
                'contextWindowAssumed' => Schema::boolean()->describe('True when the provider reports no window and contextWindow is a guess.'),
            ], ['reason']),
            BackgroundEvents::STARTED => Schema::ref(D::BACKGROUND_SESSION),
            BackgroundEvents::STATUS => Schema::object([
                'bgId' => Schema::string(),
                'status' => Schema::string(),
                'previous' => Schema::string(),
            ], ['bgId', 'status', 'previous']),
            BackgroundEvents::COMPLETED => Schema::ref(D::BACKGROUND_SESSION),
            EventType::SESSION_CREATED => $summary,
            EventType::SESSION_UPDATED => $summary,
            EventType::SESSION_DELETED => Schema::object(['id' => Schema::ref(D::SESSION_ID)], ['id']),
            // WEB-3b: two ask families ride one event — a turn's question, and
            // the context.sources discovery's project-trust prompt. Required
            // fields make the arms mutually exclusive: only a permission ask
            // carries toolCallId/tool/options, only a trust ask carries kind.
            EventType::PERMISSION_ASKED => Schema::oneOf(
                D::all()[D::PENDING_ASK]->with(['sessionId' => Schema::ref(D::SESSION_ID)], ['sessionId']),
                D::all()[D::TRUST_PROMPT]->with(['sessionId' => Schema::ref(D::SESSION_ID)], ['sessionId']),
            ),
            EventType::PERMISSION_SETTLED => Schema::object([
                'sessionId' => Schema::ref(D::SESSION_ID),
                'bgId' => Schema::string()->describe('The background session the question was relayed from.'),
                'askId' => Schema::string(),
                'reply' => Schema::enum(['once', 'always', 'reject']),
                'note' => Schema::string()->describe('The words given with the answer; only for a client with the approve scope.'),
                'cancelled' => Schema::boolean(),
            ], ['sessionId', 'askId']),
            EventType::SERVER_TICK => Schema::object(['now' => Schema::integer(0), 'turnsRunning' => Schema::integer(0)], ['now', 'turnsRunning']),
            EventType::SERVER_SHUTDOWN => Schema::object(['reason' => Schema::string(), 'graceSeconds' => Schema::number(0)], ['reason', 'graceSeconds']),
            // CWPD-8/9: the SessionFeed stale-mark and the Gateway outbox
            // watermark name the session they dropped; the dispatcher's
            // per-connection pending-notice overflow has no session to
            // name — so sessionId is declared, never required.
            // ccweb-parity-009: `host-lost` is the workspace gateway's arm — the
            // host behind the session died, so `dropped` is 0 and the client can
            // say that instead of counting a fall-behind that never happened.
            EventType::SERVER_OVERFLOW => Schema::object([
                'sessionId' => Schema::ref(D::SESSION_ID),
                'dropped' => Schema::integer(0),
                'action' => Schema::enum(['resubscribe', 'host-lost']),
            ], ['dropped', 'action']),
        ];
        \ksort($schemas);

        return $schemas;
    }
}
