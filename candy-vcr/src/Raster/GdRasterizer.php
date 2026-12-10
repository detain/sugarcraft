<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Raster;

use SugarCraft\Vcr\CassetteHeader;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cursor;
use SugarCraft\Vterm\Snapshot;
use SugarCraft\Vterm\Theme;

/**
 * Default rasterizer using ext-gd.
 *
 * Creates a pixel image from a terminal Snapshot by blitting
 * pre-rendered glyph tiles onto a canvas. Each cell paints with its exact
 * 24-bit colour when SGR `38;2`/`48;2` supplied one, otherwise the cell's 0-255
 * palette slot resolved through the configured {@see Theme} (via {@see CellColor})
 * so user-selected themes like TokyoNight or Dracula reach the GIF. The shared
 * {@see Glyphs} tile cache keys on the resolved colour so a truecolor cell never
 * collides with a palette cell of the same index.
 *
 * The {@see Glyphs} cache lives on the rasterizer instance so it persists
 * across snapshot calls — a typical tape rasterizes hundreds of snapshots
 * sharing the same ~50 unique (char, attrs) tuples, so per-frame caches
 * waste ~99% of the cache's value. The cache fingerprint is keyed on
 * (cellW, cellH, theme spl_object_id, fontFamily, fontSize); the
 * fingerprint changes invalidate and rebuild the cache.
 *
 * No upstream counterpart: charmbracelet/vhs screenshots a live ttyd with
 * Chromium and ffmpeg — it ships no cell-grid rasterizer. This .tape→GIF
 * pipeline is original to SugarCraft; its parity contract is the
 * charmbracelet/x/vt Cell grid it consumes.
 */
final class GdRasterizer implements Rasterizer
{
    private const DEFAULT_FONT_SIZE = 14;
    private const DEFAULT_FONT_FAMILY = 'JetBrainsMono';

    private Theme $theme;

    private ?Glyphs $glyphs = null;

    private ?string $glyphsFingerprint = null;

    /**
     * When true, the cache is rebuilt on every {@see rasterize()} call.
     * Used by the benchmark harness to measure the cache's value.
     */
    private bool $cacheDisabled = false;

    /**
     * Decorative canvas bands requested via {@see withCanvasInset()} (P4-9a):
     * the margin paints an outer band (marginFill colour when set, else the
     * theme background) and the padding an inner band always painted with the
     * theme background, exactly like upstream vhs grows the output image.
     * Both default to 0 so a rasterizer nobody inset stays byte-identical to
     * the pre-inset pipeline.
     */
    private int $marginPx = 0;
    private int $paddingPx = 0;
    private ?int $marginFillRgb = null;

    public function __construct(
        private int $fontSize = self::DEFAULT_FONT_SIZE,
        private string $fontFamily = self::DEFAULT_FONT_FAMILY,
        ?Theme $theme = null,
    ) {
        $this->theme = $theme ?? new Theme();
    }

    public function withTheme(Theme $theme): self
    {
        $clone = new self($this->fontSize, $this->fontFamily, $theme);
        $clone->cacheDisabled = $this->cacheDisabled;
        // P4-9a: canvas framing carries across derived instances too, so the
        // with* setters commute in any order.
        $clone->marginPx = $this->marginPx;
        $clone->paddingPx = $this->paddingPx;
        $clone->marginFillRgb = $this->marginFillRgb;
        return $clone;
    }

    public function withFont(string $fontFamily, ?int $fontSize = null): self
    {
        $clone = new self(
            $fontSize ?? $this->fontSize,
            $fontFamily,
            $this->theme,
        );
        $clone->cacheDisabled = $this->cacheDisabled;
        // P4-9a: canvas framing carries across derived instances too, so the
        // with* setters commute in any order.
        $clone->marginPx = $this->marginPx;
        $clone->paddingPx = $this->paddingPx;
        $clone->marginFillRgb = $this->marginFillRgb;
        return $clone;
    }

