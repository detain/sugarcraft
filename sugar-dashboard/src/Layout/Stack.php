<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\Drawable;
use SugarCraft\Charts\Plot\Foundation\Theme;

/**
 * A vertical stack layout component.
 *
 * Arranges items vertically, one after another, with optional
 * spacing between items. Items are rendered in order.
 *
 * Mirrors stack layout concepts adapted to PHP with wither-style immutable setters.
 */
final class Stack implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<\SugarCraft\Charts\Plot\Foundation\Item> $items
     */
    public function __construct(
        private readonly array $items = [],
        private readonly int $spacing = 0,
    ) {}

    /**
     * Create a new vertical stack with default styling.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item ...$items): self
    {
        return new self(
            items: $items,
            spacing: 0,
        );
    }

    /**
     * Create a vertical stack with spacing between items.
     */
    public static function spaced(int $spacing, \SugarCraft\Charts\Plot\Foundation\Item ...$items): self
    {
        return new self(
            items: $items,
            spacing: max(0, $spacing),
        );
    }

    /**
     * Set the allocated dimensions for this stack.
     */
    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the stack as a string.
     */
    public function render(): string
    {
        if ($this->items === []) {
            return '';
        }

        $useWidth = $this->getWidth();
        $renderedItems = [];

        foreach ($this->items as $item) {
            if ($item instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                // Finding sugar-dashboard-032: a raw 0 used to be sent for
                // any channel the stack did not budget, and framed children
                // read it as "unallocated" - dropping their chrome. sizedFor
                // substitutes the child's measured natural extent instead;
                // boxes with no natural answer still get the old zeros.
                $item = $this->sizedFor($item, $useWidth, 0);
            }
            $renderedItems[] = $item->render();
        }

        $spacer = $this->spacing > 0 ? str_repeat("\n", $this->spacing) : "\n";

        return Layout::clipToHeight(implode($spacer, $renderedItems), $this->height ?? 0);
    }

    /**
     * Get the width to use for this stack.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        return 0; // Natural width
    }

    /**
     * Size a child for this container's channels, preferring the child's
     * own natural extent over a lying zero (finding sugar-dashboard-032).
     *
     * @template T of \SugarCraft\Charts\Plot\Foundation\Sizer
     * @param T $item
     * @return T|\SugarCraft\Charts\Plot\Foundation\Sizer
     */
    private function sizedFor(\SugarCraft\Charts\Plot\Foundation\Sizer $item, int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        if ($width > 0 && $height > 0) {
            return $item->setSize($width, $height);
        }

        if ($item instanceof \SugarCraft\Dashboard\Foundation\Measurable) {
            $natural = $item->naturalExtent($width);
        } elseif ($item instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
            $inner = $item->innerSize();
            $natural = $inner[0] > 0 ? $inner : [0, 0];
        } else {
            $natural = [0, 0];
        }

        return $item->setSize(
            $width > 0 ? $width : $natural[0],
            $height > 0 ? $height : $natural[1],
        );
    }

    /**
     * Calculate the natural dimensions of this stack.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        if ($this->items === []) {
            return [0, 0];
        }

        $maxWidth = 0;
        $totalHeight = 0;

        foreach ($this->items as $index => $item) {
            if ($item instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$w, $h] = $item->innerSize();
                $maxWidth = max($maxWidth, $w);
                $totalHeight += $h;
            } else {
                $rendered = $item->render();
                $lines = explode("\n", $rendered);
                $maxWidth = max($maxWidth, max(array_map(fn($l) => Width::string($l), $lines)));
                $totalHeight += count($lines);
            }

            // Add spacing after each item except the last
            if ($index < count($this->items) - 1) {
                $totalHeight += $this->spacing;
            }
        }

        return [$maxWidth, $totalHeight];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * D-16 (finding sugar-dashboard-012): the box is owned by setSize(), not
     * by the constructor, so every rebuild in the wither family has to put it
     * back — otherwise ->setSize(80,24)->with*() renders at natural size
     * while ->with*()->setSize(80,24) does not, and the composition order
     * decides whether the allocation survives. The GridLayout/TileLayout
     * in-lib exemplar, factored into one call because the family carries
     * eighty-odd wither sites.
     */
    private function carried(self $built): static
    {
        if ($this->width !== null && $this->height !== null) {
            return $built->setSize($this->width, $this->height);
        }

        return $built;
    }

    /**
     * Add items to the stack.
     *
     * @param list<\SugarCraft\Charts\Plot\Foundation\Item> $items
     */
    public function withItems(array $items): static
    {
        return $this->carried(new self(
            items: $items,
            spacing: $this->spacing,
        ));
    }

    /**
     * Add an item to the end of the stack.
     */
    public function withAppended(\SugarCraft\Charts\Plot\Foundation\Item $item): static
    {
        return $this->carried(new self(
            items: [...$this->items, $item],
            spacing: $this->spacing,
        ));
    }

    /**
     * Add an item to the beginning of the stack.
     */
    public function withPrepended(\SugarCraft\Charts\Plot\Foundation\Item $item): static
    {
        return $this->carried(new self(
            items: [$item, ...$this->items],
            spacing: $this->spacing,
        ));
    }

    /**
     * Set the spacing between items.
     */
    public function withSpacing(int $spacing): static
    {
        return $this->carried(new self(
            items: $this->items,
            spacing: max(0, $spacing),
        ));
    }

    /**
     * Apply a theme, fanning it down to any theme-aware children.
     */
    public function withTheme(Theme $theme): static
    {
        $themedItems = [];
        foreach ($this->items as $item) {
            if ($item instanceof Drawable) {
                $themedItems[] = $item->withTheme($theme);
            } else {
                $themedItems[] = $item;
            }
        }

        return $this->carried(new self(
            items: $themedItems,
            spacing: $this->spacing,
        ));
    }
}
