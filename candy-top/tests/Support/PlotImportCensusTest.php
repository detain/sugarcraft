<?php

declare(strict_types=1);

namespace SugarCraft\Top\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * P3-11c-top fail-closed import census (dated 2026-12-09).
 *
 * The sugar-dashboard Plot layer is a byte-identical copy of the canonical
 * sugar-charts engine: P3-11 absorbed the chart family at 3194a3533f and
 * sugar-dashboard's copy is being turned into a delegation by P3-11c-dash.
 * candy-top draws through the canonical namespace directly, so no file in
 * this library may reference the legacy copy path any more — the scanner
 * below fails CLOSED: one fresh import reddens the suite.
 *
 * The Foundation layer is different: those classes are real runtime
 * class_alias forwarders inside sugar-dashboard and stay legal until P3-12
 * removes the alias layer. Their users are rostered with dated adjudications
 * below, and the census guards BOTH directions — an unrostered new site or a
 * stale roster row goes red, so the window can only shrink deliberately.
 */
final class PlotImportCensusTest extends TestCase
{
    /**
     * Assembled from parts on purpose: a whole-token literal in this file
     * would be caught by the file's own walk and accuse the census of its
     * own bookkeeping.
     */
    private const LEGACY_TOKEN = 'SugarCraft\Dashboard' . '\\' . 'Plot';

    private const FOUNDATION_IMPORT = 'use SugarCraft\Dashboard' . '\\' . 'Foundation\\';

    /**
     * Files still allowed to import from sugar-dashboard: the Foundation
     * alias window only. Each row is a dated adjudication, not a deferred TODO.
     *
     * 2026-12-10 (TCGUARD): pruned the stale src/Panel/Net/NetPanel.php and
     * src/Theme/ThemeConfig.php rows — commit 5d1c5caa0a moved both src seats
     * to the canonical Charts namespace and the census never followed. The
     * window shrank deliberately, exactly as the law below intends.
     *
     * @var array<string,string>
     */
    private const FOUNDATION_ALIAS_ROSTER = [
        'tests/Panel/Net/NetPanelTest.php' => '2026-12-09: follows its src seat through the same alias window. 2026-12-10 TCGUARD: the src seat moved to canonical Charts at 5d1c5caa0a, so this test is now the last NetAutoScale user in the window until P3-12 removes the alias layer.',
        'tests/Theme/ThemeConfigTest.php' => '2026-12-09: follows its src seat through the same alias window. 2026-12-10 TCGUARD: the src seat moved to canonical Charts at 5d1c5caa0a, so this test is now the last GradientStore user in the window until P3-12 removes the alias layer.',
    ];

    public function testTheLegacyPlotCopyPathIsGoneFromEveryFile(): void
    {
        $offenders = [];
        foreach ($this->libraryPhpFiles() as $relative => $contents) {
            if (str_contains($contents, self::LEGACY_TOKEN)) {
                $offenders[] = $relative;
            }
        }

        self::assertSame(
            [],
            $offenders,
            'candy-top must draw through the canonical SugarCraft\Charts engine, not the sugar-dashboard copy.'
        );
    }

    public function testTheFoundationAliasWindowIsExactlyTheDatedRoster(): void
    {
        $live = [];
        foreach ($this->libraryPhpFiles() as $relative => $contents) {
            if (str_contains($contents, self::FOUNDATION_IMPORT)) {
                $live[] = $relative;
            }
        }

        sort($live);
        $rostered = array_keys(self::FOUNDATION_ALIAS_ROSTER);
        sort($rostered);

        self::assertSame(
            $rostered,
            $live,
            'The sugar-dashboard Foundation alias usage changed shape. Roster a new site only with a dated adjudication, or move it to the canonical Charts namespace — silence is not an option either way.'
        );
    }

    public function testTheCensusWalkActuallyReadsTheLibrary(): void
    {
        // Anti-vacuity: the two censuses above only fail closed if the walk
        // sees the real tree. Pinned comfortably under the live file count.
        self::assertGreaterThanOrEqual(400, count($this->libraryPhpFiles()));
    }

    /**
     * @return array<string,string> library-relative path => file contents
     */
    private function libraryPhpFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];

        foreach (['src', 'tests'] as $package) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root . '/' . $package, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');
                $files[$relative] = (string) file_get_contents($file->getPathname());
            }
        }

        return $files;
    }
}
