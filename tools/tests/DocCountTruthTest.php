<?php

declare(strict_types=1);

namespace SugarCraft\Tools\Tests;

require_once __DIR__ . '/_bootstrap.php';

use PHPUnit\Framework\TestCase;

/**
 * DocCountTruthTest — the docs-002 stale-enumeration guard (docs-STEP-02).
 *
 * Every published repository count in the fleet's documentation surfaces is
 * RE-DERIVED from disk at runtime and compared to what the docs claim. No
 * numeral lives in this file: each expected figure is recomputed from the
 * sources below, so a publication site that drifts reddens the suite
 * (fail-closed by construction — planted stale numerals cannot pass).
 *
 * Derivation sources:
 *  - the catalog universe: slugs under docs/_data (*.json stems), split by
 *    prefix into libraries (sugar-*) and apps (candy-*), cross-checked
 *    against the docs/MATCHUPS.md status-table rows (the same row shape
 *    tools/gen-docs.php parses: backticked `slug/` cells inside the
 *    '## Libraries' / '## Apps' sections, HTML-comment regions skipped).
 *    Top-level package dirs that carry a composer.json but are neither a
 *    _data slug nor a status row are catalog-external (the channel bundles and
 *    the installer); each MUST be named in MATCHUPS prose, so the exclusion
 *    set can never change silently.
 *  - docs/MATCHUPS.md: the headline 'N libraries and M apps (P packages
 *    total)' site, the 'N + M matrix' site, the '... rows total' site, and
 *    the per-section row census (row counts must equal the published totals).
 *  - AGENTS.md 'N TUI libraries and M terminal apps'.
 *  - docs/plans/DEPTH-SCORES.md 'Slugs: N (L libraries, A apps' — the graded
 *    universe is the catalog less the one slug graded in its own package
 *    (candy-code), asserted numerically plus its 'less `candy-code`' clause.
 *  - docs/libraries.html / docs/apps.html: the rendered lib-card-title href
 *    lists equal the derived slug lists — membership, count AND order (the
 *    order is the MATCHUPS table order, the single derivation).
 *  - the nav dropdown runs (every '/lib/<slug>.html' link following the
 *    'All libraries →' / 'All apps →' anchors) on index.html, libraries.html,
 *    apps.html and three sampled generated pages.
 *  - the sugar-vterm '<n>-file suite' phrase against a live recursive count
 *    of *Test.php files under sugar-vterm/tests.
 *  - the candy-code 'built-in tools per launch' pair (docs/MATCHUPS.md digit
 *    + root README digit, per the docs-STEP-13 count-style law) against a
 *    static derivation from the
 *    production registry: every class under candy-code/src/Tools/BuiltIn/
 *    that builds through the catalog ('BuildsFromCatalog') is a built-in;
 *    the ones whose names appear in ToolCatalog::CONDITIONAL_BUILDS join
 *    only when their backend/settings door is open, so the per-launch figure
 *    is the catalog census minus the CONDITIONAL_BUILDS roster — the exact
 *    subtraction ToolCatalog::builtUnconditionally() performs. The roster is
 *    parsed from production source at runtime, never restated here.
 */
