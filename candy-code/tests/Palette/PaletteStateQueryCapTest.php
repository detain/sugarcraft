<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Palette;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Palette\PaletteState;
use SugarCraft\QuickPick\Selection;

final class PaletteStateQueryCapTest extends TestCase
{
    public function testHugePasteIsCappedAndCaretClamped(): void
    {
        $s = PaletteState::root()->withQuery(str_repeat('é', 7200));
        self::assertSame(PaletteState::MAX_QUERY_LENGTH, mb_strlen($s->query, 'UTF-8'));
        self::assertSame(PaletteState::MAX_QUERY_LENGTH, $s->queryCursor);
        self::assertTrue($s->queryAtCap());
    }

    public function testShortQueryUntouched(): void
    {
        $s = PaletteState::root()->withQuery('model');
        self::assertSame('model', $s->query);
        self::assertFalse($s->queryAtCap());
    }

    /**
     * STEP-88 (finding candy-code-094): the selection cursor algebra now
     * rides sugar-quickpick's Selection VO. These pins exercise the Palette
     * state machine's delegators — wrap with sign, vacuous empty list, and
     * the accept-side clamp — and assert identity with the shared algebra so
     * the palette and the overlays move on one machine.
     */
    public function testMoveSelectedWrapsThroughTheSharedAlgebra(): void
    {
        $state = PaletteState::root()->withQuery('ab');

        $down = $state->moveSelected(1, 3);
        self::assertSame(1, $down->selectedIndex);
        $bottom = $down->moveSelected(1, 3);
        self::assertSame(2, $bottom->selectedIndex);
        $wrapDown = $bottom->moveSelected(1, 3);
        self::assertSame(0, $wrapDown->selectedIndex, 'walking off the bottom lands on top');
        $wrapUp = $state->moveSelected(-1, 3);
        self::assertSame(2, $wrapUp->selectedIndex, 'walking off the top lands on the bottom');

        $empty = $state->moveSelected(1, 0);
        self::assertSame(0, $empty->selectedIndex, 'a step over no rows is vacuous');

        self::assertSame('ab', $wrapDown->query, 'the cursor move keeps the query');
        self::assertSame($state->queryCursor, $wrapDown->queryCursor, 'and the caret');
        self::assertSame($state->mode, $wrapDown->mode, 'and the mode');

        $folded = Selection::at(0)->movedBy(1, 3)->movedBy(1, 3)->movedBy(-1, 3);
        self::assertSame(
            $folded->index,
            $state->moveSelected(1, 3)->moveSelected(1, 3)->moveSelected(-1, 3)->selectedIndex,
            'the VO fold and the state machine agree step for step',
        );
    }

    public function testClampedSelectedIndexBoundsTheCursorForPaintAndAccept(): void
    {
        self::assertSame(2, PaletteState::root()->withSelectedIndex(5)->clampedSelectedIndex(3), 'oversize clamps to the last row');
        self::assertSame(0, PaletteState::root()->withSelectedIndex(-2)->clampedSelectedIndex(3), 'a negative parks on the first');
        self::assertSame(1, PaletteState::root()->withSelectedIndex(1)->clampedSelectedIndex(3), 'in range passes through');
        self::assertSame(0, PaletteState::root()->withSelectedIndex(4)->clampedSelectedIndex(0), 'an empty list answers position zero');

        self::assertSame(
            Selection::at(5)->clampedInto(3)->index,
            PaletteState::root()->withSelectedIndex(5)->clampedSelectedIndex(3),
            'the clamp IS the shared algebra',
        );
    }
}
