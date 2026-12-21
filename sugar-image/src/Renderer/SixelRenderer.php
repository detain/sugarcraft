<?php

declare(strict_types=1);

namespace SugarCraft\Image\Renderer;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\Dither;
use SugarCraft\Image\Dither\Ditherer;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Levels\LevelsStretch;
use SugarCraft\Image\Lang;
use SugarCraft\Image\Quantizer;
use SugarCraft\Image\TermInfo;

/**
 * Sixel graphics renderer — DEC sixel to terminal.
 *
 * Algorithm (per plan):
 *   1. Resize image to ($width × $effectiveHeight) via GD
 *   2. Quantize: extract pixels → median-cut → max $maxColors palette entries
 *   3. Error-diffusion dithering (optional, per Dither enum)
 *   4. Build index grid: grid[row][col] = palette index
 *   5. For each 6-row band:
 *        For each color used in band: emit color introducer + sixel data
 *        (RLE applied: "!" + count prefix before runs of same sixel byte)
 *
 * The Sixel protocol supports a maximum of 256 colors. Pass
 * {@see maxColors()} to limit the palette when 256-color fallback is
 * desired (e.g. terminals that advertise Sixel but have limited
 * truecolor support).
 *
 * Mirrors chafa's sixel writer lineage for the palette, dither and padding
 * contract (the chafa-canvas law this file already cites);
 * charmbracelet/x/mosaic's Sixel strategy is the same tier. The
 * cell-geometry sizing and ForceTrueColor doors are SugarCraft's.
 */
final class SixelRenderer implements Renderer, ConfigFingerprintProvider
{
    use \SugarCraft\Image\Concerns\ImageSourceRgbFallback;

    use \SugarCraft\Image\Concerns\RenderValidationTrait;

    /**
     * Sixel background-declaration for register 0: coordinate system 2
     * (RGB) with the `P` (transparent) qualifier instead of colour
     * components — DEC spec, echoed by every sixel decoder that supports
     * transparent backgrounds.
     */
    private const TRANSPARENT_BACKGROUND = '#0;2;P';

    // The DECSIXEL `!N` cap (255) and the bare-literal threshold (4)
    // live with the shared emitter in sugar-core ({@see Ansi::sixelRle()}).

    /**
     * C-07: chafa's depth base-intensity ladder (chafa-canvas.c:56-59,
     * applied to the ORDERED arm only at :591-614 — TRUECOLOR/256/240 →
     * 0.1, 16 colors → 0.25, 8 colors → 0.5, FG/BG → 1.0). Sixel has no
     * discrete canvas-type knob, so $maxColors is the depth proxy: the
     * 17..239 span collapses onto the 0.1 rung (fine bins want the weak
     * bias) — a disclosed interpolation of chafa's step function.
     */
    private const BASE_INTENSITY_FGBG = 1.0;
    private const BASE_INTENSITY_8C   = 0.5;
    private const BASE_INTENSITY_16C  = 0.25;
    private const BASE_INTENSITY_256C = 0.1;

    /**
     * Palette-sample ceiling. chafa scales its census ceiling with the
     * -w rung (quality_params.n_samples = 2^14..2^26); the port holds the
     * historical 4096 cap fixed — the dial moves the histogram DEPTH (bits
     * per channel), not the sample census. Disclosed deviation.
     */
    private const SAMPLE_CAP = 4096;

    /**
     * Default alpha threshold — GD's fully-transparent value (0 =
     * opaque .. 127 = transparent). The hole test `alpha >= threshold` at
     * the default therefore matches exactly today's `=== 127` semantics
     * (GD clamps alpha to 127, so `>= 127` and `=== 127` agree on every
     * pixel), keeping the byte-frozen default encodings untouched. A lower
     * threshold widens the hole set to semi-transparent pixels, mirroring
     * chafa's `color.ch[3] < alpha_threshold` quantize skip
     * (chafa/internal/chafa-indexed-image.c:117) on GD's inverted scale.
     */
    public const DEFAULT_ALPHA_THRESHOLD = 127;

    /**
     * Dither bias intensity for the opt-in Ordered/Noise axes.
     * NULL (default) means "user did not ask" and behaves exactly as the
     * original renderer on every path — the default diffusion stream is
     * byte-frozen after the clamp freeze. Chafa's chafa_dither_init() clamps diffusion
     * strength to 1.0 and feeds ordered/noise magnitudes straight through,
     * so values above 1.0 clamp here and negatives/NaN are refused.
     */
    private readonly ?float $intensity;

