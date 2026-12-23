<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge\Support;

use React\EventLoop\LoopInterface;
use React\EventLoop\Timer\Timer;
use React\EventLoop\TimerInterface;

/** A loop whose timers fire when a test says so. It has no streams and no signals. */
final class ManualLoop implements LoopInterface
{
    /** @var list<TimerInterface> */
    public array $timers = [];

    /** Lets every periodic timer that is armed now fire once. */
    public function tick(): void
    {
        foreach ($this->periodic() as $timer) {
            ($timer->getCallback())($timer);
        }
    }

    /** @return list<TimerInterface> */
    public function periodic(): array
    {
        return \array_values(\array_filter($this->timers, static fn (TimerInterface $timer): bool => $timer->isPeriodic()));
    }

    public function addTimer($interval, $callback)
    {
        return $this->timers[] = new Timer($interval, $callback, false);
    }

    public function addPeriodicTimer($interval, $callback)
    {
        return $this->timers[] = new Timer($interval, $callback, true);
    }

    public function cancelTimer(TimerInterface $timer)
    {
        $this->timers = \array_values(\array_filter($this->timers, static fn (TimerInterface $one): bool => $one !== $timer));
    }

    public function futureTick($listener)
    {
        throw new \LogicException('not needed');
    }

    public function addReadStream($stream, $listener)
    {
        throw new \LogicException('not needed');
    }

    public function addWriteStream($stream, $listener)
    {
        throw new \LogicException('not needed');
    }

    public function removeReadStream($stream)
    {
    }

    public function removeWriteStream($stream)
    {
    }

    public function addSignal($signal, $listener)
    {
        throw new \LogicException('not needed');
    }

    public function removeSignal($signal, $listener)
    {
    }

    public function run()
    {
    }

    public function stop()
    {
    }
}
