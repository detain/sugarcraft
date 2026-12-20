<?php

declare(strict_types=1);

/**
 * tools/gen-docs.php — single-source generator for the per-library detail
 * pages under docs/lib/<slug>.html.
 *
 * The 62 detail pages share one chrome (head meta, nav, footer, search
 * widget) that used to be hand-maintained per page — the root cause of a
 * class of broken-link / 404 / stale-icon bugs. This tool derives all of
 * that chrome from a single source of truth (docs/MATCHUPS.md + the slug)
 * and merges it with the genuinely hand-authored per-lib body content.
 * It also regenerates docs/js/search-index.json from the same data store,
 * so the search widget can never serve a stale package list.
 *
 * It also OWNS the homepage's library/app counts: on every default run it patches
 * docs/index.html so the ~8 count tokens (meta/og/JSON-LD descriptions, hero prose,
 * the two .stat numerals, the two section headings) always equal the authoritative
 * MATCHUPS split (libraries / apps as the tables enumerate), the same numbers the lib-page breadcrumbs
 * carry — killing the drift class where the homepage and the detail pages disagreed.
 *
 * Modes:
 *   php tools/gen-docs.php --extract    Rebuild the data store (docs/_data/<slug>.json
 *                                       + docs/_data/<slug>.body.html) from the current pages.
 *   php tools/gen-docs.php              Regenerate every docs/lib/<slug>.html from the data store,
 *                                       write docs/lib/<old>.html redirect stubs for executed
 *                                       renames.json entries, and patch docs/index.html's counts
 *                                       to the MATCHUPS split.
 *   php tools/gen-docs.php --check      Generate/patch in-memory and fail (exit 1) if any page,
 *                                       stub or the index.html counts on disk differ — a CI drift
 *                                       guard.
 *
 * "A CI drift guard" WAS ASPIRATIONAL FOR AS LONG AS THIS FILE HAS EXISTED, and
 * rewriting the claim rather than deleting it is the point (rule 7). WHAT IT
 * SAID: --check is a CI drift guard. WHAT WAS TRUE UNTIL ROUND 58: no workflow
 * ran it — `grep -rn gen-docs .github/` matched nothing — while pages.yml
 * uploads docs/ verbatim to GitHub Pages on every push to master. A hand-edit
 * to a generated page therefore PUBLISHED, and survived until the next
 * unrelated run of this script silently reverted it. WHY IT STILL EARNS ITS
 * PLACE: the mode was correct, only unwired. `.github/workflows/ci.yml`'s
 * `docs-generated` job runs it now, and tools/tests/GenDocsTest.php guards the
 * checker itself in both polarities.
 *
 * Set SUGARCRAFT_GEN_DOCS_ROOT to point every path below at a fixture tree
 * instead of the real monorepo — that is how the guard drives this script
 * without writing to docs/. Mirrors tools/check-path-repos.php.
 *
 * Data model per slug:
 *   DERIVED   (never stored) — package, canonical/og:url/og:image, icon, source/packagist/
 *             issues/codecov URLs, type (library|app) + counts. Sourced from the slug and
 *             from which docs/MATCHUPS.md table the row lives in.
 *   METADATA  (docs/_data/<slug>.json) — the SEO/identity fields that vary per page but have
 *             no other authoritative home: title, description, ogTitle, ogDescription, emoji,
 *             displayName, tagline, detailMeta (tag chips), phpVersion, and an optional
 *             prefixOverride for pages whose chrome legitimately diverges (sugar-core).
 *   BODY      (docs/_data/<slug>.body.html) — the hand-authored content fragment (lede →
 *             the Demos section close), stored verbatim so no content is ever lost.
 *   API       (docs/_data/<slug>.api.html) — the generated API reference, present only for the
 *             libs in ApiReference::ENABLED. Built from the source PHPDoc by
 *             `php tools/gen-api-reference.php <slug>`, not by this file, and spliced in place of
 *             the body's marker. A PHPDoc change needs that command AND this one.
 *
 * The generator applies these normalizations uniformly (they are the ONLY intended diffs
 * versus the previous hand-maintained pages):
 *   - drops the onerror="" icon-hiding crutch from the shared chrome (every slug now
 *             has a real icon), while GUARANTEEING exactly one onerror fallback crutch on
 *             every demo-GIF <img> anywhere on the page — idempotent PER TAG: a body that
 *             already ships its own onerror (sugar-dashboard's 140 hand-authored crutches)
 *             is left byte-identical, so no _data edit is ever needed to stay honest;
 *   - guarantees the visible #search-trigger button once in the shared nav, including
 *             pages whose chrome arrives through prefixOverride — every chrome-bearing page
 *             therefore carries the full search affordance (trigger + modal + script);
 *   - rewrites github.com/sugarcraft/<slug> tree/main + blob/main links to /master;
 *   - normalizes every "port of" chip label to owner/repo form derived from the URL;
 *   - fixes the breadcrumb type (library vs app) per MATCHUPS and adds the "N libraries/apps" count;
 *   - fixes the footer Contributing link (some pages point at github.com/sugarcraft/blob/... , a 404);
 *   - adds a per-lib Codecov badge (W14.3);
 *   - ends every file with a single trailing newline.
 */

const SLUG_RE = '[a-z0-9]+(?:-[a-z0-9]+)+';

/**
 * The standard demo-GIF fallback crutch: a tape that 404s or fails to decode
 * hides its whole figure block (caption included) instead of leaving a broken
 * image icon. This is the exact form sugar-dashboard's body already hand-ships,
 * adopted as the fleet standard so injection onto the other pages is uniform.
 */
const DEMO_GIF_ONERROR = 'onerror="this.parentElement.style.display=\'none\'"';

/**
 * The visible search chip injected into the shared nav — markup identical to
 * the homepage's (docs-fix-1023 G8), so the same search.css rules and the same
 * guarded binding in search.js apply. The first line is unindented by
 * contract: the injector appends it after a fixed 8-space run.
 */
const SEARCH_TRIGGER_BUTTON =
    '<button id="search-trigger" class="search-trigger" type="button" aria-haspopup="dialog">' . "\n" .
    '            <svg class="search-trigger-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>' . "\n" .
    '            <span>Search</span>' . "\n" .
    '        </button>';

/**
 * The usage text, WITH the environment block that ToolsEnvRosterTest checks.
 *
 * THE `Environment:` SECTION IS NOT DECORATION. Every variable this script
 * reads must have a row here and every row must name a variable it reads —
 * asserted in both directions by tools/tests/ToolsEnvRosterTest.php, over a
 * token scan rather than a grep. Read-but-undocumented is a knob a contributor
 * cannot discover; documented-but-unread is a knob they set with no effect.
 * The row shape is load-bearing: two spaces, the NAME, then the description.
 */
/* The narrative pages indexed after the packages, in the order they appear in
   the search index (packages first, then these). Paths are relative to docs/.
   The first five are rendered by tools/gen-doc-pages.php; the last two are the
   hand-authored sugar-pty deep-dive pair (docs-007: their caveats must be
   findable via site search, so the pages carry the <h1> and og:description
   this index parses back out of the committed bytes). Declared up here because
   the top-level main flow below runs the moment the file is invoked. */
const DOC_SEARCH_PAGES = [
    'GETTING-STARTED.html',
    'GLOSSARY.html',
    'KEYMAPS.html',
    'TRUST-BOUNDARY.html',
    'cookbook/index.html',
    'admin/sugar-pty.html',
    'dev/sugar-pty.html',
];

// The API reference fragment (docs/_data/<slug>.api.html) is built by
// tools/gen-api-reference.php; this file only splices it in. ApiReference::MARKER
// is the placeholder a body carries. {@see splice_api_reference()}
require_once __DIR__ . '/gen-api-reference.php';

const USAGE = <<<'TXT'
    usage: gen-docs.php [--extract|--check|--help]

      (no flag)   Regenerate docs/lib/<slug>.html from docs/_data/<slug>.{json,body.html},
                  plus docs/lib/<old>.html redirect stubs for executed renames.json entries.
      --extract   Seed docs/_data/ from the pages that are already there (redirect stubs
                  are skipped — they are generated, not authored content).
      --check     Regenerate in memory and exit 1 on any difference (pages, stubs,
                  index counts). This is a HARD CI GATE (the docs-generated job):
                  the pages are generated
                  and AGENTS.md forbids hand-editing them, while pages.yml
                  publishes docs/ verbatim on every push to master.
      --help      Print this text and exit 0.

    Environment:
      SUGARCRAFT_GEN_DOCS_ROOT  The monorepo root to read AND WRITE under, instead
                                of the parent of this script. Exists because this
                                generator writes to every path it resolves and
                                --check is a hard gate, so its own guard has to
                                drive it against a throwaway tree rather than
                                point it at the real docs/ and hope. Invalid path
                                exits 2.

    Exit codes:
      0  Nothing to do, or the requested work succeeded
      1  --check found a page that differs from what the data would generate
      2  Bad usage, the monorepo root could not be resolved, or a
         generated write failed
    TXT;

