<?php

declare(strict_types=1);

namespace SugarCraft\Image;

/**
 * Options for the Kitty graphics protocol renderer.
 */
final class KittyOptions
{
    /**
     * Action: "T" = transmit, "p" = place a previously transmitted image.
     */
    private const ACTION_TRANSMIT = 'T';
    private const ACTION_PLACE    = 'p';

    /**
     * The kitty graphics protocol caps any single APC frame at 4 KiB —
     * a longer frame is truncated by the terminal, corrupting the image.
     */
    public const MAX_FRAME_BYTES = 4096;

    /**
     * Default raw (pre-base64) payload bytes per data-chunk frame.
     * intdiv(4096 - 9 - 128, 4) * 3 = 2967: 9 is the data-chunk envelope
     * (APC 2 + 'G' 1 + 'm=1' 3 + ';' 1 + ST 2), 128 is reserved for
     * worst-case co-located parameters, and the result is floored to a
     * multiple of 3 so every chunk base64-encodes without '=' padding
     * (only the final chunk ever pads). Worst emitted data frame is
     * 9 + 4*ceil(2967/3) = 3965 bytes — 131 bytes of margin, above the
     * 16-byte floor the chunker requires. Mirrors chafa's raw-byte chunking in
     * chafa/internal/chafa-kitty-renderer.c build_image_chunks().
     */
    public const DEFAULT_CHUNK_BYTES = 2967;

    /**
     * Largest legal override: intdiv(4096 - 9, 4) * 3 — the envelope
     * only, no parameter margin (frame stays under the cap by 3 bytes).
     */
    public const MAX_CHUNK_BYTES = 3063;

    /**
     * Largest addressable Kitty image id: the protocol's ids are unsigned
     * 32-bit and positive (1..2^32-1 = 4294967295), with 0 held out as the
     * store-wide selector — {@see self::toArray()} refuses anything outside
     * this range.
     */
    public const MAX_IMAGE_ID = 4294967295;

    /**
     * The kitty `U` placement parameter — text/image stacking at the
     * destination of an a=p place frame. 1 composites the image UNDER the
     * text (text renders over it), 0 places it OVER the text. The original
     * place path emitted 1 unconditionally (chafa's virtual-pair default);
     * {@see self::withPlacementU()} makes the other side expressible.
     *
     * @see https://sw.kovidgoyal.net/kitty/graphics-protocol/ (placement action, U key)
     */
    public const PLACEMENT_UNDER_TEXT = 1;
    public const PLACEMENT_OVER_TEXT  = 0;

    private function __construct(
        private readonly string $action,
        private readonly int $imageId,
        private readonly int $zIndex,
        private readonly int $compress,
        private readonly int $cellWidth,
        private readonly int $cellHeight,
        private readonly int $offsetX,
        private readonly int $offsetY,
        /**
         * When true, the transmit stores the image as virtual —
         * the store frame carries U=1 (the background compositor renders
         * it UNDER the text) and a control-only a=p,U=<placement> frame
         * follows the payload chunks to place the stored image. The payload
         * itself always rides a=T data chunks; a=p never carries data.
         *
         * @see https://sw.kovidgoyal.net/kitty/graphics-protocol/ (U flag)
         */
        private readonly bool $useVirtual,
        /**
         * Raw payload bytes per data-chunk frame, already normalized to
         * a multiple of 3; null means {@see self::DEFAULT_CHUNK_BYTES}.
         */
        private readonly ?int $chunkBytes,
        /**
         * The `U` value carried by placement frames — both the a=p
         * place frame and the trailing frame of a virtual transmit pair.
         * Defaults to {@see self::PLACEMENT_UNDER_TEXT}, which is byte-
         * identical to what the renderer emitted before the value became
         * settable; {@see self::withPlacementU()} opens the over-text side.
         */
        private readonly int $placementU = self::PLACEMENT_UNDER_TEXT,
    ) {}

    /**
     * Default options: transmit image inline.
     */
    public static function transmit(int $imageId = 0): self
    {
        return new self(
            action:     self::ACTION_TRANSMIT,
            imageId:    $imageId,
            zIndex:     0,
            compress:   100,
            cellWidth:  0,
            cellHeight: 0,
            offsetX:    0,
            offsetY:    0,
            useVirtual: false,
            chunkBytes: null,
            placementU: self::PLACEMENT_UNDER_TEXT,
        );
    }

