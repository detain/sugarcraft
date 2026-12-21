<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use OutOfRangeException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\Patch;
use SugarCraft\Diff\Reader\ScanRowKind;
use SugarCraft\Diff\Reader\UnifiedScan;

/**
 * Patch selection and reconstruction: header/hunk scanning, per-hunk
 * self-contained selections, and the empty-patch contract.
 */
final class PatchTest extends TestCase
{
    private const SRC_DIR = __DIR__ . '/../src';

    /**
     * A three-hunk, two-section capture: git's preamble, a whole hunk, a
     * second hunk that shares that section and carries the no-newline
     * annotation, unclaimed junk that opens a second section, and a tail
     * hunk whose declared counts run past the rows that ever arrived.
     */
    private const RAW_MULTI_SECTION = "diff --git a/x b/x\n--- a/x\n+++ b/x\n"
        . "@@ -1,3 +1,3 @@ ctx\n a\n-b\n+B\n"
        . "@@ -10 +10 @@\n-j\n+J\n\\ No newline at end of file\n"
        . "trailing junk\n--- a/y\n+++ b/y\n"
        . "@@ -1,4 +1,4 @@\n y1\n-y2\n+Y2\n";

    public function testSingleHunkRoundTripsByteForByte(): void
    {
        $raw = "--- a/x\n+++ b/x\n@@ -1,3 +1,3 @@\n a\n-b\n+B\n c\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(1, $patch->hunks());
        self::assertFalse($patch->truncated());
        self::assertSame($raw, $patch->toPatch());
    }

    public function testSelectionsAreSelfContainedAndShareTheirSectionHeader(): void
    {
        $raw = "--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+A\n@@ -10 +10 @@\n-b\n+B\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(2, $patch->hunks());
        self::assertSame("--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+A\n", $patch->hunk(0)->toPatch());
        self::assertSame("--- a/x\n+++ b/x\n@@ -10 +10 @@\n-b\n+B\n", $patch->hunk(1)->toPatch());
        self::assertSame($raw, $patch->toPatch());
    }

    public function testMultiFileSelectionCarriesOnlyItsOwnFileHeader(): void
    {
        $raw = "--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+A\n"
            . "--- a/y\n+++ b/y\n@@ -2 +2,2 @@\n-b\n+B\n+C\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(2, $patch->hunks());
        self::assertSame(
            "--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+A\n",
            $patch->hunk(0)->toPatch()
        );
        self::assertSame(
            "--- a/y\n+++ b/y\n@@ -2 +2,2 @@\n-b\n+B\n+C\n",
            $patch->hunk(1)->toPatch()
        );
    }

    public function testHeaderOnlyDiffSelectsToTheEmptyPatch(): void
    {
        $patch = Patch::fromRaw("--- a/x\n+++ b/x\n");

        self::assertSame(0, $patch->hunks());
        self::assertFalse($patch->truncated());
        self::assertSame('', $patch->toPatch());
    }

    public function testBeheadedTailIsFlaggedTruncated(): void
    {
        $raw = "--- a/x\n+++ b/x\n@@ -1,4 +1,4 @@\n a\n-b\n+B\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(1, $patch->hunks());
        self::assertTrue($patch->truncated());
    }

    public function testEmptyInputParsesToNoHunks(): void
    {
        self::assertSame(0, Patch::fromRaw('')->hunks());
        self::assertSame('', Patch::fromRaw('')->toPatch());
        self::assertSame(0, Patch::fromRaw([])->hunks());
        self::assertSame('', Patch::fromRaw([])->toPatch());
    }

    public function testSelectionBeyondTheLastHunkRefuses(): void
    {
        $patch = Patch::fromRaw("@@ -1 +1 @@\n-a\n+A\n");

        $this->expectException(OutOfRangeException::class);

        $patch->hunk(1);
    }

    public function testNegativeSelectionRefuses(): void
    {
        $patch = Patch::fromRaw("@@ -1 +1 @@\n-a\n+A\n");

        $this->expectException(OutOfRangeException::class);

        $patch->hunk(-1);
    }