// --help IS ANSWERED BEFORE THE ROOT IS RESOLVED, deliberately: the text below
// documents SUGARCRAFT_GEN_DOCS_ROOT, and a script that refuses to explain the
// variable while that variable is set wrong is the least useful moment to fail.
if (($argv[1] ?? '') === '--help' || ($argv[1] ?? '') === '-h') {
    fwrite(STDOUT, USAGE . "\n");
    exit(0);
}

// Allow override via env for testing scenarios (e.g. fixture dirs), exactly as
// tools/check-path-repos.php does. WHY THIS EXISTS RATHER THAN A --root FLAG:
// this generator WRITES to every path it resolves, and its --check mode is a
// hard gate. A guard for it has to drive it against a throwaway tree, and with
// the root hardcoded to dirname(__DIR__) the only way to exercise it was to
// point it at the real docs/ and hope. {@see tools/tests/GenDocsTest.php}
$root = getenv('SUGARCRAFT_GEN_DOCS_ROOT');
if ($root !== false && $root !== '') {
    $root = realpath($root);
    if ($root === false) {
        fwrite(STDERR, "tools/gen-docs.php: SUGARCRAFT_GEN_DOCS_ROOT is not a valid path\n");
        exit(2);
    }
} else {
    $root = realpath(__DIR__ . '/..');
    if ($root === false) {
        fwrite(STDERR, "tools/gen-docs.php: cannot resolve monorepo root\n");
        exit(2);
    }
}

$docs    = $root . '/docs';
$libDir  = $docs . '/lib';
$dataDir = $docs . '/_data';
$matchups = $docs . '/MATCHUPS.md';
$index    = $docs . '/index.html';

$mode = $argv[1] ?? '';
if (!in_array($mode, ['', '--extract', '--check'], true)) {
    fwrite(STDERR, USAGE . "\n");
    exit(2);
}

$types = parse_matchups($matchups);           // slug => 'library' | 'app'
$nLib  = count(array_filter($types, static fn ($t) => $t === 'library'));
$nApp  = count(array_filter($types, static fn ($t) => $t === 'app'));

// Redirect stubs (rename plan step 2.3): docs/lib/<old>.html for every executed
// rename in tools/renames.json, so URLs published from Packagist READMEs, old
// split repos and search engines keep resolving after a lib moves.
$stubs = redirect_stubs($root, $dataDir);     // old slug => final target slug

if ($mode === '--extract') {
set_catalog_lists(
    array_values(array_filter(array_keys($types), static fn(string $sl): bool => $types[$sl] === 'library')),
    array_values(array_filter(array_keys($types), static fn(string $sl): bool => $types[$sl] === 'app')),
);
    run_extract($libDir, $dataDir, $types, $stubs);
    exit(0);
}

// generate / check
$slugs = data_slugs($dataDir);
$navLib = array_values(array_filter(array_keys($types), static fn(string $sl): bool => $types[$sl] === 'library'));
$navApp = array_values(array_filter(array_keys($types), static fn(string $sl): bool => $types[$sl] === 'app'));
set_catalog_lists($navLib, $navApp);
if ($slugs === []) {
    fwrite(STDERR, "no data store found — run: php tools/gen-docs.php --extract\n");
    exit(1);
}

$drift = 0;
$written = 0;
$orphanProblems = [];
foreach ($slugs as $slug) {
    if (!isset($types[$slug])) {
        // RT-15 (repo-tooling-015): this used to warn and continue EVEN IN
        // --check, so a slug whose MATCHUPS row was removed kept publishing
        // its stale committed page under a green gate. Check mode now calls
        // it a named orphan and dies 2; generate mode still skips.
        if ($mode === '--check') {
            $orphanProblems[] = "gen-docs: orphan: $slug has docs/_data but no MATCHUPS row — "
                . 'its committed page can never be regenerated correctly; add the row or remove '
                . "docs/_data/$slug.{json,body.html} and docs/lib/$slug.html";
        } else {
            fwrite(STDERR, "warning: $slug has no MATCHUPS row — skipping\n");
        }
        continue;
    }
    $meta = readJsonData("$dataDir/$slug.json");
    $body = splice_api_reference($slug, $dataDir, (string) file_get_contents("$dataDir/$slug.body.html"));
    // RT-34: the body is embedded VERBATIM into the published page, so the
    // deny-list runs before anything is generated or compared — check mode
    // and generate mode both refuse residue (exit 2, naming the file).
    // The spliced fragment is checked here too, since it is embedded verbatim.
    $residue = html_residue_problems($body);
    if ($residue !== []) {
        fwrite(STDERR, "gen-docs: docs/_data/$slug.body.html carries disallowed raw-HTML residue: "
            . implode('; ', $residue) . " — scrub the source or move the behaviour into the chrome\n");
        exit(2);
    }
    $html = generate_one($slug, $types[$slug], $meta, $body, $nLib, $nApp);
    // docs-002 (docs-STEP-02): every published page carries the SAME nav block
    // as index.html — replicate the between-markers region so the nav cannot
    // drift per surface (check-docs-assets compares them byte-for-byte).
    $html = replicate_nav_region($html, index_nav_region($index, $nLib, $nApp, $navLib, $navApp));
    $target = "$libDir/$slug.html";

    if ($mode === '--check') {
        $current = is_file($target) ? (string) file_get_contents($target) : '';
        if ($current !== $html) {
            fwrite(STDERR, "drift: $slug.html differs from generated output\n");
            $drift++;
        }
        continue;
    }

    if (file_put_contents($target, $html) === false) {
        fwrite(STDERR, "gen-docs: cannot write $target\n");
        exit(2);
    }
    $written++;
}

// Redirect stubs are written AFTER the real pages, never over one (see
// redirect_stubs(): a slug with a docs/_data/<slug>.json is dropped from the
// stub map), and in --check a missing or hand-edited stub is drift.
foreach ($stubs as $old => $final) {
    $stubHtml = stub_html($old, $final);
    // docs-STEP-02: the stubs carry the same derived nav as every page.
    $stubHtml = replicate_nav_region($stubHtml, index_nav_region($index, $nLib, $nApp, $navLib, $navApp));
    $stubPath = "$libDir/$old.html";

    if ($mode === '--check') {
        $current = is_file($stubPath) ? (string) file_get_contents($stubPath) : '';
        if ($current !== $stubHtml) {
            fwrite(STDERR, "drift: $old.html redirect stub " . ($current === '' ? 'missing' : 'differs from generated output') . "\n");
            $drift++;
        }
        continue;
    }

    if (file_put_contents($stubPath, $stubHtml) === false) {
        fwrite(STDERR, "gen-docs: cannot write $stubPath\n");
        exit(2);
    }
    $written++;
}

// RT-15 other direction: a page under docs/lib/ that is neither a rendered
// _data page nor a redirect stub outlived its source. --check refuses it
// (auto-deleting committed pages from a generator run is deliberately NOT
// chosen — deletion is a human call in a shared tree); generate leaves it
// alone and says nothing, because --check is the publishing gate.
if ($mode === '--check') {
    $sources = array_fill_keys($slugs, true);
    foreach (array_keys($stubs) as $old) {
        $sources[$old] = true;
    }
    foreach (glob("$libDir/*.html") ?: [] as $pageFile) {
        $stem = basename($pageFile, '.html');
        if (!isset($sources[$stem])) {
            $orphanProblems[] = "gen-docs: orphan: docs/lib/$stem.html has no docs/_data source "
                . 'and is not a redirect stub — delete the stale page';
        }
    }
    if ($orphanProblems !== []) {
        foreach ($orphanProblems as $problem) {
            fwrite(STDERR, "$problem\n");
        }
        exit(2);
    }
}

// Catalogue count patch — the generator OWNS the library/app counts on the
// homepage AND on the two full-catalogue pages (docs-fix L2b), so they can never
// drift from the authoritative MATCHUPS split. Every count token on a page (the
// meta/og/JSON-LD descriptions, the hero prose, the two .stat numerals, and the
// section <h2> headings) is rewritten from the computed $nLib/$nApp; regexes whose
// shape a page does not carry are no-ops there. The patch is idempotent: it
// matches count POSITIONS, not specific values, so a second run is a no-op and
// --check catches any hand-edit that reintroduces drift.
// The shapes each page provably carries (measured repo-tooling RT-14,
// 2026-11-12 - every one of these matches today on both the real tree and
// the GenDocsTest fixtures). A required shape that stops matching means a
// hand-edit moved the prose off the token the generator owns.
$indexShapes = ['numerals-libraries-and-apps', 'numeral-packages-total', 'hero-prose-spelled-out', 'stat-libraries', 'stat-apps', 'h2-libraries', 'h2-apps'];
$libraryShapes = ['numerals-libraries-and-apps', 'numeral-packages-total', 'h2-libraries'];
$appsShapes = ['numerals-libraries-and-apps', 'numeral-packages-total', 'h2-apps'];
foreach ([$index => $indexShapes, "$docs/libraries.html" => $libraryShapes, "$docs/apps.html" => $appsShapes] as $counted => $requiredShapes) {
    if (!is_file($counted)) {
        continue;
    }
    $currentCounts = (string) file_get_contents($counted);
    $zeroHits = [];
    $patchedCounts = patch_index_counts($currentCounts, $nLib, $nApp, $requiredShapes, $zeroHits);
    foreach ($zeroHits as $shape) {
        if ($mode === '--check') {
            fwrite(STDERR, 'drift: ' . basename((string) $counted) . " count shape '$shape' matched nothing - prose moved off the token the generator owns\n");
            $drift++;
        } else {
            fwrite(STDERR, "advisory: " . basename((string) $counted) . " count shape '$shape' matched nothing\n");
        }
    }
    $derived = patch_nav_dropdowns($patchedCounts, $navLib, $navApp);
    $pageName = basename((string) $counted);
    if ($pageName === 'libraries.html') {
        $derived = patch_card_region($derived, $dataDir, $navLib);
    } elseif ($pageName === 'apps.html') {
        $derived = patch_card_region($derived, $dataDir, $navApp);
    }
    if ($mode === '--check') {
        if ($currentCounts !== $patchedCounts) {
            fwrite(STDERR, 'drift: ' . basename($counted) . " counts differ from computed $nLib/$nApp\n");
            $drift++;
        } elseif ($patchedCounts !== $derived) {
            fwrite(STDERR, 'drift: ' . basename($counted) . " nav/cards regions differ from the derived catalog lists\n");
            $drift++;
        }
    } elseif ($currentCounts !== $derived) {
        if (file_put_contents($counted, $derived) === false) {
            fwrite(STDERR, "gen-docs: cannot write $counted\n");
            exit(2);
        }
        $written++;
    }
}

