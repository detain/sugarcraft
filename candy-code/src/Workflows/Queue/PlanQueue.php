<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows\Queue;

use RuntimeException;
use SugarCraft\Code\Support\TimedFileLock;

use function array_fill_keys;
use function array_key_exists;
use function array_slice;
use function count;
use function in_array;
use function is_string;
use function rename;
use function sprintf;
use function str_replace;
use function uniqid;

/**
 * The queue itself: ready computation and the write rules.
 *
 * Reads go through {@see PlanQueueFormat} without locking; they observe a
 * file mid-rewrite at worst, which for a status board is the same as reading
 * a moment earlier. WRITES are compare-and-swap: take the sidecar lock,
 * re-read the LIVE file, rewrite only the status cells of rows whose recorded
 * pre-state still matches, rename over the file. A row changed underneath
 * between the caller's read and the write is refused and named, never
 * dragged along — which is why claim reports refused ids rather than
 * silently shrinking the list.
 *
 * States: 'pending', 'running', 'done', 'blocked', 'skipped' (the notes ride
 * beside them in the same cell). ready() is the scheduling law: a pending
 * row is ready when every prereq sits in $satisfies (default: done) AND its
 * locks overlap no running row AND nothing picked earlier in the same batch
 * already took an overlapping lock.
 */
final class PlanQueue
{
    public const PENDING = 'pending';
    public const RUNNING = 'running';
    public const DONE = 'done';
    public const BLOCKED = 'blocked';
    public const SKIPPED = 'skipped';

    /**
     * @return list<PlanQueueRow>
     */
    public static function load(string $file): array
    {
        return PlanQueueFormat::parse($file);
    }

    /**
     * The graph report: counters plus named blockers. A cycle is refused
     * rather than reported — a cyclic board has no honest ready set.
     *
     * @return array{counts: string, blockers: list<string>, rows: list<PlanQueueRow>}
     */
    public static function lint(string $file): array
    {
        $rows = self::load($file);
        self::refuseCycle($rows);

        return self::analyse($rows);
    }

    /**
     * The next rows to dispatch.
     *
     * @param list<string> $satisfies statuses that count as satisfying a prereq
     *
     * @return list<PlanQueueRow>
     */
    public static function ready(string $file, int $n = 1, string $orderBy = 'file', array $satisfies = [self::DONE], ?string $lockRoot = null): array
    {
        $rows = self::load($file);
        self::refuseCycle($rows);

        return self::pick($rows, $n, $orderBy, $satisfies, $lockRoot);
    }

    /**
     * Claim rows pending→running. With $satisfies, a claim is also held to the
     * ready rule against the LIVE board inside the lock: every prereq in
     * $satisfies, no lock overlapping a running row or a row claimed earlier
     * in the same call — so a caller cannot race a row past its prereqs.
     *
     * @param list<string>      $ids
     * @param list<string>|null $satisfies null claims on status alone
     *
     * @return array{claimed: list<string>, refused: list<string>}
     */
    public static function claim(string $file, array $ids, string $runId, ?array $satisfies = null, ?string $lockRoot = null): array
    {
        $result = ['claimed' => [], 'refused' => []];
        self::swap($file, static function (string $raw, bool $jsonl) use ($ids, $runId, $satisfies, $lockRoot, &$result): ?array {
            $rows = $jsonl ? PlanQueueFormat::parseJsonl($raw) : PlanQueueFormat::parseTsv($raw);
            $index = self::indexById($rows);
            $updates = [];
            $taken = [];
            foreach ($ids as $id) {
                $id = is_string($id) ? $id : '';
                $row = $index[$id] ?? null;
                if ($id === '' || $row === null || $row->status !== self::PENDING) {
                    $result['refused'][] = $id;

                    continue;
                }
                if ($satisfies !== null && (
                    !self::prereqsSatisfied($row, $rows, $satisfies)
                    || self::conflictsWithRunning($row, $rows, $lockRoot)
                    || ($taken !== [] && LockSet::overlaps($row->locks, $taken, self::lockBase($row, $lockRoot)))
                )) {
                    $result['refused'][] = $id;

                    continue;
                }
                $taken = [...$taken, ...LockSet::rooted($row->locks, self::lockBase($row, $lockRoot))];
                $updates[$id] = PlanQueueRow::joinStatus(self::RUNNING, 'run ' . $runId);
                $result['claimed'][] = $id;
            }

            return $updates === [] ? null : $updates;
        });

        return $result;
    }

