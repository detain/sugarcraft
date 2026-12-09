<?php

declare(strict_types=1);

/**
 * tools/build-phar.php — builds the single-file candy-minesweeper PHAR.
 *
 * Ported from candy-top/tools/build-phar.php (itself the version-stamp program from
 * candy-code): the guard structure, refusal wording shape, stamp fields, and
 * stub law are the reference. candy-minesweeper ships no self-update verb, so this is
 * the packaging half only.
 *
 * Run it as:
 *   php -d phar.readonly=0 tools/build-phar.php [--out=dist/candy-minesweeper.phar] [--gz]
 *
 * `-d phar.readonly=0` is BUILD-ONLY, never a runtime requirement: the app
 * never mutates its own archive, so the shipped php.ini default of On is
 * exactly right for users.
 *
 * REPRODUCIBILITY OF THE STAMP: `metadata['built_at']` honors
 * SOURCE_DATE_EPOCH when the environment exports one (a release workflow can
 * pin it to the tag's commit date; the stamp is then that instant in UTC and
 * rebuilds agree byte-wise on this field). Unset, the wall clock answers. The
 * version stamp itself is read back at runtime by the vendored
 * `SugarCraft\Releases\PharVersion` — the lesson measured on candy-code's
 * real builds: the frozen vendor/ inside the artifact makes Composer's InstalledVersions
 * report the build root's dev guess, so a stamp NOTHING consumes means
 * `--version` lies. PharBuildScriptTest pins the stamp field and its reader
 * agree, and every stamp — explicit or derived — is refused here unless
 * PharVersion::isStampable() for the candy-minesweeper/ tag family accepts it.
 *
 * WHY THE BUILD MUST RUN FROM A CLEAN PUBLISHED VENDOR
 * ====================================================
 * This is a monorepo, and `scripts/refresh-deps.php --mode=linked` swaps
 * `vendor/sugarcraft/*` for SYMLINKS into the working tree. A phar built in
 * that state would follow the links and freeze the CURRENT WORKING-TREE CODE
 * — including uncommitted files — into the artifact, silently diverging from
 * the tag it claims to ship. The refusal below is mechanical (no symlink
 * inside any packaged tree), not advisory. The honest build state is
 * `composer install --no-dev --prefer-dist` in a clean checkout.
 *
 * `--no-dev` is what keeps phpunit et al. OUT of the artifact; a vendor/
 * that still carries dev packages is not refused (bloat, not poison), but
 * the summary line reports it.
 *
 * THE FAIL-CLOSED INTEGRITY PREFLIGHT (GUARD 2)
 * =============================================
 * A vendor-shape check alone is not enough: a DIRTY source tree with a
 * PUBLISHED vendor freezes uncommitted working-tree code into the artifact
 * while the metadata commit stamp names a state that does not contain it —
 * disclosure is not refusal. The build therefore stops, by default, when the
 * source tree does not match its commit: `git status --porcelain` must be
 * empty and HEAD must sit on a named branch. A checkout whose integrity git
 * cannot answer for (no repository, git missing, git erroring) is refused the
 * same way — the door fails CLOSED, never open on a read failure.
 *
 * `--vendor=monorepo` is the deliberate dev escape hatch for building inside
 * this repository between commits: it skips ONLY the integrity preflight (the
 * symlink guard below still stands — freezing SIBLING working trees remains
 * poison), prints a loud notice on stderr, and must never produce a published
 * artifact.
 *
 * WHAT IS PACKAGED, and why the entry point is special
 * ====================================================
 * The archive root mirrors the package root (bin/, src/, lang/, vendor/, LICENSE) so the binary's
 * autoload guard resolves inside the archive with no composer-mode change,
 * and so every `__DIR__`-relative DATA read keeps the layout it was written
 * against: the shipped locales are the app's only `__DIR__`-relative data site (`Lang::DIR = __DIR__ . '/../lang'`), and the shared sugar-core i18n loader reads them with `is_file()` + `require` — both stream-wrapper-safe, so translations keep working from inside the archive. `src/` carries no `glob()`.
 *
 * The STUB is the source of bin/candy-minesweeper itself, byte-for-byte, with
 * `__HALT_COMPILER();` appended — not a generated `require
 * 'phar://.../bin/candy-minesweeper'` one-liner. That is load-bearing: PHP refuses
 * `phar://` URLs as a main script ("Could not open input file", measured on
 * candy-code's first real build). As stub, `__FILE__` is the archive's real
 * path — and Phar::running() answers '' in the stub context (measured), so
 * the guard's phar candidate is `'phar://' . __FILE__`, which finds
 * `vendor/autoload.php` inside the archive.
 */