// docs-002 (docs-STEP-02): the committed chrome copies (narrative pages, 404,
// compare, cookbook index) must carry the SAME derived nav block as
// index.html — check-docs-assets compares the between-markers regions
// byte-for-byte across every page, so the nav can no longer be authored in
// five places. Replicate the region here; --check fails closed on any drift.
$indexNavRegion = index_nav_region($index, $nLib, $nApp, $navLib, $navApp);
if ($indexNavRegion !== '') {
    $chromePages = array_merge(glob("$docs/*.html") ?: [], ["$docs/cookbook/index.html"]);
    foreach ($chromePages as $chrome) {
        if (!is_file($chrome) || $chrome === $index) {
            continue;
        }
        $chromeCurrent = (string) file_get_contents($chrome);
        if (!str_contains($chromeCurrent, '<div class="nav-links">')) {
            continue;
        }
        $rel = substr($chrome, strlen($docs) + 1);
        if (!str_contains($chromeCurrent, '<!--nav:start-->')) {
            if ($mode === '--check') {
                fwrite(STDERR, "drift: nav: $rel has nav chrome but no nav markers\n");
                $drift++;
            }
            continue;
        }
        $chromeNew = replicate_nav_region($chromeCurrent, $indexNavRegion);
        if ($chromeNew === $chromeCurrent) {
            continue;
        }
        if ($mode === '--check') {
            fwrite(STDERR, "drift: nav: $rel differs from the index.html nav block\n");
            $drift++;
            continue;
        }
        if (file_put_contents($chrome, $chromeNew) === false) {
            fwrite(STDERR, "gen-docs: cannot write $chrome\n");
            exit(2);
        }
        $written++;
    }
}

// Search index (docs-fix-1023 G4): docs/js/search-index.json is generated from
// the same data store the pages come from, so search can never describe a
// package the site no longer ships (the hand-rolled file had rotted to 46/62
// entries with pre-rework prose baked in). Schema is search.js's contract:
// {name, slug, category, description, url}, one compact object per line.
// The five narrative pages tools/gen-doc-pages.php renders are indexed too
// (site-code 11-11): they have no _data row, so each field is parsed back out
// of the committed page itself — its visible <h1> for the name, its own
// og:description meta for the snippet, the same fields the _data-backed
// entries are built from (displayName/ogDescription) in the same priority.
$searchPath = $docs . '/js/search-index.json';
$searchJson = build_search_index($slugs, $types, $dataDir, $docs);
if ($mode === '--check') {
    $currentSearch = is_file($searchPath) ? (string) file_get_contents($searchPath) : '';
    if ($currentSearch !== $searchJson) {
        fwrite(STDERR, "drift: js/search-index.json differs from generated output\n");
        $drift++;
    }
} else {
    if (!is_dir(dirname($searchPath)) && !mkdir(dirname($searchPath), 0755, true) && !is_dir(dirname($searchPath))) {
        fwrite(STDERR, "cannot create " . dirname($searchPath) . "\n");
        exit(1);
    }
    if (file_put_contents($searchPath, $searchJson) === false) {
        fwrite(STDERR, "gen-docs: cannot write $searchPath\n");
        exit(2);
    }
    $written++;
}

if ($mode === '--check') {
    if ($drift > 0) {
        fwrite(STDERR, "$drift page(s) out of sync — run: php tools/gen-docs.php\n");
        exit(1);
    }
    $stubClause = $stubs === [] ? '' : ' + ' . count($stubs) . ' redirect stubs';
    fwrite(STDOUT, "ok: all " . count($slugs) . " pages" . $stubClause . " + index.html counts + search index match generated output\n");
    exit(0);
}

fwrite(STDOUT, "generated $written file(s) (libraries: $nLib, apps: $nApp)\n");
exit(0);

// ---------------------------------------------------------------------------
// MATCHUPS parsing
// ---------------------------------------------------------------------------

/**
 * Parse docs/MATCHUPS.md into a slug => type map. The "Charmbracelet libraries"
 * table yields libraries; the "## Apps" table yields apps. HTML-commented rows
 * (e.g. the TODO ConPTY-Windows row) are skipped, so sugar-pty stays a library.
 *
 * @return array<string,string>
 */
function parse_matchups(string $path): array
{
    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        fwrite(STDERR, "cannot read $path\n");
        exit(1);
    }
    $type = null;
    $inComment = false;
    $map = [];
    foreach ($lines as $line) {
        if (str_contains($line, '<!--')) {
            $inComment = true;
        }
        if ($inComment) {
            if (str_contains($line, '-->')) {
                $inComment = false;
            }
            continue;
        }
        $t = trim($line);
        if (str_starts_with($t, '## ')) {
            $h = strtolower($t);
            if (str_contains($h, 'librar')) {
                $type = 'library';
            } elseif (str_contains($h, 'apps')) {
                $type = 'app';
            } else {
                $type = null;
            }
            continue;
        }
        if ($type === null || $t === '' || $t[0] !== '|') {
            continue;
        }
        // The Subdir column is the first `<slug>/` (backtick + trailing slash).
        if (preg_match('/`(' . SLUG_RE . ')\/`/', $t, $m)) {
            $map[$m[1]] = $type;
        }
    }
    return $map;
}

// ---------------------------------------------------------------------------
// Redirect stubs (rename plan step 2.3)
// ---------------------------------------------------------------------------

/**
 * Build the stub map: old slug => final target slug, for every tools/renames.json
 * entry that has ALREADY been executed (status ≠ "pending") and names an `old`.
 *
 * The target follows the rename chain through executed entries only — a pending
 * hop's page still exists at its old name today, so redirecting past it would
 * 404. The Batch C weld is the live example: when a pending hop's rename lands,
 * the pair's chain extends through to its final new name; merge/fold entries
 * start at `new` and follow its chain the same
 * way (step 2.2's prefixes_for walks the map in the same chain shape, but for
 * git history, where pending entries are facts too).
 *
 * A slug with a real docs/_data/<slug>.json is dropped from the map: a live page
 * always wins over a stub, so a half-landed rename can never shadow content.
 *
 * @return array<string,string>
 */
function redirect_stubs(string $root, string $dataDir): array
{
    $path = $root . '/tools/renames.json';
    if (!is_file($path)) {
        return [];                                  // fixture trees without the map get no stubs
    }
    $decoded = readJsonData($path);
    $entries = is_array($decoded['entries'] ?? null) ? $decoded['entries'] : [];

    $stubs = [];
    foreach ($entries as $entry) {
        $old = $entry['old'] ?? null;
        $new = $entry['new'] ?? null;
        if ($old === null || $new === null || ($entry['status'] ?? 'pending') === 'pending') {
            continue;                               // create entries and unbuilt renames redirect nothing
        }
        $final = resolve_final_slug((string) $new, $entries);
        if (is_file("$dataDir/$old.json")) {
            fwrite(STDERR, "warning: stub target '$old' has a real _data page — keeping the page, skipping the stub\n");
            continue;
        }
        $stubs[(string) $old] = $final;
    }
    ksort($stubs);
    return $stubs;
}

/**
 * Walk `start` forward through executed (status ≠ "pending") renames until no
 * entry's `old` names it any more. Fail-loud on a cycle: the map is authored
 * data, and a loop in it is a defect to fix at the source, not to paper over
 * with a depth cap that silently mis-directs readers.
 *
 * @param list<array<string,mixed>> $entries
 */
