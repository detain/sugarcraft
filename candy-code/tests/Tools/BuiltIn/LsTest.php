<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools\BuiltIn;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\PathJail as AgentPathJail;
use SugarCraft\Code\Agents\PathJailConfig;
use SugarCraft\Code\Tools\BuiltIn\Ls;
use SugarCraft\Code\Tools\ToolResult;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * @see Ls
 *
 * The tool this file guards was the first production consumer of
 * {@see \SugarCraft\Code\StreamingDirectoryLister} — a generator that shipped
 * with zero `src/` references and an unconditional dot-skip that is right for
 * its original gum port and wrong for a listing tool. The hidden-entry tests
 * below are that fix pinned; the cap, note and jail tests are the doctrine
 * copied from Glob, asserted here so a future edit to either class fails
 * loudly on both sides of the copy.
 *
 * No fixture in this file spells a wildcard: an include/exclude-shaped string
 * literal here would be harvested by the GlobDialect corpus differential and
 * drift the pinned PathGlob figure. Ls takes no pattern at all, so the hazard
 * never arises — said out loud because the next test author will copy this
 * fixture.
 */
final class LsTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        // `/`-spelled, like entries(): Ls answers in the host's separator.
        $this->root = \strtr((string) realpath(sys_get_temp_dir()), '\\', '/') . '/crush-ls-' . uniqid('', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function ls(?int $maxEntries = null): Ls
    {
        return $maxEntries === null
            ? new Ls(root: $this->root)
            : new Ls(root: $this->root, maxEntries: $maxEntries);
    }

    /** @param array<string, mixed> $extra */
    private function listing(string $path, array $extra = [], ?int $maxEntries = null): ToolResult
    {
        return $this->ls($maxEntries)->execute([
            'id' => 'ls-test',
            'path' => $path,
            'description' => 'List a fixture directory',
        ] + $extra);
    }

    /** Split the result content into its entry lines (notes excluded). */
    private function entries(ToolResult $result): array
    {
        $lines = [];
        foreach (explode("\n", $result->content()) as $line) {
            if ($line === '' || str_starts_with($line, '...')) {
                continue;
            }
            $lines[] = \DIRECTORY_SEPARATOR === '\\' ? \strtr($line, '\\', '/') : $line;
        }

        return $lines;
    }

    // =========================================================================
    // Shape of the answer
    // =========================================================================

    public function testNameSortedOutputWithDirectoryMarkers(): void
    {
        mkdir($this->root . '/zeta');
        touch($this->root . '/beta.txt');
        mkdir($this->root . '/alpha');
        touch($this->root . '/Beta.txt');
        if (\count((array) scandir($this->root)) !== 6) {
            self::markTestSkipped('Beta.txt and beta.txt are one file on this case-insensitive filesystem');
        }

        $entries = $this->entries($this->listing($this->root));

        // strcmp order on names, case-sensitive: uppercase sorts first, like
        // `LC_COLLATE=C ls`, and directories are named wherever their name
        // lands — no dirs-first grouping.
        $this->assertSame([
            $this->root . '/Beta.txt',
            $this->root . '/alpha/',
            $this->root . '/beta.txt',
            $this->root . '/zeta/',
        ], $entries);
    }

    public function testSymlinkedDirectoryInsideTheJailGetsTheMarker(): void
    {
        // ls -p doctrine: stat follows the link, so what behaves like a
        // directory from here is marked like one.
        mkdir($this->root . '/real');
        HostFs::symlinkOrSkip($this->root . '/real', $this->root . '/link');

        $entries = $this->entries($this->listing($this->root));

        $this->assertContains($this->root . '/link/', $entries);
    }

    public function testEmptyDirectoryIsAnEmptyResultNotAnError(): void
    {
        $result = $this->listing($this->root);

        $this->assertFalse($result->isError());
        $this->assertSame('', $result->content());
    }

    public function testTrailingSlashOnPathListsTheSameDirectory(): void
    {
        touch($this->root . '/one.txt');

        $entries = $this->entries($this->listing($this->root . '/'));

        $this->assertSame([$this->root . '/one.txt'], $entries);
    }

    // =========================================================================
    // Hidden and ignored entries
    // =========================================================================

    public function testDotEntriesAreOmittedByDefaultAndShownOnRequest(): void
    {
        touch($this->root . '/visible.txt');
        touch($this->root . '/.hidden');
        mkdir($this->root . '/.config');

        $default = $this->entries($this->listing($this->root));
        $this->assertSame([$this->root . '/visible.txt'], $default);

        $widened = $this->entries($this->listing($this->root, ['include_hidden' => true]));
        $this->assertSame([
            $this->root . '/.config/',
            $this->root . '/.hidden',
            $this->root . '/visible.txt',
        ], $widened);
    }

    public function testStringFalseForIncludeHiddenStaysFalse(): void
    {
        touch($this->root . '/.hidden');

        // Models send "false" and 1 for booleans; a bare cast would turn the
        // string "false" into true and silently widen every listing a model
        // meant to keep narrow (Glob's flag() reason, applied to this flag).
        $entries = $this->entries($this->listing($this->root, ['include_hidden' => 'false']));

        $this->assertSame([], $entries);
    }

    public function testGitignoredEntriesAreHiddenWithANoteAndShownOnRequest(): void
    {
        file_put_contents($this->root . '/.gitignore', "build/\n");
        mkdir($this->root . '/build');
        touch($this->root . '/keep.txt');

        $result = $this->listing($this->root);
        $this->assertSame([$this->root . '/keep.txt'], $this->entries($result));
        $this->assertStringContainsString('[gitignored: hid 1 entry', $result->content());
        $this->assertStringContainsString('Pass include_ignored: true', $result->content());

        $shown = $this->listing($this->root, ['include_ignored' => true]);
        $this->assertContains($this->root . '/build/', $this->entries($shown));
        $this->assertStringNotContainsString('gitignored', $shown->content());
    }

    public function testPointingPathInsideAnIgnoredDirectoryListsItAnyway(): void
    {
        // Glob's doctrine: naming a skipped tree as the base IS the escape
        // hatch, and a confident empty answer about the directory the caller
        // just named is the wrongest possible one.
        file_put_contents($this->root . '/.gitignore', "generated/\n");
        mkdir($this->root . '/generated');
        touch($this->root . '/generated/out.dat');

        $result = $this->listing($this->root . '/generated');

        $this->assertSame([$this->root . '/generated/out.dat'], $this->entries($result));
        $this->assertStringNotContainsString('gitignored', $result->content());
    }

    public function testVendorLikeDirectoriesAreNamedNotPruned(): void
    {
        // The ONE deliberate divergence from Glob: prune lists exist to spare
        // recursive descents. A one-level listing has no descent to spare —
        // the directory's name is the answer.
        mkdir($this->root . '/vendor');

        $entries = $this->entries($this->listing($this->root));

        $this->assertSame([$this->root . '/vendor/'], $entries);
    }

    // =========================================================================
    // Caps and notes
    // =========================================================================

    public function testCapStopsAtMaxEntriesAndAnnouncesItself(): void
    {
        touch($this->root . '/a1.txt');
        touch($this->root . '/a2.txt');
        touch($this->root . '/a3.txt');

        $result = $this->listing($this->root, maxEntries: 2);

        $this->assertSame([$this->root . '/a1.txt', $this->root . '/a2.txt'], $this->entries($result));
        $this->assertStringContainsString('[truncated: stopped after 2 entries', $result->content());
        $this->assertStringContainsString('This list is PARTIAL', $result->content());
    }

    public function testCapCountsEntriesNotBytesAndTheByteCapStillBoundsTheText(): void
    {
        touch($this->root . '/a.txt');
        touch($this->root . '/b.txt');

        $result = $this->ls()->execute([
            'id' => 'ls-test',
            'path' => $this->root,
            'description' => 'List a fixture directory',
        ]);

        // Default instance: byte cap far above two short paths.
        $this->assertFalse($result->isError());

        $tight = (new Ls(root: $this->root, maxOutputBytes: 64))->execute([
            'id' => 'ls-test',
            'path' => $this->root,
            'description' => 'List a fixture directory',
        ]);
        $this->assertLessThanOrEqual(4096, strlen($tight->content()));
    }

    /**
     * Owner ruling A (2026-11-20): a zero cap takes the 8 MiB capture ceiling.
     * The regression this pins: a zero cap read as "no clip", so a listing past
     * 8 MiB went into the transcript whole. Each line here is 251 bytes with
     * its newline, so 34,000 entries put about 8.5 MiB in the listing.
     */
    public function testAZeroCapClipsAListingThatOverrunsTheCaptureCeiling(): void
    {
        $stem = str_repeat('e', 246);
        for ($i = 0; $i < 34_000; $i++) {
            touch($this->root . '/' . $stem . sprintf('%04d', $i));
        }

        $result = (new Ls(root: $this->root, maxOutputBytes: 0, maxEntries: 40_000))->execute([
            'id' => 'ls-zero-cap',
            'path' => $this->root,
            'description' => 'List the overrun fixture',
        ]);

        $this->assertFalse($result->isError(), $result->content());
        $this->assertStringContainsString('bytes omitted', $result->content());
        $this->assertLessThanOrEqual(8 * 1024 * 1024, strlen($result->content()));
    }

    public function testHugeDirectoryKeepsTheFirstNByNameWithoutHoldingAll(): void
    {
        // SHL-2-P1 pin: the entry cap used to apply AFTER collect() had
        // accumulated and usort'ed every surviving path, so listing a huge
        // directory retained one string per entry per call no matter how
        // short the answer was allowed to be. The bounded heap changes the
        // COST and must not change the ANSWER, so the pins run from both
        // ends. The walk's retention is deliberately a lot bigger than the
        // window it answers with: the ignore engine memoizes one verdict
        // per path it is asked about, capped (see the cost leg below), so
        // the bounded side stays pinned at that cap while any collect-all
        // implementation grows with $count.
        $huge = $this->root . '/wide';
        mkdir($huge);
        $count = 100_000;
        $shown = 50;

        // str_pad makes strcmp order equal numeric order, and multiplying
        // the index by a prime coprime with $count is a bijection onto
        // 0..$count-1: the names are exactly one per residue, and the
        // creation order is thoroughly scrambled against the sort order, so
        // a wrong heap eviction cannot hide behind readdir() luck. The
        // expected prefix is therefore derived from that arithmetic alone —
        // no filesystem walk and no tool call feeds the oracle.
        for ($i = 0; $i < $count; $i++) {
            fclose(fopen($huge . '/entry-' . str_pad((string)(($i * 7919) % $count), 6, '0', STR_PAD_LEFT), 'x'));
        }

        $expected = [];
        for ($k = 0; $k < $shown; $k++) {
            $expected[] = $huge . '/entry-' . str_pad((string)$k, 6, '0', STR_PAD_LEFT);
        }

        // Warm-up listing through the identical paths (autoloader, the heap
        // class, allocator arenas) so the peak window below measures only
        // this walk's retention, never a one-time class cost.
        $this->listing($huge, maxEntries: 3);

        $baseline = memory_get_usage(false);
        memory_reset_peak_usage();
        $cappedResult = $this->listing($huge, maxEntries: $shown);
        $cappedHeld = memory_get_peak_usage(false) - $baseline;

        // Answer legs: the first N are exactly what a full sort would print
        // (the name set is known, so this IS the full-sort prefix), and the
        // entries beyond the window are counted, not silently dropped.
        $this->assertSame($expected, $this->entries($cappedResult));
        $this->assertStringContainsString(
            'stopped after 50 entries; ' . ($count - $shown) . ' more entries not shown',
            $cappedResult->content(),
        );

        // Cost leg: the promise pinned here is asymptotic, not a host's
        // heap layout. A capped walk retains at most the maxEntries heap
        // pairs, the ignore engine's verdict memo (the engine bounds that
        // memo itself at VERDICT_MEMO_CAP paths, a public constant), and
        // the printed text — none of it grows with $count. A collect-all
        // implementation retains one entry per path it walked, so at this
        // fixture it clears the budget below by several multiples while
        // the bounded walk stays pinned at the memo cap. The predecessor
        // of this bound was a fixed 1.5 MB literal at a 20k fixture; the
        // legitimate capped retention measured about 1.6 MB on this host
        // (the 4096-path engine memo dominates), so the literal sat under
        // the implementation's own published worst case and the pair was
        // host-fragile. Deriving the budget from the constants the code
        // promises removes the coincidence: 768 bytes of emalloc carry
        // per memo-cached or windowed path (the measured per-path cost was
        // roughly half that), plus 256 KiB for the printed answer and
        // allocator residue.
        $pathCarryBytes = 768;
        $retainedPathBudget = \SugarCraft\Ignore\IgnoreRules::VERDICT_MEMO_CAP + $shown;
        $this->assertLessThan(
            $pathCarryBytes * $retainedPathBudget + 256 * 1024,
            $cappedHeld,
            'a capped listing must not retain every entry it walked',
        );
    }

    // =========================================================================
    // Jail and bad requests — Glob's error vocabulary, asserted per tool
    // =========================================================================

    public function testPathOutsideTheWorkspaceRootIsRefused(): void
    {
        $result = $this->listing('/etc');

        $this->assertTrue($result->isError());
        $this->assertStringStartsWith('Error: path outside workspace root: /etc is not under ', $result->content());
        $this->assertStringContainsString('Bash is not confined to it', $result->content());
    }

    public function testFileOperandSaysNotADirectoryNotUnreadable(): void
    {
        touch($this->root . '/plain.txt');

        $result = $this->listing($this->root . '/plain.txt');

        $this->assertTrue($result->isError());
        $this->assertStringStartsWith('Error: not a directory: ', $result->content());
    }

    public function testMissingPathWithoutARootSaysDirectoryNotFound(): void
    {
        $missing = $this->root . '-nope';

        $result = (new Ls())->execute([
            'id' => 'ls-test',
            'path' => $missing,
            'description' => 'List a fixture directory',
        ]);

        $this->assertTrue($result->isError());
        $this->assertSame("Error: directory not found: $missing", $result->content());
    }

    public function testNulBytePathIsRefusedNotThrown(): void
    {
        // realpath() THROWS a ValueError on a NUL; an unguarded one would
        // crash execute() instead of answering it.
        $result = $this->listing($this->root . "/\0");

        $this->assertTrue($result->isError());
        $this->assertSame('Error: path contains a NUL byte', $result->content());
    }

    public function testNonStringPathIsRefused(): void
    {
        $result = $this->ls()->execute([
            'id' => 'ls-test',
            'path' => 42,
            'description' => 'List a fixture directory',
        ]);

        $this->assertTrue($result->isError());
        $this->assertSame('Error: $path must be a string', $result->content());
    }

    public function testSymlinkEscapingTheJailIsHiddenAndAnnounced(): void
    {
        $outside = realpath(sys_get_temp_dir()) . '/crush-ls-outside-' . uniqid('', true);
        mkdir($outside);
        touch($outside . '/secret.dat');
        HostFs::symlinkOrSkip($outside, $this->root . '/escape');

        try {
            $result = $this->listing($this->root);

            $this->assertSame([], $this->entries($result));
            $this->assertStringContainsString('[outside: hid 1 entry', $result->content());
            $this->assertStringNotContainsString('secret.dat', $result->content());
        } finally {
            @unlink($this->root . '/escape');
            @unlink($outside . '/secret.dat');
            @rmdir($outside);
        }
    }

    // =========================================================================
    // Catalog contract
    // =========================================================================

    public function testWorktreeJailRebindingOverridesTheWorkspaceRoot(): void
    {
        // Audit F-J5 lineage pinned for THIS tool: a sub-agent's Ls must list
        // its own worktree, not the main checkout the root string still names.
        $worktree = realpath(sys_get_temp_dir()) . '/crush-ls-wt-' . uniqid('', true);
        mkdir($worktree);
        touch($worktree . '/mine.txt');

        try {
            $jailed = $this->ls()->withWorktreeJail(new AgentPathJail($worktree, new PathJailConfig()));

            $escaped = $jailed->execute([
                'id' => 'ls-test',
                'path' => $this->root,
                'description' => 'List the main checkout',
            ]);
            $this->assertTrue($escaped->isError());
            $this->assertStringStartsWith('Error: path outside worktree: ' . $this->root . ' is not under your worktree ' . $worktree, $escaped->content());

            $listed = $jailed->execute([
                'id' => 'ls-test',
                'path' => $worktree,
                'description' => 'List my worktree',
            ]);
            $this->assertSame([\strtr($worktree, '\\', '/') . '/mine.txt'], $this->entries($listed));
        } finally {
            @unlink($worktree . '/mine.txt');
            @rmdir($worktree);
        }
    }
}
