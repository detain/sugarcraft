<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\ApngDecoder;
use SugarCraft\Image\PngPixels;

/**
 * Peak memory of the streamed PNG and APNG decode. The decode inflates the
 * image data in slices and turns each scanline into RGBA as it lands, so
 * beside the RGBA it returns it holds one chunk and one slice of output.
 * Before the stream, the joined IDAT payload, the whole inflated scanline
 * buffer and (for an APNG) a copy of every chunk and every frame's payload
 * were all held next to the output: about 2.5 times the RGBA for the still
 * below and about twice the kept frames for the animation.
 *
 * The fixtures are moderately large (4 MiB of RGBA) with image data split
 * into 8 KiB IDAT chunks the way libpng writes them, and low-entropy content
 * so one inflate slice cannot expand to the whole image.
 *
 * @covers \SugarCraft\Image\PngPixels
 * @covers \SugarCraft\Image\ApngDecoder
 * @covers \SugarCraft\Image\PngScanlineStream
 */
final class PngDecodePeakMemoryTest extends TestCase
{
    private const SIG = "\x89PNG\r\n\x1a\n";

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /** $bytes of sixteen distinct values: about 4 bits of entropy a byte. */
    private static function lowEntropy(int $bytes): string
    {
        return strtr(random_bytes($bytes), implode('', array_map('chr', range(0, 255))), str_repeat("\x00\x11\x22\x33\x44\x55\x66\x77\x88\x99\xaa\xbb\xcc\xdd\xee\xff", 16));
    }

    /** Filter-0 RGBA scanlines for a $w × $h image, and the RGBA they decode to. */
    private static function scanlines(int $w, int $h): array
    {
        $rgba = self::lowEntropy($w * $h * 4);
        $raw = '';
        foreach (str_split($rgba, $w * 4) as $row) {
            $raw .= "\x00" . $row;
        }

        return [$raw, $rgba];
    }

    /** Compressed image data as 8 KiB chunks of $type, each payload prefixed by $prefix($i). */
    private static function split(string $type, string $raw, ?\Closure $prefix = null): string
    {
        $out = '';
        foreach (str_split((string) gzcompress($raw), 8192) as $i => $piece) {
            $out .= self::chunk($type, ($prefix === null ? '' : $prefix($i)) . $piece);
        }

        return $out;
    }

