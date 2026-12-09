<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\GifEncoder;
use SugarCraft\Animation\GifFrame;
use SugarCraft\Testing\Snapshot\Assertions;

/**
 * Byte-level contract tests for the pure-PHP GIF encoder: the exact stream
 * layout (header/NETSCAPE/GCE/descriptor/LCT), loop and delay arithmetic,
 * the doors on bad input, and golden-file byte stability.
 *
 * These run WITHOUT ext-gd — frames come from {@see GifFrame::new()} flat
 * rasters — so the encoder's host-invariance claim is testable everywhere.
 */
final class GifEncoderTest extends TestCase
{
    private string $fixturesDir;

    protected function setUp(): void
    {
        $this->fixturesDir = __DIR__ . '/fixtures';
    }

    /**
     * @return list<int> a 2x2 raster of flat color
     */
    private static function flat(int $rgb): array
    {
        return [$rgb, $rgb, $rgb, $rgb];
    }

    public function testTheStreamHeaderMatchesTheLineageLayout(): void
    {
        $gif = GifEncoder::new()->encode([GifFrame::new(2, 2, self::flat(0x102030))]);

        $this->assertStringStartsWith('GIF89a', $gif);
        // Logical screen: 2x2, no Global Colour Table, colour resolution 8.
        $this->assertSame("\x02\x00\x02\x00\x70\x00\x00", substr($gif, 6, 7));
        $this->assertStringEndsWith("\x3b", $gif);
    }

    public function testTheDefaultLoopCountEmitsInfiniteNetscape(): void
    {
        $gif = GifEncoder::new()->encode([GifFrame::new(2, 2, self::flat(0x000000))]);

        $this->assertStringContainsString('NETSCAPE2.0', $gif);
        $block = "\x21\xff\x0bNETSCAPE2.0\x03\x01" . pack('v', 0) . "\x00";
        $this->assertNotFalse(strpos($gif, $block));
    }

    public function testLoopsCarriesTheRequestedLoopCount(): void
    {
        $gif = GifEncoder::new()->withLoops(2)->encode([GifFrame::new(2, 2, self::flat(0x000000))]);

        $block = "\x21\xff\x0bNETSCAPE2.0\x03\x01" . pack('v', 2) . "\x00";
        $this->assertNotFalse(strpos($gif, $block));
    }

    public function testPlayOnceOmitsTheNetscapeBlockEntirely(): void
    {
        $gif = GifEncoder::new()->withLoops(1)->encode([GifFrame::new(2, 2, self::flat(0x000000))]);

        $this->assertStringNotContainsString('NETSCAPE2.0', $gif);
        // Without the 19-byte block the first GCE starts right after the header.
        $this->assertSame("\x21\xf9\x04\x00", substr($gif, 13, 4));
    }

    public function testDelaysLandInTheGraphicControlTicks(): void
    {
        // Header 13 + NETSCAPE 19 puts the first GCE at 32: packed flag at
        // 35, the delay u16 at 36.
        $cases = [33 => 3, 0 => 1, 2000 => 200, 5 => 1];
        foreach ($cases as $ms => $ticks) {
            $gif = GifEncoder::new()->encode([GifFrame::new(2, 2, self::flat(0x000000), $ms)]);
            $this->assertSame("\x21\xf9\x04\x00", substr($gif, 32, 4), "GCE prologue for {$ms}ms");
            $delay = unpack('v', substr($gif, 36, 2))[1];
            $this->assertSame($ticks, $delay, "delay ticks for {$ms}ms");
            // No user input, no disposal, no transparency — packed 0, and the
            // terminator fields stay zero.
            $this->assertSame("\x00\x00", substr($gif, 38, 2));
        }
    }

    public function testASingleFrameEncodesIdenticallyWithAndWithoutDifferencing(): void
    {
        $frame = GifFrame::new(2, 2, [0x010203, 0x040506, 0x070809, 0x0A0B0C]);
        $differenced = GifEncoder::new()->encode([$frame]);
        $reference = GifEncoder::new()->withDifferencing(false)->encode([$frame]);

        $this->assertSame($differenced, $reference);
    }

    public function testEncodingIsDeterministicAcrossRuns(): void
    {
        $frames = [
            GifFrame::new(2, 2, [0x000000, 0x010101, 0x020202, 0x030303], 40),
            GifFrame::new(2, 2, [0x000000, 0x010101, 0xFF00FF, 0x030303], 40),
        ];
        $first = GifEncoder::new()->withLoops(3)->encode($frames);
        $second = GifEncoder::new()->withLoops(3)->encode($frames);

        $this->assertSame($first, $second);
    }

