<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\AgentResult;
use SugarCraft\Code\Agents\AgentStatus;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Agents\SubAgent;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;

/**
 * What a workflow's stage agents leave behind while they run: a line in the
 * run's {@see WorkflowProgressJournal} when each starts and settles, and a
 * {@see SubAgentTranscriptLog} per agent under the run id
 * (`~/.candy-code/subagents/<runId>/<agentId>.jsonl`) holding its task, its
 * tool calls and their results, and its answer.
 *
 * WHY. Before this a stage agent left no trace but the final run record: a
 * failed or phantom item of a 200-agent run could not be examined at all,
 * and the model was reduced to decoding a multi-megabyte capture with `php
 * -r`. The transcript is the per-item evidence; the journal line names its
 * path, so a progress reader can link a row to the agent's whole story.
 *
 * Attached to the {@see \SugarCraft\Code\Agents\EngineExecutor} that runs the
 * stage agents. It travels into the forked members of a parallel stage with
 * the executor, and every write is a best-effort line append, so a lost line
 * never costs the run.
 */
final class WorkflowAgentObserver
{
    /** @var array<string, SubAgentTranscriptLog> */
    private array $logs = [];

    /**
     * @param ?string $transcriptScope the directory segment the transcripts are kept under (the run id);
     *        null keeps none
     * @param ?string $transcriptRoot  where transcripts live; null is {@see SubAgentTranscriptLog::defaultRoot()}
     */
    public function __construct(
        private readonly ?WorkflowProgressJournal $journal = null,
        private readonly ?string $transcriptScope = null,
        private readonly ?string $transcriptRoot = null,
    ) {
    }

    public function journal(): ?WorkflowProgressJournal
    {
        return $this->journal;
    }

    public function started(SubAgent $agent): void
    {
        $log = $this->log($agent);
        $log?->user($agent->task);
        $this->journal?->agentStarted($agent->id, $agent->agent->name, $log?->path());
    }

    public function toolStarted(SubAgent $agent, ToolStarted $event): void
    {
        ($this->logs[$agent->id] ?? null)?->toolCall($event->toolCallId, $event->toolName, $event->arguments);
    }

    public function toolFinished(SubAgent $agent, ToolFinished $event): void
    {
        ($this->logs[$agent->id] ?? null)?->toolResult($event->toolCallId, $event->toolName, !$event->result->isError(), $event->result->content());
    }

    public function settled(SubAgent $agent, AgentResult $result): void
    {
        $log = $this->logs[$agent->id] ?? null;
        $error = $result->error?->getMessage();
        if ($log !== null) {
            $output = trim((string) $result->output);
            if ($output !== '') {
                $log->assistant($output);
            }
            $log->status($result->status->value, $result->isSuccess() ? 'complete' : 'failed', $error);
        }
        $this->journal?->agentSettled(
            $agent->id,
            $agent->agent->name,
            $result->status === AgentStatus::Completed && $error === null ? 'completed' : $result->status->value,
            $result->tokensUsed,
            $result->costUsd,
            $error,
            $log?->path(),
        );
        unset($this->logs[$agent->id]);
    }

    private function log(SubAgent $agent): ?SubAgentTranscriptLog
    {
        if ($this->transcriptScope === null || $this->transcriptScope === '') {
            return null;
        }
        $root = $this->transcriptRoot ?? SubAgentTranscriptLog::defaultRoot();
        if ($root === null) {
            return null;
        }

        return $this->logs[$agent->id] = SubAgentTranscriptLog::forRun($this->transcriptScope, $agent->id, $root);
    }
}
