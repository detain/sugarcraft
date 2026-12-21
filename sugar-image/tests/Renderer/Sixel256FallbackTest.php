<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Image\Dither;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Renderer\SixelRenderer;

final class Sixel256FallbackTest extends TestCase
{
    public function testDefaultMaxColorsIs256(): void
    {
        $r = new SixelRenderer();
        $this->assertSame(256, $r->maxColors());
    }

    public function testCustomMaxColors(): void
    {
        $r = new SixelRenderer(Dither::None, 128);
        $this->assertSame(128, $r->maxColors());
    }

    public function testMaxColors16ProducesSmallerPalette(): void
    {
        $r256 = new SixelRenderer(Dither::None, 256);
        $r16 = new SixelRenderer(Dither::None, 16);

        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/gradient_64x64.png');

        $out256 = $r256->render($image, 8, 8);
        $out16 = $r16->render($image, 8, 8);

        // Both should produce valid Sixel output.
        $this->assertStringStartsWith("\x1bP0;1;0q", $out256);
        $this->assertStringStartsWith("\x1bP0;1;0q", $out16);

        // The 16-color version should declare fewer palette entries. Count the
        // DECGCI colour declarations (`# Pc ; 2 ; r ; g ; b`).
        $count256 = preg_match_all('/#\d+;2;/', $out256);
        $count16 = preg_match_all('/#\d+;2;/', $out16);
        $this->assertLessThanOrEqual(16, $count16);
        $this->assertGreaterThan($count16, $count256);
    }

    public function testMaxColors256Boundary(): void
    {
        $r = new SixelRenderer(Dither::None, 256);
        $this->assertSame(256, $r->maxColors());
    }

