<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\FunnelStage, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

use SugarCraft\Core\Util\Color;

/**
 * A stage in a funnel chart.
 */
final readonly class FunnelStage
{
    public function __construct(
        public string $label,
        public float $value,
        public ?Color $color = null,
    ) {}

    /**
     * Create a copy with a different color.
     */
    public function withColor(?Color $color): self
    {
        return new FunnelStage(
            $this->label,
            $this->value,
            $color,
        );
    }
}
