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

    /**
     * sugar-async-008 leg 1 — the flood refusal shape. A pool at cap with a
     * full queue refuses the next submission BY NAME rather than retaining its
     * factory, Deferred and closure chain for work nobody can reach: the
     * refusal lands on the caller's stack before anything is queued, so
     * running()/queued() are untouched and the refused factory never runs.
     */
    public function testFloodBeyondTheQueueCapIsRefusedByName(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop, 2);

        $blocker = new Deferred();
        $pool->submit(static fn () => $blocker->promise());

        $ran = [];
        $queuedA = $pool->submit(static function () use (&$ran) {
            $ran[] = 'a';
            return resolve('a');
        });
        $queuedB = $pool->submit(static function () use (&$ran) {
            $ran[] = 'b';
            return resolve('b');
        });
        $this->assertSame(1, $pool->running());
        $this->assertSame(2, $pool->queued());
        $this->assertSame([], $ran, 'a queued task must not run while the pool is at cap');

        try {
            $pool->submit(static function () use (&$ran) {
                $ran[] = 'flood';
                return resolve('flood');
            });
            $this->fail('a submission past the queue cap must be refused');
        } catch (\OverflowException $e) {
            $this->assertSame(
                'TaskPool queues at most 2 waiting tasks; free a slot or cancel a queued submission first',
                $e->getMessage(),
            );
        }

        $this->assertSame(2, $pool->queued(), 'a refused submission must retain nothing');
        $this->assertSame(1, $pool->running());
        $this->assertSame([], $ran, 'the refused factory must never run');

        // The cap is a queue ceiling, not a ban on the producer: a freed slot
        // drains the backlog and the same caller is admitted again after it.
        $blocker->resolve('first');
        $this->assertSame('a', Await::until($queuedA, 2.0, $loop));
        $this->assertSame('b', Await::until($queuedB, 2.0, $loop));
        $this->assertSame(0, $pool->queued());
        $this->assertSame('again', Await::until($pool->submit(static fn () => resolve('again')), 2.0, $loop));
    }

    /**
     * The ceiling is opt-out, not opt-in: a pool that names none takes
     * DEFAULT_MAX_QUEUE, and `maxQueue: null` puts the unbounded accumulator
     * back — with queued() as its only readout.
     */
    public function testDefaultQueueCapIsThePackageCeilingAndNullLiftsIt(): void
    {
        $this->assertSame(1024, TaskPool::DEFAULT_MAX_QUEUE);
        $this->assertSame(TaskPool::DEFAULT_MAX_QUEUE, TaskPool::new(2)->maxQueue());
        $this->assertNull(TaskPool::new(2, null, null)->maxQueue());

        $loop = new StreamSelectLoop();
        $blocker = new Deferred();

        $unbounded = TaskPool::new(1, $loop, null);
        $unbounded->submit(static fn () => $blocker->promise());
        for ($i = 0; $i < 100; $i++) {
            $unbounded->submit(static fn () => resolve('never-runs'));
        }
        $this->assertSame(100, $unbounded->queued(), 'a null-capped pool keeps a flood the default refuses');

        $capped = TaskPool::new(1, $loop, 10);
        $capped->submit(static fn () => $blocker->promise());
        for ($i = 0; $i < 10; $i++) {
            $capped->submit(static fn () => resolve('never-runs'));
        }
        $this->assertSame(10, $capped->queued());
        $this->expectException(\OverflowException::class);
        $capped->submit(static fn () => resolve('flood'));
    }

    public function testMaxQueueBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('TaskPool max queue must be at least 1 or null');
        TaskPool::new(1, null, 0);
    }

    /**
     * Head-of-line integrity across the keyed removal: the entry behind a
     * cancelled one keeps its place, and the queue still drains FIFO.
     */
    public function testQueueOrderSurvivesAKeyedRemoval(): void
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop);

        $order = [];
        $blocker = new Deferred();
        $pool->submit(static fn () => $blocker->promise());

        $promises = [];
        foreach (['a', 'b', 'c', 'd'] as $label) {
            $promises[] = $pool->submit(static function () use ($label, &$order) {
                $order[] = $label;
                return resolve($label);
            });
        }
        $this->assertSame(4, $pool->queued());

        $promises[1]->cancel();
        $promises[1]->then(null, static function (\Throwable $e): void {
            self::assertInstanceOf(OperationCancelledException::class, $e);
        });
        $this->assertSame(3, $pool->queued(), 'a keyed removal drops exactly one entry');

        $blocker->resolve('first');
        $this->assertSame('a', Await::until($promises[0], 2.0, $loop));
        $this->assertSame('c', Await::until($promises[2], 2.0, $loop));
        $this->assertSame('d', Await::until($promises[3], 2.0, $loop));
        $this->assertSame(['a', 'c', 'd'], $order, 'removing one entry must not disturb the order of the rest');
    }

    /**
     * sugar-async-008 leg 2 — the cancel census. The counted quantity is how
     * many SURVIVING entries the cancel path re-keys, and it must stay at zero
     * whatever the queue holds. The array_values() rebuild this replaces
     * re-keyed every survivor once per cancellation, so ten cancels cost ~90
     * re-keyings against a queue of a hundred and ~390 against four hundred:
     * the work grew with the queue instead of staying flat.
     */
    public function testCancellingTenOfAHundredLeavesEverySurvivorOnItsOwnKey(): void
    {
        $this->assertSame(0, $this->rekeyedSurvivors(100));
        $this->assertSame(0, $this->rekeyedSurvivors(400));
    }

    /**
     * Queue $flood submissions behind one busy slot, cancel ten of them, and
     * count the survivors whose queue key moved.
     */
    private function rekeyedSurvivors(int $flood): int
    {
        $loop = new StreamSelectLoop();
        $pool = TaskPool::new(1, $loop, null);

        $blocker = new Deferred();
        $pool->submit(static fn () => $blocker->promise());

        $promises = [];
        for ($i = 0; $i < $flood; $i++) {
            $promise = $pool->submit(static fn () => resolve('never-runs'));
            $promise->then(null, static function (\Throwable $e): void {
                // The ten cancels below all land here: the census measures the
                // queue, but the removal must still cancel the right future.
                self::assertInstanceOf(OperationCancelledException::class, $e);
            });
            $promises[] = $promise;
        }
        $this->assertSame($flood, $pool->queued());

        $before = self::queueKeys($pool);
        $this->assertCount($flood, $before);
        $this->assertSame(
            range($before[0], $before[0] + $flood - 1),
            $before,
            'submissions are handed monotonic tickets in arrival order',
        );

        $cancelledKeys = [];
        for ($i = 0; $i < 10; $i++) {
            // Spread through the middle so the head and the tail survive and
            // the span below stays measurable end to end.
            $index = 3 + ($i * 7);
            $cancelledKeys[] = $before[$index];
            $promises[$index]->cancel();
        }

        $after = self::queueKeys($pool);
        $survivors = array_values(array_diff($before, $cancelledKeys));
        $this->assertSame($flood - 10, $pool->queued());
        $this->assertCount(count($survivors), $after);
        $this->assertSame(
            $flood,
            $after[count($after) - 1] - $after[0] + 1,
            'the cancelled tickets must still read as gaps in the span',
        );

        $rekeyed = 0;
        foreach ($survivors as $position => $key) {
            if (($after[$position] ?? null) !== $key) {
                $rekeyed++;
            }
        }

        return $rekeyed;
    }

    /**
     * The private queue as its key list — the measurement seam for the census.
     * The shape is private on purpose, so the probe reaches it the way
     * AsyncOpsAbandonmentTest's pendingRegistrations() does rather than the
     * lib growing a public accessor for a test.
     *
     * @return list<int>
     */
    private static function queueKeys(TaskPool $pool): array
    {
        $property = new \ReflectionProperty(TaskPool::class, 'queue');
        $property->setAccessible(true);
        /** @var array<int, array{factory: callable, deferred: Deferred}> $queue */
        $queue = $property->getValue($pool);

        return array_map('intval', array_keys($queue));
    }
}
