<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\Queue;

use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Workflows\Workflow;

/**
 * The rows one map stage took from a plan board, and their record on the run.
 *
 * Two files describe a queue map while it runs: the board says who holds a
 * row, the run record says which rows this run took and under which claim id
 * (`queueRun`). A kill can land between any two writes, so each write goes
 * out in the order that leaves the pair resumable.
 *
 * WHAT SURVIVES A KILL, by where it lands:
 *
 * - Before the wave is on the record: nothing was claimed, and a resume reads
 *   the board afresh.
 * - After the record names the rows it is about to claim (`claiming`), before
 *   or after the claim itself: the resume claims the same rows under the same
 *   id, so rows the dead run already holds are its own again, and it drops the
 *   ones another runner took first.
 * - While items run: the rows stay `running run <id>`, and the resume continues
 *   each one from its recorded steps ({@see \SugarCraft\Code\Workflows\MapItemLedger}).
 * - After an item is on the record as settled, before its row is: the resume
 *   carries the item and writes the row.
 * - After both: the resume carries the item and leaves the row alone.
 * - After the board refused an item's write (a full disk, a lock that never
 *   came free), which fails the stage: the resume writes the row it owes
 *   before it reads the board again, so the item is not taken a second time.
 *   The same goes for a finished item of a plan that was edited since.
 *
 * - Between two rounds of a looped stage: the resume carries the finished
 *   round's items, which starts nothing, and goes on to the next round.
 *
 * A record from a version that could lose an item's settle (the row reads
 * `done`, the item `running` with every step complete) is read as the item
 * having settled: {@see $settled} names those rows.
 *
 * What does NOT survive: the claims of a map inside a `uses:` stage, whose run
 * has no record of its own. Its rows stay claimed until someone resets them.
 */
final class QueueWave
{
    /**
     * @param string $path the board
     * @param string $run the claim id its rows carry
     * @param bool $claim whether the stage claims and settles rows at all
     * @param list<array<string, mixed>> $items the rows, in the order they were taken
     * @param list<int> $foreign indexes whose row is not this run's to start
     * @param list<int> $settled the {@see $foreign} indexes whose row is done or blocked
     */
    private function __construct(
        public readonly string $path,
        public readonly string $run,
        public readonly bool $claim,
        public readonly array $items,
        public readonly array $foreign = [],
        public readonly array $settled = [],
    ) {}

    /**
     * Take the ready rows and claim them, writing the intent down first.
     *
     * @param array<string, mixed> $from the stage's `from:`
     * @param array<string, mixed> $tag fields the caller keeps on the record beside the rows
     * @param \Closure(array<string, mixed>): void $record puts the wave on the run record and persists it
     * @param ?\Closure(string): void $checkpoint told each kill point as it is passed
     */
    public static function take(string $path, array $from, array $tag, \Closure $record, ?\Closure $checkpoint = null): self
    {
        $claim = self::claims($from);
        $satisfies = $from['satisfies'] ?? [PlanQueue::DONE];
        $lockRoot = $from['lockRoot'] ?? null;
        $run = 'wf-' . bin2hex(random_bytes(6));
        $items = array_map(
            static fn (PlanQueueRow $row): array => $row->toArray(),
            PlanQueue::ready($path, (int) ($from['take'] ?? Workflow::FAN_OUT_CEILING), (string) ($from['orderBy'] ?? 'file'), $satisfies, $lockRoot),
        );
        $wave = static fn (array $items): array => [
            'items' => $items,
            'names' => array_fill(0, \count($items), null),
            'chunk' => $from['chunk'] ?? null,
            'queueRun' => $run,
            'queue' => (string) $from['queue'],
        ] + $tag;

        if ($claim && $items !== []) {
            $record($wave($items) + ['claiming' => true]);
            $checkpoint?->__invoke('queue-intended');
            $claimed = array_flip(PlanQueue::claim($path, array_column($items, 'id'), $run, $satisfies, $lockRoot)['claimed']);
            $checkpoint?->__invoke('queue-claimed');
            $items = array_values(array_filter($items, static fn (array $row): bool => isset($claimed[$row['id']])));
        }
        $record($wave($items));

        return new self($path, $run, $claim, $items);
    }

