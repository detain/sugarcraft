<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Which run somebody means who asks to resume one, and whether a run can be
 * resumed at all. The command line, the slash command and the engine ask here,
 * so all of them take the same runs.
 *
 * A run goes on in the directory it was started in: its commands and agents
 * work there, and a workflow of the same name may be another one elsewhere.
 *
 * A run ID means that run, however it ended; one of another directory is
 * refused with the command to go on there. A workflow's name means, of its runs
 * started in this directory and in this order:
 *
 *  1. the newest that was stopped before its end: paused, or its process died.
 *     One that is running counts too, and is refused by whoever would go on
 *     with it.
 *  2. the last that ended, and only when no other run of it was started here
 *     since. An old failure whose workflow has long run again must not start
 *     over for its name.
 *
 * Else the runs to choose from are listed. The runs of a workflow are the ones
 * filed under its name and the ones handed to the daemon as a plan. Where a run
 * was started is in its journal; one that does not say may be from here.
 */
final class ResumableRuns
{
    /** Runs a message lists. */
    private const LISTED = 10;

    /** Seconds the journal of a run may begin after its record, on a loaded machine too. */
    private const JOURNAL_LAG = 10.0;

    /** @param string $directory where a run meant by its workflow's name was started */
    private function __construct(private readonly string $recordDirectory, private readonly string $directory)
    {
    }

    /**
     * @param string $recordDirectory {@see WorkflowEngine::runRecordDirectory()}
     * @param ?string $directory the project's; null is the working directory
     */
    public static function in(string $recordDirectory, ?string $directory = null): self
    {
        return new self(rtrim($recordDirectory, '/'), self::place($directory));
    }

    /** $directory, or the working directory, as a run's journal names where it was started. */
    public static function place(?string $directory): string
    {
        $directory = $directory === null || $directory === '' ? (string) getcwd() : $directory;

        return realpath($directory) ?: $directory;
    }

    /**
     * The ID of the run $identifier names; $identifier itself for a record
     * that does not say whose it is.
     *
     * @throws WorkflowNotRunningException when it names no run to go on with, saying why
     */
    public function named(string $identifier): string
    {
        if ($this->hasRecord($identifier) || $this->hasPlan($identifier)) {
            $this->refuseElsewhere($identifier);

            return $identifier;
        }
        $runs = $this->runsOf($identifier);
        $here = array_values(array_filter($runs, fn (array $run): bool => $this->isHere($run['directory'])));
        $standing = array_filter($here, static fn (array $run): bool => $run['ended'] === null);
        if ($standing !== []) {
            usort($standing, static fn (array $a, array $b): int => $b['age'] <=> $a['age']);

            return $standing[0]['id'];
        }
        if ($runs === []) {
            throw new WorkflowNotRunningException($this->withoutRecord($identifier));
        }
        $later = $here === [] ? null : $this->laterThan($here[0]);
        if ($here !== [] && $later === null) {
            return $here[0]['id'];
        }

        throw new WorkflowNotRunningException($this->choice($identifier, $runs, $later));
    }

    /**
     * Refuse run $runId when it was started in another directory.
     *
     * @throws WorkflowNotRunningException naming the directory and the command to go on there
     */
    public function refuseElsewhere(string $runId): void
    {
        $directory = $this->elsewhere($runId);
        if ($directory !== null) {
            throw new WorkflowNotRunningException(self::thereNote($runId, $directory));
        }
    }

    /**
     * The other directory that run $runId was started in and goes on in; null
     * when that is this one, its journal does not say, or it is gone, as when
     * the project was moved: who names the run then means this directory.
     */
    public function elsewhere(string $runId): ?string
    {
        $directory = WorkflowRunId::isRun($runId) ? WorkflowRunCatalog::in($this->recordDirectory)->run($runId)->directory : null;

        return $this->isHere($directory) || !is_dir((string) $directory) ? null : $directory;
    }

    /** What to do about a run of another directory, $directory. */
    public static function thereNote(string $runId, string $directory): string
    {
        $path = preg_match('#^[\w./+@%:,-]+$#', $directory) === 1 ? $directory : escapeshellarg($directory);

        return "Workflow run {$runId} was started in {$directory} and goes on only there: cd {$path} && candy-code workflow resume {$runId}";
    }

    /**
     * Whether a resume of run $runId would do something as things stand: it
     * is unfinished, and nobody works on it.
     *
     * @param string $workflow a saved workflow's name; '' for a plan run
     */
    public static function canResume(string $recordDirectory, string $runId, string $workflow = ''): bool
    {
        return self::isUnfinished($recordDirectory, $runId) && !WorkflowEngine::isDriven($recordDirectory, $runId, $workflow);
    }

