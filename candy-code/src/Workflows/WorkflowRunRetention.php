<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Session\SessionLock;
use SugarCraft\Code\Tools\ToolLimits;

/**
 * Which finished runs a record directory keeps, and the deleting of the rest.
 *
 * A run is never deleted while any of these holds, whatever the limits say:
 *
 *  - it last wrote something less than {@see MIN_AGE_SECONDS} ago: a session
 *    of several days goes on naming the runs of its first one;
 *  - the session that started it is open, or is the one now starting a run;
 *  - a live process drives it, or (a saved workflow's) its record still
 *    stands, which is a pause somebody may resume.
 *
 * Of the others the latest stay, as long as the directory holds no more than
 * $keepRuns runs and {@see MAX_BYTES} bytes, the protected ones counted.
 *
 * Everything a run owns goes with it: record, plan, captures, sidecars,
 * transcripts, mailboxes ({@see WorkflowRunSidecars}), and the lock files the
 * record and the plan are written under. The run's number is counted as given
 * out first ({@see WorkflowRunNumbers::remember()}), so its id never comes
 * back as another run's.
 */
final class WorkflowRunRetention
{
    /** How many runs to keep, counting the ones that are kept anyway. */
    public const KEEP_RUNS_KEY = 'workflow.keepRuns';

    /** {@see KEEP_RUNS_KEY} when it is not set. */
    public const KEEP_RUNS = 100;

    public const MIN_AGE_SECONDS = 7 * 86_400;

    public const MAX_BYTES = 2_147_483_648;

    /**
     * @param \Closure(string $runId): bool $isLive whether a process is driving the run
     */
    private function __construct(
        private readonly string $recordDirectory,
        private readonly int $keepRuns,
        private readonly \Closure $isLive,
        private readonly int $maxBytes,
        private readonly \Closure $now,
    ) {
    }

    /**
     * @param string $recordDirectory {@see WorkflowEngine::runRecordDirectory()}
     * @param \Closure(string $runId): bool $isLive whether a process is driving the run
     * @param ?\Closure(): int $now the clock, in Unix seconds
     */
    public static function in(string $recordDirectory, int $keepRuns, \Closure $isLive, int $maxBytes = self::MAX_BYTES, ?\Closure $now = null): self
    {
        return new self(rtrim($recordDirectory, '/'), max(0, $keepRuns), $isLive, $maxBytes, $now ?? time(...));
    }

    /**
     * {@see in()} with the user's {@see KEEP_RUNS_KEY}. Settings that cannot be
     * read keep every run: a broken file must not be what deletes one.
     *
     * @param \Closure(string $runId): bool $isLive
     */
    public static function configured(string $recordDirectory, \Closure $isLive): self
    {
        try {
            $keep = ToolLimits::honoured(Bootstrap::readUserConfig(), self::KEEP_RUNS_KEY);
        } catch (\Throwable) {
            $keep = PHP_INT_MAX;
        }

        return self::in($recordDirectory, is_int($keep) ? $keep : self::KEEP_RUNS, $isLive);
    }

    /** What somebody who names a run that was deleted is told. */
    public static function prunedMessage(string $runId): string
    {
        return "run {$runId} was pruned: its plan, record and transcripts were deleted to make room for newer runs ("
            . self::KEEP_RUNS_KEY . ' says how many are kept), so it cannot be resumed; nothing was dispatched';
    }

    /**
     * Delete what need not be kept.
     *
     * @param string $current the run being started, which always stays
     * @param ?string $session the session starting it, whose runs stay
     * @return list<string> the ids of the runs deleted
     */
    public function prune(string $current, ?string $session = null): array
    {
        $runs = WorkflowRunCatalog::in($this->recordDirectory)->runs();
        $oldest = ($this->now)() - self::MIN_AGE_SECONDS;
        $standing = null;
        $open = [];
        $old = [];
        $kept = [];
        foreach ($runs as $run) {
            if ($run->id === $current || $run->activeAt > $oldest) {
                $kept[] = $run->id;
                continue;
            }
            $standing ??= $this->standingRecords();
            $starter = $run->session;
            if (($starter !== null && ($starter === $session || ($open[$starter] ??= $this->isOpen($starter))))
                || isset($standing[$run->id])
                || ($this->isLive)($run->id)
            ) {
                $kept[] = $run->id;
                continue;
            }
            $old[] = $run->id;
        }

        $pruned = [];
        if ($old !== []) {
            $count = \count($kept);
            $bytes = array_sum(array_map($this->bytesOf(...), $kept));
            foreach ($old as $runId) {
                $bytes += $this->bytesOf($runId);
                if ($pruned !== [] || ++$count > $this->keepRuns || $bytes > $this->maxBytes) {
                    $pruned[] = $runId;
                }
            }
        }

        $locks = $this->orphanLocks($pruned);
        try {
            WorkflowRunNumbers::in($this->recordDirectory)->remember([...$pruned, ...array_values($locks)]);
        } catch (\Throwable) {
            // A number nobody wrote down could be given out again: keep the evidence.
            return [];
        }
        foreach ($pruned as $runId) {
            WorkflowRunSidecars::remove($this->recordDirectory, $runId);
        }
        foreach (array_keys($locks) as $lock) {
            @unlink($this->recordDirectory . '/' . $lock);
        }

        return $pruned;
    }

    /**
     * The runs of saved workflows whose record stands. It is named for the
     * workflow, not for the run, so the run's id is read out of it.
     *
     * @return array<string, true>
     */
    private function standingRecords(): array
    {
        $ids = [];
        foreach (glob($this->recordDirectory . '/*.json') ?: [] as $file) {
            if (WorkflowRunId::isValid(basename($file, '.json'))) {
                continue;
            }
            $id = json_decode((string) @file_get_contents($file), true)['workflowId'] ?? null;
            if (is_string($id)) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    /**
     * Whether some process has $sessionId open. The pid the lock file names is
     * enough: taking the lock to be sure would refuse it to a terminal that is
     * opening the session at that moment, and a recycled pid only keeps a run
     * longer.
     */
    private function isOpen(string $sessionId): bool
    {
        $pid = SessionLock::holderPid(\dirname($this->recordDirectory, 2) . '/' . SessionLock::DIRECTORY, $sessionId);
        if ($pid === null || $pid <= 0) {
            return false;
        }

        // Signal 0 only asks. EPERM (1) is an answer too: alive, and another user's.
        return !\function_exists('posix_kill') || @\posix_kill($pid, 0) || \posix_get_last_error() === 1;
    }

    /**
     * The lock files of plan runs that are gone, or are about to be ($pruned).
     *
     * @param list<string> $pruned
     * @return array<string, string> lock file name => run id
     */
    private function orphanLocks(array $pruned): array
    {
        $locks = [];
        foreach (is_dir($this->recordDirectory) ? (scandir($this->recordDirectory) ?: []) : [] as $entry) {
            $runId = $entry[0] === '.' && str_ends_with($entry, '.lock') ? WorkflowRunNumbers::runOf($entry) : null;
            if ($runId !== null && (\in_array($runId, $pruned, true) || !is_file($this->recordDirectory . '/' . $runId . '.plan'))) {
                $locks[$entry] = $runId;
            }
        }

        return $locks;
    }

    private function bytesOf(string $runId): int
    {
        $bytes = 0;
        foreach (WorkflowRunSidecars::pathsOf($this->recordDirectory, $runId) as $path) {
            foreach (is_dir($path) && !is_link($path) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) : [$path] as $file) {
                $bytes += (int) @filesize((string) $file);
            }
        }

        return $bytes;
    }
}
