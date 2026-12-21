<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * Pure-PHP GIF89a encoder with dirty-rectangle frame differencing.
 *
 * Ported from the candy-vcr PhpGifEncoder lineage (the family's host-
 * invariant GIF89a assembly: histogram-quantized per-frame Local Colour
 * Tables, integer-keyed LZW trie, NETSCAPE looping extension) and lifted
 * into the library so every GIF producer in the fleet shares one tested
 * implementation. The byte layout is deliberately lineage-faithful:
 *
 *  - header `GIF89a` + packed size + `\x70\x00\x00` (no Global Colour
 *    Table; colour resolution 8),
 *  - a NETSCAPE2.0 looping application extension whenever the loop count
 *    is anything but 1 (0 = loop forever, the loop count field says so;
 *    omitting the block is the "play once" spelling),
 *  - per frame: Graphic Control Extension (delay in hundredths of a
 *    second, no disposal, no transparency), an Image Descriptor, a
 *    256-entry Local Colour Table, and 8-bit LZW image data terminated
 *    by the zero-length sub-block.
 *
 * DIFFERENCING (the SA-P3-2 headline). Consecutive frames are compared at
 * RGB level and only the bounding box of changed pixels is transmitted;
 * unchanged pixels keep the previous frame's display (GIF disposal NONE,
 * which is what every descriptor here declares). A frame with zero changed
 * pixels still ships its delay as a 1x1 rect at (0,0) — dropping frames
 * would lie about animation timing, so it never happens. The decoded
 * display is pixel-identical to full-frame encoding; the byte stream is
 * shorter whenever motion is local. {@see self::withDifferencing(false)}
 * forces whole-frame rects for A/B testing and for consumers that want
 * seek-friendly output.
 *
 * Palette order is a pure function of the frame's colour multiset (count
 * DESC, RGB ASC — a total order), and dropped colours snap to the nearest
 * survivor with ties resolved to the lowest index, so the same raster
 * emits the same bytes on every host (the [ci-fix F4] invariant the
 * lineage carried).
 *
 * No upstream counterpart — original SugarCraft work (candy-vcr lineage).
 */
final class GifEncoder
{
    /** LZW minimum code size for 256-entry tables. */
    private const MIN_CODE_SIZE = 8;

    /**
     * GIF spec ceiling for the encoder's 16-bit output fields. The Graphic
     * Control delay and the NETSCAPE loop count are both written
     * `pack('v', …)`, so every door that feeds one refuses above an unsigned
     * 16-bit value: a wider int would wrap (65536 becomes 0) and emit a
     * corrupt-but-shipped file instead of failing loud.
     */
    private const MAX_TICKS = 65535;

    /** LZW dictionary ceiling: the 12-bit code space. */
    private const CODE_LIMIT = (1 << 12) - 1;

    private const MAX_COLORS = 256;

    private int $loops = 0;

    private bool $differencing = true;

    private function __construct() {}

    public static function new(): self
    {
        return new self();
    }

    /**
     * Loop count for the NETSCAPE extension: 0 = infinite (default),
     * 1 = play once (the block is omitted entirely — the most compatible
     * spelling), n >= 2 = n plays.
     *
     * Refused above {@see self::MAX_TICKS}: the count ships in a 16-bit
     * field, so 65536 used to wrap to 0 — the INFINITE spelling, silently
     * inverting a request for a finite number of plays (65537 wrapped to 1).
     */
    public function withLoops(int $loops): self
    {
        if ($loops < 0) {
            throw new \InvalidArgumentException("sugar-animation: GifEncoder::withLoops() requires a non-negative loop count (0 = infinite), got {$loops}.");
        }
        if ($loops > self::MAX_TICKS) {
            throw new \InvalidArgumentException('sugar-animation: GifEncoder::withLoops() requires a loop count no greater than ' . self::MAX_TICKS . " (the NETSCAPE field is 16-bit; 0 = infinite), got {$loops}.");
        }

        return $this->mutate($loops, $this->differencing);
    }

    /**
     * Transmit only the changed rect per frame (default) or a full-frame
     * rect for every frame. False is the A/B reference mode the
     * decode-back tests use to prove differencing equivalence.
     */
    public function withDifferencing(bool $enabled): self
    {
        return $this->mutate($this->loops, $enabled);
    }

