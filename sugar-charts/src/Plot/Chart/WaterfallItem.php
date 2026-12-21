<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Support\UntrustedText;

final class WaterfallItem
{
    public readonly string $label;

    public function __construct(
        string $label,
        public readonly float $value,
        public readonly WaterfallBarType $type = WaterfallBarType::Positive,
        public readonly ?Color $color = null,
    ) {
        // SC-HH02: single ingress choke for a waterfall label; Waterfall's
        // addItem/withItem/withItems all build or carry these objects.
        $this->label = UntrustedText::guard($label);
    }

    public static function positive(string $label, float $value): self
    {
        return new self($label, $value, WaterfallBarType::Positive);
    }

    public static function negative(string $label, float $value): self
    {
        return new self($label, $value, WaterfallBarType::Negative);
    }

    public static function total(string $label, float $value): self
    {
        return new self($label, $value, WaterfallBarType::Total);
    }

    public static function subtotal(string $label, float $value): self
    {
        return new self($label, $value, WaterfallBarType::Subtotal);
    }
}