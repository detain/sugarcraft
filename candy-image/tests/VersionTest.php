<?php

declare(strict_types=1);

namespace SugarCraft\CandyImage\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CandyImage\Cli;
use SugarCraft\Releases\PharVersion;

/**
 * The stamp contract, from the consumer's side (P3-8c image leg).
 *
 * P3-8c retired the app-side `src/Support/Version.php` copy onto the shared
 * `SugarCraft\Releases\PharVersion`; the stamp grammar CLASSES are pinned
 * lib-side by sugar-releases' own `tests/PharVersionTest.php`, so this file
 * keeps only what belongs to the app: that a stamped archive round-trips
 * through this app's own tag family (release-normalize, dev-verbatim, and
 * junk-fallback — the candy-image-002 lesson: a source-text grep cannot hold
 * that contract, only a real \Phar mint can), that the consumer answers the
 * compiled version outside every archive, and the six concrete grammar
 * example rows whose sub-mechanisms the lib table does not spell literally
 * (prefix-without-v acceptance; the refusals dev-, dev-zzzzzzz, 1.2.3.4,
 * 9.9.9x, v, and a bare prefix; the directory path leg). Carrying them here
 * is app-side insurance, not a fork of the lib suite: the classes stay owned
 * by the library, and a future lib micro may absorb the rows.
 * The archive arms build a real phar via a child because the whole point is
 * the \Phar constructor's metadata read under the default `phar.readonly=1`.
 * They skip (never fail) when the host refuses to write archives at all — a
 * refusal is environment, not regression. Since candy-image-028 each skip
 * names the refusal cause recorded by the failed mint under the stable
 * marker line phar-archive-leg-skip (candy-image-028), and the three legs
 * are rostered in CALIBER_LEARNINGS.md, so a zero-phar run is detectable
 * rather than silent coverage evaporation.
 */
final class VersionTest extends TestCase
{
    /** @var list<string> */
    private array $dirs = [];

    /** The refusal cause recorded by the last mint, read by the named-cause skip. */
    private ?string $pharMintRefusal = null;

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

    public function testTheConsumerAnswersTheCompiledVersionWithoutAnArchive(): void
    {
        // The resolve('') shape the retired copy pinned: with no archive
        // pinned and nothing readable, the fallback stands — byte-for-byte.
        $this->assertSame(Cli::VERSION, PharVersion::new(Cli::TAG_PREFIX, Cli::VERSION)
            ->withPharPath('')
            ->current());
    }

    public function testAStampedArchiveReadsBackThroughTheConsumer(): void
    {
        $built = $this->mintConsumerArchive('candy-image/v9.9.9');
        if ($built === null) {
            $this->skipPharLegWithNamedCause();
        }

        // The round trip the runtime takes: Phar reads metadata['version']
        // from the archive path; the consumer's tag family strips to the
        // release, and the app's own compiled version stands behind it.
        $this->assertSame('9.9.9', PharVersion::new(Cli::TAG_PREFIX, Cli::VERSION)
            ->withPharPath($built)
            ->current());
    }

    public function testADevStampedArchiveReadsBackVerbatimBeatingTheFallback(): void
    {
        $built = $this->mintConsumerArchive('dev-1a2b3c4');
        if ($built === null) {
            $this->skipPharLegWithNamedCause();
        }

        // The README-promised dev channel: a dev identity is an honest stamp,
        // read verbatim — it must beat the compiled fallback, not vanish.
        $this->assertSame('dev-1a2b3c4', PharVersion::new(Cli::TAG_PREFIX, Cli::VERSION)
            ->withPharPath($built)
            ->current());
    }

