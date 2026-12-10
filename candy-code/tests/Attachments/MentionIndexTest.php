<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Attachments;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Attachments\MentionIndex;
use SugarCraft\Fuzzy\Matcher\SmithWatermanMatcher;
use SugarCraft\Fuzzy\ScoringProfile;

/**
 * TUI-1 (plan_comparison): the per-project file list and its fuzzy ranking.
 *
 * Fixtures are real `git init` roots (the listing is literally
 * `ls-files -z --cached --others --exclude-standard`, so a fake FS cannot
 * exercise it) built under a private temp dir and dropped in tearDown.
 * Every test calls {@see MentionIndex::forget()} around itself: the memo is
 * process-global on purpose, and a leaked listing would make the suite
 * order-dependent.
 */
final class MentionIndexTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        MentionIndex::forget();
        $this->root = \sys_get_temp_dir() . '/w2b-index-' . uniqid('r', true);
        mkdir($this->root . '/src', 0777, true);
        mkdir($this->root . '/deep/nested', 0777, true);
        exec('git init --quiet ' . escapeshellarg($this->root) . ' 2>&1');
        foreach (['src/Chat.php', 'src/Renderer.php', 'src/input_parser.php', 'index.php', 'deep/nested/thing.php'] as $rel) {
            file_put_contents($this->root . '/' . $rel, '');
        }
    }

    protected function tearDown(): void
    {
        MentionIndex::forget();
        exec('rm -rf ' . escapeshellarg($this->root) . ' 2>&1');
    }

    public function testItListsTrackedAndUntrackedFilesInPathOrder(): void
    {
        // No `git add` anywhere: --others is what carries a fresh repo, and
        // it is also the only way a just-created file reaches the popup.
        $this->assertSame([
            'deep/nested/thing.php',
            'index.php',
            'src/Chat.php',
            'src/Renderer.php',
            'src/input_parser.php',
        ], MentionIndex::files($this->root));
    }

    public function testItHonoursTheStandardIgnores(): void
    {
        // The star is spelled through chr(42) on purpose: a glob-shaped
        // string literal here would join the GlobDialect differential
        // corpus and drift its pinned pair figure.
        file_put_contents($this->root . '/.gitignore', 'secret' . chr(42) . "\n");
        file_put_contents($this->root . '/secret.env', '');

        $listed = MentionIndex::files($this->root);

        $this->assertNotContains('secret.env', $listed);
        $this->assertContains('.gitignore', $listed, 'the ignore file itself is a candidate like any other');
    }

    public function testABasenameHitOutranksAnIncidentalPathHit(): void
    {
        $rows = MentionIndex::rank('cha', $this->root);

        $this->assertSame(['src/Chat.php'], array_column($rows, 'path'));
        $this->assertSame('Chat.php', $rows[0]['subject'], 'the basename carries the match, so the basename is the highlight subject');
        $this->assertSame([0, 1, 2], $rows[0]['indices'], 'c-h-a codepoints of Chat.php');
    }

    public function testAPartialInsideTheDirectoryOnlyHighlightsTheWholePath(): void
    {
        $rows = MentionIndex::rank('nest/th', $this->root);

        $this->assertSame(['deep/nested/thing.php'], array_column($rows, 'path'));
        $this->assertSame('deep/nested/thing.php', $rows[0]['subject'], 'no basename match exists, so the path is the subject');
    }

    public function testScoresBreakTiesByTheShorterPathFirst(): void
    {
        $rows = MentionIndex::rank('in', $this->root);
        $paths = array_column($rows, 'path');

        $this->assertContains('index.php', $paths);
        $this->assertContains('src/input_parser.php', $paths);
        $this->assertLessThan(array_search('src/input_parser.php', $paths, true), array_search('index.php', $paths, true));
    }

    public function testNothingRanksForAQueryNoFileContainsInOrder(): void
    {
        $this->assertSame([], MentionIndex::rank('zzqx', $this->root));
    }

    /**
     * TUI-1 (plan_comparison): `rank()` must APPLY its `$limit` — on the cold
     * memo-miss, where the store statement used to hand back the whole
     * ranking it had just written, and on every later call, where the memo
     * keeps a bounded stored window (up to POPUP_LIMIT+1 rows — five here,
     * this fixture is small) and each answer is sliced to its own limit. A
     * cold frame that showed every match while warm frames showed `POPUP_LIMIT`
     * moved the popup's wrap-count between the first `@` and the next.
     */
    public function testTheLimitIsAppliedColdAndWarmAndIsNotBakedIntoTheMemo(): void
    {
        $this->assertCount(5, MentionIndex::rankPaths('php', MentionIndex::files($this->root), 100), 'fixture: five tracked paths match "php", more than the limits below');

        $cold = MentionIndex::rank('php', $this->root, 3);
        $this->assertCount(3, $cold, 'the cold miss honoured neither the argument nor its own default shape');

        $warm = MentionIndex::rank('php', $this->root, 3);
        $this->assertSame($cold, $warm, 'the warm answer is byte-identical to the cold one');

        $tighter = MentionIndex::rank('php', $this->root, 2);
        $this->assertSame(\array_slice($cold, 0, 2), $tighter, 'a later call with a tighter limit slices the SAME stored window — the answer is the slice');

        $this->assertCount(5, MentionIndex::rank('php', $this->root), 'and the default limit still sees the whole fixture');
    }

    public function testTheEmptyPartialHeadsTheSortedListing(): void
    {
        $rows = MentionIndex::rank('', $this->root);

        $this->assertSame(array_slice(MentionIndex::files($this->root), 0, MentionIndex::POPUP_LIMIT), array_column($rows, 'path'));
        $this->assertSame([], $rows[0]['indices'], 'nothing is highlighted when nothing was typed');
    }

    public function testANonGitRootListsTheWalkedListing(): void
    {
        // CC4-REST (2026-12-11): this pinned the OLD polarity — a non-git
        // root listed nothing and the popup stayed closed. The bounded
        // WorkspaceWalk listing now stands in; the walk's dotfile skip and
        // the shared sort-and-cap tail are the contract pinned here.
        $stray = $this->root . '-stray';
        mkdir($stray . ('/sub'), 0777, true);
        file_put_contents($stray . ('/loose.txt'), '');
        file_put_contents($stray . ('/sub/deep.txt'), '');
        file_put_contents($stray . ('/.hidden.txt'), '');

        // Sorted root-relative regular files, dotfile excluded.
        $this->assertSame(['loose.txt', 'sub/deep.txt'], MentionIndex::files($stray));
        $this->assertSame(['loose.txt'], array_column(MentionIndex::rank('loose', $stray), 'path'));

        \SugarCraft\Code\Attachments\WorkspaceWalk::forget($stray);
        exec('rm -rf ' . escapeshellarg($stray) . ' 2>&1');
    }

    public function testTheListingIsAMemoAndForgetRefreshesIt(): void
    {
        $this->assertNotContains('late.txt', array_map(static fn(string $p): string => basename($p), MentionIndex::files($this->root)));

        file_put_contents($this->root . '/late.txt', '');
        $this->assertNotContains('late.txt', array_map(static fn(string $p): string => basename($p), MentionIndex::files($this->root)), 'the memo holds until it is dropped');

        MentionIndex::forget($this->root);
        $this->assertContains('late.txt', array_map(static fn(string $p): string => basename($p), MentionIndex::files($this->root)));

        // n09 (PERF-B): the realpath-once law. rank() used to resolve the same
        // root twice per call — once inside files(), again for its memo key —
        // and because both spellings answer byte-identically, no behavioral
        // test can catch a re-spread. Pin the shape: each hot-path body
        // resolves realpath() exactly once and reaches the memo through the
        // shared listingOf tail.
        $lines = file((string) (new \ReflectionClass(MentionIndex::class))->getFileName());
        foreach (['files' => 'self::listingOf($key)', 'rank' => 'self::listingOf($rootReal)'] as $method => $tail) {
            $bound = new \ReflectionMethod(MentionIndex::class, $method);
            $body = implode('', array_slice($lines, $bound->getStartLine() - 1, $bound->getEndLine() - $bound->getStartLine() + 1));
            self::assertSame(1, substr_count($body, 'realpath('), $method . ' resolves realpath exactly once per call');
            self::assertStringContainsString($tail, $body, $method . ' feeds the memo through the shared listingOf tail');
        }
    }

    /**
     * m55 (CC-PERF-B MIN-1, adjudicated): the per-root drop must clear ALL
     * THREE memos, not just the listing. The review row claimed a method that
     * never existed (forgetFiles/$liveFiles — zero hits tree-wide) while
     * asserting the rank/lower legs stayed warm; the live loop at
     * {@see MentionIndex::forget()} does drop them — pin that so the claimed
     * asymmetry can never grow back, and pin the negative control that one
     * root's forget leaves the OTHER root's entries alone (a drop that
     * overshot would silently re-pay every other project's cold walk).
     */
    public function testForgettingARootDropsItsRankAndLowerMemoEntries(): void
    {
        $other = \sys_get_temp_dir() . '/w2b-index-' . uniqid('o', true);
        mkdir($other . '/src', 0777, true);
        exec('git init --quiet ' . escapeshellarg($other) . ' 2>&1');
        file_put_contents($other . '/src/Chat.php', '');

        try {
            MentionIndex::rank('cha', $this->root);
            MentionIndex::rank('cha', $other);
            $real = realpath($this->root);
            $otherReal = realpath($other);

            $files = (new \ReflectionProperty(MentionIndex::class, 'filesMemo'))->getValue();
            $lower = (new \ReflectionProperty(MentionIndex::class, 'lowerMemo'))->getValue();
            $this->assertArrayHasKey($real, $files, 'fixture: both roots are listed');
            $this->assertArrayHasKey($otherReal, $files);
            $this->assertArrayHasKey($real, $lower, 'fixture: both byte screens are memoized');
            $this->assertArrayHasKey($otherReal, $lower);
            $rankMemo = $this->currentRankMemo();
            $this->assertArrayHasKey($real . "\0" . 'cha', $rankMemo, 'fixture: both rank windows are memoized');
            $this->assertArrayHasKey($otherReal . "\0" . 'cha', $rankMemo);

            MentionIndex::forget($this->root);

            $files = (new \ReflectionProperty(MentionIndex::class, 'filesMemo'))->getValue();
            $lower = (new \ReflectionProperty(MentionIndex::class, 'lowerMemo'))->getValue();
            $rankMemo = $this->currentRankMemo();
            $this->assertArrayNotHasKey($real, $files, 'the dropped root loses its listing');
            $this->assertArrayNotHasKey($real, $lower, 'the dropped root loses its byte screen too');
            $this->assertArrayNotHasKey($real . "\0" . 'cha', $rankMemo, 'and its rank window — the leg the review row claimed was never cleared');
            $this->assertArrayHasKey($otherReal, $files, 'the other root keeps every leg');
            $this->assertArrayHasKey($otherReal, $lower);
            $this->assertArrayHasKey($otherReal . "\0" . 'cha', $rankMemo);
        } finally {
            exec('rm -rf ' . escapeshellarg($other) . ' 2>&1');
        }
    }

    /**
     * The one invalidation gap the m55 probe actually found: a root primed
     * then DELETED no longer resolves, and the old false-guard skipped the
     * whole per-root drop — ghost entries in all three memos surviving a
     * forget that claimed to answer for them. The fix mirrors rank()'s own
     * `realpath ?: $root` keying (worst case: the caller's raw string names a
     * key the memos never used, and the unsets no-op).
     */
    public function testForgetStillDropsARootDeletedAfterItWasPrimed(): void
    {
        $canonical = realpath($this->root);
        $this->assertContains('src/Chat.php', array_column(MentionIndex::rank('cha', $this->root), 'path'), 'fixture: the cold popup lists the root');
        $this->assertArrayHasKey($canonical . "\0" . 'cha', $this->currentRankMemo(), 'fixture: the cold rank stored its window');

        exec('rm -rf ' . escapeshellarg($this->root) . ' 2>&1');
        // The rank() above realpath'd this path, and PHP caches that answer
        // for realpath_cache_ttl (120s here) — drop the entry or forget()
        // would still resolve the ghost and the fallback leg never runs.
        clearstatcache(true, $this->root);
        $this->assertFalse(realpath($this->root), 'fixture: the root is gone, so forget() must fall back to the caller string');

        // The canonical spelling is the only name the caller still has for a
        // deleted directory — and exactly the key all three memos were seeded
        // under — so the fallback leg is exercised the same way on any host
        // (/tmp being a symlink would otherwise split the two spellings).
        MentionIndex::forget($canonical);

        $this->assertSame([], array_filter(
            array_keys($this->currentRankMemo()),
            static fn(string $memoKey): bool => str_starts_with($memoKey, $canonical . "\0"),
        ), 'the rank window of the deleted root is gone');
        $this->assertArrayNotHasKey($canonical, (new \ReflectionProperty(MentionIndex::class, 'filesMemo'))->getValue() ?? [], 'and so are the listing and the screen');
        $this->assertArrayNotHasKey($canonical, (new \ReflectionProperty(MentionIndex::class, 'lowerMemo'))->getValue() ?? []);
    }

    /**
     * The stale-after-add leg on the RANK side (the listing side is pinned at
     * {@see self::testTheListingIsAMemoAndForgetRefreshesIt()}): a warm
     * window cannot see a file created after it was stored, and forgetting
     * the root lands the refresh through the memoized query too, screen and
     * all. Production reaches this drop by {@see \SugarCraft\Code\Host\TurnRunner::complete()}
     * at every turn end — the end-to-end turn shape is pinned by
     * tests/Host/TurnRunnerMentionFreshnessTest.php.
     */
    public function testAWarmRankWindowCannotSeeAFileAddedAfterItButTheDropRefreshesIt(): void
    {
        file_put_contents($this->root . '/late.php', '');
        $this->assertContains('late.php', array_column(MentionIndex::rank('late', $this->root), 'path'), 'fixture: the cold window lists what exists at the popup');

        file_put_contents($this->root . '/later.php', '');
        $this->assertNotContains('later.php', array_column(MentionIndex::rank('late', $this->root), 'path'), 'the warm window serves the pre-add order — the documented bounded staleness');

        MentionIndex::forget($this->root);
        $this->assertContains('later.php', array_column(MentionIndex::rank('late', $this->root), 'path'), 'the drop re-arms the cold walk and the new file lands');
    }

    public function testAMissingRootListsNothing(): void
    {
        $this->assertSame([], MentionIndex::files($this->root . '-nowhere'));
    }

    /**
     * TUI-1 round 2: the byte-screened fast path must be a DIFFERENTIAL, not
     * a reinterpretation. On every fixture this class can keep cheap (all
     * survivors inside the disclosed candidate budget, no certified flood),
     * rank()'s full answer must be byte-identical to what the legacy
     * every-file matcher walk produced before the screen existed — rows,
     * scores, highlight indices and tie order included. That equivalence is
     * the whole license for the pruning branches; if the ceiling algebra
     * ever stops holding (a profile change, a fold divergence, a screenable
     * that is not), the leg below reddens rather than silently reshuffling
     * the popup. The non-ASCII partial exercises the fail-open branch, and
     * the two unscreenable fixture files (byte-wise names) exercise the
     * manual bucket the fast path refuses to certify.
     */
    public function testTheScreenedRankingIsByteIdenticalToTheLegacyWalkWithinBudget(): void
    {
        mkdir($this->root . '/idx', 0777, true);
        mkdir($this->root . '/misc', 0777, true);
        mkdir($this->root . '/ünïcode', 0777, true);
        file_put_contents($this->root . '/idx/aXa.php', '');
        file_put_contents($this->root . '/misc/Strangé.php', '');
        file_put_contents($this->root . '/ünïcode/fïle.php', '');

        foreach (['a', 'cha', 'CHAT', 'php', 'in', 'f', 'nest/th', 'input_pa', 'src/cha', 'deep/nested/th', 'zzqx', 'ünï', 'cod', 'aXa', 'cha.php'] as $partial) {
            $this->assertSame(
                $this->legacyWalkRank($partial, MentionIndex::files($this->root)),
                MentionIndex::rank($partial, $this->root),
                "fast path diverged from the legacy walk for {$partial}",
            );
        }
    }

    /**
     * TUI-1 round 2, the prune branch: once the certified tier alone fills
     * the stored window, every weaker tier is dropped UNSCORED — exact by
     * the ceiling algebra (2U+L and 3U are both strictly below 3L for the
     * canonical profile, widths ≥ 2). The differential must still hold at
     * that boundary: the window rows are exactly the legacy ranking's head,
     * each with the certified score and the earliest-occurrence indices.
     * And the MEMO entry now stores only the window (RANK_MEMO_TOP_ROWS),
     * never the full ranking — 64 entries of 101 rows is a couple of MB,
     * 64 entries of 50k rows was the hundred-MB finding.
     */
    public function testTheWindowBranchHeadsTheLegacyRankingAndBoundsTheMemo(): void
    {
        mkdir($this->root . '/win', 0777, true);
        for ($i = 0; $i < 101; $i++) {
            // Half the names carry the needle at basename offset 0 and half
            // at offset 1, so the window pins the offset arithmetic too.
            file_put_contents($this->root . '/win/' . ($i % 2 === 0 ? "fxx{$i}" : "qfxx{$i}") . '.php', '');
        }
        // Two unscreenable decoys join the merge from the other side of the
        // screen. The tie certifies at 3L (its fold keeps f-x-x adjacent)
        // and rides the legacy head order exactly like the screened rows.
        // The LOSER covers the query only scattered (ä between the x's), so
        // its sub-3L row must never materialize inside the window — yet its
        // path sorts EARLY in its length group, so if the equality filter
        // stopped discriminating it would displace a real 57-point row from
        // the head the legacy walk puts first. That is the mutation this
        // fixture is built to catch.
        mkdir($this->root . '/ünï', 0777, true);
        file_put_contents($this->root . '/ünï/fxxï.php', '');
        mkdir($this->root . '/wex', 0777, true);
        file_put_contents($this->root . '/wex/fxäx.txt', '');

        $profile = ScoringProfile::canonical();
        $cover = 3 * $profile->matchScore + 2 * $profile->adjacentBonus;
        $oracle = $this->legacyWalkRank('fxx', MentionIndex::files($this->root));

        $rows = MentionIndex::rank('fxx', $this->root);

        $this->assertCount(MentionIndex::POPUP_LIMIT, $rows, 'the answer is the window sliced to the popup limit');
        $this->assertSame(\array_slice($oracle, 0, MentionIndex::POPUP_LIMIT), $rows, 'the pruned head must equal the legacy head row for row');
        foreach ($rows as $row) {
            $this->assertSame(3 * $cover, $row['score'], 'every window row sits at the certified 3L');
            $this->assertStringContainsStringIgnoringCase('fxx', $row['subject'], 'and every one of them really contains it in the basename');
        }

        $memo = $this->currentRankMemo();
        $entry = $memo[\realpath($this->root) . "\0" . 'fxx'];
        $this->assertCount(MentionIndex::POPUP_LIMIT + 1, $entry, 'the store keeps exactly the widest slice any caller takes, not the full ranking');
        $this->assertSame(\array_slice($entry, 0, 5), MentionIndex::rank('fxx', $this->root, 5), 'a warm tighter limit slices that same stored window');
    }

    /**
     * TUI-1 round 2: a caller asking for MORE than the stored window (only
     * fs.search's over-limit clamp can; the popup never does) is served the
     * full fresh ranking and NOT memoized — a bounded store and a wider
     * answer cannot share one entry, and the rare wide caller is allowed to
     * pay cold rather than evict everybody else.
     */
    public function testAWiderThanWindowCallerIsServedButNeverMemoized(): void
    {
        $wide = MentionIndex::rank('php', $this->root, MentionIndex::POPUP_LIMIT + 50);

        $this->assertSame($this->legacyWalkRank('php', MentionIndex::files($this->root)), $wide);
        $this->assertArrayNotHasKey(\realpath($this->root) . "\0" . 'php', $this->currentRankMemo(), 'the wide answer bypassed the store');

        MentionIndex::rank('php', $this->root, 5);
        $this->assertArrayHasKey(\realpath($this->root) . "\0" . 'php', $this->currentRankMemo(), 'the ordinary call beside it still memoizes normally');

        // And the cap is load-bearing on the branch that DOES produce a
        // ranking wider than the window: 150 directory-only hits leave the
        // certified bucket short, the short branch walks them all, and what
        // lands in the memo must be the bounded window — not 150 rows.
        mkdir($this->root . '/in', 0777, true);
        for ($i = 0; $i < 150; $i++) {
            file_put_contents($this->root . '/in/named' . $i . '.txt', '');
        }
        MentionIndex::forget($this->root);

        $full = $this->legacyWalkRank('in', MentionIndex::files($this->root));
        $this->assertGreaterThan(MentionIndex::POPUP_LIMIT + 1, \count($full), 'fixture: the ranking outgrows the window');

        $served = MentionIndex::rank('in', $this->root);
        $this->assertSame(\array_slice($full, 0, MentionIndex::POPUP_LIMIT), $served, 'the popup gets its slice of the full legacy head');

        $entry = $this->currentRankMemo()[\realpath($this->root) . "\0" . 'in'];
        $this->assertCount(MentionIndex::POPUP_LIMIT + 1, $entry, 'the store kept the window, not the whole 150-row ranking');
        $this->assertSame(\array_slice($entry, 0, MentionIndex::POPUP_LIMIT), $served, 'warm and cold read the one bounded entry');
        $this->assertCount(\count($full), MentionIndex::rank('in', $this->root, 200), 'the wide caller is served the entire legacy ranking, bypassed');
    }

    /**
     * TUI-1 round 2: the entry cap still bounds the CACHE as a whole — the
     * store shape shrank, the eviction ladder is unchanged, and this pins
     * that the FIFO head is what leaves.
     */
    public function testTheRankMemoStillEvictsTheOldestEntryPastSixtyFour(): void
    {
        $max = (new \ReflectionClass(MentionIndex::class))->getConstant('RANK_MEMO_MAX');
        $this->assertSame(64, $max, 'the documented entry cap');
        $seeds = [];
        for ($i = 0; $i < $max; $i++) {
            $seeds['seedroot' . "\0" . 'q' . $i] = [['path' => 's', 'subject' => 's', 'indices' => [], 'score' => 0]];
        }
        (new \ReflectionProperty(MentionIndex::class, 'rankMemo'))->setValue(null, $seeds);

        $rows = MentionIndex::rank('cha', $this->root);

        $memo = $this->currentRankMemo();
        $this->assertSame(['src/Chat.php'], array_column($rows, 'path'), 'fixture: the cold rank returned its one row');
        $this->assertCount($max, $memo, 'the cache is still held at its entry cap');
        $this->assertArrayNotHasKey('seedroot' . "\0" . 'q0', $memo, 'the oldest seeded entry made room');
        $this->assertArrayHasKey('seedroot' . "\0" . 'q1', $memo);
        $this->assertArrayHasKey(\realpath($this->root) . "\0" . 'cha', $memo, 'and the new entry is the bounded window');
    }

    /**
     * Upstream's comparator compared $b's score on both sides, so ordering
     * fell through to path length and a certifiably worse row could lead
     * the popup (TUI-1 round 2 repair, disclosed behavior change). Under
     * score-major order the certified basename hit leads even though its
     * path is the LONGER of the two; the legacy walk agrees row for row.
     */
    public function testScoresDecideTheOrderAndNotThePathLength(): void
    {
        mkdir($this->root . '/cha', 0777, true);
        file_put_contents($this->root . '/cha/p.php', '');

        $rows = MentionIndex::rank('cha', $this->root);

        $this->assertSame(
            ['src/Chat.php', 'cha/p.php'],
            array_column($rows, 'path'),
            'the 3L certified row outranks the L directory row despite the longer path',
        );
        $this->assertSame($this->legacyWalkRank('cha', MentionIndex::files($this->root)), $rows);
    }

    /**
     * The two fail-open doors of TUI-1, pinned at their source. The profile
     * gate is only consultable end-to-end through the matcher's canonical
     * profile, which passes it by definition — so the ceiling helper is
     * probed directly: a softened adjacency or a positive gap price must
     * refuse the exact-score model, and the caller's null handoff is
     * structural (strict types, so any use of a refused ceiling fatals
     * loudly instead of mis-ranking). The flood door is reachable through
     * scored() itself: past the matcher budget of unscreenable paths the
     * screen hands the whole job to the legacy walk, row for row.
     */
    public function testTheFailOpenDoorsRefuseTheFastPathWhenTheirPreconditionsBreak(): void
    {
        $gate = new \ReflectionMethod(MentionIndex::class, 'contiguousCoverScore');

        $this->assertSame(19, $gate->invoke(null, ScoringProfile::canonical(), 3), 'canonical width 3 covers at 3+5+3+5+3');
        $this->assertNull($gate->invoke(null, new ScoringProfile(3, -3, -5, -1, 0), 3), 'no adjacency bonus: the 3L contract dies, fail open');
        $this->assertNull($gate->invoke(null, new ScoringProfile(3, -3, 1, -1, 5), 3), 'a priced gap breaks the ceilings, fail open');

        $files = [];
        for ($i = 0; $i < 102; $i++) {
            $files[] = sprintf('w/fxx%04d.php', $i);
        }
        for ($i = 0; $i < 801; $i++) {
            $files[] = sprintf('w/féx%dx.php', $i);
        }
        $lower = \array_map(
            static fn (string $p): ?string => \preg_match('/[\x80-\xFF]/', $p) ? null : \strtolower($p),
            $files,
        );

        $scored = new \ReflectionMethod(MentionIndex::class, 'scored');
        $rows = $scored->invokeArgs(null, ['fxx', $files, $lower]);

        $this->assertCount(903, $rows, 'every candidate survives the flood walk');
        $this->assertSame($this->legacyWalkRank('fxx', $files), $rows, 'under flood the screen IS the legacy walk');
    }

    public function testPrewarmFillsTheListingMemoForAGitRoot(): void
    {
        MentionIndex::prewarm($this->root);

        $this->assertArrayHasKey(realpath($this->root), $this->currentFilesMemo(), 'prewarm fills the listing memo without ranking anything');

        // The warm answer must NOT see a file created after it was warmed —
        // the memo, not git, is what files() answered.
        file_put_contents($this->root . '/late.php', '');
        $this->assertNotContains('late.php', MentionIndex::files($this->root), 'the warmed memo answers without re-listing');

        MentionIndex::forget($this->root);
        $this->assertContains('late.php', MentionIndex::files($this->root), 'after a per-root forget the same root re-lists — the stale answer came from the memo');
    }

    public function testPrewarmWalksANonGitRoot(): void
    {
        $stray = $this->root . '-prewarm-stray';
        mkdir($stray . '/sub', 0777, true);
        file_put_contents($stray . '/alpha.txt', '');
        file_put_contents($stray . '/sub/beta.txt', '');
        file_put_contents($stray . '/.hidden.txt', '');

        MentionIndex::prewarm($stray);

        $this->assertArrayHasKey(realpath($stray), $this->currentFilesMemo(), 'the prewarm itself walked the root — checked before any files() call could fill the memo lazily (rank 43 era, 2026-12-11)');
        $this->assertSame(['alpha.txt', 'sub/beta.txt'], MentionIndex::files($stray), 'and the answer it stored is the same listing files() would have discovered: walked regular files, dotfiles skipped');

        \SugarCraft\Code\Attachments\WorkspaceWalk::forget($stray);
        exec('rm -rf ' . escapeshellarg($stray) . ' 2>&1');
    }

    public function testPrewarmOfAMissingRootDoesNothing(): void
    {
        $plain = $this->root . '-plain-file';
        file_put_contents($plain, '');
        $before = count($this->currentFilesMemo());

        MentionIndex::prewarm($this->root . '-does-not-exist');
        MentionIndex::prewarm($plain);

        $this->assertCount($before, $this->currentFilesMemo(), 'gated roots cost no filesystem work and no memo entry');
        $this->assertSame([], MentionIndex::files($plain), 'a file standing in for a root still lists nothing');

        exec('rm -f ' . escapeshellarg($plain) . ' 2>&1');
    }

    /**
     * The legacy walk, frozen here on purpose: the point of the pins above
     * is that the production fast path agrees with what the UNBOUNDED
     * implementation did, and a copy that calls production to build the
     * expected side proves nothing.
     *
     * @param  list<string>  $files
     * @return list<array{path: string, subject: string, indices: list<int>, score: int}>
     */
    private function legacyWalkRank(string $partial, array $files): array
    {
        $matcher = SmithWatermanMatcher::new(requireFullQuery: true);
        $rows = [];
        foreach ($files as $path) {
            $base = basename($path);
            $rowBase = $matcher->match($partial, $base);
            if ($rowBase !== null) {
                $rowPath = $matcher->match($partial, $path);
                $rows[] = [
                    'path' => $path,
                    'subject' => $base,
                    'indices' => $rowBase->indices(),
                    'score' => 2 * $rowBase->score + ($rowPath?->score ?? 0),
                ];
                continue;
            }

            $rowPath = $matcher->match($partial, $path);
            if ($rowPath !== null) {
                $rows[] = ['path' => $path, 'subject' => $path, 'indices' => $rowPath->indices(), 'score' => $rowPath->score];
            }
        }

        usort($rows, static function (array $a, array $b): int {
            return [$b['score'], strlen($a['path']), $a['path']] <=> [$a['score'], strlen($b['path']), $b['path']];
        });

        return $rows;
    }

    /** @return array<string, list<array{path: string, subject: string, indices: list<int>, score: int}>> */
    private function currentRankMemo(): array
    {
        return (new \ReflectionProperty(MentionIndex::class, 'rankMemo'))->getValue() ?? [];
    }

    /** @return array<string, list<string>> */
    private function currentFilesMemo(): array
    {
        return (new \ReflectionProperty(MentionIndex::class, 'filesMemo'))->getValue() ?? [];
    }
}
