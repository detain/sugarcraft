<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Writer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\Line;
use SugarCraft\Diff\LineKind;
use SugarCraft\Diff\Writer\SideBySideFormat;
use SugarCraft\Diff\Writer\SideBySideRow;

/**
 * Pins for the side-by-side row pairing: removal/added runs pair line by
 * line, leftovers stand alone, context passes through paired with itself,
 * nothing pairs across a hunk boundary, and the reader path
 * ({@see SideBySideFormat::fromUnified()}) yields exactly the rows the
 * writer path yields for the same change — including when the writer
 * annotates an unterminated end-of-file row.
 */
final class SideBySideFormatTest extends TestCase
{
    /** @return list<array{0:?string,1:?string}> left/right texts per row */
    private static function shape(array $rows): array
    {
        return array_map(
            static fn (SideBySideRow $r): array => [
                $r->left?->text,
                $r->right?->text,
            ],
            $rows,
        );
    }

    public function testReplaceRunPairsLineByLine(): void
    {
        $rows = SideBySideFormat::rows(Diff::compute("a\nb\n", "x\ny\n"));

        $this->assertSame([['a', 'x'], ['b', 'y']], self::shape($rows));
    }

    public function testEachSideCarriesItsOwnKindAndLineNumbers(): void
    {
        $rows = SideBySideFormat::rows(Diff::compute("a\n", "x\n"));
        $row = $rows[0];

        $this->assertTrue($row->isPaired());
        $this->assertSame(LineKind::Delete, $row->left?->kind);
        $this->assertSame(1, $row->left?->oldNumber);
        $this->assertNull($row->left?->newNumber);
        $this->assertSame(LineKind::Insert, $row->right?->kind);
        $this->assertSame(1, $row->right?->newNumber);
        $this->assertNull($row->right?->oldNumber);
    }

    public function testMoreRemovalsThanAdditionsLeaveTheExtraLinesOnTheLeft(): void
    {
        // 'b' and 'c' go, only 'x' arrives: c pairs with nothing and stands
        // alone below the paired b/x row. The leading context row passes
        // through paired (default 3-line context covers this whole file).
        $rows = SideBySideFormat::rows(Diff::compute("a\nb\nc\n", "a\nx\n"));

        $this->assertSame([['a', 'a'], ['b', 'x'], ['c', null]], self::shape($rows));
    }

    public function testMoreAdditionsThanRemovalsLeaveTheExtraLinesOnTheRight(): void
    {
        $rows = SideBySideFormat::rows(Diff::compute("a\nb\n", "a\nx\ny\nz\n"));

        $this->assertSame([['a', 'a'], ['b', 'x'], [null, 'y'], [null, 'z']], self::shape($rows));
    }

    public function testRunsSeparatedByContextDoNotPairAcrossIt(): void
    {
        // 'a' goes, 'b' stays, 'X' arrives. The context row splits the two
        // changed runs: pairing 'a' with 'X' would show the addition as
        // replacing a line above the common row it actually sits under.
        $diff = Diff::compute("a\nb\n", "b\nX\n");

        $this->assertSame([['a', null], ['b', 'b'], [null, 'X']], self::shape(SideBySideFormat::rows($diff)));
        $this->assertSame(
            [['a', null], ['b', 'b'], [null, 'X']],
            self::shape(SideBySideFormat::fromUnified($diff->unified('f.txt'))),
        );
    }

    public function testContextPassesThroughPairedWithItself(): void
    {
        $rows = SideBySideFormat::rows(Diff::compute("keep\ngone\n", "keep\nadded\n"));
        $context = $rows[0];

        $this->assertSame('keep', $context->left?->text);
        $this->assertSame($context->left, $context->right, 'one immutable row fills both halves');
        $this->assertSame(LineKind::Equal, $context->left?->kind);
        $this->assertSame(1, $context->left?->oldNumber);
        $this->assertSame(1, $context->left?->newNumber);
        $this->assertSame([['keep', 'keep'], ['gone', 'added']], self::shape($rows));
    }

