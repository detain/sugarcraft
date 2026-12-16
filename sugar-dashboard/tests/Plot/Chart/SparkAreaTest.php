<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Plot\Chart;

use SugarCraft\Core\Util\Color;
use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Plot\Chart\SparkArea;

final class SparkAreaTest extends TestCase
{
    /**
     * @return list<float>
     */
    private static function sample(): array
    {
        return [1.0, 3.0, 2.0, 4.0, 2.5];
    }

    // ═══════════════════════════════════════════════════════════════
    // Null color (finding sugar-dashboard-044)
    // ═══════════════════════════════════════════════════════════════

    public function testRenderWithNullColorPaintsUncolored(): void
    {
        $rendered = SparkArea::new(self::sample())->withColor(null)->render();

        // Must not throw and must not emit any SGR sequence — neither an
        // open nor a lone reset (RenderBar rule).
        $this->assertDoesNotMatchRegularExpression('/\x1b\[/', $rendered);
        $this->assertStringContainsString('▄', $rendered);
    }

    public function testRenderWithNullColorViaConstructorPaintsUncolored(): void
    {
        $area = new SparkArea(values: self::sample(), chartHeight: 2, color: null);
        $rendered = $area->render();

        $this->assertDoesNotMatchRegularExpression('/\x1b\[/', $rendered);
    }

    public function testEmptyValuesWithNullColorRendersWithoutThrowing(): void
    {
        $rendered = (new SparkArea(values: [], chartHeight: 3, color: null))->render();

        // The empty branch short-circuits to chartHeight-1 newlines and never
        // touches the color, so it must stay uncolored and not throw.
        $this->assertSame("\n\n", $rendered);
        $this->assertDoesNotMatchRegularExpression('/\x1b\[/', $rendered);
    }

    // ═══════════════════════════════════════════════════════════════
    // Colored path stays intact
    // ═══════════════════════════════════════════════════════════════

    public function testRenderWithColorAddsAnsiCodes(): void
    {
        $rendered = SparkArea::new(self::sample())->render();

        $this->assertMatchesRegularExpression('/\x1b\[/', $rendered);
        $this->assertStringEndsWith("\x1b[0m", $rendered);
    }

    public function testWithColorRecolors(): void
    {
        $uncolored = SparkArea::new(self::sample())->withColor(null)->render();
        $colored = SparkArea::new(self::sample())
            ->withColor(Color::hex('#FF0000'))
            ->render();

        $this->assertDoesNotMatchRegularExpression('/\x1b\[/', $uncolored);
        $this->assertMatchesRegularExpression('/\x1b\[/', $colored);
    }
}
