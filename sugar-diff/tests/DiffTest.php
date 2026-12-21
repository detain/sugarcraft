<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffAlgorithm;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\LineKind;

/**
 * Pure-engine pins ported from candy-code's Edit/Write suites
 * (tests/Tools/BuiltIn/EditTest.php, WriteTest.php) — the byte shapes those
 * tools asserted through `ToolResult::diff()` are asserted here directly
 * against the extracted engine, which is exactly what they pinned when the
 * code lived in `BuildsUnifiedDiff`.
 */
final class DiffTest extends TestCase
{
    public function testByteExactSingleLineChange(): void
    {
        $diff = Diff::compute('Hello World', 'Hello PHP');

        // Byte-exact and prefix-free (a stray header line would break any
        // verbatim consumer, e.g. a patch reader). NOTE (audit 2026-10-07): the
        // earlier claim here that candy-git's DiffViewer::fromRawDiff() feeds on
        // this output is FALSE — candy-git parses `git diff` output and does not
        // depend on sugar-diff at all.
        $expected = "--- a/file.txt\n"
            . "+++ b/file.txt\n"
            . "@@ -1 +1 @@\n"
            . "-Hello World\n"
            . "+Hello PHP\n";

        $this->assertSame($expected, $diff->unified('file.txt'));
    }

    public function testUnchangedContextLinesSurroundTheChange(): void
    {
        $before = "line1\nline2\nline3\nline4\nline5\n";
        $after = "line1\nline2\nLINE3-CHANGED\nline4\nline5\n";

        $content = Diff::compute($before, $after)->unified('f');

        $this->assertStringContainsString("@@ -1,5 +1,5 @@\n", $content);
        $this->assertStringContainsString(" line1\n", $content);
        $this->assertStringContainsString(" line2\n", $content);
        $this->assertStringContainsString("-line3\n", $content);
        $this->assertStringContainsString("+LINE3-CHANGED\n", $content);
        $this->assertStringContainsString(" line4\n", $content);
        $this->assertStringContainsString(" line5\n", $content);
    }

    public function testFarApartChangesBecomeSeparateHunks(): void
    {
        [$before, $after] = $this->targetPair([1, 20], [2, 18]);

        $content = Diff::compute($before, $after)->unified('f');

        // Each hunk header is "@@ -x,y +a,b @@" — two "@@" tokens per hunk —
        // so counting the leading "@@ -" marker gives the hunk count.
        $this->assertSame(2, substr_count($content, '@@ -'));
        $this->assertSame(2, substr_count($content, '-TARGET'));
        $this->assertSame(2, substr_count($content, '+REPLACED'));
    }

    public function testHunksSeparatedByExactlyContextWindowPlusOneMerge(): void
    {
        // Boundary regression for the merge threshold: two single-line
        // changes with exactly 6 unchanged lines between them (op-index
        // distance 2*CONTEXT_LINES+1 = 7) is the point at which real
        // `diff -u`/`git diff` still joins them into ONE hunk, since the two
        // context windows exactly touch.
        [$before, $after] = $this->targetPair([1, 12], [2, 9]);

        $content = Diff::compute($before, $after)->unified('f');

        $this->assertSame(1, substr_count($content, '@@ -'));
        $this->assertSame(2, substr_count($content, '-TARGET'));
        $this->assertSame(2, substr_count($content, '+REPLACED'));
    }

    public function testHunksSeparatedByOneMoreThanContextWindowSplit(): void
    {
        // One unchanged line further apart than the merge boundary above
        // (op-index distance 2*CONTEXT_LINES+2 = 8) stays two hunks: the
        // context windows no longer touch.
        [$before, $after] = $this->targetPair([1, 13], [2, 10]);

        $content = Diff::compute($before, $after)->unified('f');

        $this->assertSame(2, substr_count($content, '@@ -'));
        $this->assertSame(2, substr_count($content, '-TARGET'));
        $this->assertSame(2, substr_count($content, '+REPLACED'));
    }

