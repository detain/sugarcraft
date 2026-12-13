<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\AnimatedPngEncoder;
use SugarCraft\Image\ApngDecoder;

/**
 * Pins for the pure-PHP APNG writer. The load-bearing contract is the
 * round trip through this library's own decoder: AnimatedPngEncoder exists
 * to feed ApngDecoder, so every behavioral pin encodes, decodes, and judges
 * the decomposed frames — not just container bytes.
 */
final class AnimatedPngEncoderTest extends TestCase
{
    private const RED = "\xff\x00\x00\xff";
    private const GREEN = "\x00\xff\x00\xff";

    public function testTwoFramesRoundTripThroughTheDecoder(): void
    {
        $frames = [
            self::solidFrame(3, 2, self::RED, 33),
            self::solidFrame(3, 2, self::GREEN, 100),
        ];

        $bytes = AnimatedPngEncoder::new()->encode($frames);
        self::assertStringStartsWith("\x89PNG\r\n\x1a\n", $bytes);

        $decoded = ApngDecoder::decode($bytes, 10_000_000);

        self::assertCount(2, $decoded);
        self::assertSame(3, $decoded[0]['width']);
        self::assertSame(2, $decoded[0]['height']);
        self::assertSame($frames[0]['rgba'], $decoded[0]['rgba']);
        self::assertSame($frames[1]['rgba'], $decoded[1]['rgba']);
        self::assertSame([33, 100], [$decoded[0]['delayMs'], $decoded[1]['delayMs']]);
    }

    public function testSingleFrameContainerStillDecodesAsAPlainPng(): void
    {
        $bytes = AnimatedPngEncoder::new()->encode([
            self::solidFrame(3, 2, self::RED, 50),
        ]);

        $info = @getimagesizefromstring($bytes);
        self::assertIsArray($info, 'a single-frame APNG must still read as a PNG');
        self::assertSame([3, 2], [$info[0], $info[1]]);

        $decoded = ApngDecoder::decode($bytes, 10_000_000);
        self::assertCount(1, $decoded);
        self::assertSame(50, $decoded[0]['delayMs']);
    }

    public function testActLChunkCarriesFrameCountAndPlays(): void
    {
        $frames = [
            self::solidFrame(2, 2, self::RED, 10),
            self::solidFrame(2, 2, self::GREEN, 10),
        ];

        $default = self::actLCounts(AnimatedPngEncoder::new()->encode($frames));
        self::assertSame([2, AnimatedPngEncoder::LOOP_INFINITE], $default, 'default loops are infinite');

        $twice = self::actLCounts(AnimatedPngEncoder::new()->withLoops(2)->encode($frames));
        self::assertSame([2, 2], $twice);

        $once = self::actLCounts(AnimatedPngEncoder::new()->withLoops(1)->encode($frames));
        self::assertSame([2, 1], $once);
    }

    public function testChunkOrderIsSignatureThenIhdrActLThenFrameEvents(): void
    {
        $bytes = AnimatedPngEncoder::new()->encode([
            self::solidFrame(3, 2, self::RED, 33),
            self::solidFrame(3, 2, self::GREEN, 100),
        ]);

        self::assertSame(
            ['IHDR', 'acTL', 'fcTL', 'IDAT', 'fcTL', 'fdAT', 'IEND'],
            self::chunkTypes($bytes),
            'frame 0 rides IDAT and later frames ride fdAT, each behind its own fcTL',
        );
    }

    public function testFrameEventSequenceNumbersStrictlyIncreaseAcrossFctlAndFdAT(): void
    {
        $bytes = AnimatedPngEncoder::new()->encode([
            self::solidFrame(2, 1, self::RED, 10),
            self::solidFrame(2, 1, self::GREEN, 10),
            self::solidFrame(2, 1, self::RED, 10),
        ]);

        $sequences = [];
        $offset = 8;
        while ($offset + 8 <= strlen($bytes)) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            $data = substr($bytes, $offset + 8, $length);
            if ($type === 'fcTL' || $type === 'fdAT') {
                $sequences[] = unpack('N', substr($data, 0, 4))[1];
            }
            $offset += 12 + $length;
        }

