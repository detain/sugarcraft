<?php
declare(strict_types=1);

/**
 * Compute the set of libs affected by a change-set and emit the per-job
 * matrices that .github/workflows/ci.yml consumes.
 *
 * Affected = directly-changed libs ∪ transitive closure of dependents (via
 * `require[sugarcraft/*]` only — `require-dev` is intentionally ignored so
 * a test-helper bump in sugar-core does not retest every downstream).
 *
 * Why this exists: the ci.yml matrices were hand-maintained — adding a lib
 * meant editing two lockstep lists. This script auto-discovers libs from
 * the filesystem (every dir with composer.json + phpunit.xml) and prunes
 * to only the libs whose tests can actually be affected by the change.
 *
 * Usage:
 *   php scripts/affected-libs.php --all
 *   php scripts/affected-libs.php --range "$BEFORE..$AFTER"
 *   php scripts/affected-libs.php --files path/a path/b ...
 *   php scripts/affected-libs.php --files-stdin   # newline-separated on stdin
 *
 * Stdout: one JSON object — the keys are annotated inline at the emit
 * site near the bottom of this file (repo-tooling-060: this used to point at a
 * "KEYS below" section that never existed).
 * Stderr: human-readable debug summary.
 */

const ROOT = __DIR__ . '/..';

/** Per-job lib pools (hand-maintained — opt-in for OS-specific runners). */
const WINDOWS_LIBS = [
    'sugar-core', 'sugar-forms', 'sugar-widgets', 'candy-scriptui', 'sugar-markdown', 'sugar-pty', 'candy-git',
];
const MACOS_LIBS = [
    // sugar-pty is held out of the macOS pool. Rationale re-dated
    // 2026-12-21 (sugar-pty-STEP-10): the first half below is why the row
    // exists, the second half is why it still does.
    //
    // A throwaway split-job debug workflow on the historical
    // `debug/macos-candy-pty` branch (since // @rename-keep historical branch name
    // deleted — no workflow artifact survives on master) narrowed the
    // failure mode to: TIOCSWINSZ ioctl returns -1 on macOS arm64 master
    // fds via PHP FFI, independent of slave-anchor / resize-ordering
    // workarounds. Root cause is the variadic-vs-fixed-arg ABI mismatch
    // (real libc ioctl is variadic; arm64 puts variadic args on the stack
    // while fixed args sit in x0-x7), and a variadic FFI cdef cannot
    // close it because PHP FFI doesn't auto-convert FFI\CData arrays for
    // variadic params.
    //
    // The shell-out this note used to PRESCRIBE as "the real fix" has
    // long since shipped, so it is no longer the reason for the row:
    // sugar-pty/src/SizeIoctl.php falls back to `stty(1)` on Darwin in
    // BOTH directions — setSizeViaLibc() landed 2026-05-17 (2afd38fbab,
    // the day after this hold-out was written), getSizeViaLibc() landed
    // 2026-09-03 (b72ce23f70, the same frame mismatch measured in the
    // read direction) — each through a dup()ed FD_CLOEXEC alias
    // (withDupAlias); sugar-pty/src/Posix/PosixPtySystem.php tries
    // openpty(3) first on Darwin.
    //
    // What is still owed is the EVIDENCE, not the code: sugar-pty's own
    // suite has never run on a macos-15 CI cell, so its Darwin coverage
    // today is measured off-CI plus two indirect legs —
    //   - .github/workflows/pty-matrix.yml's integration cell (macos-15,
    //     PHP 8.3, termios=ffi) proves real openpty + spawn +
    //     controlling-terminal round trips on Darwin, but its shell legs
    //     skip on the /usr/bin/* paths the suite hardcodes (macOS keeps
    //     bash + zsh + dash in /bin, brew keeps fish in /opt/homebrew/bin),
    //     as the cell's own summary table measured on 2026-12-21, so
    //     ResizeRace — the one leg that would exercise the resize
    //     fallback on Darwin — never runs on CI; the cell's own summary
    //     row says how thin it is, and
    //   - sugar-core's PosixBackend and sugar-ssh-server's
    //     InProcessTransport, which drive the same posix_openpt +
    //     grantpt + TIOCSWINSZ chain and fail visibly enough to flag
    //     regressions.
    // Re-admission (adding 'sugar-pty' below) is an owner-side CI trial:
    // sugar-pty/tests/bootstrap.php installs HangWatchdog, which bounds
    // the hang class that made the historical run a hang rather than a
    // failure, so a seat that cannot pass reports a named failure plus a
    // forensic dump instead of eating the cell timeout.
    'sugar-core',
    'sugar-ssh-server',
    // candy-top (S-X05): the Darwin leg of the platform-split collectors.
    // Its suites read fixture trees through injected roots, so the macOS
    // run proves the suite is host-neutral and that Darwin gets the honest
    // "no collector family" path (Platform::for('Darwin')), not that a
    // Darwin collector exists. The pty tests skip themselves where
    // sugar-pty cannot open a pty (see the sugar-pty hold-out above).
    'candy-top',
];

