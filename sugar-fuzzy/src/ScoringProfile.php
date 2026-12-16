<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy;

/**
 * Scoring constants for the Smith-Waterman fuzzy matcher.
 *
 * Immutable value object tuning the local-alignment scoring parameters, so a
 * single matcher class can serve strict, default, and lenient matching modes
 * without duplicating the algorithm.
 *
 * The {@see self::canonical()} values are the canonical SugarCraft scores and are
 * bit-equivalent to the historical hard-coded constants in
 * `SugarCraft\Forms\Fuzzy\FuzzyMatcher` and `SugarCraft\TreeList\FuzzyMatch`
 * for ASCII input, so passing the default profile (or none) preserves existing
 * matcher output byte-for-byte there. The documented deviations are the legacy
 * negative empty-candidate score (kept only by the forms shim; this library
 * returns 0) and CharFold's intentional per-codepoint folds (U+0130, final
 * sigma), which replace the old whole-string fold that desynced match indices.
 *
 * Accepted weights: the constructor takes any five integers, with no shape
 * guard (finding sugar-fuzzy-009 — document-and-characterize is this step's
 * default arm; a fail-fast ctor `InvalidArgumentException` on the unsound
 * combination is the held Phase-5 alternative, and the empty-hit pin in
 * `ScoringProfileTest` is what reddens if the owner later rules it). The
 * matcher self-defends around most unsound shapes —
 * `SmithWatermanMatcher::ceilingPruneIsSound()` skips the early-exit prune
 * and `noMatchMeansZero()` skips the shared-char pre-screen whenever the
 * step signs break their bounds — but ONE interaction is accepted rather
 * than defended: a POSITIVE `gapOpen` turns gap steps into score producers,
 * while the traceback emits `matchedIndices` only for genuine diagonal
 * matches. The result is the EMPTY-HIT shape: `score > 0` with
 * `matchedIndices === []`, i.e. {@see MatchResult::isMatched()} true while
 * {@see MatchResult::isEmpty()} is true — a "hit" that highlights nothing.
 * Measured: profile (matchScore 1, mismatchPenalty 0, gapOpen 5, gapExtend 1,
 * adjacentBonus 0) on query `a` vs candidate `bc` returns score 6 with zero
 * indices; the same pair under every shipped preset returns no result at
 * all. Callers who build exotic weights must therefore gate highlighting on
 * `matchedIndices !== []` (or `!isEmpty()`), never on `isMatched()` alone —
 * or keep `gapOpen <= 0`, which canonical/strict/lenient all do.
 *
 * This class is the scoring SSOT for the ecosystem: `SugarCraft\TreeList\ScoringProfile`
 * is now a `class_alias` to it, and the deprecated
 * `SugarCraft\Forms\Fuzzy\FuzzyMatcher` shim delegates to
 * {@see \SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher}, which defaults here.
 */
final class ScoringProfile
{
    /**
     * @param int $matchScore      Reward for a matched character pair (diagonal)
     * @param int $mismatchPenalty Penalty for a mismatched character pair
     * @param int $gapOpen         Penalty for opening an alignment gap
     * @param int $gapExtend       Penalty for extending an existing gap
     * @param int $adjacentBonus   Extra reward when the previous pair also matched (consecutive run)
     */
    public function __construct(
        public readonly int $matchScore = 3,
        public readonly int $mismatchPenalty = -3,
        public readonly int $gapOpen = -5,
        public readonly int $gapExtend = -1,
        public readonly int $adjacentBonus = 5,
    ) {}

    /**
     * Root factory (repo convention). Equivalent to the constructor.
     *
     * Forwards ALL arguments — positional or named — so the constructor's
     * promoted defaults stay the single source of the canonical profile;
     * re-listing them here would let the two literal sets silently fork.
     * Wrong arity or types fail in the constructor with a TypeError.
     */
    public static function new(mixed ...$arguments): self
    {
        return new self(...$arguments);
    }

    /**
     * Canonical SugarCraft scores. Bit-equivalent to the pre-SSOT hard-coded
     * constants — the SmithWatermanMatcher default profile. A named preset
     * alongside {@see self::strict()} / {@see self::lenient()}.
     */
    public static function canonical(): self
    {
        return new self();
    }

    /** Tighter matching — higher rewards, harsher penalties. */
    public static function strict(): self
    {
        return new self(
            matchScore: 4,
            mismatchPenalty: -4,
            gapOpen: -6,
            gapExtend: -2,
            adjacentBonus: 6,
        );
    }

    /** Lenient matching — lower rewards, gentler penalties. */
    public static function lenient(): self
    {
        return new self(
            matchScore: 2,
            mismatchPenalty: -2,
            gapOpen: -3,
            gapExtend: -1,
            adjacentBonus: 3,
        );
    }

    public function withMatchScore(int $matchScore): self
    {
        return $this->mutate(matchScore: $matchScore);
    }

    public function withMismatchPenalty(int $mismatchPenalty): self
    {
        return $this->mutate(mismatchPenalty: $mismatchPenalty);
    }

    public function withGapOpen(int $gapOpen): self
    {
        return $this->mutate(gapOpen: $gapOpen);
    }

    public function withGapExtend(int $gapExtend): self
    {
        return $this->mutate(gapExtend: $gapExtend);
    }

    public function withAdjacentBonus(int $adjacentBonus): self
    {
        return $this->mutate(adjacentBonus: $adjacentBonus);
    }

    /**
     * The one private builder every with*() routes through (AGENTS.md
     * "Immutable + fluent"; the compliant sibling is SahilmScoring::mutate).
     * Named forwarding with ?? fallbacks keeps the constructor defaults the
     * single source of the canonical set — five positional new self(...)
     * re-listings here were exactly the silent-fork hazard this class's own
     * new() docblock warns about (finding sugar-fuzzy-017, CONV-002).
     * Zero API change.
     */
    private function mutate(
        ?int $matchScore = null,
        ?int $mismatchPenalty = null,
        ?int $gapOpen = null,
        ?int $gapExtend = null,
        ?int $adjacentBonus = null,
    ): self {
        return new self(
            $matchScore ?? $this->matchScore,
            $mismatchPenalty ?? $this->mismatchPenalty,
            $gapOpen ?? $this->gapOpen,
            $gapExtend ?? $this->gapExtend,
            $adjacentBonus ?? $this->adjacentBonus,
        );
    }
}
