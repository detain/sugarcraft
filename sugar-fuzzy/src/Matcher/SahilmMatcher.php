<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Matcher;

use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\MatchResultSorter;
use SugarCraft\Fuzzy\SahilmScoring;

/**
 * Sahilm/fuzzy-style fuzzy matcher.
 *
 * Ports the Go fuzzy matching algorithm used by charmbracelet/gum filter.
 * Features: separator bonus, camelCase bonus, first-character bonus, lower-case
 * bonus, consecutive match bonus.
 *
 * BONUS FAMILY INVENTORY (finding sugar-fuzzy-005): the five features above
 * are not all upstream's. First-char, separator and camelCase bonuses mirror
 * bonus families sahilm/fuzzy has (the camelCase PREDICATE is inverted here —
 * see the compute() site and finding sugar-fuzzy-004); the consecutive-match
 * bonus is FLAT in this port, where upstream compounds the run
 * (fuzzy.go:272-277: 5, 15, 35 for runs of 1/2/3, while the port scores
 * 'a'/'ab'/'abc' @ 'abc' at 17/24/31 — a constant +7 delta). Two families are
 * PORT-INVENTED with no upstream counterpart: the matchScore:1 per-character
 * floor and lowerCaseBonus keyed on the CANDIDATE's case.
 * {@see \SugarCraft\Fuzzy\SahilmScoring} carries the same inventory at the
 * weights seat; the README inventory leg routes to sugar-fuzzy-STEP-18.
 *
 * Greedy first-occurrence matching — advances on the first occurrence of each
 * query char and never backtracks; a scattered early alignment is preferred
 * over a later contiguous run. This DIVERGES from sahilm/fuzzy: upstream
 * peeks ahead for the best-scoring occurrence of each query char
 * (fuzzy.go:212-229) while this port pins the FIRST occurrence
 * unconditionally. Measured witness: match('tk', 'The Black Knight') scores
 * 18 with indices [0,8] — the k of "Black", not the k of "Knight" that
 * upstream's lookahead would select. Callers expecting gum/fzf-style hit
 * sets get different selections (finding sugar-fuzzy-001); the
 * lookahead-vs-greedy ruling rides the Phase-5 decision, and
 * {@see \SugarCraft\Fuzzy\Tests\SahilmMatcherTest} pins the witness byte-exact
 * so a future lookahead implementation reddens it loudly.
 *
 * The bonus weights are tunable through an injected {@see SahilmScoring}; the
 * canonical weights (the default) reproduce the historical fixed constants.
 *
 * @see https://github.com/sahilm/fuzzy
 * @implements FuzzyMatcher
 */
final class SahilmMatcher implements FuzzyMatcher
{
    /**
     * Separator roster of record — the isset index mirror is
     * {@see self::SEPARATOR_LOOKUP}; keep the two in sync.
     *
     * Upstream sahilm/fuzzy knows only '-', '_', '.', '/', '\\', and ' '.
     * This port DELIBERATELY ADDS ':' as a superset (finding
     * sugar-fuzzy-018): the `ssh:config` candidate earns separatorBonus
     * precisely because of that extra entry. Dropping ':' would be a live
     * ranking change for path-like strings (the shapes candy-code's
     * MentionIndex and SessionPicker feed the matcher) — a BC call reserved
     * to the owner and NOT taken here, so the roster stays as shipped and
     * the divergence stays labeled rather than silently inherited.
     */
    private const SEPARATOR_CHARS = ['_', '-', ' ', '.', '/', '\\', ':'];

    /**
     * Flipped {@see self::SEPARATOR_CHARS} for O(1) isset lookup (finding
     * sugar-fuzzy-018: the in_array scan linearly walked 7 strings per
     * matched char). Keep the two constants in sync — the list is the
     * roster of record, the map is its index.
     */
    private const SEPARATOR_LOOKUP = [
        '_' => true, '-' => true, ' ' => true, '.' => true,
        '/' => true, '\\' => true, ':' => true,
    ];

    private readonly bool $caseSensitive;

    private readonly SahilmScoring $scoring;