    public function testDeletionEmptyingTheFileAnchorsTheNewSideAtZero(): void
    {
        // A zero-length side anchors at the line it sits AFTER; emptying the
        // whole file has no preceding line, so the new side anchors at 0. The
        // old side's length-1 range drops its count per the GNU rule.
        $content = Diff::compute("onlyline\n", '')->unified('f');

        $this->assertStringContainsString("@@ -1 +0,0 @@\n", $content);
        $this->assertStringNotContainsString('+1,0', $content);
    }

    public function testPureInsertionOnNewFileAnchorsTheOldSideAtZero(): void
    {
        // The Write-tool case: a new file is a diff whose old side is empty.
        $content = Diff::compute('', "alpha\nbeta\n")->unified('new.txt');

        $this->assertStringStartsWith("--- a/new.txt\n+++ b/new.txt\n", $content);
        $this->assertStringContainsString("@@ -0,0 +1,2 @@\n+alpha\n+beta\n", $content);
        $this->assertStringNotContainsString('-alpha', $content);
    }

    public function testMultiLineInsertionStaysMinimal(): void
    {
        $before = "start\nmiddle\nend\n";
        $after = "start\nmiddle\nextra1\nextra2\nend\n";

        $content = Diff::compute($before, $after)->unified('f');

        // "middle" itself is unchanged (common prefix) — a minimal diff shows
        // only the inserted lines, never a spurious delete/re-add of the line
        // the insertion happened after.
        $this->assertStringContainsString(' middle', $content);
        $this->assertStringNotContainsString('-middle', $content);
        $this->assertStringContainsString('+extra1', $content);
        $this->assertStringContainsString('+extra2', $content);
    }

    // =========================================================================
    // Edges the tool-level suites could not reach from the outside
    // =========================================================================

    public function testBothSidesEmptyIsAnEmptyDiff(): void
    {
        $diff = Diff::compute('', '');

        $this->assertTrue($diff->isEmpty());
        $this->assertSame('', $diff->unified('f'));
        $this->assertSame('', $diff->hunkText());
        $this->assertSame([], $diff->hunks);
        $this->assertSame([], $diff->lines());
        $this->assertSame(0, $diff->addedLines());
        $this->assertSame(0, $diff->removedLines());
    }

    public function testIdenticalInputProducesNoDiff(): void
    {
        $text = "one\ntwo\nthree\n";

        $this->assertTrue(Diff::compute($text, $text)->isEmpty());
        $this->assertSame('', Diff::compute($text, $text)->unified('f'));
    }

    public function testTrailingNewlineTerminatesAndDoesNotAddAnEmptyLine(): void
    {
        // git's counting rule: "a\n" and "a\n\n" differ — the latter ends
        // with a genuine empty line.
        $diff = Diff::compute("a\n", "a\n\n");

        $this->assertFalse($diff->isEmpty());
        $this->assertSame(1, $diff->addedLines());
        $this->assertStringContainsString("+\n", $diff->unified('f'));
    }

    public function testLosingOnlyTheFinalNewlineIsInvisibleToTheLineEngine(): void
    {
        // The ported splitLines semantics count CONTENT lines; a side that
        // merely loses its final newline diffs empty. The writer's
        // no-newline marker only annotates rows inside real hunks — this
        // documented divergence from GNU (which treats the terminator as
        // part of the line) is inherited from the source engine.
        $this->assertTrue(Diff::compute("x\n", 'x')->isEmpty());
    }

    public function testUnicodeLinesRoundTripByteIdentically(): void
    {
        $before = "héllo wörld\n日本語のテキスト\nemoji: 🎂 cake\n";
        $after = "héllo wörld\n日本語テキスト\nemoji: 🎂 cake\n";

        $content = Diff::compute($before, $after)->unified('f');

        $this->assertStringContainsString("-日本語のテキスト\n", $content);
        $this->assertStringContainsString("+日本語テキスト\n", $content);
        $this->assertStringContainsString(" emoji: 🎂 cake\n", $content);
    }

    public function testListInputIsReadAsPreSplitLines(): void
    {
        $diff = Diff::compute(['a', 'b'], ['a', 'c']);

        $this->assertFalse($diff->isEmpty());
        $this->assertSame("@@ -1,2 +1,2 @@\n a\n-b\n+c\n", $diff->hunkText());
        // Array sides are each read as newline-terminated.
        $this->assertTrue($diff->beforeHasFinalNewline);
        $this->assertTrue($diff->afterHasFinalNewline);
    }

