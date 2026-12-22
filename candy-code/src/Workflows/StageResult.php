<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Core\Concerns\Mutable;

/**
 * Represents the result of a single stage within a workflow execution.
 *
 * Mirrors the stage-level result shape used in WorkflowResult::stageResults[].
 * Each stage aggregates the outcomes of its constituent agents along with
 * timing and status information for the stage as a whole.
 */
final readonly class StageResult
{
    use Mutable;

    /**
     * @param string            $stageName     Unique name of this stage within the workflow.
     * @param WorkflowStatus    $status       Current execution status of the stage.
     * @param string|null       $output       Stage-level output string, if any.
     * @param string|null       $error        Stage-level error message, if any.
     * @param \SugarCraft\Code\Agents\AgentResult[] $agents Results for each agent executed within this stage.
     * @param \DateTimeImmutable $startedAt    Wall-clock time the stage began.
     * @param \DateTimeImmutable|null $completedAt Wall-clock time the stage finished, or null if still running.
     * @param bool              $tolerated    The stage failed and is `optional: true`: its status and error say so, and the
     *                                        run went on as if it had answered with nothing.
     * @param bool              $closing      An `always: true` stage that ran because the run was ending: no part of the
     *                                        work a resume carries on with.
     * @param int               $optionalFailed How many optional stages failed inside the workflow this stage includes.
     */
    public function __construct(
        public string                $stageName,
        public WorkflowStatus        $status,
        public ?string               $output = null,
        public ?string               $error = null,
        public array                 $agents = [],
        public \DateTimeImmutable    $startedAt = new \DateTimeImmutable(),
        public ?\DateTimeImmutable   $completedAt = null,
        public bool                  $tolerated = false,
        public bool                  $closing = false,
        public int                   $optionalFailed = 0,
    ) {}

    /**
     * Whether the run may build on this stage: it completed without an error,
     * or it is optional and its failure is settled. Only {@see $tolerated}
     * tells the two apart.
     */
    public function isSuccess(): bool
    {
        return $this->tolerated || ($this->status === WorkflowStatus::Completed && $this->error === null);
    }

    /**
     * Whether the stage failed the run (error present or status is
     * Failed/Cancelled, and nobody declared that it may).
     */
    public function isFailure(): bool
    {
        return !$this->tolerated && ($this->error !== null
            || $this->status === WorkflowStatus::Failed
            || $this->status === WorkflowStatus::Cancelled);
    }

    /** This failure as the settled one of an optional stage, which answers with nothing. */
    public function asTolerated(): self
    {
        return $this->mutate(['status' => WorkflowStatus::Failed, 'output' => '', 'error' => $this->error ?? 'the stage failed', 'tolerated' => true, 'optionalFailed' => 0]);
    }

    /** The output, or of a stage that failed what its agents or its command had said until then. */
    public function printed(): string
    {
        return ($this->output ?? '') !== '' || $this->status !== WorkflowStatus::Failed
            ? $this->output ?? ''
            : implode("\n", array_filter(array_map(static fn ($agent): string => (string) $agent->output, $this->agents), static fn (string $said): bool => $said !== ''));
    }

    /** This row as one of a run that was ending. */
    public function asClosing(): self
    {
        return $this->mutate(['closing' => true]);
    }

    /**
     * Elapsed time in milliseconds between startedAt and completedAt.
     * Returns 0 if completedAt is null (stage is still running).
     */
    public function durationMs(): int
    {
        if ($this->completedAt === null) {
            return 0;
        }

        $startMs = (float) $this->startedAt->format('U.u');
        $finishMs = (float) $this->completedAt->format('U.u');

        return (int) (($finishMs - $startMs) * 1000);
    }
}
