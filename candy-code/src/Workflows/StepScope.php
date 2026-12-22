<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Where in a running workflow the engine is, so every agent it builds can be
 * labelled ({@see StepLabel}) without each executor being handed the stage,
 * item and round of everything around it.
 *
 * PER FIBER. A `map` stage runs each item's chain in a fiber of its own and
 * moves between them at every wait, so one shared "current item" would label
 * an agent with whichever item was resumed last. Each fiber has its own entry
 * here; an item's fiber enters its item first thing ({@see item()}).
 */
final class StepScope
{
    /** @var \WeakMap<object, array{label: StepLabel, fixed: bool}> */
    private \WeakMap $scopes;

    /** @var list<array{stage: string, round: int}> the `uses:` stages around the workflow that runs now */
    private array $within = [];

    /** The key of code running outside any fiber. */
    private readonly object $main;

    public function __construct()
    {
        $this->scopes = new \WeakMap();
        $this->main = new \stdClass();
    }

    /**
     * The stage that runs now includes a workflow, whose stages come next.
     * One fiber runs at a time through included workflows, and all fibers of
     * a stage inside one are inside the same ones, so this is not per fiber.
     *
     * @return list<array{stage: string, round: int}> what to hand {@see leaveInclude()}
     */
    public function enterInclude(): array
    {
        $around = $this->within;
        $here = $this->current()['label'];
        $this->within[] = ['stage' => $here->stage, 'round' => $here->round];

        return $around;
    }

    /** @param list<array{stage: string, round: int}> $around */
    public function leaveInclude(array $around): void
    {
        $this->within = $around;
    }

    /** @return list<array{stage: string, round: int}> the `uses:` stages around the workflow that runs now, the outermost first */
    public function within(): array
    {
        return $this->within;
    }

    /** A top-level stage's round starts: nothing of the previous stage carries over. */
    public function stage(string $name, int $round): void
    {
        $this->enter(new StepLabel(stage: $name, round: max(1, $round), within: $this->within));
    }

    /** The current fiber runs item $index of $stage's fan-out from here to its end. */
    public function item(string $stage, mixed $item, ?string $key, int $index, int $round): void
    {
        $this->enter(new StepLabel(stage: $stage, item: StepLabel::itemName($item, $key), index: $index, round: max(1, $round), within: $this->within));
    }

    /**
     * Fix the label of whatever this fiber builds until {@see leave()}: the
     * judge and the fixer of a review-fix loop run through the plain stage
     * executor, which knows them only by a made-up stage name.
     *
     * @return array{label: StepLabel, fixed: bool} what to hand {@see leave()}
     */
    public function fix(StepLabel $label): array
    {
        $previous = $this->current();
        $this->enter($label, true);

        return $previous;
    }

    /** @param array{label: StepLabel, fixed: bool} $previous */
    public function leave(array $previous): void
    {
        $this->enter($previous['label'], $previous['fixed']);
    }

    /**
     * The label of an agent the executor of $name builds now: $name is a map
     * step or the top-level stage itself, $step a stage nested inside it.
     *
     * @param ?int $round the round of a loop inside the step; null when the step has none
     */
    public function label(string $name, string $role = '', ?int $round = null, ?string $step = null, ?string $task = null): StepLabel
    {
        ['label' => $here, 'fixed' => $fixed] = $this->current();
        if ($fixed) {
            return $here;
        }

        return new StepLabel(
            stage: $here->stage === '' ? $name : $here->stage,
            item: $here->item,
            index: $here->index,
            step: $step ?? ($here->stage === '' || $name === $here->stage && $here->index === null ? null : $name),
            role: $role,
            round: max(1, $round ?? $here->round),
            stageRound: $round === null ? 1 : $here->round,
            task: $task === '' ? null : $task,
            within: $this->within,
        );
    }

    /** {@see label()} for agent $index of a parallel stage's fan-out. */
    public function itemLabel(string $name, mixed $item, ?string $key, int $index): StepLabel
    {
        $here = $this->label($name);

        return new StepLabel($here->stage, StepLabel::itemName($item, $key), $index, $here->step, '', $here->round, $here->stageRound, $key === '' ? null : $key, $here->within);
    }

    /** @return array{label: StepLabel, fixed: bool} */
    private function current(): array
    {
        return $this->scopes[\Fiber::getCurrent() ?? $this->main] ?? ['label' => new StepLabel(), 'fixed' => false];
    }

    private function enter(StepLabel $label, bool $fixed = false): void
    {
        $this->scopes[\Fiber::getCurrent() ?? $this->main] = ['label' => $label, 'fixed' => $fixed];
    }
}
