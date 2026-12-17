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
 * skipping ahead. A waiter cancelled inside the handoff window — after
 * dispatch() reserved its permit, before the tick resolved it — rejects
 * and returns that reservation exactly once, so the window cannot burn
 * capacity or inflate it. Nothing arms a wall-clock timer (E646): the semaphore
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

    /**
     * @var array<int,array{deferred:Deferred,label:?string}> Permits dispatch()
     *      has reserved (held++, waiter left the queue) whose deferred
     *      resolution has not run yet, keyed by Deferred object id. The ledger
     *      is the handoff window made visible: exactly one door — the tick or
     *      the canceller — ever consumes a slot, so its permit is returned at
     *      most once.
     */
    private array $handouts = [];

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
     * Remove a waiter by Deferred identity and reject it with the house
     * cancellation shape. A still-queued waiter simply leaves the queue. A
     * waiter already dispatched but not yet resolved — inside the handoff
     * window between dispatch()'s reservation and the futureTick that
     * settles it — consumes its ledger slot here, which is what keeps the
     * late tick from returning the reserved permit a second time, and gives
     * that permit back and re-offers it. A waiter that already settled (or
     * was separately cancelled) is a no-op — react/promise will keep the
     * settled outcome untouched.
     */
    private function cancelWaiter(Deferred $target): void
    {
        foreach ($this->waiters as $i => $waiter) {
            if ($waiter['deferred'] === $target) {
                $label = $waiter['label'];
                unset($this->waiters[$i]);
                $this->waiters = array_values($this->waiters);
                $this->rejectCancelled($target, $label);
                return;
            }
        }

        $id = spl_object_id($target);
        if (!isset($this->handouts[$id])) {
            return;
        }
        $label = $this->handouts[$id]['label'];
        unset($this->handouts[$id]);
        $this->rejectCancelled($target, $label);
        // The reserved permit never reached a holder: return it here — the
        // one and only return site for a cancelled handoff — and re-offer it
        // through the normal next-tick discipline.
        $this->held--;
        $this->dispatch();
    }

    private function rejectCancelled(Deferred $target, ?string $label): void
    {
        $target->reject(new OperationCancelledException(
            Timeouts::cancellationMessage($label ?? 'semaphore permit'),
            label: $label ?? 'semaphore permit',
        ));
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
     * second dispatch cannot double-book the same permit. The reservation is
     * recorded in the ledger so a cancellation landing inside the handoff
     * window can find it; the tick consumes its ledger slot as it settles,
     * leaving the canceller and the tick exactly one door each onto the
     * permit.
     */
    private function dispatch(): void
    {
        while ($this->waiters !== [] && $this->held < $this->permits) {
            $waiter = array_shift($this->waiters);
            $this->held++;
            $deferred = $waiter['deferred'];
            $id = spl_object_id($deferred);
            $this->handouts[$id] = ['deferred' => $deferred, 'label' => $waiter['label']];
            // The closure keeps $deferred alive until it runs, so its object
            // id cannot be recycled onto a fresh handout before this unset.
            $this->loop->futureTick(function () use ($deferred, $id): void {
                unset($this->handouts[$id]);
                $deferred->resolve(null);
            });
        }
    }
}
