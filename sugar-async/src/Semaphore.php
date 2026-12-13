<?php

declare(strict_types=1);

namespace SugarCraft\Async;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * A counting semaphore whose WAITERS ride the event loop — the "semaphore on
 * the loop" leg its sibling candy-core Util\Semaphore could never fill: that
 * one is a synchronous fork-budget counter (sugar-core must NOT depend on
 * sugar-async, ruling lineage D19), while this is the promise-native gate for
 * single-loop applications.
 *
 * The discipline that keeps it deterministic: a permit always transfers on
 * the NEXT TICK, never inside release()'s stack. Releasing therefore cannot
 * re-enter the releaser's own continuation, and a woken waiter observes the
 * same semaphore state whoever scheduled it. Waiting acquires queue FIFO; a
 * cancelled waiter leaves the queue without stealing anyone's permit, and a
 * release reserved for it re-queues (head-of-line integrity) rather than
 * skipping ahead. Nothing arms a wall-clock timer (E646): the semaphore
 * outlives no deadline it does not own — callers wrap acquire() with
 * AsyncOps::withTimeout() when they need one.
 */
final class Semaphore
{
    /** @var int Total permits. */
    private readonly int $permits;

    /** @var LoopInterface Loop the handouts ride. */
    private readonly LoopInterface $loop;

    /** @var int Permits currently in the hands of holders. */
    private int $held = 0;

    /** @var list<array{deferred:Deferred,label:?string}> FIFO waiters. */
    private array $waiters = [];

    private function __construct(int $permits, ?LoopInterface $loop)
    {
        if ($permits < 1) {
            throw new \InvalidArgumentException('Semaphore permits must be at least 1');
        }
        $this->permits = $permits;
        $this->loop = $loop ?? Loop::get();
    }

    public static function new(int $permits = 1, ?LoopInterface $loop = null): self
    {
        return new self($permits, $loop);
    }

    /**
     * Take a permit: resolves with null as soon as one is free. With capacity
     * left the resolution still lands on the next tick — the handout is never
     * on the caller's stack, so both paths behave identically.
     */
    public function acquire(?string $label = null): PromiseInterface
    {
        $deferred = new Deferred(function () use (&$deferred): void {
            // By-ref self-binding: the closure is built before $deferred is
            // assigned, so the reference is what makes identity matching work.
            $this->cancelWaiter($deferred);
        });
        $this->waiters[] = ['deferred' => $deferred, 'label' => $label];
        $this->dispatch();
        return $deferred->promise();
    }

    /**
     * Remove a still-queued waiter by Deferred identity and reject it with
     * the house cancellation shape. A waiter that already left the queue
     * (dispatched or separately cancelled) is a no-op — react/promise will
     * keep the settled outcome untouched.
     */
    private function cancelWaiter(Deferred $target): void
    {
        foreach ($this->waiters as $i => $waiter) {
            if ($waiter['deferred'] === $target) {
                $label = $waiter['label'];
                unset($this->waiters[$i]);
                $this->waiters = array_values($this->waiters);
                $target->reject(new OperationCancelledException(
                    Timeouts::cancellationMessage($label ?? 'semaphore permit'),
                    label: $label ?? 'semaphore permit',
                ));
                return;
            }
        }
    }

    /**
     * Take a permit only if one is free right now; consumes it when it does.
     */
    public function tryAcquire(): bool
    {
        if ($this->held >= $this->permits) {
            return false;
        }
        $this->held++;
        return true;
    }

    /**
     * Give a permit back. The count is guarded: releasing what was never held
     * is refused loudly instead of minting permits out of thin air.
     */
    public function release(): void
    {
        if ($this->held === 0) {
            throw new \LogicException('Semaphore released with no permit held');
        }
        $this->held--;
        $this->dispatch();
    }

    /**
     * acquire(), run $use (a factory returning a PromiseInterface), release on
     * either settle — the try/finally shape for gated work. The callback runs
     * only after the permit actually lands, so a rejected acquire never fires
     * side effects.
     *
     * @param callable():PromiseInterface $use
     */
    public function with(callable $use, ?string $label = null): PromiseInterface
    {
        return $this->acquire($label)->then(function () use ($use): PromiseInterface {
            // A factory that throws does so AFTER the permit landed; without
            // this guard the gate would leak a permit on that path — the
            // release-on-every-outcome promise in the docblock covers throws
            // too, so catch, release, and re-raise.
            try {
                $promise = $use();
            } catch (\Throwable $reason) {
                $this->release();
                throw $reason;
            }
            return $promise->then(
                function (mixed $value): mixed {
                    $this->release();
                    return $value;
                },
                function (\Throwable $reason): never {
                    $this->release();
                    throw $reason;
                },
            );
        });
    }

    /** Permits currently held. */
    public function held(): int
    {
        return $this->held;
    }

    /** Waiters queued behind the permit count. */
    public function waiting(): int
    {
        return count($this->waiters);
    }

    public function permits(): int
    {
        return $this->permits;
    }

    /**
     * Hand free permits to the queue head, one at a time, deferring each
     * resolution onto the loop. Capacity is reserved the moment the handout
     * is scheduled (held++ and the waiter leaves the queue together), so a
     * second dispatch cannot double-book the same permit.
     */
    private function dispatch(): void
    {
        while ($this->waiters !== [] && $this->held < $this->permits) {
            $waiter = array_shift($this->waiters);
            $this->held++;
            $deferred = $waiter['deferred'];
            $this->loop->futureTick(static function () use ($deferred): void {
                $deferred->resolve(null);
            });
        }
    }
}
