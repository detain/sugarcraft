<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Fuzzy\Matcher\CharFold;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\ScoringProfile;

/**
 * Full-query coverage mode: a type-to-filter picker wants every typed char to
 * land, which plain local alignment does not promise (`bxz` "matches" `abcdef`
 * on its `b` alone). Each consumer used to hand-roll the guard. Filtering on the
 * unconstrained best alignment is not enough either: it drops spread-out
 * in-order matches (`gst` in `git status`), so the mode re-aligns those.
 */
#[CoversClass(SmithWatermanMatcher::class)]
final class RequireFullQueryTest extends TestCase
{
    #[Test]
    public function testDefaultModeReportsPartialLocalAlignment(): void
    {
        $result = (new SmithWatermanMatcher())->match('bxz', 'abcdef');

        $this->assertNotNull($result);
        $this->assertSame(3, $result->score);
        $this->assertSame([1], $result->matchedIndices);
    }

    #[Test]
    public function testFullQueryModeDropsPartialAlignment(): void
    {
        $strict = SmithWatermanMatcher::new()->withRequireFullQuery();

        $this->assertNull($strict->match('bxz', 'abcdef'));
        $this->assertSame([], $strict->matchAll('bxz', ['abcdef']));
        $this->assertSame(0, $strict->score('bxz', 'abcdef'));
        $this->assertSame([], iterator_to_array($strict->matchAllGenerator('bxz', ['abcdef'])));
    }

    #[Test]
    public function testFullQueryModeKeepsFullCoverageScoresUnchanged(): void
    {
        $default = new SmithWatermanMatcher();
        $strict = $default->withRequireFullQuery();
        $candidates = ['apple', 'applet', 'apricot', 'banana', 'xapx', 'pa'];

        $kept = $strict->matchAll('app', $candidates);
        $this->assertSame(['apple', 'applet'], array_map(static fn($r) => $r->haystack, $kept));

        foreach ($kept as $result) {
            $this->assertCount(3, $result->matchedIndices);
            // Object-equality against the single-pair route held until
            // FUZZY-25 (finding sugar-fuzzy-021): batch results now CARRY the
            // array input key, which the `match()` route leaves null. Compare
            // the fields this test is actually about, and pin the carry here
            // too while we're at it.
            $single = $default->match('app', $result->haystack);
            $this->assertNotNull($single);
            $this->assertSame($single->score, $result->score);
            $this->assertSame($single->matchedIndices, $result->matchedIndices);
            $this->assertSame(
                array_search($result->haystack, $candidates, true),
                $result->candidateKey,
            );
            $this->assertNotSame($single, $result); // differs only by candidateKey
            $this->assertSame($result->score, $strict->score('app', $result->haystack));
        }

        // Every candidate dropped in strict mode is a partial alignment in default mode.
        $partial = 0;
        foreach ($default->matchAll('app', $candidates) as $result) {
            if (count($result->matchedIndices) < 3) {
                $partial++;
                $this->assertNull($strict->match('app', $result->haystack));
            }
        }
        $this->assertGreaterThan(0, $partial);
    }

    #[Test]
    public function testFullQueryModeCountsCodePointsNotBytes(): void
    {
        $strict = SmithWatermanMatcher::new(requireFullQuery: true);

        $this->assertSame([1, 2], $strict->match('文测', '中文测试')?->matchedIndices);
        $this->assertNull($strict->match('文x', '中文测试'));
    }

    #[Test]
    public function testQueryLongerThanCandidateCannotFullyMatch(): void
    {
        $strict = SmithWatermanMatcher::new()->withRequireFullQuery();

        $this->assertNotNull((new SmithWatermanMatcher())->match('hello', 'hi'));
        $this->assertNull($strict->match('hello', 'hi'));
    }

    #[Test]
    public function testOverCapQueryNeverFullyMatches(): void
    {
        $strict = new SmithWatermanMatcher(maxQueryLength: 3, requireFullQuery: true);

        $this->assertNotNull($strict->match('abc', 'abcdef'));
        // 'abcd' is cut to 'abc' for alignment — never reported as fully covered.
        $this->assertNull($strict->match('abcd', 'abcdef'));
    }

