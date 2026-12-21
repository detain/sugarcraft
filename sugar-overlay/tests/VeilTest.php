<?php

declare(strict_types=1);

namespace SugarCraft\Overlay\Tests;

use SugarCraft\CellBuffer\Buffer;
use SugarCraft\Core\Util\Width;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\MouseMsg;
use SugarCraft\Style\Border;
use SugarCraft\Overlay\DimMode;
use SugarCraft\Overlay\Position;
use SugarCraft\Overlay\Placement;
use SugarCraft\Overlay\SgrWalker;
use SugarCraft\Overlay\Animation\AnimationKind;
use SugarCraft\Overlay\Veil;
use PHPUnit\Framework\TestCase;

final class VeilTest extends TestCase
{
    private Veil $veil;

    protected function setUp(): void
    {
        $this->veil = Veil::new();
    }

    public function testNew(): void
    {
        $v = Veil::new();
        $this->assertInstanceOf(Veil::class, $v);
    }

    public function testSplitLines(): void
    {
        $lines = $this->veil->splitLines("a\nb\nc");
        $this->assertCount(3, $lines);
        $this->assertSame('a', $lines[0]);
        $this->assertSame('b', $lines[1]);
        $this->assertSame('c', $lines[2]);
    }

    public function testSplitLinesIgnoresTrailingNewline(): void
    {
        $lines = $this->veil->splitLines("a\nb\n");
        $this->assertCount(2, $lines);
    }

    public function testMaxLineWidth(): void
    {
        $lines = ['short', 'medium text', 'tiny'];
        $this->assertSame(11, $this->veil->maxLineWidth($lines));
    }

    public function testMaxLineWidthStripsAnsi(): void
    {
        $lines = ["\x1b[31mred\x1b[0m"];
        $this->assertSame(3, $this->veil->maxLineWidth($lines));
    }

    public function testLineWidth(): void
    {
        $this->assertSame(5, $this->veil->lineWidth('hello'));
    }

    public function testLineWidthWithAnsi(): void
    {
        $this->assertSame(8, $this->veil->lineWidth("\x1b[1m\x1b[38;5;196mbold red\x1b[0m"));
    }

    public function testCompositeCentered(): void
    {
        $bg = "..........\n..........\n..........";
        $fg = "XXX";

        $result = $this->veil->composite($fg, $bg, Position::CENTER, Position::CENTER);

        // FG should appear in the center line
        $this->assertStringContainsString('XXX', $result);
        $this->assertStringContainsString('.', $result); // background preserved
    }

    public function testCompositeTopLeft(): void
    {
        $bg = "..........\n..........";
        $fg = "A";

        $result = $this->veil->composite($fg, $bg, Position::TOP, Position::LEFT);
        $lines = $this->veil->splitLines($result);

        $this->assertStringStartsWith('A', $lines[0]);
    }

    public function testCompositeBottomRight(): void
    {
        $bg = "..........\n..........";
        $fg = "B";

        $result = $this->veil->composite($fg, $bg, Position::BOTTOM, Position::RIGHT);
        $lines = $this->veil->splitLines($result);

        // B should be in last column of last line
        $lastLine = \end($lines);
        $this->assertStringEndsWith('B', \trim($lastLine));
    }

    public function testCompositeWithOffset(): void
    {
        $bg = "..........\n..........";
        $fg = "X";

        $result = $this->veil->composite($fg, $bg, Position::TOP, Position::LEFT, xOffset: 3, yOffset: 1);
        $lines = $this->veil->splitLines($result);

        $this->assertStringStartsWith('...X', $lines[1]);
    }

    public function testCompositeClampStaysInBounds(): void
    {
        // Very large offset should be clamped to visible area
        $bg = "..........\n..........";
        $fg = "T";

        $result = $this->veil->composite($fg, $bg, Position::TOP, Position::LEFT, xOffset: 9999, yOffset: 9999);
        $lines = $this->veil->splitLines($result);

        // Should not crash; should place T somewhere visible
        $this->assertNotEmpty($lines);
    }

    public function testCompositePreservesBackgroundUnaffectedArea(): void
    {
        $bg = "aaaaaaaaaa\naaaaaaaaaa\naaaaaaaaaa";
        $fg = "X";

        $result = $this->veil->composite($fg, $bg, Position::TOP, Position::LEFT);

        // Top-left char replaced
        $this->assertStringStartsWith('X', $result);
        // Rest of background preserved
        $this->assertStringContainsString('a', $result);
    }

    public function testCompositeMultiline(): void
    {
        $bg  = "..........\n..........\n..........\n..........";
        $fg  = "AAA\nBBB";

        $result = $this->veil->composite($fg, $bg, Position::TOP, Position::LEFT);
        $lines  = $this->veil->splitLines($result);

        $this->assertStringStartsWith('AAA', $lines[0]);
        $this->assertStringStartsWith('BBB', $lines[1]);
    }

    public function testCompositeReplacesOnlyForegroundCells(): void
    {
        $bg = "abcdefghij";
        $fg = "X";

        $result = $this->veil->composite($fg, $bg, Position::TOP, Position::LEFT);

        // X replaces 'a', rest preserved
        $lines = $this->veil->splitLines($result);
        $this->assertSame('Xbcdefghij', $lines[0]);
    }

    public function testEmptyBackground(): void
    {
        // No canvas to clip against → the overlay is the frame (upstream:
        // `if bg == "" { return fg }`), rather than silently vanishing.
        $result = $this->veil->composite('X', '', Position::CENTER, Position::CENTER);
        $this->assertSame('X', $result);
    }

    public function testZeroWidthBackgroundRowsYieldTheOverlay(): void
    {
        $result = Veil::new()->composite("AB\nCD\n", "\n\n\n", Position::CENTER, Position::CENTER);
        $this->assertSame("AB\nCD", $result);
    }

    public function testEmptyBackgroundAndEmptyForegroundReturnTheBackground(): void
    {
        $this->assertSame('', Veil::new()->composite('', '', Position::CENTER, Position::CENTER));
    }

    public function testEmptyBackgroundOverlayAppliesBorderChrome(): void
    {
        // bg=='' returns the overlay itself as the frame — with the border
        // chrome applied (unconditionally since M3; no autoSize needed).
        $v = Veil::new()->withBorder(Border::normal());
        $this->assertSame($v->applyBorderChrome('X'), $v->composite('X', '', Position::CENTER, Position::CENTER));
    }

    public function testEmptyCanvasFrameResetsTheDiffSession(): void
    {
        // A session-reusing consumer: frame 1 full, frame 2 has no cells at
        // all, frame 3 must be FULL — diffing it against frame 1 would emit a
        // delta for a screen the terminal no longer shows.
        $v = Veil::new();
        $bg = "abc\nabc";
        $v->composite('X', $bg, Position::CENTER, Position::CENTER);
        $this->assertSame('', $v->composite('', '', Position::CENTER, Position::CENTER));

        $third = $v->composite('X', "abc\nabd", Position::CENTER, Position::CENTER);
        $this->assertSame("aXc\nabd", $third);
    }

    public function testOverlayOnEmptyBackgroundIsRememberedByTheSession(): void
    {
        // The overlay-as-frame is what the terminal painted, so a same-sized
        // composite afterwards diffs against IT (not against the stale frame
        // from before): only the changed cell is re-sent.
        $v = Veil::new();
        $v->composite('X', "......\n......", Position::CENTER, Position::CENTER);
        $this->assertSame("AB\nCD", $v->composite("AB\nCD", '', Position::CENTER, Position::CENTER));

        $delta = $v->composite("AB\nCE", "..\n..", Position::CENTER, Position::CENTER);
        $this->assertStringContainsString('E', $delta);
        $this->assertStringNotContainsString('A', $delta);
        $this->assertStringNotContainsString('.', $delta);
    }

    public function testTruecolorComponentsAreClampedInTheDiffPen(): void
    {
        // 300 must saturate to 255 like a terminal does — the old `& 0xFF`
        // wrapped it to 44, so the delta repainted the cell in a color the
        // full frame never showed.
        $v = Veil::new();
        $bg = "....\n....";
        $v->composite("\e[38;2;10;0;0mAB\e[0m", $bg, Position::TOP, Position::LEFT);
        $delta = $v->composite("\e[38;2;300;0;0mAB\e[0m", $bg, Position::TOP, Position::LEFT);

        $this->assertStringContainsString('38;2;255;0;0', $delta);
        $this->assertStringNotContainsString('38;2;44;0;0', $delta);
    }

    public function testXterm256IndexAboveThePaletteIsClampedInTheDiffPen(): void
    {
        // 38;5;300 saturates to index 255 (gray 238) — unclamped, the gray
        // ramp computed 688 per channel, a pen above 0xFFFFFF that re-encoded
        // as the unrelated 178;178;176.
        $v = Veil::new();
        $bg = "....\n....";
        $v->composite("\e[38;5;10mAB\e[0m", $bg, Position::TOP, Position::LEFT);
        $delta = $v->composite("\e[38;5;300mAB\e[0m", $bg, Position::TOP, Position::LEFT);

        $this->assertStringContainsString('38;2;238;238;238', $delta);
        $this->assertStringNotContainsString('38;2;178;178;176', $delta);
    }

