<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Permissions\StopAtRefusal;

/** What it does to a turn and to a workflow run is in {@see \SugarCraft\Code\Tests\Host\WorkflowRunInTheSessionTest}. */
final class StopAtRefusalTest extends TestCase
{
    public function testItHoldsForTheTurnItWasSaidOfButNotForItsClosingStages(): void
    {
        [$turn, $other] = [CancellationSource::new(), CancellationSource::new()];
        StopAtRefusal::lift($turn);
        StopAtRefusal::resume($turn);
        self::assertFalse(StopAtRefusal::holds($turn));

        StopAtRefusal::begin($turn);
        self::assertSame([true, false, false], [StopAtRefusal::holds($turn), StopAtRefusal::holds($other), StopAtRefusal::holds(null)]);

        StopAtRefusal::lift(null);
        StopAtRefusal::lift($other);
        self::assertTrue(StopAtRefusal::holds($turn));
        self::assertFalse(StopAtRefusal::isLifted($turn));
        StopAtRefusal::lift($turn);
        self::assertSame([false, true, false], [StopAtRefusal::holds($turn), StopAtRefusal::isLifted($turn), StopAtRefusal::isLifted($other)]);
        StopAtRefusal::resume($turn);
        self::assertSame([true, false], [StopAtRefusal::holds($turn), StopAtRefusal::isLifted($turn)]);
    }
}
