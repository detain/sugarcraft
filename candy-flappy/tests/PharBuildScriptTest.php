<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\PharVersion;

/**
 * The phar packaging contract, pinned WITHOUT building an archive inside the
 * suite (a real build seals the whole vendor tree — the smoke bar runs in
 * tools/build-phar.php by hand). Three laws:
 *
 *  1. bin/candy-flappy is a VALID STUB: the build script refuses any other shape,
 *     and the archive guard candidate is what makes `php candy-flappy.phar` find
 *     its own vendor (the DST-1 law measured on PHP 8.3.6: a bare
 *     '/x.phar/entry' path is refused by is_file()).
 *  2. The build script fails fast (exit 2, usage on stderr, stdout clean) on
 *     options it does not know — the door its guard wording relies on.
 *  3. the runtime reader — the vendored sugar-releases PharVersion (P3-8c
 *     retired the app-side copy) — consumes exactly the metadata['version']
 *     field the builder stamps (DST-1), and the builder's grammar gate and
 *     the describe --match filter agree with the consumer's tag prefix;
 *     the consumer-side stamp legs (CURRENT fallback, line bytes,
 *     from-inside override) live in tests/VersionTest.php (flappy-30);
 *  4. the RENAMED, suffix-less archive boots through the Phar::mapPhar()
 *     door, whose alias the builder stamps — both sides pinned, and a
 *     faithful stub subprocess actually executes it (flappy-34).
 *  5. the PACKAGED SET carries the `lang/` catalogue and a built archive
 *     resolves translations from INSIDE itself (candy-flappy-STEP-03,
 *     findings -001/-003/-004): `src/Lang.php` reads `__DIR__ . '/../lang'`,
 *     so a lang-less phar silently emits dotted keys across every locale.
 *     Both arms drive the REAL build script through a hermetic scratch
 *     package (a verbatim copy of tools/build-phar.php at scratch/tools/),
 *     so dropping 'lang' from INCLUDE_ROOTS reddens the --list-files pin
 *     AND the boot-smoke pin — the suite never seals the linked vendor/.
 */
final class PharBuildScriptTest extends TestCase
{
    /** @var list<string> temp dirs holding synthetic stamped archives */
    private static array $stampDirs = [];

    /** @var list<string> temp dirs holding the scratch packaging fixture */
    private static array $scratchDirs = [];

    public static function tearDownAfterClass(): void
    {
        foreach (self::$stampDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }
        self::$stampDirs = [];
        foreach (self::$scratchDirs as $dir) {
            self::deleteTree($dir);
        }
        self::$scratchDirs = [];
    }

    private static function deleteTree(string $dir): void
    {
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }

    public function testTheBinaryCarriesTheStubShapeAndThePharGuard(): void
    {
        $bin = file_get_contents(__DIR__ . '/../bin/candy-flappy');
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
    }