        self::assertSame([1, 2, 3, 4, 5], $sequences, 'sequence numbers burn one per fcTL AND per fdAT');
    }

    public function testEncodingTheSameFramesTwiceYieldsIdenticalBytes(): void
    {
        $frames = [
            self::solidFrame(3, 2, self::RED, 33),
            self::solidFrame(3, 2, self::GREEN, 100),
        ];

        $first = AnimatedPngEncoder::new()->encode($frames);
        $second = AnimatedPngEncoder::new()->encode($frames);
        self::assertSame($first, $second, 'a byte-frozen wire family demands deterministic output');

        $looped = AnimatedPngEncoder::new()->withLoops(1)->encode($frames);
        self::assertNotSame($first, $looped, 'a different loop count must be visible in the bytes');
    }

    public function testWithLoopsIsImmutable(): void
    {
        $base = AnimatedPngEncoder::new();
        $looped = $base->withLoops(3);

        self::assertNotSame($base, $looped);

        $frames = [self::solidFrame(2, 2, self::RED, 10)];
        self::assertSame(
            [1, AnimatedPngEncoder::LOOP_INFINITE],
            self::actLCounts($base->encode($frames)),
            'deriving a looped encoder must not retro-mutate the original',
        );
    }

    public function testWithLoopsRefusesNegativeCounts(): void
    {
        try {
            AnimatedPngEncoder::new()->withLoops(-1);
            self::fail('withLoops() accepted a negative count');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('non-negative', $e->getMessage());
        }
    }

    public function testEmptyFrameListIsRefused(): void
    {
        try {
            AnimatedPngEncoder::new()->encode([]);
            self::fail('encode() accepted an empty frame list');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('at least one frame', $e->getMessage());
        }
    }

    public function testRaggedFrameDimensionsAreRefused(): void
    {
        try {
            AnimatedPngEncoder::new()->encode([
                self::solidFrame(3, 2, self::RED, 10),
                self::solidFrame(2, 3, self::GREEN, 10),
            ]);
            self::fail('encode() accepted frames of mismatched dimensions');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('share dimensions', $e->getMessage());
        }
    }

    public function testRgbaPayloadLengthMustMatchTheDeclaredFrame(): void
    {
        try {
            AnimatedPngEncoder::new()->encode([[
                'rgba' => self::RED . self::RED,
                'width' => 3,
                'height' => 2,
                'delayMs' => 10,
            ]]);
            self::fail('encode() accepted a short RGBA payload');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('RGBA bytes', $e->getMessage());
        }
    }

    public function testNegativeAndOversizedDelaysAreRefused(): void
    {
        try {
            AnimatedPngEncoder::new()->encode([
                self::solidFrame(2, 2, self::RED, -1),
            ]);
            self::fail('encode() accepted a negative delay');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('negative delay', $e->getMessage());
        }

        try {
            AnimatedPngEncoder::new()->encode([
                self::solidFrame(2, 2, self::RED, 65_536),
            ]);
            self::fail('encode() accepted a delay past the uint16 ceiling');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('uint16', $e->getMessage());
        }
    }

    public function testPixelCeilingRefusesOversizedFramesAndZeroDisablesTheGuard(): void
    {
        $frames = [self::solidFrame(3, 2, self::RED, 10)];

        try {
            AnimatedPngEncoder::new()->encode($frames, 5);
            self::fail('encode() accepted a frame above the pixel ceiling');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('ceiling', $e->getMessage());
        }

        $bytes = AnimatedPngEncoder::new()->encode($frames, 0);
        self::assertStringStartsWith("\x89PNG", $bytes, 'a zero ceiling disables the guard, mirroring the decoders');
    }

    public function testZeroDelayRoundTripsAsZeroMilliseconds(): void
    {
        $decoded = ApngDecoder::decode(
            AnimatedPngEncoder::new()->encode([self::solidFrame(2, 2, self::RED, 0)]),
            10_000_000,
        );

        self::assertSame(0, $decoded[0]['delayMs']);
    }

    public function testIsAvailableAnswersWithTheZlibExtension(): void
    {
        self::assertTrue(AnimatedPngEncoder::isAvailable());
    }

    /**
     * @return array{width:int,height:int,rgba:string,delayMs:int}
     */
    private static function solidFrame(int $width, int $height, string $rgba, int $delayMs): array
    {
        return [
            'width' => $width,
            'height' => $height,
            'rgba' => str_repeat($rgba, $width * $height),
            'delayMs' => $delayMs,
        ];
    }

    /**
     * @return array{0:int,1:int} the [num_frames, num_plays] pair read live from acTL
     */
    private static function actLCounts(string $bytes): array
    {
        $at = strpos($bytes, 'acTL');
        self::assertIsInt($at, 'the container is missing its acTL chunk');
        // bytes: [4 len][4 type][data][4 crc] — data starts four past the type.
        $counts = unpack('N2', substr($bytes, $at + 4, 8));
        self::assertIsArray($counts);

        return [$counts[1], $counts[2]];
    }

    /**
     * @return list<string>
     */
    private static function chunkTypes(string $bytes): array
    {
        $types = [];
        $offset = 8;
        while ($offset + 8 <= strlen($bytes)) {
            $length = unpack('N', substr($bytes, $offset, 4))[1];
            $types[] = substr($bytes, $offset + 4, 4);
            $offset += 12 + $length;
        }

        return $types;
    }
}
