<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Support\UntrustedText;

/**
 * A stage in a funnel chart.
 */
final readonly class FunnelStage
{
    public string $label;

    public function __construct(
        string $label,
        public float $value,
        public ?Color $color = null,
    ) {
        // SC-HH02: single ingress choke for a stage label. Every path
        // (Funnel::addStage / withStage / withStages) lands here exactly
        // once, so the sweep lives here and not in the funnel itself.
        $this->label = UntrustedText::guard($label);
    }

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