/** PHP versions every lib's PHPUnit suite runs against. */
const PHP_VERSIONS = ['8.3', '8.4'];
const WINDOWS_PHP_VERSIONS = ['8.3', '8.4'];
const MACOS_PHP_VERSIONS = ['8.3'];

/** Coverage uses pcov on a single PHP version. */
const COVERAGE_PHP_VERSION = '8.3';

/**
 * Files that, if touched, force every lib into the matrix. These cross-cut
 * the whole monorepo — workflow / scripts / root composer changes can break
 * any lib, so we can't trust the dependency graph to scope them.
 */
const FORCE_ALL_FILES = [
    '.github/workflows/ci.yml',
    '.github/workflows/sync-sugarcraft.yml',
    '.github/workflows/vhs.yml',
    'scripts/affected-libs.php',
    'composer.json',
    'composer.lock',
    // The rename map drives sync-sugarcraft.yml's legacy-preservation logic,
    // so an edit to it must re-sync every lib (plan_rename.md step 2.2 #5).
    'tools/renames.json',
    // RT-38 (repo-tooling-042): the four repo-wide tools. Each runs today as
    // its own dedicated CI leg and catches its own direct breakage, but their
    // OUTPUTS shape every lib's install/test/publish wiring — an edit that is
    // behaviorally wrong yet self-consistent (refresh-deps mis-linking,
    // parallel-tests mis-sharding, check-path-repos under-enforcing,
    // pin-siblings mis-pinning) is only observable in the per-lib legs. The
    // widening intuition goes here so it is load-bearing, not tribal.
    'scripts/refresh-deps.php',
    'scripts/parallel-tests.sh',
    // The ParaTest runner CI's candy-code test cell goes through, and the three
    // scripts it calls (2026-11-21): the same reason as parallel-tests.sh,
    // a wrong schedule, worker loop or conservation verdict only shows in
    // that lib's leg.
    'scripts/paratest.sh',
    // Sourced by both suite runners.
    'scripts/suite-tmpdir.sh',
    'scripts/paratest-lpt-config.php',
    'scripts/paratest-worker-prelude.php',
    'scripts/paratest-conservation.php',
    'tools/check-path-repos.php',
    'scripts/pin-siblings.php',
];

/**
 * RT-38 (repo-tooling-054): dirs that legitimately ship tests WITHOUT a
 * composer.json. The tool's discovery globs composer.json, so such a dir is
 * invisible to the matrix; the finding is that the SAME silence hid an
 * accidentally manifest-less lib. Named-and-reasoned exemption is the
 * tripwire's counterpart — a phpunit.xml dir off this list must carry a
 * composer.json or discovery fails loud.
 *
 * History: candy-discord/candy-msteams sat here as "composer-less by owner
 * ruling D2 (code-chat program)". D2 was superseded on 2026-11-12 when both
 * bundles gained their own composer.json manifests (9516914a1, 74718c308),
 * which is exactly what made them discoverable for CI and the split publish;
 * the entries went inert the day the manifests landed and were retired with
 * the msteams-sync root-composer roster fix of 2026-11-16. The tripwire
 * itself stays: a NEW composer-less phpunit.xml dir must be named-and-reasoned
 * here, or discovery fails loud as designed.
 */
const COMPOSER_LESS_TEST_DIRS = [];

function fail(string $msg): never
{
    fwrite(STDERR, "affected-libs: $msg\n");
    exit(2);
}

/**
 * SEC-01 (ci-matrix script injection): every discovered dir name becomes
 * `${{ matrix.lib }}` pasted into downstream `run:` bodies. A name that is
 * not strict kebab-ASCII can never be a legitimate slug, so it is dropped
 * from the candidate list AND the whole discovery fails loud — a planted
 * `sugar-x$(touch /tmp/pwned)/` directory must redden build-matrix, never
 * execute on a runner.
 */
function is_safe_lib_slug(string $slug): bool
{
    return preg_match('/^[a-z0-9][a-z0-9-]*$/', $slug) === 1;
}

