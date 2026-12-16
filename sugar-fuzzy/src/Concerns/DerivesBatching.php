<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Concerns;

use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\MatchResultSorter;

/**
 * Derives score(), matchAll() and matchAllGenerator() from one match().
 *
 * WHY (finding sugar-fuzzy-012): {@see FuzzyMatcher} is a four-method
 * contract and the derivation recipes for the three batch/score doors lived
 * only as prose in its docblocks, so every custom ranker hand-rolled all
 * four. The interface's own BC-break history is what that hand-rolling
 * costs: the batch door was once rank(), renamed to matchAll(), and the
 * score() promotion (finding sugar-fuzzy-033) is a declared break for
 * out-of-tree implementers — each prose recipe was re-implemented per
 * consumer and could drift from the shipped matchers it was copying. This
 * trait moves the recipe into code: a consuming class implements match()
 * alone, uses this trait, and the other three doors come out of the same
 * derivation {@see \SugarCraft\Fuzzy\Tests\Concerns\DerivesBatchingTest}
 * pins byte-exact against a hand-rolled full-surface twin and against both
 * shipped matchers' batch behavior.
 *
 * THE RANKING BARRIER, STATED (finding sugar-fuzzy-028, name-honesty leg):
 * matchAllGenerator() is NOT lazy. Ranking is a global property — the top
 * result is unknowable until every candidate has been scored — so the
 * derived generator drains and sorts the whole input before its first
 * yield, exactly like the shipped matchers'. The generator form exists for
 * streaming consumption of the ranked rows and for API symmetry, not for
 * per-candidate laziness; callers wanting true unranked streaming iterate
 * their own list and call match() directly.
 *
 * MINSCORE ALIGNMENT (studied at the seat): the derived matchAll() routes
 * every candidate through match(), and match() treats a non-positive score
 * as no match. At the default minScore of 1 that is IDENTICAL to both
 * shipped matchers' batch behavior (scores are integers, so >= 1 ≡ > 0) —
 * the equivalence is pinned, not invented. At minScore: 0 the derived door
 * still refuses non-positive scores, where a shipped fast path may surface
 * a zero-or-negative row under exotic injected weights (README "Note on
 * thresholds"): that asymmetry is a property of those matchers' batch
 * internals, not of this derivation, and is documented rather than
 * reproduced.
 *
 * Original SugarCraft work — no charmbracelet counterpart; sahilm/fuzzy
 * exports only the single-array Match() batch, with no ranker-extension
 * surface at all.
 */
trait DerivesBatching
{
    /**
     * The one door a consuming ranker must implement: score a single pair.
     *
     * Every derived door below calls it per candidate. Returning null for
     * an empty query or candidate (the {@see FuzzyMatcher::match()}
     * contract) is what makes the derived empty-batch legs hold.
     *
     * @param string $query     The search query (needle)
     * @param string $candidate The candidate string to score (haystack)
     * @return MatchResult|null MatchResult with score + indices, or null if no match
     */
    abstract public function match(string $query, string $candidate): ?MatchResult;

    /**
     * Score through the uniform door: exactly `match()?->score ?? 0`.
     *
     * This is the interface's stated contract
     * ({@see FuzzyMatcher::score()}) made code: a consuming ranker gets the
     * same value its match() would have returned, and 0 for every null —
     * the empty-query and empty-candidate legs included.
     *
     * @param string $query     The search query (needle)
     * @param string $candidate The candidate string to score (haystack)
     * @return int The match score (higher = better; 0 = no match)
     */
    public function score(string $query, string $candidate): int
    {
        return $this->match($query, $candidate)?->score ?? 0;
    }

    /**
     * Match-every-then-sort derivation of the batch door.
     *
     * One match() per candidate, rows kept when their score reaches
     * $minScore, ranked via {@see MatchResultSorter::sortAndSlice()} —
     * score descending, haystack ascending tiebreak, null or negative
     * limit unlimited. Array inputs carry each candidate's key onto its
     * row via {@see MatchResult::$candidateKey} (finding sugar-fuzzy-021);
     * non-array iterables yield null there, as their keys are
     * iterator-defined. An empty query derives to [] because match()
     * returns null for it.
     *
     * @param string           $query      The search query
     * @param iterable<string> $candidates candidate strings to score
     * @param int|null         $limit      Maximum number of results to return (`null` or a negative value = unlimited)
     * @param int              $minScore   Minimum score threshold (default 1; scores are integers so >= 1 ≡ > 0)
     * @return array<MatchResult> Ranked match results
     */
    public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
    {
        $isArray = is_array($candidates);
        $results = [];
        foreach ($candidates as $key => $candidate) {
            $result = $this->match($query, $candidate);
            if ($result === null || $result->score < $minScore) {
                continue;
            }
            if ($isArray) {
                // match() leaves candidateKey null, so the batch door
                // rebuilds the row through the constructor — the only door
                // that sets the field (finding sugar-fuzzy-021).
                $result = new MatchResult(
                    needle: $result->needle,
                    haystack: $result->haystack,
                    score: $result->score,
                    matchedIndices: $result->indices(),
                    candidateKey: $key,
                );
            }
            $results[] = $result;
        }

        return MatchResultSorter::sortAndSlice($results, $limit);
    }

    /**
     * Yield-from-matchAll derivation of the streaming door.
     *
     * Reuses matchAll() so the two paths cannot drift — the same
     * discipline the shipped matchers document at
     * {@see FuzzyMatcher::matchAllGenerator()}. THE BARRIER: every
     * candidate is scored and sorted before the first `yield` (see the
     * class docblock); output is identical to matchAll().
     *
     * @param string           $query      The search query
     * @param iterable<string> $candidates candidate strings to score
     * @param int|null         $limit      Maximum number of results to return (`null` or a negative value = unlimited)
     * @param int              $minScore   Minimum score threshold (default 1; scores are integers so >= 1 ≡ > 0)
     * @return \Generator<MatchResult> Yields MatchResult in ranked order
     */
    public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
    {
        foreach ($this->matchAll($query, $candidates, $limit, $minScore) as $result) {
            yield $result;
        }
    }
}
