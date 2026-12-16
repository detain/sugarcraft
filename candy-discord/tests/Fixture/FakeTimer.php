<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Fixture;

use React\EventLoop\TimerInterface;

/**
 * The handle FakeLoop hands back for a captured one-shot timer. React's
 * TimerInterface is untyped in 1.x, so the return types here only narrow —
 * they never widen the contract the client code sees.
 */
final class FakeTimer implements TimerInterface
{
    public function __construct(
        private readonly float $interval,
        private readonly mixed $callback,
    ) {}

    public function getInterval()
    {
        return $this->interval;
    }

    public function getCallback()
    {
        return $this->callback;
    }

    public function isPeriodic()
    {
        return false;
    }
}
