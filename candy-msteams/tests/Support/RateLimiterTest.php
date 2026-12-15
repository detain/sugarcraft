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
}
