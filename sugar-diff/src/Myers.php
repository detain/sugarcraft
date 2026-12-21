<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

/**
 * The exact greedy Myers walk, selected via
 * {@see DiffOptions::withAlgorithm()}.
 *
 * Mirrors Myers, "An O(ND) Difference Algorithm and Its Variations" (1986),
 * sections 2-3: one forward farthest-reaching pass per edit step D records a
 * frontier snapshot, and the backtrack over those snapshots re-walks the
 * chosen shortest path. The result is a SHORTEST edit script for every
 * input — the Equal count is the longest-common-subsequence length exactly —
 * as long as the walk stays inside its frontier-cell budget. Trace memory
 * grows with the square of the edit distance, D, not with the file sizes, so
 * the retained snapshots are counted and capped exactly like the default
 * {@see DiffAlgorithm::Lcs} table caps its cells: past the budget
 * {@see self::kinds()} stops and returns null, and {@see Diff} answers the
 * run through the bounded LCS path, reporting it degraded (sugar-diff-005) —
 * the same bound-then-degrade discipline as the table, counted on frontier
 * cells instead of table cells.
 *
 * Tie-breaking copies the house bias: at equal frontier scores the step
 * comes from the diagonal that emits a DELETE first, matching the table
 * walk's `>=` (sugar-diff README "Fidelity": repeated content may place
 * differently from GNU, but both engines' placement families agree with
 * each other on the simple shapes and every output byte-applies).
 *
 * Comparison happens on caller-provided fingerprint keys (fold rules live
 * in {@see DiffOptions}); this class never sees raw line text, so
 * ignore-whitespace/ignore-case diffing works unchanged. The op bytes below
 * are the engine's private packed format — they match the constants in
 * {@see Diff}; tests/MyersOptimalityTest.php pins that interop end-to-end
 * and tests/MyersTest.php pins the byte values at the
 * {@see self::kinds()} boundary (sugar-diff-038).
 */
final class Myers
{
    /** Packed op-sequence byte codes — identical to Diff's private walk format. */
    private const K_EQUAL = "\x00";
    private const K_DELETE = "\x01";
    private const K_INSERT = "\x02";

    /**
     * Shortest edit script over two fingerprint key lists, as packed op bytes
     * (one byte per emitted row, equal/delete/insert order along the path),
     * or null once the walk has retained more than $maxCells frontier cells
     * and stopped unfinished. The bound counts exactly what grows with the
     * square of the edit distance — the per-d snapshots the backtrack
     * retains, one cell per diagonal touched — never wall-clock time
     * (sugar-diff-005). A one-sided middle never reaches the frontier loop
     * (it is the linear delete-all/insert-all answer), so it can never
     * exhaust a budget.
     *
     * @param array<int,string> $aKeys the before-side middle, 0-indexed
     * @param array<int,string> $bKeys the after-side middle, 0-indexed
     * @param int $maxCells frontier cells the walk may retain; {@see Diff}
     *        always passes {@see DiffOptions::$maxMyersCells}, and the
     *        unbounded default is only the raw static's escape hatch
     *
     * @internal The return is the engine's private packed op-byte row sequence:
     *        the bytes match Diff's private K_* constants and
     *        {@see Diff::diffLines()} splices them into its own walk — they
     *        are not a stable public contract (sugar-diff-038).
     */
    public static function kinds(array $aKeys, array $bKeys, int $maxCells = PHP_INT_MAX): ?string
    {
        $n = count($aKeys);
        $m = count($bKeys);

        if ($n === 0 && $m === 0) {
            return '';
        }
        if ($n === 0) {
            return str_repeat(self::K_INSERT, $m);
        }
        if ($m === 0) {
            return str_repeat(self::K_DELETE, $n);
        }

        $walk = self::frontiers($aKeys, $bKeys, $n, $m, $maxCells);

        if ($walk === null) {
            return null;
        }

        [$d, $trace] = $walk;

        return self::backtrack($d, $n, $m, $trace);
    }