function resolve_final_slug(string $start, array $entries): string
{
    $current = $start;
    $seen = [$start => true];
    for (;;) {
        $next = null;
        foreach ($entries as $entry) {
            if (($entry['old'] ?? null) === $current && ($entry['status'] ?? 'pending') !== 'pending') {
                $next = (string) ($entry['new'] ?? '');
                break;
            }
        }
        if ($next === null || $next === '') {
            return $current;
        }
        if (isset($seen[$next])) {
            throw new \RuntimeException("tools/renames.json rename cycle: $start leads back to $next");
        }
        $seen[$next] = true;
        $current = $next;
    }
}

/**
 * The stub page, exactly as prescribed by plan step 2.3 — a meta-refresh (works
 * on plain GitHub Pages, no JS, no server rules) plus a canonical + noindex pair
 * so search engines transfer rank to the new URL instead of indexing the mirror.
 */
function stub_html(string $old, string $new): string
{
    return "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\">\n"
        . "<title>Moved: $old is now $new</title> <!-- @rename-keep: a moved-stub must name the old slug -->\n"
        . "<link rel=\"canonical\" href=\"https://sugarcraft.github.io/lib/$new.html\">\n"
        . "<meta name=\"robots\" content=\"noindex\">\n"
        . "<meta http-equiv=\"refresh\" content=\"0; url=$new.html\">\n"
        . "</head><body><p><code>sugarcraft/$old</code> was renamed to "
        . "<a href=\"$new.html\"><code>sugarcraft/$new</code></a>.</p><!-- @rename-keep: old slug kept on purpose --></body></html>\n";
}

// ---------------------------------------------------------------------------
// Extraction
// ---------------------------------------------------------------------------

/**
 * Puts docs/_data/<slug>.api.html in place of the body's API marker (PD2,
 * plan_doc.md section 9). FAILS CLOSED in both directions: a fragment with no
 * marker, or a marker with no fragment, exits 2. Otherwise a stale page could
 * hide a splice that never happened.
 */
function splice_api_reference(string $slug, string $dataDir, string $body): string
{
    $fragmentPath = "$dataDir/$slug.api.html";
    $markers = substr_count($body, ApiReference::MARKER);
    if (!is_file($fragmentPath)) {
        if ($markers !== 0) {
            fwrite(STDERR, "gen-docs: docs/_data/$slug.body.html carries " . ApiReference::MARKER
                . " but docs/_data/$slug.api.html does not exist; run php tools/gen-api-reference.php $slug\n");
            exit(2);
        }
        return $body;
    }
    if ($markers !== 1) {
        fwrite(STDERR, "gen-docs: docs/_data/$slug.api.html exists, so docs/_data/$slug.body.html must carry exactly one "
            . ApiReference::MARKER . " (found $markers)\n");
        exit(2);
    }
    // Only a slug the generator builds may publish a fragment. A hand-written or
    // dropped-from-ENABLED fragment would be spliced but never regenerated or
    // compared, so its page could go stale under a green gate.
    if (!ApiReference::enabled($slug)) {
        fwrite(STDERR, "gen-docs: docs/_data/$slug.api.html exists but $slug is not in ApiReference::ENABLED; remove the fragment or enable the lib in tools/gen-api-reference.php\n");
        exit(2);
    }
    $fragment = rtrim((string) file_get_contents($fragmentPath));

    return str_replace(ApiReference::MARKER, $fragment, $body);
}

/**
 * @param array<string,string> $types
 * @param array<string,string> $stubs old slug => final target; these pages are
 *                                    generated redirects, not extractable content —
 *                                    extracting one would mint a phantom _data entry
 *                                    and turn the redirect into a real page.
 */
function run_extract(string $libDir, string $dataDir, array $types, array $stubs = []): void
{
    $files = glob("$libDir/*.html") ?: [];
    sort($files);
    $count = 0;
    $pages = [];
    foreach ($files as $file) {
        $slug = basename($file, '.html');
        if (isset($stubs[$slug])) {
            fwrite(STDOUT, "note: skipping redirect stub '$slug'\n");
            continue;
        }
        $pages[] = $slug;
        if (is_file("$dataDir/$slug.api.html")) {
            // The body of a page with a generated API fragment is authored with a
            // marker, and extracting the page would copy the fragment into it.
            fwrite(STDOUT, "note: skipping '$slug' — its API reference is generated from docs/_data/$slug.api.html\n");
            continue;
        }
        $html = (string) file_get_contents($file);
        [$meta, $body] = extract_one($slug, $html);
        if (file_put_contents(
            "$dataDir/$slug.json",
            json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n"
        ) === false) {
            fwrite(STDERR, "gen-docs: cannot write $dataDir/$slug.json\n");
            exit(2);
        }
        if (file_put_contents("$dataDir/$slug.body.html", $body) === false) {
            fwrite(STDERR, "gen-docs: cannot write $dataDir/$slug.body.html\n");
            exit(2);
        }
        $count++;
    }
    fwrite(STDOUT, "extracted $count page(s) into $dataDir\n");
    // report anything MATCHUPS knows about but has no page, and vice versa
    foreach (array_diff(array_keys($types), $pages) as $missing) {
        fwrite(STDERR, "note: MATCHUPS row '$missing' has no docs/lib page\n");
    }
    foreach (array_diff($pages, array_keys($types)) as $orphan) {
        fwrite(STDERR, "note: page '$orphan' has no MATCHUPS row\n");
    }
}

/**
 * @return array{0:array<string,mixed>,1:string}
 */
function extract_one(string $slug, string $html): array
{
    $grab = static function (string $re) use ($html): string {
        return preg_match($re, $html, $m) ? $m[1] : '';
    };

    $title  = $grab('#<title>(.*?)</title>#s');
    $desc   = $grab('#<meta name="description" content="(.*?)">#s');
    $ogT    = $grab('#<meta property="og:title" content="(.*?)">#s');
    $ogD    = $grab('#<meta property="og:description" content="(.*?)">#s');
    $h2     = $grab('#<h2>(.*?)</h2>#s');
    $tagln  = $grab('#<p class="detail-sub">(.*?)</p>#s');
    $php    = $grab('#MIT-licensed · PHP (8\.[0-9]+\+)</div>#');

    // Since MD-9 (site a11y wave) the generator hides the decorative emoji from
    // assistive tech inside the heading: <h2><span aria-hidden="true">EMOJI</span>
    // NAME</h2>. Unwrap that shape back to the plain "EMOJI NAME" text before the
    // split below — otherwise extract stores the span markup inside displayName
    // and the next regen prints it raw into the codecov badge's alt attribute,
    // breaking the generate → extract → generate fixed point (LANE-D, 2026-11-11).
    if (preg_match('#^<span aria-hidden="true">([^\x00-\x7F]+)</span> (.+)$#su', $h2, $m)) {
        $h2 = $m[1] . ' ' . $m[2];
    }

    // Split the h2 into an optional leading emoji and the display name. Display
    // names are ASCII CamelCase, so a leading non-ASCII run is the emoji.
    $emoji = '';
    $name  = $h2;
    if ($h2 !== '' && preg_match('/^([^\x00-\x7F][^ ]*) (.+)$/u', $h2, $m)) {
        $emoji = $m[1];
        $name  = $m[2];
    }

    $detailMeta = '';
    if (preg_match('#<div class="detail-meta">\n(.*?)\n        </div>#s', $html, $m)) {
        $detailMeta = $m[1];
    }

    // Body content: from the lede paragraph through the close of the Demos section.
    $ledePos = strpos($html, '<p class="lede" style="margin-top: 28px;">');
    $footPos = strpos($html, '<footer class="footer">');
    $body = '';
    if ($ledePos !== false && $footPos !== false) {
        $bodyText = rtrim(substr($html, $ledePos, $footPos - $ledePos));
        // The skip-link and <main> wrapper are template-owned since L2b I8: the
        // page-close </main> rides the assembly glue in generate_one(), so the
        // extractor strips it back off here. Without this the tag would be
        // stored in the body AND re-added by the glue, double-nesting <main>
        // on the next regen and breaking the extract/generate fixed point.
        if (str_ends_with($bodyText, '</main>')) {
            $bodyText = rtrim(substr($bodyText, 0, -\strlen('</main>')));
        }
        $body = $bodyText . "\n";
    }

    $meta = [
        'title'          => $title,
        'description'    => $desc,
        'ogTitle'        => $ogT,
        'ogDescription'  => $ogD,
        'emoji'          => $emoji,
        'displayName'    => $name,
        'tagline'        => $tagln,
        // Ecosystem floor: every package requires PHP ^8.3 (root + all lib manifests).
        'phpVersion'     => $php !== '' ? $php : '8.3+',
        'detailMeta'     => $detailMeta,
    ];

    // Preserve chrome that legitimately diverges from the shared template
    // (currently only sugar-core, which carries a skip-link + ARIA nav +
    // twitter:image). Everything up to the first main <section> is compared
    // against the standard prefix; a real *content* mismatch is stored verbatim
    // so no accessibility / SEO markup is ever lost on regen. Whitespace-only
    // divergence (a few pages carry stray indentation in <head>) is NOT
    // preserved — the generator normalizes those to the shared clean template.
    $secPos = strpos($html, '<section class="section">');
    if ($secPos !== false) {
        $actualPrefix = rtrim(substr($html, 0, $secPos));
        // Compare against the STANDARD prefix as generation would emit it —
        // including the guaranteed search trigger — or every regenerated page
        // would look divergent and gain a needless prefixOverride.
        $stdPrefix    = guarantee_search_trigger(build_prefix($slug, $title, $desc, $ogT, $ogD));
        if (strip_indent($actualPrefix) !== strip_indent($stdPrefix)) {
            $meta['prefixOverride'] = $actualPrefix;
        }
    }

    return [$meta, $body];
}

