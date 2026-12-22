<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * The reading side of a {@see WorkflowProgressJournal}: remembers how far it
 * read ({@see WorkflowJournalCursor}), reads at most {@see POLL_BYTES} of whole
 * lines per {@see poll()}, and folds them ({@see WorkflowJournalFold}) into a
 * {@see WorkflowProgress}.
 *
 * Polled from the host's background tick, never from paint. For the run's
 * single steps rather than its counts, see {@see WorkflowStepFeed}.
 */
final class WorkflowProgressTail
{
    /** The most bytes one poll reads. */
    public const POLL_BYTES = 65_536;

    private readonly WorkflowJournalFold $fold;

    private function __construct(
        private readonly WorkflowJournalCursor $cursor,
    ) {
        $this->fold = new WorkflowJournalFold();
    }

    public static function at(string $path): self
    {
        return new self(WorkflowJournalCursor::at($path));
    }

    /**
     * From the oldest line still kept, the rotated generation included: for a
     * one-shot reader whose totals must cover the whole run.
     */
    public static function fromOldest(string $path): self
    {
        return new self(WorkflowJournalCursor::fromOldest($path));
    }

    public function path(): string
    {
        return $this->cursor->path();
    }

    /** File reads this tail has made. */
    public function reads(): int
    {
        return $this->cursor->reads();
    }

    /** Read what the journal gained since the last poll; true when the progress changed. */
    public function poll(int $maxBytes = self::POLL_BYTES): bool
    {
        $changed = false;
        foreach ($this->cursor->read($maxBytes) as $event) {
            $changed = $this->fold->add($event) || $changed;
        }

        return $changed;
    }

    /**
     * Read on until the journal is caught up or $budget bytes were read —
     * for a one-shot reader (a tool call) that starts from the top.
     */
    public function drain(int $budget = 4 * WorkflowProgressJournal::MAX_BYTES): WorkflowProgress
    {
        $start = $this->cursor->consumed();
        do {
            $before = $this->cursor->consumed();
            $this->poll();
        } while ($this->cursor->consumed() > $before && $this->cursor->consumed() - $start < $budget);

        return $this->snapshot();
    }

    public function snapshot(): WorkflowProgress
    {
        return $this->fold->progress();
    }
}