    public function testPairingNeverCrossesAHunkBoundary(): void
    {
        // -U0 shape: hunk 1 removes 'a', hunk 2 replaces 'y' with 'z'. If the
        // two regions were walked as one run, 'a' would pair with 'z' — a
        // removal in one hunk shown as replaced by an addition in another.
        $options = DiffOptions::new()->withContextLines(0);
        $diff = Diff::compute("a\nx\nx\ny\n", "x\nx\nz\n", $options);

        $this->assertCount(2, $diff->hunks, 'the edits must be far enough apart to stay two hunks');
        $this->assertSame([['a', null], ['y', 'z']], self::shape(SideBySideFormat::rows($diff)));
        $this->assertSame(
            self::shape(SideBySideFormat::rows($diff)),
            self::shape(SideBySideFormat::fromUnified($diff->unified('f.txt'))),
            'the reader path must not pair across the @@ boundary either',
        );
    }

    public function testEmptyDiffProducesNoRows(): void
    {
        $this->assertSame([], SideBySideFormat::rows(Diff::compute('same', 'same')));
        $this->assertSame([], SideBySideFormat::fromUnified(''));
    }

    public function testFileHeadersAreSkippedRatherThanCountedAsEdits(): void
    {
        $patch = "diff --git a/f.txt b/f.txt\n"
            . "index 1111111..2222222 100644\n"
            . "--- a/f.txt\n"
            . "+++ b/f.txt\n"
            . "@@ -1 +1 @@\n"
            . "-old\n"
            . "+new\n";

        $this->assertSame([['old', 'new']], self::shape(SideBySideFormat::fromUnified($patch)));
    }

    public function testNoNewlineAnnotationDoesNotSplitAPairingRun(): void
    {
        // GNU writes the annotation between the removal and the addition here
        // (the old side ends unterminated). It occupies no line of either
        // file, so it must not stand alone on the left and leave 'add' alone
        // on the right — both paths must still show one paired row.
        $options = DiffOptions::new()->withNoNewlineAnnotation();
        $diff = Diff::compute('del', 'add', $options);

        $this->assertStringContainsString("\\ No newline at end of file\n", $diff->unified('f'));
        $this->assertSame([['del', 'add']], self::shape(SideBySideFormat::rows($diff)));
        $this->assertSame(
            self::shape(SideBySideFormat::rows($diff)),
            self::shape(SideBySideFormat::fromUnified($diff->unified('f'))),
        );
    }

    /**
     * Parity battery: for every change, the hunk-model path and the patch-
     * text path must return equal rows — same pairing, same kinds, same
     * side-specific line numbers, verbatim texts.
     *
     * @return array<string, array{0:string, 1:string, 2:?DiffOptions}>
     */
    public static function parityFixtures(): array
    {
        $wide = DiffOptions::new()->withContextLines(5);
        $tight = DiffOptions::new()->withContextLines(0);
        $annotations = DiffOptions::new()->withNoNewlineAnnotation();
        $devNull = DiffOptions::new()->withDevNullOnEmptySide();

        return [
            'simple replace' => ["one\ntwo\nthree\n", "one\nTWO\nthree\n", null],
            'uneven left' => ["a\nb\nc\nd\n", "a\nx\nd\n", $wide],
            'uneven right' => ["a\nb\n", "a\nx\ny\nz\n", $wide],
            'insert only' => ["a\nb\n", "a\nnew\nb\n", $wide],
            'delete only' => ["a\nb\nc\n", "a\nc\n", $wide],
            'file added' => ['', "brand new\n", $devNull],
            'file removed' => ["brand new\n", '', $devNull],
            'two hunks with context' => [
                "1\n2\n3\n4\n5\n6\n7\n8\n9\n10\n11\n12\n",
                "X\n2\n3\n4\n5\n6\n7\n8\n9\n10\n11\nY\n",
                null,
            ],
            'tight hunks do not merge' => ["a\nk1\nk2\nk3\nk4\nb\n", "p\nk1\nk2\nk3\nk4\nq\n", $tight],
            'blank content lines' => ["a\n\nb\n", "a\n\n\nb\n", $wide],
            'empty context rows' => ["keep\n\ngone\n", "keep\n\nadded\n", $wide],
            'sql comment shaped removals' => ["-- drop table\nuseful\n++ counter\n", "-- alter table\nuseful\n++ count\n", $wide],
            'hunk-header shaped content' => ["@@ -1 +1 @@\nreal\n", "@@ -2 +2 @@\nreal\n", $wide],
            'unterminated both ends' => ["same\nold-tail", "same\nnew-tail", $annotations],
            'unterminated old side only' => ["head\ntail-no-eol", "head\ntail-no-eol\nadded\n", $annotations],
            'unterminated new side only' => ["head\ntail\n", "head\n", $annotations],
            'no context replace at eof' => ["a\nlast-old", "a\nlast-new", $tight],
            'crlf content' => ["a\r\nb\r\n", "a\r\nc\r\n", $wide],
        ];
    }