// ---------------------------------------------------------------------------
// Generation
// ---------------------------------------------------------------------------

/**
 * @param array<string,mixed> $meta
 */
function generate_one(string $slug, string $type, array $meta, string $body, int $nLib, int $nApp): string
{
    $name = (string) $meta['displayName'];

    $prefix = isset($meta['prefixOverride'])
        ? (string) $meta['prefixOverride']
        : build_prefix($slug, (string) $meta['title'], (string) $meta['description'], (string) $meta['ogTitle'], (string) $meta['ogDescription']);

    // Breadcrumb carries the authoritative MATCHUPS split (library / app counts
    // as enumerated). The count is DERIVED from $nLib/$nApp (never hardcoded), and the
    // same generator run patches the catalogue pages' counts to match (see
    // patch_index_counts below), so the lib pages and the catalogue pages can
    // no longer drift apart on the number. Since L2b the target is the full
    // catalogue page (../libraries.html / ../apps.html), not an index anchor.
    $plural = $type === 'app' ? 'apps' : 'libraries';
    $count  = $type === 'app' ? $nApp : $nLib;
    $breadcrumb = '<p style="color: var(--ink-2); margin: 0 0 16px 0;">'
        . '<a href="../' . $plural . '.html"><span aria-hidden="true">←</span> All ' . $count . ' ' . $plural . '</a></p>';

    // Decorative emoji is hidden from assistive tech — the heading's accessible
    // name is the package name already (MD-9, sugar-docs-reviews-1104 root drain).
    $h2 = $meta['emoji'] !== '' ? '<span aria-hidden="true">' . $meta['emoji'] . '</span> ' . $name : $name;

    $detailMeta = normalize_port_label((string) $meta['detailMeta']);

    $codecov = '<p class="detail-badge" style="margin: 16px 0 0;">'
        . '<a href="https://app.codecov.io/gh/detain/sugarcraft?flags%5B0%5D=' . $slug . '">'
        . '<img src="https://codecov.io/gh/detain/sugarcraft/branch/master/graph/badge.svg?flag=' . $slug . '" '
        . 'alt="' . $name . ' code coverage" loading="lazy"></a></p>';

    $content = normalize_self_links(rtrim($body));

    [$content, $toc] = doc_toc_for($content);

    $footer = build_footer($slug, (string) $meta['phpVersion']);

    $page = $prefix
        . "\n\n<section class=\"section\">\n  <div class=\"container\">\n    "
        . $breadcrumb . "\n\n"
        . "    <div class=\"detail-header\">\n"
        . '      <img class="detail-icon" src="../img/icons/' . $slug . '.png" alt="" aria-hidden="true' . "\">\n"
        . "      <div>\n"
        . '        <h2>' . $h2 . "</h2>\n"
        . '        <p class="detail-sub">' . $meta['tagline'] . "</p>\n"
        . "        <div class=\"detail-meta\">\n"
        . $detailMeta . "\n"
        . "        </div>\n"
        . "      </div>\n"
        . "    </div>\n"
        . '    ' . $codecov . "\n\n"
        . ($toc !== ''
            ? $toc . "    <div class=\"docs-body\">\n" . wrap_docs_body($content, $slug)
            : '    ' . $content) . "\n</main>\n\n"
        . $footer . "\n\n"
        . search_tail() . "\n";

    // The two chrome guarantees run over the ASSEMBLED page, not the template:
    // they see the body's imgs and they see an overridden prefix's nav, so one
    // rule set covers standard and divergent chrome alike (both are idempotent,
    // so pages that already comply pass through byte-identical).
    return guarantee_demo_gif_onerror(guarantee_search_trigger($page));
}

/**
 * Mint stable ids on h2/h3 headings in a hand-written body and build the
 * on-page contents card that leads a long detail page. Short bodies (fewer
 * than four headings), already-outlined bodies, and headingless fixtures
 * pass through byte-identical so the shared chrome and every test fixture
 * keep their exact bytes.
 *
 * @return array{0: string, 1: string} [content with heading ids, TOC block or empty string]
 */
function doc_toc_for(string $content): array
{
    if (str_contains($content, 'class="doc-toc"')) {
        return [$content, ''];
    }

    $pattern = '/<h([23])((?:\s[^>]*)?)>(.*?)<\/h\1>/s';
    if (preg_match_all($pattern, $content) < 4) {
        return [$content, ''];
    }

    // ids the page chrome already owns; a heading must never shadow them.
    $reserved = ['main', 'search-input', 'search-results', 'search-modal', 'search-trigger'];

    $seen = [];
    $entries = [];
    $minted = preg_replace_callback($pattern, static function (array $m) use (&$seen, &$entries, $reserved): string {
        $level = (int) $m[1];
        $attrs = $m[2];
        $inner = $m[3];

        $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($inner), ENT_QUOTES, 'UTF-8')));
        $label = htmlspecialchars($plain, ENT_QUOTES);

        if (preg_match('/\bid="([^"]+)"/', $attrs, $existing) === 1) {
            $entries[] = [$level, $existing[1], $label];
            return $m[0];
        }

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($plain)), '-');
        if ($slug === '' || in_array($slug, $reserved, true)) {
            return $m[0];
        }
        if (isset($seen[$slug])) {
            $seen[$slug]++;
            $slug .= '-' . $seen[$slug];
        } else {
            $seen[$slug] = 1;
        }

        $entries[] = [$level, $slug, $label];
        return '<h' . $level . ' id="' . $slug . '"' . $attrs . '>' . $inner . '</h' . $level . '>';
    }, $content);

    if ($minted === null || $entries === []) {
        return [$content, ''];
    }

    $lines = '';
    foreach ($entries as [$level, $id, $label]) {
        $class = $level === 2 ? 'toc-h2' : 'toc-h3';
        $lines .= "            <li class=\"{$class}\"><a href=\"#{$id}\">{$label}</a></li>\n";
    }

    $toc = "    <nav class=\"doc-toc\" aria-label=\"On this page\">\n"
        . "        <ul class=\"doc-toc-list\">\n"
        . $lines
        . "        </ul>\n"
        . "    </nav>\n\n";

    return [$minted, $toc];
}

/**
 * docs-STEP-02 (docs-002): the card and nav LISTS published on the catalogue
 * pages are derived from the same single source the pages themselves come
 * from - the MATCHUPS row order intersected with the docs/_data slug set -
 * instead of hand-kept link runs that silently rot when a lib is added.
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function catalog_lists(?array $set = null): array
{
    static $lists = [[], []];
    if ($set !== null) {
        $lists = [array_values($set[0]), array_values($set[1])];
    }
    return $lists;
}

function set_catalog_lists(array $lib, array $app): void
{
    catalog_lists([$lib, $app]);
}

function nav_link_block(array $slugs, string $indent): string
{
    $lines = [];
    foreach ($slugs as $slug) {
        $lines[] = $indent . '<a href="/lib/' . $slug . '.html">' . $slug . '</a>';
    }
    return implode("\n", $lines);
}

/**
 * Rewrites each 'All libraries/app' dropdown's link run in place, keeping the
 * page's own indentation. The Docs dropdown has no nav-drop-all anchor and is
 * never touched. A page with no anchor link run (GenDocsTest fixtures) passes
 * through unchanged.
 */
function patch_nav_dropdowns(string $html, array $lib, array $app): string
{
    foreach ([['libraries', $lib], ['apps', $app]] as [$kind, $slugs]) {
        $html = preg_replace_callback(
            '~([ \t]*)<a class="nav-drop-all" href="/' . $kind . '\.html">All ' . $kind . ' \x{2192}</a>\n((?:[ \t]*<a href="/lib/[a-z0-9-]+\.html">[a-z0-9-]+</a>\n)*)~u',
            static function (array $m) use ($kind, $slugs): string {
                if ($m[2] === '') {
                    return $m[0];
                }
                return $m[1] . '<a class="nav-drop-all" href="/' . $kind . '.html">All ' . $kind . ' →</a>' . "\n"
                    . nav_link_block($slugs, $m[1]) . "\n";
            },
            $html
        ) ?? $html;
    }
    return $html;
}

function build_new_card(string $dataDir, string $slug): string
{
    $json = json_decode((string) @file_get_contents($dataDir . '/' . $slug . '.json'), true);
    if (!is_array($json)) {
        throw new RuntimeException("cards region patch: missing docs/_data/{$slug}.json");
    }
    $title = htmlspecialchars((string) ($json['displayName'] ?? $slug), ENT_QUOTES);
    $summary = htmlspecialchars((string) ($json['ogDescription'] ?? ($json['description'] ?? $slug)), ENT_QUOTES);
    return "            <div class=\"lib-card\">\n"
        . "                <div class=\"lib-icon-row\">\n"
        . "                    <img class=\"lib-icon\" src=\"img/icons/{$slug}.png\" alt=\"\" aria-hidden=\"true\">\n"
        . "                    <h3><a class=\"lib-card-title\" href=\"lib/{$slug}.html\">{$title}</a></h3>\n"
        . "                    <a class=\"lib-github\" href=\"https://github.com/sugarcraft/{$slug}\" target=\"_blank\" rel=\"noopener\">GitHub →</a>\n"
        . "                </div>\n"
        . "                <p class=\"summary\">{$summary}</p>\n"
        . "            </div>";
}

