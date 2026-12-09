<?php

declare(strict_types=1);

namespace SugarCraft\Image;

/**
 * Streaming inflate of one PNG image stream (the IDAT run, or one APNG
 * frame's fdAT run), cut into filtered scanlines as they arrive.
 *
 * The compressed payload is fed chunk by chunk, and each chunk is inflated
 * in {@see SLICE_BYTES} slices, so the output of one call is bounded by the
 * deflate expansion ratio (about 1032:1) of a slice, never by the whole
 * stream. Every complete scanline is handed to the row callback and dropped,
 * so the inflated image is never held at once: the decoder turns each row
 * into RGBA as it lands, and the validator only looks at the filter byte.
 *
 * The inflated size is held to exactly the size the geometry declares
 * (ISO 15948 §6.3: one filter byte plus the packed samples per scanline, per
 * Adam7 pass when interlaced). Output past it is refused as soon as it
 * appears, so a decompression bomb costs one slice of output at most. A
 * stream that ends short is refused by {@see finish()}, and a corrupt stream
 * (a bad deflate block or a failed Adler-32) by the inflate itself. Bytes
 * after the end of the zlib stream are ignored, as `gzuncompress()` and
 * libpng ignore them.
 *
 * Mirrors no upstream: SugarCraft's streaming PNG scanline reader, shared
 * by {@see PngPixels}, {@see ApngDecoder} and {@see PngVerifier}.
 *
 * @internal Shared PNG plumbing for PngPixels, ApngDecoder and PngVerifier.
 */
final class PngScanlineStream
{
    /**
     * Compressed bytes inflated per call. At the deflate ceiling of about
     * 1032:1 one slice yields about 1 MiB, the most one call can produce.
     */
    private const SLICE_BYTES = 1024;

    /** Adam7 passes: x start, y start, x step, y step (ISO 15948 §8.2). */
    private const ADAM7 = [
        [0, 0, 8, 8],
        [4, 0, 8, 8],
        [0, 4, 4, 8],
        [2, 0, 4, 4],
        [0, 2, 2, 4],
        [1, 0, 2, 2],
        [0, 1, 1, 2],
    ];

    private \InflateContext $inflate;

    private string $pending = '';

    private int $received = 0;

    private int $pass = 0;

    private int $row = 0;

    private bool $ended = false;

    private bool $fed = false;

    /**
     * @param list<array{int, int}> $passes  [rowBytes, rows] per non-empty pass
     * @param \Closure(int, string, int, int): void $onRow  filter byte, row
     *        bytes (empty unless $wantLines), pass index, row index in pass
     */
    private function __construct(
        private readonly array $passes,
        private readonly int $expected,
        private readonly \Closure $onRow,
        private readonly bool $wantLines,
    ) {
        $inflate = inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($inflate === false) {
            throw new \InvalidArgumentException(Lang::t('apng.inflate_failed'));
        }
        $this->inflate = $inflate;
    }

    /**
     * A stream for a $width × $height image at $bitsPerPixel.
     *
     * @param \Closure(int, string, int, int): void $onRow  called once per
     *        scanline with the filter byte, the filtered row bytes (an empty
     *        string when $wantLines is false), the pass and the row index
     * @throws \InvalidArgumentException when the inflated size would not fit in int
     */
    public static function open(int $width, int $height, int $bitsPerPixel, bool $interlaced, \Closure $onRow, bool $wantLines = true): self
    {
        $passes = self::passes($width, $height, $bitsPerPixel, $interlaced);

        return new self($passes, self::sizeOf($passes), $onRow, $wantLines);
    }

    /**
     * The exact inflated byte count a $width × $height image declares, filter
     * bytes included. Returns PHP_INT_MAX when the count would overflow int,
     * which every caller's byte ceiling then refuses.
     */
    public static function inflatedSize(int $width, int $height, int $bitsPerPixel, bool $interlaced): int
    {
        return self::sizeOf(self::passes($width, $height, $bitsPerPixel, $interlaced));
    }

    /**
     * Inflate one more piece of the compressed stream, handing every scanline
     * it completes to the row callback.
     *
     * @throws \InvalidArgumentException on a corrupt stream or output past the
     *                                   declared size; whatever the row
     *                                   callback throws propagates
     */
    public function feed(string $compressed): void
    {
        $this->feedRange($compressed, 0, strlen($compressed));
    }

