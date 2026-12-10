<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Encode;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Encode\GifEncoder;
use SugarCraft\Vcr\Encode\PhpGifEncoder;
use SugarCraft\Vcr\Tests\Support\Stream;

/**
 * Tests for PhpGifEncoder.
 */
final class PhpGifEncoderTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/candy-vcr-test-php-' . getmypid();
        if (!mkdir($this->tmpDir) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException('Failed to create temp dir');
        }
    }

    protected function tearDown(): void
    {
        $files = glob($this->tmpDir . '/*') ?: [];
        foreach ($files as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testIsAvailableReturnsTrueWhenGdLoaded(): void
    {
        $encoder = new PhpGifEncoder();
        $this->assertSame(extension_loaded('gd'), $encoder->isAvailable());
    }

    /**
     * Byte-identity contract (VCR-S17 lineage), relocated to the whole-GIF
     * level by P3-2c-vcr.
     *
     * The encoder's internals (hand-rolled header/LCT/LZW emitter) were
     * replaced by delegation to the canonical sugar-animation GifEncoder,
     * whose byte layout is lineage-faithful. These md5 values were captured
     * from the PREVIOUS implementation on this exact geometry-only fixture
     * set — zero-golden-movement law for the whole encoded artifact, not just
     * the LZW payload: identical input rasters must keep producing identical
     * GIF bytes forever. If one of these moves, a later change altered
     * encoded bytes and the goldens need a disclosed re-pin.
     *
     * Fixtures are pure geometry (no fonts) so the pixels — and therefore the
     * bytes — are host-invariant; the old per-emitter-shape md5 cases covered
     * raw index streams (empty / single-byte) that cannot exist at GIF level
     * (a GifFrame is at least 1 px). The emitter branches they guarded are
     * pinned by the canonical lib's own suite
     * (sugar-animation/tests/GifLzwTest.php: stripes round-trip, the
     * 16384-px clear-on-full continuation, and cross-run determinism).
     */
    public function testGifOutputIsByteStableAcrossTheReplacement(): void
    {
        $encoder = new PhpGifEncoder();

        $paths = $this->stabilityFixtures();

        $pins = [
            'f1-solid-fps30' => [[$paths['f1']], 30, null, 'f7286cd3c7b2a3cabb21c34ea02e0727'],
            'f2-bands-fps10' => [[$paths['f2']], 10, null, '6ab73f9aaf7aa571dc232b2d1be6c2af'],
            'f3-many-fps30' => [[$paths['f3']], 30, null, 'ab247341c6a1507b9b082899d24d521e'],
            'f4-pair-durations' => [[$paths['f4a'], $paths['f4b']], 10, [100, 200], 'e691cb6676579a9e5a6e59ebbab08a19'],
            'f4-pair-nodurations' => [[$paths['f4a'], $paths['f4b']], 8, null, 'd74c8d8e571d990d4ff50e711f4ede2e'],
        ];

        foreach ($pins as $name => [$framePaths, $fps, $durations, $pin]) {
            $gif = $this->tmpDir . '/' . $name . '.gif';
            $this->assertTrue($encoder->encode($framePaths, $gif, $fps, $durations));
            $this->assertSame($pin, md5_file($gif), "encoded bytes for '{$name}' must stay byte-identical");
        }
    }

    /**
     * Slope guard (VCR-S17 lineage), relocated to the public encode path by
     * P3-2c-vcr: encoding a multi-megapixel uniform frame — the dominant
     * shape of real terminal frames — must stay comfortably bounded. The 8 s
     * ceiling only trips on a regression back to quadratic behaviour (which
     * would need minutes).
     */
    public function testUniformMegapixelEncodeStaysWithinBounds(): void
    {
        $encoder = new PhpGifEncoder();

        $image = imagecreatetruecolor(1920, 1000);
        $this->assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, 1919, 999, $this->allocate($image, 12, 34, 56));
        $png = $this->tmpDir . '/megapixel-uniform.png';
        imagepng($image, $png);
        imagedestroy($image);

        $gif = $this->tmpDir . '/megapixel-uniform.gif';
        $start = microtime(true);
        $this->assertTrue($encoder->encode([$png], $gif, 30));
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(8.0, $elapsed, sprintf('1.92 Mpx uniform encode took %.2f s — quadratic slope is back', $elapsed));
    }

    /**
     * @param int<0, 255> $r
     * @param int<0, 255> $g
     * @param int<0, 255> $b
     */
    private function allocate(\GdImage $image, int $r, int $g, int $b): int
    {
        $colour = imagecolorallocate($image, $r, $g, $b);
        assert($colour !== false);

        return $colour;
    }

    /**
     * @param int<1, max> $w
     * @param int<1, max> $h
     */
    private static function makeCanvas(int $w, int $h): \GdImage
    {
        $image = imagecreatetruecolor($w, $h);
        self::assertNotFalse($image);

        return $image;
    }

    /**
     * @return array<string, non-empty-string> name => PNG path (written under tmpDir)
     */
    private function stabilityFixtures(): array
    {
        $f1 = self::makeCanvas(8, 8);
        imagefilledrectangle($f1, 0, 0, 7, 7, $this->allocate($f1, 255, 0, 0));

        $f2 = self::makeCanvas(16, 16);
        imagefilledrectangle($f2, 0, 0, 15, 7, $this->allocate($f2, 10, 20, 30));
        imagefilledrectangle($f2, 0, 8, 15, 15, $this->allocate($f2, 200, 100, 50));

        $f3 = self::makeCanvas(24, 24);
        for ($y = 0; $y < 24; $y++) {
            for ($x = 0; $x < 24; $x++) {
                imagesetpixel($f3, $x, $y, $this->allocate($f3, ($x * 11) % 256, ($y * 13) % 256, (($x + $y) * 7) % 256));
            }
        }

        $f4a = self::makeCanvas(8, 8);
        imagefilledrectangle($f4a, 0, 0, 7, 7, $this->allocate($f4a, 0, 0, 0));

        $f4b = self::makeCanvas(8, 8);
        imagefilledrectangle($f4b, 0, 0, 7, 7, $this->allocate($f4b, 0, 0, 0));
        imagesetpixel($f4b, 3, 4, $this->allocate($f4b, 255, 255, 255));

        $out = [];
        foreach (['f1' => $f1, 'f2' => $f2, 'f3' => $f3, 'f4a' => $f4a, 'f4b' => $f4b] as $name => $image) {
            $path = $this->tmpDir . '/' . $name . '.png';
            imagepng($image, $path);
            imagedestroy($image);
            $out[$name] = $path;
        }

        return $out;
    }

    public function testNameReturnsPhp(): void
    {
        $encoder = new PhpGifEncoder();
        $this->assertEquals('php', $encoder->name());
    }

    public function testImplementsGifEncoderInterface(): void
    {
        // Compile-time guarantee — `PhpGifEncoder implements GifEncoder`
        // is enforced by the type system. Use a reflection check so the
        // test still has runtime value if someone re-shuffles interfaces.
        $impls = class_implements(PhpGifEncoder::class);
        $this->assertIsArray($impls);
        $this->assertArrayHasKey(GifEncoder::class, $impls);
    }

    public function testEncodeRequiresFrames(): void
    {
        $encoder = new PhpGifEncoder();
        $outputPath = $this->tmpDir . '/out.gif';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No frames provided');
        $encoder->encode([], $outputPath);
    }

    public function testEncodeSingleFrame(): void
    {
        $encoder = new PhpGifEncoder();
        if (!$encoder->isAvailable()) {
            $this->markTestSkipped('GD not available');
        }

        $pngPath = $this->createPngFrame('A');
        $outputPath = $this->tmpDir . '/out.gif';

        $result = $encoder->encode([$pngPath], $outputPath, 30);

        $this->assertTrue($result);
        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    public function testEncodeMultipleFrames(): void
    {
        $encoder = new PhpGifEncoder();
        if (!$encoder->isAvailable()) {
            $this->markTestSkipped('GD not available');
        }

        $frames = [
            $this->createPngFrame('A'),
            $this->createPngFrame('B'),
            $this->createPngFrame('C'),
        ];
        $outputPath = $this->tmpDir . '/out.gif';

        $result = $encoder->encode($frames, $outputPath, 10);

        $this->assertTrue($result);
        $this->assertFileExists($outputPath);
        $this->assertGreaterThan(0, filesize($outputPath));
    }

    public function testEncodeOutputIsValidGif(): void
    {
        $encoder = new PhpGifEncoder();
        if (!$encoder->isAvailable()) {
            $this->markTestSkipped('GD not available');
        }

        $pngPath = $this->createPngFrame('X');
        $outputPath = $this->tmpDir . '/out.gif';

        $encoder->encode([$pngPath], $outputPath, 30);

        $content = Stream::read($outputPath);
        $this->assertNotEmpty($content);
        $this->assertStringStartsWith('GIF89a', $content);
    }

    public function testEncodeWithDurations(): void
    {
        $encoder = new PhpGifEncoder();
        if (!$encoder->isAvailable()) {
            $this->markTestSkipped('GD not available');
        }

        $frames = [
            $this->createPngFrame('A'),
            $this->createPngFrame('B'),
        ];
        $outputPath = $this->tmpDir . '/out.gif';
        $durations = [100, 200];

        $result = $encoder->encode($frames, $outputPath, 30, $durations);

        $this->assertTrue($result);
        $this->assertFileExists($outputPath);
    }

    public function testLzwEncodeProducesCorrectOutput(): void
    {
        $encoder = new PhpGifEncoder();
        if (!$encoder->isAvailable()) {
            $this->markTestSkipped('GD not available');
        }

        $pngPath = $this->createPngFrame('!');
        $outputPath = $this->tmpDir . '/out.gif';

        $encoder->encode([$pngPath], $outputPath, 30);

        $this->assertFileExists($outputPath);
        $bytes = Stream::read($outputPath);
        $this->assertIsString($bytes);

        $this->assertStringStartsWith('GIF89a', $bytes);
        $this->assertStringContainsString("\x21\xf9", $bytes);
        $this->assertStringContainsString("\x2c", $bytes);
        $this->assertStringEndsWith("\x3b", $bytes);
    }

    /**
     * @return non-empty-string
     */
    private function createPngFrame(string $char): string
    {
        $img = imagecreatetruecolor(8, 16);
        $this->assertNotFalse($img);
        $bg = imagecolorallocate($img, 0, 0, 0);
        $fg = imagecolorallocate($img, 255, 255, 255);
        $this->assertNotFalse($bg);
        $this->assertNotFalse($fg);
        imagefilledrectangle($img, 0, 0, 7, 15, $bg);

        $fontPath = $this->getFontPath();
        if ($fontPath !== null && is_file($fontPath)) {
            imagettftext($img, 14, 0, 0, 13, $fg, $fontPath, $char);
        } else {
            imagestring($img, 1, 0, 0, $char, $fg);
        }

        $path = $this->tmpDir . '/frame_' . md5($char . microtime()) . '.png';
        imagepng($img, $path);
        imagedestroy($img);

        return $path;
    }

    private function getFontPath(): ?string
    {
        $font = __DIR__ . '/../../fonts/DejaVuSansMono.ttf';
        if (is_file($font)) {
            return $font;
        }

        $systemFonts = [
            '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf',
            '/usr/share/fonts/truetype/freefont/FreeMono.ttf',
            '/usr/share/fonts/truetype/noto/NotoSansMono-Regular.ttf',
        ];

        foreach ($systemFonts as $f) {
            if (is_file($f)) {
                return $f;
            }
        }

        return null;
    }
}