    public function testAssociativeArraySideFailsLoud(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('list of strings');

        Diff::compute(['k' => 'a'], ['a']);
    }

    public function testNonStringLineSideFailsLoud(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only strings');

        /** @psalm-suppress InvalidArgument intentionally wrong element type */
        Diff::compute([1, 2], [1, 3]);
    }

    public function testMaxLcsCellsFallbackEmitsNonMinimalButValidBlock(): void
    {
        $before = "k1\nT1\nk3\nk4\nT2\nk5\n";
        $after = "k1\nR1\nk3\nk4\nR2\nk5\n";

        // With the table budget below the middle region (4*4 = 16 cells), the
        // engine deletes and re-inserts the whole middle instead of keeping
        // k3/k4 as context.
        $capped = Diff::compute($before, $after, DiffOptions::new()->withMaxLcsCells(9));
        $this->assertSame(0, substr_count($capped->unified('f'), ' k3'));
        $this->assertSame(1, substr_count($capped->unified('f'), '@@ -'));

        // The default budget keeps the minimal shape.
        $full = Diff::compute($before, $after);
        $this->assertSame(1, substr_count($full->unified('f'), ' k3'));
    }

    public function testLinesCarryPerSideLineNumbers(): void
    {
        $diff = Diff::compute("a\nb\nc\n", "a\nx\nc\n");
        $lines = $diff->lines();

        $kinds = array_map(static fn ($l) => $l->kind->value, $lines);
        $this->assertSame(['eq', 'del', 'ins', 'eq'], $kinds);

        $this->assertSame(1, $lines[0]->oldNumber);
        $this->assertSame(1, $lines[0]->newNumber);
        $this->assertSame(2, $lines[1]->oldNumber);
        $this->assertNull($lines[1]->newNumber, 'a removal has no new-side line');
        $this->assertNull($lines[2]->oldNumber, 'an addition has no old-side line');
        $this->assertSame(2, $lines[2]->newNumber);
        $this->assertSame(3, $lines[3]->oldNumber);
        $this->assertSame(3, $lines[3]->newNumber);
    }

    /**
     * sugar-diff-021 (leg B): compute() must retain the changed regions and
     * the packed op bytes only — never one Line per input row — and the full
     * row sequence must come back identical, on demand, from lines(). The
     * eager model cost ~19 MB (Line objects + two full-size anchor arrays) at
     * this 100k-row scale on the same host; the lazy model holds the one-byte-
     * per-row op sequence plus 8 body rows. The 8 MB ceiling is ~2.4x under
     * the eager cost and ~25x above the lazy one — a regression alarm for a
     * return to eager assembly, not a tight budget.
     */
    public function testComputeRetainsHunkBodiesOnlyAndLinesIsDerivedOnDemand(): void
    {
        $n = 100_000;
        $lines = [];
        for ($i = 0; $i < $n; $i++) {
            $lines[] = "line $i of the file";
        }
        $before = implode("\n", $lines) . "\n";
        $lines[50_000] = 'CHANGED line';
        $after = implode("\n", $lines) . "\n";
        unset($lines);

        $peakBefore = memory_get_usage();
        $diff = Diff::compute($before, $after);
        $heldByCompute = memory_get_usage() - $peakBefore;

        $this->assertLessThan(
            8 * 1024 * 1024,
            $heldByCompute,
            sprintf('compute() retained %.1f MB — the per-row eager Line model is back', $heldByCompute / 1048576),
        );

        // Counting must stay on the packed bytes, not materialize rows.
        $this->assertSame(1, $diff->addedLines());
        $this->assertSame(1, $diff->removedLines());
        $cache = new ReflectionProperty(Diff::class, 'lineCache');
        $this->assertNull($cache->getValue($diff), 'counting must not have materialized the row sequence');
        $this->assertCount(1, $diff->hunks, 'the single change holds one bounded hunk body');

        // lines() derives the FULL sequence, memoized and faithful to the
        // numbers the hunk body carries at the same positions.
        $rows = $diff->lines();
        $this->assertCount($n + 1, $rows, 'the n before-rows plus the replacement row');
        $this->assertSame($rows, $diff->lines(), 'the derived walk is memoized — same rows on re-access');
        $this->assertSame(LineKind::Delete, $rows[50_000]->kind);
        $this->assertSame('line 50000 of the file', $rows[50_000]->text);
        $this->assertSame(50_001, $rows[50_000]->oldNumber);
        $this->assertNull($rows[50_000]->newNumber);
        $this->assertSame(LineKind::Insert, $rows[50_001]->kind);
        $this->assertSame('CHANGED line', $rows[50_001]->text);
        $this->assertNull($rows[50_001]->oldNumber);
        $this->assertSame(50_001, $rows[50_001]->newNumber);
        $this->assertSame(LineKind::Equal, $rows[49_999]->kind);
        $this->assertSame('line 49999 of the file', $rows[49_999]->text);
        $this->assertSame(49_999, $rows[49_998]->oldNumber);
        $this->assertSame('line 99999 of the file', $rows[$n]->text, 'the tail rows keep walking after the change');
        $this->assertSame($n, $rows[$n]->oldNumber);
        $this->assertSame($n, $rows[$n]->newNumber);
    }

