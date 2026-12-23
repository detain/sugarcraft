<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\Drawable;
use SugarCraft\Charts\Plot\Foundation\Theme;

/**
 * A vertical stack layout component with alignment options.
 *
 * Arranges items vertically with alignment options (left, center, right).
 * Each item takes its natural width, and items can be aligned within
 * the allocated width.
 *
 * Mirrors VStack layout concepts adapted to PHP with wither-style immutable setters.
 */
final class VStack implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<\SugarCraft\Charts\Plot\Foundation\Item> $items
     */
    public function __construct(
        private readonly array $items = [],
        private readonly int $spacing = 0,
        private readonly HAlign $alignment = HAlign::Left,
    ) {}

    /**
     * Create a new vertical stack with default styling (left-aligned).
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item ...$items): self
    {
        return new self(
            items: $items,
            spacing: 0,
            alignment: HAlign::Left,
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
            alignment: HAlign::Left,
        );
    }

    /**
     * Create a vertically centered stack (items centered horizontally).
     */
    public static function centered(\SugarCraft\Charts\Plot\Foundation\Item ...$items): self
    {
        return new self(
            items: $items,
            spacing: 0,
            alignment: HAlign::Center,
        );
    }

    /**
     * Create a right-aligned vertical stack.
     */
    public static function right(\SugarCraft\Charts\Plot\Foundation\Item ...$items): self
    {
        return new self(
            items: $items,
            spacing: 0,
            alignment: HAlign::Right,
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
     * Size a child for this container's channels, preferring the child's
     * own natural extent over a lying zero (finding sugar-dashboard-032;
     * see Stack::sizedFor).
     *
     * @param \SugarCraft\Charts\Plot\Foundation\Sizer $item
     * @return \SugarCraft\Charts\Plot\Foundation\Sizer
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
     * Render the stack as a string.
     */
    public function render(): string
    {
        if ($this->items === []) {
            return '';
        }

        $useWidth = $this->getWidth();
        $results = [];

        foreach ($this->items as $item) {
            if ($item instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                // No lying zeros down the unbudgeted channel (finding
                // sugar-dashboard-032; see Stack::sizedFor for the rule).
                $item = $this->sizedFor($item, $useWidth, 0);
            }
            $results[] = $this->alignLines($item->render(), $useWidth);
        }

        $spacer = $this->spacing > 0 ? str_repeat("\n", $this->spacing) : "\n";

        return Layout::clipToHeight(implode($spacer, $results), $this->height ?? 0);
    }

    /**
     * Re-anchor each rendered line of an item inside the stack width per
     * the configured alignment (finding sugar-dashboard-022: the knob used
     * to be stored, documented and never consulted).
     *
     * Left — the default — returns the bytes untouched so sequential
     * layouts keep their exact shape; unsized stacks (width 0) likewise
     * pass through. Lines already as wide as the stack are never padded.
     */
    private function alignLines(string $block, int $stackWidth): string
    {
        if ($stackWidth <= 0 || $this->alignment === HAlign::Left) {
            return $block;
        }

        $lines = explode("\n", $block);
        foreach ($lines as $index => $line) {
            $lines[$index] = match ($this->alignment) {
                HAlign::Center => Width::padCenter($line, $stackWidth),
                HAlign::Right => Width::padLeft($line, $stackWidth),
                HAlign::Left => $line,
            };
        }

        return implode("\n", $lines);
    }

    /**
     * Get the width to use for this stack.
     */
    private function getWidth(): int
    {
        return $this->width ?? 0;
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
                $maxLineWidth = 0;
                foreach ($lines as $line) {
                    $maxLineWidth = max($maxLineWidth, Width::string($line));
                }
                $maxWidth = max($maxWidth, $maxLineWidth);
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
     * Set the items in this stack.
     *
     * @param list<\SugarCraft\Charts\Plot\Foundation\Item> $items
     */
    public function withItems(array $items): static
    {
        return $this->carried(new self(
            items: $items,
            spacing: $this->spacing,
            alignment: $this->alignment,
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
            alignment: $this->alignment,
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
            alignment: $this->alignment,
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
            alignment: $this->alignment,
        ));
    }

    /**
     * Set the horizontal alignment.
     */
    public function withAlignment(HAlign $alignment): static
    {
        return $this->carried(new self(
            items: $this->items,
            spacing: $this->spacing,
            alignment: $alignment,
        ));
    }

    /**
     * Apply a theme, fanning it down to any theme-aware children.
     *
     * Children that implement Drawable will receive the theme via withTheme().
     * Non-themed children are passed through unchanged.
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
            alignment: $this->alignment,
        ));
    }
}
