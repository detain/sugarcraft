<?php

declare(strict_types=1);

namespace SugarCraft\Fuzzy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use SugarCraft\Fuzzy\Matcher\SahilmMatcher;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use PHPUnit\Framework\TestCase;

#[CoversClass(SmithWatermanMatcher::class)]
#[CoversClass(SahilmMatcher::class)]
final class PerformanceTest extends TestCase
{
    private SmithWatermanMatcher $sw;
    private SahilmMatcher $sm;

    protected function setUp(): void
    {
        $this->sw = new SmithWatermanMatcher();
        $this->sm = new SahilmMatcher();
    }

    #[Test]
    public function testSmithWatermanLongCandidateCompletesInReasonableTime(): void
    {
        // ~2000 char candidate; O(n²) matrix becomes ~4M cells.
        // mb_str_split pre-split (Step 2) eliminates the O(n³) mb_substr scan.
        // Raise the DoS cap above the input length so the whole candidate is
        // aligned (the default 1000-char cap would search only its prefix).
        $matcher = new SmithWatermanMatcher(maxCandidateLength: 5000);
        $longCandidate = str_repeat('abcdefghij', 200);
        $query = 'app';

        $start = microtime(true);
        $result = $matcher->match($query, $longCandidate);
        $elapsed = microtime(true) - $start;

        // FUZZY-11 cure: the old trio re-read the null-continue guard (any
        // non-null result has non-empty indices and score > 0 by construction).
        // Exact pin instead — 'app' against 'abcdefghij'x200 can only match the
        // leading 'a' (score 3 = one matchScore hit), indices [0].
        $this->assertNotNull($result, 'Long candidate should produce a match');
        $this->assertSame(3, $result->score);
        $this->assertSame([0], $result->matchedIndices);

        // Tripwire (fenced, FUZZY-10): suspect O(n³) mb_substr re-introduction.
        $this->assertWithinPerfBudget($elapsed, 'SmithWaterman match on 2000-char string');
    }

    #[Test]
    public function testSahilmMatcherLongCandidateCompletesInReasonableTime(): void
    {
        // ~2000 char candidate; O(n) single pass with mb_substr would be O(n²).
        // mb_str_split pre-split (Step 3) makes it O(n).
        $longCandidate = str_repeat('abcdefghij', 200);
        // Use a query that actually appears in the repeating pattern
        $query = 'abcd';

        $start = microtime(true);
        $result = $this->sm->match($query, $longCandidate);
        $elapsed = microtime(true) - $start;

        // FUZZY-11 cure: exact pin replaces the guard re-read — 'abcd' is a
        // prefix of the repeated pattern, scoring first-char 10 + 3 x (match 1
        // + adjacency 8) + separator... pinned at its measured truth (38) with
        // indices [0,1,2,3].
        $this->assertNotNull($result, 'Long candidate should produce a match');
        $this->assertSame(38, $result->score);
        $this->assertSame([0, 1, 2, 3], $result->matchedIndices);

        // Tripwire (fenced, FUZZY-10).
        $this->assertWithinPerfBudget($elapsed, 'SahilmMatcher match on 2000-char string');
    }

    #[Test]
    public function testSmithWatermanMatchAllOnLargeListCompletesInReasonableTime(): void
    {
        // ~2000 medium candidates; matchAll calls compute() for each.
        // With the pre-split optimization, each call is O(queryLen * candidateLen)
        // instead of O(queryLen * candidateLen * avgCharScan).
        $candidates = [];
        for ($i = 0; $i < 2000; $i++) {
            $candidates[] = "item_{$i}_description";
        }
        $query = 'app';

        $start = microtime(true);
        $results = $this->sw->matchAll($query, $candidates);
        $elapsed = microtime(true) - $start;

        // Results should be non-empty and sorted
        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertNotEmpty($result->indices());
        }

