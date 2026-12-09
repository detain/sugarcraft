<?php

declare(strict_types=1);

namespace SugarCraft\Flappy\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Flappy\Support\Version;
use SugarCraft\Releases\PharVersion;

/**
 * The stamp contract, from the consumer's side (flappy-30; P3-8c).
 *
 * The grammar itself — trimming, stripping the tag prefix once, the
 * dev-(hex|build) family, the refusal set — lives in sugar-releases and
 * is pinned there by sugar-releases/tests/PharVersionTest. This file
 * keeps only what the app owns: the facade answers CURRENT outside every
 * archive, a stamped archive reads back through candy-flappy's own tag
 * prefix (in-process, and from inside the phar where the stamp overrides
 * CURRENT — the one branch the consumer exists to serve, the DST-1 lie's
 * antidote), and metadata the grammar refuses never prints as a version.
 *
 * Archive legs build real throwaway phars through a child (`php -d
 * phar.readonly=0`); reading metadata and executing a built archive are
 * both allowed under readonly. A host that refuses to write archives
 * skips these legs — a skip, never a silent pass.
 */
final class VersionTest extends TestCase
{
    /** @var list<string> temp directories holding throwaway archives */
    private array $archiveDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->archiveDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink((string) $file);
            }

            @rmdir($dir);
        }

        $this->archiveDirs = [];
    }

    public function testTheFacadeAnswersCurrentOutsideEveryArchive(): void
    {
        // A phpunit process never lives inside an archive; with the empty
        // path arm (withPharPath('') -> no metadata -> fallback) this
        // pins the whole host-less answer in one call.
        self::assertSame(Version::CURRENT, Version::current(), 'outside an archive CURRENT is the whole answer');
        self::assertSame(
            "candy-flappy " . Version::CURRENT . "\n",
            Version::line(),
            'the --version line is the app name and the answer, byte for byte'
        );
    }

    public function testAnUnopenablePathAnswersNullNeverThrows(): void
    {
        self::assertNull(PharVersion::fromPharMetadata(Version::TAG_PREFIX, PharVersion::readMetadata('')), 'an empty path is a refusal, not an error');

        $junk = tempnam(sys_get_temp_dir(), 'flappyjunk');
        self::assertIsString($junk);
        try {
            file_put_contents($junk, 'not a phar');
            self::assertNull(
                PharVersion::fromPharMetadata(Version::TAG_PREFIX, PharVersion::readMetadata($junk)),
                'an unreadable archive answers null, never throws'
            );
        } finally {
            @unlink($junk);
        }
    }

    public function testAStampedArchiveReadsBackThroughTheConsumer(): void
    {
        $built = $this->stampArchive('candy-flappy/v9.9.9');
        if ($built === null) {
            $this->markTestSkipped('this host refuses to write phar archives');
        }

        // Strict-grammar family delta (P3-8c): the tag prefix AND the 'v'
        // both strip; the old lenient app copy kept the 'v'.
        self::assertSame(
            '9.9.9',
            PharVersion::new(Version::TAG_PREFIX, Version::CURRENT)->withPharPath($built)->current(),
            'a stamped archive drives --version, stripped to the bare release'
        );
    }

    public function testAStampedArchiveDrivesTheFacadeFromInsideIt(): void
    {
        $built = $this->stampArchive('candy-flappy/v9.9.9');
        if ($built === null) {
            $this->markTestSkipped('this host refuses to write phar archives');
        }

        // Production shape: the stub maps the archive and runs a boot
        // entry, exactly like bin/candy-flappy inside a built phar, so
        // Phar::running() answers the host path and the metadata stamp
        // overrides CURRENT from inside. A consumer that ignored the
        // stamp (the DST-1 lie) echoes 'dev-master' here and reddens.
        $child = proc_open(
            ['timeout', '30', PHP_BINARY, $built],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($child);

        // Drain both pipes to EOF before judging (pipe-EOF law).
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($child);

        self::assertSame(0, $code, 'the from-inside child must boot cleanly, got: ' . $err);
        self::assertSame('9.9.9', $out, 'inside a stamped phar, current() must report the stripped stamp');
    }

    public function testUnstampableMetadataReadsAsNullAndFallsBack(): void
    {
        $built = $this->stampArchive('release-0.2');
        if ($built === null) {
            $this->markTestSkipped('this host refuses to write phar archives');
        }

        self::assertNull(
            PharVersion::fromPharMetadata(Version::TAG_PREFIX, PharVersion::readMetadata($built)),
            'a stamp outside the grammar answers null'
        );
        self::assertSame(
            Version::CURRENT,
            PharVersion::new(Version::TAG_PREFIX, Version::CURRENT)->withPharPath($built)->current(),
            "...and the consumer then falls back to CURRENT — exactly the lie tools/build-phar.php's gate refuses to bake"
        );
    }

    /**
     * Build a throwaway archive whose metadata carries $version, packed
     * with the real facade AND its vendored PharVersion plus the sibling
     * Version next to a boot entry, via a child (`php -d phar.readonly=0`);
     * return the target path or null when this host refuses. The sibling
     * ships because PharVersion's `DEV_PREFIX` constant initializer names
     * `SugarCraft\Releases\Version`, and instantiating the reader resolves
     * every declared constant — the same way a real release phar carries
     * the whole package and its autoloader.
     */
    private function stampArchive(string $version): ?string
    {
        $dir = tempnam(sys_get_temp_dir(), 'flappy-versiontest-');
        if ($dir === false) {
            return null;
        }

        @unlink($dir);
        if (!mkdir($dir, 0o755, true)) {
            return null;
        }

        $this->archiveDirs[] = $dir;

        $facade = realpath(__DIR__ . '/../src/Support/Version.php');
        $pharVersion = realpath(__DIR__ . '/../vendor/sugarcraft/sugar-releases/src/PharVersion.php');
        $releasesVersion = realpath(__DIR__ . '/../vendor/sugarcraft/sugar-releases/src/Version.php');
        if ($facade === false || $pharVersion === false || $releasesVersion === false) {
            return null;
        }

        $target = $dir . '/stamped.phar';
        $maker = $dir . '/make.php';
        $boot = "<?php\n"
            . "require 'phar://candy-flappy.phar/Version.php';\n"
            . "require 'phar://candy-flappy.phar/PharVersion.php';\n"
            . "require 'phar://candy-flappy.phar/version.php';\n"
            . "echo \\SugarCraft\\Flappy\\Support\\Version::current();\n";

        file_put_contents($maker, implode("\n", [
            '<?php',
            '$phar = new Phar(' . var_export($target, true) . ', 0, \'candy-flappy.phar\');',
            '$phar->startBuffering();',
            '$phar->addFromString(\'Version.php\', file_get_contents(' . var_export($releasesVersion, true) . '));',
            '$phar->addFromString(\'PharVersion.php\', file_get_contents(' . var_export($pharVersion, true) . '));',
            '$phar->addFromString(\'version.php\', file_get_contents(' . var_export($facade, true) . '));',
            '$phar->addFromString(\'boot.php\', ' . var_export($boot, true) . ');',
            '$phar->setMetadata([\'version\' => ' . var_export($version, true) . ']);',
            '$phar->setStub("<?php Phar::mapPhar(\'candy-flappy.phar\'); require \'phar://candy-flappy.phar/boot.php\'; __HALT_COMPILER();");',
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
}