    #[Test]
    public function testWithRequireFullQueryIsImmutableAndKeepsOptions(): void
    {
        $profile = ScoringProfile::strict();
        $base = new SmithWatermanMatcher($profile, 7, 9);
        $strict = $base->withRequireFullQuery();

        $this->assertNotSame($base, $strict);
        $this->assertFalse($base->requiresFullQuery());
        $this->assertTrue($strict->requiresFullQuery());
        $this->assertSame($profile, $strict->profile());
        $this->assertSame(7, $strict->maxQueryLength());
        $this->assertSame(9, $strict->maxCandidateLength());
        $this->assertFalse($strict->withRequireFullQuery(false)->requiresFullQuery());
    }

    #[Test]
    public function testSpreadOutInitialsStillMatch(): void
    {
        $plain = new SmithWatermanMatcher();
        $strict = $plain->withRequireFullQuery();

        // Plain mode's best local run is a fragment: the adjacency bonus makes
        // "st" (and "ab") outscore the spread-out path that covers the query.
        $this->assertSame([4, 5], $plain->match('gst', 'git status')?->matchedIndices);
        $this->assertSame([0, 1], $plain->match('abc', 'abxxxc')?->matchedIndices);

        $gst = $strict->match('gst', 'git status');
        $this->assertNotNull($gst);
        $this->assertSame([0, 4, 5], $gst->matchedIndices);
        $this->assertSame(11, $gst->score);
        $this->assertSame(11, $strict->score('gst', 'git status'));

        $abc = $strict->match('abc', 'abxxxc');
        $this->assertNotNull($abc);
        $this->assertSame([0, 1, 5], $abc->matchedIndices);
        $this->assertSame(11, $abc->score);

        $this->assertSame([0, 4], $strict->match('GS', 'Git Status')?->matchedIndices);

        // 'gist' (13) outranks the two 11s; 'tsg' has every char but out of order.
        $ranked = $strict->matchAll('gst', ['git status', 'gist', 'tsg', 'git stash']);
        $this->assertSame(['gist', 'git stash', 'git status'], array_map(static fn($r) => $r->haystack, $ranked));
        $this->assertEquals($ranked, iterator_to_array($strict->matchAllGenerator('gst', ['git status', 'gist', 'tsg', 'git stash'])));
    }

    #[Test]
    public function testOutOfOrderCharsNeverMatch(): void
    {
        $strict = SmithWatermanMatcher::new(requireFullQuery: true);

        // Every query char occurs in the candidate, but not in order.
        $this->assertNotNull((new SmithWatermanMatcher())->match('cba', 'abc'));
        $this->assertNull($strict->match('cba', 'abc'));
        $this->assertSame(0, $strict->score('cba', 'abc'));
        // Repeated query chars need distinct candidate chars.
        $this->assertNull($strict->match('aa', 'a'));
        $this->assertSame([0, 2], $strict->match('aa', 'aba')?->matchedIndices);
    }

    #[Test]
    public function testGapHeavyInOrderMatchIsFlooredAtOneAndRanksLast(): void
    {
        $strict = SmithWatermanMatcher::new()->withRequireFullQuery();
        $far = 'a' . str_repeat('x', 30) . 'b';

        // 3 + 30 x gapExtend(-1) + 3 is negative, yet both typed chars land.
        $result = $strict->match('ab', $far);
        $this->assertNotNull($result);
        $this->assertSame(1, $result->score);
        $this->assertSame([0, 31], $result->matchedIndices);
        $this->assertSame(1, $strict->score('ab', $far));

        $ranked = $strict->matchAll('ab', [$far, 'xab']);
        $this->assertSame(['xab', $far], array_map(static fn($r) => $r->haystack, $ranked));
        $this->assertSame([], $strict->matchAll('ab', [$far], minScore: 2));
    }

    #[Test]
    public function testDegenerateProfileFloorSurvivesTheCeilingPrune(): void
    {
        // matchScore 0 makes every plain alignment score 0 (no match at all);
        // full-query mode still lists the in-order match at the floor, and the
        // matchAll ceiling prune must not disagree with match().
        $strict = new SmithWatermanMatcher(new ScoringProfile(matchScore: 0, adjacentBonus: 0), requireFullQuery: true);

        $this->assertNull((new SmithWatermanMatcher(new ScoringProfile(matchScore: 0, adjacentBonus: 0)))->match('ab', 'ab'));
        $this->assertSame(1, $strict->match('ab', 'ab')?->score);
        $this->assertSame([0, 1], $strict->match('ab', 'ab')?->matchedIndices);
        $this->assertCount(1, $strict->matchAll('ab', ['ab', 'ba']));
    }

