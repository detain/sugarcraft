<?php

declare(strict_types=1);

namespace SugarCraft\Diff;

/**
 * Which middle-alignment engine {@see Diff::compute()} runs after the
 * common-prefix/suffix trim.
 *
 * Selecting an algorithm is a minimality-versus-budget trade made visible
 * instead of hardcoded:
 *
 * - {@see self::Lcs} is the shipped default: a classic O(n*m) table whose
 *   cell budget ({@see DiffOptions::$maxLcsCells}) guarantees bounded memory
 *   at the price of a non-minimal delete-all/insert-all block when a large
 *   scattered edit overflows it ({@see Diff::$degraded} reports when).
 * - {@see self::Myers} runs the exact greedy Myers walk ({@see Myers}) on
 *   the trimmed middle: while the walk stays inside its frontier-cell
 *   budget ({@see DiffOptions::$maxMyersCells}) the output is a shortest
 *   edit script; once the budget stops the trace the run falls back to the
 *   bounded LCS path and sets {@see Diff::$degraded} (sugar-diff-005) — the
 *   same bound-then-degrade discipline as the table, counted on the O(D²)
 *   trace cells instead of O(n·m) table cells. The walk costs O((n+m)·D)
 *   time; the trace bound is what keeps pathological whole-file churn from
 *   exhausting memory.
 *
 * Both algorithms emit minimal-length scripts on equal inputs; placement of
 * repeated content may still differ between them (each with GNU's shape
 * divergences of the same family the README's tie disclosure documents).
 * Every script byte-applies to its before side — that, not placement, is
 * the cross-algorithm contract.
 */
enum DiffAlgorithm
{
    /** Classic LCS table with the bounded delete-all/insert-all fallback. */
    case Lcs;

    /** Exact Myers shortest-edit-script walk, bounded by {@see DiffOptions::$maxMyersCells}; a stopped walk degrades through the LCS fallback. */
    case Myers;
}
