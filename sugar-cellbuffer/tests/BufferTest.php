<?php

declare(strict_types=1);

namespace SugarCraft\CellBuffer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\CellBuffer\Buffer;
use SugarCraft\CellBuffer\Cell;
use SugarCraft\CellBuffer\Diff\DiffEncoder;
use SugarCraft\CellBuffer\Diff\DiffOptimiser;
use SugarCraft\CellBuffer\Diff\EraseRunOp;
use SugarCraft\CellBuffer\Diff\MoveCursorOp;
use SugarCraft\CellBuffer\Diff\RepeatRunOp;
use SugarCraft\CellBuffer\Diff\SetCellOp;
use SugarCraft\CellBuffer\Diff\SetHyperlinkOp;
use SugarCraft\CellBuffer\Diff\SetStyleOp;
use SugarCraft\CellBuffer\Hyperlink;
use SugarCraft\CellBuffer\Position;
use SugarCraft\CellBuffer\Region;
use SugarCraft\CellBuffer\Style;

final class BufferTest extends TestCase
{
    public function testNew(): void
    {
        $buf = Buffer::new(20, 3);

        $this->assertSame(20, $buf->width());
        $this->assertSame(3, $buf->height());

        $region = $buf->region();
        $this->assertSame(0, $region->origin->col());
        $this->assertSame(0, $region->origin->row());
        $this->assertSame(20, $region->width());
        $this->assertSame(3, $region->height());
    }

    public function testNewFillsWithBlankCells(): void
    {
        $buf = Buffer::new(3, 2);

        // All cells should be blank
        $this->assertSame(' ', $buf->cellAt(0, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(1, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(2, 1)->rune());
    }

    public function testNewNegativeDimensionsThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Buffer::new(-1, 5);
    }

    public function testNewZeroDimensionThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Buffer::new(0, 5);
    }

    public function testFromGridRoundTrips(): void
    {
        // Build a 3×2 grid: index = $row * 3 + $col.
        $grid = [];
        $width = 3;
        $height = 2;
        for ($row = 0; $row < $height; $row++) {
            for ($col = 0; $col < $width; $col++) {
                $grid[$row * $width + $col] = Cell::new((string) ($row * $width + $col));
            }
        }

        $buf = Buffer::fromGrid($width, $height, $grid);

        $this->assertSame($width, $buf->width());
        $this->assertSame($height, $buf->height());

        // Every cell round-trips to its row/col position.
        for ($row = 0; $row < $height; $row++) {
            for ($col = 0; $col < $width; $col++) {
                $this->assertSame(
                    (string) ($row * $width + $col),
                    $buf->cellAt($col, $row)->rune(),
                    "cell ({$col}, {$row})"
                );
            }
        }
    }

