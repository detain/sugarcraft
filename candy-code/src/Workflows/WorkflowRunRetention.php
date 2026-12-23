<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Lang;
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
 *  - a live process drives it;
 *  - its record is a pause somebody may resume. What a failed or killed run
 *    left can be resumed too, but only as long as the limits let it stay;
 *  - something about it cannot be read, so none of this can be told.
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
     * @param \Closure(string $runId, string $workflow): bool $isLive whether a process is driving the run; $workflow is its workflow's name
     * @param ?string $unclear why the user's limit is not known, for the user; nothing is deleted then
     */
    private function __construct(
        private readonly string $recordDirectory,
        private readonly int $keepRuns,
        private readonly \Closure $isLive,
        private readonly int $maxBytes,
        private readonly \Closure $now,
        private readonly ?string $unclear = null,
    ) {
    }

    /**
     * @param string $recordDirectory {@see WorkflowEngine::runRecordDirectory()}
     * @param \Closure(string $runId, string $workflow): bool $isLive whether a process is driving the run; $workflow is its workflow's name
     * @param ?\Closure(): int $now the clock, in Unix seconds
     */
    public static function in(string $recordDirectory, int $keepRuns, \Closure $isLive, int $maxBytes = self::MAX_BYTES, ?\Closure $now = null): self
    {
        return new self(rtrim($recordDirectory, '/'), max(0, $keepRuns), $isLive, $maxBytes, $now ?? time(...));
    }

    /**
     * {@see in()} with the user's {@see KEEP_RUNS_KEY}. A settings file that
     * does not parse, and a value that is not a limit, keep every run and say
     * so: the default would delete runs the user may have asked to keep.
     *
     * @param \Closure(string $runId, string $workflow): bool $isLive
     * @param ?\Closure(): int $now
     */
    public static function configured(string $recordDirectory, \Closure $isLive, ?\Closure $now = null): self
    {
        $unclear = self::unreadableSettings();
        $keep = self::KEEP_RUNS;
        if ($unclear === null) {
            $config = Bootstrap::readUserConfig();
            if (\array_key_exists(self::KEEP_RUNS_KEY, $config)) {
                $keep = ToolLimits::honoured($config, self::KEEP_RUNS_KEY);
                if (!is_int($keep)) {
                    $keep = self::KEEP_RUNS;
                    $unclear = Lang::t('workflow.retention.invalid', [
                        'key' => self::KEEP_RUNS_KEY,
                        'value' => (string) json_encode($config[self::KEEP_RUNS_KEY], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    ]);
                }
            }
        }

        return new self(rtrim($recordDirectory, '/'), $keep, $isLive, self::MAX_BYTES, $now ?? time(...), $unclear);
    }

    /**
     * What to tell the user about the first settings file that is there and
     * cannot be read. {@see Bootstrap::readUserConfig()} takes such a file for
     * an empty one, which is right for a key whose default does no harm.
     */
    private static function unreadableSettings(): ?string
    {
        $directory = Bootstrap::userSettingsDirOrNull();
        $files = [
            Bootstrap::userConfigPath(),
            $directory === null ? '' : rtrim($directory, '/') . '/' . LayeredSettings::USER_FILE,
            Bootstrap::systemConfigPath(),
        ];
        foreach ($files as $file) {
            if ($file === '' || !file_exists($file)) {
                continue;
            }
            $bytes = LayeredSettings::fileBytes($file);
            if ($bytes !== null && trim($bytes) === '') {
                continue;
            }
            $settings = json_decode((string) $bytes, true);
            if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
                return Lang::t('workflow.retention.unreadable', ['key' => self::KEEP_RUNS_KEY, 'file' => $file]);
            }
        }

        return null;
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
     * @return list<string> the ids of the runs deleted, the oldest first
     */
    public function prune(string $current, ?string $session = null): array
    {
        $runs = WorkflowRunCatalog::in($this->recordDirectory)->runs();
        // The oldest first, and none is judged that need not go: judging may
        // take reading a record of megabytes.
        $old = array_reverse(array_filter($runs, fn (WorkflowRunEntry $run): bool => $run->id !== $current && $this->isPastItsDays($run)));
        if ($this->unclear !== null) {
            foreach ($old as $run) {
                if (!$this->isNeeded($run, $session)) {
                    RuntimeNoticeSink::warn($this->unclear);

                    return [];
                }
            }
        }

        $over = [];
        if ($old !== [] && $this->unclear === null) {
            $sizes = [];
            foreach ($runs as $run) {
                $sizes[$run->id] = $this->bytesOf($run->id);
            }
            $count = \count($runs);
            $bytes = array_sum($sizes);
            foreach ($old as $run) {
                if ($count <= $this->keepRuns && $bytes <= $this->maxBytes) {
                    break;
                }
                if ($sizes[$run->id] === null || $this->isNeeded($run, $session)) {
                    continue;
                }
                $over[$run->id] = $run;
                $count--;
                $bytes -= $sizes[$run->id];
            }
        }

        $locks = $this->orphanLocks();
        try {
            // A saved workflow's run whose lock is all that is left ended by itself.
            WorkflowRunNumbers::in($this->recordDirectory)->remember([...array_map('strval', array_keys($over)), ...array_values(array_filter($locks, WorkflowRunId::isValid(...)))]);
        } catch (\Throwable) {
            // A number nobody wrote down could be given out again: keep the evidence.
            return [];
        }
        $pruned = [];
        foreach ($over as $run) {
            if ($this->removeUnlessInUse($run, $session)) {
                $pruned[] = $run->id;
            }
        }
        // Read again: a run that was kept after all still owns its locks.
        foreach ($this->orphanLocks() as $lock => $runId) {
            if (isset($locks[$lock]) || \in_array($runId, $pruned, true)) {
                @unlink($this->recordDirectory . '/' . $lock);
            }
        }

        return $pruned;
    }

    /**
     * Delete $run, unless somebody began to use it since it was judged.
     * Sizing the runs and waiting for the counter's lock take long enough for
     * a resume to begin, so everything is asked again while this process holds
     * the run's lease, which refuses a resume from here on.
     */
    private function removeUnlessInUse(WorkflowRunEntry $run, ?string $session): bool
    {
        $runId = $run->id;
        if (($this->isLive)($runId, $run->name)) {
            return false;
        }
        try {
            WorkflowRunLease::acquire($this->recordDirectory, $runId);
        } catch (WorkflowNotRunningException) {
            return false;
        }
        $records = $this->holdRecordsOf($run);
        clearstatcache();
        $run = WorkflowRunCatalog::in($this->recordDirectory)->run($runId);
        if ($records === null
            || !WorkflowRunLease::isHeldHere($this->recordDirectory, $runId)
            || !$this->isPastItsDays($run)
            || $this->isOfAnOpenSession($run, $session)
            || $this->isStanding($runId)
        ) {
            $this->release([...array_values($records ?? []), $runId]);

            return false;
        }
        // Of a run that did not finish there is still something to go on from.
        foreach (array_keys($records) as $file) {
            @unlink($file);
            @unlink(ItemJournal::pathFor($file));
        }
        WorkflowRunSidecars::remove($this->recordDirectory, $runId);
        $this->release(array_values($records));

        return true;
    }

    /**
     * Take the lease of every record of $run that is not named for the run,
     * whose lease is held already: a saved workflow's resume holds the one of
     * its record, and has it before the run's own.
     *
     * @return ?array<string, string> lease names by record file; null when a resume holds one, and none is held here then
     */
    private function holdRecordsOf(WorkflowRunEntry $run): ?array
    {
        $held = [];
        foreach ($run->isPlanRun() ? [] : $this->savedRecords() as $file => $record) {
            $name = basename($file, '.json');
            if (($record['workflowId'] ?? null) !== $run->id || $name === $run->id) {
                continue;
            }
            // Held here already: this process is resuming it.
            $own = WorkflowRunLease::isHeldHere($this->recordDirectory, $name);
            try {
                if (!$own) {
                    WorkflowRunLease::acquire($this->recordDirectory, $name);
                }
            } catch (WorkflowNotRunningException) {
                $own = true;
            }
            if ($own) {
                $this->release(array_values($held));

                return null;
            }
            $held[$file] = $name;
        }

        return $held;
    }

    /** @param list<string> $leases */
    private function release(array $leases): void
    {
        foreach ($leases as $lease) {
            WorkflowRunLease::release($this->recordDirectory, $lease);
        }
    }

    /** Whether $run, past its days, must stay all the same. */
    private function isNeeded(WorkflowRunEntry $run, ?string $session): bool
    {
        return $this->isOfAnOpenSession($run, $session)
            || ($this->isLive)($run->id, $run->name)
            || $this->isStanding($run->id);
    }

    private function isPastItsDays(WorkflowRunEntry $run): bool
    {
        return $run->activeAt <= ($this->now)() - self::MIN_AGE_SECONDS;
    }

    /**
     * Whether run $runId is a pause somebody may resume, or has a record that
     * cannot be read and so may be one. What a killed run left is neither: it
     * counts like a failed run's.
     */
    private function isStanding(string $runId): bool
    {
        if (!WorkflowRunId::isValid($runId)) {
            $saved = $this->standingRecords();

            // `<workflow>-<8 hex>`: a damaged record does not say which of the workflow's runs it is.
            return isset($saved[$runId]) || isset($saved[$runId . '.json']) || isset($saved[substr($runId, 0, (int) strrpos($runId, '-')) . '.json']);
        }
        $file = $this->recordDirectory . '/' . $runId . '.json';
        $record = WorkflowRecordFacts::of($file);
        if ($record === null) {
            return file_exists($file);
        }
        if (!is_string($record['status'] ?? null)) {
            return true;
        }

        return self::isPause($record);
    }

    /**
     * Without the marker but with a writer's pid it is what a killed run of an
     * older version left; without either, a pause of an older one.
     *
     * @param array<string, mixed> $record
     */
    private static function isPause(array $record): bool
    {
        return ($record['status'] ?? null) === WorkflowStatus::Paused->value
            && (($record['pausedCleanly'] ?? null) === true || !isset($record['pid']));
    }

    /**
     * The runs of saved workflows whose record is a pause. It may be named for
     * the workflow, not for the run, so the run's id is read out of it; one that
     * cannot be read is listed under its file name.
     *
     * @return array<string, true>
     */
    private function standingRecords(): array
    {
        $ids = [];
        foreach ($this->savedRecords() as $file => $record) {
            $id = $record['workflowId'] ?? null;
            if (!is_string($id) || !is_string($record['status'] ?? null)) {
                $ids[is_string($id) ? $id : basename($file)] = true;
            } elseif (self::isPause($record)) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    /** @return array<string, array<string, mixed>> what the saved workflows' records say, by path */
    private function savedRecords(): array
    {
        $records = [];
        foreach (glob($this->recordDirectory . '/*.json') ?: [] as $file) {
            if (!WorkflowRunId::isValid(basename($file, '.json'))) {
                $records[$file] = WorkflowRecordFacts::of($file) ?? [];
            }
        }

        return $records;
    }

    /** Whether the session that started $run is open, or may be because nobody can tell which one it was. */
    private function isOfAnOpenSession(WorkflowRunEntry $run, ?string $session): bool
    {
        return !$run->sessionKnown || $run->session !== null && ($run->session === $session || $this->isOpen($run->session));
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
     * The lock files of runs that are gone, or whose record is: a saved
     * workflow's run takes its record along when it completes, not the lock.
     *
     * @return array<string, string> lock file name => run id
     */
    private function orphanLocks(): array
    {
        $locks = [];
        foreach (is_dir($this->recordDirectory) ? (scandir($this->recordDirectory) ?: []) : [] as $entry) {
            $runId = $entry[0] === '.' && str_ends_with($entry, '.lock') ? WorkflowRunNumbers::runOf($entry) ?? self::savedRunOf($entry) : null;
            if ($runId !== null && !is_file($this->recordDirectory . '/' . $runId . '.plan') && !is_file($this->recordDirectory . '/' . $runId . '.json')
                && (WorkflowRunId::isValid($runId) || WorkflowRunLease::liveHolder($this->recordDirectory, $runId, true) === null)
            ) {
                $locks[$entry] = $runId;
            }
        }

        return $locks;
    }

    /** The saved workflow's run $entry is the lock of a record of, or null. */
    private static function savedRunOf(string $entry): ?string
    {
        $runId = str_ends_with($entry, '.json.lock') ? substr($entry, 1, -\strlen('.json.lock')) : '';

        return WorkflowRunId::isRun($runId) ? $runId : null;
    }

    /** What run $runId takes up on disk, or null when part of it cannot be read. */
    private function bytesOf(string $runId): ?int
    {
        $bytes = 0;
        foreach (WorkflowRunSidecars::pathsOf($this->recordDirectory, $runId) as $path) {
            try {
                foreach (is_dir($path) && !is_link($path) ? new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) : [$path] as $file) {
                    $bytes += (int) @filesize((string) $file);
                }
            } catch (\UnexpectedValueException) {
                // Another user's, or just deleted by another process.
                return null;
            }
        }

        return $bytes;
    }
}