    /**
     * @param string     $before
     * @param string     $after
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parityFixtures')]
    public function testFromUnifiedReturnsTheSameRowsAsFromADiff(string $before, string $after, ?DiffOptions $options): void
    {
        $diff = Diff::compute($before, $after, $options);

        $this->assertEquals(
            SideBySideFormat::rows($diff),
            SideBySideFormat::fromUnified($diff->unified('f.txt', 'g.txt')),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('parityFixtures')]
    public function testEveryParityFixtureActuallyPairsSomething(string $before, string $after, ?DiffOptions $options): void
    {
        $rows = SideBySideFormat::rows(Diff::compute($before, $after, $options));

        // Vacuity arm: a fixture that produced zero rows would let the parity
        // test above pass against a dead reader path.
        $this->assertNotSame([], $rows, 'fixture carries a change the walk must show');
        foreach ($rows as $row) {
            $this->assertTrue(
                $row->left !== null || $row->right !== null,
                'a produced row always carries at least one side',
            );
        }
    }

    /**
     * sugar-diff-016: a host that split the patch itself sees the same walk.
     * The pre-split must be terminator-aware — `rtrim($patch, "\n")` only —
     * so a CRLF patch keeps its trailing CR inside the last row exactly as
     * UnifiedScan::rowsOf() reports it (a default rtrim() would eat it).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parityFixtures')]
    public function testAHostPreSplitListChannelIsByteEqualToTheStringChannel(
        string $before,
        string $after,
        ?DiffOptions $options,
    ): void {
        $patch = Diff::compute($before, $after, $options)->unified('f.txt', 'g.txt');

        $this->assertEquals(
            SideBySideFormat::fromUnified($patch),
            SideBySideFormat::fromUnified(explode("\n", rtrim($patch, "\n"))),
        );
    }

    /**
     * The list channel carries newlines verbatim (sugar-diff-016): a passed
     * row that embeds "\n" is one ordinary row with that exact text — no
     * refusal, no re-split. A host printing scanned text owns sanitising.
     */
    public function testListRowsMayCarryNewlinesAndAreReportedVerbatim(): void
    {
        $forged = "--- a\n+++ forged";

        $rows = SideBySideFormat::fromUnified([
            '--- a/file',
            '+++ b/file',
            '@@ -1 +1 @@',
            '-' . $forged,
        ]);

        $this->assertCount(1, $rows, 'the newline-carrying element is one row, not two');
        $this->assertSame($forged, $rows[0]->left?->text, 'the embedded newline rides verbatim');
        $this->assertSame(\SugarCraft\Diff\LineKind::Delete, $rows[0]->left?->kind);
    }

