<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\OHLCPoint, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

use SugarCraft\Core\Util\Color;

final readonly class OHLCPoint
{
    public function __construct(
        public string $label,
        public float $open,
        public float $high,
        public float $low,
        public float $close,
        public ?Color $color = null,
    ) {}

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

    public function range(): float
    {
        return $this->high - $this->low;
    }

    public function bodySize(): float
    {
        return abs($this->close - $this->open);
    }

}
