<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Edit;

/**
 * Stage 5: a block of at least three lines found by its FIRST and LAST lines
 * (whitespace-trimmed, exact), accepted when the lines between are alike enough
 * — {@see THRESHOLD}, scored line by line with an edit distance.
 *
 * This is the stage for an `old_string` whose ends the model copied correctly
 * and whose middle it paraphrased or mis-remembered. It is the loosest stage
 * that still anchors on text the model actually wrote, which is why the chain
 * runs it only after every stricter one has found nothing, why it must find
 * exactly ONE block clearing the threshold, and why
 * {@see EditMatcher::isDisproportionateMatch()} refuses a block whose size is
 * out of line with `old_string`'s.
 *
 * The score divides by the LONGER of the two middles, so a block with extra or
 * missing lines pays for them; for each first-line anchor only the best-scoring
 * closing anchor within twice `old_string`'s length is kept.
 *
 * When the budget runs out the scan stops where it stands and returns the
 * candidates it COMPLETED before exhaustion — a truncated list, not an empty
 * one. From a truncated result a caller may conclude every candidate it holds
 * is a real match, but never that the list is complete: a lone surviving
 * candidate no longer proves uniqueness, and a caller that requires one
 * (as {@see EditMatcher} does) should treat exhaustion as reason to distrust
 * the stage's answer, which is why the ceilings below are sized to make
 * exhaustion on ordinary files unreachable rather than merely survivable.
 */
final class BlockAnchorMatcher implements MatchStage
{
    /** The least average middle-line similarity a block may have (roadmap: >= 0.65). */
    public const THRESHOLD = 0.65;

    /**
     * Line-pair comparisons one search may spend. A file full of `{`/`}` lines
     * offers thousands of anchor pairs, and every pair costs an edit distance
     * per middle line: MEASURED before this bound, a miss over a 284 KB file of
     * 8,333 such blocks took 8.1 s. The count alone is blind to line LENGTH
     * (sugar-diff-001), which is why {@see MAX_LINE_CELLS} exists beside it;
     * its meaning is UNCHANGED since before that finding — on the 1-2 character
     * brace lines it was tuned for this ceiling still bites first, so existing
     * callers keep the exact limit they were measured against. Past either
     * ceiling the stage stops scanning and returns the candidates completed
     * before exhaustion (see the class docblock).
     */
    private const MAX_LINE_COMPARISONS = 200_000;

    /**
     * Byte cells one search may spend: every line pair {@see similarity()}
     * scores is charged strlen(a) x strlen(b), the size of the edit-distance DP
     * its comparison actually pays. Without this the budget counted pairs while
     * a pair's cost grew quadratically in its line length (sugar-diff-001) —
     * MEASURED, 10 pairs of 12,000-character lines consumed 10 of 200,000 pair
     * units yet cost 1.44 BILLION byte cells and 2.4 s on this machine, and
     * spending the whole pair budget on such lines would take hours. 16M cells
     * is exactly 10,000 comparisons of 40-character lines (40.7 ms wall,
     * measured) — a hard bound on the worst case, and far above what a
     * legitimate search on a real file spends, since the early-abort arm in
     * similarity() prunes hopeless pairs for free.
     */
    private const MAX_LINE_CELLS = 16_000_000;

    public function name(): string
    {
        return EditMatcher::STAGE_BLOCK_ANCHOR;
    }

