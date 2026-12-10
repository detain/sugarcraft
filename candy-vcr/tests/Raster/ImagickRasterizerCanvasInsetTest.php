<?php

declare(strict_types=1);

namespace SugarCraft\Vcr\Tests\Raster;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vcr\Raster\FontLoader;
use SugarCraft\Vcr\Raster\ImagickRasterizer;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Cursor;
use SugarCraft\Vterm\Snapshot;
use SugarCraft\Vterm\Theme;

/**
 * P4-9a: the Imagick backend frames its canvas exactly like the GD one.
 *
 * Same laws pinned through the Imagick pixel channel: zero insets change
 * nothing, the margin ring carries the exact fill, the padding ring keeps
 * the theme background, and the grid (plus the block cursor) lands at the
 * inset origin.
 */
final class ImagickRasterizerCanvasInsetTest extends TestCase
{
    private const CELL_W = 8;
    private const CELL_H = 16;
    private const FILL_RGB = 0xFF0000;

    private FontLoader $fonts;
    private Theme $theme;

    protected function setUp(): void
    {
        if (!extension_loaded('imagick')) {
            $this->markTestSkipped('ext-imagick not loaded');
        }

        $this->fonts = new FontLoader();
        $this->theme = new Theme();
    }

    public function testInsetsGrowTheCanvasAndTintOnlyTheOuterBand(): void
    {
        $snapshot = $this->blankCellSnapshot();
        $rasterizer = (new ImagickRasterizer(14, 'DejaVuSansMono', $this->theme))
            ->withCanvasInset(marginPx: 4, paddingPx: 3, marginFillRgb: self::FILL_RGB);

        $plain = (new ImagickRasterizer(14, 'DejaVuSansMono', $this->theme))
            ->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $framed = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        self::assertSame($plain->getImageWidth() + 14, $framed->getImageWidth());
        self::assertSame($plain->getImageHeight() + 14, $framed->getImageHeight());

        self::assertSame(self::FILL_RGB, $this->pixelAt($framed, 0, 0), 'outer corner carries the fill');
        self::assertSame(self::FILL_RGB, $this->pixelAt($framed, 3, 3), 'inner margin corner carries the fill');
        $background = $this->theme->color($this->theme->defaultBg);
        self::assertSame($background, $this->pixelAt($framed, 4, 4), 'padding band stays theme background');
        self::assertSame($background, $this->pixelAt($framed, 6, 6), 'padding band reaches the grid origin');

        $plain->clear();
        $framed->clear();
    }

    public function testZeroInsetsReproduceThePlainCanvasPixelForPixel(): void
    {
        $snapshot = $this->blankCellSnapshot();
        $rasterizer = new ImagickRasterizer(14, 'DejaVuSansMono', $this->theme);

        $plain = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $framed = $rasterizer->withCanvasInset(0, 0, null)->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        self::assertSame($plain->getImageWidth(), $framed->getImageWidth());
        self::assertSame($plain->getImageHeight(), $framed->getImageHeight());
        for ($y = 0; $y < $plain->getImageHeight(); $y++) {
            for ($x = 0; $x < $plain->getImageWidth(); $x++) {
                self::assertSame(
                    $this->pixelAt($plain, $x, $y),
                    $this->pixelAt($framed, $x, $y),
                    "zero insets moved pixel ({$x},{$y})"
                );
            }
        }

        $plain->clear();
        $framed->clear();
    }

    public function testTheGridLandsExactlyInsetColorAwayFromThePlainCanvas(): void
    {
        // An inked glyph, not a blank: a uniform canvas cannot show a shift.
        $grid = new Buffer(1, 1);
        $grid->put(0, 0, new Cell('A', fg: 7, bg: 0));
        $snapshot = new Snapshot($grid, new Cursor(0, 0, 0, false), 0.0);
        $rasterizer = new ImagickRasterizer(14, 'DejaVuSansMono', $this->theme);

        $plain = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $framed = $rasterizer
            ->withCanvasInset(marginPx: 3, paddingPx: 2, marginFillRgb: self::FILL_RGB)
            ->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        $inset = 5;
        for ($y = 0; $y < $plain->getImageHeight(); $y++) {
            for ($x = 0; $x < $plain->getImageWidth(); $x++) {
                self::assertSame(
                    $this->pixelAt($plain, $x, $y),
                    $this->pixelAt($framed, $x + $inset, $y + $inset),
                    "grid pixel ({$x},{$y}) must land at the inset origin"
                );
            }
        }

        $plain->clear();
        $framed->clear();
    }

    public function testTheBlockCursorPaintsInsideTheInsetFrame(): void
    {
        $ink = 0xA1B2C3;
        $grid = new Buffer(1, 1);
        $grid->put(0, 0, (new Cell(' ', fg: 7, bg: 0))->withFgTruecolor($ink));
        $snapshot = new Snapshot($grid, new Cursor(0, 0, 1, true), 0.0);

        $rasterizer = (new ImagickRasterizer(14, 'DejaVuSansMono', $this->theme))
            ->withCanvasInset(marginPx: 6, paddingPx: 0, marginFillRgb: self::FILL_RGB);

        $image = $rasterizer->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, true);

        self::assertSame($ink, $this->pixelAt($image, 10, 8), 'block cursor interior sits at the inset origin');
        self::assertSame(self::FILL_RGB, $this->pixelAt($image, 0, 0), 'the margin ring still carries the fill');

        $image->clear();
    }

    public function testInsetsCarryThroughThemeAndFontSettersInAnyOrder(): void
    {
        // P4-9a commutativity: the Imagick clone rebuilds from new self, so
        // the bands must ride withTheme/withFont or chained order would drop
        // them (the tile cache carrying along is the documented deep-clone
        // contract, unchanged here).
        $snapshot = $this->blankCellSnapshot();
        $direct = new ImagickRasterizer(14, 'DejaVuSansMono', $this->theme);

        $viaChain = $direct
            ->withCanvasInset(marginPx: 5, paddingPx: 1, marginFillRgb: 0x102030)
            ->withTheme(new Theme())
            ->withFont('DejaVuSansMono', 14);

        $plainImage = $direct->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);
        $image = $viaChain->rasterize($snapshot, self::CELL_W, self::CELL_H, $this->fonts, false);

        self::assertSame($plainImage->getImageWidth() + 12, $image->getImageWidth());
        self::assertSame(0x102030, $this->pixelAt($image, 0, 0), 'the fill must survive withTheme+withFont');

        $plainImage->clear();
        $image->clear();
    }

    private function blankCellSnapshot(): Snapshot
    {
        $grid = new Buffer(1, 1);
        $grid->put(0, 0, new Cell(' ', fg: 7, bg: 0));

        return new Snapshot($grid, new Cursor(0, 0, 0, false), 0.0);
    }

    private function pixelAt(\Imagick $image, int $x, int $y): int
    {
        // ext-imagick publishes channels as r/g/b (some builds red/green/
        // blue); accept either spelling so the read never silently zeroes.
        $color = $image->getImagePixelColor($x, $y)->getColor();

        return ((($color['red'] ?? $color['r'] ?? 0) & 0xFF) << 16)
            | ((($color['green'] ?? $color['g'] ?? 0) & 0xFF) << 8)
            | (($color['blue'] ?? $color['b'] ?? 0) & 0xFF);
    }
}
