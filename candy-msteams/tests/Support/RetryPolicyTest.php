<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Support;

use CandyCode\Bundles\MsTeams\Support\RetryPolicy;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testARefusalBeforeActionIsSafeForAnyMethod(): void
    {
        foreach (['POST', 'PUT', 'GET'] as $method) {
            self::assertTrue(RetryPolicy::replaySafe($method, 429), "429 on {$method}");
            self::assertTrue(RetryPolicy::replaySafe($method, 503), "503 on {$method}");
        }
    }

    public function testAServerErrorIsReplayedOnlyForAnIdempotentMethod(): void
    {
        foreach ([500, 502, 504] as $status) {
            self::assertFalse(RetryPolicy::replaySafe('POST', $status), "{$status} on POST may have applied");
            self::assertTrue(RetryPolicy::replaySafe('PUT', $status), "{$status} on PUT is idempotent");
            self::assertTrue(RetryPolicy::replaySafe('get', $status), 'method case does not matter');
        }
    }

    public function testADroppedConnectionIsReplayedOnlyForAnIdempotentMethod(): void
    {
        self::assertFalse(RetryPolicy::replaySafe('POST', null));
        self::assertTrue(RetryPolicy::replaySafe('PUT', null));
    }

    public function testOtherStatusesAreTerminal(): void
    {
        foreach ([400, 401, 403, 404, 409, 501, 505] as $status) {
            self::assertFalse(RetryPolicy::replaySafe('PUT', $status), "{$status} is not a retryable outcome");
        }
    }

    public function testBackoffDoublesFromAQuarterSecondAndCapsAtTenSeconds(): void
    {
        self::assertSame(0.25, RetryPolicy::backoffSeconds(0));
        self::assertSame(0.5, RetryPolicy::backoffSeconds(1));
        self::assertSame(1.0, RetryPolicy::backoffSeconds(2));
        self::assertSame(10.0, RetryPolicy::backoffSeconds(10));
        self::assertSame(0.25, RetryPolicy::backoffSeconds(-3), 'a negative attempt is treated as the first');
    }
}
