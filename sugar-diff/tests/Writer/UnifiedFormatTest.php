<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Writer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\DiffOptions;
use SugarCraft\Diff\Writer\UnifiedFormat;

/**
 * Pins for the `diff -u` text writer: header shapes, the two GNU affordances
 * that are OFF by default to keep the ported engine byte-identical
 * (`/dev/null` empty-side labels, `\ No newline at end of file` markers), and
 * the prefix-free hunk-only mode.
 */
final class UnifiedFormatTest extends TestCase
{
    public function testWriteAndDiffUnifiedAgree(): void
    {
        $diff = Diff::compute('old', 'new');

        $this->assertSame($diff->unified('f.txt'), UnifiedFormat::write($diff, 'f.txt'));
    }

    public function testHeadersCarryNoTimestampAndLabelsArePrefixed(): void
    {
        $diff = Diff::compute("a\n", "b\n");

        $this->assertSame(
            "--- a/old.txt\n+++ b/new.txt\n@@ -1 +1 @@\n-a\n+b\n",
            $diff->unified('old.txt', 'new.txt'),
            'two-path mode mirrors `git diff` a/ b/ labels',
        );
        // One-path mode mirrors the ported unifiedDiff($path, ...).
        $this->assertStringStartsWith("--- a/same\n+++ b/same\n", $diff->unified('same'));
    }

    public function testEmptyDiffWritesNothing(): void
    {
        $this->assertSame('', UnifiedFormat::write(Diff::compute('same', 'same'), 'f'));
    }

    public function testDevNullLabelsAnEmptySideOnlyWhenAsked(): void
    {
        $added = Diff::compute('', "new\n", DiffOptions::new()->withDevNullOnEmptySide());
        $this->assertStringStartsWith("--- /dev/null\n+++ b/n.txt\n", $added->unified('n.txt'));

        $removed = Diff::compute("gone\n", '', DiffOptions::new()->withDevNullOnEmptySide());
        $this->assertStringStartsWith("--- a/g.txt\n+++ /dev/null\n", $removed->unified('g.txt'));

        // Default (faithful-port) polarity: real labels on both sides.
        $this->assertStringStartsWith(
            "--- a/n.txt\n+++ b/n.txt\n",
            Diff::compute('', "new\n")->unified('n.txt'),
        );
    }

    public function testDevNullDoesNotFireForNonEmptySides(): void
    {
        $diff = Diff::compute("a\n", "b\n", DiffOptions::new()->withDevNullOnEmptySide());

        $this->assertStringStartsWith("--- a/f\n+++ b/f\n", $diff->unified('f'));
    }

    public function testNoNewlineAnnotationAnnotatesEveryUnterminatedEofRow(): void
    {
        // Both sides end WITHOUT a newline and both EOF lines change: GNU
        // repeats the annotation after each row.
        $options = DiffOptions::new()->withNoNewlineAnnotation();
        $diff = Diff::compute("a\nb\nc\ndel-me", "a\nb\nc\nadd-me", $options);

        $this->assertSame(
            "@@ -1,4 +1,4 @@\n"
            . " a\n b\n c\n"
            . "-del-me\n\\ No newline at end of file\n"
            . "+add-me\n\\ No newline at end of file\n",
            $diff->hunkText(),
        );
    }

    public function testNoNewlineAnnotationTurnsATerminatorMismatchIntoAGnuPair(): void
    {
        // sugar-diff-022: the old side runs out WITHOUT a newline while the
        // new side ends the same row WITH one — GNU does not fold that to a
        // context row (the terminators differ), it emits a delete/insert
        // pair with the annotation under the old-side row. The pre-022
        // shared-context fold mis-applied under /usr/bin/patch; the shape
        // below is oracle-pinned by UnifiedFormatApplyTest.
        $options = DiffOptions::new()->withNoNewlineAnnotation();
        $diff = Diff::compute("one\ntwo", "zero\none\ntwo\n", $options);

        $this->assertSame(
            "@@ -1,2 +1,3 @@\n"
            . "+zero\n one\n"
            . "-two\n\\ No newline at end of file\n"
            . "+two\n",
            $diff->hunkText(),
        );
    }

    public function testMarkerOptionOffKeepsPortedOutputByteClean(): void
    {
        $diff = Diff::compute("a\ndel-me", "a\nadd-me");

        $this->assertStringNotContainsString('\\ No newline', $diff->unified('f'));
    }

    public function testHunksOnlyOmitsTheFileHeaders(): void
    {
        $diff = Diff::compute("a\n", "b\n");

        $this->assertSame("@@ -1 +1 @@\n-a\n+b\n", $diff->hunkText());
        $this->assertStringNotContainsString('---', $diff->hunkText());
    }