    public function testEngineOutputParsesBackToItsHunks(): void
    {
        $before = implode("\n", [
            'a1', 'a2', 'a3', 'a4', 'old5', 'a6', 'a7', 'a8',
            'a9', 'a10', 'a11', 'a12', 'a13', 'old14', 'a15', 'a16',
        ]) . "\n";
        $after = implode("\n", [
            'a1', 'a2', 'a3', 'a4', 'new5', 'a6', 'a7', 'a8',
            'a9', 'a10', 'a11', 'a12', 'a13', 'new14', 'a15', 'a16',
        ]) . "\n";

        $raw = Diff::compute($before, $after)->unified('a/f', 'b/f');
        $patch = Patch::fromRaw($raw);

        self::assertSame(2, $patch->hunks());
        self::assertFalse($patch->truncated());
        self::assertSame($raw, $patch->toPatch());

        $first = $patch->hunk(0)->toPatch();
        self::assertStringContainsString('@@ -2,7 +2,7 @@', $first);
        self::assertStringContainsString('new5', $first);
        self::assertStringNotContainsString('new14', $first);

        $second = $patch->hunk(1)->toPatch();
        self::assertStringContainsString('@@ -11,6 +11,6 @@', $second);
        self::assertStringContainsString('new14', $second);
        self::assertStringNotContainsString('new5', $second);
    }

    public function testListAndStringShapesParseIdentically(): void
    {
        $raw = "--- a/x\n+++ b/x\n@@ -1,3 +1,3 @@\n a\n-b\n+B\n c\n";

        $fromList = Patch::fromRaw(\explode("\n", \substr($raw, 0, -1)));

        self::assertSame($raw, $fromList->toPatch());
    }

    public function testNoNewlineAnnotationRidesTheHunkWithoutSpendingBudget(): void
    {
        $raw = "@@ -1 +1 @@\n-old\n+new\n\\ No newline at end of file\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(1, $patch->hunks());
        self::assertFalse($patch->truncated());
        self::assertSame($raw, $patch->toPatch());
    }

    public function testTrailingUnprefixedRowEndsTheHunkAndIsNotRendered(): void
    {
        $patch = Patch::fromRaw("@@ -1,2 +1,2 @@\n-a\n+A\ngarbage\n");

        self::assertSame(1, $patch->hunks());
        self::assertTrue($patch->truncated());
        self::assertSame("@@ -1,2 +1,2 @@\n-a\n+A\n", $patch->toPatch());
    }

    public function testMidPatchTruncationIsReportedByTheAggregate(): void
    {
        $raw = "@@ -1,5 +1,3 @@\n-a\n-b\n+c\n@@ -10,2 +10,2 @@\n x\n-y\n+z\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(2, $patch->hunks());
        self::assertTrue($patch->truncated());
        self::assertTrue($patch->hunk(0)->truncated());
        self::assertFalse($patch->hunk(1)->truncated());
        self::assertSame([0], $patch->truncatedHunks());
        // The declared header rides the short body; the aggregate flag is
        // what makes that shipping decision loud.
        self::assertStringContainsString('@@ -1,5 +1,3 @@', $patch->toPatch());
    }

    public function testSaturatedDeclaredCountIsReportedMidPatch(): void
    {
        // A 19-digit ",N" saturates the declared count to PHP_INT_MAX, so
        // the hunk can never spend its budget — reachable set widened.
        $raw = "@@ -1,99999999999999999999 +1,1 @@\n-a\n@@ -5,2 +5,2 @@\n x\n-y\n+z\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(2, $patch->hunks());
        self::assertTrue($patch->truncated());
        self::assertSame([0], $patch->truncatedHunks());
        self::assertFalse($patch->hunk(1)->truncated());
        self::assertSame([], $patch->hunk(1)->truncatedHunks());
    }

    public function testWholeMultiHunkPatchReportsNoTruncatedHunks(): void
    {
        $patch = Patch::fromRaw("--- a/x\n+++ b/x\n@@ -1 +1 @@\n-a\n+A\n@@ -10 +10 @@\n-b\n+B\n");

        self::assertFalse($patch->truncated());
        self::assertSame([], $patch->truncatedHunks());
    }

    public function testBeheadedTailReportsItsIndex(): void
    {
        $patch = Patch::fromRaw("--- a/x\n+++ b/x\n@@ -1,4 +1,4 @@\n a\n-b\n+B\n");

        self::assertTrue($patch->truncated());
        self::assertSame([0], $patch->truncatedHunks());
    }

