<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Foundation;

use InvalidArgumentException;
use SugarCraft\Charts\Plot\Foundation\Style;
use SugarCraft\Core\Util\Color;

/**
 * A diverging color scale: one fixed center splits the range into a low
 * half and a high half, each carrying its own color, with a neutral style
 * reserved for the center itself.
 *
 * This is the good/bad counterpart to the threshold ramp, which grades one
 * direction from a floor. Metrics that can improve in BOTH directions —
 * latency deltas, balances, error rates around a target — need red and
 * green on opposite sides of the center, not a monotone gradient.
 *
 * Style selection is band-based rather than interpolated: this library
 * carries no color-blend dependency, and a diverging palette only has three
 * honest answers (below, at, above the center).
 */
final class DivergingScale
{
    /** Tolerance treating a value as sitting exactly on the center. */
    private const CENTER_EPSILON = 1e-9;

    private function __construct(
        private readonly float $min,
        private readonly float $max,
        private readonly Style $lowStyle,
        private readonly Style $midStyle,
        private readonly Style $highStyle,
    ) {}

    /**
     * @throws InvalidArgumentException when the range is empty or inverted.
     */
    public static function forRange(float $min, float $max): self
    {
        if ($min >= $max) {
            throw new InvalidArgumentException(
                'DivergingScale::forRange() requires min < max, got min=' . $min . ' max=' . $max . '.',
            );
        }

        return new self(
            min: $min,
            max: $max,
            lowStyle: new Style(foreground: Color::rgb(200, 0, 0)),
            midStyle: new Style(),
            highStyle: new Style(foreground: Color::rgb(0, 200, 0)),
        );
    }

    public function min(): float
    {
        return $this->min;
    }

    public function max(): float
    {
        return $this->max;
    }

    public function center(): float
    {
        return ($this->min + $this->max) / 2;
    }

    public function lowStyle(): Style
    {
        return $this->lowStyle;
    }

    public function midStyle(): Style
    {
        return $this->midStyle;
    }

    public function highStyle(): Style
    {
        return $this->highStyle;
    }

    public function withLowStyle(Style $style): self
    {
        return new self($this->min, $this->max, $style, $this->midStyle, $this->highStyle);
    }

    public function withMidStyle(Style $style): self
    {
        return new self($this->min, $this->max, $this->lowStyle, $style, $this->highStyle);
    }

    public function withHighStyle(Style $style): self
    {
        return new self($this->min, $this->max, $this->lowStyle, $this->midStyle, $style);
    }

    /**
     * The band a value falls in, regardless of whether it is inside the
     * declared range — out-of-range values clamp to their side, matching how
     * gauge consumers paint over-limit readings.
     */
    public function styleFor(float $value): Style
    {
        $center = $this->center();

        if (abs($value - $center) <= self::CENTER_EPSILON) {
            return $this->midStyle;
        }

        return $value < $center ? $this->lowStyle : $this->highStyle;
    }

    /**
     * A discrete swatch ramp of `$steps` styles, ordered low -> center ->
     * high. The endpoints are always the low and high colors; the style at
     * the exact middle (both middles when the step count is even) is the
     * neutral center, so the ramp reads symmetric around it.
     *
     * @return list<Style>
     * @throws InvalidArgumentException when fewer than two steps are asked.
     */
    public function ramp(int $steps): array
    {
        if ($steps < 2) {
            throw new InvalidArgumentException(
                'DivergingScale::ramp() needs at least 2 steps to show both sides, got ' . $steps . '.',
            );
        }

        $last = $steps - 1;
        $ramp = [];

        for ($position = 0; $position <= $last; $position++) {
            if ($position === 0) {
                $ramp[] = $this->lowStyle;
            } elseif ($position === $last) {
                $ramp[] = $this->highStyle;
            } elseif (abs(2 * $position - $last) <= 1) {
                $ramp[] = $this->midStyle;
            } elseif (2 * $position < $last) {
                $ramp[] = $this->lowStyle;
            } else {
                $ramp[] = $this->highStyle;
            }
        }

        return $ramp;
    }
}
