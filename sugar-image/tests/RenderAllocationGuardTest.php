<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Lang;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\Renderer\SixelRenderer;
use SugarCraft\Image\Scale;

/**
 * Destination canvases must be bounded BEFORE they are allocated: resize()'s
 * target, the Scale::None native-size cell box, and Sixel's cells × font-cell
 * pixel canvas each used to be checked (if at all) only after GD had already
 * attempted the allocation.
 *
 * @covers \SugarCraft\Image\ImageSource
 * @covers \SugarCraft\Image\Mosaic
 * @covers \SugarCraft\Image\Renderer\SixelRenderer
 */
final class RenderAllocationGuardTest extends TestCase
{
    private function png(int $w, int $h): ImageSource
    {
        $im = imagecreatetruecolor($w, $h);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return ImageSource::fromString($bytes);
    }

    public function testResizeRefusesAnOverCeilingTargetBeforeAllocating(): void
    {
        // 100 000 × 100 000 = 10 G pixels: GD would attempt (and warn on) the
        // allocation; the ceiling must refuse it first with the typed budget error.
        try {
            $this->png(4, 4)->resize(100_000, 100_000);
            $this->fail('a 10-gigapixel resize target must be refused before GD allocates');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('image_source.too_large', ['width' => 100_000, 'height' => 100_000, 'max' => ImageSource::MAX_PIXELS]), $failure->getMessage());
        }
    }

    public function testResizeHonoursALoweredCeiling(): void
    {
        $source = $this->png(4, 4)->withMaxPixels(100);
        self::assertSame([10, 10], [$source->resize(10, 10)->width, $source->resize(10, 10)->height]);

        $this->expectException(\InvalidArgumentException::class);
        $source->resize(11, 10);
    }

    public function testScaleNoneNeverWidensTheCellBoxPastTheRequest(): void
    {
        $out = Mosaic::halfBlock()->withScale(Scale::None)->render($this->png(200, 100), 10);
        $rows = explode("\n", $out);

        self::assertSame(10, mb_strlen((string) preg_replace('/\x1b\[[0-9;]*m/', '', $rows[0])));
        // 200×100 px is 2:1; in ~2:1 cells a 10-column box is 3 rows deep
        // (round(10 / (2·2))), never more than the caller asked for.
        self::assertCount(3, $rows);
    }

    public function testScaleNoneKeepsNativeSizeWhenItFits(): void
    {
        $out = Mosaic::halfBlock()->withScale(Scale::None)->render($this->png(6, 4), 40);
        $rows = explode("\n", $out);

        self::assertSame(6, mb_strlen((string) preg_replace('/\x1b\[[0-9;]*m/', '', $rows[0])));
    }

    public function testSixelCanvasIsHeldToTheSourcePixelCeiling(): void
    {
        // 4×4 source under a 10 000-pixel ceiling; a 100-cell box is a
        // 1000 × 2000 px canvas (10×20 px cells) — far past that ceiling.
        $source = $this->png(4, 4)->withMaxPixels(10_000);

        try {
            (new SixelRenderer())->render($source, 100, 100);
            $this->fail('a canvas past the source pixel ceiling must be refused');
        } catch (\InvalidArgumentException $failure) {
            $this->assertSame(Lang::t('sixel.canvas_too_large', ['width' => 1000, 'height' => 2000, 'cols' => 100, 'rows' => 100, 'max' => 10_000]), $failure->getMessage());
        }
    }

    public function testSixelCanvasCeilingDisabledWithBudget(): void
    {
        $source = $this->png(4, 4)->withMaxPixels(0);

        self::assertStringStartsWith("\x1bP", (new SixelRenderer())->render($source, 4, 2));
    }
}
