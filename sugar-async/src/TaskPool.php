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
    /** @var int Concurrent cap. */
    private readonly int $limit;

    /** @var LoopInterface Loop the slot handouts ride. */
    private readonly LoopInterface $loop;

    /** @var int Tasks currently executing. */
    private int $running = 0;

    /** @var list<array{factory:callable,deferred:Deferred}> FIFO overflow. */
    private array $queue = [];

    private function __construct(int $limit, ?LoopInterface $loop)
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('TaskPool limit must be at least 1');
        }
        $this->limit = $limit;
        $this->loop = $loop ?? Loop::get();
    }

    public static function new(int $limit, ?LoopInterface $loop = null): self
    {
        return new self($limit, $loop);
    }

    /**
     * Queue a task factory for execution. The factory is invoked when a slot
     * frees (never earlier); its returned promise's settlement becomes the
     * returned promise's settlement — value, reason, and cancel pass-through.
     *
     * @param callable():PromiseInterface $task
     */
    public function submit(callable $task): PromiseInterface
    {
        $deferred = new Deferred(function () use (&$deferred): void {
            // A not-yet-started submission cancels by leaving the queue; a
            // started one abandons its future (the task keeps running and the
            // slot still frees when it settles). Rejection is the explicit
            // channel here to match the house AsyncOps::cancellable idiom:
            // react/promise v3 does NOT swallow a throwing canceller —
            // Promise::call() catches the Throwable and rejects the promise
            // with it (vendored Promise.php:299-301, the same conversion
            // ForkedTask's canceller comment cites) — but rejecting inline
            // keeps the settlement deterministic and lets the queue-removal
            // branch return normally. First-settle wins, so a late inner
            // result is ignored either way. By-ref self-binding: $deferred
            // is only assigned after this closure is built, so identity
            // matching rides the reference.
            foreach ($this->queue as $i => $entry) {
                if ($entry['deferred'] === $deferred) {
                    unset($this->queue[$i]);
                    $this->queue = array_values($this->queue);
                    $deferred->reject(new OperationCancelledException(
                        Timeouts::cancellationMessage('pool submission'),
                        label: 'pool submission',
                    ));
                    return;
                }
            }
            $deferred->reject(new OperationCancelledException(
                Timeouts::cancellationMessage('pool submission'),
                label: 'pool submission',
            ));
        });

        if ($this->running >= $this->limit) {
            $this->queue[] = ['factory' => $task, 'deferred' => $deferred];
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

    /**
     * Hand out free slots to the queue head, one tick at a time, while work
     * remains. Runs synchronously from the caller's stack on purpose — the
     * start() call inside still defers the FACTORY itself onto the loop, so
     * nothing executes re-entrant under a settle handler.
     */
    private function drain(): void
    {
        while ($this->queue !== [] && $this->running < $this->limit) {
            $entry = array_shift($this->queue);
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