$package = dirname(__DIR__);
$outArg = $package . '/dist/candy-minesweeper.phar';
$gz = false;
$version = null;
$vendorMode = 'published';
$listOnly = false;

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--list-files') {
        $listOnly = true;
        continue;
    }
    if ($arg === '--gz') {
        $gz = true;
        continue;
    }
    if (str_starts_with($arg, '--out=')) {
        $outArg = substr($arg, 6);
        continue;
    }
    if (str_starts_with($arg, '--version=')) {
        $version = substr($arg, 10);
        continue;
    }
    if (str_starts_with($arg, '--vendor=')) {
        $candidate = substr($arg, 9);
        if ($candidate !== 'published' && $candidate !== 'monorepo') {
            fwrite(STDERR, "build-phar: --vendor={$candidate} is not a mode (expected published or monorepo).\n");
            exit(2);
        }
        $vendorMode = $candidate;
        continue;
    }
    fwrite(STDERR, "build-phar: unrecognized option {$arg} (usage: php -d phar.readonly=0 tools/build-phar.php [--out=PATH] [--gz] [--version=X] [--vendor=published|monorepo])\n");
    exit(2);
}

// Grammar gate: the shared consumer class decides what is stampable. An
// explicit --version= is refused BEFORE any build work, checked against the
// runtime reader's own rule — the builder runs pre-autoload, so require the
// single pure file from the vendored package (it has no dependencies beyond
// its sibling Version.php, which it never touches on this path).
$assertStampable = static function (string $stamp, string $how) use ($package): void {
    $pharVersion = $package . '/vendor/sugarcraft/sugar-releases/src/PharVersion.php';

    if (!is_file($pharVersion)) {
        fwrite(STDERR, "build-phar: cannot validate the version stamp — vendor/sugarcraft/sugar-releases/src/PharVersion.php is missing (run composer install first; refusing to bake an unchecked artifact)\n");
        exit(2);
    }

    require_once $pharVersion;

    if (!\SugarCraft\Releases\PharVersion::isStampable('candy-minesweeper/', $stamp)) {
        fwrite(STDERR, "build-phar: {$how} version stamp '{$stamp}' is not consumable by PharVersion::normalizeStamp() (want a candy-minesweeper/vX.Y.Z tag, a bare X.Y.Z, or a dev-<hex>/dev-build identity) — refusing to bake a lying artifact\n");
        exit(2);
    }
};

if ($version !== null) {
    $assertStampable($version, 'explicit');
}

// Guard 1: the build needs to WRITE an archive; the runtime never does.
if (ini_get('phar.readonly') !== '' && filter_var(ini_get('phar.readonly'), FILTER_VALIDATE_BOOLEAN)) {
    fwrite(STDERR, "build-phar: phar.readonly is On; run the build as `php -d phar.readonly=0 tools/build-phar.php` (this flag is never a runtime setting).\n");
    exit(2);
}

