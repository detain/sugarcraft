<?php

declare(strict_types=1);

namespace SugarCraft\Git\Tests;

use SugarCraft\Git\Pane;
use PHPUnit\Framework\TestCase;

final class PaneEnumTest extends TestCase
{
    public function testEnumValues(): void
    {
        $this->assertSame('status', Pane::Status->value);
        $this->assertSame('branches', Pane::Branches->value);
        $this->assertSame('log', Pane::Log->value);
    }

    public function testNextCyclesForward(): void
    {
        $this->assertSame(Pane::Branches, Pane::Status->next());
        $this->assertSame(Pane::Log, Pane::Branches->next());
        $this->assertSame(Pane::Status, Pane::Log->next());
    }

    public function testNextIsCyclic(): void
    {
        $p = Pane::Status;
        $p = $p->next()->next()->next();
        $this->assertSame(Pane::Status, $p);
    }

    public function testPreviousWalksTheSameCycleBackwards(): void
    {
        $this->assertSame(Pane::Log, Pane::Status->previous());
        $this->assertSame(Pane::Status, Pane::Branches->previous());
        $this->assertSame(Pane::Branches, Pane::Log->previous());

        $p = Pane::Status;
        $p = $p->previous()->previous()->previous();
        $this->assertSame(Pane::Status, $p, 'three backward hops return to the start');
    }

    public function testForwardAndBackwardInvertEachOther(): void
    {
        foreach (Pane::cases() as $pane) {
            $this->assertSame($pane, $pane->next()->previous());
            $this->assertSame($pane, $pane->previous()->next());
        }
    }
}