    /**
     * @param bool $caseSensitive When false (default), matching is case-insensitive but
     *                            bonuses (separator, camelCase, first-char, lower-case) are
     *                            still computed from the ORIGINAL character case in the
     *                            candidate — never the folded comparison text, and never
     *                            the query's case (README "Case sensitivity"). The old
     *                            tail sentence claimed this "matches the behavior of
     *                            sahilm/fuzzy: bonuses reflect what the user actually
     *                            typed" — mislabel retired (finding sugar-fuzzy-020): the
     *                            mechanism keys on the CANDIDATE's case, not what the
     *                            user typed, and upstream's camelCase predicate differs
     *                            from this port's anyway (finding sugar-fuzzy-004).
     * @param SahilmScoring|null $scoring Bonus weights (default: {@see SahilmScoring::canonical()})
     */
    public function __construct(bool $caseSensitive = false, ?SahilmScoring $scoring = null)
    {
        $this->caseSensitive = $caseSensitive;
        $this->scoring = $scoring ?? SahilmScoring::canonical();
    }

    /**
     * Named constructor (repo convention); same options as the constructor.
     */
    public static function new(bool $caseSensitive = false, ?SahilmScoring $scoring = null): self
    {
        return new self($caseSensitive, $scoring);
    }

    /** Whether matching compares the original case. */
    public function caseSensitive(): bool
    {
        return $this->caseSensitive;
    }

    /** The bonus weights in effect. */
    public function scoring(): SahilmScoring
    {
        return $this->scoring;
    }

    /**
     * Copy of this matcher with case sensitivity switched (finding
     * sugar-fuzzy-022: tuning a matcher meant rebuilding it).
     */
    public function withCaseSensitive(bool $caseSensitive = true): self
    {
        return $this->mutate(caseSensitive: $caseSensitive);
    }

    /**
     * Copy of this matcher using $scoring for the bonus weights.
     */
    public function withScoring(SahilmScoring $scoring): self
    {
        return $this->mutate(scoring: $scoring);
    }

    /**
     * The single copy-and-replace door for the fluent `with*()` family.
     *
     * A null slot means "inherit". The constructor resolves a null scoring to
     * canonical, so mutate passes the (already-resolved) current one through.
     */
    private function mutate(
        ?bool $caseSensitive = null,
        ?SahilmScoring $scoring = null,
    ): self {
        return new self(
            $caseSensitive ?? $this->caseSensitive,
            $scoring ?? $this->scoring,
        );
    }

    /**
     * Match a single candidate against the query.
     *
     * @param string $query     The search query (needle)
     * @param string $candidate The candidate string to score (haystack)
     * @return MatchResult|null MatchResult with score + indices, or null if no match
     */
    public function match(string $query, string $candidate): ?MatchResult
    {
        if ($query === '' || $candidate === '') {
            return null;
        }

        $result = $this->compute($query, $candidate);
        if ($result === null || $result->score <= 0) {
            return null;
        }

        return $result;
    }

    /**
     * Score a candidate through the interface door (finding sugar-fuzzy-033).
     *
     * The Sahilm algorithm is a single linear pass with no separate
     * traceback half to skip, so this is exactly
     * `match($query, $candidate)?->score ?? 0` — the value, not a cheaper
     * route; callers reaching through FuzzyMatcher get one uniform door.
     *
     * @param string $query     The search query (needle)
     * @param string $candidate The candidate string to score (haystack)
     * @return int The match score (higher = better; 0 = no match)
     */
    public function score(string $query, string $candidate): int
    {
        $result = ($query === '' || $candidate === '') ? null : $this->compute($query, $candidate);

        // Same door match() closes: a non-positive score (possible under exotic
        // injected scoring) is NOT a match, so it must not leak through here.
        return ($result !== null && $result->score > 0) ? $result->score : 0;
    }