final class DocCountTruthTest extends TestCase
{
    public function testPublishedUniverseNumeralsAgreeWithDisk(): void
    {
        [$sugar, $apps] = $this->derivedUniverse();
        $matchups = (string) file_get_contents($this->realRoot() . '/docs/MATCHUPS.md');

        self::assertSame(
            1,
            preg_match('/\*\*(\d+) libraries and (\d+) apps \((\d+) packages total\)\*\*/', $matchups, $m),
            'MATCHUPS headline universe sentence must exist'
        );
        self::assertSame(
            [$sugar, $apps, $sugar + $apps],
            array_map('intval', array_slice($m, 1)),
            'MATCHUPS headline disagrees with the docs/_data universe'
        );

        self::assertSame(
            1,
            preg_match('/(\d+) \+ (\d+) matrix/', $matchups, $m),
            'MATCHUPS "N + M matrix" site must exist'
        );
        self::assertSame(
            [$sugar, $apps],
            array_map('intval', array_slice($m, 1)),
            'MATCHUPS "N + M matrix" site disagrees with the docs/_data universe'
        );

        self::assertSame(
            1,
            preg_match('/tables\s*[—–-]\s*(\d+)\s+libraries and\s+(\d+)\s+apps,\s*(\d+) rows total/su', $matchups, $m),
            'MATCHUPS "N libraries and M apps, P rows total" site must exist'
        );
        self::assertSame(
            [$sugar, $apps, $sugar + $apps],
            array_map('intval', array_slice($m, 1)),
            'MATCHUPS rows-total site disagrees with the docs/_data universe'
        );

        $libraryRows = $this->catalogRows('Libraries');
        $appRows = $this->catalogRows('Apps');
        $dataSlugs = $this->dataSlugs();
        self::assertSame(
            $sugar,
            count($libraryRows),
            'MATCHUPS Libraries rows disagree with the published library count'
        );
        self::assertSame(
            $apps,
            count($appRows),
            'MATCHUPS Apps rows disagree with the published app count'
        );
        $union = array_values(array_unique(array_merge($libraryRows, $appRows)));
        sort($union);
        self::assertSame(
            $dataSlugs,
            $union,
            'the docs/_data slug set and the MATCHUPS status-table row set must be identical'
        );

        $catalog = array_flip(array_merge($libraryRows, $appRows));
        foreach ($this->packageDirs() as $dir) {
            if (isset($catalog[$dir]) || in_array($dir, $dataSlugs, true)) {
                continue;
            }

            self::assertStringContainsString(
                '`' . $dir . '/`',
                $matchups,
                'catalog-external package ' . $dir . ' is not named in the MATCHUPS prose'
            );
        }
    }

    public function testAgentsFleetLineAgreesWithDisk(): void
    {
        [$sugar, $apps] = $this->derivedUniverse();
        $agents = (string) file_get_contents($this->realRoot() . '/AGENTS.md');

        self::assertSame(
            1,
            preg_match('/(\d+) TUI libraries and (\d+) terminal apps/', $agents, $m),
            'AGENTS.md fleet line must exist'
        );
        self::assertSame(
            [$sugar, $apps],
            array_map('intval', array_slice($m, 1)),
            'AGENTS.md fleet line disagrees with the docs/_data universe'
        );
    }

    public function testDepthScoresClauseAgreesWithDisk(): void
    {
        [$sugar, $apps] = $this->derivedUniverse();
        $total = $sugar + $apps;
        $depth = (string) file_get_contents($this->realRoot() . '/docs/plans/DEPTH-SCORES.md');

        self::assertSame(
            1,
            preg_match('/Slugs:\s*(\d+)\s*\((\d+) libraries,\s*(\d+) apps/', $depth, $m),
            'DEPTH-SCORES slug clause must exist'
        );
        self::assertSame(
            [$total - 1, $sugar, $apps - 1],
            array_map('intval', array_slice($m, 1)),
            'DEPTH-SCORES graded universe must equal the catalog less candy-code'
        );
        self::assertStringContainsString(
            'less `candy-code`',
            $depth,
            'DEPTH-SCORES must state the candy-code exclusion in words'
        );
    }

    public function testCatalogueCardListsMatchDisk(): void
    {
        $libraries = $this->derivedOrderedList('Libraries');
        $apps = $this->derivedOrderedList('Apps');

        self::assertSame(
            $libraries,
            $this->cardList($this->realRoot() . '/docs/libraries.html'),
            'docs/libraries.html card slugs disagree with the derived catalog (set, count or order)'
        );
        self::assertSame(
            $apps,
            $this->cardList($this->realRoot() . '/docs/apps.html'),
            'docs/apps.html card slugs disagree with the derived catalog (set, count or order)'
        );
    }

    public function testNavRunsMatchTheDerivedCatalog(): void
    {
        $libraries = $this->derivedOrderedList('Libraries');
        $apps = $this->derivedOrderedList('Apps');

        foreach (['index.html', 'libraries.html', 'apps.html', 'lib/sugar-async.html', 'lib/candy-code.html', 'lib/sugar-style.html'] as $page) {
            $html = (string) file_get_contents($this->realRoot() . '/docs/' . $page);

            self::assertSame(
                $libraries,
                $this->navRun($html, 'libraries'),
                'docs/' . $page . ' libraries nav run disagrees with the derived catalog'
            );
            self::assertSame(
                $apps,
                $this->navRun($html, 'apps'),
                'docs/' . $page . ' apps nav run disagrees with the derived catalog'
            );
        }
    }

