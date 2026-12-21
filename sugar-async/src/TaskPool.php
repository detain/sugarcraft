<?php

declare(strict_types=1);

namespace SugarCraft\Async;

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;


/**
 * A bounded-concurrency task pool: run at most `limit` closures at a time,
 * queue the overflow FIFO, and drain it whenever a slot frees.
 *
 * This is the async-side sibling of the process pool question the deleted
 * PromisePool once pretended to answer (722f3fc0b, ruling D5): a pool here
 * holds NO promises of its own — it holds SLOTS. Each submit() takes a task
 * FACTORY (a closure returning a PromiseInterface) so the work starts only
 * when a slot is actually free; the factory shape is what keeps a queued
 * flood from launching every task eagerly and counting later.
 *
 * The overflow queue is bounded as well: submit() refuses work past maxQueue
 * waiting tasks with an OverflowException instead of retaining a factory, a
 * Deferred and their closure chain for a flood nobody drains — the same "a
 * waiter nobody settles is retained forever" door Notifier closes on its
 * parked set. DEFAULT_MAX_QUEUE is the ceiling a pool takes when it sets
 * none; `maxQueue: null` opts out and puts the unbounded accumulator back on
 * the caller's head, with queued() as its only readout.
 *
 * Scheduling is callback-driven and timer-free: slots are handed out on the
 * loop's next tick (never on the caller's stack, so settle handlers observe a
 * consistent pool state), and the queue drains inside the settle callback of
 * a finishing task. Nothing here arms a wall-clock timer (E646 discipline —
 * the pool outlives no deadline it does not own; callers wrap submit() with
 * AsyncOps::withTimeout() when they need one).
 *
 * sugar-core cannot depend on sugar-async, so candy-core's Util\WorkerPool
 * (ruling D19) stays a separate animal; this pool is the in-process,
 * promise-native counterpart for single-loop applications.
 */
final class TaskPool
{
    /**
     * Ceiling on waiting submissions for a pool that sets none of its own —
     * the Notifier "cap when no cap was set" shape. It sits far above any
     * backlog a bounded pool lawfully keeps, and low enough that a producer
     * outrunning every slot is refused at the flood instead of after the
     * queue has grown past what memory can hold.
     */
    public const DEFAULT_MAX_QUEUE = 1024;

    /** @var int Concurrent cap. */
    private readonly int $limit;

    /** @var int|null Ceiling on queued submissions; null queues without bound. */
    private readonly ?int $maxQueue;

    /** @var LoopInterface Loop the slot handouts ride. */
    private readonly LoopInterface $loop;

    /** @var int Tasks currently executing. */
    private int $running = 0;

    /**
     * @var array<int,array{factory:callable,deferred:Deferred}> FIFO overflow,
     *      keyed by the ticket each submission is handed at submit() time. The
     *      keys are never renumbered: a removal is one unset, and the entries
     *      still waiting keep both their count and their order.
     */
    private array $queue = [];

    /** @var int Monotonic ticket source; a ticket is never reused. */
    private int $nextTicket = 0;

