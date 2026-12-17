<?php

declare(strict_types=1);

namespace SugarCraft\Toast\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Toast\Alert;
use SugarCraft\Toast\Toast;
use SugarCraft\Toast\ToastFrame;
use SugarCraft\Toast\ToastType;

/**
 * The string-frame surface: boxLines() (finding-001's honest box crop), its
 * self-containment law (finding-016's guarantee on NEW doors) and
 * pasteInto() (finding-013's last mile). The goldens keep view()/boxRows()
 * bytes pinned elsewhere; this file pins what the new doors promise, and
 * that the old doors' bytes did not move.
 */
final class ToastFrameStringSurfaceTest extends TestCase
{
    /** The finding-001 probe verbatim: a 40x3 box on an 80x24 viewport. */
    private function shortBoxFrame(): ToastFrame
    {
        $frame = Toast::new(40)
            ->alert(ToastType::Info, 'short msg')
            ->frame('', 80, 24);
        $this->assertNotNull($frame);
        return $frame;
    }

    private function styledBoxFrame(): ToastFrame
    {
        $frame = Toast::new(40)
            ->push(
                (new Alert(ToastType::Info, 'Styled'))
                    ->withForegroundColor(Color::hex('#E5E7EB'))
                    ->withBackgroundColor(Color::hex('#1E3A5F'))
                    ->withBorderColor(Color::hex('#3B82F6'))
            )
            ->frame('', 80, 24);
        $this->assertNotNull($frame);
        return $frame;
    }

    // ── (a) boxLines() is the box, not the viewport ───────────────────────

    public function testBoxLinesReturnsExactlyTheBoundsRowsNotTheViewport(): void
    {
        $frame = $this->shortBoxFrame();
        $bounds = $frame->bounds;
        $this->assertSame(['x' => 0, 'y' => 0, 'width' => 40, 'height' => 3], $bounds);

        $lines = $frame->boxLines();
        $this->assertCount(3, $lines, 'boxLines() is cropped to bounds height, not the 24-row viewport');
        foreach ($lines as $line) {
            $this->assertSame(40, Width::string($line), 'every box row is bounds-wide in cells');
        }
        // BC: boxRows() still hands back the full padded viewport frame.
        $this->assertCount(24, $frame->boxRows());
    }

    public function testBoxRowsDocblockNoLongerPromisesTheBox(): void
    {
        $doc = (string) (new ReflectionMethod(ToastFrame::class, 'boxRows'))->getDocComment();
        $this->assertStringContainsString('FULL PADDED VIEWPORT', $doc);
        $this->assertStringNotContainsString('exactly the box rows', $doc, 'the false promise must stay struck');
    }

    // ── (b) self-containment law ──────────────────────────────────────────

    public function testStyledBoxLinesEveryRowEndsInReset(): void
    {
        $lines = $this->styledBoxFrame()->boxLines();
        $this->assertCount(3, $lines);
        foreach ($lines as $i => $line) {
            $this->assertTrue(str_contains($line, "\x1b"), "styled box row $i carries SGR");
            $this->assertStringEndsWith("\x1b[0m", $line, "styled box row $i is self-contained");
        }
    }

    public function testUnpaintedBoxRowsComeBackBareWithoutResetNoise(): void
    {
        $lines = $this->shortBoxFrame()->boxLines();
        $bare = 0;
        foreach ($lines as $line) {
            if (!str_contains($line, "\x1b")) {
                $bare++;
                $this->assertFalse(str_ends_with($line, "\x1b[0m"), 'a bare row gets no reset appended');
            } else {
                $this->assertStringEndsWith("\x1b[0m", $line, 'a painted row still ends in reset');
            }
        }
        $this->assertGreaterThan(0, $bare, 'the plain box must exercise the bare arm');
    }

    public function testBoxLinesAreThePlaceAtCropPlusTheResetLaw(): void
    {
        // The crop math is shared with placeAt() — and placeAt()'s bytes did
        // NOT gain the reset (goldens and ToastFrameTest pin them).
        $frame = $this->styledBoxFrame();
        $placed = $frame->placeAt($frame->bounds['x'], $frame->bounds['y']);
        $placedRows = $placed->boxRows();
        $lines = $frame->boxLines();
        $this->assertCount(count($placedRows), $lines);
        foreach ($lines as $i => $line) {
            $this->assertTrue(str_ends_with($line, "\x1b[0m"), "styled row $i ends in reset");
            $expected = str_ends_with($placedRows[$i], "\x1b[0m")
                ? $placedRows[$i]
                : $placedRows[$i] . "\x1b[0m";
            $this->assertSame($expected, $line, "boxLines row $i is the placeAt crop under the reset law");
        }
    }

    // ── (c) pasteInto() ───────────────────────────────────────────────────

