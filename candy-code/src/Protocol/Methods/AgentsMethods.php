<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\AgentTranscriptTail;
use SugarCraft\Code\Agents\Live\MessageMode;
use SugarCraft\Code\Agents\Live\RunTranscripts;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\PrimaryAgentRoster;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Host\AgentResume;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\Runs\RunAddress;
use SugarCraft\Code\Host\Runs\TranscriptPage;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SessionRuns;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\SessionProject;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tui\Window\AgentColor;

/**
 * `agents.*` (Appendix O §6.3, roadmap O-6c): the agent roster, the live tree
 * of the sub-agents a session's turns delegated to, and the Agent View's two
 * halves for a browser — a run's own transcript, and talking to it.
 *
 * WHAT A RUN IS HERE. Every delegated run announces itself on the session's
 * `subagent.*` events (the P-B v2 beat, {@see SubAgentActivity::toArray()}).
 * {@see runs()} folds them into one row per run: what the attached feed has
 * heard live, over what the session's durable log still holds — so a run that
 * finished before this server started (or before its feed was attached) is
 * still in the tree, and can still be read and continued. A beat names its
 * `task` and `description` only on `started`; the fold keeps them. What the
 * session runs outside its turns joins them: background agents, `/bg` and
 * `/fork` sessions and workflow runs
 * ({@see \SugarCraft\Code\Host\Runs\HostRuns}).
 *
 * READING ONE NEEDS NO OPEN SESSION: `agents.subtree` and `agents.transcript`
 * use the open host where there is one and the log and files where there is
 * not, so the runs of a session a terminal has open can be read too.
 *
 * TALKING TO A RUN (Appendix P §5.3/§5.5, P-D). A run that is still going
 * reads its mailbox at its next step boundary, so `agents.message` and
 * `agents.control` write a `from: user` line signed with the key that run
 * verifies ({@see \SugarCraft\Code\Host\Runs\RunMessenger}) — the same
 * route the TUI's Agent View composer takes, and the one that reaches every
 * run alike: a lone Task in the turn's child, a parallel member in its own
 * process, a detached follow-up, a background session. A run that has FINISHED has nobody left to
 * read a mailbox: a message, or `resume`, continues it instead
 * ({@see AgentResume}, "cold resume"), and its beats come back as this
 * session's `subagent.*` events.
 */
final class AgentsMethods
{
    /** Bytes of a run's transcript log one `agents.transcript` page reads at most. */
    public const TRANSCRIPT_PAGE_BYTES = AgentTranscriptTail::MAX_BYTES_PER_READ;

    /** Durable events {@see runs()} reads back at most, newest pages kept. */
    private const LOG_SCAN_LIMIT = 20_000;

    /** Bytes of one message to a run. */
    private const MAX_MESSAGE_BYTES = 65_536;

    /**
     * The `agents.control` verbs on the wire: the inbox's control verbs plus
     * {@see AgentInbox::BACKGROUND_VERB} — the TUI Agent View's `Ctrl+X b`
     * (roadmap P-E3), which promotes the running run to a background session.
     * The inbox keeps that verb out of its own list; the wire offers it here,
     * and the schema's enum is this list.
     */
    public const CONTROL_VERBS = [...AgentInbox::CONTROL_VERBS, AgentInbox::BACKGROUND_VERB];