    /**
     * Ask for the decorative bands around the grid (P4-9a): `Set Margin`
     * paints the outer band in marginFill (null: the theme background) and
     * `Set Padding` the inner band always in the theme background. Immutable,
     * in the withTheme/withFont clone idiom; the glyph cache is unaffected by
     * insets — tiles never learn about canvas position — so nothing else
     * carries over. Zero on both axes keeps every frame byte-identical.
     */
    public function withCanvasInset(int $marginPx, int $paddingPx, ?int $marginFillRgb = null): self
    {
        $clone = new self($this->fontSize, $this->fontFamily, $this->theme);
        $clone->cacheDisabled = $this->cacheDisabled;
        $clone->marginPx = max(0, $marginPx);
        $clone->paddingPx = max(0, $paddingPx);
        $clone->marginFillRgb = $marginFillRgb;
        return $clone;
    }

    /**
     * Toggle the persistent Glyphs cache for benchmarking.
     * Not part of the public Rasterizer contract — callers use this to
     * measure the cache's impact via {@see scripts/bench-glyph-cache.php}.
     */
    public function setCacheDisabled(bool $disabled): void
    {
        $this->cacheDisabled = $disabled;
        if ($disabled) {
            $this->glyphs = null;
            $this->glyphsFingerprint = null;
        }
    }

    /**
     * @return array{hits: int, misses: int, evictions?: int} Counter triple from
     *         Glyphs::cacheStats(); the cache-disabled fallback reports only
     *         hits/misses, hence the optional evictions key.
     */
    public function cacheStats(): array
    {
        return $this->glyphs?->cacheStats() ?? ['hits' => 0, 'misses' => 0];
    }

    public function rasterize(Snapshot $snapshot, int $cellW, int $cellH, ?FontLoader $fonts = null, bool $renderCursor = true): \GdImage
    {
        $fonts ??= new FontLoader();
        $grid = $snapshot->grid;
        $cursor = $snapshot->cursor;
        $cols = $grid->cols;
        $rows = $grid->rows;

        $inset = $this->marginPx + $this->paddingPx;
        $width = $cols * $cellW + 2 * $inset;
        $height = $rows * $cellH + 2 * $inset;

        // Finding 011 (defensive backstop): the header door caps grids at
        // CassetteHeader::MAX_COLS_ROWS, but rasterize() is public — a direct
        // caller with a hand-built oversized Snapshot must be refused before
        // imagecreatetruecolor is asked for the allocation, not after. The
        // check runs on the GROWN canvas, so a tape that pads or margins its
        // way past the ceiling is refused by the same door (P4-9a).
        $maxPx = CassetteHeader::MAX_COLS_ROWS * 512;
        if ($width < 1 || $height < 1 || $width > $maxPx || $height > $maxPx) {
            throw new \RuntimeException(
                "Raster canvas {$width}x{$height} is outside the supported allocation limits",
            );
        }
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            throw new \RuntimeException('Failed to create canvas image');
        }

        imagesavealpha($canvas, true);
        imagealphablending($canvas, false);

