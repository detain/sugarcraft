<?php

declare(strict_types=1);

namespace SugarCraft\CandyImage\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A light net for the phar packaging surface (lane PHE). It deliberately does
 * NOT build an archive inside the suite — a real build needs a clean published
 * vendor/ and writes to disk, neither of which belongs in a unit run. What it
 * pins is the laws that, if broken, would make a published .phar silently
 * misbehave:
 *
 *  1. the bin is a valid archive stub (shebang + open tag) and carries an
 *     archive-aware autoload guard (both 'phar://' and 'Phar::running' — the
 *     measured PHP 8.3 rule that the stub and the required-from-inside
 *     contexts name the archive through different identities);
 *  2. tools/build-phar.php exists and refuses an unknown option with exit 2
 *     BEFORE touching the archive (so a typo cannot start a half-build);
 *  3. the version SOURCE agrees: the build stamps metadata['version'] and the
 *     shared PharVersion consumer (sugar-releases, vendored) reads exactly
 *     that field, wired through Cli::runningVersion() so --version tells the
 *     truth inside an archive (the DST-1 lesson — InstalledVersions lies
 *     under a frozen vendor/); the builder's grammar gate, the runtime tag
 *     prefix, and the describe filter are pinned to agree;
 *  4. the argv surface keeps its fail-fast ordering (candy-image-013/021):
 *     a suffixless --out is refused before any guard or write, and the
 *     --vendor grammar is byte-pinned;
 *  5. every git question the build asks captures stderr (candy-image-029/053):
 *     the integrity porcelain read is scoped to this package, and the stamping
 *     describe/rev-parse calls run with 2>&1 so an unanswerable git reads as
 *     a loud failure, never a silent dev-build bake;
 *  6. locale loading inside the archive (candy-image-042): with the REAL
 *     sugar-core i18n files, the real Lang facade and lang/en.php bundled at
 *     the layout tools/build-phar.php documents, a run of the minted archive
 *     resolves the catalog wording through the `__DIR__ . '/../lang'` seam —
 *     and the same run with lang/ stripped degrades to the raw key, proving
 *     the hit comes from the bundled catalogue.
 */
final class PharBuildScriptTest extends TestCase
{
    private const APP_ROOT = __DIR__ . '/..';

    private function readAppFile(string $relative): string
    {
        $path = self::APP_ROOT . '/' . $relative;
        $contents = is_file($path) ? file_get_contents($path) : false;
        self::assertIsString($contents, "expected readable file {$relative}");

        return $contents;
    }

    private function readVendoredPharVersion(): string
    {
        $path = self::APP_ROOT . '/vendor/sugarcraft/sugar-releases/src/PharVersion.php';
        if (!is_file($path)) {
            self::markTestSkipped('sugar-releases is not vendored (scripts/refresh-deps.php --mode=linked)');
        }
        $contents = file_get_contents($path);
        self::assertIsString($contents, 'expected readable vendored PharVersion.php');

        return $contents;
    }

    public function testTheBinStubIsAValidArchiveWithAPharAwareGuard(): void
    {
        $bin = $this->readAppFile('bin/candy-image');

        // The build refuses unless the stub begins with the shebang+<?php
        // shape; pin the same precondition the build script checks for.
        self::assertTrue(
            str_starts_with($bin, "#!/usr/bin/env php\n<?php"),
            'bin/candy-image no longer starts with the shebang+<?php stub shape',
        );
        // The autoload guard must resolve BOTH phar identities, not just one.
        self::assertStringContainsString('phar://', $bin);
        self::assertStringContainsString('Phar::running', $bin);
        // candy-image-052: the suffix identity test is case-insensitive (the
        // behavioural proof below mints real uppercase archives).
        self::assertStringContainsString('strtolower(__FILE__)', $bin);
        // A bare '/x.phar/entry' path fails is_file in PHP 8.3 — the guard must
        // never probe one, it must prefix with the phar:// stream instead.
        self::assertStringNotContainsString('.phar/vendor', $bin);
    }

