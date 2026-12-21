<?php

declare(strict_types=1);

namespace SugarCraft\Image;

use SugarCraft\Image\Codec\RawRgba;

/**
 * Pure-PHP PNG pixel decoder for still images, with no GD quantisation.
 *
 * GD's `imagecreatefromstring()` reads 8-bit alpha down to 7 bits, so a pixel at
 * alpha 254 comes back fully opaque. Callers that classify transparency (mask
 * ingest) need the stored samples, so this decoder walks the PNG container by
 * hand and returns straight-alpha RGBA8.
 *
 * Scope matches {@see ApngDecoder}: bit depth 8, non-interlaced, colour types
 * 0 (gray), 2 (RGB), 3 (palette), 4 (gray+alpha) and 6 (RGBA). Anything else —
 * 16-bit, interlaced, a malformed or CRC-failing stream, a palette index past
 * PLTE — yields null so the caller can fall back to GD, which handles those
 * shapes. The chunk walk, the streamed inflate ({@see PngScanlineStream}),
 * the scanline unfilter and the color expansion are shared with
 * ApngDecoder's frame path rather than kept as a second copy, and
 * {@see verify()} checks a whole stream through the same walk and inflate
 * without building pixels.
 *
 * Mirrors no upstream — SugarCraft addition. The container law is the
 * PNG spec (ISO/IEC 15948) walked by hand; neither chafa nor x/mosaic
 * ships a pure-PHP pixel decoder to mirror.
 */
final class PngPixels
{
    /** PNG signature — the fixed 8 bytes every PNG stream opens with. */
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    /**
     * The only chunks {@see chunks()} yields with a `data` copy, each mapped
     * to the largest payload a valid stream gives it: the headers a reader
     * parses (IHDR, PLTE, tRNS, acTL, fcTL). One past its maximum is malformed
     * and is not copied either, so its reader sees an empty `data` beside the
     * real `length` and refuses it. Every other chunk, the image data and any
     * ancillary chunk alike, is CRC-checked a slice at a time and yielded by
     * offset only, so a large chunk is never copied whole.
     *
     * @internal
     */
    public const COPIED_CHUNKS = ['IHDR' => 13, 'PLTE' => 768, 'tRNS' => 256, 'acTL' => 8, 'fcTL' => 26];

    /**
     * The largest tRNS payload each color type allows (ISO 15948 §11.3.2.1):
     * one alpha per palette entry, one 16-bit gray sample, or one 16-bit RGB
     * triple. Gray+alpha and RGBA carry their own alpha and take no tRNS.
     */
    private const TRNS_MAX_BYTES = [0 => 2, 2 => 6, 3 => 256, 4 => 0, 6 => 0];

    /** Bytes of a streamed chunk hashed per CRC update. */
    private const CRC_SLICE_BYTES = 65536;