    /**
     * Scaling pin for #103: pairing one changed region must cost time linear
     * in its rows. A whole-file replacement (the degraded fallback) queues
     * 100 000 removals followed by 100 000 additions in a single run — when
     * the queue was consumed with array_shift, every pairing re-indexed all
     * remaining rows (~9 s measured for the shift shape, tens of ms for the
     * cursor). Arms are deliberately generous so this is a regression alarm,
     * not a tight wall-clock budget: the ratio arm compares against a linear
     * walk that allocates the same number of row objects (same cost class, so
     * GC and allocator pressure hit both sides equally), and the absolute arm
     * sits two orders of magnitude above the cursor cost while an order of
     * magnitude below the old shift cost.
     */
    public function testPairingAHundredThousandRowRunScalesLinearly(): void
    {
        $n = 100_000;
        $before = [];
        $after = [];
        for ($i = 0; $i < $n; $i++) {
            $before[] = "old line $i";
            $after[] = "new line $i";
        }
        $diff = Diff::compute(
            implode("\n", $before) . "\n",
            implode("\n", $after) . "\n",
            DiffOptions::new()->withMaxLcsCells(64),
        );
        unset($before, $after);

        $body = $diff->hunks[0]->lines();
        $this->assertSame(2 * $n, count($body), 'the fixture must really be one whole-file replacement run');

        // Linear reference of the same cost class: one object allocation and
        // one append per body row with no pairing logic — deliberately the
        // generous side (2 allocations per produced row, so the constant
        // factor below only ever favours the measured walk).
        $t0 = hrtime(true);
        $reference = [];
        foreach ($body as $line) {
            $reference[] = new SideBySideRow($line, null);
        }
        $referenceNs = max(hrtime(true) - $t0, 1);
        $this->assertCount(2 * $n, $reference);
        unset($reference);

        $t0 = hrtime(true);
        $rows = SideBySideFormat::rows($diff);
        $elapsedNs = hrtime(true) - $t0;

        $this->assertCount($n, $rows, 'every removal must pair with its addition — a lone null would still finish fast');
        $this->assertLessThanOrEqual(
            10 * $referenceNs,
            $elapsedNs,
            sprintf('pairing %d rows cost %.1f ms against a %.1f ms linear walk of the same region', $n, $elapsedNs / 1e6, $referenceNs / 1e6),
        );
        $this->assertLessThan(
            2_000_000_000,
            $elapsedNs,
            sprintf('pairing %d rows cost %.1f ms — the quadratic shift shape is back', $n, $elapsedNs / 1e6),
        );
    }

    /**
     * sd-S15: the rows door pairs a caller-held `list<Line>` directly — no
     * implode-to-text, no re-parse — and hands back the GIVEN instances on
     * the sides, so a host can trust object identity through the door.
     */
    public function testFromRowsPairsACallerHeldRowListWithoutATextRoundTrip(): void
    {
        $keep = new Line(LineKind::Equal, 'keep', 1, 1);
        $gone = new Line(LineKind::Delete, 'gone', 2, null);
        $extra = new Line(LineKind::Delete, 'also-gone', 3, null);
        $added = new Line(LineKind::Insert, 'new', null, 2);

        $paired = SideBySideFormat::fromRows([$keep, $gone, $extra, $added]);

        $this->assertSame(
            [['keep', 'keep'], ['gone', 'new'], ['also-gone', null]],
            self::shape($paired),
            'the same pairing rule as the other doors: context passes through, oldest removal pairs first, leftover stands alone',
        );
        $this->assertSame($keep, $paired[0]->left, 'the door pairs the given instances, never a copy');
        $this->assertSame($keep, $paired[0]->right);
        $this->assertSame($gone, $paired[1]->left);
        $this->assertSame($added, $paired[1]->right);
        $this->assertSame($extra, $paired[2]->left);
        $this->assertNull($paired[2]->right);
    }

    /**
     * sd-S15: the load-bearing identity quirk gets its own pin — a context
     * row rides BOTH sides of its output row as the SAME immutable Line
     * instance. Consumers count coverage through `spl_object_id()` on the
     * strength of exactly this.
     */
    public function testFromRowsCarriesContextAsOneInstanceAcrossBothSides(): void
    {
        $context = new Line(LineKind::Equal, 'shared', 1, 1);
        $paired = SideBySideFormat::fromRows([$context, new Line(LineKind::Delete, 'x', 2, null)]);

        $this->assertSame($context, $paired[0]->left);
        $this->assertSame($context, $paired[0]->right);
        $this->assertSame(
            $paired[0]->left,
            $paired[0]->right,
            'context is one instance on both halves, not two equal instances',
        );
        $this->assertSame('x', $paired[1]->left?->text);
        $this->assertNull($paired[1]->right);
    }

