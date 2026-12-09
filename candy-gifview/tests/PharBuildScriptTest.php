<?php

declare(strict_types=1);

namespace SugarCraft\GifView\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A light net for the phar packaging surface (lane PHE). It deliberately does
 * NOT build an archive inside the suite — a real build needs a clean published
 * vendor/ and writes to disk, neither of which belongs in a unit run. What it
 * pins is the three laws that, if broken, would make a published .phar silently
 * misbehave:
 *
 *  1. the bin shim is a valid archive stub (shebang + open tag) and carries an
 *     archive-aware autoload guard (both 'phar://' and 'Phar::running' — the
 *     measured PHP 8.3 rule that the stub and the required-from-inside
 *     contexts name the archive through different identities);
 *  2. tools/build-phar.php exists and refuses an unknown option with exit 2
 *     BEFORE touching the archive (so a typo cannot start a half-build);
 *  3. the version SOURCE agrees: the build stamps metadata['version'] and the
 *     runtime reader — the vendored sugar-releases PharVersion (P3-8c retired
 *     the app-side copy) — consumes exactly that field (DST-1),
 *     wired through Cli::runningVersion() into a --version/-v arm that stands
 *     in front of every decode and Program boot — the app is image-heavy, so
 *     the archive answers these two flags even where playback needs a tty.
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

    /**
     * The stamp grammar now lives in ONE class the whole fleet shares; this
     * test reads its real vendored bytes so the agreement pins below judge the
     * shipping code, not a remembered copy.
     */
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
        $bin = $this->readAppFile('bin/candy-gifview');

        // The build refuses unless the stub begins with the shebang+<?php
        // shape; pin the same precondition the build script checks for.
        self::assertTrue(
            str_starts_with($bin, "#!/usr/bin/env php\n<?php"),
            'bin/candy-gifview no longer starts with the shebang+<?php stub shape',
        );
        // The autoload guard must resolve BOTH phar identities, not just one.
        self::assertStringContainsString('phar://', $bin);
        self::assertStringContainsString('Phar::running', $bin);
        // A bare (un-prefixed) '/x.phar/entry' path fails is_file in PHP 8.3 —
        // every archive-entry probe must ride the phar:// stream wrapper (the
        // renamed-boot arm adds legitimate PREFIXED '.phar/vendor' reads, so
        // the law is per-line, not substring-ambient).
        foreach (explode("\n", $bin) as $line) {
            if (str_contains($line, '.phar/vendor')) {
                self::assertStringContainsString(
                    'phar://',
                    $line,
                    'an archive-entry probe without the phar:// prefix: ' . trim($line),
                );
            }
        }
        // Renamed suffix-less boot law: the alias the guard maps must equal
        // the alias the builder stamps, or the suffix-less identity misses.
        self::assertSame(
            1,
            preg_match("/mapPhar\('([^']+)'\)/", $bin, $binAlias),
            'the guard lost its Phar::mapPhar() renamed-boot candidate',
        );
        $build = $this->readAppFile('tools/build-phar.php');
        self::assertSame(
            1,
            preg_match('/new Phar\(\$outArg, 0, \'([^\']+)\'\)/', $build, $buildAlias),
            'the builder no longer stamps a fixed archive alias',
        );
        self::assertSame(
            $buildAlias[1],
            $binAlias[1],
            'phar alias drift between guard and builder kills the renamed boot',
        );
        // The shim still delegates every branch to the testable Cli::main().
        self::assertStringContainsString('GifView\\Cli::main(', $bin);
        // Locale lands before the first message is formatted (DM3 wiring).
        self::assertStringContainsString('T::setLocale(\SugarCraft\Core\I18n\T::detect());', $bin);
    }

    public function testTheBuildScriptRefusesUnknownOptionsBeforeBuilding(): void
    {
        $build = $this->readAppFile('tools/build-phar.php');

        self::assertStringContainsString('unrecognized option', $build);
        // The unknown-option arm and the phar.readonly guard both bail with 2.
        self::assertStringContainsString('exit(2)', $build);
        // The stub is bin/candy-gifview verbatim with __HALT_COMPILER();.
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
        // Producer gate (gifview-05, P3-8c seat): every stamp — explicit or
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
        self::assertStringContainsString("'dev-' .", $build);
        // The artifact lands in dist/, which the lib .gitignore keeps out of
        // git — phar builds are disposable, never committed bytes.
        self::assertStringContainsString('/dist/candy-gifview.phar', $build);
        self::assertStringContainsString('/dist/', $this->readAppFile('.gitignore'));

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
        self::assertStringContainsString("CURRENT = '0.1.0'", $cli);
        self::assertStringContainsString("token === '--version'", $cli);
        self::assertStringContainsString("'candy-gifview ' . self::runningVersion()", $cli);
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
        $cmd = [
            'timeout', '15', \PHP_BINARY,
            realpath(__DIR__ . '/../tools/build-phar.php') ?: __DIR__ . '/../tools/build-phar.php',
            '--version=release-0.2',
        ];
        $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($proc, 'could not start the builder child');

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        // The grammar gate sits BEFORE the phar.readonly guard: the refusal
        // must name the version, proving no runtime flag was ever consulted.
        $this->assertSame(2, $code, "builder said: {$err}");
        $this->assertStringContainsString('not consumable', $err);
        $this->assertStringNotContainsString('phar.readonly', $err);
        $this->assertSame('', $out);
    }
}