    /**
     * The single fold point behind every `with*()` (S-X06): clone and write
     * the pair here, so no setter hand-rolls its own copy and a future field
     * cannot be dropped by one either.
     */
    private function mutate(int $loops, bool $differencing): self
    {
        $clone = clone $this;
        $clone->loops = $loops;
        $clone->differencing = $differencing;

        return $clone;
    }

    /**
     * Encode the animation as complete GIF89a bytes.
     *
     * The logical screen is frame 0's size; every later frame must match it
     * (there is no canvas resize inside a GIF stream).
     *
     * @param iterable<GifFrame> $frames
     */
    public function encode(iterable $frames): string
    {
        if (!\is_array($frames)) {
            $frames = iterator_to_array($frames, false);
        }
        if ($frames === []) {
            throw new \RuntimeException('sugar-animation: GifEncoder::encode() requires at least one frame.');
        }

        $width = $frames[0]->width;
        $height = $frames[0]->height;
        foreach ($frames as $index => $frame) {
            if ($frame->width !== $width || $frame->height !== $height) {
                throw new \RuntimeException(sprintf(
                    'sugar-animation: GifEncoder::encode() frame %d is %dx%d, but every frame must match the first frame (%dx%d).',
                    $index,
                    $frame->width,
                    $frame->height,
                    $width,
                    $height,
                ));
            }
        }

        $out = 'GIF89a' . pack('v', $width) . pack('v', $height) . "\x70\x00\x00";
        if ($this->loops !== 1) {
            $out .= "\x21\xff\x0bNETSCAPE2.0\x03\x01" . pack('v', $this->loops) . "\x00";
        }

        $previous = null;
        foreach ($frames as $frame) {
            $counts = [];
            foreach ($frame->pixels as $color) {
                $counts[$color] = ($counts[$color] ?? 0) + 1;
            }
            $palette = self::buildPalette($counts);
            $map = self::mapToPalette($counts, $palette);

            // What a decoder will actually SHOW after this frame paints: when
            // every observed colour survived its own palette (the count<=256
            // shortcut) that is the raw raster; otherwise the dropped colours
            // snapped to survivors and the DISPLAYED raster is the snapped one.
            // Differencing compares these post-snap rasters, never the raw
            // pixels: a raw-unchanged pixel whose snap changed between the
            // per-frame palettes has to ride the rect or it goes stale.
            $displayed = \count($counts) <= \count($palette)
                ? $frame->pixels
                : \array_map(static fn (int $rgb): int => $palette[$map[$rgb]], $frame->pixels);

            // The rect to transmit: the changed bounding box against the
            // previously DISPLAYED raster (frame i-1's post-snap pixels — the
            // canvas holds exactly those after frame i-1 painted its rect),
            // or the whole frame for the first frame and in reference mode.
            if ($this->differencing && $previous !== null) {
                [$rectX, $rectY, $rectW, $rectH] = self::changedRect($previous, $displayed, $width, $height);
            } else {
                $rectX = 0;
                $rectY = 0;
                $rectW = $width;
                $rectH = $height;
            }

            $out .= self::graphicControl((int) round($frame->delayMs / 10));
            $out .= "\x2c" . pack('v', $rectX) . pack('v', $rectY) . pack('v', $rectW) . pack('v', $rectH) . "\x87";
            $out .= self::colorTable($palette);
            $out .= \chr(self::MIN_CODE_SIZE);
            $out .= self::lzwEncode(self::indexBytes($frame->pixels, $map, $width, $rectX, $rectY, $rectW, $rectH));
            $out .= "\x00";

            $previous = $displayed;
        }

        return $out . "\x3b";
    }

    /**
     * Whether the GD-backed frame source is usable on this host. Encoding
     * from {@see GifFrame::new()} needs no GD at all; this mirrors the
     * lineage's availability probe.
     *
     * sugar-animation-063 (2026-12-21) doc decision: documented public
     * probe, not @internal — hosts feature-gate {@see GifFrame::fromGdImage()}
     * through it before building a canvas, and it is folded into the
     * README encoder paragraph.
     */
    public static function isAvailable(): bool
    {
        return \extension_loaded('gd');
    }

