<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The SI-44 provenance census + the Concerns trait-usage census
 * (sugar-image-019 + sugar-image-066).
 *
 * SI-44's standing law: every src file names its lineage — a real upstream
 * cite, "Mirrors no upstream — SugarCraft addition", or a named
 * "Provenance"/"Upstream equivalent" sentence — and the roster check
 * (grep -L 'Mirrors\|Upstream equivalent\|Provenance' over the src tree)
 * stays empty. The 2026-12-13 CONV audit found seven files that landed
 * after the 2026-11-13 census stamp with no guard to notice; this test is
 * that guard: the next provenance-less file goes red here, not at the next
 * audit.
 *
 * The trait legs pin the QA census (finding 066): each Concerns trait is
 * named by at least one test outside this census file and `use`d by exactly
 * its rostered consumers, so a consumer quietly dropping out of a trait's
 * contract — or a new consumer joining unrostered — reddens the run.
 */
final class SrcProvenanceCensusTest extends TestCase
{
    /** The SI-44 roster-check alternation (grep BRE Mirrors\|Upstream equivalent\|Provenance). */
    private const PROVENANCE_GRAMMAR = '/Mirrors|Upstream equivalent|Provenance/';

    /**
     * Concerns trait short name => the src classes that `use` it, sorted.
     *
     * @var array<string, list<string>>
     */
    private const TRAIT_CONSUMERS = [
        'ImageSourceRgbFallback' => [
            'AsciiRenderer', 'ChafaRenderer', 'HalfBlockRenderer',
            'Iterm2Renderer', 'QuarterBlockRenderer', 'SixelRenderer',
            'SymbolMapRenderer',
        ],
        'OptimizationCarrierTrait' => [
            'AsciiRenderer', 'HalfBlockRenderer', 'QuarterBlockRenderer',
            'SymbolMapRenderer',
        ],
        'RenderValidationTrait' => [
            'AsciiRenderer', 'ChafaRenderer', 'HalfBlockRenderer',
            'Iterm2Renderer', 'KittyRenderer', 'QuarterBlockRenderer',
            'SixelRenderer', 'SymbolMapRenderer',
        ],
        'ResolvesRawPixelsTrait' => ['Iterm2Renderer', 'KittyRenderer'],
    ];

    /**
     * The seven files the 2026-12-13 CONV audit found bare; STEP-29 landed
     * their markers, and this roster keeps the landing pinned.
     *
     * @var list<string>
     */
    private const RECORDED_SEVEN = [
        'src/PngPixels.php',
        'src/PngMetadata.php',
        'src/AnimatedPngEncoder.php',
        'src/SpriteSheet.php',
        'src/DecodedImageCache.php',
        'src/Concerns/ImageSourceRgbFallback.php',
        'src/Timeline.php',
    ];

    public function testSrcProvenanceRosterCheckIsEmpty(): void
    {
        $bare = [];
        foreach ($this->srcPhpFiles() as $path) {
            if (preg_match(self::PROVENANCE_GRAMMAR, (string) file_get_contents($path)) !== 1) {
                $bare[] = $this->relative($path);
            }
        }

        $this->assertSame(
            [],
            $bare,
            'SI-44 roster check: these src files carry no provenance marker — '
            . 'add the Mirrors/Upstream equivalent/Provenance line the law names.',
        );
    }

    public function testTheRecordedSevenCarryTheirLineageMarkers(): void
    {
        $root = dirname(__DIR__);
        foreach (self::RECORDED_SEVEN as $rel) {
            $this->assertMatchesRegularExpression(
                self::PROVENANCE_GRAMMAR,
                (string) file_get_contents($root . '/' . $rel),
                "{$rel} lost the provenance marker sugar-image-STEP-29 landed for it",
            );
        }
    }

    public function testEveryConcernsTraitIsNamedByAtLeastOneTest(): void
    {
        $corpus = '';
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $f) {
            // This file's own TRAIT_CONSUMERS roster names every trait, so a
            // corpus that includes it can never go red — the leg only carries
            // sugar-image-066's meaning when it counts the OTHER tests.
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')
                && $f->getRealPath() !== $this->ownPath()) {
                $corpus .= (string) file_get_contents($f->getPathname());
            }
        }

        foreach (array_keys(self::TRAIT_CONSUMERS) as $trait) {
            $this->assertStringContainsString(
                $trait,
                $corpus,
                "Concerns trait {$trait} is named by no test outside the census itself (sugar-image-066)",
            );
        }
    }

    public function testTraitConsumerRosterMatchesTheSrcTree(): void
    {
        $discovered = [];
        foreach ($this->srcPhpFiles() as $path) {
            $rel = $this->relative($path);
            if (str_starts_with($rel, 'src/Concerns/')) {
                continue; // Definition files do not consume themselves.
            }
            foreach (preg_split('/\R/', (string) file_get_contents($path)) as $line) {
                if (preg_match('/^ {4}use (?:\\\\?SugarCraft\\\\Image\\\\Concerns\\\\)?(\w+);$/', $line, $m) === 1
                    && isset(self::TRAIT_CONSUMERS[$m[1]])) {
                    $discovered[$m[1]][] = basename($rel, '.php');
                }
            }
        }

        foreach (array_keys(self::TRAIT_CONSUMERS) as $trait) {
            $found = $discovered[$trait] ?? [];
            sort($found);
            $this->assertSame(
                self::TRAIT_CONSUMERS[$trait],
                $found,
                "consumer roster drift for Concerns\\{$trait}",
            );
        }

        $traitFiles = [];
        foreach (glob(dirname(__DIR__) . '/src/Concerns/*.php') ?: [] as $path) {
            if (preg_match('/^trait (\w+)/m', (string) file_get_contents($path), $m) === 1) {
                $traitFiles[] = $m[1];
            }
        }
        sort($traitFiles);
        $rostered = array_keys(self::TRAIT_CONSUMERS);
        sort($rostered);
        $this->assertSame($rostered, $traitFiles, 'src/Concerns gained or lost a trait outside the roster');
    }

    /** Realpath of this file, so the naming corpus can exclude it. */
    private function ownPath(): string
    {
        return (string) realpath(__FILE__);
    }

    /**
     * @return list<string> absolute paths of every PHP file under src/
     */
    private function srcPhpFiles(): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                $files[] = $f->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private function relative(string $path): string
    {
        return substr($path, strlen(dirname(__DIR__) . '/'));
    }
}