    public function testGoldensPinTheByteStream(): void
    {
        // Three-frame 4x3 "pixel crawl": each frame moves one bright pixel,
        // exercising the differenced-rect path in the golden bytes.
        $base = array_fill(0, 12, 0x0A141E);
        $f0 = $base;
        $f0[0] = 0xE84040;
        $f1 = $base;
        $f1[5] = 0x40E840;
        $f2 = $base;
        $f2[11] = 0x4040E8;
        // Named locals + a counted assertion each: a byte-identical golden
        // compare returns silently (see GoldenRenderTest house pattern), so
        // without these the method would score as "no assertions" (Risky).
        $differenced = GifEncoder::new()->encode([
            GifFrame::new(4, 3, $f0, 100),
            GifFrame::new(4, 3, $f1, 100),
            GifFrame::new(4, 3, $f2, 100),
        ]);
        $this->assertNotEmpty($differenced);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/gif-crawl-differenced.golden',
            $differenced,
        );

        $full = GifEncoder::new()->withDifferencing(false)->encode([
            GifFrame::new(4, 3, $f0, 100),
            GifFrame::new(4, 3, $f1, 100),
            GifFrame::new(4, 3, $f2, 100),
        ]);
        $this->assertNotEmpty($full);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/gif-crawl-full.golden',
            $full,
        );

        $flat = GifEncoder::new()->withLoops(1)->encode([GifFrame::new(2, 2, self::flat(0x800080), 250)]);
        $this->assertNotEmpty($flat);
        Assertions::assertGoldenAnsi(
            $this->fixturesDir . '/gif-flat-2x2.golden',
            $flat,
        );
    }

    public function testDifferencedGoldensAreShorterThanTheFullFrameGoldens(): void
    {
        foreach (['gif-crawl-differenced.golden', 'gif-crawl-full.golden'] as $name) {
            if (!\is_file($this->fixturesDir . '/' . $name)) {
                $this->markTestSkipped('goldens not yet baselined');
            }
        }

        $differenced = file_get_contents($this->fixturesDir . '/gif-crawl-differenced.golden');
        $full = file_get_contents($this->fixturesDir . '/gif-crawl-full.golden');
        $this->assertNotFalse($differenced);
        $this->assertNotFalse($full);

        $this->assertLessThan(strlen($full), strlen($differenced), 'local motion must shrink the stream');
    }

    public function testEmptyFrameListRefuses(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('at least one frame');
        GifEncoder::new()->encode([]);
    }

    public function testMismatchedFrameDimensionsRefuse(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('must match the first frame');
        GifEncoder::new()->encode([
            GifFrame::new(2, 2, self::flat(0x000000)),
            GifFrame::new(3, 2, array_fill(0, 6, 0x000000)),
        ]);
    }

    public function testARefusedEncodeProducesNoBytes(): void
    {
        // The encoder returns a whole string, so every refusal raises BEFORE
        // any GIF bytes exist — a caller can never observe a half-written
        // stream. Pinned explicitly: the assignment never happens on the
        // refusal path.
        $bytes = null;
        try {
            $bytes = GifEncoder::new()->encode([
                GifFrame::new(2, 2, self::flat(0x000000)),
                GifFrame::new(3, 2, array_fill(0, 6, 0x000000)),
            ]);
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('must match the first frame', $e->getMessage());
        }
        self::assertNull($bytes, 'a refused encode must not produce bytes');
    }

    public function testNegativeLoopCountRefuses(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-negative loop count');
        GifEncoder::new()->withLoops(-1);
    }

    public function testGifFrameDoorsRefuseBadRasters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        GifFrame::new(0, 1, []);
    }

    public function testGifFrameRefusesPixelCountMismatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('pixels for a 2x2 raster');
        GifFrame::new(2, 2, [0x000000, 0x000000, 0x000000]);
    }

    public function testGifFrameRefusesOutOfRangePixels(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not an RGB24 int');
        GifFrame::new(2, 2, [0x000000, 0x1000000, 0x000000, 0x000000]);
    }

    public function testGifFrameRefusesNegativeDelay(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('non-negative delayMs');
        GifFrame::new(2, 2, self::flat(0x000000), -1);
    }

    public function testTheBuilderAndFluentSettersLeaveTheReceiverUntouched(): void
    {
        $encoder = GifEncoder::new();
        $looped = $encoder->withLoops(4);
        $plain = $looped->withDifferencing(false);

        $this->assertNotSame($encoder, $looped);
        $this->assertNotSame($looped, $plain);
        // The original still emits the default infinite loop + differencing.
        $this->assertStringContainsString('NETSCAPE2.0', $encoder->encode([GifFrame::new(2, 2, self::flat(0))]));
    }
}
