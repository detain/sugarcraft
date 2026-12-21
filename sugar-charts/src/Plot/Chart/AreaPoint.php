<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Charts\Support\UntrustedText;

final readonly class AreaPoint
{
    public string $label;

    public function __construct(
        string $label,
        public float $value,
        public ?float $y0 = null,
    ) {
        // SC-HH02: single ingress choke; Area::addPoint/withPoint/withDataPoints
        // all build or carry these objects.
        $this->label = UntrustedText::guard($label);
    }
}
