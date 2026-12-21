<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Support\UntrustedText;

final class Candlestick
{
    public readonly string $label;

    public function __construct(
        string $label,
        public readonly float $open,
        public readonly float $high,
        public readonly float $low,
        public readonly float $close,
        public readonly ?Color $color = null,
        /**
         * Traded volume for the period, when the feed carries one. Null means
         * "no volume to plot": CandlestickChart::withVolume() paints nothing
         * for that candle rather than inventing a bar.
         */
        public readonly ?float $volume = null,
    ) {
        // SC-HH02: single ingress choke for a candle label; CandlestickChart's
        // addCandle/withCandle/withCandles build or carry these objects.
        $this->label = UntrustedText::guard($label);
    }

    public static function bullish(string $label, float $open, float $high, float $low, float $close): self
    {
        return new self($label, $open, $high, $low, $close, Color::hex('#A6E3A1'));
    }

    public static function bearish(string $label, float $open, float $high, float $low, float $close): self
    {
        return new self($label, $open, $high, $low, $close, Color::hex('#F38BA8'));
    }

    public function isBullish(): bool
    {
        return $this->close >= $this->open;
    }

    /**
     * The same candle with a volume reading (SC-DD02: the chart's showVolume
     * knob needed a value object that could carry one).
     */
    public function withVolume(?float $volume): self
    {
        return new self(
            $this->label,
            $this->open,
            $this->high,
            $this->low,
            $this->close,
            $this->color,
            $volume,
        );
    }
}