    public function testVtermSuiteCountAgreesWithDisk(): void
    {
        $matchups = (string) file_get_contents($this->realRoot() . '/docs/MATCHUPS.md');
        self::assertSame(
            1,
            preg_match('/`sugar-vterm\/`[^\n]*?([\w-]+)[- ]file suite/', $matchups, $m),
            'MATCHUPS must carry the vterm "<n>-file suite" phrase'
        );
        $claimed = preg_match('/^\d+$/', $m[1]) === 1
            ? (int) $m[1]
            : ($this->wordToNumber()[$m[1]] ?? self::fail('unrecognized vterm suite numeral: ' . $m[1]));
        self::assertSame(
            $this->countTestFiles($this->realRoot() . '/sugar-vterm/tests'),
            $claimed,
            'MATCHUPS vterm suite count disagrees with the live recursive *Test.php census'
        );
    }

    public function testBuiltInToolsPerLaunchAgreeWithDisk(): void
    {
        $catalogSource = (string) file_get_contents(
            $this->realRoot() . '/candy-code/src/Tools/Catalog/ToolCatalog.php'
        );
        self::assertSame(
            1,
            preg_match('/CONDITIONAL_BUILDS\s*=\s*\[([^\]]*)\]/', $catalogSource, $m),
            'ToolCatalog must declare the CONDITIONAL_BUILDS roster'
        );
        preg_match_all("/'([^']+)'/", $m[1], $names);
        $conditionalCount = count($names[1]);

        $census = 0;
        foreach (glob($this->realRoot() . '/candy-code/src/Tools/BuiltIn/*.php') ?: [] as $file) {
            if (str_contains((string) file_get_contents($file), 'BuildsFromCatalog')) {
                ++$census;
            }
        }
        self::assertGreaterThan(0, $census, 'no catalog-built tool classes found');
        $perLaunch = $census - $conditionalCount;

        $matchups = (string) file_get_contents($this->realRoot() . '/docs/MATCHUPS.md');
        self::assertSame(
            1,
            preg_match('/(\d+) built-in tools per launch/', $matchups, $m),
            'MATCHUPS must carry the "<n> built-in tools per launch" figure'
        );
        self::assertSame(
            $perLaunch,
            (int) $m[1],
            'MATCHUPS per-launch tool count disagrees with the catalog census minus CONDITIONAL_BUILDS'
        );

        $readme = (string) file_get_contents($this->realRoot() . '/README.md');
        self::assertSame(
            1,
            preg_match('/(\d+) built-in tools behind/', $readme, $m2),
            'root README must carry the digit per-launch tool figure (docs-STEP-13 count-style law)'
        );
        self::assertSame(
            $perLaunch,
            (int) $m2[1],
            'root README per-launch tool count disagrees with the catalog derivation'
        );
    }

    // ---- derivation helpers (every figure derived, nothing fossilized) ----

    /** @return array{0:int,1:int} [libraries, apps] counted from docs/_data */
    private function derivedUniverse(): array
    {
        $sugar = 0;
        $candy = 0;
        foreach ($this->dataSlugs() as $slug) {
            if (str_starts_with($slug, 'sugar-')) {
                ++$sugar;
            } elseif (str_starts_with($slug, 'candy-')) {
                ++$candy;
            } else {
                self::fail('docs/_data slug outside the sugar-/candy- universe: ' . $slug);
            }
        }

        return [$sugar, $candy];
    }

    /** @return list<string> docs/_data slug stems, sorted */
    private function dataSlugs(): array
    {
        $slugs = array_map(
            static fn (string $path): string => basename($path, '.json'),
            glob($this->realRoot() . '/docs/_data/*.json') ?: []
        );
        sort($slugs);

        return $slugs;
    }

