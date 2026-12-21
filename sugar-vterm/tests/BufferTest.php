<?php

declare(strict_types=1);

namespace SugarCraft\Vterm\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Vterm\Buffer\Buffer;
use SugarCraft\Vterm\Cell;
use SugarCraft\Vterm\Color\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Vterm\Sgr\Sgr;

final class BufferTest extends TestCase
{
    public function testConstructFillsWithEmptyCells(): void
    {
        $buf = new Buffer(3, 2);
        $this->assertSame(3, $buf->cols);
        $this->assertSame(2, $buf->rows);

        for ($r = 0; $r < 2; $r++) {
            for ($c = 0; $c < 3; $c++) {
                $cell = $buf->cell($r, $c);
                $this->assertSame(' ', $cell->grapheme);
                $this->assertFalse($cell->continuation);
            }
        }
    }

    public function testResizePreservesExistingCells(): void
    {
        $buf = new Buffer(3, 2);
        $buf->put(0, 0, new Cell(grapheme: 'A'));
        $buf->put(1, 2, new Cell(grapheme: 'B'));

        $resized = $buf->resize(5, 4);
        $this->assertSame(5, $resized->cols);
        $this->assertSame(4, $resized->rows);
        $this->assertSame('A', $resized->cell(0, 0)->grapheme);
        $this->assertSame('B', $resized->cell(1, 2)->grapheme);
    }

    public function testResizeShrinksAndTruncates(): void
    {
        $buf = new Buffer(3, 2);
        $buf->put(1, 2, new Cell(grapheme: 'X'));

        $resized = $buf->resize(2, 1);
        $this->assertSame(2, $resized->cols);
        $this->assertSame(1, $resized->rows);
        // cell (1,2) is outside new bounds and should be dropped
        $this->assertSame(' ', $resized->cell(0, 0)->grapheme);
        // row 1 is completely outside new bounds
        $this->assertSame(' ', $resized->cell(1, 0)->grapheme);
    }

    public function testResizePadsWithEmptyCells(): void
    {
        $buf = new Buffer(2, 2);
        $resized = $buf->resize(4, 3);
        $this->assertSame(' ', $resized->cell(2, 3)->grapheme);
    }

    public function testPutAndCell(): void
    {
        $buf = new Buffer(10, 10);
        $cell = new Cell(grapheme: 'Z', sgr: Sgr::empty()->withBold(true));
        $buf->put(3, 5, $cell);

        $retrieved = $buf->cell(3, 5);
        $this->assertSame('Z', $retrieved->grapheme);
        $this->assertTrue($retrieved->sgr()->bold);
    }

    public function testPutOutOfBoundsClampedSilently(): void
    {
        $buf = new Buffer(2, 2);
        $buf->put(-1, 0, new Cell(grapheme: 'X'));
        $buf->put(0, 99, new Cell(grapheme: 'Y'));
        $buf->put(99, 0, new Cell(grapheme: 'Z'));

        // No exception; in-bounds cells should be unchanged
        $this->assertSame(' ', $buf->cell(0, 0)->grapheme);
    }

    public function testCellOutOfBoundsReturnsEmptyCell(): void
    {
        $buf = new Buffer(3, 3);
        $this->assertSame(' ', $buf->cell(-1, 0)->grapheme);
        $this->assertSame(' ', $buf->cell(0, -1)->grapheme);
        $this->assertSame(' ', $buf->cell(3, 0)->grapheme);
        $this->assertSame(' ', $buf->cell(0, 3)->grapheme);
    }


    public function testEachIteratesAllCells(): void
    {
        $buf = new Buffer(2, 3);
        $buf->put(1, 1, new Cell(grapheme: 'X'));

        $found = [];
        foreach ($buf->each() as $item) {
            $found[] = $item;
        }

        $this->assertCount(6, $found); // 2 cols × 3 rows
        $xCell = array_values(array_filter($found, fn ($i) => $i['cell']->grapheme === 'X'));
        $this->assertCount(1, $xCell);
        $this->assertSame(1, $xCell[0]['row']);
        $this->assertSame(1, $xCell[0]['col']);
    }

