<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Regrowth pin for the P3-4c-git fold. The unified-diff grammar — hunk
 * header shape, file-header classification, empty-side patch assembly —
 * lives in sugar-diff ({@see \SugarCraft\Diff\Reader\UnifiedScan},
 * {@see \SugarCraft\Diff\Patch}, {@see \SugarCraft\Diff\Writer\UnifiedFormat}).
 * Each shape this app used to hand-roll is retired here so it cannot
 * silently return: a source-slice over the folded seat asserts the exact
 * bytes of the retired scan/assembly are gone and the library delegation
 * stands.
 */
final class DiffGrammarCensusTest extends TestCase
{
    /** @var array<string, string> folded seats, package-root relative */
    private const FOLD_TARGETS = [
        'hunkScan' => 'src/DiffViewer.php',
        'paint' => 'src/Renderer.php',
        'untrackedPatch' => 'src/Git.php',
    ];

    public function testTheViewerDelegatesItsHunkGrammarToTheLibrary(): void
    {
        $source = $this->readTarget('hunkScan');

        $this->assertSame(
            2,
            substr_count($source, 'self::scanForHunks($lines)'),
            'both DiffViewer factories must share the one scan',
        );
        $this->assertSame(
            1,
            substr_count($source, 'UnifiedScan::isHunkHeader($line)'),
            'the shared scan must declare hunks through the library grammar',
        );
        $this->assertStringNotContainsString(
            "str_starts_with(\$line, '@@')",
            $source,
            'the retired bare-@@-prefix predicate must not regrow',
        );
    }

    public function testThePatchAssemblyDelegatesToTheLibrarySlice(): void
    {
        $source = $this->readTarget('hunkScan');

        $this->assertSame(
            1,
            substr_count($source, '->hunk($this->hunkIndex())->toPatch()'),
            'the hunk selection must ride the library Patch slice',
        );
        $this->assertStringNotContainsString(
            "implode(\"\\n\", \$this->header)",
            $source,
            'the retired header-prepend assembly must not regrow',
        );
        $this->assertStringNotContainsString(
            "implode(\"\\n\", \$this->currentHunkLines())",
            $source,
            'the retired line-slice assembly must not regrow',
        );
    }

    public function testTheDiffPanePaintRidesTheLibraryScan(): void
    {
        $source = $this->readTarget('paint');

        $this->assertSame(
            1,
            substr_count($source, 'UnifiedScan::lines($dv->lines)'),
            'the pane must classify its rows through the one library scan',
        );
        $this->assertStringNotContainsString(
            "preg_match('/^(diff ",
            $source,
            'the retired leading-byte header regex must not regrow',
        );
        $this->assertStringNotContainsString(
            "str_starts_with(\$line, '@@')",
            $source,
            'the retired double-at prefix test must not regrow',
        );
    }

    public function testTheUntrackedPatchRidesTheLibraryWriter(): void
    {
        $source = $this->readTarget('untrackedPatch');

        $this->assertSame(
            1,
            substr_count($source, 'UnifiedFormat::write('),
            'the new-file patch body must be emitted through the library writer',
        );
        $this->assertSame(
            1,
            substr_count($source, 'Diff::compute'),
            'the addition rows must come from one computed diff, not a loop',
        );
        $this->assertStringNotContainsString(
            "'@@ -0,0 +1,'",
            $source,
            'the retired hand-interpolated hunk header must not regrow',
        );
        $this->assertStringNotContainsString(
            'No newline at end of file',
            $source,
            'the retired hand-written annotation literal must not regrow',
        );
    }

    private function readTarget(string $key): string
    {
        $file = dirname(__DIR__) . '/' . self::FOLD_TARGETS[$key];
        $source = file_get_contents($file);
        $this->assertIsString($source, $file . ' must be readable');

        return $source;
    }
}
