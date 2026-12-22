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
 * costs one `stat` when nothing was written. {@see revision()} moves when the
 * steps changed, so a view can keep what it rendered.
 *
 * Runs of every kind have the same journal: a `Workflow` tool run in the turn
 * or in the daemon, and a saved workflow's (`/workflow run`, `candy-code
 * workflow run`). The journal's lines and fields are documented on
 * {@see WorkflowProgressJournal}, a step's on {@see WorkflowStep}.
 *
 * A STEP WITH NO END is reported running only while somebody can still be
 * running it. The journal's own `end`, or a later leg of the run, settles it as
 * interrupted; a run whose process was killed has neither, so a caller that
 * knows the writer is gone (its lease is free, its session settled) says so to
 * {@see steps()}.
 */
final class WorkflowStepFeed
{
    private readonly WorkflowJournalFold $fold;

    private int $revision = 0;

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
        $changed = false;
        foreach ($this->cursor->read($maxBytes) as $event) {
            $changed = $this->fold->add($event) || $changed;
        }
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

    /** @return array<string, array{status: string, round: int, error: ?string}> each stage's last word, by name */
    public function stageStates(): array
    {
        return $this->fold->stageStates();
    }

    /** The run's final status, or '' while it has none. */
    public function ended(): string
    {
        return $this->fold->ended();
    }

    /** The same run as the status chip words it. */
    public function progress(): WorkflowProgress
    {
        return $this->fold->progress();
    }

    /**
     * Every step in the order they started.
     *
     * @param bool $writerGone the process that ran the steps is known to be
     *        gone, so one with no end is interrupted, not running
     * @return list<WorkflowStep>
     */
    public function steps(bool $writerGone = false): array
    {
        return $this->fold->steps($writerGone);
    }

    /** The step $id names, by step id or agent id; null when there is none. */
    public function step(string $id, bool $writerGone = false): ?WorkflowStep
    {
        foreach ($this->steps($writerGone) as $step) {
            if ($step->id === $id || $step->agentId === $id) {
                return $step;
            }
        }

        return null;
    }
}
