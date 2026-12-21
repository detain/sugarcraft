<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A candlestick chart component for financial data visualization.
 *
 * Features:
 * - Open/High/Low/Close (OHLC) data display
 * - Bullish and bearish candle coloring
 * - Price scale on Y-axis
 * - Time labels on X-axis
 * - Volume bars (optional)
 *
 * Mirrors candlestick chart patterns adapted to PHP with
 * wither-style immutable setters.
 */
final class CandlestickChart implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    use ChartBorderStyle;
    use PriceAxisProjection;

    private ?int $width = null;
    private ?int $height = null;

    /** @var list<Candlestick> */
    private array $candles = [];

    private bool $showGrid = true;
    private bool $showVolume = false;
    private bool $showLabels = true;
    private ?float $minPrice = null;
    private ?float $maxPrice = null;

    public function __construct(
        private ?int $maxCandles = null,
        private ?Color $bullishColor = null,
        private ?Color $bearishColor = null,
        private ?Color $wickColor = null,
        private ?Color $gridColor = null,
        private ?Color $textColor = null,
        private ?Color $backgroundColor = null,
        private string $style = 'rounded',
    ) {}

    /**
     * Create a new candlestick chart with default styling.
     */
    public static function new(): self
    {
        return new self(
            maxCandles: null,
            bullishColor: Color::hex('#A6E3A1'),
            bearishColor: Color::hex('#F38BA8'),
            wickColor: Color::hex('#CDD6F4'),
            gridColor: Color::hex('#45475A'),
            textColor: Color::hex('#CDD6F4'),
            backgroundColor: Color::hex('#1E1E2E'),
            style: 'rounded',
        );
    }

    /**
     * Set the allocated dimensions for this candlestick chart.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Add a candlestick to the chart.
     */
    public function withCandle(Candlestick $candle): self
    {
        $clone = clone $this;
        $clone->candles[] = $candle;
        $clone->recalculatePriceRange();
        return $clone;
    }

    /**
     * Add a candlestick by parameters.
     */
    public function addCandle(string $label, float $open, float $high, float $low, float $close, ?float $volume = null): self
    {
        $candle = new Candlestick($label, $open, $high, $low, $close, null, $volume);
        return $this->withCandle($candle);
    }

    /**
     * Set all candles at once.
     *
     * @param list<Candlestick> $candles
     */
    public function withCandles(array $candles): self
    {
        $clone = clone $this;
        $clone->candles = $candles;
        $clone->recalculatePriceRange();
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
     * Show or hide volume bars.
     */
    public function withShowVolume(bool $show): self
    {
        $clone = clone $this;
        $clone->showVolume = $show;
        return $clone;
    }

    /**
     * Show or hide labels.
     */
    public function withShowLabels(bool $show): self
    {
        $clone = clone $this;
        $clone->showLabels = $show;
        return $clone;
    }

    /**
     * Set fixed price range.
     */
    public function withPriceRange(float $min, float $max): self
    {
        $clone = clone $this;
        $clone->minPrice = $min;
        $clone->maxPrice = $max;
        return $clone;
    }

    /**
     * Recalculate price range from data.
     */
    private function recalculatePriceRange(): void
    {
        if ($this->candles === []) {
            return;
        }

        $prices = [];
        foreach ($this->candles as $candle) {
            $prices[] = $candle->high;
            $prices[] = $candle->low;
        }

        $this->minPrice = min($prices);
        $this->maxPrice = max($prices);

        // Add padding
        $range = $this->maxPrice - $this->minPrice;
        if ($range > 0) {
            $this->minPrice = $this->minPrice - $range * 0.05;
            $this->maxPrice = $this->maxPrice + $range * 0.05;
        }
    }

    /**
     * Render the candlestick chart as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? 65;
        $useHeight = $this->height ?? 15;

        if ($useWidth < 25 || $useHeight < 8) {
            return '';
        }

        [$tl, $tr, $bl, $br, $h, $v] = $this->getStyleChars();

        $gridColor = $this->gridColor ?? Color::hex('#45475A');
        $textColor = $this->textColor ?? Color::hex('#CDD6F4');

        $result = '';

        // Title
        $title = 'Candlestick Chart';
        $titlePadding = intval(($useWidth - 2 - strlen($title)) / 2);
        $result .= $tl . str_repeat(' ', $titlePadding) . $title . str_repeat(' ', $useWidth - 2 - $titlePadding - strlen($title)) . $tr . "\n";

        $labelHeight = $this->showLabels ? 1 : 0;
        $chartHeight = $useHeight - 3 - $labelHeight;
        $chartWidth = $useWidth - 2;

        // Price scale on the right
        $priceScaleWidth = 8;

        // Grid lines
        if ($this->showGrid) {
            $gridLines = min($chartHeight - 1, 5);
            for ($i = 0; $i < $gridLines; $i++) {
                $y = intval($i * ($chartHeight - 1) / max(1, $gridLines - 1));
                $price = $this->maxPrice - (($this->maxPrice - $this->minPrice) * $i / max(1, $gridLines - 1));
                $priceLabel = sprintf('%6.2f', $price);
                $gridLine = str_repeat('·', $chartWidth - $priceScaleWidth - 1);
                $result .= $v . $gridLine . $v . $priceLabel . $v . "\n";
            }
        }

        // Render candles. Every candle is composed onto a plain-cell grid
        // with a per-cell colour side channel (the OHLC idiom), and each
        // SGR run is emitted exactly once at output. The take/drop splice
        // this replaces (Width::truncateAnsi + Width::dropAnsi per draw)
        // re-emitted every escape already on the row: both helpers pass
        // CSI/OSC sequences through regardless of the cell budget, so a
        // row overlapped by n candles carried 2^(n+1)-2 escapes —
        // exponential byte bloat, unbounded because nothing capped the
        // candle loop. maxCandles (rolling window over the most recent
        // candles) and the $x < $innerWidth plot-area clip bound it now.
        $candles = $this->candles;
        if ($this->maxCandles !== null) {
            $cap = max(0, $this->maxCandles);
            $total = count($candles);
            if ($total > $cap) {
                // offset by count, not -$cap: array_slice(-0) is slice(0).
                $candles = array_slice($candles, $total - $cap);
            }
        }
        $candleCount = count($candles);
        if ($candleCount === 0) {
            $result .= $v . str_repeat(' ', $chartWidth) . $v . "\n";
        } else {
            $candleWidth = max(1, intval(($chartWidth - $priceScaleWidth - 1) / $candleCount) - 1);
            $candleWidth = min(3, $candleWidth); // Cap width
            $innerWidth = $chartWidth - $priceScaleWidth - 1;

            $bullishDefault = $this->bullishColor ?? Color::hex('#A6E3A1');
            $bearishDefault = $this->bearishColor ?? Color::hex('#F38BA8');

            // Build chart rows: plain cells only, colours live in
            // $cellColors so splicing can never break a sequence.
            $grid = [];
            $cellColors = [];
            for ($i = 0; $i < $chartHeight; $i++) {
                $grid[$i] = array_fill(0, $innerWidth, ' ');
                $cellColors[$i] = array_fill(0, $innerWidth, null);
            }

            foreach ($candles as $index => $candle) {
                $x = $index * ($candleWidth + 1);
                if ($x >= $innerWidth) {
                    continue; // starts beyond the plot area — paints nothing
                }

                $isBullish = $candle->isBullish();
                $color = $candle->color ?? ($isBullish ? $bullishDefault : $bearishDefault);

                // Calculate positions (Y coordinates)
                $highY = $this->priceToY($candle->high, $chartHeight);
                $lowY = $this->priceToY($candle->low, $chartHeight);
                $openY = $this->priceToY($candle->open, $chartHeight);
                $closeY = $this->priceToY($candle->close, $chartHeight);

                // Draw wick (vertical line from low to high). SC-DD02: the
                // wick carries wickColor when one is set — the knob shipped a
                // colour in new() that nothing ever read.
                $wickColor = $this->wickColor ?? $color;
                for ($y = $lowY; $y <= $highY; $y++) {
                    $rowIndex = $chartHeight - 1 - $y;
                    if ($rowIndex >= 0 && $rowIndex < $chartHeight) {
                        $grid[$rowIndex][$x] = '│';
                        $cellColors[$rowIndex][$x] = $wickColor;
                    }
                }

                // Draw candle body
                $bodyTop = min($openY, $closeY);
                $bodyBottom = max($openY, $closeY);
                $candleChar = $isBullish ? '█' : '▓';

                for ($y = $bodyBottom; $y <= $bodyTop; $y++) {
                    $rowIndex = $chartHeight - 1 - $y;
                    if ($rowIndex >= 0 && $rowIndex < $chartHeight) {
                        for ($col = $x; $col < $x + $candleWidth && $col < $innerWidth; $col++) {
                            $grid[$rowIndex][$col] = $candleChar;
                            $cellColors[$rowIndex][$col] = $color;
                        }
                    }
                }
            }

            // Output chart rows with price scale, splicing per-cell colours
            // back in as runs (OHLC::render idiom) — one open + one reset per
            // distinct run, so the escape count is linear in the row's colour
            // runs, never in how often the row was drawn over.
            // SC-DD02: backgroundColor paints the field the candles sit on.
            // The field is opened once per row and re-opened after every
            // glyph run closes, so a row costs one open/reset pair per colour
            // transition — never one per cell.
            $bgOpen = $this->backgroundColor !== null
                ? $this->backgroundColor->toBg(ColorMode::profile())
                : '';

            foreach ($grid as $rowIndex => $cells) {
                $row = '';
                $currentColor = null;
                $styleOpen = $bgOpen !== '';
                if ($styleOpen) {
                    $row .= $bgOpen;
                }
                foreach ($cells as $col => $cell) {
                    $cellColor = $cellColors[$rowIndex][$col];
                    if ($cellColor !== $currentColor) {
                        if ($styleOpen) {
                            $row .= Ansi::reset();
                        }
                        if ($bgOpen !== '') {
                            $row .= $bgOpen;
                            $styleOpen = true;
                        }
                        if ($cellColor !== null) {
                            $row .= $cellColor->toFg(ColorMode::profile());
                            $styleOpen = true;
                        }
                        $currentColor = $cellColor;
                    }
                    $row .= $cell;
                }
                if ($styleOpen) {
                    $row .= Ansi::reset();
                }
                $priceY = $this->maxPrice - (($this->maxPrice - $this->minPrice) * $rowIndex / max(1, $chartHeight - 1));
                $priceLabel = sprintf('%6.2f', $priceY);
                $result .= $v . $row . $v . $priceLabel . $v . "\n";
            }
        }

        // SC-DD02: showVolume() paints the volume ladder under the price
        // window — one block per candle slot, binned against the loudest
        // candle. A candle whose feed carries no volume paints a gap.
        if ($this->showVolume && $candleCount > 0) {
            $result .= "\n" . $v . $this->renderVolumeRow($candles, $candleWidth, $innerWidth) . $v;
        }

        // Bottom border
        $result .= $bl . str_repeat($h, $useWidth - 2) . $br;

        return $result;
    }

    /**
     * The volume ladder: ▁..█ binned over the window's largest reading.
     *
     * @param list<Candlestick> $candles
     */
    private function renderVolumeRow(array $candles, int $candleWidth, int $innerWidth): string
    {
        $blocks = ['▁', '▂', '▃', '▄', '▅', '▆', '▇', '█'];
        $maxVolume = 0.0;
        foreach ($candles as $candle) {
            $maxVolume = max($maxVolume, (float) ($candle->volume ?? 0.0));
        }

        $row = '';
        foreach ($candles as $index => $candle) {
            $x = $index * ($candleWidth + 1);
            if ($x >= $innerWidth) {
                break;
            }
            if ($candle->volume === null || $maxVolume <= 0.0) {
                $row .= str_repeat(' ', $candleWidth) . ' ';
                continue;
            }
            $level = (int) round(($candle->volume / $maxVolume) * (count($blocks) - 1));
            $row .= str_repeat($blocks[max(0, min(count($blocks) - 1, $level))], $candleWidth) . ' ';
        }

        return \SugarCraft\Core\Util\Width::padRight($row, $innerWidth);
    }

    /**
     * Calculate the natural dimensions of this candlestick chart.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->width ?? 65;
        $height = $this->height ?? 15;

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the bullish color.
     */
    public function withBullishColor(?Color $color): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $color,
            bearishColor: $this->bearishColor,
            wickColor: $this->wickColor,
            gridColor: $this->gridColor,
            textColor: $this->textColor,
            backgroundColor: $this->backgroundColor,
            style: $this->style,
        );
    }

    /**
     * Set the bearish color.
     */
    public function withBearishColor(?Color $color): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $this->bullishColor,
            bearishColor: $color,
            wickColor: $this->wickColor,
            gridColor: $this->gridColor,
            textColor: $this->textColor,
            backgroundColor: $this->backgroundColor,
            style: $this->style,
        );
    }

    /**
     * Set the wick color.
     */
    public function withWickColor(?Color $color): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $this->bullishColor,
            bearishColor: $this->bearishColor,
            wickColor: $color,
            gridColor: $this->gridColor,
            textColor: $this->textColor,
            backgroundColor: $this->backgroundColor,
            style: $this->style,
        );
    }

    /**
     * Set the grid color.
     */
    public function withGridColor(?Color $color): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $this->bullishColor,
            bearishColor: $this->bearishColor,
            wickColor: $this->wickColor,
            gridColor: $color,
            textColor: $this->textColor,
            backgroundColor: $this->backgroundColor,
            style: $this->style,
        );
    }

    /**
     * Set the text color.
     */
    public function withTextColor(?Color $color): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $this->bullishColor,
            bearishColor: $this->bearishColor,
            wickColor: $this->wickColor,
            gridColor: $this->gridColor,
            textColor: $color,
            backgroundColor: $this->backgroundColor,
            style: $this->style,
        );
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $this->bullishColor,
            bearishColor: $this->bearishColor,
            wickColor: $this->wickColor,
            gridColor: $this->gridColor,
            textColor: $this->textColor,
            backgroundColor: $color,
            style: $this->style,
        );
    }

    /**
     * Set the border style.
     */
    public function withStyle(string $style): self
    {
        return new self(
            maxCandles: $this->maxCandles,
            bullishColor: $this->bullishColor,
            bearishColor: $this->bearishColor,
            wickColor: $this->wickColor,
            gridColor: $this->gridColor,
            textColor: $this->textColor,
            backgroundColor: $this->backgroundColor,
            style: $style,
        );
    }
}
