<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Keeps campaign jargon out of the maintained surfaces of this library.
 *
 * Audit-and-fix campaigns leave residue when their identifiers — issue ids,
 * round/lane/weld tags, internal project names — are pasted into comments
 * and docs. None of them parse for a reader who meets this library on its
 * own, so a sweep scrubbed them all. This census is what keeps zero at zero:
 * any reintroduced token reddens the run that introduces it.
 *
 * The walk deliberately EXCLUDES CALIBER_LEARNINGS.md and docs/PORTING.md.
 * Their section headings are dated historical records, and campaign
 * attribution there is the accepted genre (a lesson's provenance is part of
 * the lesson; the porting ledger is the sanctioned home of the migration
 * vocabulary the README used to carry).
 *
 * Two pattern tiers, because the surfaces differ in what they owe a reader:
 * - PATTERNS walks every maintained surface (src, tests, examples, README).
 * - LEDGER_PATTERNS walks the PUBLISHED surface only (README + examples):
 *   register ids, gate tags and planning-tree pointers. src/ and tests/
 *   still carry register citations as maintenance provenance until their
 *   own audit steps retire them, so policing them here would redden the
 *   suite on code this step does not own.
 */
final class JargonCensusTest extends TestCase
{
    /**
     * One pattern per campaign-token class. Each demands a continuation
     * character after its label, so none can match its own spelling inside
     * this file's regex literals. Byte notation such as 0x07 is also safe:
     * the hex digits sit inside a word, so the leading boundary never lands
     * before an embedded "E" + digits, and 0x-prefixed numbers never carry
     * a bare issue-id shape.
     *
     * @var array<string,string>
     */
    private const PATTERNS = [
        'issue id'          => '/\bE[0-9]{3}\b/',
        'round tag'         => '/\bround-[0-9]/',
        'lane tag'          => '/\blane-[a-z0-9]/',
        'weld tag'          => '/\bWELD-[A-Z0-9]/',
        'fleet project id'  => '/\bcrush_[a-z0-9]/',
        'docs campaign id'  => '/\bdocs[-]fix\b/',
    ];

    /**
     * Porting-ledger vocabulary: internal audit-register ids, campaign gate
     * tags, planning-tree pointers and series step tags. A Packagist
     * consumer cannot resolve any of them, so they are struck from the
     * published surface (README + examples) and live on only in
     * docs/PORTING.md and CALIBER_LEARNINGS.md. Same self-match safety as
     * PATTERNS: each requires a digit or letter where its own spelling has
     * a bracket.
     *
     * @var array<string,array{0:string,1:string}> label => [pattern, matching sample]
     */
    private const LEDGER_PATTERNS = [
        'register finding id' => ['/finding[ -]sugar-ansi-parser-[0-9]{3}|\bfinding[ -][0-9]{3}\b/', 'pinned by finding sugar-ansi-parser-003 and finding 004'],
        'gate tag'            => ['/\bgate G[0-9]/', 'renamed (finding 029, gate G4)'],
        'audit trace ref'     => ['/\bAUD-[0-9]/', 'the trace row AUD-6 r42'],
        'planning-tree ptr'   => ['/UPSTREAM-(?:PLAN|TRACE)/', 'see UPSTREAM-PLAN.md and reviews/UPSTREAM-TRACE.tsv'],
        'series step tag'     => ['/\bsap-[0-9]/', 'the cutover (sap-06)'],
    ];

    /** @var list<string> scan roots, relative to the library directory */
    private const ROOTS = ['src', 'tests', 'examples'];

    public function testTheCensusWalkActuallySeesTheMaintainedSurfaces(): void
    {
        $files = $this->maintainedFiles();
        $names = array_map(static fn (string $path): string => basename($path), $files);

        self::assertGreaterThanOrEqual(
            30,
            count($files),
            'the census walk must keep finding the maintained sources; a shrunken walk silently launders jargon back in',
        );
        foreach (['Parser.php', 'Transitions.php', 'ParserTest.php', 'debug.php', 'README.md'] as $expected) {
            self::assertContains($expected, $names, "the census walk lost {$expected}");
        }
    }