    public function testNoNewlineRowConstantMatchesTheEmittedShape(): void
    {
        $this->assertSame("\\ No newline at end of file\n", UnifiedFormat::NO_NEWLINE_ANNOTATION);
    }

    public function testWriteWithLabelsShipsCallerLabelsVerbatim(): void
    {
        // sugar-diff-003: custom labels are honoured AS GIVEN — no forced
        // a//b/, no /dev/null substitution — while the default path keeps
        // prefixing exactly as before.
        $diff = Diff::compute("a\n", "b\n");

        $this->assertSame(
            "--- old.txt\n+++ new.txt\n@@ -1 +1 @@\n-a\n+b\n",
            UnifiedFormat::writeWithLabels($diff, 'old.txt', 'new.txt'),
        );
        $this->assertSame(
            UnifiedFormat::writeWithLabels($diff, 'old.txt', 'new.txt'),
            $diff->unifiedWithLabels('old.txt', 'new.txt'),
        );
        $this->assertSame(
            "--- a/f\n+++ b/f\n@@ -1 +1 @@\n-a\n+b\n",
            $diff->unified('f'),
        );
    }

    public function testWriteWithLabelsQuotesHostileLabelsIntoOnePhysicalRow(): void
    {
        // The whole point of routing hand-built headers through the library:
        // a label carrying newlines or control bytes can never split the
        // header or forge its own '+++ ' row.
        $diff = Diff::compute("a\n", "b\n");
        $out = $diff->unifiedWithLabels("x\n+++ evil\n", "tail\x01byte");

        $rows = explode("\n", $out);
        $this->assertSame('--- "x\n+++ evil\n"', $rows[0]);
        $this->assertSame('+++ "tail\001byte"', $rows[1]);

        $this->assertSame('', Diff::compute("a\n", "a\n")->unifiedWithLabels('x', 'y'));
    }

