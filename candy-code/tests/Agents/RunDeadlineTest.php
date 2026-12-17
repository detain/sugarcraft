<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\RunDeadline;
use SugarCraft\Code\Support\RunTimedOut;

/** A run's cooperative deadline, read off an injected clock: absent means unbounded, never a default. */
final class RunDeadlineTest extends TestCase
{
    public function testNoSecondsIsUnboundedAndNeverExpires(): void
    {
        foreach ([RunDeadline::none(), RunDeadline::after(null), RunDeadline::after(0), RunDeadline::after(-5)] as $deadline) {
            self::assertFalse($deadline->bounded());
            self::assertNull($deadline->seconds);
            self::assertFalse($deadline->expired());
            $deadline->check();
        }
    }

    public function testItExpiresOnlyOnceTheClockReachesTheBound(): void
    {
        $now = 100.0;
        $deadline = RunDeadline::after(30, static function () use (&$now): float {
            return $now;
        });

        self::assertTrue($deadline->bounded());
        self::assertSame(30, $deadline->seconds);
        $now = 129.9;
        self::assertFalse($deadline->expired());
        $deadline->check();

        $now = 130.0;
        self::assertTrue($deadline->expired());
        try {
            $deadline->check();
            self::fail('an expired deadline did not stop the run');
        } catch (RunTimedOut $e) {
            self::assertSame(30, $e->seconds);
            self::assertStringContainsString('30 s timeout', $e->getMessage());
        }
    }
}
