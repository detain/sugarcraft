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

    /**
     * sugar-async-001 leg (a) — the leak pin: the idle-gate handoff window.
     * acquire() on a gate with free capacity dispatches synchronously —
     * held++ and the futureTick resolve are both scheduled before the caller
     * regains control — so a cancel() landing before the loop runs hits a
     * waiter that has left the queue but not yet settled. It must reject as
     * cancelled and return the reserved permit, never resolve into a burned
     * slot. held() is checked synchronously after cancel(), before the late
     * tick drains, so this pin measures the release door alone. Driven by
     * explicit run() calls only: no timer, no wall clock.
     */
    public function testCancellingADispatchedWaiterRejectsAndReturnsThePermit(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);

        $first = $gate->acquire('burned');
        $settled = 'pending';
        $label = '';
        $first->then(
            static function () use (&$settled): void {
                $settled = 'resolved';
            },
            static function (\Throwable $e) use (&$settled, &$label): void {
                $settled = $e instanceof OperationCancelledException ? 'rejected' : 'wrong-reason';
                if ($e instanceof OperationCancelledException) {
                    $label = $e->label();
                }
            },
        );
        $first->cancel();

        $this->assertSame('rejected', $settled, 'a cancel inside the handoff window must reject, not resolve');
        $this->assertSame('burned', $label);
        $this->assertSame(0, $gate->held(), 'the reserved permit must come back');
        $this->assertSame(0, $gate->waiting());

        // Drain the late tick (its resolve must stay inert on the settled
        // deferred), then prove capacity survived the cancelled handoff: a
        // fresh acquire resolves on the next tick — observed through run(),
        // never through a clock.
        $loop->run();
        $second = 'pending';
        $gate->acquire('second')->then(
            static function () use (&$second): void {
                $second = 'resolved';
            },
            static function () use (&$second): void {
                $second = 'rejected';
            },
        );
        $loop->run();
        $this->assertSame('resolved', $second, 'the returned permit must be acquirable again');
        $this->assertSame(0, $gate->waiting());
    }

    /**
     * sugar-async-001 leg (b) — the double-return pin: cancel-then-dispatch
     * must not return the permit twice. On a two-permit gate with a live
     * holder parked alongside the doomed handoff, the observable of an
     * over-release is capacity inflated past the constructor's limit: after
     * the late tick drains, the pool may lawfully refill to exactly two
     * holders and no further. This pin measures the over-release door alone
     * — a missing return (the leak) leaves the pool short, not inflated, and
     * stays green here.
     */
    public function testCancelThenDispatchReturnsThePermitExactlyOnce(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(2, $loop);

        $doomed = $gate->acquire('doomed');
        $live = $gate->acquire('live');
        $doomedSettled = 'pending';
        $liveSettled = 'pending';
        $doomed->then(
            static function () use (&$doomedSettled): void {
                $doomedSettled = 'resolved';
            },
            static function () use (&$doomedSettled): void {
                $doomedSettled = 'rejected';
            },
        );
        $live->then(
            static function () use (&$liveSettled): void {
                $liveSettled = 'resolved';
            },
            static function () use (&$liveSettled): void {
                $liveSettled = 'rejected';
            },
        );

        $doomed->cancel();
        // Drain both handoff ticks: the cancelled one the canceller already
        // consumed, and the live one that must still deliver.
        $loop->run();

        $this->assertSame('rejected', $doomedSettled);
        $this->assertSame('resolved', $liveSettled);
        $this->assertGreaterThanOrEqual(0, $gate->held(), 'held must never go negative');

        // The pool refills to its constructor cap and stops there: one
        // legitimate slot back, never a phantom second one.
        $gate->tryAcquire();
        $this->assertFalse(
            $gate->tryAcquire(),
            'cancel-then-dispatch must not inflate capacity past the constructor limit',
        );

        // The doomed waiter stays rejected forever (react/promise settles
        // once; the late tick's resolve is inert).
        $late = 'unsettled-again';
        $doomed->then(
            static function () use (&$late): void {
                $late = 'resolved';
            },
            static function () use (&$late): void {
                $late = 'rejected-again';
            },
        );
        $loop->run();
        $this->assertSame('rejected-again', $late);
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
