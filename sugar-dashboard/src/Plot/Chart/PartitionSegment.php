<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\PartitionSegment, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

use SugarCraft\Core\Util\Color;

final class PartitionSegment
{
    /** @var list<PartitionSegment> */
    public array $children = [];

    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly float $value,
        public readonly ?Color $color = null,
    ) {}

    /**
     * @param list<PartitionSegment> $children
     */
    public function withChildren(array $children): self
    {
        $clone = clone $this;
        $clone->children = $children;
        return $clone;
    }

    public function withColor(?Color $color): self
    {
        $clone = new self($this->id, $this->label, $this->value, $color);
        $clone->children = $this->children;
        return $clone;
    }

    public function totalValue(): float
    {
        $total = $this->value;
        foreach ($this->children as $child) {
            $total += $child->totalValue();
        }
        return $total;
    }

    public function depth(): int
    {
        $maxChildDepth = 0;
        foreach ($this->children as $child) {
            $maxChildDepth = max($maxChildDepth, $child->depth());
        }
        return 1 + $maxChildDepth;
    }

}
