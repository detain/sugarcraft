<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Support\UntrustedText;

/**
 * A multi-segment progress bar component.
 *
 * Features:
 * - Multiple colored segments
 * - Each segment has its own ratio of the total width
 * - Optional segment labels
 * - Customizable segment colors
 * - Shows overall percentage or individual segment values
 *
 * Mirrors segmented progress bar concepts adapted to PHP with wither-style immutable setters.
 */
final class Progress implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /** Painted between segments when non-empty; swept by the ctor (SC-HH02). */
    private readonly string $segmentSeparator;

    /**
     * @var list<array{label: string, ratio: float, color: Color|null}>
     */
    private readonly array $segments;

    /**
     * @param list<array{label: string, ratio: float, color: Color|null}> $segments
     */
    public function __construct(
        array $segments,
        private readonly bool $showLabels = true,
        private readonly bool $showPercentages = true,
        string $segmentSeparator = '',
    ) {
        // Entry-point law (finding sugar-dashboard-191): segment labels are
        // external data; ESC/OSC bytes used to paint straight into the bar.
        // Factories and withers rebuild through this constructor, so the
        // sweep runs exactly once per carrier.
        foreach ($segments as &$segment) {
            $segment['label'] = Sanitize::untrusted((string) ($segment['label'] ?? ''));
        }
        unset($segment);
        $this->segments = $segments;
        // SC-HH02 entry-point law: the separator is painted between every
        // segment, so the ctor sweeps it once (the SparklineBar::$separator
        // choke, same reasoning).
        $this->segmentSeparator = UntrustedText::guard($segmentSeparator);
    }

    /**
     * Create a new progress bar with default styling.
     *
     * Default: single purple segment filling the given ratio.
     */
    public static function new(float $ratio): self
    {
        return new self(
            segments: [['label' => '', 'ratio' => max(0.0, min(1.0, $ratio)), 'color' => Color::hex('#874BFD')]],
            showLabels: false,
            showPercentages: true,
            segmentSeparator: '',
        );
    }

    /**
     * Create a multi-segment progress bar.
     *
     * @param list<array{label: string, ratio: float}> $segments
     */
    public static function segmented(array $segments): self
    {
        $normalizedSegments = array_map(function (array $segment): array {
            return [
                'label' => $segment['label'] ?? '',
                'ratio' => max(0.0, min(1.0, $segment['ratio'])),
                'color' => $segment['color'] ?? Color::hex('#874BFD'),
            ];
        }, $segments);

        return new self(
            segments: $normalizedSegments,
            showLabels: true,
            showPercentages: true,
            segmentSeparator: '',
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
        $useWidth = $this->getWidth();

        if ($useWidth <= 0) {
            return '';
        }

        if (count($this->segments) === 0) {
            return str_repeat(' ', $useWidth);
        }

        // Calculate total ratio and individual segment widths
        $totalRatio = 0.0;
        foreach ($this->segments as $segment) {
            $totalRatio += $segment['ratio'];
        }

        // Normalize if total exceeds 1.0
        $normalizationFactor = $totalRatio > 0 ? 1.0 / $totalRatio : 1.0;

        // SC-DD02: the separator costs cells, so the bar budget shrinks
        // by the gaps it paints — the row still measures the allocation.
        $sepCells = $this->segmentSeparator === '' ? 0 : Width::string($this->segmentSeparator);
        $segmentCount = count($this->segments);
        $barWidth = max(0, $useWidth - ($segmentCount - 1) * $sepCells);

        $result = '';
        $currentPosition = 0;
        foreach ($this->segments as $segIndex => $segment) {
            $normalizedRatio = $segment['ratio'] * $normalizationFactor;
            $segmentWidth = (int) floor($normalizedRatio * $barWidth);

            if ($segmentWidth <= 0) {
                continue;
            }

            $color = $segment['color'];
            $label = $segment['label'];

            // Apply segment color
            if ($color !== null) {
                $result .= $color->toFg(ColorMode::profile());
            }

            // Render the segment bar
            if ($this->showLabels && $label !== '') {
                // Show label in segment
                $labelWidth = Width::string($label);
                if ($labelWidth <= $segmentWidth) {
                    $result .= $label;
                    $result .= str_repeat('█', $segmentWidth - $labelWidth);
                } else {
                    // Label too long, truncate to the cells that fit
                    // (finding sugar-dashboard-191: mb_substr counted
                    // codepoints, so CJK labels doubled the segment).
                    $result .= Width::truncateAnsi($label, $segmentWidth);
                }
            } else {
                $result .= str_repeat('█', $segmentWidth);
            }

            if ($color !== null) {
                $result .= Ansi::reset();
            }

            // SC-DD02: segmentSeparator paints between segments (never after
            // the last one) — the SparklineBar::$separator choke point.
            if ($this->segmentSeparator !== '' && $segIndex < $segmentCount - 1) {
                $result .= $this->segmentSeparator;
                $currentPosition += Width::string($this->segmentSeparator);
            }

            $currentPosition += $segmentWidth;
        }

        // Fill remaining space with empty character
        $filledWidth = (int) floor(($totalRatio > 1.0 ? 1.0 : $totalRatio) * $barWidth);
        $remainingWidth = $barWidth - $filledWidth;
        if ($remainingWidth > 0) {
            $result .= str_repeat('░', $remainingWidth);
        }

        // Add percentage if enabled
        if ($this->showPercentages) {
            $percentage = (int) round(min(100, $totalRatio * 100));
            $result .= sprintf(' %d%%', $percentage);
        }

        // Reset ANSI
        $result .= Ansi::reset();

        // SC-DD02: the height allocation stacks the painted line to the
        // requested rows.
        return $this->stackRows($result);
    }

    /**
     * Stack one painted line to the allocated row count (SC-DD02).
     */
    private function stackRows(string $line): string
    {
        $rows = max(1, $this->height ?? 1);
        if ($rows > 1) {
            return implode("\n", array_fill(0, $rows, $line));
        }

        return $line;
    }

    /**
     * Get the width to use for the progress bar.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        return 40; // Default width
    }

    /**
     * Calculate the natural dimensions of this progress bar.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();
        $percentageOffset = $this->showPercentages ? 5 : 0; // " 100%" = 5 chars max
        if ($this->segmentSeparator !== '' && count($this->segments) > 1) {
            // The painted separators ride the width leg (SC-DD02).
            $width += (count($this->segments) - 1) * Width::string($this->segmentSeparator);
        }
        return [$width + $percentageOffset, max(1, $this->height ?? 1)];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the segments.
     *
     * @param list<array{label: string, ratio: float, color: Color|null}> $segments
     */
    public function withSegments(array $segments): self
    {
        return new self(
            segments: $segments,
            showLabels: $this->showLabels,
            showPercentages: $this->showPercentages,
            segmentSeparator: $this->segmentSeparator,
        );
    }

    /**
     * Show or hide segment labels.
     */
    public function withShowLabels(bool $show): self
    {
        return new self(
            segments: $this->segments,
            showLabels: $show,
            showPercentages: $this->showPercentages,
            segmentSeparator: $this->segmentSeparator,
        );
    }

    /**
     * Show or hide percentages.
     */
    public function withShowPercentages(bool $show): self
    {
        return new self(
            segments: $this->segments,
            showLabels: $this->showLabels,
            showPercentages: $show,
            segmentSeparator: $this->segmentSeparator,
        );
    }

    /**
     * Set the width.
     */
    public function withWidth(int $width): self
    {
        return new self(
            segments: $this->segments,
            showLabels: $this->showLabels,
            showPercentages: $this->showPercentages,
            segmentSeparator: $this->segmentSeparator,
        );
    }
}
