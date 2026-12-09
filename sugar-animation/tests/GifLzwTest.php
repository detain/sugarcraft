<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;

/**
 * The LZW stream must decode back to the pixels that produced it, through
 * an independent decoder (the library's own GIF walk), and the
 * >256-colour reduction must be a deterministic, host-invariant function.
 */
final class GifLzwTest extends TestCase
{
    protected function setUp(): void
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('decode-back needs ext-gd');
        }
    }

    public function testStripesRoundTripThroughTheLzwStream(): void
    {
        $source = [];
        for ($y = 0; $y < 2; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $source[] = $x % 2 === 0 ? 0xE0155A : 0x155AE0;
            }
        }

        $gif = GifEncoder::new()->encode([GifFrame::new(8, 2, $source, 50)]);
        $frames = iterator_to_array(Decoder::decodeBytes($gif, 8, 2), false);

        $this->assertCount(1, $frames);
        $decoded = [];
        foreach ($frames[0]->cells as $row) {
            foreach ($row as $cell) {
                $this->assertIsArray($cell);
                $decoded[] = ($cell[0] << 16) | ($cell[1] << 8) | $cell[2];
            }
        }
        $this->assertSame($source, $decoded, 'long-run stripes must survive the LZW round trip');
    }

    public function testColourReductionIsDeterministicAndSnapsToTheNearestSurvivor(): void
    {
        // 257 distinct colours: the 256 greys-of-blue (0,0,0..255) and one
        // red, all with equal counts. The total palette order (count DESC,
        // RGB ASC) keeps the 256 smallest and drops the largest —
        // 0xFF0000 — which must snap by squared RGB distance to (0,0,0).
        $source = range(0, 255);
        $source[] = 0xFF0000;

        $gif = GifEncoder::new()->encode([GifFrame::new(257, 1, $source, 10)]);
        $again = GifEncoder::new()->encode([GifFrame::new(257, 1, $source, 10)]);
        $this->assertSame($gif, $again, 'host-invariant bytes across runs');

        $frames = iterator_to_array(Decoder::decodeBytes($gif, 257, 1), false);
        $this->assertCount(1, $frames);

        $decoded = [];
        foreach ($frames[0]->cells as $row) {
            foreach ($row as $cell) {
                $this->assertIsArray($cell);
                $decoded[] = ($cell[0] << 16) | ($cell[1] << 8) | $cell[2];
            }
        }

        $this->assertSame(range(0, 255), array_slice($decoded, 0, 256), 'kept colours round-trip exactly');
        $this->assertSame(0x000000, $decoded[256], 'the dropped colour snapped to its nearest palette entry');
    }

    public function testLzwClearCodeSpaceOverflowStillDecodes(): void
    {
        // 700 random colours exceed 256: every pixel must equal EITHER its
        // source colour (kept) or one of the 256 survivors (snapped). The
        // 700-byte index stream grows the dictionary across the code-width
        // increments but stays under the 4096-entry table (about 958 codes
        // at most), so the clear-on-full reset is NOT reached here — the
        // 16,384-pixel round trip below pins that path.
        $width = 100;
        $height = 7;
        $source = [];
        $state = 1;
        for ($i = 0, $total = $width * $height; $i < $total; $i++) {
            // xorshift32: deterministic without mt_srand host drift.
            $state ^= $state << 13;
            $state &= 0xFFFFFFFF;
            $state ^= intdiv($state, 1 << 17);
            $state ^= $state << 5;
            $state &= 0xFFFFFFFF;
            $source[] = $state & 0xFFFFFF;
        }

        $gif = GifEncoder::new()->encode([GifFrame::new($width, $height, $source, 10)]);
        $frames = iterator_to_array(Decoder::decodeBytes($gif, $width, $height), false);

        $this->assertCount(1, $frames);
        $decoded = [];
        foreach ($frames[0]->cells as $row) {
            foreach ($row as $cell) {
                $this->assertIsArray($cell);
                $decoded[] = ($cell[0] << 16) | ($cell[1] << 8) | $cell[2];
            }
        }

        // 700 random colours exceed 256: every pixel must equal EITHER its
        // source colour (kept) or one of the 256 survivors (snapped).
        $survivors = array_slice(
            (static function (array $counts): array {
                $colors = array_keys($counts);
                usort($colors, static fn (int $a, int $b): int => $counts[$b] <=> $counts[$a] ?: $a <=> $b);

                return array_slice($colors, 0, 256);
            })(array_count_values($source)),
            0,
            256,
        );
        $survivorSet = array_flip($survivors);
        for ($i = 0, $total = $width * $height; $i < $total; $i++) {
            $exact = $decoded[$i] === $source[$i];
            $snapped = isset($survivorSet[$decoded[$i]]);
            $this->assertTrue($exact || $snapped, "pixel {$i} is neither the source colour nor a palette entry");
        }
    }

    public function testLzwClearOnFullContinuationRoundTripsByteExactly(): void
    {
        // 128x128 noise drawn from exactly 256 greys (no palette snap: all
        // 256 colours fit the local table): near-random adjacent pairs grow
        // the dictionary by about one entry per byte, so from 258 entries it
        // fills the 4095-code limit roughly every 3,838 bytes — the
        // clear-on-full reset branch of lzwEncode runs several times inside
        // the frame and the stream must CONTINUE correctly afterwards. The
        // 700-pixel case above never reaches the boundary (about 958 codes);
        // this input crosses it, so a neutered post-clear code-size reset
        // (one below the armed width) corrupts this decode while leaving
        // every other suite input green. The library's own Decoder walk is
        // the oracle here; a reviewer-side ffmpeg rgb24 cross-check of the
        // same stream confirmed the lib decode is byte-exact offline.
        $width = 128;
        $height = 128;
        $total = $width * $height;
        $source = [];
        $state = 0x12345678;
        for ($i = 0; $i < $total; $i++) {
            // xorshift32: deterministic without mt_srand host drift.
            $state ^= $state << 13;
            $state &= 0xFFFFFFFF;
            $state ^= intdiv($state, 1 << 17);
            $state ^= $state << 5;
            $state &= 0xFFFFFFFF;
            $grey = $state % 256;
            $source[] = ($grey << 16) | ($grey << 8) | $grey;
        }

        $gif = GifEncoder::new()->withDifferencing(false)->encode([GifFrame::new($width, $height, $source, 40)]);
        $frames = iterator_to_array(Decoder::decodeBytes($gif, $width, $height), false);

        $this->assertCount(1, $frames);
        $decoded = [];
        foreach ($frames[0]->cells as $row) {
            foreach ($row as $cell) {
                $this->assertIsArray($cell);
                $decoded[] = ($cell[0] << 16) | ($cell[1] << 8) | $cell[2];
            }
        }

        $this->assertSame($source, $decoded, 'frames must survive full-table clear continuations pixel-exactly');
    }
}
