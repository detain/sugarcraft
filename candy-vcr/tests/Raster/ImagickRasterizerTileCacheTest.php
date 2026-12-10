<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Raster;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Vcr\Raster\FontLoader;
use SugarCraft\Vcr\Raster\GdRasterizer;
use SugarCraft\Vcr\Raster\Glyphs;
use SugarCraft\Vcr\Raster\ImagickRasterizer;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Cursor;
use SugarCraft\Vterm\Snapshot;

/**
 * P4-9a: the Imagick backend's tile cache carries the same two ceilings the
 * GD side already enforces — a bounded LRU (candy-vcr-056) and the Finding
 * 011 canvas refusal. The scenarios drive the public rasterize() door and
 * read the cache order reflectively, because the recency order is exactly
 * the behavior under test.
 */
final class ImagickRasterizerTileCacheTest extends TestCase
{
    private const CELL_W = 8;
    private const CELL_H = 16;

    private FontLoader $fonts;

    protected function setUp(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('ext-imagick not loaded');
        }

        $this->fonts = new FontLoader();
    }

    public function testTheBoundMirrorsTheGdGlyphCacheBound(): void
    {
        $imagickBound = (new \ReflectionClass(ImagickRasterizer::class))->getConstant('MAX_TILE_CACHE');
        $gdBound = (new \ReflectionClass(Glyphs::class))->getConstant('MAX_CACHE_TILES');

        self::assertIsInt($gdBound, 'the GD cache keeps a real bound');
        self::assertSame($gdBound, $imagickBound, 'both backends shed tiles at the same ceiling');
    }

    public function testFreshStatsCarryTheEvictionsKeyAlongsideHitsAndMisses(): void
    {
        $stats = (new ImagickRasterizer(14, 'DejaVuSansMono'))->cacheStats();

        self::assertSame(['hits' => 0, 'misses' => 0, 'evictions' => 0], $stats);
    }

    public function testReinsertionAtTheBoundShedsTheHeadAndHitsReAppendedStayAlive(): void
    {
        $rasterizer = new ImagickRasterizer(14, 'DejaVuSansMono');

        $first = $this->rasterCell($rasterizer, 'q');
        $qKey = $this->tileKeyStartingWith($this->readTileCache($first), 'q');
        self::assertNotNull($qKey, 'the first tile is cached under its own key');

        $bound = (new \ReflectionClass(ImagickRasterizer::class))->getConstant('MAX_TILE_CACHE');
        assert(\is_int($bound));
        $this->packWithColdStubs($rasterizer, $bound);

        $afterHit = $this->rasterCell($rasterizer, 'q');
        self::assertSame(
            $bound,
            count($this->readTileCache($afterHit)),
            'a cache hit never changes the population',
        );

        $afterR = $this->rasterCell($afterHit, 'r');
        $afterS = $this->rasterCell($afterR, 's');
        $cache = $this->readTileCache($afterS);

        self::assertCount($bound, $cache, 'the cache never grows past its bound');
        self::assertArrayHasKey($qKey, $cache, 'the hit tile survived the two insertions');
        self::assertArrayNotHasKey('seed-0', $cache, 'the coldest stub paid for the first insertion');
        self::assertArrayNotHasKey('seed-1', $cache, 'the next coldest paid for the second');
        self::assertArrayHasKey('seed-2', $cache, 'nothing older than the two insertions was touched');

        $tail = array_slice(array_keys($cache), -3);
        self::assertSame([$qKey, $this->tileKeyStartingWith($cache, 'r'), $this->tileKeyStartingWith($cache, 's')], $tail);

        $stats = $afterS->cacheStats();
        self::assertSame(1, $stats['hits'], 'the repeated q is the only hit');
        self::assertSame(3, $stats['misses'], 'q, r and s each missed once');
        self::assertSame(2, $stats['evictions'], 'exactly the two insertions evicted');

        $derived = $afterS->withFont('DejaVuSansMono', 14);
        self::assertSame(
            2,
            $derived->cacheStats()['evictions'],
            'eviction accounting carries across derived instances',
        );
    }

    public function testOversizedCanvasesAreRefusedByBothBackendsWithOneMessage(): void
    {
        $snapshot = $this->singleCellSnapshot('q');
        $giant = self::CELL_W * 500_000;

        $gdMessage = $this->captureRasterizeMessage(new GdRasterizer(14, 'DejaVuSansMono'), $snapshot, $giant);
        $imagickMessage = $this->captureRasterizeMessage(new ImagickRasterizer(14, 'DejaVuSansMono'), $snapshot, $giant);

        self::assertSame(
            "Raster canvas {$giant}x{$giant} is outside the supported allocation limits",
            $gdMessage,
        );
        self::assertSame($gdMessage, $imagickMessage, 'the two doors refuse identically');
    }

    private function rasterCell(ImagickRasterizer $rasterizer, string $char): ImagickRasterizer
    {
        $image = $rasterizer->rasterize(
            $this->singleCellSnapshot($char),
            self::CELL_W,
            self::CELL_H,
            $this->fonts,
            false,
        );
        $image->clear();

        return $rasterizer;
    }

    private function singleCellSnapshot(string $char): Snapshot
    {
        $grid = new Buffer(1, 1);
        $grid->put(0, 0, new Cell($char, 7, 0));

        return new Snapshot($grid, new Cursor(0, 0, 0, false), 0.0);
    }

    /**
     * Fill the live cache up to exactly the bound with stub tiles, so the
     * next real insertion is forced to evict. Stubs are plain 1x1 images —
     * the scenario proves population arithmetic, not pixels.
     *
     * (Plain int, not int<1, max>: the sole caller reads the bound through
     * ReflectionClass::getConstant(), which types as mixed and is narrowed by
     * assertIsInt() only — the literal's positive range is not provable here
     * without asserting the exact value, which would duplicate the constant.)
     */
    private function packWithColdStubs(ImagickRasterizer $rasterizer, int $bound): void
    {
        $cache = $this->readTileCache($rasterizer);
        $room = $bound - count($cache);

        for ($i = 0; $i < $room; $i++) {
            $stub = new \Imagick();
            $stub->newImage(1, 1, new \ImagickPixel('#000000'));
            $stub->setImageFormat('png');
            $cache['seed-' . $i] = $stub;
        }

        $property = new ReflectionProperty(ImagickRasterizer::class, 'tileCache');
        $property->setValue($rasterizer, $cache);
    }

    /**
     * @return array<string, \Imagick>
     */
    private function readTileCache(ImagickRasterizer $rasterizer): array
    {
        $property = new ReflectionProperty(ImagickRasterizer::class, 'tileCache');

        /** @var array<string, \Imagick> $cache */
        $cache = $property->getValue($rasterizer);

        return $cache;
    }

    /**
     * @param array<string, \Imagick> $cache
     */
    private function tileKeyStartingWith(array $cache, string $char): ?string
    {
        foreach ($cache as $key => $tile) {
            if (str_starts_with($key, $char . '|')) {
                return $key;
            }
        }

        return null;
    }

    private function captureRasterizeMessage(GdRasterizer | ImagickRasterizer $rasterizer, Snapshot $snapshot, int $cellSize): string
    {
        try {
            $image = $rasterizer->rasterize($snapshot, $cellSize, $cellSize, $this->fonts, false);
        } catch (\RuntimeException $reason) {
            return $reason->getMessage();
        }

        if ($image instanceof \Imagick) {
            $image->clear();
        } else {
            imagedestroy($image);
        }

        return 'no refusal raised';
    }
}
