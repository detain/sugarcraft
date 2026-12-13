<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Instruments;

use SugarCraft\Charts\Plot\Foundation\Style;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;

/**
 * A one-cell trend readout: an arrow plus the signed percentage change
 * between two samples.
 *
 * The neutral band is a deliberate threshold rather than exact equality —
 * jittering meters cross zero constantly, and a flickering arrow is worse
 * than a stale one. Nothing here keeps time: callers re-render on their own
 * tick and the indicator stays a pure function of (previous, current).
 */
final class DeltaIndicator
{
    public const RISE_GLYPH = '▲';
    public const FALL_GLYPH = '▼';
    public const NEUTRAL_GLYPH = '–';

    private function __construct(
        private readonly float $current,
        private readonly float $previous,
        private readonly float $neutralThreshold,
        private readonly ?Style $riseStyle,
        private readonly ?Style $fallStyle,
        private readonly ?Style $neutralStyle,
    ) {}

    public static function new(float $current = 0.0, float $previous = 0.0): self
    {
        return new self(
            current: $current,
            previous: $previous,
            neutralThreshold: 0.0,
            riseStyle: new Style(foreground: Color::rgb(0, 200, 0)),
            fallStyle: new Style(foreground: Color::rgb(200, 0, 0)),
            neutralStyle: null,
        );
    }

    public function current(): float
    {
        return $this->current;
    }

    public function previous(): float
    {
        return $this->previous;
    }

    public function neutralThreshold(): float
    {
        return $this->neutralThreshold;
    }

    public function riseStyle(): ?Style
    {
        return $this->riseStyle;
    }

    public function fallStyle(): ?Style
    {
        return $this->fallStyle;
    }

    public function neutralStyle(): ?Style
    {
        return $this->neutralStyle;
    }

    public function withCurrent(float $current): self
    {
        return $this->derive($current, $this->previous, $this->neutralThreshold, $this->riseStyle, $this->fallStyle, $this->neutralStyle);
    }

    public function withPrevious(float $previous): self
    {
        return $this->derive($this->current, $previous, $this->neutralThreshold, $this->riseStyle, $this->fallStyle, $this->neutralStyle);
    }

    /**
     * Changes whose absolute size is at or below this bound read as neutral.
     */
    public function withNeutralThreshold(float $threshold): self
    {
        if ($threshold < 0.0) {
            throw new \InvalidArgumentException(
                "Neutral threshold must not be negative, got {$threshold}.",
            );
        }

        return $this->derive($this->current, $this->previous, $threshold, $this->riseStyle, $this->fallStyle, $this->neutralStyle);
    }

    public function withRiseStyle(?Style $style): self
    {
        return $this->derive($this->current, $this->previous, $this->neutralThreshold, $style, $this->fallStyle, $this->neutralStyle);
    }

    public function withFallStyle(?Style $style): self
    {
        return $this->derive($this->current, $this->previous, $this->neutralThreshold, $this->riseStyle, $style, $this->neutralStyle);
    }

    public function withNeutralStyle(?Style $style): self
    {
        return $this->derive(
            $this->current,
            $this->previous,
            $this->neutralThreshold,
            $this->riseStyle,
            $this->fallStyle,
            $style,
        );
    }

    public function delta(): float
    {
        return $this->current - $this->previous;
    }

    /**
     * One of 'rise', 'fall' or 'neutral' for the configured threshold.
     */
    public function direction(): string
    {
        $delta = $this->delta();
        if ($delta > $this->neutralThreshold) {
            return 'rise';
        }
        if ($delta < -$this->neutralThreshold) {
            return 'fall';
        }

        return 'neutral';
    }

    /**
     * Percentage change, or null when the baseline is zero — a percent over
     * zero is not a number, and inventing one would lie on the panel.
     */
    public function percent(): ?float
    {
        if ($this->previous === 0.0) {
            return null;
        }

        return $this->delta() / abs($this->previous) * 100.0;
    }

    public function render(): string
    {
        $direction = $this->direction();
        $glyph = match ($direction) {
            'rise' => self::RISE_GLYPH,
            'fall' => self::FALL_GLYPH,
            default => self::NEUTRAL_GLYPH,
        };
        $percent = $this->percent();
        if ($percent === null) {
            $body = $glyph . ' n/a';
        } elseif ($direction === 'neutral') {
            $body = $glyph . sprintf(' %.1f%%', $percent);
        } else {
            $body = $glyph . sprintf(' %+.1f%%', $percent);
        }

        $style = match ($direction) {
            'rise' => $this->riseStyle,
            'fall' => $this->fallStyle,
            default => $this->neutralStyle,
        };
        if ($style === null) {
            return $body;
        }

        return $style->toAnsi() . $body . Ansi::reset();
    }

    /**
     * Rendered display width, SGR bytes excluded — instruments are measured
     * before they are placed.
     */
    public function width(): int
    {
        return Width::of($this->render());
    }

    /**
     * Carries every slot explicitly — a null style means 'clear it', so no
     * sentinel can double as 'leave it alone'.
     */
    private function derive(
        float $current,
        float $previous,
        float $neutralThreshold,
        ?Style $rise,
        ?Style $fall,
        ?Style $neutral,
    ): self {
        return new self(
            current: $current,
            previous: $previous,
            neutralThreshold: $neutralThreshold,
            riseStyle: $rise,
            fallStyle: $fall,
            neutralStyle: $neutral,
        );
    }
}