    public function testAddedAndRemovedCounts(): void
    {
        $diff = Diff::compute("a\nb\nc\n", "a\nx\ny\nc\n");

        $this->assertSame(2, $diff->addedLines());
        $this->assertSame(1, $diff->removedLines());
        $this->assertSame(2, $diff->hunks[0]->addedCount());
        $this->assertSame(1, $diff->hunks[0]->removedCount());
    }

    public function testOffsetsShiftHunkNumberingWithoutTouchingText(): void
    {
        // sugar-diff-001: the consumer's hunk-relocation use case as a first-
        // class option — headers and row numbers shift together, payload
        // bytes never do, and the '@@' grammar stays inside the library.
        $shifted = Diff::compute("a\nb\nc\n", "a\nX\nc\n", DiffOptions::new()->withOldOffset(10)->withNewOffset(20));

        $this->assertStringContainsString("@@ -11,3 +21,3 @@\n", $shifted->unified('f'));
        $rows = $shifted->hunks[0]->lines();
        $this->assertSame(11, $rows[0]->oldNumber);
        $this->assertSame(21, $rows[0]->newNumber);
        $this->assertSame(12, $rows[1]->oldNumber);
        $this->assertSame('b', $rows[1]->text);
        $this->assertSame('X', $rows[2]->text);
        $this->assertNull($rows[2]->oldNumber);
        $this->assertSame(22, $rows[2]->newNumber);

        // Offset 0 (the default) keeps every header byte-identical to the
        // ported engine — GnuHunkHeaderParityTest holds the oracle shape.
        $this->assertStringContainsString("@@ -1,3 +1,3 @@\n", Diff::compute("a\nb\nc\n", "a\nX\nc\n")->unified('f'));
    }

    public function testOffsetsShiftZeroLengthSideAnchors(): void
    {
        // A zero-length side anchors at the line the hunk sits AFTER; the
        // shift applies to that anchor too, keeping the patch applicable.
        $insertTop = Diff::compute("a\nb\n", "x\na\nb\n", DiffOptions::new()->withContextLines(0)->withNewOffset(2));
        $this->assertStringContainsString("@@ -0,0 +3 @@\n", $insertTop->unified('f'));

        $deleteTop = Diff::compute("x\na\n", "a\n", DiffOptions::new()->withContextLines(0)->withOldOffset(4));
        $this->assertStringContainsString("@@ -5 +0,0 @@\n", $deleteTop->unified('f'));
    }

    public function testIgnoreWhitespaceFoldsComparisonOnly(): void
    {
        $options = DiffOptions::new()->withIgnoreWhitespace();

        $this->assertTrue(Diff::compute("a b\tc", 'a  b   c', $options)->isEmpty());
        // Without the option the same pair is a change.
        $this->assertFalse(Diff::compute('a b', 'a  b')->isEmpty());

        // Emitted context text keeps the OLD side's bytes, never the fold.
        $diff = Diff::compute("x = 1;\ny\n", "x  =  1;\nz\n", $options);
        $this->assertStringContainsString(" x = 1;\n", $diff->unified('f'));
    }

