<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\ImageSource;

/**
 * Rank 72 (decoded-image LRU keyed on ImageSource) and rank 71 (crop decodes
 * once): the proof is the decode counter, not timing.
 *
 * @covers \SugarCraft\Image\DecodedImageCache
 */
final class DecodedImageCacheTest extends TestCase
{
    protected function setUp(): void
    {
        DecodedImageCache::reset();
    }

    protected function tearDown(): void
    {
        DecodedImageCache::reset();
    }

    /** A distinct 2x2 PNG per $n, so each one is its own cache key. */
    private function source(int $n): ImageSource
    {
        $img = imagecreatetruecolor(2, 2);
        imagefilledrectangle($img, 0, 0, 1, 1, imagecolorallocate($img, $n, 255 - $n, 7));
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return ImageSource::fromString($bytes);
    }

    public function testSecondCropOfTheSameSourceDoesNotDecodeAgain(): void
    {
        $sheet = $this->source(1);

        $sheet->crop(0, 0, 1, 1);
        $this->assertSame(1, DecodedImageCache::misses());

        $sheet->crop(1, 1, 1, 1);
        $sheet->resize(4, 4);
        $this->assertSame(1, DecodedImageCache::misses(), 'crop and resize on one source share one decode');
    }

    public function testEqualBytesShareOneEntryAcrossImageSourceValues(): void
    {
        $a = $this->source(9);
        $b = ImageSource::fromString($a->bytes);

        $this->assertNotSame($a, $b, 'two distinct ImageSource objects');
        $a->crop(0, 0, 1, 1);
        $b->crop(0, 0, 1, 1);

        $this->assertSame(1, DecodedImageCache::misses(), 'the key is content, not object identity');
        $this->assertSame(1, DecodedImageCache::size());
    }

    public function testCapacityIsBoundedAndTheOldestSlotIsEvicted(): void
    {
        $sources = [];
        for ($n = 0; $n <= DecodedImageCache::CAPACITY; $n++) {
            $sources[$n] = $this->source($n + 10);
            DecodedImageCache::gd($sources[$n]);
        }

        $this->assertSame(DecodedImageCache::CAPACITY, DecodedImageCache::size());
        $before = DecodedImageCache::misses();

        DecodedImageCache::gd($sources[0]);
        $this->assertSame($before + 1, DecodedImageCache::misses(), 'the least recently used entry was evicted and decodes again');
    }

    public function testAHitRefreshesRecencySoTheTouchedEntrySurvives(): void
    {
        $first = $this->source(100);
        DecodedImageCache::gd($first);
        for ($n = 1; $n < DecodedImageCache::CAPACITY; $n++) {
            DecodedImageCache::gd($this->source(100 + $n));
        }
        $this->assertSame(DecodedImageCache::CAPACITY, DecodedImageCache::size());

        // Touch the oldest entry, then push one more in: the victim is the
        // second-oldest, so the touched entry must still be a hit.
        DecodedImageCache::gd($first);
        DecodedImageCache::gd($this->source(200));
        $before = DecodedImageCache::misses();

        DecodedImageCache::gd($first);
        $this->assertSame($before, DecodedImageCache::misses(), 'the touched entry is still cached');

        DecodedImageCache::gd($this->source(101));
        $this->assertSame($before + 1, DecodedImageCache::misses(), 'the untouched second-oldest entry was the victim');
    }

    /** A $w x $h PNG, so the retained size is $w * $h * 4 bytes. */
    private function sized(int $w, int $h, int $n): ImageSource
    {
        $img = imagecreatetruecolor($w, $h);
        imagefilledrectangle($img, 0, 0, $w - 1, $h - 1, imagecolorallocate($img, $n, 255 - $n, 7));
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return ImageSource::fromString($bytes);
    }

    public function testAHandleLargerThanTheByteBudgetIsNotRetained(): void
    {
        // A 8x8 handle is 256 bytes; a 64-byte budget cannot hold it at all.
        DecodedImageCache::setByteBudgetForTesting(64);
        $big = $this->sized(8, 8, 3);

        DecodedImageCache::gd($big);
        $this->assertSame(0, DecodedImageCache::size(), 'an oversize handle is not pinned by the cache');

        DecodedImageCache::gd($big);
        $this->assertSame(2, DecodedImageCache::misses(), 'the oversize source decodes again on each call');
    }

    public function testTheByteBudgetEvictsOldestBeforeTheSlotCount(): void
    {
        // Each 2x2 handle is 16 bytes: a 32-byte budget holds two, far below CAPACITY.
        DecodedImageCache::setByteBudgetForTesting(32);
        $first = $this->source(30);
        DecodedImageCache::gd($first);
        DecodedImageCache::gd($this->source(31));
        DecodedImageCache::gd($this->source(32));

        $this->assertSame(2, DecodedImageCache::size(), 'the byte budget, not the slot count, bounded the cache');
        $before = DecodedImageCache::misses();
        DecodedImageCache::gd($first);
        $this->assertSame($before + 1, DecodedImageCache::misses(), 'the oldest entry was evicted for bytes and decodes again');
    }

    public function testUndecodableBytesThrowAndCacheNothing(): void
    {
        // Bytes GD cannot parse: the constructor accepts them (dimensions are
        // declared), GD refuses them, and nothing is cached.
        $broken = new ImageSource('not an image at all', 'image/png', 2, 2);

        $this->expectException(\RuntimeException::class);
        try {
            DecodedImageCache::gd($broken);
        } finally {
            $this->assertSame(0, DecodedImageCache::size());
            $this->assertSame(0, DecodedImageCache::misses());
        }
    }

    public function testASecondHitOnUnchangedBytesYieldsPixelIdenticalOutput(): void
    {
        // Rank 76 (081): the handle is shared mutable state, so the contract
        // pin is the consumer-visible outcome — a hit on unchanged bytes costs
        // no second decode and answers with the exact same pixels. A consumer
        // that painted into the shared handle would poison every later reader,
        // which is the behavior the @internal contract above refuses.
        $source = $this->source(40);

        $first = DecodedImageCache::gd($source);
        $second = DecodedImageCache::gd($source);

        $this->assertSame(1, DecodedImageCache::misses(), 'the second read is a hit, not a re-decode');

        $grid = static function (\GdImage $image): array {
            $pixels = [];
            for ($y = 0; $y < imagesy($image); $y++) {
                for ($x = 0; $x < imagesx($image); $x++) {
                    $pixels[] = imagecolorat($image, $x, $y);
                }
            }
            return $pixels;
        };
        $this->assertSame($grid($first), $grid($second), 'unchanged bytes answer with identical pixels on every hit');
    }
}