    /**
     * {@see feed()} the $length bytes of $source at $offset, read a slice at a
     * time straight from $source. A chunk payload is fed this way from the
     * file bytes, so it is never copied whole: one slice is the most held.
     *
     * @throws \InvalidArgumentException as {@see feed()}
     */
    public function feedRange(string $source, int $offset, int $length): void
    {
        if ($length <= 0) {
            return;
        }
        $this->fed = true;
        $end = $offset + $length;

        for ($at = $offset; $at < $end && !$this->ended; $at += self::SLICE_BYTES) {
            $slice = $at === 0 && $length <= self::SLICE_BYTES && strlen($source) === $length
                ? $source
                : substr($source, $at, min(self::SLICE_BYTES, $end - $at));
            $out = @inflate_add($this->inflate, $slice, ZLIB_SYNC_FLUSH);
            unset($slice);
            if ($out === false) {
                throw new \InvalidArgumentException(Lang::t('apng.inflate_failed'));
            }
            if (inflate_get_status($this->inflate) === ZLIB_STREAM_END) {
                $this->ended = true;
            }
            if ($out === '') {
                continue;
            }

            $this->received += strlen($out);
            if ($this->received > $this->expected) {
                throw new \InvalidArgumentException(Lang::t('apng.bad_frame_length', [
                    'actual'   => $this->received,
                    'expected' => $this->expected,
                ]));
            }
            $this->pending = $this->pending === '' ? $out : $this->pending . $out;
            unset($out);
            $this->drain();
        }
    }

    /**
     * Close the stream: it must have carried data, reached the end of its zlib
     * stream, and inflated to exactly the declared size.
     *
     * @throws \InvalidArgumentException otherwise
     */
    public function finish(): void
    {
        if (!$this->fed) {
            throw new \InvalidArgumentException(Lang::t('apng.no_frame_data'));
        }
        if (!$this->ended) {
            throw new \InvalidArgumentException(Lang::t('apng.inflate_failed'));
        }
        if ($this->received !== $this->expected) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_frame_length', [
                'actual'   => $this->received,
                'expected' => $this->expected,
            ]));
        }
    }

    /** Hand every complete scanline in the pending output to the callback. */
    private function drain(): void
    {
        $pending = $this->pending;
        $available = strlen($pending);
        $pos = 0;
        $passCount = count($this->passes);

        while ($this->pass < $passCount) {
            [$rowBytes, $rows] = $this->passes[$this->pass];
            if ($available - $pos < $rowBytes + 1) {
                break;
            }
            $line = $this->wantLines ? substr($pending, $pos + 1, $rowBytes) : '';
            ($this->onRow)(ord($pending[$pos]), $line, $this->pass, $this->row);
            $pos += $rowBytes + 1;
            if (++$this->row === $rows) {
                $this->pass++;
                $this->row = 0;
            }
        }

        $this->pending = $pos === $available ? '' : ($pos === 0 ? $pending : substr($pending, $pos));
    }

    /**
     * @return list<array{int, int}>  [rowBytes, rows] for each non-empty pass
     */
    private static function passes(int $width, int $height, int $bitsPerPixel, bool $interlaced): array
    {
        if (!$interlaced) {
            return [[self::rowBytes($width, $bitsPerPixel), $height]];
        }

        $passes = [];
        foreach (self::ADAM7 as [$x0, $y0, $dx, $dy]) {
            $w = $width > $x0 ? intdiv($width - $x0 + $dx - 1, $dx) : 0;
            $h = $height > $y0 ? intdiv($height - $y0 + $dy - 1, $dy) : 0;
            if ($w > 0 && $h > 0) {
                $passes[] = [self::rowBytes($w, $bitsPerPixel), $h];
            }
        }

        return $passes;
    }

    /** Packed bytes of one scanline, without its filter byte. */
    private static function rowBytes(int $width, int $bitsPerPixel): int
    {
        if ($width > intdiv(PHP_INT_MAX - 7, max(1, $bitsPerPixel))) {
            return PHP_INT_MAX - 1;
        }

        return intdiv($width * $bitsPerPixel + 7, 8);
    }

    /** @param list<array{int, int}> $passes */
    private static function sizeOf(array $passes): int
    {
        $total = 0;
        foreach ($passes as [$rowBytes, $rows]) {
            if ($rowBytes >= PHP_INT_MAX - 1 || $rows > intdiv(PHP_INT_MAX - $total, $rowBytes + 1)) {
                return PHP_INT_MAX;
            }
            $total += $rows * ($rowBytes + 1);
        }

        return $total;
    }
}
