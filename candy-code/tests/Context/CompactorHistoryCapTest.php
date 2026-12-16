<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\Pruning\HistoryTurnLimiter;

/**
 * history.maxUserTurns on CompactorConfig: default off, read from settings
 * with 0 meaning "no cap", refused when negative, and handed to the
 * projection through historyLimiter().
 */
final class CompactorHistoryCapTest extends TestCase
{
    public function testTheDefaultSendsTheWholeHistory(): void
    {
        $config = CompactorConfig::new();

        $this->assertSame(0, $config->historyMaxUserTurns);
        $this->assertFalse($config->historyLimiter()->enabled());
    }

    public function testTheSettingIsReadAndZeroIsAValueNotAnAbsentKey(): void
    {
        $this->assertSame(12, CompactorConfig::fromSettings(['history.maxUserTurns' => 12])->historyMaxUserTurns);
        $this->assertSame(0, CompactorConfig::fromSettings(['history.maxUserTurns' => 0])->historyMaxUserTurns);
    }

    public function testAMalformedSettingKeepsTheDefault(): void
    {
        $this->assertSame(0, CompactorConfig::fromSettings(['history.maxUserTurns' => -3])->historyMaxUserTurns);
        $this->assertSame(0, CompactorConfig::fromSettings(['history.maxUserTurns' => 'ten'])->historyMaxUserTurns);
    }

    public function testTheSettingIsOneOfTheKeysASaveRebuildsTheConfigFor(): void
    {
        $this->assertContains('history.maxUserTurns', CompactorConfig::SETTINGS);
    }

    public function testWithHistoryMaxUserTurnsReturnsANewConfig(): void
    {
        $base = CompactorConfig::new();
        $capped = $base->withHistoryMaxUserTurns(8);

        $this->assertNotSame($base, $capped);
        $this->assertSame(0, $base->historyMaxUserTurns, 'the original is untouched');
        $this->assertSame(8, $capped->historyMaxUserTurns);
    }

    public function testTheLimiterCarriesTheConfiguredCap(): void
    {
        $limiter = CompactorConfig::new()->withHistoryMaxUserTurns(8)->historyLimiter();

        $this->assertInstanceOf(HistoryTurnLimiter::class, $limiter);
        $this->assertSame(8, $limiter->maxUserTurns);
    }

    public function testANegativeCapIsRefusedByTheConstructor(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CompactorConfig(historyMaxUserTurns: -1);
    }
}
