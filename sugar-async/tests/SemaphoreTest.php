<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use SugarCraft\Async\Await;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\Semaphore;
use PHPUnit\Framework\TestCase;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Semaphore: counting gate whose waiters ride a FIFO queue and are woken
 * one at a time by release(), never past the permit count.
 *
 * Deterministic by construction: placeholders are settled by the test, no
 * timers are armed, and every wake is observed through the injected loop.
 */
final class SemaphoreTest extends TestCase
{
    public function testPermitsBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Semaphore permits must be at least 1');
        Semaphore::new(0);
    }

    public function testTryAcquireConsumesUntilExhausted(): void
    {
        $gate = Semaphore::new(2);
        $this->assertTrue($gate->tryAcquire());
        $this->assertTrue($gate->tryAcquire());
        $this->assertFalse($gate->tryAcquire(), 'the gate must refuse past its permit count');
        $this->assertSame(2, $gate->held());
        $this->assertSame(0, $gate->waiting());
    }

    public function testAcquireResolvesThroughTheLoopWhenAPermitIsFree(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);

        $this->assertNull(Await::until($gate->acquire(), 2.0, $loop));
        $this->assertSame(1, $gate->held());
        $this->assertSame(0, $gate->waiting());
    }

    public function testWaitersWakeInFifoOrderOnePerRelease(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);
        $this->assertTrue($gate->tryAcquire()); // park the only permit

        $first = $gate->acquire('a');
        $second = $gate->acquire('b');
        $this->assertSame(2, $gate->waiting());

        $gate->release();
        $this->assertNull(Await::until($first, 2.0, $loop));
        $this->assertSame(1, $gate->waiting());
        $this->assertSame(1, $gate->held());

        $gate->release();
        $this->assertNull(Await::until($second, 2.0, $loop));
        $this->assertSame(1, $gate->held());
        $this->assertSame(0, $gate->waiting());
    }

    public function testHeldNeverExceedsPermitsUnderWaiterWakeups(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);
        $this->assertTrue($gate->tryAcquire());

        $waiters = [$gate->acquire('x'), $gate->acquire('y')];
        $seen = 0;
        foreach ($waiters as $waiter) {
            $waiter->then(function () use (&$seen): void {
                $seen++;
            });
        }

        $gate->release();
        // An already-resolved promise never pumps Await's loop (fast return),
        // so drain the armed futureTick explicitly: run() processes the tick
        // queue and returns as soon as no work remains — zero wall-clock.
        $loop->run();
        $this->assertSame(1, $seen, 'exactly one waiter may wake per release');
        $this->assertSame(1, $gate->held());

        $gate->release();
        $loop->run();
        $this->assertSame(2, $seen);
        $this->assertSame(1, $gate->held());
    }

    public function testCancellingOneWaiterNeverStrandsTheNext(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);
        $this->assertTrue($gate->tryAcquire());

        $cancelled = $gate->acquire('gone');
        $survivor = $gate->acquire('stays');
        $this->assertSame(2, $gate->waiting());

        $cancelled->cancel();
        try {
            Await::until($cancelled, 2.0, $loop);
            $this->fail('a cancelled waiter must reject as cancelled');
        } catch (OperationCancelledException $e) {
            $this->assertSame('gone', $e->label());
        }
        $this->assertSame(1, $gate->waiting());

        $gate->release();
        $this->assertNull(Await::until($survivor, 2.0, $loop));
    }

    public function testDuplicateLabelsAreRemovedByIdentityNotLabelMatch(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);
        $this->assertTrue($gate->tryAcquire());

        $twinA = $gate->acquire('twin');
        $twinB = $gate->acquire('twin');
        $this->assertSame(2, $gate->waiting());

        $twinA->cancel();
        $this->assertSame(1, $gate->waiting());

        // The release must reach the surviving twin, not a ghost of the
        // cancelled one.
        $gate->release();
        $this->assertNull(Await::until($twinB, 2.0, $loop));
        $this->assertSame(1, $gate->held());

        // The cancelled twin stays rejected forever.
        try {
            Await::until($twinA, 2.0, $loop);
            $this->fail('the cancelled twin must stay cancelled');
        } catch (OperationCancelledException $e) {
            $this->assertSame('twin', $e->label());
        }
    }

    public function testReleaseWithNothingHeldIsRefused(): void
    {
        $gate = Semaphore::new(1);
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('released with no permit held');
        $gate->release();
    }

    public function testWithReleasesThePermitOnResolve(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);

        $value = Await::until($gate->with(static fn () => resolve('inside')), 2.0, $loop);
        $this->assertSame('inside', $value);
        $this->assertSame(0, $gate->held());
    }

    public function testWithReleasesThePermitOnReject(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);

        try {
            Await::until($gate->with(static fn () => reject(new \RuntimeException('inner failed'))), 2.0, $loop);
            $this->fail('the rejection reason must propagate through with()');
        } catch (\RuntimeException $e) {
            $this->assertSame('inner failed', $e->getMessage());
        }
        $this->assertSame(0, $gate->held());
    }

    public function testWithReleasesThePermitWhenTheFactoryThrows(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);

        try {
            Await::until($gate->with(static function (): \React\Promise\PromiseInterface {
                throw new \RuntimeException('factory threw before returning a promise');
            }), 2.0, $loop);
            $this->fail('a throwing factory must reject through with()');
        } catch (\RuntimeException $e) {
            $this->assertSame('factory threw before returning a promise', $e->getMessage());
        }
        $this->assertSame(0, $gate->held(), 'a factory throw must not leak the permit');
    }

    public function testWithWaitsForThePermitBeforeRunningTheFactory(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);
        $this->assertTrue($gate->tryAcquire());

        $ran = false;
        $gated = $gate->with(static function () use (&$ran) {
            $ran = true;
            return resolve('gated');
        }, 'work');

        $this->assertFalse($ran, 'the factory must not run while the permit is parked');
        $this->assertSame(1, $gate->waiting());

        $gate->release();
        $this->assertSame('gated', Await::until($gated, 2.0, $loop));
        $this->assertTrue($ran);
        $this->assertSame(0, $gate->held());
    }

    public function testIntrospectionReportsGeometry(): void
    {
        $gate = Semaphore::new(4);
        $this->assertSame(4, $gate->permits());
        $this->assertSame(0, $gate->held());
        $this->assertSame(0, $gate->waiting());
    }
}