    /**
     * Move one running row to done|blocked; with $cascade, rows whose
     * prereq chain now dead-ends at it (transitively) are skipped.
     *
     * With $runId, only the run that holds the claim may settle it: a row reset
     * and claimed again since is another runner's work in progress. With
     * $orUnnamed also a running row that names no holder, which is one somebody
     * marked by hand. A null $runId settles whoever's claim it is.
     */
    public static function settle(string $file, string $id, string $state, ?string $note = null, bool $cascade = false, ?string $runId = null, bool $orUnnamed = false): bool
    {
        if ($state !== self::DONE && $state !== self::BLOCKED) {
            throw new \InvalidArgumentException(sprintf("A settled row lands on '%s'; settling writes 'done' or 'blocked'.", $state));
        }

        $settled = false;
        self::swap($file, static function (string $raw, bool $jsonl) use ($id, $state, $note, $cascade, $runId, $orUnnamed, &$settled): ?array {
            $rows = $jsonl ? PlanQueueFormat::parseJsonl($raw) : PlanQueueFormat::parseTsv($raw);
            $index = self::indexById($rows);
            $row = $index[$id] ?? null;
            if ($row === null || $row->status !== self::RUNNING || ($runId !== null && !$row->isHeldBy($runId) && !($orUnnamed && $row->holder() === null))) {
                return null;
            }
            $updates = [$id => PlanQueueRow::joinStatus($state, (string) ($note ?? ''))];
            $settled = true;
            if ($cascade && $state === self::BLOCKED) {
                foreach (self::dependents($row, $index) as $dependent) {
                    if ($dependent->status === self::PENDING) {
                        $updates[$dependent->id] = PlanQueueRow::joinStatus(self::SKIPPED, 'cascade: ' . $id);
                    }
                }
            }

            return $updates;
        });

        return $settled;
    }

    /**
     * Named rows still running under this run id go back to pending: a
     * stage that stopped before starting them gives their locks back.
     *
     * @param list<string> $ids
     */
    public static function release(string $file, array $ids, string $runId): int
    {
        $count = 0;
        $wanted = array_fill_keys($ids, true);
        self::swap($file, static function (string $raw, bool $jsonl) use ($wanted, $runId, &$count): ?array {
            $rows = $jsonl ? PlanQueueFormat::parseJsonl($raw) : PlanQueueFormat::parseTsv($raw);
            $updates = [];
            foreach ($rows as $row) {
                if (isset($wanted[$row->id]) && $row->isHeldBy($runId)) {
                    $updates[$row->id] = PlanQueueRow::joinStatus(self::PENDING, '');
                    ++$count;
                }
            }

            return $updates === [] ? null : $updates;
        });

        return $count;
    }

    /**
     * Rows still running under this run id go back to pending — the law a
     * resumed run needs, because a crash leaves claims behind.
     */
    public static function resumeReset(string $file, string $runId): int
    {
        $count = 0;
        self::swap($file, static function (string $raw, bool $jsonl) use ($runId, &$count): ?array {
            $rows = $jsonl ? PlanQueueFormat::parseJsonl($raw) : PlanQueueFormat::parseTsv($raw);
            $updates = [];
            foreach ($rows as $row) {
                if ($row->isHeldBy($runId)) {
                    $updates[$row->id] = PlanQueueRow::joinStatus(self::PENDING, '');
                    ++$count;
                }
            }

            return $updates === [] ? null : $updates;
        });

        return $count;
    }

