<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\ScoringProfile;

#[CoversClass(SmithWatermanMatcher::class)]
final class SmithWatermanCapsTest extends TestCase
{
    #[Test]
    public function testNewForwardsEveryConstructorOption(): void
    {
        $profile = ScoringProfile::lenient();
        $m = SmithWatermanMatcher::new($profile, maxQueryLength: 5, maxCandidateLength: 11, requireFullQuery: true);

        $this->assertSame($profile, $m->profile());
        $this->assertSame(5, $m->maxQueryLength());
        $this->assertSame(11, $m->maxCandidateLength());
        $this->assertTrue($m->requiresFullQuery());
    }

    #[Test]
    public function testNewDefaultsMatchTheConstructor(): void
    {
        $this->assertEquals(new SmithWatermanMatcher(), SmithWatermanMatcher::new());
        $m = SmithWatermanMatcher::new();
        $this->assertSame(SmithWatermanMatcher::DEFAULT_MAX_QUERY_LENGTH, $m->maxQueryLength());
        $this->assertSame(SmithWatermanMatcher::DEFAULT_MAX_CANDIDATE_LENGTH, $m->maxCandidateLength());
        $this->assertFalse($m->requiresFullQuery());
    }

    #[Test]
    public function testNewRejectsInvalidCaps(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Length caps must be >= 1');
        SmithWatermanMatcher::new(maxCandidateLength: 0);
    }

    #[Test]
    public function testDefaultQueryCapTruncatesAPastedQuery(): void
    {
        $cap = SmithWatermanMatcher::DEFAULT_MAX_QUERY_LENGTH;
        $this->assertSame(128, $cap);

        $m = new SmithWatermanMatcher();
        $head = str_repeat('ab', intdiv($cap, 2));
        $candidate = $head . 'tail';
        $query = $head . 'zzzzzzzzzz';

        // Everything past the cap is ignored: the result equals the head-only
        // alignment, while the needle stays what the caller passed.
        $long = $m->match($query, $candidate);
        $head = $m->match($head, $candidate);
        $this->assertNotNull($long);
        $this->assertNotNull($head);
        $this->assertSame($query, $long->needle);
        $this->assertSame($head->score, $long->score);
        $this->assertSame($head->matchedIndices, $long->matchedIndices);
    }

    /**
     * Regression: an at-cap match() used to build two nested PHP int matrices
     * (score + traceback), ~40 MB for 1000×1000. The traceback is now one
     * byte per cell and the scores two rows.
     */
    #[Test]
    public function testAtCapMatchMemoryIsBounded(): void
    {
        $m = new SmithWatermanMatcher(maxQueryLength: 1000, maxCandidateLength: 1000);
        $text = str_repeat('ab', 500);

        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $result = $m->match($text, $text);
        $peak = memory_get_peak_usage() - $baseline;

        $this->assertNotNull($result);
        $this->assertCount(1000, $result->matchedIndices);
        $this->assertLessThan(8 * 1024 * 1024, $peak, sprintf('at-cap match peaked at %.1f MB', $peak / 1048576));
    }

    #[Test]
    public function testHugeCandidateIsBoundedByTheCap(): void
    {
        $m = new SmithWatermanMatcher();
        $candidate = 'needle' . str_repeat('x', 200_000);

        $start = microtime(true);
        $result = $m->match('needle', $candidate);
        $elapsed = microtime(true) - $start;

        $this->assertNotNull($result);
        $this->assertSame([0, 1, 2, 3, 4, 5], $result->matchedIndices);

        // Tripwire (fenced, FUZZY-10 — same opt-in contract as
        // PerformanceTest::assertWithinPerfBudget; a loaded K=24 runner must
        // not fail the suite on wall-clock alone).
        $this->assertWithinPerfBudget($elapsed, 'SmithWaterman capped match on hostile candidate');
    }

    /**
     * Dead cell (finding sugar-fuzzy-011): under full-query mode an over-cap
     * query can never be fully covered after truncation, so it matches
     * NOTHING — not even its own exact copy. Pinned so the behavior is a
     * documented contract, and escaped by the introspection doors below.
     */
    #[Test]
    public function testFullQueryOverCapQueryMatchesNothingEvenItsOwnExactCopy(): void
    {
        $m = SmithWatermanMatcher::forFiltering();

        $this->assertNull($m->match(str_repeat('x', 129), str_repeat('x', 129)));
        // The boundary itself is alive: exactly at the cap the exact copy matches.
        $this->assertNotNull($m->match(str_repeat('x', 128), str_repeat('x', 128)));
    }

    #[Test]
    public function testExceedsQueryCapAnswersAtTheCapAndCountsCodePoints(): void
    {
        $m = SmithWatermanMatcher::forFiltering();

        $this->assertFalse($m->exceedsQueryCap(str_repeat('x', SmithWatermanMatcher::DEFAULT_MAX_QUERY_LENGTH)));
        $this->assertTrue($m->exceedsQueryCap(str_repeat('x', SmithWatermanMatcher::DEFAULT_MAX_QUERY_LENGTH + 1)));

        // Same counting as the truncation site: code points, not bytes. A
        // byte-counting door would call this 512-byte string over the cap;
        // prepareQuery() does not truncate it either.
        $this->assertFalse($m->exceedsQueryCap(str_repeat('🎉', 128)));
        $this->assertTrue($m->exceedsQueryCap(str_repeat('🎉', 129)));
    }

    #[Test]
    public function testExceedsCandidateCapAnswersAtTheCapAndCountsCodePoints(): void
    {
        $m = SmithWatermanMatcher::forFiltering();

        $this->assertFalse($m->exceedsCandidateCap(str_repeat('x', SmithWatermanMatcher::DEFAULT_MAX_CANDIDATE_LENGTH)));
        $this->assertTrue($m->exceedsCandidateCap(str_repeat('x', SmithWatermanMatcher::DEFAULT_MAX_CANDIDATE_LENGTH + 1)));

        // Code points, not bytes — the emoji string is 4000 bytes but exactly
        // at the cap, so it is searched whole.
        $this->assertFalse($m->exceedsCandidateCap(str_repeat('🎉', 1000)));
        $this->assertTrue($m->exceedsCandidateCap(str_repeat('🎉', 1001)));
    }

    /** The doors answer against the instance's caps, not the default constants. */
    #[Test]
    public function testCapDoorsRespectCustomCaps(): void
    {
        $m = new SmithWatermanMatcher(maxQueryLength: 5, maxCandidateLength: 7);

        $this->assertFalse($m->exceedsQueryCap('abcde'));
        $this->assertTrue($m->exceedsQueryCap('abcdef'));
        $this->assertFalse($m->exceedsCandidateCap('abcdefg'));
        $this->assertTrue($m->exceedsCandidateCap('abcdefgh'));
    }

    private function assertWithinPerfBudget(float $elapsed, string $context): void
    {
        $budget = getenv('SUGARFUZZY_PERF_BUDGET');

        if ($budget === false || $budget === '' || !is_numeric($budget)) {
            return;
        }

        $this->assertLessThan((float) $budget, $elapsed, sprintf(
            '%s took %.3fs — over the armed %ss budget',
            $context,
            $elapsed,
            $budget
        ));
    }
}
