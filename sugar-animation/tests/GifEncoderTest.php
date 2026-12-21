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

    /**
     * sugar-animation-007 base-red pin: the NETSCAPE loop count is a 16-bit
     * field, so before the ceiling existed withLoops(65536) was accepted and
     * encode() wrote pack('v', 65536) = 0 — the INFINITE spelling, silently
     * inverting a finite request. Revert the door and this test goes red on
     * the accept.
     */
    public function testLoopCountAboveTheSixteenBitFieldRefuses(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('loop count no greater than 65535');
        GifEncoder::new()->withLoops(65536);
    }

    public function testEveryWiderLoopCountRefusesInTheSameVoice(): void
    {
        foreach ([65537, 100000, PHP_INT_MAX] as $loops) {
            try {
                GifEncoder::new()->withLoops($loops);
                $this->fail("withLoops({$loops}) must refuse");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('loop count no greater than 65535', $e->getMessage());
                $this->assertStringContainsString("got {$loops}", $e->getMessage());
            }
        }
    }

    public function testTheLoopCountCeilingIsLegalAndTransmittedWithoutWrapping(): void
    {
        // Boundary accept: the largest legal count must reach the field as
        // itself, never as the wrapped 0 the old shape produced.
        $gif = GifEncoder::new()->withLoops(65535)->encode([GifFrame::new(2, 2, self::flat(0x000000))]);
        $at = strpos($gif, 'NETSCAPE2.0');
        $this->assertNotFalse($at);
        $this->assertSame(65535, unpack('v', substr($gif, $at + 13, 2))[1]);

        // 0 stays the deliberate infinite spelling — the byte the wrap forged.
        $forever = GifEncoder::new()->withLoops(0)->encode([GifFrame::new(2, 2, self::flat(0x000000))]);
        $atForever = strpos($forever, 'NETSCAPE2.0');
        $this->assertNotFalse($atForever);
        $this->assertSame(0, unpack('v', substr($forever, $atForever + 13, 2))[1]);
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

    /**
     * sugar-animation-007: GifFrame::new() accepted any positive int, and the
     * encoder's pack('v', $width) wrapped 65536 to 0 — a corrupt logical
     * screen that still shipped. The door runs BEFORE the pixel-count check,
     * so the refusal names the dimension instead of a raster no caller could
     * have handed over.
     */
    public function testGifFrameRefusesWidthAboveTheSixteenBitField(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('GIF size fields are 16-bit');
        GifFrame::new(65536, 1, []);
    }

    public function testGifFrameRefusesHeightAboveTheSixteenBitField(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('got 1x65536');
        GifFrame::new(1, 65536, []);
    }

    public function testGifFrameAcceptsTheSixteenBitDimensionCeiling(): void
    {
        $frame = GifFrame::new(65535, 1, array_fill(0, 65535, 0x0A141E));
        $this->assertSame(65535, $frame->width);
        $this->assertSame(1, $frame->height);
        $this->assertCount(65535, $frame->pixels);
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

    /**
     * sugar-animation-004: withLoops()/withDifferencing() now fold through one
     * named private mutate(). The discriminating pin is that a wither carries
     * the OTHER field across the fold — a mutate() that dropped differencing
     * would emit dirty-rect bytes for the chained encoder here while every
     * single-frame fluent test stayed green.
     */
    public function testEachWitherCarriesTheOtherFieldThroughTheFold(): void
    {
        $base = array_fill(0, 12, 0x0A141E);
        $moved = $base;
        $moved[9] = 0x40E840;
        $frames = [
            GifFrame::new(4, 3, $base, 100),
            GifFrame::new(4, 3, $moved, 100),
        ];

        $chained = GifEncoder::new()->withDifferencing(false)->withLoops(7)->encode($frames);
        $reference = GifEncoder::new()->withLoops(7)->withDifferencing(false)->encode($frames);
        $this->assertSame($reference, $chained, 'the fold must carry differencing across withLoops()');

        // The compare above is only discriminating because the two modes
        // really do differ on this input: local motion shrinks the
        // differenced stream.
        $differenced = GifEncoder::new()->withLoops(7)->encode($frames);
        $this->assertNotSame($differenced, $chained);
        $this->assertLessThan(\strlen($chained), \strlen($differenced));
    }

    /**
     * sugar-animation-022(a): the bucket-mapped palette snap must assign the
     * SAME palette index as the brute-force nearest-survivor scan it
     * replaced. The reference below is a literal copy of that old walk; an
     * LCG-dense raster (stable ints, no mt_rand host drift) puts thousands
     * of colors past the 256 survivors, and the two maps must agree key for
     * key in insertion order. The corpus goldens pin the <=256-color regime
     * unmoved; this pins the snapped regime cannot move either.
     */
    public function testTheBoundedSnapAssignsExactlyWhatBruteForceScanningAssigned(): void
    {
        $build = new \ReflectionMethod(GifEncoder::class, 'buildPalette');
        $snap = new \ReflectionMethod(GifEncoder::class, 'mapToPalette');

        // Shape 1: a dense, uniform raster — the LCG's HIGH bits, since the
        // low bits of a mod-2^31 LCG cluster and would exercise only one
        // corner of the bucket cube.
        $state = 0x12345;
        $counts = [];
        for ($i = 0; $i < 4096; $i++) {
            $state = ($state * 1103515245 + 12345) & 0x7FFFFFFF;
            $rgb = ($state >> 8) & 0xFFFFFF;
            $counts[$rgb] = ($counts[$rgb] ?? 0) + 1;
        }
        $this->assertGreaterThan(256, \count($counts), 'the raster must put colors past the palette');
        $palette = $build->invoke(null, $counts);
        $map = $snap->invoke(null, $counts, $palette);
        $this->assertCount(256, $palette);
        $this->assertSame(
            self::bruteForceMap($counts, $palette),
            $map,
            'the bounded snap diverged from the brute-force assignment on a dense raster',
        );
        $this->assertGreaterThan(3000, \count($map), 'every observed color is mapped');

        // Shape 2: the clustered geometry that empty-cube walks die on —
        // every survivor in the dark slab (r, g < 16, b = 0), every dropped
        // color in the far bright corner. The floor test must still find the
        // exact nearest survivor for all of them.
        $clustered = [];
        for ($r = 0; $r < 16; $r++) {
            for ($g = 0; $g < 16; $g++) {
                $clustered[($r << 16) | ($g << 8)] = 10;
            }
        }
        for ($i = 0; $i < 512; $i++) {
            $clustered[0xF0F000 | ($i << 4)] = 1;
        }
        $palette2 = $build->invoke(null, $clustered);
        $map2 = $snap->invoke(null, $clustered, $palette2);
        $this->assertSame(
            self::bruteForceMap($clustered, $palette2),
            $map2,
            'the bounded snap diverged from the brute-force assignment on a clustered raster',
        );
    }

    /**
     * The pre-022 walk, kept verbatim as the pin's reference: nearest
     * survivor by squared RGB distance, palette visited in index order,
     * strict improvements only — so ties land on the lowest index.
     *
     * @param array<int,int> $counts  rgb24 => occurrences
     * @param list<int>      $palette
     *
     * @return array<int,int> rgb24 => palette index
     */
    private static function bruteForceMap(array $counts, array $palette): array
    {
        $expected = [];
        foreach ($palette as $idx => $rgb) {
            $expected[$rgb] = $idx;
        }
        foreach (array_keys($counts) as $rgb) {
            if (isset($expected[$rgb])) {
                continue;
            }
            $best = 0;
            $bestDistance = -1;
            foreach ($palette as $idx => $candidate) {
                $dr = (($rgb >> 16) & 0xFF) - (($candidate >> 16) & 0xFF);
                $dg = (($rgb >> 8) & 0xFF) - (($candidate >> 8) & 0xFF);
                $db = ($rgb & 0xFF) - ($candidate & 0xFF);
                $distance = $dr * $dr + $dg * $dg + $db * $db;
                if ($bestDistance === -1 || $distance < $bestDistance) {
                    $bestDistance = $distance;
                    $best = $idx;
                }
            }
            $expected[$rgb] = $best;
        }

        return $expected;
    }

    /**
     * sugar-animation-022(a): the bucket walk visits colors in ring order,
     * not palette-index order, so the tie rule ("nearest, ties to the lowest
     * index") needs its own pin — and it needs to be a pin the code cannot
     * satisfy by accident. The dropped 0x7F7F7F (count 1) sits EXACTLY as far
     * from survivor 0x5E7F7F as from survivor 0xA07F7F — 33 levels on the red
     * channel each — but the two live in different coarse cells: 0x5E7F7F is
     * in the ring right around 0x7F7F7F's own cell and is therefore scanned
     * FIRST, while 0xA07F7F is one ring out and only reaches the walk because
     * the pruning bound is strict (`33^2 > 1089` is false, so ring 2 is still
     * scanned). 0xA07F7F is the lower palette index (its count 30 outranks
     * the count-10 field), so the explicit tie arm — not the accident of
     * visiting order — is what hands it the snap. Strike that arm and this
     * test reddens; the count-DESC palette order is what keeps the winner out
     * of the first-scanned cell.
     */
    public function testASnappedTieGoesToTheLowestPaletteIndex(): void
    {
        $counts = [0x7F7F7F => 1, 0xA07F7F => 30];
        foreach (range(1, 254) as $i) {
            $counts[$i << 16] = 10;
        }
        $counts[0x5E7F7F] = 10;

        $build = new \ReflectionMethod(GifEncoder::class, 'buildPalette');
        $snap = new \ReflectionMethod(GifEncoder::class, 'mapToPalette');
        $palette = $build->invoke(null, $counts);
        $map = $snap->invoke(null, $counts, $palette);

        $this->assertCount(256, $palette);
        $this->assertArrayNotHasKey(0x7F7F7F, array_flip($palette), 'the count-1 color must be the dropped one');
        $indexFarRing = array_search(0xA07F7F, $palette, true);
        $indexNearRing = array_search(0x5E7F7F, $palette, true);
        $this->assertSame(0, $indexFarRing, 'the higher count sorts first, so the lowest index is the far-ring survivor');
        $this->assertLessThan($indexNearRing, $indexFarRing, 'the winner must NOT be in the first-scanned cell');
        $this->assertSame($indexFarRing, $map[0x7F7F7F], 'an equidistant snap must take the lowest index');
        $this->assertSame(
            self::bruteForceMap($counts, $palette),
            $map,
            'the tie snap must agree with the retired in-order scan',
        );
    }

    /**
     * sugar-animation-022(c): the encode-side budget refuses loud at the
     * frame door. The stand-in array is one pixel for a 2000x1001 raster —
     * if the door did not run on the AREA first, the refusal would name a
     * count mismatch instead, so the message is the proof of the order.
     */
    public function testGifFrameRefusesRastersAboveTheEncodePixelBudget(): void
    {
        try {
            GifFrame::new(2000, 1001, [0x0A141E]);
            $this->fail('the area door must refuse before the pixel-count check');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('encode budget', $e->getMessage());
            $this->assertStringContainsString('2000x1001', $e->getMessage());
            $this->assertStringContainsString('2000000', $e->getMessage());
        }
    }

    /**
     * sugar-animation-022(c): the boundary itself is legal — a raster of
     * exactly MAX_ENCODE_PIXELS pixels passes the door (the strict-greater
     * edge, same spelling as the decoder's screen cap).
     */
    public function testGifFrameAcceptsExactlyTheEncodePixelBudget(): void
    {
        $frame = GifFrame::new(2000, 1000, array_fill(0, 2_000_000, 0x0A141E));
        $this->assertSame(GifEncoder::MAX_ENCODE_PIXELS, $frame->width * $frame->height);
        $this->assertCount(2_000_000, $frame->pixels);
    }
}
