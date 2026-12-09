<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use SugarCraft\Animation\GifFrame;
use SugarCraft\Animation\PixelRows;
use PHPUnit\Framework\TestCase;

/**
 * @requires extension gd
 */
final class PixelRowsTest extends TestCase
{
    public function testTruecolorRowsEqualTheMaskedPixelReads(): void
    {
        $img = imagecreatetruecolor(5, 3);
        self::assertNotFalse($img);
        $colors = [0x123456, 0x00FF00, 0x0000FF, 0x102030, 0xFFFFFF];
        foreach ($colors as $x => $color) {
            imagesetpixel($img, $x, 0, $color);
        }
        foreach ($colors as $x => $color) {
            imagesetpixel($img, $x, 1, $color ^ 0x010101);
        }
        imagefill($img, 0, 2, 0x808080);

        $rows = PixelRows::colorRows($img);
        self::assertCount(3, $rows);
        foreach ($rows as $line) {
            self::assertSame(15, strlen($line), 'five pixels, three bytes each, no padding');
        }
        for ($y = 0; $y < 3; $y++) {
            for ($x = 0; $x < 5; $x++) {
                self::assertSame(
                    imagecolorat($img, $x, $y) & 0xFFFFFF,
                    PixelRows::colorAt($rows[$y], $x),
                    "pixel ($x,$y)"
                );
            }
        }
        self::assertSame(0x123456, PixelRows::colors($img)[0]);
        self::assertSame(0x133557, PixelRows::colors($img)[5]);
    }

    public function testPaletteIndexRowsEqualThePixelIndices(): void
    {
        $img = imagecreate(4, 2);
        self::assertNotFalse($img);
        $red = imagecolorallocate($img, 255, 0, 0);
        $green = imagecolorallocate($img, 0, 255, 0);
        $blue = imagecolorallocate($img, 0, 0, 255);
        imagefill($img, 0, 0, $green);
        imagesetpixel($img, 2, 1, $blue);

        // Probe fact pinned on this PHP build: GD's freshly created palette
        // image already answers index 1 (the first-allocated colour) at the
        // untouched pixels — the fill covers (0,0), and (2,1) carries the
        // blue index. The 8-bit BMP payload bytes ARE those indices: the
        // same ints imagecolorat() answers for palette images.
        $rows = PixelRows::indexRows($img);
        self::assertCount(2, $rows);
        foreach ($rows as $line) {
            self::assertSame(4, strlen($line), 'four pixels, one byte each');
        }
        for ($y = 0; $y < 2; $y++) {
            for ($x = 0; $x < 4; $x++) {
                self::assertSame(
                    imagecolorat($img, $x, $y),
                    \ord($rows[$y][$x]),
                    "index at ($x,$y)"
                );
            }
        }
        // imagefill() covers every pixel with $green before the single
        // $blue spot is stamped, so no pixel shows the unused $red index.
        self::assertSame($green, \ord($rows[0][0]));
        self::assertSame($green, \ord($rows[0][1]));
        self::assertSame($blue, \ord($rows[1][2]));
    }

    public function testColorsResolvesPaletteThroughTheMapNotTheBytes(): void
    {
        $img = imagecreate(2, 2);
        self::assertNotFalse($img);
        imagecolorallocate($img, 5, 6, 7);
        $second = imagecolorallocate($img, 200, 10, 9);
        imagefill($img, 0, 0, $second);

        self::assertSame([0xC80A09, 0xC80A09, 0xC80A09, 0xC80A09], PixelRows::colors($img));
    }

    public function testStridePaddingIsStrippedForEveryRowWidth(): void
    {
        for ($w = 1; $w <= 5; $w++) {
            $img = imagecreatetruecolor($w, 2);
            self::assertNotFalse($img);
            $rows = PixelRows::colorRows($img);
            self::assertCount(2, $rows);
            foreach ($rows as $line) {
                self::assertSame(3 * $w, strlen($line), "truecolor row width for w=$w");
            }

            $palette = imagecreate($w, 2);
            self::assertNotFalse($palette);
            foreach (PixelRows::indexRows($palette) as $line) {
                self::assertSame($w, strlen($line), "palette row width for w=$w");
            }
        }
    }

    public function testReaderRefusesTheWrongImageKind(): void
    {
        $truecolor = imagecreatetruecolor(2, 2);
        $palette = imagecreate(2, 2);
        self::assertNotFalse($truecolor);
        self::assertNotFalse($palette);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('needs a palette image');
        PixelRows::indexRows($truecolor);
    }

    public function testColorRowsRefusesPaletteImages(): void
    {
        $palette = imagecreate(2, 2);
        self::assertNotFalse($palette);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('needs a truecolor image');
        PixelRows::colorRows($palette);
    }

    public function testGifFrameFromGdImageMatchesTheBulkReader(): void
    {
        $img = imagecreatetruecolor(3, 2);
        self::assertNotFalse($img);
        imagesetpixel($img, 0, 0, 0x223344);
        imagesetpixel($img, 2, 1, 0x556677);

        $frame = GifFrame::fromGdImage($img, 20);
        self::assertSame(3, $frame->width);
        self::assertSame(2, $frame->height);
        self::assertSame(20, $frame->delayMs);
        self::assertSame(PixelRows::colors($img), $frame->pixels);
    }
}