    /**
     * A $w × $h RGBA PNG of incompressible samples, stored rather than
     * deflated, so the file is as large as its RGBA output. $apng wraps it as
     * a single-frame APNG.
     */
    private static function incompressible(int $w, int $h, bool $apng = false): string
    {
        $raw = '';
        foreach (str_split(random_bytes($w * $h * 4), $w * 4) as $row) {
            $raw .= "\x00" . $row;
        }
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0));
        if ($apng) {
            $png .= self::chunk('acTL', pack('NN', 1, 0))
                . self::chunk('fcTL', pack('NNNNNnnCC', 0, $w, $h, 0, 0, 1, 10, 0, 0));
        }

        return $png . self::chunk('IDAT', (string) gzcompress($raw, 0)) . self::chunk('IEND', '');
    }

    /**
     * The caller's file bytes stay resident beside the RGBA output, so a large
     * incompressible file can leave memory_limit too little room for an output
     * that is itself under the byte ceiling. The decode asks before the
     * inflate and declines, where it used to fatal at the RGBA append: run in
     * its own process so a regression fails this test, not the whole suite.
     */
    #[RunInSeparateProcess]
    public function testAStillMemoryLimitCannotHoldBesideItsFileDeclinesInsteadOfFataling(): void
    {
        $png = self::incompressible(1448, 1448);
        $output = 1448 * 1448 * 4;
        self::assertGreaterThan($output, strlen($png), 'the file is as large as its output');

        ini_set('memory_limit', (string) (memory_get_usage(true) + intdiv($output, 2)));
        self::assertNull(PngPixels::decode($png));
    }

    /** The same file under the same limit, wrapped as a single-frame APNG. */
    #[RunInSeparateProcess]
    public function testAnApngMemoryLimitCannotHoldBesideItsFileThrowsInsteadOfFataling(): void
    {
        $png = self::incompressible(1448, 1448, true);
        $output = 1448 * 1448 * 4;

        ini_set('memory_limit', (string) (memory_get_usage(true) + intdiv($output, 2)));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('memory_limit');
        ApngDecoder::decode($png, 0);
    }

    /**
     * Room for the output alone is not enough: appending a row may move the
     * growing RGBA, holding both copies, and the inflate slices sit beside
     * it. With 2 MiB over the output the still used to pass the check and
     * fatal at the row append, and the APNG to fatal in the inflate; both
     * now decline before the inflate.
     */
    #[RunInSeparateProcess]
    public function testRoomForTheOutputAloneDeclinesInsteadOfFataling(): void
    {
        $png = self::incompressible(1448, 1448);
        $apng = self::incompressible(1448, 1448, true);
        $output = 1448 * 1448 * 4;

        ini_set('memory_limit', (string) (memory_get_usage(true) + $output + 2 * 1024 * 1024));
        self::assertNull(PngPixels::decode($png));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('memory_limit');
        ApngDecoder::decode($apng, 0);
    }

    /** With room for the output beside the file, a finite limit still decodes. */
    #[RunInSeparateProcess]
    public function testAFiniteMemoryLimitWithRoomForTheOutputStillDecodes(): void
    {
        $png = self::incompressible(128, 128);
        $apng = self::incompressible(128, 128, true);

        ini_set('memory_limit', (string) (memory_get_usage(true) + 16 * 1024 * 1024));
        $still = PngPixels::decode($png);
        self::assertNotNull($still);
        self::assertSame(128 * 128 * 4, strlen($still->rgba));
        self::assertCount(1, ApngDecoder::decode($apng, 0));
    }

    public function testAStillDecodePeaksNearItsOutputSize(): void
    {
        [$raw, $rgba] = self::scanlines(1024, 1024);
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', 1024, 1024, 8, 6, 0, 0, 0))
            . self::split('IDAT', $raw) . self::chunk('IEND', '');
        unset($raw);
        $output = strlen($rgba);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $decoded = PngPixels::decode($png);
        $peak = memory_get_peak_usage() - $base;

        self::assertNotNull($decoded);
        self::assertSame($rgba, $decoded->rgba, 'the streamed decode is byte-identical');
        self::assertLessThan((int) ($output * 1.3), $peak, sprintf('peak %d bytes for %d bytes of RGBA', $peak, $output));
    }

    /**
     * The whole image data as ONE IDAT chunk, as some encoders write it: the
     * payload is read from the file bytes a slice at a time, never copied
     * whole, so the peak is still near the output alone.
     */
    public function testAStillWithOneLargeIdatPeaksNearItsOutputSize(): void
    {
        [$raw, $rgba] = self::scanlines(1024, 1024);
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', 1024, 1024, 8, 6, 0, 0, 0))
            . self::chunk('IDAT', (string) gzcompress($raw, 0)) . self::chunk('IEND', '');
        unset($raw);
        $output = strlen($rgba);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $decoded = PngPixels::decode($png);
        $peak = memory_get_peak_usage() - $base;

        self::assertNotNull($decoded);
        self::assertSame($rgba, $decoded->rgba, 'the streamed decode is byte-identical');
        self::assertLessThan((int) ($output * 1.3), $peak, sprintf('peak %d bytes for %d bytes of RGBA', $peak, $output));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        PngPixels::verify($png);
        $peak = memory_get_peak_usage() - $base;
        self::assertLessThan(2 * 1024 * 1024, $peak, 'the verify holds no copy of the 4 MiB IDAT payload');
    }

    /**
     * A large ancillary chunk ahead of the image data is CRC-checked a slice
     * at a time and never copied: before, its payload was copied out for
     * every chunk the walk yielded, so a 20 MiB private chunk raised the peak
     * of both verify() and decode() by 20 MiB on top of the file bytes. At
     * the 64 MiB file ceiling that copy reached the 128M memory_limit.
     */
    public function testALargeAncillaryChunkIsNeverCopied(): void
    {
        [$raw, $rgba] = self::scanlines(64, 64);
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', 64, 64, 8, 6, 0, 0, 0))
            . self::chunk('prVt', str_repeat('x', 20 * 1024 * 1024))
            . self::split('IDAT', $raw) . self::chunk('IEND', '');
        unset($raw);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        PngPixels::verify($png);
        $peak = memory_get_peak_usage() - $base;
        self::assertLessThan(2 * 1024 * 1024, $peak, sprintf('verify peak %d bytes beside a 20 MiB ancillary chunk', $peak));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $decoded = PngPixels::decode($png);
        $peak = memory_get_peak_usage() - $base;
        self::assertNotNull($decoded);
        self::assertSame($rgba, $decoded->rgba);
        self::assertLessThan(2 * 1024 * 1024, $peak, sprintf('decode peak %d bytes beside a 20 MiB ancillary chunk', $peak));
    }

    /** A 1×1 PNG of $colorType whose $header chunk ($type) carries $payload. */
    private static function withHeaderChunk(int $colorType, string $type, string $payload): string
    {
        $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$colorType];
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', 1, 1, 8, $colorType, 0, 0, 0));
        if ($colorType === 3 && $type !== 'PLTE') {
            $png .= self::chunk('PLTE', "\x10\x20\x30");
        }

        return $png . self::chunk($type, $payload)
            . self::chunk('IDAT', (string) gzcompress("\x00" . str_repeat("\x00", $channels)))
            . self::chunk('IEND', '');
    }

    /**
     * A tRNS past its color type's maximum is refused before it is unpacked:
     * unpacked, it became one PHP int per byte (about sixteen bytes each), so
     * a 4 MiB tRNS on a 1×1 image needed 64 MiB at once and a 128M
     * memory_limit fataled where no catch could stop it. It is not copied out
     * of the file either, so a large one costs neither verify() nor decode()
     * a second copy of the file.
     */
    public function testAnOversizedTrnsIsRefusedWithoutBeingUnpackedOrCopied(): void
    {
        $png = self::withHeaderChunk(3, 'tRNS', str_repeat("\x80", 8 * 1024 * 1024));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        PngPixels::verify($png);
        $peak = memory_get_peak_usage() - $base;
        self::assertLessThan(2 * 1024 * 1024, $peak, sprintf('verify peak %d bytes beside an 8 MiB tRNS', $peak));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        self::assertNull(PngPixels::decode($png));
        $peak = memory_get_peak_usage() - $base;
        self::assertLessThan(2 * 1024 * 1024, $peak, sprintf('decode peak %d bytes beside an 8 MiB tRNS', $peak));

        $apng = self::withHeaderChunk(3, 'tRNS', str_repeat("\x80", 257));
        $apng = substr($apng, 0, 33) . self::chunk('acTL', pack('NN', 1, 0))
            . self::chunk('fcTL', pack('NNNNNnnCC', 0, 1, 1, 0, 0, 1, 10, 0, 0)) . substr($apng, 33);
        try {
            ApngDecoder::decode($apng, PngPixels::MAX_PIXELS);
            self::fail('an APNG whose tRNS is past 256 bytes decoded');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('tRNS', $e->getMessage());
        }
    }

    /** @return iterable<string, array{int, int, bool}> */
    public static function trnsLengths(): iterable
    {
        yield 'palette at its maximum' => [3, 256, true];
        yield 'palette past its maximum' => [3, 257, false];
        yield 'gray at its maximum' => [0, 2, true];
        yield 'gray past its maximum' => [0, 3, false];
        yield 'rgb at its maximum' => [2, 6, true];
        yield 'rgb past its maximum' => [2, 7, false];
        // Gray+alpha and RGBA carry their own alpha: a tRNS is ignored unread.
        yield 'rgba, ignored' => [6, 4 * 1024 * 1024, true];
        yield 'gray+alpha, ignored' => [4, 4 * 1024 * 1024, true];
    }

    #[DataProvider('trnsLengths')]
    public function testATrnsIsHeldToItsColorTypesMaximum(int $colorType, int $bytes, bool $decodes): void
    {
        $png = self::withHeaderChunk($colorType, 'tRNS', str_repeat("\x01", $bytes));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $decoded = PngPixels::decode($png);
        $peak = memory_get_peak_usage() - $base;

        self::assertSame($decodes, $decoded !== null);
        self::assertLessThan(1024 * 1024, $peak, sprintf('decode peak %d bytes beside a %d-byte tRNS', $peak, $bytes));
    }

    /**
     * A PLTE past its 768-byte maximum is not copied out of the file, and
     * verify() still names its real length.
     */
    public function testAnOversizedPlteIsRefusedWithoutBeingCopied(): void
    {
        $png = self::withHeaderChunk(3, 'PLTE', str_repeat("\x40", 8 * 1024 * 1024 + 3));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        try {
            PngPixels::verify($png);
            self::fail('a PLTE past 768 bytes verified');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString((string) (8 * 1024 * 1024 + 3), $e->getMessage());
        }
        $peak = memory_get_peak_usage() - $base;
        self::assertLessThan(2 * 1024 * 1024, $peak, sprintf('verify peak %d bytes beside an 8 MiB PLTE', $peak));

        memory_reset_peak_usage();
        $base = memory_get_usage();
        self::assertNull(PngPixels::decode($png));
        $peak = memory_get_peak_usage() - $base;
        self::assertLessThan(2 * 1024 * 1024, $peak, sprintf('decode peak %d bytes beside an 8 MiB PLTE', $peak));
    }

    /** @return iterable<string, array{int}> */
    public static function disposeOps(): iterable
    {
        yield 'none' => [0];
        yield 'background' => [1];
        yield 'previous' => [2];
    }

    /**
     * A single-frame APNG holds one canvas whatever its dispose op: the last
     * frame's disposal prepares a canvas no frame paints on, so it is skipped
     * rather than paid for with a second full canvas.
     */
    #[DataProvider('disposeOps')]
    public function testASingleFrameApngPeaksNearOneCanvasForEveryDisposeOp(int $dispose): void
    {
        $w = 1024;
        $h = 1024;
        [$raw, $rgba] = self::scanlines($w, $h);
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0))
            . self::chunk('acTL', pack('NN', 1, 0))
            . self::chunk('fcTL', pack('NNNNNnnCC', 0, $w, $h, 0, 0, 1, 10, $dispose, 0))
            . self::split('IDAT', $raw) . self::chunk('IEND', '');
        unset($raw);
        $output = strlen($rgba);

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $decoded = ApngDecoder::decode($png, 0);
        $peak = memory_get_peak_usage() - $base;

        self::assertSame([$rgba], array_column($decoded, 'rgba'), 'the frame is byte-identical');
        self::assertLessThan((int) ($output * 1.3), $peak, sprintf('dispose_op %d: peak %d bytes for %d bytes of RGBA', $dispose, $peak, $output));
    }

    public function testAnApngDecodePeaksNearItsKeptFrames(): void
    {
        $w = 512;
        $h = 256;
        $frames = 4;
        $png = self::SIG . self::chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0))
            . self::chunk('acTL', pack('NN', $frames, 0));
        $seq = 0;
        $expected = [];
        for ($f = 0; $f < $frames; $f++) {
            [$raw, $rgba] = self::scanlines($w, $h);
            // Blend source over the full canvas: each kept frame is the frame itself.
            $png .= self::chunk('fcTL', pack('NNNNNnnCC', $seq++, $w, $h, 0, 0, 1, 10, 0, 0));
            if ($f === 0) {
                $png .= self::split('IDAT', $raw);
            } else {
                $png .= self::split('fdAT', $raw, static function () use (&$seq): string {
                    return pack('N', $seq++);
                });
            }
            $expected[] = $rgba;
        }
        $png .= self::chunk('IEND', '');
        unset($raw, $rgba);
        $output = $w * $h * 4 * $frames;

        memory_reset_peak_usage();
        $base = memory_get_usage();
        $decoded = ApngDecoder::decode($png, 0);
        $peak = memory_get_peak_usage() - $base;

        self::assertSame($expected, array_column($decoded, 'rgba'), 'the streamed composite is byte-identical');
        // The kept frames, plus the working canvas the next frame separates.
        self::assertLessThan((int) ($output * 1.5), $peak, sprintf('peak %d bytes for %d bytes of kept RGBA', $peak, $output));
    }
}