/**
 * Rebuilds the marker-delimited card region on a catalogue page: existing
 * hand-written card blocks are preserved verbatim (keyed by their card-title
 * href slug), reordered to the derived list, and slugs without a committed
 * card get an icon-row-only card built from docs/_data (the sugar-pty
 * precedent: non-visual libs ship no preview gif).
 */
function patch_card_region(string $html, string $dataDir, array $ordered): string
{
    $startTok = "<!--cards:start-->\n";
    $endTok = "<!--cards:end-->";
    $start = strpos($html, $startTok);
    $end = $start === false ? false : strpos($html, $endTok, $start);
    if ($start === false || $end === false) {
        return $html;
    }
    $bodyFrom = $start + strlen($startTok);
    $body = substr($html, $bodyFrom, $end - $bodyFrom);
    if (preg_match_all('~^ {12}<div class="lib-card">.*?^ {12}</div>~ms', $body, $m)) {
        $blocks = [];
        foreach ($m[0] as $block) {
            $block = rtrim($block, "\r\n");
            if (preg_match('~<a class="lib-card-title" href="lib/([a-z0-9-]+)\.html"~', $block, $mm)) {
                $blocks[$mm[1]] = $block;
            }
        }
        $out = [];
        foreach ($ordered as $slug) {
            $out[] = $blocks[$slug] ?? build_new_card($dataDir, $slug);
        }
        return substr($html, 0, $bodyFrom) . "\n" . implode("\n\n", $out) . "\n" . substr($html, $end);
    }
    return $html;
}

/**
 * Close the docs-body wrapper immediately before the body's own closing of
 * the template's container and section.
 *
 * Hand-written bodies may continue with fully self-balanced sections after
 * that point, so the wrapper cannot simply close before the last tag run of
 * the content: it must close before the run that precedes the FIRST
 * </section> unmatched by any body-opened <section> (the template section's
 * closer). Emitted anywhere later, the wrapper div is still open when that
 * closer arrives and libxml reports "Opening and ending tag mismatch:
 * section and div" on the page. Fails loud when a body deviates from the
 * closed-container-then-closed-section shape every real body uses rather
 * than silently shipping a mismatched page.
 */
function wrap_docs_body(string $content, string $slug): string
{
    if (preg_match_all('~<section\b|</section>~', $content, $sections, PREG_OFFSET_CAPTURE) === false || $sections[0] === []) {
        throw new RuntimeException("Body for {$slug} never closes the template section; the docs-body wrapper cannot be placed.");
    }

    $depth = 0;
    $templateClose = -1;
    foreach ($sections[0] as $section) {
        if (str_starts_with((string) $section[0], '</')) {
            if ($depth === 0) {
                $templateClose = (int) $section[1];
                break;
            }
            $depth--;
        } else {
            $depth++;
        }
    }

    $prefix = substr($content, 0, $templateClose);
    if ($templateClose < 1 || preg_match('~\s*(?:</div>\s*)+$~', $prefix, $closerRun, PREG_OFFSET_CAPTURE) !== 1) {
        throw new RuntimeException("Body for {$slug} does not close the template container div before its section; the docs-body wrapper cannot be placed.");
    }

    $start = (int) $closerRun[0][1];
    return rtrim(substr($prefix, 0, $start)) . "\n    </div>" . substr($prefix, $start) . substr($content, $templateClose);
}

function build_prefix(string $slug, string $title, string $desc, string $ogTitle, string $ogDesc): string
{
    $lists = catalog_lists();
    $sugarNav = nav_link_block($lists[0], '                            ');
    $candyNav = nav_link_block($lists[1], '                            ');

    return <<<HTML
        <!doctype html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{$title}</title>
        <meta name="description" content="{$desc}">
        <meta property="og:title" content="{$ogTitle}">
        <meta property="og:description" content="{$ogDesc}">
        <meta property="og:image" content="https://sugarcraft.github.io/img/icons/{$slug}.png">
        <link rel="canonical" href="https://sugarcraft.github.io/lib/{$slug}.html">
        <meta property="og:type" content="website">
        <meta property="og:url" content="https://sugarcraft.github.io/lib/{$slug}.html">
        <meta name="twitter:card" content="summary_large_image">
        <link rel="icon" type="image/svg+xml" href="../img/favicon.svg">
        <link rel="icon" type="image/png" href="../img/icons/{$slug}.png">
        <link rel="stylesheet" href="../css/style.css">
            <link rel="stylesheet" href="../css/search.css">
        <script>document.documentElement.className += " js";</script>
        </head>
        <body>

        <a class="skip-link" href="#main">Skip to main content</a>

        <!--nav:start-->
        <nav class="nav" aria-label="Main navigation"><div class="nav-inner">
            <a class="brand" href="/"><span class="logo-mark" aria-label="SugarCraft logo"></span>SugarCraft</a>
            <div class="nav-links">
                <button id="search-trigger" class="search-trigger" type="button" aria-haspopup="dialog">
                    <svg class="search-trigger-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                    <span>Search</span>
                </button>
                <ul class="nav-items">
                    <li class="nav-item"><a href="/">Home</a></li>
                    <li class="nav-item">
                        <button class="nav-drop-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="nav-libraries">Libraries <span class="nav-caret" aria-hidden="true">▾</span></button>
                        <div id="nav-libraries" class="nav-drop nav-drop-wide">
                            <a class="nav-drop-all" href="/libraries.html">All libraries →</a>
                            {$sugarNav}
                        </div>
                    </li>
                    <li class="nav-item">
                        <button class="nav-drop-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="nav-apps">Apps <span class="nav-caret" aria-hidden="true">▾</span></button>
                        <div id="nav-apps" class="nav-drop nav-drop-wide">
                            <a class="nav-drop-all" href="/apps.html">All apps →</a>
                            {$candyNav}
                        </div>
                    </li>
                    <li class="nav-item nav-item-drop-right">
                        <button class="nav-drop-toggle" type="button" aria-haspopup="true" aria-expanded="false" aria-controls="nav-docs">Docs <span class="nav-caret" aria-hidden="true">▾</span></button>
                        <div id="nav-docs" class="nav-drop">
                            <a href="/#architecture">Architecture</a>
                            <a href="/#quickstart">Quickstart</a>
                            <a href="/compare.html">Compare</a>
                            <a href="/GETTING-STARTED.html">Getting Started</a>
                            <a href="/GLOSSARY.html">Glossary</a>
                            <a href="/KEYMAPS.html">Keymaps</a>
                            <a href="/cookbook/index.html">Cookbook</a>
                            <a href="/lib/candy-code.html">candy-code</a>
                        </div>
                    </li>
                    <li class="nav-item"><a href="/#demos">Demos</a></li>
                    <li class="nav-item"><a href="https://github.com/sugarcraft" class="btn btn-ghost">GitHub <span aria-hidden="true">→</span></a></li>
                </ul>
            </div>
        </div></nav>
        <!--nav:end-->

        <main id="main">
        HTML;
}

function build_footer(string $slug, string $php): string
{
    return <<<HTML
        <footer class="footer">
            <div class="container">
                <div><span class="logo-mark"></span> <strong>SugarCraft</strong> · MIT-licensed · PHP {$php}</div>
                <div>
                    <a href="https://github.com/sugarcraft">GitHub</a> ·
                    <a href="https://packagist.org/packages/sugarcraft/{$slug}">Packagist</a> ·
                    <a href="https://www.interserver.net/">InterServer</a> ·
                    <a href="https://github.com/detain/sugarcraft/blob/master/CONTRIBUTING.md">Contributing</a> ·
                    <a href="https://github.com/sugarcraft/{$slug}/issues">Issues</a>
                </div>
            </div>
        </footer>
        HTML;
}

function search_tail(): string
{
    return <<<'HTML'
        <script src="../js/main.js"></script>
        <div id="search-modal" class="search-modal" role="dialog" aria-modal="true" aria-label="Search libraries and apps" aria-hidden="true">
            <div class="search-backdrop"></div>
            <div class="search-dialog">
                <div class="search-input-wrap">
                    <svg class="search-icon" aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
                    <input type="search" id="search-input" class="search-input" placeholder="Search libraries and apps..." autocomplete="off" role="combobox" aria-expanded="false" aria-controls="search-results" aria-autocomplete="list" aria-label="Search libraries and apps">
                    <kbd class="search-kbd">esc</kbd>
                </div>
                <ul id="search-results" class="search-results" role="listbox" aria-label="Search results"></ul>
                <div class="search-footer">
                    <span><kbd>↑</kbd><kbd>↓</kbd> navigate</span>
                    <span><kbd>↵</kbd> open</span>
                    <span><kbd>esc</kbd> close</span>
                </div>
            </div>
        </div>
        <script src="../js/search.js" defer></script>
        <script src="../js/nav.js" defer></script>
        </body>
        </html>
        HTML;
}


