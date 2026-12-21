<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Braille;

use SugarCraft\Charts\Plot\Braille\BrailleCanvas;
use SugarCraft\Charts\Plot\Foundation\Sizer;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use PHPUnit\Framework\TestCase;

final class BrailleCanvasTest extends TestCase
{
    // ═══════════════════════════════════════════════════════════════
    // Interface conformance
    // ═══════════════════════════════════════════════════════════════

    public function testImplementsSizer(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $this->assertInstanceOf(Sizer::class, $canvas);
    }

    // ═══════════════════════════════════════════════════════════════
    // Construction
    // ═══════════════════════════════════════════════════════════════

    public function testNewCreatesCanvas(): void
    {
        $canvas = BrailleCanvas::new(40, 12);
        $this->assertNotNull($canvas);
    }

    public function testConstructorSetsPixelDimensions(): void
    {
        $canvas = BrailleCanvas::new(80, 24);
        [$w, $h] = $canvas->pixelSize();

        $this->assertSame(80, $w);
        $this->assertSame(24, $h);
    }

    public function testConstructorCalculatesCellDimensions(): void
    {
        // 80 pixels wide = 40 braille cells (each cell is 2 pixels)
        // 24 pixels tall = 6 braille cells (each cell is 4 pixels)
        $canvas = BrailleCanvas::new(80, 24);
        [$w, $h] = $canvas->innerSize();

        $this->assertSame(40, $w);
        $this->assertSame(6, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // setPoint - behavior
    // ═══════════════════════════════════════════════════════════════

    public function testSetPointReturnsNewInstance(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $updated = $canvas->setPoint(0, 0);

        $this->assertNotSame($canvas, $updated);
        // Original unchanged
        $this->assertSame(0, $canvas->cell(0, 0));
    }

    public function testSetPointOutOfBoundsNoOp(): void
    {
        $canvas = BrailleCanvas::new(10, 10);

        // Negative coordinates
        $result = $canvas->setPoint(-1, 5);
        $this->assertSame($canvas, $result); // Returns same instance (no-op)

        // Beyond width
        $result = $canvas->setPoint(10, 5);
        $this->assertSame($canvas, $result);

        // Beyond height
        $result = $canvas->setPoint(5, 10);
        $this->assertSame($canvas, $result);
    }

    public function testSetPointWithinBoundsUpdatesCell(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $updated = $canvas->setPoint(0, 0);

        // Cell (0,0) should now have bits
        $this->assertNotSame(0, $updated->cell(0, 0));
    }

    // ═══════════════════════════════════════════════════════════════
    // setPoint - coercion
    // ═══════════════════════════════════════════════════════════════

    public function testSetPointNegativeXYNoOp(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $result = $canvas->setPoint(-5, -5);

        // Should return same instance, no changes made
        $this->assertSame($canvas, $result);
    }

    public function testSetPointBeyondWidthNoOp(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $result = $canvas->setPoint(15, 5);

        $this->assertSame($canvas, $result);
    }

    public function testSetPointBeyondHeightNoOp(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $result = $canvas->setPoint(5, 15);

        $this->assertSame($canvas, $result);
    }

    // ═══════════════════════════════════════════════════════════════
    // setLine
    // ═══════════════════════════════════════════════════════════════

    public function testSetLineReturnsNewInstance(): void
    {
        $canvas = BrailleCanvas::new(20, 20);
        $updated = $canvas->setLine(0, 0, 10, 10);

        $this->assertNotSame($canvas, $updated);
    }

    public function testSetLineBresenhamAlgorithm(): void
    {
        // Horizontal line at y=0 from x=0 to x=4
        $canvas = BrailleCanvas::new(10, 10);
        $updated = $canvas->setLine(0, 0, 4, 0);

        // Should have set cells along the line
        $this->assertNotSame(0, $updated->cell(0, 0));
    }

    public function testSetLineVertical(): void
    {
        // Vertical line at x=2 from y=0 to y=8
        $canvas = BrailleCanvas::new(10, 12);
        $updated = $canvas->setLine(2, 0, 2, 8);

        // Should have cells set along the vertical
        $bits = $updated->cell(1, 0); // x=2 -> cellX=1
        $this->assertNotSame(0, $bits);
    }

    public function testSetLineDiagonal(): void
    {
        // 45-degree diagonal line from (0,0) to (8,8)
        // Each braille cell is 2×4 pixels
        // Pixels (0,0), (1,1), (2,2) → cell (0,0)
        // Pixels (2,2), (3,3) → cell (1,0)
        // Pixels (4,4), (5,5) → cell (2,1)
        // etc.
        $canvas = BrailleCanvas::new(20, 20);
        $updated = $canvas->setLine(0, 0, 8, 8);

        // Should have cells set along the diagonal
        $this->assertNotSame(0, $updated->cell(0, 0));

        // Check intermediate point at cell (1,0) where pixel (2,2) lands
        $bits = $updated->cell(1, 0);
        $this->assertNotSame(0, $bits);
    }

    // ═══════════════════════════════════════════════════════════════
    // clear
    // ═══════════════════════════════════════════════════════════════

    public function testClearReturnsNewInstance(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $canvas = $canvas->setPoint(0, 0);
        $cleared = $canvas->clear();

        $this->assertNotSame($canvas, $cleared);
    }

    public function testClearEmptiesCanvas(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $canvas = $canvas->setPoint(0, 0);
        $cleared = $canvas->clear();

        $this->assertSame(0, $cleared->cell(0, 0));
    }

    public function testClearThenSetPoint(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $canvas = $canvas->setPoint(0, 0);
        $canvas = $canvas->setPoint(1, 0);
        $cleared = $canvas->clear();

        $this->assertSame(0, $cleared->cell(0, 0));

        // Now set a new point on cleared canvas
        $newCanvas = $cleared->setPoint(5, 5);
        $this->assertNotSame(0, $newCanvas->cell(2, 1)); // x=5->cellX=2, y=5->cellY=1
    }

    // ═══════════════════════════════════════════════════════════════
    // Rendering
    // ═══════════════════════════════════════════════════════════════

    public function testRenderEmptyCanvasReturnsSpaces(): void
    {
        $canvas = BrailleCanvas::new(4, 4); // 2x1 cells
        $rendered = $canvas->render();

        // Should be 1 line of 2 spaces (4 pixels / 2 = 2 cells wide)
        $this->assertSame('  ', $rendered);
    }

    public function testRenderWithPointsRendersBraille(): void
    {
        $canvas = BrailleCanvas::new(4, 4); // 2x1 cells
        $canvas = $canvas->setPoint(0, 0); // Set top-left dot
        $rendered = $canvas->render();

        // Should contain braille character, not space
        $this->assertNotSame('  ', $rendered);
        // Should be valid UTF-8
        $this->assertNotFalse(mb_strlen($rendered, 'UTF-8'));
    }

    public function testRenderWithLineRendersBraille(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $canvas = $canvas->setLine(0, 0, 8, 0);
        $rendered = $canvas->render();

        // Should have multiple braille characters
        $this->assertNotSame('', $rendered);
        // Should not be all spaces
        $this->assertNotSame(str_repeat(' ', 80), $rendered);
    }

    public function testRenderWithColorRendersAnsi(): void
    {
        $canvas = BrailleCanvas::new(4, 4);
        $canvas = $canvas->setPoint(0, 0, Color::ansi(9)); // Red
        $rendered = $canvas->render();

        // Should contain ANSI escape codes
        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
    }

    public function testRenderWithColorEndsWithReset(): void
    {
        $canvas = BrailleCanvas::new(4, 4);
        $canvas = $canvas->setPoint(0, 0, Color::ansi(9));
        $rendered = $canvas->render();

        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Cell accumulation
    // ═══════════════════════════════════════════════════════════════

    public function testGetCellReturnsAccumulatedBits(): void
    {
        $canvas = BrailleCanvas::new(4, 4); // 1 cell
        $canvas = $canvas->setPoint(0, 0); // dot at (0,0) = bit 0x01
        $canvas = $canvas->setPoint(1, 0); // dot at (1,0) = bit 0x08

        // Cell should have combined bits
        $bits = $canvas->cell(0, 0);
        $this->assertSame(0x01 | 0x08, $bits);
    }

    public function testMultipleSetPointOnSameCellAccumulates(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $canvas = $canvas->setPoint(0, 0); // bit 0x01 (dot 1)
        $canvas = $canvas->setPoint(0, 1); // bit 0x02 (dot 2)
        $canvas = $canvas->setPoint(0, 2); // bit 0x04 (dot 3)
        $canvas = $canvas->setPoint(0, 3); // bit 0x40 (dot 7)

        $bits = $canvas->cell(0, 0);
        // Standard braille: a full left column of one cell carries dots
        // 1+2+3+7 (finding sugar-dashboard-076: the doubling table used to
        // fold rows 0/1 and 2/3 onto the SAME dots, so this accumulated to
        // 0x03 - two dots, not four. Pin flipped, disclosed.)
        $this->assertSame(0x01 | 0x02 | 0x04 | 0x40, $bits);
    }

    public function testVerticalStrokeFillsEachStackedCellNotTheNeighbours(): void
    {
        // Finding sugar-dashboard-076 acceptance: a full-height left column
        // over eight pixel rows spans TWO cells and must paint the complete
        // dot column (1+2+3+7) in EACH cell. The doubled table smeared the
        // lower half onto the upper cell's dots instead.
        $canvas = BrailleCanvas::new(10, 10);
        for ($y = 0; $y < 8; $y++) {
            $canvas = $canvas->setPoint(0, $y);
        }

        $this->assertSame(0x47, $canvas->cell(0, 0), 'upper cell carries dots 1+2+3+7');
        $this->assertSame(0x47, $canvas->cell(0, 1), 'lower cell carries the same full column');
    }

    public function testColoredAndPlainCanvasesPaintTheSameCells(): void
    {
        // Width parity (finding sugar-dashboard-076 canvas leg, closed via
        // the D-92 uncolored-branch cure, pinned here so it cannot regress):
        // color changes SGR bytes only - never the painted cell runes.
        $plain = BrailleCanvas::new(10, 10);
        $colored = BrailleCanvas::new(10, 10);
        $red = \SugarCraft\Core\Util\Color::hex('#FF0000');
        for ($y = 0; $y < 6; $y++) {
            $plain = $plain->setPoint(2, $y);
            $colored = $colored->setPoint(2, $y, $red);
        }

        $strip = static fn(string $s): string => (string) preg_replace('/\x1b\[[0-9;]*m/', '', $s);
        $this->assertSame($strip($plain->render()), $strip($colored->render()));
    }

    public function testGetCellOutOfBoundsReturnsZero(): void
    {
        $canvas = BrailleCanvas::new(10, 10);

        $this->assertSame(0, $canvas->cell(-1, 0));
        $this->assertSame(0, $canvas->cell(0, -1));
        $this->assertSame(0, $canvas->cell(100, 100));
    }

    public function testMultipleSetPointDifferentCellsIndependent(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $canvas = $canvas->setPoint(0, 0); // cell (0,0)
        $canvas = $canvas->setPoint(4, 0); // cell (2,0) - different cell

        // cell (0,0) should have bits
        $this->assertNotSame(0, $canvas->cell(0, 0));
        // cell (1,0) should be empty
        $this->assertSame(0, $canvas->cell(1, 0));
        // cell (2,0) should have bits
        $this->assertNotSame(0, $canvas->cell(2, 0));
    }

    // ═══════════════════════════════════════════════════════════════
    // setSize
    // ═══════════════════════════════════════════════════════════════

    public function testSetSizeReturnsNewInstance(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $resized = $canvas->setSize(20, 20);

        $this->assertNotSame($canvas, $resized);
    }

    public function testSetSizeCreatesDifferentDimensions(): void
    {
        $canvas = BrailleCanvas::new(10, 10);
        $resized = $canvas->setSize(20, 20);

        [$w, $h] = $resized->pixelSize();
        $this->assertSame(20, $w);
        $this->assertSame(20, $h);
    }

    // ═══════════════════════════════════════════════════════════════
    // Per-frame raster law (finding sugar-dashboard-078, D-83)
    // ═══════════════════════════════════════════════════════════════

    public function testFullGridCopiesStayZeroThroughPaintStorm(): void
    {
        // The copyGrids() deep-copy helper and its @internal gridFullCopies()
        // counter seam were retired under the 2026-12-10 owner ruling
        // (DASH-CURE-A row 1): the helper had zero callers and existed only to
        // be counted. The per-frame raster law (finding sugar-dashboard-078,
        // D-83) keeps its teeth, pinned two ways that respelling cannot walk
        // past - a structural scan of the paint path's own source, and the
        // behavioral isolation arms at the bottom.
        $this->assertFalse(
            method_exists(BrailleCanvas::class, 'copyGrids'),
            'the deep-copy helper must stay retired',
        );

        $source = (string) file_get_contents(__DIR__ . '/../../../src/Plot/Braille/BrailleCanvas.php');
        foreach (['setPoint', 'setLine', 'paintPoint'] as $paintMethod) {
            $body = $this->methodBodySlice($source, $paintMethod);
            // Anti-vacuity: a renamed paint path must not skip the scan.
            $this->assertNotSame('', $body, "paint-path method {$paintMethod}() vanished from the source");
            $this->assertSame(
                0,
                preg_match('/->(?:cells|colors)\s*=/', $body),
                "{$paintMethod}() must never reassign a whole grid",
            );
            $this->assertStringNotContainsString(
                'array_map(',
                $body,
                "{$paintMethod}() must not re-introduce a whole-grid map-copy",
            );
            $this->assertStringNotContainsString(
                '[...$',
                $body,
                "{$paintMethod}() must not re-introduce a row-spread copy",
            );
        }

        $start = BrailleCanvas::new(50, 30);
        $canvas = $start;
        for ($i = 0; $i < 200; $i++) {
            $canvas = $canvas->setPoint($i % 50, intdiv($i, 50) * 4, null);
        }
        $canvas = $canvas->setLine(0, 0, 49, 29);
        $canvas = $canvas->setLine(49, 0, 0, 29)->setLine(0, 15, 49, 15);

        // The old shape copied BOTH grids per point: ~350 lines worth of
        // O(points x grid) traffic. The COW paint path makes ZERO full-grid
        // copies, and now proves it by shape and by behavior instead of by
        // a counter that nothing else could trip.
        $this->assertNotSame('', $canvas->render(), 'storm actually painted');

        // Behavioral independence: the storm's root stayed untouched, and two
        // siblings painted from the same canvas cannot bleed into each other -
        // exactly what the shallow clone + row-scoped copy-on-write promises.
        $this->assertSame(0, $start->cell(0, 0), 'painted clone must never write back into its lineage');
        $left = $start->setPoint(2, 2);
        $right = $start->setPoint(46, 26);
        $this->assertNotSame(0, $left->cell(1, 0), 'left sibling keeps its own dot');
        $this->assertSame(0, $left->cell(23, 6), 'right sibling cannot bleed into the left');
        $this->assertSame(0, $right->cell(1, 0), 'left sibling cannot bleed into the right');
    }

    /**
     * Slice one method's body (outer braces stripped) out of the class
     * source by brace balance. Answers '' when the name is absent or the
     * braces never close - callers assert, so the scan can never go quiet.
     */
    private function methodBodySlice(string $source, string $method): string
    {
        $signature = strpos($source, "function {$method}(");
        if ($signature === false) {
            return '';
        }
        $open = strpos($source, '{', $signature);
        if ($open === false) {
            return '';
        }

        $depth = 0;
        for ($i = $open; $i < \strlen($source); $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($source, $open + 1, $i - $open - 1);
                }
            }
        }

        return '';
    }

    public function testSetLinePaintsTheSameCellsAsTheEquivalentPointChain(): void
    {
        // Horizontal, vertical and diagonal: the batched clone path and the
        // per-point public path must land byte-identical canvases (value
        // preservation through the raster rewrite).
        foreach ([[0, 0, 9, 0], [4, 0, 4, 9], [0, 0, 9, 9]] as [$x0, $y0, $x1, $y1]) {
            $lined = BrailleCanvas::new(12, 12)->setLine($x0, $y0, $x1, $y1);

            $chained = BrailleCanvas::new(12, 12);
            if ($x0 === $x1) {
                for ($y = min($y0, $y1); $y <= max($y0, $y1); $y++) {
                    $chained = $chained->setPoint($x0, $y);
                }
            } elseif ($y0 === $y1) {
                for ($x = min($x0, $x1); $x <= max($x0, $x1); $x++) {
                    $chained = $chained->setPoint($x, $y0);
                }
            } else {
                $steps = max(abs($x1 - $x0), abs($y1 - $y0));
                for ($i = 0; $i <= $steps; $i++) {
                    $chained = $chained->setPoint(
                        (int) round($x0 + ($x1 - $x0) * $i / $steps),
                        (int) round($y0 + ($y1 - $y0) * $i / $steps),
                    );
                }
            }

            $this->assertSame(
                preg_replace('/\x1b\[[0-9;]*m/', '', $lined->render()),
                preg_replace('/\x1b\[[0-9;]*m/', '', $chained->render()),
                "line ({$x0},{$y0})-({$x1},{$y1}) paints the same cells as its point chain",
            );
        }
    }

    public function testPixelSizeRoundTripIsStableNotQuadGrowing(): void
    {
        // Finding sugar-dashboard-186: setSize speaks PIXELS, innerSize
        // answers CELLS (half-width, quarter-height). The round-trip bridge
        // is pixelSize() - feeding innerSize back into setSize grows the
        // canvas 2x/4x every lap. Pin the honest bridge.
        $canvas = BrailleCanvas::new(20, 8);
        for ($lap = 0; $lap < 3; $lap++) {
            [$w, $h] = $canvas->pixelSize();
            $this->assertSame([20, 8], [$w, $h], 'pixel round-trip stays exact across laps');
            $canvas = $canvas->setSize($w, $h);
        }

        [$cellW, $cellH] = $canvas->innerSize();
        $this->assertSame([10, 2], [$cellW, $cellH], 'innerSize reports cells, pixelSize reports pixels');
    }

    // ═══════════════════════════════════════════════════════════════
    // setPoints — batched write door (finding sugar-charts-068)
    // ═══════════════════════════════════════════════════════════════

    /**
     * A live-window shape: rising stroke, flat tail, a full left dot
     * column, and out-of-bounds samples a ring window can carry.
     *
     * @return list<array{0:int,1:int}>
     */
    private static function rasterFixture(): array
    {
        return [
            [0, 0], [1, 1], [2, 2], [3, 3], [4, 3], [5, 4],
            [6, 4], [6, 5], [7, 5],
            [0, 4], [0, 5], [0, 6], [0, 7],
            [9, 9], [-1, 0], [8, 4], [3, -2],
        ];
    }

    public function testSetPointsRendersByteIdenticalToThePerDotChain(): void
    {
        $points = self::rasterFixture();

        $chained = BrailleCanvas::new(8, 8);
        foreach ($points as [$x, $y]) {
            $chained = $chained->setPoint($x, $y);
        }
        $batched = BrailleCanvas::new(8, 8)->setPoints($points);

        $this->assertSame(
            $chained->render(ColorProfile::TrueColor),
            $batched->render(ColorProfile::TrueColor),
        );
    }

    public function testSetPointsWithSharedColorMatchesThePerDotChainBytes(): void
    {
        $points = self::rasterFixture();
        $blue = Color::rgb(0, 0, 255);

        $chained = BrailleCanvas::new(8, 8);
        foreach ($points as [$x, $y]) {
            $chained = $chained->setPoint($x, $y, $blue);
        }
        $batched = BrailleCanvas::new(8, 8)->setPoints($points, $blue);

        $rendered = $batched->render(ColorProfile::TrueColor);
        $this->assertSame($chained->render(ColorProfile::TrueColor), $rendered);
        $this->assertStringContainsString("\x1b[38;2;0;0;255m", $rendered);
    }

    public function testSetPointsHonoursPerPointColorSlotsAndTheNullLaw(): void
    {
        // [x, y] takes the shared color; [x, y, $c] overrides it;
        // [x, y, null] follows setPoint()'s null law (ramp color, else
        // keep the cell's current color) even beside a non-null shared.
        $red = Color::rgb(255, 0, 0);
        $blue = Color::rgb(0, 0, 255);
        $points = [[0, 0, $red], [1, 1], [2, 2, null], [3, 3, $blue]];

        $chained = BrailleCanvas::new(8, 8)
            ->setPoint(0, 0, $red)
            ->setPoint(1, 1, $blue)
            ->setPoint(2, 2, null)
            ->setPoint(3, 3, $blue);
        $batched = BrailleCanvas::new(8, 8)->setPoints($points, $blue);

        $this->assertSame($chained->render(ColorProfile::TrueColor), $batched->render(ColorProfile::TrueColor));
    }

    public function testSetPointsUsesTheAttachedRampColorLikeTheChain(): void
    {
        $stops = [Color::rgb(0, 0, 0), Color::rgb(100, 0, 0)];
        $base = BrailleCanvas::new(8, 8)->withGradient($stops)->withValue(0.5);

        $chained = $base->setPoint(0, 0)->setPoint(5, 5);
        $batched = $base->setPoints([[0, 0], [5, 5]]);

        $this->assertSame($chained->render(ColorProfile::TrueColor), $batched->render(ColorProfile::TrueColor));
        // value 0.5 on the identity scale is percent 50 of the ramp.
        $this->assertStringContainsString("\x1b[38;2;50;0;0m", $batched->render(ColorProfile::TrueColor));
    }

    public function testSetPointsLeavesTheReceiverUntouchedAndEmptyIsIdentity(): void
    {
        $base = BrailleCanvas::new(8, 8)->setPoint(0, 0);

        $after = $base->setPoints([[4, 4]]);
        $this->assertNotSame($base, $after);
        $this->assertSame(0, $base->cell(2, 1), 'the batch must not paint into the receiver');

        $empty = $base->setPoints([]);
        $this->assertSame($base->render(ColorProfile::TrueColor), $empty->render(ColorProfile::TrueColor));
    }

    public function testSetPointsAcceptsAGenerator(): void
    {
        $gen = (static function (): \Generator {
            yield [0, 0];
            yield [1, 1];
            yield [99, 99];
        })();

        $canvas = BrailleCanvas::new(8, 8)->setPoints($gen);
        $chained = BrailleCanvas::new(8, 8)->setPoint(0, 0)->setPoint(1, 1);

        $this->assertSame($chained->render(ColorProfile::TrueColor), $canvas->render(ColorProfile::TrueColor));
    }}
