<?php

declare(strict_types=1);

namespace SugarCraft\Gallery\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Gallery\SparseWindow;

/**
 * The typed inclusive-window VO (P3-13b): admission coercion in new(),
 * the [start, start-1] empty shape the raw grid seams already speak, and
 * the shared pair law re-exposed through fromPair().
 */
final class SparseWindowTest extends TestCase
{
    public function testPlainWindowReportsItsInclusiveBounds(): void
    {
        $window = SparseWindow::new(3, 7);

        self::assertSame(3, $window->start());
        self::assertSame(7, $window->end());
        self::assertFalse($window->isEmpty());
        self::assertSame(5, $window->count());
        self::assertSame([3, 7], $window->toPair());
    }

    public function testNegativeStartIsClampedAtIngress(): void
    {
        $window = SparseWindow::new(-5, 4);

        self::assertSame(0, $window->start(), 'the sparse map has no negative indices');
        self::assertSame(4, $window->end());
        self::assertTrue($window->contains(0));
        self::assertFalse($window->contains(-1), 'a clamped start must not admit negative lookups');
    }

    public function testInvertedPairCollapsesToTheGridsEmptyShape(): void
    {
        // visibleRange() answers a zero-total grid with [0, -1]; an inverted
        // admission must keep that round-trip, not swap or reject it.
        $window = SparseWindow::new(6, 2);

        self::assertSame(6, $window->start());
        self::assertSame(5, $window->end());
        self::assertTrue($window->isEmpty());
        self::assertSame(0, $window->count());
        self::assertSame([6, 5], $window->toPair());
    }

    public function testFullyNegativePairStillCollapsesToAnEmptyWindow(): void
    {
        $window = SparseWindow::new(-9, -4);

        self::assertSame([0, -1], $window->toPair(), 'the canonical empty window');
        self::assertTrue($window->isEmpty());
    }

    public function testEmptyFactoryMirrorsVisibleRangeAnswer(): void
    {
        self::assertSame([0, -1], SparseWindow::empty()->toPair());
        self::assertSame([4, 3], SparseWindow::empty(4)->toPair());
    }

    public function testContainsWalksBothEdgesOfAnInvertedWindow(): void
    {
        $window = SparseWindow::new(4, 8);

        self::assertFalse($window->contains(3));
        self::assertTrue($window->contains(4), 'start is inclusive');
        self::assertTrue($window->contains(8), 'end is inclusive');
        self::assertFalse($window->contains(9));
    }

    public function testOverlapsIsInclusiveAndRejectsEmptySides(): void
    {
        $a = SparseWindow::new(0, 5);
        $b = SparseWindow::new(5, 9);
        $c = SparseWindow::new(6, 9);

        self::assertTrue($a->overlaps($b), 'touching at index 5 is an overlap');
        self::assertFalse($a->overlaps($c));
        self::assertFalse($a->overlaps(SparseWindow::empty(2)), 'an empty window shares no index');
        self::assertFalse(SparseWindow::empty()->overlaps($a));
    }

    public function testWidenGrowsBothSidesAndClampsStartAtZero(): void
    {
        $window = SparseWindow::new(2, 9);

        $wide = $window->widen(3);
        self::assertSame([0, 12], $wide->toPair(), 'start clamped at 0, end grew by the margin');

        $tight = $window->widen(-2);
        self::assertSame([4, 7], $tight->toPair(), 'a negative margin shrinks symmetrically');
    }

    public function testShrinkingPastInversionLandsInTheEmptyShape(): void
    {
        $window = SparseWindow::new(5, 6)->widen(-5);

        self::assertTrue($window->isEmpty());
        self::assertSame(0, $window->count());
    }

    public function testWidenOfEmptyWindowIsIdentity(): void
    {
        $empty = SparseWindow::empty();

        self::assertSame($empty, $empty->widen(10), 'widening nothing invents no range');
    }

    public function testFromPairParsesTheLegacyShapeAndNullSentinel(): void
    {
        self::assertNull(SparseWindow::fromPair(null));

        $window = SparseWindow::fromPair([2, 6]);
        self::assertInstanceOf(SparseWindow::class, $window);
        self::assertSame([2, 6], $window?->toPair());
    }

    public function testFromPairRefusesTheAssociativeShapePerThePairLaw(): void
    {
        // sugar-gallery-004: named keys used to fall through to null bounds
        // that silently lied; the typed door refuses them loudly instead.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('inclusive [int $start, int $end] pair');

        SparseWindow::fromPair(['start' => 0, 'end' => 5]);
    }

    public function testFromPairRefusesWrongArityAndNonIntBounds(): void
    {
        foreach ([[0], [0, 1, 2], ['0', '5'], [0.5, 2]] as $index => $bad) {
            try {
                SparseWindow::fromPair($bad, 'probe');
                self::fail(sprintf('shape %d was accepted by the pair law', $index));
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testWindowsAreIndependentValuesNotSharedState(): void
    {
        $window = SparseWindow::new(2, 8);
        $wider = $window->widen(2);

        self::assertSame([2, 8], $window->toPair(), 'widen must not mutate its receiver');
        self::assertNotSame($window, $wider);
    }

    public function testWidenSaturatesAtTheCeilingInsteadOfLeakingFloats(): void
    {
        // sugar-gallery-007: the finding's repro. A near-ceiling window
        // widened past PHP_INT_MAX used to compute a float end and blow the
        // int-typed door in new() with a TypeError.
        $ceiling = SparseWindow::new(0, PHP_INT_MAX - 1)->widen(2);

        self::assertSame([0, PHP_INT_MAX], $ceiling->toPair(), 'the end saturates, the start clamps at 0');

        $sentinelMargin = SparseWindow::new(5, 9)->widen(PHP_INT_MAX);
        self::assertSame([0, PHP_INT_MAX], $sentinelMargin->toPair(), 'a sentinel margin still lands in int bounds');

        $shrink = SparseWindow::new(0, 5)->widen(PHP_INT_MIN);
        self::assertTrue($shrink->isEmpty(), 'shrinking past everything leaves the empty shape, not a float');

        $normal = SparseWindow::new(2, 9)->widen(3);
        self::assertSame([0, 12], $normal->toPair(), 'ordinary margins keep the old arithmetic');
    }

    public function testWidenAnswersIdenticallyForTheVoAndRawPairWindowShapes(): void
    {
        // sugar-gallery-022: the window to widen may arrive as the VO or as
        // the legacy raw pair (coerced through fromPair, so the pair law
        // gates it); both spellings must land on the same window.
        $window = SparseWindow::new(2, 9);

        $fromVo = $window->widen(3, SparseWindow::new(4, 6));
        $fromPair = $window->widen(3, [4, 6]);
        self::assertSame([1, 9], $fromPair->toPair(), 'the explicit window, not the receiver, is what grew');
        self::assertSame($fromVo->toPair(), $fromPair->toPair(), 'VO and pair spell the same widening');

        self::assertSame([0, 12], $window->widen(3, [2, 9])->toPair(), 'the receiver stays the default window');

        self::assertTrue($window->widen(5, [0, -1])->isEmpty(), 'an empty pair widens to nothing, like the VO');
    }

    public function testWidenRefusesTheAssociativePairShapePerThePairLaw(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('SparseWindow::widen expects an inclusive [int $start, int $end] pair');

        SparseWindow::new(2, 9)->widen(3, ['start' => 0, 'end' => 5]);
    }
}
