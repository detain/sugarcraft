<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy;

/**
 * Scoring weights for the sahilm/fuzzy-style {@see \SugarCraft\Fuzzy\Matcher\SahilmMatcher}.
 *
 * Immutable value object — the Sahilm counterpart of {@see ScoringProfile}.
 * The {@see self::canonical()} values (also the constructor defaults) are the
 * constants the matcher always used, so passing none, or the canonical
 * weights, preserves existing output byte-for-byte.
 *
 * Bonus family inventory (finding sugar-fuzzy-005): first-char, separator and
 * camelCase mirror families sahilm/fuzzy has, but the adjacent-match leg is
 * FLAT here — one consecutiveBonus per matched char after the first — where
 * upstream compounds the run (fuzzy.go:272-277: 5, 15, 35 for runs of 1/2/3;
 * the port scores 'a'/'ab'/'abc' @ 'abc' at 17/24/31, a constant +7 delta).
 * Two terms are PORT-INVENTED with no upstream counterpart: the matchScore:1
 * per-character floor and lowerCaseBonus keyed on the CANDIDATE's case. The
 * camelCase predicate is also inverted vs upstream (finding sugar-fuzzy-004;
 * see the compute() site in SahilmMatcher). The canonical VALUES are this
 * port's historical constants, which the characterization suites pin; the
 * README inventory leg routes to sugar-fuzzy-STEP-18.
 *
 * Accepted weights: like {@see ScoringProfile}, the constructor takes any six
 * integers unguarded (finding sugar-fuzzy-009). The EMPTY-HIT shape named
 * there — `score > 0` with `matchedIndices === []`, `isMatched()` true while
 * `isEmpty()` true — CANNOT arise from these weights: SahilmMatcher adds to
 * the score and appends the matched index in the SAME per-matched-char
 * branch, so every positive score names at least one char, and `match()`
 * turns a non-positive score into null. Negative or zero weights therefore
 * drop candidates to null (score 0) instead of producing a hit that
 * highlights nothing — pinned by `SahilmScoringTest`.
 */
final class SahilmScoring
{
    /**
     * @param int $matchScore       Base reward for every matched character
     * @param int $consecutiveBonus Extra reward when the previous candidate char also matched
     * @param int $separatorBonus   Extra reward for a match right after a separator (`_ - space . / \ :`)
     * @param int $camelBonus       Extra reward for a lowercase match right after an uppercase char
     * @param int $firstCharBonus   Extra reward for matching the candidate's first character
     * @param int $lowerCaseBonus   Extra reward when the matched candidate char is lowercase
     */
    public function __construct(
        public readonly int $matchScore = 1,
        public readonly int $consecutiveBonus = 5,
        public readonly int $separatorBonus = 10,
        public readonly int $camelBonus = 10,
        public readonly int $firstCharBonus = 15,
        public readonly int $lowerCaseBonus = 1,
    ) {}

    /**
     * Root factory (repo convention). Forwards every argument, positional or
     * named, so the constructor defaults stay the single source of the
     * canonical weights.
     */
    public static function new(mixed ...$arguments): self
    {
        return new self(...$arguments);
    }

    /**
     * This port's historical weights — the SahilmMatcher default.
     *
     * The bonus SHAPE follows sahilm/fuzzy; the VALUES are the constants this
     * matcher has always shipped (upstream's numbers were never verified from
     * here — do not read this as attributing them to the Go library). The
     * characterization suites pin them.
     */
    public static function canonical(): self
    {
        return new self();
    }

    public function withMatchScore(int $matchScore): self
    {
        return $this->mutate(matchScore: $matchScore);
    }

    public function withConsecutiveBonus(int $consecutiveBonus): self
    {
        return $this->mutate(consecutiveBonus: $consecutiveBonus);
    }

    public function withSeparatorBonus(int $separatorBonus): self
    {
        return $this->mutate(separatorBonus: $separatorBonus);
    }

    public function withCamelBonus(int $camelBonus): self
    {
        return $this->mutate(camelBonus: $camelBonus);
    }

    public function withFirstCharBonus(int $firstCharBonus): self
    {
        return $this->mutate(firstCharBonus: $firstCharBonus);
    }

    public function withLowerCaseBonus(int $lowerCaseBonus): self
    {
        return $this->mutate(lowerCaseBonus: $lowerCaseBonus);
    }

    private function mutate(
        ?int $matchScore = null,
        ?int $consecutiveBonus = null,
        ?int $separatorBonus = null,
        ?int $camelBonus = null,
        ?int $firstCharBonus = null,
        ?int $lowerCaseBonus = null,
    ): self {
        return new self(
            $matchScore ?? $this->matchScore,
            $consecutiveBonus ?? $this->consecutiveBonus,
            $separatorBonus ?? $this->separatorBonus,
            $camelBonus ?? $this->camelBonus,
            $firstCharBonus ?? $this->firstCharBonus,
            $lowerCaseBonus ?? $this->lowerCaseBonus,
        );
    }
}