    /**
     * Whether run $runId has a record to go on from, and has not completed.
     * One that has goes on only when its workflow is edited. It may be held
     * still, or again: {@see canResume()} says whether a resume is taken now.
     */
    public static function isUnfinished(string $recordDirectory, string $runId): bool
    {
        $record = WorkflowRunId::isRun($runId) ? WorkflowRunRecords::find($recordDirectory, $runId) : null;
        $facts = $record === null ? null : WorkflowRecordFacts::of($record);
        if (($facts['workflowId'] ?? null) !== $runId || ($facts['status'] ?? null) === WorkflowStatus::Completed->value) {
            return false;
        }

        return ($facts['planRun'] ?? null) !== true || is_file(rtrim($recordDirectory, '/') . '/' . $runId . '.plan');
    }

    /**
     * How the newest run of workflow $name, or the run with that ID, ended,
     * for one that left no record; null when it has not, or there is none.
     */
    public function endOf(string $identifier): ?WorkflowStatus
    {
        $run = $this->entry($identifier);

        return $run === null ? null : WorkflowStatus::tryFrom(WorkflowStepFeed::at($run->journal)->drain()->ended());
    }

    /**
     * Whether a run of its workflow was started after the one record $file is
     * of, wherever that was: the record then says nothing of the last run.
     */
    public function isOutdated(string $file): bool
    {
        $run = $this->describe($file, WorkflowRecordFacts::of($file) ?? []);

        return $run['ended'] !== null && $this->laterThan($run, anywhere: true) !== null;
    }

    private function hasRecord(string $runId): bool
    {
        $record = WorkflowRunRecords::find($this->recordDirectory, $runId);

        return $record !== null && (WorkflowRecordFacts::of($record)['workflowId'] ?? null) === $runId;
    }

    private function hasPlan(string $runId): bool
    {
        return WorkflowRunId::isValid($runId) && is_file($this->recordDirectory . '/' . $runId . '.plan');
    }

    /**
     * The runs of workflow $name that have a record, the last started first.
     *
     * @return list<array{id: string, name: string, ended: ?WorkflowStatus, startedAt: float, directory: ?string, done: int, stages: int, age: list<int>}>
     */
    private function runsOf(string $name): array
    {
        $runs = [];
        foreach (glob($this->recordDirectory . '/*.json') ?: [] as $file) {
            $facts = WorkflowRecordFacts::of($file);
            $plan = ($facts['planRun'] ?? null) === true ? $this->savedPlan(basename($file, '.json')) : null;
            if ($facts === null || (($facts['planRun'] ?? null) === true && $plan === null)) {
                continue;
            }
            $run = $this->describe($file, $facts);
            if ($run['name'] === $name || $plan === $name || ($plan === null && (basename($file, '.json') === $name || ($facts['workflowPath'] ?? null) === $name))) {
                $runs[] = $run;
            }
        }
        usort($runs, static fn (array $a, array $b): int => [$b['startedAt'], $b['age']] <=> [$a['startedAt'], $a['age']]);

        return $runs;
    }

    /**
     * The name of the workflow the user saved that plan run $runId runs, as
     * `/workflow run` hands it to the daemon: '' when it was not stored, null
     * for a plan written in a call.
     */
    private function savedPlan(string $runId): ?string
    {
        $stored = json_decode((string) @file_get_contents($this->recordDirectory . '/' . $runId . '.plan'), true);

        return is_array($stored) && ($stored['saved'] ?? null) === true ? (string) ($stored['savedAs'] ?? '') : null;
    }

    /**
     * @param array<string, mixed> $facts
     * @return array{id: string, name: string, ended: ?WorkflowStatus, startedAt: float, directory: ?string, done: int, stages: int, age: list<int>}
     */
    private function describe(string $file, array $facts): array
    {
        $id = is_string($facts['workflowId'] ?? null) ? $facts['workflowId'] : basename($file, '.json');
        $entry = WorkflowRunId::isRun($id) ? WorkflowRunCatalog::in($this->recordDirectory)->run($id) : null;
        $status = is_string($facts['status'] ?? null) ? WorkflowStatus::tryFrom($facts['status']) : null;
        $began = is_string($facts['startedAt'] ?? null) ? (int) strtotime($facts['startedAt']) : 0;
        // The journal has the fractions of the second, but once it was rotated
        // the time of a later leg.
        $told = $entry->startedAt ?? 0.0;

        return [
            'id' => $id,
            'name' => ($entry->name ?? '') !== '' ? $entry->name : (is_string($facts['workflowPath'] ?? null) ? $facts['workflowPath'] : ''),
            'ended' => $status?->isTerminal() === true ? $status : null,
            'startedAt' => $told > 0.0 && ($began === 0 || $told < $began + self::JOURNAL_LAG) ? $told : (float) $began,
            'directory' => $entry?->directory,
            'done' => is_int($facts['stagesCompleted'] ?? null) ? $facts['stagesCompleted'] : 0,
            'stages' => $entry->stages ?? 0,
            // As WorkflowRunRecords tells the newest record of a workflow.
            'age' => [(int) @filemtime($file), $began, basename($file, '.json') === $id ? 1 : 0],
        ];
    }

