<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Support;

use React\EventLoop\LoopInterface;
use React\EventLoop\Timer\Timer as ReactTimer;
use React\EventLoop\TimerInterface;
use RuntimeException;

/**
 * A deterministic LoopInterface for unit tests: nothing fires unless the test
 * says so. Timers are recorded and run by runDue(now); stream watchers are
 * recorded and fired by fireReadable/fireWritable. The loop never spins.
 *
 * Timer objects are real react Timer instances, so the callbacks transport
 * code passes reach tests intact regardless of the library's timer shape.
 */
final class FakeEventLoop implements LoopInterface
{
    /** @var array<int, array{stream: resource, listener: callable}> */
    public array $readWatchers = [];

    /** @var array<int, array{stream: resource, listener: callable}> */
    public array $writeWatchers = [];

    /** @var list<array{seconds: float, timer: TimerInterface}> */
    public array $timers = [];

    /** @var array<int, TimerInterface> */
    public array $periodics = [];

    /** @var list<callable> */
    public array $ticks = [];

    public int $runCalls = 0;

    public int $stopCalls = 0;

    /** @var list<string> */
    public array $errors = [];

    public function addReadStream($stream, $listener): void
    {
        $this->readWatchers[(int) $stream] = ['stream' => $stream, 'listener' => $listener];
    }

    public function addWriteStream($stream, $listener): void
    {
        $this->writeWatchers[(int) $stream] = ['stream' => $stream, 'listener' => $listener];
    }

    public function removeReadStream($stream): void
    {
        unset($this->readWatchers[(int) $stream]);
    }

    public function removeWriteStream($stream): void
    {
        unset($this->writeWatchers[(int) $stream]);
    }

    public function addTimer($seconds, $callback): TimerInterface
    {
        $timer = $this->makeTimer((float) $seconds, false, $callback);
        $this->timers[] = ['seconds' => (float) $seconds, 'timer' => $timer];

        return $timer;
    }

    public function addPeriodicTimer($seconds, $callback): TimerInterface
    {
        $timer = $this->makeTimer((float) $seconds, true, $callback);
        $this->periodics[spl_object_id($timer)] = $timer;

        return $timer;
    }

    public function cancelTimer(TimerInterface $timer): void
    {
        unset($this->periodics[spl_object_id($timer)]);

        foreach ($this->timers as $key => $entry) {
            if ($entry['timer'] === $timer) {
                unset($this->timers[$key]);
            }
        }
    }

    public function futureTick($listener): void
    {
        $this->ticks[] = $listener;
    }

    public function addSignal($signal, $listener): void
    {
    }

    public function removeSignal($signal, $listener): void
    {
    }

    public function run(): void
    {
        $this->runCalls++;
    }

    public function stop(): void
    {
        $this->stopCalls++;
    }

    /** Fire every readable watcher's listener (tests control the bytes). */
    public function fireReadable(): void
    {
        foreach ($this->readWatchers as $entry) {
            ($entry['listener'])($entry['stream']);
        }
    }

    /** Fire every writable watcher's listener. */
    public function fireWritable(): void
    {
        foreach ($this->writeWatchers as $entry) {
            ($entry['listener'])($entry['stream']);
        }
    }

    /**
     * Run due one-shot timers in the order they were scheduled.
     *
     * @param  float  $now  test-clock time; timers scheduled at or before it fire
     */
    public function runDue(float $now): void
    {
        $batch = $this->timers;
        $this->timers = [];

        foreach ($batch as $entry) {
            if ($entry['seconds'] <= $now) {
                $this->invokeTimer($entry['timer']);
                continue;
            }

            $this->timers[] = $entry;
        }
    }

    /** Run every pending periodic timer exactly once. */
    public function runPeriodics(): void
    {
        foreach ($this->periodics as $timer) {
            $this->invokeTimer($timer);
        }
    }

    /** Flush queued futureTick listeners. */
    public function runTicks(): void
    {
        $batch = $this->ticks;
        $this->ticks = [];

        foreach ($batch as $listener) {
            $listener();
        }
    }

    /** @return list<float> intervals of pending one-shot timers, in schedule order */
    public function pendingTimerIntervals(): array
    {
        return array_values(array_map(static fn (array $entry): float => $entry['seconds'], $this->timers));
    }

    /** Assert-free helper: throws if a timer's callback cannot be reached. */
    private function invokeTimer(TimerInterface $timer): void
    {
        $callback = $this->timerCallback($timer);
        $callback($timer);
    }

    private function timerCallback(TimerInterface $timer): callable
    {
        if (method_exists($timer, 'getCallback')) {
            $callback = $timer->getCallback();

            if (is_callable($callback)) {
                return $callback;
            }
        }

        foreach (['callback', 'callable'] as $property) {
            try {
                $reflection = new \ReflectionProperty($timer, $property);
                $candidate = $reflection->getValue($timer);

                if (is_callable($candidate)) {
                    return $candidate;
                }
            } catch (RuntimeException) {
                // Try the next plausible name.
            }
        }

        throw new RuntimeException('FakeEventLoop cannot extract the callback from ' . get_class($timer));
    }

    private function makeTimer(float $seconds, bool $periodic, callable $callback): TimerInterface
    {
        return new ReactTimer($seconds, $callback, $periodic);
    }
}
