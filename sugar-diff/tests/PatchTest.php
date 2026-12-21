<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Tests;

use OutOfRangeException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Diff\Diff;
use SugarCraft\Diff\Patch;
use SugarCraft\Diff\Reader\UnifiedScan;

/**
 * Patch selection and reconstruction: header/hunk scanning, per-hunk
 * self-contained selections, and the empty-patch contract.
 */
final class PatchTest extends TestCase
{
    private const SRC_DIR = __DIR__ . '/../src';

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