    /**
     * The last run of $run's workflow that was started after it, here or
     * maybe here; null when it is the last.
     *
     * @param array{id: string, name: string, startedAt: float} $run
     */
    private function laterThan(array $run, bool $anywhere = false): ?WorkflowRunEntry
    {
        $later = null;
        foreach (WorkflowRunCatalog::in($this->recordDirectory)->runs() as $entry) {
            if ($entry->id !== $run['id'] && $entry->name === $run['name'] && $entry->startedAt > $run['startedAt']
                && ($anywhere || $this->isHere($entry->directory)) && $entry->startedAt > ($later->startedAt ?? 0.0)
            ) {
                $later = $entry;
            }
        }

        return $later;
    }

    private function isHere(?string $directory): bool
    {
        return $directory === null || $directory === $this->directory;
    }

    /** The run with ID $identifier, or else the last of the workflow with that name, as the journals have them. */
    private function entry(string $identifier): ?WorkflowRunEntry
    {
        $catalog = WorkflowRunCatalog::in($this->recordDirectory);
        if (WorkflowRunId::isRun($identifier) && is_file(WorkflowProgressJournal::pathFor($this->recordDirectory, $identifier))) {
            return $catalog->run($identifier);
        }
        $last = null;
        foreach ($catalog->runs() as $entry) {
            if ($entry->name === $identifier && $entry->startedAt > ($last->startedAt ?? 0.0)) {
                $last = $entry;
            }
        }

        return $last;
    }

    /** Why there is nothing to resume of $identifier, of which no record is left. */
    private function withoutRecord(string $identifier): string
    {
        $run = $this->entry($identifier);
        if ($run === null) {
            return "No workflow run to resume was found with the ID or name '{$identifier}'";
        }
        $which = $run->id === $identifier ? "Workflow run {$run->id}" : "The last run of '{$identifier}', {$run->id},";

        return match ($end = $this->wordFor($run)) {
            WorkflowStatus::Completed->value => "{$which} completed, so there is nothing left to do",
            WorkflowStatus::Running->value => "{$which} is running",
            default => "{$which} {$end} and left no record to go on from, so start the workflow again",
        };
    }

    /** What became of $run, as the end of "the run …". */
    private function wordFor(WorkflowRunEntry $run): string
    {
        $end = WorkflowStepFeed::at($run->journal)->drain()->ended();

        return match (true) {
            WorkflowEngine::isDriven($this->recordDirectory, $run->id, $run->isPlanRun() ? '' : $run->name) => WorkflowStatus::Running->value,
            $end === WorkflowStatus::Cancelled->value, $end === WorkflowStatus::Paused->value => "was {$end}",
            $end === '' => 'was interrupted',
            default => $end,
        };
    }

    /** How run $runId, which has not ended, stands. */
    private function standingAs(string $runId, string $workflow): string
    {
        $workflow = WorkflowRunId::isValid($runId) ? '' : $workflow;

        return match (true) {
            WorkflowEngine::isDriven($this->recordDirectory, $runId, $workflow) => WorkflowStatus::Running->value,
            WorkflowEngine::leftAs($this->recordDirectory, $runId, $workflow) === WorkflowStatus::Paused => WorkflowStatus::Paused->value,
            default => 'interrupted',
        };
    }

    /**
     * Why the name $name alone takes up none of $runs, and which there are.
     *
     * @param non-empty-list<array{id: string, name: string, ended: ?WorkflowStatus, startedAt: float, directory: ?string, done: int, stages: int, age: list<int>}> $runs
     */
    private function choice(string $name, array $runs, ?WorkflowRunEntry $later): string
    {
        $why = $later === null
            ? "'{$name}' was not resumed: none of its runs that can be was started in this directory"
            : "'{$name}' was not resumed: the last run of it here, {$later->id}, " . match ($end = $this->wordFor($later)) {
                WorkflowStatus::Running->value => 'is running',
                WorkflowStatus::Failed->value => 'failed and left no record to go on from',
                default => $end,
            };
        $runs = array_values(array_filter($runs, static fn (array $run): bool => $run['ended'] !== WorkflowStatus::Completed));
        if ($runs === []) {
            return $why;
        }
        $lines = [];
        foreach (\array_slice($runs, 0, self::LISTED) as $run) {
            $lines[] = sprintf(
                '- %s, started %s, %s%s%s',
                $run['id'],
                date('Y-m-d H:i', (int) $run['startedAt']),
                $run['ended']->value ?? $this->standingAs($run['id'], $run['name']),
                $run['stages'] > 0 ? " after {$run['done']} of {$run['stages']} stages" : '',
                $this->isHere($run['directory']) ? '' : ", in {$run['directory']}",
            );
        }
        $more = \count($runs) - self::LISTED;

        $elsewhere = \count(array_filter($runs, fn (array $run): bool => !$this->isHere($run['directory']) && is_dir((string) $run['directory'])));

        return $why . match ($elsewhere) {
            0 => '. Name the run to go on with by its ID',
            \count($runs) => '. Go on with one in its own directory, with its ID',
            default => '. Name the run to go on with by its ID, one of another directory there',
        } . ":\n" . implode("\n", $lines) . ($more > 0 ? "\n- and {$more} older" : '');
    }
}
