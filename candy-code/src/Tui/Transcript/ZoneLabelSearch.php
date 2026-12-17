<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Transcript;

/**
 * The transcript's click-zone row search, made incremental so a windowed
 * frame finds exactly the rows a whole render would.
 *
 * A tool row's click zone (and a live agent line's) is placed by searching
 * the painted body for the label the row recorded: zones in the order they
 * were recorded, each claiming the first row at or after the row below the
 * previous claim that contains its label. The search is global, not per
 * block: a label missing from its own block (a head cut short at a narrow
 * width, a second row with a duplicate key and an identical head) runs on
 * into later blocks, and the zones after it start from wherever the last
 * claim left off, possibly above their own block. So a search that starts
 * at the first painted block can claim different rows than one over the
 * whole body.
 *
 * Searching the whole body every frame costs a scan of every row, which is
 * what the windowed transcript exists to avoid. Instead this keeps, per
 * zone, where its search started and what it found last frame. Given how
 * many leading zones and leading rows are unchanged since then, a zone whose
 * search started at the same row as before keeps its claim when that claim
 * lies in the unchanged rows, and otherwise searches only the changed rows:
 * the unchanged ones between its start and the change held no match last
 * time. Once any zone's answer changes, the zones after it search afresh.
 * The result is the whole search's, exactly.
 */
final class ZoneLabelSearch
{
    /** A zone that found no row. */
    public const NONE = -1;

    /** A zone skipped because its id already claimed a row. */
    public const SKIPPED = -2;

    /** @var list<int> where each zone's search started last frame */
    private array $from = [];

    /** @var list<int> each zone's row last frame, or {@see NONE} / {@see SKIPPED} */
    private array $result = [];

    /**
     * The highest row claimed by each zone or any zone before it, -1 before
     * the first claim. Claims rise with the zone index, so this is the last
     * claim so far, and it never falls: a binary search finds the first zone
     * whose claim reaches a row.
     *
     * @var list<int>
     */
    private array $reach = [];

    /** @var list<int> the zones that found no row, ascending */
    private array $unfound = [];

    /** Rows {@see run()} looked at, for the work counters. */
    private int $scanned = 0;

    /**
     * The lowest row whose claim differs from last frame's, or PHP_INT_MAX:
     * a search over rows these claims mark must treat that row on as changed.
     */
    private int $firstChangedClaim = PHP_INT_MAX;

