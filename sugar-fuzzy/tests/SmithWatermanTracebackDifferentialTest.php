<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SugarCraft\Fuzzy\Matcher\CharFold;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\ScoringProfile;

/**
 * Differential pin for the two-row buffer reuse in align()/alignFullQuery().
 *
 * The production matchers keep only two score rows and one trace byte per
 * cell, filled by offset into swapped buffers. That shape is decision-
 * identical to an alignment that materializes the whole matrix and re-derives
 * every traceback move from the scores themselves — which is exactly what
 * this test asserts, over a deterministic pseudorandom corpus and every
 * profile the public ScoringProfile vocabulary reaches (canonical, strict,
 * lenient, and crafted edges: zero penalties, zero adjacency, a non-positive
 * mismatch that lets a bare diagonal win, and a positive-mismatch shape where
 * the documented index contract is "only genuine equalities are emitted").
 *
 * The reference recomputes the argmax at every step instead of reading the
 * stored origin bytes, so an off-by-one in the row swap, a mis-offset trace
 * column, or a buffer slot that survived from an earlier row changes the
 * reference's answer before it can change production's — the pair diverges
 * loudly. Peak selection (first maximum, row-major, strict >) and tie-break
 * (diagonal over column-step over row-step) are part of the pinned contract:
 * they are what keeps the outputs bit-equivalent to the historical
 * full-matrix implementation, so the reference mirrors them exactly.
 */
#[CoversClass(SmithWatermanMatcher::class)]
final class SmithWatermanTracebackDifferentialTest extends TestCase
{
    private const MAX_LEN = 10;

    #[Test]
    public function testPlainModeMatchesTheFullMatrixReferenceOnPseudorandomPairs(): void
    {
        foreach (self::profiles() as $label => $profile) {
            $matcher = new SmithWatermanMatcher($profile, maxQueryLength: self::MAX_LEN * 4, maxCandidateLength: self::MAX_LEN * 4);
            foreach (self::corpus() as [$query, $candidate]) {
                $expected = self::referenceMatch($query, $candidate, $profile, requireFullQuery: false);

                $result = $matcher->match($query, $candidate);
                $expectedScore = $expected === null ? 0 : $expected[0];

                self::assertSame(
                    $expectedScore,
                    $matcher->score($query, $candidate),
                    "score() diverged from the full-matrix reference ({$label}) for query '{$query}' candidate '{$candidate}'"
                );

                if ($expected === null) {
                    self::assertNull($result, "match() diverged ({$label}) for query '{$query}' candidate '{$candidate}'");
                    continue;
                }

                self::assertNotNull($result, "match() diverged ({$label}) for query '{$query}' candidate '{$candidate}'");
                self::assertSame($expected[0], $result->score, "score mismatch ({$label}) for '{$query}'/'{$candidate}'");
                self::assertSame($expected[1], $result->matchedIndices, "indices mismatch ({$label}) for '{$query}'/'{$candidate}'");
            }
        }
    }

    #[Test]
    public function testFullQueryModeMatchesTheCoveringReferenceOnPseudorandomPairs(): void
    {
        foreach (self::profiles() as $label => $profile) {
            $matcher = new SmithWatermanMatcher($profile, maxQueryLength: self::MAX_LEN * 4, maxCandidateLength: self::MAX_LEN * 4, requireFullQuery: true);
            foreach (self::corpus() as [$query, $candidate]) {
                $expected = self::referenceMatch($query, $candidate, $profile, requireFullQuery: true);

                $result = $matcher->match($query, $candidate);

                if ($expected === null) {
                    self::assertNull($result, "full-query match() diverged ({$label}) for query '{$query}' candidate '{$candidate}'");
                    continue;
                }

                self::assertNotNull($result, "full-query match() diverged ({$label}) for query '{$query}' candidate '{$candidate}'");
                self::assertSame($expected[0], $result->score, "full-query score mismatch ({$label}) for '{$query}'/'{$candidate}'");
                self::assertSame($expected[1], $result->matchedIndices, "full-query indices mismatch ({$label}) for '{$query}'/'{$candidate}'");
            }
        }
    }

