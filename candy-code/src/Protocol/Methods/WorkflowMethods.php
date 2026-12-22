<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Background\BackgroundStopOutcome;
use SugarCraft\Code\Background\WorkflowDaemonRun;
use SugarCraft\Code\Background\WorkflowDaemonRuns;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Host\Runs\SessionWorkflows;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ClientSight;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\SessionProject;
use SugarCraft\Code\Tools\BuiltIn\WorkflowTool;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Workflows\WorkflowEngineInterface;
use SugarCraft\Code\Workflows\WorkflowNotRunningException;
use SugarCraft\Code\Workflows\WorkflowReply;
use SugarCraft\Code\Workflows\WorkflowResult;
use SugarCraft\Code\Workflows\WorkflowRunId;
use SugarCraft\Code\Workflows\WorkflowStatus;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Code\Workflows\WorkflowStepFeed;

use function React\Promise\resolve;

/**
 * `workflow.*` (Appendix O §6.3, roadmap O-6c): the `/workflow` surface over
 * the wire, and the runs a session has seen.
 *
 * A RUN IS A TURN. `workflow.run` and `workflow.resume` go through the
 * session's host exactly as typing `/workflow run …` does
 * ({@see SessionHost::runCommand()} → `Host\Commands\WorkflowCommand`): the
 * run occupies the session's turn, is stepped from the loop (the server never
 * blocks on it), shows its sub-agents live, and lands its report as the turn's
 * reply — the session's ordinary events carry all of it. A turn already in
 * flight refuses a new run (`command_refused`). `workflow.pause` and
 * `workflow.status` answer at once and work mid-run, as `/workflow pause` does.
 *
 * `workflow.runs` lists both kinds of run a session has: those its transcript
 * holds — the `/workflow` reports and the model's own `Workflow` tool calls —
 * and those that work without a row there. A run the daemon works on is not over
 * when its call returned: {@see SessionWorkflows} says how it stands, and with
 * the session named, `workflow.status` and `workflow.pause` reach it too.
 *
 * `workflow.steps`, `workflow.transcript` and `workflow.message` look inside a
 * run of either kind, in the turn or in the background: which agents and
 * commands it ran for what, what each wrote, and a message to one that is
 * working ({@see HostRuns}). They answer only for a run the named session
 * started.
 */
final class WorkflowMethods
{
    /** Bytes of one run's report `workflow.runs` carries; `tool.output` has the rest of a tool run's. */
    public const REPORT_MAX_BYTES = 16_384;

    private const NAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

