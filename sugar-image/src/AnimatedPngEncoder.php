<?php

declare(strict_types=1);

namespace SugarCraft\Image;

use InvalidArgumentException;

/**
 * AnimatedPngEncoder — pure-PHP APNG (Animated Portable Network Graphics)
 * raster encoder.
 *
 * The library could decode animated PNGs (ApngDecoder) but had no way to
 * PRODUCE one. This closes that asymmetry: full-canvas, lossless RGBA frames
 * written as a spec-shaped APNG container — IHDR, acTL, then per frame its
 * fcTL plus its body (IDAT for frame 0, fdAT afterwards), every chunk CRC'd,
 * scanlines filter-0 and zlib streams via gzcompress. The output is exactly
 * what ApngDecoder reads back, which is what the contract tests pin.
 *
 * Design decisions:
 *  - full-canvas frames only (x=0, y=0, dispose=0, blend=0). Partial/delta
 *    encoding is an optimization, not a requirement; disposal=0/blend=0 on a
 *    full canvas is trivially correct for any frame sequence.
 *  - delay_num = delayMs, delay_den = 1000 → exact millisecond playback, and
 *    the decoder's round(num/den*1000) reads the value back unchanged.
 *  - sequence numbers increment monotonically across fcTL AND fdAT (APNG
 *    draft E#48) and are NEVER reused by IDAT (PNG reserves no sequence for
 *    it; the decoder pairs frame bodies by stream position, not by number).
 *  - deterministic: same input, same bytes.
 *
 * Mirrors the APNG spec (Mozilla, feature spec + pngspec ext-fcTL/ext-fdAT/ext-acTL).
 *
 * @package sugar-image
 */

final class AnimatedPngEncoder
{
    /** No repeats (loop forever is 0 = infinite per APNG spec). */
    public const LOOP_INFINITE = 0;

    /** The denominator written into every fcTL (millisecond resolution). */
    private const DELAY_DEN = 1000;

    /** PNG signature. */
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** @param int $loops 0 = infinite, N = play N total times */
    private function __construct(
        private readonly int $loops = self::LOOP_INFINITE,
    ) {
    }

    public static function new(): self
    {
        return new self();
    }

    /**
     * Total play count (0 = infinite). Fluent, immutable.
     *
     * @throws InvalidArgumentException on a negative count
     */
    public function withLoops(int $loops): self
    {
        if ($loops < 0) {
            throw new InvalidArgumentException(
                "sugar-image: AnimatedPngEncoder::withLoops() requires a non-negative loop count (0 = infinite), got {$loops}."
            );
        }

        return new self($loops);
    }

    /**
     * Can this encoder run in the current environment? It is pure PHP with
     * zlib — always yes, but the seam stays for the family convention
     * (mirrors GifEncoder::isAvailable()).
     */
    public static function isAvailable(): bool
    {
        return function_exists('gzcompress');
    }

