<?php

declare(strict_types=1);

namespace SugarCraft\Minesweeper\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * candy-minesweeper-012 / -014 (STEP-12 sweep): the repository spelling law is
 * American English across prose, comments and docs, so this census fails
 * loudly if a British-style spelling (any flagged letter pair outside an
 * allowlisted name) ever reappears in tracked library text.
 *
 * Shipped identifiers keep their spelling on purpose — renaming them would
 * break the public surface and test-method names for no behavior gain — so
 * the names below are allowlisted and nothing else may carry the pairs. The
 * corpus is walked by directory (not by git) so the census is byte-stable in
 * any checkout; composer vendors and phpunit caches are third-party or
 * generated, hence pruned. See also ReadmeInvocationTruthTest.
 */
final class AmericanProseSpellingTest extends TestCase
{
    /**
     * Library names exempt from the American rule (shipped identifiers).
     * Longest entries first so sequential stripping cannot shred them.
     */
    private const ALLOWED_IDENTIFIERS = [
        'testColoursAreStrippedWhenTheAuthoritySaysNoColour',
        'testColourStripStillWinsOverTheLightArm',
        'testTheBinaryWiresTheFleetColourAuthority',
        'testStatusLineHonoursTheActiveLocale',
        'testHelpFooterHonoursTheActiveLocale',
        'testClockIsCancelledAfterTheBoardIsOver',
        'setBoardColourOverride',
        'boardColourOverride',
        'colourBoards',
        'colourBin',
    ];

    /** Census applies to these text file kinds. */
    private const TEXT_EXTENSIONS = ['php', 'md', 'json', 'xml', 'tape'];

    /** Generated/third-party directories pruned from the walk. */
    private const SKIP_DIRECTORIES = ['vendor', '.phpunit.cache', '.phpunit'];

    public function testLibraryTextCarriesNoUnallowlistedBrESpellings(): void
    {
        $offenders = [];
        foreach ($this->corpusFiles() as $path) {
            $text = str_replace(self::ALLOWED_IDENTIFIERS, ' ', (string) file_get_contents($path));
            foreach ($this->flaggedStemsIn($text) as $stem) {
                $offenders[] = basename($path) . ' [' . $stem . '] first on line ' . $this->firstOffendingLine($text, $stem);
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'British-style spelling found in prose; the fleet law is American English (identifiers are allowlisted above).'
        );
    }

    public function testEveryAllowlistedNameStillLivesInTheLibrary(): void
    {
        $haystack = '';
        foreach ($this->corpusFiles() as $path) {
            $haystack .= (string) file_get_contents($path);
        }

        $missing = array_values(array_filter(
            self::ALLOWED_IDENTIFIERS,
            static fn (string $name): bool => !str_contains($haystack, $name),
        ));

        $this->assertSame(
            [],
            $missing,
            'allowlist roster is stale: these exempt names no longer exist — drop them from the roster.'
        );
    }

    public function testTheCensusFindsBrESpellingsWhenTheyArePresent(): void
    {
        $sample = 'The col' . 'our palette stays gre' . 'y until the board is over.';

        $this->assertSame(['colour', 'grey'], $this->flaggedStemsIn($sample));
    }

    /**
     * Flagged letter-pair stems, assembled so no single source line spells a
     * whole stem (a complete one here would trip this very census).
     *
     * @return list<string>
     */
    private function stems(): array
    {
        return [
            'hon' . 'our',
            'col' . 'our',
            'neigh' . 'bour',
            'cancel' . 'led',
            'memo' . 'is',
            'custom' . 'is',
            'to' . 'wards',
            'gr' . 'ey',
            'c' . 'entre',
            'label' . 'l',
            'recogn' . 'is',
        ];
    }

    /**
     * @return list<string> stems present in $text, case-insensitively
     */
    private function flaggedStemsIn(string $text): array
    {
        $lowered = strtolower($text);
        $hits = [];
        foreach ($this->stems() as $stem) {
            if (str_contains($lowered, $stem)) {
                $hits[] = $stem;
            }
        }

        return $hits;
    }

    private function firstOffendingLine(string $text, string $stem): int
    {
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $index => $line) {
            if (str_contains(strtolower($line), $stem)) {
                return $index + 1;
            }
        }

        return 0;
    }

    /**
     * Every walkable text source of the library as absolute paths, minus
     * skipped directories and this guard itself.
     *
     * @return list<string>
     */
    private function corpusFiles(): array
    {
        $root = realpath(__DIR__ . '/..');
        $this->assertIsString($root);

        $skip = static fn (SplFileInfo $current): bool => !(
            $current->isDir() && in_array($current->getFilename(), self::SKIP_DIRECTORIES, true)
        );

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                $skip,
            ),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        $files = [];
        foreach ($iterator as $entry) {
            /** @var SplFileInfo $entry */
            if ($entry->getFilename() === 'AmericanProseSpellingTest.php') {
                continue; // exempt: it legitimately names the pairs it hunts
            }

            if (!in_array(strtolower($entry->getExtension()), self::TEXT_EXTENSIONS, true)) {
                continue;
            }

            $files[] = $entry->getPathname();
        }

        sort($files);

        return $files;
    }
}
