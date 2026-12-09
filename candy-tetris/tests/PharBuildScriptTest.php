<?php

declare(strict_types=1);

namespace SugarCraft\Tetris\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\PharVersion;
use SugarCraft\Tetris\Game;

/**
 * The phar packaging contract, pinned without sealing the REAL vendor tree
 * inside the suite — the only archive a test builds is over a bounded
 * synthetic package (five real files, section 4). Five laws plus one:
 *
 *  1. bin/candy-tetris is a VALID STUB: the build script refuses any other shape,
 *     and the archive guard candidate is what makes `php candy-tetris.phar` find
 *     its own vendor (the DST-1 law measured on PHP 8.3.6: a bare
 *     '/x.phar/entry' path is refused by is_file()). The same guard is what
 *     makes a RENAMED phar boot — the identity is Phar::running(), never the
 *     file suffix (candy-tetris-056).
 *  2. The build script fails fast (exit 2, usage on stderr, stdout clean) on
 *     options it does not know — the door its guard wording relies on.
 *  3. The version answer is the CONSUMER contract: the vendored sugar-releases
 *     PharVersion (P3-8c retired the app-side copy) answers CURRENT outside an
 *     archive, round-trips a stamped archive through the app's own tag prefix,
 *     and refuses metadata that cannot be a version. The strict stamp grammar
 *     keeps its own pins in sugar-releases tests/PharVersionTest.php and is
 *     deliberately not re-forked app-side.
 *  4. The locales SHIP INSIDE the archive: `Lang::DIR = __DIR__ . '/../lang'`
 *     is a `__DIR__`-relative data site, so 'lang' must be in INCLUDE_ROOTS
 *     (a source pin) and the synthetic-package build must actually seal every
 *     catalogue (an archive-membership pin). Before TET-LOCALES-era catalogues
 *     landed, the packaged root list omitted lang/ and the phar channel
 *     rendered raw 'tetris.*' keys — this section is the C1 regression wall.
 *  5. The extension floor is enforced twice — the launcher preflight refuses a
 *     starved host by name before anything loads, and the manifest self-
 *     declares ext-mbstring/ext-intl; /dist/ is ignored so local builds stay
 *     out of porcelain (candy-tetris-057, -114).
 */
final class PharBuildScriptTest extends TestCase
{
    public function testTheBinaryCarriesTheStubShapeAndThePharGuard(): void
    {
        $bin = file_get_contents(__DIR__ . '/../bin/candy-tetris');
        self::assertIsString($bin);
        self::assertTrue(
            str_starts_with($bin, "#!/usr/bin/env php\n<?php"),
            'bin must keep the shebang+<?php stub shape the build script pins',
        );
        self::assertStringContainsString(
            "'phar://' . __FILE__",
            $bin,
            'the stub-context identity (DST-1 guard shape) must be addressed as a phar:// URI',
        );
        self::assertStringContainsString(
            '\Phar::running(false)',
            $bin,
            'the require-from-inside identity must be addressed too',
        );
        self::assertStringContainsString(
            '\Phar::loadPhar(__FILE__',
            $bin,
            'the renamed-phar identity leg must read the magic bytes, not the name (candy-tetris-056)',
        );
    }

    public function testTheBuildScriptRefusesUnknownOptionsWithExitTwo(): void
    {
        [$exit, $out, $err] = self::runBuild(['--nope']);

        self::assertSame(2, $exit, 'an unknown option must refuse with exit 2, got: ' . $err);
        self::assertStringContainsString('unrecognized option --nope', $err);
        self::assertSame('', $out, 'refusals are stderr-only; stdout stays clean');
    }

