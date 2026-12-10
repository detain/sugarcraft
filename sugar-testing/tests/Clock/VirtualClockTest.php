<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests\Clock;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use SugarCraft\Testing\Clock\VirtualClock;

/**
 * Unit pins for the advance-on-demand clock itself: what it reads, where it
 * may move, and the named refusals that keep a timeline monotonic.
 */
final class VirtualClockTest extends TestCase
{
    public function testStartsAtZeroByDefault(): void
    {
        self::assertSame(0.0, VirtualClock::new()->now());
    }

    public function testStartsAtAnArmedInstantIncludingNegativeOrigins(): void
    {
        self::assertSame(12.5, VirtualClock::new(12.5)->now());
        // Negative origins are legal — only backward MOVEMENT is refused.
        self::assertSame(-3.0, VirtualClock::new(-3.0)->now());
    }

    public function testAdvanceMovesVirtualTimeForward(): void
    {
        $clock = VirtualClock::new(1.0);
        $clock->advance(0.5);
        $clock->advance(0.0);

        self::assertSame(1.5, $clock->now());
    }

    public function testAdvanceToLandsOnTheExactInstant(): void
    {
        $clock = VirtualClock::new();
        $clock->advanceTo(1 / 3);

        // Bit-exact, not a summed approximation — the tick drain's dueAt
        // comparisons depend on the landed value equalling the scheduled one.
        self::assertSame(1 / 3, $clock->now());

        $clock->advanceTo(1 / 3); // same instant is a legal no-op jump
        self::assertSame(1 / 3, $clock->now());
    }

    public function testRefusesToMoveBackwardsByNamedThrow(): void
    {
        $clock = VirtualClock::new(10.0);

        try {
            $clock->advanceTo(9.5);
            self::fail('expected the backward jump to be refused');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('backwards', $e->getMessage());
            self::assertStringContainsString('already reacted', $e->getMessage());
        }

        self::assertSame(10.0, $clock->now(), 'a refused jump must leave the clock untouched');
    }

    public function testRefusesNegativeAndNonFiniteAdvance(): void
    {
        $clock = VirtualClock::new();

        foreach ([-0.001, NAN, INF, -INF] as $bad) {
            try {
                $clock->advance($bad);
                self::fail('advance() accepted ' . var_export($bad, true));
            } catch (RuntimeException $e) {
                self::assertStringContainsString('finite non-negative', $e->getMessage());
            }
        }

        self::assertSame(0.0, $clock->now());
    }

    public function testRefusesNonFiniteAdvanceToEvenForward(): void
    {
        $clock = VirtualClock::new();

        try {
            $clock->advanceTo(INF);
            self::fail('advanceTo() accepted INF');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('finite non-negative', $e->getMessage());
        }

        self::assertSame(0.0, $clock->now());
    }

    public function testRefusesNonFiniteStart(): void
    {
        $this->expectException(RuntimeException::class);
        VirtualClock::new(NAN);
    }
}
