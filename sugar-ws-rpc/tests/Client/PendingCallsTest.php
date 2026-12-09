<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\WsRpc\Client\PendingCalls;

final class PendingCallsTest extends TestCase
{
    public function testRegistrationKeepsCountAndIds(): void
    {
        $calls = new PendingCalls();
        $calls->register(1, static function (): void {
        });
        $calls->register('two', static function (): void {
        });

        self::assertSame(2, $calls->count());
    }

    public function testDuplicateRegistrationRefusesLoudly(): void
    {
        $calls = new PendingCalls();
        $calls->register(7, static function (): void {
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('already pending');
        $calls->register(7, static function (): void {
        });
    }

    public function testSettleRemovesTheSlotBeforeInvokingTheCallback(): void
    {
        $calls = new PendingCalls();
        $seen = [];
        $calls->register('a', static function (?\Throwable $error, mixed $result) use (&$seen, $calls): void {
            $seen[] = [$error, $result, $calls->count()];
        });

        self::assertTrue($calls->settle('a', 'payload'));
        self::assertFalse($calls->settle('a', 'again'));
        self::assertSame([[null, 'payload', 0]], $seen);
    }

    public function testFailRemovesTheSlotBeforeInvokingTheCallback(): void
    {
        $calls = new PendingCalls();
        $failure = new RuntimeException('nope');
        $seen = [];
        $calls->register('b', static function (?\Throwable $error, mixed $result) use (&$seen, $calls): void {
            $seen[] = [$error, $result, $calls->count()];
        });

        self::assertTrue($calls->fail('b', $failure));
        self::assertFalse($calls->fail('b', $failure));
        self::assertCount(1, $seen);
        self::assertSame($failure, $seen[0][0]);
        self::assertNull($seen[0][1]);
        self::assertSame(0, $seen[0][2]);
    }

    public function testFailAllEmptiesTheTableBeforeDelivering(): void
    {
        $calls = new PendingCalls();
        $order = [];
        $calls->register('x', static function () use (&$order, $calls): void {
            $order[] = 'x';
            $order[] = $calls->count();
        });
        $calls->register('y', static function () use (&$order): void {
            $order[] = 'y';
        });

        $failure = new RuntimeException('gone');
        $calls->failAll($failure);

        self::assertSame(['x', 0, 'y'], $order);
        self::assertSame(0, $calls->count());
    }

    public function testUnknownIdsSettleAndFailQuietlyAsFalse(): void
    {
        $calls = new PendingCalls();

        self::assertFalse($calls->settle('nobody', 1));
        self::assertFalse($calls->fail('nobody', new RuntimeException('x')));
    }

    public function testFailAllFreesEverySlotEvenWhenACallbackThrows(): void
    {
        $calls = new PendingCalls();
        $calls->register('first', static function (): void {
            throw new RuntimeException('bad listener');
        });
        $calls->register('second', static function (): void {
        });

        try {
            $calls->failAll(new RuntimeException('gone'));
            self::fail('The throwing callback must propagate.');
        } catch (RuntimeException $thrown) {
            self::assertSame('bad listener', $thrown->getMessage());
        }

        // The table was emptied BEFORE any delivery, so no slot leaks even
        // when a callback blows up mid-sweep.
        self::assertSame(0, $calls->count());
        self::assertFalse($calls->settle('second', 'late'));
    }
}