    /**
     * Match a query against an iterable of candidates, returning ranked results.
     *
     * @param string    $query      The search query
     * @param iterable<string> $candidates Candidate strings to score
     * @param int|null  $limit      Maximum number of results to return (null = unlimited)
     * @param int       $minScore   Minimum score threshold (default 1; scores are integers so >= 1 ≡ > 0)
     * @return array<MatchResult> Ranked match results
     */
    public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
    {
        // Batch-invariant query work resolved ONCE (finding sugar-fuzzy-020:
        // the comparison split was rebuilt per candidate). A null covers the
        // empty query — every candidate would fail — so the batch is empty.
        $preparedQuery = $this->prepareQuery($query);
        if ($preparedQuery === null) {
            return [];
        }

        // Array inputs carry each candidate's key onto its result via
        // MatchResult::$candidateKey (finding sugar-fuzzy-021); non-array
        // iterables get null there.
        $isArray = is_array($candidates);
        $results = [];
        foreach ($candidates as $key => $candidate) {
            $result = $this->compute($query, $candidate, $preparedQuery, $isArray ? $key : null);
            if ($result !== null && $result->score >= $minScore) {
                $results[] = $result;
            }
        }

        return MatchResultSorter::sortAndSlice($results, $limit);
    }

    /**
     * Match a query against an iterable of candidates, yielding ranked results.
     *
     * LAZINESS LIMITATION: ranking is a global property, so this drains and
     * sorts the whole input before the first `yield` (see
     * {@see SmithWatermanMatcher::matchAllGenerator()} for the full story).
     * Output is identical to {@see self::matchAll()}.
     *
     * @param string    $query      The search query
     * @param iterable<string> $candidates Candidate strings to score
     * @param int|null  $limit      Maximum number of results to return (null = unlimited)
     * @param int       $minScore   Minimum score threshold (default 1; scores are integers so >= 1 ≡ > 0)
     * @return \Generator<MatchResult> Yields MatchResult in ranked order
     */
    public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
    {
        // Ranking barrier: reuse matchAll so the two paths cannot drift
        // (same discipline as SmithWatermanMatcher::matchAllGenerator()).
        foreach ($this->matchAll($query, $candidates, $limit, $minScore) as $result) {
            yield $result;
        }
    }

    /**
     * Query-side preparation, hoisted out of the per-candidate loop (finding
     * sugar-fuzzy-020).
     *
     * Per-char folded split, 1:1 with the ORIGINAL code points. Lowercasing
     * the whole string first would expand U+0130 (İ → i + U+0307), shifting
     * every later index and mis-addressing the $cOrig bonus reads in
     * {@see self::compute()}. Case-sensitive mode compares original chars
     * directly.
     *
     * @return array{0: list<string>, 1: int}|null [comparison chars, query length];
     *                                             null for an empty query
     */
    private function prepareQuery(string $query): ?array
    {
        $queryLen = mb_strlen($query, 'UTF-8');
        if ($queryLen === 0) {
            return null;
        }

        $qLow = $this->caseSensitive ? mb_str_split($query, 1, 'UTF-8') : CharFold::foldSplit($query);

        return [$qLow, $queryLen];
    }

