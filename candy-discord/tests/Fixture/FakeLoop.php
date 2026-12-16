<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Fixture;

use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/**
 * A scripted loop for the backoff pins (candy-discord-002): everything but
 * one-shot addTimer() forwards to a real inner loop, so the WebSocket
 * handshake still rides real sockets, while every armed timer is captured
 * and fires only when the test says so. Without this the ≤30 s reconnect
 * window is wall-clock luck; with it, "a stale timer must not double-connect
 * across stop→start" is a deterministic assertion.
 */
final class FakeLoop implements LoopInterface
{
    /** @var array<int, array{callback: callable, cancelled: bool}> keyed by spl_object_id of the FakeTimer */
    private array $armed = [];

    public function __construct(private readonly LoopInterface $inner) {}

    /** Live (uncancelled) captured timers. */
    public function pending(): int
    {
        return \count(\array_filter($this->armed, static fn (array $entry): bool => !$entry['cancelled']));
    }

    /**
     * Fire every live captured timer once. Timers a callback re-arms during
     * the sweep (the heartbeat chain) wait for the next call.
     */
    public function firePending(): void
    {
        $due = $this->armed;
        $this->armed = [];
        foreach ($due as $entry) {
            if (!$entry['cancelled']) {
                ($entry['callback'])();
            }
        }
    }

    public function addTimer($interval, $callback): TimerInterface
    {
        $timer = new FakeTimer((float) $interval, $callback);
        $this->armed[\spl_object_id($timer)] = ['callback' => $callback, 'cancelled' => false];

        return $timer;
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        $id = \spl_object_id($timer);
        if (isset($this->armed[$id])) {
            $this->armed[$id]['cancelled'] = true;

            return;
        }
        $this->inner->cancelTimer($timer);
    }

    public function addPeriodicTimer($interval, $callback): TimerInterface
    {
        return $this->inner->addPeriodicTimer($interval, $callback);
    }

    public function futureTick($listener): void
    {
        $this->inner->futureTick($listener);
    }

    public function addReadStream($stream, $listener): void
    {
        $this->inner->addReadStream($stream, $listener);
    }

    public function addWriteStream($stream, $listener): void
    {
        $this->inner->addWriteStream($stream, $listener);
    }

    public function removeReadStream($stream): void
    {
        $this->inner->removeReadStream($stream);
    }

    public function removeWriteStream($stream): void
    {
        $this->inner->removeWriteStream($stream);
    }

    public function addSignal($signal, $listener): void
    {
        $this->inner->addSignal($signal, $listener);
    }

    public function removeSignal($signal, $listener): void
    {
        $this->inner->removeSignal($signal, $listener);
    }

    public function run(): void
    {
        $this->inner->run();
    }

    public function stop(): void
    {
        $this->inner->stop();
    }
}
