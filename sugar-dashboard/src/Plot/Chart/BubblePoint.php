<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\BubblePoint, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

use SugarCraft\Core\Util\Color;

final class BubblePoint
{
    public function __construct(
        public readonly string $label,
        public readonly float $x,
        public readonly float $y,
        public readonly float $size,
        public readonly ?Color $color = null,
        public readonly ?string $category = null,
    ) {}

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
