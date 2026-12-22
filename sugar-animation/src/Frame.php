<?php

declare(strict_types=1);

namespace SugarCraft\Animation;

/**
 * One downsampled GIF frame. Stored as a 2-D grid of RGB triples or
 * null (transparent) in cell-coordinate space (post-downsample).
 * The `Renderer` walks the grid and emits ANSI escapes per cell.
 *
 * Optionally also carries the PRE-DOWNSAMPLE composited canvas as packed
 * RGBA bytes (E-07) — the single frame representation chicle hands every
 * loader (`guint8 *` pixels, `chicle-gif-loader.c` full-canvas frames).
 * Consumers that do their own cell work (sugar-image's GIF ingress) read
 * {@see self::rgbaBytes()} instead of re-walking the lossy grid; terminal
 * players keep using `$cells`. The capture is opt-in at decode time
 * ({@see Decoder::decodeBytes()}) so plain playback pays no extra memory.
 *
 * Mirrors chicle's full-canvas frame representation (chicle-gif-loader.c `guint8 *` pixels); the cell-grid value object is original SugarCraft work (2026-12-21).
 *
 * @phpstan-type RgbCell array{0:int,1:int,2:int}
 */
final class Frame
{
    /**
     * Disposal method constants from GIF89a spec.
     * Per GCE transparency/disposal (gce-transparency-disposal):
     *   0 = none (no disposal, leave composite as-is)
     *   1 = keep  (do not dispose, leave the frame in place)
     *   2 = restore-bg (restore to background/transparent fill)
     *   3 = restore-prev (restore the canvas to its pre-frame snapshot;
     *       implemented by {@see Decoder} via DISPOSAL_PREVIOUS compositing)
     */
    public const DISPOSAL_NONE        = 0;
    public const DISPOSAL_KEEP        = 1;
    public const DISPOSAL_BACKGROUND  = 2;
    public const DISPOSAL_PREVIOUS    = 3;

    /**
     * @param list<list<array{0:int,1:int,2:int}|null>> $cells  null = transparent
     * @param int $delay  Centiseconds (1/100 s) from GIF Graphic Control Extension; 0 means no delay specified
     * @param int $disposal  Disposal method (0-3) from GIF89a Graphic Control Extension
     * @param bool $hasTransparentColor  Informational GCE metadata: the frame's
     *                       Graphic Control Extension declares a transparent
     *                       color. Paint truth stays the null cells in $cells —
     *                       the renderer never consults this flag (044).
     * @param ?string $rgba  Packed RGBA bytes (row-major, 4 bytes per pixel) of the
     *                       PRE-DOWNSAMPLE composited canvas; null when the frame was
     *                       decoded without {@see Decoder::decodeBytes()}'s
     *                       `$withCanvasRgba` capture (E-07)
     * @param int $rgbaWidth  Canvas width the $rgba buffer is sized for (0 without capture)
     * @param int $rgbaHeight Canvas height the $rgba buffer is sized for (0 without capture)
     *                       The SA-V1 -030 method reach over these props was
     *                       retired 2026-12-21 with sugar-animation-045; the
     *                       promoted properties are the single reach.
     */
    private function __construct(
        public readonly array $cells,
        public readonly int $delay = 10,
        public readonly int $disposal = self::DISPOSAL_NONE,
        public readonly bool $hasTransparentColor = false,
        public readonly ?string $rgba = null,
        public readonly int $rgbaWidth = 0,
        public readonly int $rgbaHeight = 0,
    ) {}

    /**
     * Mint a frame through the geometry door (SA-V1 -021): the optional
     * RGBA triple must AGREE. The bare constructor let any caller pair a
     * buffer with mismatched (or zero) dimensions, after which `hasRgba()`
     * answered true for a lying geometry and every byte-length consumer
     * inherited the lie. Bytes without dimensions, or dimensions without
     * bytes, are the same contradiction read from the other side — both
     * refuse at construction, so nothing downstream re-validates.
     *
     * @param list<list<array{0:int,1:int,2:int}|null>> $cells
     *
     * @throws \LogicException when the rgba buffer and its geometry disagree
     */
    public static function new(
        array $cells,
        int $delay = 10,
        int $disposal = self::DISPOSAL_NONE,
        bool $hasTransparentColor = false,
        ?string $rgba = null,
        int $rgbaWidth = 0,
        int $rgbaHeight = 0,
    ): self {
        if ($rgba === null) {
            if ($rgbaWidth !== 0 || $rgbaHeight !== 0) {
                throw new \LogicException(
                    "Frame geometry lies: rgbaWidth/rgbaHeight ($rgbaWidth x $rgbaHeight) named without an rgba buffer."
                );
            }
        } elseif ($rgbaWidth <= 0 || $rgbaHeight <= 0 || strlen($rgba) !== $rgbaWidth * $rgbaHeight * 4) {
            throw new \LogicException(sprintf(
                'Frame geometry lies: %d rgba bytes do not fill a %dx%d canvas (%d expected).',
                strlen($rgba),
                $rgbaWidth,
                $rgbaHeight,
                max(0, $rgbaWidth) * max(0, $rgbaHeight) * 4,
            ));
        }

        return new self($cells, $delay, $disposal, $hasTransparentColor, $rgba, $rgbaWidth, $rgbaHeight);
    }

    /**
     * Whether this frame carries the full-canvas RGBA capture (E-07).
     */
    public function hasRgba(): bool
    {
        return $this->rgba !== null;
    }

    /**
     * The composited frame as packed RGBA bytes — row-major, 4 bytes per
     * pixel, `->rgbaWidth × ->rgbaHeight` pixels. This is the chicle-parity
     * frame representation: lossless pixels, so a consumer can size its own
     * output at print time instead of inheriting this decoder's grid.
     *
     * Alpha mapping: the Decoder composites onto a canvas that is either
     * fully opaque or fully transparent (GIF has one transparent index), so
     * the alpha byte is 255 (opaque) or 0 (background shows through) — the
     * same contract {@see self::$cells} nulls encode, packed four times
     * tighter than the cell arrays.
     *
     * @throws \LogicException when the frame was decoded without the capture
     */
    public function rgbaBytes(): string
    {
        if ($this->rgba === null) {
            throw new \LogicException('Frame was decoded without a canvas RGBA capture; decode with $withCanvasRgba = true (Decoder::decodeBytes).');
        }

        return $this->rgba;
    }

    public function width(): int
    {
        return $this->cells === [] ? 0 : count($this->cells[0]);
    }

    public function height(): int
    {
        return count($this->cells);
    }
}
