<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Image\ImageTooLargeException;
use SugarCraft\Image\Lang;
use SugarCraft\Image\PngPixels;
use SugarCraft\Image\PngScanlineStream;
use SugarCraft\Image\PngVerifier;
use SugarCraft\Image\Tests\Support\AnimatedImageFixtures as F;

/**
 * PngPixels::verify(): the whole-stream PNG check. A valid PNG of any shape
 * the standard allows passes; a valid signature over a damaged body (bad
 * CRC, truncated or oversized image data, a missing IEND, a bad filter byte,
 * chunks out of order) is refused; APNG sequence and frame streams are
 * checked; and a PNG over the ceilings is still walked and inflated to a
 * budget, so it throws the too-large type only when no damage was found.
 *
 * @covers \SugarCraft\Image\PngPixels
 * @covers \SugarCraft\Image\PngVerifier
 * @covers \SugarCraft\Image\PngScanlineStream
 */
final class PngPixelsVerifyTest extends TestCase
{
    private const SIG = "\x89PNG\r\n\x1a\n";

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private static function ihdr(int $w, int $h, int $colorType = 6, int $depth = 8, int $interlace = 0): string
    {
        return self::chunk('IHDR', pack('NNCCCCC', $w, $h, $depth, $colorType, 0, 0, $interlace));
    }

    /** A 2×2 RGBA PNG whose IDAT carries $raw (filter bytes included). */
    private static function rgba2x2(string $raw, string $tail = ''): string
    {
        return self::SIG . self::ihdr(2, 2) . self::chunk('IDAT', (string) gzcompress($raw)) . $tail . self::chunk('IEND', '');
    }

    private static function validRaw(): string
    {
        return "\x00" . str_repeat("\x10\x20\x30\xff", 2) . "\x02" . str_repeat("\x01\x01\x01\x00", 2);
    }

