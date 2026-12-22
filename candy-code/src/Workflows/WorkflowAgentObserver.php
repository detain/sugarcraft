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
 * sender it does not know. An agent that does over what another did is told
 * what that one was ({@see UnfinishedSteps}).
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

    /** @var array<string, array<string, string>> the Bash lines each running agent has asked for, by call id */
    private array $commands = [];

    /**
     * @param ?string $transcriptScope the directory segment the transcripts are kept under (the run id);
     *        null keeps none
     * @param ?string $transcriptRoot  where transcripts live; null is {@see SubAgentTranscriptLog::defaultRoot()}
     * @param UnfinishedSteps $unfinished what the agents take over from, a resumed run's earlier legs first
     * @param ?string $projectRoot where the agents' commands run, to tell which of them only read inside it
     */
    public function __construct(
        private readonly ?WorkflowProgressJournal $journal = null,
        private readonly ?string $transcriptScope = null,
        private readonly ?string $transcriptRoot = null,
        private readonly UnfinishedSteps $unfinished = new UnfinishedSteps(),
        private readonly ?string $projectRoot = null,
    ) {
    }

    public function journal(): ?WorkflowProgressJournal
    {
        return $this->journal;
    }

    /** The run announced $line ({@see WorkflowEngine::setAnnouncementSink()} says what the kinds are). */
    public function announced(string $line, string $kind, ?string $stage): void
    {
        $this->journal?->announced($line, $kind, $stage);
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
                $stepId = basename($log->path(), '.jsonl');
                $this->inboxes[$agent->id] = MailboxTurnInbox::new(
                    $mailboxes,
                    $stepId,
                    $log,
                    AgentRunCards::MAIN,
                    again: $agent->attempt > 1,
                    before: array_values(array_diff($this->unfinished->takenBy($agent->id), [$stepId])),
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
        if ($event->toolName === 'Bash' && \is_string($event->arguments['command'] ?? null)) {
            $this->commands[$agent->id][$event->toolCallId] = $event->arguments['command'];
        }
    }

    public function toolFinished(SubAgent $agent, ToolFinished $event): void
    {
        ($this->logs[$agent->id] ?? null)?->toolResult($event->toolCallId, $event->toolName, !$event->result->isError(), $event->result->content());
        $command = $this->commands[$agent->id][$event->toolCallId] ?? null;
        unset($this->commands[$agent->id][$event->toolCallId]);
        if ($command !== null && $event->result->isError() && $agent->step !== null) {
            $patterns = RefusedCommands::patterns($agent, $command, $event->result->content(), $this->projectRoot);
            if ($patterns !== null) {
                $this->journal?->commandRefused($agent->id, $agent->step->stage, $patterns);
            }
        }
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
        unset($this->logs[$agent->id], $this->recorders[$agent->id], $this->inboxes[$agent->id], $this->commands[$agent->id]);
    }

    /**
     * The fan-out of stage $stage, inside the `uses:` stages $within, is about
     * to start its first item.
     *
     * @param list<array{stage: string, round: int}> $within
     * @param list<?string> $names of all its items ({@see StepLabel::itemName()}), those that will not run too
     */
    public function fanningOut(array $within, string $stage, array $names): void
    {
        $this->unfinished->items($within, $stage, $names);
    }

    /**
     * The engine is about to hand $agents to its pool.
     *
     * @param list<SubAgent> $agents
     */
    public function dispatching(array $agents): void
    {
        $labelled = array_filter($agents, static fn (SubAgent $agent): bool => $agent->step !== null);
        foreach ($labelled as $agent) {
            $this->unfinished->begun($agent->step, $agent->step->name());
        }
        foreach ($labelled as $agent) {
            $this->unfinished->take($agent->step, $agent->step->name(), $agent->id);
        }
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
        $this->unfinished->ended($result->agentId, $result->isSuccess());
        // Attempt 0 never ran: there is no start for an end to answer.
        if ($agent === null || $agent->attempt === 0) {
            return;
        }
        $log = $this->logFor($agent->id);
        if ($agent->step !== null && $log !== null) {
            $step = [$agent->step, $agent->step->name(), basename($log->path(), '.jsonl')];
            $result->isSuccess() ? $this->unfinished->done(...$step) : $this->unfinished->add(...$step);
        }
        if ($result->isSuccess() || $here === $agent->attempt) {
            return;
        }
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
     * Stage $stage, inside the `uses:` stages $within, is over and the run
     * goes on: whatever its agents were sent and nobody read or took over is
     * lost. The transcript of the agent it was sent to says so for each message.
     *
     * @param list<array{stage: string, round: int}> $within
     * @return list<string> what to tell whoever follows the run
     */
    public function stageSettled(array $within, string $stage): array
    {
        return $this->lost($this->unfinished->leftOf($within, $stage), \count($within));
    }

    /**
     * The run completed with the stages $stages. A stage that an edited plan
     * renamed or removed was never over, so what its agents were sent is lost
     * only now.
     *
     * @param list<string> $stages
     * @return list<string> what to tell whoever follows the run
     */
    public function runCompleted(array $stages): array
    {
        return $this->lost($this->unfinished->left($stages), 0);
    }

    /**
     * @param array<string, array{label: StepLabel, name: string, discarded: bool}> $left {@see UnfinishedSteps::leftOf()}
     * @param int $depth how many `uses:` stages are around the stage to name
     * @return list<string>
     */
    private function lost(array $left, int $depth): array
    {
        $mailboxes = $this->transcriptScope === null || $this->transcriptScope === '' ? null : self::mailboxes($this->transcriptScope, $this->transcriptRoot);
        $lost = [];
        foreach ($left as $id => $step) {
            if ($mailboxes === null || $mailboxes->size((string) $id) === 0) {
                continue;
            }
            $count = MailboxTurnInbox::undelivered($mailboxes, (string) $id, $this->logFor((string) $id), $step['discarded']);
            if ($count > 0) {
                $label = $step['label'];
                $which = array_filter([$label->item, $label->role, $label->round > 1 ? "round {$label->round}" : ''], static fn (?string $part): bool => (string) $part !== '');
                $lost[$label->within[$depth]['stage'] ?? $label->stage][$step['discarded'] ? 'discarded' : 'late'][] = $step['name'] . ($which === [] ? '' : ' (' . implode(', ', $which) . ')');
            }
        }

        $lines = [];
        foreach ($lost as $stage => $kinds) {
            foreach ($kinds as $kind => $names) {
                $lines[] = sprintf(
                    $kind === 'discarded'
                        ? "Stage '%s': messages sent to %s were lost with the work of an earlier agent, which nobody repeated; its transcript names them, so send again what still holds"
                        : "Stage '%s': messages sent to %s came after the agent's last step, so nobody acted on them; its transcript names them",
                    $stage,
                    implode(', ', $names),
                );
            }
        }

        return $lines;
    }

    /**
     * A command stage or step runs $argv.
     *
     * @param list<string> $argv
     * @param ?string $cwd the directory it runs in, when it names one
     */
    public function commandStarted(string $name, StepLabel $label, array $argv, ?string $cwd = null): CommandObservation
    {
        $id = $name . '-command-' . uniqid(getmypid() . '_', true);
        $line = ($cwd === null ? '' : CommandStageRunner::commandLine(['cd', $cwd]) . ' && ') . CommandStageRunner::commandLine($argv);

        return new CommandObservation($this->journal, $this->logFor($id), $id, $label, $line);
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
