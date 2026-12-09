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