    /**
     * The annotation is a POSITION property of the row, not of its printed
     * number: sugar-diff-001 shifts both number columns for the windowed
     * consumers, and `beforeCount`/`afterCount` stay raw line counts. Comparing
     * the shifted number against the raw count silently dropped the marker for
     * every non-zero offset, so a patch of an unterminated file applied with a
     * fabricated trailing newline (sugar-diff-008). All four offset combos must
     * emit both sides' markers over an identical body — only the header moves.
     *
     * @return array<string, array{0:int, 1:int, 2:int, 3:int}>
     */
    public static function offsetCombos(): array
    {
        return [
            'no shift' => [0, 0, 1, 1],
            'both shifted' => [10, 10, 11, 11],
            'new side only' => [0, 10, 1, 11],
            'old side only' => [10, 0, 11, 1],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('offsetCombos')]
    public function testNoNewlineAnnotationSurvivesEveryOffsetCombo(
        int $oldOff,
        int $newOff,
        int $oldStart,
        int $newStart,
    ): void {
        $options = DiffOptions::new()->withNoNewlineAnnotation()
            ->withOldOffset($oldOff)->withNewOffset($newOff);

        $this->assertSame(
            "@@ -$oldStart,4 +$newStart,4 @@\n"
            . " a\n b\n c\n"
            . "-del-me\n\\ No newline at end of file\n"
            . "+add-me\n\\ No newline at end of file\n",
            Diff::compute("a\nb\nc\ndel-me", "a\nb\nc\nadd-me", $options)->hunkText(),
            "offsets $oldOff/$newOff must not lose either marker",
        );
    }

    /**
     * Each side carries its own offset, so each marker must be un-shifted
     * against its own column: the terminated side stays unannotated under every
     * combo while the unterminated one keeps its marker under its own shift.
     *
     * @return array<string, array{0:string, 1:string, 2:string}>
     */
    public static function perSideEofCombos(): array
    {
        return [
            'old side unterminated' => [
                "a\nb\nc\ndel-me",
                "a\nb\nc\nadd-me\n",
                "-del-me\n\\ No newline at end of file\n+add-me\n",
            ],
            'new side unterminated' => [
                "a\nb\nc\ndel-me\n",
                "a\nb\nc\nadd-me",
                "-del-me\n+add-me\n\\ No newline at end of file\n",
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('perSideEofCombos')]
    public function testNoNewlineAnnotationShiftsEachSideByItsOwnOffset(
        string $before,
        string $after,
        string $body,
    ): void {
        foreach (self::offsetCombos() as [$oldOff, $newOff, $oldStart, $newStart]) {
            $options = DiffOptions::new()->withNoNewlineAnnotation()
                ->withOldOffset($oldOff)->withNewOffset($newOff);

            $this->assertSame(
                "@@ -$oldStart,4 +$newStart,4 @@\n a\n b\n c\n" . $body,
                Diff::compute($before, $after, $options)->hunkText(),
                "offsets $oldOff/$newOff must annotate exactly the unterminated side",
            );
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('offsetCombos')]
    public function testContextRowClosingBothSidesIsAnnotatedOnceUnderOffsets(
        int $oldOff,
        int $newOff,
        int $oldStart,
        int $newStart,
    ): void {
        // The shared `keep` tail closes BOTH unterminated sides at once, and it
        // is an Equal row — so both number columns must clear their own shift.
        $options = DiffOptions::new()->withNoNewlineAnnotation()
            ->withOldOffset($oldOff)->withNewOffset($newOff);

        $this->assertSame(
            "@@ -$oldStart,3 +$newStart,3 @@\n a\n-b\n+X\n keep\n\\ No newline at end of file\n",
            Diff::compute("a\nb\nkeep", "a\nX\nkeep", $options)->hunkText(),
        );
    }

    public function testTheOffsetWindowConsumerStaysByteGreenWithTheAnnotationOff(): void
    {
        // The live path: candy-code's BuildsUnifiedDiff shifts both columns by
        // its window delta and never enables the annotation, so it must keep
        // seeing the exact bytes it saw before this fix — the option, not the
        // offset, is the only thing that can add a marker row.
        $shifted = DiffOptions::new()->withOldOffset(10)->withNewOffset(10);
        $windowed = Diff::compute("a\nb\nc\ndel-me", "a\nb\nc\nadd-me", $shifted);

        $this->assertSame(
            "@@ -11,4 +11,4 @@\n a\n b\n c\n-del-me\n+add-me\n",
            $windowed->hunkText(),
        );
        $this->assertStringNotContainsString('\\ No newline', $windowed->unified('f.txt'));

        // Same bytes, same offsets, one option further: the marker rows the
        // combo pins above demand are the ONLY difference the option makes.
        $annotated = Diff::compute("a\nb\nc\ndel-me", "a\nb\nc\nadd-me", $shifted->withNoNewlineAnnotation());
        $rows = array_values(array_filter(
            explode("\n", substr($annotated->hunkText(), 0, -1)),
            static fn (string $row): bool => $row !== trim(UnifiedFormat::NO_NEWLINE_ANNOTATION),
        ));

        $this->assertSame($windowed->hunkText(), implode("\n", $rows) . "\n");
    }

    /**
     * sugar-diff-036: the row writer agrees with the text writer row for
     * row across the GNU parity corpus — explode-equivalent output with no
     * trailing-'' phantom row — and Diff::unifiedRows() rides the same split.
     */
    public function testWriteRowsEqualsTheExplodeOfTheTextWriterOnTheGnuCorpus(): void
    {
        $cases = require __DIR__ . '/../fixtures/gnu-hunk-headers.php';

        foreach ($cases as $name => $case) {
            $diff = Diff::compute($case['old'], $case['new'], DiffOptions::new()->withContextLines($case['context']));

            $rows = UnifiedFormat::writeRows($diff, 'f');

            $this->assertSame(
                explode("\n", rtrim(UnifiedFormat::write($diff, 'f'), "\n")),
                $rows,
                "writeRows() must equal the explode of write(): {$name}",
            );
            $this->assertNotSame('', $rows[count($rows) - 1], "no trailing-'' phantom row: {$name}");
            $this->assertSame($rows, $diff->unifiedRows('f'), "unifiedRows() rides the same split: {$name}");
        }
    }

    public function testRowWritersYieldNoRowsForEqualSides(): void
    {
        $same = Diff::compute("a\n", "a\n");

        $this->assertSame([], UnifiedFormat::writeRows($same, 'f'), 'equal sides emit no rows, mirroring the empty string');
        $this->assertSame([], $same->unifiedRows('f'));
    }

    public function testUnifiedRowsIsKeyedByItsLabelsLikeTheStringMemo(): void
    {
        $diff = Diff::compute("a\n", "b\n");

        $this->assertSame(
            ['--- a/f', '+++ b/f', '@@ -1 +1 @@', '-a', '+b'],
            $diff->unifiedRows('f'),
            'one entry per physical row, terminators consumed by the split',
        );
        $this->assertSame(
            ['--- a/g', '+++ b/g', '@@ -1 +1 @@', '-a', '+b'],
            $diff->unifiedRows('g'),
            'a different label re-renders instead of serving a stale cached row list',
        );
    }
}