    /**
     * The sidecar-locked read-modify-write: the decider sees the LIVE file
     * and returns status-cell updates (id => new cell) or null for no-op.
     *
     * @param callable(string,bool):(?array<string,string>) $decide
     */
    private static function swap(string $file, callable $decide): void
    {
        if (!is_readable($file)) {
            throw new RuntimeException(sprintf('There is no plan queue at %s to write.', $file));
        }

        $guard = TimedFileLock::guard($file . '.lock');
        try {
            $raw = PlanQueueFormat::read($file);
            $jsonl = PlanQueueFormat::isJsonl($file, $raw);
            $updates = $decide($raw, $jsonl);
            if ($updates === null || $updates === []) {
                return;
            }
            $next = PlanQueueFormat::rewriteStatusCells($raw, $jsonl, $updates);
            $temp = $file . '.tmp-' . uniqid('', true);
            if (file_put_contents($temp, $next) === false || !rename($temp, $file)) {
                @unlink($temp);
                throw new RuntimeException(sprintf('The plan queue at %s could not be written.', $file));
            }
        } finally {
            unset($guard);
        }
    }

    /**
     * @param list<PlanQueueRow> $rows
     *
     * @return array{counts: string, blockers: list<string>, rows: list<PlanQueueRow>}
     */
    private static function analyse(array $rows): array
    {
        $pending = 0;
        $blockedByPrereq = 0;
        $lockConflict = 0;
        $eligible = 0;
        $blockers = [];
        foreach ($rows as $row) {
            if ($row->status !== self::PENDING) {
                continue;
            }
            ++$pending;
            $missing = self::unsatisfiedPrereqs($row, $rows);
            if ($missing !== []) {
                ++$blockedByPrereq;
                $blockers[] = $row->id . ': waiting on ' . implode(', ', $missing);

                continue;
            }
            if (self::conflictsWithRunning($row, $rows)) {
                ++$lockConflict;
                $holders = [];
                foreach ($rows as $other) {
                    if ($other->status === self::RUNNING && LockSet::overlaps($row->locks, $other->locks)) {
                        $holders[] = $other->id;
                    }
                }
                $blockers[] = $row->id . ': locked by ' . implode(', ', $holders);

                continue;
            }
            ++$eligible;
        }

        return [
            'counts' => sprintf('pending=%d blocked_by_prereq=%d lock_conflict=%d eligible=%d', $pending, $blockedByPrereq, $lockConflict, $eligible),
            'blockers' => $blockers,
            'rows' => $rows,
        ];
    }

    /**
     * @param list<PlanQueueRow> $rows
     * @param list<string>       $satisfies
     *
     * @return list<PlanQueueRow>
     */
    private static function pick(array $rows, int $n, string $orderBy, array $satisfies, ?string $lockRoot): array
    {
        $ordered = self::ordered($rows, $orderBy);
        $picked = [];
        $taken = [];
        foreach ($ordered as $row) {
            if (count($picked) >= max(1, $n)) {
                break;
            }
            if ($row->status !== self::PENDING || !self::prereqsSatisfied($row, $rows, $satisfies)) {
                continue;
            }
            if (self::conflictsWithRunning($row, $rows, $lockRoot)) {
                continue;
            }
            if ($taken !== [] && LockSet::overlaps($row->locks, $taken, self::lockBase($row, $lockRoot))) {
                continue;
            }
            $picked[] = $row;
            $taken = [...$taken, ...LockSet::rooted($row->locks, self::lockBase($row, $lockRoot))];
        }

        return $picked;
    }

    /**
     * @param list<PlanQueueRow> $rows
     * @param list<string>       $satisfies
     */
    private static function prereqsSatisfied(PlanQueueRow $row, array $rows, array $satisfies): bool
    {
        return self::unsatisfiedPrereqs($row, $rows, $satisfies) === [];
    }

    /**
     * Prereqs that exist but sit outside $satisfies, and prereqs naming no
     * row at all (the latter still blocks: a typo must not look ready).
     *
     * @param list<PlanQueueRow> $rows
     * @param list<string>       $satisfies
     *
     * @return list<string>
     */
    private static function unsatisfiedPrereqs(PlanQueueRow $row, array $rows, array $satisfies = [self::DONE]): array
    {
        $byId = self::indexById($rows);
        $missing = [];
        foreach ($row->prereqs as $prereq) {
            $other = $byId[$prereq] ?? null;
            if ($other === null) {
                $missing[] = $prereq . ' (no such row)';

                continue;
            }
            if (!in_array($other->status, $satisfies, true)) {
                $missing[] = $prereq;
            }
        }

        return $missing;
    }

