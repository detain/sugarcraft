<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\QuickPick\Selection;

/**
 * Pins for the shared selection-cursor algebra (candy-code-094,
 * tui__UPSTREAM review item 3): wrap-move, clamp-into-range, and the
 * tail-preserving filter-text clip, extracted from candy-code's overlay
 * and palette cursors so every host drives one machine.
 */
final class SelectionTest extends TestCase
{
    public function testAtCarriesTheIndexUntouched(): void
    {
        self::assertSame(7, Selection::at(7)->index);
        self::assertSame(0, Selection::at(0)->index);
        self::assertSame(-3, Selection::at(-3)->index, 'a bare position is stored as given; ranges are the ops that care');
    }

    public function testMovedByStepsInsideTheRange(): void
    {
        self::assertSame(1, Selection::at(0)->movedBy(1, 3)->index);
        self::assertSame(1, Selection::at(2)->movedBy(-1, 3)->index);
        self::assertSame(0, Selection::at(0)->movedBy(0, 3)->index);
    }

    public function testMovedByWrapsAtBothEdges(): void
    {
        self::assertSame(0, Selection::at(2)->movedBy(1, 3)->index, 'walking off the bottom lands on top');
        self::assertSame(2, Selection::at(0)->movedBy(-1, 3)->index, 'walking off the top lands on the bottom');
        self::assertSame(0, Selection::at(0)->movedBy(3, 3)->index, 'a whole-lap lands where it started');
        self::assertSame(2, Selection::at(0)->movedBy(-4, 3)->index, 'the wrap survives deltas past one lap in either direction');
    }

    public function testMovedByIsVacuousWithoutRows(): void
    {
        self::assertSame(4, Selection::at(4)->movedBy(1, 0)->index, 'no rows: the cursor parks where it was');
        self::assertSame(4, Selection::at(4)->movedBy(-1, 0)->index);
        self::assertSame(4, Selection::at(4)->movedBy(1, -2)->index, 'a negative count is not a list either');
    }

    public function testMovedByOnASingleRowStays(): void
    {
        self::assertSame(0, Selection::at(0)->movedBy(1, 1)->index);
        self::assertSame(0, Selection::at(0)->movedBy(-7, 1)->index);
    }

    public function testMovedByNormalisesANegativeStart(): void
    {
        // Defensive: hosts keep their cursor in range by construction, but the
        // algebra must not emit a negative landing on the next step either.
        self::assertSame(2, Selection::at(-1)->movedBy(0, 3)->index);
    }

    public function testClampedIntoRangePassesThrough(): void
    {
        self::assertSame(1, Selection::at(1)->clampedInto(3)->index);
    }

    public function testClampedIntoPullsOversizeAndNegativeInside(): void
    {
        self::assertSame(2, Selection::at(9)->clampedInto(3)->index, 'a stale row from a longer list lands on the last');
        self::assertSame(0, Selection::at(-4)->clampedInto(3)->index, 'a negative cursor lands on the first');
    }

    public function testClampedIntoWithoutRowsAnswersZero(): void
    {
        self::assertSame(0, Selection::at(5)->clampedInto(0)->index, 'no rows means position zero and nothing else');
        self::assertSame(0, Selection::at(5)->clampedInto(-1)->index);
    }

    public function testFilterTailPassesThroughWhenItFits(): void
    {
        self::assertSame('abc▏', Selection::filterTail('abc▏', 4), 'a string inside the budget is byte-identical');
        self::assertSame('', Selection::filterTail('', 4));
    }

    public function testFilterTailKeepsTheTailWithEllipsis(): void
    {
        // The point of the op: typing happens at the END, so the kept piece
        // is the suffix and the ellipsis marks what scrolled off the left.
        self::assertSame('…cdef▏', Selection::filterTail('abcdef▏', 6));
        self::assertSame('…def▏', Selection::filterTail('abcdef▏', 5));
        self::assertSame('…▏', Selection::filterTail('abcdef▏', 2));
    }

    public function testFilterTailAnswersEllipsisWhenNothingKeeps(): void
    {
        self::assertSame('…', Selection::filterTail('abcdef▏', 1), 'one cell is the ellipsis alone');
        self::assertSame('…', Selection::filterTail('abcdef▏', 0));
        self::assertSame('…', Selection::filterTail('abcdef▏', -5));
    }

    public function testFilterTailDropsLeadingSpacesBeforeKeeping(): void
    {
        self::assertSame('…yz', Selection::filterTail('    xyz', 3), 'indent is not what the user is typing — it may go first');
    }

    public function testFilterTailCountsDisplayCellsNotCodepoints(): void
    {
        // 'é' is one cell; a CJK char is two. The budget is cells, so a wide
        // char costs the walk two per column it occupies.
        self::assertSame('é▏', Selection::filterTail('é▏', 2));
        self::assertSame('…é▏', Selection::filterTail('ééé▏', 3), 'ellipsis plus one accent keeps three cells exactly');
        self::assertSame('…字', Selection::filterTail('ab字', 3), 'the wide tail keeps whole characters, never half');
    }
}
