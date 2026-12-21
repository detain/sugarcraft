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
 *
 * The queue itself is bounded: acquire() refuses a waiter that would PARK
 * past maxWaiters with an OverflowException, because a burst against a
 * saturated gate otherwise retains every Deferred behind it for the life of
 * the gate — the same door Notifier closes on its parked set. A waiter that
 * finds a permit free never joins the queue and is never refused.
 * DEFAULT_MAX_WAITERS is the ceiling a gate takes when it sets none;
 * `maxWaiters: null` opts out and takes the unbounded accumulator, whose only
 * readout is waiting().
 */
final class Semaphore
{
    /**
     * Ceiling on parked waiters for a gate that sets none of its own — the
     * Notifier "cap when no cap was set" shape. It sits far above the queue a
     * gate with real holders and real releases keeps, and low enough that a
     * producer who never lets a permit go is refused at the burst instead of
     * after the waiter list has grown without bound.
     */
    public const DEFAULT_MAX_WAITERS = 1024;

    /** @var int Total permits. */
    private readonly int $permits;

    /** @var int|null Ceiling on parked waiters; null queues without bound. */
    private readonly ?int $maxWaiters;

    /** @var LoopInterface Loop the handouts ride. */
    private readonly LoopInterface $loop;

    /** @var int Permits currently in the hands of holders. */
    private int $held = 0;

    /**
     * @var array<int,array{deferred:Deferred,label:?string}> FIFO waiters,
     *      keyed by the ticket each acquire() is handed. The keys are never
     *      renumbered: a cancelled waiter is one unset, and the waiters behind
     *      it keep both their count and their order.
     */
    private array $waiters = [];

    /** @var int Monotonic ticket source; a ticket is never reused. */
    private int $nextTicket = 0;

    /**
     * @var array<int,array{deferred:Deferred,label:?string}> Permits dispatch()
     *      has reserved (held++, waiter left the queue) whose deferred
     *      resolution has not run yet, keyed by Deferred object id. The ledger
     *      is the handoff window made visible: exactly one door — the tick or
     *      the canceller — ever consumes a slot, so its permit is returned at
     *      most once.
     */
    private array $handouts = [];

    private function __construct(int $permits, ?LoopInterface $loop, ?int $maxWaiters)
    {
        if ($permits < 1) {
            throw new \InvalidArgumentException('Semaphore permits must be at least 1');
        }
        if ($maxWaiters !== null && $maxWaiters < 1) {
            throw new \InvalidArgumentException('Semaphore max waiters must be at least 1 or null');
        }
        $this->permits = $permits;
        $this->maxWaiters = $maxWaiters;
        $this->loop = $loop ?? Loop::get();
    }

    /**
     * @param int|null $maxWaiters Ceiling on waiters parked behind the permits;
     *        null parks an unlimited number of them and retains every waiter a
     *        saturated gate never reaches
     */
    public static function new(int $permits = 1, ?LoopInterface $loop = null, ?int $maxWaiters = self::DEFAULT_MAX_WAITERS): self
    {
        return new self($permits, $loop, $maxWaiters);
    }

    /**
     * Take a permit: resolves with null as soon as one is free. With capacity
     * left the resolution still lands on the next tick — the handout is never
     * on the caller's stack, so both paths behave identically.
     *
     * @throws \OverflowException when the gate is saturated AND maxWaiters
     *         waiters are already parked; nothing is retained for a refused
     *         acquire, so held()/waiting() are unchanged
     */
    public function acquire(?string $label = null): PromiseInterface
    {
        // Only a waiter that would PARK costs a slot: with a permit free,
        // dispatch() below hands this one out on the next tick and the queue
        // never grows (the invariant every mutation site keeps — a non-empty
        // queue means no free permit). Checked before the Deferred exists, so
        // a refusal strands no future and retains nothing.
        if ($this->held >= $this->permits && $this->maxWaiters !== null && count($this->waiters) >= $this->maxWaiters) {
            throw new \OverflowException(
                'Semaphore queues at most ' . $this->maxWaiters . ' waiters; release a permit or cancel a waiter first',
            );
        }

        $ticket = $this->nextTicket++;
        $deferred = new Deferred(function () use ($ticket, &$deferred): void {
            // By-ref self-binding: the closure is built before $deferred is
            // assigned, so the reference is what makes the rejection below
            // reach the right future. The ticket is captured by value and is
            // never reused, which is what lets cancelWaiter find its queue
            // entry with one isset() instead of a scan.
            $this->cancelWaiter($ticket, $deferred);
        });
        $this->waiters[$ticket] = ['deferred' => $deferred, 'label' => $label];
        $this->dispatch();
        return $deferred->promise();
    }

    /**
     * Remove a waiter by its ticket and reject it with the house cancellation
     * shape. A still-queued waiter leaves the queue with a single keyed unset
     * — no re-index, so cancelling ten waiters out of hundreds rebuilds
     * nothing. A waiter already dispatched but not yet resolved — inside the
     * handoff window between dispatch()'s reservation and the futureTick that
     * settles it — consumes its ledger slot here, which is what keeps the
     * late tick from returning the reserved permit a second time, and gives
     * that permit back and re-offers it. A waiter that already settled (or
     * was separately cancelled) is a no-op — react/promise will keep the
     * settled outcome untouched.
     */
    private function cancelWaiter(int $ticket, Deferred $target): void
    {
        if (isset($this->waiters[$ticket])) {
            $label = $this->waiters[$ticket]['label'];
            unset($this->waiters[$ticket]);
            $this->rejectCancelled($target, $label);
            return;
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
     * side effects. A saturated gate with a full waiter queue refuses the same
     * way acquire() does: OverflowException on the caller's stack, with no
     * permit taken and $use never called.
     *
     * @param callable():PromiseInterface $use
     * @throws \OverflowException propagated from acquire() when the waiter
     *         queue is already at maxWaiters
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

    /** Ceiling on parked waiters; null when the queue is unbounded. */
    public function maxWaiters(): ?int
    {
        return $this->maxWaiters;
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
        // array_key_first() reads the head without renumbering the waiters
        // behind it, which is what array_shift() would have done; tickets are
        // monotonic, so the first key is the longest-waiting waiter.
        while (($ticket = array_key_first($this->waiters)) !== null && $this->held < $this->permits) {
            $waiter = $this->waiters[$ticket];
            unset($this->waiters[$ticket]);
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