    private const VAR_KEY_PATTERN = '/^[A-Za-z_][A-Za-z0-9_.-]{0,63}$/';

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('workflow.list', Scope::Read, 'The workflows /workflow run can start.', self::list(...)));
        $registry->add(MethodSpec::new('workflow.run', Scope::Write, 'Run a workflow in a session, as /workflow run does: it occupies the session\'s turn.', self::run(...), true));
        $registry->add(MethodSpec::new('workflow.pause', Scope::Write, 'Pause a workflow run before its next stage; with a sessionId, also one the daemon runs for that session.', self::pause(...), true));
        $registry->add(MethodSpec::new('workflow.resume', Scope::Write, 'Go on with a workflow run of a session that was stopped or failed.', self::resume(...), true));
        $registry->add(MethodSpec::new('workflow.status', Scope::Read, 'A workflow run\'s status; with a sessionId, also of one the daemon runs for that session.', self::status(...)));
        $registry->add(MethodSpec::new('workflow.steps', Scope::Read, 'The steps of a workflow run this session started, in the order they began; workflow.progress then says which changed.', self::steps(...)));
        $registry->add(MethodSpec::new('workflow.transcript', Scope::Read, 'The transcript of one step of a workflow run, read from a byte offset.', self::transcript(...)));
        $registry->add(MethodSpec::new('workflow.message', Scope::Write, 'Message the running agent of one step of a workflow run.', self::message(...), true));
        $registry->add(MethodSpec::new('workflow.runs', Scope::Read, 'The workflow runs of a session as they stand now: /workflow runs and Workflow tool calls, in the background too.', self::runs(...)));
    }

    /** @return array<string, mixed> */
    private static function list(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $engine = $call->server->hub()->workspace()->workflowEngine;

        return [
            'available' => $engine !== null,
            'items' => $engine === null ? [] : \array_values(\array_map(
                static fn (mixed $name): array => ['name' => (string) $name],
                $engine->listWorkflows(),
            )),
        ];
    }

    /** @return array<string, mixed> */
    private static function run(CallContext $call, Params $params): array
    {
        self::refuseWhileDraining($call);
        $host = $call->host(SessionMethods::sessionId($params));
        self::engine($call);
        $name = $params->string('name', 128);
        if (\preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw RpcError::invalidParams('name is a workflow name: letters, digits, dot, underscore, dash', 'invalid_workflow_name');
        }

        $args = [$name];
        foreach ($params->has('vars') ? $params->object('vars') : [] as $key => $value) {
            if (!\is_string($key) || \preg_match(self::VAR_KEY_PATTERN, $key) !== 1) {
                throw RpcError::invalidParams(\sprintf('vars key "%s" must be a name (letters, digits, underscore, dot, dash)', $key), 'invalid_workflow_vars');
            }
            if (!\is_scalar($value)) {
                throw RpcError::invalidParams(\sprintf('vars.%s must be a string, number or boolean', $key), 'invalid_workflow_vars');
            }
            $text = \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            // `/workflow run` splits its arguments on whitespace: a value
            // holding any would be cut, so refuse it rather than mangle it.
            if ($text === '' || \preg_match('/\s/u', $text) === 1 || \strlen($text) > 4096) {
                throw RpcError::invalidParams(\sprintf('vars.%s must be 1-4096 bytes with no whitespace', $key), 'invalid_workflow_vars');
            }
            $args[] = $key . '=' . $text;
        }

        return self::command($host, 'run ' . \implode(' ', $args));
    }

    /**
     * @return array<string, mixed>|PromiseInterface<array<string, mixed>> a run of the daemon is waited for: it has
     *     stopped, or could not be, once this is answered
     */
    private static function pause(CallContext $call, Params $params): array|PromiseInterface
    {
        SessionProject::check($call, $params);
        $engine = self::engine($call);
        $workflowId = self::workflowId($params);
        $runs = self::ofSession($call, $params);
        $daemon = $runs?->daemon($workflowId);
        if ($daemon !== null) {
            return self::pauseDaemon($call, $daemon);
        }
        if ($runs !== null && !$runs->owns($workflowId)) {
            throw RpcError::notFound(\sprintf('this session has no workflow run %s', WorkflowRunId::printable($workflowId)), 'workflow_not_running');
        }
        if ($runs?->status($workflowId) === WorkflowStatus::Paused->value) {
            // A second window, or a click that was sent twice: it is as asked for.
            return ['workflowId' => $workflowId, 'status' => WorkflowStatus::Paused->value];
        }
        try {
            $engine->pause($workflowId);
        } catch (WorkflowNotRunningException $e) {
            throw RpcError::notFound($e->getMessage(), 'workflow_not_running');
        } catch (\Throwable $e) {
            throw RpcError::of(ErrorCode::Conflict, $e->getMessage(), 'workflow_refused');
        }

        return ['workflowId' => $workflowId, 'status' => self::statusOf($engine, $workflowId)];
    }

    /** @return array<string, mixed> */
    private static function resume(CallContext $call, Params $params): array
    {
        self::refuseWhileDraining($call);
        $host = $call->host(SessionMethods::sessionId($params));
        self::engine($call);

        return self::command($host, 'resume ' . self::workflowId($params));
    }

    /** @return array<string, mixed> */
    private static function status(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $engine = self::engine($call);
        $workflowId = self::workflowId($params);
        $runs = self::ofSession($call, $params);
        if ($runs !== null) {
            return ['workflowId' => $workflowId, 'status' => $runs->status($workflowId)
                ?? throw RpcError::notFound(\sprintf('this session has no workflow run %s', WorkflowRunId::printable($workflowId)), 'workflow_not_found')];
        }
        try {
            $status = $engine->status($workflowId)->value;
        } catch (WorkflowNotRunningException $e) {
            throw RpcError::notFound($e->getMessage(), 'workflow_not_found');
        }

        return ['workflowId' => $workflowId, 'status' => $status];
    }

    /** @return array<string, mixed> */
    private static function runs(CallContext $call, Params $params): array
    {
        $host = $call->host(SessionMethods::sessionId($params));

        // The call that runs one in its turn names it in what it reports meanwhile.
        $named = [];
        foreach ($call->feed($host)->subagents() as $beat) {
            if (\is_string($beat['workflowRunId'] ?? null) && \is_string($beat['parentCallId'] ?? null)) {
                $named[$beat['parentCallId']] = $beat['workflowRunId'];
            }
        }
        $rows = [];
        foreach (self::transcriptRuns($call->rowsToRead($host->history(), $params)) as $row) {
            $runId = $row['running'] ? $named[$row['toolCallId'] ?? ''] ?? null : null;
            $rows[] = $runId === null ? $row : [...$row, 'workflowId' => $runId];
        }

        return ['items' => \array_map(
            static function (array $row): array {
                if (!isset($row['report']) || isset($row['optionalFailed'])) {
                    return $row;
                }
                $without = WorkflowResult::optionalFailedOf($row['report']);

                return [...$row, 'report' => self::clip($row['report'])] + ($without > 0 ? ['optionalFailed' => $without] : []);
            },
            $call->server->runs()->workflows($host->sessionId())->current($rows, self::REPORT_MAX_BYTES),
        )];
    }

    /** @return array<string, mixed> */
    private static function steps(CallContext $call, Params $params): array
    {
        [$runId, $feed] = self::feed($call, $params);
        $runs = $call->server->runs();
        $cursor = $params->int('cursor', 0, 0);
        $steps = $feed->steps();
        $page = $runs->stepRows(\array_slice($steps, $cursor, HostRuns::STEPS_PER_PAGE));
        $next = $cursor + \count($page);

        return ['run' => $runs->runRow($runId, $feed), 'items' => $page, 'cursor' => $next, 'more' => $next < \count($steps), 'messagesAs' => $runs->stepSender($runId)];
    }

    /** @return array<string, mixed> */
    private static function transcript(CallContext $call, Params $params): array
    {
        [, $feed] = self::feed($call, $params);
        $step = self::step($feed, $params);
        $path = HostRuns::transcriptOf($step);
        if ($path === null || !\is_file($path)) {
            throw RpcError::notFound(\sprintf('no transcript for %s', $step->id), 'transcript_not_found');
        }

        return AgentsMethods::page(
            $step->id,
            $path,
            $params->int('offset', 0, 0),
            $params->int('limit', AgentsMethods::TRANSCRIPT_PAGE_BYTES, 1024, AgentsMethods::TRANSCRIPT_PAGE_BYTES),
            !$step->isRunning(),
        );
    }

    /** @return array<string, mixed> */
    private static function message(CallContext $call, Params $params): array
    {
        $text = AgentsMethods::text($params);
        [$runId, $feed] = self::feed($call, $params);
        $step = self::step($feed, $params);

        return AgentsMethods::send($call->server->runs()->stepAddress(SessionMethods::sessionId($params), $runId, $feed, $step), $step->id, $step->name, $text, AgentsMethods::mode($params));
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** The runs of the session a client named; null when it named none. */
    private static function ofSession(CallContext $call, Params $params): ?SessionWorkflows
    {
        $sessionId = $params->has('sessionId') ? SessionMethods::sessionId($params) : null;
        ClientSight::of($call->client)->assertCovers($sessionId);

        return $sessionId === null ? null : $call->server->runs()->workflows($sessionId);
    }

    /**
     * Stop the daemon that works on $run, which records a pause it can be
     * resumed from, as `/workflow pause` does.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    private static function pauseDaemon(CallContext $call, WorkflowDaemonRun $run): PromiseInterface
    {
        $supervisor = $call->server->hub()->workspace()->backgroundSupervisor
            ?? throw RpcError::of(ErrorCode::UnsupportedInServer, 'this workspace runs no background work', 'bg_unavailable');
        // A run an earlier launch started is known by its record only.
        $stopped = $supervisor->session($run->sessionId) !== null
            ? $supervisor->stopSessionAsync($run->sessionId)
            : resolve((new WorkflowDaemonRuns($supervisor))->stop($run));

        return $stopped->then(static fn (BackgroundStopOutcome $outcome): array => match (true) {
            $outcome->stopped() => ['workflowId' => $run->runId, 'status' => WorkflowStatus::Paused->value],
            $outcome === BackgroundStopOutcome::CouldNotStop => throw RpcError::of(ErrorCode::Conflict, \sprintf('workflow run %s could not be stopped', $run->runId), 'workflow_refused'),
            default => throw RpcError::notFound(\sprintf('workflow run %s is over', $run->runId), 'workflow_not_running'),
        });
    }

    /**
     * The run a client named and its steps as they stand.
     *
     * @return array{0: string, 1: WorkflowStepFeed}
     */
    private static function feed(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $call->host($sessionId);
        self::engine($call);
        $runId = $params->string('runId', 256);

        return [
            $runId,
            $call->server->runs()->steps($sessionId, $runId)
                ?? throw RpcError::notFound(\sprintf('this session has no workflow run %s', WorkflowRunId::printable($runId)), 'workflow_not_found'),
        ];
    }

    private static function step(WorkflowStepFeed $feed, Params $params): WorkflowStep
    {
        $stepId = $params->string('stepId', 256);

        return $feed->step($stepId) ?? throw RpcError::notFound(\sprintf('no step %s in this run', WorkflowRunId::printable($stepId)), 'step_not_found');
    }

    /**
     * The workflow runs in $history, oldest first: every `/workflow`
     * report a run settled with, and every `Workflow` tool call — still
     * running, with its report, or handed to the daemon, which
     * {@see SessionWorkflows} asks how it stands. `at` is when the row was
     * written; no client is told.
     *
     * @param list<Message> $history
     * @return list<array<string, mixed>>
     */
    public static function transcriptRuns(array $history): array
    {
        $runs = [];
        foreach ($history as $row) {
            if ($row->pendingToolCallId !== null && $row->pendingToolName === WorkflowTool::NAME) {
                $runs[] = [
                    'source' => 'tool',
                    'toolCallId' => $row->pendingToolCallId,
                    'name' => self::planName($row->pendingToolArguments),
                    'status' => WorkflowStatus::Running->value,
                    'running' => true,
                    'at' => $row->createdAt,
                ];
                continue;
            }
            foreach ($row->toolResults as $result) {
                if ($result instanceof ToolResult && $result->name === WorkflowTool::NAME) {
                    $runs[] = [...self::toolRun($result), 'at' => $row->createdAt];
                }
            }
            $reply = $row->toolResults === [] ? WorkflowReply::read($row->content, $row->uiOnly) : null;
            if ($reply !== null) {
                $runs[] = \array_filter([
                    'source' => 'command',
                    'name' => $reply->name,
                    'status' => $reply->status,
                    'workflowId' => $reply->runId,
                    'running' => false,
                    'optionalFailed' => $reply->optionalFailed ?: null,
                    'report' => self::clip($row->content),
                    'at' => $row->createdAt,
                ], static fn (mixed $v): bool => $v !== null);
            }
        }

        return $runs;
    }

    /** @return array<string, mixed> */
    private static function toolRun(ToolResult $result): array
    {
        $report = $result->isError() ? (string) ($result->error ?? $result->result) : $result->result;
        $status = WorkflowResult::statusOf($report)->value ?? ($result->isError() ? WorkflowStatus::Failed->value : WorkflowStatus::Completed->value);
        $name = \preg_match("/^Workflow '([^']*)'/", $report, $n) === 1 ? $n[1] : self::planName($result->arguments);
        $launch = $result->isError() ? null : WorkflowTool::launched($report);
        if ($launch !== null) {
            // Handed to the daemon: how it stands is not for the transcript to say.
            return [
                'source' => 'tool',
                'toolCallId' => $result->id,
                'name' => $name,
                'status' => WorkflowStatus::Running->value,
                'running' => true,
                'workflowId' => $launch['runId'],
                'bgId' => $launch['sessionId'],
            ];
        }

        return \array_filter([
            'source' => 'tool',
            'toolCallId' => $result->id,
            'name' => $name,
            'status' => $status,
            'running' => false,
            'workflowId' => \preg_match('/ Run ID (\S+) \(resumeFrom\)\.$/m', \strtok($report, "\n") ?: '', $id) === 1 ? $id[1] : null,
            'report' => self::clip($report),
        ], static fn (mixed $v): bool => $v !== null);
    }

    /**
     * The `name:` a Workflow tool plan gives itself, or '' — read off the
     * YAML's top-level line, never by running a parser on model output here.
     *
     * @param array<string, mixed> $arguments
     */
    private static function planName(array $arguments): string
    {
        $plan = $arguments['plan'] ?? null;
        if (\is_string($plan) && \preg_match('/^name:\s*["\']?([^"\'\r\n#]+?)["\']?\s*(?:#.*)?$/m', $plan, $m) === 1) {
            return \trim($m[1]);
        }

        return '';
    }

    private static function clip(string $text): string
    {
        return \strlen($text) <= self::REPORT_MAX_BYTES ? $text : \mb_strcut($text, 0, self::REPORT_MAX_BYTES, 'UTF-8') . "\n[… truncated]";
    }

    /**
     * `/workflow $args` on $host: its rows and effects, or why it did not run
     * (`command_refused` while another turn holds the session).
     *
     * @return array<string, mixed>
     */
    private static function command(SessionHost $host, string $args): array
    {
        $result = $host->runCommand('workflow', $args);
        if ($result->isRefused()) {
            throw RpcError::of(ErrorCode::Conflict, (string) $result->error, 'command_refused', ['command' => 'workflow']);
        }

        return $result->toArray();
    }

    private static function engine(CallContext $call): WorkflowEngineInterface
    {
        return $call->server->hub()->workspace()->workflowEngine
            ?? throw RpcError::of(ErrorCode::UnsupportedInServer, 'this workspace has no workflow engine', 'workflows_unavailable');
    }

    private static function workflowId(Params $params): string
    {
        $workflowId = $params->string('workflowId', 256);
        if (\preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,255}$/', $workflowId) !== 1) {
            throw RpcError::invalidParams('workflowId is a run id or a workflow name', 'invalid_workflow_id');
        }

        return $workflowId;
    }

    private static function statusOf(WorkflowEngineInterface $engine, string $workflowId): string
    {
        try {
            return $engine->status($workflowId)->value;
        } catch (\Throwable) {
            return WorkflowStatus::Paused->value;
        }
    }

    private static function refuseWhileDraining(CallContext $call): void
    {
        if ($call->server->isDraining()) {
            throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
        }
    }
}
