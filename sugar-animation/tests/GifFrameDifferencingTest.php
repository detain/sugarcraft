<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;

/**
 * Dirty-rect differencing must be output-equivalent: the decoded display of
 * a differenced stream is pixel-identical to the same animation encoded
 * frame-by-frame in full (reference) mode — and strictly smaller in bytes
 * when motion is local.
 *
 * The proof decodes both streams back through the library's own
 * {@see Decoder} with a 1-pixel cell grid, so every decoded cell IS one
 * source pixel.
 */
final class GifFrameDifferencingTest extends TestCase
{
    private const W = 6;

    private const H = 4;

    protected function setUp(): void
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('decode-back proof needs ext-gd');
        }
    }

    /**
     * @return list<int>
     */
    private static function flat(int $rgb): array
    {
        return array_fill(0, self::W * self::H, $rgb);
    }

    private static function at(array $pixels, int $x, int $y, int $rgb): array
    {
        $pixels[$y * self::W + $x] = $rgb;

        return $pixels;
    }

    public function testDifferencedAndFullStreamsDecodeToTheSameDisplay(): void
    {
        $f0 = self::at(self::flat(0x0A141E), 0, 0, 0xC80A0A);
        $f1 = self::at($f0, 5, 3, 0x010203);
        $f2 = $f1; // a zero-change frame: delay must survive, pixels must not

        $differenced = GifEncoder::new()->encode([
            GifFrame::new(self::W, self::H, $f0, 90),
            GifFrame::new(self::W, self::H, $f1, 90),
            GifFrame::new(self::W, self::H, $f2, 90),
        ]);
        $reference = GifEncoder::new()->withDifferencing(false)->encode([
            GifFrame::new(self::W, self::H, $f0, 90),
            GifFrame::new(self::W, self::H, $f1, 90),
            GifFrame::new(self::W, self::H, $f2, 90),
        ]);

        $this->assertLessThan(
            strlen($reference),
            strlen($differenced),
            'local motion (one pixel changing) must ship fewer bytes than full-frame re-encodes',
        );

        $diffFrames = iterator_to_array(Decoder::decodeBytes($differenced, self::W, self::H), false);
        $fullFrames = iterator_to_array(Decoder::decodeBytes($reference, self::W, self::H), false);

        // Frame count is preserved: a zero-change frame keeps its delay slot.
        $this->assertCount(3, $diffFrames);
        $this->assertCount(3, $fullFrames);

        $expectedRasters = [$f0, $f1, $f2];
        foreach ($diffFrames as $index => $frame) {
            /** @var Frame $frame */
            $this->assertSame($expectedRasters[$index], $this->cellsToFlatInts($frame), "differenced frame {$index} display");
            $this->assertSame($this->cellsToFlatInts($fullFrames[$index]), $this->cellsToFlatInts($frame), "frame {$index} differs between modes");
            $this->assertSame(9, $frame->delay, '90ms rides the GCE as 9 ticks in both modes');
        }
    }

    public function testTheFirstFrameRectIsTheWholeCanvasInBothModes(): void
    {
        $f0 = self::flat(0x001020);
        $differenced = GifEncoder::new()->encode([GifFrame::new(self::W, self::H, $f0, 40)]);
        $reference = GifEncoder::new()->withDifferencing(false)->encode([GifFrame::new(self::W, self::H, $f0, 40)]);

        $this->assertSame($reference, $differenced);
    }

    /**
     * Reviewer repro (P3-2 r1 MAJOR-1): 257 distinct colours per frame, so
     * each palette must drop exactly one colour — the light grey 0xF0F0F0 at
     * flat index 255 (the largest rgb among the count-1 colours). It snaps
     * DOWN to the surviving blue 0x0000FF in frame a and to 0xEFEFEF in frame
     * b. The RAW rasters agree everywhere except indices 256/257, so a
     * raw-diff rect would leave the stale blue sitting at pixel 255 while the
     * full-frame encode shows the grey's true neighbour. Only comparing the
     * post-snap DISPLAYED rasters keeps the dirty rect honest.
     *
     * The placement is pure arithmetic (indices 1..254 singletons, 255 the
     * grey, 256 the blue) and both frames self-verify at 257 distinct
     * colours — the regime the ≤256-colour crawl fixtures never reach.
     */
    public function testDifferencingStaysTrueWhenAPaletteSnapsAwayColours(): void
    {
        $size = 20;
        $spot = 255;
        $blue = 256;
        $extra = 257;

        $a = array_fill(0, $size * $size, 0x000000);
        $index = 1;
        foreach (range(0x000001, 0x0000FE) as $colour) {
            $a[$index++] = $colour;
        }
        $a[$spot] = 0xF0F0F0;
        $a[$blue] = 0x0000FF;
        $this->assertCount(257, \array_unique($a), 'frame a must carry 257 distinct colours');

        $b = $a;
        $b[$blue] = 0x000000;
        $b[$extra] = 0xEFEFEF;
        $this->assertCount(257, \array_unique($b), 'frame b must carry 257 distinct colours');

        $differenced = GifEncoder::new()->encode([
            GifFrame::new($size, $size, $a, 90),
            GifFrame::new($size, $size, $b, 90),
        ]);
        $reference = GifEncoder::new()->withDifferencing(false)->encode([
            GifFrame::new($size, $size, $a, 90),
            GifFrame::new($size, $size, $b, 90),
        ]);

        $diffFrames = iterator_to_array(Decoder::decodeBytes($differenced, $size, $size), false);
        $fullFrames = iterator_to_array(Decoder::decodeBytes($reference, $size, $size), false);
        $this->assertCount(2, $diffFrames);
        $this->assertCount(2, $fullFrames);

        foreach ($diffFrames as $i => $frame) {
            $this->assertSame(
                $this->cellsToFlatInts($fullFrames[$i]),
                $this->cellsToFlatInts($frame),
                "frame {$i} diverges between modes once colours snap",
            );
        }

        $this->assertLessThan(
            strlen($reference),
            strlen($differenced),
            'the snapped pixels ride a three-pixel rect, not the whole canvas',
        );

        $displayed = $this->cellsToFlatInts($diffFrames[1]);
        $this->assertSame(
            0xEFEFEF,
            $displayed[$spot],
            'a snapped-away pixel must be retransmitted once its DISPLAYED colour changes',
        );
    }

    /**
     * Flatten a decoded 1px-cell frame back to the source raster ints.
     *
     * @return list<int>
     */
    private function cellsToFlatInts(Frame $frame): array
    {
        $flat = [];
        foreach ($frame->cells as $row) {
            foreach ($row as $cell) {
                $this->assertIsArray($cell, 'fully opaque frames must not yield terminal-background cells');
                $flat[] = ($cell[0] << 16) | ($cell[1] << 8) | $cell[2];
            }
        }

        return $flat;
    }
}