    /**
     * sd-S15 completeness pin: every input row appears on exactly one
     * output row's side (context riding both sides as one instance), so the
     * total side-membership count is `count(input) + count(context)` and the
     * unique-object coverage is exactly the input set — the candy-code
     * renderer's spl_object_id oracle collapsed to a count check. Mutation
     * alarm: dropping (or duplicating) a row from the walk reddens one of
     * the two counts here.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('parityFixtures')]
    public function testFromRowsCoversEveryInputRowExactlyOnce(
        string $before,
        string $after,
        ?DiffOptions $options,
    ): void {
        $diff = Diff::compute($before, $after, $options);

        $inputs = [];
        $paired = [];
        foreach ($diff->hunks as $hunk) {
            $lines = $hunk->lines();
            foreach ($lines as $line) {
                $inputs[] = $line;
            }
            foreach (SideBySideFormat::fromRows($lines) as $row) {
                $paired[] = $row;
            }
        }

        $this->assertNotSame([], $inputs, 'vacuity arm: the fixture must carry hunk rows');

        $context = 0;
        foreach ($inputs as $line) {
            if ($line->kind === LineKind::Equal) {
                $context++;
            }
        }

        $sideIds = [];
        foreach ($paired as $row) {
            if ($row->left !== null) {
                $sideIds[] = spl_object_id($row->left);
            }
            if ($row->right !== null) {
                $sideIds[] = spl_object_id($row->right);
            }
        }

        $this->assertCount(
            count($inputs) + $context,
            $sideIds,
            'total side membership: each row once, plus the second half of every context row',
        );
        $inputIds = array_map('spl_object_id', $inputs);
        sort($inputIds);
        $covered = array_unique($sideIds);
        sort($covered);
        $this->assertSame(
            $inputIds,
            $covered,
            'every input instance is covered exactly once and nothing foreign appears',
        );
    }

    /**
     * The GNU hunk-header parity corpus (tests/fixtures/gnu-hunk-headers.php):
     * 14 cases captured from `diff -U<n>` — old/new text, the context width
     * and GNU's own hunk bytes.
     *
     * @return array<string, array{0:string, 1:string, 2:int, 3:string}>
     */
    public static function gnuCorpus(): array
    {
        $cases = require __DIR__ . '/../fixtures/gnu-hunk-headers.php';

        $out = [];
        foreach ($cases as $name => $case) {
            $out[$name] = [$case['old'], $case['new'], $case['context'], $case['hunks']];
        }

        return $out;
    }

    /**
     * sd-S15 parity: fromUnified (over GNU's recorded bytes) and fromRows
     * (over the same change's hunk lines, walked one hunk at a time) agree
     * row-for-row on the whole GNU fixture corpus — and object identity is
     * preserved through both doors: every context row rides both sides of
     * its row as one instance on each side of the comparison.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('gnuCorpus')]
    public function testFromRowsAndFromUnifiedAgreeRowForRowAtTheGnuCorpus(
        string $old,
        string $new,
        int $context,
        string $hunks,
    ): void {
        $diff = Diff::compute($old, $new, DiffOptions::new()->withContextLines($context));

        $fromText = SideBySideFormat::fromUnified($hunks);
        $fromRows = [];
        foreach ($diff->hunks as $hunk) {
            foreach (SideBySideFormat::fromRows($hunk->lines()) as $row) {
                $fromRows[] = $row;
            }
        }

        $this->assertEquals($fromText, $fromRows, 'both doors agree row-for-row');
        $this->assertNotSame([], $fromRows, 'vacuity arm: the case must pair something');
        foreach ($fromText as $row) {
            if ($row->left?->kind === LineKind::Equal) {
                $this->assertSame($row->left, $row->right, 'identity through the text door');
            }
        }
        foreach ($fromRows as $row) {
            if ($row->left?->kind === LineKind::Equal) {
                $this->assertSame($row->left, $row->right, 'identity through the rows door');
            }
        }
    }

    /**
     * sd-S15 guard law (rides sugar-diff-009): a keyed array is refused, not
     * silently index-ignored, and the message names the door.
     */
    public function testFromRowsRefusesAKeyedArray(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('diff rows must be a list of Lines (side-by-side rows input)');

        SideBySideFormat::fromRows(['k' => new Line(LineKind::Equal, 'a', 1, 1)]);
    }

    /** sd-S15 guard law: a non-Line element is refused naming its index. */
    public function testFromRowsNamesTheIndexOfANonLineElement(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'diff rows must contain only Lines; element 1 of the side-by-side rows input is not a Line',
        );

        SideBySideFormat::fromRows([new Line(LineKind::Equal, 'a', 1, 1), '-raw row']);
    }
}