    public function testXterm256IndexBelowZeroIsClampedInTheDiffPen(): void
    {
        // A negative index saturates to 0 (black), not the white fallback
        // the out-of-bounds palette lookup produced.
        $v = Veil::new();
        $bg = "....\n....";
        $v->composite("\e[48;5;10mAB\e[0m", $bg, Position::TOP, Position::LEFT);
        $delta = $v->composite("\e[48;5;-3mAB\e[0m", $bg, Position::TOP, Position::LEFT);

        $this->assertStringContainsString('48;2;0;0;0', $delta);
        $this->assertStringNotContainsString('48;2;255;255;255', $delta);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function xterm256PenProvider(): iterable
    {
        yield 'index 255 is the top of the gray ramp' => ['38;5;255', 0xEEEEEE];
        yield 'index 256 saturates to 255' => ['38;5;256', 0xEEEEEE];
        yield 'index 300 saturates to 255' => ['38;5;300', 0xEEEEEE];
        yield 'index 232 is the bottom of the gray ramp' => ['38;5;232', 0x080808];
        yield 'index 196 is cube red' => ['38;5;196', 0xFF0000];
        yield 'index 1 matches SGR 31' => ['38;5;1', 0xFF0000];
        yield 'negative index saturates to 0' => ['38;5;-5', 0x000000];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('xterm256PenProvider')]
    public function testXterm256PenStaysInsideRgbRange(string $sgr, int $expected): void
    {
        $pen = (new \ReflectionMethod(Veil::class, 'penFromSgr'))->invoke(null, $sgr, null);

        $this->assertNotNull($pen);
        $this->assertSame($expected, $pen->fg());
        $this->assertLessThanOrEqual(0xFFFFFF, $pen->fg());
    }

    public function testEmptyForeground(): void
    {
        $bg = "..........";
        $result = $this->veil->composite('', $bg, Position::TOP, Position::LEFT);
        $this->assertSame($bg, $result);
    }

    // ─── backdrop ─────────────────────────────────────────────────────────────

    public function testWithBackdrop(): void
    {
        $v = $this->veil->withBackdrop(50);
        $this->assertNotSame($this->veil, $v);
    }

    public function testWithBackdropClampsNegativeToZero(): void
    {
        // The constructor clamps: max(0, min(100, -10)) = 0 — observed in the
        // emitted bytes, not just survival: an unclamped -10 would blend the
        // pen UPWARD (255 × 1.1 → "38;2;281;281;281m") and arm it at all,
        // while a clamped veil must be byte-identical to plain opacity 0.
        $bg = "..........\n..........";
        $clamped = Veil::new()->withBackdrop(-10)->composite('X', $bg, Position::TOP, Position::LEFT);
        $zero = Veil::new()->withBackdrop(0)->composite('X', $bg, Position::TOP, Position::LEFT);

        $this->assertSame($zero, $clamped);
        $this->assertStringNotContainsString('38;2;', $clamped, 'a clamped-to-zero backdrop arms no dim pen');
        $this->assertStringContainsString('X', $clamped);
    }

    public function testWithBackdropClampsOver100To100(): void
    {
        // The constructor clamps: max(0, min(100, 150)) = 100 — observed in
        // the bytes: an unclamped 150 would blend past black into negative
        // channels ("38;2;-128;-128;-128m"), so 150 must emit exactly what
        // 100 emits, full black pen included (the contains-leg keeps the
        // equality from being satisfied by some shared no-pen bug).
        $bg = "..........\n..........";
        $over = Veil::new()->withBackdrop(150)->composite('X', $bg, Position::TOP, Position::LEFT);
        $full = Veil::new()->withBackdrop(100)->composite('X', $bg, Position::TOP, Position::LEFT);

        $this->assertSame($full, $over);
        $this->assertStringContainsString("\e[38;2;0;0;0m", $over);
    }

    /**
     * SO-08 (sugar-overlay-010): the modal preset is shorthand for the
     * hand-spelled 50%-backdrop + CENTER/CENTER call every production
     * renderer spells — byte identity, never a second code path.
     */
    public function testCenteredPresetIsTheHandSpelledModalByteForByte(): void
    {
        $backdrop = \str_repeat("status line one\nstatus line two with more text\n", 10);
        $content = 'Press [y/N] to continue';

        $this->assertSame(
            Veil::new()->withBackdrop(50)->composite($content, $backdrop, Position::CENTER, Position::CENTER),
            Veil::centered($content, $backdrop),
        );
        $this->assertSame(
            Veil::new()->withBackdrop(75)->composite($content, $backdrop, Position::CENTER, Position::CENTER, -2, 3),
            Veil::centered($content, $backdrop, 75, -2, 3),
        );
    }

    /**
     * SO-11 (sugar-overlay-008/028): the bounds contract, pinned as today's
     * honest behavior — offsets are verbatim, and once the block is fully
     * off-canvas it collapses to just the (dimmed) backdrop; pushing
     * further is a byte no-op on either axis.
     */
    public function testFullyOffCanvasOffsetsCollapseToTheBackdropAlone(): void
    {
        $bg = "alpha\nbeta\ngamma";
        $frame = static fn (int $x, int $y): string => Veil::new()
            ->withBackdrop(50)
            ->withoutSession()
            ->composite('XX', $bg, Position::CENTER, Position::CENTER, $x, $y);

        $this->assertStringNotContainsString('XX', $frame(0, -9999));
        $this->assertSame($frame(0, -5), $frame(0, -9999));
        $this->assertSame($frame(50, 0), $frame(9999, 0));
        $this->assertSame($frame(0, -5), $frame(9999, 0));
    }

    /**
     * SO-07 (sugar-overlay-012): coveredCells() is the rect zone-lift hosts
     * ask the painter for — same resolvePlacement() arithmetic, the paint
     * loop's guards mirrored. Rects fold to the CLIPPED extent: off-left
     * clamps to column 0, too-wide/tall blocks report only painted rows,
     * a no-canvas backdrop covers the overlay itself, and fully-off is null.
     */
    public function testCoveredCellsMatchesThePaintedExtent(): void
    {
        $veil = Veil::new();
        $bg   = "alpha\nbeta\ngamma";

        $this->assertSame(
            ['x' => 1, 'y' => 0, 'w' => 2, 'h' => 2],
            $veil->coveredCells("XX\nYY", $bg, Position::CENTER, Position::CENTER),
        );
        // x=-1: lo clamps to 0, hi = min(5, -1+4) = 3.
        $this->assertSame(
            ['x' => 0, 'y' => 0, 'w' => 3, 'h' => 1],
            $veil->coveredCells('XXXX', 'aaaaa', Position::TOP, Position::LEFT, -1, 0),
        );
        // Fully off-canvas (the SO-11 collapse case) covers nothing.
        $this->assertNull($veil->coveredCells('XX', $bg, Position::CENTER, Position::RIGHT, 50, 0));
        // No canvas at all: the overlay IS the frame, so it covers itself.
        $this->assertSame(
            ['x' => 0, 'y' => 0, 'w' => 2, 'h' => 2],
            $veil->coveredCells("XX\nYY", '', Position::CENTER, Position::CENTER),
        );
        $this->assertNull($veil->coveredCells('', $bg, Position::CENTER, Position::CENTER));
        // Ragged block: the rect is the widest painted row, clipped to canvas.
        $this->assertSame(
            ['x' => 0, 'y' => 0, 'w' => 5, 'h' => 2],
            $veil->coveredCells("wiiiiiiid\nt", $bg, Position::TOP, Position::LEFT),
        );
        // Containment semantics: a zero-width middle row still sits inside
        // the painted span (rows are contiguous top..bottom).
        $this->assertSame(
            ['x' => 0, 'y' => 0, 'w' => 2, 'h' => 3],
            $veil->coveredCells("XX\n\nYY", "aaa\nbbb\nccc\nddd", Position::TOP, Position::LEFT),
        );
        // Border chrome is measured BEFORE anchoring — the rect carries it.
        $this->assertSame(
            ['x' => 1, 'y' => 0, 'w' => 3, 'h' => 3],
            Veil::new()->withBorder(Border::rounded())->coveredCells('X', $bg, Position::CENTER, Position::CENTER),
        );
        // Taller-than-backdrop (anchor clamps the top): only the two painted
        // rows count, not the five dropped ones.
        $this->assertSame(
            ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 2],
            $veil->coveredCells("a\nb\nc\nd\ne\nf\ng", "x\ny", Position::BOTTOM, Position::LEFT),
        );
    }

    /**
     * SO-10 (sugar-overlay-007): overflowFor() is the pre-render warning
     * predicate — bounding-edge overhang per side, zero everywhere (null)
     * exactly when the whole block lands on-canvas. The disk-proven heart
     * of the finding: a centered 40-col dialog on a 30-col canvas loses
     * FIVE columns on BOTH sides, silently, unless the host measures first.
     */
    public function testOverflowForCountsTheOverhangBeforeRendering(): void
    {
        $canvas = "┌────────────────────────────┐\n│   30 columns of terminal   │\n│                            │\n└────────────────────────────┘";
        $dialog = "┌──────────────────────────────────────┐\n│ Delete everything?                 │\n│ [ Yes, delete ]   [ Cancel ]       │\n└──────────────────────────────────────┘";
        $veil   = Veil::new();

        // Both-side clip: the CENTER anchor splits the 10-col overhang 5/5.
        $this->assertSame(
            ['clippedLeft' => 5, 'clippedRight' => 5, 'clippedTop' => 0, 'clippedBottom' => 0],
            $veil->overflowFor($dialog, $canvas, Position::CENTER, Position::CENTER),
        );
        // Shifted off the right edge only.
        $this->assertSame(
            ['clippedLeft' => 0, 'clippedRight' => 15, 'clippedTop' => 0, 'clippedBottom' => 0],
            $veil->overflowFor($dialog, $canvas, Position::CENTER, Position::LEFT, 5, 0),
        );
        // Fits: null, and coveredCells agrees the whole block is painted.
        $this->assertNull($veil->overflowFor("ab\ncd", $canvas, Position::CENTER, Position::CENTER));
        $this->assertSame(
            ['x' => 14, 'y' => 1, 'w' => 2, 'h' => 2],
            $veil->coveredCells('ab' . "\n" . 'cd', $canvas, Position::CENTER, Position::CENTER),
        );
        // No canvas means no clipping (the overlay IS the frame).
        $this->assertNull($veil->overflowFor("ab\ncd", '', Position::CENTER, Position::CENTER));
        // Rows pushed off the top by a negative offset, and a block taller
        // than the backdrop overflowing the bottom.
        $this->assertSame(
            ['clippedLeft' => 0, 'clippedRight' => 0, 'clippedTop' => 9, 'clippedBottom' => 0],
            $veil->overflowFor("ab\ncd\nef", $canvas, Position::BOTTOM, Position::LEFT, 0, -10),
        );
        $this->assertSame(
            ['clippedLeft' => 0, 'clippedRight' => 0, 'clippedTop' => 0, 'clippedBottom' => 4],
            $veil->overflowFor("a\nb\nc\nd\ne\nf\ng\nh", $canvas, Position::BOTTOM, Position::LEFT),
        );
    }

    public function testBrightOverlayIsNotDimmedWhileBackgroundIs(): void
    {
        // A FULL-WIDTH styled foreground bar over a dotted background + backdrop.
        $width = 20;
        $fg = "\e[1m" . \str_repeat('M', $width) . "\e[0m"; // bold, 20 visible cells
        $bg = \implode("\n", \array_fill(0, 4, \str_repeat('.', $width)));

        $out = $this->veil->withBackdrop(60)->composite($fg, $bg, Position::TOP, Position::LEFT);
        $lines = \explode("\n", $out);

        // (i) the styled bar survives intact — its escapes are not split.
        $this->assertStringContainsString("\e[1m" . \str_repeat('M', $width) . "\e[0m", $out);
        // (ii) the foreground row carries the fg's own style and is NOT dim-wrapped in the foreground portion …
        $this->assertStringContainsString("\e[1m", $lines[0]);
        // … while a background-only row IS dimmed with truecolor gray.
        $this->assertStringContainsString("38;2;102;102;102", $lines[1], 'the surrounding background is dimmed with truecolor');
        // (iii) the frame keeps its line count.
        $this->assertSame(4, \substr_count($out, "\n") + 1);
    }

    public function testCenteredStyledOverlayStaysBrightBetweenDimmedBackground(): void
    {
        // A narrow styled box centered over the background: the prefix/suffix
        // background is dimmed, the overlay between them stays bright + intact.
        $fg = "\e[1mAB\e[0m"; // 2 visible cells, styled
        $bg = \implode("\n", \array_fill(0, 5, \str_repeat('.', 20)));

        $out = $this->veil->withBackdrop(60)->composite($fg, $bg, Position::CENTER, Position::CENTER);
        $lines = \explode("\n", $out);
        $fgRow = $lines[2]; // CENTER of 5 rows for a 1-row fg

        // (i) escapes preserved intact on the overlay row (not split char-by-char).
        $this->assertStringContainsString("\e[1mAB\e[0m", $fgRow);
        // (ii) the overlay is bright (dimLine wraps only plain prefix/suffix, not ANSI-
        // prefixed content), so the overlay's own escapes appear intact in the row.
        // Verify the overlay's own style escapes appear.
        $this->assertStringContainsString("\e[1mAB\e[0m", $fgRow, 'overlay is bright and intact');
        // (iii) the surrounding background on the same row IS dimmed with truecolor.
        $this->assertStringContainsString("38;2;", $fgRow, 'prefix/suffix background is dimmed with truecolor');
        // (iii) line count preserved.
        $this->assertSame(5, \substr_count($out, "\n") + 1);
    }

