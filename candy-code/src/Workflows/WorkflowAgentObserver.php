<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\Live\TranscriptRecorder;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Backend\MailboxTurnInbox;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;

/**
 * What a workflow's stage agents leave behind while they run: a line in the
 * run's {@see WorkflowProgressJournal} when each starts and settles, and a
 * {@see SubAgentTranscriptLog} per agent under the run id
 * (`~/.candy-code/subagents/<runId>/<agentId>.jsonl`) holding its task, what
 * it says and thinks as it goes, its tool calls and their results, and its
 * answer. A command stage or step
 * leaves the same two things, the command being its one tool call.
 *
 * WHY. Before this a stage agent left no trace but the final run record: a
 * failed or phantom item of a 200-agent run could not be examined at all,
 * and the model was reduced to decoding a multi-megabyte capture with `php
 * -r`. The transcript is the per-item evidence; the journal line names its
 * path, so a progress reader can link a row to the agent's whole story.
 *
 * MESSAGES. An agent with a transcript also has a mailbox, `(run id, step id)`
 * in {@see mailboxes()}, the step id being its transcript's file name without
 * `.jsonl` ({@see WorkflowStep::$id}). It reads it at each of its steps. Who
 * sent a message decides what it is worth, and {@see MailboxTurnInbox} tells
 * the agent: the user's (signed under the launch key, or dropped) carries the
 * user's authority; the session's own agent, which started the run, gives task
 * direction and no approval; any other agent's is a report to weigh. A stage
 * agent has no agents of its own, so the last is the careful reading of a
 * sender it does not know.
 *
 * TWO SEATS. Attached to the {@see \SugarCraft\Code\Agents\EngineExecutor}
 * that runs the stage agents, it travels into the forked members of a
 * parallel stage with the executor and hears each start, call and end
 * there. Attached to the {@see WorkflowEngine} too ({@see
 * WorkflowEngine::setAgentObserver()} does both), it hears every agent
 * dispatched and settled in the parent: a child that was killed or crashed
 * wrote no end, and without the engine's word for it the agent would look
 * alive for ever.
 *
 * Every write is a best-effort line append, so a lost line never costs the run.
 */
final class WorkflowAgentObserver
{
    /** @var array<string, SubAgentTranscriptLog> */
    private array $logs = [];

    /** @var array<string, TranscriptRecorder> */
    private array $recorders = [];

    /** @var array<string, MailboxTurnInbox> */
    private array $inboxes = [];

    /** @var array<string, SubAgent> dispatched by the engine and not settled yet, by id */
    private array $dispatched = [];

    /** @var array<string, int> the attempt of each dispatched agent whose end was written in THIS process */
    private array $settledHere = [];

    private string $sessionModel = '';

    /**
     * @param ?string $transcriptScope the directory segment the transcripts are kept under (the run id);
     *        null keeps none
     * @param ?string $transcriptRoot  where transcripts live; null is {@see SubAgentTranscriptLog::defaultRoot()}
     * @param array<string, list<string>> $unfinished {@see unfinishedSteps()}, for a run that is resumed
     */
    public function __construct(
        private readonly ?WorkflowProgressJournal $journal = null,
        private readonly ?string $transcriptScope = null,
        private readonly ?string $transcriptRoot = null,
        private readonly array $unfinished = [],
    ) {
    }

    /**
     * The agents an earlier leg of the run whose journal is at $path started
     * and did not see complete, for the agent that does the same piece of the
     * plan in the next leg: it takes over the messages they were sent.
     * Asked before the next leg writes its first line.
     *
     * @return array<string, list<string>> step ids, the oldest first, by {@see place()}
     */
    public static function unfinishedSteps(string $path): array
    {
        $unfinished = [];
        foreach (is_file($path) ? WorkflowStepFeed::at($path)->drain()->steps() : [] as $step) {
            // A line from before steps were labelled does not say what it did.
            if ($step->kind !== WorkflowStep::KIND_AGENT || $step->transcript === null || $step->label->stage === '') {
                continue;
            }
            $place = self::place($step->label, $step->name);
            if ($step->status === WorkflowStep::COMPLETED) {
                unset($unfinished[$place]);
            } else {
                $unfinished[$place][] = $step->id;
            }
        }

        return $unfinished;
    }

