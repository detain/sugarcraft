<?php

declare(strict_types=1);

/**
 * Guard for `tools/check-docs-assets.php` (docs-fix-1023 G4, maintainer
 * persona proposal).
 *
 * Same discipline as ChildLifetimesToolTest: the polarity that matters most is
 * RED. A site-asset gate that stopped matching would certify a broken homepage
 * forever, so every leg gets a planted-defect fixture that must report and
 * NAME the offender, plus a whole-fixture green arm proving the legs are not
 * simply accusing everything. The repo-wide arm is the drift pin: if a demo
 * GIF is deleted, an icon left behind, or a body link mis-relativised, this
 * file reddens the `tools/ guards` job instead of visitors finding a 404.
 *
 * HOW TO RUN: see the long note at the top of CheckPathReposTest.php —
 * `sugar-core/vendor/bin/phpunit --bootstrap tools/tests/_bootstrap.php
 * --no-configuration tools/tests` is the dev-box shape.
 */

namespace SugarCraft\Tools\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../check-docs-assets.php';

final class CheckDocsAssetsTest extends TestCase
{
    use TmpTree;

    private const RAW = 'https://raw.githubusercontent.com/detain/sugarcraft/master/';

    /** Root-page (index/libraries/apps) crutch: hides the img itself, not a wrapper. */
    private const ROOT_GIF_CRUTCH = 'onerror="this.style.display=\'none\'"';

    /** The exact crutch string the generator's DEMO_GIF_ONERROR guarantees. */
    private const GIF_CRUTCH = 'onerror="this.parentElement.style.display=\'none\'"';

    /** 1×1 transparent PNG (base64), reused for every placeholder asset. */
    private const PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M+wAAQAAv9uwSUNAAAAAElFTkSuQmCC';

