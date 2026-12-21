<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\Renderer\HalfBlockRenderer;

final class HalfBlockRendererTest extends TestCase
{
    private HalfBlockRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new HalfBlockRenderer();
    }

    public function testRendersExpectedBytesFor4x2Fixture(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $expected = file_get_contents(__DIR__ . '/fixtures/expected_halfblock.txt');

        $out = $this->renderer->render($image, 4, 2);

        $this->assertSame($expected, $out);
    }

    public function testRendersWidthOnlyAndDerivesHeightFromAspectRatio(): void
    {
        // 4x2 fixture has aspect ratio 2.0 (4/2). A terminal cell is ~twice
        // as tall as it is wide, so a 4-cell-wide box needs round(4 / (2·2))
        // = 1 cell row to display that 2:1 source without distortion. (The
        // pre-fix derivation counted cells as square and asked for 2 rows,
        // which painted the image twice as tall as it is wide.)
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $outAuto = $this->renderer->render($image, 4);

        // Compare against the explicit (4, 1) call.
        $outExplicit = $this->renderer->render($image, 4, 1);

        $this->assertSame($outExplicit, $outAuto);
        $this->assertCount(1, explode("\n", $outAuto), 'auto height is cell rows, not pixel rows');
    }

    public function testNegativeWidthThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, -1, 2);
    }

    public function testZeroWidthThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, 0, 2);
    }

    public function testNegativeHeightThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, 4, -1);
    }

    public function testZeroHeightThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, 4, 0);
    }

    public function testNameReturnsHalfblock(): void
    {
        $this->assertSame('halfblock', $this->renderer->name());
    }

    public function testSupportsAlphaReturnsFalse(): void
    {
        $this->assertFalse($this->renderer->supportsAlpha());
    }

    public function testCheckerboardAt1x1ProducesOneHalfBlockLine(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/checkerboard.png');
        $out = $this->renderer->render($image, 1, 1);

        // Should contain exactly one ▀ (U+2580) character.
        $this->assertSame(1, preg_match_all('/\xE2\x96\x80/', $out));
        // Single-row render: no linebreak separator.
        $this->assertSame(0, substr_count($out, "\n"));
        // Output must never contain a carriage return (TUI uses \n only).
        $this->assertStringNotContainsString("\r", $out);
    }

    public function testCheckerboardAt4x3(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/checkerboard.png');
        $out = $this->renderer->render($image, 4, 3);

        // 4 cells per row × 3 rows = 3 lines → 2 \n separators.
        $this->assertSame(2, substr_count($out, "\n"));
        // Output must never contain a carriage return (TUI uses \n only).
        $this->assertStringNotContainsString("\r", $out);
        // 4 × 3 = 12 half-block glyphs.
        $this->assertSame(12, preg_match_all('/\xE2\x96\x80/', $out));
    }

    public function testFromStringProducesIdenticalOutput(): void
    {
        $bytes = file_get_contents(__DIR__ . '/fixtures/4x2.png');
        $imageFromFile = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        $imageFromString = ImageSource::fromString($bytes);

        $outFile   = $this->renderer->render($imageFromFile, 4, 2);
        $outString = $this->renderer->render($imageFromString, 4, 2);

        $this->assertSame($outFile, $outString);
    }

    public function testMosaicHalfBlockMatchesDirectRenderer(): void
    {
        $mosaic = Mosaic::halfBlock();
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');

        $mosaicOut  = $mosaic->render($image, 4, 2);
        $directOut  = (new HalfBlockRenderer())->render($image, 4, 2);

        $this->assertSame($directOut, $mosaicOut);
    }

    public function testTheDecodeIsSharedAcrossRepaints(): void
    {
        // Rank 76 (008): a still half-block pane repaints the same bytes on
        // every TUI tick. reset() after intake so the count is this render's
        // own, not the process's.
        $image = ImageSource::fromFile(__DIR__ . '/fixtures/4x2.png');
        DecodedImageCache::reset();

        $first = $this->renderer->render($image, 4, 2);
        $this->assertSame(1, DecodedImageCache::misses(), 'the first render decodes once');

        $second = $this->renderer->render($image, 4, 2);
        $this->assertSame(1, DecodedImageCache::misses(), 'the repaint of identical bytes is a cache hit');
        $this->assertSame($first, $second, 'the shared handle answers with the same cell bytes');
    }
}