    /**
     * Place a previously transmitted virtual image.
     *
     * The destination is a cell coordinate, and the frame now carries it on
     * the spec's placement keys `X=`/`Y=` — the lowercase `x`/`y` the frame
     * used to write are the protocol's SOURCE-RECTANGLE offsets in pixels, so
     * a terminal read them as a crop of the stored image rather than as where
     * to draw it.
     *
     * @param int $imageId  The ID of the image to place (from a prior transmit with id=)
     * @param int $x        Cell offset from left (columns) — emitted as `X=`
     * @param int $y        Cell offset from top (rows) — emitted as `Y=`
     */
    public static function place(int $imageId, int $x = 0, int $y = 0): self
    {
        return new self(
            action:     self::ACTION_PLACE,
            imageId:    $imageId,
            zIndex:     0,
            compress:   100,
            cellWidth:  0,
            cellHeight: 0,
            offsetX:    $x,
            offsetY:    $y,
            useVirtual: false,
            chunkBytes: null,
            placementU: self::PLACEMENT_UNDER_TEXT,
        );
    }

    /**
     * Set z-index (stacking order, higher renders on top).
     */
    public function withZIndex(int $z): self
    {
        return new self(
            action:     $this->action,
            imageId:    $this->imageId,
            zIndex:     $z,
            compress:   $this->compress,
            cellWidth:  $this->cellWidth,
            cellHeight: $this->cellHeight,
            offsetX:    $this->offsetX,
            offsetY:    $this->offsetY,
            useVirtual: $this->useVirtual,
            chunkBytes: $this->chunkBytes,
            placementU: $this->placementU,
        );
    }

    /**
     * Request zlib compression for the PNG payload.
     *
     * Per the kitty graphics protocol, `f` is the DATA FORMAT (100 = PNG)
     * and transmission compression travels on the separate `o` key — so a
     * compressed transmit is emitted as `f=100,o=z`. (Until M2/round-LL
     * this pair wrongly spelled compression as `f=1`; the sugar-testing
     * KittyStream decoder flipped in the same change.)
     *
     * @param int $compress  100 = none (default), 1 = zlib compressed (o=z).
     *                        Any other value is inert: the wire carries no
     *                        compression LEVEL, only the zlib (o=z) signal,
     *                        and emitting `f=N` for N outside the spec's
     *                        format table would mislabel the payload.
     *                        zlib is worthwhile for large images on slow links.
     */
    public function withCompression(int $compress): self
    {
        return new self(
            action:     $this->action,
            imageId:    $this->imageId,
            zIndex:     $this->zIndex,
            compress:   $compress,
            cellWidth:  $this->cellWidth,
            cellHeight: $this->cellHeight,
            offsetX:    $this->offsetX,
            offsetY:    $this->offsetY,
            useVirtual: $this->useVirtual,
            chunkBytes: $this->chunkBytes,
            placementU: $this->placementU,
        );
    }

    /**
     * Enable virtual placement — store with a=T,U=1, then place via
     * a trailing control-only a=p,U=<placement> frame. The trailing frame's
     * U follows {@see self::withPlacementU()}; the store frame's U=1
     * is fixed because it is the background-compositor flag, not a stacking
     * choice (chafa emits `U=1` on every transmit it may later place).
     */
    public function withUseVirtual(bool $useVirtual = true): self
    {
        return new self(
            action:     $this->action,
            imageId:    $this->imageId,
            zIndex:     $this->zIndex,
            compress:   $this->compress,
            cellWidth:  $this->cellWidth,
            cellHeight: $this->cellHeight,
            offsetX:    $this->offsetX,
            offsetY:    $this->offsetY,
            useVirtual: $useVirtual,
            chunkBytes: $this->chunkBytes,
            placementU: $this->placementU,
        );
    }