// Guard 2 (the integrity preflight): the archive may only ship what its
// commit stamp claims. Every git question is asked with 2>&1 so a failing
// git reads as an unverifiable tree — refused, not waved through.
if ($vendorMode === 'published') {
    $headRef = trim((string) @shell_exec('git -C ' . escapeshellarg($package) . ' rev-parse --abbrev-ref HEAD 2>&1'));
    $porcelain = (string) @shell_exec('git -C ' . escapeshellarg($package) . ' status --porcelain 2>&1');
    if ($headRef === '' || str_contains($headRef, 'fatal:') || str_contains($porcelain, 'fatal:')) {
        fwrite(STDERR, "build-phar: refusing to build — the source tree's integrity cannot be verified with git (no repository, git unavailable, or git refused to answer). Commit the tree, or pass --vendor=monorepo to build from working-tree state deliberately (dev-only; never for a published artifact).\n");
        exit(2);
    }
    if ($headRef === 'HEAD') {
        fwrite(STDERR, "build-phar: refusing to build from a detached HEAD — the artifact could not be attributed to a named ref. Attach the checkout (git checkout -B build HEAD), or pass --vendor=monorepo (dev-only).\n");
        exit(2);
    }
    $dirty = array_values(array_filter(explode("\n", $porcelain), static fn (string $line): bool => $line !== ''));
    if ($dirty !== []) {
        fwrite(STDERR, sprintf(
            "build-phar: refusing to build from a dirty source tree — %d path(s) differ from branch %s. Uncommitted code would freeze into the artifact while its commit stamp names a state that does not contain it. Commit or revert, or pass --vendor=monorepo to build from working-tree state deliberately (dev-only; never for a published artifact).\n",
            count($dirty),
            $headRef,
        ));
        exit(2);
    }
} else {
    fwrite(STDERR, "build-phar: --vendor=monorepo given — INTEGRITY PREFLIGHT DISABLED. This artifact is built from the WORKING TREE, uncommitted edits included. Development use only; it must never be published.\n");
}

// Guard 3: the packaged vendor must exist and be a published install.
if (!is_file($package . '/vendor/autoload.php')) {
    fwrite(STDERR, "build-phar: {$package}/vendor/autoload.php is missing — run `composer install --no-dev --prefer-dist` in candy-minesweeper/ first.\n");
    exit(2);
}

/** Roots packaged at the archive, verbatim. Everything else stays out. */
const INCLUDE_ROOTS = ['bin', 'src', 'lang', 'vendor'];
/** Loose files packaged at the archive root. */
const INCLUDE_FILES = ['LICENSE'];
/** Never shipped, at any depth. */
const EXCLUDE_SEGMENTS = ['.git', '.phpunit.cache', 'node_modules'];
/**
 * Dev-only directory names pruned from INSIDE a vendored package
 * (vendor/<vendor>/<package>/...), never from src/ or the app's own roots:
 * a published install still ships each dependency's own tests, examples and
 * docs, which are dead weight in a frozen archive (CG-43).
 */
const PRUNE_VENDOR_SEGMENTS = ['tests', 'Tests', 'test', 'examples', '.vhs', 'docs', 'doc'];

/**
 * True when $path is vendor dev-weight: a PRUNE_VENDOR_SEGMENTS directory,
 * a phpunit.xml* file, or a top-level *.md file, at depth >= 2 under vendor/
 * (i.e. inside a package). A package's own `src/` subtree is never touched,
 * so a namespaced `Test`/`Tests` source directory survives.
 */
function pruneVendorEntry(string $package, string $path, string $name, bool $isDir): bool
{
    $relative = substr($path, strlen($package) + 1);
    $segments = explode('/', $relative);
    if ($segments[0] !== 'vendor' || count($segments) < 4) {
        return false;
    }
    if (in_array('src', array_slice($segments, 3, -1), true) || ($isDir && $segments[3] === 'src')) {
        return false;
    }
    if ($isDir) {
        return in_array($name, PRUNE_VENDOR_SEGMENTS, true);
    }

    return str_starts_with($name, 'phpunit.xml') || (count($segments) === 4 && str_ends_with($name, '.md'));
}

