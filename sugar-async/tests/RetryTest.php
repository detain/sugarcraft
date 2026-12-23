<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Promise\Deferred;
use SugarCraft\Async\Backoff;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\CancellationToken;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\Async\Retry;
use SugarCraft\Async\Tests\Support\SharedLoopClean;
use function React\Promise\reject;
use function React\Promise\resolve;

final class RetryTest extends TestCase
{
    use SharedLoopClean;

    protected function tearDown(): void
    {
        $this->assertSharedLoopClean();
        parent::tearDown();
    }

    /**
     * @return array{0: callable(): float, 1: callable(float): void, 2: \ArrayObject<int,int>}
     *         The seam speaks the family's unit (seconds, float); the ledger
     *         records whole microseconds so the scheduled waits read exactly,
     *         as they did when the seam itself was an int of µs.
     */
    private function fakeTime(): array
    {
        $t = 100.0;
        $slept = new \ArrayObject();
        $now = function () use (&$t): float {
            return $t;
        };
        $sleep = function (float $s) use (&$t, $slept): void {
            $us = (int) round($s * 1_000_000);
            $slept[] = $us;
            $t += $us / 1_000_000;
        };

        return [$now, $sleep, $slept];
    }

    /** Spin the shared loop until $done, however many stray timers stop() it early. */
    private function runUntil(\React\EventLoop\LoopInterface $loop, callable $done): void
    {
        $give = microtime(true) + 5.0;
        while (!$done() && microtime(true) < $give) {
            $loop->addTimer(0.05, static fn () => $loop->stop());
            $loop->run();
        }
    }

    /**
     * Timers still armed on a private loop — the release proof
     * AsyncOpsAbandonmentTest:37-48 reads in place of a wall-clock drain
     * bound. react/event-loop 1.x keeps them in a private queue; an empty
     * loop is the proof the cancelled cycle armed nothing.
     */
    private static function armedTimers(\React\EventLoop\LoopInterface $loop): int
    {
        $property = new \ReflectionProperty(\React\EventLoop\StreamSelectLoop::class, 'timers');
        $property->setAccessible(true);
        $timers = $property->getValue($loop);
        if (is_object($timers) && method_exists($timers, 'isEmpty')) {
            // react/event-loop 1.x Timers exposes isEmpty(); "armed" is the
            // load-bearing state — the ===0 release assertion stays exact.
            return $timers->isEmpty() ? 0 : 1;
        }

        return is_countable($timers) ? count($timers) : 0;
    }

    public function testBoundedReturnsFirstFinalResultWithoutSleeping(): void
    {
        [$now, $sleep, $slept] = $this->fakeTime();
        $r = Retry::bounded(fn () => 'ok', fn ($x) => $x !== 'ok', 1.0, Backoff::new(0.05, 1.0), $now, $sleep);
        $this->assertSame('ok', $r);
        $this->assertSame([], $slept->getArrayCopy());
    }

    public function testBoundedRetriesUntilFinal(): void
    {
        [$now, $sleep, $slept] = $this->fakeTime();
        $calls = 0;
        $r = Retry::bounded(function () use (&$calls) {
            return ++$calls < 3 ? 'wait' : 'done';
        }, fn ($x) => $x === 'wait', 1.0, Backoff::new(0.01, 2.0), $now, $sleep);
        $this->assertSame('done', $r);
        $this->assertSame([10_000, 20_000], $slept->getArrayCopy());
    }

    public function testBoundedClampsLastNapToBudgetAndReturnsLastResult(): void
    {
        [$now, $sleep, $slept] = $this->fakeTime();
        $calls = 0;
        $r = Retry::bounded(function () use (&$calls) {
            return ++$calls;
        }, fn () => true, 0.1, Backoff::new(0.06, 1.0), $now, $sleep);
        // 60ms then the remaining 40ms (not another 60), then the budget is gone.
        $this->assertSame([60_000, 40_000], $slept->getArrayCopy());
        $this->assertSame(3, $r);
    }