    public function testTheBuildScriptRefusesUnknownOptionsBeforeBuilding(): void
    {
        $build = $this->readAppFile('tools/build-phar.php');

        self::assertStringContainsString('unrecognized option', $build);
        // The unknown-option arm and the phar.readonly guard both bail with 2.
        self::assertStringContainsString('exit(2)', $build);
        // The stub is bin/candy-image verbatim with __HALT_COMPILER();.
        self::assertStringContainsString('__HALT_COMPILER();', $build);
        // The symlink guard is the load-bearing linked-vs-published law.
        self::assertStringContainsString('is_link', $build);
    }

    public function testTheVersionStampIsStampedByTheBuildAndReadByTheRuntime(): void
    {
        $build = $this->readAppFile('tools/build-phar.php');
        $cli = $this->readAppFile('src/Cli.php');
        $reader = $this->readVendoredPharVersion();

        // Build side: metadata carries a 'version' field.
        self::assertStringContainsString("'version'", $build);
        self::assertStringContainsString('setMetadata', $build);
        // Producer gate (image seat, P3-8c): every stamp — explicit or
        // derived — is validated through the shared reader's own isStampable(),
        // required straight from the vendored package (the builder runs
        // pre-autoload, so it reads the single pure file, not a forked copy).
        self::assertStringContainsString(
            "'/vendor/sugarcraft/sugar-releases/src/PharVersion.php'",
            $build,
        );
        self::assertStringContainsString('require_once $pharVersion', $build);
        self::assertStringContainsString('PharVersion::isStampable(', $build);
        // An untagged build must stamp an honest dev identity, never a
        // release number it is not.
        self::assertStringContainsString("'dev-build'", $build);
        // The artifact lands in dist/ — phar builds are disposable bytes.
        self::assertStringContainsString('/dist/candy-image.phar', $build);

        // Runtime side: the shared reader consumes exactly that field. Its
        // grammar (release X.Y.Z vs honest dev stamp) is pinned by the lib's
        // own suite — sugar-releases tests/PharVersionTest.php — and is NOT
        // re-forked here (the app-side copy this retires once carried it).
        self::assertStringContainsString("metadata['version']", $reader);
        self::assertStringContainsString('fromPharMetadata', $reader);
        self::assertStringContainsString('public static function normalizeStamp', $reader);
        self::assertStringContainsString('public static function isStampable', $reader);

        // ...and the front end routes --version through the shared reader,
        // against the app's own compiled-in fallback constant.
        self::assertStringContainsString('PharVersion::new(', $cli);
        self::assertStringContainsString('withPharPath', $cli);
        self::assertStringContainsString('->current()', $cli);
        self::assertStringContainsString("VERSION = '0.1.0'", $cli);
        self::assertStringContainsString("token === '--version'", $cli);
        self::assertStringContainsString("'candy-image ' . self::runningVersion()", $cli);
        // ...and the archive seat of runningVersion() must stay spelled IN
        // THE BODY (the class docblock legitimately quotes the call too).
        $rvStart = strpos($cli, 'function runningVersion');
        self::assertNotFalse($rvStart, 'Cli must keep a runningVersion() seat');
        $rvBody = substr($cli, $rvStart, strpos($cli, "\n    }", $rvStart) ?: $rvStart);
        self::assertStringContainsString('Phar::running(false)', $rvBody);

        // Agreement legs: the tag family the builder validates against must
        // be the family the runtime reader strips, and the namespace-filtered
        // describe must target that same family — three spellings of one law.
        self::assertSame(1, preg_match("/TAG_PREFIX = '([^']+)'/", $cli, $cliPrefix));
        self::assertSame(
            1,
            preg_match("/PharVersion::isStampable\('([^']+)'/", $build, $buildPrefix),
            'the builder lost its tag-family-scoped stamp gate',
        );
        self::assertSame(
            $cliPrefix[1],
            $buildPrefix[1],
            'builder and runtime disagree on the tag family',
        );
        self::assertStringContainsString(
            "escapeshellarg('" . $cliPrefix[1] . "v*')",
            $build,
            'the describe --match filter no longer agrees with the tag prefix',
        );
    }

