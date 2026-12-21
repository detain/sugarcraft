<?php

declare(strict_types=1);

namespace SugarCraft\Async\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Async\ChildCapture;
use SugarCraft\Async\DrainResult;

final class ChildCaptureTest extends TestCase
{
    public function testKeepsTheHeadUpToTheCeilingAndCountsTheRest(): void
    {
        $c = new ChildCapture([1], [], 5);
        $c->offer(1, 'abc');
        $c->offer(1, 'defgh');
        $r = $c->result(DrainResult::CLOSED);

        $this->assertSame('abcde', $r->buffer(1));
        $this->assertSame(3, $r->droppedBytes(1));
        $this->assertTrue($r->truncated());
    }

    public function testOnceFullEveryFurtherByteIsRefused(): void
    {
        $c = new ChildCapture([1], [], 2);
        $c->offer(1, 'ab');
        $c->offer(1, 'cd');
        $c->offer(1, 'e');

        $this->assertSame('ab', $c->result(DrainResult::CLOSED)->buffer(1));
        $this->assertSame(3, $c->result(DrainResult::CLOSED)->droppedBytes(1));
    }

    public function testDiscardedSlotsAreNeverKeptButTheLiveFeedSeesThem(): void
    {
        $seen = [];
        $c = new ChildCapture([1, 2], [2], 100, static function (int|string $slot, string $bytes) use (&$seen): void {
            $seen[] = [$slot, $bytes];
        });
        $c->offer(1, 'out');
        $c->offer(2, 'err');
        $r = $c->result(DrainResult::CLOSED);

        $this->assertSame('out', $r->buffer(1));
        $this->assertSame('', $r->buffer(2));
        $this->assertSame(0, $r->droppedBytes(2));
        $this->assertSame([[1, 'out'], [2, 'err']], $seen);
    }

    public function testAnyFullReportsTheFirstStreamToReachTheCeiling(): void
    {
        $c = new ChildCapture([1, 2], [], 4);
        $this->assertFalse($c->anyFull());
        $c->offer(2, 'abcd');
        $this->assertTrue($c->anyFull());
    }

    public function testZeroCeilingKeepsNothingAndCountsEverything(): void
    {
        $c = new ChildCapture([1], [], 0);
        $c->offer(1, 'xyz');
        $r = $c->result(DrainResult::CLOSED);

        $this->assertSame('', $r->buffer(1));
        $this->assertSame(3, $r->droppedBytes(1));
        $this->assertTrue($c->anyFull(), 'a zero ceiling is full before the first byte');
    }

    /**
     * The loop-driven launch names a sink, because its caller is a loop callback that
     * cannot take a throw. The sink is handed the throwable once, the feed closes, and
     * neither the handler nor the ledger sees a chunk after the one that threw.
     */
    public function testAThrowingFeedReportsToTheSinkOnceAndClosesTheFeed(): void
    {
        $seen = [];
        $failures = [];
        $c = new ChildCapture(
            [1],
            [],
            100,
            static function (int|string $slot, string $chunk) use (&$seen): void {
                $seen[] = $chunk;

                throw new \LogicException('feed failed');
            },
            static function (\Throwable $e) use (&$failures): void {
                $failures[] = $e->getMessage();
            },
        );
        $c->offer(1, 'first');
        $c->offer(1, 'second');

        $this->assertSame(['first'], $seen, 'no chunk is offered to a feed that has already thrown');
        $this->assertSame(['feed failed'], $failures, 'the sink reports the first throw only');
        $this->assertSame('', $c->result(DrainResult::CLOSED)->buffer(1), 'nothing is retained past a closed feed');
        $this->assertSame(0, $c->result(DrainResult::CLOSED)->droppedBytes(1));
    }

    /**
     * The blocking pump names no sink: its caller wraps the drain in kill+reap and waits
     * for the throwable itself, so offer() must keep letting it travel.
     */
    public function testAThrowingFeedWithoutASinkStillReachesItsCaller(): void
    {
        $c = new ChildCapture([1], [], 100, static function (): void {
            throw new \LogicException('feed failed');
        });

        try {
            $c->offer(1, 'x');
            $this->fail('the throw must reach the caller that named no sink');
        } catch (\LogicException $e) {
            $this->assertSame('feed failed', $e->getMessage());
        }
    }
}