    /**
     * sugar-diff-015: the fold is Unicode-aware (Diff.php:446 `/u`), as the
     * option docs promise — U+00A0 (Zs) and U+2028 (Zl) are whitespace to it.
     * Dropping the `/u` modifier (or rewriting trim() over the fold) turns
     * both arms red; mutation-sanity re-checked in the landing step.
     */
    public function testIgnoreWhitespaceFoldsUnicodeSeparatorsNotJustAsciiSpace(): void
    {
        $options = DiffOptions::new()->withIgnoreWhitespace();

        $this->assertTrue(
            Diff::compute("a\u{00A0}b\n", "a b\n", $options)->isEmpty(),
            'U+00A0 no-break space must fold to the same fingerprint as an ASCII space',
        );
        $this->assertTrue(
            Diff::compute("a\u{2028}b\n", "a b\n", $options)->isEmpty(),
            'U+2028 line separator must fold under the Unicode-aware pattern',
        );
        // And without the option they stay distinct changes.
        $this->assertFalse(Diff::compute("a\u{00A0}b\n", "a b\n")->isEmpty());
    }

    public function testIgnoreWhitespaceFoldsInvalidUtf8ByteWiseInsteadOfCollapsingToEmpty(): void
    {
        // Review probe: preg_replace('/\s+/u', ...) returns NULL when the
        // subject is not valid UTF-8. The old `(string)` cast folded EVERY
        // malformed line to the same empty fingerprint — distinct binary
        // lines silently judged Equal, a diff that hides real changes. The
        // byte-wise fallback keeps them distinct while still folding spaces.
        $options = DiffOptions::new()->withIgnoreWhitespace();

        $this->assertFalse(
            Diff::compute("abc\xff\xfe\n", "xyz\xff\xfe\n", $options)->isEmpty(),
            'two DIFFERENT malformed lines must never fold Equal',
        );
        $this->assertTrue(
            Diff::compute("ab\xce c\n", "ab\xce  c\n", $options)->isEmpty(),
            'whitespace folding still applies to malformed lines via the byte fallback',
        );
    }

    public function testIgnoreCaseFoldsComparisonAndKeepsOldBytes(): void
    {
        $options = DiffOptions::new()->withIgnoreCase();

        $this->assertTrue(Diff::compute('Hello', 'hello', $options)->isEmpty());

        $diff = Diff::compute("A\nB", "a\nC", $options);
        // The context row carries the old side's 'A', never the folded 'a'.
        $this->assertSame("@@ -1,2 +1,2 @@\n A\n-B\n+C\n", $diff->hunkText());
    }

    public function testZeroContextWindowEmitsChangeOnlyHunks(): void
    {
        $before = "a\nb\nc\nd\ne\nf\ng\n";
        $after = "a\nb\nc\nX\ne\nf\ng\n";

        $diff = Diff::compute($before, $after, DiffOptions::new()->withContextLines(0));

        $this->assertSame("@@ -4 +4 @@\n-d\n+X\n", $diff->hunkText());
    }

    /**
     * sugar-diff-029: raw equality short-circuits before the fold — byte-equal
     * rows under the folding options are context rows with verbatim emitted
     * bytes, exactly as without the options (behavioural equivalence; the fold
     * is only ever paid on a miss).
     */
    public function testByteEqualRowsMatchIdenticallyUnderEveryFoldOption(): void
    {
        foreach ([
            'plain' => DiffOptions::new(),
            'whitespace' => DiffOptions::new()->withIgnoreWhitespace(),
            'case' => DiffOptions::new()->withIgnoreCase(),
            'both' => DiffOptions::new()->withIgnoreWhitespace()->withIgnoreCase(),
        ] as $name => $options) {
            $diff = Diff::compute("Ünicode\trow\nb\n", "Ünicode\trow\nb\n", $options);
            $this->assertTrue($diff->isEmpty(), "byte-equal input must be empty under the $name options");
        }

        // And the miss side still folds: a distinct pair that only the
        // whitespace fold unites stays a context row (fold is reachable).
        $folded = Diff::compute("a\u{00A0}b\n", "a b\n", DiffOptions::new()->withIgnoreWhitespace());
        $this->assertTrue($folded->isEmpty(), 'a fold-only-equal pair must still fold to equality');
    }

