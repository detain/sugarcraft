<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Animation\Decoder as AnimationDecoder;
use SugarCraft\Image\ApngDecoder;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Lang;
use SugarCraft\Image\Tests\Support\AnimatedImageFixtures as F;

/**
 * Round-2 review regressions for the animated-file ingress (PR #1442). These pin the
 * bypasses the adversarial re-attack demonstrated survived round 1: sugar-animation's
 * header walk landing on positions the container does not describe (NEW-1 — since
 * flip's `2d5117e1e` resync only its blind fixed-8-byte GCE skip and one-byte advance
 * on an unknown block remain; the clone's parity with flip is pinned in
 * {@see ImageSourceGifFlipWalkParityTest}), a FIFO/device swapped into the read path blocking the caller
 * (NEW-5), absurd geometry reaching `str_repeat()` as a raw `TypeError` once the pixel
 * budget is disabled (NEW-6), and a non-PNG stream decoding past a missing signature
 * check (NEW-7).
 *
 * @covers \SugarCraft\Image\ImageSource
 * @covers \SugarCraft\Image\ApngDecoder
 */
final class ImageSourceAnimatedSecurityTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $path) {
            @unlink($path);
        }
        $this->temp = [];
    }

    private function write(string $name, string $bytes): string
    {
        $path = sys_get_temp_dir() . '/mosaic-sec-' . $name;
        file_put_contents($path, $bytes);
        $this->temp[] = $path;

        return $path;
    }

    /**
     * Reflect one of the private static GIF descriptor-offset-list walkers into
     * the test (they return `list<int>` of byte offsets; frame counts are
     * derived by `count()` at the call site — the thin int wrappers that used
     * to hide that were test-only and are gone, SI-36).
     */
    private function gifOffsetsProbe(string $method): \Closure
    {
        $rm = new \ReflectionMethod(ImageSource::class, $method);
        $rm->setAccessible(true);

        return static fn(string $bytes): array => $rm->invoke(null, $bytes);
    }

    /**
     * Sanity anchor for the clean-GIF case: on a WELL-FORMED GIF the honest container
     * count, the flip-walk predictor, and sugar-animation's actual return all agree. This is
     * exactly the condition under which the offset-list reconcile PASSES and the loader
     * proceeds — when flip lands on the honest descriptor positions its pixels are
     * trustworthy, so the (now-equal) lists also make the aggregate cost bound exact.
     */
    public function testFlipWalkPredictorEqualsFlipActualReturnOnCleanGifs(): void
    {
        // Derive counts from the SAME offset lists production reconciles at
        // :969-970 — the thin int wrappers are gone (SI-36). `count()` of each
        // walker's list is exactly what they returned.
        $flipOffsets   = $this->gifOffsetsProbe('gifFlipWalkDescriptorOffsets');
        $honestOffsets = $this->gifOffsetsProbe('gifHonestDescriptorOffsets');
        $predicted     = static fn(string $bytes): int => count($flipOffsets($bytes));
        $declared      = static fn(string $bytes): int => count($honestOffsets($bytes));
        $colors        = [[0, 0, 0], [255, 0, 0], [0, 255, 0]];

        foreach ([2, 4] as $n) {
            $frames = [];
            for ($i = 0; $i < $n; $i++) {
                $frames[] = ['pixels' => array_fill(0, 4, ($i % 3) + 1), 'delay' => 10 + $i];
            }
            $gif = F::gif(2, 2, $colors, $frames);
            $path = $this->write("clean{$n}.gif", $gif);

            $actual = count(AnimationDecoder::decode($path, 2, 2));

            self::assertSame($n, $declared($gif), "honest walk of a {$n}-frame GIF");
            self::assertSame($actual, $predicted($gif), "flip-walk prediction must equal flip's real return ({$n}f)");
        }
    }

    /**
     * Round-4 CRITICAL-2: a phantom descriptor that preserves the frame COUNT while
     * shifting a frame POSITION must be refused. sugar-animation skips a Graphics Control
     * Extension by a BLIND fixed 8 bytes regardless of its declared sub-block length, so
     * a GCE whose data is longer than 8 lands flip's cursor INSIDE the extension body —
     * onto a 0x2C that is NOT a real Image Descriptor. Here the honest walk lands on
     * frame positions {25,51} and flip's walk on {25,47}: same count (2), different
     * positions. A count-only reconcile would ACCEPT this and emit the phantom@47 bytes
     * as an authentic frame; the offset-list reconcile refuses it.
     */
    public function testGifPhantomDescriptorSameCountDifferentPositionIsRefused(): void
    {
        // 2×2 logical screen, 4-entry global colour table.
        $b  = 'GIF89a' . pack('v', 2) . pack('v', 2) . chr(0x81) . chr(0) . chr(0);
        $b .= "\x00\x00\x00\xff\x00\x00\x00\xff\x00\x00\x00\xff"; // GCT (4 entries)
        // Frame 1: real image descriptor @ offset 25, then a short LZW data run.
        $b .= chr(0x2C) . pack('v', 0) . pack('v', 0) . pack('v', 2) . pack('v', 2) . chr(0x00);
        $b .= chr(0x02) . chr(0x01) . chr(0x44) . chr(0x00);
        // A Graphics Control Extension declared 8 bytes long; flip's blind +8 skip lands
        // the cursor on data[5] = 0x2C, reading a phantom descriptor mid-extension.
        $b .= chr(0x21) . chr(0xF9) . chr(0x08) . "\x04\x96\x00\x00\x00\x2C\x00\x00" . chr(0x00);
        // Frame 2: the REAL second descriptor, right after the GCE block.
        $b .= chr(0x2C) . pack('v', 0) . pack('v', 0) . pack('v', 2) . pack('v', 2) . chr(0x00);
        $b .= chr(0x02) . chr(0x01) . chr(0x44) . chr(0x00);
        $b .= chr(0x3B); // trailer

        $honest = ($this->gifOffsetsProbe('gifHonestDescriptorOffsets'))($b);
        $flip   = ($this->gifOffsetsProbe('gifFlipWalkDescriptorOffsets'))($b);
        self::assertSame(count($honest), count($flip), 'the attack must preserve the frame COUNT');
        self::assertNotEquals($honest, $flip, '...while shifting a frame POSITION');

        try {
            ImageSource::fromAnimatedFile($this->write('phantom.gif', $b));
            $this->fail('the forged GCE skip must be caught by the layout reconcile');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('animation.gif_frame_layout_mismatch', ['expected' => 2]), $failure->getMessage());
        }
    }

    /**
     * NEW-5: the read used `is_file()` → `filesize()` → `file_get_contents()` on three
     * separate calls, so a path swapped to a FIFO between check and read blocked the
     * caller forever. The replacement stats the SAME descriptor it reads and demands a
     * regular file. /dev/null is a character device on every supported platform, so it
     * exercises the non-regular rejection without a race to stage.
     */
    public function testNonRegularFileIsRefusedNotHung(): void
    {
        if (!is_readable('/dev/null')) {
            $this->markTestSkipped('/dev/null unavailable on this platform');
        }

        try {
            ImageSource::fromAnimatedFile('/dev/null');
            $this->fail('a character device must be refused, not hung on');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.cannot_read', ['path' => '/dev/null']), $failure->getMessage());
        }
    }

    /**
     * R3-2: the NEW-5 fix opened the file with @fopen() BEFORE its S_IFREG check, which
     * re-introduced the exact hazard it closed — opening a FIFO that no writer holds
     * blocks forever, so a plain fifo handed to fromAnimatedFile() HUNG instead of
     * refusing in microseconds (round-1's is_file() rejected it without ever opening).
     * The replacement stats the PATH first (stat() never opens, so it cannot block) and
     * only opens a confirmed regular file.
     *
     * If this ever regresses to open-before-check it will block the runner and fail via
     * CI's job timeout — the same convention the pty suites use for unbounded loops.
     */
    public function testFifoIsRefusedWithoutBlocking(): void
    {
        if (!function_exists('posix_mkfifo')) {
            $this->markTestSkipped('posix_mkfifo unavailable — cannot stage a FIFO');
        }

        $fifo = sys_get_temp_dir() . '/mosaic-r32-' . bin2hex(random_bytes(6)) . '.fifo';
        if (!@posix_mkfifo($fifo, 0600)) {
            $this->markTestSkipped('posix_mkfifo failed on this platform');
        }

        try {
            ImageSource::fromAnimatedFile($fifo);
            $this->fail('an unheld FIFO must be refused without ever being opened');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.cannot_read', ['path' => $fifo]), $failure->getMessage());
        } finally {
            @unlink($fifo);
        }
    }

    /**
     * NEW-6 / round-1 L3: with the pixel budget disabled (`$maxPixels <= 0`) two huge
     * uint32 IHDR dimensions used to multiply past PHP_INT_MAX and reach str_repeat()
     * as a raw TypeError. A hard format ceiling now rejects absurd geometry with a
     * typed parse error before any allocation.
     */
    public function testHugeApngDimensionsRefusedWithBudgetDisabled(): void
    {
        $png = F::png([
            ['type' => 'IHDR', 'data' => F::ihdr(20000, 20000)],
            ['type' => 'IEND', 'data' => ''],
        ]);

        try {
            ApngDecoder::decode($png, 0);
            $this->fail('absurd geometry must die at the typed format ceiling');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('apng.unsupported_dimensions', ['width' => 20000, 'height' => 20000, 'max' => 16384]), $failure->getMessage());
        }
    }

    /**
     * fromAnimatedFile() surfaces ApngDecoder's RGBA ceiling as the typed
     * animation.too_many_pixels error: a 2-frame 5000² gray APNG sits inside the
     * 50 MP pixel budget but would keep 200 MB of RGBA frames. The payloads are
     * placeholders, never inflated.
     */
    public function testAnimatedFileRefusesApngWhoseRgbaOutputExceedsTheCeiling(): void
    {
        $path = $this->write('apng-rgba-cap.png', F::png([
            ['type' => 'IHDR', 'data' => F::ihdr(5000, 5000, 0)],
            ['type' => 'acTL', 'data' => F::actl(2)],
            ['type' => 'fcTL', 'data' => F::fctl(0, 5000, 5000, 0, 0, 1, 100)],
            ['type' => 'IDAT', 'data' => 'x'],
            ['type' => 'fcTL', 'data' => F::fctl(1, 5000, 5000, 0, 0, 1, 100)],
            ['type' => 'fdAT', 'data' => pack('N', 2) . 'x'],
            ['type' => 'IEND', 'data' => ''],
        ]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('2 frames of 5000×5000 = 50000000 pixels, exceeding the maximum of 16777216');
        ImageSource::fromAnimatedFile($path);
    }

    /**
     * NEW-7: decode() is public (@internal is a comment, not an access boundary) and
     * was reachable without a signature check, so an arbitrary 8-byte prefix decoded to
     * a no_ihdr/bad_chunk_crc that blamed the wrong thing.
     */
    public function testNonPngStreamRefusedBySignature(): void
    {
        try {
            ApngDecoder::decode('GIF89a not-a-png-at-all', 1000);
            $this->fail('a non-PNG stream must be refused by its signature');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('apng.no_signature'), $failure->getMessage());
        }
    }
}