    /**
     * The 256 most frequent colors, ordered by (frequency DESC, RGB ASC).
     *
     * Both sort keys together form a total order, so the palette is a pure
     * function of the frame's color multiset: the same raster emits the same
     * Local Color Table bytes on every host. Colors beyond 256 are dropped
     * here and re-mapped to their nearest survivor by
     * {@see self::mapToPalette()}.
     *
     * @param array<int,int> $counts rgb24 => occurrences
     *
     * @return list<int> rgb24 values in palette-index order, at most 256
     */
    private static function buildPalette(array $counts): array
    {
        $colors = array_keys($counts);
        usort($colors, static fn (int $a, int $b): int => $counts[$b] <=> $counts[$a] ?: $a <=> $b);
        if (count($colors) > self::MAX_COLORS) {
            $colors = array_slice($colors, 0, self::MAX_COLORS);
        }

        return $colors;
    }

    /**
     * Map every observed color to its palette index.
     *
     * Kept colors map exactly; dropped ones (frames with > 256 unique
     * colors) snap to the nearest palette entry by squared RGB distance,
     * ties resolved to the lowest index by iterating the palette in order.
     * Pure PHP, so the mapping is host-independent like the palette itself.
     *
     * @param array<int,int>     $counts  rgb24 => occurrences
     * @param list<int>          $palette
     *
     * @return array<int,int> rgb24 => palette index
     */
    private static function mapToPalette(array $counts, array $palette): array
    {
        $map = [];
        foreach ($palette as $idx => $rgb) {
            $map[$rgb] = $idx;
        }
        if (count($counts) <= count($palette)) {
            return $map;
        }
        foreach (array_keys($counts) as $rgb) {
            if (isset($map[$rgb])) {
                continue;
            }
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $best = 0;
            $bestDistance = -1;
            foreach ($palette as $idx => $candidate) {
                $dr = $r - (($candidate >> 16) & 0xFF);
                $dg = $g - (($candidate >> 8) & 0xFF);
                $db = $b - ($candidate & 0xFF);
                $distance = $dr * $dr + $dg * $dg + $db * $db;
                if ($bestDistance === -1 || $distance < $bestDistance) {
                    $bestDistance = $distance;
                    $best = $idx;
                }
            }
            $map[$rgb] = $best;
        }

        return $map;
    }

    /**
     * Bounding box of pixels where $next differs from the previously
     * displayed $previous raster.
     *
     * A zero-change frame still yields a 1x1 rect at (0,0): the frame must
     * keep its delay slot, and one identical pixel changes nothing on the
     * display.
     *
     * @param list<int> $previous
     * @param list<int> $next
     *
     * @return array{int,int,int,int} x, y, width, height (all >= 1)
     */
    private static function changedRect(array $previous, array $next, int $width, int $height): array
    {
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;
        $count = $width * $height;
        for ($i = 0; $i < $count; $i++) {
            if ($previous[$i] === $next[$i]) {
                continue;
            }
            $x = $i % $width;
            $y = intdiv($i, $width);
            if ($x < $minX) {
                $minX = $x;
            }
            if ($x > $maxX) {
                $maxX = $x;
            }
            if ($y < $minY) {
                $minY = $y;
            }
            if ($y > $maxY) {
                $maxY = $y;
            }
        }
        if ($maxX === -1) {
            return [0, 0, 1, 1];
        }

        return [$minX, $minY, $maxX - $minX + 1, $maxY - $minY + 1];
    }

    private static function graphicControl(int $delay): string
    {
        $delay = max(1, min(self::MAX_TICKS, $delay));

        return "\x21\xf9\x04\x00" . pack('v', $delay) . "\x00\x00";
    }

    /**
     * @param list<int> $palette
     */
    private static function colorTable(array $palette): string
    {
        $entries = [];
        for ($idx = 0; $idx < self::MAX_COLORS; $idx++) {
            if (isset($palette[$idx])) {
                $rgb = $palette[$idx];
                $entries[] = \chr(($rgb >> 16) & 0xFF) . \chr(($rgb >> 8) & 0xFF) . \chr($rgb & 0xFF);
            } else {
                $entries[] = "\x00\x00\x00";
            }
        }

        return implode('', $entries);
    }

    /**
     * The rect's palette-index bytes, row-major.
     *
     * Row chunks, not a single growing append: per-pixel appends onto the
     * whole-frame string re-alloc as it grows (finding candy-vcr-016 third
     * term). Rows reset the append target to rect-width scale.
     *
     * @param list<int>         $rgb
     * @param array<int,int>    $map rgb24 => palette index
     */
    private static function indexBytes(array $rgb, array $map, int $width, int $rectX, int $rectY, int $rectW, int $rectH): string
    {
        $rows = [];
        $base = $rectY * $width + $rectX;
        for ($y = 0; $y < $rectH; $y++) {
            $line = '';
            $offset = $base + $y * $width;
            for ($x = 0; $x < $rectW; $x++) {
                $line .= \chr($map[$rgb[$offset + $x]]);
            }
            $rows[] = $line;
        }

        return implode('', $rows);
    }

