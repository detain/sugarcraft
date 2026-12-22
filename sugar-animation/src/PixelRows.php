<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * Bulk pixel-row readers for GD images via uncompressed BMP emission
 * (SA-P3-2, the rank-33 raw-buffer item).
 *
 * `imagecolorat()` one pixel at a time is the walk's per-frame waste: every
 * call crosses the PHP/GD boundary again. `imagebmp($image, null, false)`
 * writes an UNCOMPRESSED BMP in a single C call, and its payload is already
 * in exactly the shape this library's inner loops want:
 *
 *  - PALETTE source: 8 bits per pixel; the data bytes ARE the palette
 *    indices, the same integers `imagecolorat()` returns for a palette
 *    image (probed on this box: rows carry `01 01 02 00`-style index
 *    bytes). RLE8 (`compressed = true`) is deliberately never requested.
 *  - TRUECOLOR source: 24 bits per pixel; the B,G,R triples are the stored
 *    low 24 bits verbatim — alpha is dropped by the format, so a canvas
 *    that uses its alpha byte cannot take the colorRows route (see below).
 *
 * The rows arrive bottom-up with 4-byte stride padding; the accessors flip
 * and strip them into top-down, width-exact strings so callers index once
 * per pixel and stop calling GD entirely.
 *
 * Why the compositing canvas keeps its per-pixel loop: the canvas
 * legitimately stores alpha — the transparent background fill is
 * `imagecolorallocatealpha(..., 127)` and GD stores it UNBLENDED (measured
 * `imagecolorat() === 0x7F000000` on a freshly filled canvas). Dropping
 * the alpha byte there would silently turn transparent background pixels
 * into opaque black, changing sampled cells and the rgba capture — a
 * visible, contract-breaking difference. GD2 is the only bulk format that
 * carries truecolor alpha, and this PHP build has GD2 support disabled
 * (`imagegd2()` refuses: "GD2 image support has been disabled"); PHP 8.3
 * also lacks `imagegetrawpixels()`/`GdImage::getRawPixels()`. So
 * {@see CellSampler} and {@see Decoder::grabCanvasRgba()} keep their
 * byte-exact `imagecolorat()` sweeps on purpose.
 *
 * Mirrors nothing upstream — original SugarCraft work (2026-12-21).
 *
 * @internal Encoder/walk implementation detail; public so tests can pin it.
 */
final class PixelRows
{
    /** Offset of the u32 pixel-data offset in the BITMAPFILEHEADER. */
    private const DATA_OFFSET_POS = 10;

    /** Offset of the u16 bits-per-pixel field in the BITMAPINFOHEADER. */
    private const BPP_OFFSET_POS = 28;

    private function __construct() {}

    /**
     * Index rows of a PALETTE image: one byte per pixel, the palette index
     * itself, top-down with stride padding stripped.
     *
     * @return list<string> each exactly imagesx($image) bytes
     */
    public static function indexRows(\GdImage $image): array
    {
        if (imageistruecolor($image)) {
            throw new \RuntimeException('sugar-animation: PixelRows: indexRows() needs a palette image.');
        }

        return self::raster($image, 8, imagesx($image));
    }

    /**
     * Color rows of a TRUECOLOR image: three bytes per pixel (B,G,R — the
     * stored low 24 bits, alpha dropped), top-down with padding stripped.
     * Read one with {@see self::colorAt()}.
     *
     * @return list<string> each exactly 3 * imagesx($image) bytes
     */
    public static function colorRows(\GdImage $image): array
    {
        if (!imageistruecolor($image)) {
            throw new \RuntimeException('sugar-animation: PixelRows: colorRows() needs a truecolor image.');
        }

        return self::raster($image, 24, 3 * imagesx($image));
    }

    /**
     * The whole raster as a flat row-major list of 0xRRGGBB ints, from
     * either image kind. Alpha is stripped exactly like the lineage did:
     * a truecolor pixel contributes its low 24 stored bits, a palette
     * pixel its color-table resolution (via imagecolorsforindex, the
     * per-entry map cache — the walk's colors were decided at allocation).
     *
     * @return list<int>
     */
    public static function colors(\GdImage $image): array
    {
        $width = imagesx($image);
        if (imageistruecolor($image)) {
            $pixels = [];
            foreach (self::colorRows($image) as $line) {
                for ($x = 0; $x < $width; $x++) {
                    $pixels[] = self::colorAt($line, $x);
                }
            }

            return $pixels;
        }

        $map = [];
        $pixels = [];
        foreach (self::indexRows($image) as $line) {
            for ($x = 0; $x < $width; $x++) {
                $index = \ord($line[$x]);
                if (!isset($map[$index])) {
                    $rgb = imagecolorsforindex($image, $index);
                    $map[$index] = ($rgb['red'] << 16) | ($rgb['green'] << 8) | $rgb['blue'];
                }
                $pixels[] = $map[$index];
            }
        }

        return $pixels;
    }

    /**
     * Packed color (0xRRGGBB) of one pixel of a colorRows line.
     */
    public static function colorAt(string $line, int $x): int
    {
        $o = 3 * $x;

        return (\ord($line[$o + 2]) << 16) | (\ord($line[$o + 1]) << 8) | \ord($line[$o]);
    }

    /**
     * Emit the uncompressed BMP and slice its payload into top-down rows of
     * exactly $rowBytes each. The header's bpp field is checked, not
     * assumed — a GD that changes its mind fails loud instead of decoding
     * garbage into frames.
     *
     * @return list<string>
     */
    private static function raster(\GdImage $image, int $expectBpp, int $rowBytes): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width < 1 || $height < 1) {
            throw new \RuntimeException('sugar-animation: PixelRows: refusing to read an empty image.');
        }

        // imagebmp() with no file argument PRINTS the bytes and returns a
        // bool (probe-verified on 8.3.37); buffer the print.
        \ob_start();
        $emitted = imagebmp($image, null, false);
        $blob = \ob_get_clean();
        if ($emitted !== true || !\is_string($blob) || $blob === '') {
            throw new \RuntimeException('sugar-animation: PixelRows: imagebmp() failed to emit a raster.');
        }

        $header = unpack('Voffset', substr($blob, self::DATA_OFFSET_POS, 4));
        $bpp = unpack('vbpp', substr($blob, self::BPP_OFFSET_POS, 2));
        if ($header === false || $bpp === false) {
            throw new \RuntimeException('sugar-animation: PixelRows: unreadable BMP header.');
        }
        if ((int) $bpp['bpp'] !== $expectBpp) {
            throw new \RuntimeException(sprintf(
                'sugar-animation: PixelRows: BMP carried %d bpp, expected %d.',
                (int) $bpp['bpp'],
                $expectBpp,
            ));
        }

        $dataOffset = (int) $header['offset'];
        $stride = intdiv($rowBytes + 3, 4) * 4;

        $rows = [];
        for ($y = 0; $y < $height; $y++) {
            $rows[] = substr($blob, $dataOffset + ($height - 1 - $y) * $stride, $rowBytes);
        }

        return $rows;
    }
}