    #[Test]
    public function testConcreteOffByOneBoundariesMatchTheReference(): void
    {
        foreach (self::profiles() as $label => $profile) {
            $matcher = new SmithWatermanMatcher($profile, maxQueryLength: 64, maxCandidateLength: 64);
            $fullMatcher = new SmithWatermanMatcher($profile, maxQueryLength: 64, maxCandidateLength: 64, requireFullQuery: true);

            foreach (self::boundaryPairs() as [$query, $candidate]) {
                foreach ([false, true] as $requireFullQuery) {
                    $expected = self::referenceMatch($query, $candidate, $profile, $requireFullQuery);
                    $active = $requireFullQuery ? $fullMatcher : $matcher;
                    $result = $active->match($query, $candidate);

                    if ($expected === null) {
                        self::assertNull($result, "boundary ({$label}, full-query=" . ($requireFullQuery ? 'y' : 'n') . ") diverged for '{$query}'/'{$candidate}'");
                        continue;
                    }

                    self::assertNotNull($result, "boundary ({$label}, full-query=" . ($requireFullQuery ? 'y' : 'n') . ") diverged for '{$query}'/'{$candidate}'");
                    self::assertSame($expected[0], $result->score, "boundary score ({$label}) diverged for '{$query}'/'{$candidate}'");
                    self::assertSame($expected[1], $result->matchedIndices, "boundary indices ({$label}) diverged for '{$query}'/'{$candidate}'");
                }
            }
        }
    }

    #[Test]
    public function testBufferReuseAcrossASequenceStaysIdenticalToFreshMatchers(): void
    {
        // A swapped-buffer bug that only corrupts the SECOND alignment (stale
        // slots from the first run) is invisible to one-shot calls: drive each
        // corpus pair twice through the SAME matcher instance and compare
        // against a fresh reference answer every time.
        $matcher = new SmithWatermanMatcher();
        foreach (self::corpus() as [$query, $candidate]) {
            $expected = self::referenceMatch($query, $candidate, ScoringProfile::canonical(), false);
            $first = $matcher->match($query, $candidate);
            $second = $matcher->match($query, $candidate);

            self::assertSame(
                $first?->matchedIndices,
                $second?->matchedIndices,
                "repeat alignment on the same matcher diverged for '{$query}'/'{$candidate}'"
            );
            self::assertSame(
                $first?->score,
                $second?->score,
                "repeat score on the same matcher diverged for '{$query}'/'{$candidate}'"
            );

            if ($expected === null) {
                self::assertNull($first);
                continue;
            }

            self::assertNotNull($first);
            self::assertSame($expected[0], $first->score);
            self::assertSame($expected[1], $first->matchedIndices);
        }
    }

    /**
     * @return array<string, ScoringProfile>
     */
    private static function profiles(): array
    {
        return [
            'canonical' => ScoringProfile::canonical(),
            'strict' => ScoringProfile::strict(),
            'lenient' => ScoringProfile::lenient(),
            'zero-penalties' => new ScoringProfile(3, 0, 0, 0, 5),
            'zero-adjacency' => new ScoringProfile(3, -3, -5, -1, 0),
            'positive-mismatch' => new ScoringProfile(3, 3, -5, -1, 0),
            'extend-only-gaps' => new ScoringProfile(3, -3, 0, -1, 5),
        ];
    }

    /**
     * Deterministic linear-congruential corpus (own state — the global mt_rand
     * must not be reseeded from a test).
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function corpus(): array
    {
        $pairs = [];
        $state = 20261209;

        $next = static function (int $bound) use (&$state): int {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;

            return $state % $bound;
        };

        for ($n = 0; $n < 160; $n++) {
            $queryLen = 1 + $next(self::MAX_LEN - 1);
            $candidateLen = $next(self::MAX_LEN + 1);
            $alphabet = $n % 3 === 0 ? 'ab' : ($n % 3 === 1 ? 'abc' : 'abcd');
            $pairs[] = [
                self::word($queryLen, $alphabet, $next),
                self::word($candidateLen, $alphabet, $next),
            ];
        }

        return $pairs;
    }

    /**
     * @param callable(int): int $next
     */
    private static function word(int $len, string $alphabet, callable $next): string
    {
        $word = '';
        for ($i = 0; $i < $len; $i++) {
            $word .= $alphabet[$next(strlen($alphabet))];
        }

        return $word;
    }

