<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\PartitionSegment, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 *
 * STEP-79 divergence (dated 2026-12-17, finding sugar-dashboard-279): the
 * $children hardening below is Dashboard-side only — the canonical
 * sugar-charts PartitionSegment still carries the public mutable property.
 * Rendering behavior is unchanged; only the mutation surface diverges.
 */

use SugarCraft\Core\Util\Color;

/**
 * A node of a partition tree (treemap/sunburst input geometry).
 *
 * Finding sugar-dashboard-279 (STEP-79, dated 2026-12-17): $children was a
 * public mutable array behind an otherwise-readonly VO family — a caller
 * could bypass every wither with `$seg->children[] = $kid`. It is now a
 * private readonly field, written only by the constructor and
 * withChildren(), and read through the children() accessor.
 */
final class PartitionSegment
{
    /** @var list<self> */
    private readonly array $children;

    /**
     * @param list<self> $children
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly float $value,
        public readonly ?Color $color = null,
        array $children = [],
    ) {
        $this->children = $children;
    }

    /** @return list<self> */
    public function children(): array
    {
        return $this->children;
    }

    /**
     * @param list<self> $children
     */
    public function withChildren(array $children): self
    {
        return $this->mutate(children: $children);
    }

    public function withColor(?Color $color): self
    {
        return $this->mutate(color: $color, colorSet: true);
    }

    /**
     * The class's sole rebuild route (S-X06): a with*() setter names only
     * what it changes, so a field added later cannot be dropped from a
     * hand-listed wither. $colorSet is required because null is a
     * legitimate VALUE here — withColor(null) clears the color, and the
     * rebuild must not read that as "leave it". children is never null
     * (an empty tree is []), so the ?array fold is unambiguous.
     *
     * @param list<self>|null $children
     */
    private function mutate(
        ?Color $color = null,
        bool $colorSet = false,
        ?array $children = null,
    ): self {
        return new self(
            $this->id,
            $this->label,
            $this->value,
            $colorSet ? $color : $this->color,
            $children ?? $this->children,
        );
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
