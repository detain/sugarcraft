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
}