    public function testMaxColorsZeroThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SixelRenderer(Dither::None, 0);
    }

    public function testMaxColorsNegativeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SixelRenderer(Dither::None, -1);
    }

    public function testMaxColorsExceeds256Throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SixelRenderer(Dither::None, 257);
    }

    public function testSupportsAlphaReturnsTrue(): void
    {
        $r = new SixelRenderer();
        $this->assertTrue($r->supportsAlpha());
    }

    public function testNameReturnsSixel(): void
    {
        $r = new SixelRenderer();
        $this->assertSame('sixel', $r->name());
    }

    public function testDitherAccessor(): void
    {
        $r1 = new SixelRenderer(Dither::FloydSteinberg);
        $this->assertSame(Dither::FloydSteinberg, $r1->dither());

        $r2 = new SixelRenderer(Dither::Atkinson, 64);
        $this->assertSame(Dither::Atkinson, $r2->dither());
        $this->assertSame(64, $r2->maxColors());
    }

    /**
     * sugar-image-009 pin: the range-carrying medianCut must return a palette
     * identical to the pre-fix naive rescan family on fixed-seed inputs. The
     * oracle below is a verbatim copy of the algorithm at anchor 06ec04f4eb
     * (largestBucketIndex recomputed every bucket range per pass; splitBucket
     * re-scanned the parent). The fixed seeds cover the budget-hitting walk,
     * a small budget, the zero-range break and the empty-census fallback.
     */
    public function testMedianCutRangeCacheMatchesNaiveRescan(): void
    {
        $medianCut = new ReflectionMethod(SixelRenderer::class, 'medianCut');
        $medianCut->setAccessible(true);
        $renderer  = new SixelRenderer();

        $dense  = self::fixedSeedPixels(4096, 20261221);
        $cached = $medianCut->invoke($renderer, $dense, 256);
        $this->assertSame(self::naiveMedianCut($dense, 256), $cached);
        $this->assertCount(256, $cached);

        $sparse = self::fixedSeedPixels(1000, 7);
        $cached = $medianCut->invoke($renderer, $sparse, 16);
        $this->assertSame(self::naiveMedianCut($sparse, 16), $cached);
        $this->assertCount(16, $cached);

        $flat = array_fill(0, 50, [10, 20, 30]);
        $this->assertSame([[10, 20, 30]], $medianCut->invoke($renderer, $flat, 8));

        $this->assertSame([[0, 0, 0]], $medianCut->invoke($renderer, [], 8));
    }

    /**
     * Deterministic RGB census — mt_srand seeding per the house precedent in
     * ImageSourceGifFlipWalkParityTest.
     *
     * @return list<array{int,int,int}>
     */
    private static function fixedSeedPixels(int $count, int $seed): array
    {
        mt_srand($seed);
        $pixels = [];
        for ($i = 0; $i < $count; $i++) {
            $pixels[] = [mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)];
        }

        return $pixels;
    }

    /**
     * Verbatim pre-fix rescan medianCut (oracle for the pin above).
     *
     * @param list<array{int,int,int}> $pixels
     * @return list<array{int,int,int}>
     */
    private static function naiveMedianCut(array $pixels, int $maxColors): array
    {
        $maxColors = max(1, min(256, $maxColors));

        if ($pixels === []) {
            return [[0, 0, 0]];
        }

        $buckets = [$pixels];

        $bucketCount = count($buckets);
        while ($bucketCount < $maxColors) {
            $largestIdx = self::naiveLargestBucketIndex($buckets);
            if ($largestIdx === null) {
                break;
            }
            $split = self::naiveSplitBucket($buckets[$largestIdx]);
            if ($split === null) {
                break;
            }
            array_splice($buckets, $largestIdx, 1, $split);
            $bucketCount = count($buckets);
        }

        return array_map(
            static fn(array $bucket): array => self::naiveAvgBucket($bucket),
            $buckets
        );
    }

    /** @param list<list<array{int,int,int}>> $buckets */
    private static function naiveLargestBucketIndex(array $buckets): ?int
    {
        $largestIdx   = null;
        $largestRange = -1;

        foreach ($buckets as $idx => $bucket) {
            if (count($bucket) < 2) {
                continue;
            }
            $range = self::naiveBucketRange($bucket);
            if ($range > $largestRange) {
                $largestRange = $range;
                $largestIdx   = $idx;
            }
        }

        return $largestIdx;
    }

    /**
     * @param list<array{int,int,int}> $bucket
     * @return array{0:list<array{int,int,int}>,1:list<array{int,int,int}>}|null
     */
    private static function naiveSplitBucket(array $bucket): ?array
    {
        if (count($bucket) < 2) {
            return null;
        }

        [$minR, $maxR] = [$bucket[0][0], $bucket[0][0]];
        [$minG, $maxG] = [$bucket[0][1], $bucket[0][1]];
        [$minB, $maxB] = [$bucket[0][2], $bucket[0][2]];
        foreach ($bucket as $px) {
            if ($px[0] < $minR) { $minR = $px[0]; }
            if ($px[0] > $maxR) { $maxR = $px[0]; }
            if ($px[1] < $minG) { $minG = $px[1]; }
            if ($px[1] > $maxG) { $maxG = $px[1]; }
            if ($px[2] < $minB) { $minB = $px[2]; }
            if ($px[2] > $maxB) { $maxB = $px[2]; }
        }
        $rRange = $maxR - $minR;
        $gRange = $maxG - $minG;
        $bRange = $maxB - $minB;

        if ($rRange === 0 && $gRange === 0 && $bRange === 0) {
            return null;
        }

        $axis = $rRange >= $gRange && $rRange >= $bRange ? 0
            : ($gRange >= $bRange ? 1 : 2);

        usort($bucket, static fn(array $a, array $b): int => $a[$axis] <=> $b[$axis]);
        $mid = (int) floor(count($bucket) / 2);

        $a = array_slice($bucket, 0, $mid);
        $b = array_slice($bucket, $mid);

        return ($a !== [] && $b !== []) ? [$a, $b] : null;
    }

    /** @param list<array{int,int,int}> $bucket */
    private static function naiveBucketRange(array $bucket): int
    {
        $minR = $maxR = $bucket[0][0];
        $minG = $maxG = $bucket[0][1];
        $minB = $maxB = $bucket[0][2];
        foreach ($bucket as $px) {
            if ($px[0] < $minR) { $minR = $px[0]; }
            if ($px[0] > $maxR) { $maxR = $px[0]; }
            if ($px[1] < $minG) { $minG = $px[1]; }
            if ($px[1] > $maxG) { $maxG = $px[1]; }
            if ($px[2] < $minB) { $minB = $px[2]; }
            if ($px[2] > $maxB) { $maxB = $px[2]; }
        }
        return ($maxR - $minR) + ($maxG - $minG) + ($maxB - $minB);
    }

    /** @param list<array{int,int,int}> $bucket */
    private static function naiveAvgBucket(array $bucket): array
    {
        $sumR = $sumG = $sumB = 0;
        foreach ($bucket as $px) {
            $sumR += $px[0];
            $sumG += $px[1];
            $sumB += $px[2];
        }
        $n = count($bucket);
        return [
            (int) round($sumR / $n),
            (int) round($sumG / $n),
            (int) round($sumB / $n),
        ];
    }
}
