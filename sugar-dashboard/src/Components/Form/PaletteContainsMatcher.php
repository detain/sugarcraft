<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Form;

use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\MatchResult;

/**
 * Plain case-insensitive CONTAINS ranker — the dashboard palette's documented
 * filter semantics (P3-12 Leg-2), expressed as the canonical
 * {@see FuzzyMatcher} contract so {@see \SugarCraft\QuickPick\QuickPick} can
 * drive the candidate walk.
 *
 * Every hit carries score 1: the engine re-sorts by score descending, then
 * corpus order ascending — so a flat score keeps the palette's stable
 * corpus-order output byte-for-byte. Position is reported in codepoints of
 * the ORIGINAL haystack (the MatchResult contract), and the empty-query
 * answer is null (sugar-fuzzy-007: matchers refuse to call '' a hit; the
 * palette engine guards the empty text before ever calling in).
 */
final class PaletteContainsMatcher implements FuzzyMatcher
{
    public function match(string $query, string $candidate): ?MatchResult
    {
        if ($query === '') {
            return null;
        }

        $position = \mb_strpos(
            \mb_strtolower($candidate, 'UTF-8'),
            \mb_strtolower($query, 'UTF-8'),
            0,
            'UTF-8',
        );

        if ($position === false) {
            return null;
        }

        return new MatchResult(
            needle: $query,
            haystack: $candidate,
            score: 1,
            matchedIndices: [$position],
        );
    }

    public function score(string $query, string $candidate): int
    {
        return $this->match($query, $candidate)?->score ?? 0;
    }

    public function matchAll(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): array
    {
        $hits = [];
        foreach ($this->matchAllGenerator($query, $candidates, $limit, $minScore) as $hit) {
            $hits[] = $hit;
        }
        return $hits;
    }

    public function matchAllGenerator(string $query, iterable $candidates, ?int $limit = null, int $minScore = 1): \Generator
    {
        $count = 0;
        foreach ($candidates as $candidate) {
            if ($limit !== null && $count >= $limit) {
                return;
            }
            $result = $this->match($query, (string) $candidate);
            if ($result === null || $result->score < $minScore) {
                continue;
            }
            yield $result;
            ++$count;
        }
    }
}
