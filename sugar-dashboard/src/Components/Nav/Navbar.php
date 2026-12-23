<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Nav;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Output\Truncate;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A horizontal navigation bar component.
 *
 * Features:
 * - Horizontal list of navigation items
 * - Each item has a label and optional icon
 * - Active item highlighting
 * - Optional brand/title section
 * - Left, center, and right item groups
 * - Customizable colors for items and active state
 * - Border bottom with customizable color
 *
 * Mirrors navbar UI concepts adapted to PHP with wither-style immutable setters.
 */
final class Navbar implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<array{label: string, icon?: string, href?: string, isActive?: bool}> $items
     */
    public function __construct(
        private readonly array $items = [],
        private readonly ?string $brand = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $activeColor = null,
        private readonly ?Color $inactiveColor = null,
        private readonly ?Color $bgColor = null,
    ) {}

    /**
     * Create a new navbar with default styling.
     *
     * Default: purple border color, active highlight.
     */
    public static function new(array $items = []): self
    {
        return new self(
            items: $items,
            brand: null,
            borderColor: Color::hex('#874BFD'),
            activeColor: Color::hex('#874BFD'),
            inactiveColor: Color::hex('#A0A0B0'),
            bgColor: null,
        );
    }

    /**
     * Create a navbar with a brand name.
     */
    public static function brand(string $brand, array $items = []): self
    {
        return new self(
            items: $items,
            brand: $brand,
            borderColor: Color::hex('#874BFD'),
            activeColor: Color::hex('#874BFD'),
            inactiveColor: Color::hex('#A0A0B0'),
            bgColor: null,
        );
    }

    /**
     * Set the allocated dimensions for this navbar.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the navbar as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? 80;
        $useWidth = max($useWidth, 1);

        // Build the navbar content
        $content = $this->buildNavbarContent($useWidth);

        // Apply background to content
        $bgPrefix = $this->bgColor !== null ? $this->bgColor->toBg(ColorMode::profile()) : '';
        $bgReset = $this->bgColor !== null ? Ansi::reset() : '';

        $lines = explode("\n", $content);
        $output = [];
        foreach ($lines as $line) {
            $lineWidth = Width::string($line);
            if ($lineWidth < $useWidth) {
                $line .= str_repeat(' ', $useWidth - $lineWidth);
            } elseif ($lineWidth > $useWidth) {
                $line = Truncate::truncate($line, $useWidth, '');
            }
            $output[] = $bgPrefix . $line . $bgReset;
        }

        // Add bottom border if borderColor is set
        if ($this->borderColor !== null) {
            $borderLine = $this->borderColor->toFg(ColorMode::profile()) . str_repeat('─', $useWidth) . Ansi::reset();
            $output[] = $borderLine;
        }

        // Apply background to border line as well
        if ($this->bgColor !== null) {
            $lastIndex = count($output) - 1;
            $output[$lastIndex] = $this->bgColor->toBg(ColorMode::profile()) . $output[$lastIndex] . Ansi::reset();
        }

        return implode("\n", $output);
    }

    /**
     * Build the navbar content string.
     */
    private function buildNavbarContent(int $width): string
    {
        if ($this->items === [] && $this->brand === null) {
            return str_repeat(' ', $width);
        }

        // Calculate available space for items
        $brandWidth = $this->brand !== null ? Width::string($this->brand) + 2 : 0;

        // Build item strings
        $itemStrings = [];
        foreach ($this->items as $item) {
            $label = $item['label'];
            $icon = $item['icon'] ?? '';
            $isActive = $item['isActive'] ?? false;

            $text = $icon !== '' ? $icon . ' ' . $label : $label;
            $itemStrings[] = [
                'text' => $text,
                'isActive' => $isActive,
                'width' => Width::string($text),
            ];
        }

        // Calculate total items width
        $totalItemsWidth = 0;
        foreach ($itemStrings as $item) {
            $totalItemsWidth += $item['width'] + 2; // +2 for spacing
        }

        // Build the navbar line
        $result = '';

        // Brand on left
        if ($this->brand !== null) {
            $result .= $this->brand;
            if ($this->borderColor !== null) {
                $result .= ' ';
            }
        }

        // Items
        foreach ($itemStrings as $i => $item) {
            if ($i > 0) {
                $result .= '  ';
            }

            if ($item['isActive'] && $this->activeColor !== null) {
                $result .= $this->activeColor->toFg(ColorMode::profile());
            } elseif (!$item['isActive'] && $this->inactiveColor !== null) {
                $result .= $this->inactiveColor->toFg(ColorMode::profile());
            }

            $result .= $item['text'];

            if ($item['isActive'] || !$item['isActive']) {
                $result .= Ansi::reset();
            }
        }

        return $result;
    }

    /**
     * Calculate the natural dimensions of this navbar.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = $this->width ?? 80;

        // Height is 1 for content, +1 for bottom border if borderColor is set
        $height = 1;
        if ($this->borderColor !== null) {
            $height = 2; // Content line + border line
        }

        return [$useWidth, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the navbar items.
     *
     * @param list<array{label: string, icon?: string, href?: string, isActive?: bool}> $items
     */
    public function withItems(array $items): self
    {
        // D-17: the allocation lives in setSize-owned fields outside
        // the ctor; rebuilds must re-apply it or the box is forgotten.
        $carried = new self(
            items: $items,
            brand: $this->brand,
            borderColor: $this->borderColor,
            activeColor: $this->activeColor,
            inactiveColor: $this->inactiveColor,
            bgColor: $this->bgColor,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the brand name.
     */
    public function withBrand(?string $brand): self
    {
        $carried = new self(
            items: $this->items,
            brand: $brand,
            borderColor: $this->borderColor,
            activeColor: $this->activeColor,
            inactiveColor: $this->inactiveColor,
            bgColor: $this->bgColor,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): self
    {
        $carried = new self(
            items: $this->items,
            brand: $this->brand,
            borderColor: $color,
            activeColor: $this->activeColor,
            inactiveColor: $this->inactiveColor,
            bgColor: $this->bgColor,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the active item color.
     */
    public function withActiveColor(?Color $color): self
    {
        $carried = new self(
            items: $this->items,
            brand: $this->brand,
            borderColor: $this->borderColor,
            activeColor: $color,
            inactiveColor: $this->inactiveColor,
            bgColor: $this->bgColor,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the inactive item color.
     */
    public function withInactiveColor(?Color $color): self
    {
        $carried = new self(
            items: $this->items,
            brand: $this->brand,
            borderColor: $this->borderColor,
            activeColor: $this->activeColor,
            inactiveColor: $color,
            bgColor: $this->bgColor,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        $carried = new self(
            items: $this->items,
            brand: $this->brand,
            borderColor: $this->borderColor,
            activeColor: $this->activeColor,
            inactiveColor: $this->inactiveColor,
            bgColor: $color,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }

    /**
     * Legacy spelling of {@see self::withBackgroundColor()}.
     *
     * @deprecated 2026-12-23 (sugar-dashboard-STEP-52, finding
     *             sugar-dashboard-135) — the color-wither vocabulary is
     *             one family in this package,
     *             `withBackgroundColor()` and `withBorderColor()`;
     *             `Bg` was the second name the same knob answered to, so
     *             no chain spelled across the library. Same-behaviour
     *             delegation, pinned by ColorWitherVocabularyTest and
     *             removable one release after this lands. Docblock-only
     *             notice, no runtime E_USER_DEPRECATED (the house in-lib
     *             window precedent).
     */
    public function withBgColor(?Color $color): self
    {
        return $this->withBackgroundColor($color);
    }

    /**
     * Mark an item as active by index.
     */
    public function withActiveItem(int $index): self
    {
        $items = array_map(function (array $item, int $i) use ($index): array {
            $item['isActive'] = $i === $index;
            return $item;
        }, $this->items, array_keys($this->items));

        $carried = new self(
            items: $items,
            brand: $this->brand,
            borderColor: $this->borderColor,
            activeColor: $this->activeColor,
            inactiveColor: $this->inactiveColor,
            bgColor: $this->bgColor,
        );
        if ($this->width !== null && $this->height !== null) {
            return $carried->setSize($this->width, $this->height);
        }
        return $carried;
    }
}
