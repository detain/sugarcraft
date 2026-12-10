<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Git\App;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Git\Pane;
use SugarCraft\Git\PaneRing;

/**
 * The sugar-focus ring is the single traversal primitive for pane cycling
 * (P4-6a). These pins hold the three laws the enum used to hand-roll: the
 * declaration order IS the cycle order, the ring is built once, and Tab /
 * Shift-Tab walk it forward and back.
 */
final class PaneRingTest extends TestCase
{
    public function testTheRingOrderIsTheEnumDeclarationOrder(): void
    {
        $this->assertSame(
            ['status', 'branches', 'log'],
            PaneRing::ring()->ids(),
            'the ring must reproduce the legacy Status -> Branches -> Log cycle',
        );
    }

    public function testTheRingIsBuiltOnceAndMemoized(): void
    {
        $this->assertSame(PaneRing::ring(), PaneRing::ring(), 'no per-call rebuild');
    }

    public function testNextAndPreviousReproduceTheLegacyTables(): void
    {
        $forward = [Pane::Status->value => Pane::Branches, Pane::Branches->value => Pane::Log, Pane::Log->value => Pane::Status];
        $backward = [Pane::Status->value => Pane::Log, Pane::Branches->value => Pane::Status, Pane::Log->value => Pane::Branches];

        foreach (Pane::cases() as $pane) {
            $this->assertSame($forward[$pane->value], PaneRing::next($pane));
            $this->assertSame($backward[$pane->value], PaneRing::previous($pane));
        }
    }

    public function testForwardAndBackwardRoundTripEachPane(): void
    {
        foreach (Pane::cases() as $pane) {
            $this->assertSame($pane, PaneRing::previous(PaneRing::next($pane)));
            $this->assertSame($pane, PaneRing::next(PaneRing::previous($pane)));
        }
    }

    public function testTheEnumDelegatesToTheRing(): void
    {
        foreach (Pane::cases() as $pane) {
            $this->assertSame(PaneRing::next($pane), $pane->next());
            $this->assertSame(PaneRing::previous($pane), $pane->previous());
        }
    }

    public function testShiftTabWalksTheRingBackwards(): void
    {
        $app = App::start(new FixtureGit([], [], []));
        $this->assertSame(Pane::Status, $app->pane);

        foreach ([Pane::Log, Pane::Branches, Pane::Status] as $expected) {
            [$app] = $app->update(new KeyMsg(KeyType::Tab, shift: true));
            $this->assertSame($expected, $app->pane);
        }
    }

    public function testPlainTabStillCyclesForwards(): void
    {
        $app = App::start(new FixtureGit([], [], []));

        foreach ([Pane::Branches, Pane::Log, Pane::Status] as $expected) {
            [$app] = $app->update(new KeyMsg(KeyType::Tab));
            $this->assertSame($expected, $app->pane);
        }
    }
}
