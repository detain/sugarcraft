<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Renderer;
use PHPUnit\Framework\TestCase;

final class RendererTest extends TestCase
{
    public function testSolidPresetEmitsBgEscape(): void
    {
        $f = Frame::new([
            [[255, 0, 0], [0, 255, 0]],
            [[0, 0, 255], [128, 128, 128]],
        ]);
        $out = Renderer::render($f, Renderer::PRESET_SOLID);
        $this->assertStringContainsString("\033[48;2;255;0;0m ", $out);
        $this->assertStringContainsString("\033[48;2;0;255;0m ", $out);
        $this->assertStringContainsString("\033[48;2;0;0;255m ", $out);
    }

    public function testDensityPresetPicksGlyphFromRamp(): void
    {
        // White cell → top of ramp (`@`); black → bottom (` `).
        $f = Frame::new([
            [[0, 0, 0], [255, 255, 255]],
        ]);
        $out = Renderer::render($f, Renderer::PRESET_DENSITY);
        // luminance(white) ≈ 255 → '@'
        $this->assertStringContainsString('@', $out);
    }

    public function testRendererTerminatesEachLineWithReset(): void
    {
        $f = Frame::new([
            [[0, 0, 0]],
            [[255, 255, 255]],
        ]);
        $out = Renderer::render($f, Renderer::PRESET_SOLID);
        $lines = explode("\n", $out);
        $this->assertCount(2, $lines);
        foreach ($lines as $line) {
            $this->assertStringEndsWith("\033[0m", $line);
        }
    }

    public function testFrameDimensionsExposed(): void
    {
        $f = Frame::new([
            [[0, 0, 0], [0, 0, 0], [0, 0, 0]],
            [[0, 0, 0], [0, 0, 0], [0, 0, 0]],
        ]);
        $this->assertSame(3, $f->width());
        $this->assertSame(2, $f->height());
    }

    /**
     * Regression: adjacent cells with identical RGB should emit a single SGR
     * sequence followed by N glyphs, rather than N separate SGR + glyph pairs.
     * This validates the run-coalescing optimisation in renderFrame().
     */
    public function testCoalescesAdjacentRuns(): void
    {
        // 3 solid cells in a row, all the same red colour.
        $f = Frame::new([[[255, 0, 0], [255, 0, 0], [255, 0, 0]]]);
        $r = Renderer::withConstraints(1, 3);
        $out = $r->renderFrame($f, Renderer::PRESET_SOLID);

        // The SGR for red appears exactly once (coalesced), not three times.
        $redSgr = "\033[48;2;255;0;0m";
        $this->assertSame(1, substr_count($out, $redSgr),
            'Same-color adjacent cells must share a single SGR sequence');

        // Each cell emits exactly one character (space) after the SGR.
        // Total line length: 1 SGR + 3 spaces + 1 reset = 5 escapes/chars groups.
        $this->assertEquals(3, strlen(preg_replace('/\033\[[0-9;]+m/', '', $out)));
    }

    /**
     * Transparent cells break colour runs — the SGR count must reset after a
     * null cell even if surrounding cells share the same colour.
     */
    public function testTransparentCellBreaksRun(): void
    {
        // Row: red, transparent, red (same colour on both sides of null).
        $f = Frame::new([[[255, 0, 0], null, [255, 0, 0]]]);
        $r = Renderer::withConstraints(1, 3);
        $out = $r->renderFrame($f, Renderer::PRESET_SOLID);

        // Red SGR should appear exactly twice: before the first red and after
        // the transparent cell (which breaks the run).
        $redSgr = "\033[48;2;255;0;0m";
        $this->assertSame(2, substr_count($out, $redSgr),
            'Transparent cells must break the colour run');
    }

    /**
     * SA-P3-2 allocation cut: render() reuses ONE shared unconstrained
     * instance — the Renderer holds no per-call state, so building one per
     * frame was pure waste.
     */
    public function testStaticRenderReusesTheSharedUnconstrainedInstance(): void
    {
        $f = Frame::new([[[1, 2, 3]]]);
        Renderer::render($f);
        $shared = (new \ReflectionProperty(Renderer::class, 'unconstrained'))->getValue(null);
        $this->assertInstanceOf(Renderer::class, $shared);

        Renderer::render($f);
        $this->assertSame(
            $shared,
            (new \ReflectionProperty(Renderer::class, 'unconstrained'))->getValue(null),
            'the shared instance must be built once, not swapped per call',
        );
    }

    /**
     * sugar-animation-041: the density ramp is a ten-stop table, but the pins
     * only covered black, white and one mid-gray — an off-by-one in an
     * interior entry that left those three points alone stayed green. Sweep
     * every stop against the luminance at the center of its band.
     *
     * The band center is round(stop * 255 / RAMP_MAX_INDEX), the point
     * furthest from either neighbour, so a cell can only render the wrong
     * glyph through a real shift in the table or in the index math — never
     * through float truncation at a boundary.
     */
    public function testDensityRampPinsEveryStopAgainstItsBandCenter(): void
    {
        // Spelled out here rather than read back out of Renderer's private
        // table: deriving the expectation from the code under test would turn
        // a table shift into a tautology instead of a failure. The 9 below is
        // Renderer::RAMP_MAX_INDEX — a ramp that grows re-pins here.
        $expected = [' ', '.', ':', '-', '=', '+', '*', '#', '%', '@'];

        $row = [];
        foreach (array_keys($expected) as $stop) {
            $gray  = (int) round($stop * 255 / 9);
            $row[] = [$gray, $gray, $gray];
        }

        // Ten distinct grays, so no two adjacent cells coalesce and every stop
        // contributes exactly one glyph.
        $out = Renderer::new()->renderFrame(Frame::new([$row]), Renderer::PRESET_DENSITY);

        $glyphs = (string) preg_replace('/\033\[[0-9;]+m/', '', $out);
        $this->assertSame(10, strlen($glyphs), 'one glyph per ramp stop');

        foreach ($expected as $stop => $glyph) {
            $gray = (int) round($stop * 255 / 9);
            $this->assertSame(
                $glyph,
                substr($glyphs, $stop, 1),
                sprintf('ramp stop %d (band center luminance %d)', $stop, $gray),
            );
        }
    }
}