    /** @return list<string> top-level directories carrying a composer.json */
    private function packageDirs(): array
    {
        $dirs = [];
        foreach (glob($this->realRoot() . '/*/composer.json') ?: [] as $manifest) {
            $dirs[] = basename(dirname($manifest));
        }
        sort($dirs);

        return $dirs;
    }

    /**
     * Status-table rows in table order, parsed with the shape rules
     * tools/gen-docs.php uses for the same tables.
     *
     * @return list<string>
     */
    private function catalogRows(string $section): array
    {
        $lines = file($this->realRoot() . '/docs/MATCHUPS.md') ?: [];
        $rows = [];
        $inSection = false;
        $inComment = false;
        foreach ($lines as $line) {
            if (preg_match('/^## /', $line) === 1) {
                $inSection = preg_match('/^## +' . preg_quote($section, '/') . '\b/i', $line) === 1;

                continue;
            }
            if (!$inSection || !str_starts_with(ltrim($line), '|')) {
                continue;
            }
            if (str_contains($line, '<!--')) {
                $inComment = true;
            }
            if ($inComment) {
                if (str_contains($line, '-->')) {
                    $inComment = false;
                }

                continue;
            }
            if (preg_match('/`([a-z0-9][a-z0-9-]*)\/`/', $line, $m) === 1) {
                $rows[] = $m[1];
            }
        }

        return $rows;
    }

    /** @return list<string> MATCHUPS row order intersected with docs/_data */
    private function derivedOrderedList(string $section): array
    {
        $data = array_flip($this->dataSlugs());

        return array_values(array_filter(
            $this->catalogRows($section),
            static fn (string $slug): bool => isset($data[$slug])
        ));
    }

    /** @return list<string> card slugs, in page order */
    private function cardList(string $file): array
    {
        preg_match_all(
            '/<a class="lib-card-title" href="lib\/([a-z0-9-]+)\.html">/',
            (string) file_get_contents($file),
            $m
        );

        return $m[1];
    }

    /** @return list<string> the run of '/lib/<slug>.html' links after the dropdown anchor */
    private function navRun(string $html, string $dropdown): array
    {
        $arrow = "\xe2\x86\x92";
        self::assertSame(
            1,
            preg_match(
                '/<a class="nav-drop-all"[^>]*>All ' . $dropdown . ' ' . preg_quote($arrow, '/')
                    . '<\/a>\s*\n((?:[ ]*<a href="\/lib\/[a-z0-9-]+\.html">[a-z0-9-]+<\/a>\s*\n)+)/',
                $html,
                $m
            ),
            'nav run after the "All ' . $dropdown . '" anchor not found'
        );
        preg_match_all('/href="\/lib\/([a-z0-9-]+)\.html"/', $m[1], $links);

        return $links[1];
    }

    /** @return int recursive count of *Test.php files under $dir */
    private function countTestFiles(string $dir): int
    {
        self::assertDirectoryExists($dir);
        $count = 0;
        $stack = [$dir];
        while ($stack !== []) {
            $current = array_pop($stack);
            foreach (scandir($current) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $current . '/' . $entry;
                if (is_dir($path)) {
                    $stack[] = $path;
                } elseif (str_ends_with($entry, 'Test.php')) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /** @return array<string,int> spelled words 1..100 mapped back to numbers */
    private function wordToNumber(): array
    {
        $map = [];
        for ($i = 1; $i <= 100; ++$i) {
            $map[$this->spelledWords($i)] = $i;
        }

        return $map;
    }

    private function spelledWords(int $n): string
    {
        self::assertGreaterThan(0, $n, 'spelling is defined for positive counts');
        self::assertLessThanOrEqual(100, $n, 'spelling table covers 1..100; widen deliberately if a family outgrows it');
        $units = ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten',
            'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen', 'seventeen',
            'eighteen', 'nineteen'];
        $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
        if ($n <= 19) {
            return $units[$n - 1];
        }
        if ($n === 100) {
            return 'one hundred';
        }

        return $n % 10 === 0 ? $tens[intdiv($n, 10)] : $tens[intdiv($n, 10)] . '-' . $units[$n % 10 - 1];
    }

    private function realRoot(): string
    {
        return dirname(__DIR__, 2);
    }
}