    private static function place(StepLabel $label, string $name): string
    {
        return (string) json_encode([$name, $label->toArray()], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function journal(): ?WorkflowProgressJournal
    {
        return $this->journal;
    }

    /** @param string $sessionModel the model an agent that asks for none runs on */
    public function started(SubAgent $agent, string $sessionModel = ''): void
    {
        $this->sessionModel = $sessionModel;
        $log = $this->logFor($agent->id);
        if ($log !== null) {
            $this->logs[$agent->id] = $log;
            $this->recorders[$agent->id] = TranscriptRecorder::to($log);
            $mailboxes = self::mailboxes((string) $this->transcriptScope, $this->transcriptRoot);
            if ($mailboxes !== null) {
                $this->inboxes[$agent->id] = MailboxTurnInbox::new(
                    $mailboxes,
                    basename($log->path(), '.jsonl'),
                    $log,
                    AgentRunCards::MAIN,
                    again: $agent->attempt > 1,
                    before: $agent->step === null ? [] : $this->unfinished[self::place($agent->step, $agent->step->name())] ?? [],
                );
            }
            $log->user($agent->task);
        }
        $this->journal?->agentStarted($agent->id, self::name($agent), $log?->path(), $agent->step, $agent->attempt, $this->model($agent));
    }

    /** Where the running $agent's prose and reasoning go as they stream; null when it keeps no transcript. */
    public function recorder(SubAgent $agent): ?TranscriptRecorder
    {
        return $this->recorders[$agent->id] ?? null;
    }

    /** The messages waiting for the running $agent; null when it keeps no transcript. */
    public function inbox(SubAgent $agent): ?MailboxTurnInbox
    {
        return $this->inboxes[$agent->id] ?? null;
    }

    /**
     * The mailboxes of run $runId's agents, each under its step id. Null when
     * there is no owned home to keep them in.
     *
     * @param ?string $transcriptRoot where the run's transcripts live, the mailboxes being beside them; null is the default root
     */
    public static function mailboxes(string $runId, ?string $transcriptRoot = null): ?AgentInbox
    {
        return AgentInbox::forSession($runId, null, $transcriptRoot === null ? null : \dirname(rtrim($transcriptRoot, '/')) . '/' . AgentInbox::DIR_NAME);
    }

    public function toolStarted(SubAgent $agent, ToolStarted $event): void
    {
        ($this->recorders[$agent->id] ?? null)?->close();
        ($this->logs[$agent->id] ?? null)?->toolCall($event->toolCallId, $event->toolName, $event->arguments);
    }

    public function toolFinished(SubAgent $agent, ToolFinished $event): void
    {
        ($this->logs[$agent->id] ?? null)?->toolResult($event->toolCallId, $event->toolName, !$event->result->isError(), $event->result->content());
    }

    public function settled(SubAgent $agent, AgentResult $result): void
    {
        $log = $this->logs[$agent->id] ?? null;
        if ($log !== null) {
            ($this->recorders[$agent->id] ?? null)?->finish((string) $result->output);
            self::end($log, $result);
        }
        $this->journalEnd($agent, $result, $log);
        if (isset($this->dispatched[$agent->id])) {
            $this->settledHere[$agent->id] = $agent->attempt;
        }
        unset($this->logs[$agent->id], $this->recorders[$agent->id], $this->inboxes[$agent->id]);
    }

    /**
     * The engine is about to hand $agents to its pool.
     *
     * @param list<SubAgent> $agents
     */
    public function dispatching(array $agents): void
    {
        foreach ($agents as $agent) {
            $this->dispatched[$agent->id] = $agent;
        }
    }

    /**
     * The engine has the final result of a dispatched agent. When it did not
     * complete, its end is written here unless this process wrote it: the
     * agent's own process may have been killed before it could. A child that
     * did write one makes this the second line for the attempt, which every
     * reader expects.
     */
    public function settledInParent(AgentResult $result): void
    {
        $agent = $this->dispatched[$result->agentId] ?? null;
        $here = $this->settledHere[$result->agentId] ?? null;
        unset($this->dispatched[$result->agentId], $this->settledHere[$result->agentId]);
        // Attempt 0 never ran: there is no start for an end to answer.
        if ($agent === null || $result->isSuccess() || $agent->attempt === 0 || $here === $agent->attempt) {
            return;
        }
        $log = $this->logFor($agent->id);
        if ($log !== null && !$log->endsWithStatus()) {
            self::end($log, $result);
        }
        $this->journalEnd($agent, $result, $log, true);
    }

    /**
     * The pool is done with $agents: any that started and never came back
     * with a result (a stopped wave drops them) was stopped.
     *
     * @param list<SubAgent> $agents
     */
    public function dispatched(array $agents): void
    {
        foreach ($agents as $agent) {
            if (isset($this->dispatched[$agent->id])) {
                $this->settledInParent(new AgentResult(
                    agentId: $agent->id,
                    status: AgentStatus::Stopped,
                    error: new \RuntimeException('stopped before it produced a result'),
                    completedAt: new \DateTimeImmutable(),
                ));
            }
        }
    }

    /**
     * A command stage or step runs $argv.
     *
     * @param list<string> $argv
     * @return \Closure(bool, string, ?string): void what to call when it ended: whether it succeeded, its output, its error
     */
    public function commandStarted(string $name, StepLabel $label, array $argv): \Closure
    {
        $id = $name . '-command-' . uniqid(getmypid() . '_', true);
        $log = $this->logFor($id);
        $log?->toolCall($id, 'Bash', ['command' => implode(' ', $argv)]);
        $this->journal?->agentStarted($id, $label->name(), $log?->path(), $label, kind: WorkflowStep::KIND_COMMAND);

        return function (bool $ok, string $output, ?string $error) use ($id, $label, $log): void {
            $log?->toolResult($id, 'Bash', $ok, $ok || $error === null ? $output : trim($output . "\n" . $error));
            $log?->status($ok ? 'completed' : 'failed', $ok ? 'complete' : 'failed', $error);
            $this->journal?->agentSettled($id, $label->name(), $ok ? 'completed' : 'failed', 0, 0.0, $error, $log?->path(), $label, kind: WorkflowStep::KIND_COMMAND);
        };
    }

    private function journalEnd(SubAgent $agent, AgentResult $result, ?SubAgentTranscriptLog $log, bool $byEngine = false): void
    {
        $error = $result->error?->getMessage();
        $this->journal?->agentSettled(
            $agent->id,
            self::name($agent),
            // Completed with an error is a success to nobody.
            $result->status === AgentStatus::Completed && $error !== null ? AgentStatus::Failed->value : $result->status->value,
            $result->tokensUsed,
            $result->costUsd,
            $error,
            $log?->path(),
            $agent->step,
            $agent->attempt,
            $this->model($agent),
            byEngine: $byEngine,
        );
    }

    private static function end(SubAgentTranscriptLog $log, AgentResult $result): void
    {
        $log->status($result->status->value, $result->isSuccess() ? 'complete' : 'failed', $result->error?->getMessage());
    }

    private static function name(SubAgent $agent): string
    {
        return $agent->step === null ? $agent->agent->name : $agent->step->name();
    }

    /** The model it really runs on once that is known, else the one asked for, else the session's ('' in a process that ran no agent). */
    private function model(SubAgent $agent): string
    {
        return $agent->runModel !== '' ? $agent->runModel : ($agent->model ?? $this->sessionModel);
    }

    private function logFor(string $id): ?SubAgentTranscriptLog
    {
        if ($this->transcriptScope === null || $this->transcriptScope === '') {
            return null;
        }
        $root = $this->transcriptRoot ?? SubAgentTranscriptLog::defaultRoot();

        return $root === null ? null : SubAgentTranscriptLog::forRun($this->transcriptScope, $id, $root);
    }
}
