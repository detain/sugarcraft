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
 *   the trimmed middle: the output is always a shortest edit script, so the
 *   degraded fallback never fires and this algorithm never sets
 *   {@see Diff::$degraded}. It costs O((n+m)·D) time and O(D²) trace memory
 *   in the edit distance D of the trimmed middle — small and localized in
 *   practice (that is the whole point of the trim), quadratic only for
 *   pathological whole-file churn, for which the bounded default stays the
 *   cheap answer.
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

    /** Exact Myers shortest-edit-script walk; no budget, no degraded mode. */
    case Myers;
}
