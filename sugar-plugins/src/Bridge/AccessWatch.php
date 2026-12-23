<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

/**
 * Looks people up again while the sessions they have rights in are working.
 *
 * Nobody writes a message during a long turn, so nothing else would notice that the person
 * it runs for was removed. The timer runs only while a session works.
 *
 * MUTABLE ON PURPOSE: it follows which sessions work.
 */
final class AccessWatch
{
    /** Each lookup may start a program, and a full room must not start one per person at once. */
    private const AT_ONCE = 4;

    /** @var array<string, true> sessions that work */
    private array $busy = [];

    private ?TimerInterface $timer = null;

    /** @var array<string, \Closure(): PromiseInterface<mixed>> person → the check that waits for its turn */
    private array $waiting = [];

    /** @var array<string, true> people whose check runs */
    private array $running = [];

    /**
     * @param \Closure(string): array<string, \Closure(): PromiseInterface<mixed>> $checksFor
     *        person → check, for everybody with rights in a session. A check that finds its
     *        last answer still good does nothing.
     */
    public function __construct(
        private readonly LoopInterface $loop,
        private readonly float $everySeconds,
        private readonly \Closure $checksFor,
    ) {
    }

    public function isBusy(string $sessionId): bool
    {
        return isset($this->busy[$sessionId]);
    }

    public function busy(string $sessionId): void
    {
        $this->busy[$sessionId] = true;
        $this->timer ??= $this->loop->addPeriodicTimer($this->everySeconds, $this->check(...));
    }

    public function idle(string $sessionId): void
    {
        unset($this->busy[$sessionId]);
        if ($this->busy === []) {
            $this->stop();
        }
    }

    public function stop(): void
    {
        $this->busy = [];
        $this->waiting = [];
        if ($this->timer !== null) {
            $this->loop->cancelTimer($this->timer);
            $this->timer = null;
        }
    }

    private function check(): void
    {
        foreach (\array_keys($this->busy) as $sessionId) {
            $this->waiting += \array_diff_key(($this->checksFor)((string) $sessionId), $this->running);
        }
        $this->next();
    }

    private function next(): void
    {
        while ($this->waiting !== [] && \count($this->running) < self::AT_ONCE) {
            $person = \array_key_first($this->waiting);
            $check = $this->waiting[$person];
            unset($this->waiting[$person]);
            $this->running[$person] = true;
            $done = function () use ($person): void {
                unset($this->running[$person]);
                $this->next();
            };
            $check()->then($done, $done);
        }
    }
}
