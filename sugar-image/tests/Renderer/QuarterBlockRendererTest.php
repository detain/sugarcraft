<?php

declare(strict_types=1);

namespace SugarCraft\Image\Tests\Renderer;

use PHPUnit\Framework\TestCase;
use SugarCraft\Image\DecodedImageCache;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\Renderer\QuarterBlockRenderer;
use SugarCraft\Image\Symbol\CanvasMode;

final class QuarterBlockRendererTest extends TestCase
{
    private QuarterBlockRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new QuarterBlockRenderer();
    }

    public function testRendersExpectedBytesFor4x4Fixture(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');
        $expected = file_get_contents(__DIR__ . '/../../tests/fixtures/expected_quarterblock.txt');

        $out = $this->renderer->render($image, 4, 4);

        $this->assertSame($expected, $out);
    }

    public function testNegativeWidthThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, -1, 4);
    }

    public function testZeroWidthThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, 0, 4);
    }

    public function testNegativeHeightThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, 4, -1);
    }

    public function testZeroHeightThrows(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');

        $this->expectException(\InvalidArgumentException::class);
        $this->renderer->render($image, 4, 0);
    }

    public function testNameReturnsQuarterblock(): void
    {
        $this->assertSame('quarterblock', $this->renderer->name());
    }

    public function testSupportsAlphaReturnsFalse(): void
    {
        $this->assertFalse($this->renderer->supportsAlpha());
    }

    public function testRenderWidthOnlyDerivesHeightFromAspectRatio(): void
    {
        // 4x4 fixture has aspect ratio 1.0. A square source in a square-ish
        // display box needs round(4 / (1·2)) = 2 cell rows, because each cell
        // is about twice as tall as it is wide.
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');
        $outAuto = $this->renderer->render($image, 4);

        $outExplicit = $this->renderer->render($image, 4, 2);

        $this->assertSame($outExplicit, $outAuto);
    }

    public function testCheckerboardAt1x1ProducesOneLine(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/checkerboard_qb.png');
        $out = $this->renderer->render($image, 1, 1);

        // Single cell: no linebreak separator.
        $this->assertSame(0, substr_count($out, "\n"));
        // Output must never contain a carriage return (TUI uses \n only).
        $this->assertStringNotContainsString("\r", $out);
    }

    public function testCheckerboardAt4x4ProducesThreeLineSeparators(): void
    {
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/checkerboard_qb.png');
        $out = $this->renderer->render($image, 4, 4);

        // 4 cells per row × 4 rows = 4 lines → 3 \n separators.
        $this->assertSame(3, substr_count($out, "\n"));
        // Output must never contain a carriage return (TUI uses \n only).
        $this->assertStringNotContainsString("\r", $out);
    }

    public function testFromStringProducesIdenticalOutput(): void
    {
        $bytes = file_get_contents(__DIR__ . '/../../tests/fixtures/4x4_qb.png');
        $imageFromFile = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');
        $imageFromString = ImageSource::fromString($bytes);

        $outFile   = $this->renderer->render($imageFromFile, 4, 4);
        $outString = $this->renderer->render($imageFromString, 4, 4);

        $this->assertSame($outFile, $outString);
    }

    public function testMosaicQuarterBlockMatchesDirectRenderer(): void
    {
        $mosaic = Mosaic::builder()
            ->withRenderer(new QuarterBlockRenderer())
            ->build();
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');

        $mosaicOut = $mosaic->render($image, 4, 4);
        $directOut = (new QuarterBlockRenderer())->render($image, 4, 4);

        $this->assertSame($directOut, $mosaicOut);
    }

    /**
     * Exhaustive search must beat the retired 1-step 2-means on the
     * survey's mis-choice cell (chafa campaign survey A-03, :60-72): UL=0,
     * UR=200, LL=200, LR=100 grays. The old heuristic's most-distant seeds
     * {0,200} plus the `<=` tie-to-fg rule dragged the mid-gray LR into the
     * foreground group (mask 14, fg 166, bg 0, squared error 20004); the
     * minimum-error split is {UR,LL} fg=200 vs {UL,LR} bg=50 (mask 6 ▞,
     * error 15000) — pinned as exact output bytes.
     */
    public function testExhaustiveSearchCorrectsTheSeedHeuristicMisChoice(): void
    {
        $image = $this->cellImage([
            [[0, 0, 0, 0], [200, 200, 200, 0]],
            [[200, 200, 200, 0], [100, 100, 100, 0]],
        ]);

        $out = $this->renderer->render($image, 1, 1);

        $this->assertSame(
            "\x1b[38;2;200;200;200m\x1b[48;2;50;50;50m\u{259E}\x1b[39;49m",
            $out,
        );
    }

    /**
     * On a clean two-group cell (upper row white, lower row black)
     * the exhaustive search lands on the same cell the seed heuristic chose
     * — zero-error split mask 3 (▀, fg 255,255,255 over bg 0,0,0). Pins the
     * equivalence half so the rewrite is proven to only ever improve.
     */
    public function testExhaustiveSearchAgreesWithHeuristicOnCleanSplit(): void
    {
        $image = $this->cellImage([
            [[255, 255, 255, 0], [255, 255, 255, 0]],
            [[0, 0, 0, 0], [0, 0, 0, 0]],
        ]);

        $out = $this->renderer->render($image, 1, 1);

        $this->assertSame(
            "\x1b[38;2;255;255;255m\x1b[48;2;0;0;0m\u{2580}\x1b[39;49m",
            $out,
        );
    }

    /**
     * The flat shortcut survives the rewrite — four identical quads
     * stay a solid █ with fg and bg both the cell colour (byte-stable for
     * the whole goldens corpus).
     */
    public function testFlatCellStaysSolidBlock(): void
    {
        $image = $this->cellImage([
            [[255, 0, 0, 0], [255, 0, 0, 0]],
            [[255, 0, 0, 0], [255, 0, 0, 0]],
        ]);

        $out = $this->renderer->render($image, 1, 1);

        $this->assertSame(
            "\x1b[38;2;255;0;0m\x1b[48;2;255;0;0m\u{2588}\x1b[39;49m",
            $out,
        );
    }

    /**
     * A transparent quadrant must never paint its stored RGB. The
     * old fromGdQuarter read colour bits only, so a transparent-black quad
     * became a BLACK background pen (survey A-05, chafa_improvemnts.md
     * :95-101). With three opaque quads the cell renders foreground-only:
     * mask pinned to the opaque set (UL+UR+LL = 7 = ▛), fg the average of
     * the three opaque colours (255,0,0 + 0,255,0 + 0,0,255 → 85,85,85),
     * background left terminal default. No 48;2 pen may appear at all.
     */
    public function testTransparentQuadIsAbsentFromSampleNotPaintedBlack(): void
    {
        $image = $this->cellImage([
            [[255, 0, 0, 0], [0, 255, 0, 0]],
            [[0, 0, 255, 0], [0, 0, 0, 127]],
        ]);

        $out = $this->renderer->render($image, 1, 1);

        $this->assertStringNotContainsString('48;2', $out, 'a transparent quad must not mint a background pen');
        $this->assertStringNotContainsString('48;2;0;0;0', $out, 'the A-05 bug shape: transparent black painted as black bg');
        $this->assertSame("\x1b[38;2;85;85;85m\u{259B}\x1b[39m", $out);
    }

    /**
     * Two opaque diagonal quads keep only their own corners lit —
     * fg-only mask 9 (▚) in the opaque colour, no background pen.
     */
    public function testPartiallyTransparentCellUsesFgOnlyGlyphFamily(): void
    {
        $image = $this->cellImage([
            [[255, 0, 0, 0], [0, 0, 0, 127]],
            [[0, 0, 0, 127], [255, 0, 0, 0]],
        ]);

        $out = $this->renderer->render($image, 1, 1);

        $this->assertSame("\x1b[38;2;255;0;0m\u{259A}\x1b[39m", $out);
    }

    /**
     * An all-transparent cell is a blank — a plain space with no
     * colour sequence anywhere (the old path minted a solid black █).
     */
    public function testAllTransparentCellIsBlank(): void
    {
        $image = $this->cellImage([
            [[0, 0, 0, 127], [0, 0, 0, 127]],
            [[0, 0, 0, 127], [0, 0, 0, 127]],
        ]);

        $out = $this->renderer->render($image, 1, 1);

        $this->assertSame(' ', $out);
        $this->assertStringNotContainsString("\x1b[", $out);
    }

    /**
     * Fgbg truth pin: with every quadrant snapping onto the
     * white/black reference pair, a top-black / bottom-white cell resolves
     * its orientation by the group-luma swap (the swapped split's brighter
     * pen rides the foreground) and emits NEITHER leg — CanvasMode::fgSgr
     * and CanvasMode::bgSgr both return null for Fgbg, so the terminal
     * default paints the cell. The byte output is the bare ▄ glyph with
     * zero SGR, directly contradicting the docblock's earlier claim that
     * the background leg quantizes onto the eight dark ANSI colours.
     */
    public function testFgbgSnapsToWhiteBlackAndEmitsNeitherPenLeg(): void
    {
        $image = $this->cellImage([
            [[0, 0, 0, 0], [0, 0, 0, 0]],
            [[255, 255, 255, 0], [255, 255, 255, 0]],
        ]);

        $out = $this->renderer->withCanvasMode(CanvasMode::Fgbg)->render($image, 1, 1);

        $this->assertSame("\u{2584}", $out, 'Fgbg paints the cell on terminal defaults — no pen SGR at all');
        $this->assertStringNotContainsString("\x1b[", $out, 'both fg and bg legs are null for Fgbg');
    }

    /**
     * Fgbg quantization is the white/black luma pair, not the eight
     * dark ANSI colours: a near-black 15-value lower-right quadrant snaps
     * to the same black pen as the three zero quadrants, so every one of
     * the four opaque quadrants scores identically. The 1..7 half-search
     * therefore returns a tie and the first (lowest) scored split's
     * orientation is kept unchanged at equal group luma — ▘ (UL alone,
     * mask 1) — while TrueColor, scoring raw averages, still favours the
     * solid lower-right ▗ (mask 8). The divergence of the two glyphs
     * under Fgbg is the observable fingerprint of white/black snapping.
     */
    public function testFgbgWhiteBlackSnapDivergesFromTrueColorPenScoring(): void
    {
        $image = $this->cellImage([
            [[0, 0, 0, 0], [0, 0, 0, 0]],
            [[0, 0, 0, 0], [15, 15, 15, 0]],
        ]);

        $trueColor = $this->renderer->render($image, 1, 1);
        $fgbg = $this->renderer->withCanvasMode(CanvasMode::Fgbg)->render($image, 1, 1);

        $this->assertStringContainsString("\u{2597}", $trueColor, 'TrueColor: lower-right ▗ is its own bright pen');
        $this->assertSame("\u{2598}", $fgbg, 'Fgbg: 15 snaps to the shared black pen, tie keeps ▘ with no SGR');
        $this->assertStringNotContainsString("\x1b[", $fgbg);
    }

    /**
     * Build a 2×2-pixel PNG (one quarter-block cell) from per-quadrant
     * [r,g,b,gd-alpha] rows: [[ul, ur], [ll, lr]].
     *
     * @param array{0: array{0: array{int,int,int,int}, 1: array{int,int,int,int}}, 1: array{0: array{int,int,int,int}, 1: array{int,int,int,int}}} $quads
     */
    private function cellImage(array $quads): ImageSource
    {
        $gd = imagecreatetruecolor(2, 2);
        self::assertNotFalse($gd);
        imagealphablending($gd, false);

        foreach ($quads as $y => $row) {
            foreach ($row as $x => [$r, $g, $b, $a]) {
                $color = imagecolorallocatealpha($gd, $r, $g, $b, $a);
                self::assertNotFalse($color);
                imagesetpixel($gd, $x, $y, $color);
            }
        }

        imagesavealpha($gd, true);
        $source = ImageSource::fromGd($gd, 'image/png');
        imagedestroy($gd);

        return $source;
    }

    public function testTheDecodeIsSharedAcrossRepaints(): void
    {
        // Rank 76 (008): the quarter tier is a cell-fallback painter, so the
        // same source re-enters render() on every repaint. reset() after
        // intake so the count is this render's own, not the process's.
        $image = ImageSource::fromFile(__DIR__ . '/../../tests/fixtures/4x4_qb.png');
        DecodedImageCache::reset();

        $first = $this->renderer->render($image, 4, 4);
        $this->assertSame(1, DecodedImageCache::misses(), 'the first render decodes once');

        $second = $this->renderer->render($image, 4, 4);
        $this->assertSame(1, DecodedImageCache::misses(), 'the repaint of identical bytes is a cache hit');
        $this->assertSame($first, $second, 'the shared handle answers with the same glyph bytes');
    }
}
