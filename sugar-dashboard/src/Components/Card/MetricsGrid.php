<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Card;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A metrics grid component for displaying a grid of stat cards.
 *
 * Features:
 * - Responsive grid layout
 * - Configurable columns
 * - Metric cards with values, labels, and trends
 * - Color-coded by metric type
 * - Compact and expanded modes
 *
 * Mirrors dashboard grid/kpi patterns adapted to PHP with wither-style immutable setters.
 */
final class MetricsGrid implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param list<MetricCard> $metrics
     */
    public function __construct(
        private readonly array $metrics = [],
        private readonly int $columns = 3,
        private readonly bool $showTrends = true,
        private readonly bool $showLabels = true,
        private readonly bool $compact = false,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $valueColor = null,
        private readonly ?Color $labelColor = null,
    ) {}

    /**
     * Create a new metrics grid.
     *
     * @param list<MetricCard> $metrics
     */
    public static function new(array $metrics = []): self
    {
        return new self(
            metrics: $metrics,
            columns: 3,
            showTrends: true,
            showLabels: true,
            compact: false,
            borderColor: Color::hex('#45475A'),
            valueColor: Color::hex('#F38BA8'),
            labelColor: Color::hex('#6C7086'),
        );
    }

    /**
     * Create a sample metrics grid for demonstration.
     */
    public static function sample(): self
    {
        return self::new([
            new MetricCard('Revenue', '$12,450', '+12%', 'up', Color::hex('#A6E3A1')),
            new MetricCard('Users', '1,234', '+5%', 'up', Color::hex('#89B4FA')),
            new MetricCard('Orders', '89', '-3%', 'down', Color::hex('#F38BA8')),
            new MetricCard('Conversion', '3.2%', '+0.5%', 'up', Color::hex('#CBA6F7')),
            new MetricCard('Avg. Time', '2m 34s', '-8%', 'down', Color::hex('#94E2D5')),
            new MetricCard('Bounce Rate', '24%', '-2%', 'down', Color::hex('#F9E2AF')),
        ]);
    }

    /**
     * Set the allocated dimensions for this grid.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Calculate the width of each card.
     */
    private function getCardWidth(): int
    {
        $useWidth = $this->width ?? 60;
        $totalGaps = $this->columns - 1;
        $gapWidth = 2;
        return intval(($useWidth - ($totalGaps * $gapWidth)) / $this->columns);
    }

    /**
     * Render the metrics grid.
     */
    public function render(): string
    {
        if (empty($this->metrics)) {
            return '';
        }

        $cardWidth = $this->getCardWidth();
        $numMetrics = count($this->metrics);
        $numRows = intval(ceil($numMetrics / $this->columns));

        $result = '';

        for ($row = 0; $row < $numRows; $row++) {
            $rowLines = [];

            // Collect cards for this row
            $rowCards = [];
            for ($col = 0; $col < $this->columns; $col++) {
                $index = $row * $this->columns + $col;
                if ($index < $numMetrics) {
                    $rowCards[] = $this->metrics[$index];
                } else {
                    $rowCards[] = null;
                }
            }

            // Determine how many lines this row needs
            $maxLines = 1;
            if ($this->showLabels) {
                $maxLines++;
            }
            if ($this->showTrends) {
                $maxLines++;
            }

            // Render each line of the row
            for ($line = 0; $line < $maxLines; $line++) {
                $lineStr = '';

                foreach ($rowCards as $cardIndex => $card) {
                    if ($card === null) {
                        // Empty cell
                        $lineStr .= str_repeat(' ', $cardWidth);
                    } else {
                        $lineStr .= $this->renderCardLine($card, $cardWidth, $line);
                    }

                    // Gap between columns
                    if ($cardIndex < $this->columns - 1) {
                        $lineStr .= '  ';
                    }
                }

                $result .= mb_substr($lineStr, 0, $this->width ?? mb_strlen($lineStr, 'UTF-8'), 'UTF-8');
                if ($line < $maxLines - 1) {
                    $result .= "\n";
                }
            }

            // Row separator (except for last row)
            if ($row < $numRows - 1) {
                $result .= "\n";
                // Separator line
                $separator = '';
                for ($col = 0; $col < $this->columns; $col++) {
                    $separator .= str_repeat('─', $cardWidth);
                    if ($col < $this->columns - 1) {
                        $separator .= '  ';
                    }
                }
                if ($this->borderColor !== null) {
                    $result .= $this->borderColor->toFg(ColorMode::profile());
                }
                $result .= $separator;
                if ($this->borderColor !== null) {
                    $result .= Ansi::reset();
                }
                $result .= "\n";
            }
        }

        return rtrim($result, "\n");
    }

    /**
     * Render a single line of a card.
     */
    private function renderCardLine(MetricCard $card, int $width, int $lineIndex): string
    {
        $valueColor = $this->valueColor ?? $card->color ?? Color::hex('#F38BA8');
        $labelColor = $this->labelColor ?? Color::hex('#6C7086');

        $content = match ($lineIndex) {
            0 => $this->renderCardValue($card, $width, $valueColor),
            1 => $this->showLabels ? $this->renderCardLabel($card, $width, $labelColor) : str_repeat(' ', $width),
            2 => $this->showTrends ? $this->renderCardTrend($card, $width) : str_repeat(' ', $width),
            default => str_repeat(' ', $width),
        };

        // Pad or truncate to card width (cells; ANSI-aware)
        $contentLen = Width::string($content);
        if ($contentLen > $width) {
            return Width::truncateAnsi($content, $width);
        }
        return Width::padLeft($content, $width);
    }

    /**
     * Render the value line of a card.
     */
    private function renderCardValue(MetricCard $card, int $width, Color $color): string
    {
        $value = $card->value ?? '';
        $valueLen = Width::string($value);

        if ($valueLen > $width - 2) {
            return Width::clipCells($value, $width - 2);
        }

        return $color->toFg(ColorMode::profile()) . Width::padLeft($value, $width) . Ansi::reset();
    }

    /**
     * Render the label line of a card.
     */
    private function renderCardLabel(MetricCard $card, int $width, Color $color): string
    {
        $label = $card->label ?? '';
        $labelLen = Width::string($label);

        if ($labelLen > $width) {
            return Width::truncate($label, $width);
        }

        return $color->toFg(ColorMode::profile()) . Width::padLeft($label, $width) . Ansi::reset();
    }

    /**
     * Render the trend line of a card.
     */
    private function renderCardTrend(MetricCard $card, int $width): string
    {
        $trend = $card->trend ?? '';
        $trendValue = $card->trendValue ?? '';

        $trendStr = '';
        if ($trend === 'up') {
            $trendStr = '↑';
        } elseif ($trend === 'down') {
            $trendStr = '↓';
        }
        $trendStr .= ' ' . $trendValue;

        $trendColor = match ($trend) {
            'up' => Color::hex('#A6E3A1'),
            'down' => Color::hex('#F38BA8'),
            default => Color::hex('#6C7086'),
        };

        $trendLen = Width::string($trendStr);
        if ($trendLen > $width) {
            $trendStr = Width::clipCells($trendStr, $width);
        }

        return $trendColor->toFg(ColorMode::profile()) . Width::padLeft($trendStr, $width) . Ansi::reset();
    }

    /**
     * Calculate the natural dimensions of this grid.
     *
     * @return array{0:int, 1:int} [width, height]
     */
    public function innerSize(): array
    {
        if (empty($this->metrics)) {
            return [0, 0];
        }

        $cardWidth = $this->getCardWidth();
        $totalGaps = $this->columns - 1;
        $gapWidth = 2;

        $width = ($cardWidth * $this->columns) + ($totalGaps * $gapWidth);

        $numMetrics = count($this->metrics);
        $numRows = intval(ceil($numMetrics / $this->columns));

        $linesPerCard = 1;
        if ($this->showLabels) {
            $linesPerCard++;
        }
        if ($this->showTrends) {
            $linesPerCard++;
        }

        $height = ($numRows * $linesPerCard) + max(0, $numRows - 1); // +1 for separators between rows

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the metrics.
     *
     * @param list<MetricCard> $metrics
     */
    public function withMetrics(array $metrics): self
    {
        $next = new self(
            metrics: $metrics,
            columns: $this->columns,
            showTrends: $this->showTrends,
            showLabels: $this->showLabels,
            compact: $this->compact,
            borderColor: $this->borderColor,
            valueColor: $this->valueColor,
            labelColor: $this->labelColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the number of columns.
     */
    public function withColumns(int $columns): self
    {
        $next = new self(
            metrics: $this->metrics,
            columns: max(1, $columns),
            showTrends: $this->showTrends,
            showLabels: $this->showLabels,
            compact: $this->compact,
            borderColor: $this->borderColor,
            valueColor: $this->valueColor,
            labelColor: $this->labelColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide trends.
     */
    public function withShowTrends(bool $show): self
    {
        $next = new self(
            metrics: $this->metrics,
            columns: $this->columns,
            showTrends: $show,
            showLabels: $this->showLabels,
            compact: $this->compact,
            borderColor: $this->borderColor,
            valueColor: $this->valueColor,
            labelColor: $this->labelColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide labels.
     */
    public function withShowLabels(bool $show): self
    {
        $next = new self(
            metrics: $this->metrics,
            columns: $this->columns,
            showTrends: $this->showTrends,
            showLabels: $show,
            compact: $this->compact,
            borderColor: $this->borderColor,
            valueColor: $this->valueColor,
            labelColor: $this->labelColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set compact mode.
     */
    public function withCompact(bool $compact): self
    {
        $next = new self(
            metrics: $this->metrics,
            columns: $this->columns,
            showTrends: $this->showTrends,
            showLabels: $this->showLabels,
            compact: $compact,
            borderColor: $this->borderColor,
            valueColor: $this->valueColor,
            labelColor: $this->labelColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