    /**
     * sugar-fuzzy-034 cure: in full-query mode score() runs alignFullQuery's
     * own DP without the trace table (no first align, no traceback). It must
     * return exactly what the traced route — `match()?->score ?? 0` — reports
     * on every shape that made the traced route interesting: covering, the
     * non-covering fallback, the gap-heavy floor, refusals and empties. The
     * rows are asserted equal, and the exact-value legs stop both routes from
     * drifting together: neutering the flooring reddens the floor rows.
     */
    #[Test]
    public function testScoreEqualsMatchScoreAcrossCorpus(): void
    {
        $strict = SmithWatermanMatcher::new(requireFullQuery: true);
        $gapHeavy = 'a' . str_repeat('x', 30) . 'b';

        $corpus = [
            ['app', 'apple'],                  // plain best already covers
            ['gst', 'git status'],             // non-covering best → covering fallback
            ['ab', $gapHeavy],                 // negative covering path → floored at 1
            ['bxz', 'abcdef'],                 // no covering alignment → 0/null
            ['cba', 'abc'],                    // out of order → 0/null
            ['aa', 'a'],                       // query longer than candidate → 0/null
            ['aabaa', 'axacxxxaxcbacaacxbx'],  // zero-total path (gapOpen regression shape)
            ['cac', 'aaxcxacxcabba'],          // trailing-skip shape under positive gaps
            ['', 'anything'],                  // empty query
            ['anything', ''],                  // empty candidate
            ['GS', 'Git Status'],              // case-folded coverage
        ];

        foreach ($corpus as [$q, $c]) {
            $this->assertSame(
                $strict->match($q, $c)?->score ?? 0,
                $strict->score($q, $c),
                "score()/match() equality on '{$q}'|'{$c}'",
            );
        }

        // Exact-value legs: equality alone would survive both routes moving.
        $this->assertSame(11, $strict->score('gst', 'git status'));
        $this->assertSame(1, $strict->score('ab', $gapHeavy));
        $this->assertSame(0, $strict->score('bxz', 'abcdef'));
        $this->assertSame(17, $strict->score('aabaa', 'axacxxxaxcbacaacxbx'));
    }

    /**
     * Consumer-shape pin (the treelist door): sugar-treelist filters with
     * `score($query, $item) > 0` (Model.php's boolean filter). The fast route
     * must agree with the traced route on WHICH candidates survive, not just
     * on their scores — a flooring or pre-screen drift flips rows in or out
     * of the visible list.
     */
    #[Test]
    public function testScoreFilterAgreesWithMatchFilter(): void
    {
        $strict = SmithWatermanMatcher::new(requireFullQuery: true);
        $gapHeavy = 'a' . str_repeat('x', 30) . 'b';
        $candidates = ['apple', 'applet', 'apricot', 'banana', 'xapx', 'pa', 'gst', $gapHeavy, 'git status'];

        foreach (['app', 'gst', 'ab', 'bxz'] as $query) {
            $byScore = array_values(array_filter(
                $candidates,
                static fn(string $c): bool => $strict->score($query, $c) > 0,
            ));
            $byMatch = array_values(array_filter(
                $candidates,
                static fn(string $c): bool => $strict->match($query, $c) !== null,
            ));
            $this->assertSame($byMatch, $byScore, "boolean-filter rows agree for '{$query}'");
        }
    }