    /**
     * Take up the rows a record names, or null when it is not a wave.
     *
     * Rows a stop released are claimed again under the recorded id. A row that
     * is neither this run's nor pending belongs to someone else now.
     *
     * @param array<string, mixed> $from
     * @param \Closure(array<string, mixed>): void $record
     */
    public static function replay(string $path, array $from, mixed $recorded, \Closure $record): ?self
    {
        if (!\is_array($recorded) || !\is_array($recorded['items'] ?? null) || !array_is_list($recorded['items'])
            || !\is_string($recorded['queueRun'] ?? null)
            || array_filter($recorded['items'], static fn (mixed $row): bool => !\is_array($row) || !\is_string($row['id'] ?? null)) !== []) {
            return null;
        }
        $items = $recorded['items'];
        $run = $recorded['queueRun'];
        if (!self::claims($from)) {
            return new self($path, $run, false, $items);
        }

        $claiming = ($recorded['claiming'] ?? false) === true;
        $ids = array_column($items, 'id');
        // The first claim may never have happened, so it is still held to the
        // ready rule; a wave that was claimed once passed it then.
        $claiming
            ? PlanQueue::claim($path, $ids, $run, $from['satisfies'] ?? [PlanQueue::DONE], $from['lockRoot'] ?? null)
            : PlanQueue::claim($path, $ids, $run);

        $live = [];
        foreach (PlanQueue::load($path) as $row) {
            $live[$row->id] = $row;
        }
        $foreign = [];
        $settled = [];
        foreach ($ids as $i => $id) {
            $row = $live[$id] ?? null;
            if ($row !== null && $row->isHeldBy($run)) {
                continue;
            }
            $foreign[] = $i;
            if ($row !== null && ($row->status === PlanQueue::DONE || $row->status === PlanQueue::BLOCKED)) {
                $settled[] = $i;
            }
        }
        if ($claiming) {
            // Nothing of this wave has started, so a row it did not get was
            // never part of it.
            $items = array_values(array_diff_key($items, array_flip($foreign)));
            $foreign = $settled = [];
            unset($recorded['claiming']);
            $record(['items' => $items, 'names' => array_fill(0, \count($items), null)] + $recorded);
        }

        return new self($path, $run, true, $items, $foreign, $settled);
    }

    /**
     * $waves without the one $stage took in another round: a looped stage
     * takes the rows that are ready as each round starts, and replays a list
     * only when a resume lands inside the round that took it. The dropped
     * wave's rows are all settled or handed back when a round ends; any still
     * held are a dead run's, or finished ones whose write the board refused,
     * and {@see handBack()} answers for both.
     *
     * @param array<array-key, mixed> $waves by stage name
     * @param array<array-key, mixed> $stage
     * @param \Closure(string, list<mixed>, int): ?array{string, string, bool} $outcome
     * @return array<array-key, mixed>
     */
    public static function forRound(array $waves, array $stage, int $round, ?string $root, \Closure $outcome): array
    {
        $name = (string) ($stage['name'] ?? 'unknown');
        // Only a record from before rounds took their own rows names no round.
        if (isset($waves[$name]) && ($waves[$name]['round'] ?? 1) !== $round) {
            self::handBack([$name => $waves[$name]], [], [$stage], $root, $outcome);
            unset($waves[$name]);
        }

        return $waves;
    }

    /**
     * The round a looped queue map was in when its run stopped, and the
     * author's context values the loop's own tokens were hiding; null when
     * $state is not that stage's record.
     *
     * @return ?array{round: int, shadowed: array<array-key, mixed>}
     */
    public static function openRound(mixed $state, string $stage, int $stageIndex, string $hash): ?array
    {
        if (!\is_array($state) || ($state['stage'] ?? null) !== $stage || ($state['stageIndex'] ?? null) !== $stageIndex
            || ($state['hash'] ?? null) !== $hash || !\is_int($state['round'] ?? null) || $state['round'] < 1
            || !\is_array($state['shadowed'] ?? null)) {
            return null;
        }

        return ['round' => $state['round'], 'shadowed' => $state['shadowed']];
    }

    /**
     * Let go of the rows a wave still holds and nothing will take up again,
     * because its stage failed or the plan or its context changed. A row whose
     * item finished is settled as it would have been: its work is done, and a
     * row put back to pending would have it done twice. The rest go back to
     * pending. The caller has established that no other process runs the wave.
     *
     * @param array<array-key, mixed> $waves the record's waves, by stage name
     * @param array<array-key, mixed> $kept the ones the resume replays or carries
     * @param array<array-key, mixed> $stages the plan the waves were taken under, for records that do not name their board
     * @param \Closure(string, list<mixed>, int): ?array{string, string, bool} $outcome the state, note and
     *        cascade of a stage's item, or null when it did not finish
     * @throws \Throwable when the board cannot be written: a finished row must not be lost sight of
     */
    public static function handBack(array $waves, array $kept, array $stages, ?string $root, \Closure $outcome): void
    {
        if ($root === null || $root === '') {
            return;
        }
        foreach (array_diff_key($waves, $kept) as $name => $wave) {
            if (!\is_array($wave) || !\is_string($wave['queueRun'] ?? null)) {
                continue;
            }
            $queue = $wave['queue'] ?? null;
            foreach ($queue === null ? $stages : [] as $stage) {
                if (\is_array($stage) && (string) ($stage['name'] ?? '') === (string) $name) {
                    $queue = $stage['from']['queue'] ?? null;
                }
            }
            $path = \is_string($queue) ? PathJail::resolve($root, $queue) : null;
            if ($path === null || !is_file($path)) {
                continue;
            }
            $items = \is_array($wave['items'] ?? null) ? array_values($wave['items']) : [];
            foreach ($items as $i => $item) {
                $settled = \is_array($item) && \is_string($item['id'] ?? null) ? $outcome((string) $name, $items, $i) : null;
                if ($settled !== null) {
                    PlanQueue::settle($path, $item['id'], $settled[0], $settled[1], $settled[2], $wave['queueRun']);
                }
            }
            PlanQueue::resumeReset($path, $wave['queueRun']);
        }
    }

    /** @param array<string, mixed> $from */
    private static function claims(array $from): bool
    {
        return ($from['claim'] ?? true) === true;
    }
}