    /**
     * Compute match result with matched indices.
     *
     * @param array{0: list<string>, 1: int}|null $preparedQuery Batch-resolved query side
     *                                                           ({@see self::prepareQuery()});
     *                                                           resolved inline for single-pair callers
     * @param int|string|null $candidateKey Batch input key to carry onto the
     *                                      result (finding sugar-fuzzy-021); null for single-pair routes
     */
    private function compute(string $query, string $candidate, ?array $preparedQuery = null, int|string|null $candidateKey = null): ?MatchResult
    {
        $preparedQuery ??= $this->prepareQuery($query);
        if ($preparedQuery === null) {
            return null;
        }
        [$qLow, $queryLen] = $preparedQuery;

        $candidateLen = mb_strlen($candidate, 'UTF-8');
        if ($candidateLen === 0) {
            return null;
        }

        // The candidate is split ONCE (finding sugar-fuzzy-041: it was
        // mb_str_split twice — once for the comparison side, once for $cOrig).
        // Case-sensitive mode needs the original chars for both, so the two
        // slots alias the single list; both are read-only from here on.
        $cOrig = mb_str_split($candidate, 1, 'UTF-8');
        $cLow = $this->caseSensitive ? $cOrig : CharFold::foldSplit($candidate);

        $indices = [];
        $score = 0;
        $queryIdx = 0;
        $candidateIdx = 0;
        $prevMatch = false;
        $prevCharLower = '';

        while ($queryIdx < $queryLen && $candidateIdx < $candidateLen) {
            $queryChar = $qLow[$queryIdx];
            $candidateChar = $cLow[$candidateIdx];

            if ($queryChar === $candidateChar) {
                $charScore = $this->scoring->matchScore;

                // First character match bonus
                if ($candidateIdx === 0) {
                    $charScore += $this->scoring->firstCharBonus;
                }

                // Consecutive match bonus
                if ($prevMatch === true) {
                    $charScore += $this->scoring->consecutiveBonus;
                }

                // Check for separator bonus (match after separator char)
                if ($prevCharLower !== '') {
                    if (isset(self::SEPARATOR_LOOKUP[$prevCharLower])) {
                        $charScore += $this->scoring->separatorBonus;
                    }
                    // CamelCase bonus — DIVERGENT predicate (finding
                    // sugar-fuzzy-004): fires when the MATCHED char is
                    // lowercase and the previous CANDIDATE char is uppercase,
                    // so the bonus lands on the lowercase tail of a hump
                    // (measured: 'ar' @ 'fooBar' scores 19 with indices
                    // [4,5] — the +10 rides the 'a' at index 4). Upstream
                    // rewards matching the UPPERCASE head itself
                    // (fuzzy.go:180). Stated, not flipped: the inversion is
                    // pinned byte-exact by
                    // SahilmMatcherTest::testCamelCaseInversionPinnedNotFlipped
                    // and its camel-zero control; the flip is the Phase-5
                    // fidelity option and would redden that pin loudly.
                    $candidateCharOrig = $cOrig[$candidateIdx];
                    $prevCandidateCharOrig = $cOrig[$candidateIdx - 1];
                    if ($this->isLowerCase($candidateCharOrig) && $this->isUpperCase($prevCandidateCharOrig)) {
                        $charScore += $this->scoring->camelBonus;
                    }
                }

                // Lower case bonus
                if ($this->isLowerCase($cOrig[$candidateIdx])) {
                    $charScore += $this->scoring->lowerCaseBonus;
                }

                $score += $charScore;
                $indices[] = $candidateIdx;

                $prevMatch = true;
                $queryIdx++;
            } else {
                $prevMatch = false;
            }

            $prevCharLower = $candidateChar;
            $candidateIdx++;
        }

        // Did we match all query characters?
        if ($queryIdx !== $queryLen) {
            return null;
        }

        return new MatchResult(
            needle: $query,
            haystack: $candidate,
            score: $score,
            matchedIndices: $indices,
            candidateKey: $candidateKey,
        );
    }

    private function isLowerCase(string $char): bool
    {
        // FUZZY-18 ASCII fast path (finding sugar-fuzzy-018): single-byte
        // chars classify from ord() — identical verdicts to the mb
        // round-trip below (a-z lower; every other ASCII byte is not,
        // matching 'equals lower AND differs from upper'), at O(1).
        if (strlen($char) === 1) {
            $o = ord($char);
            if ($o < 0x80) {
                return $o >= 0x61 && $o <= 0x7A;
            }
        }
        // Round-trip: lowercase iff it equals mb_strtolower($char) and differs from
        // mb_strtoupper($char) (second clause excludes case-less chars like digits/CJK).
        return $char === mb_strtolower($char, 'UTF-8')
            && $char !== mb_strtoupper($char, 'UTF-8');
    }

    private function isUpperCase(string $char): bool
    {
        if (strlen($char) === 1) {
            $o = ord($char);
            if ($o < 0x80) {
                return $o >= 0x41 && $o <= 0x5A;
            }
        }
        return $char === mb_strtoupper($char, 'UTF-8')
            && $char !== mb_strtolower($char, 'UTF-8');
    }
}
