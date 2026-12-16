<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use SugarCraft\Fuzzy\FuzzyMatcher;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\Fuzzy\SahilmScoring;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\MatchResult;
use SugarCraft\Fuzzy\ScoringProfile;
use PHPUnit\Framework\TestCase;

#[CoversClass(SmithWatermanMatcher::class)]
final class SmithWatermanMatcherTest extends TestCase
{
    private SmithWatermanMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new SmithWatermanMatcher();
    }

    #[Test]
    public function testMatchReturnsMatchResult(): void
    {
        $result = $this->matcher->match('hello', 'hello');

        $this->assertInstanceOf(MatchResult::class, $result);
        // Finding sugar-fuzzy-029: the instanceof-only arm gains behavioral
        // legs — probe-derived exact values, so the result must be the right
        // one, not merely one.
        $this->assertSame(35, $result->score);
        $this->assertSame('hello', $result->needle);
        $this->assertSame('hello', $result->haystack);
        $this->assertSame([0, 1, 2, 3, 4], $result->matchedIndices);
    }

    #[Test]
    public function testMatchWithExactMatch(): void
    {
        $result = $this->matcher->match('hello', 'hello');

        $this->assertNotNull($result);
        // Finding sugar-fuzzy-029: a non-null match is positive-scored by
        // contract, so assertGreaterThan(0, ...) is tautological — pin the
        // probe-derived exact score instead.
        $this->assertSame(35, $result->score);
        $this->assertSame([0, 1, 2, 3, 4], $result->matchedIndices);
        $this->assertSame('hello', $result->needle);
        $this->assertSame('hello', $result->haystack);
    }

    #[Test]
    public function testMatchWithSubstringMatch(): void
    {
        $result = $this->matcher->match('ell', 'hello');

        $this->assertNotNull($result);
        // Finding sugar-fuzzy-029: exact probe-derived score + index list.
        $this->assertSame(19, $result->score);
        $this->assertSame([1, 2, 3], $result->matchedIndices);
        $this->assertSame('ell', $result->needle);
        $this->assertSame('hello', $result->haystack);
    }

    #[Test]
    public function testMatchNoMatchReturnsNull(): void
    {
        $result = $this->matcher->match('xyz', 'hello');

        $this->assertNull($result);
    }

    #[Test]
    public function testMatchEmptyQueryReturnsNull(): void
    {
        $result = $this->matcher->match('', 'hello');

        $this->assertNull($result);
    }

    #[Test]
    public function testMatchEmptyCandidateReturnsNull(): void
    {
        $result = $this->matcher->match('hello', '');

        $this->assertNull($result);
    }

    #[Test]
    public function testQueryLongerThanCandidateReturnsMatch(): void
    {
        // Smith-Waterman is local alignment — it finds the best matching
        // SUBSTRING. "hello" vs "hi" finds "h" match with score 3 (MATCH_SCORE).
        // This matches the behavior of Forms\Fuzzy\FuzzyMatcher::score().
        $result = $this->matcher->match('hello', 'hi');

        $this->assertNotNull($result);
        $this->assertSame(3, $result->score);
        $this->assertSame([0], $result->matchedIndices);
    }

    #[Test]
    public function testMatchAllReturnsSortedResults(): void
    {
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];

        $results = $this->matcher->matchAll('app', $candidates);

        $this->assertNotEmpty($results);
        // Should be sorted by score descending (higher scores first)
        $resultCount = count($results);
        for ($i = 1; $i < $resultCount; $i++) {
            $this->assertGreaterThanOrEqual($results[$i]->score, $results[$i - 1]->score);
        }
    }

    #[Test]
    public function testMatchAllEmptyQueryReturnsEmpty(): void
    {
        $results = $this->matcher->matchAll('', ['hello', 'world']);

        $this->assertSame([], $results);
    }

    #[Test]
    public function testMatchAllEmptyCandidatesReturnsEmpty(): void
    {
        $results = $this->matcher->matchAll('hello', []);

        $this->assertSame([], $results);
    }

    #[Test]
    public function testMatchedIndicesForExactMatch(): void
    {
        $result = $this->matcher->match('foo', 'foobar');

        $this->assertNotNull($result);
        // All characters matched in order
        $this->assertSame([0, 1, 2], $result->indices());
    }

    #[Test]
    public function testMatchedIndicesForPartialMatch(): void
    {
        $result = $this->matcher->match('oba', 'foobar');

        $this->assertNotNull($result);
        // The algorithm produces specific indices via Smith-Waterman traceback
        // Indices represent the matched alignment path
        $this->assertContains($result->indices()[0], [1, 2]); // First match could be at different positions
    }

    #[Test]
    public function testMatchedIndicesForConsecutiveMatches(): void
    {
        $result = $this->matcher->match('ello', 'hello');

        $this->assertNotNull($result);
        // 'e' at index 1, 'l' at 2, 'l' at 3, 'o' at 4
        $this->assertSame([1, 2, 3, 4], $result->indices());
    }

    #[Test]
    public function testCaseInsensitiveScoring(): void
    {
        $scoreLower = $this->matcher->match('hello', 'hello');
        $scoreMixed = $this->matcher->match('HELLO', 'hello');

        $this->assertNotNull($scoreLower);
        $this->assertNotNull($scoreMixed);
        $this->assertSame($scoreLower->score, $scoreMixed->score);
    }

    #[Test]
    public function testConsecutiveMatchesScoreHigher(): void
    {
        $scoreConsec = $this->matcher->match('ello', 'hello');
        $scoreNonConsec = $this->matcher->match('hlo', 'hello');

        $this->assertNotNull($scoreConsec);
        $this->assertNotNull($scoreNonConsec);
        $this->assertGreaterThan($scoreNonConsec->score, $scoreConsec->score);
    }

    #[Test]
    public function testFullMatchScoresHigherThanPartial(): void
    {
        $fullScore = $this->matcher->match('hello', 'hello');
        $partialScore = $this->matcher->match('hell', 'hello');

        $this->assertNotNull($fullScore);
        $this->assertNotNull($partialScore);
        $this->assertGreaterThan($partialScore->score, $fullScore->score);
    }

    #[Test]
    public function testUtf8Characters(): void
    {
        $result = $this->matcher->match('中', '中文测试');

        $this->assertNotNull($result);
        $this->assertContains(0, $result->indices());
    }

    #[Test]
    public function testUtf8PartialMatch(): void
    {
        $result = $this->matcher->match('文测', '中文测试');

        $this->assertNotNull($result);
        $this->assertSame([1, 2], $result->indices());
    }

    #[Test]
    public function testMatchResultIsEmpty(): void
    {
        $result = $this->matcher->match('xyz', 'hello');

        $this->assertNull($result); // No match returns null
    }

    #[Test]
    public function testMatchResultIsMatched(): void
    {
        $result = $this->matcher->match('hello', 'hello');

        $this->assertNotNull($result);
        $this->assertTrue($result->isMatched());
    }

    #[Test]
    public function testMatchAllExcludesNonMatches(): void
    {
        $candidates = ['hello', 'world', 'xyz'];
        $results = $this->matcher->matchAll('xyz', $candidates);

        $this->assertCount(1, $results);
        $this->assertSame('xyz', $results[0]->haystack);
    }

    #[Test]
    public function testMatchAllTiebreakByCandidateAscending(): void
    {
        // 'app' should match both but 'app' should come before 'applet' alphabetically
        $candidates = ['applet', 'app'];
        $results = $this->matcher->matchAll('app', $candidates);

        $this->assertCount(2, $results);
        // FUZZY-09 cure: the name promises a tiebreak, so the FULL order is
        // pinned (finding sugar-fuzzy-012: row 0 alone was meaningful — both
        // score 19 — but 'applet','app' input order passed on a broken
        // comparator for the rest of any longer list). Ties sort haystack asc.
        $rows = array_map(
            static fn (MatchResult $r): string => $r->haystack . '|' . $r->score,
            $results,
        );

        $this->assertSame(['app|19', 'applet|19'], $rows);
    }

    #[Test]
    public function testAmbiguousQueryAbOrderingAndIndices(): void
    {
        $candidates = ['alpha', 'ablation', 'label'];

        $results = $this->matcher->matchAll('ab', $candidates);

        $this->assertCount(3, $results);

        // Finding sugar-fuzzy-029: pin each row to its probe-derived score and
        // index list instead of a `score > 0` leg that the minScore prefilter
        // already guarantees.
        $expected = [
            'ablation' => [11, [0, 1]],
            'label' => [11, [1, 2]],
            'alpha' => [3, [0]],
        ];
        foreach ($results as $result) {
            $this->assertArrayHasKey($result->haystack, $expected, "Unexpected candidate '{$result->haystack}' in ab-batch");
            [$expectedScore, $expectedIndices] = $expected[$result->haystack];
            $this->assertSame($expectedScore, $result->score, "Row '{$result->haystack}' must carry its probed score");
            $this->assertSame($expectedIndices, $result->indices(), "Row '{$result->haystack}' must carry its probed index list");
        }

        $scores = array_map(static fn(MatchResult $r) => $r->score, $results);
        $scoreCount = count($scores);
        for ($i = 1; $i < $scoreCount; $i++) {
            $this->assertGreaterThanOrEqual($scores[$i], $scores[$i - 1], 'Results must be sorted by score descending');
        }
    }

    #[Test]
    public function testAmbiguousQueryAbIndicesAreCodePointOffsets(): void
    {
        $candidates = ['alpha', 'ablation', 'label'];
        $results = $this->matcher->matchAll('ab', $candidates);

        $resultMap = [];
        foreach ($results as $result) {
            $resultMap[$result->haystack] = $result;
        }

        // Finding sugar-fuzzy-032: MatchResult::$matchedIndices is a 0-based
        // CODE-POINT contract, and ASCII-only fixtures make byte == code point,
        // so the old "ByteOffsets" name taught the wrong invariant. Pin the
        // exact probe-derived lists; the multi-byte arm below makes the two
        // spaces observably different.
        $this->assertSame([0, 1], $resultMap['ablation']->indices());
        $this->assertSame([1, 2], $resultMap['label']->indices());
        $this->assertSame([0], $resultMap['alpha']->indices());
    }

    #[Test]
    public function testAmbiguousQueryAbIndicesAreCodePointOffsetsForMultibyteHaystack(): void
    {
        // Finding sugar-fuzzy-032 non-ASCII arm: '日本ab語' places 'a' at code
        // point 2 but byte offset 6 — a byte-offset implementation would return
        // [6, 7] here and cannot pass. Oracle style mirrors
        // CodePointExpansionTest: exact index list + mb_str_split char check.
        $haystack = '日本ab語';
        $result = $this->matcher->match('ab', $haystack);

        $this->assertNotNull($result);
        $this->assertSame(11, $result->score);
        $this->assertSame([2, 3], $result->indices());
        $chars = mb_str_split($haystack);
        $this->assertSame(
            ['a', 'b'],
            array_map(static fn (int $i): string => $chars[$i], $result->indices()),
        );
    }

    #[Test]
    public function testMatchAllRespectsLimit(): void
    {
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];
        $results = $this->matcher->matchAll('app', $candidates, limit: 2);

        $this->assertCount(2, $results);
    }

    #[Test]
    public function testMatchAllRespectsMinScore(): void
    {
        // FUZZY-05 cure: the old body was a bare `score >= 10` foreach — an
        // over-pruning regression that dropped hello/hey too passed vacuously.
        // Exact survivor list, GeneratorBytePinTest row shape.
        $candidates = ['hello', 'hey', 'h', 'xyz'];
        $results = $this->matcher->matchAll('he', $candidates, minScore: 10);

        $rows = array_map(
            static fn (MatchResult $r): string => sprintf('%s|%d|%s', $r->haystack, $r->score, json_encode($r->indices())),
            $results,
        );

        $this->assertSame(['hello|11|[0,1]', 'hey|11|[0,1]'], $rows);
    }

    #[Test]
    public function testMatchAllWithNoLimitOrMinScoreIsUnchanged(): void
    {
        // Verify the default behavior (no limit, minScore=1) returns same results
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];
        $withDefaults = $this->matcher->matchAll('app', $candidates);
        $explicit = $this->matcher->matchAll('app', $candidates, null, 1);

        $this->assertEquals($withDefaults, $explicit);
    }

    #[Test]
    public function testScoreReturnsIntegerScore(): void
    {
        $score = $this->matcher->score('hello', 'hello');

        $this->assertIsInt($score);
        // Finding sugar-fuzzy-029: exact probe-derived score, not a > 0 leg.
        $this->assertSame(35, $score);
    }

    #[Test]
    public function testScoreEmptyQueryReturnsZero(): void
    {
        $score = $this->matcher->score('', 'hello');

        $this->assertSame(0, $score);
    }

    #[Test]
    public function testScoreEmptyCandidateReturnsZero(): void
    {
        $score = $this->matcher->score('hello', '');

        $this->assertSame(0, $score);
    }

    #[Test]
    public function testScoreConsecutiveMatchesHigherThanScattered(): void
    {
        $scoreConsec = $this->matcher->score('ello', 'hello');
        $scoreNonConsec = $this->matcher->score('hlo', 'hello');

        $this->assertGreaterThan($scoreNonConsec, $scoreConsec);
    }

    #[Test]
    public function testScoreNoMatchReturnsZero(): void
    {
        $score = $this->matcher->score('xyz', 'hello');

        $this->assertSame(0, $score);
    }

    #[Test]
    public function testScoreOverLengthQueryAlignsOnlyThePrefix(): void
    {
        // Over-cap input is truncated to the cap, never handed to another
        // algorithm: "hello" with maxQueryLength=2 aligns exactly like "he".
        $matcher = new SmithWatermanMatcher(null, 2, 1000);

        $score = $matcher->score('hello', 'hello');

        $this->assertSame($matcher->score('he', 'hello'), $score);
        $this->assertSame(11, $score);
        $this->assertSame([0, 1], $matcher->match('hello', 'hello')?->matchedIndices);
    }

    #[Test]
    public function testScoreOverLengthCandidateAlignsOnlyThePrefix(): void
    {
        // Only the first maxCandidateLength=2 candidate chars are searched.
        $matcher = new SmithWatermanMatcher(null, 1000, 2);

        $score = $matcher->score('hello', 'hello');

        $this->assertSame($matcher->score('hello', 'he'), $score);
        $this->assertSame(11, $score);
        // Indices stay valid in the ORIGINAL haystack.
        $this->assertSame([0, 1], $matcher->match('hello', 'hello')?->matchedIndices);
    }

    #[Test]
    public function testScoreEquivalentToMatchScore(): void
    {
        // FUZZY-08: the single API-level home of the score()==match()->score
        // contract (formerly re-read thousands of times inside the RequireFullQuery
        // fuzz loops and duplicated as delegation shadows in the over-length tests).
        // Small representative matrix across both modes.
        $strict = new SmithWatermanMatcher(requireFullQuery: true);

        $pairs = [['ello', 'hello'], ['app', 'application'], ['xyz', 'hello'], ['a', 'Ba']];

        foreach ([false, true] as $isStrict) {
            $m = $isStrict ? $strict : $this->matcher;
            foreach ($pairs as [$q, $c]) {
                $this->assertSame(
                    $m->match($q, $c)?->score ?? 0,
                    $m->score($q, $c),
                    ($isStrict ? 'strict' : 'plain') . " score()/match() duality on $q|\$c",
                );
            }
        }
    }

    #[Test]
    public function testNewFactoryCreatesInstance(): void
    {
        $matcher = SmithWatermanMatcher::new();

        $this->assertInstanceOf(SmithWatermanMatcher::class, $matcher);
    }

    #[Test]
    public function testNewFactoryWithProfile(): void
    {
        $profile = ScoringProfile::strict();
        $matcher = SmithWatermanMatcher::new($profile);

        $this->assertSame($profile, $matcher->profile());
    }

    #[Test]
    public function testProfileReturnsScoringProfile(): void
    {
        $profile = $this->matcher->profile();

        $this->assertInstanceOf(ScoringProfile::class, $profile);
    }

    #[Test]
    public function testConstructorThrowsOnInvalidMaxQueryLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Length caps must be >= 1');

        new SmithWatermanMatcher(null, 0, 1000);
    }

    #[Test]
    public function testConstructorThrowsOnInvalidMaxCandidateLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Length caps must be >= 1');

        new SmithWatermanMatcher(null, 1000, 0);
    }

    #[Test]
    public function testMatchAllGeneratorYieldsRankedResults(): void
    {
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];

        $results = [];
        foreach ($this->matcher->matchAllGenerator('app', $candidates) as $result) {
            $results[] = $result;
        }

        $this->assertNotEmpty($results);
        // Should be sorted by score descending
        $resultCount = count($results);
        for ($i = 1; $i < $resultCount; $i++) {
            $this->assertGreaterThanOrEqual($results[$i]->score, $results[$i - 1]->score);
        }
    }

    #[Test]
    public function testMatchAllGeneratorWithLimit(): void
    {
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];

        $results = [];
        foreach ($this->matcher->matchAllGenerator('app', $candidates, limit: 2) as $result) {
            $results[] = $result;
        }

        $this->assertCount(2, $results);
    }

    #[Test]
    public function testMatchAllGeneratorWithMinScore(): void
    {
        $candidates = ['hello', 'hey', 'h', 'xyz'];

        $results = [];
        foreach ($this->matcher->matchAllGenerator('he', $candidates, minScore: 10) as $result) {
            $results[] = $result;
        }

        // FUZZY-05 cure (companion arm): exact survivor list, byte-identical to
        // the array path above — the generator may drop or add at the threshold.
        $rows = array_map(
            static fn (MatchResult $r): string => sprintf('%s|%d|%s', $r->haystack, $r->score, json_encode($r->indices())),
            $results,
        );

        $this->assertSame(['hello|11|[0,1]', 'hey|11|[0,1]'], $rows);
    }

    #[Test]
    public function testMatchAllGeneratorEmptyQueryYieldsNothing(): void
    {
        $results = [];
        foreach ($this->matcher->matchAllGenerator('', ['hello', 'world']) as $result) {
            $results[] = $result;
        }

        $this->assertSame([], $results);
    }

    #[Test]
    public function testFluentWithCopiesReplaceAndPreserveTheRest(): void
    {
        // Finding sugar-fuzzy-022: the whole option set must be tunable
        // without rebuilding the matcher, through one mutate() door.
        $base = SmithWatermanMatcher::new(maxQueryLength: 64, maxCandidateLength: 96);
        $profile = ScoringProfile::new(matchScore: 5, gapOpen: -4, gapExtend: -1, adjacentBonus: 8);

        $tuned = $base
            ->withProfile($profile)
            ->withMaxQueryLength(128)
            ->withMaxCandidateLength(256)
            ->withRequireFullQuery();

        $this->assertNotSame($base, $tuned);
        // Receiver untouched:
        $this->assertSame(64, $base->maxQueryLength());
        $this->assertSame(96, $base->maxCandidateLength());
        $this->assertFalse($base->requiresFullQuery());
        $this->assertEquals(ScoringProfile::canonical(), $base->profile());
        // Copy carries every replaced slot:
        $this->assertSame($profile, $tuned->profile());
        $this->assertSame(128, $tuned->maxQueryLength());
        $this->assertSame(256, $tuned->maxCandidateLength());
        $this->assertTrue($tuned->requiresFullQuery());
    }

    #[Test]
    public function testFluentCapSettersReEnterTheConstructorGuard(): void
    {
        // Fail fast: with* caps go through the same >=1 door as the ctor.
        $matcher = SmithWatermanMatcher::new();
        $this->expectException(\InvalidArgumentException::class);

        $matcher->withMaxQueryLength(0);
    }

    #[Test]
    public function testFluentCapChangeIsBehaviourLive(): void
    {
        // The replaced slot must actually steer matching, not just accessors:
        // a 2-char query cap truncates 'gst' to 'gs' before aligning.
        $capped = SmithWatermanMatcher::new()->withMaxQueryLength(2);
        $plain = SmithWatermanMatcher::new();

        $this->assertSame(2, $capped->maxQueryLength());
        $this->assertNotSame($plain->match('gst', 'git status')?->score, $capped->match('gst', 'git status')?->score);
    }

    #[Test]
    public function testMatchAllCarriesArrayInputKeysOntoResults(): void
    {
        // Finding sugar-fuzzy-021: the batch key is the only field that maps a
        // result back to the caller's record — duplicate haystacks included.
        $candidates = ['a' => 'apple', 'b' => 'application', 'c' => 'apple'];

        $results = $this->matcher->matchAll('app', $candidates);

        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertArrayHasKey($result->candidateKey, $candidates);
            $this->assertSame($result->haystack, $candidates[$result->candidateKey]);
        }
        $keys = array_map(static fn (MatchResult $r): int|string => $r->candidateKey, $results);
        sort($keys);
        $this->assertSame(['a', 'b', 'c'], $keys);
    }

    #[Test]
    public function testMatchAllOnNonArrayIterableLeavesCandidateKeyNull(): void
    {
        $gen = (static function (): \Generator {
            yield 'x' => 'apple';
            yield 'y' => 'application';
        })();

        foreach ($this->matcher->matchAll('app', $gen) as $result) {
            $this->assertNull($result->candidateKey);
        }
    }

    #[Test]
    public function testGeneratorFormCarriesTheSameKeys(): void
    {
        $results = [];
        foreach ($this->matcher->matchAllGenerator('app', ['k1' => 'apple']) as $result) {
            $results[] = $result;
        }

        $this->assertCount(1, $results);
        $this->assertSame('k1', $results[0]->candidateKey);
    }

    #[Test]
    public function testInterfaceScoreDoorIsUniformAcrossBothMatchers(): void
    {
        // Finding sugar-fuzzy-033 route (a): score() joined the interface, so
        // the contract `score == match()?->score ?? 0` must hold through the
        // abstraction for EVERY shipped matcher (SW via its two-row fast path,
        // Sahilm via the value route), including exotic mode legs.
        $matchers = [
            'sahilm' => new SahilmMatcher(),
            // Exotic injected scoring: every hit scores negative, match()
            // closes the door on it — score() must agree through the same door.
            'sahilm-negative' => (new SahilmMatcher())->withScoring(
                SahilmScoring::new(matchScore: -10, consecutiveBonus: 0, separatorBonus: 0, camelBonus: 0, firstCharBonus: 0, lowerCaseBonus: 0)
            ),
            'sw-plain' => new SmithWatermanMatcher(),
            'sw-full-query' => (new SmithWatermanMatcher())->withRequireFullQuery(),
        ];
        $pairs = [
            ['he', 'hello'], ['', 'hello'], ['he', ''], ['xyz', 'abc'],
            ['g', 'GHI'], ['app', 'application'], ['bxz', 'abcdef'],
            ['gst', 'git status'], ['i', 'İstanbul'], ['e', 'café'],
        ];

        foreach ($matchers as $name => $matcher) {
            $this->assertInstanceOf(FuzzyMatcher::class, $matcher, $name);
            foreach ($pairs as [$query, $candidate]) {
                $this->assertSame(
                    $matcher->match($query, $candidate)?->score ?? 0,
                    $matcher->score($query, $candidate),
                    "$name: $query / $candidate",
                );
            }
        }

        // The interface declares the door (BC reflection pin for the lane):
        $this->assertTrue(
            method_exists(FuzzyMatcher::class, 'score'),
            'FuzzyMatcher must declare score()',
        );
    }
}
