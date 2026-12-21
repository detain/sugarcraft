<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Support\UntrustedText;

final class BubblePoint
{
    public readonly string $label;
    public readonly ?string $category;

    public function __construct(
        string $label,
        public readonly float $x,
        public readonly float $y,
        public readonly float $size,
        public readonly ?Color $color = null,
        ?string $category = null,
    ) {
        // SC-HH02: single ingress choke; Bubble::addPoint/withPoint/withPoints
        // all build or carry these objects. category drives the legend too.
        $this->label = UntrustedText::guard($label);
        $this->category = $category === null ? null : UntrustedText::guard($category);
    }

    /**
     * Create a copy with a different color.
     */
    public function withColor(?Color $color): self
    {
        return new self(
            $this->label,
            $this->x,
            $this->y,
            $this->size,
            $color,
            $this->category,
        );
    }
}