    /**
     * @param int $cellWidth  Pixel width of a terminal cell — the render() cell
     *                        dimensions are multiplied by this so a sixel poster
     *                        fills its cell box (not one device pixel per cell).
     * @param int $cellHeight Pixel height of a terminal cell.
     * @param float|null $intensity Ordered/Noise bias strength 0.0..1.0
     *                              (null = chafa's config default 1.0; the
     *                              depth ladder rides on Ordered only).
     * @param int $alphaThreshold   GD-alpha hole cut-off 0..127 — pixels
     *                              with `alpha >= threshold` become background
     *                              holes and are excluded from the palette
     *                              census. 127 (default) reproduces the
     *                              older `=== 127` test byte-identically.
     * @param Color|null $flattenBackground
     *                              When set, semi-transparent pixels
     *                              (0 < alpha < threshold) are composited onto
     *                              this colour at base-read time, BEFORE any
     *                              sampling or diffusion, mirroring chafa's
     *                              prepare-pixels bg-carry so error diffusion
     *                              works on what the terminal will show.
     *                              Null (default) = no flattening.
     * @param bool $serpentine      Serpentine (boustrophedon) scan for
     *                              the diffusion kernels — odd rows walk x in
     *                              reverse and the kernel mirrors horizontally,
     *                              mirroring chafa's fs_dither row flip
     *                              (chafa-pixops.c:327-459: `if (!(y & 1))
     *                              forward else backwards`). Default false:
     *                              the forward-only walk is what the
     *                              byte-frozen digests were captured with.
     *                              Chafa parity here is the walk-direction
     *                              flip only; the boundary fold-vs-drop
     *                              divergence (chafa folds edge taps into
     *                              the nearest visible cell, SugarCraft
     *                              drops them) is disclosed at
     *                              Ditherer::indexRows().
     * @param bool $mltermEdgeRows  mlterm workaround — force the global
     *                              first/last band of a transparent canvas to
     *                              carry a full-width run on the background
     *                              register (chafa-sixel-renderer.c:330-410
     *                              build_sixel_row_ansi `force_full_width`,
     *                              applied at :415-440 to
     *                              is_global_first_row || is_global_last_row).
     *                              Default false: auto-enabling belongs to the
     *                              TermDb capability table, not here.
     * @param ?int $quality         chafa -w quality ladder rung (1-9),
     * @param bool $autoLevels        chafa prepare_pixels auto-levels pass
     *                                    (histogram stretch + saturation lift), default OFF
     *                              selecting the PNN histogram depth via
     *                              {@see \SugarCraft\Image\Quantizer} — null
     *                              (default) keeps median-cut, so the
     *                              byte-frozen default path is untouched.
     * @param int|null $quirks      the {@see TermInfo} `QUIRK_*`
     *                              bitmask of the terminal the poster is
     *                              destined for, armed through
     *                              {@see withQuirks()}. NULL (default) =
     *                              the terminal was never consulted — the
     *                              byte-frozen legacy shape, no parking
     *                              newline and no mlterm forcing. When
     *                              known, two chicle rules ride the value:
     *                              chafa.c:445-451 emits one vertical space
     *                              after the sixel UNLESS the terminal has
     *                              QUIRK_SIXEL_OVERSHOOT (it already parked
     *                              the cursor a row below the final band),
     *                              and chafa-sixel-renderer.c:415-440
     *                              forces the global first/last band's
     *                              full-width sweep when
     *                              QUIRK_MLTERM_EDGE_ROWS is set.
     */
    public function __construct(
        private readonly Dither $dither = Dither::FloydSteinberg,
        private readonly int $maxColors = 256,
        private readonly int $cellWidth = 10,
        private readonly int $cellHeight = 20,
        ?float $intensity = null,
        private readonly int $alphaThreshold = self::DEFAULT_ALPHA_THRESHOLD,
        private readonly ?Color $flattenBackground = null,
        private readonly bool $serpentine = false,
        private readonly bool $mltermEdgeRows = false,
        private readonly ?int $quality = null,
        private readonly bool $autoLevels = false,
        private readonly ?int $quirks = null,
    ) {
        if ($maxColors < 1 || $maxColors > 256) {
            throw new \InvalidArgumentException(
                Lang::t('sixel.max_colors_out_of_range', ['maxColors' => $maxColors])
            );
        }
        // Explicit is_nan: unlike IEEE/C, PHP orders NAN above every number
        // (`NAN >= 0.0` is TRUE there), so the `!($x >= 0.0)` trick would
        // let it through — refuse it by name, and negatives by sign.
        if ($intensity !== null && (is_nan($intensity) || $intensity < 0.0)) {
            throw new \InvalidArgumentException(
                Lang::t('sixel.intensity_out_of_range', ['intensity' => $intensity])
            );
        }
        if ($alphaThreshold < 0 || $alphaThreshold > self::DEFAULT_ALPHA_THRESHOLD) {
            throw new \InvalidArgumentException(
                Lang::t('sixel.alpha_threshold_out_of_range', ['alphaThreshold' => $alphaThreshold])
            );
        }
        // The quality rung is the SAME knob Quantizer::bitsForQuality
        // parses, so the refusal comes from the shared ladder message.
        if ($quality !== null && ($quality < Quantizer::MIN_QUALITY || $quality > Quantizer::MAX_QUALITY)) {
            throw new \InvalidArgumentException(
                Lang::t('quantizer.quality_out_of_range', ['quality' => $quality])
            );
        }
        $this->intensity = $intensity === null ? null : min(1.0, $intensity);
    }

    public function render(ImageSource $image, int $width, ?int $height = null): string
    {
        // Whole-buffer sink over the same streaming encoder, so the one-shot
        // path and {@see encodeBandStream()} can never drift byte-for-byte.
        $out = '';
        $this->encodeInto($image, $width, $height, static function (string $chunk) use (&$out): void {
            $out .= $chunk;
        });

        return $out;
    }

    /**
     * Stream the Sixel encoding one 6-pixel-tall band at a time.
     *
     * Emits the DCS header + background register + palette ONCE on the first
     * `$write`, then one `$write` per band body (the graphics-newline `-` that
     * joins bands prefixes every band after the first), then the ST terminator
     * on the final `$write`. The concatenation of every `$write` argument is
     * byte-for-byte identical to {@see render()}'s return value — the two share
     * {@see encodeInto()} and the same band emitter.
     *
     * Why this streams and the source decode does not: the median-cut palette
     * must be sampled from the FULL image before any band is emitted (a
     * per-band palette breaks colour consistency across bands), so the GD
     * decode + resize stays whole-image. What previously cost O(pixelW×pixelH) —
     * the fully-materialised index grid, the error-diffusion accumulator, and
     * the complete output string — is now O(pixelW): {@see indexRows()} yields
     * grid rows from a rolling one/two-row lookahead window and each band is
     * handed to `$write` and released. A consumer can start pushing bytes to the
     * TTY while later bands are still quantising.
     *
     * The API is the one recorded in CALIBER_LEARNINGS §Deferred (#17) so a
     * later caller migrates mechanically; the optional `$height` (default null →
     * aspect-derived, exactly like {@see render()}) is the one addition, so a
     * fixed-height video frame need not fall back to `render()`.
     *
     * @param callable(string):void $write  Receives each encoded fragment in order.
     * @param int|null              $height Target height in cells (null = from aspect).
     */
    public function encodeBandStream(ImageSource $image, int $width, callable $write, ?int $height = null): void
    {
        $this->encodeInto($image, $width, $height, $write);
    }

