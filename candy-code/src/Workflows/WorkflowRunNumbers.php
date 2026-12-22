<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Core\Util\AtomicJsonFile;

/**
 * The `<n>` of a Workflow-tool run id, `plan-<digest>-<n>`: each number is
 * given out once per digest, for as long as the record directory exists.
 *
 * WHY A COUNTER. The lowest number no file claims is free again as soon as the
 * run that had it is pruned. An id read earlier in a conversation, or in a
 * summary of it, then names another run, and `resumeFrom` drives the wrong
 * work.
 *
 * THE FILE is one JSON object, `plan-<digest>` to the highest number given
 * out, changed under its own lock. It is not the only evidence: what the runs
 * themselves left on disk counts too, so a directory from before the file
 * existed, an id claimed by an older version beside this one, or a lost file
 * does not start the count over. Whoever deletes that evidence calls
 * {@see remember()} first. A saved workflow's run id has no number to give out
 * again; the file only keeps the id itself, so that a later resume can say
 * where the run went.
 */
final class WorkflowRunNumbers
{
    public const FILE = '.run-numbers.json';

    /** A run's files: its record, plan and journal, and the lock files beside them. */
    private const EVIDENCE = '/^\.?(plan-[0-9a-f]{8}-[1-9][0-9]{0,9})(?:\.|$)/D';

    /** The key of a pruned saved workflow's run is this and its id; no plan's digest key looks like it. */
    private const SAVED_KEY = 'saved ';

    private function __construct(private readonly string $recordDirectory)
    {
    }

    /** @param string $recordDirectory {@see WorkflowEngine::runRecordDirectory()} */
    public static function in(string $recordDirectory): self
    {
        return new self(rtrim($recordDirectory, '/'));
    }

    /**
     * A number for $digest that was never given out before.
     *
     * The directories are listed before the lock is taken: that can take long,
     * and everybody else waits for the lock. A number given out in between is
     * in the file, and so is that of a run deleted in between.
     *
     * @throws \RuntimeException when the counter cannot be read and written under its lock
     */
    public function next(string $digest): int
    {
        $plan = WorkflowEngine::PLAN_RUN_PREFIX . $digest;
        $next = 0;
        $seen = $this->evidence()[$plan] ?? 0;
        $this->file()->mutate(static function (array $numbers) use ($plan, $seen, &$next): array {
            $next = max($numbers[$plan] ?? 0, $seen) + 1;

            return [$plan => $next] + $numbers;
        }, self::numbers(...));

        return $next;
    }

    /**
     * The number after every one known for $digest, read without the lock and
     * not counted: another start may be told the same, so it is the caller's
     * only once its files are made.
     */
    public function unclaimed(string $digest): int
    {
        $plan = WorkflowEngine::PLAN_RUN_PREFIX . $digest;
        // The file last: a deleted run is counted there before it goes.
        $seen = $this->evidence()[$plan] ?? 0;

        return max($seen, $this->counted()[$plan] ?? 0) + 1;
    }

    /** Whether $runId was given to a run whose files are gone. */
    public function wasPruned(string $runId): bool
    {
        $base = $this->recordDirectory . '/' . $runId;
        if (!WorkflowRunId::isValid($runId)) {
            return WorkflowRunId::isRun($runId)
                && !is_file($base . WorkflowProgressJournal::SUFFIX)
                && isset($this->counted()[self::SAVED_KEY . $runId]);
        }
        if (is_file($base . '.plan') || is_file($base . '.json')) {
            return false;
        }
        [$plan, $number] = self::split($runId);
        $counted = $this->counted();

        return $number <= max($counted[$plan] ?? 0, $this->evidence()[$plan] ?? 0);
    }

    /**
     * Count the numbers of $runIds as given out, and keep the ids that have
     * none, ahead of deleting their files.
     *
     * @param list<string> $runIds
     * @throws \RuntimeException when the counter cannot be written
     */
    public function remember(array $runIds): void
    {
        $seen = self::highestOf($runIds);
        foreach ($runIds as $runId) {
            if (!WorkflowRunId::isValid($runId) && WorkflowRunId::isRun($runId)) {
                $seen[self::SAVED_KEY . $runId] = 1;
            }
        }
        if ($seen === []) {
            return;
        }
        $this->file()->mutate(static function (array $numbers) use ($seen): ?array {
            $raised = $numbers;
            foreach ($seen as $plan => $number) {
                $raised[$plan] = max($raised[$plan] ?? 0, $number);
            }

            return $raised === $numbers ? null : $raised;
        }, self::numbers(...));
    }

    /** @return array<string, int> */
    private function counted(): array
    {
        return self::numbers(json_decode((string) @file_get_contents($this->recordDirectory . '/' . self::FILE), true));
    }

    /** The id of the plan run a file in the record directory belongs to, or null. */
    public static function runOf(string $entry): ?string
    {
        return preg_match(self::EVIDENCE, $entry, $m) === 1 ? $m[1] : null;
    }

    /** @return array<string, int> per `plan-<digest>`, the highest number something on disk was named for */
    private function evidence(): array
    {
        $config = \dirname($this->recordDirectory, 2);
        $ids = [];
        // Transcripts and mailboxes outlast a record somebody deleted by hand.
        foreach ([$this->recordDirectory, $config . '/subagents', $config . '/' . AgentInbox::DIR_NAME] as $directory) {
            foreach (is_dir($directory) ? (scandir($directory) ?: []) : [] as $entry) {
                $id = self::runOf($entry);
                if ($id !== null) {
                    $ids[] = $id;
                }
            }
        }

        return self::highestOf($ids);
    }

    /**
     * @param list<string> $runIds
     * @return array<string, int>
     */
    private static function highestOf(array $runIds): array
    {
        $highest = [];
        foreach ($runIds as $runId) {
            if (WorkflowRunId::isValid($runId)) {
                [$plan, $number] = self::split($runId);
                $highest[$plan] = max($highest[$plan] ?? 0, $number);
            }
        }

        return $highest;
    }

    /** @return array{0: string, 1: int} `plan-<digest>` and the number */
    private static function split(string $runId): array
    {
        $dash = (int) strrpos($runId, '-');

        return [substr($runId, 0, $dash), (int) substr($runId, $dash + 1)];
    }

    /**
     * What the file holds, keeping only what can be a count: a file somebody
     * damaged is counted again from what is on disk.
     *
     * @return array<string, int>
     */
    private static function numbers(mixed $decoded): array
    {
        return array_filter(is_array($decoded) ? $decoded : [], static fn (mixed $number, int|string $digest): bool => is_string($digest) && is_int($number) && $number > 0, ARRAY_FILTER_USE_BOTH);
    }

    private function file(): AtomicJsonFile
    {
        return AtomicJsonFile::new($this->recordDirectory . '/' . self::FILE)->withPermissions(0600);
    }
}