    public function testCopyProducesIndependentGrid(): void
    {
        $buf = new Buffer(2, 2);
        $copy = $buf->copy();
        $copy[0][0] = new Cell(grapheme: 'M');
        $this->assertSame(' ', $buf->cell(0, 0)->grapheme);
    }

    // ─── Dirty-region tracking (absorbed from the retired CellGrid) ───

    public function testDirtyRegionInitiallySentinelValues(): void
    {
        $region = (new Buffer(10, 10))->dirtyRegion();

        $this->assertSame(PHP_INT_MAX, $region['minRow']);
        $this->assertSame(-1, $region['maxRow']);
        $this->assertSame(PHP_INT_MAX, $region['minCol']);
        $this->assertSame(-1, $region['maxCol']);
    }

    public function testDirtyRegionAfterPut(): void
    {
        $buf = new Buffer(10, 10);
        $buf->put(3, 5, new Cell(grapheme: 'X'));

        $region = $buf->dirtyRegion();

        $this->assertSame(3, $region['minRow']);
        $this->assertSame(3, $region['maxRow']);
        $this->assertSame(5, $region['minCol']);
        $this->assertSame(5, $region['maxCol']);
    }

    public function testDirtyRegionExpandsWithMultiplePuts(): void
    {
        $buf = new Buffer(10, 10);
        $buf->put(2, 3, new Cell(grapheme: 'A'));
        $buf->put(7, 8, new Cell(grapheme: 'B'));

        $region = $buf->dirtyRegion();

        $this->assertSame(2, $region['minRow']);
        $this->assertSame(7, $region['maxRow']);
        $this->assertSame(3, $region['minCol']);
        $this->assertSame(8, $region['maxCol']);
    }

    public function testDirtyRegionWithContiguousRange(): void
    {
        $buf = new Buffer(20, 10);
        $buf->put(0, 0, new Cell(grapheme: 'A'));
        $buf->put(0, 5, new Cell(grapheme: 'B'));

        $region = $buf->dirtyRegion();

        $this->assertSame(0, $region['minRow']);
        $this->assertSame(0, $region['maxRow']);
        $this->assertSame(0, $region['minCol']);
        $this->assertSame(5, $region['maxCol']);
    }

    public function testPutWithStyledCellTracksDirty(): void
    {
        $buf = new Buffer(10, 10);
        $buf->put(4, 4, new Cell(char: 'M', fg: 1, attrs: Cell::ATTR_BOLD));

        $this->assertSame('M', $buf->cell(4, 4)->char);
        $this->assertSame(1, $buf->cell(4, 4)->fg);
        $region = $buf->dirtyRegion();
        $this->assertSame(4, $region['minRow']);
        $this->assertSame(4, $region['maxRow']);
    }

    public function testPutOutOfBoundsDoesNotTouchDirtyRegion(): void
    {
        $buf = new Buffer(5, 5);
        $buf->put(-1, 0, new Cell(grapheme: 'X'));
        $buf->put(9, 9, new Cell(grapheme: 'Y'));

        $region = $buf->dirtyRegion();
        $this->assertSame(PHP_INT_MAX, $region['minRow'], 'a rejected put must not claim dirty bounds');
        $this->assertSame(-1, $region['maxRow']);
    }

    // ─── clear() — fresh instance, same dimensions (absorbed from CellGrid) ───

    public function testClearReturnsNewInstanceWithSameDimensions(): void
    {
        $buf = new Buffer(15, 20);
        $buf->put(5, 5, new Cell(grapheme: 'X'));

        $cleared = $buf->clear();

        $this->assertSame(15, $cleared->cols);
        $this->assertSame(20, $cleared->rows);
        $this->assertSame(' ', $cleared->cell(5, 5)->grapheme);
        $this->assertSame(PHP_INT_MAX, $cleared->dirtyRegion()['minRow'], 'a cleared grid starts undirtied');
    }

