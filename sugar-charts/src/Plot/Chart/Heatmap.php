<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Support\UntrustedText;

/**
 * A heat map visualization component.
 *
 * Displays a 2D grid of values as colored cells with a legend.
 * Supports custom color gradients and cell sizing.
 *
 * Mirrors heat map visualization concepts adapted to PHP with wither-style immutable setters.
 *
 * Family 2 of the two same-named chart families: the sized-widget
 * `render()` door, `setSize()` first (README.md, "Which family?").
 *
 * @see \SugarCraft\Charts\Heatmap\Heatmap Same-named twin: the one-shot `view()`
 *      heatmap drawn onto a `Charts\Canvas\Canvas`.
 */
final class Heatmap implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    use HeatmapColorScale;

    /**
     * Block characters for heat levels (cold to hot).
     */
    private const HEAT_BLOCKS = ['░', '▒', '▓', '█'];

    public function __construct(
        /**
         * 2D array of values (0.0 to 1.0).
         *
         * @param list<list<float>> $data
         */
        private readonly array $data,
        private readonly bool $showLegend = true,
        private readonly bool $showValues = false,
        private readonly ?Color $lowColor = null,
        private readonly ?Color $highColor = null,
        string $rowLabelFormat = '',
        string $colLabelFormat = '',
    ) {
        // SC-HH02/SC-DD02: the two label formats are the only strings this
        // renderer owns and both paint, so the constructor is their single
        // choke (every wither rebuilds through it). A format that does not
        // carry exactly one conversion would fatal mid-paint, so it is
        // refused at the setter instead of at the row.
        $this->rowLabelFormat = self::guardLabelFormat($rowLabelFormat);
        $this->colLabelFormat = self::guardLabelFormat($colLabelFormat);
    }

    private readonly string $rowLabelFormat;

    private readonly string $colLabelFormat;

    /**
     * Sweep a sprintf label format and prove it takes the one index it is
     * handed. The empty format means "paint no gutter" and stays empty.
     */
    private static function guardLabelFormat(string $format): string
    {
        $format = UntrustedText::guard($format);
        if ($format === '') {
            return '';
        }

        $conversions = preg_match_all('/%[-+ 0]*[0-9]*(?:\.[0-9]+)?[diouxXfeEgGcs]/', $format);
        if ($conversions !== 1) {
            throw new \InvalidArgumentException(
                'Heatmap label formats must carry exactly one conversion; got ' . $conversions . ' in "' . $format . '".'
            );
        }

        return $format;
    }

    /**
     * Create a new heat map with default styling.
     *
     * @param list<list<float>> $data 2D array of values between 0.0 and 1.0
     */
    public static function new(array $data): self
    {
        return new self(
            data: self::normalizeData($data),
            showLegend: true,
            showValues: false,
            lowColor: Color::hex('#3B82F6'),   // Blue (cold)
            highColor: Color::hex('#EF4444'),  // Red (hot)
            rowLabelFormat: '',
            colLabelFormat: '',
        );
    }

    /**
     * Create a sample heat map for demonstration.
     */
    public static function sample(int $rows = 5, int $cols = 7): self
    {
        $data = [];
        for ($r = 0; $r < $rows; $r++) {
            $row = [];
            for ($c = 0; $c < $cols; $c++) {
                // Create a sample pattern (diagonal gradient)
                $value = ($r * $cols + $c) / ($rows * $cols);
                $row[] = $value;
            }
            $data[] = $row;
        }

        return self::new($data);
    }

    /**
     * Set the allocated dimensions for this heat map.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        return clone $this;
    }

    /**
     * Get the heat character for a given value.
     */
    private function getHeatChar(float $value): string
    {
        if ($value < 0.25) {
            return self::HEAT_BLOCKS[0];
        } elseif ($value < 0.5) {
            return self::HEAT_BLOCKS[1];
        } elseif ($value < 0.75) {
            return self::HEAT_BLOCKS[2];
        } else {
            return self::HEAT_BLOCKS[3];
        }
    }

    /**
     * Render a single cell.
     */
    private function renderCell(float $value): string
    {
        $char = $this->getHeatChar($value);
        $color = $this->interpolateColor($value);

        if ($color !== null) {
            return $color->toFg(ColorMode::profile()) . $char . Ansi::reset();
        }

        return $char;
    }

    /**
     * Render the heat map.
     */
    public function render(): string
    {
        if (empty($this->data) || empty($this->data[0])) {
            return '';
        }

        $_rows = count($this->data);
        $_cols = count($this->data[0]);

        $result = '';

        // SC-DD02: colLabelFormat paints a header band, rowLabelFormat a left
        // gutter; both default to '' and paint nothing, so the shipped frame
        // is unchanged.
        $cellCells = $this->showValues ? 4 : 1;
        $gutter = $this->rowLabelFormat === ''
            ? ''
            : str_repeat(' ', max(1, Width::string(sprintf($this->rowLabelFormat, $_rows - 1))));
        $gutterPad = $gutter === '' ? '' : $gutter . ' ';

        if ($this->colLabelFormat !== '') {
            $header = $gutterPad;
            for ($c = 0; $c < $_cols; $c++) {
                $header .= Width::padRight(sprintf($this->colLabelFormat, $c), $cellCells);
            }
            $result .= $header . "\n";
        }

        // Render the heat map grid
        foreach ($this->data as $_rowIndex => $row) {
            $rowStr = $gutterPad;
            foreach ($row as $value) {
                if ($this->showValues) {
                    // Show numeric value
                    $formatted = sprintf('%4.2f', $value);
                    $color = $this->interpolateColor($value);
                    if ($color !== null) {
                        $rowStr .= $color->toFg(ColorMode::profile());
                    }
                    $rowStr .= $formatted;
                    if ($color !== null) {
                        $rowStr .= Ansi::reset();
                    }
                } else {
                    $rowStr .= $this->renderCell($value);
                }
            }
            $result .= $rowStr
                . ($this->rowLabelFormat === '' ? '' : ' ' . sprintf($this->rowLabelFormat, $_rowIndex))
                . "\n";
        }

        // Add legend if enabled
        if ($this->showLegend) {
            $result .= $this->renderLegend();
        }

        return rtrim($result, "\n");
    }

    /**
     * Render the color legend.
     */
    private function renderLegend(): string
    {
        $legendStr = "\nLegend: ";

        // Render gradient bar
        for ($i = 0; $i <= 10; $i++) {
            $value = $i / 10.0;
            $legendStr .= $this->renderCell($value);
        }

        $legendStr .= ' ';
        if ($this->lowColor !== null) {
            $legendStr .= 'Low';
        }
        if ($this->lowColor !== null && $this->highColor !== null) {
            $legendStr .= ' → ';
        }
        if ($this->highColor !== null) {
            $legendStr .= 'High';
        }

        return $legendStr;
    }

    /**
     * Calculate the natural dimensions of this heat map.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        if (empty($this->data) || empty($this->data[0])) {
            return [0, 0];
        }

        $rows = count($this->data);
        $cols = count($this->data[0]);

        $gutterCells = $this->rowLabelFormat === '' ? 0 : 1 + max(1, Width::string(sprintf($this->rowLabelFormat, $rows - 1)));
        $width = ($this->showValues ? ($cols * 6) : $cols) + $gutterCells;
        $height = $rows + ($this->showLegend ? 2 : 0) + ($this->colLabelFormat === '' ? 0 : 1);

        return [$width, $height];
    }

    /**
     * Get the dimensions of the data grid.
     *
     * @return array{0:int,1:int} [rows, cols]
     */
    public function dataDimensions(): array
    {
        if (empty($this->data)) {
            return [0, 0];
        }
        return [count($this->data), count($this->data[0])];
    }

    /**
     * Get the minimum value in the data.
     */
    public function minValue(): float
    {
        $min = PHP_FLOAT_MAX;
        foreach ($this->data as $row) {
            foreach ($row as $value) {
                $min = min($min, $value);
            }
        }
        return $min === PHP_FLOAT_MAX ? 0.0 : $min;
    }

    /**
     * Get the maximum value in the data.
     */
    public function maxValue(): float
    {
        $max = PHP_FLOAT_MIN;
        foreach ($this->data as $row) {
            foreach ($row as $value) {
                $max = max($max, $value);
            }
        }
        return $max === PHP_FLOAT_MIN ? 0.0 : $max;
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Show or hide the legend.
     */
    public function withLegend(bool $show): self
    {
        return new self(
            data: $this->data,
            showLegend: $show,
            showValues: $this->showValues,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            rowLabelFormat: $this->rowLabelFormat,
            colLabelFormat: $this->colLabelFormat,
        );
    }

    /**
     * Show or hide cell values.
     */
    public function withValues(bool $show): self
    {
        return new self(
            data: $this->data,
            showLegend: $this->showLegend,
            showValues: $show,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            rowLabelFormat: $this->rowLabelFormat,
            colLabelFormat: $this->colLabelFormat,
        );
    }

    /**
     * Set the low (cold) color.
     */
    public function withLowColor(?Color $color): self
    {
        return new self(
            data: $this->data,
            showLegend: $this->showLegend,
            showValues: $this->showValues,
            lowColor: $color,
            highColor: $this->highColor,
            rowLabelFormat: $this->rowLabelFormat,
            colLabelFormat: $this->colLabelFormat,
        );
    }

    /**
     * Set the high (hot) color.
     */
    public function withHighColor(?Color $color): self
    {
        return new self(
            data: $this->data,
            showLegend: $this->showLegend,
            showValues: $this->showValues,
            lowColor: $this->lowColor,
            highColor: $color,
            rowLabelFormat: $this->rowLabelFormat,
            colLabelFormat: $this->colLabelFormat,
        );
    }

    /**
     * Set the row label format.
     */
    public function withRowLabelFormat(string $format): self
    {
        return new self(
            data: $this->data,
            showLegend: $this->showLegend,
            showValues: $this->showValues,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            rowLabelFormat: $format,
            colLabelFormat: $this->colLabelFormat,
        );
    }

    /**
     * Set the column label format.
     */
    public function withColLabelFormat(string $format): self
    {
        return new self(
            data: $this->data,
            showLegend: $this->showLegend,
            showValues: $this->showValues,
            lowColor: $this->lowColor,
            highColor: $this->highColor,
            rowLabelFormat: $this->rowLabelFormat,
            colLabelFormat: $format,
        );
    }
}