    public function find(string $content, string $old, string $new): array
    {
        $needle = LineIndex::needle($old);
        $want = array_map('trim', $needle['lines']);
        $n = \count($want);
        if ($n < 3 || $want[0] === '' || $want[$n - 1] === '') {
            return [];
        }

        $index = LineIndex::of($content);
        $have = array_map('trim', $index->lines);
        $middle = \array_slice($want, 1, $n - 2);
        $budget = self::MAX_LINE_COMPARISONS;
        $cells = self::MAX_LINE_CELLS;
        $candidates = [];

        foreach ($have as $i => $line) {
            if ($line !== $want[0]) {
                continue;
            }

            $best = null;
            $limit = min($index->count() - 1, $i + 2 * $n);
            for ($j = $i + 2; $j <= $limit; $j++) {
                if ($have[$j] !== $want[$n - 1]) {
                    continue;
                }
                $between = $j - $i - 1;
                // A middle this much longer or shorter cannot reach the
                // threshold even if every line it has matched perfectly.
                if (min($between, \count($middle)) < self::THRESHOLD * max($between, \count($middle))) {
                    continue;
                }
                $score = self::similarity($middle, \array_slice($have, $i + 1, $between), $budget, $cells);
                if ($budget <= 0 || $cells <= 0) {
                    // Exhaustion lands mid-loop: the scan stops here, but the
                    // candidates COMPLETED before this pair are kept (they are
                    // real matches). This anchor's $best is dropped: its
                    // closing-anchor window was never fully scored, so it is
                    // provisional at best. A caller sees a truncated list —
                    // every entry is trustworthy, completeness is not (see the
                    // class docblock).
                    return $candidates;
                }
                if ($score >= self::THRESHOLD && ($best === null || $score > $best[1])) {
                    $best = [$j, $score];
                }
            }

            if ($best === null) {
                continue;
            }

            [$offset, $length] = $index->span($i, $best[0], $needle['trailingNewline']);
            $placed = IndentShift::adapt($old, substr($content, $offset, $length), $new);
            if ($placed === null) {
                continue;
            }

            $what = sprintf(
                'old_string matched by its first and last lines, with the %d line(s) between them %d%% alike',
                $best[0] - $i - 1,
                (int) floor($best[1] * 100),
            );
            $candidates[] = new MatchCandidate(
                $offset,
                $length,
                $placed[0],
                $placed[1] === null ? $what : $what . '; ' . $placed[1],
            );
        }

        return $candidates;
    }

    /**
     * Average per-line similarity of two runs of trimmed lines, over the longer
     * run (a line with no partner scores 0). Two empty runs are identical.
     *
     * Both budgets are charged INSIDE the loop, so exhaustion lands mid-run
     * rather than only at this call's boundary. `$budget` counts line pairs
     * (one decrement per comparison); `$cells` counts the byte cells of the
     * edit distances actually paid, strlen(a) x strlen(b) per pair — the
     * dimension a pair's cost grows in (sugar-diff-001). A pair whose cost no
     * longer fits in `$cells` is REFUSED, never paid: the remaining cells are
     * spent, and the score returned is the pessimistic average of the lines
     * completed so far (uncompared lines count as unmatched, 0), which an
     * exhausted caller discards anyway. Either ledger reaching 0 is the
     * caller's stop signal.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function similarity(array $a, array $b, ?int &$budget = null, ?int &$cells = null): float
    {
        $longest = max(\count($a), \count($b));
        if ($longest === 0) {
            return 1.0;
        }

        $sum = 0.0;
        for ($k = 0; $k < $longest; $k++) {
            // Stop as soon as even perfect remaining lines cannot lift the
            // average to the threshold: the score is then only ever compared
            // against it, so its exact value below it does not matter.
            if (($sum + ($longest - $k)) / $longest < self::THRESHOLD) {
                return ($sum + ($longest - $k)) / $longest;
            }
            if ($budget !== null && $budget <= 0) {
                return $sum / $longest;
            }
            $x = $a[$k] ?? null;
            $y = $b[$k] ?? null;
            if ($cells !== null) {
                $cost = ($x === null || $y === null) ? 0 : strlen($x) * strlen($y);
                if ($cost > $cells) {
                    $cells = 0;

                    return $sum / $longest;
                }
                $cells -= $cost;
            }
            if ($budget !== null) {
                $budget--;
            }
            $sum += self::lineSimilarity($x, $y);
        }

        return $sum / $longest;
    }

    private static function lineSimilarity(?string $a, ?string $b): float
    {
        if ($a === null || $b === null) {
            return 0.0;
        }
        $max = max(strlen($a), strlen($b));
        if ($max === 0) {
            return 1.0;
        }

        return 1.0 - levenshtein($a, $b) / $max;
    }
}
