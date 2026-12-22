<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * One source frame for {@see GifEncoder}: a row-major RGB24 raster plus the
 * milliseconds it should stay on screen.
 *
 * Frames are dumb pixels on purpose — the encoder owns palettes, timing
 * conversion, and the dirty-rect bookkeeping, so a frame built from a GD
 * image and one built from a flat list are interchangeable and encode
 * byte-identically. Alpha is stripped at the door (the low 24 stored bits
 * of a truecolor pixel, the color-table resolution of a palette pixel) —
 * the same semantics the candy-vcr PhpGifEncoder lineage had: the GIF
 * output carries no per-pixel transparency.
 *
 * Mirrors nothing upstream — original SugarCraft work (candy-vcr PhpGifEncoder lineage; 2026-12-21).
 */
final class GifFrame
{
    /**
     * Default display duration, milliseconds: the 30 fps cadence the port
     * lineage encoded when no per-frame durations were given
     * (round(1000/30/10) = 3 GIF ticks).
     */
    public const DEFAULT_DELAY_MS = 33;

    /**
     * GIF spec ceiling for the logical screen and image descriptor size
     * fields: {@see GifEncoder} writes both with `pack('v', …)`, so a
     * dimension above one unsigned 16-bit value wraps (65536 becomes 0) and
     * the encoder ships a corrupt file. Refused at this door instead.
     */
    private const MAX_DIMENSION = 65535;

    /**
     * @param list<int> $pixels row-major 0xRRGGBB, count() = width*height
     */
    private function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly array $pixels,
        public readonly int $delayMs,
    ) {}

    /**
     * @param list<int> $pixels row-major 0xRRGGBB
     */
    public static function new(int $width, int $height, array $pixels, int $delayMs = self::DEFAULT_DELAY_MS): self
    {
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException("sugar-animation: GifFrame requires positive dimensions, got {$width}x{$height}.");
        }
        if ($width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new \InvalidArgumentException('sugar-animation: GifFrame requires dimensions no greater than ' . self::MAX_DIMENSION . " (the GIF size fields are 16-bit), got {$width}x{$height}.");
        }
        // Encode-side budget (sugar-animation-022(c)): the mirror of
        // Decoder::MAX_TOTAL_PIXELS — the writer refuses to build a logical
        // screen its own decoder would refuse to play. The door runs on the
        // AREA before the pixel walk below, so an oversized raster is turned
        // away without paying the per-pixel validation.
        $area = $width * $height;
        if ($area > GifEncoder::MAX_ENCODE_PIXELS) {
            throw new \InvalidArgumentException(sprintf(
                'sugar-animation: GifFrame raster %dx%d (%d pixels) exceeds the encode budget of %d pixels.',
                $width,
                $height,
                $area,
                GifEncoder::MAX_ENCODE_PIXELS,
            ));
        }
        if ($delayMs < 0) {
            throw new \InvalidArgumentException("sugar-animation: GifFrame requires a non-negative delayMs, got {$delayMs}.");
        }
        if (count($pixels) !== $area) {
            throw new \InvalidArgumentException(sprintf(
                'sugar-animation: GifFrame got %d pixels for a %dx%d raster (%d expected).',
                count($pixels),
                $width,
                $height,
                $area,
            ));
        }
        foreach ($pixels as $offset => $rgb) {
            if (!\is_int($rgb) || $rgb < 0 || $rgb > 0xFFFFFF) {
                throw new \InvalidArgumentException("sugar-animation: GifFrame pixel {$offset} is not an RGB24 int (0x000000-0xFFFFFF).");
            }
        }

        return new self($width, $height, array_values($pixels), $delayMs);
    }

    /**
     * Snapshot a GD image — truecolor or palette — into a frame.
     *
     * Reads the whole raster through {@see PixelRows::colors()} in one bulk
     * BMP pass (SA-P3-2: no per-pixel imagecolorat download). The alpha
     * stripping matches the lineage exactly: truecolor pixels contribute
     * their low 24 stored bits, palette pixels their color-table
     * resolution — the same values PhpGifEncoder read per pixel through
     * imagecolorat & 0xffffff after imagepalettetotruecolor.
     */
    public static function fromGdImage(\GdImage $image, int $delayMs = self::DEFAULT_DELAY_MS): self
    {
        return self::new(imagesx($image), imagesy($image), PixelRows::colors($image), $delayMs);
    }
}
