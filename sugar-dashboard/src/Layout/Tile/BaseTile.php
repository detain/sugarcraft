<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout\Tile;

use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Charts\Plot\Foundation\Sizer;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Charts\Plot\Foundation\Theme;

/**
 * Base tile implementation.
 *
 * Intentionally NOT final: composition through extension is this class's
 * contract — {@see Tile} extends it, the themed fan ({@see ThemedTile})
 * and consumer dashboards subclass it to carry extra state, and a final
 * base would break every one of those seats. Dated ruling: 2026-11-14.
 */
class BaseTile implements Item, SizedItem, ThemedTile
{
    protected ?int $width = null;
    protected ?int $height = null;

    public function __construct(
        protected readonly string $name = '',
        protected readonly Size $size = new Size(),
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function size(): Size
    {
        return $this->size;
    }

    public function setSize(int $width, int $height): Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    public function render(): string
    {
        return '';
    }

    /**
     * Identity by default: the base tile carries no themeable content.
     *
     * Subclasses that own themeable state override this and return a
     * themed sibling of the same static type (see {@see Tile}).
     */
    public function withTheme(Theme $theme): static
    {
        return $this;
    }

    public function innerSize(): array
    {
        return [$this->width ?? 0, $this->height ?? 0];
    }
}