    private function __construct(int $limit, ?LoopInterface $loop, ?int $maxQueue)
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('TaskPool limit must be at least 1');
        }
        if ($maxQueue !== null && $maxQueue < 1) {
            throw new \InvalidArgumentException('TaskPool max queue must be at least 1 or null');
        }
        $this->limit = $limit;
        $this->maxQueue = $maxQueue;
        $this->loop = $loop ?? Loop::get();
    }

    /**
     * @param int|null $maxQueue Ceiling on submissions waiting for a slot;
     *        null queues an unlimited number of them and retains every factory
     *        a producer submits past the pool's ability to drain it
     */
    public static function new(int $limit, ?LoopInterface $loop = null, ?int $maxQueue = self::DEFAULT_MAX_QUEUE): self
    {
        return new self($limit, $loop, $maxQueue);
    }

    /**
     * Queue a task factory for execution. The factory is invoked when a slot
     * frees (never earlier); its returned promise's settlement becomes the
     * returned promise's settlement — value, reason, and cancel pass-through.
     *
     * @param callable():PromiseInterface $task
     * @throws \OverflowException when every slot is busy and the queue already
     *         holds maxQueue waiting submissions; the task is refused before
     *         anything is retained, so running()/queued() are unchanged
     */
    public function submit(callable $task): PromiseInterface
    {
        // Checked before the Deferred exists: a refused submission must not
        // strand a future nobody can settle, and must not run the factory
        // either — the cap is what stops a flood being retained, so the
        // refusal has to cost nothing. A submission that starts at once never
        // joins the queue and is never refused.
        if ($this->running >= $this->limit && $this->maxQueue !== null && count($this->queue) >= $this->maxQueue) {
            throw new \OverflowException(
                'TaskPool queues at most ' . $this->maxQueue . ' waiting tasks; free a slot or cancel a queued submission first',
            );
        }

        $ticket = $this->nextTicket++;
        $deferred = new Deferred(function () use ($ticket, &$deferred): void {
            // A not-yet-started submission cancels by leaving the queue; a
            // started one abandons its future (the task keeps running and the
            // slot still frees when it settles). The removal is a keyed unset:
            // O(1), and it leaves every surviving entry's ticket alone.
            // Re-indexing the whole list per removal is what made a bulk
            // cancel quadratic — ten cancellations against a queue of
            // hundreds rebuilt the queue ten times over. A started or
            // already-dispatched submission has no ticket left in the queue,
            // so the unset is a no-op here and only the rejection below runs.
            // Rejection is the explicit channel here to match the house
            // AsyncOps::cancellable idiom: react/promise v3 does NOT swallow a
            // throwing canceller — Promise::call() catches the Throwable and
            // rejects the promise with it (vendored Promise.php:299-301, the
            // same conversion ForkedTask's canceller comment cites) — but
            // rejecting inline keeps the settlement deterministic and lets the
            // queue-removal branch return normally. First-settle wins, so a
            // late inner result is ignored either way. By-ref self-binding:
            // $deferred is only assigned after this closure is built, so
            // identity matching rides the reference.
            unset($this->queue[$ticket]);
            $deferred->reject(new OperationCancelledException(
                Timeouts::cancellationMessage('pool submission'),
                label: 'pool submission',
            ));
        });

        if ($this->running >= $this->limit) {
            $this->queue[$ticket] = ['factory' => $task, 'deferred' => $deferred];
            return $deferred->promise();
        }
        $this->start($task, $deferred);
        return $deferred->promise();
    }

    /** Number of tasks currently executing. */
    public function running(): int
    {
        return $this->running;
    }

    /** Number of submissions waiting for a slot. */
    public function queued(): int
    {
        return count($this->queue);
    }

    public function limit(): int
    {
        return $this->limit;
    }

    /** Ceiling on waiting submissions; null when the queue is unbounded. */
    public function maxQueue(): ?int
    {
        return $this->maxQueue;
    }

    /**
     * Hand out free slots to the queue head, one tick at a time, while work
     * remains. Runs synchronously from the caller's stack on purpose — the
     * start() call inside still defers the FACTORY itself onto the loop, so
     * nothing executes re-entrant under a settle handler.
     */
    private function drain(): void
    {
        // array_key_first() reads the head without renumbering the rest, which
        // is exactly what array_shift() would have done to a keyed queue;
        // tickets are monotonic, so the first key is the longest-waiting entry.
        while (($ticket = array_key_first($this->queue)) !== null && $this->running < $this->limit) {
            $entry = $this->queue[$ticket];
            unset($this->queue[$ticket]);
            $this->start($entry['factory'], $entry['deferred']);
        }
    }

    /**
     * @param callable():PromiseInterface $factory
     */
    private function start(callable $factory, Deferred $deferred): void
    {
        $this->running++;
        $this->loop->futureTick(function () use ($factory, $deferred): void {
            try {
                $promise = $factory();
            } catch (\Throwable $e) {
                $this->finish();
                $deferred->reject($e);
                return;
            }
            if (!$promise instanceof PromiseInterface) {
                // One guard vocabulary across the package (mirrors the
                // AsyncOps retry-operation guard): a non-promise is refused
                // by name, not by an obscure member-access failure two
                // frames away. finish() runs first so the refused start
                // hands its slot straight back and the queue still drains.
                $this->finish();
                $deferred->reject(new \InvalidArgumentException('TaskPool task factory must return a promise; ' . get_debug_type($promise) . ' returned.'));
                return;
            }
            $promise->then(
                function (mixed $value) use ($deferred): void {
                    $this->finish();
                    $deferred->resolve($value);
                },
                function (\Throwable $reason) use ($deferred): void {
                    $this->finish();
                    $deferred->reject($reason);
                },
            );
        });
    }

    /** One slot came free: decrement, then refill the pool from the queue. */
    private function finish(): void
    {
        $this->running--;
        $this->drain();
    }
}