    public function testTheBuilderRefusesAnUnstampableVersionBeforeAnyBuildWork(): void
    {
        // The grammar gate precedes every guard: even under the runner's
        // default phar.readonly=On, a bogus explicit stamp is refused for
        // what it is — a lying stamp — not for the missing build permission.
        [$rc, $err] = $this->runBuildScript(['--version=release-0.2']);

        self::assertSame(2, $rc, "builder said: {$err}");
        self::assertStringContainsString('not consumable', $err);
        self::assertStringNotContainsString('phar.readonly', $err);
    }

    public function testSuffixlessOutIsRefusedBeforeAnyGuardOrWrite(): void
    {
        [$rc, $err] = $this->runBuildScript(['--out=/tmp/candy-image-suffix-probe']);

        self::assertSame(2, $rc, 'a suffixless --out must exit 2');
        self::assertStringContainsString('must name a .phar file', $err);
        // Ordering pin: the refusal must come from the argv surface, above
        // Guard 1 — if the readonly message showed instead, a typo could
        // still be steered past the fail-fast chain.
        self::assertStringNotContainsString('phar.readonly', $err);
        clearstatcache();
        self::assertFalse(is_file('/tmp/candy-image-suffix-probe'), 'refused --out must never touch the disk');
    }

    public function testVendorModeRefusalGrammarIsBytePinned(): void
    {
        $build = $this->readAppFile('tools/build-phar.php');
        self::assertStringContainsString('--vendor={$candidate} is not a valid mode (expected published or monorepo).', $build);

        [$rc, $err] = $this->runBuildScript(['--vendor=bogus']);
        self::assertSame(2, $rc);
        self::assertStringContainsString('--vendor=bogus is not a valid mode (expected published or monorepo).', $err);
    }

    public function testGitQuestionsCaptureStderrAndScopeThePorcelainRead(): void
    {
        $build = $this->readAppFile('tools/build-phar.php');

        // candy-image-029: the integrity read counts only this package's paths.
        self::assertStringContainsString("' status --porcelain -- . 2>&1'", $build);
        // The answers are SHAPE-checked, not just fatal-checked: shell-level
        // complaints ("sh: 1: git: not found") contain ':' and would otherwise
        // pose as a branch name / dirty path in the refusal.
        self::assertStringContainsString("[ MARCDTUAX?!]{1,2} ", $build);
        // candy-image-053: no git question may swallow its stderr any more —
        // both stamping calls ask with 2>&1, like Guard 2's do.
        self::assertStringContainsString("' rev-parse HEAD 2>&1'", $build);
        self::assertMatchesRegularExpression("/describe --tags[^\n]*2>&1/", $build);
        self::assertStringNotContainsString('2>/dev/null', $build);
        // And an unanswerable git is loud in both modes (refuse / warn).
        self::assertStringContainsString('refusing to stamp the artifact', $build);
        self::assertStringContainsString('WARNING — git', $build);
    }

    public function testUnanswerableGitRefusesAsUnverifiableNotAsDirtiness(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('PATH-shadowing probe is POSIX-shaped; this package does not run on Windows CI.');
        }
        $emptyBin = sys_get_temp_dir() . '/candy-image-empty-bin';
        if (!is_dir($emptyBin) && !@mkdir($emptyBin, 0o700, true) && !is_dir($emptyBin)) {
            self::markTestSkipped("cannot create {$emptyBin}");
        }

        // phar.readonly is opened so the run reaches Guard 2 at all; git is
        // then unreachable by PATH, and Guard 2's promise (unverifiable tree,
        // never a waved-through or misdiagnosed build) is what gets tested.
        [$rc, $err] = $this->runBuildScript(
            ['--out=' . $emptyBin . '/probe.phar'],
            ['PATH=' . $emptyBin],
            ['-d', 'phar.readonly=0'],
        );

