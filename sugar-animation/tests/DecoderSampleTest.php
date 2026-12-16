<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the renderSingleFrame() → sample() code path in Decoder.
 * This path is taken when a valid GIF has a header and color table
 * but no Image Descriptors in the byte stream.
 *
 * Since imagecreatefromstring() requires valid LZW data, such "empty"
 * GIFs yield 0 frames — we test that this happens gracefully without
 * PHP warnings or crashes.
 */
final class DecoderSampleTest extends TestCase
{
    private ?string $tmpPath = null;

    protected function tearDown(): void
    {
        if ($this->tmpPath !== null && file_exists($this->tmpPath)) {
            unlink($this->tmpPath);
        }
    }

    /**
     * Build a minimal GIF89a with header + LSD + GCT + trailer but
     * NO Image Descriptor. When parsed, frameInfos stays empty and
     * decode() calls renderSingleFrame(), which fails to create an
     * image from the non-existent LZW data → 0 frames returned.
     */
    private function buildGifWithNoImageDescriptor(): string
    {
        $buf = '';
        $buf .= "\x47\x49\x46\x38\x39\x61"; // GIF89a
        $buf .= "\x01\x00";                  // width = 1
        $buf .= "\x01\x00";                  // height = 1
        $buf .= "\x80";                      // GCT flag=1, GCT size exp=0 → 2 entries
        $buf .= "\x00";                      // bg index = 0
        $buf .= "\x00";                      // pixel aspect ratio = 0
        $buf .= "\x00\x00\x00";             // GCT[0] = black
        $buf .= "\xff\x00\x00";             // GCT[1] = red
        $buf .= "\x3B";                      // GIF trailer (no Image Descriptor)
        return $buf;
    }

    /**
     * A GIF with header + GCT + trailer but no Image Descriptor triggers the
     * renderSingleFrame() → sample() fallback path. Since there is no valid
     * LZW image data, imagecreatefromstring() returns false and the fallback
     * path returns an empty array — no crash, no warning.
     */
    public function testNoImageDescriptorReturnsEmptyFramesGracefully(): void
    {
        if (extension_loaded('gd') === false) {
            $this->markTestSkipped('ext-gd not available');
        }

        $buf = $this->buildGifWithNoImageDescriptor();
        $this->tmpPath = sys_get_temp_dir() . '/no-imgdesc-' . uniqid() . '.gif';
        file_put_contents($this->tmpPath, $buf);

        // No @ suppression — any PHP warning would fail the suite.
        $frames = Decoder::decode($this->tmpPath, 1, 1);
        $this->assertIsArray($frames);
        $this->assertCount(0, $frames,
            'GIF with no Image Descriptor has no decodable frames');

        // STEP-23 structural pin (sugar-animation-068): the single
        // imagecolorsforindex() call inside sample() must sit BEHIND the
        // lazy $packedMap memo guard, so per-frame palette resolves stay
        // bounded by the ≤256-entry color table, never by the pixel count.
        $src = file_get_contents(
            (new \ReflectionMethod(Decoder::class, 'sample'))->getFileName(),
        );
        $start = strpos($src, 'private static function sample');
        $this->assertNotFalse($start, 'Decoder::sample() still exists as a private static');
        $end = strpos($src, 'private static function', $start + 1);
        $body = substr($src, $start, (int) $end - $start);

        $this->assertSame(1, substr_count($body, 'imagecolorsforindex($img'),
            'sample() keeps exactly one palette-resolve site');
        $guardAt = strpos($body, 'isset($packedMap[$index])');
        $initAt = strpos($body, '$packedMap = []');
        $resolveAt = strpos($body, 'imagecolorsforindex($img');
        $this->assertNotFalse($guardAt,
            'sample() resolves indices through the lazy $packedMap memo (house idiom)');
        $this->assertLessThan($resolveAt, $guardAt,
            'the resolve call sits inside the memo guard — repeats hit the map, not GD');
        $this->assertLessThan($guardAt, $initAt,
            'the memo is initialised once per frame before the sampling loops');
    }

    /**
     * Regression: a GIF with only header + LSD + GCT + trailer must not emit
     * PHP warnings when parseHeader() walks the byte stream and finds no
     * blocks before the trailer. The early-exit at blockType===0x3B handles it.
     */
    public function testGifWithOnlyTrailerNoWarning(): void
    {
        if (extension_loaded('gd') === false) {
            $this->markTestSkipped('ext-gd not available');
        }

        // Valid header + LSD + GCT + trailer, nothing else.
        $buf = '';
        $buf .= "\x47\x49\x46\x38\x39\x61"; // GIF89a
        $buf .= "\x02\x00";                  // width = 2
        $buf .= "\x02\x00";                  // height = 2
        $buf .= "\x80";                      // GCT flag=1, size exp=0 (2 entries)
        $buf .= "\x00";
        $buf .= "\x00";
        $buf .= "\x00\x00\x00";
        $buf .= "\xff\x00\x00";
        $buf .= "\x3B";

        $this->tmpPath = sys_get_temp_dir() . '/gct-trailer-only-' . uniqid() . '.gif';
        file_put_contents($this->tmpPath, $buf);

        // No @ suppression — any PHP warning here would fail the suite.
        $frames = Decoder::decode($this->tmpPath, 2, 2);
        $this->assertIsArray($frames);
        // No valid image data → 0 frames, no warnings.
        $this->assertCount(0, $frames);

        // STEP-23 behavioral pin (sugar-animation-068): the memoized
        // sample() must average byte-identically to the per-pixel oracle.
        // 8x4 palette image, 31 base pixels + 1 accent → cell mean rounds
        // to (16, 21, 30): round((31*10+200)/32)=16, round((31*20+50)/32)=21,
        // round((31*30+25)/32)=30 — computed by hand, independent of GD.
        $img = imagecreate(8, 4);
        $base = imagecolorallocate($img, 10, 20, 30);
        $accent = imagecolorallocate($img, 200, 50, 25);
        imagefill($img, 0, 0, $base);
        imagesetpixel($img, 3, 1, $accent);

        $sample = new \ReflectionMethod(Decoder::class, 'sample');
        $frame = $sample->invoke(null, $img, 1, 1, 4, 0, false, -1);

        $this->assertInstanceOf(Frame::class, $frame);
        $this->assertSame([16, 21, 30], $frame->cells[0][0],
            'lazy $packedMap sampling preserves the exact area-average output');
    }

    // NOTE: sample() is now exercised directly via reflection (STEP-23):
    // the structural memo-guard pin and the bounded-synthetic average pin
    // in the tests above. The renderSingleFrame → sample fallback path
    // still requires a GIF with no Image Descriptors, which fails
    // imagecreatefromstring() — those first-response legs stay covered
    // by the graceful-empty-array assertions.
}