    private static function gdPng(bool $truecolor, bool $interlace): string
    {
        $im = imagecreatetruecolor(37, 23);
        imagefilledrectangle($im, 3, 3, 20, 20, (int) imagecolorallocate($im, 200, 10, 10));
        if (!$truecolor) {
            imagetruecolortopalette($im, false, 16);
        }
        imageinterlace($im, $interlace);
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** $bytes as a seekable stream, the shape {@see PngPixels::verifyStream()} reads. */
    private static function stream(string $bytes)
    {
        $handle = fopen('php://memory', 'w+b');
        self::assertNotFalse($handle);
        fwrite($handle, $bytes);
        fseek($handle, 3); // verifyStream reads from the start wherever the stream stands

        return $handle;
    }

    /** Verify $bytes both from the string and from a stream, which must agree. */
    private static function verifyBoth(string $bytes): void
    {
        PngPixels::verify($bytes);
        PngPixels::verifyStream(self::stream($bytes));
    }

    private static function assertRefused(string $bytes, string $messagePart = ''): void
    {
        $messages = [];
        foreach (['string' => static fn () => PngPixels::verify($bytes), 'stream' => static fn () => PngPixels::verifyStream(self::stream($bytes))] as $form => $verify) {
            try {
                $verify();
                self::fail("the PNG was accepted from a {$form}");
            } catch (\InvalidArgumentException $e) {
                if ($messagePart !== '') {
                    self::assertStringContainsString($messagePart, $e->getMessage(), $form);
                }
                $messages[$form] = [$e::class, $e->getMessage()];
            }
        }
        self::assertSame($messages['string'], $messages['stream'], 'the stream verify refuses as the string one does');
    }

    public function testAValidPngIsAccepted(): void
    {
        self::verifyBoth(self::rgba2x2(self::validRaw()));
        $this->addToAssertionCount(1);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function gdShapes(): iterable
    {
        yield 'truecolor' => [true, false];
        yield 'palette, bit depth 4' => [false, false];
        yield 'truecolor, Adam7 interlaced' => [true, true];
        yield 'palette, interlaced' => [false, true];
    }

    /** Shapes PngPixels::decode() declines still verify. */
    #[DataProvider('gdShapes')]
    public function testEveryShapeGdWritesIsAccepted(bool $truecolor, bool $interlace): void
    {
        if (!extension_loaded('gd')) {
            $this->markTestSkipped('ext-gd is required to write the fixture');
        }
        self::verifyBoth(self::gdPng($truecolor, $interlace));
        $this->addToAssertionCount(1);
    }

    public function testSixteenBitAndOneBitImagesAreAccepted(): void
    {
        PngPixels::verify(self::SIG . self::ihdr(2, 2, 6, 16) . self::chunk('IDAT', (string) gzcompress(str_repeat("\x00" . str_repeat("\x7f", 16), 2))) . self::chunk('IEND', ''));
        // 9 pixels at 1 bit pack into 2 bytes per row.
        PngPixels::verify(self::SIG . self::ihdr(9, 3, 0, 1) . self::chunk('IDAT', (string) gzcompress(str_repeat("\x00\xff\x80", 3))) . self::chunk('IEND', ''));
        $this->addToAssertionCount(2);
    }

    public function testImageDataSplitAcrossSeveralIdatChunksIsAccepted(): void
    {
        $z = (string) gzcompress(self::validRaw());
        $parts = str_split($z, 3);
        $idat = '';
        foreach ($parts as $part) {
            $idat .= self::chunk('IDAT', $part);
        }
        self::verifyBoth(self::SIG . self::ihdr(2, 2) . $idat . self::chunk('IEND', ''));
        $this->addToAssertionCount(1);
    }

    public function testABadSignatureIsRefused(): void
    {
        self::assertRefused("\x89PNG\r\n\x1a\x00" . substr(self::rgba2x2(self::validRaw()), 8), 'signature');
    }

    public function testATruncatedIdatIsRefused(): void
    {
        $z = (string) gzcompress(self::validRaw());
        $cut = self::SIG . self::ihdr(2, 2) . self::chunk('IDAT', substr($z, 0, -6)) . self::chunk('IEND', '');

        self::assertRefused($cut, 'inflated');
    }

    public function testAFileCutInsideAChunkIsRefused(): void
    {
        $png = self::rgba2x2(self::validRaw());

        self::assertRefused(substr($png, 0, strlen($png) - 20), 'truncated');
    }

    public function testABadCrcIsRefused(): void
    {
        $png = self::rgba2x2(self::validRaw());
        // The last IDAT payload byte: the CRC no longer matches.
        $at = strlen($png) - 12 - 5;
        $png[$at] = chr(ord($png[$at]) ^ 0x01);

        self::assertRefused($png, 'CRC');
    }

    public function testAMissingIendIsRefused(): void
    {
        $png = self::rgba2x2(self::validRaw());

        self::assertRefused(substr($png, 0, -12), 'IEND');
    }

    public function testAnInflateShorterThanTheGeometryIsRefused(): void
    {
        self::assertRefused(self::rgba2x2(substr(self::validRaw(), 0, 12)), 'expected exactly 18');
    }

    public function testAnInflateLongerThanTheGeometryIsRefused(): void
    {
        self::assertRefused(self::rgba2x2(self::validRaw() . "\x00\x00"), 'expected exactly 18');
    }

    public function testAnOutOfRangeFilterByteIsRefused(): void
    {
        $raw = self::validRaw();
        $raw[9] = "\x07";

        self::assertRefused(self::rgba2x2($raw), 'filter 7');
    }

    public function testAMissingIhdrIsRefused(): void
    {
        self::assertRefused(self::SIG . self::chunk('IDAT', (string) gzcompress(self::validRaw())) . self::chunk('IEND', ''), 'IHDR');
    }

    public function testNoImageDataIsRefused(): void
    {
        self::assertRefused(self::SIG . self::ihdr(2, 2) . self::chunk('IEND', ''), 'IDAT');
    }

    public function testIdatSplitByAnotherChunkIsRefused(): void
    {
        $z = (string) gzcompress(self::validRaw());
        $png = self::SIG . self::ihdr(2, 2) . self::chunk('IDAT', substr($z, 0, 5)) . self::chunk('tEXt', "a\0b")
            . self::chunk('IDAT', substr($z, 5)) . self::chunk('IEND', '');

        self::assertRefused($png, 'split');
    }

    public function testAnUnknownCriticalChunkIsRefusedAndAnUnknownAncillaryOneIsNot(): void
    {
        self::assertRefused(self::rgba2x2(self::validRaw(), self::chunk('QQQQ', 'x')), 'critical chunk QQQQ');

        PngPixels::verify(self::rgba2x2(self::validRaw(), self::chunk('prVt', str_repeat('x', 64))));
    }

    public function testAPaletteImageNeedsItsPlteBeforeTheImageData(): void
    {
        $idat = self::chunk('IDAT', (string) gzcompress("\x00\x00\x00"));
        self::assertRefused(self::SIG . self::ihdr(2, 1, 3) . $idat . self::chunk('IEND', ''), 'PLTE');
        self::assertRefused(self::SIG . self::ihdr(2, 1, 3) . $idat . self::chunk('PLTE', "\x01\x02\x03") . self::chunk('IEND', ''), 'PLTE');

        PngPixels::verify(self::SIG . self::ihdr(2, 1, 3) . self::chunk('PLTE', "\x01\x02\x03") . $idat . self::chunk('IEND', ''));
    }

    public function testAGrayImageMustNotCarryAPalette(): void
    {
        $png = self::SIG . self::ihdr(2, 1, 0) . self::chunk('PLTE', "\x01\x02\x03")
            . self::chunk('IDAT', (string) gzcompress("\x00\x00\x00")) . self::chunk('IEND', '');

        self::assertRefused($png, 'must not carry a PLTE');
    }

    public function testABitDepthTheColorTypeDoesNotAllowIsRefused(): void
    {
        self::assertRefused(self::SIG . self::ihdr(2, 2, 6, 4) . self::chunk('IDAT', (string) gzcompress(self::validRaw())) . self::chunk('IEND', ''), 'bit depth 4');
    }

    /**
     * A zlib stream of $bytes zero bytes, built a mebibyte at a time so the
     * test never holds the inflated size. Unfinished, it is a valid prefix of
     * a longer stream.
     */
    private static function zeroStream(int $bytes, bool $finish = true): string
    {
        $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        self::assertNotFalse($ctx);
        $out = '';
        $block = str_repeat("\x00", 1 << 20);
        for ($left = $bytes; $left > 0; $left -= strlen($block)) {
            $out .= deflate_add($ctx, $left >= strlen($block) ? $block : substr($block, 0, $left), ZLIB_NO_FLUSH);
        }

        return $out . deflate_add($ctx, '', $finish ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
    }

    /**
     * The pixel ceiling is reported, not acted on early: a 100000² header
     * whose image data is a valid prefix gets checked to the budget and then
     * throws the too-large type, while the same header over a few bytes of
     * image data is refused as damage, because the stream ends short.
     */
    public function testThePixelCeilingIsReportedOnlyAfterTheWalk(): void
    {
        $prefix = self::SIG . self::ihdr(100_000, 100_000) . self::chunk('IDAT', self::zeroStream(65 << 20, false)) . self::chunk('IEND', '');
        try {
            PngPixels::verify($prefix);
            $this->fail('over the pixel ceiling');
        } catch (ImageTooLargeException $e) {
            $this->assertStringContainsString('exceed the maximum', $e->getMessage());
        }

        $short = self::SIG . self::ihdr(100_000, 100_000) . self::chunk('IDAT', (string) gzcompress('x')) . self::chunk('IEND', '');
        try {
            PngPixels::verify($short);
            $this->fail('a short stream is damage');
        } catch (\InvalidArgumentException $e) {
            $this->assertNotInstanceOf(ImageTooLargeException::class, $e);
        }
    }

    /**
     * Over the budget is not damage: a caller that refuses a corrupt PNG must
     * not refuse a valid 5000×5000 screenshot for being too large to check, so
     * the ceilings throw their own type and the defects do not, whatever the
     * image size.
     */
    public function testOnlyTheCeilingsThrowTheTooLargeType(): void
    {
        // 5000×5000 RGB inflates to 75 MB, under the pixel ceiling and over
        // the 64 MiB byte one.
        $solid = self::SIG . self::ihdr(5000, 5000, 2) . self::chunk('IDAT', self::zeroStream(5000 * 15001)) . self::chunk('IEND', '');
        try {
            PngPixels::verify($solid);
            $this->fail('a 75 MB inflate is over the 64 MiB ceiling');
        } catch (ImageTooLargeException $e) {
            $this->assertStringContainsString('ceiling', $e->getMessage());
        }

        $corrupt = [
            'truncated IDAT' => self::rgba2x2(substr(self::validRaw(), 0, 4)),
            'bad CRC'        => substr_replace(self::rgba2x2(self::validRaw()), "\x00\x00\x00\x00", -16, 4),
            'missing IEND'   => self::SIG . self::ihdr(2, 2) . self::chunk('IDAT', (string) gzcompress(self::validRaw())),
            'APNG sequence'  => self::apng(fdatSeq: 3),
            'large, cut off' => substr($solid, 0, -40),
            'large, no IEND' => substr($solid, 0, -12),
            'large, bad CRC' => substr_replace($solid, "\x00\x00\x00\x00", -16, 4),
            'large, short'   => self::SIG . self::ihdr(5000, 5000, 2) . self::chunk('IDAT', self::zeroStream(15001 * 10)) . self::chunk('IEND', ''),
            'large, filter'  => self::SIG . self::ihdr(5000, 5000, 2) . self::chunk('IDAT', (string) gzcompress("\x07" . str_repeat("\x00", 15000))) . self::chunk('IEND', ''),
            'frame cap'      => self::apng(declared: 10_001),
        ];
        foreach ($corrupt as $label => $bytes) {
            try {
                PngPixels::verify($bytes);
                $this->fail("{$label}: accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotInstanceOf(ImageTooLargeException::class, $e, "{$label} is damage, not size");
            }
        }
    }

    /**
     * The case the over-ceiling pass-through let through: a 4096×4096 RGBA
     * header (67 MB inflated, over the 64 MiB ceiling) whose download was cut
     * off. A bad IDAT CRC, a missing IEND, or image data that ends after one
     * row are each refused as damage.
     */
    public function testATruncatedPngOverTheCeilingsIsRefusedAsDamage(): void
    {
        $row = (string) gzcompress("\x00" . str_repeat("\x00", 4096 * 4));
        $badCrc = self::SIG . self::ihdr(4096, 4096) . substr_replace(self::chunk('IDAT', $row), "\x00\x00\x00\x00", -4);
        $noIend = self::SIG . self::ihdr(4096, 4096) . self::chunk('IDAT', $row);
        $oneRow = $noIend . self::chunk('IEND', '');

        self::assertRefused($badCrc, 'CRC');
        self::assertRefused($noIend, 'IEND');
        self::assertRefused($oneRow, 'expected exactly');
    }

    /**
     * A row of 64 MiB (16777216 RGBA pixels, two rows) is skimmed for its
     * filter byte, not held, so the verify stays within a few MiB whether it
     * inflates all 128 MiB (within the pixel ceiling) or stops at the 64 MiB
     * budget (the pixel ceiling lifted).
     */
    public function testAnOverCeilingVerifyHoldsNoWholeRow(): void
    {
        $declared = 2 * (16_777_216 * 4 + 1);
        $cases = [
            'full inflate' => [PngPixels::MAX_PIXELS, self::zeroStream($declared)],
            'budget'       => [0, self::zeroStream(65 << 20, false)],
        ];
        foreach ($cases as $label => [$maxPixels, $stream]) {
            $png = self::SIG . self::ihdr(16_777_216, 2) . self::chunk('IDAT', $stream) . self::chunk('IEND', '');
            unset($stream);

            memory_reset_peak_usage();
            $base = memory_get_usage();
            try {
                PngPixels::verify($png, $maxPixels);
                $this->fail("{$label}: over the byte ceiling");
            } catch (ImageTooLargeException) {
            }
            $this->assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $base, $label);
        }
    }

    /**
     * Within the pixel ceiling the inflate runs to the declared size, past
     * the 64 MiB byte ceiling: a 5000×5000 RGB header (75 MB inflated) whose
     * chunks all carry valid CRCs but whose zlib stream ends at 90% of the
     * image, or whose last scanline has a bad filter byte, is refused as
     * damage. Before, the inflate stopped at 64 MiB, the defect past it was
     * never reached, and the file was reported as too large, which the
     * attach path treats as intact.
     */
    public function testDamagePastTheByteCeilingIsRefusedWithinThePixelCeiling(): void
    {
        $rowBytes = 5000 * 3 + 1;
        $short = self::SIG . self::ihdr(5000, 5000, 2) . self::chunk('IDAT', self::zeroStream($rowBytes * 4500)) . self::chunk('IEND', '');
        self::assertRefused($short, 'expected exactly');

        $ctx = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        self::assertNotFalse($ctx);
        $stream = '';
        $row = str_repeat("\x00", $rowBytes);
        for ($y = 0; $y < 4999; $y++) {
            $stream .= deflate_add($ctx, $row, ZLIB_NO_FLUSH);
        }
        $stream .= deflate_add($ctx, "\x07" . substr($row, 1), ZLIB_FINISH);
        $filter = self::SIG . self::ihdr(5000, 5000, 2) . self::chunk('IDAT', $stream) . self::chunk('IEND', '');
        self::assertRefused($filter, 'filter');

        // The pixel ceiling lifted leaves nothing bounding the inflate but
        // the 64 MiB budget, so the same damage past it is not reached.
        try {
            PngPixels::verify($short, 0);
            $this->fail('over the byte ceiling with the pixel ceiling lifted');
        } catch (ImageTooLargeException $e) {
            $this->assertStringContainsString('ceiling', $e->getMessage());
        }
    }

    /**
     * The too-large type says whether the image data was read to its end.
     * Past the pixel ceiling an 8000×7000 RGB header (168 MB inflated) whose
     * zlib stream is cut short runs into the 64 MiB budget first, so its
     * damage is never reached: bodyChecked is false, and a caller that must
     * not pass on a damaged body refuses it. Within the pixel ceiling the
     * inflate runs to the end, and past it a 1-bit 8000×7000 image inflates
     * to 7 MB, inside the budget: both were read whole and bodyChecked is
     * true.
     */
    public function testTheTooLargeTypeSaysWhetherTheBudgetCutTheBodyShort(): void
    {
        $cases = [
            'cut short past the pixel ceiling' => [self::SIG . self::ihdr(8000, 7000, 2) . self::chunk('IDAT', self::zeroStream(24001 * 3500, false)) . self::chunk('IEND', ''), false],
            'whole within the pixel ceiling'   => [self::SIG . self::ihdr(5000, 5000, 2) . self::chunk('IDAT', self::zeroStream(5000 * 15001)) . self::chunk('IEND', ''), true],
            'whole within the budget'          => [self::SIG . self::ihdr(8000, 7000, 0, 1) . self::chunk('IDAT', self::zeroStream(7000 * 1001)) . self::chunk('IEND', ''), true],
        ];
        foreach ($cases as $label => [$png, $checked]) {
            foreach (['string' => static fn () => PngPixels::verify($png), 'stream' => static fn () => PngPixels::verifyStream(self::stream($png))] as $form => $verify) {
                try {
                    $verify();
                    $this->fail("{$label}: over a ceiling ({$form})");
                } catch (ImageTooLargeException $e) {
                    $this->assertSame($checked, $e->bodyChecked, "{$label} ({$form})");
                }
            }
        }
    }

    /**
     * Image data is CRC-checked a slice at a time from the file bytes, not
     * copied: one bit flipped deep inside a single large IDAT is still caught.
     */
    public function testABadCrcDeepInsideALargeIdatIsRefused(): void
    {
        $raw = '';
        for ($y = 0; $y < 300; $y++) {
            $raw .= "\x00" . random_bytes(300 * 4);
        }
        $png = self::SIG . self::ihdr(300, 300) . self::chunk('IDAT', (string) gzcompress($raw)) . self::chunk('IEND', '');
        PngPixels::verify($png);

        $at = 33 + 8 + 200_000;
        $png[$at] = chr(ord($png[$at]) ^ 0x01);
        self::assertRefused($png, 'CRC');
    }

    /** A lifted pixel ceiling still leaves the inflated-bytes ceiling. */
    public function testTheScanlineCeilingHoldsWhenThePixelCeilingIsLifted(): void
    {
        $png = self::SIG . self::ihdr(8192, 8192, 6, 16) . self::chunk('IDAT', self::zeroStream(65 << 20, false)) . self::chunk('IEND', '');

        try {
            PngPixels::verify($png, 0);
            $this->fail('the scanline ceiling must hold');
        } catch (ImageTooLargeException $e) {
            $this->assertStringContainsString('ceiling', $e->getMessage());
        }
    }

    /**
     * With the pixel ceiling lifted, the inflate budget is shared by every
     * image stream from the first, not only once a ceiling trips: six
     * 2048×2048 RGBA frames are each under the ceilings and together inflate
     * to about 96 MiB. The fourth stream takes the total past 64 MiB, so the
     * sixth frame, whose first filter byte is out of range, is never
     * inflated, and the verify reports the size instead of the damage.
     * Before, every frame was inflated in full (up to 10,000 frames of
     * 64 MiB each). Within the pixel ceiling, which bounds the frames'
     * pixels together, every frame is inflated and the damage is found.
     */
    public function testTheInflateBudgetIsSharedByEveryApngFrameFromTheFirst(): void
    {
        $size = 2048 * (2048 * 4 + 1);
        $good = self::zeroStream($size);
        $bad = (string) gzcompress("\x07" . str_repeat("\x00", $size - 1));
        $png = self::SIG . self::ihdr(2048, 2048)
            . self::chunk('acTL', F::actl(6))
            . self::chunk('fcTL', F::fctl(0, 2048, 2048, 0, 0, 1, 10))
            . self::chunk('IDAT', $good);
        for ($frame = 1, $seq = 1; $frame < 6; $frame++, $seq += 2) {
            $png .= self::chunk('fcTL', F::fctl($seq, 2048, 2048, 0, 0, 1, 10))
                . self::chunk('fdAT', pack('N', $seq + 1) . ($frame === 5 ? $bad : $good));
        }
        $png .= self::chunk('IEND', '');

        try {
            PngPixels::verify($png, 0);
            $this->fail('over the shared budget');
        } catch (ImageTooLargeException $e) {
            $this->assertStringContainsString('ceiling', $e->getMessage());
        }

        self::assertRefused($png, 'filter');
    }

    /**
     * Each scanline costs a PHP call however narrow it is, so the row count
     * is a ceiling of its own. A 1×40,000,000 gray header (77 KB on disk)
     * is within the pixel ceiling, and the 64 MiB byte ceiling did not cap
     * its inflate, so the verify ran all 40 million rows in about 30 s.
     * Past {@see PngVerifier::MAX_SCANLINES} the walk now stops at that many
     * rows and reports the size with bodyChecked false. A 1-wide image at
     * the ceiling is still read whole and accepted, and one row past it is
     * over the ceiling even though its bytes are far under 64 MiB.
     */
    public function testATallNarrowPngIsBoundedByTheScanlineCeiling(): void
    {
        $max = PngVerifier::MAX_SCANLINES;
        $tall = self::SIG . self::ihdr(1, 40_000_000, 0) . self::chunk('IDAT', self::zeroStream(80_000_000)) . self::chunk('IEND', '');
        $start = hrtime(true);
        try {
            PngPixels::verify($tall);
            $this->fail('40 million rows are over the scanline ceiling');
        } catch (ImageTooLargeException $e) {
            $this->assertFalse($e->bodyChecked);
        }
        $this->assertLessThan(10.0, (hrtime(true) - $start) / 1e9, 'the verify stops at the scanline ceiling');

        PngPixels::verify(self::SIG . self::ihdr(1, $max, 0) . self::chunk('IDAT', self::zeroStream(2 * $max)) . self::chunk('IEND', ''));

        try {
            PngPixels::verify(self::SIG . self::ihdr(1, $max + 1, 0) . self::chunk('IDAT', self::zeroStream(2 * ($max + 1))) . self::chunk('IEND', ''));
            $this->fail('one row past the scanline ceiling');
        } catch (ImageTooLargeException $e) {
            $this->assertStringContainsString('scanline ceiling', $e->getMessage());
            $this->assertFalse($e->bodyChecked);
        }
    }

    /**
     * A 1×1 image whose IDAT inflates to 8 MiB is refused after one inflate
     * slice, so the verify never holds the expansion.
     */
    public function testADecompressionBombIsRefusedWithinBoundedMemory(): void
    {
        $png = self::SIG . self::ihdr(1, 1) . self::chunk('IDAT', (string) gzcompress(str_repeat("\x00", 8 * 1024 * 1024), 9)) . self::chunk('IEND', '');

        memory_reset_peak_usage();
        $base = memory_get_usage();
        self::assertRefused($png, 'expected exactly 5');
        $peak = memory_get_peak_usage() - $base;

        $this->assertLessThan(2 * 1024 * 1024, $peak, 'the inflate stops at the declared size');
    }

    public function testAValidApngIsAccepted(): void
    {
        self::verifyBoth(self::apng());
        $this->addToAssertionCount(1);
    }

    public function testAnApngSequenceGapIsRefused(): void
    {
        self::assertRefused(self::apng(fdatSeq: 3), 'sequence');
    }

    public function testAnApngFrameCountMismatchIsRefused(): void
    {
        self::assertRefused(self::apng(declared: 3), 'declares 3 frames');
    }

    public function testACorruptApngFrameStreamIsRefused(): void
    {
        self::assertRefused(self::apng(frameRaw: "\x00\x01\x02"), 'expected exactly 9');
    }

    public function testAnApngFrameOutsideTheCanvasIsRefused(): void
    {
        self::assertRefused(self::apng(frameX: 1), 'fcTL');
    }

    /**
     * A bad-length IDAT run is a plain PNG refusal, not an APNG frame one: the
     * message comes from the png key. Zero older tests named either key, so
     * these three pin the run-type rule that replaced the shared apng key.
     */
    public function testBadIdatLengthNamesThePngKeyNotTheApngOne(): void
    {
        $png = self::SIG . self::ihdr(7, 5) . self::chunk('IDAT', (string) gzcompress('')) . self::chunk('IEND', '');
        $expected = Lang::t('png.bad_idat_length', ['actual' => 0, 'expected' => 145]);

        try {
            PngPixels::verify($png);
            self::fail('the bad-length PNG was accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($expected, $e->getMessage());
        }
        self::assertStringNotContainsString('APNG', $expected);
        self::assertRefused($png, $expected);
    }

    /**
     * The over-length arm (feedRange sees more bytes than the image declares)
     * must name the PNG key too; the exact count it trips on rides the read
     * slices, so only the wording and the declared size are pinned here.
     */
    public function testOverlongIdatAlsoNamesThePngKey(): void
    {
        $png = self::SIG . self::ihdr(1, 1) . self::chunk('IDAT', (string) gzcompress(str_repeat("\x00", 10))) . self::chunk('IEND', '');

        try {
            PngPixels::verify($png);
            self::fail('the over-long PNG was accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertStringStartsWith('PNG image data inflated to ', $e->getMessage());
            self::assertStringContainsString('expected exactly 5', $e->getMessage());
            self::assertStringNotContainsString('APNG', $e->getMessage());
        }
        self::assertRefused($png, 'expected exactly 5');
    }

    /**
     * APNG frame data (fdAT) still reports the APNG key: frame zero rides the
     * IDAT run, so the frame's short data is the APNG-arm refusal.
     */
    public function testApngFrameLengthStillNamesTheApngKey(): void
    {
        $png = self::apng(frameRaw: "\x00\x01\x02");
        $expected = Lang::t('apng.bad_frame_length', ['actual' => 3, 'expected' => 9]);

        try {
            PngPixels::verify($png);
            self::fail('the bad-length APNG frame was accepted');
        } catch (\InvalidArgumentException $e) {
            self::assertSame($expected, $e->getMessage());
        }
        self::assertStringContainsString('APNG frame inflated', $expected);
        self::assertRefused($png, $expected);
    }

    /** acTL, fcTL, IDAT (frame 0), fcTL, fdAT (frame 1) on a 2×2 RGBA canvas. */
    private static function apng(int $declared = 2, int $fdatSeq = 2, string $frameRaw = "\x00\x01\x02\x03\x04\x05\x06\x07\x08", int $frameX = 0): string
    {
        return self::SIG . self::ihdr(2, 2)
            . self::chunk('acTL', F::actl($declared))
            . self::chunk('fcTL', F::fctl(0, 2, 2, 0, 0, 1, 10))
            . self::chunk('IDAT', (string) gzcompress(self::validRaw()))
            . self::chunk('fcTL', F::fctl(1, 2, 1, $frameX, 1, 1, 10))
            . self::chunk('fdAT', pack('N', $fdatSeq) . gzcompress($frameRaw))
            . self::chunk('IEND', '');
    }

    /**
     * The stream verify holds one slice of the file at a time: a 24 MiB PNG
     * whose padding chunk is one large ancillary chunk is walked without its
     * bytes ever being resident, and a cut copy is refused as truncated.
     */
    public function testTheStreamVerifyNeverHoldsTheFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'pngv');
        self::assertNotFalse($path);
        try {
            $png = self::rgba2x2(self::validRaw());
            $pad = str_repeat('p', 24 * 1024 * 1024);
            $crc = hash_init('crc32b');
            hash_update($crc, 'prVt');
            hash_update($crc, $pad);
            $chunk = pack('N', strlen($pad)) . 'prVt' . $pad . pack('N', (int) hexdec(hash_final($crc)));
            unset($pad);
            file_put_contents($path, substr($png, 0, -12) . $chunk . substr($png, -12));
            unset($chunk);

            $handle = fopen($path, 'rb');
            self::assertNotFalse($handle);
            $before = memory_get_usage();
            memory_reset_peak_usage();
            PngPixels::verifyStream($handle);
            $this->assertLessThan(2 * 1024 * 1024, memory_get_peak_usage() - $before, 'one slice, never the file');
            fclose($handle);

            $size = (int) filesize($path);
            $cut = fopen($path, 'r+b');
            self::assertNotFalse($cut);
            ftruncate($cut, $size - 12);
            try {
                PngPixels::verifyStream($cut);
                $this->fail('a cut file was accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('IEND', $e->getMessage());
            }
            fclose($cut);
        } finally {
            @unlink($path);
        }
    }

    public function testInflatedSizeCountsEveryAdam7Pass(): void
    {
        // 8×8 RGBA8 interlaced: passes of 1,1,2,2,4,4,8 pixels wide over
        // 1,1,1,2,2,4,4 rows; each row carries 4 bytes a pixel and a filter byte.
        $expected = 1 * 5 + 1 * 5 + 1 * 9 + 2 * 9 + 2 * 17 + 4 * 17 + 4 * 33;

        $this->assertSame($expected, PngScanlineStream::inflatedSize(8, 8, 32, true));
        $this->assertSame(8 * 33, PngScanlineStream::inflatedSize(8, 8, 32, false));
        $this->assertTrue(class_exists(PngVerifier::class));
    }
}