/**
 * Guard 4 (the poisoning guard): no symlink anywhere in a packaged tree,
 * and no hard-to-see directory escape. scandir does not follow directory
 * symlinks for RECURSION, but it reports them, so every entry is checked; a
 * link inside vendor/sugarcraft is the exact linked-mode fingerprint
 * refresh-deps leaves behind. The walk is scandir-based, not glob-based, per
 * the house law the same artifact must obey at runtime.
 */
$roots = [];
foreach (INCLUDE_ROOTS as $root) {
    $path = $package . '/' . $root;
    if (!is_dir($path)) {
        fwrite(STDERR, "build-phar: expected packaged root {$root}/ is missing.\n");
        exit(2);
    }
    $roots[] = $path;
}

$files = [];
$walk = static function (string $dir) use (&$walk, &$files, $package): void {
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $dir . '/' . $name;
        if (is_link($path)) {
            fwrite(STDERR, "build-phar: refusing to package symlinked tree {$path} — this vendor/ is a LINKED monorepo install; the phar would freeze working-tree code. Rebuild from `composer install --no-dev --prefer-dist` (or `php scripts/refresh-deps.php --mode=published`).\n");
            exit(2);
        }
        if (in_array($name, EXCLUDE_SEGMENTS, true)) {
            continue;
        }
        if (pruneVendorEntry($package, $path, $name, is_dir($path))) {
            continue;
        }
        if (is_dir($path)) {
            $walk($path);
            continue;
        }
        $files[] = $path;
    }
};
foreach ($roots as $root) {
    $walk($root);
}
foreach (INCLUDE_FILES as $loose) {
    if (is_file($package . '/' . $loose)) {
        $files[] = $package . '/' . $loose;
    }
}
sort($files);
if ($listOnly) {
    // Packaging-set inspection for PharBuildScriptTest: the exact walk the
    // archive would contain, without touching git, vendor mode or the disk.
    foreach ($files as $listed) {
        fwrite(STDOUT, ltrim(substr($listed, strlen($package)), '/') . "\n");
    }
    exit(0);
}
fwrite(STDERR, sprintf("build-phar: walk found %d files\n", count($files)));

// Bloat report (not a refusal): dev packages in vendor/ mean the build ran
// `composer install` without --no-dev.
$withDev = is_dir($package . '/vendor/phpunit');

$binSource = file_get_contents($package . '/bin/candy-minesweeper');
if ($binSource === false) {
    fwrite(STDERR, "build-phar: cannot read bin/candy-minesweeper.\n");
    exit(2);
}
if (!str_starts_with($binSource, "#!/usr/bin/env php\n<?php")) {
    // The stub IS this file; the shebang+open-tag shape is what makes the
    // archive directly executable. A respell that breaks the shape must not
    // ship silently — PharBuildScriptTest pins both sides of this check.
    fwrite(STDERR, "build-phar: bin/candy-minesweeper no longer starts with the shebang+<?php stub shape; refusing.\n");
    exit(2);
}

if ($version === null) {
    // Namespace-filtered: this monorepo's tag stream is shared by every lib,
    // so an unfiltered `describe --tags` would stamp some other package's tag
    // onto a candy-minesweeper artifact. No candy-minesweeper tag reachable =>
    // untagged state stamps an honest dev-build identity, which PharVersion
    // reads (the old copy refused it; the shared grammar accepts it).
    $described = @shell_exec('git -C ' . escapeshellarg($package) . ' describe --tags --abbrev=0 --match ' . escapeshellarg('candy-minesweeper/v*') . ' 2>/dev/null');
    $version = is_string($described) && trim($described) !== '' ? trim($described) : 'dev-build';

    // The derived identity passes the same gate as the explicit one: a shared
    // monorepo tag stream can describe something the runtime reader would
    // drop, and a dropped stamp means `--version` printing CURRENT — a lie.
    $assertStampable($version, 'derived');
}
$commit = trim((string) @shell_exec('git -C ' . escapeshellarg($package) . ' rev-parse HEAD 2>/dev/null'));