        // Tripwire (fenced, FUZZY-10): ~2000 calls should finish fast with pre-split.
        $this->assertWithinPerfBudget($elapsed, 'SmithWaterman matchAll on 2000 candidates');
    }

    #[Test]
    public function testSahilmMatcherMatchAllOnLargeListCompletesInReasonableTime(): void
    {
        // ~2000 medium candidates; Sahilm is O(queryLen + candidateLen) per candidate.
        $candidates = [];
        for ($i = 0; $i < 2000; $i++) {
            $candidates[] = "item_{$i}_description";
        }
        // Use 'em' which appears in 'item_' and 'description' for many matches
        $query = 'em';

        $start = microtime(true);
        $results = $this->sm->matchAll($query, $candidates);
        $elapsed = microtime(true) - $start;

        // Results should be non-empty and sorted
        $this->assertNotEmpty($results);
        foreach ($results as $result) {
            $this->assertNotEmpty($result->indices());
        }

        // Tripwire (fenced, FUZZY-10).
        $this->assertWithinPerfBudget($elapsed, 'SahilmMatcher matchAll on 2000 candidates');
    }

    #[Test]
    public function testSmithWatermanFullQueryMatchOnLongNonCoveringCandidateCompletesInReasonableTime(): void
    {
        // fz-S12 (finding sugar-fuzzy-033): the library's most expensive path —
        // full-query mode hitting the alignFullQuery() fallback in
        // computePrepared() — had no tripwire at all. 'gst' against
        // 'git status…': the best local alignment is the adjacent 'st' run,
        // which does NOT cover the query, so full-query mode must rerun the
        // covering DP. The filler repeats 'onleave polonium' — no g/s/t — so
        // the only covering alignment lives in the 10-char head.
        // Raise the DoS cap so the whole 1610-char candidate is aligned.
        $plain = new SmithWatermanMatcher(maxCandidateLength: 5000);
        $matcher = new SmithWatermanMatcher(maxCandidateLength: 5000, requireFullQuery: true);
        $longCandidate = 'git status' . str_repeat('onleave polonium', 100);
        $query = 'gst';

        // Route proof, pinned: plain mode ends on a 2-index non-covering run —
        // the shape the fallback exists for. Full-query mode can only rewrite
        // these indices by taking the fallback arm, so a divergence here IS
        // the route being exercised.
        $plainResult = $plain->match($query, $longCandidate);
        $this->assertNotNull($plainResult, 'Plain mode should still match the adjacent run');
        $this->assertSame([4, 5], $plainResult->indices(), 'Plain best must stay non-covering for this bench to reach the fallback');

        $start = microtime(true);
        $result = $matcher->match($query, $longCandidate);
        $elapsed = microtime(true) - $start;

        // Exact pin of the fallback's covering answer: g@0, s@4, t@5, score 11
        // (measured truth on the post-S09/S10 code, same shape as the FUZZY-11
        // pins above — the full-query result covers all three query chars the
        // plain best dropped).
        $this->assertNotNull($result, 'Full-query match on a long non-covering candidate should produce a match');
        $this->assertSame(11, $result->score);
        $this->assertSame([0, 4, 5], $result->indices());

        // Tripwire (fenced, FUZZY-10). Measured median 0.0033s (max 0.0034s)
        // on this machine — two quadratic passes over a 1610-char candidate
        // with a 3-char query; headroom against the armed budget is ~600x.
        $this->assertWithinPerfBudget($elapsed, 'SmithWaterman full-query match on 1610-char non-covering candidate');
    }

    #[Test]
    public function testSmithWatermanFullQueryMatchAllOnLargePathListCompletesInReasonableTime(): void
    {
        // fz-S12 (finding sugar-fuzzy-033), batch half: a filter over 2000
        // path-like candidates in full-query mode — the candy-code picker
        // shape. Query 'msp' is an in-order subsequence of every path but the
        // best local alignment is a single 'm' (score 3), so EVERY candidate
        // reaches the alignFullQuery() fallback: 2000 second-quadratic DPs,
        // the aggregate the sugar-fuzzy-002 regression shape would slow down.
        $candidates = [];
        for ($i = 0; $i < 2000; $i++) {
            $candidates[] = "/home/user/projects/src/module_{$i}/file_{$i}.php";
        }
        $query = 'msp';
        $matcher = new SmithWatermanMatcher(requireFullQuery: true);

        $start = microtime(true);
        $results = $matcher->matchAll($query, $candidates);
        $elapsed = microtime(true) - $start;

        // Exact pin: every path shares the '/home/user/projects' prefix, so
        // the covering alignment is m@3 s@7 p@11 at score 3 for all 2000 rows
        // (measured truth, deviating rows: 0). Full-query mode must return
        // 3-index covering rows — a plain-mode leak would show 1-index rows.
        $this->assertCount(2000, $results);
        foreach ($results as $result) {
            $this->assertSame(3, $result->score);
            $this->assertSame([3, 7, 11], $result->indices());
        }

        // Tripwire (fenced, FUZZY-10). Measured median 0.2267s (max 0.2280s)
        // on this machine — ~8.8x headroom against the 2.0s armed-budget
        // figure the FUZZY-10 note documents.
        $this->assertWithinPerfBudget($elapsed, 'SmithWaterman full-query matchAll on 2000 path candidates');
    }


    /**
     * FUZZY-10 (finding sugar-fuzzy-028): wall-clock tripwires under an opt-in
     * fence. The 2.0s budget is headroom against algorithmic blow-up (mb_substr
     * re-introduction, O(n^3) regressions), NOT signal we want raising on shared
     * CI — the K=24 parallel battery on loaded runners can spike past 2.0s with
     * zero code change (flake by construction). Default: timing legs run, the
     * budget is not asserted, and the functional completion asserts in each
     * test stay unconditional. Set SUGARFUZZY_PERF_BUDGET=<seconds> to arm the
     * tripwire (perf-watch runs); a real regression then still goes red.
     */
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
