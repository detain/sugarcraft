<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A funnel chart component for displaying conversion flows.
 *
 * Features:
 * - Funnel stages with decreasing widths
 * - Optional labels and values
 * - Percentage display
 * - Customizable colors
 * - Horizontal or vertical orientation
 *
 * Mirrors funnel chart patterns adapted to PHP with wither-style immutable setters.
 */
final class FunnelChart implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<array{label: string, value: float, color?: Color|null}> $stages
     */
    public function __construct(
        private readonly array $stages,
        private readonly bool $horizontal = false,
        private readonly bool $showValues = true,
        private readonly bool $showPercentages = true,
        private readonly ?Color $defaultColor = null,
    ) {}

    /**
     * Create a new funnel chart.
     *
     * @param list<array{label: string, value: float, color?: string|Color|null}> $stages
     */
    public static function new(array $stages): self
    {
        $normalized = array_map(function (array $item): array {
            $color = $item['color'] ?? null;
            if (is_string($color)) {
                $color = Color::hex($color);
            }
            return [
                'label' => $item['label'],
                'value' => max(0.0, floatval($item['value'])),
                'color' => $color,
            ];
        }, $stages);

        return new self(
            stages: $normalized,
            horizontal: false,
            showValues: true,
            showPercentages: true,
            defaultColor: Color::hex('#89B4FA'),
        );
    }

    /**
     * Set the allocated dimensions for this chart.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Calculate the natural dimensions of this funnel chart.
     *
     * @return array{0:int, 1:int} [width, height]
     */
    public function innerSize(): array
    {
        $maxValue = 0;
        foreach ($this->stages as $stage) {
            if ($stage['value'] > $maxValue) {
                $maxValue = $stage['value'];
            }
        }

        $height = count($this->stages) * 3 + 1;
        if ($this->height !== null) {
            $height = min($height, max(1, $this->height));
        }

        return [$this->width ?? 40, $height];
    }

    /**
     * Render the funnel chart.
     */
    public function render(): string
    {
        if ($this->stages === []) {
            return '';
        }

        $maxValue = max(array_column($this->stages, 'value'));
        if ($maxValue <= 0) {
            $maxValue = 1;
        }

        $useWidth = $this->width ?? 40;

        if ($this->horizontal) {
            return $this->renderHorizontal($useWidth, $maxValue);
        }

        $result = [];
        $resultWidths = [];

        $stageCount = count($this->stages);
        for ($i = 0; $i < $stageCount; $i++) {
            $stage = $this->stages[$i];
            $value = $stage['value'];
            $label = $stage['label'];
            $color = $stage['color'] ?? $this->defaultColor;

            // Calculate width based on value ratio
            $ratio = $value / $maxValue;
            $stageWidth = max(3, (int) round($useWidth * $ratio));

            // Build funnel shape
            $colorStr = $color->toFg(ColorMode::profile());
            $topWidth = ($i === 0) ? $stageWidth : $resultWidths[$i - 1] ?? $stageWidth;

            // Ensure each stage is smaller than the one above
            $displayWidth = min($stageWidth, $topWidth - 2);

            if ($displayWidth < 3) {
                $displayWidth = 3;
            }

            // Draw stage
            $stageLine = '│' . $colorStr . str_repeat('█', $displayWidth) . Ansi::reset() . ' ' . $label;

            // Add value/percentage
            if ($this->showValues) {
                $valueStr = number_format($value);
                if ($this->showPercentages) {
                    $pct = round($ratio * 100, 1);
                    $stageLine .= ' ' . $valueStr . ' (' . $pct . '%)';
                } else {
                    $stageLine .= ' ' . $valueStr;
                }
            }

            $result[] = $stageLine;
            $resultWidths[] = $displayWidth;
        }

        // SC-DD02: the allocation clips the painted stack, so a short slot
        // never overflows the row budget the grid handed us.
        if ($this->height !== null && $this->height < count($result)) {
            $result = array_slice($result, 0, max(1, $this->height));
        }

        return implode("\n", $result);
    }

    /**
     * Transposed funnel: stages run left to right as columns whose bar height
     * shrinks with the value, centred on the vertical mid-line so the block
     * narrows into a funnel mouth. One label row, one bar row per unit of
     * height, one value row.
     */
    private function renderHorizontal(int $useWidth, float $maxValue): string
    {
        $stageCount = count($this->stages);
        $barRows = max(1, ($this->height ?? 9) - 1 - ($this->showValues ? 1 : 0));
        // Column budget leaves room for the separators so the painted rows
        // never exceed the allocated width.
        $colWidth = max(2, intdiv(max(1, $useWidth - ($stageCount - 1)), $stageCount));

        $bars = [];
        foreach ($this->stages as $stage) {
            $ratio = $stage['value'] / $maxValue;
            $barHeight = min($barRows, max(1, (int) round($barRows * $ratio)));
            $bars[] = [
                'offset' => intdiv($barRows - $barHeight, 2),
                'height' => $barHeight,
                'ratio' => $ratio,
                'stage' => $stage,
            ];
        }

        $lines = [implode(' ', array_map(
            fn (array $bar): string => $this->fitCell($bar['stage']['label'], $colWidth),
            $bars
        ))];

        for ($row = 0; $row < $barRows; $row++) {
            $cells = [];
            foreach ($bars as $bar) {
                if ($row < $bar['offset'] || $row >= $bar['offset'] + $bar['height']) {
                    $cells[] = str_repeat(' ', $colWidth);
                    continue;
                }
                $color = $bar['stage']['color'] ?? $this->defaultColor;
                $block = str_repeat('█', $colWidth);
                $cells[] = $color === null
                    ? $block
                    : $color->toFg(ColorMode::profile()) . $block . Ansi::reset();
            }
            $lines[] = implode(' ', $cells);
        }

        if ($this->showValues) {
            $lines[] = implode(' ', array_map(function (array $bar) use ($colWidth): string {
                $text = number_format($bar['stage']['value']);
                if ($this->showPercentages) {
                    $text .= ' (' . round($bar['ratio'] * 100, 1) . '%)';
                }
                return $this->fitCell($text, $colWidth);
            }, $bars));
        }

        return implode("\n", $lines);
    }

    /**
     * Clip/pad a horizontal-layout cell to the column budget (cells, not bytes).
     */
    private function fitCell(string $text, int $colWidth): string
    {
        return \SugarCraft\Core\Util\Width::padRight(
            \SugarCraft\Core\Util\Width::clipCells($text, $colWidth),
            $colWidth
        );
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set horizontal orientation.
     */
    public function withHorizontal(bool $horizontal): self
    {
        return new self(
            stages: $this->stages,
            horizontal: $horizontal,
            showValues: $this->showValues,
            showPercentages: $this->showPercentages,
            defaultColor: $this->defaultColor,
        );
    }

    /**
     * Show or hide values.
     */
    public function withShowValues(bool $show): self
    {
        return new self(
            stages: $this->stages,
            horizontal: $this->horizontal,
            showValues: $show,
            showPercentages: $this->showPercentages,
            defaultColor: $this->defaultColor,
        );
    }

    /**
     * Show or hide percentages.
     */
    public function withShowPercentages(bool $show): self
    {
        return new self(
            stages: $this->stages,
            horizontal: $this->horizontal,
            showValues: $this->showValues,
            showPercentages: $show,
            defaultColor: $this->defaultColor,
        );
    }
}
