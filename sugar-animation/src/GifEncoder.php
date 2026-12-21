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

    /**
     * Encode-side input budget, stated next to the decoder cap it mirrors:
     * {@see Decoder::MAX_TOTAL_PIXELS} refuses to PLAY a logical screen above
     * 2,000,000 pixels, so the writer refuses to BUILD one — the per-frame
     * screen area the encoder emits can never exceed what the decoder's
     * screen cap admits. The mirror is on AREA only: the decoder separately
     * caps frame COUNT at {@see Decoder::MAX_FRAMES} (256) and the write side
     * carries no such cap, so a long-enough animation is still a file its own
     * decoder turns away (count is out of sugar-animation-022(c)'s scope,
     * which budgeted the per-frame legs). A raster above the line is refused
     * loud at the {@see GifFrame::new()} door, the only frame ingress
     * (fromGdImage() folds into it), so encode() never receives one.
     * The 16-bit dimension doors alone still admitted a 65535x65535 header
     * (~4.3 gigapixels) to every walk behind them; this bounds the encoder's
     * per-frame legs — histogram, palette snap, changedRect, indexBytes, each
     * O(width x height) — to a disclosed number.
     *
     * sugar-animation-022(c) decision-in-commit: the seat's default door,
     * taken per the owner decision doctrine (finish the budget, refuse loud);
     * the value mirrors the decoder screen cap so read and write agree.
     */
    public const MAX_ENCODE_PIXELS = 2_000_000;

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
     * Encode-side budget: every frame carries at most
     * {@see self::MAX_ENCODE_PIXELS} pixels — the {@see GifFrame::new()} door
     * refuses above it, so an over-budget raster never reaches this walk
     * (the mirror of {@see Decoder::MAX_TOTAL_PIXELS} on the read side).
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
            //
            // sugar-animation-022(b): the snap leg was array_map over a
            // closure allocated per frame; hoisted to a foreach so the
            // callback dispatch is not paid per pixel. Same values, same
            // bytes — the corpus goldens pin it.
            if (\count($counts) <= \count($palette)) {
                $displayed = $frame->pixels;
            } else {
                $displayed = [];
                foreach ($frame->pixels as $rgb) {
                    $displayed[] = $palette[$map[$rgb]];
                }
            }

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
     * ties resolved to the lowest index. The scan is bounded by a two-level
     * bucket index over the palette (sugar-animation-022(a)): entries live
     * in 15-bit buckets of (r >> 3, g >> 3, b >> 3) and those buckets are
     * grouped into coarse cells of (r >> 5, g >> 5, b >> 5), eight per
     * channel. A query measures its own 15-bit bucket first, then walks the
     * OCCUPIED cells in increasing cell distance — the ring order a cube
     * search pays for without ever traversing an empty bucket — and stops as
     * soon as the cheapest color any farther ring could hold is strictly
     * beyond the best distance found. Cells and buckets whose floor EXCEEDS
     * the best are skipped; equal floors are still scanned, so a tie still
     * reaches the lowest-index survivor and the snap assigns the SAME index
     * the full 256-entry brute-force scan assigned (pinned in GifEncoderTest
     * against a copy of that walk, on both a dense and a clustered raster).
     * On a spread palette that is a couple of dozen cell floors and a handful
     * of distance computations per dropped color — measured on this box at
     * 16,115 dropped colors: 383 ms here, against 982 ms for the brute force
     * this replaced and 3,010 ms for the all-occupied-buckets walk of
     * f0e0882d0d; the end-to-end encode of that raster runs 472 ms against
     * 1,251 ms, and the per-color cost stays flat from 8k to 64k dropped
     * colors. What it does NOT beat is a palette that is one tight cluster:
     * every survivor sits at a similar distance there, no floor prunes, and
     * the walk pays its bucket floor tests on top of the full scan (~17% over
     * the brute force, measured). Pure PHP, so the mapping is host-independent
     * like the palette itself.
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

        // Two-level index over the palette: $buckets holds [index, r, g, b]
        // per 15-bit bucket in palette-index order, $cells groups those bucket
        // keys by their coarse cell, so only cells that actually hold palette
        // colors are ever visited.
        $buckets = [];
        foreach ($palette as $idx => $rgb) {
            $key = ((($rgb >> 19) & 0x1F) << 10) | ((($rgb >> 11) & 0x1F) << 5) | (($rgb >> 3) & 0x1F);
            $buckets[$key][] = [$idx, ($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
        }
        $cells = [];
        foreach (array_keys($buckets) as $key) {
            $cells[((($key >> 12) & 7) << 6) | ((($key >> 7) & 7) << 3) | (($key >> 2) & 7)][] = $key;
        }

        $orderCache = [];
        foreach (array_keys($counts) as $rgb) {
            if (isset($map[$rgb])) {
                continue;
            }
            $r = ($rgb >> 16) & 0xFF;
            $g = ($rgb >> 8) & 0xFF;
            $b = $rgb & 0xFF;
            $br = $r >> 3;
            $bg = $g >> 3;
            $bb = $b >> 3;
            $ownKey = ($br << 10) | ($bg << 5) | $bb;
            $best = -1;
            $bestDistance = -1;

            // Own bucket first: on a dense raster the nearest survivor
            // usually lives here, and the distance it sets arms every floor
            // test below. Its entries are index-ordered, so strict improvement
            // alone already keeps the lowest index among ties inside it.
            foreach ($buckets[$ownKey] ?? [] as [$idx, $pr, $pg, $pb]) {
                $dr = $r - $pr;
                $dg = $g - $pg;
                $db = $b - $pb;
                $distance = $dr * $dr + $dg * $dg + $db * $db;
                if ($bestDistance === -1 || $distance < $bestDistance) {
                    $bestDistance = $distance;
                    $best = $idx;
                }
            }

            $cr = $br >> 2;
            $cg = $bg >> 2;
            $cb = $bb >> 2;
            $cellKey = ($cr << 6) | ($cg << 3) | $cb;
            if (!isset($orderCache[$cellKey])) {
                $orderCache[$cellKey] = self::orderCells($cells, $cr, $cg, $cb);
            }
            foreach ($orderCache[$cellKey] as $key) {
                $ccr = ($key >> 6) & 7;
                $ccg = ($key >> 3) & 7;
                $ccb = $key & 7;
                $xr = $ccr - $cr;
                $xg = $ccg - $cg;
                $xb = $ccb - $cb;
                $ring = max(abs($xr), abs($xg), abs($xb));
                if ($ring > 0 && $bestDistance !== -1) {
                    // Cheapest color ANY cell in this ring or beyond could
                    // hold (a channel offset of d cells is never nearer than
                    // 32d - 31 levels). The list is ring-sorted, so nothing
                    // after this point can beat or tie the best.
                    $cap = 32 * $ring - 31;
                    if ($cap * $cap > $bestDistance) {
                        break;
                    }
                }
                $fr = $xr === 0 ? 0 : ($xr > 0 ? ($ccr << 5) - $r : $r - (($ccr << 5) + 31));
                $fg = $xg === 0 ? 0 : ($xg > 0 ? ($ccg << 5) - $g : $g - (($ccg << 5) + 31));
                $fb = $xb === 0 ? 0 : ($xb > 0 ? ($ccb << 5) - $b : $b - (($ccb << 5) + 31));
                $floor = $fr * $fr + $fg * $fg + $fb * $fb;
                if ($bestDistance !== -1 && $floor > $bestDistance) {
                    continue;
                }
                foreach ($cells[$key] as $bucketKey) {
                    if ($bucketKey === $ownKey) {
                        continue;
                    }
                    $bkr = ($bucketKey >> 10) & 0x1F;
                    $bkg = ($bucketKey >> 5) & 0x1F;
                    $bkb = $bucketKey & 0x1F;
                    // Same floor rule at bucket resolution, made exact for
                    // this query: the nearest level the bucket holds, given
                    // where the query sits inside its own bucket.
                    $gr = $bkr === $br ? 0 : ($bkr > $br ? ($bkr << 3) - $r : $r - (($bkr << 3) + 7));
                    $gg = $bkg === $bg ? 0 : ($bkg > $bg ? ($bkg << 3) - $g : $g - (($bkg << 3) + 7));
                    $gb = $bkb === $bb ? 0 : ($bkb > $bb ? ($bkb << 3) - $b : $b - (($bkb << 3) + 7));
                    $bucketFloor = $gr * $gr + $gg * $gg + $gb * $gb;
                    if ($bestDistance !== -1 && $bucketFloor > $bestDistance) {
                        continue;
                    }
                    foreach ($buckets[$bucketKey] as [$idx, $pr, $pg, $pb]) {
                        $dr = $r - $pr;
                        $dg = $g - $pg;
                        $db = $b - $pb;
                        $distance = $dr * $dr + $dg * $dg + $db * $db;
                        // The retired brute-force walk visited the palette in
                        // index order and kept strict improvements, so ties
                        // went to the lowest index; this walk visits cells and
                        // buckets, so the tie rule is explicit.
                        if ($bestDistance === -1
                            || $distance < $bestDistance
                            || ($distance === $bestDistance && $idx < $best)) {
                            $best = $idx;
                            $bestDistance = $distance;
                        }
                    }
                }
            }

            $map[$rgb] = $best;
        }

        return $map;
    }

    /**
     * The occupied coarse cells ordered by Chebyshev cell distance from the
     * query cell — a counting sort over the eight possible distances, so the
     * snap walk meets nearest cells first and can stop mid-list once the
     * cheapest color a farther ring could hold is beyond its best distance.
     * Cells within a ring keep the order their first palette entries were
     * inserted in, which is palette-index order.
     *
     * @param array<int, list<int>> $cells  cell key => 15-bit bucket keys
     *
     * @return list<int> occupied cell keys, nearest ring first
     */
    private static function orderCells(array $cells, int $cr, int $cg, int $cb): array
    {
        $rings = array_fill(0, 8, []);
        foreach (array_keys($cells) as $key) {
            $rings[max(abs((($key >> 6) & 7) - $cr), abs((($key >> 3) & 7) - $cg), abs(($key & 7) - $cb))][] = $key;
        }

        return array_merge(...$rings);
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
