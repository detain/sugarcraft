<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\LedgerWriter;

/** When a map's progress is written: at once for a fact, within the interval for a step's credit. */
final class LedgerWriterTest extends TestCase
{
    private int $nowMs = 0;

    private int $writes = 0;

    public function testAStepCreditWaitsForTheIntervalAndIsThenPaidOnce(): void
    {
        $writer = $this->writer();

        $writer->soon();
        self::assertSame(1, $this->writes, 'nothing was written lately, so it goes out at once');
        $this->nowMs = 400;
        $writer->soon();
        $writer->tick();
        self::assertSame(1, $this->writes);
        $this->nowMs = 1000;
        $writer->tick();
        self::assertSame(2, $this->writes, 'the owed credit goes out with no further step settling');
        $this->nowMs = 5000;
        $writer->tick();
        self::assertSame(2, $this->writes, 'and is owed no more');
    }

    public function testAFactIsWrittenHoweverRecentTheLastWrite(): void
    {
        $writer = $this->writer();

        $writer->soon();
        $writer->soon();
        $writer->now();
        self::assertSame(2, $this->writes);
        $this->nowMs = 1000;
        $writer->tick();
        self::assertSame(2, $this->writes, 'the write carried the owed credit');
    }

    public function testAFailedWriteIsOwedAgain(): void
    {
        $writer = new LedgerWriter(function (): void {
            if (++$this->writes === 1) {
                throw new \RuntimeException('disk full');
            }
        }, fn (): int => $this->nowMs * 1_000_000);

        $writer->now();
        $this->nowMs = 1000;
        $writer->tick();
        self::assertSame(2, $this->writes);
    }

    private function writer(): LedgerWriter
    {
        return new LedgerWriter(function (): void {
            ++$this->writes;
        }, fn (): int => $this->nowMs * 1_000_000);
    }
}
