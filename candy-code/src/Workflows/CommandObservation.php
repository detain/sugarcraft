<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;

/**
 * One command stage or map step in the run's feed, from its first start to its
 * end: a journal line when each attempt starts and ends, and a transcript that
 * holds each as one tool call with its result.
 *
 * A COMMAND THAT IS RETRIED IS ONE STEP. Its attempts share the id and the
 * transcript, as an agent's do, and a reader learns from the line's `attempt`
 * that it is not the first. Without that a command that failed twice and then
 * worked showed as one that took long.
 *
 * {@see WorkflowAgentObserver::commandStarted()} makes it.
 */
final class CommandObservation
{
    private int $attempt = 0;

    public function __construct(
        private readonly ?WorkflowProgressJournal $journal,
        private readonly ?SubAgentTranscriptLog $log,
        private readonly string $id,
        private readonly StepLabel $label,
        private readonly string $line,
    ) {
        $this->begin();
    }

    /** The attempt under way failed, and the command runs again. */
    public function retried(string $output, ?string $error): void
    {
        $this->attemptEnded(false, $output, $error);
        $this->begin();
    }

    /** The command is over: $output and $error are its last attempt's. */
    public function ended(bool $ok, string $output, ?string $error): void
    {
        $this->attemptEnded($ok, $output, $error);
        $this->log?->status($ok ? 'completed' : 'failed', $ok ? 'complete' : 'failed', $error);
    }

    private function begin(): void
    {
        $this->attempt++;
        $this->log?->toolCall($this->callId(), 'Bash', ['command' => $this->line]);
        $this->journal?->agentStarted($this->id, $this->label->name(), $this->log?->path(), $this->label, $this->attempt, kind: WorkflowStep::KIND_COMMAND);
    }

    private function attemptEnded(bool $ok, string $output, ?string $error): void
    {
        $this->log?->toolResult($this->callId(), 'Bash', $ok, $ok || $error === null ? $output : trim($output . "\n" . $error));
        $this->journal?->agentSettled($this->id, $this->label->name(), $ok ? 'completed' : 'failed', 0, 0.0, $error, $this->log?->path(), $this->label, $this->attempt, kind: WorkflowStep::KIND_COMMAND);
    }

    private function callId(): string
    {
        return $this->attempt === 1 ? $this->id : $this->id . '-' . $this->attempt;
    }
}