    public function testBoundedHonoursAttemptsCap(): void
    {
        [$now, $sleep, $slept] = $this->fakeTime();
        $calls = 0;
        Retry::bounded(function () use (&$calls) {
            return ++$calls;
        }, fn () => true, 10.0, Backoff::new(0.001, 1.0)->withAttempts(3), $now, $sleep);
        $this->assertSame(3, $calls);
    }

    public function testBoundedZeroBudgetRunsOnce(): void
    {
        [$now, $sleep, $slept] = $this->fakeTime();
        $calls = 0;
        Retry::bounded(function () use (&$calls) {
            return ++$calls;
        }, fn () => true, 0.0, Backoff::new(0.005), $now, $sleep);
        $this->assertSame(1, $calls);
        $this->assertSame([], $slept->getArrayCopy());
    }

    public function testBoundedRejectsNegativeBudget(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Retry::bounded(fn () => 1, fn () => false, -1.0, Backoff::new(0.005));
    }

    public function testNapNoDebtNeverSleeps(): void
    {
        $slept = 0;
        Retry::nap(0.0, function () use (&$slept): void {
            $slept++;
        });
        Retry::nap(-5.0, function () use (&$slept): void {
            $slept++;
        });
        $this->assertSame(0, $slept);
    }

    public function testNapRearmsFromClockAfterShortSleep(): void
    {
        $t = 0.0;
        $calls = [];
        $now = function () use (&$t): float {
            return $t;
        };
        // EINTR-shaped: the first nap returns after only 100ms of a 300ms debt.
        $sleeper = function (float $s) use (&$t, &$calls): void {
            $us = (int) round($s * 1_000_000);
            $calls[] = $us;
            $t += count($calls) === 1 ? 0.1 : $us / 1_000_000;
        };
        Retry::nap(0.3, $sleeper, $now);
        $this->assertSame([300_000, 200_000], $calls);
    }

    public function testNapBeatSlicesAndSurvivesThrowingBeat(): void
    {
        $t = 0.0;
        $calls = [];
        $beats = 0;
        $now = function () use (&$t): float {
            return $t;
        };
        $sleeper = function (float $s) use (&$t, &$calls): void {
            $us = (int) round($s * 1_000_000);
            $calls[] = $us;
            $t += $us / 1_000_000;
        };
        Retry::nap(2.5, $sleeper, $now, function () use (&$beats): void {
            $beats++;
            throw new \RuntimeException('beat');
        });
        $this->assertSame([1_000_000, 1_000_000, 500_000], $calls);
        $this->assertSame(3, $beats);
    }

    public function testReconnectForeverUntilSuccessAndReportsDelays(): void
    {
        $loop = Loop::get();
        $fails = 0;
        $delays = [];
        $p = Retry::reconnect(
            function () use (&$fails) {
                return ++$fails <= 4 ? reject(new \RuntimeException("down $fails")) : resolve('up');
            },
            Backoff::new(0.001, 2.0, 0.004),
            null,
            $loop,
            function (int $n, float $s, \Throwable $e) use (&$delays): void {
                $delays[] = [$n, $s, $e->getMessage()];
            },
        );
        $out = null;
        $p->then(function ($v) use (&$out): void {
            $out = $v;
        });
        $this->runUntil($loop, function () use (&$out): bool {
            return $out !== null;
        });
        $this->assertSame('up', $out);
        $this->assertSame([[1, 0.001, 'down 1'], [2, 0.002, 'down 2'], [3, 0.004, 'down 3'], [4, 0.004, 'down 4']], $delays);
    }

