<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Support\Log;

/**
 * The log law, pinned: one JSON line per event through the sink, level
 * filtering at the gate on every rung, and the encode fallback naming
 * itself instead of throwing. The ts stamp is date('c') — shape-pinned,
 * never wall-clock-asserted.
 */
final class LogTest extends TestCase
{
    /** @param array<int,string> $lines */
    private static function recording(array &$lines, string $level = 'info'): Log
    {
        return new Log(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        }, $level);
    }

    public function testLevelFilteringDropsQuietEventsAndKeepsTheThreshold(): void
    {
        $lines = [];
        $log = self::recording($lines, 'info');
        $log->debug('too_quiet', ['a' => 1]);
        $log->info('heard', ['b' => 2]);
        $log->warn('louder');
        $log->error('loudest');

        self::assertCount(3, $lines, 'debug costs no sink call below the info threshold');
    }

    public function testTheErrorThresholdHoldsDownTheWholeLadder(): void
    {
        $lines = [];
        $log = self::recording($lines, 'error');
        $log->debug('one');
        $log->info('two');
        $log->warn('three');
        $log->error('four');

        self::assertCount(1, $lines);
        self::assertStringContainsString('"event":"four"', $lines[0]);
    }

    public function testEachLineIsOneJsonRecordCarryingEventAndFields(): void
    {
        $lines = [];
        $log = self::recording($lines, 'debug');
        $log->info('binding_made', ['key' => 'discord:work:c-42', 'seq' => 7]);

        self::assertCount(1, $lines);
        $decoded = \json_decode($lines[0], true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('info', $decoded['level']);
        self::assertSame('binding_made', $decoded['event']);
        self::assertSame('discord:work:c-42', $decoded['key']);
        self::assertSame(7, $decoded['seq']);
        self::assertArrayHasKey('ts', $decoded);
    }

    public function testSilentLoggerIsConstructedFromTheSameClassAndNeverThrows(): void
    {
        $log = Log::silent();
        self::assertInstanceOf(Log::class, $log);
        $log->error('dropped');
        $log->debug('also dropped');
    }

    public function testAnUnlistedThresholdFallsBackToInfoRank(): void
    {
        $lines = [];
        $log = self::recording($lines, 'bogus');
        $log->debug('filtered');
        $log->info('kept');

        self::assertCount(1, $lines);
        self::assertStringContainsString('"event":"kept"', $lines[0]);
    }

    public function testUnencodableFieldsFallBackToANamedErrorLine(): void
    {
        $handle = \fopen('php://memory', 'rb');
        self::assertNotFalse($handle);
        $lines = [];
        $log = self::recording($lines, 'debug');
        try {
            $log->info('poisoned', ['stream' => $handle]);
        } finally {
            \fclose($handle);
        }

        self::assertCount(1, $lines);
        self::assertSame('{"level":"error","event":"log_encode_failed"}', $lines[0]);
    }
}
