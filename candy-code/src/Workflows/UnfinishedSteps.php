<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The agents of a run whose work is done over, for the agent that does the
 * same piece of the plan again: it takes over the messages they were sent
 * ({@see WorkflowAgentObserver}). They come from the journal of the legs
 * before, and from this leg when it repeats a step itself, as a review-fix
 * loop does with a reviewer that failed.
 *
 * WHATEVER THEIR END. A resume repeats an unfinished stage whole, and the
 * agents of it that had completed begin again with an empty conversation like
 * the one that was killed. In the leg at hand only an agent that did not
 * complete is done over.
 *
 * THE SAME PIECE is the same stage, item, step, part and round under the same
 * task name, inside the same `uses:` stages. A fan-out item is known by its
 * name, not by its position: a resumed map finds its items wherever they are
 * now, and a queue map leaves out a row somebody else took, which moves every
 * row behind it. The position decides where the name cannot: for an item
 * without one, one whose name was clipped, and a name that one leg gave to
 * items at two positions. A message for one item must not reach another's
 * agent.
 *
 * ONE TAKER. What an agent takes ({@see take()}) nobody else is given while
 * it works, nor once it completed. When it ends otherwise, all of it is there
 * again, with what the agent itself was sent, for the one that repeats it.
 * This is decided in the process that dispatches the agents; a forked agent
 * and each retry of it only look up what was taken for it ({@see takenBy()}).
 *
 * What is left when a stage is over goes to nobody ({@see leftOf()}).
 *
 * @phpstan-type Earlier array{label: StepLabel, name: string, completed: bool}
 */
final class UnfinishedSteps
{
    /** @var array<string, array<string, Earlier>> by place, then by step id, the oldest first */
    private array $steps = [];

    /** @var array<string, array<string, array<string, Earlier>>> by agent id: the part of {@see $steps} it took */
    private array $taken = [];

    /** @var array<string, array<int|string, true>> by place: the positions this leg has it at */
    private array $positions = [];

    /** @var array<string, true> the places some leg had at two positions */
    private array $shared = [];

    /** @var array<string, int> by stage: the first round of it that this leg ran an agent in */
    private array $firstRounds = [];

    /** What the journal at $path tells. Asked before the next leg writes its first line. */
    public static function of(string $path): self
    {
        $unfinished = new self();
        $leg = null;
        foreach (is_file($path) ? WorkflowStepFeed::at($path)->drain()->steps() : [] as $step) {
            // A line from before steps were labelled does not say what it did.
            if ($step->kind !== WorkflowStep::KIND_AGENT || $step->transcript === null || $step->label->stage === '') {
                continue;
            }
            if ($step->leg !== $leg) {
                $unfinished->positions = [];
                $leg = $step->leg;
            }
            $unfinished->add($step->label, $step->name, $step->id, $step->isCompleted());
        }
        $unfinished->positions = $unfinished->firstRounds = [];

        return $unfinished;
    }

    /** An agent of this leg does this piece of the plan. */
    public function begun(StepLabel $label, string $name): void
    {
        $place = self::place($label, $name);
        $this->positions[$place][$label->index ?? ''] = true;
        if (\count($this->positions[$place]) > 1) {
            $this->shared[$place] = true;
        }
        $stage = self::stageKey($label);
        $this->firstRounds[$stage] = min($this->firstRounds[$stage] ?? PHP_INT_MAX, self::round($label));
    }

    /** Agent $id did this piece of the plan, and somebody may have to do it over. */
    public function add(StepLabel $label, string $name, string $id, bool $completed = false): void
    {
        $this->begun($label, $name);
        $this->steps[self::place($label, $name)][$id] = ['label' => $label, 'name' => $name, 'completed' => $completed];
    }

    /** @return list<string> the step ids whose messages an agent that does this piece now takes over, the oldest first */
    public function before(StepLabel $label, string $name): array
    {
        return array_map(strval(...), array_keys($this->earlier($label, $name)));
    }

    /**
     * Agent $agentId does this piece now and takes over what is there for it.
     * Agents that are dispatched together have all {@see begun()} first, so
     * that two items of one name are told apart.
     */
    public function take(StepLabel $label, string $name, string $agentId): void
    {
        $place = self::place($label, $name);
        $mine = $this->earlier($label, $name);
        if ($mine !== []) {
            $this->taken[$agentId][$place] = $mine;
            $this->steps[$place] = array_diff_key($this->steps[$place], $mine);
        }
    }

    /** @return list<string> the step ids whose messages agent $agentId took over, the oldest first */
    public function takenBy(string $agentId): array
    {
        return array_map(strval(...), array_merge(...array_map(array_keys(...), array_values($this->taken[$agentId] ?? []))));
    }

    /** Agent $agentId has ended, and unless it $completed what it took is there again. */
    public function ended(string $agentId, bool $completed): void
    {
        foreach ($completed ? [] : $this->taken[$agentId] ?? [] as $place => $steps) {
            $this->steps[$place] = $steps + ($this->steps[$place] ?? []);
        }
        unset($this->taken[$agentId]);
    }

    /**
     * Stage $stage, inside the `uses:` stages $within, is over: what nobody
     * took of it, and of the stages it included, which is then forgotten.
     *
     * `discarded` says whether the work of the agent counts for nothing now,
     * so that a message it had read is lost with it. That of an agent that
     * completed stands when the stage went on after it: a map item, or a
     * round of a loop that was restored.
     *
     * @param list<array{stage: string, round: int}> $within
     * @return array<string, array{label: StepLabel, name: string, discarded: bool}> by step id
     */
    public function leftOf(array $within, string $stage): array
    {
        $left = [];
        $depth = \count($within);
        foreach ($this->steps as $place => $steps) {
            foreach ($steps as $id => ['label' => $label, 'name' => $name, 'completed' => $completed]) {
                if (\array_slice($label->within, 0, $depth) !== $within || ($label->within[$depth]['stage'] ?? $label->stage) !== $stage) {
                    continue;
                }
                $left[$id] = ['label' => $label, 'name' => $name, 'discarded' => !$completed
                    // An included workflow is repeated whole.
                    || $label->within !== []
                    || $label->index === null && self::round($label) > ($this->firstRounds[self::stageKey($label)] ?? PHP_INT_MAX)];
                unset($this->steps[$place][$id]);
            }
        }

        return $left;
    }

    /** @return array<string, Earlier> */
    private function earlier(StepLabel $label, string $name): array
    {
        $place = self::place($label, $name);
        $steps = $this->steps[$place] ?? [];
        if ($label->item === null || str_ends_with($label->item, '…') || isset($this->shared[$place])) {
            $steps = array_filter($steps, static fn (array $step): bool => $step['label']->index === $label->index);
        }

        return $steps;
    }

    private static function place(StepLabel $label, string $name): string
    {
        return (string) json_encode([$name, array_diff_key($label->toArray(), ['index' => true])], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function stageKey(StepLabel $label): string
    {
        return (string) json_encode([$label->within, $label->stage], JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** The round of the stage's outermost loop as far as the label tells. */
    private static function round(StepLabel $label): int
    {
        return max($label->round, $label->stageRound);
    }
}