    protected function setUp(): void
    {
        $this->tmpDir = $this->makeTmpTree('check-docs-assets-');
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir !== '') {
            $this->removeDir($this->tmpDir);
        }
    }

    public function testTheRepositoryItselfPassesEveryLeg(): void
    {
        $census = null;
        $findings = \CheckDocsAssets::derive(\dirname(__DIR__, 2), $census);
        $this->assertSame([], $findings, 'the shipped docs site must be asset-clean');

        // RT-20: sight-pins. A zero-findings answer is ALSO what "the legs
        // scanned nothing" returns (a root-path bug silently downgrades this
        // arm to the empty-dir arm), so pin the live corpus the checker must
        // engage with. Floors re-derived from disk 2026-11-12 with slack for
        // additive churn only — a corpus shrinking below a floor is a red
        // worth reading. RT-43 rode the same step: demo-GIF refs now count
        // PUBLISHED surfaces only (docs/_data generator fragments dropped),
        // measured 72/64/64/359/71.
        $this->assertGreaterThanOrEqual(70, $census['chrome_pages'], 'chrome pages scanned (0 = the walk never saw docs/)');
        $this->assertGreaterThanOrEqual(60, $census['icon_files'], 'media/icons pngs scanned');
        $this->assertGreaterThanOrEqual(60, $census['site_icons'], 'docs/img/icons pngs scanned');
        $this->assertGreaterThanOrEqual(340, $census['demo_gif_refs'], 'demo-GIF references examined (published surfaces)');
        $this->assertGreaterThanOrEqual(60, $census['sitemap_pages'], 'sitemap universe pages scanned');
    }

    public function testACoherentFixtureCarriesNoFindings(): void
    {
        $this->assertSame([], \CheckDocsAssets::derive($this->makeCleanFixture()));
    }

    public function testAnIconMissingFromTheSiteTreeIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        unlink("$root/docs/img/icons/alpha.png");

        // The links leg legitimately accuses the two pages that referenced the
        // deleted file; this leg must ALSO stand up on its own, named first.
        $iconFindings = $this->filter($root, 'media/icons/alpha.png has no copy in docs/img/icons/');
        $this->assertCount(1, $iconFindings);
    }

    public function testAnOrphanSiteIconIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        copy("$root/media/icons/alpha.png", "$root/docs/img/icons/ghost.png");

        // docs-STEP-06 flipped this expectation: the ghost icon is now
        // accused by BOTH legs — set equality (no media source) and the
        // icon-vs-page parity leg (no catalog page). One finding per leg.
        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(2, $findings);
        $this->assertStringContainsString('docs/img/icons/ghost.png has no source in media/icons/', $findings[0]);
        $this->assertStringContainsString('docs/img/icons/ghost.png has no catalog page docs/lib/ghost.html', $findings[1]);
    }

    public function testAPackageIconWithoutACatalogPageIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        // A coherent icon pair (set equality stays green) that simply never
        // got its catalog page — the sugar-plugin-installer class of gap.
        copy("$root/media/icons/alpha.png", "$root/media/icons/beta.png");
        copy("$root/media/icons/alpha.png", "$root/docs/img/icons/beta.png");

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('docs/img/icons/beta.png has no catalog page docs/lib/beta.html', $findings[0]);
    }

    public function testARosteredIconThatGainsAPageStalesTheRoster(): void
    {
        $root = $this->makeCleanFixture();
        // The fail-closed direction: roster entries are licensés, not
        // permanent exemptions — a page appearing for a rostered icon must
        // redden until the roster is corrected.
        copy("$root/media/icons/alpha.png", "$root/media/icons/sugar-plugin-installer.png");
        copy("$root/media/icons/alpha.png", "$root/docs/img/icons/sugar-plugin-installer.png");
        $this->put("$root/docs/lib/sugar-plugin-installer.html", 'now it exists');

        $findings = $this->filter($root, 'parity: roster entry docs/img/icons/sugar-plugin-installer.png');
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('the roster is stale', $findings[0]);
    }

    public function testADeadDemoGifReferenceIsNamedWithItsFile(): void
    {
        $root = $this->makeCleanFixture();
        unlink("$root/alpha/.vhs/d.gif");

        $this->assertCount(1, $this->filter($root, 'docs/index.html references missing alpha/.vhs/d.gif'));
        // The stat leg sees the vanished gif too — both arms must fire, never one mask the other.
        $this->assertCount(1, $this->filter($root, 'advertises 1 VHS demos, tree carries 0'));
    }

    public function testABodyLinkThatDoublePrefixesLibIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        // The exact 404 class: a page under docs/lib/ that still says href="lib/…".
        $this->put("$root/docs/lib/alpha.html", str_replace(
            'href="../index.html"',
            'href="../index.html" <a href="lib/alpha.html">self</a>',
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString("docs/lib/alpha.html points at missing 'lib/alpha.html'", $findings[0]);
    }

    public function testAWrongVhsStatNumeralIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/index.html", str_replace(
            '<span class="num">1</span><span class="label">VHS demos</span>',
            '<span class="num">281</span><span class="label">VHS demos</span>',
            (string) file_get_contents("$root/docs/index.html"),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('advertises 281 VHS demos, tree carries 1', $findings[0]);
    }

    public function testTheCliExitsOneAndPrintsEachFinding(): void
    {
        $root = $this->makeCleanFixture();
        unlink("$root/docs/img/icons/alpha.png");

        [$out, $err, $code] = $this->runTool($root);
        $this->assertSame(1, $code, "expected exit 1; stderr: $err");
        $this->assertStringContainsString('media/icons/alpha.png has no copy', $out);
        $this->assertStringContainsString('finding(s)', $out);
    }

    public function testTheCliExitsZeroOnACleanFixture(): void
    {
        [$out, $err, $code] = $this->runTool($this->makeCleanFixture());
        $this->assertSame(0, $code, "expected exit 0; stderr: $err");
        $this->assertStringContainsString('all in sync', $out);
    }

    public function testTheCliExitsTwoOnABogusRoot(): void
    {
        [, $err, $code] = $this->runTool('/nonexistent/docs-assets-fixture');
        $this->assertSame(2, $code);
        $this->assertStringContainsString('not a directory', $err);
    }

    /**
     * The classification arm of localTarget(): what is NOT a local file
     * reference must never be accused.
     */
    public function testNonLocalLinkShapesAreIgnored(): void
    {
        foreach ([
            'https://example.com/x.gif',
            'http://example.com/x.gif',
            '//cdn.example.com/x.gif',
            'mailto:a@b.c',
            'javascript:void(0)',
            'data:image/png;base64,AAA',
            '#section',
            '',
            '?v=2',
        ] as $raw) {
            $this->assertNull(\CheckDocsAssets::localTarget($raw), "must be ignored: $raw");
        }

        $this->assertSame('img/i.png', \CheckDocsAssets::localTarget('img/i.png?v=2#frag'));
        $this->assertSame('..', \CheckDocsAssets::localTarget('../'));
        $this->assertSame('css/style.css', \CheckDocsAssets::localTarget('css/style.css'));
        $this->assertSame('/lib/x.html', \CheckDocsAssets::localTarget('/lib/x.html'));
        $this->assertSame('/index.html', \CheckDocsAssets::localTarget('/#apps'));
        $this->assertSame('/index.html', \CheckDocsAssets::localTarget('/'));
    }

    public function testAGifImgMissingItsCrutchOnALibPageIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/alpha.html", str_replace(
            ' ' . self::GIF_CRUTCH,
            '',
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('docs/lib/alpha.html gif img', $findings[0]);
        $this->assertStringContainsString('carries 0 onerror attribute(s)', $findings[0]);
    }

    public function testADoubledGifCrutchOnALibPageIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/alpha.html", str_replace(
            self::GIF_CRUTCH,
            self::GIF_CRUTCH . ' ' . self::GIF_CRUTCH,
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('carries 2 onerror attribute(s)', $findings[0]);
    }

    /**
     * The qualification mirror of the generator: a gif src that is uppercase
     * or carries a query string is still a demo GIF (the crutch leg fires), and
     * once crutched it falls silent — while non-gif imgs (the icon PNG in the
     * clean fixture) are never demanded. Without the query/case arm, a
     * lower-casing, query-stripping regression would look identical on the
     * bare `.gif` fixture shape.
     */
    public function testGifQualificationFollowsSrcPathNotSpelling(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/alpha.html", str_replace(
            '</body>',
            '<img src="https://example.com/x.GIF?v=1#s" alt=""></body>',
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        ));

        $this->assertCount(1, $this->filter($root, 'gif img src="https://example.com/x.GIF?v=1#s" carries 0'));
    }

    public function testAChromePageMissingAnySearchAffordancePartIsNamed(): void
    {
        foreach ([
            '<button id="search-trigger" class="search-trigger" type="button" aria-haspopup="dialog">Search</button>' => 'no search trigger',
            '<div id="search-modal" class="search-modal" aria-hidden="true"></div>' => 'no search modal',
            '<script src="../js/search.js" defer></script>' => 'no search script',
            '<script src="../js/nav.js" defer></script>' => 'no nav script',
        ] as $fragment => $expectation) {
            $root = $this->makeCleanFixture();
            $this->put("$root/docs/lib/alpha.html", str_replace(
                $fragment,
                '',
                (string) file_get_contents("$root/docs/lib/alpha.html"),
            ));

            $findings = \CheckDocsAssets::derive($root);
            $this->assertCount(1, $findings, "removing [$expectation] must produce exactly one finding");
            $this->assertStringContainsString('docs/lib/alpha.html has ' . $expectation, $findings[0]);
        }
    }

    /**
     * The trigger leg counts, not just greps: a decoy `id="search-trigger"`
     * planted outside the nav (so the affordance still reads "present" to a
     * substring check) must redden — ids are unique by definition and search.js
     * binds the first, stranding the second as broken chrome.
     */
    public function testAPlantedSecondSearchTriggerOnAChromePageIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/alpha.html", str_replace(
            '</body>',
            '<button id="search-trigger" class="decoy" type="button">Decoy</button></body>',
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        ));

        $findings = $this->filter($root, 'carries 2 search trigger elements (expected exactly 1)');
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('docs/lib/alpha.html', $findings[0]);
    }

    /**
     * The nav-copy identity legs: a chrome page whose nav carries the nav
     * class but no marker pair cannot participate in comparison and must be
     * named; a page whose between-marker block drifts from the reference
     * copy must be named too — the five nav sources live in different files
     * and only byte-equality keeps the rollout honest.
     */
    public function testANavCopyWithoutItsMarkersIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/gamma.html", '<html><body>'
            . '<nav class="nav" aria-label="Main navigation"><div class="nav-links">'
            . '<button id="search-trigger" class="search-trigger" type="button" aria-haspopup="dialog">Search</button>'
            . '</div></nav>'
            . '<div id="search-modal" class="search-modal" aria-hidden="true"></div>'
            . '<script src="../js/search.js" defer></script>'
            . '<script src="../js/nav.js" defer></script>'
            . '</body></html>');

        $findings = $this->filter($root, 'has no nav markers');
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('docs/lib/gamma.html', $findings[0]);
    }

    public function testADivergentNavCopyIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/gamma.html", '<html><body>'
            . '<nav class="nav" aria-label="Main navigation"><!--nav:start--><div class="nav-links">'
            . '<button id="search-trigger" class="search-trigger" type="button" aria-haspopup="dialog">Search</button>'
            . '</div><!--nav:end--></nav>'
            . '<div id="search-modal" class="search-modal" aria-hidden="true"></div>'
            . '<script src="../js/search.js" defer></script>'
            . '<script src="../js/nav.js" defer></script>'
            . '</body></html>');

        $findings = $this->filter($root, 'nav block differs from');
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('docs/lib/gamma.html', $findings[0]);
    }

    /**
     * Negative control for the affordance leg's scoping: a redirect stub (no
     * nav chrome at all) must NOT be demanded — legs keyed on "page has nav"
     * skip it, so the 52 stubs never false-fire the 62-page chrome contract.
     */
    public function testAChromelessRedirectStubIsOutOfAffordanceScope(): void
    {
        $root = $this->makeCleanFixture();
        $this->put("$root/docs/lib/beta.html", '<!doctype html><html lang="en"><head>'
            . "<title>Moved: beta is now alpha</title>\n</head><body><p>moved</p></body></html>\n");

        $this->assertSame([], \CheckDocsAssets::derive($root));
    }

    /**
     * (h) sitemap set-equality legs. The polarity that matters: a chrome page
     * with no row, and a row with no page, each redden and NAME the offender —
     * the two silent drift directions of a hand-maintained sitemap. The green
     * arms ride testACoherentFixtureCarriesNoFindings.
     */
    public function testAChromePageWithNoSitemapRowIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $sitemap = "$root/docs/sitemap.xml";
        $this->put($sitemap, str_replace(
            "<url><loc>https://sugarcraft.github.io/lib/alpha.html</loc></url>\n",
            '',
            (string) file_get_contents($sitemap),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('sitemap: docs/lib/alpha.html carries nav chrome but no <loc> row', $findings[0]);
        $this->assertStringContainsString('https://sugarcraft.github.io/lib/alpha.html', $findings[0]);
    }

    public function testAStaleSitemapRowWithNoPageIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $sitemap = "$root/docs/sitemap.xml";
        $this->put($sitemap, str_replace(
            '</urlset>',
            "    <url><loc>https://sugarcraft.github.io/lib/ghost.html</loc></url>\n</urlset>",
            (string) file_get_contents($sitemap),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('sitemap: row <loc>https://sugarcraft.github.io/lib/ghost.html</loc> matches no chrome page', $findings[0]);
    }

    public function testAPlantedChromePageMustJoinTheSitemap(): void
    {
        $root = $this->makeCleanFixture();
        // Byte-copy of alpha: every other leg stays green on the new page by
        // construction, so the ONLY finding left is the missing sitemap row.
        $this->put(
            "$root/docs/lib/delta.html",
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        );

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('sitemap: docs/lib/delta.html carries nav chrome but no <loc> row', $findings[0]);
    }

    public function testARowOutsideTheSiteBaseIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $sitemap = "$root/docs/sitemap.xml";
        $this->put($sitemap, str_replace(
            'https://sugarcraft.github.io/lib/alpha.html',
            'https://example.com/lib/alpha.html',
            (string) file_get_contents($sitemap),
        ));

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(2, $findings, 'the off-base row is named, and the universe side then misses its row');
        $this->assertStringContainsString('is outside the site base', $findings[0]);
    }

    public function testADuplicateSitemapRowIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        $sitemap = "$root/docs/sitemap.xml";
        $this->put($sitemap, str_replace(
            '</urlset>',
            "    <url><loc>https://sugarcraft.github.io/lib/alpha.html</loc></url>\n</urlset>",
            (string) file_get_contents($sitemap),
        ));

        $findings = $this->filter($root, 'duplicates an earlier row');
        $this->assertCount(1, $findings);
    }

    public function testAMissingSitemapFileIsNamed(): void
    {
        $root = $this->makeCleanFixture();
        unlink("$root/docs/sitemap.xml");

        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('sitemap: docs/sitemap.xml is missing', $findings[0]);
    }

    /**
     * The exclusion roster is load-bearing both ways: a chrome page on the
     * roster (docs/404.html) stays OUT of the universe without a row, but a
     * roster entry that no longer carries chrome is a stale exemption and the
     * roster itself is named.
     */
    public function testTheExclusionRosterSkipsChromeButGoesStaleWithoutIt(): void
    {
        $root = $this->makeCleanFixture();
        $this->put(
            "$root/docs/404.html",
            (string) file_get_contents("$root/docs/lib/alpha.html"),
        );

        // The copied nav markup points one level up (lib/ depth), so the links
        // leg legitimately accuses it — the roster arm is judged on the
        // sitemap leg's own findings: a chrome page on the roster with no row
        // must produce zero sitemap findings.
        $this->assertSame([], $this->filter($root, 'sitemap:'), 'docs/404.html is on the non-advertised roster');

        $this->put("$root/docs/404.html", '<html><body><p>not found</p></body></html>');
        $findings = \CheckDocsAssets::derive($root);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('exclusion roster entry docs/404.html', $findings[0]);
        $this->assertStringContainsString('the roster is stale', $findings[0]);
    }

    private static function png(): string
    {
        $bytes = base64_decode(self::PNG_B64, true);
        \assert(\is_string($bytes));

        return $bytes;
    }

    /**
     * @return list<string> findings from $root containing $needle
     */
    private function filter(string $root, string $needle): array
    {
        return array_values(array_filter(
            \CheckDocsAssets::derive($root),
            static fn (string $f): bool => str_contains($f, $needle),
        ));
    }

    /**
     * A minimal but fully coherent site tree: one package `alpha`, matching
     * icons, one real demo gif referenced once, resolvable links, and a
     * truthful VHS stat.
     */
    private function makeCleanFixture(): string
    {
        $root = $this->tmpDir;
        foreach (['/media/icons', '/docs/img/icons', '/docs/lib', '/docs/_data', '/alpha/.vhs'] as $dir) {
            $this->put("$root$dir/index.keep", 'x');
        }

        $this->put("$root/media/icons/alpha.png", self::png());
        $this->put("$root/docs/img/icons/alpha.png", self::png());
        $this->put("$root/alpha/.vhs/d.gif", self::png());

        $this->put("$root/docs/index.html", '<html><body>'
            . '<span class="num">1</span><span class="label">VHS demos</span>'
            . '<a href="lib/alpha.html">x</a>'
            . '<img src="img/icons/alpha.png" alt="">'
            . '<img loading="lazy" src="https://sugarcraft.invalid/static/chrome.gif" alt="">'
            . '<img src="' . self::RAW . 'alpha/.vhs/d.gif" alt="" width="640" height="360" ' . self::ROOT_GIF_CRUTCH . '>'
            . '</body></html>');
        // A chrome-bearing detail page, mirroring the shape the generator
        // guarantees: shared nav with the search trigger, the modal DOM, a
        // crutched demo-GIF img and the search.js include. The search.css/js
        // and index assets it references exist so the local-links leg stays
        // green and the new legs' clean-fixture arm is not vacuous.
        $this->put("$root/docs/css/search.css", '/* fixture */');
        $this->put("$root/docs/js/search.js", '/* fixture */');
        $this->put("$root/docs/js/nav.js", '/* fixture */');
        $this->put("$root/docs/js/search-index.json", '[]');
        // The advertised universe here is exactly one page: alpha is the only
        // file under docs/ carrying the nav container (index.html is chromeless),
        // so the sitemap leg's clean arm is one row — matching the real tree's
        // shape where stubs and fragments are skipped by the same discriminator.
        $this->put("$root/docs/sitemap.xml", '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . '    <url><loc>https://sugarcraft.github.io/lib/alpha.html</loc></url>' . "\n"
            . '</urlset>' . "\n");
        $this->put("$root/docs/lib/alpha.html", '<html><body>'
            . '<nav class="nav" aria-label="Main navigation"><!--nav:start--><div class="nav-links">'
            . '<button id="search-trigger" class="search-trigger" type="button" aria-haspopup="dialog">Search</button>'
            . '<a href="../index.html">home</a></div><!--nav:end--></nav>'
            . '<img src="../img/icons/alpha.png" alt="">'
            . '<img src="' . self::RAW . 'alpha/.vhs/d.gif" alt="demo" ' . self::GIF_CRUTCH . '>'
            . '<div id="search-modal" class="search-modal" aria-hidden="true"></div>'
            . '<script src="../js/search.js" defer></script>'
            . '<script src="../js/nav.js" defer></script>'
            . '</body></html>');

        return $root;
    }

    private function put(string $path, string $contents): void
    {
        if (!is_dir(\dirname($path)) && !mkdir(\dirname($path), 0777, true) && !is_dir(\dirname($path))) {
            throw new \RuntimeException("could not create directory for $path");
        }
        file_put_contents($path, $contents);
    }

    private function runTool(string $root): array
    {
        $process = \proc_open(
            [\PHP_BINARY, \dirname(__DIR__) . '/check-docs-assets.php', '--root=' . $root],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $out = (string) \stream_get_contents($pipes[1]);
        $err = (string) \stream_get_contents($pipes[2]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        return [$out, $err, \proc_close($process)];
    }
}
