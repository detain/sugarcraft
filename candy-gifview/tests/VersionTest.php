<?php

declare(strict_types=1);

namespace SugarCraft\GifView\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\GifView\Cli;
use SugarCraft\Releases\PharVersion;

/**
 * The stamp contract, from the consumer's side (gifview-05; P3-8c).
 *
 * P3-8c retired the app-side `src/Support/Version.php` copy onto the shared
 * `SugarCraft\Releases\PharVersion`; the stamp grammar itself is pinned
 * lib-side by sugar-releases' own `tests/PharVersionTest.php` (per the full
 * table on the tag-stripping/strip-once arms — trimming, prefix-strip-once,
 * the dev-(hex|build) family, and the drop list), so this file keeps ONLY
 * what belongs to the app: that the consumer answers CURRENT outside every
 * archive, that a stamped archive round-trips through the app's own tag
 * prefix, and that metadata the grammar refuses never prints as a version.
 * The archive arms build a real phar via a child because the whole point is
 * the \Phar constructor's metadata read under the default `phar.readonly=1`
 * (host phar.write=0). They skip (never fail) when the host refuses to write
 * archives at all — a refusal is environment, not regression.
 */
final class VersionTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink((string) $file);
            }

            @rmdir($dir);
        }

        $this->dirs = [];
    }

    public function testRunningVersionFallsBackOutsideEveryArchive(): void
    {
        // A loose-file checkout reports the compiled constant: no phar is
        // running, and the fallback is exactly the CURRENT the --version
        // leg prints.
        $this->assertSame(Cli::CURRENT, Cli::runningVersion());
    }

    public function testAStampedArchiveReadsBackThroughTheConsumer(): void
    {
        $built = $this->stampArchive('candy-gifview/v9.9.9');
        if ($built === null) {
            $this->markTestSkipped('this host refuses to write phar archives');
        }

        // The round trip the runtime takes: Phar reads metadata['version']
        // from the archive path; the consumer's tag family strips to the
        // release, and the app's own CURRENT stands behind it.
        $this->assertSame('9.9.9', PharVersion::new(Cli::TAG_PREFIX, Cli::CURRENT)
            ->withPharPath($built)
            ->current());
    }

    public function testAnUnstampableArchiveMetadataReadsAsNull(): void
    {
        $built = $this->stampArchive('release-0.2');
        if ($built === null) {
            $this->markTestSkipped('this host refuses to write phar archives');
        }

        // A stamp outside the grammar is dropped, not half-parsed: the
        // metadata read answers null, and with nothing to print the consumer
        // stands on CURRENT — which is why tools/build-phar.php refuses such
        // stamps at build time instead of shipping this case.
        $this->assertNull(PharVersion::fromPharMetadata(Cli::TAG_PREFIX, PharVersion::readMetadata($built)));
        $this->assertSame(Cli::CURRENT, PharVersion::new(Cli::TAG_PREFIX, Cli::CURRENT)
            ->withPharPath($built)
            ->current());
    }

    /**
     * Build a throwaway archive whose metadata carries $version via a child
     * (`php -d phar.readonly=0`), or return null when this host refuses.
     */
    private function stampArchive(string $version): ?string
    {
        $dir = sys_get_temp_dir() . '/gifview-versiontest-' . uniqid('', true);
        if (!mkdir($dir, 0o755, true) && !is_dir($dir)) {
            self::fail('cannot create the temp archive dir');
        }

        $this->dirs[] = $dir;
        $target = $dir . '/stamped.phar';

        $maker = $dir . '/make.php';
        file_put_contents($maker, implode("\n", [
            '<?php',
            '$phar = new Phar(' . var_export($target, true) . ', 0, \'candy-gifview.phar\');',
            '$phar->startBuffering();',
            '$phar->addFromString(\'x.txt\', \'x\');',
            '$phar->setMetadata([\'version\' => ' . var_export($version, true) . ']);',
            '$phar->setStub("<?php __HALT_COMPILER();");',
            '$phar->stopBuffering();',
            'echo "BUILT\n";',
        ]));

        $process = proc_open(
            ['timeout', '30', \PHP_BINARY, '-d', 'phar.readonly=0', $maker],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (!is_resource($process)) {
            return null;
        }

        // Drain both pipes before waiting: the child writes a line and a
        // full 64 KiB stderr pipe would deadlock the wait otherwise.
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($code !== 0 || !is_file($target)) {
            // Host cannot write archives: the caller's skip is the disclosure.
            return null;
        }

        return $target;
    }
}
