<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout\Tile;

use SugarCraft\Charts\Plot\Foundation\Item;
use SugarCraft\Charts\Plot\Foundation\Sizer;
use SugarCraft\Charts\Plot\Foundation\SizedItem;
use SugarCraft\Charts\Plot\Foundation\Theme;

/**
 * A tile-based layout that arranges tiles horizontally or vertically.
 *
 * Based on the bubbletea tilelayout pattern.
 */
final class TileLayout implements Item, SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<Tile> $tiles
     */
    public function __construct(
        private readonly string $name = 'Root',
        private readonly Direction $direction = Direction::Horizontal,
        private readonly array $tiles = [],
        private readonly Size $baseSize = new Size(),
        private readonly int $gap = 0,
    ) {}

    public static function horizontal(string $name = 'Root'): self
    {
        return new self($name, Direction::Horizontal);
    }

    public static function vertical(string $name = 'Root'): self
    {
        return new self($name, Direction::Vertical);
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
        if ($this->tiles === []) {
            return '';
        }

        $w = $this->width ?? 0;
        $h = $this->height ?? 0;

        if ($w <= 0 || $h <= 0) {
            return '';
        }

        // Build constraints and hinters from tiles
        $constraints = [];
        $hinters = [];

        foreach ($this->tiles as $tile) {
            $size = $tile->size();
            $content = $tile->content();
            $hinters[] = $content instanceof SizeHinter ? $content : null;

            if ($this->direction === Direction::Horizontal) {
                // Horizontal: primary axis is width
                if ($size->fixedWidth !== null) {
                    $constraints[] = Constraint::fixed($size->fixedWidth);
                } elseif ($size->weight > 0) {
                    $c = Constraint::flex($size->weight);
                    if ($size->minWidth !== null) {
                        $c = $c->withMinSize($size->minWidth);
                    }
                    if ($size->maxWidth !== null) {
                        $c = $c->withMaxSize($size->maxWidth);
                    }
                    if ($size->optional) {
                        $c = $c->withOptional(true);
                    }
                    if ($size->minSizeFit) {
                        $c = $c->withMinSizeFit(true);
                    }
                    $constraints[] = $c;
                } else {
                    // Fit constraint - will query hinter for desired size
                    $c = Constraint::fit();
                    if ($size->minWidth !== null) {
                        $c = $c->withMinSize($size->minWidth);
                    }
                    if ($size->maxWidth !== null) {
                        $c = $c->withMaxSize($size->maxWidth);
                    }
                    if ($size->optional) {
                        $c = $c->withOptional(true);
                    }
                    if ($size->minSizeFit) {
                        $c = $c->withMinSizeFit(true);
                    }
                    $constraints[] = $c;
                }
            } else {
                // Vertical: primary axis is height
                if ($size->fixedHeight !== null) {
                    $constraints[] = Constraint::fixed($size->fixedHeight);
                } elseif ($size->weight > 0) {
                    $c = Constraint::flex($size->weight);
                    if ($size->minHeight !== null) {
                        $c = $c->withMinSize($size->minHeight);
                    }
                    if ($size->maxHeight !== null) {
                        $c = $c->withMaxSize($size->maxHeight);
                    }
                    if ($size->optional) {
                        $c = $c->withOptional(true);
                    }
                    if ($size->minSizeFit) {
                        $c = $c->withMinSizeFit(true);
                    }
                    $constraints[] = $c;
                } else {
                    $c = Constraint::fit();
                    if ($size->minHeight !== null) {
                        $c = $c->withMinSize($size->minHeight);
                    }
                    if ($size->maxHeight !== null) {
                        $c = $c->withMaxSize($size->maxHeight);
                    }
                    if ($size->optional) {
                        $c = $c->withOptional(true);
                    }
                    if ($size->minSizeFit) {
                        $c = $c->withMinSizeFit(true);
                    }
                    $constraints[] = $c;
                }
            }
        }

        // Resolve sizes along the primary axis
        $horizontal = $this->direction === Direction::Horizontal;
        $sizes = Resolver::resolveLinear(
            $horizontal ? $w : $h,
            $constraints,
            $this->gap,
            $hinters,
            $horizontal,
            // Finding sugar-dashboard-041: the engine now hands hinters
            // the cross-axis allocation too, so a vertical Fit measures
            // against a real width and a horizontal one against a real
            // height.
            $horizontal ? $h : $w,
        );

        // Apply resolved sizes to tiles and collect rendered views
        $views = [];

        foreach ($this->tiles as $index => $tile) {
            if ($horizontal) {
                $tileW = $sizes[$index] ?? 0;
                $tileH = $tile->size()->fixedHeight ?? $h;
            } else {
                $tileW = $tile->size()->fixedWidth ?? $w;
                $tileH = $sizes[$index] ?? 0;
            }

            $views[] = $tile->setSize($tileW, $tileH)->render();
        }

        // Finding sugar-dashboard-034: the resolver subtracts gap cells
        // from the budget but the join painted none of them, so a gapped
        // layout came back narrower (horizontal) or shorter (vertical) than
        // its allocation. Emit real spacer cells at each split; gap 0 keeps
        // the legacy joins byte-for-byte.
        $gap = max(0, $this->gap);
        if ($this->direction === Direction::Horizontal) {
            return implode(str_repeat(' ', $gap), $views);
        }

        return implode(str_repeat("\n", $gap + 1), $views);
    }

    public function innerSize(): array
    {
        return [$this->width ?? 0, $this->height ?? 0];
    }

    /**
     * @param list<Tile> $tiles
     */
    public function withTiles(array $tiles): self
    {
        // D-16: allocation lives outside the ctor; every rebuild must
        // re-apply setSize or the tiled layout silently forgets its box.
        $layout = new self(
            name: $this->name,
            direction: $this->direction,
            tiles: $tiles,
            baseSize: $this->baseSize,
            gap: $this->gap,
        );
        if ($this->width !== null && $this->height !== null) {
            return $layout->setSize($this->width, $this->height);
        }
        return $layout;
    }

    public function withDirection(Direction $direction): self
    {
        $layout = new self(
            name: $this->name,
            direction: $direction,
            tiles: $this->tiles,
            baseSize: $this->baseSize,
            gap: $this->gap,
        );
        if ($this->width !== null && $this->height !== null) {
            return $layout->setSize($this->width, $this->height);
        }
        return $layout;
    }

    public function withTile(Tile $tile): self
    {
        $layout = new self(
            name: $this->name,
            direction: $this->direction,
            tiles: [...$this->tiles, $tile],
            baseSize: $this->baseSize,
            gap: $this->gap,
        );
        if ($this->width !== null && $this->height !== null) {
            return $layout->setSize($this->width, $this->height);
        }
        return $layout;
    }

    public function withGap(int $gap): self
    {
        $layout = new self(
            name: $this->name,
            direction: $this->direction,
            tiles: $this->tiles,
            baseSize: $this->baseSize,
            gap: max(0, $gap), // finding sugar-dashboard-132
        );
        if ($this->width !== null && $this->height !== null) {
            return $layout->setSize($this->width, $this->height);
        }
        return $layout;
    }

    /**
     * Apply a theme, fanning it down to any theme-aware children.
     *
     * The fan speaks {@see ThemedTile}: every tile rebuilds itself and
     * keeps its own type. The layout must never reconstruct a child it
     * does not fully understand — the old rebuild downgraded custom
     * tiles to a bare {@see Tile} (losing name, size and subclass state)
     * and fatalled on a plain {@see BaseTile}, which has no content().
     */
    public function withTheme(Theme $theme): self
    {
        $themedTiles = [];
        foreach ($this->tiles as $tile) {
            $themedTiles[] = $tile instanceof ThemedTile ? $tile->withTheme($theme) : $tile;
        }

        $layout = new self(
            name: $this->name,
            direction: $this->direction,
            tiles: $themedTiles,
            baseSize: $this->baseSize,
            gap: $this->gap,
        );
        if ($this->width !== null && $this->height !== null) {
            return $layout->setSize($this->width, $this->height);
        }
        return $layout;
    }
}