    public function testTheRenamedPharDoorIsPinnedOnBothSides(): void
    {
        // flappy-34 (finding -083, fleet family): the renamed-download
        // identity (`wget … -O candy-flappy`, the composer bin-install shape)
        // boots through Phar::mapPhar(); the guard literal and the build's
        // archive alias are a PAIR — candy-code's measurement is that one
        // without the other is dead code — so both sides pin here, in the
        // same shape candy-kv and candy-gifview carry.
        $bin = file_get_contents(__DIR__ . '/../bin/candy-flappy');
        self::assertIsString($bin);
        self::assertStringContainsString("\\Phar::mapPhar('candy-flappy.phar')", $bin);

        $build = file_get_contents(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($build);
        self::assertStringContainsString("new Phar(\$outArg, 0, 'candy-flappy.phar')", $build);
    }

    public function testARenamedArchiveBootsThroughTheMapPharDoor(): void
    {
        // The subprocess law: a full-vendor build stays by hand (class
        // docblock), but the load-bearing bytes for THIS law are the stub —
        // bin/candy-flappy verbatim + __HALT_COMPILER — and the archive's
        // own vendor/autoload.php. The fixture seals exactly those against
        // the real alias and drops the `.phar` suffix, reproducing the
        // renamed-download recipe; pre-port both invocations answered
        // "cannot find composer autoload.php" with rc 1.
        if (!extension_loaded('phar')) {
            self::markTestSkipped('ext-phar unavailable');
        }

        $dir = sys_get_temp_dir() . '/flappy-renamed-phar-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o700, true), 'fixture dir must be creatable');
        $repoAutoload = realpath(__DIR__ . '/../vendor/autoload.php');
        self::assertIsString($repoAutoload, 'sanity: the checkout vendor exists');
        $archive = $dir . '/candy-flappy.phar';
        try {
            $gen = $dir . '/gen.php';
            file_put_contents($gen, implode("\n", [
                '<' . '?php',
                '$phar = new Phar($argv[3], 0, "candy-flappy.phar");',
                '$phar->startBuffering();',
                '$phar->addFromString("vendor/autoload.php", "<" . "?php require " . var_export($argv[2], true) . ";");',
                '$phar->setStub(file_get_contents($argv[1]) . ' . "'__HALT_COMPILER();'" . ');',
                '$phar->stopBuffering();',
                'echo "built\\n";',
            ]) . "\n");

            [$exit, $out, $err] = self::runPhp(['-d', 'phar.readonly=0', $gen, realpath(__DIR__ . '/../bin/candy-flappy'), $repoAutoload, $archive]);
            self::assertSame(0, $exit, "fixture build must succeed, got: $err$out");

            $bare = $dir . '/candy-flappy';
            self::assertTrue(rename($archive, $bare), 'renaming the archive away from .phar is the whole scenario');

            // The boot must NOT lean on the M6 bare-leg: the phpunit CWD
            // (the lib root) carries a real vendor/autoload.php, so a child
            // run there would boot even with no door at all. Run the fixture
            // from its own vendor-less directory — the mapPhar door is then
            // the only path that can answer, which is what makes the alias
            // mutation redden this arm.
            [$exit, $out] = self::runCwd($dir, [PHP_BINARY, $bare, '--version']);
            self::assertSame(0, $exit, 'php <bare-name> must boot via mapPhar');
            self::assertStringContainsString('candy-flappy', $out);

            if (PHP_OS_FAMILY !== 'Windows') {
                self::assertTrue(chmod($bare, 0o755), 'fixture must be executable');
                // The shebang path: exec the archive itself, no php binary.
                [$exit, $out, $err] = self::runCwd($dir, [$bare, '--version']);
                self::assertSame(0, $exit, "the shebang exec of a renamed archive must boot, got: $err");
                self::assertStringContainsString('candy-flappy', $out);
            }
        } finally {
            foreach (glob($dir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($dir);
        }
    }

    /**
     * One bounded child php run.
     *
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
     * A child run with an explicit working directory (the renamed-archive
     * boot must not inherit the phpunit CWD, whose vendor/ would boot it
     * through the bare-leg no matter what the door does).
     *
     * @param list<string>      $argv
     * @param array<string, string>|null $env replaced environment, when the boot pins a locale
     *
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private static function runCwd(string $cwd, array $argv, ?array $env = null): array
    {
        $proc = proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env,
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($proc), $out, $err];
    }

    public function testTheBuildScriptRefusesUnknownOptionsWithExitTwo(): void
    {
        [$exit, $out, $err] = self::runBuild(['--nope']);

        self::assertSame(2, $exit, 'an unknown option must refuse with exit 2, got: ' . $err);
        self::assertStringContainsString('unrecognized option --nope', $err);
        self::assertSame('', $out, 'refusals are stderr-only; stdout stays clean');
    }

    public function testTheBuilderRefusesAnUnstampableVersionBeforeAnyBuildWork(): void
    {
        // The grammar gate is the FIRST thing an explicit --version= meets:
        // the refusal must not leak a phar.readonly complaint behind it,
        // and stdout stays clean — the same door the unknown-option pin
        // guards. A 'release-0.2' stamp is exactly what the old builder
        // accepted and the runtime reader would then silently drop.
        [$exit, $out, $err] = self::runBuild(['--version=release-0.2']);

        self::assertSame(2, $exit, 'an un-stampable explicit version must refuse with exit 2, got: ' . $err);
        self::assertStringContainsString('not consumable', $err);
        self::assertStringNotContainsString('phar.readonly', $err, 'the grammar gate must sit BEFORE the readonly guard');
        self::assertSame('', $out, 'refusals are stderr-only; stdout stays clean');
    }

    public function testAStampedArchiveFeedsTheVendoredReader(): void
    {
        // The builder->reader chain, end to end: whatever metadata a build
        // stamps, the vendored PharVersion reads back stripped to the bare
        // reportable identity. The old lenient app copy kept the 'v'; the
        // strict family grammar strips it (the P3-8c delta candy-gifview
        // landed first).
        $built = self::stampArchive('candy-flappy/v1.2.3');
        if ($built === null) {
            $this->markTestSkipped('phar.readonly=0 unavailable even in a child — archive stamp legs cannot run here');
        }

        self::assertSame(
            '1.2.3',
            PharVersion::fromPharMetadata('candy-flappy/', PharVersion::readMetadata($built)),
            'the tag prefix and the v both strip on the round trip'
        );
        self::assertSame(
            'dev-abcdefa',
            PharVersion::normalizeStamp('candy-flappy/', 'dev-abcdefa'),
            'a dev-<hex> identity is reportable verbatim'
        );
        self::assertSame(
            'dev-build',
            PharVersion::normalizeStamp('candy-flappy/', 'candy-flappy/dev-build'),
            'the working-tree sentinel self-identifies rather than falling back — an honest identity, not a fake release'
        );
    }

    public function testTheVendoredReaderCarriesTheGrammarTheBuilderGatesOn(): void
    {
        $vendored = self::readVendoredPharVersion();

        // The builder gate calls isStampable and the consumer calls
        // normalizeStamp/fromPharMetadata on the SAME vendored bytes; if
        // the dependency ever vendors a different shape, these pins name
        // it before a silent grammar drift can.
        self::assertStringContainsString('public static function normalizeStamp', $vendored);
        self::assertStringContainsString('public static function isStampable', $vendored);
        self::assertStringContainsString('fromPharMetadata', $vendored);
        self::assertStringContainsString("metadata['version']", $vendored);
        self::assertStringContainsString('public function current', $vendored);
        self::assertStringContainsString('withPharPath', $vendored);
    }

    public function testTheConsumerFacadeCarriesTheDelegationWiring(): void
    {
        $facade = self::readConsumerFacade();

        // What the app owns is the wiring: the identity constants, the
        // PharVersion hand-off, the `php -n` empty-path arm, and the byte
        // --version line. The grammar members must NOT live here — a
        // reintroduced app-side reader is exactly the drift P3-8c retired,
        // and the family's single-grammar law fails closed on it. The
        // CURRENT literal is pinned by spelling (not just by symbol) so a
        // bogus re-stamp of the fallback cannot stay green suite-wide.
        self::assertStringContainsString("public const TAG_PREFIX = 'candy-flappy/';", $facade);
        self::assertStringContainsString("public const CURRENT = 'dev-master';", $facade);
        self::assertStringContainsString('PharVersion::new(', $facade);
        self::assertStringContainsString('->withPharPath(', $facade);
        self::assertStringContainsString("class_exists('Phar') ? \\Phar::running(false) : ''", $facade);
        self::assertStringContainsString("'candy-flappy ' . self::current()", $facade);
        self::assertStringNotContainsString('function versionFromMetadata', $facade);
        self::assertStringNotContainsString('const DEV_BUILD', $facade);
        self::assertStringNotContainsString('function fromPharMetadata', $facade);
    }

    public function testTheTagPrefixAgreesAcrossConsumerBuilderAndDescribe(): void
    {
        $facade = self::readConsumerFacade();
        $builder = self::readBuilder();

        // One tag prefix, three spellings: the consumer's constant, the
        // builder's isStampable argument, and the describe --match filter.
        // A single-file copy could not drift structurally; delegation made
        // this agreement pin load-bearing (the candy-gifview precedent).
        $consumerPrefix = [];
        self::assertSame(1, preg_match("/TAG_PREFIX = '([^']+)'/", $facade, $consumerPrefix));
        $builderPrefix = [];
        self::assertSame(1, preg_match("/PharVersion::isStampable\\('([^']+)'/", $builder, $builderPrefix));
        self::assertSame('candy-flappy/', $consumerPrefix[1]);
        self::assertSame(
            $consumerPrefix[1],
            $builderPrefix[1],
            'the builder gate no longer validates what the consumer tags'
        );

        self::assertStringContainsString(
            "escapeshellarg('" . $consumerPrefix[1] . "v*')",
            $builder,
            'the describe --match filter no longer agrees with the tag prefix'
        );
    }

    public function testThePackagedSetCarriesEveryLangCatalogueFile(): void
    {
        // STEP-03 (findings -001/-003/-004): src/Lang.php resolves its
        // catalogue through `__DIR__ . '/../lang'`, so an archive without
        // lang/ silently emits dotted keys across every locale — sugar-core's
        // lookup chain (exact → base → en → raw key) never errors. The
        // packaging arm drives the REAL build script (copied verbatim into a
        // scratch package) in --list-files mode: dropping 'lang' from
        // INCLUDE_ROOTS reddens this pin AND the boot arm below.
        $builder = self::readBuilder();
        self::assertStringContainsString(
            "const INCLUDE_ROOTS = ['bin', 'src', 'vendor', 'lang'];",
            $builder,
            "INCLUDE_ROOTS must carry 'lang' — the catalogue is data the archive ships",
        );

        $scratch = self::scratchPackage();
        if ($scratch === null) {
            self::markTestSkipped('scratch package could not be assembled on this host');
        }

        [$exit, $out, $err] = self::runPhp([
            '-d', 'phar.readonly=0', $scratch . '/tools/build-phar.php', '--vendor=monorepo', '--list-files',
        ]);
        self::assertSame(0, $exit, "--list-files must succeed against the scratch package: $err");

        $packaged = array_values(array_filter(
            explode("\n", trim($out)),
            static fn (string $line): bool => str_starts_with($line, 'lang/'),
        ));
        sort($packaged);

        $onDisk = array_map(
            static fn (string $path): string => 'lang/' . basename($path),
            glob(__DIR__ . '/../lang/*.php') ?: [],
        );
        sort($onDisk);

        self::assertNotEmpty($onDisk, 'sanity: the checkout carries lang catalogues');
        self::assertSame(
            $onDisk,
            $packaged,
            'the archive must package every catalogue the checkout ships, and nothing else '
            . '(the plan body counted 16; disk carries ' . count($onDisk) . ' — disk governs)',
        );
        self::assertContains('lang/en.php', $packaged);
    }

    public function testTheBuiltArchiveBootsResolvingTranslationsFromInsideItself(): void
    {
        // The functional arm: build the scratch package through the REAL
        // script and drive the sealed archive. --help answers before the
        // NoTty preflight, so the boot is pipe-safe, and LANG=de proves the
        // bytes came from the archive's own lang/ — a lang-less phar would
        // print the raw key 'flappy.bin.usage' instead (the silent failure
        // this step exists to make impossible).
        if (!extension_loaded('phar')) {
            self::markTestSkipped('ext-phar unavailable');
        }
        $scratch = self::scratchPackage();
        if ($scratch === null) {
            self::markTestSkipped('scratch package could not be assembled on this host');
        }

        $archive = $scratch . '/dist/candy-flappy.phar';
        [$exit, $out, $err] = self::runPhp([
            '-d', 'phar.readonly=0', $scratch . '/tools/build-phar.php',
            '--vendor=monorepo', '--out=' . $archive,
        ]);
        self::assertSame(0, $exit, "scratch build must succeed: $err$out");
        self::assertFileExists($archive);

        // Vendorless CWD: the archive's own vendor is then the only autoload
        // door (the renamed-arm law above), so a filesystem leak cannot keep
        // this green.
        $boot = $scratch . '/boot';
        self::assertTrue(is_dir($boot) || mkdir($boot, 0o700, true), 'boot dir must be creatable');

        [$exit, $help, $helpErr] = self::runCwd($boot, [PHP_BINARY, $archive, '--help'], [
            'PATH' => (string) getenv('PATH'),
            'LANG' => 'de',
        ]);
        self::assertSame(0, $exit, "the built archive must boot --help, got: $helpErr");
        self::assertStringContainsString('Schlagen', $help, 'the flap legend must render in German from inside the archive');
        self::assertStringNotContainsString('bin.usage', $help, 'the raw-key symptom of a lang-less archive must not appear');
        self::assertStringNotContainsString('r restart', $help, 'the English legend must not survive under de');

        [$exit, $version] = self::runCwd($boot, [PHP_BINARY, $archive, '--version'], [
            'PATH' => (string) getenv('PATH'),
        ]);
        self::assertSame(0, $exit, 'the built archive must answer --version');
        self::assertStringContainsString('candy-flappy', $version);

        // Class-identity evidence: the rendered-German bytes above already
        // reddened under the no-lang mutation (the boot answered the raw key
        // 'flappy.bin.usage' — see the STEP log), but the sharpest statement
        // of the leak this arm exists to kill is ReflectionClass: the booted
        // SugarCraft\Flappy\Lang MUST be defined inside the archive. The
        // checkout's composer autoload classmaps that very class to the
        // working tree, so an archive loader armed BEFORE composer's require
        // loses the race (composer registers with $prepend=true) and the
        // class resolves from disk — measured 2026-12-16, and the reason
        // scratchPackage() requires composer FIRST and prepends after.
        $reflect = $boot . '/reflect-lang.php';
        self::assertNotFalse(file_put_contents(
            $reflect,
            "<?php\n"
            . "require 'phar://' . \$argv[1] . '/vendor/autoload.php';\n"
            . "echo (new ReflectionClass('SugarCraft\\\\Flappy\\\\Lang'))->getFileName();\n",
        ), 'reflect probe must be writable');
        [$exit, $langFile] = self::runCwd($boot, [PHP_BINARY, $reflect, $archive], [
            'PATH' => (string) getenv('PATH'),
        ]);
        self::assertSame(0, $exit, "the reflect probe must run, got: $langFile");
        self::assertStringStartsWith('phar://', $langFile, 'the booted Lang class must be defined INSIDE the archive, not by the checkout classmap');
    }

    /**
     * Assemble a scratch package the REAL build script can run against:
     * tools/build-phar.php and bin/candy-flappy copied verbatim from the
     * checkout, src/ and lang/ copied wholesale, and a vendor/ whose stub
     * autoload resolves SugarCraft\Flappy\ from INSIDE the archive while
     * delegating every other namespace to the checkout's installed
     * dependencies (the same technique the renamed-archive arm uses). The
     * scratch is not a git repository, so the build runs under
     * --vendor=monorepo — the integrity door is the one thing this fixture
     * deliberately does not model; the symlink guard still stands, which is
     * why every entry is a real copy, never a link. Returns the scratch
     * root, or null when the host cannot assemble it.
     */
    private static function scratchPackage(): ?string
    {
        $package = realpath(__DIR__ . '/..');
        if ($package === false) {
            return null;
        }
        $root = sys_get_temp_dir() . '/flappy-scratch-phar-' . bin2hex(random_bytes(6));
        if (!mkdir($root . '/tools', 0o700, true)) {
            return null;
        }
        self::$scratchDirs[] = $root;

        $copyFile = static function (string $from, string $to) use (&$copyFile): ?bool {
            $bytes = @file_get_contents($from);
            if ($bytes === false) {
                return false;
            }
            if (!is_dir(dirname($to)) && !@mkdir(dirname($to), 0o700, true)) {
                return false;
            }

            return file_put_contents($to, $bytes) !== false;
        };

        if ($copyFile($package . '/tools/build-phar.php', $root . '/tools/build-phar.php') !== true) {
            return null;
        }
        if ($copyFile($package . '/bin/candy-flappy', $root . '/bin/candy-flappy') !== true) {
            return null;
        }
        if (!self::copyTree($package . '/src', $root . '/src')) {
            return null;
        }
        if (!self::copyTree($package . '/lang', $root . '/lang')) {
            return null;
        }
        // The grammar gate reads the vendored PharVersion (and its Version
        // sibling) at its packaged path before any build work.
        foreach (['PharVersion.php', 'Version.php'] as $release) {
            if ($copyFile(
                $package . '/vendor/sugarcraft/sugar-releases/src/' . $release,
                $root . '/vendor/sugarcraft/sugar-releases/src/' . $release,
            ) !== true) {
                return null;
            }
        }

        $repoAutoload = realpath($package . '/vendor/autoload.php');
        if ($repoAutoload === false) {
            return null;
        }
        // The stub is the archive's vendor/autoload.php: SugarCraft\Flappy\
        // resolves INSIDE the archive (that is the whole point of the pin —
        // the catalogue read rides the same phar:// layout), and every other
        // namespace delegates to the checkout's installed dependencies.
        // ORDER IS LOAD-BEARING: the checkout's composer autoload classmaps
        // SugarCraft\Flappy\* to the WORKING TREE, and composer's ClassLoader
        // registers with $prepend=true (autoload_real.php) — measured on this
        // host, an archive loader armed BEFORE the composer require loses the
        // race and a lang-less archive kept rendering German from the
        // checkout's lang/, keeping the boot arm falsely green under
        // mutation. So composer is required FIRST, and the archive loader is
        // PREPENDED after it (spl_autoload_register third arg true), which
        // measurably wins: ReflectionClass::getFileName() then names a
        // phar:// path. The bytes are assembled with concatenation, not a
        // heredoc, so the single-quoted PHP literals below stay exactly as
        // the generated file needs them.
        $stub = '<?php' . "\n"
            . 'require ' . var_export($repoAutoload, true) . ';' . "\n"
            . 'spl_autoload_register(static function (string $class): void {' . "\n"
            . "    if (!str_starts_with(\$class, 'SugarCraft\\\\Flappy\\\\')) {" . "\n"
            . '        return;' . "\n"
            . '    }' . "\n"
            . "    \$path = __DIR__ . '/../src/' . str_replace('\\\\', '/', substr(\$class, strlen('SugarCraft\\\\Flappy\\\\'))) . '.php';" . "\n"
            . '    if (is_file($path)) {' . "\n"
            . '        require $path;' . "\n"
            . '    }' . "\n"
            . '}, true, true);' . "\n";
        if (!is_dir($root . '/vendor') && !mkdir($root . '/vendor', 0o700, true)) {
            return null;
        }
        if (file_put_contents($root . '/vendor/autoload.php', $stub) === false) {
            return null;
        }

        return $root;
    }

    private static function copyTree(string $from, string $to): bool
    {
        // The root itself is not an item of the iterator below (SKIP_DOTS
        // starts at the children), so it must exist before the first copy.
        if (!is_dir($to) && !@mkdir($to, 0o700, true)) {
            return false;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($items as $item) {
            $target = $to . '/' . $items->getSubPathname();
            if ($item->isDir()) {
                if (!is_dir($target) && !@mkdir($target, 0o700, true)) {
                    return false;
                }
                continue;
            }
            if (!@copy($item->getPathname(), $target)) {
                return false;
            }
        }

        return true;
    }

    private static function readVendoredPharVersion(): string
    {
        $path = realpath(__DIR__ . '/../vendor/sugarcraft/sugar-releases/src/PharVersion.php');
        if ($path === false) {
            self::markTestSkipped('sugar-releases is not vendored (scripts/refresh-deps.php --mode=linked)');
        }

        $bytes = file_get_contents($path);
        self::assertIsString($bytes, 'sanity: the vendored reader is readable');

        return $bytes;
    }

    private static function readConsumerFacade(): string
    {
        $path = realpath(__DIR__ . '/../src/Support/Version.php');
        self::assertIsString($path, 'sanity: the consumer facade exists');

        $bytes = file_get_contents($path);
        self::assertIsString($bytes, 'sanity: the consumer facade is readable');

        return $bytes;
    }

    private static function readBuilder(): string
    {
        $path = realpath(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($path, 'sanity: the build script exists');

        $bytes = file_get_contents($path);
        self::assertIsString($bytes, 'sanity: the build script is readable');

        return $bytes;
    }

    /**
     * Build a throwaway archive whose metadata carries $version and whose
     * single entry is the real src/Support/Version.php, via a child
     * (`php -d phar.readonly=0`), or return null when this host refuses.
     * The archive is registered for cleanup by the caller's parent test.
     */
    private static function stampArchive(string $version): ?string
    {
        $dir = tempnam(sys_get_temp_dir(), 'flappy-stamp-');
        if ($dir === false) {
            return null;
        }
        @unlink($dir);
        if (!mkdir($dir, 0o755, true)) {
            return null;
        }
        self::$stampDirs[] = $dir;

        $target = $dir . '/stamped.phar';
        $versionFile = realpath(__DIR__ . '/../src/Support/Version.php');
        if ($versionFile === false) {
            return null;
        }
        $maker = $dir . '/make.php';
        file_put_contents($maker, implode("\n", [
            '<?php',
            '$phar = new Phar(' . var_export($target, true) . ', 0, \'candy-flappy.phar\');',
            '$phar->startBuffering();',
            '$phar->addFromString(\'version.php\', file_get_contents(' . var_export($versionFile, true) . '));',
            '$phar->setMetadata([\'version\' => ' . var_export($version, true) . ']);',
            '$phar->setStub("<?php __HALT_COMPILER();");',
            '$phar->stopBuffering();',
            'echo "BUILT\\n";',
        ]));

        $proc = proc_open(
            ['timeout', '30', PHP_BINARY, '-d', 'phar.readonly=0', $maker],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($proc)) {
            return null;
        }
        // Drain both pipes to EOF before judging (pipe-EOF law).
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        if ($code !== 0 || !is_file($target)) {
            // Host cannot write archives: the caller's skip is the disclosure.
            return null;
        }

        return $target;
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

        return self::runPhp(['-d', 'phar.readonly=0', $script, ...$args]);
    }
}