    /**
     * LZW-encode pixel indices with an integer-keyed code trie.
     *
     * The word dictionary is keyed `(prefixCode << 8) | byte` instead of
     * the word string. String keys made every byte of a shared prefix cost
     * a fresh concatenation and hash — a k-byte run burned O(k^2) work,
     * and long-run terminal frames (thousands of identical background
     * pixels) were quadratic (finding candy-vcr-016, 551.7x measured on
     * the candy-code per-frame encode path lineage #51/#95/#99). Integer
     * keys keep the state in two ints: constant work per byte. The emitted
     * code stream is identical to the string-keyed construction —
     * single-byte entries live at sentinel prefix 256 (the CLEAR code,
     * never a real prefix), 2-byte words at prefix 0..255 (their first
     * byte's code), 3+-byte words at their prefix's assigned code
     * (>= 258), so the code space never collides.
     */
    private static function lzwEncode(string $data, int $minCodeSize = self::MIN_CODE_SIZE): string
    {
        $clearCode = 1 << $minCodeSize;
        $endCode = $clearCode + 1;
        $codeSize = $minCodeSize + 1;
        $nextCode = $endCode + 1;

        $dictionary = self::primeDictionary($clearCode);

        $output = '';

        $state = new class ($codeSize) {
            public int $bitBuffer = 0;
            public int $bitCount = 0;
            public int $codeSize;

            public function __construct(int $codeSize)
            {
                $this->codeSize = $codeSize;
            }
        };

        $emit = function (int $code) use (&$output, $state): void {
            $state->bitBuffer |= $code << $state->bitCount;
            $state->bitCount += $state->codeSize;

            while ($state->bitCount >= 8) {
                $output .= \chr($state->bitBuffer & 0xFF);
                $state->bitBuffer >>= 8;
                $state->bitCount -= 8;
            }
        };

        $emit($clearCode);

        // Code of the current longest-match buffer; -1 means "empty".
        $bufferCode = -1;
        $length = \strlen($data);
        for ($i = 0; $i < $length; $i++) {
            $byte = \ord($data[$i]);
            $key = (($bufferCode < 0 ? $clearCode : $bufferCode) << 8) | $byte;
            // Single hash lookup per byte; -1 is never a stored code.
            $found = $dictionary[$key] ?? -1;
            if ($found !== -1) {
                $bufferCode = $found;
                continue;
            }

            $emit($bufferCode);
            if ($nextCode <= self::CODE_LIMIT) {
                $dictionary[$key] = $nextCode++;
                if ($nextCode > (1 << $state->codeSize) && $state->codeSize < 12) {
                    $state->codeSize++;
                }
            } else {
                $emit($clearCode);
                $dictionary = self::primeDictionary($clearCode);
                $nextCode = $endCode + 1;
                $state->codeSize = $minCodeSize + 1;
            }
            // Restart the match at this single byte (always primed).
            $bufferCode = $dictionary[($clearCode << 8) | $byte];
        }

        if ($bufferCode >= 0) {
            $emit($bufferCode);
        }

        $emit($endCode);

        if ($state->bitCount > 0) {
            $output .= \chr($state->bitBuffer & 0xFF);
        }

        return self::packBytes($output);
    }

    /**
     * Fresh-dictionary single-byte entries at sentinel prefix CLEAR.
     *
     * @return array<int, int>
     */
    private static function primeDictionary(int $clearCode): array
    {
        $dictionary = [];
        $base = $clearCode << 8;
        for ($i = 0; $i < $clearCode; $i++) {
            $dictionary[$base | $i] = $i;
        }

        return $dictionary;
    }

    /**
     * 255-byte data sub-blocks with length prefixes. Built as chunks and
     * imploded — the same bytes the append shape produced, without the
     * quadratic re-alloc of the growing string.
     */
    private static function packBytes(string $data): string
    {
        $chunks = [];
        $len = \strlen($data);
        $offset = 0;

        while ($offset < $len) {
            $chunk = substr($data, $offset, 255);
            $chunks[] = \chr(\strlen($chunk)) . $chunk;
            $offset += 255;
        }

        return implode('', $chunks);
    }
}