    // ─── animation ─────────────────────────────────────────────────────────────

    public function testWithAnimation(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::FADE);
        $this->assertNotSame($this->veil, $v);
    }

    public function testWithAnimationSlide(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SLIDE);
        $this->assertNotSame($this->veil, $v);
    }

    public function testWithAnimationScale(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SCALE);
        $this->assertNotSame($this->veil, $v);
    }

    public function testPositionYOffset(): void
    {
        $this->assertSame(0, Position::TOP->yOffset(5, 20));
        $this->assertSame(15, Position::BOTTOM->yOffset(5, 20));
        $this->assertSame(7, Position::CENTER->yOffset(6, 20));
    }

    public function testPositionXOffset(): void
    {
        $this->assertSame(0, Position::LEFT->xOffset(10, 40));
        $this->assertSame(30, Position::RIGHT->xOffset(10, 40));
        $this->assertSame(15, Position::CENTER->xOffset(10, 40));
    }

    // ─── z-index ─────────────────────────────────────────────────────────────

    public function testZIndexDefaultsToZero(): void
    {
        $this->assertSame(0, $this->veil->zIndex());
    }

    public function testWithZIndex(): void
    {
        $v = $this->veil->withZIndex(42);
        $this->assertSame(42, $v->zIndex());
    }

    public function testZIndexIsImmutable(): void
    {
        $v1 = $this->veil->withZIndex(1);
        $v2 = $v1->withZIndex(2);
        $this->assertSame(1, $v1->zIndex());
        $this->assertSame(2, $v2->zIndex());
    }

    public function testZIndexNegative(): void
    {
        $v = $this->veil->withZIndex(-10);
        $this->assertSame(-10, $v->zIndex());
    }

    // ─── click-outside-dismiss ─────────────────────────────────────────────────

    public function testClickOutsideDismissDefaultsToFalse(): void
    {
        $this->assertFalse($this->veil->clickOutsideDismiss());
    }

    public function testWithClickOutsideDismiss(): void
    {
        $v = $this->veil->withClickOutsideDismiss(true);
        $this->assertTrue($v->clickOutsideDismiss());
    }

    public function testClickOutsideDismissImmutable(): void
    {
        $v1 = $this->veil->withClickOutsideDismiss(true);
        $v2 = $v1->withClickOutsideDismiss(false);
        $this->assertTrue($v1->clickOutsideDismiss());
        $this->assertFalse($v2->clickOutsideDismiss());
    }

    /**
     * SO-14 (sugar-overlay-015, pin 1): disabling zone markers keeps the
     * documented byte-verbatim mark() promise — and does NOT bypass the
     * id validation that feeds measurement passes.
     */
    public function testZoneMarkersDisabledMarkIsVerbatimButValidationStillRuns(): void
    {
        $v = Veil::new()->withoutZoneMarkers();

        $this->assertSame('OK', $v->mark('z', 'OK'));
        $this->expectException(\InvalidArgumentException::class);
        $v->mark('bad id!', 'x');
    }

    /**
     * SO-14 (sugar-overlay-015, pin 2): the declared always-dismiss
     * hazard — a markerless, dismiss-enabled veil answers TRUE for every
     * click, including one squarely inside the overlay's footprint. The
     * marker-enabled control at identical geometry answers FALSE, so the
     * hazard cannot be waved away as "no such click exists".
     */
    public function testMarkerlessDismissEnabledVeilDismissesEveryClickEvenInItsFootprint(): void
    {
        $mouse = new MouseMsg(1, 1, MouseButton::Left, MouseAction::Press);

        $markerless = Veil::new()->withoutZoneMarkers()->withClickOutsideDismiss(true);
        $frame = $markerless->composite($markerless->mark('z', 'X'), '..........\n..........', Position::TOP, Position::LEFT);
        $this->assertTrue(
            $markerless->scan($frame)->isClickOutside($mouse),
            'a markerless veil registers no zones, so its own footprint counts as outside',
        );

        $enabled = Veil::new()->withClickOutsideDismiss(true);
        $markedFrame = $enabled->composite($enabled->mark('z', 'X'), '..........\n..........', Position::TOP, Position::LEFT);
        $this->assertFalse(
            $enabled->scan($markedFrame)->isClickOutside($mouse),
            'same geometry WITH markers: the click lands inside the zone',
        );
    }

    /**
     * SO-14 (sugar-overlay-015, pin 3): the flag acts on FUTURE
     * envelopes only — flipping withoutZoneMarkers() on a clone that
     * already carries a scanned frame does not erase the scanner it
     * inherited (the scan() docblock's carry-forward law), and the next
     * frame it composes registers no new zones. Pinned as truth: zones
     * never resurrect; they simply were never dropped.
     */
    public function testFlippingZoneMarkersOffKeepsThePriorScanAndEmitsNoNewZones(): void
    {
        $v = Veil::new();
        $scanned = $v->scan($v->mark('z', 'X'));
        $this->assertNotNull($scanned->hit(1, 1));

        $flipped = $scanned->withoutZoneMarkers();
        $this->assertNotNull($flipped->hit(1, 1), 'the inherited scanner stays authoritative');

        $next = $flipped->composite($flipped->mark('z2', 'Y'), '..........\n..........', Position::BOTTOM, Position::LEFT);
        $rescanned = $flipped->withoutSession()->scan($next);
        $this->assertNull($rescanned->hit(1, 2), 'the markerless frame registers nothing — scan replaces wholesale');
    }

    /**
     * SO-15 (sugar-overlay-030): focus geometry is PUBLISHED — a scanned
     * clone answers zoneRects() (current scan, scan order, 1-based paint
     * rects) and lastZoneRect($id) (null for unknown ids), the same cell
     * space hit() reads, so a keyboard layer draws its ring from the one
     * geometry the pointer already uses. A markerless scan publishes
     * nothing (the SO-14 hazard, seen from the ring side).
     */
    public function testScannedClonePublishesZoneGeometryForFocusRings(): void
    {
        $v = Veil::new();
        $fg = $v->mark('ok', 'OK') . "\n" . $v->mark('cancel', 'Cancel');
        $frame = $v->composite($fg, str_repeat("..............\n", 4), Position::TOP, Position::LEFT);

        $scanned = $v->scan($frame);
        $this->assertSame([
            ['id' => 'ok',     'x' => 1, 'y' => 1, 'w' => 2, 'h' => 1],
            ['id' => 'cancel', 'x' => 1, 'y' => 2, 'w' => 6, 'h' => 1],
        ], $scanned->zoneRects());
        $this->assertSame(['x' => 1, 'y' => 1, 'w' => 2, 'h' => 1], $scanned->lastZoneRect('ok'));
        $this->assertNull($scanned->lastZoneRect('nope'));

        // one geometry, two readers: the click-side Zone and the ring rect agree
        $zone = $scanned->hit(1, 1);
        $this->assertNotNull($zone);
        $this->assertSame($zone->id, 'ok');
        $this->assertSame(['x' => $zone->startCol, 'y' => $zone->startRow, 'w' => $zone->width(), 'h' => $zone->height()], $scanned->lastZoneRect('ok'));

        $plain = Veil::new()->withoutZoneMarkers();
        $markerless = $plain->composite($plain->mark('z', 'X'), '..........\n..........', Position::TOP, Position::LEFT);
        $this->assertSame([], $plain->scan($markerless)->zoneRects());
    }

    public function testIsClickOutsideReturnsFalseWhenDismissDisabled(): void
    {
        // Mark content covering coordinate (1,1) and scan it so click at (1,1) is inside the zone
        $marked = $this->veil->mark('test-zone', 'X');
        $v = $this->veil->withClickOutsideDismiss(true)->scan($marked);
        $mouse = new MouseMsg(1, 1, MouseButton::Left, MouseAction::Press);
        $this->assertFalse($v->isClickOutside($mouse));
    }

    public function testIsClickOutsideThrowsWhenNotScanned(): void
    {
        $v = $this->veil->withClickOutsideDismiss(true);
        $mouse = new MouseMsg(999, 999, MouseButton::Left, MouseAction::Press);
        $this->expectException(\RuntimeException::class);
        $v->isClickOutside($mouse);
    }

    // ─── auto-size ──────────────────────────────────────────────────────────

    public function testAutoSizeDefaultsToFalse(): void
    {
        $this->assertFalse($this->veil->autoSize());
    }

    public function testWithAutoSize(): void
    {
        $v = $this->veil->withAutoSize(true);
        $this->assertTrue($v->autoSize());
    }

    public function testAutoSizeImmutable(): void
    {
        $v1 = $this->veil->withAutoSize(true);
        $v2 = $v1->withAutoSize(false);
        $this->assertTrue($v1->autoSize());
        $this->assertFalse($v2->autoSize());
    }

    public function testDeprecatedAutoSizePairEmitsEUserDeprecationAndBehavesUnchanged(): void
    {
        // The pair used to be a silent no-op; each call now emits exactly
        // one E_USER_DEPRECATED naming the live alternative, while the
        // behavior contract (new instance, flag round-trips) is unchanged.
        // expectDeprecation() does not exist in PHPUnit 10.5 (added in 11.5),
        // so this is the house capture pattern (canonical sugar-colorprofile
        // ProbeReportTest legacy-shim pin).
        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): bool {
            if ($severity === \E_USER_DEPRECATED) {
                $raised[] = $message;

                return true;
            }

            return false;
        });

        try {
            $v = $this->veil->withAutoSize(true);
            $flag = $v->autoSize();
        } finally {
            restore_error_handler();
        }

        $this->assertCount(2, $raised, 'one deprecation per deprecated call');
        $this->assertStringContainsString('withAutoSize()', $raised[0]);
        $this->assertStringContainsString('withBorder()', $raised[0], 'the setter notice names the live alternative');
        $this->assertStringContainsString('Veil::autoSize()', $raised[1]);
        $this->assertNotSame($this->veil, $v, 'the setter still returns a new instance');
        $this->assertTrue($flag, 'the flag still round-trips');
    }

    // ─── border chrome ──────────────────────────────────────────────────────

    public function testBorderDefaultsToNull(): void
    {
        $this->assertNull($this->veil->border());
    }

    public function testWithBorder(): void
    {
        $border = Border::normal();
        $v = $this->veil->withBorder($border);
        $this->assertNotNull($v->border());
        $this->assertSame($border, $v->border());
    }

    public function testBorderImmutable(): void
    {
        $border1 = Border::normal();
        $border2 = Border::thick();
        $v1 = $this->veil->withBorder($border1);
        $v2 = $v1->withBorder($border2);
        $this->assertSame($border1, $v1->border());
        $this->assertSame($border2, $v2->border());
    }

    public function testApplyBorderChromeReturnsContentUnchangedWhenNoBorder(): void
    {
        $content = "Hello\nWorld";
        $result = $this->veil->applyBorderChrome($content);
        $this->assertSame($content, $result);
    }

    public function testApplyBorderChromeWrapsContentWithBorder(): void
    {
        $v = $this->veil->withBorder(Border::normal());
        $content = "Hi";
        $result = $v->applyBorderChrome($content);
        // Normal border adds box-drawing characters around content
        $this->assertStringContainsString('┌', $result);
        $this->assertStringContainsString('─', $result);
        $this->assertStringContainsString('┐', $result);
    }

    public function testApplyBorderChromeWithThickBorder(): void
    {
        $v = $this->veil->withBorder(Border::thick());
        $result = $v->applyBorderChrome("X");
        $this->assertStringContainsString('━', $result);
    }

    // ─── autoSize behavior in composite ─────────────────────────────────────

    public function testCompositeAutoSizeComputesDimensionsFromBorderedContent(): void
    {
        // When autoSize is true and border is set, dimensions should be computed
        // from the border-chromed content, not the raw content.
        $v = Veil::new()
            ->withAutoSize(true)
            ->withBorder(Border::normal());

        $bg = "....................\n....................\n....................";
        $fg = "Hi";

        // With normal border around "Hi", the bordered content is ~5 chars wide
        // (┌──┐ + Hi + ──┐ = more than just "Hi")
        $result = $v->composite($fg, $bg, Position::TOP, Position::LEFT);
        $lines = $v->splitLines($result);

        // The bordered content starts with box-drawing chars, not raw content
        $this->assertStringStartsWith('┌', $lines[0]);
        $this->assertStringContainsString('Hi', $result);
    }

    public function testCompositeAutoSizeWithoutBorderBehavesNormally(): void
    {
        // When autoSize is true but no border is set, dimensions come from raw content
        $v = Veil::new()->withAutoSize(true);

        $bg = "....................\n....................";
        $fg = "Hi";

        $result = $v->composite($fg, $bg, Position::TOP, Position::LEFT);
        $lines = $v->splitLines($result);

        // Should have "Hi" at the start, no border chars
        $this->assertStringStartsWith('Hi', $lines[0]);
    }

    public function testCompositeAppliesBorderChromeWithoutAutoSize(): void
    {
        // M3 (docs-fix-1023): border chrome is UNCONDITIONAL. The old
        // autoSize gate made withBorder() silently inert unless the caller
        // also discovered withAutoSize() — the README always promised the
        // border alone. autoSize is now a documented no-op; a set border
        // wraps the foreground on every composite, flagged or not.
        $v = Veil::new()
            ->withAutoSize(false)
            ->withBorder(Border::normal());

        $bg = "....................\n....................\n....................";
        $fg = "Hi";

        $result = $v->composite($fg, $bg, Position::TOP, Position::LEFT);
        $lines = $v->splitLines($result);

        // Bordered block is placed, not the raw "Hi".
        $this->assertStringStartsWith('┌', $lines[0]);
        $this->assertStringContainsString('Hi', $result);
        $this->assertStringNotContainsString('Hi', $lines[0]);
    }

    // ─── combinations ─────────────────────────────────────────────────────────

    public function testChainingAllNewMethods(): void
    {
        $border = Border::rounded();
        $v = $this->veil
            ->withZIndex(5)
            ->withClickOutsideDismiss(true)
            ->withAutoSize(true)
            ->withBorder($border);

        $this->assertSame(5, $v->zIndex());
        $this->assertTrue($v->clickOutsideDismiss());
        $this->assertTrue($v->autoSize());
        $this->assertSame($border, $v->border());
    }

    public function testWithZIndexReturnsNewInstance(): void
    {
        $original = $this->veil;
        $modified = $this->veil->withZIndex(10);
        $this->assertNotSame($original, $modified);
        $this->assertSame(0, $original->zIndex());
        $this->assertSame(10, $modified->zIndex());
    }

    // ─── Scanner: scan() / hit() ──────────────────────────────────────────────

    public function testMarkWrapsContentWithZoneMarkers(): void
    {
        $marked = $this->veil->mark('btn-1', 'Click me');
        // Mark::wrap uses U+E000/U+E001 private-use sentinels
        $this->assertStringContainsString('Click me', $marked);
        // Should contain the open and close sentinels around the content
        $this->assertStringContainsString("\u{E000}", $marked);
        $this->assertStringContainsString("\u{E001}", $marked);
    }

    public function testScanHitDetectsZoneInside(): void
    {
        // Mark some content with a zone marker and scan it directly.
        // This tests the scanner integration without going through composite()
        // (which has a separate multi-byte UTF-8 encoding issue).
        $marked = $this->veil->mark('overlay-zone', 'XYZ');
        $rendered = $marked; // In real use, this would be the full terminal output

        // scan() parses zone markers and returns a new Veil with updated scanner
        $veiled = $this->veil->scan($rendered);

        // hit() should find the overlay-zone at coordinates inside the marked content
        $zone = $veiled->hit(1, 1);
        $this->assertNotNull($zone);
        $this->assertSame('overlay-zone', $zone->id);
    }

    public function testScanHitReturnsNullOutsideZone(): void
    {
        $marked = $this->veil->mark('centered', 'ABC');
        $rendered = $marked;

        $veiled = $this->veil->scan($rendered);

        // Coordinates far outside any content should return null
        $zone = $veiled->hit(999, 999);
        $this->assertNull($zone);
    }

    public function testScanReturnsNewInstanceForChaining(): void
    {
        $marked = $this->veil->mark('zone-a', 'A');
        $rendered = $marked;

        $result = $this->veil->scan($rendered);
        // scan() returns a new instance (immutable via mutate)
        $this->assertNotSame($this->veil, $result);
    }

    public function testScanUpdatesScannerAndLastRendered(): void
    {
        // scan() hands the clone a FRESH scanned Scanner (zone state must
        // not leak across with*() clones); the constructor's ?? Scanner::new()
        // fallback only serves uncannned instances.
        $marked = $this->veil->mark('test-zone', 'B');
        $rendered = $marked;

        $veiled = $this->veil->scan($rendered);

        // The new instance should have the scanned content
        $zone = $veiled->hit(1, 1);
        $this->assertNotNull($zone);
        $this->assertSame('test-zone', $zone->id);
    }

    public function testWithCallsAfterScanKeepTheScannedZones(): void
    {
        // A model update between the render and the click (new content, a
        // z-index bump, …) must not wipe the hit-test state: the old mutate()
        // dropped the scanner while carrying lastRendered, so every click
        // read as outside and the unscanned guard never fired.
        $scanned = $this->veil->withClickOutsideDismiss()->scan($this->veil->mark('modal', 'HELLO'));
        $inside = new MouseMsg(2, 1, MouseButton::Left, MouseAction::Press);

        $this->assertFalse($scanned->isClickOutside($inside));
        foreach ([
            $scanned->withZIndex(5),
            $scanned->withContent('updated body'),
            $scanned->withBackdrop(40),
            $scanned->withAnimation(null),
            $scanned->withPosition(Position::TOP, Position::LEFT),
            $scanned->withoutSession(),
        ] as $updated) {
            $this->assertSame('modal', $updated->hit(2, 1)?->id);
            $this->assertFalse($updated->isClickOutside($inside));
        }
    }

    public function testRescanAfterWithReplacesTheZones(): void
    {
        $first = $this->veil->scan($this->veil->mark('old', 'XY'));
        $second = $first->withZIndex(1)->scan($this->veil->mark('new', 'XY'));

        $this->assertSame('new', $second->hit(1, 1)?->id);
        $this->assertSame('old', $first->hit(1, 1)?->id, 'rescanning a clone must not retro-change the original');
    }

    public function testHitWithoutScanReturnsNull(): void
    {
        // Fresh veil with no scan() called
        $zone = $this->veil->hit(1, 1);
        $this->assertNull($zone);
    }

    public function testScanHitDetectsZoneById(): void
    {
        // Test that zone is correctly registered by scanning marked content.
        // The internal scanner records zones during scan().
        $marked = $this->veil->mark('my-btn', 'OK');
        $veiled = $this->veil->scan($marked);

        // After scan(), hit() should find zones by their position
        $zone = $veiled->hit(1, 1);
        $this->assertNotNull($zone);
        $this->assertSame('my-btn', $zone->id);
    }

    // ─── animate() ───────────────────────────────────────────────────────────

    public function testAnimateWithoutAnimationSetReturnsCompositeResult(): void
    {
        $bg = "....................\n....................";
        $fg = "X";

        // Without animation set, animate() should behave like composite()
        $result = $this->veil->animate($fg, $bg, Position::TOP, Position::LEFT, 0.5);

        // Should composite the foreground onto the background
        $this->assertStringContainsString('X', $result);
        $this->assertStringContainsString('.', $result);
    }

    public function testAnimateWithSlideAnimationAtProgressZero(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SLIDE);
        $bg = "....................\n....................";
        $fg = "Test";

        $result = $v->animate($fg, $bg, Position::TOP, Position::LEFT, 0.0);

        // At progress 0, animation offsets are applied but content still appears
        $this->assertIsString($result);
    }

    public function testAnimateWithSlideAnimationAtProgressOne(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SLIDE);
        $bg = "....................\n....................";
        $fg = "Test";

        // At progress 1, offsets should be 0, essentially like composite()
        $result = $v->animate($fg, $bg, Position::TOP, Position::LEFT, 1.0);

        $this->assertStringContainsString('Test', $result);
    }

    public function testAnimateWithFadeAnimation(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::FADE);
        $bg = "....................\n....................";
        $fg = "Fade";

        // Not the old "terminal limitations" no-op: the fade paints the
        // word through the gray pen (opacity 50 at the midpoint → level
        // 128, derived once) over undimmed background dots.
        $result = $v->withoutSession()->animate($fg, $bg, Position::TOP, Position::LEFT, 0.5);

        $this->assertSame(
            "\e[38;2;128;128;128mFade\e[39m................\n....................",
            $result,
        );
    }

    public function testAnimateWithScaleAnimation(): void
    {
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SCALE);
        $bg = "....................\n....................";
        $fg = "A\nB\nC\nD\nE";

        $result = $v->animate($fg, $bg, Position::TOP, Position::LEFT, 0.5);

        // At 50% progress, some lines may not appear due to scale animation
        $this->assertIsString($result);
    }

    public function testAnimateWithScaleAnimationAtProgressOneReturnsFullContent(): void
    {
        // At progress 1.0, animation block is skipped (progress < 1.0 check)
        // but animate() passes full foreground to composite
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SCALE);
        $bg = "....................\n....................\n....................\n....................\n....................\n....................";
        $fg = "A\nB\nC\nD\nE";

        $result = $v->animate($fg, $bg, Position::TOP, Position::LEFT, 1.0);

        $this->assertStringContainsString('A', $result);
        $this->assertStringContainsString('E', $result);
    }

    public function testAnimateProgressOneSkipsAnimationBlock(): void
    {
        // At progress >= 1.0, animation is not applied
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SCALE);
        $bg = "....................";
        $fg = "X";

        $result = $v->animate($fg, $bg, Position::TOP, Position::LEFT, 1.0);

        // Should composite X at top-left, animation block skipped
        $this->assertStringStartsWith('X', $result);
    }

    public function testAnimateProgressLessThanOneAppliesAnimation(): void
    {
        // At progress < 1.0, animation is applied
        $v = $this->veil->withAnimation(\SugarCraft\Overlay\Animation\AnimationKind::SCALE);
        $bg = "....................\n....................\n....................";
        $fg = "A\nB\nC\nD\nE\nF";

        $result = $v->animate($fg, $bg, Position::TOP, Position::LEFT, 0.99);

        // At near-full progress, most content visible but still via animation
        $this->assertIsString($result);
    }

    /**
     * Benchmark: diff-based composite emits fewer bytes than full re-render
     * for small changes between consecutive frames.
     *
     * Frame 1: full composite output
     * Frame 2: delta output (≤30 bytes for a small foreground change)
     * Frame 3: delta output (≤30 bytes for another small foreground change)
     * Total delta: ≤60 bytes for 2 delta frames (30×2)
     */
    public function testDiffEmissionByteBenchmark(): void
    {
        $bg = str_repeat("background line\n", 10);
        $fg1 = "overlay";
        $fg2 = "overlay!";
        $fg3 = "overlay!!";

        // Frame 1: full composite
        $out1 = $this->veil->composite($fg1, $bg, Position::CENTER, Position::CENTER);
        $bytes1 = \strlen($out1);

        // Frame 2: small foreground change
        $out2 = $this->veil->composite($fg2, $bg, Position::CENTER, Position::CENTER);
        $bytes2 = \strlen($out2);

        // Frame 3: another small foreground change
        $out3 = $this->veil->composite($fg3, $bg, Position::CENTER, Position::CENTER);
        $bytes3 = \strlen($out3);

        // First frame is full output (baseline)
        $this->assertGreaterThan(50, $bytes1, 'Frame 1 should be full output');

        // Subsequent frames should be delta (≤30 bytes per frame for small changes)
        $this->assertLessThanOrEqual(30, $bytes2, 'Frame 2 delta should be ≤30 bytes');
        $this->assertLessThanOrEqual(30, $bytes3, 'Frame 3 delta should be ≤30 bytes');

        // Total delta bytes for 2 frames should be ≤60 (30×2)
        $totalDelta = $bytes2 + $bytes3;
        $this->assertLessThanOrEqual(60, $totalDelta, 'Total delta bytes for 2 frames should be ≤60');
    }

    /**
     * Regression for the FIX-2 deferred-buffer change.
     *
     * The diff-buffer build is now deferred from frame 1 to the first subsequent
     * same-dimension composite. Public behavior must be IDENTICAL to before:
     *  (a) a fresh Veil's first composite() returns the FULL output;
     *  (b) a REUSED Veil's second same-dim composite() returns a DELTA (not the full
     *      output) for a small change;
     *  (c) a resize (changed dimensions) returns the FULL output again.
     */
    public function testDeferredBufferPreservesFullThenDeltaThenFullOnResize(): void
    {
        $bg = str_repeat("background line\n", 10);

        // (a) Fresh instance, first frame → full output.
        $full = $this->veil->composite("overlay", $bg, Position::CENTER, Position::CENTER);
        $this->assertStringContainsString('background line', $full, 'Frame 1 should be the full composite output');
        $this->assertGreaterThan(50, \strlen($full), 'Frame 1 should be full output, not a delta');

        // (b) Reused instance, second frame, same dims, small change → delta.
        $delta = $this->veil->composite("overlay!", $bg, Position::CENTER, Position::CENTER);
        $this->assertStringNotContainsString('background line', $delta, 'Frame 2 should be a delta, not the full frame');
        $this->assertLessThanOrEqual(30, \strlen($delta), 'Frame 2 delta should be small');

        // (c) Resize (taller background → changed dimensions) → full output again.
        $biggerBg = str_repeat("background line\n", 14);
        $fullAgain = $this->veil->composite("overlay!", $biggerBg, Position::CENTER, Position::CENTER);
        $this->assertStringContainsString('background line', $fullAgain, 'A resize should re-emit the full output');
        $this->assertGreaterThan(50, \strlen($fullAgain), 'Resize frame should be full output, not a delta');

        // After the resize full frame, a subsequent same-dim composite is a delta again.
        $deltaAfterResize = $this->veil->composite("overlay!!", $biggerBg, Position::CENTER, Position::CENTER);
        $this->assertStringNotContainsString('background line', $deltaAfterResize, 'Post-resize frame 2 should be a delta');
        $this->assertLessThanOrEqual(30, \strlen($deltaAfterResize), 'Post-resize delta should be small');
    }

    /**
     * A FRESH Veil per composite() (exactly what CommandPalette does) must always
     * return the full output and must never reach the diff/buffer path — that is the
     * case FIX-2 makes cheap by deferring the buffer build.
     */
    public function testFreshInstancePerComposite_alwaysFullOutput(): void
    {
        $bg = str_repeat("background line\n", 10);
        foreach (["a", "ab", "abc"] as $fg) {
            $out = Veil::new()->composite($fg, $bg, Position::CENTER, Position::CENTER);
            $this->assertStringContainsString('background line', $out, 'Fresh-instance composite must be full output');
        }
    }

    /**
     * resetPreviousFrame() must restart the first-frame path so the next composite()
     * emits the full output again.
     */
    public function testResetPreviousFrameRestartsFullOutput(): void
    {
        $bg = str_repeat("background line\n", 10);

        $this->veil->composite("overlay", $bg, Position::CENTER, Position::CENTER);
        $delta = $this->veil->composite("overlay!", $bg, Position::CENTER, Position::CENTER);
        $this->assertStringNotContainsString('background line', $delta, 'Second frame is a delta before reset');

        $this->veil->resetPreviousFrame();

        $full = $this->veil->composite("overlay!!", $bg, Position::CENTER, Position::CENTER);
        $this->assertStringContainsString('background line', $full, 'After reset, composite re-emits full output');
    }

    /**
     * The reused-instance diff path (bufferFromOutput -> diff -> DiffEncoder) must
     * handle multibyte UTF-8 lines correctly. A box-drawing/UTF-8 overlay runs through
     * bufferFromOutput where each multibyte rune occupies one byte-index but several
     * bytes, exercising the byte-tail edge ($col < strlen($line) but past the rune
     * count -> ''). An identical second frame must produce a zero-byte delta (the
     * sugar-cellbuffer DiffEncoder MM03 contract: the empty op list emits nothing;
     * the home-CUP open rides non-empty streams only); a changed multibyte second
     * frame must produce a delta carrying the changed cells without error.
     */
    public function testMultibyteLineThroughDiffBuffer(): void
    {
        $bg = str_repeat("background line padding here\n", 6);
        $fg = "┌──────────┐\n│ café ☕ │\n└──────────┘";

        // First frame: full output, remembered as the previous buffer source.
        $this->veil->composite($fg, $bg, Position::CENTER, Position::CENTER);

        // Identical second frame at same dims -> reused diff path -> zero bytes.
        $same = $this->veil->composite($fg, $bg, Position::CENTER, Position::CENTER);
        $this->assertSame('', $same, 'Identical multibyte frame yields nothing (MM03: the empty op list encodes to zero bytes)');

        // Changed multibyte second frame -> non-empty delta, no errors, still UTF-8.
        $fg2 = "┌──────────┐\n│ thé ☕ │\n└──────────┘";
        $delta = $this->veil->composite($fg2, $bg, Position::CENTER, Position::CENTER);
        $this->assertNotSame('', $delta, 'Changed multibyte frame yields a delta');
        $this->assertStringNotContainsString('background line', $delta, 'Changed frame is a delta, not full output');
    }

    /**
     * Byte-for-byte pins for the diff path over wide (CJK) and ASCII frames.
     *
     * These goldens were RE-DERIVED when bufferFromOutput() became width-
     * faithful (audit fix, sugar-overlay): the pre-fix walk gave every grapheme
     * one column, so a CJK frame diff sprayed a corrupted run of background
     * text ("\e[4;14HXding here") to "repair" phantom tail cells. With wide
     * heads + continuation cells, changing line 2's last full-width ト to X
     * replaces the head at column 18 AND the continuation at column 19 — and
     * nothing further right shifts, because "ing here" sits where the
     * terminal actually paints it. ASCII (all width-1) is unchanged.
     */
    public function testBufferFromOutputDiffBytesAreStableAcrossMbRefactor(): void
    {
        $bg  = str_repeat("background line padding here\n", 6);

        // Wide-CJK overlay: one-character change on line 2 between frames.
        $cjk = Veil::new();
        $cjk->composite("日本語テスト\nコンポジット", $bg, Position::CENTER, Position::CENTER);
        $cjkDelta = $cjk->composite("日本語テスト\nコンポジッX", $bg, Position::CENTER, Position::CENTER);
        $this->assertSame(
            "\e[1;1H\e[4;19HXd",
            $cjkDelta,
            'Wide-CJK delta must open with the frame anchor, then repair only the changed head+continuation columns, not the shifted phantom tail',
        );

        // ASCII overlay: single-character change between frames.
        $ascii = Veil::new();
        $ascii->composite("overlay-one\noverlay-two", $bg, Position::CENTER, Position::CENTER);
        $asciiDelta = $ascii->composite("overlay-one\noverlay-tXo", $bg, Position::CENTER, Position::CENTER);
        $this->assertSame(
            "\e[1;1H\e[4;18HX",
            $asciiDelta,
            'ASCII diff-path bytes must be the frame anchor plus the pre-refactor mb_substr() addressing, byte-identical',
        );

        // An identical CJK frame still yields zero bytes (MM03: the empty
        // op list encodes to nothing — no spurious churn, no anchor).
        $same = Veil::new();
        $same->composite("日本語テスト\nコンポジット", $bg, Position::CENTER, Position::CENTER);
        $this->assertSame(
            '',
            $same->composite("日本語テスト\nコンポジット", $bg, Position::CENTER, Position::CENTER),
            'An unchanged multibyte frame must produce zero bytes',
        );
    }

    // ─── Step 3: per-veil position ──────────────────────────────────────────────

    public function testWithPositionReturnsNewInstance(): void
    {
        $v = $this->veil->withPosition(Position::TOP, Position::RIGHT, x: 5, y: 3);
        $this->assertNotSame($this->veil, $v);
    }

    public function testWithPositionSetsPositionAccessors(): void
    {
        $v = $this->veil->withPosition(Position::TOP, Position::RIGHT, x: 5, y: 3);
        $this->assertSame(Position::TOP, $v->vPosition());
        $this->assertSame(Position::RIGHT, $v->hPosition());
        $this->assertSame(5, $v->positionX());
        $this->assertSame(3, $v->positionY());
    }

    public function testPositionDefaultsToNullsAndZeros(): void
    {
        $v = Veil::new();
        $this->assertNull($v->vPosition());
        $this->assertNull($v->hPosition());
        $this->assertSame(0, $v->positionX());
        $this->assertSame(0, $v->positionY());
    }

    public function testPositionIsImmutable(): void
    {
        $v1 = $this->veil->withPosition(Position::TOP, Position::LEFT, x: 1, y: 2);
        $v2 = $v1->withPosition(Position::BOTTOM, Position::RIGHT, x: 10, y: 20);
        // Original unchanged
        $this->assertSame(Position::TOP, $v1->vPosition());
        $this->assertSame(Position::LEFT, $v1->hPosition());
        $this->assertSame(1, $v1->positionX());
        $this->assertSame(2, $v1->positionY());
        // New instance has new values
        $this->assertSame(Position::BOTTOM, $v2->vPosition());
        $this->assertSame(Position::RIGHT, $v2->hPosition());
        $this->assertSame(10, $v2->positionX());
        $this->assertSame(20, $v2->positionY());
    }

    // ─── Step 5: withoutSession ─────────────────────────────────────────────────

    public function testWithoutSessionReturnsFreshSessionInstance(): void
    {
        // First composite to establish session state
        $bg = str_repeat("background line\n", 10);
        $this->veil->composite("overlay", $bg, Position::CENTER, Position::CENTER);

        // withoutSession() creates a copy with fresh RenderSession
        $fresh = $this->veil->withoutSession();
        $this->assertNotSame($this->veil, $fresh);

        // A composite on the fresh veil emits full output (no prior state)
        $full = $fresh->composite("overlay!", $bg, Position::CENTER, Position::CENTER);
        $this->assertStringContainsString('background line', $full, 'withoutSession veil should emit full frame');
        $this->assertGreaterThan(50, \strlen($full));
    }

    public function testWithoutSessionPreservesOtherProperties(): void
    {
        $v = $this->veil
            ->withBackdrop(60)
            ->withZIndex(5)
            ->withPosition(Position::TOP, Position::LEFT, x: 2, y: 1);

        $fresh = $v->withoutSession();

        // Other properties preserved (zIndex and position accessors)
        $this->assertSame(5, $fresh->zIndex());
        $this->assertSame(Position::TOP, $fresh->vPosition());
        $this->assertSame(Position::LEFT, $fresh->hPosition());
        $this->assertSame(2, $fresh->positionX());
        $this->assertSame(1, $fresh->positionY());
        // Backdrop is preserved through the chain (verify composite behavior)
        // Session state is observable too: withoutSession() swaps in a fresh
        // RenderSession, so content the original already remembers is emitted
        // as a full frame again — and the backdrop survives into that frame.
        $bg = str_repeat(' ', 20);
        $full1 = $v->composite('X', $bg, Position::TOP, Position::LEFT);
        $this->assertSame(
            'X'."\e[38;2;102;102;102m".str_repeat(' ', 19)."\e[39m",
            $full1,
            'backdrop 60 renders through the copy chain (255 x 0.4 = 102 grey pen behind the bright glyph)',
        );

        $delta = $v->composite('X', $bg, Position::TOP, Position::LEFT);
        $this->assertSame(
            '',
            $delta,
            'the original session remembers the frame: a repaint ships zero bytes (MM03)',
        );

        $this->assertSame(
            $full1,
            $fresh->composite('X', $bg, Position::TOP, Position::LEFT),
            'withoutSession() resets the remembered frame: the same content is a full emission again',
        );
    }

    // ─── Step 6: backdrop delta correctness ─────────────────────────────────────

    /**
     * With backdrop active and ANSI-aware cell mapping, a small foreground
     * change on frame 2 should produce a small delta (not near-full-frame).
     * This is the specific case the bufferFromOutput bug broke.
     */
    public function testBackdropDeltaIsSmallForMinorForegroundChange(): void
    {
        $bg = str_repeat(" ", 50) . "\n" . str_repeat(" ", 50);
        $veil = Veil::new()->withBackdrop(50);

        // Frame 1: full output
        $frame1 = $veil->composite("X", $bg, Position::TOP, Position::LEFT);
        $this->assertStringContainsString('X', $frame1);
        $this->assertGreaterThan(50, \strlen($frame1));

        // Frame 2: only foreground changes "X" -> "Y"
        $frame2 = $veil->composite("Y", $bg, Position::TOP, Position::LEFT);
        $this->assertStringNotContainsString('background line', $frame2, 'Frame 2 should be delta, not full output');
        // The delta should be small (much less than full frame)
        $this->assertLessThanOrEqual(50, \strlen($frame2), 'Backdrop delta should be small for single-char change');
    }

    /**
     * Verify that truecolor opacity blend produces visually distinct outputs
     * at 25/50/75/100 backdrop opacity — no longer collapsed to ~2 states.
     */
    public function testDimOpacity25ProducesDistinctOutput(): void
    {
        // Exact grey per opacity: (int) round(255 * (1 - opacity/100)) —
        // 25 -> 191, 50 -> 128, 75 -> 64, 100 -> 0.
        $bg = str_repeat(' ', 20);
        $frames = [];
        foreach ([25 => 191, 50 => 128, 75 => 64, 100 => 0] as $opacity => $grey) {
            $frames[$opacity] = Veil::new()
                ->withBackdrop($opacity)
                ->composite('X', $bg, Position::TOP, Position::LEFT);
            $this->assertStringContainsString(
                "\e[38;2;{$grey};{$grey};{$grey}m",
                $frames[$opacity],
                "backdrop {$opacity}% must paint the {$grey}-grey dim pen",
            );
        }
        foreach (array_keys($frames) as $a) {
            foreach (array_keys($frames) as $b) {
                if ($a < $b) {
                    $this->assertNotSame($frames[$a], $frames[$b], "opacities {$a} and {$b} must not collapse");
                }
            }
        }
    }

    // ─── dimLine ANSI preservation ─────────────────────────────────────────────

    /**
     * dimLine wraps EVERY non-empty line when a dim is active — M4, 2026-11-03.
     *
     * The old early-return for escape-led lines meant a fully styled backdrop
     * (a syntax-highlighted file, an OSC-8 hyperlink row) never dimmed under a
     * scrim at all: stacked modals showed un-dimmed bands. The wrap only
     * prepends/appends SGRs, so the payload still survives byte-intact; the
     * line's own color pen (set after the dim pen) wins for its styled cells,
     * and only default-pen cells read dimmed.
     */
    public function testDimLinePreservesAnsiPrefixedLines(): void
    {
        $v = Veil::new()->withBackdrop(100);

        // Line starting with ANSI bold escape
        $ansiLine = "\e[1mBOLD TEXT\e[0m";
        $bg = str_repeat($ansiLine . "\n", 3);

        $result = $v->composite("X", $bg, Position::TOP, Position::LEFT);
        $lines = $this->veil->splitLines($result);

        // The payload survives intact inside the dim wrap…
        $this->assertStringContainsString("\e[1mBOLD TEXT\e[0m", $result);
        // …and the escape-led line IS now dimmed (old pin asserted the
        // opposite; flipped with M4 — the scrim reaching styled rows is the
        // whole point of a scrim).
        $this->assertStringContainsString("38;2;0;0;0", $lines[1] ?? '');
        $this->assertStringStartsWith("\e[38;2;0;0;0m\e[1m", $lines[1] ?? '');
        $this->assertStringEndsWith("\e[0m\e[39m", $lines[1] ?? '');
    }

    /**
     * Test that dimLine applies truecolor dimming to plain lines.
     */
    public function testDimLineDimsPlainLines(): void
    {
        $v = Veil::new()->withBackdrop(100);
        $bg = "..........";

        $result = $v->composite("X", $bg, Position::TOP, Position::LEFT);
        $lines = $this->veil->splitLines($result);

        // The background line (not the foreground row) should be dimmed with truecolor
        $this->assertStringContainsString("38;2;0;0;0", $lines[1] ?? $lines[0]);
    }

    // ─── Composite off-screen right ────────────────────────────────────────────

    /**
     * Test composite when foreground x position is beyond background width.
     * The foreground is entirely off-screen right, background should be dimmed.
     */
    public function testCompositeOffScreenRightDimsBackground(): void
    {
        $bg = "..........";  // 10 chars wide
        $fg = "X";

        // Large xOffset puts foreground way off-screen to the right
        // With backdrop enabled, the entire background row should be dimmed
        $v = Veil::new()->withBackdrop(100);
        $result = $v->composite($fg, $bg, Position::TOP, Position::LEFT, xOffset: 999);

        // Entirely clipped: the frame is the fully dimmed background row and
        // the off-screen glyph appears nowhere on the wire.
        $this->assertSame("\e[38;2;0;0;0m..........\e[39m", $result);
    }

    /**
     * Test composite when foreground is partially off-screen right.
     */
    public function testCompositePartiallyOffScreenRight(): void
    {
        $bg = "....................";  // 20 chars
        $fg = "XXXX";  // 4 chars

        // xOffset of 18 puts the 4-char foreground starting at col 18, ending at col 21
        // But background is only 20 wide, so last 2 chars of fg are off-screen
        $v = Veil::new()->withBackdrop(50);
        $result = $v->composite($fg, $bg, Position::TOP, Position::LEFT, xOffset: 18);
        $lines = $this->veil->splitLines($result);

        // Byte-exact: eighteen dimmed dots then the two on-canvas glyphs in
        // the bright foreground pen — columns 20 and 21 are clipped away.
        $this->assertSame(
            "\e[38;2;128;128;128m..................\e[39mXX",
            $result,
        );

        // Geometry, not pen: the painted extent is cells 0..19 and the glyphs
        // land at columns 18 and 19 only.
        $buffer = Buffer::fromString($result, 20, 1);
        $runes = '';
        for ($col = 0; $col < $buffer->width(); ++$col) {
            $runes .= $buffer->cellAt($col, 0)->rune();
        }
        $this->assertSame('..................XX', $runes, 'the clip boundary is the canvas width');
    }

    // ─── Position accessors via withPosition ─────────────────────────────────

    /**
     * Test withPosition threads every argument to its accessor.
     */
    public function testWithPositionSetsAllFourAccessors(): void
    {
        $v = Veil::new()->withPosition(Position::TOP, Position::LEFT, x: 1, y: 2);

        // (The old positionSet flag was write-only dead state and is gone;
        // VeilStack::compositeAll() keys per-veil positioning off the
        // nullable accessors themselves, not a side-channel boolean.)
        $this->assertSame(Position::TOP, $v->vPosition());
        $this->assertSame(Position::LEFT, $v->hPosition());
        $this->assertSame(1, $v->positionX());
        $this->assertSame(2, $v->positionY());
    }

    /**
     * Test position accessors return defaults when withPosition not called.
     */
    public function testPositionAccessorsDefaultWhenNoWithPosition(): void
    {
        $v = Veil::new();

        // Without withPosition, all should be defaults
        $this->assertNull($v->vPosition());
        $this->assertNull($v->hPosition());
        $this->assertSame(0, $v->positionX());
        $this->assertSame(0, $v->positionY());
    }

    // ─── isClickOutside edge cases ────────────────────────────────────────────

    /**
     * Test isClickOutside returns false immediately when clickOutsideDismiss
     * is false (default), without checking scan state.
     */
    public function testIsClickOutsideReturnsFalseWhenDismissNotEnabled(): void
    {
        // Without withClickOutsideDismiss, clickOutsideDismiss is false by default
        $v = Veil::new();
        $mouse = new MouseMsg(999, 999, MouseButton::Left, MouseAction::Press);

        // Should return false immediately (doesn't check scan state when disabled)
        $this->assertFalse($v->isClickOutside($mouse));
    }

    // ─── Empty foreground edge case in composite ──────────────────────────────

    /**
     * Test composite with empty foreground at various positions.
     */
    public function testCompositeEmptyForegroundDimsBackground(): void
    {
        $v = Veil::new()->withBackdrop(50);
        $bg = "............";

        // This IS the empty-scrim state the tripwire announces (sugar-overlay-049),
        // so capture the notice here rather than let it leak into the suite —
        // the dimming bytes are still what the divergence ships.
        $result = '';
        $raised = $this->captureNotices(function () use ($v, $bg, &$result): void {
            $result = $v->composite('', $bg, Position::CENTER, Position::CENTER);
        });

        $this->assertCount(1, $raised, 'the empty-over-scrim composite trips the notice');
        // With empty fg, composite returns bg unchanged but with dimming applied
        // Since fg is empty (height=0), all rows are "not covered" and get dimmed
        $this->assertStringContainsString("38;2;", $result);
    }

    // ─── empty-scrim tripwire (sugar-overlay-049) ─────────────────────────────

    /**
     * Capture every E_USER_NOTICE raised while $fn runs. expectNotice() does
     * not exist in PHPUnit 10.5, so this is the house capture pattern (the
     * same shape as the STEP-09 deprecation pin above).
     *
     * @return list<string>
     */
    private function captureNotices(callable $fn): array
    {
        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): bool {
            if ($severity === \E_USER_NOTICE) {
                $raised[] = $message;

                return true;
            }

            return false;
        });

        try {
            $fn();
        } finally {
            restore_error_handler();
        }

        return $raised;
    }

    /**
     * @dataProvider emptyDoorCases
     */
    public function testIsEmptyAnswersForTheCompositorsOwnEmptinessRule(string $content, bool $expected): void
    {
        // The door is the compositor's rule, not a byte compare: a newline-
        // only frame and an ANSI/marker-only frame paint zero cells, while a
        // single space still blanks one.
        $this->assertSame($expected, Veil::isEmpty($content));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function emptyDoorCases(): array
    {
        return [
            'empty string'      => ['', true],
            'newline only'      => ["\n", true],
            'several newlines'  => ["\n\n\n", true],
            'ansi only'         => ["\x1b[31m\x1b[0m", true],
            'one space'         => [' ', false],
            'one glyph'         => ['X', false],
            'text lines'        => ["a\nb", false],
            'blank then text'   => ["\nX", false],
        ];
    }

    public function testEmptyForegroundOverArmedScrimNoticesOncePerLineage(): void
    {
        // The probe the finding names: empty fg over a real backdrop armed
        // with a scrim ships a full-screen shadow with nothing to dismiss —
        // now announced, and only once per veil lineage (a 60-frame exit
        // animation must not spam 60 notices).
        $bg = "one\ntwo\nthree";

        $raised = $this->captureNotices(function () use ($bg): void {
            $v = Veil::new()->withBackdrop(60);
            $v->composite('', $bg, Position::CENTER, Position::CENTER);
            $v->composite('', $bg, Position::CENTER, Position::CENTER);
        });

        $this->assertCount(1, $raised, 'one notice for two empty composites on one lineage');
        $this->assertStringContainsString('full-screen scrim', $raised[0], 'the notice names the shadow state');
        $this->assertStringContainsString('Veil::isEmpty', $raised[0], 'the notice points at the pre-flight door');
    }

    public function testEmptyScrimLatchIsSharedByWithClonesOfOneLineage(): void
    {
        // The latch rides the RenderSession, which mutate() carries across
        // with*() clones — so a setter between frames does not re-arm it.
        $bg = "one\ntwo\nthree";

        $raised = $this->captureNotices(function () use ($bg): void {
            $w = Veil::new()->withBackdrop(60);
            $w->composite('', $bg, Position::CENTER, Position::CENTER);
            $w->withZIndex(3)->composite('', $bg, Position::CENTER, Position::CENTER);
        });

        $this->assertCount(1, $raised, 'a with*() clone shares the lineage latch');
    }

    public function testResetPreviousFrameRearsTheEmptyScrimNotice(): void
    {
        // reset means fresh start: the latch is keyed on the very session
        // object resetPreviousFrame() clears, so the next empty frame speaks
        // again.
        $bg = "one\ntwo\nthree";

        $raised = $this->captureNotices(function () use ($bg): void {
            $r = Veil::new()->withBackdrop(60);
            $r->composite('', $bg, Position::CENTER, Position::CENTER);
            $r->resetPreviousFrame();
            $r->composite('', $bg, Position::CENTER, Position::CENTER);
        });

        $this->assertCount(2, $raised, 'the reset re-arms the one-shot notice');
    }

    /**
     * The tripwire fires ONLY on the exact broken state. Every safe spelling
     * stays silent, including the two doors a naive "empty fg" check would
     * wrongly catch: a bordered empty content (chrome paints a box) and the
     * stack's internal place() pass (a content-less dim layer is the
     * documented idiom, not a mistake).
     */
    public function testTheSafeSpellingsStaySilent(): void
    {
        $bg = "one\ntwo\nthree";

        $this->captureNotices(function () use ($bg): void {
            // unarmed backdrop — no shadow to announce
            $this->assertCount(0, $this->captureNotices(static fn () => Veil::new()->composite('', $bg, Position::CENTER, Position::CENTER)), 'opacity 0 is silent');
            // empty background — the frame IS the fg, no scrim ships
            $this->assertCount(0, $this->captureNotices(static fn () => Veil::new()->withBackdrop(60)->composite('', '', Position::CENTER, Position::CENTER)), 'empty canvas is silent');
            // non-empty fg — nothing is wrong
            $this->assertCount(0, $this->captureNotices(static fn () => Veil::new()->withBackdrop(60)->composite('HI', $bg, Position::CENTER, Position::CENTER)), 'a real modal is silent');
            // bordered empty fg — the box still paints
            $this->assertCount(0, $this->captureNotices(static fn () => Veil::new()->withBackdrop(60)->withBorder(Border::normal())->composite('', $bg, Position::CENTER, Position::CENTER)), 'bordered empty content is silent');
            // place() — the stack's internal door
            $this->assertCount(0, $this->captureNotices(static fn () => Veil::new()->withBackdrop(60)->place('', $bg, Placement::centered())), 'place() is silent');
        });
    }

    public function testCenteredAnnouncesTheEmptyScrim(): void
    {
        // The one-shot modal preset shares the door: an empty content over an
        // armed scrim is the same broken state.
        $raised = $this->captureNotices(static fn () => Veil::centered('', "one\ntwo\nthree", 50));

        $this->assertCount(1, $raised, 'centered() announces the empty scrim');
    }

    public function testAnimateRoutesTheEmptyScrimNoticeThroughComposite(): void
    {
        // animate() funnels through composite(), so an empty animated frame
        // over an armed scrim is caught — once across the ramp.
        $bg = "one\ntwo\nthree";

        $raised = $this->captureNotices(function () use ($bg): void {
            $av = Veil::new()->withAnimation(AnimationKind::FADE)->withBackdrop(80);
            $av->animate('', $bg, Position::TOP, Position::LEFT, 0.5);
            $av->animate('', $bg, Position::TOP, Position::LEFT, 1.0);
        });

        $this->assertCount(1, $raised, 'the animated empty scrim notices once');
    }

    // ─── Wide-glyph straddle at the overlay clip boundary (LL fix #1) ────────

    /**
     * @dataProvider straddleClipBoundaryCases
     *
     * Width::dropAnsi() drops a wide backdrop grapheme straddling the suffix
     * cut whole, consuming one cell BEYOND the overlay footprint — pre-fix the
     * remainder of the row slid left and the composite was a cell narrower than
     * the backdrop. The clip path now blanks the straddled cell; these pins
     * walk the cut across a wide cell (CJK + SMP emoji) and off it, asserting
     * both the exact row string and the exact cell width at several offsets.
     */
    public function testWideGlyphStraddlingTheClipBoundaryBlanksOneCell(
        string $fg,
        string $bg,
        int $xOffset,
        string $expected,
    ): void {
        $row = explode("\n", Veil::new()->composite($fg, $bg, Position::TOP, Position::LEFT, xOffset: $xOffset))[0];

        $this->assertSame($expected, $row);
        $this->assertSame(Width::string($bg), Width::string($row), 'Composited row keeps the backdrop width exactly');
    }

    /**
     * @return array<string, array{string, string, int, string}>
     */
    public static function straddleClipBoundaryCases(): array
    {
        return [
            // 語 occupies cols 5-6; 'ZZZ' at x=3 covers its left half, so the
            // right half at col 6 becomes a blank instead of shifting fgh left.
            'cut on right half'     => ['ZZZ', 'abcde語fgh', 3, 'abcZZZ fgh'],
            'cut on right half #2'  => ['ZZ', 'abcde語fgh', 4, 'abcdZZ fgh'],
            // SMP emoji (2 cells) straddles the same way.
            'emoji right half'      => ['Z', 'x😀yz', 1, 'xZ yz'],
            // Clean cuts: right of the wide cell / exactly at its head — no blank.
            'cut past wide cell'    => ['QQQQQ', 'abcde語fgh', 4, 'abcdQQQQQh'],
            'cut at wide head'      => ['ZZZZ', 'abcde語fgh', 1, 'aZZZZ語fgh'],
            'wide overlay inside'   => ['語', 'ab語cd', 3, 'ab 語d'],
            // ASCII-only rows must not gain a stray space.
            'no wide glyph'         => ['ZZ', 'abcdefghij', 2, 'abZZefghij'],
        ];
    }

    // ─── Overlay taller than backdrop paints from the top (LL fix #2) ────────

    /**
     * The background is the canvas: a CENTER/BOTTOM anchor on an overlay
     * taller than the backdrop used to resolve a negative baseY and silently
     * drop the overlay's TOP rows (probe: 4-row fg over 2-row bg CENTER →
     * rows showed T2/T3, T1 vanished). The anchor now clamps to >= 0, so the
     * overlay paints from its own top and the overflow clips at the bottom;
     * an explicit negative yOffset is NOT clamped — slide animations that
     * park the overlay off-screen above the canvas stay legal.
     */
    public function testOverlayTallerThanBackdropPaintsFromTopAndClipsBottom(): void
    {
        $fg = "T1\nT2\nT3\nT4";
        $bg = "ne1\nne2";

        $center = explode("\n", Veil::new()->composite($fg, $bg, Position::CENTER, Position::CENTER));
        $this->assertSame(['T11', 'T22'], $center, 'CENTER anchor on an over-tall overlay keeps the top rows');

        $bottom = explode("\n", Veil::new()->composite($fg, $bg, Position::BOTTOM, Position::CENTER));
        $this->assertSame(['T11', 'T22'], $bottom, 'BOTTOM anchor likewise paints from the overlay top');

        foreach ([$center, $bottom] as $frame) {
            foreach ($frame as $row) {
                $this->assertSame(3, Width::string($row), 'Canvas width stays exact');
            }
        }

        $slid = explode("\n", Veil::new()->composite($fg, $bg, Position::CENTER, Position::CENTER, yOffset: -1));
        $this->assertSame(['T21', 'T32'], $slid, 'Explicit negative yOffset still scrolls rows off the top');
    }

    // ─── DimMode (SO-27: sugar-overlay-021/022/044/052) ───────────────────────

    /**
     * finding 022's repro, spelled once: a prose row over a truecolor-striped
     * table row and an xterm-256-striped one.
     */
    private const DIM_STRIPED_BG = "plain prose row\n"
        . "\e[48;2;200;100;50mtable stripe\e[49m padding"
        . "\n\e[48;5;196mcube stripe\e[49m padding";

    /**
     * The mode seam must cost the default path NOTHING: Foreground is today's
     * pen byte for byte, and naming it explicitly is indistinguishable from
     * never calling withBackdropMode() at all.
     */
    public function testBackdropModeForegroundIsTheByteIdenticalDefault(): void
    {
        $bg = "underlying text\nmore underlying\ntext underneath";
        $fg = '[modal]';

        $this->assertSame(DimMode::Foreground, Veil::new()->backdropMode());

        $untouched = Veil::new()->withBackdrop(50)->composite($fg, $bg, Position::CENTER, Position::CENTER);
        $explicit  = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Foreground)
            ->composite($fg, $bg, Position::CENTER, Position::CENTER);

        $this->assertSame($untouched, $explicit, 'naming the default mode changes no byte');
        $this->assertStringContainsString("\e[38;2;128;128;128m", $explicit);
    }

    public function testWithBackdropModeIsImmutableAndSurvivesEveryCloneDoor(): void
    {
        $origin = $this->veil->withBackdrop(40);
        $reversed = $origin->withBackdropMode(DimMode::Reverse);

        $this->assertNotSame($origin, $reversed);
        $this->assertSame(DimMode::Foreground, $origin->backdropMode(), 'the setter never mutates in place');
        $this->assertSame(DimMode::Reverse, $reversed->backdropMode());

        // Every other clone door carries it: with*() (mutate) and the session
        // swap (rebuild) both enumerate fields, and a dropped one would
        // silently fall back to the default pen mid-animation.
        $this->assertSame(DimMode::Reverse, $reversed->withZIndex(3)->backdropMode());
        $this->assertSame(DimMode::Reverse, $reversed->withBackdrop(80)->backdropMode());
        $this->assertSame(DimMode::Reverse, $reversed->withoutSession()->backdropMode());
    }

    /**
     * sugar-overlay-021: a light-paper host needs a scrim that cannot
     * brighten. Reverse names no channel — it asks the terminal to swap the
     * pens it already holds — so the same bytes are right on either paper.
     */
    public function testBackdropModeReverseSwapsFgAndBgAndNamesNoColor(): void
    {
        $bg = "underlying text\nmore underlying";
        $fg = '[M]';

        $out = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Reverse)
            ->composite($fg, $bg, Position::TOP, Position::LEFT);

        $this->assertStringContainsString("\e[47;7m", $out);
        $this->assertStringContainsString("\e[27;49m", $out);
        $this->assertStringNotContainsString('38;2;', $out, 'no computed channel rides in the reverse pen');

        // One fixed strength: with no color to scale, the percentage only
        // decides whether the scrim is armed at all — pinned, not a bug to
        // rediscover (the mode's docblock says so).
        $this->assertSame(
            Veil::new()->withBackdrop(10)->withBackdropMode(DimMode::Reverse)
                ->composite($fg, $bg, Position::TOP, Position::LEFT),
            $out,
        );
        $this->assertSame(
            Veil::new()->withBackdrop(90)->withBackdropMode(DimMode::Reverse)
                ->composite($fg, $bg, Position::TOP, Position::LEFT),
            $out,
        );

        // Disarmed at 0, exactly as the default pen is.
        $this->assertSame(
            Veil::new()->composite($fg, $bg, Position::TOP, Position::LEFT),
            Veil::new()->withBackdrop(0)->withBackdropMode(DimMode::Reverse)
                ->composite($fg, $bg, Position::TOP, Position::LEFT),
        );

        // The swap is self-contained at a seam: a covered row whose prefix is
        // dimmed must not need the compositor's 39/49 isolation neutralizer.
        $right = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Reverse)
            ->composite($fg, $bg, Position::TOP, Position::RIGHT);
        $this->assertStringNotContainsString("\e[39m\e[49m", $right, 'the reverse pen closes both pens it opens');
    }

    /**
     * sugar-overlay-022: under the default pen an explicit `48;…` keeps full
     * brightness, so a striped backdrop degrades unevenly. Blend composites it
     * with the SAME arithmetic the foreground pen uses (×(1 − opacity/100)).
     */
    public function testBackdropModeBlendDimsExplicitBackgrounds(): void
    {
        $fg = '[M]';

        $foreground = Veil::new()->withBackdrop(50)
            ->composite($fg, self::DIM_STRIPED_BG, Position::TOP, Position::LEFT);
        $blend = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend)
            ->composite($fg, self::DIM_STRIPED_BG, Position::TOP, Position::LEFT);

        // The finding's uneven degrade, pinned as the Foreground behavior:
        // the stripe rides through at full brightness.
        $this->assertStringContainsString("\e[48;2;200;100;50m", $foreground);

        // …and Blend reaches it: 200/100/50 × 0.5 = 100/50/25.
        $this->assertStringContainsString("\e[48;2;100;50;25m", $blend);
        $this->assertStringNotContainsString("\e[48;2;200;100;50m", $blend);

        // The foreground pen is untouched between the two modes — Blend adds a
        // channel, it does not replace the dim.
        $this->assertStringContainsString("\e[38;2;128;128;128m", $blend);

        // Cell geometry is invariant: the rewrite only replaces zero-width SGR
        // bytes, so every row still answers the backdrop's own width.
        $this->assertSame(
            array_map(static fn (string $l): int => Width::string($l), explode("\n", $foreground)),
            array_map(static fn (string $l): int => Width::string($l), explode("\n", $blend)),
        );
    }

    /**
     * Blend re-encodes an xterm index as the NEAREST index of the same family
     * rather than climbing to truecolor: a 256-color host must not be handed a
     * pen it cannot show (sugar-overlay-052's tier).
     */
    public function testBackdropModeBlendKeepsIndexedStripesInTheSameFamily(): void
    {
        $out = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend)
            ->composite('[M]', "row one\n\e[48;5;196mcube stripe\e[49m padding", Position::TOP, Position::LEFT);

        // 196 is the cube's (255,0,0); half of it is nearest 88 = (135,0,0).
        $this->assertStringContainsString("\e[48;5;88m", $out);
        $this->assertStringNotContainsString("\e[48;5;196m", $out);
        $this->assertStringNotContainsString('48;2;', $out, 'no leg was promoted to truecolor');

        // 250 is the grayscale ramp's 188; half is 94, nearest ramp step 98 = 241.
        $ramp = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend)
            ->composite('[M]', "row one\n\e[48;5;250mgrays\e[49m tail", Position::TOP, Position::LEFT);
        $this->assertStringContainsString("\e[48;5;241m", $ramp);
    }

    /**
     * The base-16 slots are the limit of what Blend can read without guessing
     * the host's palette, so they ride on — documented, and pinned so the
     * documentation cannot drift into a claim the code does not keep.
     */
    public function testBackdropModeBlendLeavesBase16BackgroundsAlone(): void
    {
        $bg = "row one\n\e[48;5;9midx red\e[49m tail\n\e[44mbasic red\e[49m tail";
        $out = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend)
            ->composite('[M]', $bg, Position::TOP, Position::LEFT);

        $this->assertStringContainsString("\e[48;5;9m", $out);
        $this->assertStringContainsString("\e[44m", $out);
        $this->assertStringNotContainsString('48;2;', $out);
    }

    /**
     * The rewrite walks the lib's ONE row tokenizer, so only a CSI SGR run is
     * ever touched: an OSC 8 target that happens to spell a color, a private
     * mode marker and a zone envelope all pass through byte for byte.
     */
    public function testBackdropModeBlendNeverRewritesANonSgrPayload(): void
    {
        $bg = "row one\n\e]8;;http://example.test/48;2;200;100;50\e\\read me\e]8;;\e\\"
            . "\n\e[?25lparked\e[?25h tail";

        $out = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend)
            ->composite('[M]', $bg, Position::TOP, Position::LEFT);

        $this->assertStringContainsString('http://example.test/48;2;200;100;50', $out, 'the hyperlink target is not a pen');
        $this->assertStringContainsString("\e[?25l", $out, 'a private marker is not an SGR parameter run');
    }

    /**
     * A blended leg must fold to exactly the color the rewrite claims: the
     * operand arity this walk applies and SgrWalker::fold()'s are the same
     * rule, and a divergence would move a pen the diff model never applied.
     */
    public function testBackdropModeBlendAgreesWithTheSgrPenModel(): void
    {
        $bg = "row one\n\e[1;48;2;200;100;50;7mstripe\e[m tail\n\e[48:2::200:100:50mcolon\e[49m tail";

        $out = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend)
            ->composite('[M]', $bg, Position::TOP, Position::LEFT);

        // The semicolon run keeps its neighbours: bold before, reverse after.
        $this->assertStringContainsString("\e[1;48;2;100;50;25;7m", $out);
        // The colon spelling (and its color-space id) normalizes to one form.
        $this->assertStringContainsString("\e[48;2;100;50;25m", $out);

        $pen = SgrWalker::fold('1;48;2;100;50;25;7', ['fg' => null, 'bg' => null, 'attrs' => 0]);
        $this->assertSame(0x643219, $pen['bg'], 'the emitted leg folds to the blended color');
        $this->assertSame(
            SgrWalker::xterm256ToHex(88),
            SgrWalker::fold('48;5;88', ['fg' => null, 'bg' => null, 'attrs' => 0])['bg'],
            'the cube re-encode round-trips through the decoder it was derived from',
        );
    }

    /**
     * The scrim ramp is the animation path, and Blend must ride it on BOTH
     * channels — a stripe that only dimmed at the settled frame would flash
     * bright through the whole transition.
     */
    public function testBackdropModeBlendFollowsTheAnimationRamp(): void
    {
        $fg = '[M]';
        $blend = Veil::new()->withBackdrop(50)->withBackdropMode(DimMode::Blend);

        $settled = $blend->composite($fg, self::DIM_STRIPED_BG, Position::TOP, Position::LEFT);
        $midFade = $blend->withAnimation(AnimationKind::FADE)
            ->animate($fg, self::DIM_STRIPED_BG, Position::TOP, Position::LEFT, 0.5);

        $this->assertStringContainsString("\e[48;2;100;50;25m", $settled);

        // The mid-fade frame is a delta, so the stripe leg rides inside a
        // merged pen — read the channel back rather than matching a byte run.
        $this->assertSame(
            1,
            preg_match('/48;2;(\d+);(\d+);(\d+)/', $midFade, $leg),
            'the mid-fade frame still composites the stripe',
        );
        $this->assertNotSame('100', $leg[1], 'the eased opacity reaches the blended background channel too');
        $this->assertGreaterThan(100, (int) $leg[1], 'the half-eased scrim is lighter than the settled one');
        $this->assertLessThan(200, (int) $leg[1], '…and darker than the undimmed stripe');
    }

    /**
     * DimMode::None is the passthrough a NO_COLOR or pre-dimmed host wants —
     * and with nothing dimming, the empty-scrim tripwire of sugar-overlay-049
     * has no shadow state to announce.
     */
    public function testBackdropModeNonePassesThroughAndStaysSilent(): void
    {
        $bg = "underlying text\nmore underlying";
        $fg = '[M]';

        $plain = Veil::new()->composite($fg, $bg, Position::TOP, Position::LEFT);
        $none  = Veil::new()->withBackdrop(80)->withBackdropMode(DimMode::None)
            ->composite($fg, $bg, Position::TOP, Position::LEFT);

        $this->assertSame($plain, $none);
        $this->assertStringNotContainsString('38;2;', $none);

        $notices = $this->captureNotices(static function () use ($bg): void {
            Veil::new()->withBackdrop(80)->withBackdropMode(DimMode::None)
                ->composite('', $bg, Position::TOP, Position::LEFT);
        });
        $this->assertSame([], $notices, 'a scrim that writes nothing ships no full-screen shadow');

        // Same state, a mode that DOES write: the announcement still stands.
        $announced = $this->captureNotices(static function () use ($bg): void {
            Veil::new()->withBackdrop(80)->composite('', $bg, Position::TOP, Position::LEFT);
        });
        $this->assertCount(1, $announced);
    }

    /**
     * sugar-overlay-044: the add-order / no-effective-opacity caveat must live
     * on the door a host actually calls, not only in the README. Pinned by
     * grep so the docblock cannot be trimmed away without a red test.
     */
    public function testWithBackdropDocblockCarriesTheAddOrderCaveat(): void
    {
        $doc = (new \ReflectionMethod(Veil::class, 'withBackdrop'))->getDocComment();

        $this->assertIsString($doc);
        $this->assertMatchesRegularExpression('/add order/i', $doc);
        $this->assertStringContainsString('COMPOUND', $doc);
        $this->assertStringContainsString('VeilStack', $doc);
        $this->assertStringContainsString('sugar-overlay-044', $doc);
    }
}