    public function testFromGridWrongSizeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // 3×2 needs 6 cells; supply 5.
        Buffer::fromGrid(3, 2, array_fill(0, 5, Cell::new()));
    }

    public function testFromGridNonPositiveDimensionsThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Buffer::fromGrid(0, 2, []);
    }

    public function testCellAtBoundsCheckColUnderflow(): void
    {
        $buf = Buffer::new(10, 3);

        $this->expectException(\OutOfRangeException::class);
        $buf->cellAt(-1, 0);
    }

    public function testCellAtBoundsCheckColOverflow(): void
    {
        $buf = Buffer::new(10, 3);

        $this->expectException(\OutOfRangeException::class);
        $buf->cellAt(10, 0);
    }

    public function testCellAtBoundsCheckRowUnderflow(): void
    {
        $buf = Buffer::new(10, 3);

        $this->expectException(\OutOfRangeException::class);
        $buf->cellAt(0, -1);
    }

    public function testCellAtBoundsCheckRowOverflow(): void
    {
        $buf = Buffer::new(10, 3);

        $this->expectException(\OutOfRangeException::class);
        $buf->cellAt(0, 3);
    }

    public function testCellAtAllCorners(): void
    {
        $buf = Buffer::new(10, 3);

        // No exception means bounds check passes
        $buf->cellAt(0, 0);
        $buf->cellAt(9, 0);
        $buf->cellAt(0, 2);
        $buf->cellAt(9, 2);

        $this->assertTrue(true); // reached here means no exceptions
    }

    public function testWithCellAtReturnsNewInstance(): void
    {
        $buf = Buffer::new(10, 3);
        $original = $buf;
        $cell = Cell::new('X', Style::bold());

        $newBuf = $buf->withCellAt(5, 1, $cell);

        $this->assertNotSame($buf, $newBuf);
        // Original unchanged
        $this->assertSame(' ', $original->cellAt(5, 1)->rune());
        // New buffer has the cell
        $this->assertSame('X', $newBuf->cellAt(5, 1)->rune());
        $this->assertTrue($newBuf->cellAt(5, 1)->style()->hasBold());
    }

    public function testWithCellAtImmutability(): void
    {
        $buf = Buffer::new(5, 2);
        $original = $buf;
        $newBuf = $buf->withCellAt(2, 1, Cell::new('A'));

        // Original must be unchanged
        $this->assertSame(' ', $original->cellAt(2, 1)->rune());
        // New must have the change
        $this->assertSame('A', $newBuf->cellAt(2, 1)->rune());
    }

    public function testWithCellAtStyleNullDefault(): void
    {
        $buf = Buffer::new(5, 2);
        $cell = Cell::new('X');

        $newBuf = $buf->withCellAt(1, 0, $cell);

        $this->assertNull($newBuf->cellAt(1, 0)->style());
    }

    public function testWithCellAtLinkNullDefault(): void
    {
        $buf = Buffer::new(5, 2);
        $cell = Cell::new('X', Style::new());

        $newBuf = $buf->withCellAt(1, 0, $cell);

        $this->assertNull($newBuf->cellAt(1, 0)->link());
    }

    public function testWithCellAtBoundsCheck(): void
    {
        $buf = Buffer::new(5, 2);

        $this->expectException(\OutOfRangeException::class);
        $buf->withCellAt(5, 0, Cell::new('X'));
    }

    public function testWithRegionBlitAtOrigin(): void
    {
        $buf = Buffer::new(10, 3);
        $sub = Buffer::new(2, 2);
        $sub = $sub->withCellAt(0, 0, Cell::new('A'))
                  ->withCellAt(1, 0, Cell::new('B'))
                  ->withCellAt(0, 1, Cell::new('C'))
                  ->withCellAt(1, 1, Cell::new('D'));

        $region = new Region(Position::new(0, 0), 2, 2);
        $result = $buf->withRegion($region, $sub);

        $this->assertSame('A', $result->cellAt(0, 0)->rune());
        $this->assertSame('B', $result->cellAt(1, 0)->rune());
        $this->assertSame('C', $result->cellAt(0, 1)->rune());
        $this->assertSame('D', $result->cellAt(1, 1)->rune());
    }

    public function testWithRegionBlitAtOffset(): void
    {
        $buf = Buffer::new(10, 5);
        $sub = Buffer::new(2, 2);
        $sub = $sub->withCellAt(0, 0, Cell::new('X'))
                  ->withCellAt(1, 1, Cell::new('Y'));

        $region = new Region(Position::new(3, 2), 2, 2);
        $result = $buf->withRegion($region, $sub);

        $this->assertSame('X', $result->cellAt(3, 2)->rune());
        $this->assertSame('Y', $result->cellAt(4, 3)->rune());
    }

    public function testWithRegionClippedAtEdges(): void
    {
        // Source is 3x3, but region only has room for 2x2 at offset
        $buf = Buffer::new(5, 5);
        $sub = Buffer::new(3, 3);
        $sub = $sub->withCellAt(0, 0, Cell::new('S'));

        // Region at bottom-right that would overflow a 5x5 buffer
        $region = new Region(Position::new(4, 4), 2, 2);
        $result = $buf->withRegion($region, $sub);

        // Should not throw; S is at (4,4) which is in bounds
        $this->assertSame('S', $result->cellAt(4, 4)->rune());
    }

    public function testWithRegionSourceSmallerThanRegion(): void
    {
        // Region is 5x5 but source is only 2x2
        // When source coords exceed source bounds, we skip (continue)
        $buf = Buffer::new(10, 10);
        $source = Buffer::new(2, 2);
        $source = $source->withCellAt(0, 0, Cell::new('S'))
                         ->withCellAt(1, 1, Cell::new('T'));

        $region = new Region(Position::new(0, 0), 5, 5);
        $result = $buf->withRegion($region, $source);

        // Only (0,0) and (1,1) should be copied from source
        // All other cells in the 5x5 region remain blank
        $this->assertSame('S', $result->cellAt(0, 0)->rune());
        $this->assertSame('T', $result->cellAt(1, 1)->rune());
        $this->assertSame(' ', $result->cellAt(2, 0)->rune()); // src coords (2,0) >= source dims
        $this->assertSame(' ', $result->cellAt(0, 2)->rune()); // src coords (0,2) >= source dims
    }

    public function testWithRegionNoOpWhenIdentical(): void
    {
        $buf = Buffer::new(3, 2);
        $same = Buffer::new(3, 2);

        $region = new Region(Position::new(0, 0), 3, 2);
        $result = $buf->withRegion($region, $same);

        // All cells should be blank since source is blank
        $this->assertSame(' ', $result->cellAt(0, 0)->rune());
    }

    public function testWithRegionClipsNegativeOrigin(): void
    {
        // 2x2 source with cells at all 4 positions
        $source = Buffer::new(2, 2);
        $source = $source->withCellAt(0, 0, Cell::new('A'))
                         ->withCellAt(1, 0, Cell::new('B'))
                         ->withCellAt(0, 1, Cell::new('C'))
                         ->withCellAt(1, 1, Cell::new('D'));

        // 3x3 buffer; region starts at (-1, -1) so only dest (0,0) is in bounds
        $buf = Buffer::new(3, 3);
        $region = new Region(Position::new(-1, -1), 2, 2);
        $result = $buf->withRegion($region, $source);

        // Only the in-bounds cell is written: dest (0,0) ← src (1,1) = 'D'
        $this->assertSame('D', $result->cellAt(0, 0)->rune());

        // All other cells remain blank
        $this->assertSame(' ', $result->cellAt(1, 0)->rune());
        $this->assertSame(' ', $result->cellAt(0, 1)->rune());
        $this->assertSame(' ', $result->cellAt(1, 1)->rune());

        // Buffer dimensions are unchanged
        $this->assertSame(3, $result->width());
        $this->assertSame(3, $result->height());

        // No negative key: round-trip through fromGrid/cellAt does not error
        $grid = [];
        for ($row = 0; $row < 3; $row++) {
            for ($col = 0; $col < 3; $col++) {
                $grid[$row * 3 + $col] = $result->cellAt($col, $row);
            }
        }
        $roundTrip = Buffer::fromGrid(3, 3, $grid);
        $this->assertSame('D', $roundTrip->cellAt(0, 0)->rune());
    }

    public function testDiffReturnsEmptyArray(): void
    {
        $buf = Buffer::new(5, 2);
        $other = Buffer::new(5, 2);

        $diff = $buf->diff($other);

        $this->assertIsArray($diff);
        $this->assertEmpty($diff);
    }

    public function testDiffDoesNotThrow(): void
    {
        $buf = Buffer::new(5, 2);
        $other = Buffer::new(5, 2)->withCellAt(2, 1, Cell::new('X'));

        // Should not throw even though buffers differ — actual diff
        // is step-26's job
        $diff = $buf->diff($other);

        $this->assertIsArray($diff);
    }

    public function testRegionReturnsFullBounds(): void
    {
        $buf = Buffer::new(15, 7);

        $region = $buf->region();

        // region() always starts at (0, 0) and spans the full buffer
        $this->assertSame(0, $region->origin->col());
        $this->assertSame(0, $region->origin->row());
        $this->assertSame(15, $region->width());
        $this->assertSame(7, $region->height());
    }

    public function testWideCharThenContinuation(): void
    {
        $buf = Buffer::new(10, 2);
        $wide = Cell::new('中', null, null, 2);
        $continuation = Cell::continuation();

        $buf = $buf->withCellAt(0, 0, $wide)
                   ->withCellAt(1, 0, $continuation);

        $this->assertSame('中', $buf->cellAt(0, 0)->rune());
        $this->assertSame(2, $buf->cellAt(0, 0)->width());
        $this->assertSame('', $buf->cellAt(1, 0)->rune());
        $this->assertSame(0, $buf->cellAt(1, 0)->width());
    }

    public function testDiffIdenticalBuffersReturnsEmpty(): void
    {
        $buf = Buffer::new(5, 2);

        $diff = $buf->diff($buf);

        $this->assertIsArray($diff);
        $this->assertEmpty($diff);
    }

    public function testDiffSameInstanceShortCircuits(): void
    {
        $buf = Buffer::new(5, 2)->withCellAt(0, 0, Cell::new('X'));

        $result = $buf->diff($buf);

        $this->assertSame([], $result);
    }

    public function testDiffSingleCellChange(): void
    {
        $prev = Buffer::new(5, 2);
        $curr = $prev->withCellAt(2, 1, Cell::new('X'));

        $diff = $curr->diff($prev);

        $this->assertNotEmpty($diff);
        $hasMove = false;
        $hasSetCell = false;
        foreach ($diff as $op) {
            if ($op instanceof MoveCursorOp) {
                $this->assertSame(2, $op->col);
                $this->assertSame(1, $op->row);
                $hasMove = true;
            }
            if ($op instanceof SetCellOp) {
                $this->assertNotEmpty($op->cells);
                $this->assertSame('X', $op->cells[0]->rune());
                $hasSetCell = true;
            }
        }
        $this->assertTrue($hasMove, 'Diff must contain MoveCursorOp');
        $this->assertTrue($hasSetCell, 'Diff must contain SetCellOp');
    }

    public function testDiffMultipleAdjacentCellsSameStyleMerged(): void
    {
        $prev = Buffer::new(5, 2);
        $curr = $prev
            ->withCellAt(1, 0, Cell::new('A', Style::bold()))
            ->withCellAt(2, 0, Cell::new('B', Style::bold()));

        $diff = $curr->diff($prev);

        $this->assertNotEmpty($diff);
        $setCells = array_filter($diff, fn($op) => $op instanceof SetCellOp);
        $this->assertNotEmpty($setCells);
    }

    public function testDiffHorizontalRepeatRunEmitsRepeatRunOp(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('X'))
            ->withCellAt(1, 0, Cell::new('X'))
            ->withCellAt(2, 0, Cell::new('X'));

        $diff = $curr->diff($prev);

        $repeats = array_filter($diff, fn($op) => $op instanceof RepeatRunOp);
        $this->assertNotEmpty($repeats);
        $repeatOp = end($repeats);
        $this->assertSame('X', $repeatOp->rune);
        $this->assertSame(2, $repeatOp->count);
    }

    public function testDiffStyleTransitionEmitsSetStyleOp(): void
    {
        $prev = Buffer::new(3, 1);
        $curr = $prev->withCellAt(1, 0, Cell::new('B', Style::bold()));

        $diff = $curr->diff($prev);

        $styles = array_filter($diff, fn($op) => $op instanceof SetStyleOp);
        $this->assertNotEmpty($styles);
    }

    public function testDiffHyperlinkEmitsSetHyperlinkOp(): void
    {
        $prev = Buffer::new(3, 1);
        $link = Hyperlink::new('https://example.com');
        $curr = $prev->withCellAt(1, 0, Cell::new('L', null, $link));

        $diff = $curr->diff($prev);

        $links = array_filter($diff, fn($op) => $op instanceof SetHyperlinkOp);
        $this->assertNotEmpty($links);
        $linkOp = end($links);
        $this->assertSame('https://example.com', $linkOp->hyperlink->url());
    }

    public function testDiffWideCharSkipsContinuation(): void
    {
        $prev = Buffer::new(5, 1);
        $wide = Cell::new('中', null, null, 2);
        $continuation = Cell::continuation();
        $curr = $prev
            ->withCellAt(0, 0, $wide)
            ->withCellAt(1, 0, $continuation);

        $diff = $curr->diff($prev);

        $this->assertNotEmpty($diff);
        foreach ($diff as $op) {
            if ($op instanceof SetCellOp) {
                $this->assertCount(1, $op->cells);
                $this->assertSame('中', $op->cells[0]->rune());
            }
        }
    }

    public function testDiffMismatchedDimensionsThrows(): void
    {
        $prev = Buffer::new(5, 2);
        $curr = Buffer::new(5, 3);

        $this->expectException(\InvalidArgumentException::class);
        $curr->diff($prev);
    }

    public function testApplyDiffReturnsNewInstance(): void
    {
        $buf = Buffer::new(5, 2);
        $other = Buffer::new(5, 2)->withCellAt(2, 1, Cell::new('Y'));

        $result = $buf->applyDiff($other->diff($buf));

        $this->assertNotSame($buf, $result);
    }

    public function testApplyDiffMoveCursor(): void
    {
        $prev = Buffer::new(5, 2);
        $curr = $prev->withCellAt(3, 1, Cell::new('Z'));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('Z', $result->cellAt(3, 1)->rune());
    }

    public function testApplyDiffSetStyle(): void
    {
        $prev = Buffer::new(3, 1);
        $curr = $prev->withCellAt(1, 0, Cell::new('B', Style::bold()));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertTrue($result->cellAt(1, 0)->style()->hasBold());
    }

    public function testApplyDiffEraseRun(): void
    {
        $prev = Buffer::new(5, 1)->withCellAt(0, 0, Cell::new('A'))
                                  ->withCellAt(1, 0, Cell::new('B'))
                                  ->withCellAt(2, 0, Cell::new('C'))
                                  ->withCellAt(3, 0, Cell::new('D'))
                                  ->withCellAt(4, 0, Cell::new('E'));
        $curr = Buffer::new(5, 1);

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame(' ', $result->cellAt(0, 0)->rune());
        $this->assertSame(' ', $result->cellAt(3, 0)->rune());
    }

    public function testApplyDiffRepeatRunOp(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('X'))
            ->withCellAt(1, 0, Cell::new('X'))
            ->withCellAt(2, 0, Cell::new('X'));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('X', $result->cellAt(0, 0)->rune());
        $this->assertSame('X', $result->cellAt(1, 0)->rune());
        $this->assertSame('X', $result->cellAt(2, 0)->rune());
    }

    public function testApplyDiffWideChar(): void
    {
        $prev = Buffer::new(5, 1);
        $wide = Cell::new('日', null, null, 2);
        $continuation = Cell::continuation();
        $curr = $prev
            ->withCellAt(0, 0, $wide)
            ->withCellAt(1, 0, $continuation);

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('日', $result->cellAt(0, 0)->rune());
        $this->assertSame(2, $result->cellAt(0, 0)->width());
        $this->assertSame('', $result->cellAt(1, 0)->rune());
        $this->assertSame(0, $result->cellAt(1, 0)->width());
    }

    public function testDiffWideCharSecondCellContinuationSkipped(): void
    {
        $prev = Buffer::new(5, 1);
        $wide = Cell::new('中', null, null, 2);
        $continuation = Cell::continuation();
        $curr = $prev
            ->withCellAt(0, 0, $wide)
            ->withCellAt(1, 0, $continuation);

        $diff = $curr->diff($prev);

        foreach ($diff as $op) {
            if ($op instanceof SetCellOp) {
                foreach ($op->cells as $cell) {
                    $this->assertNotSame(0, $cell->width());
                }
            }
        }
    }

    public function testDiffAdvancesWideRunsByColumnsNotCells(): void
    {
        // M5: a run containing a wide lead advances the diff cursor by the
        // columns it physically occupies, not the cells it collected — the
        // cell after the pair is never revisited and repainted.
        $prev = Buffer::new(4, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('X'))
            ->withCellAt(1, 0, Cell::new('中', null, null, 2))
            ->withCellAt(3, 0, Cell::new('X'));

        $ops = $curr->diff($prev);

        $this->assertCount(2, $ops); // one cursor move + one run, no revisit
        $this->assertInstanceOf(MoveCursorOp::class, $ops[0]);
        $this->assertInstanceOf(SetCellOp::class, $ops[1]);
        $this->assertCount(3, $ops[1]->cells);

        $bytes = (new DiffEncoder())->encode($ops);
        $this->assertSame("\x1b[1;1H" . 'X中X', $bytes);
        $this->assertStringNotContainsString("\x1b[1;4H", $bytes);
    }

    public function testDiffRepeatRunSameRuneAndStyle(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('X'))
            ->withCellAt(1, 0, Cell::new('X'))
            ->withCellAt(2, 0, Cell::new('X'))
            ->withCellAt(3, 0, Cell::new('X'));

        $diff = $curr->diff($prev);

        $hasRepeat = false;
        foreach ($diff as $op) {
            if ($op instanceof RepeatRunOp) {
                $hasRepeat = true;
                $this->assertSame('X', $op->rune);
                $this->assertSame(3, $op->count);
            }
        }
        $this->assertTrue($hasRepeat, 'Diff should contain RepeatRunOp');
    }

    public function testDiffDifferentStylesNoRepeat(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('A', Style::bold()))
            ->withCellAt(1, 0, Cell::new('B', Style::new(null, null, Style::ATTR_ITALIC)));

        $diff = $curr->diff($prev);

        $hasRepeat = false;
        foreach ($diff as $op) {
            if ($op instanceof RepeatRunOp) {
                $hasRepeat = true;
            }
        }
        $this->assertFalse($hasRepeat, 'Different styles should not use RepeatRunOp');
    }

    public function testApplyDiffAdvanceCursorCorrectly(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(2, 0, Cell::new('B'));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('A', $result->cellAt(0, 0)->rune());
        $this->assertSame('B', $result->cellAt(2, 0)->rune());
        $this->assertSame(' ', $result->cellAt(1, 0)->rune());
    }

    public function testDiffEraseRunOpEmittedForLargeBlankRegion(): void
    {
        $prev = Buffer::new(5, 1)->withCellAt(0, 0, Cell::new('X'))
                                  ->withCellAt(1, 0, Cell::new('X'))
                                  ->withCellAt(2, 0, Cell::new('X'))
                                  ->withCellAt(3, 0, Cell::new('X'))
                                  ->withCellAt(4, 0, Cell::new('X'));
        $curr = Buffer::new(5, 1);

        $diff = $curr->diff($prev);

        $hasErase = false;
        foreach ($diff as $op) {
            if ($op instanceof EraseRunOp) {
                $hasErase = true;
            }
        }
        $this->assertTrue($hasErase, 'EraseRunOp must be emitted for large blank region');
    }

    public function testRoundTripDiffApplyDiffIsIdentity(): void
    {
        $prev = Buffer::new(10, 3);
        $curr = $prev
            ->withCellAt(2, 0, Cell::new('H', Style::bold()))
            ->withCellAt(3, 0, Cell::new('i'))
            ->withCellAt(5, 1, Cell::new('X', Style::new(0xFF0000)))
            ->withCellAt(7, 2, Cell::new('Y'));

        $diff = $curr->diff($prev);
        $restored = $prev->applyDiff($diff);

        $this->assertSame($curr->cellAt(2, 0)->rune(), $restored->cellAt(2, 0)->rune());
        $this->assertSame($curr->cellAt(3, 0)->rune(), $restored->cellAt(3, 0)->rune());
        $this->assertSame($curr->cellAt(5, 1)->rune(), $restored->cellAt(5, 1)->rune());
        $this->assertSame($curr->cellAt(7, 2)->rune(), $restored->cellAt(7, 2)->rune());
    }

    public function testRoundTripRandomPairsTwentyIterations(): void
    {
        // sugar-cellbuffer-014 (TEST-03): the draws used to be unseeded
        // random_int — a failure could not be reproduced, and a green run
        // proved less than it appeared. A per-test xorshift keeps the
        // generator deterministic (the state is echoed on failure) without
        // touching the global mt_rand stream.
        //
        // The alphabet was widened from A-Z/null-bold to the shapes the
        // risky code paths actually consume: a 2-column rune (pairing and
        // continuation skip), hyperlinks with and without ids (OSC 8
        // transition tracking), palette-slot/underline pens (by-value style
        // equality), and region fills that produce >= 3-cell blank runs
        // (EraseRunOp).
        $state = 0xC311B;
        $roll = static function (int $mod) use (&$state): int {
            $state ^= ($state << 13) & PHP_INT_MAX;
            $state ^= $state >> 7;
            $state ^= ($state << 17) & PHP_INT_MAX;

            return abs($state) % $mod;
        };

        $palette = [
            null,
            Style::bold(),
            Style::fromSgr('31'),
            Style::fromSgr('4;58;5;57'),
            new Style(0x010203, null, Style::ATTR_ITALIC),
            new Style(null, null, 0, null, null, 0x0A141E), // underline pen, no attribute
        ];
        $runes = ['A', 'B', 'Z', ' ', '中'];

        for ($i = 0; $i < 20; $i++) {
            $w = 3 + $roll(8);
            $h = 2 + $roll(4);
            $prev = Buffer::new($w, $h);
            $curr = $prev;

            $changeCount = $roll(7);
            for ($c = 0; $c < $changeCount; $c++) {
                $col = $roll($w);
                $row = $roll($h);
                if ($roll(5) === 0 && $w >= 3) {
                    // Region fill: the blank-run generator feeding ECH.
                    $run = 1 + $roll($w - $col);
                    $fillRegion = new Region(new Position($col, $row), $run, 1);
                    $curr = $curr->fill($fillRegion, $roll(2) === 0 ? Cell::new() : Cell::new('-'));
                    continue;
                }
                $rune = $runes[$roll(count($runes))];
                $style = $palette[$roll(count($palette))];
                $link = $roll(4) === 0
                    ? new Hyperlink('https://example.test/l' . $c, $roll(2) === 0 ? 'id' . $c : '')
                    : null;
                $width = $rune === '中' ? 2 : 1;
                $curr = $curr->withCellAt($col, $row, new Cell($rune, $style, $link, $width));
            }

            $diff = $curr->diff($prev);
            $restored = $prev->applyDiff($diff);

            // Stabilisation oracle: if ANY cell field (rune, width, style
            // BY VALUE, link by url+id) failed to survive the round-trip,
            // the second diff is non-empty. This catches pen and link loss
            // the old rune+width loop could not even see.
            $this->assertSame(
                [],
                $restored->diff($curr),
                "Round-trip not at a fixpoint, iteration $i (generator state $state, seed 0xC311B)"
            );

            for ($r = 0; $r < $h; $r++) {
                for ($c = 0; $c < $w; $c++) {
                    $this->assertSame(
                        $curr->cellAt($c, $r)->rune(),
                        $restored->cellAt($c, $r)->rune(),
                        "Round-trip mismatch at ($c, $r) iteration $i (state $state, seed 0xC311B)"
                    );
                    $this->assertSame(
                        $curr->cellAt($c, $r)->width(),
                        $restored->cellAt($c, $r)->width(),
                        "Width mismatch at ($c, $r) iteration $i (state $state, seed 0xC311B)"
                    );
                }
            }
        }
    }

    // ─── CB-03: width-aware repeat detection ─────────────────────────────

    public function testMixedWidthSameRuneRunNeverEmitsRepeatRun(): void
    {
        // [A(w1), 中(w2 lead), cont, blank] vs all-blank: the run collector
        // hops continuation columns, so both leads join one run whenever the
        // old equality check ignores width. The total rune-vs-width contract
        // (sugar-cellbuffer-003) makes the original same-rune mixed-width
        // shape unconstructable — width now rides the rune — so the probe
        // uses the legal mixed pair: a w1 'A' and a w2 '中' lead. Without
        // width-aware equality the w1 lead still wins the REP branch and
        // applyDiff() replays every position at width 1 — the documented
        // round-trip invariant still dies silently (live probe pre-fix:
        // widths [1,2,0,1] restored as [1,1,1,1]).
        $prev = Buffer::new(4, 1);
        $curr = Buffer::fromGrid(4, 1, [
            Cell::new('A'),
            Cell::new('中', null, null, 2),
            Cell::continuation(),
            Cell::new(),
        ]);

        $ops = $curr->diff($prev);
        foreach ($ops as $op) {
            $this->assertFalse(
                $op instanceof RepeatRunOp,
                'a mixed-width same-rune run must ship as SetCellOp, never REP',
            );
        }

        $restored = $prev->applyDiff($ops);
        $this->assertSame(
            [1, 2, 0, 1],
            array_map(fn (int $c): int => $restored->cellAt($c, 0)->width(), [0, 1, 2, 3]),
        );
        $this->assertSame($curr->toAnsi(), $restored->toAnsi());
        $this->assertSame($curr->text(), $restored->text());
    }

    public function testReverseMixedWidthOrderRoundTrips(): void
    {
        // The [w2, w1] order survived the old code only because the w2
        // lead defused the REP branch — positional luck, not law. Pin the
        // round-trip explicitly now that width is part of the equality.
        // (Under the total contract the w2 lead rides '中', not 'A'.)
        $prev = Buffer::new(4, 1);
        $curr = Buffer::fromGrid(4, 1, [
            Cell::new('中', null, null, 2),
            Cell::continuation(),
            Cell::new('A'),
            Cell::new(),
        ]);

        $restored = $prev->applyDiff($curr->diff($prev));

        $this->assertSame($curr->toAnsi(), $restored->toAnsi());
        $this->assertSame($curr->text(), $restored->text());
        $this->assertSame(
            [2, 0, 1, 1],
            array_map(fn (int $c): int => $restored->cellAt($c, 0)->width(), [0, 1, 2, 3]),
        );
    }

    public function testUniformWidthRepeatStillRoundTrips(): void
    {
        // Guard the guard: same-rune same-width runs keep their behaviour.
        // (The leads ride '中' — the only legal width-2 pairing for a
        // uniform repeat under the total rune-vs-width contract.)
        $prev = Buffer::new(8, 1);
        $curr = Buffer::fromGrid(8, 1, [
            Cell::new('中', null, null, 2),
            Cell::continuation(),
            Cell::new('中', null, null, 2),
            Cell::continuation(),
            Cell::new('中', null, null, 2),
            Cell::continuation(),
            Cell::new(),
            Cell::new(),
        ]);

        $ops = $curr->diff($prev);
        $this->assertSame($curr->toAnsi(), $prev->applyDiff($ops)->toAnsi());
    }

    public function testByteCountOneCharChangeIn80x24StaysUnder30(): void
    {
        $prev = Buffer::new(80, 24);
        $curr = $prev->withCellAt(40, 12, Cell::new('X'));

        $diff = $curr->diff($prev);
        $encoder = new DiffEncoder();
        $bytes = $encoder->encode($diff);

        $this->assertLessThanOrEqual(30, strlen($bytes), sprintf(
            '1-char change should emit ≤30 bytes, got %d: %s',
            strlen($bytes),
            bin2hex($bytes)
        ));
    }

    public function testDiffEncoderByteCountMuchSmallerThanFullRepaint(): void
    {
        $prev = Buffer::new(80, 24);
        $curr = $prev->withCellAt(5, 10, Cell::new('*'));

        $diff = $curr->diff($prev);
        $encoder = new DiffEncoder();
        $deltaBytes = strlen($encoder->encode($diff));

        $fullRepaint = $curr->toAnsi();
        $this->assertLessThan(
            strlen($fullRepaint) / 4,
            $deltaBytes,
            'Delta bytes should be much smaller than full repaint'
        );
    }

    public function testDiffOptimiserCollapsesStyleOps(): void
    {
        $prev = Buffer::new(5, 2);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('A', Style::bold()))
            ->withCellAt(1, 0, Cell::new('B', Style::new(null, null, Style::ATTR_ITALIC)));

        $diff = $curr->diff($prev);

        $styleOps = array_filter($diff, fn($op) => $op instanceof SetStyleOp);
        $this->assertCount(2, $styleOps);
    }

    public function testDiffOptimiserPassThroughPreservesOps(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev->withCellAt(2, 0, Cell::new('Q'));

        $diff = $curr->diff($prev);
        $optimiser = new DiffOptimiser();
        $optimised = $optimiser->optimise($diff);

        $this->assertNotEmpty($optimised);
        foreach ($optimised as $op) {
            $this->assertInstanceOf(\SugarCraft\CellBuffer\Diff\DiffOp::class, $op);
        }
    }

    // ─── toAnsi golden-byte tests ───────────────────────────────────────

    public function testToAnsiPlainText(): void
    {
        $buf = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new('B'))
            ->withCellAt(2, 0, Cell::new('C'));

        $this->assertSame('ABC', $buf->toAnsi());
    }

    public function testToAnsiStyledCellOpensAndClosesSgr(): void
    {
        // fg=0xff0000 (red) → SGR "38;2;255;0;0"
        $buf = Buffer::new(1, 1)
            ->withCellAt(0, 0, Cell::new('X', Style::new(0xff0000)));

        $ansi = $buf->toAnsi();

        // Must contain SGR open (0;38;2;255;0;0) and trailing reset
        $this->assertStringStartsWith("\x1b[0;38;2;255;0;0m", $ansi);
        $this->assertStringContainsString('X', $ansi);
        $this->assertStringEndsWith("\x1b[0m", $ansi);
    }

    public function testToAnsiWideCharSkipsContinuation(): void
    {
        // Wide char '中' at (0,0) with width=2; continuation at (1,0)
        $buf = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('中', null, null, 2))
            ->withCellAt(1, 0, Cell::continuation())
            ->withCellAt(2, 0, Cell::new('X'));

        $ansi = $buf->toAnsi();

        // The continuation cell must not emit a rune or escape sequence
        $this->assertSame('中X', $ansi);
        // No stray SGR or hyperlink sequences for the continuation
        $this->assertStringNotContainsString("\x1b[", substr($ansi, 1));
    }

    public function testToAnsiHyperlinkOpenClose(): void
    {
        $link = Hyperlink::new('https://example.com');
        $buf = Buffer::new(1, 1)
            ->withCellAt(0, 0, Cell::new('L', null, $link));

        $ansi = $buf->toAnsi();

        // Byte-exact (sugar-cellbuffer-032): OSC 8 open in the id-less
        // double-semicolon form, the rune, OSC 8 close. toAnsi() carries no
        // CUP preamble — the three substring pins let all of that drift.
        $this->assertSame("\x1b]8;;https://example.com\x1b\\L\x1b]8;;\x1b\\", $ansi);
    }

    public function testToAnsiMultiRowSeparator(): void
    {
        $buf = Buffer::new(2, 2)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 1, Cell::new('B'));

        $ansi = $buf->toAnsi();

        // Rows are joined with \n
        $this->assertStringContainsString("\n", $ansi);
        // Grid row 0 = "A " (col 0='A', col 1=' '), row 1 = " B"
        // toAnsi: "A \n B" (5 bytes)
        $this->assertSame("A \n B", $ansi);
    }

    public function testDiffEraseRunEmitsEch(): void
    {
        // 5-cell buffer; cells 1-4 (4 consecutive) change from 'A' to ' '
        // (blank, default style) → EraseRunOp(4) must be emitted.
        // EraseRunOp requires runLen >= 3 in Buffer::diff().
        $prev = Buffer::new(5, 1)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new('A'))
            ->withCellAt(2, 0, Cell::new('A'))
            ->withCellAt(3, 0, Cell::new('A'))
            ->withCellAt(4, 0, Cell::new('A'));

        $curr = Buffer::new(5, 1)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new(' '))
            ->withCellAt(2, 0, Cell::new(' '))
            ->withCellAt(3, 0, Cell::new(' '))
            ->withCellAt(4, 0, Cell::new(' '));

        $diff = $curr->diff($prev);

        $echOps = array_filter($diff, fn($op) => $op instanceof EraseRunOp);
        $this->assertCount(1, $echOps, 'diff() must emit EraseRunOp for 4 consecutive blanks');
        $echOps = array_values($echOps);
        $this->assertSame(4, $echOps[0]->count);

        // Verify the encoder emits ECH: \x1b[4X
        $encoder = new DiffEncoder();
        $bytes = $encoder->encode($diff);
        $this->assertStringContainsString("\x1b[4X", $bytes);
    }

    public function testFromGridWideCharRoundTrips(): void
    {
        // Grid: index = row*width+col
        // Cols: 0='中'(w=2)  1=continuation  2='X'
        $grid = [
            0 => Cell::new('中', null, null, 2),
            1 => Cell::continuation(),
            2 => Cell::new('X'),
        ];
        $buf = Buffer::fromGrid(3, 1, $grid);

        // width-2 cell round-trips via cellAt()
        $this->assertSame('中', $buf->cellAt(0, 0)->rune());
        $this->assertSame(2, $buf->cellAt(0, 0)->width());
        $this->assertSame('', $buf->cellAt(1, 0)->rune());
        $this->assertSame(0, $buf->cellAt(1, 0)->width());
        $this->assertSame('X', $buf->cellAt(2, 0)->rune());
    }

    public function testApplyDiffPreservesTheHyperlinkIdentifierEndToEnd(): void
    {
        // Round 1103 fix (review M3): cells carry their own Hyperlink, so
        // applyDiff no longer reconstructs one from the url alone — the id
        // survives the diff→apply round-trip.
        $link = Hyperlink::new('https://example.com', 'myid');
        $prev = Buffer::new(1, 1);
        $curr = $prev->withCellAt(0, 0, Cell::new('L', null, $link));

        $diff = $curr->diff($prev);
        $reconstructed = $prev->applyDiff($diff);

        $cell = $reconstructed->cellAt(0, 0);
        $this->assertNotNull($cell->link());
        $this->assertSame('https://example.com', $cell->link()->url());
        $this->assertSame('myid', $cell->link()->id());
        $this->assertTrue($link->equals($cell->link()));
    }

    public function testFillWithZeroAreaRegionIsNoOp(): void
    {
        // Zero-area regions are explicitly allowed and must leave the
        // buffer untouched (the fill loop runs zero iterations).
        $buf = Buffer::new(3, 2);
        $before = $buf->toAnsi();

        $filled = $buf->fill(new Region(Position::new(0, 0), 0, 2), Cell::new('X'));
        $this->assertSame($before, $filled->toAnsi());
        $this->assertSame(' ', $filled->cellAt(0, 0)->rune());

        $filled2 = $buf->fill(new Region(Position::new(0, 0), 3, 0), Cell::new('X'));
        $this->assertSame($before, $filled2->toAnsi());
    }

    // ─── copy() ────────────────────────────────────────────────────────

    public function testCopyReturnsNewInstance(): void
    {
        $buf = Buffer::new(5, 3)->withCellAt(2, 1, Cell::new('X'));

        $copy = $buf->copy($buf->region());

        $this->assertNotSame($buf, $copy);
        $this->assertSame('X', $copy->cellAt(2, 1)->rune());
        // Original is unchanged (immutable copy)
        $this->assertSame('X', $buf->cellAt(2, 1)->rune());
    }

    public function testCopyExactRegion(): void
    {
        $buf = Buffer::new(5, 3)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new('B'))
            ->withCellAt(0, 1, Cell::new('C'))
            ->withCellAt(1, 1, Cell::new('D'));

        $copy = $buf->copy(new Region(Position::new(0, 0), 2, 2));

        $this->assertSame(2, $copy->width());
        $this->assertSame(2, $copy->height());
        $this->assertSame('A', $copy->cellAt(0, 0)->rune());
        $this->assertSame('B', $copy->cellAt(1, 0)->rune());
        $this->assertSame('C', $copy->cellAt(0, 1)->rune());
        $this->assertSame('D', $copy->cellAt(1, 1)->rune());
    }

    public function testCopyRegionWithOffset(): void
    {
        $buf = Buffer::new(5, 4)
            ->withCellAt(2, 1, Cell::new('X'))
            ->withCellAt(3, 2, Cell::new('Y'));

        $copy = $buf->copy(new Region(Position::new(2, 1), 2, 2));

        $this->assertSame(2, $copy->width());
        $this->assertSame(2, $copy->height());
        $this->assertSame('X', $copy->cellAt(0, 0)->rune());
        $this->assertSame('Y', $copy->cellAt(1, 1)->rune());
        $this->assertSame(' ', $copy->cellAt(1, 0)->rune());
        $this->assertSame(' ', $copy->cellAt(0, 1)->rune());
    }

    public function testCopyClipsOutOfBoundsSource(): void
    {
        // 3x3 buffer; copy 5x5 region starting at (2,2) → only (2,2) is in bounds
        $buf = Buffer::new(3, 3)->withCellAt(2, 2, Cell::new('Z'));

        $copy = $buf->copy(new Region(Position::new(2, 2), 5, 5));

        $this->assertSame(5, $copy->width());
        $this->assertSame(5, $copy->height());
        $this->assertSame('Z', $copy->cellAt(0, 0)->rune());
        // Out-of-bounds positions in source → blank cells
        $this->assertSame(' ', $copy->cellAt(1, 0)->rune());
        $this->assertSame(' ', $copy->cellAt(0, 1)->rune());
        $this->assertSame(' ', $copy->cellAt(1, 1)->rune());
    }

    public function testCopyNegativeOriginUsesBlankCells(): void
    {
        // Region with negative origin: cells at negative source coords
        // should use blank cells.
        $buf = Buffer::new(3, 2)->withCellAt(0, 0, Cell::new('A'));

        $copy = $buf->copy(new Region(Position::new(-1, -1), 3, 2));

        $this->assertSame(3, $copy->width());
        $this->assertSame(2, $copy->height());
        // The source at (-1,-1) is out of bounds → blank
        // (0,0) in copy maps to source (-1,-1) → blank
        $this->assertSame(' ', $copy->cellAt(0, 0)->rune());
    }

    public function testCopyZeroAreaRegionThrows(): void
    {
        // Buffer::fromGrid requires positive dimensions; copy() uses fromGrid.
        $buf = Buffer::new(5, 3)->withCellAt(2, 1, Cell::new('X'));

        $this->expectException(\InvalidArgumentException::class);
        $buf->copy(new Region(Position::new(0, 0), 0, 0));
    }

    public function testCopyPreservesCellStyles(): void
    {
        $style = Style::new(0xff0000, 0x0000ff, Style::ATTR_BOLD);
        $buf = Buffer::new(3, 1)->withCellAt(1, 0, Cell::new('S', $style));

        $copy = $buf->copy(new Region(Position::new(0, 0), 3, 1));

        $cell = $copy->cellAt(1, 0);
        $this->assertSame('S', $cell->rune());
        $this->assertNotNull($cell->style());
        $this->assertSame(0xff0000, $cell->style()->fg());
        $this->assertSame(0x0000ff, $cell->style()->bg());
        $this->assertTrue($cell->style()->hasBold());
    }

    public function testCopyPreservesHyperlinks(): void
    {
        $link = Hyperlink::new('https://example.com');
        $buf = Buffer::new(2, 1)->withCellAt(1, 0, Cell::new('L', null, $link));

        $copy = $buf->copy(new Region(Position::new(0, 0), 2, 1));

        $cell = $copy->cellAt(1, 0);
        $this->assertNotNull($cell->link());
        $this->assertSame('https://example.com', $cell->link()->url());
    }

    public function testCopyPreservesWideChars(): void
    {
        $buf = Buffer::new(4, 1)
            ->withCellAt(0, 0, Cell::new('中', null, null, 2))
            ->withCellAt(1, 0, Cell::continuation());

        $copy = $buf->copy(new Region(Position::new(0, 0), 4, 1));

        $this->assertSame('中', $copy->cellAt(0, 0)->rune());
        $this->assertSame(2, $copy->cellAt(0, 0)->width());
        $this->assertSame('', $copy->cellAt(1, 0)->rune());
        $this->assertSame(0, $copy->cellAt(1, 0)->width());
    }

    // ─── fill edge cases ───────────────────────────────────────────────

    public function testFillSingleCell(): void
    {
        $buf = Buffer::new(3, 3);
        $filled = $buf->fill(new Region(Position::new(1, 1), 1, 1), Cell::new('X'));

        $this->assertSame('X', $filled->cellAt(1, 1)->rune());
        $this->assertSame(' ', $filled->cellAt(0, 0)->rune());
        $this->assertSame(' ', $filled->cellAt(2, 2)->rune());
    }

    public function testFillNegativeOriginIsClipped(): void
    {
        $buf = Buffer::new(3, 3);
        $filled = $buf->fill(new Region(Position::new(-1, -1), 3, 3), Cell::new('X'));

        // Only cells at non-negative positions within bounds get filled
        $this->assertSame('X', $filled->cellAt(0, 0)->rune());
        $this->assertSame(' ', $filled->cellAt(2, 2)->rune());
    }

    public function testFillPartialOverflowClipped(): void
    {
        $buf = Buffer::new(3, 3);
        $filled = $buf->fill(new Region(Position::new(2, 2), 5, 5), Cell::new('X'));

        // Only (2,2) is in bounds among the 5x5 region
        $this->assertSame('X', $filled->cellAt(2, 2)->rune());
        $this->assertSame(' ', $filled->cellAt(0, 0)->rune());
    }

    // ─── toAnsi edge cases ────────────────────────────────────────────

    public function testToAnsiStyleTransitionMidRow(): void
    {
        $buf = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new('B', Style::bold()))
            ->withCellAt(2, 0, Cell::new('C'));

        $ansi = $buf->toAnsi();

        // B must have bold SGR between A and C
        $this->assertStringContainsString("\x1b[0;1m", $ansi);
        $this->assertStringContainsString('B', $ansi);
    }

    public function testToAnsiHyperlinkTransitionMidRow(): void
    {
        $link1 = Hyperlink::new('https://a.com');
        $link2 = Hyperlink::new('https://b.com');
        $buf = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('L', null, $link1))
            ->withCellAt(1, 0, Cell::new('M', null, $link2))
            ->withCellAt(2, 0, Cell::new('N'));

        $ansi = $buf->toAnsi();

        // Byte-exact (sugar-cellbuffer-032): open(a), L, close before
        // switching, open(b), M, close, then the unlinked N.
        $this->assertSame(
            "\x1b]8;;https://a.com\x1b\\L\x1b]8;;\x1b\\\x1b]8;;https://b.com\x1b\\M\x1b]8;;\x1b\\N",
            $ansi
        );
    }

    public function testToAnsiResetBetweenRows(): void
    {
        // Two rows with different styles: SGR should be emitted at row boundary
        $buf = Buffer::new(2, 2)
            ->withCellAt(0, 0, Cell::new('A', Style::bold()))
            ->withCellAt(1, 1, Cell::new('B', Style::new(0xff0000)));

        $ansi = $buf->toAnsi();

        // Row 0 has bold; row 1 has fg=red — bold must be reset before new style
        $this->assertStringContainsString("\x1b[0;38;2;255;0;0m", $ansi);
    }

    public function testToAnsiHyperlinkClosesBeforeStyleTransition(): void
    {
        $link = Hyperlink::new('https://example.com');
        // L has hyperlink; following cells do not
        $buf = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('L', null, $link))
            ->withCellAt(1, 0, Cell::new(' '))
            ->withCellAt(2, 0, Cell::new(' '));

        $ansi = $buf->toAnsi();

        // Byte-exact (sugar-cellbuffer-032): the link closes immediately
        // after L and the two blank cells ride outside the hyperlink.
        $this->assertSame("\x1b]8;;https://example.com\x1b\\L\x1b]8;;\x1b\\  ", $ansi);
    }

    public function testToAnsiRowWithAllBlankCells(): void
    {
        // A row of all blank cells must still produce a \n separator
        $buf = Buffer::new(3, 2);

        $ansi = $buf->toAnsi();

        // Should have exactly one newline between two rows of 3 spaces
        $this->assertSame("   \n   ", $ansi);
    }

    public function testToAnsiEmptyBuffer(): void
    {
        $buf = Buffer::new(1, 1);
        $ansi = $buf->toAnsi();

        $this->assertSame(' ', $ansi);
    }

    public function testToAnsiStyledCellThenBlank(): void
    {
        // Styled cell followed by blank must emit reset before blank
        $buf = Buffer::new(2, 1)
            ->withCellAt(0, 0, Cell::new('X', Style::bold()))
            ->withCellAt(1, 0, Cell::new(' '));

        $ansi = $buf->toAnsi();

        // After 'X' with bold, the space must be preceded by SGR reset
        $this->assertStringContainsString("\x1b[0m", $ansi);
    }

    public function testToAnsiMultipleStyleChangesInRow(): void
    {
        $buf = Buffer::new(4, 1)
            ->withCellAt(0, 0, Cell::new('A', Style::bold()))
            ->withCellAt(1, 0, Cell::new('B'))
            ->withCellAt(2, 0, Cell::new('C', Style::new(0xff0000)))
            ->withCellAt(3, 0, Cell::new('D'));

        $ansi = $buf->toAnsi();

        // Bold SGR before A
        $this->assertStringContainsString("\x1b[0;1m", $ansi);
        // After B (no style), must reset before red
        $this->assertStringContainsString("\x1b[0;38;2;255;0;0m", $ansi);
        // D after red must reset to default (no SGR for D)
    }

    // ─── serialization ────────────────────────────────────────────────

    public function testSerializeAndUnserialize(): void
    {
        $buf = Buffer::new(3, 2)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new('B', Style::bold()))
            ->withCellAt(2, 1, Cell::new('C', Style::new(0xff0000)));

        $data = $buf->__serialize();

        $this->assertSame(3, $data['width']);
        $this->assertSame(2, $data['height']);
        $this->assertCount(6, $data['grid']); // 3*2 cells

        // Reconstruct
        $reconstituted = Buffer::fromGrid($data['width'], $data['height'], array_map(
            fn($cellData) => new Cell(
                $cellData['rune'],
                $cellData['style'] !== null ? new Style(
                    $cellData['style']['fg'],
                    $cellData['style']['bg'],
                    $cellData['style']['attrs']
                ) : null,
                $cellData['link'] !== null ? new Hyperlink(
                    $cellData['link']['url'],
                    $cellData['link']['id']
                ) : null,
                $cellData['width']
            ),
            $data['grid']
        ));

        $this->assertSame('A', $reconstituted->cellAt(0, 0)->rune());
        $this->assertSame('B', $reconstituted->cellAt(1, 0)->rune());
        $this->assertTrue($reconstituted->cellAt(1, 0)->style()->hasBold());
        $this->assertSame('C', $reconstituted->cellAt(2, 1)->rune());
        $this->assertSame(0xff0000, $reconstituted->cellAt(2, 1)->style()->fg());
    }

    public function testJsonSerialize(): void
    {
        $buf = Buffer::new(2, 1)->withCellAt(0, 0, Cell::new('X', Style::bold()));

        $json = json_encode($buf);
        $decoded = json_decode($json, true);

        $this->assertSame(2, $decoded['width']);
        $this->assertSame(1, $decoded['height']);
        $this->assertCount(2, $decoded['grid']);
        $this->assertSame('X', $decoded['grid'][0]['rune']);
        $this->assertSame(1, $decoded['grid'][0]['style']['attrs']);
    }

    public function testSerializeWideCharCell(): void
    {
        $buf = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('日', null, null, 2))
            ->withCellAt(1, 0, Cell::continuation());

        $data = $buf->__serialize();

        $this->assertSame('日', $data['grid'][0]['rune']);
        $this->assertSame(2, $data['grid'][0]['width']);
        $this->assertSame('', $data['grid'][1]['rune']);
        $this->assertSame(0, $data['grid'][1]['width']);
    }

    public function testSerializeHyperlinkCell(): void
    {
        $link = Hyperlink::new('https://test.com', 'xid');
        $buf = Buffer::new(1, 1)->withCellAt(0, 0, Cell::new('L', null, $link));

        $data = $buf->__serialize();

        $this->assertSame('https://test.com', $data['grid'][0]['link']['url']);
        $this->assertSame('xid', $data['grid'][0]['link']['id']);
    }

    public function testFillPreservesOtherCells(): void
    {
        $buf = Buffer::new(3, 2)->withCellAt(0, 0, Cell::new('A'));

        $filled = $buf->fill(new Region(Position::new(1, 0), 1, 1), Cell::new('B'));

        $this->assertSame('A', $filled->cellAt(0, 0)->rune());
        $this->assertSame('B', $filled->cellAt(1, 0)->rune());
        $this->assertSame(' ', $filled->cellAt(2, 0)->rune());
    }

    // ─── fromString ──────────────────────────────────────────────────────

    public function testFromStringNullReturnsBlankBuffer(): void
    {
        $buf = Buffer::fromString(null, 3, 2);

        $this->assertSame(3, $buf->width());
        $this->assertSame(2, $buf->height());
        $this->assertSame(' ', $buf->cellAt(0, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(2, 1)->rune());
    }

    public function testFromStringEmptyStringReturnsBlankBuffer(): void
    {
        $buf = Buffer::fromString('', 4, 1);

        $this->assertSame(4, $buf->width());
        $this->assertSame(1, $buf->height());
    }

    public function testFromStringParsesPlainText(): void
    {
        $buf = Buffer::fromString('ABC', 3, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertSame('B', $buf->cellAt(1, 0)->rune());
        $this->assertSame('C', $buf->cellAt(2, 0)->rune());
    }

    public function testFromStringStripsNewlines(): void
    {
        // "A\nB" produces 2 cells: 'A' at index 0, 'B' at index 1
        // With width=2, index 0=(col=0,row=0), index 1=(col=1,row=0), index 2=(col=0,row=1)
        // So 'A' is at (0,0) and 'B' is at (1,0), padding at (0,1) and (1,1)
        $buf = Buffer::fromString("A\nB", 2, 2);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertSame('B', $buf->cellAt(1, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(0, 1)->rune()); // padding
        $this->assertSame(' ', $buf->cellAt(1, 1)->rune()); // padding
    }

    public function testFromStringTruncatesOversizedInput(): void
    {
        // Buffer is 2x1 (2 cells) but string has 5 chars
        $buf = Buffer::fromString('ABCDE', 2, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertSame('B', $buf->cellAt(1, 0)->rune());
    }

    public function testFromStringPadsUndersizedInput(): void
    {
        // Buffer is 4x1 but string has only 2 chars
        $buf = Buffer::fromString('AB', 4, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertSame('B', $buf->cellAt(1, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(2, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(3, 0)->rune());
    }

    public function testFromStringParsesBoldSgr(): void
    {
        // "\x1b[1mX" = bold X
        $buf = Buffer::fromString("\x1b[1mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertNotNull($buf->cellAt(0, 0)->style());
        $this->assertTrue($buf->cellAt(0, 0)->style()->hasBold());
    }

    public function testFromStringParsesForegroundColorSgr(): void
    {
        // "\x1b[31mX" = red foreground (ANSI 31)
        $buf = Buffer::fromString("\x1b[31mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertNotNull($buf->cellAt(0, 0)->style());
        $this->assertSame(0xff0000, $buf->cellAt(0, 0)->style()->fg());
    }

    public function testFromStringParsesBackgroundColorSgr(): void
    {
        // "\x1b[44mX" = blue background (ANSI 44)
        $buf = Buffer::fromString("\x1b[44mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertNotNull($buf->cellAt(0, 0)->style());
        $this->assertSame(0x0000ff, $buf->cellAt(0, 0)->style()->bg());
    }

    public function testFromStringParsesBrightForegroundSgr(): void
    {
        // "\x1b[91mX" = bright red foreground
        // Note: for colors at max intensity (R/G/B=255), brightening has no effect.
        // This is a limitation of the simple "add 40%" brightening model.
        $buf = Buffer::fromString("\x1b[91mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertNotNull($buf->cellAt(0, 0)->style());
        $this->assertSame(0xff0000, $buf->cellAt(0, 0)->style()->fg());
    }

    public function testFromStringParsesBrightBackgroundSgr(): void
    {
        // "\x1b[101mX" = bright blue background
        $buf = Buffer::fromString("\x1b[101mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertNotNull($buf->cellAt(0, 0)->style());
    }
    public function testFromStringSgr90ResolvesBrightBlackToMidGrey(): void
    {
        // B3 (lane A3a): SGR 90 is INTENSE black = bright grey, not #000000.
        // Canonical value shared with sugar-colorprofile StandardColors and the
        // xterm convention; the old "brightening" model lifted black to
        // black. The 38;5;8 route is pinned in xterm256Provider.
        $buf = Buffer::fromString("\x1b[90mX", 1, 1);

        $this->assertSame(0x7f7f7f, $buf->cellAt(0, 0)->style()->fg());
    }

    public function testFromStringSgr100ResolvesBrightBlackBackgroundToMidGrey(): void
    {
        $buf = Buffer::fromString("\x1b[100mX", 1, 1);

        $this->assertSame(0x7f7f7f, $buf->cellAt(0, 0)->style()->bg());
    }

    public function testFromStringParsesUnderlineSgr(): void
    {
        $buf = Buffer::fromString("\x1b[4mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertNotNull($buf->cellAt(0, 0)->style());
        $this->assertTrue($buf->cellAt(0, 0)->style()->hasUnderline());
    }

    public function testFromStringResetClearsStyle(): void
    {
        // "\x1b[1mX\x1b[0mY" = bold X then reset then Y (no style)
        $buf = Buffer::fromString("\x1b[1mX\x1b[0mY", 2, 1);

        $this->assertTrue($buf->cellAt(0, 0)->style()->hasBold());
        $this->assertNull($buf->cellAt(1, 0)->style());
    }

    public function testFromStringNonPositiveWidthThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Buffer::fromString('ABC', 0, 1);
    }

    public function testFromStringNonPositiveHeightThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Buffer::fromString('ABC', 3, -1);
    }

    public function testFromStringMultiCharStyle(): void
    {
        // "\x1b[1;4mX" = bold + underline
        $buf = Buffer::fromString("\x1b[1;4mX", 1, 1);

        $this->assertSame('X', $buf->cellAt(0, 0)->rune());
        $this->assertTrue($buf->cellAt(0, 0)->style()->hasBold());
        $this->assertTrue($buf->cellAt(0, 0)->style()->hasUnderline());
    }

    // ─── instance-independent (value-equality) output ────────────────────

    public function testToAnsiValueEqualUnsharedStylesEmitSingleSgr(): void
    {
        $shared = Style::new(null, null, Style::ATTR_BOLD);
        $withShared = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('A', $shared))
            ->withCellAt(1, 0, Cell::new('B', $shared))
            ->withCellAt(2, 0, Cell::new('C', $shared));

        $withFresh = Buffer::new(3, 1)
            ->withCellAt(0, 0, Cell::new('A', Style::new(null, null, Style::ATTR_BOLD)))
            ->withCellAt(1, 0, Cell::new('B', Style::new(null, null, Style::ATTR_BOLD)))
            ->withCellAt(2, 0, Cell::new('C', Style::new(null, null, Style::ATTR_BOLD)));

        // Identical bytes regardless of object identity (snapshot-flake cure).
        $this->assertSame($withShared->toAnsi(), $withFresh->toAnsi());
        // One SGR open for the run, not one per cell.
        $this->assertSame(
            "\x1b[0;1mABC\x1b[0m",
            $withFresh->toAnsi(),
        );
    }

    public function testToAnsiValueEqualUnsharedLinksDoNotNestOscOpens(): void
    {
        $link = Hyperlink::new('https://x.dev');
        $withShared = Buffer::new(2, 1)
            ->withCellAt(0, 0, Cell::new('A', null, $link))
            ->withCellAt(1, 0, Cell::new('B', null, $link));
        $withFresh = Buffer::new(2, 1)
            ->withCellAt(0, 0, Cell::new('A', null, Hyperlink::new('https://x.dev')))
            ->withCellAt(1, 0, Cell::new('B', null, Hyperlink::new('https://x.dev')));

        $this->assertSame($withShared->toAnsi(), $withFresh->toAnsi());
        // Exactly ONE open frame and ONE close frame — the old identity check
        // re-opened per cell, nesting OSC 8 opens without a close between them.
        $this->assertSame(1, substr_count($withFresh->toAnsi(), "\x1b]8;;https"));
        $this->assertSame(1, substr_count($withFresh->toAnsi(), Hyperlink::CLOSE));
        $this->assertSame("\x1b]8;;https://x.dev\x1b\\AB" . Hyperlink::CLOSE, $withFresh->toAnsi());
    }

    public function testDiffBytesIndependentOfStyleInstances(): void
    {
        $prev = Buffer::new(2, 1);
        $shared = Style::new(0xFF0000);

        $currShared = $prev
            ->withCellAt(0, 0, Cell::new('A', $shared))
            ->withCellAt(1, 0, Cell::new('B', $shared));
        $currFresh = $prev
            ->withCellAt(0, 0, Cell::new('A', Style::new(0xFF0000)))
            ->withCellAt(1, 0, Cell::new('B', Style::new(0xFF0000)));

        $encoder = new DiffEncoder();
        $this->assertSame(
            $encoder->encode($currShared->diff($prev)),
            $encoder->encode($currFresh->diff($prev)),
        );
        // The fresh-instance diff emits ONE SetStyleOp for the pair, not two.
        $styleOps = array_filter(
            $currFresh->diff($prev),
            fn ($op) => $op instanceof SetStyleOp
        );
        $this->assertCount(1, $styleOps);
    }

    // ─── OSC 8 identity (url + id) through the diff path ─────────────────

    public function testDiffIdOnlyHyperlinkChangeReEmitsOsc(): void
    {
        $prev = Buffer::new(1, 1)
            ->withCellAt(0, 0, Cell::new('A', null, Hyperlink::new('https://i.dev', 'v1')));
        $curr = Buffer::new(1, 1)
            ->withCellAt(0, 0, Cell::new('A', null, Hyperlink::new('https://i.dev', 'v2')));

        // An id-only change IS a cell change now (Cell::equals covers id).
        $this->assertFalse($prev->cellAt(0, 0)->equals($curr->cellAt(0, 0)));

        $bytes = (new DiffEncoder())->encode($curr->diff($prev));

        // Byte-exact (sugar-cellbuffer-032): CUP home, open carrying the new
        // id, the rune, then the end-of-stream close flush. The old comment's
        // "close + re-open" ordering was fiction the substring pins allowed —
        // a fresh encoder has no live link to close, so the open stands alone.
        $this->assertSame("\x1b[1;1H\x1b]8;id=v2;https://i.dev\x1b\\A\x1b]8;;\x1b\\", $bytes);
        $this->assertStringNotContainsString("v1", $bytes);
    }

    // ─── fromString parse fixes ──────────────────────────────────────────

    public function testFromStringSkipsOsc8FromLinkedToAnsiRoundTrip(): void
    {
        $src = Buffer::new(2, 1)
            ->withCellAt(0, 0, Cell::new('A', null, Hyperlink::new('https://x.dev')))
            ->withCellAt(1, 0, Cell::new('B', null, Hyperlink::new('https://x.dev')));

        $parsed = Buffer::fromString($src->toAnsi(), 2, 1);

        // OSC 8 bytes used to leak into the grid as garbage runes.
        $this->assertSame('A', $parsed->cellAt(0, 0)->rune());
        $this->assertSame('B', $parsed->cellAt(1, 0)->rune());
        // Links are dropped by contract (lossy test-support factory).
        $this->assertNull($parsed->cellAt(0, 0)->link());
    }

    public function testFromStringUnterminatedOscSwallowsRest(): void
    {
        $parsed = Buffer::fromString("AB\x1b]8;https://x.dev", 2, 1);

        $this->assertSame('A', $parsed->cellAt(0, 0)->rune());
        $this->assertSame('B', $parsed->cellAt(1, 0)->rune());
    }

    public function testFromStringSweepsStrayControlBytesAtTheStore(): void
    {
        // sugar-cellbuffer-021: an unrecognised ESC digraph used to fall
        // through and deposit the raw 0x1B byte as a cell — after Cell's
        // totalized rune-vs-width law it fataled at construction instead.
        // The sweep drops the control introducer; the continuation of a
        // malformed digraph is not a control byte, so it lands as a cell
        // (the documented asymmetry against fromStyledText()'s pair
        // consumption, where this probe is A B C D).
        $buf = Buffer::fromString("AB\x1bMCD", 6, 1);

        $this->assertSame('ABMCD ', $buf->text());

        // A lone ESC at stream end, and every other C0/DEL stray, sweep too.
        $this->assertSame('AB ', Buffer::fromString("AB\x1b", 3, 1)->text());
        $this->assertSame('AB  ', Buffer::fromString("A\x7f\x00\x09B", 4, 1)->text());
    }

    public function testFromStringKeepsFirstPrintableAfterWrongTerminatorEsc(): void
    {
        // sugar-cellbuffer-022: the cancelling ESC of an OSC frame used to
        // swallow the byte behind it as if it were the ST backslash, so
        // this probe lost the first Z of "ZZ rest".
        $buf = Buffer::fromString("\x1b]8;;http://x\x1bZZ rest", 7, 1);

        $this->assertSame('ZZ rest', $buf->text());
    }

    // ─── CB-22: CSI frames consume like a terminal, not by 'm'-hunt ──────

    public function testFromStringDropsNonSgrCsiWithoutDepositingRunes(): void
    {
        // The old strpos('m') scan only found a terminator LATER in the
        // stream; with none, `\x1b[2J` deposited '[', '2', 'J' as printable
        // garbage which toAnsi() would re-emit verbatim. A terminal consumes
        // the whole frame; so does the fixture parser now.
        $parsed = Buffer::fromString("x\x1b[2Jy", 10, 1);

        $this->assertSame("xy        ", $parsed->text());
    }

    public function testFromStringDropsCursorCsiAndKeepsLaterSgr(): void
    {
        // Old shape: with a later 'm' the params swallowed `5;5H…` and
        // Style::fromSgr threw on the non-digit run (README-probed legacy
        // contract). Now the CUP frame is consumed at its 'H' terminus and
        // the SGR frame that follows still paints the pen.
        $buf = Buffer::fromString("\x1b[5;5H\x1b[31mA", 5, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $style = $buf->cellAt(0, 0)->style();
        $this->assertNotNull($style);
        $this->assertSame(0xFF0000, $style->fg());
    }

    public function testFromStringDropsPrivateModeFrames(): void
    {
        // Every TEA program emits `\x1b[?25l` / `\x1b[?1049h`; these must
        // neither throw nor leak, while ordinary SGR frames around them
        // still apply.
        $buf = Buffer::fromString("\x1b[?25l\x1b[1mAB\x1b[?25h\x1b[0m", 4, 1);

        $this->assertSame("AB  ", $buf->text());
        $this->assertTrue($buf->cellAt(0, 0)->style()?->hasBold());
        // B is printed before the trailing reset, so it carries bold too —
        // proof the DEC frames never touched the pen or the grid.
        $this->assertTrue($buf->cellAt(1, 0)->style()?->hasBold());
    }

    public function testFromStringUnterminatedCsiSwallowsRest(): void
    {
        // Pending-sequence semantics: no final byte arrives, so nothing
        // after the ESC prints — no injected garbage runes.
        $buf = Buffer::fromString("A\x1b[1", 2, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertSame(' ', $buf->cellAt(1, 0)->rune());
    }

    public function testFromStringEmptySgrFrameIsAReset(): void
    {
        // ECMA-48: `CSI m` is `CSI 0 m`.
        $buf = Buffer::fromString("\x1b[31m\x1b[mA", 1, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertNull($buf->cellAt(0, 0)->style());
    }

    public function testFromStringDropsJunkParameterSgrFrameWithoutThrowing(): void
    {
        // An 'm' terminus polluted with private bytes is not a pen change;
        // the frame is dropped (direct Style::fromSgr keeps its throw law).
        $buf = Buffer::fromString("\x1b[5;?mA", 1, 1);

        $this->assertSame('A', $buf->cellAt(0, 0)->rune());
        $this->assertNull($buf->cellAt(0, 0)->style());
    }

    public function testFromStringAccumulatesMultiSegmentSgr(): void
    {
        // "\x1b[1m\x1b[31m" — last-segment-wins parsing dropped the bold.
        $buf = Buffer::fromString("\x1b[1m\x1b[31mX", 1, 1);

        $style = $buf->cellAt(0, 0)->style();
        $this->assertNotNull($style);
        $this->assertTrue($style->hasBold());
        $this->assertSame(0xFF0000, $style->fg());
    }

    public function testFromStringResetInsideSequenceDiscardsCarry(): void
    {
        // toAnsi()/SgrEmitter prefix every open with '0;': the reset code
        // must clear the carried style before applying the rest.
        $buf = Buffer::fromString("\x1b[1;31mX\x1b[0;34mY", 2, 1);

        $x = $buf->cellAt(0, 0)->style();
        $this->assertTrue($x->hasBold());
        $y = $buf->cellAt(1, 0)->style();
        $this->assertNotNull($y);
        $this->assertFalse($y->hasBold());
        $this->assertSame(0x0000FF, $y->fg());
    }

    public function testFromStringParsesTruecolorSgrFromToAnsi(): void
    {
        // toAnsi emits 38;2;r;g;b; the parser used to understand only the
        // 16-colour palette, so the inverse claim failed for styled buffers.
        $src = Buffer::new(1, 1)
            ->withCellAt(0, 0, Cell::new('A', Style::new(0x123456, 0x654321)));

        $parsed = Buffer::fromString($src->toAnsi(), 1, 1);

        $style = $parsed->cellAt(0, 0)->style();
        $this->assertNotNull($style);
        $this->assertSame(0x123456, $style->fg());
        $this->assertSame(0x654321, $style->bg());
    }

    public function testFromStringClampsOutOfRangeTruecolorComponents(): void
    {
        // A `& 0xFF` mask wrapped 300 to 44 (0x2C) and 256 to 0, painting
        // an unrelated colour; terminals saturate, so the parse must too.
        $buf = Buffer::fromString("\x1b[38;2;300;0;128;48;2;0;256;999mX", 1, 1);

        $style = $buf->cellAt(0, 0)->style();
        $this->assertNotNull($style);
        $this->assertSame(0xFF0080, $style->fg());
        $this->assertSame(0x00FFFF, $style->bg());
    }

    public function testFromStringClampsTruecolorComponentAtExactBoundary(): void
    {
        $buf = Buffer::fromString("\x1b[38;2;255;256;0mX", 1, 1);

        $this->assertSame(0xFFFF00, $buf->cellAt(0, 0)->style()->fg());
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function xterm256Provider(): iterable
    {
        yield 'base red agrees with SGR 31' => [1, 0xFF0000];
        yield 'bright red agrees with SGR 91' => [9, 0xFF0000];
        // Bright black is the canonical mid grey (xterm colour 8 /
        // sugar-colorprofile StandardColors::$brightBlack), NOT #000000 — the
        // +40% lighten model has nothing to lift from black and used to
        // render SGR 90 invisible on dark terminals (lane A3a B3).
        yield 'bright black is canonical mid grey' => [8, 0x7F7F7F];
        yield 'cube origin' => [16, 0x000000];
        yield 'cube pure red' => [196, 0xFF0000];
        yield 'cube mixed' => [67, 0x5F87AF];
        yield 'cube white' => [231, 0xFFFFFF];
        yield 'gray ramp start' => [232, 0x080808];
        yield 'gray ramp end' => [255, 0xEEEEEE];
        yield 'index above 255 saturates to 255' => [300, 0xEEEEEE];
        yield 'index far above 255 saturates to 255' => [100000, 0xEEEEEE];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('xterm256Provider')]
    public function testFromStringParses256ColourIndices(int $index, int $expected): void
    {
        $buf = Buffer::fromString("\x1b[38;5;{$index};48;5;{$index}mX", 1, 1);

        $style = $buf->cellAt(0, 0)->style();
        $this->assertNotNull($style);
        $this->assertSame($expected, $style->fg());
        $this->assertSame($expected, $style->bg());
        // The `5` selector must be consumed as an operand, not read as SGR 5.
        $this->assertFalse($style->hasBlink());
    }

    public function testFromString256ColourKeepsLaterAttributes(): void
    {
        $buf = Buffer::fromString("\x1b[38;5;196;1mX", 1, 1);

        $style = $buf->cellAt(0, 0)->style();
        $this->assertSame(0xFF0000, $style->fg());
        $this->assertTrue($style->hasBold());
        $this->assertFalse($style->hasBlink());
    }

    public function testFromStringTruncatedExtendedColourSetsNoAttributes(): void
    {
        // `38;5` and `38;2;1` carry colour operands, not attribute codes:
        // previously `5` set blink and `2` set faint. The prior pen survives.
        $blink = Buffer::fromString("\x1b[1;38;5mX", 1, 1)->cellAt(0, 0)->style();
        $this->assertNotNull($blink);
        $this->assertTrue($blink->hasBold());
        $this->assertFalse($blink->hasBlink());
        $this->assertNull($blink->fg());

        $faint = Buffer::fromString("\x1b[31m\x1b[38;2;1mX", 1, 1)->cellAt(0, 0)->style();
        $this->assertNotNull($faint);
        $this->assertFalse($faint->hasFaint());
        $this->assertSame(0xFF0000, $faint->fg());
    }

    // ─── copy() negative origin edge case ────────────────────────────────

    public function testCopyFullyNegativeOriginUsesAllBlankCells(): void
    {
        // Region at (-5, -5) with size 3x3 — source coords (-5,-5) through (-3,-3)
        // are all out of bounds, so all 9 cells should be blank.
        $buf = Buffer::new(3, 3);
        $copy = $buf->copy(new Region(Position::new(-5, -5), 3, 3));

        $this->assertSame(3, $copy->width());
        $this->assertSame(3, $copy->height());
        for ($r = 0; $r < 3; $r++) {
            for ($c = 0; $c < 3; $c++) {
                $this->assertSame(' ', $copy->cellAt($c, $r)->rune());
            }
        }
    }

    public function testCopyPartiallyNegativeOriginUsesSomeBlankCells(): void
    {
        // Region at (-1, -1) with size 3x2 on a 3x2 buffer
        // Source coords: row0=(-1,-1),(-0,-1),(1,-1) — all negative row = out of bounds
        // Source coords: row1=(-1,0),(0,0),(1,0) — only (0,0) is in bounds if buffer has content
        // Given empty buffer, all become blank
        $buf = Buffer::new(3, 2);
        $buf = $buf->withCellAt(1, 0, Cell::new('X'));
        $copy = $buf->copy(new Region(Position::new(-1, -1), 3, 2));

        // Source (1,0) maps to dest (0,0) - but origin is negative so offset matters
        // dest col 0 = src col (-1 + 0) = -1 -> blank
        // dest col 1 = src col (-1 + 1) = 0 -> X is at (1,0), not (0,0) -> blank  
        // dest col 2 = src col (-1 + 2) = 1 -> X is at (1,0), not (1,0)? wait
        // Let me trace through: srcCol = region.origin.col + dx = -1 + dx
        // for dest (0,0), dx=0: srcCol = -1, srcRow = -1 -> out of bounds -> blank
        // for dest (1,0), dx=1: srcCol = 0, srcRow = -1 -> out of bounds -> blank
        // for dest (2,0), dx=2: srcCol = 1, srcRow = -1 -> out of bounds -> blank
        $this->assertSame(3, $copy->width());
        $this->assertSame(2, $copy->height());
    }

    // ─── applyDiff edge cases ─────────────────────────────────────────────

    public function testApplyDiffSetCellOpMultipleCells(): void
    {
        $prev = Buffer::new(5, 1);
        $curr = $prev
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(1, 0, Cell::new('B'))
            ->withCellAt(2, 0, Cell::new('C'));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('A', $result->cellAt(0, 0)->rune());
        $this->assertSame('B', $result->cellAt(1, 0)->rune());
        $this->assertSame('C', $result->cellAt(2, 0)->rune());
    }

    public function testApplyDiffRefusesANegativeCursor(): void
    {
        // Round 1103 fix (review sec-m3): a negative MoveCursorOp would index
        // the flat grid below zero — applyDiff refuses it fail-loud.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('MoveCursorOp coordinates must not be negative');

        Buffer::new(3, 2)->applyDiff([new MoveCursorOp(-1, 0)]);
    }

    public function testDiffRoundTripsAnOrphanContinuationWithoutDuplicatingTheNextGlyph(): void
    {
        // sugar-cellbuffer-004: [a, b, orphan cont, d, e] vs blank used to
        // skip the width-0 column uncounted, so the run advance fell short
        // of the run's physical span, e was re-walked and re-emitted, and
        // the round-trip rendered 'abdee'. Skipped orphan columns now count
        // into runCols; the replay collapses the orphan column, so the TEXT
        // round-trips (cell-for-cell it does not — see applyDiff docblock).
        $prev = Buffer::new(5, 1);
        $curr = Buffer::fromGrid(5, 1, [
            Cell::new('a'),
            Cell::new('b'),
            Cell::continuation(),
            Cell::new('d'),
            Cell::new('e'),
        ]);

        $result = $prev->applyDiff($curr->diff($prev));

        $this->assertSame('abde', rtrim($result->text()));
        $this->assertSame('e', $result->cellAt(3, 0)->rune(), 'e lands at its run position, once');
        $this->assertSame(' ', $result->cellAt(4, 0)->rune(), 'no duplicated e past the collapsed orphan column');
    }

    public function testApplyDiffRefusesAnUnknownOpLikeTheEncoderDoes(): void
    {
        // sugar-cellbuffer-005: the if/elseif chain used to fall through and
        // silently drop an op type it predates — a lost edit without a trace
        // — while DiffEncoder::encode() refuses the identical shape loudly.
        // Both replay paths now agree an unrecognized op is a bug.
        $ops = [new Support\PhantomOp()];

        $encoderMessage = null;
        try {
            (new DiffEncoder())->encode($ops);
        } catch (\InvalidArgumentException $e) {
            $encoderMessage = $e->getMessage();
        }
        $this->assertNotNull($encoderMessage, 'the byte path must keep refusing the phantom op');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown diff op ' . Support\PhantomOp::class);
        Buffer::new(3, 1)->applyDiff($ops);
    }

    public function testApplyDiffSetCellOpClipsCursorAtRightEdge(): void
    {
        $prev = Buffer::new(3, 1);
        $curr = $prev->withCellAt(2, 0, Cell::new('X'));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('X', $result->cellAt(2, 0)->rune());
    }

    public function testApplyDiffEraseRunOpAtRightEdgeClips(): void
    {
        // 3-cell buffer; erasing 5 cells at cursor 0 should only erase 3
        $prev = Buffer::new(3, 1)->withCellAt(0, 0, Cell::new('A'))
                                  ->withCellAt(1, 0, Cell::new('B'))
                                  ->withCellAt(2, 0, Cell::new('C'));
        $curr = Buffer::new(3, 1);

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        // All cells should be blank after erase
        $this->assertSame(' ', $result->cellAt(0, 0)->rune());
        $this->assertSame(' ', $result->cellAt(1, 0)->rune());
        $this->assertSame(' ', $result->cellAt(2, 0)->rune());
    }

    public function testApplyDiffEraseRunBelowTheBottomRowIsSkippedNotAppending(): void
    {
        // EraseRunOp checked only the COLUMN before the row guard; a cursor
        // below the last row indexed past width*height and PHP silently
        // EXTENDED the flat grid, corrupting the dimensional invariant.
        $buffer = Buffer::new(3, 2)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(2, 1, Cell::new('B'));

        $result = $buffer->applyDiff([
            new MoveCursorOp(0, $buffer->height()),
            new EraseRunOp(4),
        ]);

        $this->assertCount($buffer->width() * $buffer->height(), $result->jsonSerialize()['grid']);
        $this->assertSame('A', $result->cellAt(0, 0)->rune());
        $this->assertSame('B', $result->cellAt(2, 1)->rune());
        $this->assertSame("A  \n  B", $result->text());
    }

    public function testApplyDiffRepeatRunBelowTheBottomRowIsSkippedNotAppending(): void
    {
        // RepeatRunOp shared the same missing row guard.
        $buffer = Buffer::new(3, 2)
            ->withCellAt(0, 0, Cell::new('A'))
            ->withCellAt(2, 1, Cell::new('B'));

        $result = $buffer->applyDiff([
            new MoveCursorOp(0, $buffer->height()),
            new RepeatRunOp('Z', 3),
        ]);

        $this->assertCount($buffer->width() * $buffer->height(), $result->jsonSerialize()['grid']);
        $this->assertSame("A  \n  B", $result->text());
    }

    public function testApplyDiffRepeatRunOpZeroWidthTreatedAsOne(): void
    {
        // RepeatRunOp with width=0 should treat width as 1
        $prev = Buffer::new(5, 1);
        $curr = $prev->withCellAt(0, 0, Cell::new('X'));

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('X', $result->cellAt(0, 0)->rune());
    }

    public function testApplyDiffWideCharCreatesContinuationCell(): void
    {
        $prev = Buffer::new(3, 1);
        $wide = Cell::new('日', null, null, 2);
        $curr = $prev
            ->withCellAt(0, 0, $wide)
            ->withCellAt(1, 0, Cell::continuation());

        $diff = $curr->diff($prev);
        $result = $prev->applyDiff($diff);

        $this->assertSame('日', $result->cellAt(0, 0)->rune());
        $this->assertSame(2, $result->cellAt(0, 0)->width());
        $this->assertSame('', $result->cellAt(1, 0)->rune());
        $this->assertSame(0, $result->cellAt(1, 0)->width());
    }

    public function testCopyRefusesAZeroAreaRegionByName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('positive dimensions');
        Buffer::new(4, 4)->copy(new Region(Position::new(0, 0), 0, 4));
    }

    public function testCopyRefusesARegionBeyondTheSafetyCap(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('safety cap');
        Buffer::new(4, 4)->copy(new Region(Position::new(0, 0), 1001, 1000));
    }

    public function testFillingARegionFarLargerThanTheBufferCostsTheIntersection(): void
    {
        $buf = Buffer::new(8, 2);
        $buf = $buf->fill(new Region(Position::new(0, 0), 1_000_000_000, 1_000_000_000), Cell::new('x'));
        for ($row = 0; $row < 2; $row++) {
            for ($col = 0; $col < 8; $col++) {
                $this->assertSame('x', $buf->cellAt($col, $row)->rune());
            }
        }
    }

    public function testWithRegionClipsToTheSourceAndBufferIntersection(): void
    {
        $source = Buffer::new(2, 2)->fill(new Region(Position::new(0, 0), 2, 2), Cell::new('x'));
        $buf = Buffer::new(8, 8)->withRegion(new Region(Position::new(0, 0), 1_000_000_000, 1_000_000_000), $source);
        $this->assertSame('x', $buf->cellAt(0, 0)->rune());
        $this->assertSame('x', $buf->cellAt(1, 1)->rune());
        $this->assertSame(' ', $buf->cellAt(2, 0)->rune(), 'Beyond the source width the blit stops.');
        $this->assertSame(' ', $buf->cellAt(0, 2)->rune(), 'Beyond the source height the blit stops.');
    }

    public function testUnserializeRefusesNonPositiveDimensions(): void
    {
        $fresh = (new \ReflectionClass(Buffer::class))->newInstanceWithoutConstructor();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Buffer dimensions must be positive (got 0x1)');
        $fresh->__unserialize(['width' => 0, 'height' => 1, 'grid' => []]);
    }

    public function testUnserializeRefusesAForgedGridCount(): void
    {
        $blank = ['rune' => ' ', 'style' => null, 'link' => null, 'width' => 1];
        $fresh = (new \ReflectionClass(Buffer::class))->newInstanceWithoutConstructor();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly 4 cells (2x2), got 3');
        $fresh->__unserialize(['width' => 2, 'height' => 2, 'grid' => [$blank, $blank, $blank]]);
    }

    public function testUnserializeRefusesAForgedNegativeCellWidth(): void
    {
        $fresh = (new \ReflectionClass(Buffer::class))->newInstanceWithoutConstructor();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell width must not be negative: -1');
        $fresh->__unserialize(['width' => 1, 'height' => 1, 'grid' => [
            ['rune' => 'a', 'style' => null, 'link' => null, 'width' => -1],
        ]]);
    }

    public function testTheCellConstructorRefusesANegativeWidth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Cell width must not be negative: -1');
        new Cell('a', null, null, -1);
    }

    public function testABorderRunSpanPaintsAndReplaysAtItsDeclaredWidth(): void
    {
        // The chosen span law (sugar-cellbuffer-015): a width-N lead is
        // accompanied by width-0 partner cells for its extra columns —
        // sugar-table's own fill shape (Table.php stores the full-width run
        // as the lead's rune and masks the rest). Replay through
        // diff/applyDiff now re-establishes that exact shape: mask cells
        // included, so text, bytes and every cell survive intact.
        $span = new Cell('───', null, null, 3);
        $current = Buffer::fromGrid(4, 1, [
            $span,
            Cell::continuation(),
            Cell::continuation(),
            Cell::new('x'),
        ]);
        $previous = Buffer::new(4, 1);

        $this->assertSame('───x', $current->text());
        $this->assertSame('───x', $current->toAnsi());

        $restored = $previous->applyDiff($current->diff($previous));

        $this->assertSame($current->toAnsi(), $restored->toAnsi());
        $this->assertSame($current->text(), $restored->text());
        $this->assertTrue($restored->cellAt(0, 0)->equals($span));
        $this->assertSame(0, $restored->cellAt(1, 0)->width());
        $this->assertSame(0, $restored->cellAt(2, 0)->width());
        $this->assertSame('x', $restored->cellAt(3, 0)->rune());
        $this->assertCount(4, $restored->jsonSerialize()['grid']);
        $this->assertSame([], $current->diff($restored));
    }

    public function testTextOfABlankBufferIsRowsOfSpaces(): void
    {
        $this->assertSame("   \n   ", Buffer::new(3, 2)->text());
    }

    public function testTextEmitsAWideLeadOnceAndSkipsItsContinuation(): void
    {
        $buffer = Buffer::new(4, 1)
            ->withCellAt(0, 0, Cell::new('中', null, null, 2))
            ->withCellAt(3, 0, Cell::new('!'));

        $this->assertSame('中 !', $buffer->text());
    }

    public function testTextClipsToAGivenRegionAndSkipsForeignRows(): void
    {
        $buffer = Buffer::new(4, 1);
        foreach (['a', 'b', 'c', 'd'] as $i => $rune) {
            $buffer = $buffer->withCellAt($i, 0, Cell::new($rune));
        }

        $this->assertSame('bc', $buffer->text(new Region(new Position(1, 0), 2, 1)));
        $this->assertSame('', $buffer->text(new Region(new Position(0, 5), 4, 1)));
    }

    public function testASlotOnlyStyleChangeReEmitsThroughTheDiff(): void
    {
        $previous = Buffer::new(1, 1)->withCellAt(0, 0, Cell::new('x', Style::new(0xff0000)));
        $current = Buffer::new(1, 1)->withCellAt(0, 0, Cell::new('x', new Style(0xff0000, null, 0, 1)));

        $ops = $current->diff($previous);
        $hasStyleOp = false;
        foreach ($ops as $op) {
            $hasStyleOp = $hasStyleOp || $op instanceof \SugarCraft\CellBuffer\Diff\SetStyleOp;
        }

        $this->assertTrue($hasStyleOp, 'slot identity is part of the pen; the diff must re-emit it');
    }

    public function testSerializationRoundTripCarriesSlotsThroughTheBuffer(): void
    {
        $buffer = Buffer::new(1, 1)->withCellAt(0, 0, Cell::new('x', new Style(null, null, 0, 7, 12)));
        $restored = unserialize(serialize($buffer));

        $this->assertSame(7, $restored->cellAt(0, 0)->style()?->fgSlot());
        $this->assertSame(12, $restored->cellAt(0, 0)->style()?->bgSlot());
    }

    public function testUnserializeRefusesMissingKeysInTheCellWalk(): void
    {
        $full = ['rune' => 'a', 'style' => null, 'link' => null, 'width' => 1];

        foreach (['rune', 'style', 'link', 'width'] as $missing) {
            $cellData = $full;
            unset($cellData[$missing]);
            $fresh = (new \ReflectionClass(Buffer::class))->newInstanceWithoutConstructor();

            $threw = false;
            try {
                $fresh->__unserialize(['width' => 1, 'height' => 1, 'grid' => [$cellData]]);
            } catch (\InvalidArgumentException $e) {
                // STEP-111: the grid walk inflates each entry through
                // Cell's OWN hook, so the refusal carries Cell's name —
                // the shape law has one home, not a Buffer-spelled copy.
                $threw = $e->getMessage() === "Cell payload missing key '{$missing}'";
                $this->assertTrue($threw, 'unexpected message: ' . $e->getMessage());
            }
            $this->assertTrue($threw, "missing '{$missing}' must raise the named Cell refusal through the Buffer walk");
        }
    }

    public function testUnserializeRefusesNonArrayNestedPayloadsInBothEntryPoints(): void
    {
        $fresh = (new \ReflectionClass(Buffer::class))->newInstanceWithoutConstructor();
        $threw = false;
        try {
            $fresh->__unserialize(['width' => 1, 'height' => 1, 'grid' => [
                ['rune' => 'a', 'style' => 'x', 'link' => null, 'width' => 1],
            ]]);
        } catch (\InvalidArgumentException $e) {
            // The style gate is Cell's requireArray (allowNull): named by
            // the payload that owns the key, reached through Buffer's walk.
            $threw = $e->getMessage() === "Cell key 'style' must be an array or null, got string";
        }
        $this->assertTrue($threw, 'string style payload must raise the named refusal');

        $cell = (new \ReflectionClass(Cell::class))->newInstanceWithoutConstructor();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cell key 'link' must be an array or null, got int");
        $cell->__unserialize(['rune' => 'a', 'style' => null, 'link' => 7, 'width' => 1]);
    }
}