    /**
     * Choose the `U` value emitted on placement frames — both an
     * explicit {@see self::place()} and the trailing frame of a virtual
     * transmit pair.
     *
     * @param int $u  {@see self::PLACEMENT_UNDER_TEXT} (1, the default —
     *                text renders over the image) or
     *                {@see self::PLACEMENT_OVER_TEXT} (0, the image covers
     *                the text at the destination).
     * @throws \InvalidArgumentException  if $u is neither 0 nor 1: the kitty
     *                spec's placement action accepts only these two values.
     */
    public function withPlacementU(int $u): self
    {
        if ($u !== self::PLACEMENT_OVER_TEXT && $u !== self::PLACEMENT_UNDER_TEXT) {
            throw new \InvalidArgumentException(
                "Kitty placement U must be 0 (over text) or 1 (under text), got {$u}"
            );
        }

        return new self(
            action:     $this->action,
            imageId:    $this->imageId,
            zIndex:     $this->zIndex,
            compress:   $this->compress,
            cellWidth:  $this->cellWidth,
            cellHeight: $this->cellHeight,
            offsetX:    $this->offsetX,
            offsetY:    $this->offsetY,
            useVirtual: $this->useVirtual,
            chunkBytes: $this->chunkBytes,
            placementU: $u,
        );
    }

    /**
     * Set the transmitted image's display extent on the wire's `s=`/`v=` keys.
     *
     * UNITS ARE PIXELS, NOT CELLS. In the kitty graphics protocol `s=` and
     * `v=` are the width and height the terminal scales the transmitted source
     * to; the cell grid is the separate `c=`/`r=` pair, which the renderer
     * fills from the render width and the aspect-derived height. The lib's own
     * raw-RGBA route has always put pixels in these slots
     * ({@see \SugarCraft\Image\Renderer\KittyRenderer::renderUncompressed()}),
     * so the wire was consistent across routes and only this spelling and its
     * first docblock called the values cells.
     * {@see self::withSourceDimensions()} is the unit-honest name for exactly
     * this behaviour; this method keeps its name because it is public API and
     * a rename is breaking.
     *
     * They were once carried on every instance but had no setter, so the
     * fields stayed 0 and `s=`/`v=` were never emitted; this is the seam that
     * made them settable.
     *
     * @param int $width   Display width in pixels (`s=`); 0 clears (terminal default).
     * @param int $height  Display height in pixels (`v=`); 0 clears (terminal default).
     * @throws \InvalidArgumentException  if either dimension is negative
     */
    public function withCellDimensions(int $width, int $height): self
    {
        if ($width < 0 || $height < 0) {
            throw new \InvalidArgumentException(
                "Cell dimensions must be non-negative, got {$width}×{$height}"
            );
        }

        return new self(
            action:     $this->action,
            imageId:    $this->imageId,
            zIndex:     $this->zIndex,
            compress:   $this->compress,
            cellWidth:  $width,
            cellHeight: $height,
            offsetX:    $this->offsetX,
            offsetY:    $this->offsetY,
            useVirtual: $this->useVirtual,
            chunkBytes: $this->chunkBytes,
            placementU: $this->placementU,
        );
    }

    /**
     * Set the transmitted image's display extent in pixels — the same `s=`/`v=`
     * pair as {@see self::withCellDimensions()}, under the name that matches
     * what the wire carries.
     *
     * @param int $width   Display width in pixels (`s=`); 0 clears.
     * @param int $height  Display height in pixels (`v=`); 0 clears.
     */
    public function withSourceDimensions(int $width, int $height): self
    {
        return $this->withCellDimensions($width, $height);
    }

    /**
     * The shared id-space law for every wire frame this options object
     * serializes into: 0 is the reserved auto-assign sentinel (the key is
     * omitted), anything negative or past the protocol's unsigned-32-bit
     * ceiling names no image and is refused rather than transmitted.
     *
     * @throws \InvalidArgumentException when $imageId is outside 0..self::MAX_IMAGE_ID
     *
     * @internal
     */
    public static function assertAddressableId(int $imageId): void
    {
        if ($imageId < 0 || $imageId > self::MAX_IMAGE_ID) {
            throw new \InvalidArgumentException(
                'Kitty image id must be 0 (terminal auto-assign) or a positive integer up to '
                . self::MAX_IMAGE_ID . ', got ' . $imageId
            );
        }
    }

