<?php

declare(strict_types=1);

namespace SugarCraft\Image;

/**
 * The whole-stream PNG check behind {@see PngPixels::verify()}.
 *
 * One pass over the chunks with a small state machine: chunk order (IHDR
 * first, PLTE before the image data, one unbroken IDAT run, IEND last),
 * the IHDR fields against ISO 15948 §11.2.2, and every image stream inflated
 * through {@see PngScanlineStream} to exactly its declared size with a filter
 * byte of 0..4 on each scanline. An APNG (acTL before the image data, per the
 * APNG specification) also gets its sequence numbers, frame regions, frame
 * streams and declared frame count checked.
 *
 * The size ceilings (pixels, inflated bytes, scanlines, frames) never cut
 * the walk short: a PNG over them still gets every chunk CRC, the chunk
 * order and the closing IEND checked. While the pixel count (per frame and
 * summed over an APNG's frames) is within a positive $maxPixels and the
 * scanline count (summed over the Adam7 passes and the frames) within
 * {@see MAX_SCANLINES}, every image stream is inflated to its declared size
 * even past {@see PngPixels::MAX_RAW_BYTES}, so a corrupt or truncated
 * stream is refused however large it is: the pixel ceiling bounds the bytes
 * of that inflate and the scanline ceiling its per-row work. Once the pixel,
 * scanline or frame ceiling is crossed, or the byte one with the pixel
 * ceiling lifted, the image data is inflated only up to
 * {@see PngPixels::MAX_RAW_BYTES} and {@see MAX_SCANLINES} rows in all, a
 * CPU budget rather than a refusal. That budget holds across every image
 * stream from the first, so an APNG whose frames together inflate past it
 * is over the ceiling as well. Only once the whole walk has found no defect
 * is the first ceiling crossed thrown, as {@see ImageTooLargeException},
 * whose bodyChecked is false when the budget cut any image stream short.
 *
 * Mirrors no upstream: SugarCraft's PNG validator, modeled on the checks
 * libpng applies while reading.
 *
 * @internal Use {@see PngPixels::verify()}.
 */
final class PngVerifier
{
    /** PNG signature — the fixed 8 bytes every PNG stream opens with. */
    private const SIGNATURE = "\x89PNG\r\n\x1a\n";

    /** Allowed bit depths per color type (ISO 15948 §11.2.2, table 11.1). */
    private const DEPTHS = [0 => [1, 2, 4, 8, 16], 2 => [8, 16], 3 => [1, 2, 4, 8], 4 => [8, 16], 6 => [8, 16]];