        self::assertSame(2, $rc);
        self::assertStringContainsString('integrity cannot be verified', $err);
        self::assertStringNotContainsString('dirty source tree', $err);
    }

    /**
     * Run the build script as a child with the given extra arguments.
     *
     * @param list<string>     $extraArgs
     * @param list<string>     $env      full child environment (name=value), or [] to inherit
     * @param list<string>     $phpArgs  flags placed before the script path (e.g. -d ...)
     *
     * @return array{0:int,1:string} exit code and captured stderr
     */
    private function runBuildScript(array $extraArgs, array $env = [], array $phpArgs = []): array
    {
        $command = array_merge([PHP_BINARY], $phpArgs, [self::APP_ROOT . '/tools/build-phar.php'], $extraArgs);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::APP_ROOT, $env === [] ? null : $env);
        self::assertIsResource($process, 'build script must be launchable');
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($process);
        // Failures below should show why: attach child output to the message.
        self::assertSame('', $stdout, "unexpected stdout from @{$rc}: {$stdout}|{$stderr}");

        return [$rc, $stderr];
    }

    public function testUnrecognizedOptionRefusesWithoutCreatingAnything(): void
    {
        $probe = sys_get_temp_dir() . '/candy-image-test-bogus-' . bin2hex(random_bytes(6)) . '.phar';

        // The argv loop sits above every guard and the first write, so a
        // typo'd flag must die naming itself — never reach the readonly
        // guard, a mkdir, or the artifact path.
        [$rc, $err] = $this->runBuildScript(['--out=' . $probe, '--definitely-bogus']);

        self::assertSame(2, $rc);
        self::assertStringContainsString('unrecognized option --definitely-bogus', $err);
        self::assertStringNotContainsString('phar.readonly is On', $err, 'the refusal is the argv arm, not a later guard (usage text may name the flag)');
        clearstatcache();
        self::assertFalse(is_file($probe), 'a refused build must create no artifact');
    }

    public function testTheBinShimRunsCliMainAndTheVersionLineIsByteExact(): void
    {
        [$rc, $out, $err] = $this->runBin(['--version']);

        self::assertSame(0, $rc, "shim stderr: {$err}");
        self::assertSame('', $err);
        // Byte-exact: the exit(Cli::main(...)) shim and the 'candy-image <v>'
        // grammar. STEP-15 (candy-image-009): outside an archive the number is
        // Composer's install metadata (IMG-28), so the expected line is
        // DERIVED from the same registry entry the implementation reads — the
        // child shim resolves this package's own vendor, so parent and child
        // see one answer, and a future tag moves the pin with the checkout
        // instead of reddening it.
        $registry = \Composer\InstalledVersions::getPrettyVersion('sugarcraft/candy-image');

        self::assertIsString($registry, 'this package must be known to its own install metadata');
        self::assertSame("candy-image {$registry}\n", $out);
    }

    public function testTheBinShimAnswersHelpWithUsageOnStdout(): void
    {
        [$rc, $out, $err] = $this->runBin(['--help']);

        self::assertSame(0, $rc);
        self::assertSame('', $err, 'help is a success print, never an error');
        self::assertStringContainsString('usage: candy-image', $out);
    }

    /**
     * candy-image-052 end-to-end: the archive-identity probe used to be a
     * case-sensitive suffix test while Windows/macOS filesystems are
     * case-insensitive. Mint a real archive whose stub is the VERBATIM bin
     * bytes and whose bundled vendor/autoload.php is a fake marker class,
     * then run it through both the lowercase and uppercase spellings — the
     * archive's own vendor must load (the stub context answers
     * Phar::running('') so a missed identity test cannot fall back to a
     * working-tree vendor). This is the phar-runtime leg the review lanes
     * could never verify from source text alone.
     */
    public function testCaseVariantArchiveSuffixesLoadTheBundledAutoloader(): void
    {
        $fake = sys_get_temp_dir() . '/candy-image-test-fakeautoload-' . bin2hex(random_bytes(6)) . '.php';
        $lower = sys_get_temp_dir() . '/candy-image-test-case-' . bin2hex(random_bytes(6)) . '.phar';
        $upper = sys_get_temp_dir() . '/candy-image-test-case-' . bin2hex(random_bytes(6)) . '.PHAR';

        $marker = <<<'PHP'
<?php
declare(strict_types=1);
namespace SugarCraft\Core\I18n;
class T
{
    public static function detect(): string { return 'en'; }
    public static function setLocale(string $locale): void {}
}
namespace SugarCraft\CandyImage;
class Cli
{
    public static function main(array $argv, mixed $stdout, mixed $stderr): int
    {
        \fwrite(STDOUT, "BUNDLED-AUTOLOAD-OK\n");
        return 0;
    }
}

PHP;
        self::assertNotFalse(file_put_contents($fake, $marker));

        try {
            self::mintArchiveWithRealBinStub($lower, $fake);
            self::assertTrue(rename($lower, $upper), 'the uppercase archive must exist');
            self::assertTrue(copy($upper, $lower), 'the lowercase control archive must exist');

            foreach (['uppercase' => $upper, 'lowercase' => $lower] as $label => $path) {
                [$rc, $out, $err] = self::runArchive($path);
                self::assertSame(0, $rc, "archive run ({$label}) stderr: {$err}");
                self::assertStringContainsString('BUNDLED-AUTOLOAD-OK', $out, "the bundled vendor must answer for the {$label} spelling");
                self::assertStringNotContainsString('cannot find composer autoload', $err);
            }
        } finally {
            @unlink($fake);
            @unlink($lower);
            @unlink($upper);
        }
    }

    /**
     * candy-image-042: src/Lang.php resolves its catalogue through
     * `__DIR__ . '/../lang'`, which only works inside an archive if lang/
     * ships at the archive root in the package layout the build documents
     * (tools/build-phar.php, "WHAT IS PACKAGED"). The BUNDLED-AUTOLOAD-OK
     * arm above proves the stub loads the bundled vendor but never routes a
     * string through Lang, so in-archive locale resolution was pinned
     * nowhere. This arm mints a real archive with the verbatim bin stub, the
     * REAL sugar-core i18n files, the REAL candy-image Lang facade and
     * lang/en.php, then runs it with LANG=de_DE.UTF-8: the child proves the
     * whole chain — T::detect() in the stub, the exact → base → en fallback,
     * and the __DIR__-relative DIR resolution — against bytes frozen inside
     * the archive. The control leg omits lang/ (the mutation the review
     * asked for: strip the catalogue and the leg falls back to the raw key),
     * so the hit leg's wording can only come from the bundled catalogue,
     * never from a working-tree leak.
     */
    public function testInArchiveLocaleLoadingResolvesTheBundledCatalogue(): void
    {
        $tFile = self::APP_ROOT . '/vendor/sugarcraft/sugar-core/src/I18n/T.php';
        $baseLangFile = self::APP_ROOT . '/vendor/sugarcraft/sugar-core/src/I18n/Lang.php';
        if (!is_file($tFile) || !is_file($baseLangFile)) {
            self::markTestSkipped('sugar-core i18n files are not vendored (run composer install)');
        }

        $fake = sys_get_temp_dir() . '/candy-image-test-langautoload-' . bin2hex(random_bytes(6)) . '.php';
        $withLang = sys_get_temp_dir() . '/candy-image-test-locale-' . bin2hex(random_bytes(6)) . '.phar';
        $noLang = sys_get_temp_dir() . '/candy-image-test-nolang-' . bin2hex(random_bytes(6)) . '.phar';

        // Fake in-archive vendor/autoload: it requires the REAL i18n
        // machinery from the archive's own layout (so the __DIR__-relative
        // Lang::DIR seam is what runs) and defines a front end whose only
        // output is one translated string — the same marker-class idiom as
        // the case-variant arm, but routed through Lang::t().
        $fakeAutoload = <<<'PHP'
<?php
declare(strict_types=1);
namespace {
    $root = dirname(__DIR__);
    require $root . '/vendor/sugarcraft/sugar-core/src/I18n/T.php';
    require $root . '/vendor/sugarcraft/sugar-core/src/I18n/Lang.php';
    require $root . '/src/Lang.php';
}
namespace SugarCraft\CandyImage {
    final class Cli
    {
        public static function main(array $argv, mixed $stdout, mixed $stderr): int
        {
            \fwrite($stdout, Lang::t('cli.usage') . "\n");
            return 0;
        }
    }
}

PHP;
        self::assertNotFalse(file_put_contents($fake, $fakeAutoload));

        $chain = [
            'src/Lang.php' => self::APP_ROOT . '/src/Lang.php',
            'vendor/sugarcraft/sugar-core/src/I18n/T.php' => $tFile,
            'vendor/sugarcraft/sugar-core/src/I18n/Lang.php' => $baseLangFile,
        ];

        // A non-en env locale: detect() must normalize de_DE.UTF-8 → 'de',
        // find no de.php in the archive, and fall back to the bundled
        // en.php (LC_ALL/LC_MESSAGES are removed so LANG decides, per the
        // T chain).
        $env = self::inheritedEnv();
        unset($env['LC_ALL'], $env['LC_MESSAGES']);
        $env['LANG'] = 'de_DE.UTF-8';

        try {
            self::mintArchiveWithRealBinStub($withLang, $fake, $chain + ['lang/en.php' => self::APP_ROOT . '/lang/en.php']);
            self::mintArchiveWithRealBinStub($noLang, $fake, $chain);

            [$rc, $out, $err] = self::runArchive($withLang, ['--help'], $env);
            self::assertSame(0, $rc, "in-archive locale run stderr: {$err}");
            self::assertStringStartsWith('usage: candy-image', $out, 'the bundled catalogue must answer the --help leg inside the archive');
            self::assertStringNotContainsString('candy-image.cli.usage', $out, 'a raw-key fallback means the in-archive lang/ lookup missed');

            [$rc, $out, $err] = self::runArchive($noLang, ['--help'], $env);
            self::assertSame(0, $rc, "control run stderr: {$err}");
            self::assertStringStartsWith('candy-image.cli.usage', $out, 'with lang/ stripped the lookup must degrade to the raw key — the tripwire under the hit leg above');
        } finally {
            @unlink($fake);
            @unlink($withLang);
            @unlink($noLang);
        }
    }

    /**
     * Mint at $out: stub = verbatim bin bytes, vendor/autoload.php = $fake,
     * plus any number of extra $entries (archive path => source file).
     *
     * @param array<string, string> $entries
     */
    private static function mintArchiveWithRealBinStub(string $out, string $fake, array $entries = []): void
    {
        $code = '$p = new Phar(getenv("CIIMG_ARC_OUT"));'
            . '$p->setStub(file_get_contents(getenv("CIIMG_ARC_BIN"))."\n__HALT_COMPILER();");'
            . '$p->addFromString("vendor/autoload.php", file_get_contents(getenv("CIIMG_ARC_FAKE")));'
            . 'foreach (json_decode((string) getenv("CIIMG_ARC_ENTRIES"), true) ?: [] as $entry => $src) { $p->addFromString($entry, file_get_contents($src)); }';
        $env = [
            'CIIMG_ARC_OUT' => $out,
            'CIIMG_ARC_BIN' => self::APP_ROOT . '/bin/candy-image',
            'CIIMG_ARC_FAKE' => $fake,
            'CIIMG_ARC_ENTRIES' => json_encode($entries),
        ];

        $process = proc_open(
            [PHP_BINARY, '-d', 'phar.readonly=0', '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::APP_ROOT,
            $env + self::inheritedEnv(),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), "mint child failed: {$stderr}");
        self::assertFileExists($out);
    }

    /**
     * @param list<string>               $args
     * @param array<string, string>|null $env  child environment, or null to inherit
     *
     * @return array{0:int,1:string,2:string}
     */
    private static function runArchive(string $archive, array $args = ['--version'], ?array $env = null): array
    {
        $process = proc_open(
            array_merge([PHP_BINARY, $archive], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::APP_ROOT,
            $env ?? self::inheritedEnv(),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string,string> */
    private static function inheritedEnv(): array
    {
        $env = [];
        foreach ($_ENV + $_SERVER as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    /**
     * Run bin/candy-image as a real child (autoload resolution + the
     * exit(Cli::main) contract are what this executes).
     *
     * @param list<string>      $args
     * @param list<string>|null $env  full child environment (name=value), or null to inherit
     *
     * @return array{0:int,1:string,2:string} exit code, stdout, stderr
     */
    private function runBin(array $args, ?array $env = null): array
    {
        $process = proc_open(
            array_merge([PHP_BINARY, self::APP_ROOT . '/bin/candy-image'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::APP_ROOT,
            $env,
        );
        self::assertIsResource($process, 'the bin must be launchable');
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
