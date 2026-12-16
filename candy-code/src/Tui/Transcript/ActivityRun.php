<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

/**
 * One run of transcript activity: consecutive visible history rows that are
 * tool calls, running placeholders or thought-only assistant turns, with the
 * tallies its one-row summary is built from ({@see ActivityRuns::runs()}).
 *
 * Indices are the HISTORY keys the rows sit at, so the renderer, Chat's
 * `Ctrl+O` and the shell's row walk can all ask "is row N folded, and under
 * which key" of the same object.
 */
final class ActivityRun
{
    /**
     * @param string             $key     the `group.<first member key>` expansion key
     * @param list<int>          $members every member's history index, in order
     * @param list<int>          $running the members still running (placeholders)
     * @param array<string, int> $tools   settled call name => count, first-seen order
     */
    public function __construct(
        public readonly string $key,
        public readonly array $members,
        public readonly array $running,
        public readonly int $thoughts,
        public readonly int $calls,
        public readonly int $errors,
        public readonly int $stopped,
        public readonly array $tools,
    ) {
    }

    /** The history index of the run's first row — where its summary row is painted. */
    public function first(): int
    {
        return $this->members[0];
    }

    /**
     * Whether the run is shown as a summary: at least two settled items
     * (every thought and every call counts). A lone call or thought keeps its
     * own row, so a short exchange looks exactly as it did before grouping.
     */
    public function grouped(): bool
    {
        return $this->thoughts + $this->calls >= 2;
    }

    /** Whether history row $index belongs to this run. */
    public function has(int $index): bool
    {
        return \in_array($index, $this->members, true);
    }
}
