<?php

declare(strict_types=1);

namespace SugarCraft\NavStack\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\NavStack\Frame;

/**
 * P2-5 typed-frame ledger: the Frame value object's validation doors,
 * transition immutability, and accessor round-trips.
 */
final class FrameTest extends TestCase
{
    public function testEmptyFrameIsTheBlankLedger(): void
    {
        $frame = Frame::empty();

        self::assertSame([], $frame->visibleIndices());
        self::assertFalse($frame->isScanned());
        self::assertSame(0, $frame->elidedPrefixCells());
        self::assertSame(0, $frame->scanRowOffset());
        self::assertNull($frame->focusedVisibleIndex());
    }

    public function testNewNormalizesVisibleIndicesAndRoundTrips(): void
    {
        $frame = Frame::new([2 => 7, 0 => 3, 1 => 9], true, 4, 2, 9);

        self::assertSame([7, 3, 9], $frame->visibleIndices());
        self::assertTrue($frame->isScanned());
        self::assertSame(4, $frame->elidedPrefixCells());
        self::assertSame(2, $frame->scanRowOffset());
        self::assertSame(9, $frame->focusedVisibleIndex());
    }

    public function testNegativeElidedCellsRefusedAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Frame elidedPrefixCells must be >= 0');

        Frame::new(elidedPrefixCells: -1);
    }

    public function testNegativeScanRowOffsetRefusedAtTheDoor(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Frame scanRowOffset must be >= 0');

        Frame::new(scanRowOffset: -1);
    }

    public function testRecordScanRefusesNegativeOffsetToo(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Frame scanRowOffset must be >= 0');

        Frame::empty()->recordScan(-1);
    }

    public function testPaintRecordsSurvivorsAndDropsScanState(): void
    {
        $scanned = Frame::empty()->paint([0, 1, 2], 3)->recordScan(4);

        $painted = $scanned->paint([2, 3], 0);

        self::assertSame([2, 3], $painted->visibleIndices());
        self::assertSame(0, $painted->elidedPrefixCells());
        self::assertFalse($painted->isScanned());
        // Row offset and reflected focus carry across a paint (the render
        // resolves focus explicitly afterwards; the row slot is scan-only).
        self::assertSame(4, $painted->scanRowOffset());

        // Receiver untouched — transitions never mutate in place.
        self::assertTrue($scanned->isScanned());
        self::assertSame([0, 1, 2], $scanned->visibleIndices());
        self::assertSame(3, $scanned->elidedPrefixCells());
    }

    public function testRecordScanMarksScannedWithoutTouchingGeometry(): void
    {
        $base  = Frame::empty()->paint([1, 2], 5);
        $scan  = $base->recordScan(3);

        self::assertTrue($scan->isScanned());
        self::assertSame(3, $scan->scanRowOffset());
        self::assertSame([1, 2], $scan->visibleIndices());
        self::assertSame(5, $scan->elidedPrefixCells());

        self::assertFalse($base->isScanned());
        self::assertSame(0, $base->scanRowOffset());
    }

    public function testInvalidateScanDropsOnlyTheScannedFlag(): void
    {
        $scan = Frame::empty()->paint([0], 2)->recordScan(6);

        $voided = $scan->invalidateScan();

        self::assertFalse($voided->isScanned());
        self::assertSame(6, $voided->scanRowOffset());
        self::assertSame([0], $voided->visibleIndices());
        self::assertTrue($scan->isScanned());
    }

    public function testReflectFocusIsTheOnlyLegItChanges(): void
    {
        $base = Frame::empty()->paint([0, 1], 0)->recordScan(1);

        $focused = $base->reflectFocus(7);
        $cleared = $focused->reflectFocus(null);

        self::assertSame(7, $focused->focusedVisibleIndex());
        self::assertTrue($focused->isScanned());
        self::assertSame([0, 1], $focused->visibleIndices());
        self::assertNull($cleared->focusedVisibleIndex());
        self::assertSame(1, $cleared->scanRowOffset());
        self::assertNull($base->focusedVisibleIndex());
    }
}