    /** Samples per pixel per color type. */
    private const CHANNELS = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4];

    /** The largest PNG dimension, 2^31 - 1 (ISO 15948 §11.2.2). */
    private const MAX_DIMENSION = 2_147_483_647;

    /**
     * Scanlines a verify hands to its filter check, summed over the Adam7
     * passes and an APNG's frames. Each row costs a PHP call (about 0.8 µs)
     * however narrow it is, so the pixel and byte ceilings alone let a
     * 1×40,000,000 gray PNG of 77 KB run for about 30 s. 2^20 rows bound
     * that to about a second, and still admit any image of 48 pixels or more
     * per row under the 50 MP pixel ceiling.
     */
    public const MAX_SCANLINES = 1_048_576;

    /** Where the walk is relative to the IDAT run. */
    private const BEFORE_IDAT = 0;
    private const IN_IDAT = 1;
    private const AFTER_IDAT = 2;

    private function __construct() {}

    /**
     * @throws \InvalidArgumentException naming the first defect found
     */
    public static function verify(string $bytes, int $maxPixels): void
    {
        if (strlen($bytes) < 8 || substr($bytes, 0, 8) !== self::SIGNATURE) {
            throw new \InvalidArgumentException(Lang::t('apng.no_signature'));
        }

        $header = null;
        $plte = false;
        $idat = self::BEFORE_IDAT;
        $base = null;
        $iend = false;
        $animated = false;
        $declared = 0;
        $frames = 0;
        $nextSeq = 0;
        $frame = null;
        $tooLarge = null;
        // Whether the inflate is held to the MAX_RAW_BYTES budget. Only an
        // unbounded declared size needs it: past the byte ceiling alone, a
        // positive pixel ceiling still bounds the inflate, so it runs in full.
        $capped = false;
        $spent = 0;
        $rowsSpent = 0;
        $declaredTotal = 0;
        $declaredRows = 0;
        // Whether the budget cut an image stream short, leaving its tail unread.
        $unchecked = false;
        $checkFilter = static function (int $filter): void {
            if ($filter > 4) {
                throw new \InvalidArgumentException(Lang::t('png.bad_filter', ['type' => $filter]));
            }
        };

        foreach (PngPixels::chunks($bytes, 8) as $chunk) {
            $type = $chunk['type'];
            if ($header === null) {
                if ($type !== 'IHDR') {
                    throw new \InvalidArgumentException(Lang::t('apng.no_ihdr'));
                }
                $header = self::header($chunk['data']);
                $tooLarge = self::ceiling($header, $maxPixels);
                $capped = $tooLarge !== null && ($maxPixels <= 0 || $header['width'] * $header['height'] > $maxPixels);

                continue;
            }

            // The base stream is finished at IEND, not here, so an IDAT after
            // the run is reported as a split run rather than a short stream.
            if ($idat === self::IN_IDAT && $type !== 'IDAT') {
                $idat = self::AFTER_IDAT;
            }

            switch ($type) {
                case 'IHDR':
                    throw new \InvalidArgumentException(Lang::t('png.duplicate_chunk', ['type' => $type]));

                case 'PLTE':
                    if ($idat !== self::BEFORE_IDAT) {
                        throw new \InvalidArgumentException(Lang::t('png.chunk_out_of_order', ['type' => $type]));
                    }
                    if ($plte) {
                        throw new \InvalidArgumentException(Lang::t('png.duplicate_chunk', ['type' => $type]));
                    }
                    if ($header['colorType'] === 0 || $header['colorType'] === 4) {
                        throw new \InvalidArgumentException(Lang::t('png.plte_forbidden', ['type' => $header['colorType']]));
                    }
                    $length = $chunk['length'];
                    if ($length === 0 || $length % 3 !== 0 || $length > 768) {
                        throw new \InvalidArgumentException(Lang::t('apng.bad_plte', ['bytes' => $length]));
                    }
                    $plte = true;
                    break;

                case 'IDAT':
                    if ($idat === self::AFTER_IDAT) {
                        throw new \InvalidArgumentException(Lang::t('png.idat_not_consecutive'));
                    }
                    if ($idat === self::BEFORE_IDAT) {
                        if ($header['colorType'] === 3 && !$plte) {
                            throw new \InvalidArgumentException(Lang::t('png.no_plte'));
                        }
                        $base = self::stream($header, $header['width'], $header['height'], $checkFilter, self::budget($header, $header['width'], $header['height'], $tooLarge, $capped, $maxPixels, $spent, $rowsSpent, $declaredTotal, $declaredRows));
                        $idat = self::IN_IDAT;
                    }
                    if ($base !== null) {
                        self::feed($base, $bytes, $chunk['start'], $chunk['length'], $spent, $rowsSpent);
                    }
                    break;

                case 'IEND':
                    $iend = true;
                    if ($base !== null) {
                        if ($base->exhausted()) {
                            $unchecked = true;
                        } else {
                            $base->finish();
                        }
                    }
                    $base = null;
                    break;

                case 'acTL':
                    // Only an acTL ahead of the image data makes an APNG; a late
                    // one is ignored, as an APNG viewer ignores it.
                    if ($idat !== self::BEFORE_IDAT) {
                        break;
                    }
                    if ($animated) {
                        throw new \InvalidArgumentException(Lang::t('png.duplicate_chunk', ['type' => $type]));
                    }
                    $declared = self::actl($chunk['data']);
                    $animated = true;
                    if ($declared > Animation::MAX_FRAMES) {
                        $capped = true;
                        $tooLarge ??= new ImageTooLargeException(Lang::t('animation.too_many_frames', [
                            'max'   => Animation::MAX_FRAMES,
                            'count' => $declared,
                        ]));
                    }
                    break;

                case 'fcTL':
                    if (!$animated) {
                        break;
                    }
                    $control = self::fctl($chunk['data'], $header, $idat === self::BEFORE_IDAT, $nextSeq);
                    $nextSeq++;
                    self::closeFrame($frame, $unchecked);
                    $frames++;
                    if ($frames > $declared) {
                        throw new \InvalidArgumentException(Lang::t('apng.frame_count_mismatch', [
                            'declared'  => $declared,
                            'collected' => $frames,
                        ]));
                    }
                    $total = $header['width'] * $header['height'] * $frames;
                    if ($maxPixels > 0 && $total > $maxPixels) {
                        $capped = true;
                    }
                    if ($tooLarge === null && $maxPixels > 0 && $total > $maxPixels) {
                        $tooLarge = new ImageTooLargeException(Lang::t('animation.too_many_pixels', [
                            'frames' => $frames,
                            'width'  => $header['width'],
                            'height' => $header['height'],
                            'total'  => $total,
                            'max'    => $maxPixels,
                        ]));
                    }
                    // A frame announced before the image data is drawn by IDAT.
                    $frame = ['width' => $control[0], 'height' => $control[1], 'idat' => $idat === self::BEFORE_IDAT, 'stream' => null];
                    break;

                case 'fdAT':
                    if (!$animated) {
                        break;
                    }
                    if ($frame === null || $frame['idat']) {
                        throw new \InvalidArgumentException(Lang::t('apng.sequence'));
                    }
                    if ($chunk['length'] < 4) {
                        throw new \InvalidArgumentException(Lang::t('apng.truncated'));
                    }
                    if (unpack('N', substr($bytes, $chunk['start'], 4))[1] !== $nextSeq) {
                        throw new \InvalidArgumentException(Lang::t('apng.sequence'));
                    }
                    $nextSeq++;
                    $frame['stream'] ??= self::stream($header, $frame['width'], $frame['height'], $checkFilter, self::budget($header, $frame['width'], $frame['height'], $tooLarge, $capped, $maxPixels, $spent, $rowsSpent, $declaredTotal, $declaredRows));
                    self::feed($frame['stream'], $bytes, $chunk['start'] + 4, $chunk['length'] - 4, $spent, $rowsSpent);
                    break;

                default:
                    // An uppercase first letter marks a critical chunk (ISO 15948
                    // §5.4): one this reader does not know cannot be skipped.
                    if (ctype_upper($type[0])) {
                        throw new \InvalidArgumentException(Lang::t('png.unknown_critical', ['type' => $type]));
                    }
            }
        }

        if ($header === null) {
            throw new \InvalidArgumentException(Lang::t('apng.no_ihdr'));
        }
        if (!$iend) {
            throw new \InvalidArgumentException(Lang::t('png.missing_iend'));
        }
        if ($idat === self::BEFORE_IDAT) {
            throw new \InvalidArgumentException(Lang::t('png.no_idat'));
        }
        if ($animated) {
            self::closeFrame($frame, $unchecked);
            if ($frames !== $declared) {
                throw new \InvalidArgumentException(Lang::t('apng.frame_count_mismatch', [
                    'declared'  => $declared,
                    'collected' => $frames,
                ]));
            }
        }
        if ($tooLarge !== null) {
            throw $unchecked ? new ImageTooLargeException($tooLarge->getMessage(), false) : $tooLarge;
        }
    }

    /**
     * Parse and check the IHDR fields.
     *
     * @return array{width: int, height: int, colorType: int, bitsPerPixel: int, interlaced: bool}
     * @throws \InvalidArgumentException on a malformed field
     */
    private static function header(string $data): array
    {
        if (strlen($data) !== 13) {
            throw new \InvalidArgumentException(Lang::t('png.bad_ihdr'));
        }
        $u = unpack('Nwidth/Nheight/Cdepth/Ccolor/Ccomp/Cfilter/Cinterlace', $data);
        if ($u === false) {
            throw new \InvalidArgumentException(Lang::t('png.bad_ihdr'));
        }
        $width = (int) $u['width'];
        $height = (int) $u['height'];
        if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
            throw new \InvalidArgumentException(Lang::t('png.bad_dimensions', ['width' => $width, 'height' => $height]));
        }
        $colorType = (int) $u['color'];
        if (!isset(self::DEPTHS[$colorType])) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_color_type', ['type' => $colorType]));
        }
        $depth = (int) $u['depth'];
        if (!in_array($depth, self::DEPTHS[$colorType], true)) {
            throw new \InvalidArgumentException(Lang::t('png.bad_bit_depth', ['depth' => $depth, 'type' => $colorType]));
        }
        if ($u['comp'] !== 0 || $u['filter'] !== 0) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_method'));
        }
        if ($u['interlace'] !== 0 && $u['interlace'] !== 1) {
            throw new \InvalidArgumentException(Lang::t('png.bad_ihdr'));
        }

        return [
            'width'        => $width,
            'height'       => $height,
            'colorType'    => $colorType,
            'bitsPerPixel' => self::CHANNELS[$colorType] * $depth,
            'interlaced'   => $u['interlace'] === 1,
        ];
    }

    /**
     * The header ceiling the image crosses, if any: the pixel count, or the
     * inflated size of its image data.
     *
     * @param array{width: int, height: int, colorType: int, bitsPerPixel: int, interlaced: bool} $header
     */
    private static function ceiling(array $header, int $maxPixels): ?ImageTooLargeException
    {
        ['width' => $width, 'height' => $height] = $header;
        // Both dimensions are under 2^31, so the product fits in int.
        if ($maxPixels > 0 && $width * $height > $maxPixels) {
            return new ImageTooLargeException(Lang::t('image_source.too_large', [
                'width'  => $width,
                'height' => $height,
                'max'    => $maxPixels,
            ]));
        }
        // Every APNG frame sits inside the canvas, so this bounds each frame's
        // stream as well as the base image's.
        $inflated = PngScanlineStream::inflatedSize($width, $height, $header['bitsPerPixel'], $header['interlaced']);
        if ($inflated > PngPixels::MAX_RAW_BYTES) {
            return new ImageTooLargeException(Lang::t('png.scanlines_too_large', [
                'bytes' => $inflated,
                'max'   => PngPixels::MAX_RAW_BYTES,
            ]));
        }

        return null;
    }

    /**
     * Inflated bytes and scanlines a new $width × $height image stream may
     * produce, with the running totals of the declared stream sizes and
     * scanlines kept in $declaredTotal and $declaredRows.
     *
     * A stream inflates to its declared size, which it cannot pass, unless
     * the inflate is $capped: then every stream of one PNG shares one
     * {@see PngPixels::MAX_RAW_BYTES} budget from the first and gets only
     * what is left of it. The first stream that takes the declared total
     * past the budget trips the ceiling ($tooLarge, if nothing tripped
     * earlier), and caps the inflate when the pixel ceiling is lifted. So no
     * PNG inflates more than the budget in all once a ceiling with nothing
     * else bounding it is crossed, and a PNG within a positive $maxPixels
     * inflates in full, to a size that pixel count bounds.
     *
     * The scanlines work the same way, except that no other ceiling bounds
     * them: the first stream that takes the declared row total past
     * {@see MAX_SCANLINES} trips the ceiling and always caps, and a capped
     * stream gets only the rows left of that budget as well.
     *
     * @param array{width: int, height: int, colorType: int, bitsPerPixel: int, interlaced: bool} $header
     * @return array{int, int}  the byte budget and the row budget
     */
    private static function budget(array $header, int $width, int $height, ?ImageTooLargeException &$tooLarge, bool &$capped, int $maxPixels, int $spent, int $rowsSpent, int &$declaredTotal, int &$declaredRows): array
    {
        $size = PngScanlineStream::inflatedSize($width, $height, $header['bitsPerPixel'], $header['interlaced']);
        // Saturating, so the total stays an int whatever the frames declare.
        $declaredTotal = $size > PHP_INT_MAX - $declaredTotal ? PHP_INT_MAX : $declaredTotal + $size;
        if ($declaredTotal > PngPixels::MAX_RAW_BYTES) {
            $tooLarge ??= new ImageTooLargeException(Lang::t('png.scanlines_too_large', [
                'bytes' => $declaredTotal,
                'max'   => PngPixels::MAX_RAW_BYTES,
            ]));
            if ($maxPixels <= 0) {
                $capped = true;
            }
        }
        $rows = PngScanlineStream::scanlines($width, $height, $header['interlaced']);
        $declaredRows = $rows > PHP_INT_MAX - $declaredRows ? PHP_INT_MAX : $declaredRows + $rows;
        if ($declaredRows > self::MAX_SCANLINES) {
            $tooLarge ??= new ImageTooLargeException(Lang::t('png.too_many_scanlines', [
                'rows' => $declaredRows,
                'max'  => self::MAX_SCANLINES,
            ]));
            $capped = true;
        }

        return $capped
            ? [max(0, PngPixels::MAX_RAW_BYTES - $spent), max(0, self::MAX_SCANLINES - $rowsSpent)]
            : [PHP_INT_MAX, PHP_INT_MAX];
    }

    /** Feed one chunk's image data, adding the bytes and rows it produced to $spent and $rowsSpent. */
    private static function feed(PngScanlineStream $stream, string $bytes, int $start, int $length, int &$spent, int &$rowsSpent): void
    {
        $before = $stream->inflated();
        $rowsBefore = $stream->rows();
        $stream->feedRange($bytes, $start, $length);
        $spent += $stream->inflated() - $before;
        $rowsSpent += $stream->rows() - $rowsBefore;
    }

    /** @throws \InvalidArgumentException on a malformed acTL */
    private static function actl(string $data): int
    {
        if (strlen($data) !== 8) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_acTL'));
        }
        $frames = (int) unpack('N', $data)[1];
        if ($frames < 1) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_acTL'));
        }

        return $frames;
    }

    /**
     * Check one fcTL against the canvas and the sequence.
     *
     * @param array{width: int, height: int, colorType: int, bitsPerPixel: int, interlaced: bool} $header
     * @return array{int, int}  the frame width and height
     * @throws \InvalidArgumentException on a malformed fcTL or a sequence gap
     */
    private static function fctl(string $data, array $header, bool $beforeIdat, int $nextSeq): array
    {
        if (strlen($data) !== 26) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_fcTL'));
        }
        $u = unpack('Nseq/Nw/Nh/Nx/Ny/nnum/nden/Cdispose/Cblend', $data);
        if ($u === false) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_fcTL'));
        }
        if ((int) $u['seq'] !== $nextSeq) {
            throw new \InvalidArgumentException(Lang::t('apng.sequence'));
        }
        [$w, $h, $x, $y] = [(int) $u['w'], (int) $u['h'], (int) $u['x'], (int) $u['y']];
        if ($w < 1 || $h < 1 || $x + $w > $header['width'] || $y + $h > $header['height']) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_fcTL'));
        }
        // The frame drawn by IDAT is the default image, so it covers the canvas.
        if ($beforeIdat && ($x !== 0 || $y !== 0 || $w !== $header['width'] || $h !== $header['height'])) {
            throw new \InvalidArgumentException(Lang::t('apng.bad_fcTL'));
        }
        if ($u['dispose'] > 2) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_dispose', ['op' => $u['dispose']]));
        }
        if ($u['blend'] > 1) {
            throw new \InvalidArgumentException(Lang::t('apng.unsupported_blend', ['op' => $u['blend']]));
        }

        return [$w, $h];
    }

    /**
     * Finish the frame before the next fcTL (or the end): an fdAT frame must
     * have carried data that inflated to its size. The IDAT frame was checked
     * with the base image, and a frame the budget cut short is not judged:
     * it sets $unchecked instead.
     *
     * @param array{width: int, height: int, idat: bool, stream: ?PngScanlineStream}|null $frame
     */
    private static function closeFrame(?array $frame, bool &$unchecked): void
    {
        if ($frame === null || $frame['idat']) {
            return;
        }
        if ($frame['stream'] === null) {
            throw new \InvalidArgumentException(Lang::t('apng.no_frame_data'));
        }
        if ($frame['stream']->exhausted()) {
            $unchecked = true;
        } else {
            $frame['stream']->finish();
        }
    }

    /**
     * @param array{width: int, height: int, colorType: int, bitsPerPixel: int, interlaced: bool} $header
     * @param \Closure(int): void $checkFilter
     * @param array{int, int} $budget  the byte budget and the row budget
     */
    private static function stream(array $header, int $width, int $height, \Closure $checkFilter, array $budget): PngScanlineStream
    {
        return PngScanlineStream::open($width, $height, $header['bitsPerPixel'], $header['interlaced'], $checkFilter, false, $budget[0], $budget[1]);
    }
}
