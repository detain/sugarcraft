<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Releases\PharVersion;

/**
 * The phar packaging contract, pinned WITHOUT building the real archive
 * inside the suite (a full build seals the whole vendor tree — the smoke bar
 * runs in tools/build-phar.php by hand). Three laws:
 *
 *  1. bin/candy-minesweeper is a VALID STUB: the build script refuses any other shape,
 *     and the archive guard candidate is what makes `php candy-minesweeper.phar` find
 *     its own vendor (the DST-1 law measured on PHP 8.3.6: a bare
 *     '/x.phar/entry' path is refused by is_file()).
 *  2. The build script fails fast (exit 2, usage on stderr, stdout clean) on
 *     options it does not know — the door its guard wording relies on.
 *  3. The version consumer (P3-8c: the hand-copied Support\Version retired
 *     onto the vendored sugar-releases PharVersion) answers the compiled
 *     fallback outside every archive, refuses every un-stampable path, and
 *     the bin's tag family agrees with the builder's gate — the stamp
 *     grammar itself is pinned lib-side, NOT re-forked here.
 */
final class PharBuildScriptTest extends TestCase
{
    public function testTheBinaryCarriesTheStubShapeAndThePharGuard(): void
    {
        $bin = file_get_contents(__DIR__ . '/../bin/candy-minesweeper');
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
            'the renamed-phar identity leg must read the magic bytes, not the name (msw-22, candy-tetris-056 lineage)',
        );
    }

    public function testTheBuildScriptRefusesUnknownOptionsWithExitTwo(): void
    {
        [$exit, $out, $err] = self::runBuild(['--nope']);

        self::assertSame(2, $exit, 'an unknown option must refuse with exit 2, got: ' . $err);
        self::assertStringContainsString('unrecognized option --nope', $err);
        self::assertSame('', $out, 'refusals are stderr-only; stdout stays clean');
    }

    public function testTheVersionConsumerAnswersTheFallbackOutsideEveryArchive(): void
    {
        // P3-8c consumer-contract arm (the retired copy's grammar tables now
        // live as lib pins in sugar-releases PharVersionTest; only what
        // belongs to the app is kept here).
        $bin = (string) file_get_contents(__DIR__ . '/../bin/candy-minesweeper');
        self::assertSame(
            1,
            preg_match("/const TAG_PREFIX = '([^']+)'/", $bin, $tag),
            'the bin carries exactly one tag-family const',
        );
        self::assertSame(
            1,
            preg_match("/const CURRENT = '([^']+)'/", $bin, $cur),
            'the bin carries exactly one fallback const',
        );
        self::assertSame('candy-minesweeper/', $tag[1], 'the tag family is the app namespace (bumping it must be deliberate)');
        self::assertSame('dev-master', $cur[1], 'the compiled fallback is the loose-checkout answer (bumping it must be deliberate)');

        $empty = PharVersion::new($tag[1], $cur[1], 'candy-minesweeper')->withPharPath('')->current();
        self::assertSame($cur[1], $empty, 'an empty archive path is the non-archive answer, never an error');

        $junk = tempnam(sys_get_temp_dir(), 'pharjunk');
        self::assertIsString($junk);
        file_put_contents($junk, 'not a phar');
        try {
            self::assertSame(
                $cur[1],
                PharVersion::new($tag[1], $cur[1], 'candy-minesweeper')->withPharPath($junk)->current(),
                'an unreadable archive answers the fallback, never throws',
            );
        } finally {
            @unlink($junk);
        }
    }

    public function testTheBinPrintsThroughTheSharedConsumerAndTheBuilderGatesOnIt(): void
    {
        $bin = (string) file_get_contents(__DIR__ . '/../bin/candy-minesweeper');
        $build = (string) file_get_contents(__DIR__ . '/../tools/build-phar.php');

        // Front end: the --version leg routes through the shared class.
        self::assertStringContainsString('use SugarCraft\Releases\PharVersion;', $bin);
        self::assertStringContainsString(
            "PharVersion::new(TAG_PREFIX, CURRENT, 'candy-minesweeper')->line()",
            $bin,
            'the emitted line must come from the shared consumer, spelled with the bin consts',
        );

        // Back end: the builder requires the vendored class and gates every
        // stamp — explicit and derived — through isStampable before Guard 1.
        self::assertStringContainsString("'/vendor/sugarcraft/sugar-releases/src/PharVersion.php'", $build);
        self::assertStringContainsString('require_once $pharVersion;', $build);
        self::assertStringContainsString('if ($version !== null) {', $build, 'the explicit leg is gated before any build work');
        self::assertStringContainsString("\$assertStampable(\$version, 'explicit');", $build);
        self::assertStringContainsString("\$assertStampable(\$version, 'derived');", $build);
        self::assertLessThan(
            (int) strpos($build, 'Guard 1'),
            (int) strpos($build, "\$assertStampable(\$version, 'explicit');"),
            'the explicit refusal must precede the phar.readonly guard — a stamp check cannot depend on writability',
        );
        $vendor = __DIR__ . '/../vendor/sugarcraft/sugar-releases/src/PharVersion.php';
        if (!is_file($vendor)) {
            self::markTestSkipped('sugar-releases is not vendored (scripts/refresh-deps.php --mode=linked)');
        }
        $lib = (string) file_get_contents($vendor);
        self::assertStringContainsString('public static function normalizeStamp', $lib, 'the gate must speak the reader\'s own grammar');
        self::assertStringContainsString('public static function isStampable', $lib);

        // Agreement: one tag family across bin, builder gate, and tag probe.
        $cliGate = preg_match("/PharVersion::isStampable\\('([^']+)'/", $build, $gate);
        self::assertSame(1, $cliGate, 'the builder must gate on a named tag family');
        preg_match("/const TAG_PREFIX = '([^']+)'/", $bin, $tag);
        self::assertSame($tag[1], $gate[1], 'builder gate and runtime reader must name the SAME tag family');
        self::assertStringContainsString(
            "escapeshellarg('" . $tag[1] . "v*')",
            $build,
            'the describe --match probe must filter on the same family the reader strips',
        );
    }

    public function testTheBuilderRefusesAnUnstampableVersionBeforeAnyBuildWork(): void
    {
        // The explicit gate answers before Guard 1, so this stays hermetic
        // even under the suite's default phar.readonly=1 host.
        if (!is_file(__DIR__ . '/../vendor/sugarcraft/sugar-releases/src/PharVersion.php')) {
            self::markTestSkipped('sugar-releases is not vendored (scripts/refresh-deps.php --mode=linked)');
        }

        [$exit, $out, $err] = self::runBuild(['--version=release-0.2']);

        self::assertSame(2, $exit, 'an un-stampable explicit version must refuse with exit 2, got: ' . $err);
        self::assertStringContainsString('not consumable', $err);
        self::assertStringNotContainsString('phar.readonly', $err, 'the refusal must precede the writability guard');
        self::assertSame('', $out, 'refusals are stderr-only; stdout stays clean');
    }

    public function testAStampedArchiveReadsBackThroughTheConsumer(): void
    {
        // Round trip on a REAL stamped archive (php -d phar.readonly=0 child;
        // metadata read under the suite's own readonly=1 is impossible). The
        // release flow always stamps the app's own tag family; the shared
        // grammar strips the tag and its leading v — the retired copy printed
        // 'v9.9.9', the canonical answer is '9.9.9' (disclosed in P3-8c).
        $built = self::stampArchive('candy-minesweeper/v9.9.9');
        if ($built === null) {
            self::markTestSkipped('this host refuses to write phar archives');
        }
        try {
            [$tag, $cur] = self::binVersionConsts();
            self::assertSame(
                '9.9.9',
                PharVersion::new($tag, $cur, 'candy-minesweeper')->withPharPath($built)->current(),
                'the stamped identity must read back, not the compiled fallback',
            );
        } finally {
            @unlink($built);
        }
    }

    public function testAnUnstampableArchiveMetadataReadsAsTheFallback(): void
    {
        $built = self::stampArchive('release-0.2');
        if ($built === null) {
            self::markTestSkipped('this host refuses to write phar archives');
        }
        try {
            [$tag, $cur] = self::binVersionConsts();
            self::assertNull(
                PharVersion::fromPharMetadata($tag, PharVersion::readMetadata($built)),
                'a stamp the grammar refuses answers null, never a partial read',
            );
            self::assertSame(
                $cur,
                PharVersion::new($tag, $cur, 'candy-minesweeper')->withPharPath($built)->current(),
                'a refused stamp must never print as a version — the fallback does',
            );
        } finally {
            @unlink($built);
        }
    }

    public function testAForeignFamilyStampAnswersTheFallback(): void
    {
        // Tag-family agreement, non-vacuous: the retired copy returned this
        // verbatim; the shared grammar refuses it because no consumer of the
        // candy-minesweeper/ family may report another package's release.
        $built = self::stampArchive('sugar-releases/v1.2.3');
        if ($built === null) {
            self::markTestSkipped('this host refuses to write phar archives');
        }
        try {
            [$tag, $cur] = self::binVersionConsts();
            self::assertSame(
                $cur,
                PharVersion::new($tag, $cur, 'candy-minesweeper')->withPharPath($built)->current(),
                'a foreign tag family on our artifact must read as the fallback',
            );
        } finally {
            @unlink($built);
        }
    }

    public function testARenamedPharBootsOnItsOwnArchiveIdentityNotItsName(): void
    {
        // msw-22: `mv candy-minesweeper.phar minesweeper` answers neither
        // Phar::running() nor the .phar-suffix probe. The magic-byte leg
        // (Phar::loadPhar on __FILE__) must. Bounded synthetic mirror of
        // the real guard — same three identities, same phar:// addressing;
        // the real bin text is pinned in the stub-shape test above, and
        // the real artifact is smoke-booted by hand at closeout.
        $root = sys_get_temp_dir() . '/candy-msw-renamed-' . getmypid() . '-' . uniqid('r', true);
        self::assertTrue(mkdir($root, 0o755, true));
        $phar = $root . '/minesweeper.phar';
        $renamed = $root . '/minesweeper';

        $builder = <<<'PHP'
<?php
$p = new Phar($argv[1]);
$p->setStub(
    "#!/usr/bin/env php\n<?php\n"
    . "\$running = \\Phar::running(false);\n"
    . "\$archive = \$running !== '' ? 'phar://' . \$running"
    . " : (str_ends_with(__FILE__, '.phar') ? 'phar://' . __FILE__ : '');\n"
    . "if (\$archive === '') { try { if (@\\Phar::loadPhar(__FILE__, 'candy-minesweeper-synthetic') === true) { \$archive = 'phar://' . __FILE__; } } catch (\\UnexpectedValueException | \\PharException) { \$archive = ''; } }\n"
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
            [$exit, , $err] = self::runPhp(['-d', 'phar.readonly=0', $build, $phar]);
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

    public function testTheRealGuardRefusesByNameWhenNoAutoloadExists(): void
    {
        // msw-22 / finding 091: a stray copy of bin with no composer tree
        // anywhere above it must answer the named stderr refusal with a
        // non-zero exit — never a silent zero, never a PHP fatal.
        $root = sys_get_temp_dir() . '/candy-msw-iso-' . getmypid() . '-' . uniqid('i', true);
        self::assertTrue(mkdir($root . '/bin', 0o755, true));
        $bin = $root . '/bin/candy-minesweeper';
        self::assertTrue(copy((string) realpath(__DIR__ . '/../bin/candy-minesweeper'), $bin));

        try {
            if (is_file('/autoload.php')) {
                self::markTestSkipped('/autoload.php exists on this host; the isolation probe is not hermetic');
            }
            [$exit, $out, $err] = self::runPhp([$bin, '--help']);
            self::assertSame(1, $exit, 'a missing autoload must exit non-zero, stdout was: ' . $out);
            self::assertSame('', $out, 'the refusal is stderr-only');
            self::assertStringContainsString('cannot find composer autoload.php', $err);
        } finally {
            @unlink($bin);
            @rmdir($root . '/bin');
            @rmdir($root);
        }
    }

    public function testTheGzArmRefusesFailedCompressionBeforeTouchingTheArtifact(): void
    {
        // msw-22 / finding 068: compress() can answer false; the old arm
        // dereferenced it and unlinked the good artifact on its way out.
        // Pin the refusal shape in the script text (sealing a real GZ
        // archive belongs to the by-hand smoke bar, not the suite).
        $script = file_get_contents(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($script);
        $positions = [
            'compress call'   => strpos($script, '$phar->compress('),
            'instanceof arm'  => strpos($script, '$compressed instanceof \Phar'),
            'refusal exit'    => strpos($script, 'uncompressed artifact kept'),
            'replacing rename' => strpos($script, "rename(\$outArg . '.gz', \$outArg)"),
        ];
        foreach ($positions as $what => $pos) {
            self::assertIsInt($pos, "the GZ arm must carry: $what");
        }
        self::assertLessThan($positions['instanceof arm'], $positions['compress call'], 'compress() runs first, then the refusal checks');
        self::assertLessThan($positions['refusal exit'], $positions['instanceof arm']);
        self::assertLessThan($positions['replacing rename'], $positions['refusal exit'], 'a failed compression must refuse before any rename can eat the artifact');
        self::assertStringNotContainsString(
            "unlink(\$outArg);\n    rename",
            $script,
            'no unlink-before-rename window may exist — rename overwrites atomically on POSIX',
        );
    }

    public function testIncludeRootsCarriesTheLangDirectory(): void
    {
        // msw-22 / finding 017: an archive sealed without lang/ boots
        // green and renders English-only forever. The constant is a
        // build-time script literal, so pin it from the script text —
        // requiring build-phar.php would seal a real archive.
        $script = file_get_contents(__DIR__ . '/../tools/build-phar.php');
        self::assertIsString($script);
        self::assertSame(
            1,
            preg_match('/const INCLUDE_ROOTS = \[([^\]]*)\];/', $script, $m),
            'INCLUDE_ROOTS must stay a single-line literal for this pin',
        );
        self::assertStringContainsString("'lang'", $m[1], 'lang/ must ship inside the archive or every locale dies silently');
        self::assertStringContainsString("'bin'", $m[1]);
        self::assertStringContainsString("'src'", $m[1]);
        self::assertStringContainsString("'vendor'", $m[1]);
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

    /**
     * The bin's two identity consts, extracted from the bin's own text so
     * every pin here reads the SAME strings the runtime assembles.
     *
     * @return array{0: string, 1: string} tag prefix, compiled fallback
     */
    private static function binVersionConsts(): array
    {
        $bin = (string) file_get_contents(\dirname(__DIR__) . '/bin/candy-minesweeper');
        self::assertSame(1, preg_match("/const TAG_PREFIX = '([^']+)'/", $bin, $tag));
        self::assertSame(1, preg_match("/const CURRENT = '([^']+)'/", $bin, $cur));

        return [$tag[1], $cur[1]];
    }

    /**
     * Build ONE stamped archive through a phar-writing child; null when the
     * host refuses (phar.readonly cannot be widened for this process). The
     * stub is a bare __HALT_COMPILER — this pins the metadata READ path, not
     * the boot path (that is the renamed-phar arm above).
     */
    private static function stampArchive(string $version): ?string
    {
        $dir = sys_get_temp_dir() . '/candy-msw-stamp-' . getmypid() . '-' . uniqid('s', true);
        if (!mkdir($dir, 0o755, true)) {
            return null;
        }
        $target = $dir . '/stamped.phar';
        $maker = $dir . '/make.php';

        $script = "<?php\n"
            . "\$phar = new Phar(" . var_export($target, true) . ", 0, 'candy-minesweeper.phar');\n"
            . "\$phar->startBuffering();\n"
            . "\$phar->addFromString('x.txt', 'x');\n"
            . "\$phar->setMetadata(['version' => " . var_export($version, true) . "]);\n"
            . "\$phar->setStub(\"<?php __HALT_COMPILER();\");\n"
            . "\$phar->stopBuffering();\n"
            . "echo \"BUILT\\n\";\n";
        file_put_contents($maker, $script);

        [$exit, , $err] = self::runPhp(['-d', 'phar.readonly=0', $maker]);
        @unlink($maker);
        if ($exit !== 0 || !is_file($target)) {
            @rmdir($dir);

            return null;
        }
        // Remember the dir so the caller's unlink lands inside it.
        return $target;
    }
}
