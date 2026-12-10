<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Output\Truncate;

/**
 * Advanced layout algorithm for arranging multiple items.
 *
 * Features:
 * - Horizontal and vertical layouts
 * - Flex-like distribution (grow/shrink)
 * - Gap/spacing support
 * - Alignment options
 *
 * Mirrors layout from bubble-layout/lipgloss but adapted
 * to PHP with wither-style immutable setters.
 */
final class Layout implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /**
     * @param list<LayoutItem> $children
     */
    public function __construct(
        private readonly array $children,
        private readonly LayoutDirection $direction = LayoutDirection::Horizontal,
        private readonly int $gap = 0,
        private readonly HAlign $horizontalAlign = HAlign::Left,
        private readonly VAlign $verticalAlign = VAlign::Top,
        private readonly ?int $width = null,
        private readonly ?int $height = null,
    ) {}

    /**
     * Create a new horizontal layout.
     *
     * @param list<LayoutItem> $children
     */
    public static function horizontal(array $children = []): self
    {
        return new self(
            children: $children,
            direction: LayoutDirection::Horizontal,
            gap: 0,
            horizontalAlign: HAlign::Left,
            verticalAlign: VAlign::Top,
            width: null,
            height: null,
        );
    }

    /**
     * Create a new vertical layout.
     *
     * @param list<LayoutItem> $children
     */
    public static function vertical(array $children = []): self
    {
        return new self(
            children: $children,
            direction: LayoutDirection::Vertical,
            gap: 0,
            horizontalAlign: HAlign::Left,
            verticalAlign: VAlign::Top,
            width: null,
            height: null,
        );
    }

    /**
     * Set the allocated dimensions for this layout.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        return new self(
            children: $this->children,
            direction: $this->direction,
            gap: $this->gap,
            horizontalAlign: $this->horizontalAlign,
            verticalAlign: $this->verticalAlign,
            width: $width,
            height: $height,
        );
    }

    /**
     * Render the layout and all children.
     */
    public function render(): string
    {
        if ($this->children === []) {
            return '';
        }

        if ($this->allocatedWidth() <= 0 || $this->allocatedHeight() <= 0) {
            return '';
        }

        return match ($this->direction) {
            LayoutDirection::Horizontal => $this->renderHorizontal(),
            LayoutDirection::Vertical => $this->renderVertical(),
        };
    }

    /**
     * Render children in a horizontal layout.
     */
    private function renderHorizontal(): string
    {
        $width = $this->allocatedWidth();
        $height = $this->allocatedHeight();

        if ($width <= 0 || $height <= 0) {
            return '';
        }

        // Per-pass memo (finding M-4): non-Sizer children are rendered once
        // to measure their natural size; the paint loop below reuses that
        // exact string instead of invoking render() a second time per frame.
        // Lifetime is this pass only, so stateful content still re-renders
        // freshly on the next frame.
        $renderMemo = [];
        $sizes = $this->calculateHorizontalSizes($width, $height, $renderMemo);

        // Render each child and collect lines
        $lines = array_fill(0, $height, '');
        $currentX = 0;

        foreach ($sizes as $index => $size) {
            $child = $this->children[$index];
            $childWidth = $size['width'];
            $childHeight = $size['height'];

            // Set size on child if it's a Sizer
            $content = $child->content;
            if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                $content = $content->setSize($childWidth, $childHeight);
                $rendered = $content->render();
            } else {
                $rendered = $renderMemo[spl_object_id($content)] ?? $content->render();
            }

            // Split into lines
            $childLines = explode("\n", $rendered);

            // Align vertically
            $alignedLines = $this->alignVertical($childLines, $childHeight, $height, $this->verticalAlign);

            // Add to output lines with horizontal spacing
            for ($y = 0; $y < $height; $y++) {
                $lineContent = $alignedLines[$y] ?? '';
                $lineWidth = Width::string($lineContent);

                // Pad or truncate line content to child width
                if ($lineWidth < $childWidth) {
                    $lineContent .= str_repeat(' ', $childWidth - $lineWidth);
                } elseif ($lineWidth > $childWidth) {
                    $lineContent = Truncate::truncate($lineContent, $childWidth, '');
                }

                $lines[$y] .= $lineContent;

                // Add gap after this child (except last)
            $childCount = count($this->children);
            if ($index < $childCount - 1 && $this->gap > 0) {
                    $lines[$y] .= str_repeat(' ', $this->gap);
                }
            }

            $currentX += $childWidth + ($index < count($this->children) - 1 ? $this->gap : 0);
        }

        return self::clipToHeight(implode("\n", $lines), $height);
    }

    /**
     * Render children in a vertical layout.
     */
    private function renderVertical(): string
    {
        $width = $this->allocatedWidth();
        $height = $this->allocatedHeight();

        if ($width <= 0 || $height <= 0) {
            return '';
        }

        // Per-pass memo (finding M-4) — see the horizontal variant.
        $renderMemo = [];
        $sizes = $this->calculateVerticalSizes($width, $height, $renderMemo);

        // Render each child and collect lines
        $lines = [];

        foreach ($sizes as $index => $size) {
            $child = $this->children[$index];
            $childWidth = $size['width'];
            $childHeight = $size['height'];

            // Set size on child if it's a Sizer
            $content = $child->content;
            if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                $content = $content->setSize($childWidth, $childHeight);
                $rendered = $content->render();
            } else {
                $rendered = $renderMemo[spl_object_id($content)] ?? $content->render();
            }

            // Split into lines
            $childLines = explode("\n", $rendered);

            // Truncate or pad lines to child width
            $alignedLines = [];
            for ($y = 0; $y < $childHeight; $y++) {
                $lineContent = $childLines[$y] ?? '';
                if (Width::string($lineContent) < $childWidth) {
                    $lineContent .= str_repeat(' ', $childWidth - Width::string($lineContent));
                } elseif (Width::string($lineContent) > $childWidth) {
                    $lineContent = Truncate::truncate($lineContent, $childWidth, '');
                }
                $alignedLines[] = $lineContent;
            }

            // Pad with empty lines if needed
            $alignedCount = count($alignedLines);
            while ($alignedCount < $childHeight) {
                $alignedLines[] = str_repeat(' ', $childWidth);
                $alignedCount++;
            }

            // Add to output
            $lines = array_merge($lines, $alignedLines);

            // Add gap after this child (except last)
            $childCount = count($this->children);
            if ($index < $childCount - 1 && $this->gap > 0) {
                for ($i = 0; $i < $this->gap; $i++) {
                    $lines[] = str_repeat(' ', $width);
                }
            }
        }

        // Apply horizontal alignment to all lines
        $result = [];
        foreach ($lines as $line) {
            $result[] = $this->alignHorizontal($line, $width, $this->horizontalAlign);
        }

        return self::clipToHeight(implode("\n", $result), $height);
    }

    /**
     * Calculate sizes for horizontal layout.
     *
     * @return list<array{width:int,height:int}>
     */
    private function calculateHorizontalSizes(int $totalWidth, int $totalHeight, array &$renderMemo = []): array
    {
        $sizes = [];
        $totalGapWidth = ($this->gap * max(0, count($this->children) - 1));
        $availableWidth = max(0, $totalWidth - $totalGapWidth);

        // Calculate flex and total weight
        $totalWeight = 0;
        $flexChildren = [];
        foreach ($this->children as $index => $child) {
            if ($child->flex > 0) {
                $totalWeight += $child->flex;
                $flexChildren[] = $index;
            }
        }

        // First pass: calculate fixed sizes and minimums
        $usedWidth = 0;
        foreach ($this->children as $index => $child) {
            if ($child->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$childWidth, $childHeight] = $child->content->innerSize();
            } else {
                // Non-Sizer: render to measure natural size (memoised for
                // this pass — the paint loop reuses the same string).
                $rendered = $renderMemo[spl_object_id($child->content)] ??= $child->content->render();
                $lines = explode("\n", $rendered);
                $childHeight = count($lines);
                $childWidth = 0;
                foreach ($lines as $line) {
                    $w = Width::string($line);
                    if ($w > $childWidth) {
                        $childWidth = $w;
                    }
                }
            }

            if ($child->flex <= 0) {
                // Fixed size - use width ratio if width is 0
                $width = $childWidth > 0 ? $childWidth : 1;
            } else {
                $width = 0; // Will be calculated based on flex
            }

            $sizes[$index] = [
                'width' => $width,
                'height' => min($childHeight, $totalHeight),
                'fixed' => $child->flex <= 0,
            ];
            $usedWidth += $width;
        }

        // Second pass: distribute flex space
        if ($totalWeight > 0 && $availableWidth > $usedWidth) {
            $flexSpace = $availableWidth - $usedWidth;
            foreach ($flexChildren as $index) {
                $child = $this->children[$index];
                $ratio = $child->flex / $totalWeight;
                $sizes[$index]['width'] = max(1, (int) floor($flexSpace * $ratio));
            }
        }

        // If still not fitting, shrink proportionally
        $totalChildWidth = array_sum(array_column($sizes, 'width'));
        if ($totalChildWidth > $availableWidth && $availableWidth > 0) {
            $scale = $availableWidth / $totalChildWidth;
            foreach ($sizes as $index => &$size) {
                $size['width'] = max(1, (int) floor($size['width'] * $scale));
            }
        }

        return $sizes;
    }

    /**
     * Calculate sizes for vertical layout.
     *
     * @return list<array{width:int,height:int}>
     */
    private function calculateVerticalSizes(int $totalWidth, int $totalHeight, array &$renderMemo = []): array
    {
        $sizes = [];
        $totalGapHeight = ($this->gap * max(0, count($this->children) - 1));
        $availableHeight = max(0, $totalHeight - $totalGapHeight);

        // Calculate flex and total weight
        $totalWeight = 0;
        $flexChildren = [];
        foreach ($this->children as $index => $child) {
            if ($child->flex > 0) {
                $totalWeight += $child->flex;
                $flexChildren[] = $index;
            }
        }

        // First pass: calculate fixed sizes
        $usedHeight = 0;
        foreach ($this->children as $index => $child) {
            if ($child->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$childWidth, $childHeight] = $child->content->innerSize();
            } else {
                // Non-Sizer: render to measure natural size (memoised for
                // this pass — the paint loop reuses the same string).
                $rendered = $renderMemo[spl_object_id($child->content)] ??= $child->content->render();
                $lines = explode("\n", $rendered);
                $childHeight = count($lines);
                $childWidth = 0;
                foreach ($lines as $line) {
                    $w = Width::string($line);
                    if ($w > $childWidth) {
                        $childWidth = $w;
                    }
                }
            }

            $height = $childHeight > 0 ? $childHeight : 1;

            $sizes[$index] = [
                'width' => min($childWidth, $totalWidth),
                'height' => $height,
                'fixed' => $child->flex <= 0,
            ];
            $usedHeight += $height;
        }

        // Second pass: distribute flex space
        if ($totalWeight > 0 && $availableHeight > $usedHeight) {
            $flexSpace = $availableHeight - $usedHeight;
            foreach ($flexChildren as $index) {
                $child = $this->children[$index];
                $ratio = $child->flex / $totalWeight;
                $sizes[$index]['height'] = max(1, (int) floor($flexSpace * $ratio));
            }
        }

        return $sizes;
    }

    /**
     * Align child lines vertically within the layout height.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    private function alignVertical(array $lines, int $childHeight, int $layoutHeight, VAlign $align): array
    {
        // D-157 (finding 219): $childHeight is the single height authority.
        // The old body measured the slack against count($lines) while the
        // content loop emitted $childHeight rows, so a child that painted
        // fewer (or more) lines than it had been allotted shifted off its
        // requested alignment. Normalize first, then split the slack.
        $content = array_fill(0, $childHeight, '');
        $take = min($childHeight, count($lines));
        for ($i = 0; $i < $take; $i++) {
            $content[$i] = $lines[$i];
        }

        $padding = max(0, $layoutHeight - $childHeight);
        if ($padding === 0) {
            return $content;
        }

        $top = match ($align) {
            VAlign::Top => 0,
            VAlign::Bottom => $padding,
            VAlign::Middle => (int) floor($padding / 2),
        };

        return array_merge(
            array_fill(0, $top, ''),
            $content,
            array_fill(0, $padding - $top, ''),
        );
    }

    /**
     * Align a line horizontally.
     */
    private function alignHorizontal(string $line, int $width, HAlign $align): string
    {
        $lineWidth = Width::string($line);

        if ($lineWidth >= $width) {
            return Truncate::truncate($line, $width, '');
        }

        $padding = $width - $lineWidth;

        return match ($align) {
            HAlign::Left => $line . str_repeat(' ', $padding),
            HAlign::Right => str_repeat(' ', $padding) . $line,
            HAlign::Center => $this->centerAlign($line, $lineWidth, $width),
        };
    }

    /**
     * Center-align a string within a width.
     */
    private function centerAlign(string $line, int $lineWidth, int $width): string
    {
        $padding = $width - $lineWidth;
        $left = (int) floor($padding / 2);
        $right = $padding - $left;

        return str_repeat(' ', $left) . $line . str_repeat(' ', $right);
    }

    /**
     * The allocated width for this layout (0 = unsized).
     */
    /**
     * Shared height discipline for render exits (finding sugar-dashboard-030):
     * a box that was given a real allocation prints exactly that many rows.
     * Content taller than the frame clips here - once, at the exit - instead
     * of stranding rows past the bottom of the frame (and past the bottom of
     * the terminal, when the box is the screen itself). A zero or unset
     * allocation is a pass-through: unallocated boxes answer with their
     * natural height, never a clipped one.
     */
    public static function clipToHeight(string $block, int $height): string
    {
        if ($height <= 0 || $block === '') {
            return $block;
        }

        $lines = explode("\n", $block);
        if (count($lines) <= $height) {
            return $block;
        }

        return implode("\n", array_slice($lines, 0, $height));
    }

    private function allocatedWidth(): int
    {
        return $this->width ?? 0;
    }

    /**
     * Get the height for this layout.
     */
    private function allocatedHeight(): int
    {
        return $this->height ?? 0;
    }

    /**
     * Calculate the natural dimensions of this layout.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        return [$this->allocatedWidth(), $this->allocatedHeight()];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the gap between children.
     */
    public function withGap(int $gap): self
    {
        return new self(
            children: $this->children,
            direction: $this->direction,
            gap: max(0, $gap),
            horizontalAlign: $this->horizontalAlign,
            verticalAlign: $this->verticalAlign,
            width: $this->width,
            height: $this->height,
        );
    }

    /**
     * Set the horizontal alignment.
     */
    public function withHorizontalAlign(HAlign $align): self
    {
        return new self(
            children: $this->children,
            direction: $this->direction,
            gap: $this->gap,
            horizontalAlign: $align,
            verticalAlign: $this->verticalAlign,
            width: $this->width,
            height: $this->height,
        );
    }

    /**
     * Set the vertical alignment.
     */
    public function withVerticalAlign(VAlign $align): self
    {
        return new self(
            children: $this->children,
            direction: $this->direction,
            gap: $this->gap,
            horizontalAlign: $this->horizontalAlign,
            verticalAlign: $align,
            width: $this->width,
            height: $this->height,
        );
    }

    /**
     * Set the direction.
     */
    public function withDirection(LayoutDirection $direction): self
    {
        return new self(
            children: $this->children,
            direction: $direction,
            gap: $this->gap,
            horizontalAlign: $this->horizontalAlign,
            verticalAlign: $this->verticalAlign,
            width: $this->width,
            height: $this->height,
        );
    }

    /**
     * Set the children.
     *
     * @param list<LayoutItem> $children
     */
    public function withChildren(array $children): self
    {
        return new self(
            children: $children,
            direction: $this->direction,
            gap: $this->gap,
            horizontalAlign: $this->horizontalAlign,
            verticalAlign: $this->verticalAlign,
            width: $this->width,
            height: $this->height,
        );
    }

    /**
     * Add a child to the layout.
     */
    public function withChild(\SugarCraft\Charts\Plot\Foundation\Item $content, int $flex = 0): self
    {
        return new self(
            children: [...$this->children, new LayoutItem($content, $flex)],
            direction: $this->direction,
            gap: $this->gap,
            horizontalAlign: $this->horizontalAlign,
            verticalAlign: $this->verticalAlign,
            width: $this->width,
            height: $this->height,
        );
    }
}