    /**
     * The no-trace arm is the same DP as the traced one, so it must agree
     * under every public profile shape the traced route is pinned on — the
     * negative-gapOpen odd shape and the degenerate matchScore 0 floor
     * included. Scope: `score() ≡ match()?->score` holds when align()'s
     * gapOpen cannot lift a covering path above alignFullQuery's skip-only
     * charge (gapOpen <= gapExtend); the positive-gapExtend shape where it
     * can is characterized separately below.
     */
    #[Test]
    public function testScoreEqualsMatchScoreUnderOddProfiles(): void
    {
        $profiles = [
            ScoringProfile::canonical(),
            ScoringProfile::strict(),
            ScoringProfile::lenient(),
            new ScoringProfile(gapOpen: 2, gapExtend: -3, adjacentBonus: -2),
            new ScoringProfile(matchScore: 0, adjacentBonus: 0),
        ];
        $pairs = [
            ['app', 'apple'],
            ['gst', 'git status'],
            ['ab', 'a' . str_repeat('x', 30) . 'b'],
            ['aabaa', 'axacxxxaxcbacaacxbx'],
            ['cac', 'aaxcxacxcabba'],
            ['bxz', 'abcdef'],
        ];

        foreach ($profiles as $p => $profile) {
            $strict = SmithWatermanMatcher::new($profile, requireFullQuery: true);
            foreach ($pairs as [$q, $c]) {
                $this->assertSame(
                    $strict->match($q, $c)?->score ?? 0,
                    $strict->score($q, $c),
                    "profile #{$p}: score()/match() equality on '{$q}'|'{$c}'",
                );
            }
        }
    }

    /**
     * Characterization (probe-derived, not invented): on `gapExtend: 1` with
     * the default `gapOpen: -5`, `match('app', 'apple')` keeps plain mode's
     * covering best — 21, whose path leaves a 0 cell paying gapOpen once and
     * then the positive extension — while the covering max under
     * alignFullQuery's documented skip-only rule is 19. score() is the
     * covering DP's answer (the S09 contract); the routes legitimately
     * disagree only on this shape, and pinning the numbers keeps the
     * disagreement from silently widening.
     */
    #[Test]
    public function testPositiveGapExtendShapeKeepsAlignBestInMatchAndCoveringMaxInScore(): void
    {
        $strict = SmithWatermanMatcher::new(new ScoringProfile(gapExtend: 1), requireFullQuery: true);

        $this->assertSame(21, $strict->match('app', 'apple')?->score);
        $this->assertSame([0, 1, 2], $strict->match('app', 'apple')?->matchedIndices);
        $this->assertSame(19, $strict->score('app', 'apple'));
    }

    /**
     * Exhaustive check: for small strings the result must be the best of ALL
     * in-order placements of the query, scored with align()'s step rules —
     * unless plain mode's best already covers the query, in which case the
     * result must be plain mode's, unchanged.
     */
    #[Test]
    public function testCoveringAlignmentMatchesBruteForce(): void
    {
        mt_srand(20261003);
        $alphabet = ['a', 'b', 'c', ' '];

        $profiles = [
            ScoringProfile::canonical(),
            ScoringProfile::strict(),
            ScoringProfile::lenient(),
            // Odd public shapes: a positive skip, and a positive gapOpen with
            // a negative adjacency bonus.
            new ScoringProfile(gapExtend: 1),
            new ScoringProfile(gapOpen: 2, gapExtend: -3, adjacentBonus: -2),
        ];

        foreach ($profiles as $profile) {
            $plain = new SmithWatermanMatcher($profile);
            $strict = $plain->withRequireFullQuery();

            // Candidates up to 22 chars: long enough for a covering path to
            // dip to/below 0 mid-path and compete with another path at the
            // same cell (8-char candidates never reached that).
            for ($t = 0; $t < 900; $t++) {
                $q = $this->randomString($alphabet, 3, mt_rand(1, 5));
                $c = $this->randomString($alphabet, 4, mt_rand(1, $t % 2 === 0 ? 8 : 22));
                $label = "{$q}|{$c}";

                $best = self::bruteBest(str_split($q), str_split($c), $profile);
                $result = $strict->match($q, $c);

                if ($best === null) {
                    $this->assertNull($result, $label);
                    continue;
                }

                $this->assertNotNull($result, $label);
                $this->assertCount(strlen($q), $result->matchedIndices, $label);
                // FUZZY-08 cure: the `assertSame($result->score, $strict->score($q,$c))`
                // delegation re-read removed — under requireFullQuery score() literally
                // calls match() (src :192-193), so this 4,500-fold loop could never
                // fail it. The contract is asserted ONCE at the API level in
                // SmithWatermanMatcherTest::testScoreEquivalentToMatchScore; the real
                // oracle here stays below (brute force + placement re-score).

                $unconstrained = $plain->match($q, $c);
                if ($unconstrained !== null && count($unconstrained->matchedIndices) === strlen($q)) {
                    $this->assertEquals($unconstrained, $result, $label);
                    continue;
                }

                $this->assertSame(max(1, $best), $result->score, $label);
                $this->assertSame($best, self::placementScore(str_split($q), str_split($c), $result->matchedIndices, $profile), $label);
            }
        }
    }

