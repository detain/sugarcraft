<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests\Writer;

use InvalidArgumentException;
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

    /**
     * sugar-diff-003: the gitStyle() preset emits git's creation header — the
     * `--- /dev/null` row over the `@@ -0,0 +1,N @@` hunk — where the ported
     * default still names an old file that never existed. The preset is
     * additive, so both shapes are pinned here against each other.
     */
    public function testGitStyleEmitsTheGitCreationHeaderPair(): void
    {
        $this->assertSame(
            "--- /dev/null\n+++ b/fresh.txt\n@@ -0,0 +1,2 @@\n+l1\n+l2\n",
            Diff::compute('', "l1\nl2\n", DiffOptions::gitStyle())->unified('fresh.txt'),
        );
        $this->assertSame(
            "--- a/fresh.txt\n+++ b/fresh.txt\n@@ -0,0 +1,2 @@\n+l1\n+l2\n",
            Diff::compute('', "l1\nl2\n")->unified('fresh.txt'),
            'the ported default keeps its dev-null-free shape (owner BC call, not flipped)',
        );
    }

    /** sugar-diff-003: the deletion mirrors the creation. */
    public function testGitStyleEmitsTheMirroredDeletionHeader(): void
    {
        $this->assertSame(
            "--- a/gone.txt\n+++ /dev/null\n@@ -1,2 +0,0 @@\n-l1\n-l2\n",
            Diff::compute("l1\nl2\n", '', DiffOptions::gitStyle())->unified('gone.txt'),
        );
    }

    /**
     * sugar-diff-003: the creation of an EMPTY file has no hunk to carry the
     * `/dev/null` claim, and the ported `''` return left candy-git
     * hand-forging the pair (Git.php:723-726). The writer emits it itself now
     * — headers only, the label-list shape that consumer holds: measured
     * against git 2.43, `git apply` refuses a hunk-less patch and git prints
     * no `--- /dev/null` pair at all for a zero-line creation, so the
     * APPLYable creation is the one with its `@@` block (pinned by
     * UnifiedFormatGitApplyTest), not this envelope.
     */
    public function testEmptyFileCreationEmitsTheLabelPairInsteadOfTheEmptyString(): void
    {
        $this->assertSame(
            "--- /dev/null\n+++ b/e.txt\n",
            UnifiedFormat::write(Diff::compute('', '', DiffOptions::gitStyle()), 'e.txt'),
        );
        // The pair needs the dev-null door: the ported polarity keeps '' for
        // empty-to-empty, and an equal NON-empty pair stays '' under the
        // preset too — "no change" still means no bytes.
        $this->assertSame('', UnifiedFormat::write(Diff::compute('', '', DiffOptions::new()), 'e.txt'));
        $this->assertSame(
            '',
            UnifiedFormat::write(Diff::compute("x\n", "x\n", DiffOptions::gitStyle()), 'f.txt'),
        );
        // The row vocabulary rides the same text.
        $this->assertSame(
            ['--- /dev/null', '+++ b/e.txt'],
            Diff::compute('', '', DiffOptions::gitStyle())->unifiedRows('e.txt'),
        );
    }

    /**
     * sugar-diff-037: `withLabelPrefix(false)` is the missing middle between
     * the baked pair and writeWithLabels()'s fully-formed labels — the header
     * carries the bare paths the caller passed, so the policy that lived in
     * candy-code's headerPaths() re-implementation is configuration.
     */
    public function testLabelPrefixOffEmitsBarePathHeaders(): void
    {
        $bare = DiffOptions::new()->withLabelPrefix(false);

        $this->assertSame(
            "--- /abs/outside.txt\n+++ /abs/outside.txt\n@@ -1 +1 @@\n-a\n+b\n",
            UnifiedFormat::write(Diff::compute("a\n", "b\n", $bare), '/abs/outside.txt'),
        );
        $this->assertSame(
            "--- old.txt\n+++ new.txt\n@@ -1 +1 @@\n-a\n+b\n",
            UnifiedFormat::write(Diff::compute("a\n", "b\n", $bare), 'old.txt', 'new.txt'),
        );
        // ON — the published default — keeps baking a/ and b/.
        $this->assertSame(
            "--- a/old.txt\n+++ b/new.txt\n@@ -1 +1 @@\n-a\n+b\n",
            UnifiedFormat::write(Diff::compute("a\n", "b\n"), 'old.txt', 'new.txt'),
        );
    }

    /** The two label doors are independent: prefix-off + dev-null combined. */
    public function testLabelPrefixOffCombinesWithDevNullOnEmptySide(): void
    {
        $opts = DiffOptions::gitStyle()->withLabelPrefix(false);

        $this->assertSame(
            "--- /dev/null\n+++ fresh.txt\n@@ -0,0 +1 @@\n+l1\n",
            UnifiedFormat::write(Diff::compute('', "l1\n", $opts), 'fresh.txt'),
        );
        $this->assertSame(
            "--- gone.txt\n+++ /dev/null\n@@ -1 +0,0 @@\n-l1\n",
            UnifiedFormat::write(Diff::compute("l1\n", '', $opts), 'gone.txt'),
        );
        // /dev/null never takes the prefix — not even for the hunk-less
        // empty-file creation envelope.
        $this->assertSame(
            "--- /dev/null\n+++ e.txt\n",
            UnifiedFormat::write(Diff::compute('', '', $opts), 'e.txt'),
        );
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
    /**
     * sugar-diff-012: quotePath was private and had no inverse — a C-quoted
     * header label was undecodable through the public API. unquotePath is
     * the byte-inverse on the whole quoting corpus (the shapes pinned in
     * UnifiedFormatQuotingTest, plus edge labels): write a path, read the
     * emitted label back off the header row, unquote it, and the original
     * path stands byte-for-byte.
     */
    public function testUnquotePathIsTheByteInverseOfQuotePathOnTheQuotingCorpus(): void
    {
        $diff = Diff::compute("a\n", "b\n");

        // writeWithLabels() ships labels through quotePath verbatim (no
        // prefix policy in the way), so the emitted label IS quotePath's
        // answer and unquotePath must undo it exactly.
        $corpus = [
            "x\n+++ b/forged",
            "\x1b[31mred",
            "t\tab\x08c\x0bd\x0ce\r",
            "\x7f\x07bell",
            'q"u\ote',
            'src/Thing.php',
            "caf\xC3\xA9/na\xC3\xAFve.txt",
            'w"ird.txt',
            '/dev/null',
            '"',
            '\\',
            "\x00nul",
            '',
        ];

        foreach ($corpus as $path) {
            $patch = UnifiedFormat::writeWithLabels($diff, $path, $path);
            $emitted = substr(explode("\n", $patch)[0], 4);

            $this->assertSame(
                $path,
                UnifiedFormat::unquotePath($emitted),
                'unquotePath must invert the emitted label for ' . json_encode($path),
            );
        }
    }

    /**
     * sugar-diff-012 (unquoted-quirk pair, arm one): a clean label passes
     * quotePath unquoted, so unquotePath's clean arm must answer identity —
     * and it never sees a quoted body by accident, because both doors test
     * the same trigger predicate.
     */
    public function testCleanLabelsAreTheirOwnQuotedFormOnBothDoors(): void
    {
        foreach (['src/Thing.php', '/dev/null', "caf\xC3\xA9/na\xC3\xAFve.txt", 'a/b', ''] as $clean) {
            $this->assertSame($clean, UnifiedFormat::unquotePath($clean), json_encode($clean));
        }

        $patch = UnifiedFormat::write(Diff::compute("a\n", "b\n"), 'src/Thing.php');
        $this->assertStringStartsWith(
            "--- a/src/Thing.php\n",
            $patch,
            'the writer emits the clean label unquoted, so the emitted label is its own inverse input',
        );
    }

    /**
     * sugar-diff-012 (unquoted-quirk pair, arm two): shapes quotePath can
     * never emit are refused loudly, not trimmed into a plausible path.
     * The naive door (strip quotes always / substr past the opener) would
     * answer every one of these with a confidently wrong string — this pin
     * is the mutation guard against that shortcut.
     */
    public function testMalformedQuoteShapesAreRefusedLoudly(): void
    {
        $malformed = [
            '"' => 'a lone quote is neither form',
            '"unclosed' => 'opens a quote, never closes it',
            'ends"' => 'carries the trigger byte with no opening quote',
            'a"b' => 'a raw quote mid-label — quotePath would have escaped it',
            '"a"b"' => 'the quote closes early — an unescaped interior quote is impossible',
            '"bad\q"' => 'unknown escape',
            '"sh\12"' => 'two octal digits — a corrupt remainder, not a truncatable number',
            '"trail\\' => 'dangling backslash at the end of the body',
        ];

        foreach ($malformed as $label => $why) {
            try {
                $got = UnifiedFormat::unquotePath($label);
                $this->fail("{$why} must be refused; got " . var_export($got, true));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * sugar-diff-012: every escape arm the writer can emit decodes — the
     * eight named C escapes, the three-octal-digit leg for the remaining
     * control bytes, and (reading live git, which also octal-escapes high
     * bytes this writer ships raw) the git-style \303\251 shape.
     */
    public function testUnquotePathDecodesEveryEscapeArmTheWriterEmits(): void
    {
        $this->assertSame('', UnifiedFormat::unquotePath('""'), 'the empty quoted label decodes to the empty path');
        $this->assertSame('a', UnifiedFormat::unquotePath('"a"'));
        $this->assertSame(
            "b\x08\t\n\v\f\r\\\"e",
            UnifiedFormat::unquotePath('"' . 'b' . '\b\t\n\v\f\r' . '\\\\' . '\\"' . 'e' . '"'),
            'all eight named arms in one pass',
        );

        $all = '';
        for ($byte = 0; $byte <= 0x1F; $byte++) {
            $all .= chr($byte);
        }
        $all .= "\x7F";

        $patch = UnifiedFormat::writeWithLabels(Diff::compute("a\n", "b\n"), $all, $all);
        $emitted = substr(explode("\n", $patch)[0], 4);
        $this->assertSame($all, UnifiedFormat::unquotePath($emitted), 'every control byte round-trips');

        $this->assertSame(
            "\xC3\xA9",
            UnifiedFormat::unquotePath('"\303\251"'),
            'git-style high-byte octals decode even though this writer ships those raw',
        );
    }
}