    /**
     * Encode full-canvas RGBA frames as an APNG byte string.
     *
     * Each frame is an array{rgba: string, width: int, height: int,
     * delayMs: int}: row-major RGBA scanlines, exactly width*height*4
     * bytes. All frames must share dimensions. delayMs is the display
     * time of THAT frame (0..65535).
     *
     * @param iterable<array{rgba:string,width:int,height:int,delayMs:int}> $frames
     * @param int                                                            $maxPixels re-encode ceiling for the container
     *
     * @throws InvalidArgumentException on empty input, ragged frames, bad
     *                                  payload sizes, or out-of-range delays
     *
     * @return string the APNG container bytes
     */
    public function encode(iterable $frames, int $maxPixels = ImageSource::MAX_PIXELS): string
    {
        $list = [];
        foreach ($frames as $index => $frame) {
            if (!is_array($frame)) {
                throw new InvalidArgumentException("Frame {$index} is not an array.");
            }
            /** @var array{rgba?:string,width?:int,height?:int,delayMs?:int} $frame */
            $rgba = (string) ($frame['rgba'] ?? '');
            $width = (int) ($frame['width'] ?? 0);
            $height = (int) ($frame['height'] ?? 0);
            $delayMs = (int) ($frame['delayMs'] ?? 0);

            if ($width <= 0 || $height <= 0) {
                throw new InvalidArgumentException("Frame {$index} has non-positive dimensions {$width}x{$height}.");
            }
            if ($maxPixels > 0 && $width * $height > $maxPixels) {
                throw new InvalidArgumentException("Frame {$index} is {$width}x{$height}, above the {$maxPixels}-pixel ceiling.");
            }
            $expected = $width * $height * 4;
            if (strlen($rgba) !== $expected) {
                throw new InvalidArgumentException("Frame {$index} carries " . strlen($rgba) . " RGBA bytes, expected {$expected} for {$width}x{$height}.");
            }
            if ($delayMs < 0) {
                throw new InvalidArgumentException("Frame {$index} has a negative delay ({$delayMs} ms).");
            }
            if ($delayMs > 65535) {
                throw new InvalidArgumentException("Frame {$index} delay {$delayMs} ms exceeds the 65535 ms uint16 ceiling.");
            }
            if ($list !== []) {
                $first = $list[0];
                if ($first['width'] !== $width || $first['height'] !== $height) {
                    throw new InvalidArgumentException(
                        "Frame {$index} is {$width}x{$height}; APNG frames must share dimensions (" . $first['width'] . 'x' . $first['height'] . ' base).'
                    );
                }
            }
            $list[] = ['rgba' => $rgba, 'width' => $width, 'height' => $height, 'delayMs' => $delayMs];
        }

        if ($list === []) {
            throw new InvalidArgumentException('AnimatedPngEncoder::encode() requires at least one frame.');
        }

        $width = $list[0]['width'];
        $height = $list[0]['height'];

        // acTL: frame count + play count. This decoder walks fcTL events by
        // stream order and requires acTL before the first fcTL (APNG spec).
        $out = self::SIGNATURE
            . self::chunk('IHDR', pack('N2C5', $width, $height, 8, 6, 0, 0, 0))
            . self::chunk('acTL', pack('N2', count($list), $this->loops));

        // fcTL sequence numbers: 1 for frame 0's control, then one per
        // control and per fdAT chunk after (IDAT consumes none — PNG has no
        // sequence concept; the decoder assigns bodies by stream position).
        $sequence = 1;
        foreach ($list as $index => $frame) {
            $out .= self::chunk('fcTL', pack(
                'N5n2C2',
                $sequence,
                $frame['width'],
                $frame['height'],
                0,
                0,
                $frame['delayMs'],
                self::DELAY_DEN,
                0, // dispose: none (full canvas repaints everything)
                0  // blend: source (overwrite)
            ));

            $raw = self::scanlines($frame['rgba'], $frame['width'], $frame['height']);
            $zlib = gzcompress($raw, 9);
            if ($index === 0) {
                // Frame 0's body MUST be IDAT for this decoder (fdAT before
                // any frame is refused as an ordering violation). IDAT does
                // not consume the sequence number, so frame 1's fcTL rides
                // sequence 2 — matching the spec's numbering for writers.
                $out .= self::chunk('IDAT', $zlib);
            } else {
                $sequence++;
                $out .= self::chunk('fdAT', pack('N', $sequence) . $zlib);
            }
            $sequence++;
        }

        return $out . self::chunk('IEND', '');
    }

    /**
     * Row-major RGBA -> filter-0 scanline stream.
     */
    private static function scanlines(string $rgba, int $width, int $height): string
    {
        $stride = $width * 4;
        $out = '';
        for ($y = 0; $y < $height; $y++) {
            $out .= "\x00" . substr($rgba, $y * $stride, $stride);
        }
        return $out;
    }

    /**
     * One PNG chunk: length, type, payload, CRC32 over type+payload.
     */
    private static function chunk(string $type, string $payload): string
    {
        return pack('N', strlen($payload))
            . $type
            . $payload
            . pack('N', (int) hexdec(hash('crc32b', $type . $payload)));
    }
}
