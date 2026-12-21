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

    /**
     * sugar-async-008 leg 1 — the flood refusal shape. A burst against a
     * saturated gate is refused BY NAME once maxWaiters are parked, instead of
     * retaining every Deferred behind the permit count for the life of the
     * gate. The refusal lands on the caller's stack before the waiter exists,
     * so held()/waiting() are unchanged.
     */
    public function testBurstBeyondTheWaiterCapIsRefusedByName(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop, 2);
        $this->assertTrue($gate->tryAcquire()); // park the only permit

        $gate->acquire('a');
        $parked = $gate->acquire('b');
        $this->assertSame(2, $gate->waiting());

        $ran = false;
        try {
            $gate->acquire('flood');
            $this->fail('a waiter past the queue cap must be refused');
        } catch (\OverflowException $e) {
            $this->assertSame(
                'Semaphore queues at most 2 waiters; release a permit or cancel a waiter first',
                $e->getMessage(),
            );
        }
        $this->assertSame(2, $gate->waiting(), 'a refused acquire must retain nothing');
        $this->assertSame(1, $gate->held());

        // with() rides the same door, and its factory never runs: a refusal is
        // not a permit that was taken and has to be given back.
        try {
            $gate->with(static function () use (&$ran) {
                $ran = true;
                return resolve('never');
            }, 'gated');
            $this->fail('with() past the queue cap must be refused too');
        } catch (\OverflowException $e) {
            $this->assertSame('Semaphore queues at most 2 waiters; release a permit or cancel a waiter first', $e->getMessage());
        }
        $this->assertFalse($ran, 'the gated factory must never run');
        $this->assertSame(2, $gate->waiting());

        // The cap is a queue ceiling, not a ban on the gate: a freed permit
        // hands one waiter its reservation, and the producer is admitted again.
        $gate->release();
        $this->assertSame(1, $gate->waiting(), 'the release dispatched the queue head');
        $this->assertSame(1, $gate->held());
        $gate->acquire('c');
        $this->assertSame(2, $gate->waiting(), 'a freed slot admits the next waiter');

        // Cancelling a parked waiter opens the same door from the other side.
        $parked->cancel();
        $parked->then(null, static function (\Throwable $e): void {
            self::assertInstanceOf(OperationCancelledException::class, $e);
        });
        $this->assertSame(1, $gate->waiting());
        $gate->acquire('d');
        $this->assertSame(2, $gate->waiting(), 'a cancelled waiter must free its slot for the next one');
    }

    /**
     * Only a waiter that would PARK costs a slot: an acquire that finds a free
     * permit is handed it on the next tick and never joins the queue, so the
     * cap cannot refuse it. Below, three acquires pass a gate whose queue
     * ceiling is one, the fourth parks into it, and only the fifth is refused.
     */
    public function testTheCapRefusesOnlyAParkingWaiterNotAnImmediateOne(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(3, $loop, 1);

        $gate->acquire('one');
        $gate->acquire('two');
        $gate->acquire('three');
        $this->assertSame(3, $gate->held());
        $this->assertSame(0, $gate->waiting(), 'a dispatched waiter never occupies the queue');

        $gate->acquire('fourth');
        $this->assertSame(1, $gate->waiting());

        $refused = null;
        try {
            $gate->acquire('fifth');
        } catch (\OverflowException $e) {
            $refused = $e;
        }
        $this->assertInstanceOf(\OverflowException::class, $refused, 'the fifth waiter is the first past the ceiling');
        $this->assertSame(1, $gate->waiting(), 'the refusal retained nothing');
    }

    /**
     * The ceiling is opt-out, not opt-in: a gate that names none takes
     * DEFAULT_MAX_WAITERS, and `maxWaiters: null` puts the unbounded
     * accumulator back — with waiting() as its only readout.
     */
    public function testDefaultWaiterCapIsThePackageCeilingAndNullLiftsIt(): void
    {
        $this->assertSame(1024, Semaphore::DEFAULT_MAX_WAITERS);
        $this->assertSame(Semaphore::DEFAULT_MAX_WAITERS, Semaphore::new(2)->maxWaiters());
        $this->assertNull(Semaphore::new(2, null, null)->maxWaiters());

        $loop = new StreamSelectLoop();

        $unbounded = Semaphore::new(1, $loop, null);
        $this->assertTrue($unbounded->tryAcquire());
        for ($i = 0; $i < 100; $i++) {
            $unbounded->acquire('u' . $i);
        }
        $this->assertSame(100, $unbounded->waiting(), 'a null-capped gate parks a flood the default refuses');

        $capped = Semaphore::new(1, $loop, 10);
        $this->assertTrue($capped->tryAcquire());
        for ($i = 0; $i < 10; $i++) {
            $capped->acquire('c' . $i);
        }
        $this->assertSame(10, $capped->waiting());

        $refused = null;
        try {
            $capped->acquire('flood');
        } catch (\OverflowException $e) {
            $refused = $e;
        }
        $this->assertInstanceOf(\OverflowException::class, $refused);
        $this->assertSame(10, $capped->waiting());
    }

    public function testMaxWaitersBelowOneIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Semaphore max waiters must be at least 1 or null');
        Semaphore::new(1, null, 0);
    }

    /**
     * Head-of-line integrity across the keyed removal: the waiter behind a
     * cancelled one keeps its place and is woken in arrival order.
     */
    public function testWaiterOrderSurvivesAKeyedRemoval(): void
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop);
        $this->assertTrue($gate->tryAcquire());

        $waiters = [$gate->acquire('a'), $gate->acquire('b'), $gate->acquire('c'), $gate->acquire('d')];
        $this->assertSame(4, $gate->waiting());

        $waiters[1]->cancel();
        $waiters[1]->then(null, static function (\Throwable $e): void {
            self::assertInstanceOf(OperationCancelledException::class, $e);
        });
        $this->assertSame(3, $gate->waiting());

        // The three survivors, addressed by their ORIGINAL slot: the cancelled
        // 'b' leaves its index behind, which is exactly the hole a keyed unset
        // does not paper over.
        $woken = [];
        $turn = 0;
        foreach ([0 => 'a', 2 => 'c', 3 => 'd'] as $slot => $label) {
            $gate->release();
            $waiters[$slot]->then(static function () use (&$woken, $label): void {
                $woken[] = $label;
            });
            $loop->run();
            $turn++;
            $this->assertSame(
                [$label],
                array_slice($woken, $turn - 1, 1),
                'release ' . $turn . ' must reach ' . $label . ', the next waiter in arrival order',
            );
            $this->assertSame(3 - $turn, $gate->waiting());
        }
        $this->assertSame(['a', 'c', 'd'], $woken, 'removing one waiter must not disturb the order of the rest');
    }

    /**
     * sugar-async-008 leg 2 — the cancel census. The counted quantity is how
     * many SURVIVING waiters the cancel path re-keys, and it must stay at zero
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
     * Park $flood waiters behind a saturated gate, cancel ten of them, and
     * count the survivors whose queue key moved. The permit is taken with
     * tryAcquire() rather than through the loop: nothing here may run a tick,
     * which would start handing permits out and emptying the parked set.
     */
    private function rekeyedSurvivors(int $flood): int
    {
        $loop = new StreamSelectLoop();
        $gate = Semaphore::new(1, $loop, null);
        $this->assertTrue($gate->tryAcquire());

        $promises = [];
        for ($i = 0; $i < $flood; $i++) {
            $promise = $gate->acquire('w' . $i);
            $promise->then(null, static function (\Throwable $e): void {
                // The ten cancels below all land here: the census measures the
                // queue, but the removal must still cancel the right future.
                self::assertInstanceOf(OperationCancelledException::class, $e);
            });
            $promises[] = $promise;
        }
        $this->assertSame($flood, $gate->waiting());

        $before = self::waiterKeys($gate);
        $this->assertCount($flood, $before);
        $this->assertSame(
            range($before[0], $before[0] + $flood - 1),
            $before,
            'waiters are handed monotonic tickets in arrival order',
        );

        $cancelledKeys = [];
        for ($i = 0; $i < 10; $i++) {
            // Spread through the middle so the head and the tail survive and
            // the span below stays measurable end to end.
            $index = 3 + ($i * 7);
            $cancelledKeys[] = $before[$index];
            $promises[$index]->cancel();
        }

        $after = self::waiterKeys($gate);
        $survivors = array_values(array_diff($before, $cancelledKeys));
        $this->assertSame($flood - 10, $gate->waiting());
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
     * The private waiter list as its key list — the measurement seam for the
     * census, the AsyncOpsAbandonmentTest pendingRegistrations() idiom: the
     * shape is private on purpose, so the probe reaches it rather than the lib
     * growing a public accessor for a test.
     *
     * @return list<int>
     */
    private static function waiterKeys(Semaphore $gate): array
    {
        $property = new \ReflectionProperty(Semaphore::class, 'waiters');
        $property->setAccessible(true);
        /** @var array<int, array{deferred: Deferred, label: ?string}> $waiters */
        $waiters = $property->getValue($gate);

        return array_map('intval', array_keys($waiters));
    }
}
