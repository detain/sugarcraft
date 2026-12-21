<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\System;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A simple horizontal progress bar component.
 *
 * Features:
 * - Displays progress as filled bar with percentage
 * - Customizable width, filled/empty characters, and colors
 * - Optional percentage label positioning (before, after, or hidden)
 * - Gradient color support based on progress ratio
 *
 * Mirrors progress bar concepts adapted to PHP with wither-style immutable setters.
 * Distinct from Gauge which is more feature-rich with label formatting.
 */
final class ProgressBar implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly float $ratio,
        private readonly ?int $widthConstraint = null,
        private readonly bool $showPercentage = true,
        private readonly ?Color $filledColor = null,
        private readonly ?Color $emptyColor = null,
        private readonly string $filledChar = '█',
        private readonly string $emptyChar = '░',
        private readonly bool $labelAfter = true,
    ) {}

    /**
     * Create a new progress bar with default styling.
     *
     * Default: purple filled bar, shows percentage after, 30 chars wide.
     */
    public static function new(float $ratio): self
    {
        $ratio = max(0.0, min(1.0, $ratio));
        return new self(
            ratio: $ratio,
            widthConstraint: 30,
            showPercentage: true,
            filledColor: Color::hex('#874BFD'),
            emptyColor: null,
            filledChar: '█',
            emptyChar: '░',
            labelAfter: true,
        );
    }

    /**
     * Set the allocated dimensions for this progress bar.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the progress bar as a string.
     */
    public function render(): string
    {
        $width = $this->getWidth();

        if ($width <= 0) {
            return '';
        }

        $ratio = max(0.0, min(1.0, $this->ratio));
        // Finding sugar-dashboard-130 (D-030): the percentage label lives INSIDE
        // the allocation — the bar shrinks by the label's cells so the painted
        // line is exactly $width, not allocation + 5 clipping its own row.
        $barWidth = max(0, $width - $this->labelCells());
        $filledWidth = (int) floor($ratio * $barWidth);
        $emptyWidth = $barWidth - $filledWidth;
        $percentage = (int) round($ratio * 100);

        // Build the filled and empty portions
        $filledPart = str_repeat($this->filledChar, $filledWidth);
        $emptyPart = str_repeat($this->emptyChar, $emptyWidth);

        // Build the bar with colors
        $bar = '';
        if ($this->filledColor !== null && $filledWidth > 0) {
            $bar .= $this->filledColor->toFg(ColorMode::profile());
            $bar .= $filledPart;
        } else {
            $bar .= $filledPart;
        }

        if ($this->emptyColor !== null && $emptyWidth > 0) {
            $bar .= Ansi::reset();
            $bar .= $this->emptyColor->toFg(ColorMode::profile());
            $bar .= $emptyPart;
        } elseif ($emptyWidth > 0) {
            $bar .= $emptyPart;
        }

        // Add percentage text if enabled
        if ($this->showPercentage) {
            $label = sprintf('%d%%', $percentage);
            if ($this->labelAfter) {
                $bar .= ' ' . $label;
            } else {
                $bar = $label . ' ' . $bar;
            }
        }

        // Add ANSI reset at the very end if we used any colors
        if ($this->filledColor !== null || $this->emptyColor !== null) {
            $bar .= Ansi::reset();
        }

        return $bar;
    }

    /**
     * Get the width to use for the progress bar.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        return $this->widthConstraint ?? 0;
    }

    /**
     * Calculate the natural dimensions of this progress bar.
     *
     * The painted line occupies max(allocation, label) cells: render() shrinks
     * the bar into the allocation for the label, and only a label that cannot
     * fit overflows it (finding sugar-dashboard-130). A single-line component.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();
        if ($width <= 0) {
            return [0, 1];
        }

        return [max($width, $this->labelCells()), 1];
    }

    /**
     * Cells the percentage label claims, separating space included (0 when hidden).
     */
    private function labelCells(): int
    {
        if (!$this->showPercentage) {
            return 0;
        }
        $percentage = (int) round(max(0.0, min(1.0, $this->ratio)) * 100);

        return Width::of(sprintf('%d%%', $percentage)) + 1;
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Carry the setSize allocation across a rebuild-withither.
     *
     * Finding sugar-dashboard-130 (D-030): every wither below rebuilds through
     * the constructor, which never sees the mutable $width/$height pair — so
     * ->setSize(...)->withRatio(...) silently reverted the display width to the
     * widthConstraint fallthrough. Re-apply the allocation on the fresh
     * instance: the Canvas.php:365-368 dated pattern (D-98/079 allocation-carry
     * law), landed for the Sparkline family by sugar-dashboard-143.
     */
    private function carry(self $next): self
    {
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the width constraint (number of bar characters).
     */
    public function withWidth(int $width): self
    {
        return $this->carry(new self(
            ratio: $this->ratio,
            widthConstraint: $width,
            showPercentage: $this->showPercentage,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
            filledChar: $this->filledChar,
            emptyChar: $this->emptyChar,
            labelAfter: $this->labelAfter,
        ));
    }

    /**
     * Show or hide the percentage label.
     */
    public function withPercentage(bool $show): self
    {
        return $this->carry(new self(
            ratio: $this->ratio,
            widthConstraint: $this->widthConstraint,
            showPercentage: $show,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
            filledChar: $this->filledChar,
            emptyChar: $this->emptyChar,
            labelAfter: $this->labelAfter,
        ));
    }

    /**
     * Set the color for the filled portion.
     */
    public function withFilledColor(?Color $color): self
    {
        return $this->carry(new self(
            ratio: $this->ratio,
            widthConstraint: $this->widthConstraint,
            showPercentage: $this->showPercentage,
            filledColor: $color,
            emptyColor: $this->emptyColor,
            filledChar: $this->filledChar,
            emptyChar: $this->emptyChar,
            labelAfter: $this->labelAfter,
        ));
    }

    /**
     * Set the color for the empty portion.
     */
    public function withEmptyColor(?Color $color): self
    {
        return $this->carry(new self(
            ratio: $this->ratio,
            widthConstraint: $this->widthConstraint,
            showPercentage: $this->showPercentage,
            filledColor: $this->filledColor,
            emptyColor: $color,
            filledChar: $this->filledChar,
            emptyChar: $this->emptyChar,
            labelAfter: $this->labelAfter,
        ));
    }

    /**
     * Set custom characters for filled and empty portions.
     */
    public function withChars(string $filled, string $empty): self
    {
        return $this->carry(new self(
            ratio: $this->ratio,
            widthConstraint: $this->widthConstraint,
            showPercentage: $this->showPercentage,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
            filledChar: $filled,
            emptyChar: $empty,
            labelAfter: $this->labelAfter,
        ));
    }

    /**
     * Set a new ratio value.
     */
    public function withRatio(float $ratio): self
    {
        $ratio = max(0.0, min(1.0, $ratio));
        return $this->carry(new self(
            ratio: $ratio,
            widthConstraint: $this->widthConstraint,
            showPercentage: $this->showPercentage,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
            filledChar: $this->filledChar,
            emptyChar: $this->emptyChar,
            labelAfter: $this->labelAfter,
        ));
    }

    /**
     * Set whether label appears after or before the bar.
     */
    public function withLabelAfter(bool $after): self
    {
        return $this->carry(new self(
            ratio: $this->ratio,
            widthConstraint: $this->widthConstraint,
            showPercentage: $this->showPercentage,
            filledColor: $this->filledColor,
            emptyColor: $this->emptyColor,
            filledChar: $this->filledChar,
            emptyChar: $this->emptyChar,
            labelAfter: $after,
        ));
    }
}