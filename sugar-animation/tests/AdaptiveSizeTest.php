<?php

declare(strict_types=1);

namespace SugarCraft\Animation\Tests;

use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Renderer;
use PHPUnit\Framework\TestCase;

/**
 * Tests for adaptive cell-size behaviour in Renderer.
 *
 * Note: adaptiveSize() queries the real TTY (STDOUT must be a terminal for
 * PosixBackend::queryWinsize() to answer). The TTY-queried leg skips
 * gracefully when no TTY is present, e.g. in CI pipelines; the non-TTY leg
 * pins the documented fallback box instead (sugar-animation-057).
 */
final class AdaptiveSizeTest extends TestCase
{
    public function testCreateReturnsUnconstrainedRenderer(): void
    {
        $r = Renderer::new();
        $f = Frame::new([[[255, 0, 0]]]);

        // Without adaptive constraints, all cells are emitted.
        $out = $r->renderFrame($f);
        $this->assertStringContainsString("\033[48;2;255;0;0m", $out);
    }

    public function testRenderFrameClampsRowCount(): void
    {
        // Use reflection to construct with specific adaptive sizes.
        $r = $this->createAdaptiveRenderer(2, 100);
        $f = Frame::new([
            [[255, 0, 0]],
            [[0, 255, 0]],
            [[0, 0, 255]], // should be clamped out
        ]);

        $out = $r->renderFrame($f);
        $this->assertStringContainsString("\033[48;2;255;0;0m", $out);
        $this->assertStringContainsString("\033[48;2;0;255;0m", $out);
        $this->assertStringNotContainsString("\033[48;2;0;0;255m", $out);
    }

    public function testRenderFrameClampsColumnCount(): void
    {
        $r = $this->createAdaptiveRenderer(100, 1);
        $f = Frame::new([
            [[255, 0, 0], [0, 255, 0], [0, 0, 255]],
        ]);

        $out = $r->renderFrame($f);
        $this->assertStringContainsString("\033[48;2;255;0;0m", $out);
        $this->assertStringNotContainsString("\033[48;2;0;255;0m", $out);
        $this->assertStringNotContainsString("\033[48;2;0;0;255m", $out);
    }

    public function testRenderFrameWithBothRowAndColClamping(): void
    {
        $r = $this->createAdaptiveRenderer(2, 2);
        // Frame: 4 rows × 3 cols. With maxRows=2 and maxCols=2, only
        // row 0 (cols 0,1) and row 1 (cols 0,1) should appear.
        $f = Frame::new([
            [[255, 0, 0], [0, 255, 0], [0, 0, 255]],
            [[64, 0, 0], [0, 64, 0], [0, 0, 64]],
            [[128, 0, 0], [0, 128, 0], [0, 0, 128]],
            [[32, 0, 0], [0, 32, 0], [0, 0, 32]],
        ]);

        $out = $r->renderFrame($f);
        // Row 0, col 0 and col 1 should appear (within both limits).
        $this->assertStringContainsString("\033[48;2;255;0;0m", $out); // row 0, col 0
        $this->assertStringContainsString("\033[48;2;0;255;0m", $out);  // row 0, col 1
        // Col 2 is beyond maxCols=2 — all three remaining rows' col-2 cells excluded.
        $this->assertStringNotContainsString("\033[48;2;0;0;255m", $out);  // row 0, col 2 (clamped)
        $this->assertStringNotContainsString("\033[48;2;0;0;64m", $out);   // row 1, col 2 (clamped)
        $this->assertStringNotContainsString("\033[48;2;0;0;128m", $out);  // row 2, col 2 (clamped)
        $this->assertStringNotContainsString("\033[48;2;0;0;32m", $out);  // row 3, col 2 (clamped)
        // Row 2 and row 3 are beyond maxRows=2 — all their cells excluded.
        $this->assertStringNotContainsString("\033[48;2;128;0;0m", $out);  // row 2, col 0 (clamped)
        $this->assertStringNotContainsString("\033[48;2;32;0;0m", $out);  // row 3, col 0 (clamped)
    }