    public function testReconnectClampsItsRedialDelayToTheLadderPlateau(): void
    {
        // A 2 h base would arm a 2 h redial; retry() plateaus at
        // MAX_BACKOFF_SECONDS, and reconnect() must report and arm that same
        // clamped delay.
        $loop = Loop::get();
        $source = CancellationSource::new();
        $reported = null;
        $p = Retry::reconnect(
            static fn () => reject(new \RuntimeException('down')),
            Backoff::new(7200.0)->withoutJitter(),
            $source->token(),
            $loop,
            function (int $n, float $s) use (&$reported): void {
                $reported ??= $s;
            },
        );
        $p->then(null, static function (): void {
        });
        $this->runUntil($loop, static fn (): bool => $reported !== null);
        $source->cancel();

        self::assertSame(Retry::MAX_BACKOFF_SECONDS, $reported, 'the plateau is reported in the family unit');
    }

    public function testReconnectRefusesANonPromiseDialByNameWithoutThrowing(): void
    {
        // A bare value from the dial used to be an Error raised inside a loop
        // timer (or synchronously, on the first attempt). It is now a terminal
        // refusal that travels the rejection channel, like retry()'s guard.
        $loop = Loop::get();
        $calls = 0;
        $p = Retry::reconnect(
            function () use (&$calls) {
                $calls++;

                return null;
            },
            Backoff::new(0.01)->withoutJitter(),
            null,
            $loop,
        );
        $err = null;
        $p->then(null, function (\Throwable $e) use (&$err): void {
            $err = $e;
        });
        $this->runUntil($loop, function () use (&$err): bool {
            return $err !== null;
        });

        $this->assertInstanceOf(\InvalidArgumentException::class, $err);
        $this->assertStringContainsString('must return a promise; null returned', $err->getMessage());
        $this->assertSame(1, $calls, 'a refused non-promise is terminal, not redialled');
    }

    public function testReconnectBoundedRejectsWithLastFailure(): void
    {
        $loop = Loop::get();
        $n = 0;
        $p = Retry::reconnect(
            function () use (&$n) {
                return reject(new \RuntimeException('fail ' . ++$n));
            },
            Backoff::new(0.001)->withAttempts(3),
            null,
            $loop,
        );
        $err = null;
        $p->then(null, function (\Throwable $e) use (&$err): void {
            $err = $e;
        });
        $this->runUntil($loop, function () use (&$err): bool {
            return $err !== null;
        });
        $this->assertSame('fail 3', $err?->getMessage());
        $this->assertSame(3, $n);
    }

    public function testReconnectThrowingDialCountsAsFailure(): void
    {
        $loop = Loop::get();
        $n = 0;
        $p = Retry::reconnect(function () use (&$n) {
            if (++$n < 2) {
                throw new \RuntimeException('sync');
            }
            return resolve(1);
        }, Backoff::new(0.001), null, $loop);
        $out = null;
        $p->then(function ($v) use (&$out): void {
            $out = $v;
        });
        $this->runUntil($loop, function () use (&$out): bool {
            return $out !== null;
        });
        $this->assertSame(1, $out);
    }

    public function testReconnectTokenCancelsCycleAndReleasesTimer(): void
    {
        $loop = Loop::get();
        $source = CancellationSource::new();
        $n = 0;
        $p = Retry::reconnect(function () use (&$n) {
            $n++;
            return reject(new \RuntimeException('x'));
        }, Backoff::new(60.0), $source->token(), $loop);
        $err = null;
        $p->then(null, function (\Throwable $e) use (&$err): void {
            $err = $e;
        });
        $source->cancel();
        $this->assertInstanceOf(OperationCancelledException::class, $err);
        $this->assertSame(1, $n, 'no second dial after cancel');
    }

