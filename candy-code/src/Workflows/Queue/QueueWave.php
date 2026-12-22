<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\Queue;

use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Workflows\MapItemLedger;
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
 * `done`, the item `running`) is read by the board: with every step recorded
 * the item settled, and with one missing the row is reported done with that
 * said ({@see withheld()}), since the work is not to be done twice.
 *
 * A map inside a `uses:` stage has no record of its own. Its wave is on the
 * including run's record, under a claim id that is not drawn but derived
 * ({@see includedClaim()}), with the stages that lead to it (`path`),
 * and the wave keeps the map's items (`progress`), so the resumed stage takes up
 * the same rows and all of the above holds there too. Without the wave (an older
 * version's record of a kill in another round, or its `from:` was edited since) the stage puts the dead
 * run's rows back and takes the ones that are ready; an item that had finished
 * without its row being written is then done again. A record from a version that
 * kept no items there has the rows alone: one the board reads `done` is reported
 * as that ({@see withheld()}), and any other runs again whole.
 */
final class QueueWave
{
    /**
     * @param string $path the board
     * @param string $run the claim id its rows carry
     * @param bool $claim whether the stage claims and settles rows at all
     * @param list<array<string, mixed>> $items the rows, in the order they were taken
     * @param array<int, ?PlanQueueRow> $foreign by index, the live row of an item that is not this run's to start; null when it is gone
     * @param list<int> $reopened indexes whose row stood at pending: whatever is recorded of an earlier
     *        pass, a finished row found there was reset by somebody who wants it done again
     */
    private function __construct(
        public readonly string $path,
        public readonly string $run,
        public readonly bool $claim,
        public readonly array $items,
        public readonly array $foreign = [],
        public readonly array $reopened = [],
    ) {}

    /**
     * Take the ready rows and claim them, writing the intent down first.
     *
     * @param array<string, mixed> $from the stage's `from:`
     * @param array<string, mixed> $tag fields the caller keeps on the record beside the rows
     * @param \Closure(array<string, mixed>): void $record puts the wave on the run record and persists it
     * @param ?\Closure(string): void $checkpoint told each kill point as it is passed
     * @param ?string $claimId the claim id of a stage that keeps no record, null to draw one
     */
    public static function take(string $path, array $from, array $tag, \Closure $record, ?\Closure $checkpoint = null, ?string $claimId = null): self
    {
        $claim = self::claims($from);
        $satisfies = $from['satisfies'] ?? [PlanQueue::DONE];
        $lockRoot = $from['lockRoot'] ?? null;
        $run = $claimId ?? 'wf-' . bin2hex(random_bytes(6));
        if ($claim && $claimId !== null) {
            PlanQueue::resumeReset($path, $claimId);
        }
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

        return new self($path, $run, $claim, $items, reopened: array_keys($items));
    }

    /**
     * The claim id of a queue stage inside an included workflow: the same each
     * time one run reaches it, and no other run's. A run ID is only unique
     * under one record directory of one host, and boards are shared wider.
     *
     * @param list<string> $chain the workflows including it, outermost first
     */
    public static function includedClaim(string $recordDirectory, string $runId, array $chain, string $stage): string
    {
        return 'wf-' . substr(hash('sha256', (string) json_encode([gethostname(), $recordDirectory, $runId, $chain, $stage], \JSON_INVALID_UTF8_SUBSTITUTE)), 0, 12);
    }

    /**
     * The waves among $waves that queue maps took inside a `uses:` stage of the
     * recorded run, by claim id. Each says which stage in `included`.
     *
     * @param array<array-key, mixed> $waves
     * @return array<array-key, array<string, mixed>>
     */
    public static function included(array $waves): array
    {
        return array_filter($waves, static fn (mixed $wave): bool => \is_array($wave) && \is_string($wave['included'] ?? null));
    }

    /**
     * Take up the rows a record names, or null when it is not a wave.
     *
     * Rows a stop released are claimed again under the recorded id, by the same
     * ready rule as the first time: since then another runner may have taken a
     * row whose lock they share. A row that is not this run's afterwards is not
     * its to start.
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
        $before = self::rowsById($path);
        PlanQueue::claim($path, $ids, $run, $from['satisfies'] ?? [PlanQueue::DONE], $from['lockRoot'] ?? null);
        $live = self::rowsById($path);
        $foreign = [];
        $reopened = [];
        foreach ($ids as $i => $id) {
            if (($before[$id]->status ?? null) === PlanQueue::PENDING) {
                $reopened[] = $i;
            }
            $row = $live[$id] ?? null;
            if ($row === null || !$row->isHeldBy($run)) {
                $foreign[$i] = $row;
            }
        }
        if ($claiming) {
            // Nothing of this wave has started, so a row it did not get was
            // never part of it.
            $items = array_values(array_diff_key($items, $foreign));
            $foreign = [];
            $reopened = array_keys($items);
            unset($recorded['claiming']);
            $record(['items' => $items, 'names' => array_fill(0, \count($items), null)] + $recorded);
        }

        return new self($path, $run, true, $items, $foreign, $reopened);
    }

    /**
     * The published row of an item this run may not start, by what the board
     * says of its row now.
     *
     * @param mixed $recorded the item's ledger row, whose steps are kept
     * @return array<string, mixed>
     */
    public static function withheld(?PlanQueueRow $live, ?string $key, int $index, mixed $recorded): array
    {
        $known = \is_array($recorded) ? MapItemLedger::publishedRow($recorded) : [];
        $row = ['key' => $key, 'index' => $index, 'status' => 'cancelled', 'steps' => $known['steps'] ?? new \stdClass()];

        return match ($live?->status) {
            null => $row + ['error' => 'not started: the plan row is gone from the board'],
            PlanQueue::DONE => array_replace($row, ['status' => 'completed', 'note' => 'not run again: the plan board reads done']),
            PlanQueue::PENDING => $row + ['error' => 'not started: the plan row is not ready any more (a prerequisite is open, or another row holds one of its locks)'],
            PlanQueue::RUNNING => $row + ['error' => 'not started: the plan row is claimed by another runner (' . PlanQueueRow::joinStatus($live->status, $live->note) . ')'],
            // Blocked: by this item's own failure when one is recorded, else by somebody.
            default => ($known['status'] ?? null) === 'failed'
                ? $known
                : $row + ['error' => 'not started: the plan board reads ' . PlanQueueRow::joinStatus($live->status, $live->note)],
        };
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

    /** @return array<string, PlanQueueRow> */
    private static function rowsById(string $path): array
    {
        return array_column(PlanQueue::load($path), null, 'id');
    }

    /** @param array<string, mixed> $from */
    private static function claims(array $from): bool
    {
        return ($from['claim'] ?? true) === true;
    }
}