/** @return list<string> Sorted list of lib slugs discovered on disk. */
function discover_libs(): array
{
    $libs = [];
    $offenders = [];
    foreach (glob(ROOT . '/*/composer.json') ?: [] as $path) {
        $dir = basename(dirname($path));
        // Skip anything that isn't a testable lib — phpunit.xml is the marker.
        if (!is_file(dirname($path) . '/phpunit.xml')) {
            continue;
        }
        if (!is_safe_lib_slug($dir)) {
            $offenders[] = $dir;
            continue;
        }
        $libs[] = $dir;
    }
    if ($offenders !== []) {
        fail('rejected lib dir name(s) failing slug grammar: ' . implode(', ', $offenders)
            . ' (lib slugs must match ^[a-z0-9][a-z0-9-]*$)');
    }

    // RT-38 tripwire: the composer.json glob can never SEE a manifest-less
    // test dir — that is the candy-discord/msteams invisibility class. Sweep
    // from the phpunit.xml side instead: any test dir without composer.json
    // must be named-and-reasoned in COMPOSER_LESS_TEST_DIRS, or the next
    // accidental "forgot the manifest" surfaces as a red, not silence.
    $ghosts = [];
    foreach (glob(ROOT . '/*/phpunit.xml') ?: [] as $path) {
        $dir = basename(dirname($path));
        if (is_file(dirname($path) . '/composer.json')) {
            continue;
        }
        if (!array_key_exists($dir, COMPOSER_LESS_TEST_DIRS)) {
            $ghosts[] = $dir;
        }
    }
    if ($ghosts !== []) {
        fail('test dirs with phpunit.xml but no composer.json and no COMPOSER_LESS_TEST_DIRS exemption: '
            . implode(', ', $ghosts) . ' (either add the manifest or name-and-reason the exemption)');
    }
    sort($libs);
    return $libs;
}

/**
 * Build forward-dep graph: lib → list of sibling sugarcraft libs it requires
 * in `require` (require-dev intentionally excluded).
 *
 * @param list<string> $libs
 * @return array<string, list<string>>
 */
function build_forward_graph(array $libs): array
{
    $graph = [];
    foreach ($libs as $lib) {
        $json = file_get_contents(ROOT . "/$lib/composer.json");
        if ($json === false) {
            fail("cannot read $lib/composer.json");
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            fail("invalid JSON in $lib/composer.json");
        }
        $deps = [];
        foreach (($data['require'] ?? []) as $name => $_constraint) {
            if (is_string($name) && str_starts_with($name, 'sugarcraft/')) {
                $slug = substr($name, strlen('sugarcraft/'));
                if (in_array($slug, $libs, true)) {
                    $deps[] = $slug;
                }
            }
        }
        $graph[$lib] = $deps;
    }
    return $graph;
}

/**
 * Invert forward-deps into reverse-deps: lib → libs that require it.
 *
 * @param array<string, list<string>> $forward
 * @return array<string, list<string>>
 */
function invert(array $forward): array
{
    $rev = [];
    foreach (array_keys($forward) as $lib) {
        $rev[$lib] = [];
    }
    foreach ($forward as $lib => $deps) {
        foreach ($deps as $dep) {
            $rev[$dep][] = $lib;
        }
    }
    return $rev;
}

/**
 * Closure expansion: seed set ∪ everything reachable via the graph edges.
 *
 * @param array<string, list<string>> $graph
 * @param list<string> $seed
 * @return list<string>
 */
function closure(array $graph, array $seed): array
{
    $seen = array_fill_keys($seed, true);
    $queue = $seed;
    while ($queue) {
        $node = array_shift($queue);
        foreach ($graph[$node] ?? [] as $next) {
            if (!isset($seen[$next])) {
                $seen[$next] = true;
                $queue[] = $next;
            }
        }
    }
    $out = array_keys($seen);
    sort($out);
    return $out;
}

/**
 * Map a changed file path → lib slug (or null if it doesn't live under a lib).
 *
 * @param list<string> $libs
 */
function file_to_lib(string $file, array $libs): ?string
{
    $slash = strpos($file, '/');
    if ($slash === false) {
        return null;
    }
    $head = substr($file, 0, $slash);
    return in_array($head, $libs, true) ? $head : null;
}

/** Decide whether the change-set is monorepo-wide. */
function should_force_all(array $changedFiles): bool
{
    foreach ($changedFiles as $f) {
        if (in_array($f, FORCE_ALL_FILES, true)) {
            return true;
        }
    }
    return false;
}

/**
 * GitHub Actions base-axes matrix. Cross-product is implicit.
 *
 * Empty case returns `{include: []}`, NOT `{php: [], lib: []}`. An empty
 * matrix *dimension* (`php: []`) is a hard error — Actions aborts the job
 * with "Matrix vector 'php' does not contain any values", which marks the
 * whole run failed even though no cell ran (seen on narrow change-sets where
 * phpstan/macos resolve to zero libs). An empty `include` list, by contrast,
 * collapses to zero cells with zero check_runs and no error.
 *
 * @param list<string> $libs
 * @param list<string> $versions
 * @return array{php:list<string>, lib:list<string>}|array{include:list<array<string,string>>}
 */
function php_lib_matrix(array $libs, array $versions): array
{
    if ($libs === []) {
        return ['include' => []];
    }
    return ['php' => $versions, 'lib' => $libs];
}