    /**
     * Shared encode core: prepare, resize, quantise, then emit header + bands +
     * terminator through `$write` in render order. Both {@see render()} and
     * {@see encodeBandStream()} funnel here so the byte stream is defined once.
     *
     * @param callable(string):void $write
     */
    private function encodeInto(ImageSource $image, int $width, ?int $height, callable $write): void
    {
        $cellH = $this->prepareRender($image, $width, $height);

        // The cell box maps to a PIXEL canvas (cells × terminal cell size) so the
        // image fills its area; one device-pixel-per-cell would be microscopic.
        $pixelW = max(1, $width * $this->cellWidth);
        $pixelH = max(1, $cellH * $this->cellHeight);

        // The canvas is cells × font-cell pixels, so an oversized cell box multiplies
        // into a canvas far beyond the SOURCE's pixel budget. Hold it to the same
        // ceiling the image was loaded under (<= 0 disables, as everywhere else)
        // BEFORE imagecreatetruecolor() attempts the allocation.
        if ($image->maxPixels > 0 && $pixelW * $pixelH > $image->maxPixels) {
            throw new \InvalidArgumentException(Lang::t('sixel.canvas_too_large', [
                'width'  => $pixelW,
                'height' => $pixelH,
                'cols'   => $width,
                'rows'   => $cellH,
                'max'    => $image->maxPixels,
            ]));
        }

        // The shared decode lives in DecodedImageCache: GD raises a PHP warning
        // on unrecognised bytes, the falsy result is the real signal, and the
        // cache turns it into a typed exception below — so the warning is
        // suppressed there rather than sprayed across a terminal (this
        // library's product is terminal bytes). The handle is shared, so it is
        // only ever read here; resizing draws onto a fresh canvas below.
        $src = DecodedImageCache::gd($image);
        $resized = imagecreatetruecolor($pixelW, $pixelH);
        if ($resized === false) {
            throw new \RuntimeException(Lang::t('renderer.gd_resize_failed'));
        }
        // Carry the source alpha through the resample: with blending off the
        // copy writes pixels verbatim, and only saveAlpha keeps the alpha byte
        // visible to imagecolorat() downstream.
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled(
            $resized, $src,
            0, 0, 0, 0,
            $pixelW, $pixelH,
            imagesx($src), imagesy($src)
        );

        // Chafa's prepare_pixels pass runs on the RESIZED canvas
        // before any palette census, hole detection, or dither — so the
        // quantizer, the background-register decision, and every index
        // row see the leveled pixels. Opt-in only: with autoLevels off
        // this is the byte-frozen path untouched.
        if ($this->autoLevels) {
            LevelsStretch::stretch($resized, $this->maxColors, $this->alphaThreshold);
        }

        $headWritten = false;
        $terminated = false;

        try {
            // Fully-transparent pixels become the background register: when the
            // canvas has any, palette indices shift up by one and register 0 is
            // declared transparent (`#0;2;P`), so uncovered cells show the
            // terminal's own background instead of a painted colour.
            $offset = $this->hasTransparentPixels($resized) ? 1 : 0;

            // The palette only needs a representative sample, not every pixel —
            // median-cut over a capped subset is far cheaper and visually
            // indistinguishable at thumbnail sizes. When a background register
            // is reserved, the colour budget shrinks by one so the highest
            // shifted register stays inside DEC's 0..255 range (#256 aliases
            // onto the transparent background on tolerant decoders).
            // With the quality dial armed the census goes to the PNN
            // quantiser instead — see buildPalette() for the routing rule.
            $palette = $this->buildPalette(
                $this->samplePixels($resized, self::SAMPLE_CAP, $offset),
                $this->maxColors - $offset
            );

            // Header, optional transparent background, and the palette are a
            // one-time prefix: a streaming consumer must see them before any band
            // body so the decoder can allocate registers and set the raster.
            $head = Ansi::sixelDcsHeader($pixelW, $pixelH);
            if ($offset === 1) {
                $head .= self::TRANSPARENT_BACKGROUND;
            }
            $head .= $this->emitPalette($palette, $offset);
            // Mark the DCS open BEFORE handing the head to the consumer: if the
            // first `$write` forwards the bytes then throws (a pty that flushes
            // then dies), the flag is already set so `finally` still emits the
            // terminator. Setting it after would strand an unterminated DCS on
            // the TTY. A stray terminator on a `$write` that delivered nothing
            // is harmless; an open DCS is not.
            $headWritten = true;
            $write($head);

            // Pull index rows lazily and emit a 6-row band per write. The
            // graphics-newline `-` that separates bands PREFIXES every band
            // after the first, so the last band (partial or full) carries no
            // trailing `-` — byte-for-byte matching the original
            // `if ($bandBottom < $pixelH)` join.
            $rowsInBand = [];
            $firstBand = true;
            $writtenRows = 0;
            foreach ($this->indexRows($resized, $palette, $this->dither, $offset) as $gridRow) {
                $rowsInBand[] = $gridRow;
                if (count($rowsInBand) === 6) {
                    $writtenRows += 6;
                    $write($this->bandBytes($rowsInBand, $pixelW, $palette, $offset, $firstBand, $writtenRows >= $pixelH));
                    $rowsInBand = [];
                    $firstBand = false;
                }
            }
            if ($rowsInBand !== []) {
                $write($this->bandBytes($rowsInBand, $pixelW, $palette, $offset, $firstBand, true));
            }

            $write(Ansi::sixelTerminator());
            // The chafa.c:445-451 parking newline — one vertical space
            // after the sixel when the terminal is known not to park the
            // cursor below the final band itself. Success path only: the
            // finally-arm above must never strand a DCS, but a half-failed
            // poster also never gets to choose where the cursor rests.
            $park = $this->parkingNewline();
            if ($park !== '') {
                $write($park);
            }
            $terminated = true;
        } finally {
            // Never strand the terminal inside a DCS: if the header reached the
            // wire but a later band or a consumer `$write` blew up (a closed pipe
            // mid-playback), emit the string terminator anyway so subsequent output
            // is not swallowed as sixel parameters. On the happy path `$terminated`
            // is already true, so this is a no-op and the byte stream is unchanged.
            if ($headWritten && !$terminated) {
                try {
                    $write(Ansi::sixelTerminator());
                } catch (\Throwable) {
                    // The consumer is gone; nothing left to terminate for.
                }
            }
            imagedestroy($resized);
        }
    }