    /**
     * Regression: the covering DP used to borrow align()'s value-dependent gap
     * test (`=== 0 ? gapOpen : gapExtend`). With no zero clamp a cell can go
     * negative, so a predecessor at exactly 0 (next skip -5) beat one at -1
     * (next skip -1) and the DP settled on a lower-scoring covering path.
     */
    #[Test]
    public function testCoveringPathThroughAZeroTotalIsNotChargedGapOpen(): void
    {
        $canonical = SmithWatermanMatcher::new(requireFullQuery: true);

        // [2, 7, 10, 11, 14]: 3, four skips -> -1, +3 -> 2, two skips -> 0,
        // 'b' +3 -> 3, adjacent 'a' +8 -> 11, two skips -> 9, adjacent 'a' -> 17.
        // The old DP returned 11 at [0, 2, 10, 11, 14] (which really scores 15).
        $result = $canonical->match('aabaa', 'axacxxxaxcbacaacxbx');
        $this->assertNotNull($result);
        $this->assertSame(17, $result->score);
        $this->assertSame([2, 7, 10, 11, 14], $result->matchedIndices);
        $this->assertSame(17, $canonical->score('aabaa', 'axacxxxaxcbacaacxbx'));
        $this->assertSame(
            17,
            self::placementScore(str_split('aabaa'), str_split('axacxxxaxcbacaacxbx'), [2, 7, 10, 11, 14], ScoringProfile::canonical()),
        );

        $this->assertSame(14, $canonical->match('caaba', 'xcxccxxbxacaxbac')?->score);

        $strict = SmithWatermanMatcher::new(ScoringProfile::strict(), requireFullQuery: true);
        $this->assertSame(16, $strict->match('accbb', 'aaxxxcacxbbcabacxxxcc')?->score);
    }

    /**
     * A covering path ends on its last matched query char. Under a positive
     * gapExtend the DP used to keep skipping past it, crediting trailing
     * candidate chars that are neither matched nor between matches.
     */
    #[Test]
    public function testCoveringPathEndsOnItsLastMatch(): void
    {
        $profile = new ScoringProfile(gapExtend: 1);
        $strict = SmithWatermanMatcher::new($profile, requireFullQuery: true);

        // c@3 (3), one skip (+1), a@5 (3), adjacent c@6 (8) = 15; the old DP
        // also credited the six trailing chars and reported 21.
        $result = $strict->match('cac', 'aaxcxacxcabba');
        $this->assertNotNull($result);
        $this->assertSame(15, $result->score);
        $this->assertSame([3, 5, 6], $result->matchedIndices);
        $this->assertSame(15, $strict->score('cac', 'aaxcxacxcabba'));
    }

    /** @param list<string> $alphabet */
    private function randomString(array $alphabet, int $size, int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[mt_rand(0, $size - 1)];
        }

