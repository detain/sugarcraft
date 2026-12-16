<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Plot\Chart;
/**
 * Rematerialized per P4-era fusion reversal (owner ruling halt-4 2026-12-10):
 * was a class_alias shim to SugarCraft\Charts\Plot\Chart\SparklineBar, now a real Dashboard type
 * mirroring the current canonical implementation, behavior-identical.
 */

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A bar-style sparkline chart component.
 *
 * Displays a series of values as vertical bars using Unicode block
 * characters. Unlike line sparklines, bars provide clear comparisons
 * between discrete values.
 *
 * Mirrors bar sparkline rendering from bubbletea/sparkline but adapted
 * to PHP with wither-style immutable setters.
 *
 * Sibling sparkline shapes share a name prefix and DIFFERENT first-arg
 * semantics (finding sugar-dashboard-196) — route data through the matching
 * entry point:
 *   Sparkline      first ctor arg / new() arg = WIDTH (int); data arrives via push()/pushAll()
 *   SparklineBar   first arg = DATA (list<float>); bar blocks, width via withWidth()
 *   SparklineArea  first arg = DATA (list<float>); line + fill
 *   SparkArea      first arg = VALUES (list<float>); minimal area, no width arg
 */
final class SparklineBar implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    use SparklineScaling;

    private ?int $width = null;
    private ?int $sizerHeight = null;

    /** @var list<float> */
    private array $data;

    /**
     * Block characters for bar levels (8 levels).
     */
    private const BAR_BLOCKS = [
        '▁', // 0 - lowest (1/8)
        '▂', // 1 - (2/8)
        '▃', // 2 - (3/8)
        '▄', // 3 - (4/8)
        '▅', // 4 - (5/8)
        '▆', // 5 - (6/8)
        '▇', // 6 - (7/8)
        '█', // 7 - highest (8/8)
    ];

    public function __construct(
        array $data = [],
        private readonly ?int $widthConstraint = null,
        private readonly int $height = 8,
        private readonly bool $showValues = false,
        private readonly ?Color $color = null,
        private readonly ?Color $maxColor = null,
        private readonly ?Color $minColor = null,
        private readonly bool $showBarGaps = true,
        private readonly string $separator = ' ',
    ) {
        $this->data = $data;
    }

    /**
     * Create a new bar sparkline with default styling.
     *
     * @param list<float> $data Array of numeric values to display
     */
    public static function new(array $data = []): self
    {
        return new self(
            data: $data,
            widthConstraint: null,
            height: 8,
            showValues: false,
            color: Color::hex('#89B4FA'),
            maxColor: Color::hex('#A6E3A1'),
            minColor: Color::hex('#F38BA8'),
            showBarGaps: true,
            separator: ' ',
        );
    }

    /**
     * Set the allocated dimensions for this sparkline.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->sizerHeight = $height;
        return $clone;
    }

    /**
     * Get the width to use for the sparkline.
     *
     * Identical semantics to the canonical SparklineScaling trait's helper;
     * a class-level definition wins over the trait's, so behavior is byte
     * preserved. Declaring it here (the in-house pattern Sparkline.php
     * already uses) lets callers satisfy the AccessorDeprecationTest
     * exemption for locally-defined names, which the guard's trait-adoption
     * leg cannot read through the shared class_alias for the trait.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        return $this->widthConstraint ?? count($this->data);
    }

    /**
     * Render the bar sparkline as a string.
     */
    public function render(): string
    {
        $displayWidth = $this->getWidth();

        if ($displayWidth <= 0 || empty($this->data)) {
            return '';
        }

        // Normalize data to fit display width
        $normalizedData = $this->normalizeData($displayWidth);

        return $this->renderBars($normalizedData);
    }

    /**
     * Render bars with multi-line output.
     *
     * @param list<float> $data Normalized data
     */
    private function renderBars(array $data): string
    {
        if (empty($data)) {
            return '';
        }

        $min = min($data);
        $max = max($data);
        $range = $max - $min;
        $range = abs($range);
        if ($range == 0.0) {
            $range = 1.0;
        }

        // Finding sugar-dashboard-280 (STEP-63): resolve the profile and the
        // three candidate SGR strings once per render, not once per cell (the
        // SparkArea in-group exemplar), and emit them per same-color run
        // rather than wrapping every cell in its own open/reset pair. The
        // separator stays outside the run, exactly as before, so the stripped
        // (plain-text) bytes are unchanged.
        $profile = ColorMode::profile();
        $baseStr = $this->color !== null ? $this->color->toFg($profile) : '';
        $maxStr = $this->maxColor !== null ? $this->maxColor->toFg($profile) : '';
        $minStr = $this->minColor !== null ? $this->minColor->toFg($profile) : '';

        $lines = [];

        // Build output line by line (top to bottom)
        for ($h = $this->height - 1; $h >= 0; $h--) {
            $line = '';
            $threshold = ($h + 1) / $this->height;
            $open = '';

            foreach ($data as $index => $value) {
                $normalized = ($value - $min) / $range;

                if ($normalized >= $threshold) {
                    // Filled at this height
                    $color = $this->getColorForValue($value, $min, $max);
                    $cellStr = $this->sgrFor($color, $baseStr, $maxStr, $minStr);
                    $char = '█';
                } else {
                    $cellStr = '';
                    $char = ' ';
                }

                if ($cellStr !== $open) {
                    if ($open !== '') {
                        $line .= Ansi::reset();
                    }
                    $line .= $cellStr;
                    $open = $cellStr;
                }
                $line .= $char;

                // Add separator between bars (uncolored, closing any open run)
                if ($this->showBarGaps && $index < count($data) - 1) {
                    if ($open !== '') {
                        $line .= Ansi::reset();
                        $open = '';
                    }
                    $line .= $this->separator;
                }
            }

            if ($open !== '') {
                $line .= Ansi::reset();
            }

            $lines[] = $line;
        }

        // Add values row if enabled
        if ($this->showValues) {
            $valuesLine = '';
            $open = '';
            foreach ($data as $index => $value) {
                $formatted = sprintf('%3d', (int) round($value));
                $color = $this->getColorForValue($value, $min, $max);
                $cellStr = $this->sgrFor($color, $baseStr, $maxStr, $minStr);

                if ($cellStr !== $open) {
                    if ($open !== '') {
                        $valuesLine .= Ansi::reset();
                    }
                    $valuesLine .= $cellStr;
                    $open = $cellStr;
                }
                $valuesLine .= $formatted;

                if ($this->showBarGaps && $index < count($data) - 1) {
                    if ($open !== '') {
                        $valuesLine .= Ansi::reset();
                        $open = '';
                    }
                    $valuesLine .= $this->separator;
                }
            }
            if ($open !== '') {
                $valuesLine .= Ansi::reset();
            }
            $lines[] = $valuesLine;
        }

        return implode("\n", $lines);
    }

    /**
     * Map a value's color to its pre-resolved SGR string.
     *
     * getColorForValue returns one of the three configured colors (or null),
     * so the run emitter needs no per-cell toFg()/profile() call — finding
     * sugar-dashboard-280 (STEP-63). Identity comparison is exact: a shared
     * Color object always renders the same escape.
     */
    private function sgrFor(?Color $color, string $base, string $max, string $min): string
    {
        return match (true) {
            $color === null => '',
            $color === $this->maxColor => $max,
            $color === $this->minColor => $min,
            default => $base,
        };
    }

    /**
     * Get the appropriate color for a value based on min/max positions.
     */
    private function getColorForValue(float $value, float $min, float $max): ?Color
    {
        if ($min === $max) {
            return $this->color;
        }

        $normalized = ($value - $min) / ($max - $min);

        if ($normalized >= 0.9 && $this->maxColor !== null) {
            return $this->maxColor;
        }

        if ($normalized <= 0.1 && $this->minColor !== null) {
            return $this->minColor;
        }

        return $this->color;
    }

    /**
     * Calculate the natural dimensions of this sparkline.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();

        if ($width <= 0 || empty($this->data)) {
            return [0, $this->height];
        }

        $totalWidth = $width;
        if ($this->showBarGaps && $width > 1) {
            $totalWidth = $width + ($width - 1) * mb_strlen($this->separator, 'UTF-8');
        }

        $height = $this->showValues ? $this->height + 1 : $this->height;

        return [$totalWidth, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Carry the setSize allocation across a rebuild-wither.
     *
     * Finding sugar-dashboard-143 (STEP-63): every wither below rebuilds
     * through the constructor, which never sees the mutable $width/
     * $sizerHeight pair — so ->setSize(...)->withColor(...) silently
     * reverted the display width to the widthConstraint ?? count(data)
     * fallthrough. Re-apply the allocation on the fresh instance: the
     * Canvas.php:365-368 dated pattern ("Finding 079 (D-84): carry the
     * setSize allocation", D-98/079 allocation-carry law).
     */
    private function carry(self $next): self
    {
        $next->width = $this->width;
        $next->sizerHeight = $this->sizerHeight;
        return $next;
    }

    /**
     * Set the data points.
     *
     * @param list<float> $data
     */
    public function withData(array $data): self
    {
        return $this->carry(new self(
            data: $data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Set the width constraint.
     */
    public function withWidth(int $width): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $width,
            height: $this->height,
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Set the height.
     */
    public function withHeight(int $height): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: max(1, $height),
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Show or hide numeric values below bars.
     */
    public function withShowValues(bool $show): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $show,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Set the main color.
     */
    public function withColor(?Color $color): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $this->showValues,
            color: $color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Set the maximum value color.
     */
    public function withMaxColor(?Color $color): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $color,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Set the minimum value color.
     */
    public function withMinColor(?Color $color): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $color,
            showBarGaps: $this->showBarGaps,
            separator: $this->separator,
        ));
    }

    /**
     * Show or hide gaps between bars.
     */
    public function withBarGaps(bool $show): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $show,
            separator: $this->separator,
        ));
    }

    /**
     * Set the separator between bars.
     */
    public function withSeparator(string $separator): self
    {
        return $this->carry(new self(
            data: $this->data,
            widthConstraint: $this->widthConstraint,
            height: $this->height,
            showValues: $this->showValues,
            color: $this->color,
            maxColor: $this->maxColor,
            minColor: $this->minColor,
            showBarGaps: $this->showBarGaps,
            separator: $separator,
        ));
    }
}