    /**
     * Encode one band's bytes, prefixing the graphics-newline separator unless
     * it is the first band. The band grid is passed 0-based (its own local row
     * indices) so {@see emitBand()} is agnostic to where the band sits in the
     * full canvas.
     *
     * When the mlterm quirk is armed, a GLOBAL edge band (first or last)
     * of a transparent canvas that encodes to NOTHING at all is replaced by a
     * full-width zero-bit run on the background register. Per mlterm's own
     * comment in chafa (chafa-sixel-renderer.c:330-410 build_sixel_row_ansi):
     * mlterm shows garbage unless the entire first row is drawn even when its
     * rightmost pixels are transparent; chafa forces full width exactly on
     * is_global_first_row || is_global_last_row (chafa-sixel-renderer.c:415-440)
     * and flushes the trailing run with one pen (`#0?W`). Here only fully-empty
     * edge bands can lack the full-width sweep at all — emitBandRuns() feeds
     * every column of the band on each colour pass (stored columns answer
     * their mask, gaps answer zero bits, the tail closes at full width), so
     * any non-empty band
     * already advances the graphics position across the whole row. Deviation
     * disclosed: chafa re-checks per transparent pixel, SugarCraft keys on the
     * empty-body case, which is its only observable form of the same defect.
     *
     * @param list<list<int>>          $bandRows
     * @param list<array{int,int,int}> $palette
     */
    private function bandBytes(array $bandRows, int $pixelW, array $palette, int $offset, bool $firstBand, bool $lastBand): string
    {
        $body = $this->emitBand($bandRows, 0, count($bandRows), $pixelW, $palette, $offset);

        if ($body === '' && $this->mltermEdgeRows && $offset === 1 && ($firstBand || $lastBand)) {
            $body = Ansi::sixelColorSelect(0) . $this->emitRle(0, $pixelW);
        }

        return ($firstBand ? '' : '-') . $body;
    }

    public function name(): string
    {
        return 'sixel';
    }

    /**
     * Sixel supports transparent backgrounds via the `#0;2;P` background
     * register: fully-transparent pixels are left unpainted and show the
     * terminal's own background. See {@see render()}.
     */
    public function supportsAlpha(): bool
    {
        return true;
    }

    public function isInline(): bool
    {
        return false;
    }

    /**
     * Sixel has no standard delete mechanism — DECSIXEL does not support
     * removing individual images after emission. Returns the empty string.
     */
    public function delete(string $imageId): string
    {
        return '';
    }

    public function dither(): Dither
    {
        return $this->dither;
    }

    /**
     * Every ctor config that changes the encoded bytes rides the
     * fingerprint — dither arms the index grid differently, maxColors
     * changes the palette, and the cell-pixel geometry resamples to a
     * different pixel canvas, so two SixelRenderers named 'sixel' with any
     * of these differing must never cross-serve a poster cache entry.
     *
     * The intensity segment appears ONLY when set — the pinned
     * default fingerprint stays byte-identical (DiskCacheKeyTest), while
     * every ordered/noise render under a non-default bias gets its own
     * cache key instead of cross-serving the 1.0-bias bytes.
     *
     * Threshold and flatten segments follow the same discipline —
     * they appear only when they deviate from the byte-frozen default.
     * The serpentine segment likewise appears only when armed.
     * The quality segment likewise appears ONLY when armed — the
     * pinned default fingerprint stays byte-identical (bias and alpha-cutoff discipline).
     * The autoLevels segment likewise appears only when armed.
     * The quirks segment appears ONLY when the terminal was actually
     * consulted — a queried quirks=0 differs from the frozen null default
     * (it earns the parking newline), so the two must never share a cache
     * key; the null default keeps every pinned fingerprint byte-identical.
     */
    public function configFingerprint(): string
    {
        return 'dither=' . $this->dither->value
            . '|maxColors=' . $this->maxColors
            . '|cellWidth=' . $this->cellWidth
            . '|cellHeight=' . $this->cellHeight
            . ($this->intensity === null ? '' : '|intensity=' . $this->intensity)
            . ($this->alphaThreshold === self::DEFAULT_ALPHA_THRESHOLD
                ? ''
                : '|alphaThreshold=' . $this->alphaThreshold)
            . ($this->flattenBackground === null
                ? ''
                : sprintf('|flatten=#%02X%02X%02X',
                    $this->flattenBackground->r,
                    $this->flattenBackground->g,
                    $this->flattenBackground->b))
            . ($this->serpentine ? '|serpentine=1' : '')
            . ($this->mltermEdgeRows ? '|mlterm=1' : '')
            . ($this->quality === null ? '' : '|quality=' . $this->quality)
            . ($this->autoLevels ? '|autolevels=1' : '')
            . ($this->quirks === null ? '' : '|quirks=' . $this->quirks);
    }