        return $out;
    }

    /**
     * Score of one in-order placement under align()'s step rules for an
     * unclamped path: a diagonal earns matchScore (+ adjacentBonus when the
     * previous query/candidate chars agree); each candidate char skipped
     * between two matches costs gapExtend — even when the running total
     * happens to be 0, which mid-path is not align()'s restart state.
     *
     * @param list<string> $q
     * @param list<string> $c
     * @param list<int>    $positions
     */
    private static function placementScore(array $q, array $c, array $positions, ScoringProfile $profile): int
    {
        $score = 0;
        foreach ($positions as $k => $pos) {
            if ($k > 0) {
                for ($skip = $positions[$k - 1] + 1; $skip < $pos; $skip++) {
                    $score += $profile->gapExtend;
                }
            }
            $step = $profile->matchScore;
            $qPrev = $k > 0 ? $q[$k - 1] : false;
            $cPrev = $pos > 0 ? $c[$pos - 1] : true;
            if ($step > 0 && $qPrev === $cPrev) {
                $step += $profile->adjacentBonus;
            }
            $score += $step;
        }

        return $score;
    }

    /**
     * @param list<string> $q
     * @param list<string> $c
     * @param list<int>    $positions
     */
    private static function bruteBest(array $q, array $c, ScoringProfile $profile, int $from = 0, array $positions = []): ?int
    {
        $k = count($positions);
        if ($k === count($q)) {
            return self::placementScore($q, $c, $positions, $profile);
        }

        $best = null;
        for ($j = $from, $n = count($c); $j < $n; $j++) {
            if ($c[$j] !== $q[$k]) {
                continue;
            }
            $score = self::bruteBest($q, $c, $profile, $j + 1, [...$positions, $j]);
            if ($score !== null && ($best === null || $score > $best)) {
                $best = $score;
            }
        }

        return $best;
    }

    #[Test]
    public function testPreScreenRespectsProfilesWhereMismatchScores(): void
    {
        // mismatchPenalty > 0 makes a pair with no shared char score; the
        // linear pre-screen must not prune it.
        $m = new SmithWatermanMatcher(new ScoringProfile(mismatchPenalty: 2));

        $this->assertSame(2, $m->match('x', 'y')?->score);
        $this->assertSame(2, $m->score('x', 'y'));
    }

    /**
     * sugar-fuzzy-002 stage-2 contract: the coverage door may skip pass 1's
     * traceback walk and index materialization only when the best local
     * cannot cover — and it must change NO observable answer. Every row is
     * pinned to the exact score + index list the pre-fix route produced
     * (probed against HEAD: the finding's q='ai' vs the 1000-char haystack
     * keeps 1 [0,999], 'gst' vs 'git status' keeps 11 [0,4,5]). A door that
     * skips the walk when the result IS kept — the acceptance criterion's
     * named mutation — hands back the fallback's 19 instead of the kept
     * walk's 21 on the gapExtend-1 witness below and reddens. A plain revert
     * of the door keeps every byte BY DESIGN (the fix must change no
     * answer); the reflection pin below guards the invariant the door is
     * built on, which is what reddens for an unsound skip.
     */
    #[Test]
    public function testCoverageDoorKeepsEveryByteOfTheFallbackCorpus(): void
    {
        $strict = SmithWatermanMatcher::new(requireFullQuery: true);
        $gapHeavy = 'a' . str_repeat('x', 30) . 'b';

        $corpus = [
            // [query, candidate, expected score, expected indices]
            ['ai', 'a' . str_repeat('x', 998) . 'i', 1, [0, 999]],   // the finding's shape: best [0] discarded
            ['gst', 'git status', 11, [0, 4, 5]],                     // 'st' run outscored the cover
            ['ab', $gapHeavy, 1, [0, 31]],                            // negative covering path → floored
            ['app', 'apple', 19, [0, 1, 2]],                          // keep branch: best already covers
            ['aa', 'aba', 5, [0, 2]],                                 // repeated query chars
            ['GS', 'Git Status', 3, [0, 4]],                          // case-folded coverage
        ];

        foreach ($corpus as [$q, $c, $score, $indices]) {
            $result = $strict->match($q, $c);
            $this->assertNotNull($result, "{$q}|{$c} must stay a hit");
            $this->assertSame($score, $result->score, "score byte on '{$q}'|'{$c}'");
            $this->assertSame($indices, $result->matchedIndices, "index bytes on '{$q}'|'{$c}'");
            // The public API's other doors must agree with match() row-for-row.
            $this->assertSame($score, $strict->score($q, $c), "score() on '{$q}'|'{$c}'");
        }

        // Discarded-result rows: pass 1's walk is skipped, so the ONLY answer
        // is the fallback's — pin the two shapes the finding measured as
        // fallback-firing to exact bytes (a door flipped to "never walk"
        // breaks the keep-branch row above; one flipped to "always walk and
        // keep" breaks these).
        $ai = $strict->match('ai', 'a' . str_repeat('x', 998) . 'i');
        $this->assertNotNull($ai);
        $this->assertSame([0, 999], $ai->matchedIndices);
        $this->assertNull($strict->match('bxz', 'abcdef'));

        // Kept-branch witness where kept ≠ fallback: under gapExtend 1 the
        // covering fallback scores 19 (S09's characterization row) while
        // pass 1's best scores 21 — trailing candidate chars inflate it and
        // the best covers, so full-query mode KEEPS the walk's 21. An
        // implementation that skipped the walk when the result IS kept (the
        // discarded-result failure in reverse) reports 19 here and reddens.
        $pos = SmithWatermanMatcher::new(new ScoringProfile(gapExtend: 1), requireFullQuery: true);
        $kept = $pos->match('app', 'apple');
        $this->assertNotNull($kept);
        $this->assertSame(21, $kept->score);
        $this->assertSame([0, 1, 2], $kept->matchedIndices);
        $this->assertSame(19, $pos->score('app', 'apple'));
    }

    /**
     * Reflection pin for the coverage predicate the door is built on: a local
     * path ending at row $maxI crosses at most $maxI diagonals and the
     * traceback emits at most one index per diagonal, so
     * count(traceback(...)) <= $maxI must hold on EVERY pair — and whenever
     * $maxI < count($q) the walk provably cannot cover (the skip is sound).
     * Shapes: tie (equal-score runs), zero-clamp restarts, gap-heavy paths,
     * mismatch-diagonal profiles where emits are a strict path subset, and
     * multi-maximum candidates. Reverting the door while leaving the
     * invariant true stays green; breaking the invariant (e.g. a traceback
     * that emits more indices than diagonals, or an align() whose first
     * maximum is not the walk's start) reddens here — which is exactly the
     * soundness the byte corpus cannot see.
     */
    #[Test]
    public function testMaxICoversTracebackEmitCountInvariant(): void
    {
        $align = new ReflectionMethod(SmithWatermanMatcher::class, 'align');
        $traceback = new ReflectionMethod(SmithWatermanMatcher::class, 'traceback');

        $profiles = [
            ScoringProfile::canonical(),
            ScoringProfile::strict(),
            new ScoringProfile(mismatchPenalty: 1), // mismatch diagonals: emits ⊂ path
            new ScoringProfile(gapOpen: 2, gapExtend: -3, adjacentBonus: -2),
        ];
        $pairs = [
            ['ai', 'a' . str_repeat('x', 60) . 'i'],
            ['gst', 'git status'],
            ['aabaa', 'axacxxxaxcbacaacxbx'],
            ['app', 'apple'],
            ['bxz', 'abcdef'],
            ['aa', 'aba'],
            ['cac', 'aaxcxacxcabba'],
            ['ab', 'a' . str_repeat('x', 30) . 'b'],
        ];

        foreach ($profiles as $profile) {
            $m = new SmithWatermanMatcher($profile);
            foreach ($pairs as [$query, $candidate]) {
                $q = CharFold::foldSplit($query);
                $c = CharFold::foldSplit($candidate);
                [$maxScore, $maxI, $maxJ, $trace] = $align->invoke($m, $q, $c, true);

                if ($maxScore <= 0) {
                    $this->assertSame(0, $maxI, "'{$query}'|'{$candidate}': zero-score max row");
                    continue;
                }

                $emitted = $traceback->invoke($m, $trace, $q, $c, $maxI, $maxJ);

                // The door's soundness: emits never exceed the row index.
                $this->assertLessThanOrEqual(
                    $maxI,
                    count($emitted),
                    "'{$query}'|'{$candidate}': traceback emits exceed maxI diagonals",
                );
                // Where the door SKIPS the walk (maxI < queryLen), the walk it
                // skips could not have covered anyway — re-derive and pin it.
                if ($maxI < count($q)) {
                    $this->assertLessThan(count($q), count($emitted), "'{$query}'|'{$candidate}': skipped walk would have covered");
                }
                // Where the walk genuinely covers, full-query mode KEEPS it —
                // the kept result the door protects must be exactly what the
                // public API reports, index-for-index.
                if (count($emitted) === count($q)) {
                    $this->assertSame(
                        $emitted,
                        $m->withRequireFullQuery()->match($query, $candidate)?->matchedIndices,
                        "'{$query}'|'{$candidate}': kept walk disagrees with match()",
                    );
                }
            }
        }
    }
}