    /**
     * The cell destination of a placement frame, in the spec's own keys.
     *
     * `X=`/`Y=` are cell coordinates (1-based columns/rows); zero means
     * "not set" and is omitted, which is what "place at the cursor" means.
     *
     * @internal
     * @return array<string, int|null>
     */
    public function placementCells(): array
    {
        return ['X' => $this->offsetX ?: null, 'Y' => $this->offsetY ?: null];
    }

    /**
     * Override the raw payload bytes carried per data-chunk frame.
     *
     * The transport surface is this options object; wiring the value from
     * runtime terminal capability (chafa's 63-byte Screen packets are that
     * consumer) is a later seam, not part of the chunker.
     *
     * @param int|null $chunkBytes  null restores {@see self::DEFAULT_CHUNK_BYTES};
     *                              overrides are floored to a multiple of 3 so
     *                              chunk boundaries never introduce base64 padding.
     * @throws \InvalidArgumentException  if the override is below one base64
     *                              group (3 bytes) or would push a data-chunk
     *                              frame past the 4 KiB spec cap.
     */
    public function withChunkBytes(?int $chunkBytes): self
    {
        if ($chunkBytes === null) {
            $normalized = null;
        } elseif ($chunkBytes < 3 || $chunkBytes > self::MAX_CHUNK_BYTES) {
            throw new \InvalidArgumentException(
                "Kitty chunk size must be between 3 and " . self::MAX_CHUNK_BYTES . " bytes, got {$chunkBytes}"
            );
        } else {
            $normalized = $chunkBytes - ($chunkBytes % 3);
        }

        return new self(
            action:     $this->action,
            imageId:    $this->imageId,
            zIndex:     $this->zIndex,
            compress:   $this->compress,
            cellWidth:  $this->cellWidth,
            cellHeight: $this->cellHeight,
            offsetX:    $this->offsetX,
            offsetY:    $this->offsetY,
            useVirtual: $this->useVirtual,
            chunkBytes: $normalized,
            placementU: $this->placementU,
        );
    }

    /** @internal */
    public function toArray(): array
    {
        // The id gate lives HERE rather than at the renderer doors because
        // every wire path funnels through this array: the transmit begin
        // frame, the virtual-mode place frame and the explicit place()
        // control frame all read `i` out of it. One check covers them all.
        self::assertAddressableId($this->imageId);

        return [
            'a' => $this->action,
            // Reserved-id discipline: the Kitty graphics protocol numbers
            // images from 1 and holds 0 out as the store-wide selector
            // (`a=d,i=0` deletes every image on screen), so an `i=0`
            // transmit frame names no addressable image — it is an invalid
            // frame. 0 therefore means "let the terminal auto-assign": the
            // key is omitted, the same omit-when-default shape every other
            // zero field keeps. Callers that must delete what they placed
            // pass a positive id ({@see \SugarCraft\Image\Renderer\KittyRenderer::renderFrame()}
            // refuses anything else at its own door).
            'i' => $this->imageId === 0 ? null : $this->imageId,
            'z' => $this->zIndex !== 0 ? $this->zIndex : null,
            // 'o' is the spec's transmission-compression key; 'f' stays the
            // data format and is emitted by the renderer as a constant 100.
            'o' => $this->isCompressed() ? 'z' : null,
            // `s`/`v` are PIXEL extents (see KittyOptions::withCellDimensions);
            // the cell grid is the renderer's own `c`/`r` pair.
            's' => $this->cellWidth ?: null,
            'v' => $this->cellHeight ?: null,
            // Lowercase `x`/`y` are the spec's source-rectangle pixel offsets,
            // meaningful only on a transmit that crops. A place frame's cell
            // destination travels on `X`/`Y` via {@see self::placementCells()}.
            'x' => $this->offsetX ?: null,
            'y' => $this->offsetY ?: null,
        ];
    }

    /** @internal */
    public function isCompressed(): bool
    {
        return $this->compress === 1;
    }

    /** @internal */
    public function isPlace(): bool
    {
        return $this->action === self::ACTION_PLACE;
    }

    /** @internal */
    public function useVirtual(): bool
    {
        return $this->useVirtual;
    }

    /** @internal */
    public function placementU(): int
    {
        return $this->placementU;
    }

    /** @internal */
    public function chunkBytes(): ?int
    {
        return $this->chunkBytes;
    }
}