    /**
     * The `agents.message` modes on the wire: a browser's Agent View composer
     * offers the two mid-run deliveries the TUI's mode cycle leads with —
     * `steer` (the {@see MessageMode::Steer} default, current step's calls
     * run first) and `interrupt` (skips the step's unstarted sequential
     * calls). The schema's enum is this list; the modes a wire client cannot
     * ask for — `followup`, `note`, `control` — stay internal.
     */
    public const MESSAGE_MODES = [MessageMode::Steer->value, MessageMode::Interrupt->value];

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('agents.list', Scope::Read, 'The agents a turn can delegate to.', self::list(...)));
        $registry->add(MethodSpec::new('agents.subtree', Scope::Read, 'A session\'s runs with their latest activity: the sub-agents its turns delegated to, its background agents and sessions, and its workflow runs.', self::subtree(...)));
        $registry->add(MethodSpec::new('agents.transcript', Scope::Read, 'A run\'s own transcript, read from a byte offset.', self::transcript(...)));
        $registry->add(MethodSpec::new('agents.message', Scope::Write, 'Message a run, delegated or in the background: into its mailbox while it runs, as a follow-up once it finished.', self::message(...), true));
        $registry->add(MethodSpec::new('agents.control', Scope::Write, 'Cancel, pause, resume or background a run.', self::control(...), true));
    }

    /** @return array<string, mixed> */
    private static function list(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $agents = $call->server->hub()->workspace()->agentManager?->all() ?? [];
        $theme = Theme::dark();

        return ['items' => \array_values(\array_map(static function (Agent $agent) use ($theme): array {
            $item = [
                'name' => $agent->name,
                'description' => $agent->description,
                'model' => $agent->model,
                'provider' => $agent->provider,
                'permissionMode' => $agent->permissionMode->value,
                'active' => $agent->isActive,
                // C-AGT-4.c: the presenting filter the TUI's /agent primary
                // cycle already applies, on the wire so a web picker offers
                // the same list. A mode never rides the loaded Agent (the
                // preset-field-carry law), so it is read back off the
                // declaring file here, by the reader the cycle uses.
                'mode' => PrimaryAgentRoster::modeOf($agent)->value,
            ];
            // The preset's `color:` vocabulary resolved to a hex the browser
            // can paint, the same AgentColor law the TUI strip follows; a
            // preset naming no legible colour carries no key — the browser
            // keeps its own default rather than guessing one.
            $color = AgentColor::resolve($agent->color, $theme);
            if ($color !== null) {
                $item['color'] = $color->toHex();
            }

            return $item;
        }, $agents))];
    }

    /** @return array<string, mixed> */
    private static function subtree(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $host = self::hostIfOpen($call, $sessionId);

        $describe = static function (array $run) use ($call, $sessionId, $host): array {
            $run = match (true) {
                \array_key_exists('kind', $run) => $run,
                $host !== null => $call->server->runs()->describe($sessionId, $run),
                // Nobody here can talk to a run of a session that is not open here.
                default => [...$run, 'kind' => HostRuns::KIND_AGENT, 'acceptsMessages' => false, 'refusal' => null, 'messagesAs' => null, 'controls' => []],
            };
            // The files are this server's business; `agents.transcript` reads them by run id.
            unset($run['transcriptLog'], $run['workflowJournal']);

            return $run;
        };
        $all = $params->bool('background', false)
            ? ($host !== null ? $call->server->runs()->rows($sessionId) : [])
            : self::runs($call, $sessionId, $host);

        return ['items' => \array_values(\array_map($describe, $all)), 'open' => $host !== null];
    }

    /** @return array<string, mixed> */
    private static function transcript(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $host = self::hostIfOpen($call, $sessionId);
        $agentId = self::agentId($params);
        $offset = $params->int('offset', 0, 0);
        $run = self::runs($call, $sessionId, $host)[$agentId] ?? null;
        $stored = SessionRuns::of($call->server->hub()->workspace());

        $card = $stored->card($sessionId, $agentId);
        $path = self::logPath($sessionId, $agentId, $run, $card);
        // Without an event of it, its stored record says whether it still goes.
        $finished = $run !== null ? self::isFinished($run) : self::isStoredFinished($stored->one($sessionId, $agentId)['items']);
        if ($path === null) {
            if ($finished) {
                throw RpcError::notFound(\sprintf('the transcript of %s is no longer on disk', $agentId), 'transcript_expired');
            }
            throw RpcError::notFound(\sprintf('no transcript for %s', $agentId), 'transcript_not_found');
        }

        $limit = $params->int('limit', self::TRANSCRIPT_PAGE_BYTES, 1024, self::TRANSCRIPT_PAGE_BYTES);

        return self::page($agentId, $path, \max($offset, RunTranscripts::start($path, $card)), $limit, $finished);
    }

    /** @return array<string, mixed> */
    private static function message(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $host = $call->host($sessionId);
        $agentId = self::agentId($params);
        $text = self::text($params);
        $run = self::runs($call, $sessionId, $host)[$agentId]
            ?? throw RpcError::notFound(\sprintf('%s is not a delegated run of this session', $agentId), 'agent_not_found');

        $address = $call->server->runs()->address($sessionId, $run);
        if ($address->resumeId !== null) {
            return self::followUp($host, $run, $text);
        }

        return self::send($address, $agentId, self::name($run), $text, self::mode($params));
    }

    /** @return array<string, mixed> */
    private static function control(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $host = $call->host($sessionId);
        $agentId = self::agentId($params);
        $verb = $params->enum('verb', self::CONTROL_VERBS);
        $run = self::runs($call, $sessionId, $host)[$agentId]
            ?? throw RpcError::notFound(\sprintf('%s is not a delegated run of this session', $agentId), 'agent_not_found');

        if (self::isFinished($run)) {
            if ($verb === 'resume') {
                return self::followUp($host, $run, \trim((string) ($params->optionalString('text', self::MAX_MESSAGE_BYTES) ?? '')));
            }

            throw RpcError::of(ErrorCode::Conflict, \sprintf('%s has already finished', self::name($run)), 'agent_finished');
        }

        $runs = $call->server->runs();
        $background = $runs->isBackground($sessionId, $agentId);
        if ($background && $verb === 'cancel') {
            $server = $call->server;
            $server->hub()->workspace()->backgroundSupervisor?->stopSessionAsync($agentId)->then(
                null,
                static fn (mixed $why) => $server->logError($why instanceof \Throwable ? $why : new \RuntimeException('the stop was refused'), 'agents.control could not stop a background run'),
            );

            return ['agentId' => $agentId, 'status' => 'stopping'];
        }

        // As in the TUI (P-E3): a nested run's Task call belongs to the run
        // that made it, so only a run the conversation delegated is handed on.
        if ($verb === AgentInbox::BACKGROUND_VERB && \is_string($run['parentAgentId'] ?? null) && $run['parentAgentId'] !== '') {
            throw RpcError::of(ErrorCode::Conflict, \sprintf('%s is a nested run; only a run this conversation delegated can move to the background', self::name($run)), 'agent_nested');
        }

        $address = $runs->address($sessionId, $run);
        self::requireMailbox($address, self::name($run));
        $refusal = $background ? $address->controlRefusal($verb) : null;
        if ($refusal !== null) {
            throw RpcError::of(ErrorCode::Conflict, $refusal, 'agent_control_refused');
        }
        $message = $address->control($verb);

        return ['agentId' => $agentId, 'status' => 'queued', 'msgId' => $message->msgId, 'from' => $message->from];
    }

    // ── shared with workflow.* ─────────────────────────────────────────

    /**
     * One page of the transcript at $path, which the caller found to be run $id's.
     *
     * @return array<string, mixed>
     */
    public static function page(string $id, string $path, int $offset, int $limit, bool $finished): array
    {
        [$items, $next, $size] = TranscriptPage::read($path, $offset, $limit);

        return ['agentId' => $id, 'offset' => $next, 'items' => $items, 'more' => $next < $size, 'finished' => $finished];
    }

    /**
     * Put $text in the mailbox $address leads to, or say why nobody would read it.
     *
     * @return array<string, mixed> `from` is `parent` when the run cannot verify the user, so it goes as the main agent's
     */
    public static function send(RunAddress $address, string $id, string $name, string $text, MessageMode $mode): array
    {
        self::requireMailbox($address, $name);
        $message = $address->send($text, $mode);

        return ['agentId' => $id, 'status' => 'queued', 'msgId' => $message->msgId, 'from' => $message->from];
    }

    public static function mode(Params $params): MessageMode
    {
        return MessageMode::from($params->enum('mode', self::MESSAGE_MODES, MessageMode::Steer->value));
    }

    /** What a client typed for a run, never empty. */
    public static function text(Params $params): string
    {
        $text = \trim($params->string('text', self::MAX_MESSAGE_BYTES));

        return $text !== '' ? $text : throw RpcError::invalidParams('text must not be empty', 'empty_message');
    }

    private static function requireMailbox(RunAddress $address, string $name): void
    {
        match ($address->refusal) {
            null => null,
            RunAddress::NO_MAILBOX => throw RpcError::of(ErrorCode::UnsupportedInServer, (string) $address->reason(), 'inbox_unavailable'),
            RunAddress::FINISHED => throw RpcError::of(ErrorCode::Conflict, \sprintf('%s is over and cannot be continued', $name), 'not_resumable'),
            default => throw RpcError::of(ErrorCode::Conflict, (string) $address->reason(), 'run_' . $address->refusal),
        };
    }

    // ── runs ───────────────────────────────────────────────────────────

    /**
     * The open host of $sessionId, or null for a session this server has not
     * open. READING about a run never opens one: what is asked for is on disk,
     * and opening takes the session's lock, which a terminal may hold.
     *
     * @throws RpcError session_not_found for a session nobody has seen
     */
    private static function hostIfOpen(CallContext $call, string $sessionId): ?SessionHost
    {
        $hub = $call->server->hub();
        if ($hub->isOpen($sessionId)) {
            return $call->host($sessionId);
        }
        if ($hub->workspace()->sessionStore?->session($sessionId) === null) {
            throw RpcError::notFound(\sprintf('no session %s', $sessionId), 'session_not_found');
        }

        return null;
    }

    /**
     * Every run of session $sessionId, by id: the latest beat of each delegated
     * one from the session's durable log and then, with its $host open, what the
     * feed heard live and the background and workflow runs as they stand
     * ({@see \SugarCraft\Code\Host\Runs\HostRuns::rows()}, which carry a `kind`).
     *
     * @return array<string, array<string, mixed>>
     */
    private static function runs(CallContext $call, string $sessionId, ?SessionHost $host): array
    {
        $runs = [];
        $log = $host !== null ? $host->events() : SessionHost::transcriptsFor($call->server->hub()->workspace())->events();
        if ($log !== null) {
            $after = \max(0, $log->latestSeq($sessionId) - self::LOG_SCAN_LIMIT);
            try {
                while (true) {
                    $page = $log->since($sessionId, $after);
                    if ($page === []) {
                        break;
                    }
                    foreach ($page as $row) {
                        if (\in_array($row['type'], [SessionEvent::SUBAGENT_STARTED, SessionEvent::SUBAGENT_FINISHED], true)) {
                            $runs = self::fold($runs, $row['payload']);
                        }
                        $after = $row['seq'];
                    }
                }
            } catch (\Throwable) {
                // An unreadable log leaves the live half.
            }
        }
        foreach ($host !== null ? $call->feed($host)->subagents() : [] as $beat) {
            if (\is_array($beat)) {
                $runs = self::fold($runs, $beat);
            }
        }

        // What a beat says of a finished background run is newer than its row:
        // the follow-up that should have continued it failed.
        foreach ($host !== null ? $call->server->runs()->rows($sessionId) : [] as $id => $row) {
            if (!isset($runs[$id]) || $row['op'] !== SubAgentActivity::OP_FINISHED) {
                $runs[$id] = $row;
            }
        }

        return $runs;
    }

    /**
     * $runs with $beat folded in. Beats are folded in the order they were
     * heard, so the later one wins — but the fields only `started` carries
     * survive a later beat that leaves them empty.
     *
     * @param array<string, array<string, mixed>> $runs
     * @param array<string, mixed> $beat
     * @return array<string, array<string, mixed>>
     */
    public static function fold(array $runs, array $beat): array
    {
        $id = $beat['id'] ?? null;
        if (!\is_string($id) || $id === '') {
            return $runs;
        }
        unset($beat['turnId']);
        $previous = $runs[$id] ?? null;
        if ($previous !== null) {
            foreach (['task', 'description', 'name', 'parentCallId', 'model'] as $field) {
                if (($beat[$field] ?? '') === '' && ($previous[$field] ?? '') !== '') {
                    $beat[$field] = $previous[$field];
                }
            }
        }
        $runs[$id] = $beat;

        return $runs;
    }

    /** @param array<string, mixed>|null $run */
    private static function isFinished(?array $run): bool
    {
        return ($run['op'] ?? null) === SubAgentActivity::OP_FINISHED;
    }

    /** @param list<array<string, mixed>> $stored the run as {@see SessionRuns::one()} answers */
    private static function isStoredFinished(array $stored): bool
    {
        // A workflow never had a transcript of its own, so none of it can be gone.
        return $stored !== [] && $stored[0]['kind'] !== SessionRuns::KIND_WORKFLOW && $stored[0]['status'] !== AgentRunCards::STATUS_RUNNING;
    }

    /** @param array<string, mixed> $run */
    private static function name(array $run): string
    {
        $name = $run['name'] ?? '';

        return \is_string($name) && $name !== '' ? $name : (string) ($run['id'] ?? '');
    }

    private static function agentId(Params $params): string
    {
        $agentId = $params->string('agentId', 128);
        if (\preg_match('/^[A-Za-z0-9._-]{1,128}$/', $agentId) !== 1) {
            throw RpcError::invalidParams('agentId is a run id: letters, digits, dot, underscore, dash', 'invalid_agent_id');
        }

        return $agentId;
    }

    /**
     * The log of run $agentId: the path its beats announced when it is one
     * this class would have written, else where the run or its card says it
     * writes ({@see RunTranscripts::find()}) — whichever exists.
     *
     * @param array<string, mixed>|null $run
     * @param array<string, mixed>|null $card
     */
    private static function logPath(string $sessionId, string $agentId, ?array $run, ?array $card): ?string
    {
        $announced = $run['transcriptLog'] ?? null;
        if (\is_string($announced) && SubAgentTranscriptLog::isLogPath($announced) && \is_file($announced)) {
            return $announced;
        }

        return RunTranscripts::find($sessionId, $agentId, $card);
    }

    /**
     * Continue a finished run with $text ({@see AgentResume}): detached from
     * any turn, its beats recorded as this session's `subagent.*` events (and
     * mirrored into the agent manager, which stores a finished run as a child
     * session), the way the TUI's follow-up lands them.
     *
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    private static function followUp(SessionHost $host, array $run, string $text): array
    {
        $agentId = (string) $run['id'];
        $resumeId = $run['resumeId'] ?? null;
        if (!\is_string($resumeId) || $resumeId === '') {
            throw RpcError::of(ErrorCode::Conflict, \sprintf('%s cannot be continued: it kept no resume id', self::name($run)), 'not_resumable');
        }
        $backend = $host->workspace()->backend;
        if (!$backend instanceof EngineBackend) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'continuing a run needs the engine backend', 'resume_unavailable');
        }
        // The workspace's gate knows nothing of this session's chat channel,
        // whose tool limits bind a continued run as they bound the run.
        $limits = $host->permissionGate()?->channelScope();
        $gate = $backend->permissionGate();
        if ($limits !== null && $gate !== null) {
            $backend = $backend->withPermissionGate($gate->withChannelScope($limits));
        }
        $resume = AgentResume::new($backend->withSessionId($host->sessionId()));
        if (!$resume->available()) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'this session has no Task tool to continue the run with', 'resume_unavailable');
        }

        $manager = $host->workspace()->agentManager;
        $sessionId = $host->sessionId();
        $heard = new \ArrayObject();
        $onActivity = static function (SubAgentActivity $activity) use ($host, $manager, $sessionId, $heard): void {
            $heard['beat'] = true;
            $activity = $manager?->projectRemoteSubAgent($activity) ?? $activity;
            $host->announce(SessionEvent::new(match ($activity->op) {
                SubAgentActivity::OP_STARTED => SessionEvent::SUBAGENT_STARTED,
                SubAgentActivity::OP_FINISHED => SessionEvent::SUBAGENT_FINISHED,
                default => SessionEvent::SUBAGENT_PROGRESS,
            }, $activity->toArray(), $sessionId));
        };
        $description = \is_string($run['description'] ?? null) ? $run['description'] : '';

        $resume->run(self::name($run), $resumeId, $text, $description, $onActivity)
            ->then(static function (ToolResult $result) use ($host, $sessionId, $run, $heard): void {
                // A follow-up that failed before its run said anything (no
                // resume record left, no Task tool in the child) would leave
                // the tree showing the old run as it was: say it failed.
                if ($result->isError() && !isset($heard['beat'])) {
                    $why = \trim(\strtok($result->content(), "\n") ?: '');
                    $host->announce(SessionEvent::new(SessionEvent::SUBAGENT_FINISHED, [
                        ...$run,
                        'op' => SubAgentActivity::OP_FINISHED,
                        'seq' => (int) ($run['seq'] ?? 0) + 1,
                        'outcome' => SubAgentActivity::OUTCOME_FAILED,
                        'error' => $why === '' ? 'the follow-up failed' : $why,
                    ], $sessionId));
                }
            });

        return ['agentId' => $agentId, 'status' => 'resuming'];
    }
}
