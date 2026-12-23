<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Output\Truncate;

/**
 * A centered content layout component.
 *
 * Centers its content both horizontally and vertically within
 * the allocated space. If no size is set, renders content at
 * its natural dimensions.
 *
 * Mirrors center layout concepts adapted to PHP with wither-style immutable setters.
 */
final class Center implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item $content,
        private readonly int $minWidth = 0,
        private readonly int $minHeight = 0,
    ) {}

    /**
     * Create a new centered layout with the given content.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item $content): self
    {
        return new self(
            content: $content,
            minWidth: 0,
            minHeight: 0,
        );
    }

    /**
     * Create a new centered layout with minimum dimensions.
     */
    public static function withMin(\SugarCraft\Charts\Plot\Foundation\Item $content, int $minWidth, int $minHeight): static
    {
        return new self(
            content: $content,
            minWidth: max(0, $minWidth),
            minHeight: max(0, $minHeight),
        );
    }

    /**
     * Set the allocated dimensions for this center layout.
     */
    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the centered content.
     */
    public function render(): string
    {
        $w = $this->width ?? 0;
        $h = $this->height ?? 0;

        // If no size set, return content at natural size
        if ($w <= 0 || $h <= 0) {
            return $this->content->render();
        }

        // Measure content
        $contentSize = $this->measureContent();
        $contentWidth = $contentSize['width'];
        $contentHeight = $contentSize['height'];

        // Calculate centering offsets
        $offsetX = (int) floor(max(0, $w - $contentWidth) / 2);
        $offsetY = (int) floor(max(0, $h - $contentHeight) / 2);

        // Render content at allocated size
        $sizedContent = $this->content;
        if ($sizedContent instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
            $sizedContent = $sizedContent->setSize($contentWidth, $contentHeight);
        }
        $rendered = $sizedContent->render();
        $contentLines = explode("\n", $rendered);

        // Build output grid
        $lines = [];
        for ($y = 0; $y < $h; $y++) {
            $line = str_repeat(' ', $w);

            // Check if this line has content
            $contentLineIndex = $y - $offsetY;
            if ($contentLineIndex >= 0 && $contentLineIndex < count($contentLines)) {
                $contentLine = $contentLines[$contentLineIndex];
                $contentLineWidth = Width::string($contentLine);

                // Center the content line horizontally
                $contentOffsetX = (int) floor(max(0, $w - $contentLineWidth) / 2);

                // Truncate if needed
                if ($contentLineWidth > $w) {
                    $contentLine = Truncate::truncate($contentLine, $w, '');
                    $contentLineWidth = $w;
                    $contentOffsetX = 0;
                }

                // Place content in line
                $line = str_repeat(' ', $contentOffsetX)
                    . $contentLine
                    . str_repeat(' ', max(0, $w - $contentOffsetX - $contentLineWidth));
            }

            $lines[$y] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Measure content to get its natural dimensions.
     *
     * @return array{width:int,height:int}
     */
    private function measureContent(): array
    {
        if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
            [$w, $h] = $this->content->innerSize();
            if ($w > 0 && $h > 0) {
                return ['width' => $w, 'height' => $h];
            }
        }

        $rendered = $this->content->render();
        $lines = explode("\n", $rendered);
        $width = 0;
        foreach ($lines as $line) {
            $width = max($width, Width::string($line));
        }

        return [
            'width' => max($this->minWidth, $width),
            'height' => max($this->minHeight, count($lines)),
        ];
    }

    /**
     * Calculate the natural dimensions of this layout.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $w = $this->width ?? 0;
        $h = $this->height ?? 0;

        if ($w > 0 && $h > 0) {
            return [$w, $h];
        }

        $size = $this->measureContent();
        return [$size['width'], $size['height']];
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
     * Set the minimum width.
     */
    public function withMinWidth(int $minWidth): static
    {
        return $this->carried(new self(
            content: $this->content,
            minWidth: max(0, $minWidth),
            minHeight: $this->minHeight,
        ));
    }

    /**
     * Set the minimum height.
     */
    public function withMinHeight(int $minHeight): static
    {
        return $this->carried(new self(
            content: $this->content,
            minWidth: $this->minWidth,
            minHeight: max(0, $minHeight),
        ));
    }

    /**
     * Set the content.
     */
    public function withContent(\SugarCraft\Charts\Plot\Foundation\Item $content): static
    {
        return $this->carried(new self(
            content: $content,
            minWidth: $this->minWidth,
            minHeight: $this->minHeight,
        ));
    }
}