    /** Colour type → samples per pixel (valid only for bit depth 8). */
    private const CHANNELS = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];

    /**
     * Largest image {@see decode()} accepts by default. Tied to the
     * {@see ImageSource} admission cap, so a still PNG the loader admits is also
     * decodable here.
     */
    public const MAX_PIXELS = ImageSource::MAX_PIXELS;

    /**
     * Byte ceiling for {@see decode()}, applied to both the inflated scanlines
     * (`height × (width × channels + 1)`, filter bytes included) and the RGBA8
     * buffer decoded from them (`width × height × 4`). The RGBA buffer is what
     * binds for gray, gray+alpha and palette images, which expand on output, so
     * a 5000² gray still is declined rather than exhausting memory_limit. The
     * value is the former MaskIngest::MAX_IDAT_RAW_BYTES: gray, gray+alpha and
     * palette up to 4096², RGBA up to 4095², and a 4096² RGBA frame declined.
     */
    public const MAX_RAW_BYTES = 67_108_864;

    /** Hard ceiling on each dimension, matching {@see ApngDecoder}. */
    private const HARD_MAX_DIM = 16384;

    /**
     * Working memory a decode needs beside its output: one inflate slice can
     * expand about 1032-fold to a MiB of scanlines, joined to the partial
     * row before it (both live while the join is built), plus the row
     * strings, and the engine maps memory in 2 MiB chunks.
     */
    private const DECODE_HEADROOM_BYTES = 8 * 1024 * 1024;

    private function __construct() {}

    /**
     * Decode the base image of a PNG stream to straight-alpha RGBA8.
     *
     * For an APNG this is the default (IDAT) image, which is what a non-animated
     * viewer shows. Returns null, never throws, for anything this decoder does
     * not handle: a non-PNG prefix, a malformed or CRC-failing chunk stream, an
     * unsupported shape, a declared size over $maxPixels or over
     * {@see MAX_RAW_BYTES}, an RGBA output that would not fit under
     * memory_limit beside what the process already holds (see
     * {@see fitsMemoryLimit()}), or a palette index past PLTE.
     *
     * Returns a {@see RawRgba} (width, height and buffer) rather than a bare
     * buffer, because every caller needs the geometry with the bytes.
     *
     * Cost: the unfilter and RGBA expansion are per-byte PHP on the calling
     * thread and scale linearly with the pixel count. Measured on PHP 8.3.6, a
     * 1000×1000 RGBA still took about 3.4 s and a 2000×2000 about 14 s, so the
     * largest admissible RGBA still (4095², under the 64 MiB scanline cap) runs
     * for tens of seconds. Call this off the event loop, or pass a lower
     * $maxPixels, when the bytes come from an untrusted user.
     *
     * Memory: the image data is inflated in slices read straight from $bytes
     * and each scanline becomes RGBA as it lands, so the decode allocates the
     * RGBA output plus one inflate slice; no IDAT payload, however large the
     * chunk, and no inflated scanline buffer is ever copied whole. The caller's
     * $bytes stay resident throughout, so the process peak is the file plus the
     * output: a 61 MiB incompressible RGBA file beside its 61 MiB of RGBA comes
     * to more than a 128M memory_limit. That is checked before the inflate, and an output
     * the limit cannot hold beside what is already allocated declines the
     * file instead of ending in a memory_limit fatal. The check reserves twice
     * the output, because appending a row may move the growing buffer and
     * briefly hold both copies, plus the working headroom of the inflate. A PLTE or tRNS after the
     * image data declines the file.
     *
     * @param int $maxPixels Largest width×height accepted. A non-positive value
     *                       declines every image.
     * @param ?string $refusal Out-parameter naming why the stream was declined
     *                         when null comes back: the header and chunk-order
     *                         declines name themselves, a stream refused
     *                         mid-walk carries the typed refusal's own message.
     *                         Reset to null on every entry, so a decoded file
     *                         leaves it empty.
     */
    public static function decode(string $bytes, int $maxPixels = self::MAX_PIXELS, ?string &$refusal = null): ?RawRgba
    {
        $refusal = null;
        if (strlen($bytes) < 8 || substr($bytes, 0, 8) !== self::SIGNATURE) {
            $refusal = 'not a PNG stream';
            return null;
        }

        try {
            // One pass over the chunks, keeping only what is read back: IHDR, the
            // first PLTE and tRNS, and the RGBA rows. Each IDAT payload is
            // inflated from its offsets in $bytes as it is reached and each
            // scanline is turned into RGBA as it lands, so no IDAT payload and
            // no inflated scanline buffer is ever copied whole: the decode adds
            // the RGBA output plus one inflate slice to the caller's bytes.
            $ihdr = null;
            $plte = null;
            $trns = null;
            $stream = null;
            $rgba = '';
            foreach (self::chunks($bytes, 8) as $chunk) {
                $type = $chunk['type'];
                if ($ihdr === null) {
                    if ($type !== 'IHDR') {
                        $refusal = 'IHDR must be the first chunk';
                        return null;
                    }
                    $ihdr = self::parseIhdr($chunk['data']);
                    if (!self::fitsCaps($ihdr[0], $ihdr[1], $ihdr[2], $maxPixels)) {
                        $refusal = 'declared size over the decode ceilings';
                        return null;
                    }
                    // Twice the output: each `$rgba .= $row` below may move the
                    // growing string, holding the old copy beside the new one.
                    if (!self::fitsMemoryLimit(2 * $ihdr[0] * $ihdr[1] * 4)) {
                        $refusal = 'RGBA output would not fit under memory_limit';
                        return null;
                    }

                    continue;
                }

                if ($type === 'IDAT') {
                    if ($stream === null) {
                        [$width, $height, $channels, $colorType] = $ihdr;
                        $palette = $plte === null ? [] : self::parsePalette([$plte]);
                        $alpha = $trns === null ? [] : self::parseTrns([$trns], $colorType);
                        if ($colorType === 3 && $palette === []) {
                            $refusal = 'colour type 3 without a PLTE chunk';
                            return null;
                        }
                        $stream = self::rgbaRowStream(
                            $width,
                            $height,
                            $channels,
                            $colorType,
                            $palette,
                            $alpha,
                            static function (string $row) use (&$rgba): void {
                                $rgba .= $row;
                            },
                        );
                    }
                    $stream->feedRange($bytes, $chunk['start'], $chunk['length']);
                } elseif ($type === 'PLTE' || $type === 'tRNS') {
                    // PNG places both before the image data (ISO 15948 §5.6). One
                    // after it cannot recolor rows already decoded, so the file
                    // is declined rather than decoded with half its palette.
                    if ($stream !== null) {
                        $refusal = 'PLTE or tRNS chunk after the image data';
                        return null;
                    }
                    if ($type === 'PLTE') {
                        $plte ??= $chunk;
                    } else {
                        $trns ??= $chunk;
                    }
                }
            }

            if ($ihdr === null || $stream === null) {
                $refusal = 'no image data (IDAT) in the stream';
                return null;
            }
            $stream->finish();

            return RawRgba::new($ihdr[0], $ihdr[1], $rgba);
        } catch (\InvalidArgumentException $e) {
            // The typed refusals of the walk — bad IHDR, bad PLTE or tRNS, CRC
            // failure, palette index past PLTE — keep their reason instead of
            // collapsing into the same anonymous null as the absent-chunk
            // declines above.
            $refusal = $e->getMessage();
            return null;
        }
    }

    /**
     * Check a PNG stream end to end without building any pixels.
     *
     * Walks every chunk and checks its CRC; requires IHDR first, a PLTE where
     * the color type needs one, one unbroken run of IDAT and a closing IEND;
     * refuses an unknown critical chunk; inflates the image data and checks
     * that it comes to exactly the size the IHDR geometry declares, with a
     * valid filter byte on every scanline. For an APNG (an acTL before the
     * image data) the fcTL and fdAT sequence numbers, each frame's region and
     * inflated size, and the declared frame count are checked too.
     *
     * Every bit depth, color type and Adam7 interlace the PNG standard allows
     * is accepted, so a file {@see decode()} declines can still verify.
     *
     * Bounded: the declared pixel count is held to $maxPixels (per frame, and
     * across an APNG's frames as {@see ApngDecoder::decode()} holds it) and
     * the inflated size of all its image streams together to
     * {@see MAX_RAW_BYTES}, so an APNG whose frames are each in bounds but
     * together inflate past it is over the ceiling too. A PNG over
     * those ceilings is still walked whole (every chunk CRC, the chunk order,
     * the closing IEND), and the ceilings are a CPU budget, not a reason to
     * skip the check. While its pixel count is within a positive $maxPixels
     * and its scanline count (summed over the Adam7 passes and an APNG's
     * frames) within {@see PngVerifier::MAX_SCANLINES}, its image data is
     * inflated to the end even past {@see MAX_RAW_BYTES}, because the pixel
     * ceiling bounds the bytes of that work and the scanline ceiling its
     * per-row calls, so a truncated or corrupt large PNG is refused like a
     * small one. Only past the pixel, scanline or frame ceiling, or past the
     * byte one with the pixel ceiling lifted, is the image data inflated up
     * to {@see MAX_RAW_BYTES} and {@see PngVerifier::MAX_SCANLINES} rows in
     * all and no further, so damage past that point is not seen. The
     * inflate is streamed from the file bytes and no RGBA is built, so a
     * verify holds one inflate slice at a time (and one header chunk),
     * whatever the image size. The RGBA ceiling of {@see decode()} does not
     * apply, because nothing here is expanded to RGBA.
     *
     * Not checked: palette indexes past PLTE and the content of ancillary
     * chunks, which the standard leaves to the decoder.
     *
     * @param int $maxPixels Largest width×height accepted; a non-positive
     *                       value lifts the pixel ceiling, never the byte one.
     * @throws ImageTooLargeException when the walk found no defect but the
     *                                headers declare more than the pixel,
     *                                byte, scanline or frame ceiling: no
     *                                damage was found, though past the pixel,
     *                                scanline or frame ceiling the image data
     *                                beyond the budget
     *                                was not inflated, and then its
     *                                bodyChecked is false
     * @throws \InvalidArgumentException naming the first defect found
     */
    public static function verify(string $bytes, int $maxPixels = self::MAX_PIXELS): void
    {
        PngVerifier::verify($bytes, $maxPixels);
    }

    /**
     * {@see verify()} a PNG read from a seekable stream, from its start, with
     * the same checks, ceilings and exceptions. Only one slice of the file is
     * held at a time, so a file too large to read into memory is still
     * checked; each chunk is read twice, once for its CRC and once for its
     * image data. With $interrupted given, the probe and the process's own
     * signal handlers are consulted between image-data slices, and a signal
     * that arrives mid-attach refuses the verify at the next slice boundary
     * ({@see PngVerifyInterrupted}) instead of letting the decode run to the
     * end of the stream in silence.
     *
     * @param resource $handle a seekable stream; left at an unspecified position
     * @param int $maxPixels as {@see verify()}
     * @param \Closure|null $interrupted consulted between slices; true refuses the verify
     * @throws ImageTooLargeException as {@see verify()}
     * @throws \InvalidArgumentException naming the first defect found
     * @throws PngVerifyInterrupted when a signal stopped the attach
     */
    public static function verifyStream($handle, int $maxPixels = self::MAX_PIXELS, ?\Closure $interrupted = null): void
    {
        PngVerifier::verifyStream($handle, $maxPixels, $interrupted);
    }

    // ─── Shared primitives (also driven by ApngDecoder and PngVerifier) ─────

    /**
     * Walk length-prefixed PNG chunks, verifying each CRC, one chunk at a time
     * so a caller that keeps only part of the stream never holds the whole
     * chunk list. `start` and `length` locate the chunk's data in $bytes. The
     * walk stops after IEND, or at the end of the bytes when there is none.
     *
     * Only the header chunks a reader parses ({@see COPIED_CHUNKS}) carry their
     * `data`, and only within their spec maximum: past it a header chunk is
     * streamed like the rest and yields an empty `data`. Every other chunk,
     * the image data (IDAT, fdAT) and any ancillary chunk, is yielded with an
     * empty `data`: its payload is CRC-checked a
     * slice at a time and read back from $bytes by `start` and `length`
     * ({@see PngScanlineStream::feedRange()}), so a PNG whose image data or
     * ancillary chunk is one large chunk is never copied whole.
     *
     * @return \Generator<int, array{type: string, data: string, start: int, length: int}>
     * @throws \InvalidArgumentException  on a truncated stream or a bad CRC
     * @internal Shared PNG container primitive (see {@see PngPixels}).
     */
    public static function chunks(string $bytes, int $offset): \Generator
    {
        $len = strlen($bytes);

        while ($offset < $len) {
            // Each chunk: 4-byte length, 4-byte type, `length` data, 4-byte CRC.
            if ($offset + 8 > $len) {
                throw new \InvalidArgumentException(Lang::t('apng.truncated'));
            }
            $un = unpack('N', substr($bytes, $offset, 4));
            $dataLen = $un === false ? 0 : $un[1];
            $type = substr($bytes, $offset + 4, 4);

            // A PNG chunk type is exactly four ASCII letters (ISO 15948 §5.3). The
            // CRC-failure message below interpolates the type, and this is a TUI
            // library whose product is terminal bytes — never let raw attacker
            // bytes reach an exception string. Reject anything else up front.
            if (preg_match('/^[A-Za-z]{4}$/', $type) !== 1) {
                throw new \InvalidArgumentException(Lang::t('apng.bad_chunk_type', ['type' => bin2hex($type)]));
            }

            $dataStart = $offset + 8;
            $crcStart  = $dataStart + $dataLen;
            if ($crcStart + 4 > $len) {
                throw new \InvalidArgumentException(Lang::t('apng.truncated'));
            }

            $streamed = !isset(self::COPIED_CHUNKS[$type]) || $dataLen > self::COPIED_CHUNKS[$type];
            $data = $streamed ? '' : substr($bytes, $dataStart, $dataLen);
            $crcUn = unpack('N', substr($bytes, $crcStart, 4));
            $storedCrc = $crcUn === false ? 0 : $crcUn[1];
            // Hashed in pieces, never over `$type . $data`: the join would copy
            // a multi-megabyte payload, and a streamed chunk is hashed a slice
            // at a time so it is not copied at all.
            $crc = hash_init('crc32b');
            hash_update($crc, $type);
            if ($streamed) {
                for ($at = $dataStart; $at < $crcStart; $at += self::CRC_SLICE_BYTES) {
                    hash_update($crc, substr($bytes, $at, min(self::CRC_SLICE_BYTES, $crcStart - $at)));
                }
            } else {
                hash_update($crc, $data);
            }
            if ($storedCrc !== (int) hexdec(hash_final($crc))) {
                throw new \InvalidArgumentException(Lang::t('apng.bad_chunk_crc', ['type' => $type]));
            }

            yield ['type' => $type, 'data' => $data, 'start' => $dataStart, 'length' => $dataLen];
            unset($data);

            if ($type === 'IEND') {
                return;
            }
            $offset = $crcStart + 4;
        }
    }

    /**
     * @param string $data IHDR chunk payload.
     * @return array{int,int,int,int}  [width, height, channels, colorType]
     * @internal Shared PNG container primitive (see {@see PngPixels}).
     */
    public static function parseIhdr(string $data): array
    {
        if (strlen($data) < 13) {
            throw new \InvalidArgumentException(Lang::t('apng.no_ihdr'));
        }
        $u = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccomp/Cfilter/Cinterlace', $data);
        if ($u === false) {
            throw new \InvalidArgumentException(Lang::t('apng.no_ihdr'));
        }

        if ($u['depth'] !== 8) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_bit_depth', ['depth' => $u['depth']]));
        }
        if ($u['interlace'] !== 0) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_interlace'));
        }
        // Only deflate/inflate compression (0) and adaptive filtering (0) exist;
        // any other value is a future/invalid revision we must not guess at.
        if ($u['comp'] !== 0 || $u['filter'] !== 0) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_method'));
        }
        if (!isset(self::CHANNELS[$u['color']])) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_color_type', ['type' => $u['color']]));
        }

        return [(int) $u['width'], (int) $u['height'], self::CHANNELS[$u['color']], (int) $u['color']];
    }

    /**
     * @param list<array{type: string, data: string, length?: int}> $chunks
     * @return list<int>  flat RGB triples (0..255) from PLTE
     * @internal Shared PNG container primitive (see {@see PngPixels}).
     */
    public static function parsePalette(array $chunks): array
    {
        foreach ($chunks as $c) {
            if ($c['type'] === 'PLTE') {
                // PLTE is a sequence of whole RGB triples, 1..256 of them. A torn
                // length is corruption — refuse rather than read a split entry.
                // The declared length is checked, not the copy: {@see chunks()}
                // never copies one past the maximum.
                $length = $c['length'] ?? strlen($c['data']);
                if ($length % 3 !== 0 || $length > 768) {
                    throw new \InvalidArgumentException(Lang::t('apng.bad_plte', ['bytes' => $length]));
                }

                return array_values(unpack('C*', $c['data']) ?: []);
            }
        }

        return [];
    }

    /**
     * A tRNS longer than its color type allows is refused before it is
     * unpacked: the payload becomes one PHP int per byte, so an unbounded one
     * would cost about sixteen times its size. Gray+alpha and RGBA carry
     * their own alpha, so a tRNS beside them is ignored, as libpng ignores it.
     *
     * @param list<array{type: string, data: string, length?: int}> $chunks
     * @return list<int>  per-index alpha (0..255) from tRNS, empty when absent
     * @throws \InvalidArgumentException on a tRNS past its color type's maximum
     * @internal Shared PNG container primitive (see {@see PngPixels}).
     */
    public static function parseTrns(array $chunks, int $colorType): array
    {
        foreach ($chunks as $c) {
            if ($c['type'] === 'tRNS') {
                $max = self::TRNS_MAX_BYTES[$colorType] ?? 0;
                if ($max === 0) {
                    return [];
                }
                $length = $c['length'] ?? strlen($c['data']);
                if ($length > $max) {
                    throw new \InvalidArgumentException(Lang::t('apng.bad_trns', ['bytes' => $length, 'type' => $colorType]));
                }

                return array_values(unpack('C*', $c['data']) ?: []);
            }
        }

        return [];
    }


    /**
     * A streaming decoder for one 8-bit non-interlaced image stream: each
     * scanline is unfiltered and expanded to RGBA (fw×4 bytes) as it is
     * inflated, and handed to $onRow with its row index. Colour type 3
     * (palette) is expanded using PLTE + tRNS; every other supported type maps
     * channels directly. Feed it the compressed payload, then finish() it.
     *
     * @param list<int> $palette
     * @param list<int> $trns
     * @param \Closure(string, int): void $onRow  RGBA row, row index
     * @internal Shared PNG container primitive (see {@see PngPixels}).
     *
     * @param bool $apngFrame  the run is one APNG frame's fdAT data (this only
     *                         changes which key the length refusal reports)
     */
    public static function rgbaRowStream(int $fw, int $fh, int $channels, int $colorType, array $palette, array $trns, \Closure $onRow, bool $apngFrame = false): PngScanlineStream
    {
        // bytes-per-pixel for the filter reference (>=1; whole pixels for depth 8).
        $bpp = max(1, $channels);
        $prev = str_repeat("\0", $fw * $channels);
        // PLTE and tRNS are fixed for the stream, so the palette branch's
        // chr(index) to 4-byte map is built once here and every row expands
        // with one strtr; appending per pixel rebuilt the row string on every
        // iteration (measured 13x over 1M palette pixels).
        $paletteLut = $colorType === 3 ? self::paletteLut($palette, $trns) : null;

        return PngScanlineStream::open(
            $fw,
            $fh,
            $channels * 8,
            false,
            static function (int $filterType, string $line, int $pass, int $row) use (&$prev, $bpp, $channels, $colorType, $fw, $palette, $trns, $paletteLut, $onRow): void {
                $cur = self::unfilterLine($line, $prev, $filterType, $bpp);
                $onRow(self::expandRowToRgba($cur, $channels, $colorType, $fw, $palette, $trns, $paletteLut), $row);
                $prev = $cur;
            },
            apngFrame: $apngFrame,
        );
    }

    /**
     * Whether $bytes more can be allocated under memory_limit beside what the
     * process already holds, the caller's file bytes included.
     *
     * {@see MAX_RAW_BYTES} bounds the output alone, but the file it is decoded
     * from stays resident beside it, so a large incompressible file plus its
     * output can pass memory_limit while each is under the ceiling. Running
     * out there is a fatal no caller can catch, so the decoders ask first and
     * decline. The engine charges large allocations against the memory it has
     * mapped, which is memory_get_usage(true), and that is what is compared,
     * with {@see DECODE_HEADROOM_BYTES} on top for the inflate slices and
     * rows the decode allocates beside $bytes. An unlimited memory_limit (-1)
     * admits everything.
     *
     * @internal Shared by {@see decode()} and {@see ApngDecoder}.
     */
    public static function fitsMemoryLimit(int $bytes): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || memory_get_usage(true) + $bytes + self::DECODE_HEADROOM_BYTES <= $limit;
    }

    /**
     * Whether an 8-bit $width × $height image with $channels samples per
     * pixel fits the decode ceilings: dimensions, $maxPixels, the scanline
     * bytes and the RGBA output.
     */
    private static function fitsCaps(int $width, int $height, int $channels, int $maxPixels): bool
    {
        if ($width < 1 || $height < 1 || $width > self::HARD_MAX_DIM || $height > self::HARD_MAX_DIM) {
            return false;
        }
        // Dimensions are bounded above, so the products cannot overflow int.
        if ($width * $height > $maxPixels) {
            return false;
        }
        // Gate on the scanline bytes the inflate would produce, for every colour
        // type. A pixel count alone would admit a 4096² RGBA frame (64 MiB of
        // samples plus filter bytes) that the raw budget declines.
        if ($height * ($width * $channels + 1) > self::MAX_RAW_BYTES) {
            return false;
        }

        // The RGBA8 output is 4 bytes per pixel whatever the source channels, so
        // gray, gray+alpha and palette images expand past their scanlines. Gate
        // on it before the inflate, or a large gray still exhausts memory_limit,
        // a fatal that the catch in decode() cannot intercept.
        return $width * $height * 4 <= self::MAX_RAW_BYTES;
    }

    /**
     * Reverse the five PNG scanline filters for one row.
     *
     * @param string $line raw filtered bytes for the row (length stride)
     * @param string $prev reconstructed bytes of the row above (length stride)
     * @return string reconstructed row bytes
     */
    private static function unfilterLine(string $line, string $prev, int $filterType, int $bpp): string
    {
        // Filter 0 (None) stores the samples as they are.
        if ($filterType === 0) {
            return $line;
        }
        $stride = strlen($line);
        $cur = str_repeat("\0", $stride);

        for ($i = 0; $i < $stride; $i++) {
            $rawByte = ord($line[$i]);
            $left = $i >= $bpp ? ord($cur[$i - $bpp]) : 0;
            $up = ord($prev[$i]);
            $upLeft = $i >= $bpp ? ord($prev[$i - $bpp]) : 0;

            $recon = match ($filterType) {
                0       => $rawByte,
                1       => $rawByte + $left,
                2       => $rawByte + $up,
                3       => $rawByte + intdiv($left + $up, 2),
                4       => $rawByte + self::paeth($left, $up, $upLeft),
                default => throw new \InvalidArgumentException(Lang::t('apng.unsupported_filter', ['type' => $filterType])),
            };
            $cur[$i] = chr($recon & 0xFF);
        }

        return $cur;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }

        return $pb <= $pc ? $b : $c;
    }

    /**
     * Colour-type-specific row expansion (palette vs non-palette), invoked from
     * {@see rgbaRowStream()} where the palette is in scope.
     *
     * @param list<int> $palette
     * @param list<int> $trns
     * @param array{array<string,string>, string}|null $lut the stream's palette
     *        expansion map and defined-index byte set from {@see paletteLut()};
     *        colour type 3 always receives one
     */
    private static function expandRowToRgba(string $row, int $channels, int $colorType, int $fw, array $palette, array $trns, ?array $lut): string
    {
        if ($colorType === 3) {
            [$map, $allowed] = $lut;
            // An index past the palette is a fatal spec violation — fail loud
            // rather than paint opaque black and hide the corruption. The gate
            // runs before the strtr, so the first offending index is the one
            // named, exactly as the per-pixel walk named it.
            $bad = strspn($row, $allowed);
            if ($bad !== strlen($row)) {
                throw new \InvalidArgumentException(Lang::t('apng.palette_index_out_of_range', [
                    'index' => ord($row[$bad]),
                    'size'  => intdiv(count($palette), 3),
                ]));
            }

            return strtr($row, $map);
        }

        $key = self::trnsColourKey($colorType, $trns);
        if ($channels === 4 && $key === null) {
            return substr($row, 0, $fw * 4);
        }

        // Filled as a byte list and packed once: appending per pixel to a
        // string rebuilds it on every iteration.
        $out = [];
        for ($x = 0; $x < $fw; $x++) {
            $base = $x * $channels;
            switch ($channels) {
                case 4:
                    $r = ord($row[$base]);
                    $g = ord($row[$base + 1]);
                    $b = ord($row[$base + 2]);
                    $a = ord($row[$base + 3]);
                    break;
                case 3:
                    $r = ord($row[$base]);
                    $g = ord($row[$base + 1]);
                    $b = ord($row[$base + 2]);
                    $a = 255;
                    break;
                case 2:
                    $r = $g = $b = ord($row[$base]);
                    $a = ord($row[$base + 1]);
                    break;
                case 1:
                    $r = $g = $b = ord($row[$base]);
                    $a = 255;
                    break;
                default:
                    throw new \InvalidArgumentException(Lang::t('apng.unsupported_color_type', ['type' => $channels]));
            }
            // A tRNS key marks exact colour matches fully transparent; the key is
            // compared on the stored samples, before any alpha is applied.
            if ($key !== null && $r === $key[0] && $g === $key[1] && $b === $key[2]) {
                $a = 0;
            }
            $out[] = $r;
            $out[] = $g;
            $out[] = $b;
            $out[] = $a;
        }

        return pack('C*', ...$out);
    }

    /**
     * The palette branch's expansion map, built once per stream: every index
     * PLTE defines as a single-byte {@see strtr()} key beside the 4 RGBA bytes
     * it stands for, with the byte set of defined indexes for the
     * out-of-range gate. A tRNS shorter than the palette is legal: absent
     * entries are opaque.
     *
     * @param list<int> $palette
     * @param list<int> $trns
     * @return array{array<string,string>, string}
     */
    private static function paletteLut(array $palette, array $trns): array
    {
        $map = [];
        $allowed = '';
        $size = intdiv(count($palette), 3);
        for ($idx = 0; $idx < $size; $idx++) {
            $map[chr($idx)] = chr($palette[$idx * 3]) . chr($palette[$idx * 3 + 1]) . chr($palette[$idx * 3 + 2]) . chr($trns[$idx] ?? 255);
            $allowed .= chr($idx);
        }

        return [$map, $allowed];
    }

    /**
     * The tRNS colour key for a gray (type 0) or RGB (type 2) image, as the
     * 8-bit sample triple it matches; null when there is no usable key.
     *
     * tRNS holds 16-bit big-endian samples. An 8-bit image can only match a key
     * whose high byte is zero, so any other key matches nothing.
     *
     * @param list<int> $trns  the tRNS payload, unpacked as bytes
     * @return array{int,int,int}|null
     */
    private static function trnsColourKey(int $colorType, array $trns): ?array
    {
        if ($colorType === 0 && count($trns) === 2 && $trns[0] === 0) {
            return [$trns[1], $trns[1], $trns[1]];
        }
        if ($colorType === 2 && count($trns) === 6 && $trns[0] === 0 && $trns[2] === 0 && $trns[4] === 0) {
            return [$trns[1], $trns[3], $trns[5]];
        }

        return null;
    }
}
