<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\ImageSource;

/**
 * EXIF orientation support (BO-L5 #30a): the rotate/flip primitives, the
 * tag-274 reader, and the opt-in oriented() normalizer.
 *
 * The transform positions are pinned against a distinctly-colored truecolor
 * PNG (lossless, so every corner is an exact constant). The EXIF dispatch is
 * pinned against crafted-APP1 JPEGs by byte-equality against the SAME manual
 * pipeline — a swapped match arm re-encodes in a different order and the
 * bytes diverge, which is exactly what the mutation proofs exercise.
 */
final class ExifOrientationTest extends TestCase
{
    private const RED = 0xFF0000;
    private const GREEN = 0x00FF00;
    private const BLUE = 0x0000FF;
    private const BLACK = 0x000000;
    private const WHITE = 0xFFFFFF;

    protected function setUp(): void
    {
        DecodedImageCache::reset();
    }

    /**
     * 4x2 marker canvas — every corner a different color:
     * row 0: RED, GREEN, BLUE, BLACK; row 1: WHITE, RED, GREEN, BLUE.
     */
    private static function marker(): ImageSource
    {
        $im = imagecreatetruecolor(4, 2);
        imagesetpixel($im, 0, 0, self::RED);
        imagesetpixel($im, 1, 0, self::GREEN);
        imagesetpixel($im, 2, 0, self::BLUE);
        imagesetpixel($im, 3, 0, self::BLACK);
        imagesetpixel($im, 0, 1, self::WHITE);
        imagesetpixel($im, 1, 1, self::RED);
        imagesetpixel($im, 2, 1, self::GREEN);
        imagesetpixel($im, 3, 1, self::BLUE);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return ImageSource::fromString($bytes);
    }

    private static function pixelAt(ImageSource $source, int $x, int $y): int
    {
        $im = imagecreatefromstring($source->bytes);
        if ($im === false) {
            self::fail('the re-encoded container must decode');
        }
        if (imageistruecolor($im) === false) {
            imagepalettetotruecolor($im);
        }
        $color = imagecolorat($im, $x, $y);
        imagedestroy($im);

        return $color & 0xFFFFFF;
    }