    public function testAnUnstampableArchiveMetadataFallsBackToTheCompiledVersion(): void
    {
        $built = $this->mintConsumerArchive('banana');
        if ($built === null) {
            $this->skipPharLegWithNamedCause();
        }

        // A stamp outside the grammar is dropped, not half-parsed: the
        // metadata read answers null, and with nothing to print the consumer
        // stands on the compiled version — which is why tools/build-phar.php
        // refuses such stamps at build time instead of shipping this case.
        $this->assertNull(PharVersion::fromPharMetadata(Cli::TAG_PREFIX, PharVersion::readMetadata($built)));
        $this->assertSame(Cli::VERSION, PharVersion::new(Cli::TAG_PREFIX, Cli::VERSION)
            ->withPharPath($built)
            ->current());
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>
     */
    public static function retiredGrammarExampleRows(): array
    {
        return [
            'prefix without v accepted' => ['candy-image/9.9.9', '9.9.9'],
            'bare dev dash refused' => ['dev-', null],
            'dev non-hex run refused' => ['dev-zzzzzzz', null],
            'over-segmented version refused' => ['1.2.3.4', null],
            'trailing junk refused' => ['9.9.9x', null],
            // candy-image-015: a malevolent archive stamped with escape
            // bytes must meet the same refusal — the grammar is a closed
            // character set, so no sweep is needed on the version line.
            'escape bytes refused' => ["\x1b[2J", null],
            'bare v refused' => ['v', null],
            'bare prefix refused' => ['candy-image/', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retiredGrammarExampleRows')]
    public function testTheRetiredExampleRowsStillDecideTheSameWay(string $stamp, ?string $expected): void
    {
        // The concrete rows the app-side copy used to pin before P3-8c. The
        // lib's own suite holds the classes; these are the named edges.
        $this->assertSame($expected, PharVersion::normalizeStamp(Cli::TAG_PREFIX, $stamp));
    }

    public function testAReadableDirectoryIsNotAMetadataSource(): void
    {
        // The retired copy's directory-path leg: a path that exists but is
        // not a file never reaches the Phar constructor — the read answers
        // null rather than raising.
        $this->assertNull(PharVersion::readMetadata(sys_get_temp_dir()));
    }

    /**
     * Build a throwaway archive whose metadata carries $version via a child
     * (`php -d phar.readonly=0`), or return null when this host refuses —
     * recording the refusal cause in $pharMintRefusal (candy-image-028).
     */
    private function mintConsumerArchive(string $version): ?string
    {
        $this->pharMintRefusal = null;

        $dir = sys_get_temp_dir() . '/candyimage-versiontest-' . uniqid('', true);
        if (!mkdir($dir, 0o755, true) && !is_dir($dir)) {
            self::fail('cannot create the temp archive dir');
        }

        $this->dirs[] = $dir;
        $target = $dir . '/stamped.phar';

        $maker = $dir . '/make.php';
        file_put_contents($maker, implode("\n", [
            '<?php',
            '$phar = new Phar(' . var_export($target, true) . ', 0, \'candy-image.phar\');',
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
            $this->pharMintRefusal = 'proc_open could not launch the archive maker child';

            return null;
        }

        // Drain both pipes before waiting: the child writes a line and a
        // full 64 KiB stderr pipe would deadlock the wait otherwise.
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($process);

        if ($code !== 0) {
            $first = '';
            foreach (explode("\n", $stderr) as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $first = $line;

                    break;
                }
            }

            $this->pharMintRefusal = sprintf(
                'the archive maker child exited with code %d: %s',
                $code,
                mb_strimwidth($first === '' ? 'no stderr from the maker child' : $first, 0, 300, '\u{2026}')
            );

            return null;
        }

        if (!is_file($target)) {
            $this->pharMintRefusal = sprintf(
                'the maker child exited 0 but left no archive at %s',
                $target
            );

            return null;
        }

        return $target;
    }

    /**
     * The three archive legs' shared skip (candy-image-028): a refusal is
     * environment, not regression — but never a silent one. The marker is
     * greppable and the cause is whatever the failed mint recorded.
     */
    private function skipPharLegWithNamedCause(): void
    {
        $cause = $this->pharMintRefusal ?? 'the refusal cause was not recorded';

        $this->markTestSkipped(
            'phar-archive-leg-skip (candy-image-028) — named cause: ' . $cause
        );
    }
}
