<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Core\Concerns\Mutable;

/**
 * Represents the result of a complete workflow execution.
 *
 * Aggregates stage-level results, timing, and cost metrics for the
 * entire workflow run. Returned by WorkflowEngine upon completion.
 */
final readonly class WorkflowResult
{
    use Mutable;

    /**
     * @param string            $workflowId    Unique identifier of the executed workflow.
     * @param WorkflowStatus    $status        Final execution status of the workflow.
     * @param StageResult[]     $stageResults  Ordered list of stage results.
     * @param array             $context       Final workflow context after all stages.
     * @param int               $totalTokens    Cumulative tokens used across all stages.
     * @param float             $totalCost     Cumulative cost in USD across all stages.
     * @param \DateTimeImmutable $startedAt     Wall-clock time the workflow began.
     * @param \DateTimeImmutable|null $completedAt Wall-clock time the workflow finished, or null if still running.
     * @param list<string>      $announcements P2-2: the run's announcements in the order they were made — stage
     *                                         `announce:` lines and the engine's mandatory notices (from.max truncation,
     *                                         minSuccess casualties, budget stops, the agent ceiling).
     * @param int               $stagesCarried P1-8: how many leading stages a Workflow-tool resume carried from the
     *                                         run's record without dispatching (0 for every other run).
     * @param int               $tokensBefore  What the calls before this resume of a Workflow-tool run used: a ceiling
     *                                         of the run counts it, {@see $totalTokens} does not (0 for every other run).
     * @param ?WorkflowAnswer   $result        What the run has to say in the end; null when it has nothing, as a run that
     *                                         did not complete.
     * @param bool              $stopped       Of a cancelled run: the user asked it to stop after what was under way,
     *                                         so that came to its end and the run can be resumed.
     */
    public function __construct(
        public string                $workflowId,
        public WorkflowStatus        $status,
        public array                 $stageResults = [],
        public array                 $context = [],
        public int                   $totalTokens = 0,
        public float                 $totalCost = 0.0,
        public \DateTimeImmutable    $startedAt = new \DateTimeImmutable(),
        public ?\DateTimeImmutable   $completedAt = null,
        public array                 $announcements = [],
        public int                   $stagesCarried = 0,
        public int                   $tokensBefore = 0,
        public ?WorkflowAnswer       $result = null,
        public bool                  $stopped = false,
    ) {}

    /** P1-8: this result with $count leading stages marked as carried from a record. */
    public function withStagesCarried(int $count): self
    {
        return $this->mutate(['stagesCarried' => max(0, $count)]);
    }

    /** @param list<string> $lines said after what the run announced itself */
    public function withAnnouncements(array $lines): self
    {
        return $lines === [] ? $this : $this->mutate(['announcements' => [...$this->announcements, ...$lines]]);
    }

    /** This result of a cancelled run whose last step came to its end, since the user asked it to stop only after that. */
    public function asStopped(): self
    {
        return $this->mutate(['stopped' => true]);
    }

    /** This result with $tokens named as what the run's earlier calls used. */
    public function withTokensBefore(int $tokens): self
    {
        return $this->mutate(['tokensBefore' => max(0, $tokens)]);
    }

    /**
     * Whether the workflow completed successfully (terminal status is Completed).
     */
    public function isSuccess(): bool
    {
        return $this->status === WorkflowStatus::Completed;
    }

    /**
     * Whether the workflow failed (terminal status is Failed or Cancelled).
     */
    public function isFailure(): bool
    {
        return $this->status === WorkflowStatus::Failed
            || $this->status === WorkflowStatus::Cancelled;
    }

    /**
     * The first stage that failed, or null when none did.
     *
     * The engine puts the REASON a run failed on the stage it belongs to (a
     * declared tool this session's permission mode refuses, a stage with no
     * tasks, an agent error), and {@see $status} carries only that something
     * did. Without this, a caller rendering a result has the word "failed" and
     * nothing else to say — which is what `/workflow run` printed.
     *
     * The FIRST, not all of them: {@see WorkflowEngine::runFromWorkflow()} fails
     * fast, so there is at most one failed stage per run today. Written to
     * survive that changing rather than to assume it.
     */
    public function firstFailure(): ?StageResult
    {
        foreach ($this->stageResults as $stage) {
            if ($stage->isFailure()) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * The optional stages that failed. A run that has any did complete, and
     * whoever tells of it says this with it.
     *
     * @return list<StageResult>
     */
    public function tolerated(): array
    {
        return array_values(array_filter($this->stageResults, static fn (StageResult $stage): bool => $stage->tolerated));
    }

    /** How many optional stages failed, those of an included workflow too. */
    public function optionalFailed(): int
    {
        return count($this->tolerated()) + array_sum(array_map(static fn (StageResult $stage): int => $stage->optionalFailed, $this->stageResults));
    }

    /**
     * How the run ended, for a person or a model: `completed` alone says that
     * nothing failed, so with an optional stage that did it is
     * `completed, 1 optional stage failed`. A program reads {@see $status}.
     */
    public function verdict(): string
    {
        $without = $this->isSuccess() ? self::without($this->optionalFailed()) : null;

        return $this->status->value . ($without === null ? '' : ', ' . $without);
    }

    /** What the row of a run ends on: why it failed, or what a completed one went without; null when there is nothing to say. */
    public function remark(): ?string
    {
        return $this->isSuccess() ? self::without($this->optionalFailed()) : $this->firstFailure()?->error;
    }

    /** `1 optional stage failed`, or null when none did. */
    public static function without(int $optionalFailed): ?string
    {
        return $optionalFailed === 0 ? null : sprintf('%d optional stage%s failed', $optionalFailed, $optionalFailed === 1 ? '' : 's');
    }

    /** The word at the head of a report ({@see verdict()}, `Workflow 'x' completed, ...: `), or null when $report has none. */
    public static function statusOf(string $report): ?WorkflowStatus
    {
        return preg_match("/^Workflow '[^']*' ([a-z]+)(?:, \\d+ optional stages? failed)?:/", $report, $said) === 1 ? WorkflowStatus::tryFrom($said[1]) : null;
    }

    /** How many optional stages the head of a completed run's report says failed: that of the tool, or of `/workflow`. */
    public static function optionalFailedOf(string $report): int
    {
        return preg_match("/^(?:\\*\\*)?Workflow '[^']*' (?:resumed and )?completed, (\\d+) optional stages? failed(?::|\\*\\*)/", $report, $said) === 1 ? (int) $said[1] : 0;
    }

    /** How many stages did what they were for: `3 of 4 stages succeeded`. */
    public function tally(int $declared): string
    {
        $succeeded = count(array_filter($this->stageResults, static fn (StageResult $stage): bool => $stage->isSuccess() && !$stage->tolerated));

        return sprintf('%d of %d stage%s succeeded', $succeeded, $declared, $declared === 1 ? '' : 's');
    }

    /**
     * Elapsed time in milliseconds for this workflow.
     * Returns 0 if completedAt is null (workflow is still running).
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

    /**
     * Total elapsed time in milliseconds across all stageResults.
     * Sums the individual stage durations, not the workflow-level time span.
     * Returns 0 if no stages have completed.
     */
    public function totalDurationMs(): int
    {
        $total = 0;

        foreach ($this->stageResults as $stage) {
            $total += $stage->durationMs();
        }

        return $total;
    }
}
