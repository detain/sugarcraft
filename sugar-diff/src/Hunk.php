<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

/**
 * One `@@ -oldStart,oldLen +newStart,newLen @@` hunk: the display anchor pair
 * plus the context/change rows it covers.
 *
 * Header printing follows GNU `diff` exactly (oracle-verified against
 * /usr/bin/diff -U0 and pinned by tests/GnuHunkHeaderParityTest.php):
 *  - a single-line range drops its count: `-2`, not `-2,1` (`range()` below);
 *  - a zero-length side is anchored at the line the hunk sits AFTER (0 before
 *    the first line) by the producer in {@see Diff::assemble()} and keeps
 *    its `,0` — GNU never drops a zero count.
 *  - git's optional function heading after the closing `@@` has no analogue
 *    here: this engine diffs content and has no enclosing-function notion, so
 *    {@see header()} ends at `@@` (a reader must likewise ignore everything
 *    after the closing `@@`, which {@see \SugarCraft\Diff\Reader\UnifiedScan}
 *    does).
 *
 * Ctor honesty (sugar-diff-035): the declared counts must agree with the
 * rows carried — `oldLines` with the Equal+Delete rows, `newLines` with the
 * Equal+Insert rows — so {@see header()} can never print lying counts over
 * whatever rows a hand-built hunk was handed; a contradiction is refused at
 * construction. The change-row totals ({@see removedCount()}/
 * {@see addedCount()}) always derive from the rows, never from the anchors.
 *
 * This replaced the ported candy-code shape (zero sides anchored at 0, counts
 * always printed) from `BuildsUnifiedDiff::buildHunks()`; the group-window walk
 * itself still mirrors it.
 */
final class Hunk
{
    /** Change-row totals, counted once at construction (sugar-diff-023). */
    public readonly int $removedTotal;

    public readonly int $addedTotal;

    /**
     * @param list<Line> $lines rows the hunk carries
     *
     * @throws \InvalidArgumentException when the declared anchor counts
     *         contradict the rows — a header that would lie about its body.
     */
    public function __construct(
        public readonly int $oldStart,
        public readonly int $oldLines,
        public readonly int $newStart,
        public readonly int $newLines,
        /**
         * @internal Dual row surface of {@see self::lines()} — the method is
         * canonical. The property stays public only because retiring it is a
         * BC break, and it retires solely by the OG-3/SD-20 owner ruling the
         * README references (sugar-diff-035, marked 2026-12-20); new callers
         * take lines().
         *
         * @var list<Line>
         */
        public readonly array $lines,
    ) {
        $removed = 0;
        $added = 0;
        $oldSide = 0;
        $newSide = 0;
        foreach ($lines as $line) {
            if ($line->kind === LineKind::Equal) {
                $oldSide++;
                $newSide++;
            } elseif ($line->kind === LineKind::Delete) {
                $removed++;
                $oldSide++;
            } elseif ($line->kind === LineKind::Insert) {
                $added++;
                $newSide++;
            }
        }
        if ($oldSide !== $oldLines || $newSide !== $newLines) {
            throw new \InvalidArgumentException(
                "Hunk anchors contradict its rows: declared oldLines={$oldLines} and newLines={$newLines}, "
                . "but the rows carry {$oldSide} old-side (Equal+Delete) and {$newSide} new-side (Equal+Insert) rows"
            );
        }
        $this->removedTotal = $removed;
        $this->addedTotal = $added;
    }

    /** The `@@ -a[,b] +c[,d] @@` header line, without its trailing newline. */
    public function header(): string
    {
        return '@@ -' . self::range($this->oldStart, $this->oldLines)
            . ' +' . self::range($this->newStart, $this->newLines) . ' @@';
    }

    /**
     * GNU range syntax: a count of exactly 1 is elided (`-N` covers one line),
     * every other count — including 0 — prints as `-N,C`.
     */
    private static function range(int $start, int $count): string
    {
        return $count === 1 ? (string) $start : "$start,$count";
    }

    /** @return list<Line> */
    public function lines(): array
    {
        return $this->lines;
    }

    /** How many `-` rows this hunk carries (deletions only — context excluded). O(1): counted at construction. */
    public function removedCount(): int
    {
        return $this->removedTotal;
    }

    /** How many `+` rows this hunk carries (additions only — context excluded). O(1): counted at construction. */
    public function addedCount(): int
    {
        return $this->addedTotal;
    }
}
