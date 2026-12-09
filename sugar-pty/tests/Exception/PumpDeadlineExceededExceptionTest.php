<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Exception;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Exception\PumpDeadlineExceededException;
use SugarCraft\Pty\PtyException;

final class PumpDeadlineExceededExceptionTest extends TestCase
{
    public function testForChildCarriesTheMeasurementsAndNamesThem(): void
    {
        $e = PumpDeadlineExceededException::forChild(2.5, 2.512345, 4096, true);

        $this->assertInstanceOf(PtyException::class, $e);
        $this->assertSame(2.5, $e->deadlineSec);
        $this->assertSame(2.512345, $e->elapsedSec);
        $this->assertSame(4096, $e->readBytes);
        $this->assertTrue($e->childRunning);
        $this->assertStringContainsString('2.500s exit deadline', $e->getMessage());
        $this->assertStringContainsString('2.512s elapsed', $e->getMessage());
        $this->assertStringContainsString('4096 bytes read from the master', $e->getMessage());
        $this->assertStringContainsString('still running', $e->getMessage());
    }

    public function testForChildSaysWhenTheChildExitedDuringTheFinalDrain(): void
    {
        $e = PumpDeadlineExceededException::forChild(1.0, 1.4, 0, false);

        $this->assertFalse($e->childRunning);
        $this->assertStringContainsString('exited during the final drain', $e->getMessage());
    }

    public function testForSessionsCarriesTheMeasurementsAndNamesThem(): void
    {
        $e = PumpDeadlineExceededException::forSessions(3.0, 3.0049, 128, true, 2);

        $this->assertInstanceOf(PtyException::class, $e);
        $this->assertSame(3.0, $e->deadlineSec);
        $this->assertSame(3.0049, $e->elapsedSec);
        $this->assertSame(128, $e->readBytes);
        $this->assertTrue($e->childRunning);
        $this->assertStringContainsString('MultiPump::run()', $e->getMessage());
        $this->assertStringContainsString('2 session(s)', $e->getMessage());
        $this->assertStringContainsString('3.000s exit deadline', $e->getMessage());
        $this->assertStringContainsString('3.005s elapsed', $e->getMessage());
        $this->assertStringContainsString('128 bytes read from the masters', $e->getMessage());
        $this->assertStringContainsString('still running', $e->getMessage());
    }

    public function testForSessionsSaysWhenNoChildIsStillRunning(): void
    {
        $e = PumpDeadlineExceededException::forSessions(1.0, 1.2, 0, false, 1);

        $this->assertFalse($e->childRunning);
        $this->assertStringContainsString('none of their children is still running', $e->getMessage());
    }
}