/**
 * Guarantee the search affordance's visible half on every assembled page.
 *
 * The modal DOM and the search.js include already live in search_tail(); the
 * trigger button was the missing third. Detection is presence of the element
 * id, so the pass is idempotent and it also covers prefixes that arrive
 * through prefixOverride — an overridden nav without a button gains exactly
 * one, an overridden nav that already carries one is untouched. Pages with no
 * shared nav at all (redirect stubs) are never passed through here.
 */
function guarantee_search_trigger(string $page): string
{
    if (str_contains($page, 'id="search-trigger"')) {
        return $page;
    }
    $anchor = '<div class="nav-links">';
    $pos    = strpos($page, $anchor);
    if ($pos === false) {
        return $page;
    }

    return substr_replace($page, $anchor . "\n        " . SEARCH_TRIGGER_BUTTON, $pos, strlen($anchor));
}

/**
 * Guarantee that every demo-GIF <img> on the assembled page carries exactly
 * one onerror attribute.
 *
 * WHY INJECTION-SIDE AND IDEMPOTENT: the 62 hand-authored bodies under
 * docs/_data are the content source of truth and stay untouched; the guard is
 * the generator, not a fleet-wide _data edit. Detection is PER TAG — any
 * existing onerror= attribute (not merely the canonical string) satisfies the
 * rule, so sugar-dashboard's 140 hand-authored crutches pass through
 * byte-identical instead of doubling. A tag qualifies as a demo GIF when its
 * src path (query and fragment stripped, case-insensitively) ends in .gif —
 * the two "gif" near-misses in shared chrome (the candy-gifview icon PNG and
 * its Codecov SVG badge) cannot false-fire because neither src ends in .gif.
 */
function guarantee_demo_gif_onerror(string $html): string
{
    $guaranteed = preg_replace_callback(
        '~<img\b[^>]*>~i',
        static function (array $m): string {
            if (preg_match('~\bsrc="([^"]*)"~i', $m[0], $src) !== 1) {
                return $m[0];
            }
            $path = strtolower((string) (preg_split('/[?#]/', $src[1], 2)[0] ?? ''));
            if (!str_ends_with($path, '.gif') || preg_match('~\bonerror\s*=~i', $m[0]) === 1) {
                return $m[0];
            }
            $close = str_ends_with($m[0], '/>') ? '/>' : '>';

            return substr($m[0], 0, -strlen($close)) . ' ' . DEMO_GIF_ONERROR . $close;
        },
        $html
    );

    return (string) $guaranteed;
}

// ---------------------------------------------------------------------------
// Normalizations
// ---------------------------------------------------------------------------

/**
 * RT-34 (repo-tooling-037): the tag/attribute deny-list for every UNTRUSTED
 * HTML fragment this script embeds. The `docs/_data/<slug>.body.html` store
 * (and, on the narrative pages, the markdown converter's raw-HTML
 * passthrough) reach https://sugarcraft.github.io verbatim, so anyone who can
 * open a merged PR against those sources can otherwise plant script there —
 * no auth and no cookies on the target, but a fully trusted origin: phishing,
 * brand damage, drive-by. Parse-don't-validate at the render boundary: find
 * the residue, refuse the build, name it. The copies of this body across
 * gen-docs.php, gen-doc-pages.php and check-docs-assets.php are token-pinned
 * against each other by tools/tests/HtmlResidueDriftTest.php — the three
 * enforcement points cannot drift apart, and the committed corpus is
 * re-checked retroactively rather than assumed clean.
 *
 * @return list<string> human-readable findings; [] means the fragment is clean
 */
function html_residue_problems(string $html): array
{
    $problems = [];
    // The repo's own canonical demo-GIF crutch (gen-docs.php's
    // DEMO_GIF_ONERROR, demanded by check-docs-assets' crutch leg) is the ONE
    // allow-listed attribute, and ONLY as the exact full literal — anything
    // merely shaped like an onerror= stays residue.
    $html = str_replace('onerror="this.parentElement.style.display=\'none\'"', 'ALLOWED_DEMO_CRUTCH', $html);
    if (preg_match_all('/<\s*(script|iframe|object|embed|form|base)\b/i', $html, $tags) === 1) {
        foreach (array_values(array_unique($tags[1])) as $tag) {
            $problems[] = 'disallowed tag <' . strtolower($tag) . '>';
        }
    }
    if (preg_match_all('/<\s*meta[^>]*http-equiv/is', $html) === 1) {
        $problems[] = 'disallowed meta http-equiv channel';
    }
    if (preg_match_all('/<[a-zA-Z][^>]*\son[a-zA-Z:]+\s*=/is', $html, $attrs) === 1) {
        foreach ($attrs[0] as $fragment) {
            if (preg_match('/\s(on[a-zA-Z:]+)\s*=/i', $fragment, $one) === 1) {
                $problems[] = 'event handler attribute ' . strtolower($one[1]);
            }
        }
    }
    if (preg_match_all('/(href|src|action|xlink:href)\s*=\s*([\'"]?)\s*(javascript|vbscript)\s*:/i', $html, $urls) === 1) {
        foreach (array_values(array_unique($urls[3])) as $scheme) {
            $problems[] = 'scriptable URL scheme ' . strtolower($scheme) . ':';
        }
    }
    if (preg_match_all('/(href|src|action|xlink:href)\s*=\s*([\'"]?)\s*data\s*:\s*text\s*\/\s*html/is', $html) === 1) {
        $problems[] = 'scriptable URL scheme data:text/html';
    }

    return array_values(array_unique($problems));
}

/**
 * Rewrite this repo's own tree/main + blob/main deep links to /master (the
 * sugarcraft/* mirrors default to master). Scoped to github.com/sugarcraft/<slug>
 * so upstream links (e.g. charmbracelet/x/tree/main/ansi, whose default IS main)
 * are left untouched.
 */
function normalize_self_links(string $s): string
{
    return preg_replace(
        '#(https://github\.com/sugarcraft/' . SLUG_RE . '/)(tree|blob)/main/#',
        '${1}${2}/master/',
        $s
    );
}

/**
 * Normalize every "port of" accent chip's link text to owner/repo form derived
 * from its URL, so bare labels (harmonica, TakaTime, x/ansi) become
 * charmbracelet/harmonica, Rtarun3606k/TakaTime, charmbracelet/x/ansi. Special
 * accent chips (pioneering, extracted-from, façade, …) carry no "port of <a>"
 * and are left verbatim.
 */
function normalize_port_label(string $meta): string
{
    return preg_replace_callback(
        '#(<span class="tag-chip accent">port of <a href=")([^"]+)(" style="color: inherit;">)([^<]*)(</a>)#',
        static function (array $m): string {
            $label = preg_replace('#^https?://github\.com/#', '', $m[2]);
            $label = preg_replace('#/(tree|blob)/[^/]+/?#', '/', (string) $label);
            $label = trim((string) $label, '/');
            return $m[1] . $m[2] . $m[3] . $label . $m[5];
        },
        $meta
    ) ?? $meta;
}

// ---------------------------------------------------------------------------
// Catalogue pages count patch (index.html + libraries.html + apps.html)
// ---------------------------------------------------------------------------

/**
 * docs-002 (docs-STEP-02): the index.html nav region (between the nav markers)
 * after the same count + catalogue-list derivations the shapes loop applies.
 * Cached for the whole run; '' when the page carries no markers, so fixture
 * trees with minimal chrome keep byte-identical no-op replication.
 */
function index_nav_region(string $index, int $nLib, int $nApp, array $navLib, array $navApp): string
{
    static $region = null;
    if ($region !== null) {
        return $region;
    }
    if (!is_file($index)) {
        return $region = '';
    }
    $current = (string) file_get_contents($index);
    if (!str_contains($current, '<!--nav:start-->')) {
        return $region = '';
    }
    $patched = patch_index_counts($current, $nLib, $nApp);
    $patched = patch_nav_dropdowns($patched, $navLib, $navApp);
    if (!preg_match('/<!--nav:start-->.*?<!--nav:end-->/s', $patched, $m)) {
        return $region = '';
    }

    return $region = $m[0];
}

/**
 * Replace the between-markers nav region with $region. No-op when the region
 * is empty or the page does not carry exactly one marker pair.
 */
function replicate_nav_region(string $html, string $region): string
{
    if ($region === '' || substr_count($html, '<!--nav:start-->') !== 1 || substr_count($html, '<!--nav:end-->') !== 1) {
        return $html;
    }

    return preg_replace_callback(
        '/<!--nav:start-->.*?<!--nav:end-->/s',
        static fn (array $m): string => $region,
        $html,
        1
    );
}

