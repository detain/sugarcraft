<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\QuickPick\Selection;

/**
 * The open run list: which row is selected. The row is known by its run, so
 * it stays selected while others come and go, and by its place, so that when
 * its run leaves the list the row that takes the place is selected.
 */
final readonly class RunListState
{
    private function __construct(
        public string $runId,
        public int $at,
    ) {
    }

    /**
     * @param non-empty-list<RunEntry> $entries
     * @param list<string>             $runIds the runs of which the first listed one is selected, or none for the first row
     */
    public static function open(array $entries, array $runIds = []): self
    {
        foreach ($runIds === [] ? [] : $entries as $index => $entry) {
            if (\in_array($entry->state->id, $runIds, true)) {
                return self::on($entries, $index);
            }
        }

        return self::on($entries, 0);
    }

    /**
     * The selected row of $entries, or -1 when there are none.
     *
     * @param list<RunEntry> $entries
     */
    public function indexIn(array $entries): int
    {
        foreach ($entries as $index => $entry) {
            if ($entry->state->id === $this->runId) {
                return $index;
            }
        }

        return min($this->at, \count($entries) - 1);
    }

    /**
     * With the row $step places on selected.
     *
     * @param non-empty-list<RunEntry> $entries
     * @param bool $wraps whether the row after the last is the first
     */
    public function moved(array $entries, int $step, bool $wraps = true): self
    {
        $count = \count($entries);
        $at = Selection::at($this->indexIn($entries));

        return self::on($entries, $wraps ? $at->movedBy($step, $count)->index : Selection::at($at->index + $step)->clampedInto($count)->index);
    }

    /** @param non-empty-list<RunEntry> $entries */
    private static function on(array $entries, int $index): self
    {
        return new self($entries[$index]->state->id, $index);
    }
}