    /**
     * sugar-diff-019: unified() renders from the retained hunks on first call
     * and returns the memo after that — a TUI re-reading the patch per frame
     * must not pay the full rebuild per frame. The reflection arms are the
     * anti-vacuity pins (the lines() exemplar above): PHP string comparison
     * cannot tell a rebuild from a memo hit, so the null-to-filled transition
     * of $unifiedCache is what reddens a memo-less rebuild.
     */
    public function testUnifiedIsMemoizedAfterTheFirstRender(): void
    {
        $diff = Diff::compute("a\nb\nc\n", "a\nx\nc\n");

        $cache = new ReflectionProperty(Diff::class, 'unifiedCache');
        $this->assertNull($cache->getValue($diff), 'the patch memo starts empty');

        $first = $diff->unified('f.txt');
        $this->assertNotNull($cache->getValue($diff), 'the first render fills the memo');
        $this->assertSame($first, $diff->unified('f.txt'), 'byte-identical re-read');
        $this->assertSame($first, $cache->getValue($diff), 'the memo holds the returned string');

        // The memo is keyed by its arguments: a different label re-renders
        // instead of serving the previous header.
        $other = $diff->unified('other.txt');
        $this->assertStringStartsWith("--- a/other.txt\n", $other, 'an arg switch never serves a stale header');
        $this->assertNotSame($first, $other);
        $this->assertSame($first, $diff->unified('f.txt'), 'switching back re-renders byte-identically');
    }

    /**
     * sugar-diff-019 CRITICAL-1 pin: the memo key must distinguish a null
     * newPath (rendered as b/<oldPath>) from an empty-string newPath
     * (rendered as b/). The old string-joined key collapsed them onto one slot
     * and served a stale header to whichever label came second; the
     * three-property memo compares each argument with strict ===.
     */
    public function testUnifiedMemoDistinguishesNullFromEmptyLabel(): void
    {
        $diff = Diff::compute("a\nb\nc\n", "a\nx\nc\n");

        $nullFirst = $diff->unified('f.txt');
        $emptySecond = $diff->unified('f.txt', '');
        $this->assertStringStartsWith("--- a/f.txt\n+++ b/f.txt\n", $nullFirst, 'null label renders b/<oldPath>');
        $this->assertStringStartsWith("--- a/f.txt\n+++ b/\n", $emptySecond, 'empty label re-renders, not the cache');
        $this->assertNotSame($nullFirst, $emptySecond, 'null and empty labels are byte-distinct renders');

        $rev = Diff::compute("a\nb\nc\n", "a\nx\nc\n");
        $emptyFirst = $rev->unified('f.txt', '');
        $nullSecond = $rev->unified('f.txt');
        $this->assertStringStartsWith("--- a/f.txt\n+++ b/\n", $emptyFirst, 'empty label renders b/ on its own call');
        $this->assertStringStartsWith("--- a/f.txt\n+++ b/f.txt\n", $nullSecond, 'null after empty re-renders, not stale');
        $this->assertNotSame($emptyFirst, $nullSecond, 'the reverse order is byte-distinct too');
    }

    /**
     * sugar-diff-019 CRITICAL-1 pin (welcome arm): labels are not refused for
     * control bytes, so the old NUL-joined key let ('x', "y\0z") collide with
     * ("x\0y", 'z'). The three-property memo stores the two arguments apart, so
     * neither pair can serve the other's header.
     */
    public function testUnifiedMemoDistinguishesNulBearingLabels(): void
    {
        $diff = Diff::compute("a\nb\nc\n", "a\nx\nc\n");

        $nulNew = $diff->unified('x', "y\0z");
        $nulOld = $diff->unified("x\0y", 'z');
        $this->assertNotSame($nulNew, $nulOld, 'NUL-bearing labels must not collide in the memo key');
        $this->assertSame(
            Diff::compute("a\nb\nc\n", "a\nx\nc\n")->unified("x\0y", 'z'),
            $nulOld,
            'the second render reflects its own labels, not the cached pair',
        );
    }