    /**
     * Search $labels in order over the body's rows, reusing last frame's
     * answers where they still hold. Read the rows claimed with
     * {@see claims()}.
     *
     * @param list<string>               $labels    each zone's label, in recording order
     * @param list<string>|null          $ids       each zone's id, when a second zone
     *                                              with an id that already claimed a row
     *                                              is skipped (agent lines); null when
     *                                              every zone searches (tool rows)
     * @param \Closure(int, string): bool $matches  whether row $i contains $label
     * @param int                        $rows      how many rows the body has
     * @param int                        $sameZones how many leading zones are the same
     *                                              as last frame's, in the same order
     * @param int                        $sameRows  how many leading rows are the same
     *                                              as last frame's
     */
    public function run(array $labels, ?array $ids, \Closure $matches, int $rows, int $sameZones, int $sameRows): void
    {
        $this->scanned = 0;
        $this->firstChangedClaim = PHP_INT_MAX;
        $oldFrom = $this->from;
        $oldResult = $this->result;
        $sameZones = min($sameZones, \count($oldResult), \count($labels));

        // Every zone before $kept found its row in the unchanged rows last
        // frame, from the same start, so it finds it again: taken as it is.
        $kept = min($sameZones, $this->firstReaching($sameRows), $this->unfound[0] ?? PHP_INT_MAX);
        $from = \array_slice($oldFrom, 0, $kept);
        $result = \array_slice($oldResult, 0, $kept);
        $reach = \array_slice($this->reach, 0, $kept);
        $unfound = [];
        $f = $kept === 0 || $reach[$kept - 1] < 0 ? 0 : $reach[$kept - 1] + 1;
        $claimedIds = [];
        if ($ids !== null) {
            for ($j = 0; $j < $kept; $j++) {
                if ($result[$j] >= 0) {
                    $claimedIds[$ids[$j]] = true;
                }
            }
        }
        $last = $kept === 0 ? -1 : $reach[$kept - 1];
        // While every answer so far equals last frame's, this zone's search
        // starts where it did then and sees the same claimed ids.
        $same = true;
        for ($j = $kept, $n = \count($labels); $j < $n; $j++) {
            $label = $labels[$j];
            $from[$j] = $f;
            $old = $oldResult[$j] ?? null;
            if ($ids !== null && isset($claimedIds[$ids[$j]])) {
                $found = self::SKIPPED;
            } elseif ($same && $j < $sameZones && $oldFrom[$j] === $f) {
                $found = $old >= 0 && $old < $sameRows
                    ? $old
                    // No row in [$f, $sameRows) held the label last frame.
                    : $this->search($label, max($f, $sameRows), $rows, $matches);
            } else {
                $found = $this->search($label, $f, $rows, $matches);
            }
            $result[$j] = $found;
            if ($found >= 0) {
                $f = $found + 1;
                $last = $found;
                if ($ids !== null) {
                    $claimedIds[$ids[$j]] = true;
                }
            } elseif ($found === self::NONE) {
                $unfound[] = $j;
            }
            $reach[$j] = $last;
            if ($j >= $sameZones) {
                $same = false;
                $this->noteChangedClaim($found);
            } elseif ($found !== $old) {
                $same = false;
                $this->noteChangedClaim($found);
                $this->noteChangedClaim((int) $old);
            }
        }
        // Rows last frame's later zones claimed may be unclaimed now.
        for ($j = $sameZones, $n = \count($oldResult); $j < $n; $j++) {
            $this->noteChangedClaim($oldResult[$j]);
        }
        $this->from = $from;
        $this->result = $result;
        $this->reach = $reach;
        $this->unfound = $unfound;
    }

    /**
     * The rows at or after $row that the last {@see run()} claimed, with the
     * zone that claimed each; read from the newest claim back, so a window
     * near the end costs its own zones only.
     *
     * @return array<int, int> claimed row => zone index
     */
    public function claims(int $row = 0): array
    {
        $claims = [];
        for ($j = \count($this->result) - 1; $j >= 0 && $this->reach[$j] >= $row; $j--) {
            if ($this->result[$j] >= $row) {
                $claims[$this->result[$j]] = $j;
            }
        }

        return $claims;
    }

    /** The zone the last {@see run()} gave row $row to, or null. */
    public function claimant(int $row): ?int
    {
        $j = $this->firstReaching($row);

        return ($this->result[$j] ?? null) === $row ? $j : null;
    }

    /** The first zone whose claim, or an earlier zone's, reached row $row. */
    private function firstReaching(int $row): int
    {
        $low = 0;
        $high = \count($this->reach);
        while ($low < $high) {
            $mid = ($low + $high) >> 1;
            if ($this->reach[$mid] < $row) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /** Forget last frame's answers: the next {@see run()} searches every zone. */
    public function reset(): void
    {
        $this->from = [];
        $this->result = [];
        $this->reach = [];
        $this->unfound = [];
    }

    /** Rows the last {@see run()} tested against a label. */
    public function scanned(): int
    {
        return $this->scanned;
    }

    /** The lowest row the last {@see run()} claimed differently from the run before it. */
    public function firstChangedClaim(): int
    {
        return $this->firstChangedClaim;
    }

    private function noteChangedClaim(int $row): void
    {
        if ($row >= 0 && $row < $this->firstChangedClaim) {
            $this->firstChangedClaim = $row;
        }
    }

    /** @param \Closure(int, string): bool $matches */
    private function search(string $label, int $start, int $rows, \Closure $matches): int
    {
        for ($i = $start; $i < $rows; $i++) {
            $this->scanned++;
            if ($matches($i, $label)) {
                return $i;
            }
        }

        return self::NONE;
    }
}