    public function testClearDoesNotMutateOriginal(): void
    {
        $buf = new Buffer(10, 10);
        $buf->put(1, 1, new Cell(grapheme: 'X'));

        $buf->clear();

        $this->assertSame('X', $buf->cell(1, 1)->grapheme);
    }

    public function testResizeMintsAFullDirtyBoxAndLeavesOriginalUntouched(): void
    {
        $buf = new Buffer(10, 10);
        $buf->put(1, 1, new Cell(grapheme: 'X'));

        $resized = $buf->resize(5, 5);

        $this->assertNotSame($buf, $resized);
        $this->assertSame('X', $buf->cell(1, 1)->grapheme, 'original grid cell preserved');
        $this->assertSame('X', $resized->cell(1, 1)->grapheme);
        // A resize shifts every coordinate a delta renderer has cached, so
        // the new grid reports the WHOLE viewport dirty — the repaint signal
        // that was missing when resize returned an empty box.
        $region = $resized->dirtyRegion();
        $this->assertSame(0, $region['minRow']);
        $this->assertSame(4, $region['maxRow']);
        $this->assertSame(0, $region['minCol']);
        $this->assertSame(4, $region['maxCol']);
    }

    // ─── resize() wide-cell boundary repair + geometry guards ───

    public function testResizeWidthShrinkNeverStrandsAWideBaseAtTheEdge(): void
    {
        // 'ab漢cd' on a 10-wide row: 漢 occupies columns 2-3 (base + tail).
        $buf = new Buffer(10, 1);
        $buf->put(0, 0, new Cell(grapheme: 'a'));
        $buf->put(0, 1, new Cell(grapheme: 'b'));
        $han = new Cell(grapheme: '漢');
        $buf->put(0, 2, $han);
        $buf->put(0, 3, Cell::continuation($han));
        $buf->put(0, 4, new Cell(grapheme: 'c'));
        $buf->put(0, 5, new Cell(grapheme: 'd'));

        $narrow = $buf->resize(3, 1);

        // Column 2 was the wide base whose tail fell past the cut — erased,
        // not orphaned. The rendered line is 2 cells wide, not 3.
        $this->assertSame(' ', $narrow->cell(0, 2)->grapheme);
        $this->assertFalse($narrow->cell(0, 2)->continuation);
        $this->assertSame('a', $narrow->cell(0, 0)->grapheme);
        $this->assertSame('b', $narrow->cell(0, 1)->grapheme);

        // Sweep every possible width: no row may end on a head whose tail
        // was cut, and a continuation may never appear without its base.
        for ($w = 1; $w <= 10; $w++) {
            $sweep = $buf->resize($w, 1);
            for ($r = 0; $r < $sweep->rows; $r++) {
                for ($c = 0; $c < $sweep->cols; $c++) {
                    if ($sweep->cell($r, $c)->continuation) {
                        $this->assertFalse(
                            $sweep->cell($r, max(0, $c - 1))->continuation,
                            "width {$w}: continuation at {$c} has a non-base neighbour"
                        );
                    }
                    if ($c === $sweep->cols - 1 && !$sweep->cell($r, $c)->continuation) {
                        // A base in the LAST column must be single-width:
                        // its tail position does not exist.
                        $this->assertTrue(
                            Width::of($sweep->cell($r, $c)->grapheme) <= 1,
                            "width {$w}: wide base stranded at the edge"
                        );
                    }
                }
            }
        }
    }

    public function testWidePairFullyInsideTheCutSurvivesResize(): void
    {
        $buf = new Buffer(10, 1);
        $han = new Cell(grapheme: '漢');
        $buf->put(0, 2, $han);
        $buf->put(0, 3, Cell::continuation($han));

        $kept = $buf->resize(4, 1);

        $this->assertSame('漢', $kept->cell(0, 2)->grapheme);
        $this->assertTrue($kept->cell(0, 3)->continuation, 'intact pair at the boundary stays paired');
    }

    public function testZeroAndNegativeGeometryFailFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Buffer(0, 5);
    }

    public function testZeroRowsFailFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Buffer(80, -5);
    }

    public function testResizeToZeroGeometryFailsFast(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Buffer(10, 10))->resize(0, 10);
    }

    // ─── equals() (absorbed from CellGrid) ───

    public function testEqualsTrueForIdenticalGrids(): void
    {
        $a = new Buffer(5, 5);
        $a->put(2, 2, new Cell(grapheme: 'X'));

        $b = new Buffer(5, 5);
        $b->put(2, 2, new Cell(grapheme: 'X'));

        $this->assertTrue($a->equals($b));
    }

    public function testEqualsFalseOnDifferentDimensions(): void
    {
        $this->assertFalse((new Buffer(5, 5))->equals(new Buffer(10, 5)));
    }

    public function testEqualsFalseOnDifferentContent(): void
    {
        $a = new Buffer(5, 5);
        $a->put(1, 1, new Cell(grapheme: 'A'));

        $b = new Buffer(5, 5);
        $b->put(1, 1, new Cell(grapheme: 'B'));

        $this->assertFalse($a->equals($b));
    }

    public function testEqualsFalseOnEmptyGridVsPopulated(): void
    {
        $a = new Buffer(5, 5);
        $b = new Buffer(5, 5);
        $b->put(0, 0, new Cell(grapheme: 'X'));

        $this->assertFalse($a->equals($b));
    }

    public function testEqualsTrueForEmptyGrids(): void
    {
        $this->assertTrue((new Buffer(80, 24))->equals(new Buffer(80, 24)));
    }

    // ─── vterm-13: widenPairSpan (shared erase-widening rule) ──────────────

    private function withWide(Buffer $buf, int $col): void
    {
        $base = new Cell(grapheme: '漢');
        $buf->put(0, $col, $base);
        $buf->put(0, $col + 1, Cell::continuation($base));
    }

    public function testWidenPullsStartOverABaseWhenSpanStartsOnTail(): void
    {
        $buf = new Buffer(10, 1);
        $this->withWide($buf, 2); // base 2, tail 3
        $this->assertSame([2, 9], $buf->widenPairSpan(0, 3, 9));
    }

    public function testWidenExtendsEndOverAnOrphanTail(): void
    {
        $buf = new Buffer(10, 1);
        $this->withWide($buf, 6); // base 6, tail 7
        $this->assertSame([0, 7], $buf->widenPairSpan(0, 0, 6));
    }

    public function testWidenIsIdentityForAsciiAndFullSpans(): void
    {
        $buf = new Buffer(10, 1);
        $buf->put(0, 4, new Cell(grapheme: 'a'));
        $this->assertSame([2, 5], $buf->widenPairSpan(0, 2, 5));
        $wide = new Buffer(10, 1);
        $this->withWide($wide, 0);
        $this->assertSame([0, 9], $wide->widenPairSpan(0, 0, 9), 'full width needs nothing');
    }

    public function testWidenDoesNotExtendBeyondLastColumn(): void
    {
        $buf = new Buffer(10, 1);
        $buf->put(0, 9, new Cell(grapheme: 'a')); // base at last column, no tail possible
        $this->assertSame([8, 9], $buf->widenPairSpan(0, 8, 9));
    }

    public function testWidenPassesEmptySpanThrough(): void
    {
        $buf = new Buffer(10, 1);
        $this->assertSame([5, 4], $buf->widenPairSpan(0, 5, 4));
    }

    // ─── fillRect: the bulk erase arm (VT-PERF-003, sugar-vterm-STEP-30) ───

    /** @return list<string> the grid read back as grapheme rows */
    private function rowChars(Buffer $buf): array
    {
        $out = [];
        for ($r = 0; $r < $buf->rows; $r++) {
            $line = '';
            for ($c = 0; $c < $buf->cols; $c++) {
                $line .= $buf->cell($r, $c)->grapheme;
            }
            $out[] = $line;
        }
        return $out;
    }

    private function lettered(int $cols, int $rows): Buffer
    {
        $buf = new Buffer($cols, $rows);
        foreach (['a', 'b', 'c', 'd', 'e'] as $r => $ch) {
            if ($r >= $rows) {
                break;
            }
            for ($c = 0; $c < $cols; $c++) {
                $buf->put($r, $c, new Cell(grapheme: $ch));
            }
        }
        return $buf;
    }

    public function testFillRectBlanksTheClosedRectangleOnly(): void
    {
        $buf = $this->lettered(4, 5);

        $buf->fillRect(1, 3, 1, 2, Cell::empty());

        $this->assertSame(['aaaa', 'b  b', 'c  c', 'd  d', 'eeee'], $this->rowChars($buf));
    }

    public function testFillRectExtendsDirtyBoxOnceForTheWholeRect(): void
    {
        // The box is the union the per-cell walk produced — one extension
        // for the whole rectangle is the STEP-30 census (AllocationTest
        // counts the ops; this pins the resulting bounds).
        $buf = new Buffer(6, 4);
        $buf->fillRect(1, 2, 2, 5, Cell::empty());

        $dirty = $buf->dirtyRegion();
        $this->assertSame(1, $dirty['minRow']);
        $this->assertSame(2, $dirty['maxRow']);
        $this->assertSame(2, $dirty['minCol']);
        $this->assertSame(5, $dirty['maxCol']);
    }

    public function testFillRectMergesWithPriorWritesIntoOneBox(): void
    {
        $buf = new Buffer(6, 4);
        $buf->put(3, 0, new Cell(grapheme: 'x'));
        $buf->fillRect(0, 1, 2, 4, Cell::empty());

        $dirty = $buf->dirtyRegion();
        $this->assertSame(0, $dirty['minRow']);
        $this->assertSame(3, $dirty['maxRow']);
        $this->assertSame(0, $dirty['minCol']);
        $this->assertSame(4, $dirty['maxCol']);
    }

    public function testFillRectClampsToTheGridLikePut(): void
    {
        // put() ignores out-of-bounds coordinates silently; the rect arm
        // writes — and dirties — exactly its intersection with the grid.
        $buf = new Buffer(4, 3);
        $buf->put(0, 0, new Cell(grapheme: 'z'));
        $buf->fillRect(-2, 99, -5, 99, Cell::empty());

        $dirty = $buf->dirtyRegion();
        $this->assertSame(0, $dirty['minRow']);
        $this->assertSame(2, $dirty['maxRow']);
        $this->assertSame(0, $dirty['minCol']);
        $this->assertSame(3, $dirty['maxCol']);
        $this->assertSame(' ', $buf->cell(0, 0)->grapheme, 'the oversized rect covers the whole grid');

        $buf = new Buffer(4, 3);
        $buf->put(1, 0, new Cell(grapheme: 'k'));
        $buf->fillRect(1, 1, 2, 20, Cell::empty());

        $this->assertSame('k', $buf->cell(1, 0)->grapheme, 'slot left of the rect stays');
        $this->assertSame(3, $buf->dirtyRegion()['maxCol'], 'box maxes at the real last column, not the request');
    }

    public function testFillRectFullyOutOfBoundsOrInvertedLeavesGridAndSentinelsAlone(): void
    {
        $buf = new Buffer(4, 3);
        $buf->fillRect(5, 9, 0, 3, Cell::empty());   // below the grid
        $buf->fillRect(0, 2, 7, 9, Cell::empty());   // right of the grid
        $buf->fillRect(2, 1, 0, 3, Cell::empty());   // inverted rows
        $buf->fillRect(0, 0, 3, 2, Cell::empty());   // inverted cols

        $dirty = $buf->dirtyRegion();
        $this->assertSame(PHP_INT_MAX, $dirty['minRow']);
        $this->assertSame(-1, $dirty['maxRow']);
    }

    public function testFillRectSlotsShareTheGivenCellInstance(): void
    {
        // The bulk row write fills from one array of the same reference —
        // the identity proof behind "uniform blank is safe to bulk".
        $blank = new Cell(grapheme: '~');
        $buf = new Buffer(4, 3);
        $buf->fillRect(0, 2, 0, 3, $blank);

        foreach ($buf->each() as $slot) {
            $this->assertSame($blank, $slot['cell'], 'every filled slot is the passed instance');
        }
    }
}
