<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Charts\Lang;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Support\UntrustedText;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * A waterfall chart component for visualizing cumulative changes.
 *
 * Features:
 * - Positive and negative value bars
 * - Running total calculation
 * - Total and subtotal bars
 * - Customizable colors
 * - Connector lines between bars
 *
 * Mirrors waterfall chart patterns adapted to PHP with
 * wither-style immutable setters.
 */
final class Waterfall implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    use ChartBorderStyle;

    private ?int $width = null;
    private ?int $height = null;

    /** @var list<WaterfallItem> */
    private array $items = [];

    private bool $showConnectors = true;
    private bool $showGrid = true;
    private ?float $minValue = null;
    private ?float $maxValue = null;
    private ?string $title = null;

    public function __construct(
        private ?int $maxItems = null,
        private ?Color $positiveColor = null,
        private ?Color $negativeColor = null,
        private ?Color $totalColor = null,
        private ?Color $subtotalColor = null,
        private ?Color $gridColor = null,
        private ?Color $textColor = null,
        private ?Color $backgroundColor = null,
        private string $style = 'rounded',
    ) {}

    /**
     * Create a new waterfall chart with default styling.
     */
    public static function new(): self
    {
        return new self(
            maxItems: null,
            positiveColor: Color::hex('#A6E3A1'),
            negativeColor: Color::hex('#F38BA8'),
            totalColor: Color::hex('#89B4FA'),
            subtotalColor: Color::hex('#CBA6F7'),
            gridColor: Color::hex('#45475A'),
            textColor: Color::hex('#CDD6F4'),
            backgroundColor: Color::hex('#1E1E2E'),
            style: 'rounded',
        );
    }

    /**
     * Set the allocated dimensions for this waterfall chart.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Add an item to the chart.
     */
    public function withItem(WaterfallItem $item): self
    {
        $clone = clone $this;
        $clone->items[] = $item;
        $clone->recalculateMinMax();
        return $clone;
    }

    /**
     * Add an item by parameters.
     */
    public function addItem(string $label, float $value, WaterfallBarType $type = WaterfallBarType::Positive): self
    {
        $item = new WaterfallItem($label, $value, $type);
        return $this->withItem($item);
    }

    /**
     * Set all items at once.
     *
     * @param list<WaterfallItem> $items
     */
    public function withItems(array $items): self
    {
        $clone = clone $this;
        $clone->items = $items;
        $clone->recalculateMinMax();
        return $clone;
    }

    /**
     * Show or hide connector lines.
     */
    public function withShowConnectors(bool $show): self
    {
        $clone = clone $this;
        $clone->showConnectors = $show;
        return $clone;
    }

    /**
     * Show or hide grid.
     */
    public function withShowGrid(bool $show): self
    {
        $clone = clone $this;
        $clone->showGrid = $show;
        return $clone;
    }

    /**
     * Set fixed min/max values.
     */
    public function withValueRange(float $min, float $max): self
    {
        $clone = clone $this;
        $clone->minValue = $min;
        $clone->maxValue = $max;
        return $clone;
    }

    /**
     * Recalculate min/max values from data.
     */
    private function recalculateMinMax(): void
    {
        if ($this->items === []) {
            return;
        }

        $runningTotal = 0.0;
        $values = [];

        foreach ($this->items as $item) {
            if ($item->type === WaterfallBarType::Total || $item->type === WaterfallBarType::Subtotal) {
                $runningTotal = $item->value;
            } else {
                $runningTotal += $item->value;
            }
            $values[] = $runningTotal;
            if ($item->type !== WaterfallBarType::Total && $item->type !== WaterfallBarType::Subtotal) {
                $values[] = $item->value;
            }
        }

        $this->minValue = min($values);
        $this->maxValue = max($values);

        // Add padding
        $range = $this->maxValue - $this->minValue;
        if ($range > 0) {
            $this->minValue = $this->minValue - $range * 0.1;
            $this->maxValue = $this->maxValue + $range * 0.1;
        }
    }

    /**
     * Render the waterfall chart as a string.
     *
     * SC-HH01: the layout is row-first — one outer pass over the output
     * rows, inner over the items — so the frame is exact by construction:
     * every physical line is $useWidth cells and there are exactly
     * $useHeight of them. Bar segments are padded with Width::padRight
     * (cell-aware, unlike the str_pad this replaces, which counted bytes
     * against multibyte block glyphs and leaked "\n" inside a single
     * "line"). The gridline label column rides the same $labelWidth as
     * the header, so gridlines, header and data rows share one right
     * border column.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? 70;
        $useHeight = $this->height ?? 15;

        if ($useWidth < 25 || $useHeight < 6) {
            return '';
        }

        [$tl, $tr, $bl, $br, $h, $v] = $this->getStyleChars();

        // SC-DD02: the seven colour knobs reach the paint pass here. A run is
        // wrapped only when its colour is set, so the bare `new Waterfall()`
        // palette (all null) still draws escape-free bytes, and the probe's
        // default palette colours the frame it has always laid out.
        $profile = ColorMode::profile();
        $reset = Ansi::reset();
        $fg = static fn(?Color $c): string => $c === null ? '' : $c->toFg($profile);
        $bg = $this->backgroundColor === null ? '' : $this->backgroundColor->toBg($profile);
        $text = $fg($this->textColor);
        $grid = $fg($this->gridColor);
        $paint = static function (string $style, string $run) use ($reset): string {
            if ($run === '' || $style === '') {
                return $run;
            }

            return $style . $run . $reset;
        };
        $blank = static function (int $cells) use ($bg, $reset): string {
            $run = str_repeat(' ', max(0, $cells));

            return $bg === '' ? $run : $bg . $run . $reset;
        };

        $labelWidth = 8;
        $barAreaWidth = $useWidth - 2 - $labelWidth - 1;
        $gridLines = $this->showGrid ? min($useHeight - 5, 5) : 0;
        $dataRows = $useHeight - 3 - $gridLines;

        $rows = [];

        // Title — SC-HH07: the caption comes from the catalog now, so it is
        // cut and centred in CELLS. strlen(), which this line used, counts
        // bytes: an accented or CJK translation costs 2-4 bytes per cell and
        // would have pushed the box past the width it declares.
        $interior = $useWidth - 2;
        $title = Width::truncate($this->title ?? Lang::t('chart.waterfall.title'), $interior);
        $rows[] = $paint($grid, $tl) . $paint($text, Width::padCenter($title, $interior)) . $paint($grid, $tr);

        // Header row with labels — same catalog route, and the header rides
        // the shared $labelWidth: a long translation is cut to the column
        // instead of moving the right border SC-HH01 pinned.
        $header = Width::truncate(Lang::t('chart.waterfall.label_header'), $labelWidth);
        $rows[] = $paint($grid, $v) . $paint($text, Width::padRight($header, $labelWidth))
            . $paint($grid, $v . str_repeat('─', $barAreaWidth) . $v);

        // Grid lines — label column derived from the same $labelWidth so the
        // right border lands in the header's column.
        $minValue = $this->minValue ?? 0.0;
        $maxValue = $this->maxValue ?? 0.0;
        for ($i = 0; $i < $gridLines; $i++) {
            $labelY = $maxValue - (($maxValue - $minValue) * $i / max(1, $gridLines - 1));
            $labelStr = sprintf('%5.1f', $labelY);
            $rows[] = $paint($grid, $v)
                . $paint($text, Width::padRight(Width::truncate($labelStr, $labelWidth), $labelWidth))
                . $paint($grid, $v . str_repeat('·', $barAreaWidth) . $v);
        }

        // One vertical slot per item: [lo, hi] value extent, fill glyph and
        // truncated label, plus the running total that ends the item (the
        // connector anchor between it and the next bar).
        $bars_visible = $this->visibleItems();
        $barCount = count($bars_visible);
        $slotWidth = max(1, intdiv($barAreaWidth, max(1, $barCount)));
        $barWidth = max(1, $slotWidth - 1);
        $span = max(0.01, $maxValue - $minValue);

        /** @var list<array{lo: float, hi: float, char: string, sgr: string, label: string}> $bars */
        $bars = [];
        /** @var list<int> $connectorRows boundary index => data row, -1 when no connector */
        $connectorRows = [];
        $runningTotal = 0.0;
        foreach ($bars_visible as $index => $item) {
            $isAbsolute = $item->type === WaterfallBarType::Total || $item->type === WaterfallBarType::Subtotal;
            $start = $isAbsolute ? 0.0 : $runningTotal;
            $runningTotal = $isAbsolute ? $item->value : $runningTotal + $item->value;

            $lo = min($start, $runningTotal);
            $hi = max($start, $runningTotal);
            if ($hi - $lo < 0.001) {
                // A zero-delta bar still claims one row, so it cannot vanish.
                $hi = $lo + 0.001;
            }

            $bars[] = [
                'lo' => $lo,
                'hi' => $hi,
                'char' => $item->type === WaterfallBarType::Negative ? '▓' : '█',
                'sgr' => $fg(match ($item->type) {
                    WaterfallBarType::Positive => $this->positiveColor,
                    WaterfallBarType::Negative => $this->negativeColor,
                    WaterfallBarType::Total => $this->totalColor,
                    WaterfallBarType::Subtotal => $this->subtotalColor,
                }),
                'label' => mb_substr($item->label, 0, $labelWidth - 1),
            ];

            $connectorRows[$index] = -1;
            if ($this->showConnectors && !$isAbsolute && $index < $barCount - 1) {
                $connectorRows[$index] = max(0, min(
                    $dataRows - 1,
                    (int) floor(($maxValue - $runningTotal) * $dataRows / $span),
                ));
            }
        }

        // Data rows: outer loop over rows, inner over items — one bordered
        // line per row, bar segments concatenated and cell-padded to the
        // shared bar area.
        /** @var list<bool> $labelDrawn */
        $labelDrawn = array_fill(0, $barCount, false);
        for ($row = 0; $row < $dataRows; $row++) {
            $upper = $maxValue - $span * $row / $dataRows;
            $lower = $maxValue - $span * ($row + 1) / $dataRows;

            $lineLabel = '';
            $segment = '';
            foreach ($bars as $index => $bar) {
                $visible = $bar['lo'] < $upper && $bar['hi'] > $lower;
                // The label rides the bar's first visible row whose label
                // slot is still free; a label consumed by an occupied slot
                // stays pending so it cannot silently vanish (as the middle
                // bar's did when it started on the same row as its neighbor).
                if ($visible && !$labelDrawn[$index] && $lineLabel === '') {
                    $lineLabel = $bar['label'];
                    $labelDrawn[$index] = true;
                }
                $segment .= $visible
                    ? $paint($bar['sgr'] . $bg, str_repeat($bar['char'], $barWidth))
                    : $blank($barWidth);
                if ($index < $barCount - 1) {
                    $segment .= $connectorRows[$index] === $row
                        ? $paint($grid . $bg, '─')
                        : $blank(1);
                }
            }

            // The slots are laid out to fit the bar area (intdiv floors the
            // slot width), so the remainder is padding rather than a clip:
            // building it as a run keeps the SGR inside the line intact,
            // which Width::truncate would strip.
            $segment .= $blank($barAreaWidth - ($barCount * $barWidth + max(0, $barCount - 1)));

            $rows[] = $paint($grid, $v) . $paint($text, Width::padRight($lineLabel, $labelWidth)) . $paint($grid, $v)
                . $segment . $paint($grid, $v);
        }

        // Bottom border
        $rows[] = $paint($grid, $bl . str_repeat($h, $useWidth - 2) . $br);
        return implode("\n", $rows);
    }

    /**
     * Calculate the natural dimensions of this waterfall chart.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->width ?? 70;
        $height = $this->height ?? max(10, count($this->visibleItems()) + 5);

        return [$width, $height];
    }

    /**
     * The items the frame paints: the data list cut to `maxItems` when a cap
     * was configured.
     *
     * SC-DD02: `maxItems` arrived through the constructor and the mirror
     * builder and was written but never read, so a long series spilled past
     * the bar area instead of being windowed. The axis range still spans the
     * full data set — a window that rescaled its own axis would make the
     * capped chart lie about the values it does show.
     *
     * @return list<WaterfallItem>
     */
    private function visibleItems(): array
    {
        if ($this->maxItems === null) {
            return $this->items;
        }

        return array_slice($this->items, 0, max(0, $this->maxItems));
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the positive color.
     */
    public function withPositiveColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->positiveColor = $color;
        return $clone;
    }

    /**
     * Set the negative color.
     */
    public function withNegativeColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->negativeColor = $color;
        return $clone;
    }

    /**
     * Set the total color.
     */
    public function withTotalColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->totalColor = $color;
        return $clone;
    }

    /**
     * Set the subtotal color.
     */
    public function withSubtotalColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->subtotalColor = $color;
        return $clone;
    }

    /**
     * Set the grid color.
     */
    public function withGridColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->gridColor = $color;
        return $clone;
    }

    /**
     * Set the text color.
     */
    public function withTextColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->textColor = $color;
        return $clone;
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        $clone = clone $this;
        $clone->backgroundColor = $color;
        return $clone;
    }

    /**
     * Set the border style.
     */
    public function withStyle(string $style): self
    {
        $clone = clone $this;
        $clone->style = $style;
        return $clone;
    }

    /**
     * Set the chart title.
     *
     * Null (the default) keeps the library's own caption, translated through
     * `chart.waterfall.title` — sugar-charts-014: the string was hard-coded
     * English and no wither existed, so a localized host had no route to it
     * at all. The title row is structural to the frame and is always drawn;
     * `withTitle('')` renders an empty caption.
     */
    public function withTitle(?string $title = null): self
    {
        $clone = clone $this;
        $clone->title = $title === null ? null : UntrustedText::guard($title);
        return $clone;
    }
}