    public function testThePackagedRootsListTheShippedLangCatalogues(): void
    {
        $script = file_get_contents(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($script);
        self::assertStringContainsString(
            "const INCLUDE_ROOTS = ['bin', 'src', 'lang', 'vendor'];",
            $script,
            'the packaged root list must carry lang — Lang::DIR is a __DIR__-relative data site, and an archive without it renders raw tetris.* keys',
        );
        self::assertStringNotContainsString(
            'no `lang/` catalogue',
            $script,
            'the pre-TET-LOCALES docblock claim that no lang catalogue exists is false and must not return',
        );

        $files = array_values(array_filter(
            scandir(__DIR__ . '/../lang') ?: [],
            static fn (string $name): bool => str_ends_with($name, '.php'),
        ));
        self::assertCount(16, $files, 'every shipped locale must exist on disk for the root to seal them');
    }

    public function testASyntheticPackageBuildSealsEveryLangCatalogueIntoTheArchive(): void
    {
        // A five-file real package under a temp dir: the walk, the guards and
        // the seal run for real without freezing the monorepo's linked vendor.
        // The stamp gate (P3-8c) reads its grammar from the vendored library,
        // so the synthetic package must carry that dependency for real too —
        // exactly what a composed install ships.
        $libBytes = self::vendoredPharVersionSource();
        if ($libBytes === null) {
            self::markTestSkipped('sugar-releases is not vendored (scripts/refresh-deps.php --mode=linked)');
        }

        $root = sys_get_temp_dir() . '/candy-tetris-phar-smoke-' . getmypid() . '-' . uniqid('u', true);
        $out = $root . '/dist/tetris.phar';
        foreach (
            [
                '/tools', '/bin', '/src', '/lang', '/vendor', '/tests',
                '/vendor/sugarcraft', '/vendor/sugarcraft/sugar-releases',
                '/vendor/sugarcraft/sugar-releases/src',
            ] as $dir
        ) {
            self::assertTrue(mkdir($root . $dir, 0o755, true));
        }
        $script = realpath(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($script);
        self::assertTrue(copy($script, $root . '/tools/build-phar.php'));
        // The stub-shape pin in the script demands this exact opening.
        file_put_contents($root . '/bin/candy-tetris', "#!/usr/bin/env php\n<?php // synthetic stub\n");
        file_put_contents($root . '/src/Fake.php', "<?php\n");
        file_put_contents($root . '/lang/en.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/lang/de.php', "<?php\nreturn [];\n");
        file_put_contents($root . '/vendor/autoload.php', "<?php\n");
        file_put_contents($root . '/vendor/sugarcraft/sugar-releases/src/PharVersion.php', $libBytes);
        file_put_contents($root . '/LICENSE', "synthetic license\n");
        file_put_contents($root . '/tests/FakeTest.php', "<?php\n");

        try {
            [$exit, $outText, $err] = self::runScript($root . '/tools/build-phar.php', ['--vendor=monorepo', '--out=' . $out]);
            self::assertSame(0, $exit, "synthetic build must succeed, got: $err$outText");

            $phar = new \Phar($out);
            foreach (['bin/candy-tetris', 'src/Fake.php', 'lang/en.php', 'lang/de.php', 'vendor/autoload.php', 'LICENSE'] as $member) {
                self::assertTrue(isset($phar[$member]), "the archive must carry $member");
            }
            self::assertFalse(isset($phar['tests/FakeTest.php']), 'tests/ is not a packaged root');
        } finally {
            @unlink($out);
            @unlink($root . '/dist');
            foreach (
                [
                    '/tools/build-phar.php', '/bin/candy-tetris', '/src/Fake.php',
                    '/lang/en.php', '/lang/de.php', '/vendor/autoload.php',
                    '/vendor/sugarcraft/sugar-releases/src/PharVersion.php',
                    '/LICENSE', '/tests/FakeTest.php',
                ] as $file
            ) {
                @unlink($root . $file);
            }
            foreach (
                [
                    '/tools', '/bin', '/src', '/lang', '/tests', '/dist',
                    '/vendor/sugarcraft/sugar-releases/src',
                    '/vendor/sugarcraft/sugar-releases',
                    '/vendor/sugarcraft',
                    '/vendor', '',
                ] as $dir
            ) {
                @rmdir($root . $dir);
            }
        }
    }

    public function testTheBuilderRefusesAMissingVendoredLibraryBeforeTheReadonlyGuard(): void
    {
        // The stamp gate is fail-CLOSED: a package that cannot prove its stamp
        // is consumable must be refused, and it must be refused BEFORE the
        // phar.readonly guard — naming the missing dependency is the actionable
        // answer, and 'run the build with readonly off' would not help at all.
        $root = sys_get_temp_dir() . '/candy-tetris-nolib-' . getmypid() . '-' . uniqid('m', true);
        self::assertTrue(mkdir($root . '/tools', 0o755, true));
        $script = realpath(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($script);
        self::assertTrue(copy($script, $root . '/tools/build-phar.php'));

        try {
            [$exit, $out, $err] = self::runPhp(
                ['-d', 'phar.readonly=1', $root . '/tools/build-phar.php', '--vendor=monorepo', '--version=1.2.3', '--out=' . $root . '/dist/x.phar'],
            );

            self::assertSame(2, $exit, 'a package missing its sugar-releases copy must be refused, got: ' . $err);
            self::assertStringContainsString(
                'vendor/sugarcraft/sugar-releases/src/PharVersion.php is missing',
                $err,
                'the refusal must name the dependency and how to get it',
            );
            self::assertStringNotContainsString(
                'phar.readonly is On',
                $err,
                'the stamp gate precedes the readonly guard; a readonly complaint here would bury the actionable answer',
            );
            self::assertSame('', $out, 'refusals are stderr-only; stdout stays clean');
        } finally {
            @unlink($root . '/tools/build-phar.php');
            @rmdir($root . '/tools');
            @rmdir($root);
        }
    }

    public function testVersionAnswersCurrentOutsideAnArchiveAndNullForUnopenablePaths(): void
    {
        self::assertSame(Game::CURRENT, Game::runningVersion(), 'a phpunit process never lives inside an archive; CURRENT is the whole answer');
        self::assertSame("candy-tetris " . Game::CURRENT . "\n", Game::line(), 'the --version line is byte-stable outside every archive');

        self::assertSame(
            Game::CURRENT,
            PharVersion::new(Game::TAG_PREFIX, Game::CURRENT)->withPharPath('')->current(),
            'an empty path is a refusal through the consumer route, not an error',
        );

        $junk = tempnam(sys_get_temp_dir(), 'pharjunk');
        self::assertIsString($junk);
        file_put_contents($junk, 'not a phar');
        try {
            self::assertSame(
                Game::CURRENT,
                PharVersion::new(Game::TAG_PREFIX, Game::CURRENT)->withPharPath($junk)->current(),
                'an unreadable archive answers the fallback, never throws',
            );
        } finally {
            @unlink($junk);
        }
    }

    public function testAStampedArchiveReadsBackThroughTheConsumer(): void
    {
        $built = self::sealArchiveWithStamp('candy-tetris/v9.9.9');
        if ($built === null) {
            self::markTestSkipped('this host refuses to seal a phar (phar.readonly + no writable escape); environment, not regression');
        }

        try {
            self::assertSame(
                '9.9.9',
                PharVersion::new(Game::TAG_PREFIX, Game::CURRENT)->withPharPath($built)->current(),
                'the release namespace is decoration, and the leading v is normalized away exactly as the fleet prints it',
            );
        } finally {
            @unlink($built);
            @rmdir(dirname($built));
        }
    }

    public function testAnUnstampableArchiveMetadataReadsAsNull(): void
    {
        $built = self::sealArchiveWithStamp('release-0.2');
        if ($built === null) {
            self::markTestSkipped('this host refuses to seal a phar; environment, not regression');
        }

        try {
            self::assertNull(
                PharVersion::fromPharMetadata(Game::TAG_PREFIX, PharVersion::readMetadata($built)),
                'a stamp outside the tag family and the version grammar answers null',
            );
            self::assertSame(
                Game::CURRENT,
                PharVersion::new(Game::TAG_PREFIX, Game::CURRENT)->withPharPath($built)->current(),
                'a refused stamp falls back to CURRENT rather than printing the junk',
            );
        } finally {
            @unlink($built);
            @rmdir(dirname($built));
        }
    }

    public function testTheRuntimeReaderIsTheVendoredLibraryNotAForkedGrammar(): void
    {
        // The grammar lives in the library; the app carries only constants.
        $lib = self::vendoredPharVersionSource();
        if ($lib === null) {
            self::markTestSkipped('sugar-releases is not vendored (scripts/refresh-deps.php --mode=linked)');
        }
        self::assertStringContainsString("metadata['version']", $lib, 'the reader pulls the version key from archive metadata');
        self::assertStringContainsString('fromPharMetadata', $lib, 'the metadata refusal leg must stay in the library');
        self::assertStringContainsString('public static function normalizeStamp', $lib, 'the stamp grammar must stay public in the library');
        self::assertStringContainsString('public static function isStampable', $lib, 'the build-side gate is a library method, not a build-script invention');

        $game = file_get_contents(__DIR__ . '/../src/Game.php');
        self::assertIsString($game);
        self::assertStringNotContainsString('function normalizeStamp', $game, 'the retired copy must not regrow grammar on the consumer');
        self::assertStringNotContainsString('function versionFromMetadata', $game, 'the lenient app-side judge is retired; the lib grammar governs (P3-8c)');
        self::assertStringNotContainsString('function fromPharMetadata', $game, 'the consumer routes; it does not re-implement the reader');
    }

    public function testTheThreeTagSpellingsAgreeAndTheRoutingLegIsReal(): void
    {
        $build = file_get_contents(__DIR__ . '/../tools/build-phar.php');
        $game = file_get_contents(__DIR__ . '/../src/Game.php');
        self::assertIsString($build);
        self::assertIsString($game);

        // Builder side: the gate is required from the VENDORED file before any
        // autoload, so the check works even when the script runs standalone.
        self::assertStringContainsString(
            "'/vendor/sugarcraft/sugar-releases/src/PharVersion.php'",
            $build,
            'the builder must require the library from the vendored path (P3-8c)',
        );
        self::assertStringContainsString('require_once $pharVersion', $build, 'the gate must load the library it judges through');
        self::assertStringContainsString('PharVersion::isStampable(', $build, 'the build-time check is the library contract, not a regex copy');
        self::assertStringContainsString("'dev-build'", $build, 'the untagged identity stays the honest dev-build sentinel the library accepts');

        // One tag family, three spellings: the consumer constant, the builder
        // gate, and the describe match the derivation asks git for.
        self::assertSame(1, preg_match("/TAG_PREFIX = '([^']+)'/", $game, $tag), 'the consumer must define its tag prefix');
        self::assertSame(1, preg_match("/PharVersion::isStampable\('([^']+)'/", $build, $gate), 'the builder must gate through a literal tag family');
        self::assertSame($tag[1], $gate[1], 'consumer constant and builder gate must spell the tag family identically');
        self::assertStringContainsString(
            "escapeshellarg('" . $tag[1] . "v*')",
            $build,
            'the describe match, the tag constant and the builder gate are three spellings of one law',
        );

        // Routing: Game owns the constants and sends the answer through PharVersion.
        self::assertStringContainsString("CURRENT = 'dev-master'", $game, 'the fallback identity is the app constant');
        self::assertStringContainsString('PharVersion::new(', $game, 'the consumer must route through the library');
        self::assertStringContainsString('withPharPath', $game, 'the archive path must reach the library read');
        self::assertStringContainsString('->current()', $game, 'the answer is the library current-version projection');
        $seat = strpos($game, 'function runningVersion');
        self::assertIsInt($seat, 'the consumer keeps its runningVersion entry point');
        $tail = strpos($game, "\n    }", $seat);
        self::assertIsInt($tail, 'the runningVersion body must terminate at method indent');
        self::assertStringContainsString(
            'Phar::running(false)',
            substr($game, $seat, $tail - $seat),
            'inside the archive the identity is the running phar path — exactly what readMetadata wants',
        );
    }

    public function testTheRealBootRefusesAHostMissingTheExtensionFloor(): void
    {
        // candy-tetris-057: the phar channel has no composer gate, so bin
        // itself must name a missing mbstring/intl BEFORE loading anything.
        // `php -n` drops the ini-loaded extensions, and the refusal is
        // observable here (requireExtension-style: if a host still loads
        // both statically, there is nothing to refuse and we skip).
        $bare = self::runPhp(['-n', '-r', 'echo (int) extension_loaded("mbstring"), (int) extension_loaded("intl");']);
        self::assertSame(0, $bare[0]);
        if ($bare[1] === '11') {
            self::markTestSkipped('this host compiles mbstring+intl statically; -n cannot starve them');
        }

        $bin = realpath(__DIR__ . '/../bin/candy-tetris');
        self::assertIsString($bin);
        [$exit, $out, $err] = self::runPhp(['-n', $bin, '--version']);

        self::assertSame(1, $exit, 'a starved host must be refused with exit 1, got: ' . $err);
        self::assertSame('', $out, 'the refusal is stderr-only');
        self::assertMatchesRegularExpression(
            '/candy-tetris needs the PHP extension\(s\): (mbstring, intl|intl, mbstring|mbstring|intl)/',
            $err,
            'the refusal must name the missing extension(s) — not a mid-boot ICU fatal'
        );
    }

    public function testTheManifestSelfDescribesTheExtensionFloorAndTheBuildOutputDirIsIgnored(): void
    {
        // The same floor the preflight enforces must be declared, so a
        // composer install refuses at the door too (candy-tetris-057), and
        // local phar builds must not read as porcelain noise (candy-tetris-114).
        $composer = file_get_contents(__DIR__ . '/../composer.json');
        self::assertIsString($composer);
        self::assertStringContainsString('"ext-mbstring": "*"', $composer);
        self::assertStringContainsString('"ext-intl": "*"', $composer);

        $ignore = file_get_contents(__DIR__ . '/../.gitignore');
        self::assertIsString($ignore);
        self::assertStringContainsString('/dist/', $ignore, 'build-phar default output lives inside the package');
    }

    public function testARenamedPharBootsOnItsOwnArchiveIdentityNotItsName(): void
    {
        // candy-tetris-056: `mv candy-tetris.phar tetris` is the shape many
        // users pick. The guard answers via Phar::running(), so the archive
        // finds its bundled autoload under any external name. Bounded
        // synthetic mirror of the real guard (the real bin is name-agnostically
        // pinned in testTheBinaryCarriesTheStubShapeAndThePharGuard).
        $root = sys_get_temp_dir() . '/candy-tetris-renamed-' . getmypid() . '-' . uniqid('r', true);
        self::assertTrue(mkdir($root, 0o755, true));
        $phar = $root . '/tetris.phar';
        $renamed = $root . '/tetris';

        $builder = <<<'PHP'
<?php
$p = new Phar($argv[1]);
$p->setStub(
    "#!/usr/bin/env php\n<?php\n"
    . "\$running = \\Phar::running(false);\n"
    . "\$archive = \$running !== '' ? 'phar://' . \$running"
    . " : (str_ends_with(__FILE__, '.phar') ? 'phar://' . __FILE__ : '');\n"
    . "if (\$archive === '') { try { if (@\\Phar::loadPhar(__FILE__, 'synthetic') === true) { \$archive = 'phar://' . __FILE__; } } catch (\\Throwable) { \$archive = ''; } }\n"
    . "if (\$archive !== '' && is_file(\$archive . '/vendor/autoload.php')) { echo 'BOOTED ' . \$archive . PHP_EOL; exit(0); }\n"
    . "fwrite(STDERR, 'no archive identity' . PHP_EOL); exit(1);\n"
    . "__HALT_COMPILER();"
);
$p->startBuffering();
$p->addFromString('vendor/autoload.php', "<?php\n");
$p->stopBuffering();
PHP;
        $build = $root . '/build.php';
        self::assertGreaterThan(0, file_put_contents($build, $builder));
        @unlink($phar);

        try {
            [$exit, $out, $err] = self::runPhp(['-d', 'phar.readonly=0', $build, $phar]);
            self::assertSame(0, $exit, "synthetic seal must succeed, got: $err");
            self::assertTrue(copy($phar, $renamed));

            [$exit, $out, $err] = self::runPhp([$renamed]);
            self::assertSame(0, $exit, "the renamed phar must boot, got: $err");
            self::assertStringContainsString('BOOTED phar://' . $renamed, $out, 'the archive identity is the invoked path, not a .phar suffix');
        } finally {
            @unlink($renamed);
            @unlink($phar);
            @unlink($build);
            @rmdir($root);
        }
    }

    /**
     * Bytes of the vendored sugar-releases PharVersion, or null when the
     * dependency is not installed in this vendor tree (never a failure: a
     * published-mode sandbox simply has not linked it yet).
     */
    private static function vendoredPharVersionSource(): ?string
    {
        $path = __DIR__ . '/../vendor/sugarcraft/sugar-releases/src/PharVersion.php';
        if (!is_file($path)) {
            return null;
        }
        $bytes = file_get_contents($path);
        self::assertIsString($bytes);

        return $bytes;
    }

    /**
     * Seal a real one-file archive carrying $version as its metadata stamp.
     * A child process is required because phar.readonly defaults to 1; when
     * the host refuses, the answer is null and the caller SKIPS (never fails)
     * — an environment gap is not a regression.
     */
    private static function sealArchiveWithStamp(string $version): ?string
    {
        if (!extension_loaded('Phar')) {
            return null;
        }
        $root = sys_get_temp_dir() . '/candy-tetris-versiontest-' . uniqid('', true);
        if (!mkdir($root, 0o755, true)) {
            return null;
        }
        $target = $root . '/candy-tetris.phar';
        $maker = $root . '/make.php';
        $lines = [
            '<?php',
            '$phar = new Phar(' . var_export($target, true) . ", 0, 'candy-tetris.phar');",
            '$phar->startBuffering();',
            '$phar->addFromString(' . var_export('src/Fake.php', true) . ', ' . var_export("<?php\n", true) . ');',
            '$phar->setMetadata([' . var_export('version', true) . ' => ' . var_export($version, true) . ']);',
            '$phar->setStub(' . var_export('<?php __HALT_COMPILER();', true) . ');',
            '$phar->stopBuffering();',
            'echo ' . var_export("BUILT\n", true) . ';',
        ];
        if (file_put_contents($maker, implode("\n", $lines) . "\n") === false) {
            @unlink($maker);
            @rmdir($root);

            return null;
        }
        @unlink($target);

        // Bounded child; both pipes drained to EOF before judging (pipe-EOF law).
        $proc = proc_open(
            ['timeout', '30', PHP_BINARY, '-d', 'phar.readonly=0', $maker],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($proc)) {
            @unlink($maker);
            @rmdir($root);

            return null;
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        @unlink($maker);

        if ($exit !== 0 || !is_file($target)) {
            @unlink($target);
            @rmdir($root);

            return null;
        }
        unset($out, $err);

        return $target;
    }

    /**
     * @param list<string> $args
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function runPhp(array $args): array
    {
        $proc = proc_open(
            [PHP_BINARY, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    /**
     * One bounded child of the real build script. The unknown-option door is
     * the FIRST thing the script answers, before any guard touches git,
     * vendor, or the filesystem, so the run is hermetic in every mode.
     *
     * @param list<string> $args
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function runBuild(array $args): array
    {
        $script = realpath(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($script, 'sanity: the build script exists');

        return self::runScript($script, $args);
    }

    /**
     * @param list<string> $args
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function runScript(string $script, array $args): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'phar.readonly=0', $script, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($proc);
        // The child must not wait on us: close stdin immediately.
        fclose($pipes[0]);
        // Drain both pipes to EOF before judging (pipe-EOF law).
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }
}