    /**
     * sugar-diff-019, hunkText() leg: the same memo pattern as lines(), and
     * the existing byte pins (testListInputIsReadAsPreSplitLines above) hold
     * the rendered content — the memo removes repetition, not bytes.
     */
    public function testHunkTextIsMemoizedAfterTheFirstRender(): void
    {
        $diff = Diff::compute(['a', 'b'], ['a', 'c']);

        $cache = new ReflectionProperty(Diff::class, 'hunkTextCache');
        $this->assertNull($cache->getValue($diff), 'the hunk memo starts empty');

        $first = $diff->hunkText();
        $this->assertSame("@@ -1,2 +1,2 @@\n a\n-b\n+c\n", $first, 'rendered bytes unchanged by the memo');
        $this->assertSame($first, $diff->hunkText(), 'byte-identical re-read');
        $this->assertSame($first, $cache->getValue($diff), 'the memo holds the returned string');
    }

    /**
     * sugar-diff-022: a LIST side is retained as the caller's array — the
     * joinSide implode is deferred into materialize(), where lines()'s own
     * memo caps it at one run, so the joined text is a temporary and a pure-
     * array consumer (counts, unified/hunkText output) never holds a second
     * full copy of either side. A STRING side still passes through verbatim.
     */
    public function testListSidesAreRetainedUnjoinedUntilLinesIsTouched(): void
    {
        $before = ['a', 'b', 'c'];
        $after = ['a', 'x', 'c'];
        $diff = Diff::compute($before, $after);

        $beforeProp = new ReflectionProperty(Diff::class, 'beforeSource');
        $this->assertSame($before, $beforeProp->getValue($diff), 'the list side stays a list — no eager implode');

        $rows = $diff->lines();
        $this->assertSame(
            [LineKind::Equal, LineKind::Delete, LineKind::Insert, LineKind::Equal],
            array_map(static fn ($l) => $l->kind, $rows),
        );
        $this->assertSame('b', $rows[1]->text, 'the deferred join re-walks the list side faithfully');
        $this->assertIsArray($beforeProp->getValue($diff), 'the join is a materialize()-local temporary, never retained');

        $stringDiff = Diff::compute("a\nb\nc\n", "a\nx\nc\n");
        $this->assertSame("a\nb\nc\n", $beforeProp->getValue($stringDiff), 'a string side is kept verbatim');
    }

    /**
     * sugar-diff-029: the named factories spell the string-vs-list channel
     * choice at the call site. The text channel terminates the last line at
     * a trailing newline — no double-counted '' line.
     */
    public function testFromTextCountsTheTrailingNewlineAsATerminatorNotALine(): void
    {
        $diff = Diff::fromText("a\nb\n", "a\nc\n");

        $this->assertSame(2, $diff->beforeCount, 'the trailing "" double-count does not occur on the text channel');
        $this->assertSame(2, $diff->afterCount);
        $this->assertTrue($diff->beforeHasFinalNewline);
        $this->assertSame(Diff::compute("a\nb\n", "a\nc\n")->unified('f'), $diff->unified('f'), 'the named factory IS compute() on this channel');
    }

    /**
     * sugar-diff-029: the list channel reads every element as one line, so
     * the explode residue (a trailing "") counts as a line there — the
     * mirror pin is that fromLines(explode-with-no-empty) matches the text
     * channel row for row.
     */
    public function testFromLinesMirrorsExplodeWithNoEmptyResidue(): void
    {
        $text = Diff::fromText("a\nb\n", "a\nc\n");
        $lines = Diff::fromLines(explode("\n", "a\nb\n", -1), explode("\n", "a\nc\n", -1));

        $this->assertSame(2, $lines->beforeCount, '-1-limit explode leaves no trailing "" element to double-count');
        $this->assertSame($text->unified('f'), $lines->unified('f'), 'both doors reach the same patch once the residue is gone');

        $bare = Diff::fromLines(explode("\n", "a\nb\n"), explode("\n", "a\nc\n"));
        $this->assertSame(3, $bare->beforeCount, 'the bare explode residue IS a third line on the list channel — the trap the docblock names');
    }