    public function testStaticRenderStillWorks(): void
    {
        // Backward-compatibility: Renderer::render() still callable statically.
        $f = Frame::new([[[0, 0, 0]]]);
        $out = Renderer::render($f);
        $this->assertStringContainsString("\033[48;2;0;0;0m", $out);
    }

    public function testRendererDoesNotCallTheDeletedSizeIoctlQuery(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../src/Renderer.php');
        $this->assertStringContainsString('PosixBackend::queryWinsize(1)', $src);
        $this->assertDoesNotMatchRegularExpression('/SizeIoctl::query\(\d/', $src);
    }

    public function testWithSizeRoundTripsTheFixedBudget(): void
    {
        $r = Renderer::new()->withSize(2, 5);

        // cols() is the public accessor; the row budget is observable only
        // through the clamp itself, so render a taller frame and count lines.
        $this->assertSame(5, $r->cols());
        $f = Frame::new(array_fill(0, 4, array_fill(0, 7, [255, 0, 0])));
        $out = $r->renderFrame($f);
        $this->assertSame(2, count(explode("\n", $out)), 'the row budget clips the frame');
    }

    public function testWithSizeRejectsNegativeLimitsWithTheHouseMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sugar-animation: renderer constraints must not be negative (got rows=-1, cols=5)');

        Renderer::new()->withSize(-1, 5);
    }

    public function testWithSizeAcceptsTheZeroDegenerateBudget(): void
    {
        // 0 is a legal budget (the Player's tear-down floor); only negatives
        // refuse. Pinned so the withSize door keeps the alias's contract.
        $this->assertInstanceOf(Renderer::class, Renderer::new()->withSize(0, 0));
    }

    public function testWithConstraintsRemainsTheInternalAliasOfWithSize(): void
    {
        // sugar-animation-002/-005: the receiver-less static survives only as
        // the @internal alias — same door, same message, same instance shape.
        $alias = Renderer::withConstraints(2, 5);
        $this->assertSame(5, $alias->cols());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sugar-animation: renderer constraints must not be negative (got rows=-1, cols=5)');
        Renderer::withConstraints(-1, 5);
    }

    public function testAdaptiveSizeRejectsNegativeReservedRowsWithTheHouseMessage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('sugar-animation: Renderer::adaptiveSize() requires a non-negative reservedRows, got -1');

        Renderer::adaptiveSize(-1);
    }

    public function testAdaptiveSizeFallsBackToTheDocumentedBoxWhenStdoutIsNotATty(): void
    {
        if (\posix_isatty(STDOUT)) {
            $this->markTestSkipped('STDOUT is a TTY — the ioctl path answers, not the fallback');
        }

        // sugar-animation-057 polarity flip: the recommended path no longer
        // dies on a pipe (`app | less`). It answers the documented
        // Renderer::FALLBACK_ROWS x Renderer::FALLBACK_COLS box.
        $r = Renderer::adaptiveSize();
        $this->assertSame(Renderer::FALLBACK_COLS, $r->cols());

        $f = Frame::new(array_fill(0, Renderer::FALLBACK_ROWS + 3, [[255, 0, 0]]));
        $out = $r->renderFrame($f);
        $this->assertSame(
            Renderer::FALLBACK_ROWS,
            count(explode("\n", $out)),
            'the fallback row budget is exactly the documented ' . Renderer::FALLBACK_ROWS . ' (24 minus the status line)',
        );
    }

    public function testAdaptiveSizeFallbackIgnoresReservedRowsBeyondTheBox(): void
    {
        if (\posix_isatty(STDOUT)) {
            $this->markTestSkipped('STDOUT is a TTY — the ioctl path answers, not the fallback');
        }

        // The fallback is a constant, not a queried size minus a reserve:
        // reservedRows only ever subtracts from the ioctl answer.
        $this->assertSame(Renderer::FALLBACK_COLS, Renderer::adaptiveSize(2)->cols());
    }

    /**
     * Factory: build a Renderer with specific adaptive dimensions.
     *
     * @param int<0, max> $rows
     * @param int<0, max> $cols
     */
    private function createAdaptiveRenderer(int $rows, int $cols): Renderer
    {
        return Renderer::new()->withSize($rows, $cols);
    }
}
