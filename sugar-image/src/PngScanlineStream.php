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

    /**
     * The lang key naming a signal-interrupted attach. One key for both the
     * throw sites ({@see abort()} teardown and the {@see PngVerifier} pump)
     * and for any consumer that matches the refusal by message, so the
     * interrupt reason survives the teardown whole.
     */
    public const VERIFY_MESSAGE = 'png.verify_interrupted';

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
     * Whether the attach was torn down mid-stream (see {@see abort()}). A
     * torn-down stream takes no more input and finishes only under the
     * interrupt message, so late bytes from a half-read response can never
     * resurrect a refused verify.
     */
    private bool $aborted = false;

    /** Sample bytes of the current scanline still to skip (no-lines mode). */
    private int $rowLeft = 0;

    /** Scanlines handed to the row callback so far. */
    private int $rows = 0;

    /**
     * Whether the row budget left an inflated scanline unhanded: the last
     * slice can reach the end of the zlib stream past the budget, so ending
     * is no sign that every row was seen.
     */
    private bool $cut = false;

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
        private readonly int $budget,
        private readonly int $rowBudget,
        private readonly bool $apngFrame,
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
     * When $wantLines is false the row bytes are skipped as they arrive and
     * never held, so a scanline wider than the inflate output costs no memory;
     * the callback then runs as soon as the row's filter byte lands.
     *
     * $budget caps the inflated bytes this stream will produce: once it is
     * reached the stream stops inflating, ignores further input, and reports
     * {@see exhausted()} instead of being {@see finish()}ed. It bounds the CPU
     * a verify spends on an image over its size ceilings. $rowBudget caps
     * the scanlines handed to the row callback the same way: a row costs a
     * PHP call however narrow it is, so the byte budget alone lets a
     * one-pixel-wide image run tens of millions of them.
     *
     * @param \Closure(int, string, int, int): void $onRow  called once per
     *        scanline with the filter byte, the filtered row bytes (an empty
     *        string when $wantLines is false), the pass and the row index
     * @param bool $apngFrame  the run is one APNG frame's fdAT data: its length
     *        refusal names the APNG key instead of the PNG IDAT one
     * @throws \InvalidArgumentException when the inflated size would not fit in int
     */
    public static function open(int $width, int $height, int $bitsPerPixel, bool $interlaced, \Closure $onRow, bool $wantLines = true, int $budget = PHP_INT_MAX, int $rowBudget = PHP_INT_MAX, bool $apngFrame = false): self
    {
        $passes = self::passes($width, $height, $bitsPerPixel, $interlaced);

        return new self($passes, self::sizeOf($passes), $onRow, $wantLines, $budget, $rowBudget, $apngFrame);
    }

    /**
     * The scanlines a $width × $height image declares, summed over the Adam7
     * passes when interlaced: how many times the row callback runs.
     */
    public static function scanlines(int $width, int $height, bool $interlaced): int
    {
        $rows = 0;
        foreach (self::passes($width, $height, 8, $interlaced) as [, $count]) {
            $rows += $count;
        }

        return $rows;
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
     * Tear the attach down: the bytes still coming in no longer matter,
     * because a signal asked for this decode to stop. The refusal the caller
     * raises (and any later {@see finish()}) carries the preserved
     * {@see VERIFY_MESSAGE} reason, never a laundered generic stream error,
     * and {@see feed()} / {@see feedRange()} after an abort hand over
     * nothing — a half-read stream cannot resume under a dead reason.
     */
    public function abort(): void
    {
        $this->aborted = true;
        $this->pending = '';
    }

    /** Whether {@see abort()} has torn this attach down. */
    public function aborted(): bool
    {
        return $this->aborted;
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
        // A torn-down attach swallows input: the decision to stop already
        // happened, and re-accepting bytes would let a late slice flip the
        // interrupt refusal into some other verdict.
        if ($this->aborted || $length <= 0) {
            return;
        }
        $this->fed = true;
        $end = $offset + $length;

        for ($at = $offset; $at < $end && !$this->ended && $this->received < $this->budget && $this->rows < $this->rowBudget; $at += self::SLICE_BYTES) {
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
                throw $this->badLength();
            }
            if (!$this->wantLines) {
                $this->skim($out);
                continue;
            }
            $this->pending = $this->pending === '' ? $out : $this->pending . $out;
            unset($out);
            $this->drain();
        }
    }

    /** Inflated bytes produced so far. */
    public function inflated(): int
    {
        return $this->received;
    }

    /** Scanlines handed to the row callback so far. */
    public function rows(): int
    {
        return $this->rows;
    }

    /**
     * Whether the byte or row budget ran out before the stream was read
     * whole: the rest of the input was not inflated, or a scanline was not
     * handed over, so the stream is neither known good nor bad and must not
     * be {@see finish()}ed.
     */
    public function exhausted(): bool
    {
        return $this->cut || (!$this->ended && ($this->received >= $this->budget || $this->rows >= $this->rowBudget));
    }

    /**
     * Close the stream: it must have carried data, reached the end of its zlib
     * stream, and inflated to exactly the declared size.
     *
     * @throws \InvalidArgumentException otherwise
     */
    public function finish(): void
    {
        // The interrupt verdict is preserved here even when every byte
        // landed: a caller that saw the signal and tore the attach down
        // must still hear "interrupted", not a post-hoc success-shaped walk
        // of whatever managed to inflate.
        if ($this->aborted) {
            throw new PngVerifyInterrupted(Lang::t(self::VERIFY_MESSAGE));
        }
        if (!$this->fed) {
            throw new \InvalidArgumentException(Lang::t('apng.no_frame_data'));
        }
        if (!$this->ended) {
            throw new \InvalidArgumentException(Lang::t('apng.inflate_failed'));
        }
        if ($this->received !== $this->expected) {
            throw $this->badLength();
        }
    }

    /**
     * The refusal for an inflated run whose size does not match the image it
     * carries: the IDAT run reports the PNG key, an APNG frame's fdAT run the
     * APNG one.
     */
    private function badLength(): \InvalidArgumentException
    {
        return new \InvalidArgumentException(Lang::t($this->apngFrame ? 'apng.bad_frame_length' : 'png.bad_idat_length', [
            'actual'   => $this->received,
            'expected' => $this->expected,
        ]));
    }

    /**
     * Hand each scanline's filter byte in $out to the callback and skip its
     * sample bytes, holding nothing between calls but the count still to skip.
     * Every pass has rows of at least one byte, so a zero count always means
     * the next byte is a filter byte.
     */
    private function skim(string $out): void
    {
        $available = strlen($out);
        $pos = 0;
        $passCount = count($this->passes);

        while ($pos < $available && $this->pass < $passCount) {
            if ($this->rowLeft === 0) {
                if ($this->rows >= $this->rowBudget) {
                    $this->cut = true;

                    return;
                }
                $this->rows++;
                ($this->onRow)(ord($out[$pos]), '', $this->pass, $this->row);
                $this->rowLeft = $this->passes[$this->pass][0];
                $pos++;
                continue;
            }
            $take = min($this->rowLeft, $available - $pos);
            $this->rowLeft -= $take;
            $pos += $take;
            if ($this->rowLeft === 0 && ++$this->row === $this->passes[$this->pass][1]) {
                $this->pass++;
                $this->row = 0;
            }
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
            if ($this->rows >= $this->rowBudget) {
                $this->cut = true;
                break;
            }
            $this->rows++;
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
