<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\Pruning\ToolResultTrim;

/**
 * contextPruning.toolResult* on CompactorConfig: read from settings, zero
 * turns the trim off, a zero minimum is refused, and the config hands the
 * projection a ToolResultTrim or null.
 */
final class CompactorToolResultTrimConfigTest extends TestCase
{
    public function testTheDefaultsTrimOnlyLargeOldResults(): void
    {
        $config = CompactorConfig::new();

        $this->assertSame(10, $config->toolResultKeepTurns);
        $this->assertSame(4000, $config->toolResultMinChars);
        $this->assertSame(0, $config->toolResultPlaceholderChars);
        $this->assertInstanceOf(ToolResultTrim::class, $config->toolResultTrim());
    }

    public function testTheThreeSettingsAreReadFromTheSettingsMap(): void
    {
        $config = CompactorConfig::fromSettings([
            'contextPruning.toolResultKeepTurns' => 4,
            'contextPruning.toolResultMinChars' => 2500,
            'contextPruning.toolResultPlaceholderChars' => 20000,
        ]);

        $this->assertSame(4, $config->toolResultKeepTurns);
        $this->assertSame(2500, $config->toolResultMinChars);
        $this->assertSame(20000, $config->toolResultPlaceholderChars);
    }

    public function testZeroKeepTurnsTurnsTheTrimOffAndHandsBackNull(): void
    {
        $config = CompactorConfig::fromSettings(['contextPruning.toolResultKeepTurns' => 0]);

        $this->assertSame(0, $config->toolResultKeepTurns, 'zero is a value, not an absent key');
        $this->assertNull($config->toolResultTrim());
    }

    public function testAZeroMinimumIsRefusedAndTheDefaultStands(): void
    {
        $config = CompactorConfig::fromSettings(['contextPruning.toolResultMinChars' => 0]);

        $this->assertSame(4000, $config->toolResultMinChars);
    }

    public function testTheTrimHandedToTheProjectionCarriesTheConfiguredValues(): void
    {
        $trim = (new CompactorConfig(toolResultKeepTurns: 3, toolResultMinChars: 900, toolResultPlaceholderChars: 7000))->toolResultTrim();

        $this->assertSame(3, $trim?->keepUserTurns);
        $this->assertSame(900, $trim?->minChars);
        $this->assertSame(7000, $trim?->placeholderChars);
    }

    public function testANegativeKeepTurnsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CompactorConfig(toolResultKeepTurns: -1);
    }

    public function testTheThreeKeysAreRebuiltOnASave(): void
    {
        foreach (['contextPruning.toolResultKeepTurns', 'contextPruning.toolResultMinChars', 'contextPruning.toolResultPlaceholderChars'] as $key) {
            $this->assertContains($key, CompactorConfig::SETTINGS);
        }
    }
}
