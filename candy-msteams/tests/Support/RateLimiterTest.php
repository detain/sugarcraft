<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Support;

use CandyCode\Bundles\MsTeams\Support\RateLimiter;
use PHPUnit\Framework\TestCase;

/** The webhook door's per-source budget: a burst is capped, refill is steady, sources are independent. */
final class RateLimiterTest extends TestCase
{
    public function testABurstIsCappedAndRefillsAtTheRate(): void
    {
        $limiter = new RateLimiter(3.0, 1.0);
        $now = 1000.0;
        self::assertTrue($limiter->take('10.0.0.1', $now));
        self::assertTrue($limiter->take('10.0.0.1', $now));
        self::assertTrue($limiter->take('10.0.0.1', $now));
        self::assertFalse($limiter->take('10.0.0.1', $now), 'the fourth request inside the burst is shed');

        self::assertTrue($limiter->take('10.0.0.1', $now + 1.0), 'one second refills one token');
        self::assertFalse($limiter->take('10.0.0.1', $now + 1.0));
    }

    public function testBucketsAreIndependentPerSource(): void
    {
        $limiter = new RateLimiter(1.0, 0.0);
        self::assertTrue($limiter->take('a', 1.0));
        self::assertFalse($limiter->take('a', 1.0));
        self::assertTrue($limiter->take('b', 1.0), 'a noisy source does not starve another');
    }

    public function testOverflowEvictsOnlyTheOldestBucket(): void
    {
        $limiter = new RateLimiter(1.0, 0.0);
        $now = 1000.0;

        for ($i = 0; $i < 4096; $i++) {
            self::assertTrue($limiter->take('k' . $i, $now), 'each first-seen source gets its capacity');
        }

        self::assertFalse($limiter->take('k2048', $now), 'a spent mid-list bucket is denied');

        self::assertTrue($limiter->take('k4096', $now), 'the 4097th source is admitted');
        self::assertFalse($limiter->take('k2048', $now), 'a denial already inside survives an overflow insert');
        self::assertTrue($limiter->take('k0', $now), 'the evicted oldest bucket re-enters with a fresh budget');
    }

    public function testCyclingKeysNeverRefundRetainedBuckets(): void
    {
        $limiter = new RateLimiter(1.0, 0.0);
        $now = 1000.0;

        for ($i = 0; $i < 4096; $i++) {
            $limiter->take('k' . $i, $now);
        }

        self::assertFalse($limiter->take('k2048', $now), 'a spent bucket is denied before the flood');

        for ($i = 4096; $i < 6136; $i++) {
            self::assertTrue($limiter->take('k' . $i, $now), 'each spoofed source pays its own fresh budget');
            self::assertFalse($limiter->take('k2048', $now), 'a retained denial is never refunded by cycling keys');
        }

        $buckets = (new \ReflectionProperty(RateLimiter::class, 'buckets'))->getValue($limiter);
        self::assertLessThanOrEqual(4096, \count($buckets), 'the map stays bounded under a sustained key spray');
    }

    public function testRetryAfterIsZeroForUnknownAndFundedBuckets(): void
    {
        $limiter = new RateLimiter(3.0, 1.0);
        self::assertSame(0.0, $limiter->retryAfterSeconds('10.0.0.1', 1000.0), 'an unknown key owes nothing');

        $now = 1000.0;
        self::assertTrue($limiter->take('10.0.0.1', $now));
        self::assertSame(0.0, $limiter->retryAfterSeconds('10.0.0.1', $now), 'a funded bucket owes nothing');
    }

    public function testRetryAfterCarriesTheBucketsDebtNotAStampedGuess(): void
    {
        $limiter = new RateLimiter(2.0, 0.25);
        $now = 1000.0;
        self::assertTrue($limiter->take('slow.refill', $now));
        self::assertTrue($limiter->take('slow.refill', $now));
        self::assertFalse($limiter->take('slow.refill', $now));
        // One token short at a quarter token a second: the honest wait is 4
        // seconds, not the 2 a stamped constant would advertise (candy-msteams-019).
        self::assertSame(4.0, $limiter->retryAfterSeconds('slow.refill', $now), 'debt divided by the refill rate');

        // Half a second of refill repays a quarter token: the wait shrinks to
        // 3.5 seconds — the figure tracks the bucket, not a fixed answer.
        self::assertSame(3.5, $limiter->retryAfterSeconds('slow.refill', $now + 0.5), 'partial refill shortens the honest wait');
    }

    public function testReadingTheDebtSpendsNothing(): void
    {
        $limiter = new RateLimiter(1.0, 1.0);
        $now = 1000.0;
        self::assertTrue($limiter->take('a', $now));
        self::assertFalse($limiter->take('a', $now));
        $debt = $limiter->retryAfterSeconds('a', $now);
        self::assertSame(1.0, $debt, 'one token short at one per second');
        self::assertSame($debt, $limiter->retryAfterSeconds('a', $now), 'consulting the wait is idempotent');
        self::assertFalse($limiter->take('a', $now), 'the read never topped the bucket back up');
    }
}