    public function testMaintainedSurfacesCarryNoCampaignJargon(): void
    {
        $offenders = [];
        $root = self::libraryRoot();

        foreach ($this->maintainedFiles() as $file) {
            $lines = file($file);
            self::assertIsArray($lines, "unreadable maintained surface: {$file}");

            $relative = ltrim(substr($file, strlen($root)), '/');
            foreach ($lines as $index => $line) {
                foreach (self::PATTERNS as $label => $pattern) {
                    if (preg_match($pattern, $line) === 1) {
                        $offenders[] = sprintf('%s:%d [%s] %s', $relative, $index + 1, $label, trim($line));
                    }
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "campaign jargon reintroduced on a maintained surface:\n" . implode("\n", $offenders),
        );
    }

    public function testTheLedgerPatternsDetectTheirOwnTokenFamilies(): void
    {
        foreach (self::LEDGER_PATTERNS as $label => [$pattern, $sample]) {
            self::assertSame(
                1,
                preg_match($pattern, $sample),
                "the ledger pattern for {$label} must match a real occurrence of its family",
            );
        }
    }

    public function testThePublishedSurfaceCarriesNoPortingLedgerJargon(): void
    {
        $offenders = [];
        $root = self::libraryRoot();

        foreach ($this->publishedFiles() as $file) {
            $lines = file($file);
            self::assertIsArray($lines, "unreadable published surface: {$file}");

            $relative = ltrim(substr($file, strlen($root)), '/');
            foreach ($lines as $index => $line) {
                foreach (self::LEDGER_PATTERNS as $label => [$pattern, $sample]) {
                    if (preg_match($pattern, $line) === 1) {
                        $offenders[] = sprintf('%s:%d [%s] %s', $relative, $index + 1, $label, trim($line));
                    }
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            "porting-ledger jargon reintroduced on the published surface (its home is docs/PORTING.md):\n" . implode("\n", $offenders),
        );
    }

    public function testThePortingLedgerLivesWhereTheReadmePoints(): void
    {
        $root = self::libraryRoot();
        $readme = file_get_contents($root . '/README.md');
        self::assertIsString($readme);
        self::assertStringContainsString(
            'docs/PORTING.md',
            $readme,
            'the README must point at the porting ledger that carries the migration vocabulary',
        );
        self::assertFileExists($root . '/docs/PORTING.md');

        foreach ($this->maintainedFiles() as $file) {
            self::assertStringNotContainsString(
                'docs/PORTING.md',
                $file,
                'the ledger is the sanctioned exception home; a walk that sweeps it in reddens legitimate provenance rows',
            );
        }
    }

    /**
     * @return list<string> absolute paths of every PHP/Markdown file under
     *                     the scan roots, plus the library README
     */
    private function maintainedFiles(): array
    {
        $root = self::libraryRoot();
        $files = [$root . '/README.md'];

        foreach (self::ROOTS as $directory) {
            $walker = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            foreach ($walker as $entry) {
                if ($entry->isFile() && preg_match('/\.(?:php|md)$/', $entry->getFilename()) === 1) {
                    $files[] = $entry->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    /**
     * The surface a Packagist consumer reads first: the README and the
     * examples it links. docs/ and CALIBER_LEARNINGS.md are excluded on
     * purpose — they are the ledger's home, not a violation of it.
     *
     * @return list<string>
     */
    private function publishedFiles(): array
    {
        $root = self::libraryRoot();
        $files = [$root . '/README.md'];

        $walker = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root . '/examples', RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($walker as $entry) {
            if ($entry->isFile() && preg_match('/\.(?:php|md)$/', $entry->getFilename()) === 1) {
                $files[] = $entry->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    private static function libraryRoot(): string
    {
        return \dirname(__DIR__);
    }
}