    /**
     * @param list<PlanQueueRow> $rows
     */
    private static function conflictsWithRunning(PlanQueueRow $row, array $rows, ?string $lockRoot = null): bool
    {
        foreach ($rows as $other) {
            if ($other->id !== $row->id && $other->status === self::RUNNING
                && LockSet::overlaps($row->locks, $other->locks, self::lockBase($row, $lockRoot), self::lockBase($other, $lockRoot))) {
                return true;
            }
        }

        return false;
    }

    /**
     * `lockRoot: target` resolves a row's relative locks under its own target
     * column; without it relative locks compare as written.
     */
    private static function lockBase(PlanQueueRow $row, ?string $lockRoot): ?string
    {
        return $lockRoot === 'target' ? $row->target : null;
    }

    /**
     * @param list<PlanQueueRow> $rows
     *
     * @return list<PlanQueueRow>
     */
    private static function ordered(array $rows, string $orderBy): array
    {
        if ($orderBy === 'est_min') {
            $indexed = [];
            foreach ($rows as $i => $row) {
                $indexed[] = [$row->estMin ?? PHP_INT_MAX, $i, $row];
            }
            usort($indexed, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

            return array_map(static fn(array $t): PlanQueueRow => $t[2], $indexed);
        }

        if ($orderBy === 'priority') {
            // Bigger priority leads; rows without one sort last, file order
            // breaking every tie so the choice is deterministic.
            $indexed = [];
            foreach ($rows as $i => $row) {
                $indexed[] = [$row->priority ?? PHP_INT_MIN, $i, $row];
            }
            usort($indexed, static fn(array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

            return array_map(static fn(array $t): PlanQueueRow => $t[2], $indexed);
        }

        return $rows;
    }

    /**
     * @param list<PlanQueueRow> $rows
     *
     * @return array<string,PlanQueueRow>
     */
    private static function indexById(array $rows): array
    {
        $index = [];
        foreach ($rows as $row) {
            $index[$row->id] = $row;
        }

        return $index;
    }

    /**
     * A cycle would make every row on it wait forever; the board is refused
     * with the path named, mirroring how task edges guard themselves.
     *
     * @param list<PlanQueueRow> $rows
     */
    private static function refuseCycle(array $rows): void
    {
        $index = self::indexById($rows);
        $state = [];
        $path = [];
        foreach (array_keys($index) as $id) {
            self::walkPrereqs((string) $id, $index, $state, $path);
        }
    }

    /**
     * Depth-first over prereq edges. $state holds 1 for a row on the current
     * path and 2 for a row whose prereqs are all walked; unvisited ids are
     * absent.
     *
     * @param array<string, PlanQueueRow> $index
     * @param array<string, int> $state
     * @param list<string> $path
     */
    private static function walkPrereqs(string $id, array $index, array &$state, array &$path): void
    {
        $seen = $state[$id] ?? 0;
        if ($seen === 2) {
            return;
        }
        if ($seen === 1) {
            $start = array_search($id, $path, true);
            $cycle = [...array_slice($path, (int) $start), $id];
            throw new \InvalidArgumentException('plan queue dependency would create a cycle: ' . implode(' -> ', $cycle));
        }
        $state[$id] = 1;
        $path[] = $id;
        foreach ($index[$id]->prereqs as $prereq) {
            if (isset($index[$prereq])) {
                self::walkPrereqs($prereq, $index, $state, $path);
            }
        }
        array_pop($path);
        $state[$id] = 2;
    }

    /**
     * Every row that (transitively) waits on $root.
     *
     * @param array<string,PlanQueueRow> $index
     *
     * @return list<PlanQueueRow>
     */
    private static function dependents(PlanQueueRow $root, array $index): array
    {
        $found = [];
        $frontier = [$root->id];
        $seen = [$root->id => true];
        while ($frontier !== []) {
            $current = array_shift($frontier);
            foreach ($index as $row) {
                if (isset($seen[$row->id])) {
                    continue;
                }
                if (in_array((string) $current, $row->prereqs, true)) {
                    $seen[$row->id] = true;
                    $found[] = $row;
                    $frontier[] = $row->id;
                }
            }
        }

        return $found;
    }
}
