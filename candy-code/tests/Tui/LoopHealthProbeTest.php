<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tui\LoopHealth;

/**
 * The launch's loop probe ({@see LoopHealth::probeOf()}). A run copy whose
 * vendored sugar-core predated `Program::lastLoopLag()` died at startup on the
 * undefined call; a Program missing either reader now yields no probe, and
 * every reader says "not measured".
 */
final class LoopHealthProbeTest extends TestCase
{
    protected function tearDown(): void
    {
        LoopHealth::attach(null);
        parent::tearDown();
    }

    public function testAProgramWithBothReadersIsProbed(): void
    {
        $program = new class {
            public function lastFrameDuration(): float
            {
                return 0.01;
            }

            public function lastLoopLag(): float
            {
                return 0.4;
            }
        };

        LoopHealth::attach(LoopHealth::probeOf($program));

        $this->assertSame(['frame' => 0.01, 'lag' => 0.4], LoopHealth::sample());
        $this->assertSame(0.4, LoopHealth::slowSeconds());
    }

    public function testAnOlderProgramWithoutTheLagReaderStartsUnmeasured(): void
    {
        $older = new class {
            public function lastFrameDuration(): float
            {
                return 0.01;
            }
        };

        $this->assertNull(LoopHealth::probeOf($older));
        LoopHealth::attach(LoopHealth::probeOf($older));
        $this->assertNull(LoopHealth::sample());
        $this->assertNull(LoopHealth::slowSeconds());
    }

    /** Both launchers build the probe through the guard, never by calling the readers inline. */
    public function testBothLaunchersAttachThroughTheGuard(): void
    {
        foreach (['bin/candy-code', 'src/Cli/Attach.php'] as $file) {
            $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/' . $file);
            $this->assertStringContainsString('LoopHealth::probeOf($program)', $source, $file);
            $this->assertStringNotContainsString('$program->lastLoopLag()', $source, $file);
        }
    }
}