// ---------------------------------------------------------------------------
// CLI plumbing
// ---------------------------------------------------------------------------

$argvIn = $argv;
array_shift($argvIn);

$mode = null;
$range = null;
$files = [];

while ($argvIn) {
    $a = array_shift($argvIn);
    switch ($a) {
        case '--all':
            $mode = 'all';
            break;
        case '--range':
            $mode = 'range';
            $range = array_shift($argvIn) ?? fail('--range needs an argument');
            break;
        case '--files':
            $mode = 'files';
            while ($argvIn && !str_starts_with($argvIn[0], '--')) {
                $files[] = array_shift($argvIn);
            }
            break;
        case '--files-stdin':
            $mode = 'files';
            $stdin = stream_get_contents(STDIN);
            if ($stdin !== false) {
                foreach (preg_split('/\r?\n/', $stdin) ?: [] as $line) {
                    $line = trim($line);
                    if ($line !== '') {
                        $files[] = $line;
                    }
                }
            }
            break;
        default:
            fail("unknown argument: $a");
    }
}

if ($mode === null) {
    fail("one of --all | --range A..B | --files ... | --files-stdin is required");
}

$libs = discover_libs();
$forward = build_forward_graph($libs);
$reverse = invert($forward);

// ---------------------------------------------------------------------------
// Resolve the changed-files list and decide force-all vs scoped.
// ---------------------------------------------------------------------------

$forceAll = false;
$changedLibs = [];

if ($mode === 'all') {
    $forceAll = true;
} else {
    if ($mode === 'range') {
        $rangeArg = escapeshellarg((string) $range);
        $cmd = "git -C " . escapeshellarg(realpath(ROOT) ?: ROOT)
             . " diff --name-only $rangeArg";
        $out = [];
        $rc = 0;
        exec($cmd . ' 2>/dev/null', $out, $rc);
        if ($rc !== 0) {
            // Unresolvable range (shallow clone, first commit on branch) →
            // safest behaviour is to test everything.
            fwrite(STDERR, "affected-libs: git diff failed for range '$range' — forcing all\n");
            $forceAll = true;
        } else {
            $files = array_values(array_filter($out, static fn ($l) => $l !== ''));
        }
    }

    if (!$forceAll) {
        $forceAll = should_force_all($files);
        if (!$forceAll) {
            $seen = [];
            foreach ($files as $f) {
                $lib = file_to_lib($f, $libs);
                if ($lib !== null && !isset($seen[$lib])) {
                    $seen[$lib] = true;
                    $changedLibs[] = $lib;
                }
            }
            sort($changedLibs);
        }
    }
}

// ---------------------------------------------------------------------------
// Compute affected = changedLibs + transitive dependents.
// ---------------------------------------------------------------------------

$affected = $forceAll ? $libs : closure($reverse, $changedLibs);

$affectedSet = array_fill_keys($affected, true);
$pickAffected = static fn (array $pool) =>
    array_values(array_filter($pool, static fn ($l) => isset($affectedSet[$l])));

$phpstanLibs = $pickAffected(array_values(array_filter(
    $libs,
    static fn ($l) => is_file(ROOT . "/$l/phpstan.neon")
)));

$windowsLibs = $pickAffected(WINDOWS_LIBS);
$macosLibs   = $pickAffected(MACOS_LIBS);

$output = [
    'all_libs'        => $libs,
    'force_all'       => $forceAll,
    'changed_libs'    => $changedLibs,
    'affected'        => $affected,
    'test_matrix'     => php_lib_matrix($affected,    PHP_VERSIONS),
    'coverage_libs'   => $affected,
    'coverage_php'    => COVERAGE_PHP_VERSION,
    'phpstan_matrix'  => php_lib_matrix($phpstanLibs, PHP_VERSIONS),
    'windows_matrix'  => php_lib_matrix($windowsLibs, WINDOWS_PHP_VERSIONS),
    'macos_matrix'    => php_lib_matrix($macosLibs,   MACOS_PHP_VERSIONS),
];

$cells = static fn (array $m) => isset($m['lib'], $m['php'])
    ? count($m['lib']) * count($m['php'])
    : count($m['include'] ?? []);

fwrite(STDERR, sprintf(
    "affected-libs: force_all=%s, changed=%d, affected=%d/%d, "
    . "test=%d, cov=%d, phpstan=%d, win=%d, mac=%d\n",
    $forceAll ? 'yes' : 'no',
    count($changedLibs),
    count($affected),
    count($libs),
    $cells($output['test_matrix']),
    count($output['coverage_libs']),
    $cells($output['phpstan_matrix']),
    $cells($output['windows_matrix']),
    $cells($output['macos_matrix']),
));

echo json_encode($output, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), "\n";