    /**
     * Hand-picked boundaries: peak in column 1, peak in the last column,
     * ties across rows, whole-query-as-subsequence spreads, and the shapes
     * the pre-screens and score floors argue about.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function boundaryPairs(): array
    {
        return [
            ['a', 'a'],
            ['a', 'b'],
            ['a', 'ba'],
            ['a', 'ab'],
            ['ab', 'ab'],
            ['ab', 'aab'],
            ['ab', 'aba'],
            ['aa', 'aaa'],
            ['aa', 'aa'],
            ['ab', 'aXb'],
            ['abc', 'abc'],
            ['abc', 'cba'],
            ['abc', 'abca'],
            ['abc', 'aabc'],
            ['abcd', 'acbd'],
            ['x', 'xxxxxxxx'],
            ['abab', 'baba'],
            ['aaa', 'aaaa'],
            ['zz', 'ab'],
            ['gst', 'git status'],
        ];
    }

    /**
     * The pinned contract, computed the obvious way: full matrix, origins
     * re-derived from the scores at walk time.
     *
     * @return array{0: int, 1: list<int>}|null [score, matched indices] or null when no positive alignment exists
     */
    private static function referenceMatch(string $query, string $candidate, ScoringProfile $profile, bool $requireFullQuery): ?array
    {
        if ($query === '' || $candidate === '') {
            return null;
        }

        $q = CharFold::foldSplit($query);
        $c = CharFold::foldSplit($candidate);

        if ($requireFullQuery) {
            // prepareCandidate() refuses non-subsequences before any scoring.
            if (!self::referenceSubsequence($q, $c)) {
                return null;
            }
        } elseif (self::noStepButMatchIsPositive($profile) && self::sharedChar($q, $c) === false) {
            return null;
        }

        [$maxScore, $maxI, $maxJ, $dp] = self::referenceLocalMatrix($q, $c, $profile);
        $indices = $maxScore > 0 ? self::referenceLocalWalk($dp, $q, $c, $profile, $maxI, $maxJ) : [];

        if ($requireFullQuery && count($indices) !== count($q)) {
            [$coveringScore, $coveringIndices] = self::referenceCovering($q, $c, $profile);

            return [max(1, $coveringScore), $coveringIndices];
        }

        if ($maxScore <= 0) {
            return null;
        }

        return [$maxScore, $indices];
    }

    /**
     * @param list<string> $q
     * @param list<string> $c
     * @return array{0: int, 1: int, 2: int, 3: list<list<int>>}
     */
    private static function referenceLocalMatrix(array $q, array $c, ScoringProfile $profile): array
    {
        $queryLen = count($q);
        $candidateLen = count($c);

        $dp = [];
        for ($i = 0; $i <= $queryLen; $i++) {
            $dp[$i] = array_fill(0, $candidateLen + 1, 0);
        }

        $maxScore = 0;
        $maxI = 0;
        $maxJ = 0;

        for ($i = 1; $i <= $queryLen; $i++) {
            $qPrev = $i > 1 ? $q[$i - 2] : false;
            for ($j = 1; $j <= $candidateLen; $j++) {
                $cPrev = $j > 1 ? $c[$j - 2] : true;
                $match = $q[$i - 1] === $c[$j - 1] ? $profile->matchScore : $profile->mismatchPenalty;
                if ($match > 0 && $qPrev === $cPrev) {
                    $match += $profile->adjacentBonus;
                }

                $cell = $dp[$i - 1][$j - 1] + $match;
                $gapAtLeft = $dp[$i][$j - 1];
                $scoreUp = $gapAtLeft + ($gapAtLeft === 0 ? $profile->gapOpen : $profile->gapExtend);
                if ($scoreUp > $cell) {
                    $cell = $scoreUp;
                }
                $gapAbove = $dp[$i - 1][$j];
                $scoreLeft = $gapAbove + ($gapAbove === 0 ? $profile->gapOpen : $profile->gapExtend);
                if ($scoreLeft > $cell) {
                    $cell = $scoreLeft;
                }
                if ($cell <= 0) {
                    $cell = 0;
                }

                $dp[$i][$j] = $cell;
                if ($cell > $maxScore) {
                    $maxScore = $cell;
                    $maxI = $i;
                    $maxJ = $j;
                }
            }
        }

        return [$maxScore, $maxI, $maxJ, $dp];
    }

    /**
     * @param list<list<int>> $dp
     * @param list<string>    $q
     * @param list<string>    $c
     * @return list<int>
     */
    private static function referenceLocalWalk(array $dp, array $q, array $c, ScoringProfile $profile, int $i, int $j): array
    {
        $indices = [];
        $steps = $i + $j;

        while ($i > 0 && $j > 0 && $dp[$i][$j] !== 0 && $steps-- >= 0) {
            $cPrev = $j > 1 ? $c[$j - 2] : true;
            $qPrev = $i > 1 ? $q[$i - 2] : false;
            $match = $q[$i - 1] === $c[$j - 1] ? $profile->matchScore : $profile->mismatchPenalty;
            if ($match > 0 && $qPrev === $cPrev) {
                $match += $profile->adjacentBonus;
            }

            $diag = $dp[$i - 1][$j - 1] + $match;
            $gapAtLeft = $dp[$i][$j - 1];
            $up = $gapAtLeft + ($gapAtLeft === 0 ? $profile->gapOpen : $profile->gapExtend);
            $gapAbove = $dp[$i - 1][$j];
            $left = $gapAbove + ($gapAbove === 0 ? $profile->gapOpen : $profile->gapExtend);

            // Production precedence: diagonal stands unless up strictly beats
            // it, and up stands unless left strictly beats it.
            if ($diag === $dp[$i][$j] || $up <= $diag && $left <= $diag) {
                if ($q[$i - 1] === $c[$j - 1]) {
                    $indices[] = $j - 1;
                }
                $i--;
                $j--;
            } elseif ($up === $dp[$i][$j] || $up >= $left) {
                $j--;
            } else {
                $i--;
            }
        }

        self::assertGreaterThanOrEqual(0, $steps, 'reference local walk failed to terminate');

        return array_reverse($indices);
    }

