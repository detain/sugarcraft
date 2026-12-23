<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\AsyncOps;
use SugarCraft\Async\Backoff;
use SugarCraft\Async\DrainResult;
use function React\Promise\reject;
use function React\Promise\resolve;

final class AsyncOpsForwardersTest extends TestCase
{
    public function testRetryBoundedForwardsAndReturnsLastResult(): void
    {
        $n = 0;
        $out = AsyncOps::retryBounded(
            static function () use (&$n): int { return ++$n; },
            static fn (int $v): bool => $v < 3,
            1.0,
            Backoff::new(0.001, 1.0)->withoutJitter(),
            null,
            static function (float $seconds): void {},
        );
        self::assertSame(3, $out);
    }

    public function testRetryForwarderHandsTheScheduleThroughToTheEngine(): void
    {
        // The forwarder has no law of its own to keep: `backoff:` must arrive
        // at Retry::retry whole, so the capped ladder below is what gets armed
        // and the baseBackoffSeconds shorthand beside it is ignored.
        $delays = [];
        $loop = $this->createMock(\React\EventLoop\LoopInterface::class);
        $loop->method('addTimer')->willReturnCallback(
            function (float $interval, callable $cb) use (&$delays): \React\EventLoop\TimerInterface {
                $delays[] = $interval;
                $cb();

                return $this->createStub(\React\EventLoop\TimerInterface::class);
            },
        );

        AsyncOps::retry(
            static fn() => reject(new \RuntimeException('down')),
            attempts: 4,
            baseBackoffSeconds: 100.0,
            backoff: Backoff::new(0.001, 2.0, 0.002),
            loop: $loop,
        )->then(null, static function (): void {
        });

        self::assertSame([0.001, 0.002, 0.002], $delays, 'the forwarded Backoff caps the ladder');
    }

    public function testNapPaysDebtThroughSleeper(): void
    {
        $slept = 0;
        $t = 0.0;
        AsyncOps::nap(
            0.0005,
            static function (float $s) use (&$slept, &$t): void { $us = (int) round($s * 1e6); $slept += $us; $t += $us / 1e6; },
            static function () use (&$t): float { return $t; },
        );
        self::assertSame(500, $slept);
    }

    public function testReconnectResolvesOnFirstSuccessfulDial(): void
    {
        $result = null;
        AsyncOps::reconnect(
            static fn () => resolve('up'),
            Backoff::new(0.001)->withoutJitter(),
            null,
            Loop::get(),
        )->then(static function (mixed $v) use (&$result): void { $result = $v; });
        self::assertSame('up', $result);
    }

    public function testDrainReadsPipeToEof(): void
    {
        $pipe = fopen('php://temp', 'w+');
        fwrite($pipe, 'hello');
        rewind($pipe);
        $r = AsyncOps::drain([0 => $pipe], microtime(true) + 2.0, 1024, static fn (): float => microtime(true), running: static fn (): bool => false);
        self::assertInstanceOf(DrainResult::class, $r);
        self::assertSame('hello', $r->buffer(0));
        self::assertTrue($r->closed(), "the running probe is forwarded: an exited child ends the Windows arm before the deadline");
    }
}
