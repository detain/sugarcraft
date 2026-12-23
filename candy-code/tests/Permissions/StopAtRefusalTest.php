<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Permissions\StopAtRefusal;

/** What it does to a turn and to a workflow run is in {@see \SugarCraft\Code\Tests\Host\WorkflowRunInTheSessionTest}. */
final class StopAtRefusalTest extends TestCase
{
    public function testItHoldsForTheTurnItWasSaidOfUntilItIsEnded(): void
    {
        [$turn, $other] = [CancellationSource::new(), CancellationSource::new()];
        StopAtRefusal::end($turn);
        self::assertFalse(StopAtRefusal::holds($turn));

        StopAtRefusal::begin($turn);
        self::assertSame([true, false, false], [StopAtRefusal::holds($turn), StopAtRefusal::holds($other), StopAtRefusal::holds(null)]);

        StopAtRefusal::end(null);
        StopAtRefusal::end($other);
        self::assertTrue(StopAtRefusal::holds($turn));
        StopAtRefusal::end($turn);
        self::assertFalse(StopAtRefusal::holds($turn));
    }
}