    /**
     * A 4x8 JPEG that is NOT symmetric under rotation or either flip — so a
     * mis-routed match arm cannot hide behind an unchanged byte stream.
     */
    private static function plainJpegBytes(): string
    {
        $im = imagecreatetruecolor(4, 8);
        imagefill($im, 0, 0, self::BLUE);
        imagefilledrectangle($im, 0, 0, 1, 3, self::RED);
        imagefilledrectangle($im, 2, 4, 3, 7, self::GREEN);
        ob_start();
        imagejpeg($im, null, 90);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    /**
     * Splice a minimal APP1/Exif segment carrying tag 274 = $tag right after
     * the SOI marker — the same window exif_read_data consults in cameras.
     */
    private static function jpegWithOrientation(int $tag): string
    {
        $tiff = "II\x2a\x00\x08\x00\x00\x00"
            . "\x01\x00"
            . "\x12\x01\x03\x00\x01\x00\x00\x00"
            . pack('V', $tag)
            . "\x00\x00\x00\x00";
        $app1 = "\xff\xe1" . pack('n', strlen($tiff) + 8) . "Exif\x00\x00" . $tiff;
        $jpeg = self::plainJpegBytes();

        return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
    }

    // ---- rotate() ----

    public function testRotateNinetySwapsDimensionsAndRotatesCornersClockwise(): void
    {
        $turned = self::marker()->rotate(90);
        self::assertSame(2, $turned->width);
        self::assertSame(4, $turned->height);
        // Clockwise corner cycle: TL takes BL, TR takes TL, BR takes TR, BL takes BR.
        self::assertSame(self::WHITE, self::pixelAt($turned, 0, 0));
        self::assertSame(self::RED, self::pixelAt($turned, 1, 0));
        self::assertSame(self::BLACK, self::pixelAt($turned, 1, 3));
        self::assertSame(self::BLUE, self::pixelAt($turned, 0, 3));
    }

    public function testRotateOneHundredEightySwapsDiagonalCorners(): void
    {
        $turned = self::marker()->rotate(180);
        self::assertSame(4, $turned->width);
        self::assertSame(2, $turned->height);
        self::assertSame(self::BLUE, self::pixelAt($turned, 0, 0));
        self::assertSame(self::WHITE, self::pixelAt($turned, 3, 0));
        self::assertSame(self::BLACK, self::pixelAt($turned, 0, 1));
        self::assertSame(self::RED, self::pixelAt($turned, 3, 1));
    }

    public function testRotateTwoHundredSeventyRotatesCornersCounterClockwise(): void
    {
        $turned = self::marker()->rotate(270);
        self::assertSame(2, $turned->width);
        self::assertSame(4, $turned->height);
        self::assertSame(self::BLACK, self::pixelAt($turned, 0, 0));
        self::assertSame(self::BLUE, self::pixelAt($turned, 1, 0));
        self::assertSame(self::RED, self::pixelAt($turned, 0, 3));
        self::assertSame(self::WHITE, self::pixelAt($turned, 1, 3));
    }

    public function testRotateZeroAndFullTurnsAreIdentityInstances(): void
    {
        $source = self::marker();
        self::assertSame($source, $source->rotate(0));
        self::assertSame($source, $source->rotate(360));
        self::assertSame($source, $source->rotate(-360));
    }

    public function testRotateNormalizesNegativeAngles(): void
    {
        self::assertSame(
            self::marker()->rotate(270)->bytes,
            self::marker()->rotate(-90)->bytes,
            '-90 must normalize to the 270 clockwise turn'
        );
    }

    public function testRotateRejectsNonRightAngles(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('multiple of 90');
        self::marker()->rotate(45);
    }

    // ---- flips ----

    public function testFlipHorizontallyMirrorsCorners(): void
    {
        $flipped = self::marker()->flipHorizontally();
        self::assertSame(4, $flipped->width);
        self::assertSame(2, $flipped->height);
        self::assertSame(self::BLACK, self::pixelAt($flipped, 0, 0));
        self::assertSame(self::RED, self::pixelAt($flipped, 3, 0));
        self::assertSame(self::BLUE, self::pixelAt($flipped, 0, 1));
        self::assertSame(self::WHITE, self::pixelAt($flipped, 3, 1));
    }

    public function testFlipVerticallyMirrorsCorners(): void
    {
        $flipped = self::marker()->flipVertically();
        self::assertSame(self::WHITE, self::pixelAt($flipped, 0, 0));
        self::assertSame(self::BLUE, self::pixelAt($flipped, 3, 0));
        self::assertSame(self::RED, self::pixelAt($flipped, 0, 1));
        self::assertSame(self::BLACK, self::pixelAt($flipped, 3, 1));
    }

    public function testFlipsNeverDisturbTheSourceOrItsBytes(): void
    {
        $source = self::marker();
        $before = $source->bytes;
        $source->flipHorizontally();
        $source->flipVertically();
        self::assertSame($before, $source->bytes, 'the source stays byte-identical');
        self::assertSame(self::RED, self::pixelAt($source, 0, 0), 'a later decode of the same handle sees unflipped pixels');
    }

    // ---- exifOrientation() ----

    public function testExifOrientationAbsentIsOne(): void
    {
        self::assertSame(1, ImageSource::fromString(self::plainJpegBytes())->exifOrientation());
    }

    public function testExifOrientationReadsEachTagValue(): void
    {
        for ($tag = 1; $tag <= 8; $tag++) {
            self::assertSame(
                $tag,
                ImageSource::fromString(self::jpegWithOrientation($tag))->exifOrientation(),
                "tag {$tag} must read back"
            );
        }
    }

    public function testExifOrientationOutOfRangeFailsOpen(): void
    {
        foreach ([0, 9, 99] as $tag) {
            self::assertSame(1, ImageSource::fromString(self::jpegWithOrientation($tag))->exifOrientation());
        }
    }

    public function testExifOrientationIgnoresNonJpegContainers(): void
    {
        self::assertSame(1, self::marker()->exifOrientation());
    }

    public function testExifOrientationFailsOpenOnEmptyBytes(): void
    {
        self::assertSame(1, (new ImageSource('', 'image/jpeg', 4, 4))->exifOrientation());
    }

    public function testLateApp1BeyondTheScanWindowFailsOpen(): void
    {
        // Two max-size COM segments push APP1 past the 128 KiB scan window.
        $com = "\xff\xfe" . pack('n', 65535) . str_repeat("\x11", 65533);
        $jpeg = self::jpegWithOrientation(6);
        $late = substr($jpeg, 0, 2) . $com . $com . substr($jpeg, 2);
        self::assertSame(6, ImageSource::fromString($jpeg)->exifOrientation(), 'the same APP1 read early works');
        self::assertSame(1, ImageSource::fromString($late)->exifOrientation(), 'APP1 beyond the window must fail open');
    }

    public function testGarbageApp1FailsOpen(): void
    {
        $jpeg = self::plainJpegBytes();
        $junk = "\xff\xe1" . pack('n', 40) . "Exif\x00\x00" . str_repeat("\x00", 32);
        $broken = substr($jpeg, 0, 2) . $junk . substr($jpeg, 2);
        self::assertSame(1, ImageSource::fromString($broken)->exifOrientation());
    }

    public function testDigitStringOrientationNormalizesThroughTheExtractor(): void
    {
        $extract = new ReflectionMethod(ImageSource::class, 'extractOrientation');
        $extract->setAccessible(true);
        self::assertSame(6, $extract->invoke(null, ['Orientation' => '6']));
        self::assertSame(6, $extract->invoke(null, ['Orientation' => 6]));
        self::assertSame(1, $extract->invoke(null, ['Orientation' => '12']));
        self::assertSame(1, $extract->invoke(null, ['Orientation' => '6x']));
        self::assertSame(1, $extract->invoke(null, ['Orientation' => 99]));
        self::assertSame(1, $extract->invoke(null, []));
        self::assertSame(1, $extract->invoke(null, false));
    }

    // ---- oriented() ----

    public function testOrientedIsIdentityForUnorientedSources(): void
    {
        $plain = ImageSource::fromString(self::plainJpegBytes());
        self::assertSame($plain, $plain->oriented());
        $one = ImageSource::fromString(self::jpegWithOrientation(1));
        self::assertSame($one, $one->oriented());
        $png = self::marker();
        self::assertSame($png, $png->oriented());
    }

    public function testOrientedDispatchesEachTagToItsCorrectionTransform(): void
    {
        $cases = [
            2 => static fn (ImageSource $s): ImageSource => $s->flipHorizontally(),
            3 => static fn (ImageSource $s): ImageSource => $s->rotate(180),
            4 => static fn (ImageSource $s): ImageSource => $s->flipVertically(),
            6 => static fn (ImageSource $s): ImageSource => $s->rotate(90),
            8 => static fn (ImageSource $s): ImageSource => $s->rotate(270),
        ];
        foreach ($cases as $tag => $manual) {
            $source = ImageSource::fromString(self::jpegWithOrientation($tag));
            self::assertSame(
                $manual($source)->bytes,
                $source->oriented()->bytes,
                "orientation {$tag} must run exactly the tag's correction transform"
            );
        }
    }

    public function testOrientedRunsTheCompositionArmsForFiveAndSeven(): void
    {
        $five = ImageSource::fromString(self::jpegWithOrientation(5));
        $seven = ImageSource::fromString(self::jpegWithOrientation(7));
        self::assertSame($five->rotate(270)->flipVertically()->bytes, $five->oriented()->bytes);
        self::assertSame($seven->rotate(90)->flipVertically()->bytes, $seven->oriented()->bytes);
        // The two compositions are observably different on this asymmetric
        // source — a collapsed arm could not satisfy both pins above.
        self::assertNotSame(
            $five->rotate(270)->flipVertically()->bytes,
            $five->rotate(90)->flipVertically()->bytes
        );
        // Transposition swaps the 4x8 portrait into an 8x4 landscape.
        self::assertSame(8, $five->oriented()->width);
        self::assertSame(4, $five->oriented()->height);
    }

    public function testOrientedResetsOrientationToTopLeft(): void
    {
        foreach ([2, 3, 4, 5, 6, 7, 8] as $tag) {
            $corrected = ImageSource::fromString(self::jpegWithOrientation($tag))->oriented();
            self::assertSame(1, $corrected->exifOrientation(), "after oriented() tag {$tag} must not re-apply");
        }
    }
}