    public function testReconnectCancelFromRetryHookLeavesNoLiveTimer(): void
    {
        // Private loop, read directly: the hook cancels during the backoff
        // window, so the cancel settles the cycle before any redial timer is
        // armed. The release proof is the loop's own armed-timer census — the
        // AsyncOpsAbandonmentTest:37-48 idiom — not a wall-clock drain bound,
        // which a >1s scheduling stall under coverage instrumentation could
        // fail with no product defect (sugar-async-032).
        $loop = new \React\EventLoop\StreamSelectLoop();
        $source = CancellationSource::new();
        $n = 0;
        $p = Retry::reconnect(function () use (&$n) {
            $n++;
            return reject(new \RuntimeException('x'));
        }, Backoff::new(2.0)->withoutJitter()->withAttempts(5), $source->token(), $loop,
            static function () use ($source): void {
                $source->cancel();
            });
        $err = null;
        $p->then(null, function (\Throwable $e) use (&$err): void {
            $err = $e;
        });

        $this->assertInstanceOf(OperationCancelledException::class, $err);
        $this->assertSame(1, $n, 'no second dial after cancel from the hook');
        $this->assertSame(
            0,
            self::armedTimers($loop),
            'redial timer armed after the hook cancelled the cycle kept the loop alive',
        );
    }

    public function testRetryCancelFromProgressHookLeavesNoLiveTimer(): void
    {
        // Same shape as the reconnect case: the hook cancels during the backoff
        // window, so the cancel listener fires before the backoff timer is armed.
        // Proved by the armed-timer census below, not a wall-clock drain bound
        // (sugar-async-032).
        $loop = new \React\EventLoop\StreamSelectLoop();
        $source = CancellationSource::new();
        $n = 0;
        $p = Retry::retry(function () use (&$n) {
            $n++;
            return reject(new \RuntimeException('x'));
        }, 5, 2.0, $source->token(), null, 0.0, $loop, null,
            static function () use ($source): void {
                $source->cancel();
            });
        $err = null;
        $p->then(null, function (\Throwable $e) use (&$err): void {
            $err = $e;
        });

        $this->assertInstanceOf(OperationCancelledException::class, $err);
        $this->assertSame(1, $n, 'no second attempt after cancel from the hook');
        $this->assertSame(
            0,
            self::armedTimers($loop),
            'backoff timer armed after the hook cancelled the cycle kept the loop alive',
        );
    }

    public function testReconnectAlreadyCancelledTokenNeverDials(): void
    {
        $source = CancellationSource::new();
        $source->cancel();
        $n = 0;
        $p = Retry::reconnect(function () use (&$n) {
            $n++;
            return resolve(1);
        }, Backoff::new(0.001), $source->token(), Loop::get());
        $err = null;
        $p->then(null, function (\Throwable $e) use (&$err): void {
            $err = $e;
        });
        $this->assertSame(0, $n);
        $this->assertInstanceOf(OperationCancelledException::class, $err);
    }

    public function testReconnectCancelPromiseCancelsInFlightDial(): void
    {
        $d = new Deferred(function () use (&$cancelled): void {
            $cancelled = true;
        });
        $cancelled = false;
        $p = Retry::reconnect(fn () => $d->promise(), Backoff::new(0.001), null, Loop::get());
        $p->cancel();
        $this->assertTrue($cancelled);
    }

    /**
     * Cancelling the reconnect promise must drop the token registration it made. The
     * registration otherwise stays on the token until that token fires, however long
     * the caller keeps it.
     */
    public function testACancelledReconnectPromiseRemovesItsTokenRegistration(): void
    {
        $source = CancellationSource::new();
        $token = $source->token();
        $registrations = new \ReflectionProperty(CancellationToken::class, 'callbacks');

        $d = new Deferred();
        $p = Retry::reconnect(fn () => $d->promise(), Backoff::new(0.001), $token, Loop::get());
        $p->then(null, static function (): void {
        });
        $this->assertCount(1, $registrations->getValue($token), 'the reconnect holds one registration while it runs');

        $p->cancel();

        $this->assertCount(0, $registrations->getValue($token), 'a cancelled reconnect must leave the token');
        $this->assertFalse($source->isCancelled(), 'the cancel came from the promise, not the token');
    }
}
