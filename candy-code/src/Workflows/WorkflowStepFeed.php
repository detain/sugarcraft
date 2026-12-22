<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * A run's journal as an ordered list of its steps: which agents and commands
 * ran, for which stage, item, step and round, how each ended and where its
 * transcript is. The reader a step list, a session tree or a message box is
 * built on; {@see WorkflowProgressTail} stays the cheap one for a status chip.
 *
 * It starts at the oldest line still kept (the rotated generation first), so
 * the first {@see drain()} knows the whole run and each {@see poll()} after it
 * costs one `stat` when nothing was written, and one small read more while a
 * step is running. {@see revision()} moves when the
 * steps changed, so a view can keep what it rendered.
 *
 * Runs of every kind have the same journal: a `Workflow` tool run in the turn
 * or in the daemon, and a saved workflow's (`/workflow run`, `candy-code
 * workflow run`). The journal's lines and fields are documented on
 * {@see WorkflowProgressJournal}, a step's on {@see WorkflowStep}.
 *
 * A STEP WITH NO END is reported running only while somebody can still be
 * running it. The journal's own `end`, or a later leg of the run, settles it as
 * interrupted. A run whose process was killed has neither, so while a step is
 * running each poll also asks whether the run still has a process
 * ({@see WorkflowEngine::isDriven()}); a journal that is not named for a run is
 * taken at its word.
 */
final class WorkflowStepFeed
{
    private readonly WorkflowJournalFold $fold;

    private int $revision = 0;

    /** Whether the run has no process any more, as of the last poll. */
    private bool $writerGone = false;

    /** What {@see $writerGone} was when the changes were last taken. */
    private bool $takenGone = false;

    private function __construct(
        private readonly WorkflowJournalCursor $cursor,
    ) {
        $this->fold = new WorkflowJournalFold();
    }

    /** The feed of the journal at $path, which need not exist yet. */
    public static function at(string $path): self
    {
        return new self(WorkflowJournalCursor::fromOldest($path));
    }

    /**
     * The feed of run $runId, kept in the run-record directory $recordDirectory.
     *
     * @throws \InvalidArgumentException when $runId is not a run id
     */
    public static function forRun(string $recordDirectory, string $runId): self
    {
        return self::at(WorkflowProgressJournal::pathFor($recordDirectory, $runId));
    }

    public function path(): string
    {
        return $this->cursor->path();
    }

    /** Read one window of what the journal gained; true when something changed. */
    public function poll(int $maxBytes = WorkflowProgressTail::POLL_BYTES): bool
    {
        // Asked before the read: a process that is gone now has written all it
        // ever will. Until all of that is read, a step without an end may
        // still have one.
        $gone = $this->ended() === '' && $this->lostItsProcess();
        $from = $this->cursor->consumed();
        $changed = false;
        foreach ($this->cursor->read($maxBytes) as $event) {
            $changed = $this->fold->add($event) || $changed;
        }
        $gone = $gone && $this->cursor->consumed() === $from;
        $changed = $changed || $gone !== $this->writerGone;
        $this->writerGone = $gone;
        $this->revision += $changed ? 1 : 0;

        return $changed;
    }

    /** Read until caught up or $budget bytes were read. */
    public function drain(int $budget = 4 * WorkflowProgressJournal::MAX_BYTES): self
    {
        $start = $this->cursor->consumed();
        do {
            $before = $this->cursor->consumed();
            $this->poll();
        } while ($this->cursor->consumed() > $before && $this->cursor->consumed() - $start < $budget);

        return $this;
    }

    /** Moves each time a poll changed something. */
    public function revision(): int
    {
        return $this->revision;
    }

    /** File reads made so far. */
    public function reads(): int
    {
        return $this->cursor->reads();
    }

    public function runId(): string
    {
        return $this->fold->runId();
    }

    /** The session that started the run; '' for a run whose journal does not say. */
    public function session(): string
    {
        return $this->fold->session();
    }

    /** The workflow's name. */
    public function name(): string
    {
        return $this->fold->name();
    }

    /** @return list<string> the declared stages, in order */
    public function stages(): array
    {
        return $this->fold->stages();
    }

    /** @return array<string, array{status: string, round: int, error: ?string, optional: bool}> each stage's last word, by name */
    public function stageStates(): array
    {
        return $this->fold->stageStates();
    }

    /**
     * What the run announced, oldest first: the plan's `announce:` lines and
     * the engine's own notices. The newest {@see WorkflowJournalFold::ANNOUNCEMENTS_KEPT}.
     *
     * @return list<array{line: string, kind: string, stage: ?string}>
     */
    public function announcements(): array
    {
        return $this->fold->announcements();
    }

    /** The run's final status, or '' while it has none. */
    public function ended(): string
    {
        return $this->fold->ended();
    }

    /** Whether nothing more comes: the run has its end, or the process that ran it is gone. */
    public function isOver(): bool
    {
        return $this->writerGone || $this->ended() !== '';
    }

    /** The same run as the status chip words it. */
    public function progress(): WorkflowProgress
    {
        $progress = $this->fold->progress();

        return $this->writerGone ? $progress->withoutRunning() : $progress;
    }

    /**
     * Every step in the order they started.
     *
     * @return list<WorkflowStep>
     */
    public function steps(): array
    {
        return $this->fold->steps($this->writerGone);
    }

    /**
     * The steps that may have changed since the last call; on the first, every
     * step. For one reader, since what it takes the next one does not get.
     *
     * @return list<WorkflowStep>
     */
    public function takeChanged(): array
    {
        $ids = $this->fold->takeTouched();
        if ($this->writerGone !== $this->takenGone) {
            // Those without an end read as interrupted now, or run again.
            $this->takenGone = $this->writerGone;
            $ids = array_values(array_unique([...$ids, ...$this->fold->running()]));
        }

        return $this->fold->stepsOf($ids, $this->writerGone);
    }

    /** The step $id names, by step id or agent id; null when there is none. */
    public function step(string $id): ?WorkflowStep
    {
        foreach ($this->steps() as $step) {
            if ($step->id === $id || $step->agentId === $id) {
                return $step;
            }
        }

        return null;
    }

    private function lostItsProcess(): bool
    {
        $runId = basename($this->path(), WorkflowProgressJournal::SUFFIX);

        return WorkflowRunId::isRun($runId)
            && !WorkflowEngine::isDriven(\dirname($this->path()), $runId, $this->fold->name());
    }
}
