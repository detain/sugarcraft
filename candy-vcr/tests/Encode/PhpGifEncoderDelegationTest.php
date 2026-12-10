<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Encode;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\GifEncoder as CanonicalGifEncoder;
use SugarCraft\Animation\GifFrame;
use SugarCraft\Vcr\Encode\PhpGifEncoder;

/**
 * Pins the P3-2c-vcr replacement contract: candy-vcr's PhpGifEncoder is now
 * an app-side adapter over the canonical sugar-animation GifEncoder.
 *
 * These are the anti-regression guards for the delegation itself:
 * - the hand-rolled GIF assembly (LZW emitter, NETSCAPE literal) must never
 *   reappear under candy-vcr/src — its presence here would mean the encoder
 *   stopped delegating and the goldens' lineage forked back into two copies;
 * - every frame record must cover the WHOLE canvas (withDifferencing(false));
 *   a flip to dirty rects would move the .php.gif golden bytes and break the
 *   descriptor scan shape PhpGifEncoderLctTest relies on;
 * - the loop-0 NETSCAPE extension must stay present (withLoops(0));
 * - the adapter's output must be byte-identical to a direct canonical encode
 *   of the same rasters — the delegation promise made concrete.
 */
final class PhpGifEncoderDelegationTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('This test requires the GD extension.');
        }

        $this->tmpDir = sys_get_temp_dir() . '/candy-vcr-test-deleg-' . getmypid();
        if (!is_dir($this->tmpDir) && !@mkdir($this->tmpDir, 0700, true) && !is_dir($this->tmpDir)) {
            throw new \RuntimeException('could not create ' . $this->tmpDir);
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    public function testTheHandRolledEmitterGoneFromTheAppTree(): void
    {
        $needles = ['function lzwEncode', 'NETSCAPE2.0'];
        $hits = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(__DIR__ . '/../../src', \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            foreach ($needles as $needle) {
                if (str_contains($contents, $needle)) {
                    $hits[] = $file->getFilename() . ':' . $needle;
                }
            }
        }

        $this->assertSame([], $hits, 'candy-vcr/src must delegate GIF assembly to sugar-animation');
    }

    public function testEveryFrameRecordCoversTheWholeCanvas(): void
    {
        $paths = [
            $this->plainPng('a', [[1, 2, 3]]),
            $this->plainPng('b', [[1, 2, 3], [4, 5, 200]]),
        ];
        $gif = $this->tmpDir . '/rects.gif';
        (new PhpGifEncoder())->encode($paths, $gif, 10, [100, 200]);

        $records = $this->gifImageRecords((string) file_get_contents($gif));
        $this->assertCount(2, $records);
        foreach ($records as $index => $record) {
            $this->assertSame(0, $record['left'], "frame {$index} left must sit at the canvas origin");
            $this->assertSame(0, $record['top'], "frame {$index} top must sit at the canvas origin");
            $this->assertSame(8, $record['width'], "frame {$index} must carry the full canvas width");
            $this->assertSame(8, $record['height'], "frame {$index} must carry the full canvas height");
        }
    }

    public function testTheLoopExtensionSurvivesTheDelegation(): void
    {
        $gif = $this->tmpDir . '/loop.gif';
        (new PhpGifEncoder())->encode([$this->plainPng('l', [[9, 9, 9]])], $gif, 30);

        $bytes = (string) file_get_contents($gif);
        $this->assertStringStartsWith('GIF89a', $bytes);
        $this->assertStringContainsString('NETSCAPE2.0', $bytes, 'loop-0 NETSCAPE block is part of the golden byte contract');
    }

    public function testAdapterOutputIsByteIdenticalToADirectCanonicalEncode(): void
    {
        $pngs = [
            $this->plainPng('c1', [[12, 30, 44]]),
            $this->plainPng('c2', [[12, 30, 44], [250, 10, 10]]),
        ];

        $adapterGif = $this->tmpDir . '/adapter.gif';
        (new PhpGifEncoder())->encode($pngs, $adapterGif, 10, [100, 200]);

        $frames = [];
        foreach ([100, 200] as $index => $delayMs) {
            $image = imagecreatefrompng($pngs[$index]);
            $this->assertNotFalse($image);
            $frames[] = GifFrame::fromGdImage($image, $delayMs);
            imagedestroy($image);
        }
        $canonicalBytes = CanonicalGifEncoder::new()
            ->withDifferencing(false)
            ->withLoops(0)
            ->encode($frames);

        $this->assertSame(md5($canonicalBytes), md5_file($adapterGif));
    }

    /**
     * Write an 8x8 PNG painting each listed colour into successive pixels
     * (row-major from the origin); the rest stays black.
     *
     * @param list<array{int<0, 255>, int<0, 255>, int<0, 255>}> $colours
     * @return non-empty-string
     */
    private function plainPng(string $name, array $colours): string
    {
        $image = imagecreatetruecolor(8, 8);
        $this->assertNotFalse($image);
        $black = imagecolorallocate($image, 0, 0, 0);
        assert($black !== false);
        imagefilledrectangle($image, 0, 0, 7, 7, $black);
        $offset = 0;
        foreach ($colours as [$r, $g, $b]) {
            $x = $offset % 8;
            $y = intdiv($offset, 8);
            $colour = imagecolorallocate($image, $r, $g, $b);
            assert($colour !== false);
            imagesetpixel($image, $x, $y, $colour);
            $offset++;
        }
        $path = $this->tmpDir . '/' . $name . '.png';
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    /**
     * Structural GIF walker: returns each image descriptor's rect, skipping
     * extensions and LZW sub-block chains so pixel data can never masquerade
     * as a block introducer.
     *
     * @return list<array{left:int,top:int,width:int,height:int}>
     */
    private function gifImageRecords(string $bytes): array
    {
        $records = [];
        $i = 13; // past GIF89a header + logical screen descriptor
        $length = strlen($bytes);

        while ($i < $length) {
            $introducer = ord($bytes[$i]);
            if ($introducer === 0x3b) {
                break;
            }
            if ($introducer === 0x21) { // extension
                $i += 2; // introducer + label
                while ($i < $length && ($size = ord($bytes[$i])) !== 0) {
                    $i += $size + 1;
                }
                $i++; // empty terminator
                continue;
            }
            if ($introducer === 0x2c) { // image descriptor
                $unpack = unpack('vleft/vtop/vwidth/vheight/Cpacked', substr($bytes, $i + 1, 9));
                $this->assertNotFalse($unpack);
                $left = $unpack['left'];
                $top = $unpack['top'];
                $width = $unpack['width'];
                $height = $unpack['height'];
                assert(\is_int($left) && \is_int($top) && \is_int($width) && \is_int($height));
                $records[] = ['left' => $left, 'top' => $top, 'width' => $width, 'height' => $height];
                $i += 10;
                $packed = $unpack['packed'];
                assert(\is_int($packed));
                if (($packed & 0x80) !== 0) {
                    $i += 3 * (2 ** (($packed & 0x07) + 1)); // local colour table
                }
                $i++; // minimum code size
                while ($i < $length && ($size = ord($bytes[$i])) !== 0) {
                    $i += $size + 1;
                }
                $i++;
                continue;
            }
            $this->fail(sprintf('unexpected block introducer 0x%02x at byte %d', $introducer, $i));
        }

        return $records;
    }
}
