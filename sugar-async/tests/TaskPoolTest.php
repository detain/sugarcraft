<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use SugarCraft\Async\Await;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\TaskPool;
use PHPUnit\Framework\TestCase;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * TaskPool: bounded-concurrency submission with a FIFO overflow queue.
 *
 * Every pin drives a private StreamSelectLoop and pre-made Deferred
 * placeholders, so nothing here arms a timer or reads wall-clock time:
 * a slot frees only when the test settles the placeholder by hand.
 */
final class TaskPoolTest extends TestCase
{
    public function testLimitBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TaskPool limit must be at least 1');
        TaskPool::new(0);
    }

    public function testWorkBeyondTheCapQueuesInsteadOfStarting(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(2, $loop);

        $first = new Deferred();
        $second = new Deferred();
        $thirdRan = false;

        $p1 = $pool->submit(static fn () => $first->promise());
        $p2 = $pool->submit(static fn () => $second->promise());
        $p3 = $pool->submit(static function () use (&$thirdRan) {
            $thirdRan = true;
            return resolve('third');
        });

        $this->assertSame(2, $pool->running());
        $this->assertSame(1, $pool->queued());
        $this->assertFalse($thirdRan, 'a queued task must not run while the pool is at cap');

        $first->resolve('one');
        Await::until($p1, 2.0, $loop);

        // Draining happens synchronously on the free slot, but the factory
        // itself rides a futureTick — pump the loop via the third promise.
        $this->assertSame(0, $pool->queued());
        $this->assertSame('third', Await::until($p3, 2.0, $loop));
        $this->assertTrue($thirdRan);

        $second->resolve('two');
        $this->assertSame('two', Await::until($p2, 2.0, $loop));
        $this->assertSame(0, $pool->running());
    }

    public function testQueueDrainsInFifoOrder(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);
        $order = [];

        $promises = [];
        foreach (['a', 'b', 'c'] as $label) {
            $promises[] = $pool->submit(static function () use ($label, &$order) {
                $order[] = $label;
                return resolve($label);
            });
        }

        foreach ($promises as $index => $promise) {
            $this->assertSame(['a', 'b', 'c'][$index], Await::until($promise, 2.0, $loop));
        }
        $this->assertSame(['a', 'b', 'c'], $order);
        $this->assertSame(0, $pool->running());
        $this->assertSame(0, $pool->queued());
    }

    public function testFactoryThrowRejectsTheSubmissionAndFreesTheSlot(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $broken = $pool->submit(static function (): never {
            throw new \RuntimeException('factory exploded');
        });

        try {
            Await::until($broken, 2.0, $loop);
            $this->fail('a throwing factory must reject its submission');
        } catch (\RuntimeException $e) {
            $this->assertSame('factory exploded', $e->getMessage());
        }

        $this->assertSame(0, $pool->running());

        // The freed slot must serve the next submission.
        $this->assertSame('ok', Await::until($pool->submit(static fn () => resolve('ok')), 2.0, $loop));
    }

    public function testNonPromiseFactoryResultIsRefusedByName(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $bad = $pool->submit(static fn () => 'not a promise');

        try {
            Await::until($bad, 2.0, $loop);
            $this->fail('a factory returning a non-promise must reject its submission');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                'TaskPool task factory must return a promise; string returned.',
                $e->getMessage(),
            );
        }

        // Slot-leak pin: the refused start gave its slot straight back, so
        // running()/queued() are unchanged and the pool still serves the
        // next submission.
        $this->assertSame(0, $pool->running());
        $this->assertSame(0, $pool->queued());
        $this->assertSame('ok', Await::until($pool->submit(static fn () => resolve('ok')), 2.0, $loop));
    }

    public function testNullFactoryResultIsRefusedByName(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $bad = $pool->submit(static fn () => null);

        try {
            Await::until($bad, 2.0, $loop);
            $this->fail('a factory returning null must reject its submission');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(
                'TaskPool task factory must return a promise; null returned.',
                $e->getMessage(),
            );
        }

        $this->assertSame(0, $pool->running());
        $this->assertSame(0, $pool->queued());
    }

    public function testRejectingTaskPropagatesReasonAndDrainsQueue(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $failing = $pool->submit(static fn () => reject(new \LogicException('nope')));
        $next = $pool->submit(static fn () => resolve('next'));

        try {
            Await::until($failing, 2.0, $loop);
            $this->fail('a rejecting task must reject its submission');
        } catch (\LogicException $e) {
            $this->assertSame('nope', $e->getMessage());
        }

        $this->assertSame('next', Await::until($next, 2.0, $loop));
        $this->assertSame(0, $pool->running());
    }

    public function testCancellingAQueuedSubmissionRemovesItFromTheQueue(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $blocker = new Deferred();
        $pool->submit(static fn () => $blocker->promise());

        $queued = $pool->submit(static fn () => resolve('never-runs'));
        $this->assertSame(1, $pool->queued());

        $queued->cancel();
        $this->assertSame(0, $pool->queued());

        try {
            Await::until($queued, 2.0, $loop);
            $this->fail('a cancelled queued submission must reject as cancelled');
        } catch (OperationCancelledException $e) {
            $this->assertSame('pool submission', $e->label());
        }

        // The queue stays consistent: freeing the slot runs nothing else, and
        // the started task's settle path still decrements after one loop turn
        // (the factory runs on a futureTick, exactly as in production).
        $blocker->resolve('done');
        $this->tick($loop);
        $this->assertSame(0, $pool->running());
    }

    public function testCancellingAStartedSubmissionAbandonsItsFuture(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $placeholder = new Deferred();
        $started = $pool->submit(static fn () => $placeholder->promise());

        $this->assertSame(1, $pool->running());

        // Cancelling a STARTED submission rejects the caller's future at once
        // (the pool rejects inline, matching the house AsyncOps::cancellable
        // posture — react/promise v3 turns a throwing canceller into a
        // rejection too, but the explicit reject is what the lib documents);
        // the task itself keeps running and the slot frees when it settles.
        $started->cancel();
        try {
            Await::until($started, 2.0, $loop);
            $this->fail('a cancelled submission must reject as cancelled');
        } catch (OperationCancelledException $e) {
            $this->assertSame('pool submission', $e->label());
        }

        // The late inner result must not resurrect or double-finish the slot.
        $placeholder->resolve('late');
        $this->tick($loop);
        $this->assertSame(0, $pool->running());
        $this->assertSame(0, $pool->queued());
    }

    /** Runs the loop long enough to flush futureTick callbacks, then stops it. */
    private function tick(StreamSelectLoop $loop): void
    {
        $loop->futureTick(static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
    }

    public function testIntrospectionReportsConfiguredLimit(): void
    {
        $pool = TaskPool::new(3);
        $this->assertSame(3, $pool->limit());
        $this->assertSame(0, $pool->running());
        $this->assertSame(0, $pool->queued());
    }
}
