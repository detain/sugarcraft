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

    /** Rows {@see run()} looked at, for the work counters. */
    private int $scanned = 0;

    /**
     * The lowest row whose claim differs from last frame's, or PHP_INT_MAX:
     * a search over rows these claims mark must treat that row on as changed.
     */
    private int $firstChangedClaim = PHP_INT_MAX;

    /**
     * Search $labels in order over the body's rows, reusing last frame's
     * answers where they still hold.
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
     * @return array<int, int> claimed row => zone index
     */
    public function run(array $labels, ?array $ids, \Closure $matches, int $rows, int $sameZones, int $sameRows): array
    {
        $this->scanned = 0;
        $this->firstChangedClaim = PHP_INT_MAX;
        $oldFrom = $this->from;
        $oldResult = $this->result;
        $sameZones = min($sameZones, \count($oldResult));
        $from = [];
        $result = [];
        $claims = [];
        $claimedIds = [];
        $f = 0;
        // While every answer so far equals last frame's, this zone's search
        // starts where it did then and sees the same claimed ids.
        $same = true;
        foreach ($labels as $j => $label) {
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
                $claims[$found] = $j;
                $f = $found + 1;
                if ($ids !== null) {
                    $claimedIds[$ids[$j]] = true;
                }
            }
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

        return $claims;
    }

    /** Forget last frame's answers: the next {@see run()} searches every zone. */
    public function reset(): void
    {
        $this->from = [];
        $this->result = [];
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