    /**
     * A copy of this renderer using $dither, keeping its colour budget,
     * bias intensity and cell-pixel geometry — so re-tinting a configured
     * Sixel (custom maxColors or real terminal cell sizes) never silently
     * resets them.
     */
    public function withDither(Dither $dither): self
    {
        return new self(
            $dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * A copy of this renderer using $intensity as its dither bias, keeping
     * the dither algorithm, color budget and cell geometry. Refusals come
     * from the constructor's own grammar (NaN and negatives rejected by
     * name); values above 1.0 clamp to full bias, and null releases the
     * tuning entirely — back to the chafa-config default ladder, the
     * byte-frozen legacy shape.
     */
    public function withIntensity(?float $intensity): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * A copy of this renderer quantising its palette to at most
     * $maxColors entries — same keep-everything-else contract as
     * {@see withDither()}; out-of-range budgets are refused by the
     * constructor ladder before any copy exists.
     */
    public function withMaxColors(int $maxColors): self
    {
        return new self(
            $this->dither,
            $maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * The GD-alpha hole cut-off in force (0..127; 127 = only fully
     * transparent pixels are holes, the older behaviour).
     */
    public function alphaThreshold(): int
    {
        return $this->alphaThreshold;
    }

    /**
     * The flatten background in force, or null when semi-transparent
     * pixels keep their stored colour.
     */
    public function flattenBackground(): ?Color
    {
        return $this->flattenBackground;
    }

    /**
     * Copy with a different alpha threshold: pixels whose GD alpha
     * reaches `$threshold` become background holes, and the hole decision
     * happens before the pixel ever enters the palette census or the
     * diffusion stream (chafa quantize_pixel skip semantics,
     * chafa/internal/chafa-indexed-image.c:117-125 — lowered thresholds
     * also shed semi-transparent fringe colours from median-cut buckets,
     * the counterpart of chafa's MAX(alpha_threshold,1) sampler guard).
     * 127 is byte-identical to the historical `=== 127` hole test; the
     * extreme 0 declares every pixel (opaque included) a hole — legal, but
     * the encode paints nothing.
     */
    public function withAlphaThreshold(int $threshold): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $threshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * Opt-in pre-sampling flatten — every semi-transparent pixel
     * (0 < alpha < threshold) is composited toward `$background` inside the
     * base read, BEFORE quantisation or diffusion touch it, so the encoder
     * dithers the colour the terminal will actually show instead of the raw
     * un-premultiplied fringe (which is typically near-black — the
     * dark-halo defect). `null` (default) disables flattening entirely.
     */
    public function withFlatten(?Color $background): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $background,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * True when the diffusion walk snakes (odd rows reversed).
     */
    public function serpentine(): bool
    {
        return $this->serpentine;
    }

    /**
     * Copy with the serpentine scan armed. Only diffusion dithers are
     * affected — Ordered is a position-taken bias and None has no walk to
     * reverse, so both render byte-identically with or without it.
     */
    public function withSerpentine(bool $serpentine = true): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * True when the mlterm first/last-row quirk is armed.
     */
    public function mltermEdgeRows(): bool
    {
        return $this->mltermEdgeRows;
    }

    /**
     * Copy with the mlterm edge-band quirk armed. The quirk only ever
     * fires on a canvas that carries the transparent background register
     * (offset 1) whose global first or last band encodes to nothing at all;
     * those bands then draw a full-width zero-bit run on register 0 so the
     * graphics position advances across the whole row. Off by default until
     * the TermDb table can select it per terminal.
     */
    public function withMltermEdgeRows(bool $mltermEdgeRows = true): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * Copy sized to a probed terminal cell rather than the constructor's
     * conventional 10×20.
     *
     * A sixel canvas is `width·cellWidth` by `rows·cellHeight` pixels, so the
     * pair decides how many source pixels land in each graphics cell. Every
     * {@see Capability} that came from a real DECtST/term-echo probe carries
     * the terminal's answer, yet the selection path used to build the renderer
     * with the defaults regardless — on a terminal reporting 8×16, say, that
     * painted a 25% oversized canvas for its own cell grid. The default stays
     * 10×20 so a never-probed {@see Capability::universal()} renders exactly
     * the bytes it always did.
     *
     * @param int $cellWidth  Pixel width of one terminal cell (must be > 0)
     * @param int $cellHeight Pixel height of one terminal cell (must be > 0)
     */
    public function withCellSize(int $cellWidth, int $cellHeight): self
    {
        if ($cellWidth <= 0 || $cellHeight <= 0) {
            throw new \InvalidArgumentException(Lang::t('sixel.cell_size_out_of_range', [
                'cellWidth'  => $cellWidth,
                'cellHeight' => $cellHeight,
            ]));
        }

        return new self(
            $this->dither,
            $this->maxColors,
            $cellWidth,
            $cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * Copy armed from a terminal-database quirks bitmask
     * ({@see TermInfo::QUIRK_*}). Two chicle consumers re-home here:
     * QUIRK_MLTERM_EDGE_ROWS arms the full-width edge-band forcing
     * (the flag's "auto-enabling belongs to the TermDb capability
     * table" home promised in its docblock), and the ABSENCE of
     * QUIRK_SIXEL_OVERSHOOT on a KNOWN terminal makes the encoder append
     * the parking newline chafa writes at chafa.c:445-451 — a terminal
     * with the quirk parks its own cursor a row below the final band and
     * needs nothing extra. Passing QUIRK_NONE is a positive fact ("chain
     * consulted, no quirks") and still earns the parking newline; only
     * the never-polled null default keeps the legacy bytes frozen.
     */
    public function withQuirks(?int $quirks): self
    {
        if ($quirks !== null && ($quirks & ~TermInfo::ALL_QUIRKS) !== 0) {
            throw new \InvalidArgumentException(Lang::t('sixel.unknown_quirk_bits', ['quirks' => $quirks]));
        }

        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows
                || ($quirks !== null && ($quirks & TermInfo::QUIRK_MLTERM_EDGE_ROWS) !== 0),
            $this->quality,
            $this->autoLevels,
            $quirks,
        );
    }

    /**
     * The armed quirks mask, null when the terminal was never
     * consulted (the byte-frozen default).
     */
    public function quirks(): ?int
    {
        return $this->quirks;
    }

    /**
     * Whether one `QUIRK_*` bit is armed. Null quirks answers false
     * for every bit — no facts, no quirk-driven bytes.
     */
    public function hasQuirk(int $quirk): bool
    {
        return $this->quirks !== null && ($this->quirks & $quirk) === $quirk;
    }

    /**
     * The parking newline chafa.c:445-451 appends after sixel output
     * when the terminal is KNOWN not to overshoot its cursor. Returns ''
     * for the frozen null default and for overshooting terminals.
     */
    public function parkingNewline(): string
    {
        return $this->needsParkingNewline() ? "\n" : '';
    }

    private function needsParkingNewline(): bool
    {
        return $this->quirks !== null
            && ($this->quirks & TermInfo::QUIRK_SIXEL_OVERSHOOT) === 0;
    }

    /**
     * The PNN quality rung in force (1-9), or null when the renderer
     * quantises with median-cut — the byte-frozen default.
     */
    public function quality(): ?int
    {
        return $this->quality;
    }

    /**
     * Chafa's `--preprocessing` auto-levels in force — the
     * fast-intensity histogram bounds, per-channel stretch, and Rec.709
     * saturation lift run before the palette census (see
     * {@see LevelsStretch()}). Default OFF: every byte-frozen digest
     * predates the pass.
     */
    public function autoLevels(): bool
    {
        return $this->autoLevels;
    }

    /**
     * A copy using (or not using) the auto-levels pass, keeping every
     * other dial.
     */
    public function withAutoLevels(bool $autoLevels = true): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $this->quality,
            $autoLevels,
            $this->quirks,
        );
    }

    /**
     * Copy on a different rung of the chafa -w ladder (1-9). Arming it
     * routes palette construction through {@see Quantizer} when the sample
     * census outweighs the colour budget; every other setting rides along.
     * The default path never calls this, so default bytes are untouched.
     */
    public function withQuality(int $quality): self
    {
        return new self(
            $this->dither,
            $this->maxColors,
            $this->cellWidth,
            $this->cellHeight,
            $this->intensity,
            $this->alphaThreshold,
            $this->flattenBackground,
            $this->serpentine,
            $this->mltermEdgeRows,
            $quality,
            $this->autoLevels,
            $this->quirks,
        );
    }

    /**
     * The maximum number of colors in the quantized Sixel palette.
     *
     * The Sixel protocol supports at most 256 colors. Values below 256
     * invoke the 256-color fallback — useful for terminals that advertise
     * Sixel but have limited truecolor support.
     */
    public function maxColors(): int
    {
        return $this->maxColors;
    }

    /**
     * The Ordered/Noise dither bias in force (0.0..1.0), or null when the
     * renderer runs the chafa-config default ladder untouched.
     */
    public function intensity(): ?float
    {
        return $this->intensity;
    }

    // ─── Pixel extraction ─────────────────────────────────────────────────────

    /**
     * Quick full-canvas scan for any pixel at or above the alpha threshold
     * (GD alpha >= 127 at the default = fully transparent).
     *
     * With the default threshold only exact-127 pixels qualify, so the
     * background-register decision stays byte-identical to the older
     * scan; a lowered threshold additionally counts semi-transparent pixels
     * as holes (they will not be painted), keeping this census in lockstep
     * with the hole mask in {@see indexRows()}. The scan short-circuits on
     * the first hit — opaque images pay one pass of cheap integer tests, and
     * only transparent ones pay the palette shift.
     */
    private function hasTransparentPixels(\GdImage $img): bool
    {
        $w = imagesx($img);
        $h = imagesy($img);
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ((imagecolorat($img, $x, $y) >> 24) >= $this->alphaThreshold) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Collect up to $max representative pixels by striding over the image, for
     * building the palette. Sampling instead of reading every pixel keeps
     * median-cut cheap on the larger pixel canvas.
     *
     * @param int $offset 1 when a background register is reserved — pixels at
     *                    or above the alpha threshold are holes, carry no
     *                    colour, and must not dilute the median-cut buckets
     *                    (chafa's sample_to_bins_impl drops exactly
     *                    these, chafa/internal/chafa-palette.c:569).
     * @return list<array{int,int,int}>
     */
    private function samplePixels(\GdImage $img, int $max, int $offset = 0): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $total = $w * $h;
        $step = $total > $max ? (int) ceil($total / $max) : 1;

        $pixels = [];
        $i = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if (($i++ % $step) !== 0) {
                    continue;
                }
                // The canvas is truecolor, so imagecolorat returns a packed
                // 0xAARRGGBB int — extract channels directly rather than paying for
                // an imagecolorsforindex associative-array allocation per pixel.
                $rgb = imagecolorat($img, $x, $y);
                $alpha = ($rgb >> 24) & 0xFF;
                // ORDERING LAW: the hole census runs FIRST — a pixel at
                // or above the threshold never enters the sample, whether or
                // not flattening is armed (flatten composites toward the bg
                // for the terminal to PAINT; holes are never painted).
                if ($offset === 1 && $alpha >= $this->alphaThreshold) {
                    continue;
                }
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;
                // Semi-transparent survivors are flattened onto the
                // background here, before quantisation — the palette learns
                // the colours the encoder will actually emit.
                if ($this->flattenBackground !== null && $alpha > 0) {
                    [$r, $g, $b] = $this->flattenOnto($r, $g, $b, $alpha, $this->flattenBackground);
                }
                $pixels[] = [$r, $g, $b];
            }
        }

        return $pixels;
    }

    /**
     * Src-over composite of one pixel's RGB toward the flatten
     * background, on GD's inverted alpha scale (0 = opaque, 127 = fully
     * transparent), so background weight is `alpha / 127`.
     *
     * The arithmetic moved to {@see Ditherer::flattenOnto()} — the
     * encoder's palette census and the Ditherer's base read must composite
     * identically, so the formula lives once. This private static stays as
     * the samplePixels-side call shape its structural ordering pin reads.
     *
     * @return array{int,int,int}
     */
    private static function flattenOnto(int $r, int $g, int $b, int $alpha, Color $bg): array
    {
        return Ditherer::flattenOnto($r, $g, $b, $alpha, $bg);
    }

    // ─── Quantizer ────────────────────────────────────────────────────────────

    /**
     * Median-cut quantizer, range-carrying split.
     *
     * Every bucket enters the loop already knowing its per-channel ranges,
     * so largestBucketIndex reads the cache instead of rescanning all buckets
     * per iteration, and each split recomputes only its two children (the old
     * rescan was O(splits x pixels); this is O(pixels + 2 x splits x child)).
     * Selection order, tie-break and within-bucket pixel order are unchanged,
     * so the palette is byte-identical to the rescan variant — pinned by the
     * sixel fixture suite and the fixed-seed equality pin in
     * Sixel256FallbackTest::testMedianCutRangeCacheMatchesNaiveRescan.
     *
     * @param list<array{int,int,int}> $pixels
     * @return list<array{int,int,int}>  RGB palette, max 256 entries
     */
    private function medianCut(array $pixels, int $maxColors): array
    {
        $maxColors = max(1, min(256, $maxColors));

        if ($pixels === []) {
            return [[0, 0, 0]];
        }

        /** @var list<list<array{int,int,int}>> */
        $buckets = [$pixels];
        /** @var list<array{int,int,int}> index-parallel [rRange, gRange, bRange] cache */
        $ranges = [$this->bucketChannelRanges($pixels)];

        $bucketCount = count($buckets);
        while ($bucketCount < $maxColors) {
            $largestIdx = $this->largestBucketIndex($buckets, $ranges);
            if ($largestIdx === null) {
                break;
            }
            $split = $this->splitBucket($buckets[$largestIdx], $ranges[$largestIdx]);
            if ($split === null) {
                break;
            }
            array_splice($buckets, $largestIdx, 1, [$split[0], $split[1]]);
            array_splice($ranges, $largestIdx, 1, [$split[2], $split[3]]);
            $bucketCount = count($buckets);
        }

        return array_map(
            fn(array $bucket): array => $this->avgBucket($bucket),
            $buckets
        );
    }

    /**
     * Palette construction router.
     *
     * Median-cut stays the default AND the fallback: it wins whenever the
     * quality dial is unarmed, the census is empty, or the sample stream
     * carries no merge mass to exploit (one sample per requested colour or
     * fewer — a histogram cannot compress what is already sparse). Only an
     * armed dial with surplus samples routes to the PNN quantiser, where
     * chafa's -w rung selects the histogram depth. The default render thus
     * never reaches Quantizer and its bytes are frozen as before.
     *
     * @param list<array{int,int,int}> $samples
     * @return list<array{int,int,int}>
     */
    private function buildPalette(array $samples, int $budget): array
    {
        if ($this->quality === null || $samples === [] || count($samples) <= max(1, $budget)) {
            return $this->medianCut($samples, $budget);
        }

        return Quantizer::build($samples, $budget, Quantizer::bitsForQuality($this->quality));
    }

    /**
     * @param list<list<array{int,int,int}>> $buckets
     * @param list<array{int,int,int}>       $ranges index-parallel per-channel ranges
     */
    private function largestBucketIndex(array $buckets, array $ranges): ?int
    {
        $largestIdx   = null;
        $largestRange = -1;

        foreach ($buckets as $idx => $bucket) {
            if (count($bucket) < 2) {
                continue;
            }
            $range = $ranges[$idx][0] + $ranges[$idx][1] + $ranges[$idx][2];
            if ($range > $largestRange) {
                $largestRange = $range;
                $largestIdx   = $idx;
            }
        }

        return $largestIdx;
    }

    /**
     * @param list<array{int,int,int}> $bucket
     * @param array{int,int,int}       $channelRanges the bucket's cached [rRange, gRange, bRange]
     * @return array{0:list<array{int,int,int}>,1:list<array{int,int,int}>,2:array{int,int,int},3:array{int,int,int}}|null
     *         [left, right, left channel ranges, right channel ranges]
     */
    private function splitBucket(array $bucket, array $channelRanges): ?array
    {
        if (count($bucket) < 2) {
            return null;
        }

        [$rRange, $gRange, $bRange] = $channelRanges;

        if ($rRange === 0 && $gRange === 0 && $bRange === 0) {
            return null;
        }

        $axis = $rRange >= $gRange && $rRange >= $bRange ? 0
            : ($gRange >= $bRange ? 1 : 2);

        usort($bucket, static fn(array $a, array $b): int => $a[$axis] <=> $b[$axis]);
        $mid = (int) floor(count($bucket) / 2);

        $a = array_slice($bucket, 0, $mid);
        $b = array_slice($bucket, $mid);

        if ($a === [] || $b === []) {
            return null;
        }

        return [$a, $b, $this->bucketChannelRanges($a), $this->bucketChannelRanges($b)];
    }

    /**
     * Per-channel [rRange, gRange, bRange] of a bucket — computed once per
     * bucket at creation and read by largestBucketIndex (as a sum) and
     * splitBucket (to pick the axis) instead of being rescanned per pass.
     *
     * @param list<array{int,int,int}> $bucket
     * @return array{int,int,int}
     */
    private function bucketChannelRanges(array $bucket): array
    {
        $minR = $maxR = $bucket[0][0];
        $minG = $maxG = $bucket[0][1];
        $minB = $maxB = $bucket[0][2];
        foreach ($bucket as $px) {
            if ($px[0] < $minR) { $minR = $px[0]; }
            if ($px[0] > $maxR) { $maxR = $px[0]; }
            if ($px[1] < $minG) { $minG = $px[1]; }
            if ($px[1] > $maxG) { $maxG = $px[1]; }
            if ($px[2] < $minB) { $minB = $px[2]; }
            if ($px[2] > $maxB) { $maxB = $px[2]; }
        }
        return [$maxR - $minR, $maxG - $minG, $maxB - $minB];
    }

    /** @param list<array{int,int,int}> $bucket */
    private function avgBucket(array $bucket): array
    {
        $sumR = $sumG = $sumB = 0;
        foreach ($bucket as $px) {
            $sumR += $px[0];
            $sumG += $px[1];
            $sumB += $px[2];
        }
        $n = count($bucket);
        return [
            (int) round($sumR / $n),
            (int) round($sumG / $n),
            (int) round($sumB / $n),
        ];
    }

    // ─── Index grid (lazy, rolling-window) ────────────────────────────────────

    /**
     * Thin delegate onto {@see Ditherer::indexRows()} — the shared
     * dithering stage the block/character renderers ride too. The texture is
     * built here because its magnitude is this renderer's palette-depth
     * knowledge (BASE_INTENSITY_* ladder, chafa-canvas.c:591-614); every
     * walk/quantisation decision lives verbatim in the Ditherer, pinned by
     * tests/Dither/DithererTest.php against the pre-refactor arm digests.
     *
     * Signature is preserved for the streaming encoder above and for the
     * reflection-pinned probes in the suite (SixelSerpentineTest,
     * OrderedTextureTest, SixelRendererTest).
     *
     * @param list<array{int,int,int}> $palette
     * @param int $offset 1 when register 0 is the transparent background.
     * @param int $yOrigin Absolute pixel row of this call's row 0
     *                    (texture phase; see the Ditherer docblock).
     * @return \Generator<int, list<int>>
     */
    private function indexRows(\GdImage $img, array $palette, Dither $dither, int $offset, int $yOrigin = 0): \Generator
    {
        $texture = match ($dither) {
            Dither::Ordered => OrderedTexture::bayer16($this->orderedTextureMagnitude()),
            Dither::Noise   => OrderedTexture::blueNoise64($this->noiseTextureMagnitude()),
            default         => null,
        };

        yield from (new Ditherer(
            dither: $dither,
            texture: $texture,
            intensity: $this->intensity,
            alphaThreshold: $this->alphaThreshold,
            flattenBackground: $this->flattenBackground,
            serpentine: $this->serpentine,
        ))->indexRows($img, $palette, $offset, $yOrigin);
    }

    /**
     * Ordered bias magnitude — chafa folds the depth base into
     * the config intensity before reaching chafa_dither_init()
     * (chafa-canvas.c:591-614: `dither_intensity * config.dither_intensity`,
     * then `chafa_gen_bayer_matrix (TEXTURE_DIM, intensity)`), so this is
     * base(maxColors) × user(null = 1.0). The base is a pure function of
     * maxColors — pinned by SixelIntensityTest per chafa-canvas.c:56-59.
     */
    private function orderedTextureMagnitude(): float
    {
        return $this->orderedDepthBase() * ($this->intensity ?? 1.0);
    }

    /** The depth rung of the ordered ladder (see BASE_INTENSITY_*). */
    private function orderedDepthBase(): float
    {
        return match (true) {
            $this->maxColors > 16 => self::BASE_INTENSITY_256C,
            $this->maxColors > 8  => self::BASE_INTENSITY_16C,
            $this->maxColors > 2  => self::BASE_INTENSITY_8C,
            default               => self::BASE_INTENSITY_FGBG,
        };
    }

    /**
     * Noise bias magnitude — chafa's chafa_dither_init() NOISE arm,
     * `chafa_gen_noise_matrix (dither->intensity * 0.1f)`, with the base
     * intensity left at 1.0: chafa-canvas.c (:591-614) applies the depth
     * ladder to ORDERED only, so Noise never sees a maxColors-derived
     * factor (pinned by SixelIntensityTest).
     */
    private function noiseTextureMagnitude(): float
    {
        return Ditherer::noiseMagnitude($this->intensity);
    }


    // ─── Sixel encoding ───────────────────────────────────────────────────────

    /**
     * Removed the private linear nearestColor walk: the block-centre memo's miss
     * handler rides the shared PaletteIndex instead, and a fourth
     * nearest-path in this file is banned by the single-implementation law.
     */

    /**
     * @param list<array{int,int,int}> $palette
     * @param int $offset 1 when register 0 is reserved for the transparent
     *                    background — palette entries then live at 1..N.
     */
    private function emitPalette(array $palette, int $offset = 0): string
    {
        $out = '';
        foreach ($palette as $i => [$r, $g, $b]) {
            $out .= Ansi::sixelColorIntroducer($i + $offset, $r, $g, $b);
        }
        return $out;
    }

    /**
     * Encode one 6-pixel-tall band.
     *
     * @param list<list<int>>          $grid
     * @param list<array{int,int,int}> $palette
     * @param int $offset 1 when register 0 is the transparent background —
     *                    index 0 cells are holes and get no colour pass.
     */
    private function emitBand(
        array $grid,
        int $bandTop,
        int $bandBottom,
        int $width,
        array $palette,
        int $offset = 0,
    ): string {
        // Band-diff: one sweep builds a per-colour column bitset
        // (palette index → column → 6-row mask), replacing the old two-pass
        // shape (discovery walk, then a per-colour full-width re-walk). The
        // emitted bytes are the same by construction: a column absent from a
        // colour's mask carries bits 0, exactly the value the per-colour walk
        // recomputed for it. Grid rows are full-width by construction
        // (indexRows materialises every column via array_fill), so the old
        // `?? []` / `?? 0` defensives were unreachable and are dropped.
        /** @var array<int, array<int, int>> $masks */
        $masks = [];
        $activeColors = [];
        for ($row = $bandTop; $row < $bandBottom; $row++) {
            $bit = 1 << ($row - $bandTop);
            foreach ($grid[$row] as $col => $pal) {
                if ($offset === 1 && $pal === 0) {
                    continue; // hole: paints no colour register
                }
                $masks[$pal][$col] = ($masks[$pal][$col] ?? 0) | $bit;
                $activeColors[$pal] = true;
            }
        }

        if ($activeColors === []) {
            return '';
        }

        $out = '';
        $first = true;

        foreach (array_keys($activeColors) as $palIndex) {
            // Each colour pass starts back at the band's left edge. `$` is a
            // graphics carriage-return; the colours overlay on the same 6-row
            // band rather than printing one after another.
            if (!$first) {
                $out .= '$';
            }
            $first = false;

            $out .= Ansi::sixelColorSelect($palIndex);
            $out .= $this->emitBandRuns($masks[$palIndex], $width);
        }

        return $out;
    }

    /**
     * Feed the stored (column → bitmask) sparse mask through the RLE run
     * state machine as the identical per-column bit sequence the full-width
     * walk used to produce: gaps answer bits 0, stored columns answer their
     * mask, and the tail to $width closes the band.
     *
     * @param array<int, int> $cols column index → 6-row bitmask (only stored
     *                              where at least one row paints)
     */
    private function emitBandRuns(array $cols, int $width): string
    {
        ksort($cols, SORT_NUMERIC);

        $out = '';
        $runCount = 0;
        $prevBits = -1;

        $feed = function (int $bits, int $len) use (&$out, &$runCount, &$prevBits): void {
            if ($bits === $prevBits) {
                $runCount += $len;
                return;
            }
            if ($runCount > 0) {
                $out .= $this->emitRle($prevBits, $runCount);
            }
            $prevBits = $bits;
            $runCount = $len;
        };

        $col = 0;
        foreach ($cols as $mCol => $bits) {
            if ($mCol > $col) {
                $feed(0, $mCol - $col);
            }
            $feed($bits, 1);
            $col = $mCol + 1;
        }
        if ($col < $width) {
            $feed(0, $width - $col);
        }

        if ($runCount > 0) {
            $out .= $this->emitRle($prevBits, $runCount);
        }

        return $out;
    }

    /**
     * One sixel data byte = `bits + 63` (printable range 63-126), run-length
     * encoded per chafa's `format_schar_reps`
     * (chafa/internal/chafa-sixel-renderer.c:218-251): counts of 4..254 ride
     * as `!count byte`, runs of 255 or more split into repeated `!255`
     * chunks plus remainder, and runs of 1..3 stay bare literals (since
     * an uncapped `!900` is illegal SIXEL and corrupts the band on real
     * decoders).
     *
     * Shared home: the split rule lives in {@see Ansi::sixelRle()}
     * (sugar-core) so this band encoder and the palette-column helper can
     * never drift.
     */
    private function emitRle(int $bits, int $count): string
    {
        return Ansi::sixelRle($bits, $count);
    }
}