// Reproducibility: honor SOURCE_DATE_EPOCH so a release workflow can export
// the tag's commit date and get a byte-stable built_at; unset, the wall clock
// answers exactly as before.
$sourceEpoch = getenv('SOURCE_DATE_EPOCH');
$builtAt = preg_match('/^\d+$/', $sourceEpoch === false ? '' : $sourceEpoch) === 1
    ? (new DateTimeImmutable('@' . (int) $sourceEpoch))->setTimezone(new DateTimeZone('UTC'))->format('c')
    : date('c');

@mkdir(dirname($outArg), 0o755, true);
@unlink($outArg);

$phar = new Phar($outArg, 0, 'candy-minesweeper.phar');
$phar->startBuffering();
$added = 0;
$tick  = hrtime(true);
foreach ($files as $file) {
    $phar->addFile($file, ltrim(substr($file, strlen($package)), '/'));
    if (++$added % 1000 === 0) {
        fwrite(STDERR, sprintf("build-phar: added %d/%d (%.1fs)\n", $added, count($files), (hrtime(true) - $tick) / 1e9));
    }
}
fwrite(STDERR, sprintf("build-phar: all %d files buffered (%.1fs); sealing (per-entry signatures + tar write)\n", $added, (hrtime(true) - $tick) / 1e9));
$phar->setMetadata([
    'version'   => $version,
    'built_at'  => $builtAt,
    'commit'    => $commit !== '' ? $commit : null,
    'php_built' => PHP_VERSION,
    'entry'     => 'bin/candy-minesweeper (as stub)',
]);
$phar->setStub($binSource . "\n__HALT_COMPILER();");
$phar->stopBuffering();

if ($gz) {
    if (!extension_loaded('zlib')) {
        fwrite(STDERR, "build-phar: --gz needs ext-zlib at build time (and at RUNTIME to read the archive).\n");
        exit(2);
    }
    $compressed = $phar->compress(\Phar::GZ);
    // compress() answers false when it cannot write or transform the
    // archive (msw-22 / build-phar-068). Dereferencing that fatal'd
    // stopBuffering(), and the old unlink-then-rename then ate the good
    // uncompressed artifact on its way out. Refuse by name instead,
    // leaving the original untouched.
    if (!$compressed instanceof \Phar) {
        fwrite(STDERR, "build-phar: compress(GZ) failed — refusing to touch $outArg (uncompressed artifact kept)\n");
        exit(2);
    }
    $compressed->stopBuffering();
    unset($compressed);
    // compress() writes {$outArg}.gz alongside and leaves the original;
    // rename() overwrites atomically on POSIX, so replacing the original
    // never needs a window where neither artifact exists. If the rename
    // itself fails (Windows dev hosts), the original stays — safe refusal.
    if (!rename($outArg . '.gz', $outArg)) {
        fwrite(STDERR, "build-phar: cannot rename {$outArg}.gz over {$outArg} — uncompressed artifact kept\n");
        exit(2);
    }
}

$bytes = filesize($outArg);
printf(
    "build-phar: %s — %d files, %.1f MB%s%s\n",
    $outArg,
    count($files),
    (($bytes === false ? 0 : $bytes) / 1048576),
    $gz ? ' (GZ)' : '',
    $withDev ? ' [WARNING: vendor/ still carries dev packages; run composer install --no-dev for release artifacts]' : '',
);
printf("build-phar: sha256 %s\n", hash_file('sha256', $outArg));
// The stub carries a shebang; without the executable bit the shipped artifact
// answers `./candy-minesweeper.phar` with EACCES and only `php candy-minesweeper.phar` works
// (measured on candy-code's first real build). Make the direct form the
// honest one.
@chmod($outArg, 0o755);
