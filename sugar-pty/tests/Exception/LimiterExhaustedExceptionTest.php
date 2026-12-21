<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Exception;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Exception\LimiterExhaustedException;
use SugarCraft\Pty\PtyException;

/**
 * Behaviour suite for the limiter's back-pressure type — the class
 * `PtyLimiter::acquire()` throws at capacity. It moved here from
 * `PoolExhaustedExceptionTest` with the 2026-12-21 rename (sugar-pty-031);
 * that file is now the façade-law alias pin and nothing else, so the
 * behaviour below is stated exactly once.
 */
final class LimiterExhaustedExceptionTest extends TestCase
{
    public function testExtendsPtyException(): void
    {
        $e = new LimiterExhaustedException('limiter exhausted');
        $this->assertInstanceOf(PtyException::class, $e);
    }

    public function testAtCapacityMessageIncludesMaxSize(): void
    {
        $e = LimiterExhaustedException::atCapacity(10);
        $this->assertStringContainsString('10', $e->getMessage());
        $this->assertStringContainsString('exhausted', $e->getMessage());
    }

    public function testAtCapacityMessageIncludesCurrentCount(): void
    {
        $e = LimiterExhaustedException::atCapacity(5);
        $this->assertStringContainsString('5 sessions', $e->getMessage());
    }

    public function testAtCapacityZeroMaxSize(): void
    {
        $e = LimiterExhaustedException::atCapacity(0);
        $this->assertStringContainsString('0', $e->getMessage());
    }

    public function testAtCapacityLargeMaxSize(): void
    {
        $e = LimiterExhaustedException::atCapacity(1000);
        $this->assertStringContainsString('1000', $e->getMessage());
    }

    public function testMessageIsHumanReadable(): void
    {
        $e = LimiterExhaustedException::atCapacity(50);
        $this->assertStringContainsString('PtyLimiter', $e->getMessage());
        $this->assertStringContainsString('release', $e->getMessage());
    }

    public function testCanBeCaughtAsPtyException(): void
    {
        $thrown = false;
        try {
            throw LimiterExhaustedException::atCapacity(5);
        } catch (PtyException $e) {
            $thrown = true;
            $this->assertInstanceOf(LimiterExhaustedException::class, $e);
        }
        $this->assertTrue($thrown);
    }

    public function testCanBeCaughtAsRuntimeException(): void
    {
        $thrown = false;
        try {
            throw LimiterExhaustedException::atCapacity(5);
        } catch (\RuntimeException $e) {
            $thrown = true;
        }
        $this->assertTrue($thrown);
    }
}