    public function testElidedContextRowAtEofRoundTripsWhole(): void
    {
        // GNU-historical shape: the empty row is elided context at EOF,
        // and the final newline's single pop must not eat it.
        $raw = "@@ -1,2 +1,2 @@\n \n\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(1, $patch->hunks());
        self::assertFalse($patch->truncated());
        self::assertSame($raw, $patch->toPatch());
    }

    public function testOnlyOneTrailingEmptyRowIsDropped(): void
    {
        $raw = "@@ -1,3 +1,3 @@\n a\n \n\n";

        $patch = Patch::fromRaw($raw);

        self::assertSame(1, $patch->hunks());
        self::assertFalse($patch->truncated());
        self::assertSame($raw, $patch->toPatch());
    }

    public function testListInputDropsOneTrailingEmptyElement(): void
    {
        $patch = Patch::fromRaw(['@@ -1 +1 @@', '-a', '+A', '']);

        self::assertFalse($patch->truncated());
        self::assertSame("@@ -1 +1 @@\n-a\n+A\n", $patch->toPatch());
    }

    /**
     * sugar-diff-014: the windows a stored Patch reports are the windows the
     * scan finds. Leg 1 reproduces candy-git's hand-rolled `DiffViewer` loop
     * (every row {@see UnifiedScan::isHunkHeader()} calls a header) and asks
     * for set-equality against the near edges. Leg 2 derives the far edges
     * from the walk's own row kinds — a different code path than the parser,
     * so an off-by-one on `to = from + count - 1` reddens this pin instead of
     * shipping a hunk cursor that eats the row below it. The walk only
     * numbers headers whose start lines are small, which every fixture here
     * keeps true.
     */
    public function testHunkRangesEqualTheWindowsTheScanFinds(): void
    {
        $rows = UnifiedScan::rowsOf(self::RAW_MULTI_SECTION);
        $patch = Patch::fromRaw(self::RAW_MULTI_SECTION);
        $ranges = $patch->hunkRanges();

        self::assertSame(
            self::consumerHunkStarts($rows),
            \array_column($ranges, 'from'),
            'the near edges are exactly the rows the consumer scan stops on',
        );
        self::assertSame(
            self::scanWindows(self::RAW_MULTI_SECTION),
            $ranges,
            'both edges of every window are what the walk itself reports',
        );

        foreach ($ranges as $index => $range) {
            $window = \array_slice($rows, $range['from'], $range['to'] - $range['from'] + 1);

            self::assertTrue(
                UnifiedScan::isHunkHeader($window[0]),
                'window ' . $index . ' opens on its own @@ header',
            );

            $rendered = UnifiedScan::rowsOf($patch->hunk($index)->toPatch());

            self::assertSame(
                $window,
                \array_slice($rendered, \count($rendered) - \count($window)),
                'window ' . $index . ' is the tail of the standalone patch that hunk renders',
            );
        }
    }

    /**
     * sugar-diff-014: sections and hunks together account for every input
     * row exactly once — the ranges are a partition of the row space, laid
     * end to end in parse order, with the zero-width spans of the empty
     * preamble and the hunk-less tail section sitting at the position they
     * hold. A dropped or double-counted row breaks this before it can break
     * a viewer.
     */
    public function testHunkAndSectionRangesTileTheRowSpaceOfEveryFixture(): void
    {
        $fixtures = [
            self::RAW_MULTI_SECTION,
            "@@ -1,2 +1,2 @@\n-a\n+A\ngarbage\n",
            "@@ -1,5 +1,3 @@\n-a\n-b\n+c\n@@ -10,2 +10,2 @@\n x\n-y\n+z\n",
            "--- a/x\n+++ b/x\n",
            "@@ -1 +1 @@\n-a\n+A\n",
            '',
        ];

        foreach ($fixtures as $raw) {
            $rows = UnifiedScan::rowsOf($raw);
            $patch = Patch::fromRaw($raw);
            $spans = [...$patch->hunkRanges(), ...$patch->sectionRanges()];
            \usort($spans, static fn (array $a, array $b): int => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);

            $pos = 0;
            foreach ($spans as $span) {
                if ($span['to'] < $span['from']) {
                    self::assertSame($pos, $span['from'], 'a zero-width span holds its position in ' . var_export($raw, true));
                    continue;
                }

                self::assertSame($pos, $span['from'], 'spans are contiguous in ' . var_export($raw, true));
                self::assertGreaterThanOrEqual($span['from'], $span['to'], 'a real span is not inverted');
                $pos = $span['to'] + 1;
            }

            self::assertSame(\count($rows), $pos, 'the spans cover every row of ' . var_export($raw, true));
        }
    }

