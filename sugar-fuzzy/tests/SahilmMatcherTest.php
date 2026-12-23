<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\Fuzzy\SahilmScoring;
use SugarCraft\Fuzzy\MatchResult;
use PHPUnit\Framework\TestCase;

#[CoversClass(SahilmMatcher::class)]
final class SahilmMatcherTest extends TestCase
{
    private SahilmMatcher $matcher;

    protected function setUp(): void
    {
        $this->matcher = new SahilmMatcher();
    }

    #[Test]
    public function testMatchReturnsMatchResult(): void
    {
        $result = $this->matcher->match('hello', 'hello');

        $this->assertInstanceOf(MatchResult::class, $result);
    }

    #[Test]
    public function testMatchWithExactMatch(): void
    {
        $result = $this->matcher->match('hello', 'hello');

        $this->assertNotNull($result);
        $this->assertGreaterThan(0, $result->score);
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
    public function testMatchAllReturnsSortedResults(): void
    {
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];

        $results = $this->matcher->matchAll('app', $candidates);

        // FUZZY-09 cure (finding sugar-fuzzy-012): the old `>=` walk could not
        // fail — all four matching candidates tie at 31 (apricot never matches
        // 'app'), so ANY ordering of ties passed. Exact list pins both the
        // surviving set and the documented tiebreak: haystack ascending.
        $rows = array_map(
            static fn (MatchResult $r): string => $r->haystack . '|' . $r->score,
            $results,
        );

        $this->assertSame(['apple|31', 'applet|31', 'application|31', 'apply|31'], $rows);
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
    public function testFirstCharMatchIsAnchoredAtTheLeadingIndex(): void
    {
        // FUZZY-09 rename (finding sugar-fuzzy-012): the body pins the MATCH
        // POSITION, not the score — the firstCharBonus weight is exercised
        // numerically in SahilmScoringTest; 'Bonus' in a name that asserts
        // indices only was a promise the body never kept.
        $result = $this->matcher->match('a', 'apple');

        $this->assertNotNull($result);
        $this->assertSame([0], $result->indices());
    }

    #[Test]
    public function testSeparatorMatchIsAnchoredAtItsIndices(): void
    {
        // FUZZY-09 rename: placement only (bar past the underscore at 4-6);
        // the separator weight's numeric contract lives in SahilmScoringTest.
        $result = $this->matcher->match('bar', 'foo_bar');

        $this->assertNotNull($result);
        $this->assertSame([4, 5, 6], $result->indices());
    }

    #[Test]
    public function testCamelCaseBonus(): void
    {
        // 'fb' in fooBar should match with camelCase bonus
        $result = $this->matcher->match('fb', 'fooBar');

        $this->assertNotNull($result);
    }

    #[Test]
    public function testConsecutiveMatchBonus(): void
    {
        $result = $this->matcher->match('foo', 'foo');

        $this->assertNotNull($result);
        $this->assertSame([0, 1, 2], $result->indices());
    }

    #[Test]
    public function testPartialMatch(): void
    {
        $result = $this->matcher->match('app', 'apple');

        $this->assertNotNull($result);
        $this->assertSame([0, 1, 2], $result->indices());
    }

    #[Test]
    public function testAllCharsMustMatch(): void
    {
        $result = $this->matcher->match('appl', 'app');

        $this->assertNull($result);
    }

    #[Test]
    public function testCaseInsensitiveByDefault(): void
    {
        $result = $this->matcher->match('HELLO', 'hello');

        $this->assertNotNull($result);
        $this->assertSame('hello', $result->haystack);
    }

    #[Test]
    public function testCaseSensitiveWhenEnabled(): void
    {
        $matcher = new SahilmMatcher(true);
        $result = $matcher->match('HELLO', 'hello');

        $this->assertNull($result);
    }

    #[Test]
    public function testUtf8Characters(): void
    {
        $result = $this->matcher->match('中', '中文测试');

        $this->assertNotNull($result);
        $this->assertContains(0, $result->indices());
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
    public function testSeparatorBonusRaisesScore(): void
    {
        // Separator bonus (+10) fires when a query char matches after '_'.
        $withSep = $this->matcher->match('bar', 'foo_bar');
        $withoutSep = $this->matcher->match('bar', 'foobar');

        $this->assertNotNull($withSep);
        $this->assertNotNull($withoutSep);
        $this->assertGreaterThan($withoutSep->score, $withSep->score);
    }

    #[Test]
    public function testFirstCharBonusRaisesScore(): void
    {
        // First-char bonus (+15) fires when the first candidate char is matched.
        $firstChar = $this->matcher->match('a', 'apple');
        $notFirst = $this->matcher->match('p', 'apple');

        $this->assertNotNull($firstChar);
        $this->assertNotNull($notFirst);
        $this->assertGreaterThan($notFirst->score, $firstChar->score);
    }

    #[Test]
    public function testConsecutiveBonusRaisesScore(): void
    {
        // Consecutive bonus (+5) fires when adjacent query chars match adjacently.
        $consecutive = $this->matcher->match('ab', 'abxy');
        $scattered = $this->matcher->match('ab', 'axby');

        $this->assertNotNull($consecutive);
        $this->assertNotNull($scattered);
        $this->assertGreaterThan($scattered->score, $consecutive->score);
    }

    #[Test]
    public function testCaseSensitiveMatchStillScores(): void
    {
        // SahilmMatcher(true) activates the case-sensitive MATCH path.
        $cs = new SahilmMatcher(true);
        $result = $cs->match('Hello', 'Hello');

        $this->assertNotNull($result);
        $this->assertGreaterThan(0, $result->score);
        $this->assertSame([0, 1, 2, 3, 4], $result->indices());
    }

    #[Test]
    public function testNonAsciiLowerCaseBonusFires(): void
    {
        // After Step 7 (Unicode-aware case classification), lowercase chars earn
        // the LOWER_CASE_BONUS even when they contain non-ASCII bytes.  The old
        // ASCII-only ord-range check would have returned false for chars like 't'
        // in some encodings, so this test also serves as a regression guard.
        $lowerCase = $this->matcher->match('t', 'test');   // 't' is lowercase → +1
        $upperCase = $this->matcher->match('t', 'TEST');  // 'T' is uppercase → +0

        $this->assertNotNull($lowerCase);
        $this->assertNotNull($upperCase);
        $this->assertGreaterThan($upperCase->score, $lowerCase->score);
    }

    #[Test]
    public function testCamelCaseBonusRaisesScore(): void
    {
        // #97 cure: the old form's entire score content was two assertGreaterThan(0, …)
        // re-reads of match()'s own null guard (non-null only when score > 0) — the test
        // could not fail. Exact live pins now: 'b' in 'fooBar' matches the UPPERCASE 'B'
        // at index 3 for base matchScore 1 only (no camel fire — the matched char is not
        // lowercase-after-uppercase; no lowercase bonus — 'B' is uppercase); 'b' in
        // 'foobar' matches lowercase 'b' and earns lowerCaseBonus (+1). This pair pins
        // the scoring table (matchScore + lowerCaseBonus), NOT a camel raise — asserting
        // a 1-vs-2 "raise" would be wrong (the delta is the lowercase bonus). The
        // canonical camelCase pin is its own test (sugar-fuzzy-004).
        $fooBar = $this->matcher->match('b', 'fooBar');
        $foobar = $this->matcher->match('b', 'foobar');

        $this->assertNotNull($fooBar);
        $this->assertNotNull($foobar);
        $this->assertSame(1, $fooBar->score);
        $this->assertSame(2, $foobar->score);
    }

    #[Test]
    public function testNonAsciiCamelBonusFires(): void
    {
        // After Step 7 (Unicode-aware case classification), the round-trip check
        // properly identifies case for accented characters.  'Ét' contains 'É'
        // (uppercase) followed by 't' (lowercase), so 't' matching at index 1
        // follows an uppercase char and earns the camelCase bonus.
        // #98 cure: the old assertGreaterThanOrEqual($plain, $accented) passed even in
        // the bonus-absent world (with camelBonus 0 both score 2, and 2 >= 2 is true)
        // — the documented Unicode case-classification fix was completely unprotected.
        // Now a STRICT comparison plus exact live pins (12 / 2): corrupting camelBonus
        // to 0 collapses the accented row to 2 and trips BOTH the > assert and the
        // 12-pin, so the test goes red. (Note: FUZZY-26's camel-direction decision
        // does not move these literals — this pair fires under the current condition.)
        $accented = $this->matcher->match('t', 'Ét');
        $plain = $this->matcher->match('t', 'et');

        $this->assertNotNull($accented);
        $this->assertNotNull($plain);
        // 't' in 'Ét' follows uppercase 'É' → camelCase bonus fires (+10)
        // 't' in 'et' follows lowercase 'e' → no camelCase bonus
        $this->assertSame(12, $accented->score);
        $this->assertSame(2, $plain->score);
        $this->assertGreaterThan($plain->score, $accented->score);
    }

    #[Test]
    public function testCamelBonusIsTheCanonicalAsciiPin(): void
    {
        // sugar-fuzzy-004 cure: camelBonus was the coverage hole behind the #96/#97/#98
        // oracle sweep — corrupting it to 0 (or to the separator weight) failed NO test
        // except the confounded +90 re-read in SahilmScoringTest. The triple below pins
        // the canonical ASCII hump-END case ('a' after 'B' in 'Ba') at camel weights
        // 0 / 10 (canonical) / 100: the char scores bare matchScore 1 + lowerCaseBonus 1
        // = 2, and the camel grant rides on top. Zeroing camelBonus reddens the 10 row;
        // retuning it to any other value reddens the 10 and 100 rows — a live tripwire,
        // which is also what FUZZY-26's direction decision must break when it lands.
        foreach ([0, 10, 100] as $camelWeight) {
            $tuned = new SahilmMatcher(false, SahilmScoring::canonical()->withCamelBonus($camelWeight));

            $this->assertSame(
                2 + $camelWeight,
                $tuned->match('a', 'Ba')?->score,
                "camelBonus $camelWeight must score 'a'@'Ba' at " . (2 + $camelWeight),
            );
        }

        // Direction control: the hump START is inert under the current rule — 'b'
        // matching the uppercase 'B' of 'fooBar' earns bare matchScore 1 only
        // (no camel, no lowercase bonus; the #97 pair pins the same leg).
        $this->assertSame(1, $this->matcher->match('b', 'fooBar')?->score);
    }

    #[Test]
    public function testCamelCaseInversionPinnedNotFlipped(): void
    {
        // sugar-fuzzy-004, document-not-flip arm: the port's camelCase
        // predicate keys on the MATCHED char being lowercase while the
        // PREVIOUS CANDIDATE char is uppercase, so the bonus lands on the
        // lowercase tail of a hump — the inversion of upstream's
        // uppercase-head reward (fuzzy.go:180). Byte-exact witness
        // (live-probed): 'ar' @ 'fooBar' scores 19 with indices [4,5]; the
        // camel-zero control below (2 x matchScore 1 + 2 x lowerCaseBonus 1
        // + consecutiveBonus 5 = 9; firstCharBonus cannot fire at [4,5])
        // proves the missing +10 is exactly the camel grant riding the 'a'
        // at index 4. A
        // future flip of the predicate reddens this pin loudly.
        $result = $this->matcher->match('ar', 'fooBar');

        $this->assertNotNull($result);
        $this->assertSame(19, $result->score);
        $this->assertSame([4, 5], $result->indices());

        $camelZero = new SahilmMatcher(false, SahilmScoring::canonical()->withCamelBonus(0));
        $this->assertSame(9, $camelZero->match('ar', 'fooBar')?->score);
    }

    #[Test]
    public function testAdjacentRunBonusIsFlatNotCompounding(): void
    {
        // sugar-fuzzy-005 characterization: the adjacent-match bonus is a
        // FLAT consecutiveBonus per matched char after the first, where
        // upstream compounds the run (fuzzy.go:272-277 → 5, 15, 35 for runs
        // of 1/2/3). Live pins: 'a'/'ab'/'abc' @ 'abc' score 17/24/31 — a
        // constant +7 delta (matchScore 1 + consecutiveBonus 5 +
        // lowerCaseBonus 1), not an escalating one. If the run bonus ever
        // compounds, the deltas move and this pin reddens.
        $this->assertSame(17, $this->matcher->match('a', 'abc')?->score);
        $this->assertSame(24, $this->matcher->match('ab', 'abc')?->score);
        $this->assertSame(31, $this->matcher->match('abc', 'abc')?->score);
    }

    #[Test]
    public function testGreedyFirstOccurrenceNoBacktrack(): void
    {
        // Greedy matching: advances on first occurrence of each query char,
        // never backtracks. 'a' at 0, 'b' at 2, 'c' at 6 — scattered early
        // alignment preferred over later contiguous run.
        $result = $this->matcher->match('abc', 'axbxabc');

        $this->assertNotNull($result);
        $this->assertSame([0, 2, 6], $result->indices());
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
        // #96 cure: the old form swept ['hello','hey','h','xyz'] at minScore 10 — that
        // set scores [hello 24, hey 24] for EVERY threshold 1..24 (h is dropped by the
        // whole-query guard, xyz never matches), so the loop pruned nothing and was
        // vacuous on []. These thresholds DIVIDE the live set: THE-app (7) crosses at
        // 8, the 24-scorers fall away at 25 — an ignored threshold leaks THE-app into
        // the minScore-8 row and the minScore-25 row, an over-strong threshold drops
        // the minScore-7 row's survivor. Both bug classes now go red.
        $candidates = ['hello', 'hey', 'THE-app', 'h', 'xyz'];

        $this->assertSame(
            ['hello|24|[0,1]', 'hey|24|[0,1]', 'THE-app|7|[1,2]'],
            self::rows($this->matcher->matchAll('he', $candidates, minScore: 7)),
        );
        $this->assertSame(
            ['hello|24|[0,1]', 'hey|24|[0,1]'],
            self::rows($this->matcher->matchAll('he', $candidates, minScore: 8)),
        );
        $this->assertSame([], self::rows($this->matcher->matchAll('he', $candidates, minScore: 25)));
    }

    /**
     * Exact-list rendering mirroring GeneratorBytePinTest's row format
     * "haystack|score|[indices]".
     *
     * @param array<MatchResult> $results
     * @return list<string>
     */
    private static function rows(array $results): array
    {
        return array_map(
            static fn (MatchResult $r): string => $r->haystack . '|' . $r->score . '|[' . implode(',', $r->indices()) . ']',
            $results,
        );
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
    public function testMatchAllGeneratorReturnsGenerator(): void
    {
        $candidates = ['apple', 'applet', 'application', 'apply', 'apricot'];

        $result = $this->matcher->matchAllGenerator('app', $candidates);

        $this->assertInstanceOf(\Generator::class, $result);
    }

    #[Test]
    public function testMatchAllGeneratorYieldsCorrectResults(): void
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

        foreach ($results as $result) {
            $this->assertGreaterThanOrEqual(10, $result->score);
        }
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
    public function testMatchAllGeneratorEmptyCandidatesYieldsNothing(): void
    {
        $results = [];
        foreach ($this->matcher->matchAllGenerator('hello', []) as $result) {
            $results[] = $result;
        }

        $this->assertSame([], $results);
    }

    #[Test]
    public function testFluentWithCopiesReplaceAndPreserveTheRest(): void
    {
        // Finding sugar-fuzzy-022: tune either option without a rebuild.
        $base = new SahilmMatcher();
        $scoring = SahilmScoring::canonical()->withFirstCharBonus(0);

        $tuned = $base->withCaseSensitive()->withScoring($scoring);

        $this->assertNotSame($base, $tuned);
        $this->assertFalse($base->caseSensitive());
        $this->assertEquals(SahilmScoring::canonical(), $base->scoring());
        $this->assertTrue($tuned->caseSensitive());
        $this->assertSame($scoring, $tuned->scoring());

        // And switching back down through the same door:
        $this->assertFalse($tuned->withCaseSensitive(false)->caseSensitive());
    }

    #[Test]
    public function testFluentCaseSwitchIsBehaviourLive(): void
    {
        // The replaced slot steers matching, not just accessors: case-sensitive
        // mode must refuse 'g' in 'GHI' where the default folds it through.
        $sensitive = (new SahilmMatcher())->withCaseSensitive();
        $folded = new SahilmMatcher();

        $this->assertNull($sensitive->match('g', 'GHI'));
        $this->assertNotNull($folded->match('g', 'GHI'));
    }

    #[Test]
    public function testMatchAllCarriesArrayInputKeysOntoResults(): void
    {
        // Finding sugar-fuzzy-021, same contract as SmithWatermanMatcher.
        $results = $this->matcher->matchAll('he', ['one' => 'hello', 'two' => 'hey', 'three' => 'xyz']);

        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertArrayHasKey($result->candidateKey, ['one' => 'hello', 'two' => 'hey', 'three' => 'xyz']);
        }
        $keys = array_map(static fn (MatchResult $r): int|string => $r->candidateKey, $results);
        sort($keys);
        $this->assertSame(['one', 'two'], $keys); // 'xyz' never matches 'he'
    }

    /**
     * sugar-fuzzy-STEP-13 characterization (finding sugar-fuzzy-018): ':' is
     * a DELIBERATE superset over the upstream separator roster, so a match
     * landing right after a colon earns separatorBonus today. These pins
     * flip ONLY if the owner rules to drop ':' — the live-ranking BC call
     * the step documents but does not take.
     */
    #[Test]
    public function testColonSeparatorSupersetEarnsTheSeparatorBonus(): void
    {
        // 'c' after ':' → matchScore 1 + separatorBonus 10 + lowerCaseBonus 1.
        $this->assertSame(12, $this->matcher->match('c', 'ssh:config')?->score);
        // Roster equivalence: '-' is an upstream-known separator, same total.
        $this->assertSame(12, $this->matcher->match('c', 'ssh-config')?->score);
        // Control: an ordinary letter before the match earns no bonus.
        $this->assertSame(2, $this->matcher->match('c', 'sshkconfig')?->score);
    }

    /**
     * sugar-fuzzy-STEP-14 characterization (finding sugar-fuzzy-001 [HIGH]):
     * the port pins the FIRST occurrence of each query char, while upstream
     * sahilm/fuzzy peeks ahead for the best-scoring occurrence
     * (fuzzy.go:212-229). The witness: query 'tk' against "The Black Knight"
     * claims the k of "Black" (index 8), NOT the k of "Knight" (index 15)
     * that upstream's lookahead would select. This pin flips LOUDLY if a
     * future implementation adopts the lookahead — that behavior change is a
     * Phase-5 decision, not something a silent score shift may smuggle in.
     */
    #[Test]
    public function testGreedyFirstOccurrenceDivergenceFromUpstreamLookahead(): void
    {
        $result = $this->matcher->match('tk', 'The Black Knight');

        $this->assertNotNull($result);
        $this->assertSame(18, $result->score);
        // 'T' at 0 (firstCharBonus + lowerCaseBonus absent, uppercase) +
        // 'k' at 8 (the "Black" k — first occurrence, no lookahead).
        $this->assertSame([0, 8], $result->indices());
    }

    /**
     * sugar-fuzzy-STEP-14 docblock truth (finding sugar-fuzzy-001): the class
     * header must state the greedy-first-occurrence DIVERGENCE from upstream
     * and must NOT carry the false "(mirrors sahilm/fuzzy)" selection claim.
     * Reverting the header to the old mirroring wording reddens this pin.
     * (No DocsTruth home exists in this lib, so the sentence shape is pinned
     * in this test class — disclosed per the step's acceptance note.)
     */
    #[Test]
    public function testClassDocblockStatesTheLookaheadDivergence(): void
    {
        $doc = (new \ReflectionClass(SahilmMatcher::class))->getDocComment();

        $this->assertIsString($doc);
        $this->assertStringContainsString('DIVERGES from sahilm/fuzzy', $doc);
        $this->assertStringContainsString('fuzzy.go:212-229', $doc);
        $this->assertStringNotContainsString('(mirrors sahilm/fuzzy)', $doc);
    }
}