    /**
     * Forward passes: for each edit step d, the farthest-reaching x on every
     * diagonal k in -d..d (step 2). One live array carries the frontier — the
     * step-2 parity means each pass only ever reads the PREVIOUS pass's k±1
     * values, so no per-pass copy is needed to compute; the per-pass snapshot
     * the backtrack needs is taken from the diagonals actually touched.
     *
     * Every diagonal written into a snapshot is one retained frontier cell;
     * once that count passes $maxCells the walk aborts and returns null —
     * the caller falls back to the bounded LCS path (sugar-diff-005). A walk
     * that completes has retained at most $maxCells cells total, so a caller
     * budget of B caps the trace at B diagonal writes: a disjoint n-vs-n
     * middle completes at D = 2n and retains (2n+1)(2n+2)/2 cells.
     *
     * @param array<int,string> $aKeys
     * @param array<int,string> $bKeys
     * @return ?array{0:int,1:list<array<int,int>>} edit distance and the
     *         snapshots of passes 0..d-1 (the completing pass's snapshot is
     *         never consumed by the backtrack), or null when the frontier
     *         budget was exhausted
     */
    private static function frontiers(array $aKeys, array $bKeys, int $n, int $m, int $maxCells = PHP_INT_MAX): ?array
    {
        $max = $n + $m;
        $offset = $max;
        // No classic v[offset+1] seed: the starter sets it because its array
        // begins undefined; the array_fill above already zeroes the band
        // (sugar-diff-025).
        $v = array_fill(0, 2 * $max + 3, 0);
        $trace = [];
        $cells = 0;

        for ($d = 0; $d <= $max; $d++) {
            $front = [];
            for ($k = -$d; $k <= $d; $k += 2) {
                if ($k === -$d || ($k !== $d && $v[$offset + $k - 1] < $v[$offset + $k + 1])) {
                    $x = $v[$offset + $k + 1];
                } else {
                    $x = $v[$offset + $k - 1] + 1;
                }
                $y = $x - $k;
                while ($x < $n && $y < $m && $aKeys[$x] === $bKeys[$y]) {
                    $x++;
                    $y++;
                }
                $v[$offset + $k] = $x;
                $front[$k] = $x;
                if (++$cells > $maxCells) {
                    // The trace has outgrown its budget: stop here and let
                    // the caller answer through the bounded LCS path. The
                    // completion test stays BELOW the check so a walk never
                    // serves a result built on an over-budget snapshot.
                    return null;
                }

                if ($x >= $n && $y >= $m) {
                    // The completing pass's snapshot is deliberately not appended:
                    // backtrack() walks d = D..1 reading trace[d-1] — indices
                    // 0..D-1 only — since each step consults the PREVIOUS pass's
                    // parity-(d-1) diagonals, starting from the known endpoint
                    // (n, m). The D-th snapshot could never be consumed
                    // (sugar-diff-025).
                    return [$d, $trace];
                }
            }
            $trace[] = $front;
        }

        // Unreachable: d = n+m always terminates the greedy walk (every row
        // deleted then every row inserted). Fail loud rather than return a
        // silently truncated path if the loop above is ever restructured.
        throw new \LogicException('Myers frontiers failed to terminate within n+m steps');
    }

    /**
     * Re-walk the chosen shortest path backwards, starting from the walk's
     * end (n, m). At each step the diagonal entry point must be selected with
     * EXACTLY the forward pass's tie condition against the previous pass's
     * snapshot — a different tie here would reconstruct a path the frontiers
     * never recorded.
     *
     * @param list<array<int,int>> $trace per-d frontier snapshots
     * @return string the op bytes, in FORWARD order
     */
    private static function backtrack(int $d, int $n, int $m, array $trace): string
    {
        $x = $n;
        $y = $m;

        $ops = '';
        for (; $d >= 1; $d--) {
            $previous = $trace[$d - 1] ?? throw new \LogicException("trace is missing the snapshot for step " . ($d - 1));
            $k = $x - $y;

            // On a well-formed trace parity plus the boundary short-circuits
            // put every read in range — but a corrupt snapshot must fail
            // loud here, never steer the walk on a null-comparison fallback.
            if ($k === -$d) {
                $previousK = $k + 1;
            } elseif ($k === $d) {
                $previousK = $k - 1;
            } elseif (
                self::frontX($previous, $k - 1, $n, $m) < self::frontX($previous, $k + 1, $n, $m)
            ) {
                $previousK = $k + 1;
            } else {
                $previousK = $k - 1;
            }

            $previousX = self::frontX($previous, $previousK, $n, $m);
            $previousY = $previousX - $previousK;

            while ($x > $previousX && $y > $previousY) {
                $ops .= self::K_EQUAL;
                $x--;
                $y--;
            }
            if ($x === $previousX) {
                $ops .= self::K_INSERT;
                $y--;
            } else {
                $ops .= self::K_DELETE;
                $x--;
            }
        }

        while ($x > 0 && $y > 0) {
            $ops .= self::K_EQUAL;
            $x--;
            $y--;
        }

        return strrev($ops);
    }

    /**
     * Read one diagonal's farthest-reaching x from a snapshot, refusing any
     * value the forward pass could not have produced: a missing key (the
     * parity/boundary argument above guarantees presence, so absence means a
     * desynced trace) or an x outside the grid / implying a y outside it —
     * the "future write" class, where a value beyond the pass's reach would
     * otherwise reconstruct a path that never existed.
     *
     * @param array<int,int> $snapshot
     */
    private static function frontX(array $snapshot, int $k, int $n, int $m): int
    {
        if (!array_key_exists($k, $snapshot)) {
            throw new \LogicException("Myers backtrack: frontier snapshot is missing diagonal {$k}");
        }

        $x = $snapshot[$k];
        if ($x < 0 || $x > $n) {
            throw new \LogicException("Myers backtrack: diagonal {$k} holds an impossible x ({$x})");
        }

        $y = $x - $k;
        if ($y < 0 || $y > $m) {
            throw new \LogicException("Myers backtrack: diagonal {$k} holds an impossible y ({$y})");
        }

        return $x;
    }
}
