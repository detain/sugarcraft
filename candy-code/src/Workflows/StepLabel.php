<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Which piece of a workflow one agent (or command) is: the stage it belongs
 * to, the fan-out item it works on, the nested step it runs, the part it
 * plays in that step and the round it runs in.
 *
 * WHY. An agent's id and name do not say this. Fifteen items of one `map`
 * stage each start an agent called `impl`, and a reader of the run's journal
 * saw fifteen identical rows. The engine knows the answer when it builds the
 * agent, so it says it there ({@see StepScope}), the agent carries it
 * ({@see \SugarCraft\Code\Agents\SubAgent::$step}) into whichever process runs
 * it, and every line the {@see WorkflowProgressJournal} writes about the agent
 * repeats it.
 *
 * The fields, which are also the journal's keys ({@see toArray()} leaves out
 * the ones that say nothing):
 *
 *  - `within`     the `uses:` stages around it, the outermost first, each with
 *                 its `stage` name and the `round` of its loop. Absent outside
 *                 an included workflow. One workflow can be included twice, so
 *                 without this two steps of a run would read the same.
 *  - `stage`      the declared name of the top-level stage. For a stage of an
 *                 included workflow (`uses:`), that workflow's own stage name,
 *                 as the journal's stage lines have it.
 *  - `item`       the fan-out item's name: its `key:`, its glob path, its queue
 *                 id, or a short form of the item itself. Absent outside a
 *                 fan-out, and for an item nothing names.
 *  - `index`      the item's 0-based position in the fan-out. Absent outside one.
 *  - `step`       the nested step: a map step's name or a pipeline stage's.
 *                 Absent when the stage is the step.
 *  - `role`       the part played inside the step: `task` and `verifier` of a
 *                 verification, `vote 2` or `vote 2 (security)` of a panel,
 *                 `reviewer 1`, `judge` and `fix` of a review-fix loop,
 *                 `task 2` of a `tasks:` list, `command`. Absent for the plain
 *                 single agent of a step. These are identifiers, not prose:
 *                 a view that shows them translated maps them itself.
 *  - `round`      the 1-based round of the innermost loop: a review-fix or
 *                 re-voted panel's, else the stage's own `loop:` round.
 *                 Absent when it is 1.
 *  - `stageRound` the stage's `loop:` round when `round` counts an inner loop
 *                 and the stage itself is past its first round. Absent otherwise.
 *
 * {@see $task} is the name the plan gave the task, null when it gave none. The
 * journal carries it as the line's `name` ({@see name()}), not as a field of
 * its own.
 */
final readonly class StepLabel
{
    /** An item's name is clipped to this many characters. */
    public const ITEM_MAX = 80;

    /** @param list<array{stage: string, round: int}> $within */
    public function __construct(
        public string $stage = '',
        public ?string $item = null,
        public ?int $index = null,
        public ?string $step = null,
        public string $role = '',
        public int $round = 1,
        public int $stageRound = 1,
        public ?string $task = null,
        public array $within = [],
    ) {
    }

    /** The stage of the run's own list the step counts to: its own, or the outermost one that includes it. */
    public function topStage(): string
    {
        return $this->within[0]['stage'] ?? $this->stage;
    }

    /** The step's own name: the nested step's, or the stage's when the stage is the step. */
    public function stepName(): string
    {
        return $this->step ?? $this->stage;
    }

    /**
     * What to call the agent: its task's name, else its step's. An unnamed
     * task used to show as its agent type, so every stage of a plan read
     * `coder`.
     */
    public function name(): string
    {
        return $this->task ?? $this->stepName();
    }

    /** @return array<string, string|int|list<array{stage: string, round: int}>> the journal's keys, without the ones that say nothing */
    public function toArray(): array
    {
        return array_filter([
            'within' => $this->within === [] ? null : $this->within,
            'stage' => $this->stage === '' ? null : $this->stage,
            'item' => $this->item,
            'index' => $this->index,
            'step' => $this->step,
            'role' => $this->role === '' ? null : $this->role,
            'round' => $this->round > 1 ? $this->round : null,
            'stageRound' => $this->stageRound > 1 ? $this->stageRound : null,
        ], static fn (string|int|array|null $value): bool => $value !== null);
    }

    /**
     * The label a journal line carries; an empty one from a line written
     * before lines were labelled, and any field of the wrong type is absent.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) && $data[$key] !== '' ? $data[$key] : null;
        $round = static fn (string $key): int => is_int($data[$key] ?? null) ? max(1, $data[$key]) : 1;

        $within = [];
        foreach (is_array($data['within'] ?? null) ? $data['within'] : [] as $stage) {
            if (is_array($stage) && is_string($stage['stage'] ?? null)) {
                $within[] = ['stage' => $stage['stage'], 'round' => is_int($stage['round'] ?? null) ? max(1, $stage['round']) : 1];
            }
        }

        return new self(
            stage: $text('stage') ?? '',
            item: $text('item'),
            index: is_int($data['index'] ?? null) ? $data['index'] : null,
            step: $text('step'),
            role: $text('role') ?? '',
            round: $round('round'),
            stageRound: $round('stageRound'),
            within: $within,
        );
    }

    public function isEmpty(): bool
    {
        return $this->toArray() === [];
    }

    /**
     * What to call a fan-out item: $key when the plan named one, else the item
     * itself when it is a plain value, else the first field that reads like a
     * name. Null when nothing does, and the item's index is all there is.
     */
    public static function itemName(mixed $item, ?string $key = null): ?string
    {
        $name = $key;
        if ($name === null && is_array($item)) {
            foreach (['id', 'key', 'name', 'path', 'file', 'title'] as $field) {
                if (is_string($item[$field] ?? null) || is_int($item[$field] ?? null)) {
                    $name = (string) $item[$field];
                    break;
                }
            }
        }
        if ($name === null && (is_string($item) || is_int($item) || is_float($item))) {
            $name = (string) $item;
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', $name ?? ''));

        return $name === '' ? null : mb_strimwidth($name, 0, self::ITEM_MAX, '…', 'UTF-8');
    }
}