    /**
     * sugar-diff-014: the section half of the record-keeping, pinned to
     * literal rows on the multi-section capture — the preamble is one
     * section and the junk-plus-file-header that opens the second file is
     * another, and the hunk under a section starts where that section ends.
     */
    public function testSectionRangesLocateEveryFileHeaderSection(): void
    {
        $patch = Patch::fromRaw(self::RAW_MULTI_SECTION);

        self::assertSame(
            [
                ['from' => 0, 'to' => 2],
                ['from' => 11, 'to' => 13],
            ],
            $patch->sectionRanges(),
        );
        self::assertSame(
            [
                ['from' => 3, 'to' => 6],
                ['from' => 7, 'to' => 10],
                ['from' => 14, 'to' => 17],
            ],
            $patch->hunkRanges(),
        );
        // Two hunks share the preamble section, so the second window starts
        // where the first ends and no section is emitted between them.
        self::assertSame(
            $patch->hunkRanges()[0]['to'] + 1,
            $patch->hunkRanges()[1]['from'],
        );
    }

    /**
     * sugar-diff-014: a truncated hunk reports the rows it actually carries,
     * not the rows its header promised. Both truncation shapes are covered —
     * a tail that ran out of input, and a hunk closed by an unclaimed row,
     * which leaves that row outside the window and inside the next section.
     */
    public function testTruncatedHunkWindowCoversOnlyTheRowsItCarries(): void
    {
        $beheaded = Patch::fromRaw("@@ -1,5 +1,3 @@\n-a\n-b\n+c\n@@ -10,2 +10,2 @@\n x\n-y\n+z\n");

        self::assertSame([0], $beheaded->truncatedHunks());
        self::assertSame(
            [
                ['from' => 0, 'to' => 3],
                ['from' => 4, 'to' => 7],
            ],
            $beheaded->hunkRanges(),
        );
        // The window is the body that arrived, header included: five old rows
        // and three new were declared, three content rows showed up, and the
        // span says four — not the nine the header promised.
        self::assertSame(
            4,
            $beheaded->hunkRanges()[0]['to'] - $beheaded->hunkRanges()[0]['from'] + 1,
        );

        $closedByJunk = Patch::fromRaw("@@ -1,2 +1,2 @@\n-a\n+A\ngarbage\n");

        self::assertTrue($closedByJunk->truncated());
        self::assertSame([['from' => 0, 'to' => 2]], $closedByJunk->hunkRanges());
        // The row that closed the hunk is not in its window: it opens the
        // section after it, which is the only section with no hunk under it.
        self::assertSame(
            $closedByJunk->hunkRanges()[0]['to'] + 1,
            $closedByJunk->sectionRanges()[1]['from'],
        );
        self::assertSame([['from' => 0, 'to' => -1], ['from' => 3, 'to' => 3]], $closedByJunk->sectionRanges());
    }

    /**
     * sugar-diff-014: no hunks, no ranges — the empty list is the whole
     * answer for an empty patch, in both input shapes.
     */
    public function testEmptyPatchReportsNoHunkRanges(): void
    {
        self::assertSame([], Patch::fromRaw('')->hunkRanges());
        self::assertSame([], Patch::fromRaw([])->hunkRanges());
        // The preamble section is still tracked, and still carries nothing.
        self::assertSame([['from' => 0, 'to' => -1]], Patch::fromRaw('')->sectionRanges());
    }

    /**
     * sugar-diff-014: a selection numbers the structure it holds, not the
     * bytes it was cut from — it carries every section out of the parent
     * (that is what makes its {@see Patch::toPatch()} self-contained), so
     * those rows are in its space, and the raw-input answer stays on the
     * parent object where a caller can still reach it.
     */
    public function testSelectionNumbersItsOwnStructureNotTheParentsOffsets(): void
    {
        $patch = Patch::fromRaw(self::RAW_MULTI_SECTION);
        $selection = $patch->hunk(2);

        self::assertSame(
            [
                ['from' => 0, 'to' => 2],
                ['from' => 3, 'to' => 5],
            ],
            $selection->sectionRanges(),
            'both sections the selection carries stay its own sections',
        );
        self::assertSame(
            [['from' => 6, 'to' => 9]],
            $selection->hunkRanges(),
            'its hunk starts after six section rows, not at the parent\'s offset',
        );
        self::assertSame(
            ['from' => 14, 'to' => 17],
            $patch->hunkRanges()[2],
            'the parent keeps the raw-input window for the same hunk',
        );
    }

