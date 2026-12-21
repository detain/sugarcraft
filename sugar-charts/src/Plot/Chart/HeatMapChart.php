<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Charts\Lang;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Plot\Output\Truncate;
use SugarCraft\Charts\Support\UntrustedText;

/**
 * A heatmap component for displaying data intensity in a grid format.
 *
 * Features:
 * - 2D grid of values with color gradient
 * - Customizable color scales (sequential, diverging)
 * - Row/column labels
 * - Cell sizing and spacing
 * - Value formatting
 *
 * Mirrors heatmap patterns adapted to PHP with wither-style immutable setters.
 */
final class HeatMapChart implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    use HeatmapColorScale;

    private ?int $width = null;
    private ?int $height = null;

    /**
     * Block characters for intensity levels (low to high).
     */
    private const HEAT_BLOCKS = ['░', '▒', '▓', '█'];

    /** @var list<string>|null */
    private readonly ?array $rowLabels;
    /** @var list<string>|null */
    private readonly ?array $columnLabels;

    public function __construct(
        /**
         * 2D array of values [row][col] = value.
         * @param list<list<float>> $data
         */
        private readonly array $data,
        /**
         * @param list<string>|null $rowLabels
         */
        ?array $rowLabels = null,
        /**
         * @param list<string>|null $columnLabels
         */
        ?array $columnLabels = null,
        private readonly ?Color $lowColor = null,
        private readonly ?Color $highColor = null,
        private readonly string $scale = 'sequential',
        private readonly bool $showLabels = true,
        private readonly int $cellWidth = 1,
        private readonly int $cellHeight = 1,
    ) {
        // SC-HH02: single choke — every wither rebuilds through `new self`.
        $this->rowLabels = $rowLabels === null ? null : array_map(UntrustedText::guard(...), array_values($rowLabels));
        $this->columnLabels = $columnLabels === null ? null : array_map(UntrustedText::guard(...), array_values($columnLabels));
    }

    /**
     * Create a new heatmap.
     *
     * @param list<list<float>> $data 2D array of values, typically 0.0 to 1.0
     */
    public static function new(array $data): self
    {
        return new self(
            data: self::normalizeData($data),
            rowLabels: null,
            columnLabels: null,
            lowColor: Color::hex('#1E1E2E'),
            highColor: Color::hex('#F38BA8'),
            scale: 'sequential',
            showLabels: true,
            cellWidth: 1,
            cellHeight: 1,
        );
    }

    /**
     * Create a sample heatmap for demonstration.
     */
    public static function sample(int $rows = 5, int $cols = 7): self
    {
        $data = [];
        for ($r = 0; $r < $rows; $r++) {
            $row = [];
            for ($c = 0; $c < $cols; $c++) {
                // Generate realistic-looking activity with some variation
                $value = 0.2 + (mt_rand(0, 80) / 100);
                $row[] = max(0.0, min(1.0, $value));
            }
            $data[] = $row;
        }

        return self::new($data);
    }

    /**
     * Set the allocated dimensions for this heatmap.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Get the heat character for a given value.
     */
    private function getHeatChar(float $value): string
    {
        if ($value < 0.2) {
            return ' ';
        } elseif ($value < 0.4) {
            return self::HEAT_BLOCKS[0];
        } elseif ($value < 0.6) {
            return self::HEAT_BLOCKS[1];
        } elseif ($value < 0.8) {
            return self::HEAT_BLOCKS[2];
        } else {
            return self::HEAT_BLOCKS[3];
        }
    }

    /**
     * Render a single cell.
     */
    private function renderCell(float $value, int $cellWidth = 1): string
    {
        $char = str_repeat($this->getHeatChar($value), max(1, $cellWidth));

        if (trim($char) === '') {
            return $char;
        }

        $color = $this->interpolateColor($this->scaleRatio($value));

        if ($color !== null) {
            return $color->toFg(ColorMode::profile()) . $char . Ansi::reset();
        }

        return $char;
    }

    /**
     * SC-DD02: the scale knob. 'sequential' (the shipped default) is the
     * straight low→high ramp the trait paints; 'diverging' folds the value
     * into a 0.5 midpoint first, so both halves of the range ramp away from
     * the centre instead of across it.
     */
    private function scaleRatio(float $value): float
    {
        if ($this->scale !== 'diverging') {
            return $value;
        }

        return abs($value - 0.5) * 2.0;
    }

    /**
     * Render the heatmap.
     */
    public function render(): string
    {
        if (empty($this->data) || empty($this->data[0] ?? [])) {
            return '';
        }

        $rows = count($this->data);
        $cols = count($this->data[0]);

        $result = '';

        // SC-DD02: cellWidth/cellHeight scale the painted glyph, so a coarse
        // grid reads as chunky cells instead of a 1-cell mosaic.
        $cellWidth = max(1, $this->cellWidth);
        $cellHeight = max(1, $this->cellHeight);

        // Column labels header
        if ($this->showLabels && $this->columnLabels !== null) {
            $labelRow = str_repeat(' ', 4); // Row label space
            for ($c = 0; $c < $cols; $c++) {
                $label = $this->columnLabels[$c] ?? '';
                // 2-cell slot + 1 separator. The `%-2s`/`mb_substr` pair this
                // replaced padded bytes and cut codepoints, so '日本' took 5
                // cells where 'US' took 3 and the header drifted off its
                // columns (sugar-charts-009).
                $labelRow .= Truncate::fit($label, 2 * $cellWidth) . str_repeat(' ', $cellWidth);
            }
            $result .= $labelRow . "\n";
        }

        // Render each row
        for ($r = 0; $r < $rows; $r++) {
            $row = '';

            // Row label
            if ($this->showLabels && $this->rowLabels !== null) {
                $label = $this->rowLabels[$r] ?? '';
                // 3-cell slot + 1 separator = the 4 columns the gutter is
                // budgeted above and in innerSize(), for every script.
                $row .= Truncate::fit($label, 3 * $cellWidth) . str_repeat(' ', $cellWidth);
            }

            // Cells
            for ($c = 0; $c < $cols; $c++) {
                $value = $this->data[$r][$c] ?? 0.0;
                $row .= $this->renderCell($value, $cellWidth);
                if ($c < $cols - 1) {
                    $row .= str_repeat(' ', $cellWidth); // Gap between cells
                }
            }

            for ($band = 0; $band < $cellHeight; $band++) {
                $result .= $row . "\n";
            }
        }

        // Color scale legend
        if ($this->showLabels) {
            $result .= $this->renderLegend();
        }

        return rtrim($this->clipToAllocation($result), "\n");
    }

    /**
     * SC-DD02: hold the painted frame inside the setSize() box. Unset
     * allocations leave every row untouched, so an unsized render is
     * byte-identical to the intrinsic grid.
     */
    private function clipToAllocation(string $frame): string
    {
        $rows = explode("\n", $frame);

        $allocWidth = $this->width;
        if ($allocWidth !== null) {
            $rows = array_map(
                static fn (string $row): string => \SugarCraft\Core\Util\Width::clipCells($row, max(0, $allocWidth)),
                $rows
            );
        }

        if ($this->height !== null && $this->height < count($rows)) {
            $rows = array_slice($rows, 0, max(1, $this->height));
        }

        return implode("\n", $rows);
    }

    /**
     * Render the color legend.
     */
    private function renderLegend(): string
    {
        $legendStr = "\n";
        // SC-HH07: the scale ends are catalog text (chart.heatmap.low /
        // .high). The trailing space is layout, not prose, so it stays here
        // and no locale has to carry it.
        $legendStr .= Lang::t('chart.heatmap.low') . ' ';
        for ($i = 0; $i <= 4; $i++) {
            $value = $i / 4.0;
            if ($value < 0.2) {
                $legendStr .= ' ';
            } else {
                $legendStr .= $this->renderCell($value);
            }
            $legendStr .= ' ';
        }
        $legendStr .= Lang::t('chart.heatmap.high');

        return $legendStr;
    }

    /**
     * Calculate the natural dimensions of this heatmap.
     *
     * @return array{0:int, 1:int} [width, height]
     */
    public function innerSize(): array
    {
        if (empty($this->data) || empty($this->data[0] ?? [])) {
            return [0, 0];
        }

        $rows = count($this->data);
        $cols = count($this->data[0]);

        $colLabelWidth = $this->showLabels && $this->columnLabels !== null ? 4 : 0;
        $rowLabelWidth = $this->showLabels && $this->rowLabels !== null ? 4 : 0;

        $width = $colLabelWidth + $rowLabelWidth + $cols * 2;
        $height = $rows + ($this->showLabels ? 2 : 0); // +1 for header, +1 for legend

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set row labels.
     *
     * @param list<string>|null $labels
     */
    public function withRowLabels(?array $labels): self
    {
        return new self(
            data: $this->data,
            rowLabels: $labels,
            columnLabels: $this->columnLabels,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            scale: $this->scale,
            showLabels: $this->showLabels,
            cellWidth: $this->cellWidth,
            cellHeight: $this->cellHeight,
        );
    }

    /**
     * Set column labels.
     *
     * @param list<string>|null $labels
     */
    public function withColumnLabels(?array $labels): self
    {
        return new self(
            data: $this->data,
            rowLabels: $this->rowLabels,
            columnLabels: $labels,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            scale: $this->scale,
            showLabels: $this->showLabels,
            cellWidth: $this->cellWidth,
            cellHeight: $this->cellHeight,
        );
    }

    /**
     * Set the color scale.
     */
    public function withScale(string $scale): self
    {
        return new self(
            data: $this->data,
            rowLabels: $this->rowLabels,
            columnLabels: $this->columnLabels,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            scale: $scale,
            showLabels: $this->showLabels,
            cellWidth: $this->cellWidth,
            cellHeight: $this->cellHeight,
        );
    }

    /**
     * Set the low color.
     */
    public function withLowColor(?Color $color): self
    {
        return new self(
            data: $this->data,
            rowLabels: $this->rowLabels,
            columnLabels: $this->columnLabels,
            lowColor: $color,
            highColor: $this->highColor,
            scale: $this->scale,
            showLabels: $this->showLabels,
            cellWidth: $this->cellWidth,
            cellHeight: $this->cellHeight,
        );
    }

    /**
     * Set the high color.
     */
    public function withHighColor(?Color $color): self
    {
        return new self(
            data: $this->data,
            rowLabels: $this->rowLabels,
            columnLabels: $this->columnLabels,
            lowColor: $this->lowColor,
            highColor: $color,
            scale: $this->scale,
            showLabels: $this->showLabels,
            cellWidth: $this->cellWidth,
            cellHeight: $this->cellHeight,
        );
    }

    /**
     * Show or hide labels.
     */
    public function withShowLabels(bool $show): self
    {
        return new self(
            data: $this->data,
            rowLabels: $this->rowLabels,
            columnLabels: $this->columnLabels,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            scale: $this->scale,
            showLabels: $show,
            cellWidth: $this->cellWidth,
            cellHeight: $this->cellHeight,
        );
    }
}
