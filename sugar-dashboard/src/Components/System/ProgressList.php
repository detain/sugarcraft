<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\System;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Layout\HAlign;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A list component with progress indicators for each item.
 *
 * Features:
 * - Collection of items with individual progress values (0.0 to 1.0)
 * - Optional progress bar for each item
 * - Customizable progress bar colors
 * - Percentage display option
 * - Scroll handling when list exceeds height
 *
 * Mirrors progress list concepts adapted to PHP with wither-style immutable setters.
 */
final class ProgressList implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * Cell widths of the label and percentage strings. A paint with no
     * allocated width measures every label through calculateMaxWidth() and
     * then measures them all again per item in renderItem() — and the same
     * percentage string repeats across items that round to the same value
     * (finding sugar-dashboard-265). The roster is readonly, so the memo can
     * never go stale.
     *
     * @var array<string, int>
     */
    private array $cellWidths = [];

    /**
     * @internal test seam — counts real Width::string calls, never production logic.
     */
    private static int $measurements = 0;

    /**
     * @param list<array{label: string, progress: float, color: Color|null}> $items
     */
    public function __construct(
        private readonly array $items,
        private readonly bool $showProgressBars = true,
        private readonly bool $showPercentages = true,
        private readonly int $progressBarWidth = 20,
        private readonly HAlign $labelAlign = HAlign::Left,
    ) {}

    /**
     * Create a new progress list with the given items.
     *
     * @param list<array{label: string, progress?: float, color?: Color|null}> $items
     */
    public static function new(array $items): self
    {
        $normalizedItems = array_map(function (array $item): array {
            return [
                'label' => $item['label'],
                'progress' => max(0.0, min(1.0, $item['progress'] ?? 0.0)),
                'color' => $item['color'] ?? Color::hex('#874BFD'),
            ];
        }, $items);

        return new self(
            items: $normalizedItems,
            showProgressBars: true,
            showPercentages: true,
            progressBarWidth: 20,
            labelAlign: HAlign::Left,
        );
    }

    /**
     * Set the allocated dimensions for this list.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the progress list.
     */
    public function render(): string
    {
        $items = $this->items;

        if ($items === []) {
            return '';
        }

        $useWidth = $this->width ?? $this->calculateMaxWidth($items);
        $useHeight = $this->height ?? count($items);

        $result = [];
        $visibleItems = array_slice($items, 0, $useHeight);

        foreach ($visibleItems as $item) {
            $line = $this->renderItem($item, $useWidth);
            $result[] = $line;
        }

        // Pad with empty lines if needed
        $resultCount = count($result);
        while ($resultCount < $useHeight) {
            $result[] = str_repeat(' ', $useWidth);
            $resultCount++;
        }

        return implode("\n", array_slice($result, 0, $useHeight));
    }

    /**
     * Render a single progress list item.
     */
    private function renderItem(array $item, int $width): string
    {
        $label = $item['label'];
        $progress = $item['progress'];
        $color = $item['color'];

        if ($this->showProgressBars) {
            $progressStr = $this->renderProgressBar($progress, $color);
            $percentageStr = $this->showPercentages
                ? sprintf(' %d%%', (int) round($progress * 100))
                : '';

            $labelWidth = $this->measure($label);
            $progressWidth = $this->progressBarWidth;
            $percentageWidth = $this->measure($percentageStr);
            $availableForLabel = $width - $progressWidth - $percentageWidth - 2; // -2 for space between

            if ($availableForLabel < $labelWidth && $availableForLabel > 3) {
                $label = Width::clipCells($label, $availableForLabel);
                $labelWidth = $this->measure($label);
            } elseif ($availableForLabel <= 3) {
                $label = '';
                $labelWidth = 0;
            }

            $labelPad = match ($this->labelAlign) {
                HAlign::Left => '',
                HAlign::Right => str_repeat(' ', max(0, $availableForLabel - $labelWidth)),
                HAlign::Center => str_repeat(' ', (int) max(0, floor(($availableForLabel - $labelWidth) / 2))),
            };

            $line = $labelPad . $label . ' ' . $progressStr . $percentageStr;

            // Pad to width
            $lineWidth = $this->measure($line);
            if ($lineWidth < $width) {
                $line .= str_repeat(' ', $width - $lineWidth);
            }

            return $line;
        }

        // No progress bars - just label with percentage
        $percentageStr = $this->showPercentages
            ? sprintf(' (%d%%)', (int) round($progress * 100))
            : '';

        $line = $label . $percentageStr;

        // Align the line
        $lineWidth = $this->measure($line);
        if ($lineWidth < $width) {
            $padding = $width - $lineWidth;
            $line = match ($this->labelAlign) {
                HAlign::Left => $line . str_repeat(' ', $padding),
                HAlign::Right => str_repeat(' ', $padding) . $line,
                HAlign::Center => str_repeat(' ', (int) floor($padding / 2)) . $line . str_repeat(' ', (int) ceil($padding / 2)),
            };
        } elseif ($lineWidth > $width) {
            $line = Width::clipCells($line, $width);
        }

        return $line;
    }

    /**
     * Render a progress bar.
     */
    private function renderProgressBar(float $progress, ?Color $color): string
    {
        $filledWidth = (int) round($progress * $this->progressBarWidth);
        $emptyWidth = $this->progressBarWidth - $filledWidth;

        $result = '[';

        if ($color !== null && $filledWidth > 0) {
            $result .= $color->toFg(ColorMode::profile());
        }

        $result .= str_repeat('█', max(0, $filledWidth));

        if ($color !== null) {
            $result .= Ansi::reset();
        }

        $result .= str_repeat('░', max(0, $emptyWidth));
        $result .= ']';

        return $result;
    }

    /**
     * Calculate the maximum width among all items.
     */
    private function calculateMaxWidth(array $items): int
    {
        $maxWidth = 0;

        foreach ($items as $item) {
            $label = $item['label'];
            $progress = $item['progress'];
            $percentageStr = $this->showPercentages
                ? sprintf(' %d%%', (int) round($progress * 100))
                : '';

            $labelWidth = $this->measure($label);
            $progressWidth = $this->showProgressBars ? $this->progressBarWidth + 2 : 0; // +2 for brackets
            $percentageWidth = $this->measure($percentageStr);

            $totalWidth = $labelWidth + $progressWidth + $percentageWidth + 2; // +2 for space between

            if ($totalWidth > $maxWidth) {
                $maxWidth = $totalWidth;
            }
        }

        return $maxWidth;
    }

    /**
     * Measured cell width of one string, memoized per instance.
     */
    private function measure(string $cell): int
    {
        if (!array_key_exists($cell, $this->cellWidths)) {
            self::$measurements++;
            $this->cellWidths[$cell] = Width::string($cell);
        }

        return $this->cellWidths[$cell];
    }

    /**
     * Calculate the natural dimensions of this list.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $w = $this->width ?? $this->calculateMaxWidth($this->items);
        $h = count($this->items);

        if ($this->height !== null && $this->height > 0) {
            $h = $this->height;
        }

        return [$w, $h];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the items for this list.
     *
     * @param list<array{label: string, progress?: float, color?: Color|null}> $items
     */
    public function withItems(array $items): self
    {
        $normalizedItems = array_map(function (array $item): array {
            return [
                'label' => $item['label'],
                'progress' => max(0.0, min(1.0, $item['progress'] ?? 0.0)),
                'color' => $item['color'] ?? $this->getItemColor($item),
            ];
        }, $items);

        $clone = new self(
            items: $normalizedItems,
            showProgressBars: $this->showProgressBars,
            showPercentages: $this->showPercentages,
            progressBarWidth: $this->progressBarWidth,
            labelAlign: $this->labelAlign,
        );
        $clone->width = $this->width;
        $clone->height = $this->height;
        return $clone;
    }

    /**
     * Get the default color for an item.
     */
    private function getItemColor(array $item): Color
    {
        $progress = $item['progress'] ?? 0.0;

        if ($progress >= 1.0) {
            return Color::hex('#22C55E'); // Green for complete
        } elseif ($progress >= 0.7) {
            return Color::hex('#3B82F6'); // Blue for nearly there
        } elseif ($progress >= 0.4) {
            return Color::hex('#F59E0B'); // Yellow for halfway
        } else {
            return Color::hex('#874BFD'); // Purple for just started
        }
    }

    /**
     * Show or hide progress bars.
     */
    public function withShowProgressBars(bool $show): self
    {
        $next = new self(
            items: $this->items,
            showProgressBars: $show,
            showPercentages: $this->showPercentages,
            progressBarWidth: $this->progressBarWidth,
            labelAlign: $this->labelAlign,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide percentages.
     */
    public function withShowPercentages(bool $show): self
    {
        $next = new self(
            items: $this->items,
            showProgressBars: $this->showProgressBars,
            showPercentages: $show,
            progressBarWidth: $this->progressBarWidth,
            labelAlign: $this->labelAlign,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the progress bar width.
     */
    public function withProgressBarWidth(int $width): self
    {
        $next = new self(
            items: $this->items,
            showProgressBars: $this->showProgressBars,
            showPercentages: $this->showPercentages,
            progressBarWidth: max(1, $width),
            labelAlign: $this->labelAlign,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the label alignment.
     */
    public function withLabelAlign(HAlign $align): self
    {
        $next = new self(
            items: $this->items,
            showProgressBars: $this->showProgressBars,
            showPercentages: $this->showPercentages,
            progressBarWidth: $this->progressBarWidth,
            labelAlign: $align,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}