    /**
     * sugar-diff-030: the interior-newline refusal now carries the README's
     * own remedy, while the S08 prefix grammar keeps the message start
     * byte-stable for consumers matching on it.
     */
    public function testEmbeddedNewlineRefusalNamesTheRemedyOnAByteStablePrefix(): void
    {
        try {
            Diff::compute(["a\nb"], ['c']);
            $this->fail('expected the embedded-newline refusal');
        } catch (InvalidArgumentException $e) {
            $this->assertStringStartsWith(
                'diff sides must contain only strings without an embedded newline;'
                . ' element 0 of the before side carries one',
                $e->getMessage(),
                'the pinned prefix grammar is unchanged',
            );
            $this->assertStringContainsString('FILE_IGNORE_NEW_LINES', $e->getMessage());
            $this->assertStringContainsString('explode($s, -1)', $e->getMessage());
            $this->assertStringContainsString('PREG_SPLIT_NO_EMPTY', $e->getMessage());
        }
    }

    /**
     * sugar-diff-032: `degraded` is an offer, not just a fact — a widened
     * budget re-runs the same inputs through recomputed() with no manual
     * input re-plumbing, and the fresh run carries its own degraded=false.
     */
    public function testRecomputedRerunsADegradedDiffUnderAWidenedBudget(): void
    {
        // 1500x1500 middle (prefix 0, suffix 1 line): the table footprint is
        // 1500*1500 = 2,250,000 cells, far past the 250,000 default budget,
        // so the default run takes the delete-all/insert-all fallback.
        $before = [];
        $after = [];
        for ($i = 1; $i <= 1500; $i++) {
            $before[] = "k{$i}";
            $after[] = ($i % 2 === 1 ? "R{$i}" : "k{$i}");
        }
        $degraded = Diff::compute(implode("\n", $before) . "\n", implode("\n", $after) . "\n");

        $this->assertTrue($degraded->degraded);
        $this->assertSame(1499, $degraded->removedLines(), 'the fallback deletes the whole middle');

        $fresh = $degraded->recomputed(DiffOptions::new()->withMaxLcsCells(2_250_000));

        $this->assertFalse($fresh->degraded, 'the fresh run carries its own degraded fact');
        $this->assertSame(750, $fresh->removedLines(), 'the minimal script removes only the changed lines');
        $this->assertSame(750, $fresh->addedLines());
        $this->assertSame(1500, $fresh->beforeCount, 'same inputs, no manual re-plumbing');
        $this->assertSame(1500, $fresh->afterCount);
    }

    /**
     * sugar-diff-005: the Myers arm's degraded flag carries the same offer.
     * The 1499x1499 middle (suffix 1 line) has D = 1500, so a completed
     * walk retains (1501*1502)/2 = 1,127,251 frontier cells — the 5,000
     * budget stops it, and because the middle also overflows the table
     * budget, the block answers degraded. A widened frontier budget
     * re-walks exact through the recomputed() door.
     */
    public function testRecomputedRerunsAStoppedMyersWalkUnderAWidenedFrontierBudget(): void
    {
        $before = [];
        $after = [];
        for ($i = 1; $i <= 1500; $i++) {
            $before[] = "k{$i}";
            $after[] = ($i % 2 === 1 ? "R{$i}" : "k{$i}");
        }
        $stopped = Diff::compute(
            implode("\n", $before) . "\n",
            implode("\n", $after) . "\n",
            DiffOptions::new()->withAlgorithm(DiffAlgorithm::Myers)->withMaxMyersCells(5_000),
        );

        $this->assertTrue($stopped->degraded, 'the frontier budget stopped the walk');
        $this->assertSame(1499, $stopped->removedLines(), 'the over-budget fallback deletes the whole middle');

        $fresh = $stopped->recomputed(
            DiffOptions::new()->withAlgorithm(DiffAlgorithm::Myers)->withMaxMyersCells(1_200_000),
        );

        $this->assertFalse($fresh->degraded, 'a budget above the retained trace walks exact again');
        $this->assertSame(750, $fresh->removedLines(), 'the minimal script removes only the changed lines');
        $this->assertSame(750, $fresh->addedLines());
    }

    /** @return array{0:string,1:string} */
    private function targetPair(array $range, array $targets): array
    {
        $lines = [];
        for ($i = $range[0]; $i <= $range[1]; $i++) {
            $lines[] = in_array($i, $targets, true) ? 'TARGET' : "line$i";
        }
        $before = implode("\n", $lines) . "\n";

        return [$before, str_replace('TARGET', 'REPLACED', $before)];
    }
}
