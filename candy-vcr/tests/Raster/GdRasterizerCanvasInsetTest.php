<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Raster;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Raster\FontLoader;
use SugarCraft\Vcr\Raster\GdRasterizer;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Cursor;
use SugarCraft\Vterm\Snapshot;
use SugarCraft\Vterm\Theme;

use function imagecolorat;
use function imagedestroy;
use function imagesx;
use function imagesy;

/**
 * P4-9a: Set Padding/Margin/MarginFill now drive the GD canvas frame.
 *
 * The pins are pixel-anchored because the whole point of the directives is
 * WHERE ink lands: the margin corner must carry the exact fill, the padding
 * band must stay the theme background even when a fill is set, and the grid
 * itself must appear shifted by exactly margin+padding. The zero-inset pin
 * guards the byte-identity law: tapes that never set an inset must not see
 * a single pixel move.
 */
final class GdRasterizerCanvasInsetTest extends TestCase
{
    private const CELL_W = 8;
    private const CELL_H = 16;
    private const FILL_RGB = 0xFF0000;

    private FontLoader $fonts;
    private Theme $theme;

    protected function setUp(): void
    {
        $this->fonts = new FontLoader();
        $this->theme = new Theme();
    }

    public function testZeroInsetsReproduceThePlainCanvasByteForByte(): void
    {
        $snapshot = $this->singleCellSnapshot(new Cell(' ', fg: 7, bg: 0));
        $rasterizer = new GdRasterizer(14, 'DejaVuSansMono', $this->theme);

        $plain = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $framed = $rasterizer->withCanvasInset(0, 0, null)->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        self::assertSame(imagesx($plain), imagesx($framed));
        self::assertSame(imagesy($plain), imagesy($framed));
        for ($y = 0; $y < imagesy($plain); $y++) {
            for ($x = 0; $x < imagesx($plain); $x++) {
                self::assertSame(
                    imagecolorat($plain, $x, $y) & 0xFFFFFF,
                    imagecolorat($framed, $x, $y) & 0xFFFFFF,
                    "zero insets moved pixel ({$x},{$y})"
                );
            }
        }

        imagedestroy($plain);
        imagedestroy($framed);
    }

    public function testMarginFillPaintsTheOuterBandAndPaddingKeepsTheThemeBackground(): void
    {
        $snapshot = $this->singleCellSnapshot(new Cell(' ', fg: 7, bg: 0));
        $rasterizer = (new GdRasterizer(14, 'DejaVuSansMono', $this->theme))
            ->withCanvasInset(marginPx: 4, paddingPx: 3, marginFillRgb: self::FILL_RGB);

        $image = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $background = $this->theme->color($this->theme->defaultBg);

        // Outer band: every corner of the margin ring carries the exact fill.
        foreach ([[0, 0], [3, 3], [0, 3], [3, 0]] as [$x, $y]) {
            self::assertSame(self::FILL_RGB, imagecolorat($image, $x, $y) & 0xFFFFFF, "margin corner ({$x},{$y})");
        }

        // Inner band between margin and grid: padding stays theme background.
        foreach ([[4, 4], [6, 6], [4, 6], [6, 4]] as [$x, $y]) {
            self::assertSame($background, imagecolorat($image, $x, $y) & 0xFFFFFF, "padding band ({$x},{$y})");
        }

        imagedestroy($image);
    }

    public function testTheGridLandsExactlyInsetColorAwayFromThePlainCanvas(): void
    {
        // An inked glyph, not a blank: a uniform canvas cannot show a shift.
        $cell = new Cell('A', fg: 7, bg: 0);
        $snapshot = $this->singleCellSnapshot($cell);
        $rasterizer = new GdRasterizer(14, 'DejaVuSansMono', $this->theme);

        $plain = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $framed = $rasterizer
            ->withCanvasInset(marginPx: 3, paddingPx: 2, marginFillRgb: self::FILL_RGB)
            ->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        $inset = 5;
        self::assertSame(imagesx($plain) + 2 * $inset, imagesx($framed));
        self::assertSame(imagesy($plain) + 2 * $inset, imagesy($framed));

        for ($y = 0; $y < imagesy($plain); $y++) {
            for ($x = 0; $x < imagesx($plain); $x++) {
                self::assertSame(
                    imagecolorat($plain, $x, $y) & 0xFFFFFF,
                    imagecolorat($framed, $x + $inset, $y + $inset) & 0xFFFFFF,
                    "grid pixel ({$x},{$y}) must land at the inset origin"
                );
            }
        }

        imagedestroy($plain);
        imagedestroy($framed);
    }

    public function testTheBlockCursorPaintsInsideTheInsetFrame(): void
    {
        $ink = 0xA1B2C3;
        $grid = new Buffer(1, 1);
        $grid->put(0, 0, (new Cell(' ', fg: 7, bg: 0))->withFgTruecolor($ink));
        $snapshot = new Snapshot($grid, new Cursor(0, 0, 1, true), 0.0);

        $rasterizer = (new GdRasterizer(14, 'DejaVuSansMono', $this->theme))
            ->withCanvasInset(marginPx: 6, paddingPx: 0, marginFillRgb: self::FILL_RGB);

        $image = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, true);

        // The block cursor swaps fg/bg: the cell interior carries the ink,
        // and it must sit at the inset origin, not at pixel (0,0).
        self::assertSame($ink, imagecolorat($image, 6 + 4, 0 + 8) & 0xFFFFFF);
        self::assertSame(self::FILL_RGB, imagecolorat($image, 0, 0) & 0xFFFFFF);

        imagedestroy($image);
    }

    public function testInsetsCarryThroughThemeAndFontSettersInAnyOrder(): void
    {
        // P4-9a commutativity: withTheme/withFont rebuild the clone from
        // scratch, so unless the framing rides those clones too, a chained
        // withCanvasInset(...)->withTheme(...) silently drops the bands.
        $snapshot = $this->singleCellSnapshot(new Cell(' ', fg: 7, bg: 0));

        $direct = new GdRasterizer(14, 'DejaVuSansMono', $this->theme);
        $viaChain = $direct
            ->withCanvasInset(marginPx: 5, paddingPx: 1, marginFillRgb: 0x102030)
            ->withTheme(new Theme())
            ->withFont('DejaVuSansMono', 14);

        $image = $viaChain->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        self::assertSame(
            imagesx($direct->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false)) + 12,
            imagesx($image),
            'chained setters must keep the canvas grown by 2*(margin+padding)'
        );
        self::assertSame(0x102030, imagecolorat($image, 0, 0) & 0xFFFFFF, 'the fill must survive withTheme+withFont');

        imagedestroy($image);
    }

    private function singleCellSnapshot(Cell $cell): Snapshot
    {
        $grid = new Buffer(1, 1);
        $grid->put(0, 0, $cell);

        return new Snapshot($grid, new Cursor(0, 0, 0, false), 0.0);
    }
}