    /**
     * The covering alignment, full matrix, nulls for unreachable cells; the
     * walk re-derives diagonal-vs-skip from the scores.
     *
     * @param list<string> $q
     * @param list<string> $c
     * @return array{0: int, 1: list<int>}
     */
    private static function referenceCovering(array $q, array $c, ScoringProfile $profile): array
    {
        $queryLen = count($q);
        $candidateLen = count($c);

        /** @var list<list<int|null>> $dp */
        $dp = [];
        $dp[0] = array_fill(0, $candidateLen + 1, null);

        for ($i = 1; $i <= $queryLen; $i++) {
            $dp[$i] = array_fill(0, $candidateLen + 1, null);
            $qPrev = $i > 1 ? $q[$i - 2] : false;

            for ($j = 1; $j <= $candidateLen; $j++) {
                $cPrev = $j > 1 ? $c[$j - 2] : true;
                $cell = null;

                $diagBase = $i === 1 ? 0 : $dp[$i - 1][$j - 1];
                if ($diagBase !== null && $q[$i - 1] === $c[$j - 1]) {
                    $step = $profile->matchScore;
                    if ($step > 0 && $qPrev === $cPrev) {
                        $step += $profile->adjacentBonus;
                    }
                    $cell = $diagBase + $step;
                }

                if ($dp[$i][$j - 1] !== null && $i < $queryLen) {
                    $skip = $dp[$i][$j - 1] + $profile->gapExtend;
                    if ($cell === null || $skip > $cell) {
                        $cell = $skip;
                    }
                }

                $dp[$i][$j] = $cell;
            }
        }

        $best = null;
        $bestJ = 0;
        for ($j = 1; $j <= $candidateLen; $j++) {
            $cell = $dp[$queryLen][$j];
            if ($cell !== null && ($best === null || $cell > $best)) {
                $best = $cell;
                $bestJ = $j;
            }
        }

        self::assertNotNull($best, 'reference covering walk lost a path the subsequence gate promised');

        $indices = [];
        $i = $queryLen;
        $j = $bestJ;
        $steps = $i + $j;

        while ($i > 0 && $j > 0 && $steps-- >= 0) {
            $cPrev = $j > 1 ? $c[$j - 2] : true;
            $qPrev = $i > 1 ? $q[$i - 2] : false;

            $diagBase = $i === 1 ? 0 : $dp[$i - 1][$j - 1];
            $diag = null;
            if ($diagBase !== null && $q[$i - 1] === $c[$j - 1]) {
                $step = $profile->matchScore;
                if ($step > 0 && $qPrev === $cPrev) {
                    $step += $profile->adjacentBonus;
                }
                $diag = $diagBase + $step;
            }

            if ($diag === $dp[$i][$j]) {
                // Diagonal wins ties (skip only replaced it when strictly
                // greater), and it emits because equality is required to be a
                // diagonal move here at all.
                $indices[] = $j - 1;
                $i--;
                $j--;
                continue;
            }

            $skipBase = $dp[$i][$j - 1];
            if ($i < $queryLen && $skipBase !== null && $skipBase + $profile->gapExtend === $dp[$i][$j]) {
                $j--;
                continue;
            }

            self::fail('reference covering walk found an origin the DP could not have written');
        }

        return [(int) $best, array_reverse($indices)];
    }

    /**
     * @param list<string> $q
     * @param list<string> $c
     */
    private static function referenceSubsequence(array $q, array $c): bool
    {
        $i = 0;
        $queryLen = count($q);
        foreach ($c as $cChar) {
            if ($cChar === $q[$i] && ++$i === $queryLen) {
                return true;
            }
        }

        return $queryLen === 0;
    }

    private static function noStepButMatchIsPositive(ScoringProfile $profile): bool
    {
        return $profile->mismatchPenalty <= 0
            && $profile->gapOpen <= 0
            && $profile->gapExtend <= 0;
    }

    /**
     * @param list<string> $q
     * @param list<string> $c
     */
    private static function sharedChar(array $q, array $c): bool
    {
        foreach ($c as $cChar) {
            if (in_array($cChar, $q, true)) {
                return true;
            }
        }

        return false;
    }
}