    public function testPasteIntoSplicesBoxRowsIntoAHandBuiltFrame(): void
    {
        $frame = $this->shortBoxFrame();
        $box = $frame->boxLines();
        $hostFrame = implode("\n", ['background row zero', 'one', 'two', 'three']);

        $out = $frame->pasteInto($hostFrame, 5, 1);
        $lines = explode("\n", $out);

        $this->assertCount(4, $lines, 'the frame keeps its line count');
        $this->assertSame('background row zero', $lines[0], 'the row above the band is byte-identical');
        // Row 1: 'one' is 3 cells, the paste col is 5, so 2 pad cells; the
        // plain box's first row is bare, so the sandwich is exact bytes.
        $this->assertSame('one  ' . "\x1b[0m" . $box[0] . "\x1b[0m", $lines[1]);
        // Rows 2/3 hold fewer cells than the col offset leaves room for; the
        // box overpaints from col 5 onward (row 3's 5 cells survive as left).
        $this->assertSame(Ansi::strip($lines[2]), 'two  ' . Ansi::strip($box[1]), 'the stripped row is left + pad + box');
        $this->assertStringStartsWith('three' . "\x1b[0m", $lines[3], 'the band covers all three box rows');
        $this->assertStringContainsString(Ansi::strip($box[2]), $lines[3], 'the closing border lands on row 3');
    }

    public function testPasteIntoWideGlyphSeamKeepsTheBoxCellAligned(): void
    {
        $frame = $this->shortBoxFrame();
        $box = $frame->boxLines();
        // 10 double-width glyphs = 20 cells; takeAnsi(…, 3) overshoots to 4,
        // so the seam correction must step back to 2 cells + 1 pad.
        $hostFrame = str_repeat('漢', 10);

        $out = $frame->pasteInto($hostFrame, 3, 0);
        $row = explode("\n", $out)[0];

        $seam = substr($row, 0, strpos($row, "\x1b[0m"));
        $this->assertSame(3, Width::string($seam), 'left + pad occupy exactly $col cells');
        $this->assertSame('漢 ', $seam, 'the straddling glyph steps back to 2 cells and the gap pads to $col');
        $this->assertSame(40 + 3, Width::string($row), 'the pasted row is col + box cells, no overshoot');
        $this->assertStringContainsString("\x1b[0m" . $box[0] . "\x1b[0m", $row, 'the box row rides the sandwich intact');
    }

    public function testPasteIntoBottomRowPasteClipsTheOverflowRows(): void
    {
        $frame = $this->shortBoxFrame();
        $box = $frame->boxLines();
        $hostFrame = implode("\n", ['a', 'b', 'c', 'd']) . "\n";

        $out = $frame->pasteInto($hostFrame, 0, 3);

        $this->assertStringEndsWith("\n", $out, "the frame's trailing newline round-trips");
        $lines = explode("\n", $out);
        $this->assertCount(5, $lines, 'the terminator element is not a paste target');
        $this->assertSame("\x1b[0m" . $box[0] . "\x1b[0m", $lines[3], 'the last frame row carries the first box row');
        $this->assertSame('c', $lines[2], 'the row above the band is untouched');
        $this->assertSame('', $lines[4], 'the trailing-newline element stays blank');
        $this->assertStringNotContainsString(Ansi::strip($box[2]), $out, 'overflow box rows are not painted anywhere');
    }

    public function testPasteIntoClosesTheFrameStyleAtBothSeams(): void
    {
        $frame = $this->shortBoxFrame();
        // A frame row that leaves an open SGR left of the seam — the leak
        // the reset sandwich exists to stop.
        $hostFrame = "\x1b[7minvert" . str_repeat('.', 60);

        $out = $frame->pasteInto($hostFrame, 6, 0);

        $this->assertStringContainsString("invert\x1b[0m", $out, 'the seam reset closes the frame style before the box');
        $after = substr($out, strpos($out, "\x1b[0m" . $frame->boxLines()[0]) + strlen("\x1b[0m" . $frame->boxLines()[0]));
        $this->assertTrue(str_starts_with($after, "\x1b[0m"), 'the box is closed before the frame tail resumes');
        $this->assertStringContainsString("\x1b[7m", substr($after, 4), 'dropAnsi re-prefixes the frame state for the tail');
    }

    public function testPasteIntoRefusesNegativeCoordinates(): void
    {
        $frame = $this->shortBoxFrame();
        $this->expectException(\InvalidArgumentException::class);
        $frame->pasteInto('a', -1, 0);
    }

    public function testPasteIntoRefusesNegativeRow(): void
    {
        $frame = $this->shortBoxFrame();
        $this->expectException(\InvalidArgumentException::class);
        $frame->pasteInto('a', 0, -1);
    }

    public function testPasteIntoAndBoxLinesOnAHandBuiltFrameThrow(): void
    {
        $hand = new ToastFrame(0, 0, "x\n");
        $this->expectException(\LogicException::class);
        $hand->pasteInto('a', 0, 0);
    }

    public function testBoxLinesOnAHandBuiltFrameThrows(): void
    {
        $this->expectException(\LogicException::class);
        (new ToastFrame(0, 0, "x\n"))->boxLines();
    }

    // ── (d) view() docblock honesty ───────────────────────────────────────

    public function testViewDocblockStatesTheCurrentFlushRule(): void
    {
        $doc = (string) (new ReflectionMethod(Toast::class, 'view'))->getDocComment();
        $this->assertStringContainsString('flushes a closing reset only when the box', $doc);
        $this->assertStringContainsString('boxLines', $doc, 'the honest pointer to the self-contained door');
    }
}
