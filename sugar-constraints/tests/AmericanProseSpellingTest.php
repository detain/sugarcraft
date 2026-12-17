<?php

declare(strict_types=1);

namespace SugarCraft\Constraints\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * sugar-constraints-027 (STEP-18 sweep): the repository spelling law is
 * American English across prose, comments and docs, and this lib's twelve
 * British spellings landed respelled in the same sweep. This census fails
 * loudly if any of those stems (the behaviour / normalise / centre families
 * the finding cites) ever reappears in the package's tracked text — the
 * README pass and the solver reworks each mint new comment prose, which is
 * exactly how the originals survived unnoticed.
 *
 * Shipped identifiers keep their spelling on purpose — the public surface is
 * already American (`centerPaneId`, `centerMinCols`) and the compat test's
 * method name predates the law — so names are allowlisted, and the census
 * separately proves the American dock identifiers still live, which is the
 * "identifiers untouched" half of the finding's acceptance. The corpus is
 * walked by directory (not by git) so the census is byte-stable in any
 * checkout; composer vendors and phpunit caches are third-party or
 * generated, hence pruned.
 */
final class AmericanProseSpellingTest extends TestCase
{
    /**
     * Shipped identifiers exempt from the American rule. Longest entries
     * first so sequential stripping cannot shred them.
     */
    private const ALLOWED_IDENTIFIERS = [
        'testDefaultFlagsPreserveLegacyBehaviour',
    ];

    /**
     * American dock identifiers whose survival the census must prove: the
     * respell sweep touches prose only, so renaming either would be a
     * public-API break smuggled in under a spelling fix.
     */
    private const AMERICAN_IDENTIFIERS = [
        'centerPaneId',
        'centerMinCols',
    ];

    /** Census applies to these text file kinds. */
    private const TEXT_EXTENSIONS = ['php', 'md', 'json', 'xml'];

    /** Generated/third-party directories pruned from the walk. */
    private const SKIP_DIRECTORIES = ['vendor', '.phpunit.cache', '.phpunit'];

    public function testLibraryTextCarriesNoUnallowlistedBritishSpellings(): void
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

    public function testTheAmericanDockIdentifiersSurviveTheRespell(): void
    {
        $dockPath = realpath(__DIR__ . '/../src/Dock/DockLayout.php');
        $this->assertIsString($dockPath, 'DockLayout.php must be walkable for the identifier survival pin.');

        $dock = (string) file_get_contents($dockPath);
        $missing = array_values(array_filter(
            self::AMERICAN_IDENTIFIERS,
            static fn (string $name): bool => !str_contains($dock, $name),
        ));

        $this->assertSame(
            [],
            $missing,
            'the public DockLayout identifiers are American by contract; a respell sweep must not rename them.'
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

    public function testTheCensusFindsBritishSpellingsWhenTheyArePresent(): void
    {
        $sample = 'The beh' . 'aviour pivots while the c' . 'entre normal' . 'ises.';

        $this->assertSame(['behaviour', 'normalis', 'centre'], $this->flaggedStemsIn($sample));
    }

    /**
     * Flagged letter-pair stems, assembled so no single source line spells a
     * whole stem (a complete one here would trip this very census). The trio
     * mirrors the finding's cited defect families exactly.
     *
     * @return list<string>
     */
    private function stems(): array
    {
        return [
            'beh' . 'aviour',
            'normal' . 'is',
            'c' . 'entre',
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