    /**
     * candy-git's `DiffViewer::scanForHunks()` loop, reproduced: the row
     * indices where a hunk begins, found by asking the library grammar and
     * nothing else. The consumer-side collapse onto Patch stays in candy-git;
     * this is only the fixture side of the equality pin.
     *
     * @param list<string> $rows
     * @return list<int>
     */
    private static function consumerHunkStarts(array $rows): array
    {
        $starts = [];
        foreach ($rows as $index => $row) {
            if (UnifiedScan::isHunkHeader($row) === true) {
                $starts[] = $index;
            }
        }

        return $starts;
    }

    /**
     * Hunk windows derived from the walk rather than the parser: a
     * `HunkHeader` row opens a window, content and no-newline rows extend it,
     * and the first row the walk cannot attribute to the hunk — outside it, a
     * file header, or the next header — closes it.
     *
     * @return list<array{from: int, to: int}>
     */
    private static function scanWindows(string $raw): array
    {
        $windows = [];
        $open = null;

        foreach (UnifiedScan::lines($raw) as $index => $line) {
            if ($line->kind === ScanRowKind::HunkHeader) {
                if ($open !== null) {
                    $windows[] = $open;
                }
                $open = ['from' => $index, 'to' => $index];
                continue;
            }

            if ($open === null) {
                continue;
            }

            if ($line->kind === ScanRowKind::OutsideHunk || $line->kind === ScanRowKind::FileHeader) {
                $windows[] = $open;
                $open = null;
                continue;
            }

            $open['to'] = $index;
        }

        if ($open !== null) {
            $windows[] = $open;
        }

        return $windows;
    }

    /**
     * sugar-diff-020: Patch::fromRaw gates rows through
     * UnifiedScan::isHunkHeader(), so the two readers cannot disagree
     * about where a hunk starts. A corpus row is treated as a header by
     * Patch exactly when it opens a one-hunk parse whose body starts with
     * that row — and by UnifiedScan exactly when the published predicate
     * says true. Re-spelling a digit class in any grammar copy reddens
     * this pin on one side or the other.
     */
    public function testPatchAndUnifiedScanRecogniseTheSameHunkHeaderRows(): void
    {
        $corpus = [
            '@@ -1 +1 @@',
            '@@ -1,3 +1,2 @@ ctx',
            '@@ -0,0 +1 @@',
            '@@ -99999999999 +1 @@',
            '@@ -1 +0,0 @@',
            '@@ -1,2 +1,2 @@',
            '@@ -0,0 +0,0 @@',
            '',
            '@ -1 +1 @@',
            '@@ -1 +1 @',
            '@@ - 1 +1 @@',
            '@@--1+1@@',
            'x @@ -1 +1 @@',
            '@@@ -1,2 -1,4 +1,3 @@@',
            '--- a/f',
            '+++ b/f',
            '\\ No newline at end of file',
        ];

        foreach ($corpus as $row) {
            $patch = Patch::fromRaw([$row, '-x', '+y']);
            $treatsAsHeader = $patch->hunks() === 1
                && str_starts_with($patch->toPatch(), $row . "\n");

            self::assertSame(
                UnifiedScan::isHunkHeader($row),
                $treatsAsHeader,
                'the two readers split on ' . var_export($row, true),
            );
        }
    }

    /**
     * sugar-diff-020: the byte-duplicate of the grammar that Patch used to
     * carry as HEADER_PATTERN is gone, and the single-source claim in the
     * UnifiedScan docblock is now grep-checkable — exactly one file under
     * src/ defines the hunk-header regex. A re-inlined copy fails here
     * before it can drift.
     */
    public function testThePackageCarriesExactlyOneHunkHeaderGrammarDefinition(): void
    {
        $needle = "'/^@@ -";
        $hits = [];

        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::SRC_DIR, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($walk as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            if (str_contains((string) file_get_contents($file->getPathname()), $needle)) {
                $hits[] = $file->getFilename();
            }
        }

        self::assertSame(
            ['UnifiedScan.php'],
            $hits,
            'the hunk-header grammar has one owner; Patch\'s HEADER_PATTERN copy must not come back',
        );
    }
}
