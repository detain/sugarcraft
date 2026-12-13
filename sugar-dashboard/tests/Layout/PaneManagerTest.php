<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Layout;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Layout\PaneManager;

final class PaneManagerTest extends TestCase
{
    private function threePanes(): PaneManager
    {
        return PaneManager::new()->withPanes(['a', 'b', 'c']);
    }

    public function testAFreshManagerHoldsNoPanesAndStaysInertWhenStepped(): void
    {
        $manager = PaneManager::new();

        self::assertSame([], $manager->panes());
        self::assertNull($manager->focused());
        self::assertSame($manager, $manager->focusNext());
        self::assertSame($manager, $manager->focusPrevious());
    }

    public function testRegistrationOrderDrivesTheRingAndTheFirstVisiblePaneTakesFocus(): void
    {
        $manager = $this->threePanes();

        self::assertSame(['a', 'b', 'c'], $manager->panes());
        self::assertSame(['a', 'b', 'c'], $manager->visiblePanes());
        self::assertSame('a', $manager->focused());
        self::assertTrue($manager->isFocused('a'));
        self::assertFalse($manager->isFocused('b'));
    }

    public function testTheFocusCycleWrapsInBothDirections(): void
    {
        $manager = $this->threePanes();

        self::assertSame('b', $manager->focusNext()->focused());
        self::assertSame('c', $manager->focusNext()->focusNext()->focused());
        self::assertSame('a', $manager->focusNext()->focusNext()->focusNext()->focused());
        self::assertSame('c', $manager->focusPrevious()->focused());
        self::assertSame('b', $manager->focusPrevious()->focusPrevious()->focused());
    }

    public function testTheCycleSkipsHiddenPanesInBothDirections(): void
    {
        $manager = $this->threePanes()->hide('b');

        self::assertSame(['a', 'c'], $manager->visiblePanes());
        self::assertSame(['b'], $manager->hidden());
        self::assertSame('c', $manager->focusNext()->focused());
        self::assertSame('c', $manager->focusPrevious()->focused());
        self::assertSame('a', $manager->focusNext()->focusNext()->focused());
    }

    public function testHidingTheFocusedPaneSurrendersFocusToTheNextVisibleNeighbour(): void
    {
        $manager = $this->threePanes()->withFocused('b')->hide('b');

        self::assertSame('c', $manager->focused());

        $emptied = $manager->withFocused('c')->hide('c')->hide('a');

        self::assertNull($emptied->focused());
        self::assertSame([], $emptied->visiblePanes());
    }

    public function testHidingOnlySurrendersFocusWhenNothingElseIsVisible(): void
    {
        $manager = $this->threePanes()->withFocused('a')->hide('b')->hide('c');

        self::assertSame('a', $manager->focused());
    }

    public function testShowingADisplacedPaneCannotReclaimFocusItNeverSurrendered(): void
    {
        $manager = $this->threePanes()->hide('a')->show('a');

        self::assertSame('b', $manager->focused());
        self::assertSame(['a', 'b', 'c'], $manager->visiblePanes());
    }

    public function testShowRefocusesOnlyWhileTheRingIsUnclaimed(): void
    {
        $emptied = $this->threePanes()->withFocused('a')->hide('a')->hide('b')->hide('c');

        self::assertNull($emptied->focused());
        self::assertSame('c', $emptied->show('c')->focused());
    }

    public function testToggleFlipsVisibilityEitherWay(): void
    {
        $manager = $this->threePanes();

        self::assertSame(['b'], $manager->toggle('b')->hidden());
        self::assertSame([], $manager->toggle('b')->toggle('b')->hidden());
    }

    public function testWithHiddenReplacesTheSetAndRefocusesAWanderedRing(): void
    {
        $manager = $this->threePanes()->withHidden(['a', 'b', 'b']);

        self::assertSame(['a', 'b'], $manager->hidden());
        self::assertSame('c', $manager->focused());
        self::assertSame(['c'], $manager->visiblePanes());
    }

    public function testUnknownNamesAreRefusedLoudly(): void
    {
        $manager = $this->threePanes();

        foreach (
            [
                static fn(): PaneManager => $manager->withFocused('z'),
                static fn(): PaneManager => $manager->hide('z'),
                static fn(): PaneManager => $manager->show('z'),
                static fn(): PaneManager => $manager->toggle('z'),
                static fn(): PaneManager => $manager->withHidden(['z']),
                static fn(): PaneManager => $manager->withSizeRatio('z', 2.0),
                static fn(): float => $manager->sizeRatio('z'),
                static fn(): bool => $manager->isHidden('z'),
                static fn(): PaneManager => PaneManager::new()->withPane(''),
            ] as $nudge
        ) {
            $threw = false;

            try {
                $nudge();
            } catch (InvalidArgumentException) {
                $threw = true;
            }

            self::assertTrue($threw, 'A name outside the roster must be refused.');
        }
    }

    public function testFocusMayNotRestOnAHiddenPane(): void
    {
        $manager = $this->threePanes()->hide('b');

        $this->expectException(InvalidArgumentException::class);
        $manager->withFocused('b');
    }

    public function testFocusCanBeClearedAndSetToAnyVisiblePane(): void
    {
        $manager = $this->threePanes();

        self::assertNull($manager->withFocused(null)->focused());
        self::assertSame('c', $manager->withFocused('c')->focused());
        self::assertSame('b', $manager->withFocused(null)->withFocused('b')->focused());
    }

    public function testSizeRatiosDefaultToOneAndStickPerPane(): void
    {
        $manager = $this->threePanes()->withSizeRatio('b', 2.5);

        self::assertSame(PaneManager::DEFAULT_RATIO, $manager->sizeRatio('a'));
        self::assertSame(2.5, $manager->sizeRatio('b'));
        self::assertSame(PaneManager::DEFAULT_RATIO, $manager->sizeRatio('c'));
    }

    public function testNonPositiveRatiosAreRefused(): void
    {
        $manager = $this->threePanes();

        foreach ([0.0, -1.5] as $ratio) {
            $threw = false;

            try {
                $manager->withSizeRatio('a', $ratio);
            } catch (InvalidArgumentException) {
                $threw = true;
            }

            self::assertTrue($threw, "Ratio {$ratio} must be refused.");
        }
    }

    public function testEveryNudgeReturnsANewObjectAndLeavesTheOriginalAlone(): void
    {
        $original = $this->threePanes()->withFocused('b')->withSizeRatio('b', 3.0);

        $original->hide('b');
        $original->withSizeRatio('b', 9.0);
        $original->focusNext();
        $original->withFocused('c');

        self::assertSame(['a', 'b', 'c'], $original->visiblePanes());
        self::assertSame('b', $original->focused());
        self::assertSame(3.0, $original->sizeRatio('b'));
    }

    public function testALoneVisiblePaneKeepsTheFocusAndCostsNoNewObject(): void
    {
        $manager = $this->threePanes()->hide('b')->hide('c')->withFocused('a');

        self::assertSame($manager, $manager->focusNext());
        self::assertSame($manager, $manager->focusPrevious());
    }

    public function testReRegisteringAKnownPaneIsANoOp(): void
    {
        $manager = $this->threePanes();

        self::assertSame($manager, $manager->withPane('b'));
        self::assertSame(['a', 'b', 'c'], $manager->panes());
    }
}