        $defaultBgColor = $this->allocateColor($canvas, $this->theme->defaultBg);
        if ($this->marginPx > 0 && $this->marginFillRgb !== null) {
            // P4-9a: the margin paints its requested colour as an outer band;
            // the padding band and content area behind it stay on the theme
            // background, so the inner rect gets painted explicitly. Without
            // a margin fill (or with a zero-width margin) the canvas is one
            // flat background — the pre-inset byte path, structurally intact.
            imagefilledrectangle(
                $canvas,
                0,
                0,
                $width - 1,
                $height - 1,
                $this->allocateRgb($canvas, $this->marginFillRgb),
            );
            imagefilledrectangle(
                $canvas,
                $this->marginPx,
                $this->marginPx,
                $width - 1 - $this->marginPx,
                $height - 1 - $this->marginPx,
                $defaultBgColor,
            );
        } else {
            imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, $defaultBgColor);
        }

        $glyphs = $this->getGlyphs($cellW, $cellH, $fonts);

        for ($row = 0; $row < $rows; $row++) {
            $col = 0;
            while ($col < $cols) {
                $cell = $grid->cell($row, $col);

                // Advance by the cell-grid contract, not by
                // font metrics. The vt emulator (9a8c8879c) models a wide
                // glyph as a head cell carrying the rune plus a right-hand
                // Cell::continuation() tail — a head is wide exactly when
                // its neighbour is marked as its continuation, and a
                // continuation cell paints nothing because the head's
                // 2-cell tile already covers it. The pre-fix mb_strwidth
                // oracle was an INDEPENDENT width table and drifted from the
                // grid in both directions — regional-indicator pairs are two
                // narrow cells under vt yet wide per mbstring, while Unicode
                // reclassifications (U+2630 N→W, the r86/L5 case) flip which
                // table claims a glyph is wide. Trust the grid: the terminal
                // itself is the ground truth for what occupies which column.
                if ($cell->continuation) {
                    $col++;
                    continue;
                }
                $isWide = $col + 1 < $cols && $grid->cell($row, $col + 1)->continuation;

                $style = $this->styleFromAttrs($cell->attrs);
                $inverse = ($cell->attrs & Cell::ATTR_INVERSE) !== 0;
                $fg = $inverse ? $cell->bg : $cell->fg;
                $bg = $inverse ? $cell->fg : $cell->bg;
                // Exact 24-bit pen when the cell carries SGR 38;2/48;2, swapped the
                // same way as the palette slots under inverse; null → theme palette.
                $fgRgb = CellColor::pack($inverse ? $cell->bgRgb() : $cell->fgRgb());
                $bgRgb = CellColor::pack($inverse ? $cell->fgRgb() : $cell->bgRgb());

                if ($isWide) {
                    $tile = $glyphs->tileWide($cell->char, $fg, $bg, $style['bold'], $style['italic'], $style['underline'], $fgRgb, $bgRgb);
                } else {
                    $tile = $glyphs->tile($cell->char, $fg, $bg, $style['bold'], $style['italic'], $style['underline'], $fgRgb, $bgRgb);
                }

                $dx = $inset + $col * $cellW;
                $dy = $inset + $row * $cellH;
                imagecopy($canvas, $tile, $dx, $dy, 0, 0, imagesx($tile), imagesy($tile));

                $col += $isWide ? 2 : 1;
            }
        }

        if ($renderCursor && $cursor->visible) {
            $this->renderCursor($canvas, $cursor, $grid, $cellW, $cellH, $glyphs);
        }

        return $canvas;
    }

    /**
     * Resolve a persistent Glyphs instance for the current fingerprint.
     *
     * Theme identity uses spl_object_id — themes are immutable value
     * objects with no mutating API, so two distinct instances with
     * identical palettes still rebuild the cache. The benchmark
     * confirms this is fine: a single tape run reuses one Theme.
     */
    private function getGlyphs(int $cellW, int $cellH, FontLoader $fonts): Glyphs
    {
        $fingerprint = $this->fingerprint($cellW, $cellH);

        if ($this->cacheDisabled || $this->glyphs === null || $this->glyphsFingerprint !== $fingerprint) {
            $this->glyphs = new Glyphs($cellW, $cellH, $fonts, $this->fontFamily, $this->fontSize, $this->theme);
            $this->glyphsFingerprint = $fingerprint;
        }

        return $this->glyphs;
    }

    private function fingerprint(int $cellW, int $cellH): string
    {
        return $cellW . 'x' . $cellH . '|' . spl_object_id($this->theme) . '|' . $this->fontFamily . '|' . $this->fontSize;
    }

    /**
     * @return array{bold:bool, italic:bool, underline:bool}
     */
    private function styleFromAttrs(int $attrs): array
    {
        return [
            'bold' => (bool) ($attrs & Cell::ATTR_BOLD),
            'italic' => (bool) ($attrs & Cell::ATTR_ITALIC),
            'underline' => (bool) ($attrs & Cell::ATTR_UNDERLINE),
        ];
    }

    private function renderCursor(
        \GdImage $canvas,
        Cursor $cursor,
        Buffer $grid,
        int $cellW,
        int $cellH,
        Glyphs $glyphs,
    ): void {
        $row = $cursor->row;
        $col = $cursor->col;

        if ($row < 0 || $row >= $grid->rows || $col < 0 || $col >= $grid->cols) {
            return;
        }

        $cell = $grid->cell($row, $col);
        // P4-9a: the cursor box lives inside the same inset frame the tile
        // walk paints into — offset it by the bands it (and the glyphs)
        // share. Shape math below is inset-agnostic.
        $x = $this->marginPx + $this->paddingPx + $col * $cellW;
        $y = $this->marginPx + $this->paddingPx + $row * $cellH;

        // VCR-S42: a wide glyph's head owns the next column too (its
        // continuation tail) — the real terminal inverts the whole two-cell
        // box, so the cursor footprint follows the grid contract the same
        // way the tile walk above does.
        $isWide = $col + 1 < $grid->cols && $grid->cell($row, $col + 1)->continuation;

        if ($cursor->shape === 2) {
            $this->renderUnderlineCursor($canvas, $x, $y, $isWide ? 2 * $cellW : $cellW, $cellH, $cell);
            return;
        }

        if ($cursor->shape === 3) {
            $this->renderBarCursor($canvas, $x, $y, $cellW, $cellH, $cell);
            return;
        }

        $this->renderBlockCursor($canvas, $x, $y, $cellW, $cellH, $cell, $glyphs, $isWide);
    }

    private function renderBlockCursor(
        \GdImage $canvas,
        int $x,
        int $y,
        int $cellW,
        int $cellH,
        Cell $cell,
        Glyphs $glyphs,
        bool $isWide = false,
    ): void {
        $style = $this->styleFromAttrs($cell->attrs);
        // Block cursor paints the cell in reverse video — the tile's foreground is
        // the cell's background channel (and vice-versa), truecolor included.
        $tile = $isWide
            ? $glyphs->tileWide(
                $cell->char,
                $cell->bg,
                $cell->fg,
                $style['bold'],
                $style['italic'],
                $style['underline'],
                CellColor::pack($cell->bgRgb()),
                CellColor::pack($cell->fgRgb()),
            )
            : $glyphs->tile(
                $cell->char,
                $cell->bg,
                $cell->fg,
                $style['bold'],
                $style['italic'],
                $style['underline'],
                CellColor::pack($cell->bgRgb()),
                CellColor::pack($cell->fgRgb()),
            );
        imagecopy($canvas, $tile, $x, $y, 0, 0, imagesx($tile), imagesy($tile));
    }

    private function renderUnderlineCursor(
        \GdImage $canvas,
        int $x,
        int $y,
        int $cellW,
        int $cellH,
        Cell $cell,
    ): void {
        $color = $this->allocateRgb($canvas, $this->cursorRgb($cell));
        $uy = $y + (int) floor($cellH * 0.75);
        imagefilledrectangle($canvas, $x, $uy - 2, $x + $cellW - 1, $uy + 1, $color);
    }

    private function renderBarCursor(
        \GdImage $canvas,
        int $x,
        int $y,
        int $cellW,
        int $cellH,
        Cell $cell,
    ): void {
        $color = $this->allocateRgb($canvas, $this->cursorRgb($cell));
        $bw = max(2, (int) floor($cellW * 0.15));
        imagefilledrectangle($canvas, $x, $y, $x + $bw - 1, $y + $cellH - 1, $color);
    }

    /**
     * On-screen cursor colour as an exact 24-bit value: honour SGR 38;2 when the
     * channel the cursor paints carries it, else the theme palette with the legacy
     * "index 0 means default fg" fallback preserved for the palette path.
     */
    private function cursorRgb(Cell $cell): int
    {
        if (($cell->attrs & Cell::ATTR_INVERSE) !== 0) {
            return CellColor::foreground($cell, $this->theme);
        }

        return CellColor::pack($cell->fgRgb())
            ?? $this->theme->color($cell->fg === 0 ? $this->theme->defaultFg : $cell->fg);
    }

    private function allocateColor(\GdImage $image, int $paletteIndex): int
    {
        return $this->allocateRgb($image, $this->theme->color($paletteIndex));
    }

    /** Allocate a GD colour directly from an exact `0xRRGGBB` value. */
    private function allocateRgb(\GdImage $image, int $rgb): int
    {
        $color = imagecolorallocate($image, ($rgb >> 16) & 0xff, ($rgb >> 8) & 0xff, $rgb & 0xff);
        return $color !== false ? $color : 0;
    }
}
