<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy;

/**
 * Readonly result of a fuzzy match operation.
 *
 * @readonly
 */
final class MatchResult
{
    /**
     * @param string     $needle        The search query that was matched
     * @param string     $haystack      The candidate string that was matched
     * @param int        $score         Numeric score (higher = better match)
     * @param list<int>  $matchedIndices 0-based CODE-POINT indices into the ORIGINAL
     *                                   haystack (never the lowercased comparison space),
     *                                   each naming a char the query genuinely matched
     *                                   (the Smith-Waterman traceback omits mismatch
     *                                   diagonals from this list under exotic profiles
     *                                   whose mismatch penalty is non-negative)
     */
    public function __construct(
        public readonly string $needle,
        public readonly string $haystack,
        public readonly int $score,
        /**
         * @deprecated Read via {@see self::indices()} — one canonical accessor
         *     spelling for the same list (finding sugar-fuzzy-034, house
         *     bare-accessor convention). The property itself STAYS public
         *     readonly: MatchResult is constructed positionally inside the
         *     matchers and external code already reads it; only the
         *     doc-surface spelling changes, no BC break.
         * @var list<int> 0-based CODE-POINT indices into the ORIGINAL haystack
         */
        public readonly array $matchedIndices,
        /**
         * Finding sugar-fuzzy-021: the KEY the candidate had in a batch input.
         * `matchAll()`/`matchAllGenerator()` carry it from ARRAY inputs (a list
         * gives 0..n-1; a hash map gives its own keys — the one field that
         * disambiguates two candidates with identical text); every other route
         * — single-pair `match()`/`score()`, non-array iterables whose keys are
         * iterator-defined, and construction outside the matchers — leaves it
         * null. App-side stores can therefore resolve a hit back to its record
         * without rebuilding a haystack→key map.
         */
        public readonly int|string|null $candidateKey = null,
    ) {}

    /**
     * The zero-score, zero-indices result for a candidate that matched nothing.
     *
     * Finding sugar-fuzzy-010: the empty-query contract (match()/matchAll()
     * refuse an empty query — PARITY-verified upstream-nil behavior, UNTOUCHED
     * here) left consumers hand-writing the passthrough: README told them to,
     * and four candy-code sites each rebuilt
     * `new MatchResult($query, $label, 0, [])` positionally. This named
     * constructor collapses those bodies to one call. Pure ergonomics: the
     * polarity is pinned (isEmpty() true, isMatched() false) and
     * candidateKey stays null exactly as for every construction outside the
     * matchers.
     */
    public static function noMatch(string $needle, string $haystack): self
    {
        return new self($needle, $haystack, 0, []);
    }

    /**
     * Whether the match is empty (no characters matched).
     */
    public function isEmpty(): bool
    {
        return $this->matchedIndices === [];
    }

    /**
     * Whether this result represents a valid match (score > 0).
     */
    public function isMatched(): bool
    {
        return $this->score > 0;
    }

    /**
     * @return list<int> 0-based CODE-POINT indices into the ORIGINAL haystack
     *                   (never the lowercased comparison space) — same wording
     *                   as the ctor's `$matchedIndices` contract above; this is
     *                   the canonical accessor (finding sugar-fuzzy-031, house
     *                   bare-accessor convention; the property carries a
     *                   @deprecated doc-surface pointer only).
     */
    public function indices(): array
    {
        return $this->matchedIndices;
    }

    /**
     * A copy carrying a different haystack — the candidate text the indices
     * are offsets into (finding sugar-fuzzy-025: consumers rebuilt the whole
     * result positionally to swap one field; Renderer.php:7215 also read the
     * @deprecated property while doing it — the collapse route is
     * {@see self::indices()}).
     */
    public function withHaystack(string $haystack): self
    {
        return $this->mutate(haystack: $haystack);
    }

    /**
     * A copy carrying a different index list, same CODE-POINT contract as the
     * ctor's `$matchedIndices` (the canonical-spelling source for the value
     * this replaces is {@see self::indices()}).
     *
     * @param list<int> $matchedIndices
     */
    public function withIndices(array $matchedIndices): self
    {
        return $this->mutate(matchedIndices: $matchedIndices);
    }

    /** A copy carrying a different score (higher = better match). */
    public function withScore(int $score): self
    {
        return $this->mutate(score: $score);
    }

    /**
     * The one private builder every with*() routes through (AGENTS.md
     * "Immutable + fluent"; the compliant sibling is ScoringProfile::mutate —
     * five positional fields, below the >=7 Concerns\Mutable threshold).
     * Named forwarding with ?? fallbacks keeps the untouched fields the
     * single source of their current values; the @deprecated $matchedIndices
     * property STAYS public readonly (removal is BC, not this era) and is
     * rebuilt through the ctor, so every with*() returns a NEW instance.
     */
    private function mutate(
        ?string $haystack = null,
        ?int $score = null,
        /** @param list<int>|null $matchedIndices */
        ?array $matchedIndices = null,
    ): self {
        return new self(
            $this->needle,
            $haystack ?? $this->haystack,
            $score ?? $this->score,
            $matchedIndices ?? $this->matchedIndices,
            $this->candidateKey,
        );
    }
}