/**
 * Rewrite every library/app COUNT token on one catalogue page from the computed
 * $nLib/$nApp so the page can never drift from the authoritative MATCHUPS
 * split. The generator is the single owner of these numbers.
 *
 * Every replacement matches the count POSITION (surrounding literal text), not
 * the current value, so this is idempotent — a second pass produces byte-for-byte
 * the same output, which is what makes --check a reliable drift guard. Both the
 * numeral forms (meta description, og:description, JSON-LD, the .stat spans, the
 * "(N packages)" totals) and the spelled-out forms (hero prose, the two section
 * <h2> headings) are driven from the same counts.
 *
 * RT-14 (016): "a regex whose shape a page does not carry is a no-op" is also
 * how a SILENT LOSS hid — once a hand-retyped sentence stopped a count token
 * matching, the token simply stopped being owned while --check kept passing.
 * The caller declares which shapes each page MUST carry ($required); every
 * application now reports its replacement count, and a required shape that
 * matched nothing comes back in &$zeroHits (the caller reddens it in --check,
 * advises it in generate).
 *
 * (REDS11 closeout 2026-12-16: this block had been stranded above
 * index_nav_region() by a docs-002 insertion — PHP attaches only the last
 * doc-comment of a run, so it documented nothing until moved back here.)
 *
 * @param list<string> $required
 * @param-out list<string> $zeroHits
 */
function patch_index_counts(string $html, int $nLib, int $nApp, array $required = [], ?array &$zeroHits = null): string
{
    $nTotal = $nLib + $nApp;
    $wLib   = number_to_words($nLib);
    $wApp   = number_to_words($nApp);
    $wTotal = number_to_words($nTotal);

    $shapes = [
        // Numeral "<lib> libraries and <app> apps" — meta description, og:description, JSON-LD.
        'numerals-libraries-and-apps' => ['#\d+( libraries and )\d+( apps)#', $nLib . '${1}' . $nApp . '${2}'],
        // Numeral "(<total> packages)" total — meta description + JSON-LD.
        'numeral-packages-total' => ['#\(\d+ packages\)#', '(' . $nTotal . ' packages)'],
        // Hero prose, spelled out — interior whitespace groups preserved verbatim
        // (string backreferences are exactly what the old callback returned).
        'hero-prose-spelled-out' => [
            '#(TUI ecosystem — )[a-z-]+(\s+libraries and )[a-z-]+( apps \()[a-z-]+( packages total\))#',
            '$1' . $wLib . '$2' . $wApp . '$3' . $wTotal . '$4',
        ],
        // Hero .stat numerals.
        'stat-libraries' => ['#(<span class="num">)\d+(</span><span class="label">libraries</span>)#', '${1}' . $nLib . '${2}'],
        'stat-apps' => ['#(<span class="num">)\d+(</span><span class="label">apps</span>)#', '${1}' . $nApp . '${2}'],
        // Section headings, spelled out + capitalized.
        'h2-libraries' => ['#<h2>[A-Z][a-z-]+( libraries, one ecosystem\.</h2>)#', '<h2>' . ucfirst($wLib) . '${1}'],
        'h2-apps' => ['#<h2>[A-Z][a-z-]+( apps built on the stack\.</h2>)#', '<h2>' . ucfirst($wApp) . '${1}'],
    ];

    $missed = [];
    foreach ($shapes as $name => [$pattern, $replacement]) {
        $count = 0;
        $result = preg_replace($pattern, $replacement, $html, -1, $count);
        $html = $result ?? $html;
        if ($count === 0) {
            $missed[] = $name;
        }
    }

    $zeroHits = array_values(array_intersect($required, $missed));

    return $html;
}

/**
 * Spell out an integer 0-999 in lowercase English (hyphenated, e.g. 39 →
 * "thirty-nine"). Used for the homepage's prose/heading count tokens; ucfirst()
 * capitalizes where a heading needs it. Falls back to the decimal string outside
 * the covered range (site counts stay far below 1,000).
 */
function number_to_words(int $n): string
{
    if ($n < 0 || $n > 999) {
        return (string) $n;
    }
    $ones = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
        'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen',
        'seventeen', 'eighteen', 'nineteen',
    ];
    $tens = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];
    if ($n < 20) {
        return $ones[$n];
    }
    if ($n < 100) {
        $t = $tens[intdiv($n, 10)];
        $o = $n % 10;
        return $o === 0 ? $t : $t . '-' . $ones[$o];
    }
    $h = $ones[intdiv($n, 100)] . ' hundred';
    $r = $n % 100;
    return $r === 0 ? $h : $h . ' ' . number_to_words($r);
}

// ---------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------

/**
 * Strip per-line leading whitespace so two markup blocks can be compared for
 * content equality regardless of indentation quirks.
 */
function strip_indent(string $s): string
{
    return preg_replace('/^[ \t]+/m', '', $s) ?? $s;
}

/**
 * @return list<string>
 */
function data_slugs(string $dataDir): array
{
    $files = glob("$dataDir/*.json") ?: [];
    $slugs = array_map(static fn ($f) => basename($f, '.json'), $files);
    sort($slugs);
    return $slugs;
}

/**
 * Build docs/js/search-index.json — the search widget's data. Derived from the
 * same docs/_data store the pages are generated from, one compact object per
 * line: {name, slug, category, description, url}. Field names are search.js's
 * contract. Slugs without a MATCHUPS row are skipped, exactly as in the page
 * loop (they render no page, so they must not appear in search).
 *
 * The rendered narrative pages in DOC_SEARCH_PAGES join after the packages.
 * They have no _data row, so each field is parsed back out of the committed
 * page itself — the same fields the _data-backed entries read (displayName /
 * ogDescription), in the same priority. A page that is not in this tree is
 * skipped rather than failed, so fixture roots that carry only _data keep
 * working; in the real tree the pages always exist and --check pins the index
 * to their bytes.
 *
 * @param list<string> $slugs
 * @param array<string, string> $types
 */
function build_search_index(array $slugs, array $types, string $dataDir, string $docs): string
{
    $entries = [];
    foreach ($slugs as $slug) {
        if (!isset($types[$slug])) {
            continue;
        }
        $meta = readJsonData("$dataDir/$slug.json");
        $entries[] = [
            'name'        => (string) ($meta['displayName'] ?? $meta['title'] ?? $slug),
            'slug'        => $slug,
            'category'    => $types[$slug],
            'description' => (string) ($meta['ogDescription'] ?? $meta['tagline'] ?? $meta['description'] ?? ''),
            'url'         => "lib/$slug.html",
        ];
    }

    foreach (DOC_SEARCH_PAGES as $page) {
        if (!is_file("$docs/$page")) {
            continue;
        }
        $html = (string) file_get_contents("$docs/$page");
        $entries[] = [
            'name'        => doc_page_title($html, $page),
            'slug'        => doc_page_slug($page),
            'category'    => 'docs',
            'description' => doc_page_description($html, $page),
            'url'         => $page,
        ];
    }

    $lines = [];
    foreach ($entries as $entry) {
        $lines[] = '  ' . json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    return "[\n" . implode(",\n", $lines) . "\n]\n";
}

/**
 * The visible heading of a rendered narrative page: its first <h1>, with the
 * heading-permalink anchor (which contributes only the literal "#") and any
 * other markup removed. The S9 permalink lands its id on the anchor, not the
 * h1, so this text is exactly what a reader sees as the page title.
 */
function doc_page_title(string $html, string $page): string
{
    if (preg_match('~<h1\b[^>]*>(.*?)</h1>~s', $html, $m) !== 1) {
        fwrite(STDERR, "tools/gen-docs.php: docs/$page carries no <h1> to index\n");
        exit(2);
    }
    $text = preg_replace('~<a\b[^>]*>.*?</a>~s', '', $m[1]) ?? '';
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string) preg_replace('~\s+~u', ' ', $text));
    if ($text === '') {
        fwrite(STDERR, "tools/gen-docs.php: docs/$page has an empty <h1> to index\n");
        exit(2);
    }

    return $text;
}

/**
 * The index slug for a docs-relative page path: lowercased basename without
 * .html, except directory indexes, which take their directory's name
 * (cookbook/index.html → "cookbook").
 */
function doc_page_slug(string $page): string
{
    $name = strtolower(basename($page, '.html'));

    return $name === 'index' ? strtolower(basename(dirname($page))) : $name;
}

/**
 * The snippet of a rendered narrative page: its own og:description meta —
 * the same field _data-backed entries prefer.
 */
function doc_page_description(string $html, string $page): string
{
    if (preg_match('~<meta\s+property="og:description"\s+content="([^"]*)"~i', $html, $m) !== 1) {
        fwrite(STDERR, "tools/gen-docs.php: docs/$page carries no og:description to index\n");
        exit(2);
    }

    return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * RT-40: the repo contract for corrupt committed data is exit 2 naming the
 * path — a bare JSON_THROW_ON_ERROR turned a broken data file into a 255 with
 * a stack trace, off-contract for callers (CI legs and sibling tools) that
 * key on clean rc codes.
 */
function readJsonData(string $path): array
{
    try {
        $decoded = json_decode((string) @file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        fwrite(STDERR, "gen-docs: unreadable JSON data file {$path}: {$e->getMessage()}\n");
        exit(2);
    }
    if (!is_array($decoded)) {
        fwrite(STDERR, "gen-docs: {$path} must contain a JSON object or array\n");
        exit(2);
    }

    return $decoded;
}
