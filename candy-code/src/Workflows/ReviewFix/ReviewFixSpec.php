<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\ReviewFix;

use SugarCraft\Code\Workflows\WorkflowTask;
use SugarCraft\Core\Concerns\Mutable;

/**
 * A parsed `type: review-fix` declaration: who reviews, who (optionally)
 * adjudicates, who fixes, and when the loop gives up.
 *
 * The workflow keeps a review-fix stage as a plain stage array (so every
 * generic walker, hash and preset merge sees its tasks); this is the typed
 * view the engine runs, built from that array by {@see fromStage()}.
 */
final class ReviewFixSpec
{
    use Mutable;

    /** What an exhausted or stalled loop does: fail the step, or record the verdict and move on. */
    public const ON_EXHAUSTED = ['fail', 'complete'];

    /** The severities that make a round "not clean" unless the author says otherwise. */
    public const DEFAULT_BLOCKING = ['critical', 'major'];

    /** The keys a review-fix stage or map step may carry. */
    public const KEYS = ['name', 'type', 'when', 'reviewers', 'judge', 'fixer', 'max', 'stall', 'blocking', 'onExhausted', 'budget', 'announce', 'optional', 'always'];

    /**
     * @param list<WorkflowTask> $reviewers
     * @param list<string>       $blocking
     */
    public function __construct(
        public readonly array $reviewers,
        public readonly WorkflowTask $fixer,
        public readonly ?WorkflowTask $judge = null,
        public readonly ?int $max = null,
        public readonly ?int $stall = null,
        public readonly array $blocking = self::DEFAULT_BLOCKING,
        public readonly string $onExhausted = 'fail',
        public readonly ?int $budgetTokens = null,
    ) {
        if ($reviewers === [] || !array_is_list($reviewers)) {
            throw new \InvalidArgumentException('a review-fix loop needs at least one reviewer');
        }
        foreach ($reviewers as $reviewer) {
            if (!$reviewer instanceof WorkflowTask) {
                throw new \InvalidArgumentException('every review-fix reviewer must be a task');
            }
        }
        if ($max !== null && $max < 1) {
            throw new \InvalidArgumentException("review-fix \"max\" must be at least 1, got {$max}");
        }
        if ($stall !== null && $stall < 1) {
            throw new \InvalidArgumentException("review-fix \"stall\" must be at least 1, got {$stall}");
        }
        if ($blocking === [] || array_diff($blocking, ReviewVerdictSchema::SEVERITIES) !== []) {
            throw new \InvalidArgumentException('review-fix "blocking" must list severities drawn from ' . implode(', ', ReviewVerdictSchema::SEVERITIES));
        }
        if (!in_array($onExhausted, self::ON_EXHAUSTED, true)) {
            throw new \InvalidArgumentException("review-fix \"onExhausted\" must be fail or complete, got \"{$onExhausted}\"");
        }
        if ($budgetTokens !== null && $budgetTokens < 1) {
            throw new \InvalidArgumentException("review-fix \"budget.tokens\" must be at least 1, got {$budgetTokens}");
        }
    }

    /**
     * The typed view of a stage array as {@see toStage()} writes it.
     *
     * @param array<array-key, mixed> $stage
     * @throws \InvalidArgumentException
     */
    public static function fromStage(array $stage): self
    {
        $fixer = $stage['fixer'] ?? null;
        if (!$fixer instanceof WorkflowTask) {
            throw new \InvalidArgumentException('a review-fix loop needs a fixer task');
        }
        $judge = $stage['judge'] ?? null;
        if ($judge !== null && !$judge instanceof WorkflowTask) {
            throw new \InvalidArgumentException('a review-fix judge must be a task');
        }
        $budget = $stage['budget'] ?? null;

        return new self(
            reviewers: is_array($stage['reviewers'] ?? null) ? array_values($stage['reviewers']) : [],
            fixer: $fixer,
            judge: $judge,
            max: is_int($stage['max'] ?? null) ? $stage['max'] : null,
            stall: is_int($stage['stall'] ?? null) ? $stage['stall'] : null,
            blocking: is_array($stage['blocking'] ?? null) ? array_values($stage['blocking']) : self::DEFAULT_BLOCKING,
            onExhausted: is_string($stage['onExhausted'] ?? null) ? $stage['onExhausted'] : 'fail',
            budgetTokens: is_array($budget) && is_int($budget['tokens'] ?? null) ? $budget['tokens'] : null,
        );
    }

    /**
     * The declaration as stage-array fields (name and type excluded): the
     * shape the workflow stores and the walkers read.
     *
     * @return array<string, mixed>
     */
    public function toStage(): array
    {
        return ['reviewers' => $this->reviewers]
            + ($this->judge !== null ? ['judge' => $this->judge] : [])
            + ['fixer' => $this->fixer, 'blocking' => $this->blocking, 'onExhausted' => $this->onExhausted]
            + ($this->max !== null ? ['max' => $this->max] : [])
            + ($this->stall !== null ? ['stall' => $this->stall] : [])
            + ($this->budgetTokens !== null ? ['budget' => ['tokens' => $this->budgetTokens]] : []);
    }

    /**
     * Every task of the loop with its slot label, reviewers first, for the
     * walkers that check or merge tasks.
     *
     * @param array<array-key, mixed> $stage
     * @return list<array{0: string, 1: WorkflowTask}>
     */
    public static function stageTasks(array $stage): array
    {
        $tasks = [];
        foreach (is_array($stage['reviewers'] ?? null) ? array_values($stage['reviewers']) : [] as $i => $reviewer) {
            if ($reviewer instanceof WorkflowTask) {
                $tasks[] = ['reviewer ' . ($reviewer->name ?? '#' . ($i + 1)), $reviewer];
            }
        }
        if (($stage['judge'] ?? null) instanceof WorkflowTask) {
            $tasks[] = ['judge', $stage['judge']];
        }
        if (($stage['fixer'] ?? null) instanceof WorkflowTask) {
            $tasks[] = ['fixer', $stage['fixer']];
        }

        return $tasks;
    }

    public function withMax(?int $max): self
    {
        return $this->mutate(['max' => $max]);
    }

    public function withStall(?int $stall): self
    {
        return $this->mutate(['stall' => $stall]);
    }

    /** @param list<string> $blocking */
    public function withBlocking(array $blocking): self
    {
        return $this->mutate(['blocking' => $blocking]);
    }

    public function withOnExhausted(string $onExhausted): self
    {
        return $this->mutate(['onExhausted' => $onExhausted]);
    }

    public function withBudgetTokens(?int $budgetTokens): self
    {
        return $this->mutate(['budgetTokens' => $budgetTokens]);
    }

    public function withJudge(?WorkflowTask $judge): self
    {
        return $this->mutate(['judge' => $judge]);
    }
}
