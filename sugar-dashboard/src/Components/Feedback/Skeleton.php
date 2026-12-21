<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Feedback;

use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A loading skeleton component.
 *
 * Features:
 * - Animated placeholder bars
 * - Configurable number of lines
 * - Variable line widths, expressed as percentages of the allocated width
 * - Customizable colors
 * - Shimmer effect simulation via character patterns
 *
 * The allocated size drives the render: `setSize()` width scales every bar
 * proportionally (a 90-percent line is 90 cells wide at width 100 and 18 at
 * width 20), and `setSize()` height caps how many lines render. The withers
 * carry the allocation so a layout pass can restyle a sized skeleton.
 *
 * Mirrors skeleton/placeholder UI patterns adapted to PHP with
 * wither-style immutable setters.
 */
final class Skeleton implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    use Mutable;

    /** Width assumed when the layout pass has not allocated one. */
    private const DEFAULT_WIDTH = 80;

    /** @var list<int> */
    private array $lineWidths;

    public function __construct(
        private readonly int $lines = 3,
        private readonly ?Color $backgroundColor = null,
        private readonly ?Color $foregroundColor = null,
        array $lineWidths = [],
        private readonly string $fillChar = '█',
        private readonly string $emptyChar = ' ',
        private readonly ?int $width = null,
        private readonly ?int $height = null,
    ) {
        $this->lineWidths = $lineWidths;
    }

    /**
     * Create a new skeleton with default settings.
     */
    public static function new(int $lines = 3): self
    {
        return new self(
            lines: $lines,
            backgroundColor: Color::hex('#E5E7EB'),
            foregroundColor: Color::hex('#9CA3AF'),
            lineWidths: [],
            fillChar: '█',
            emptyChar: ' ',
        );
    }

    /**
     * Create a text-like skeleton.
     */
    public static function text(int $lines = 3): self
    {
        // Varying widths to simulate real text
        $widths = [];
        for ($i = 0; $i < $lines; $i++) {
            $widths[] = match ($i) {
                0 => 90,
                $lines - 1 => 60,
                default => 75 + ($i * 5) % 20,
            };
        }

        return new self(
            lines: $lines,
            backgroundColor: Color::hex('#E5E7EB'),
            foregroundColor: Color::hex('#9CA3AF'),
            lineWidths: $widths,
            fillChar: '▓',
            emptyChar: ' ',
        );
    }

    /**
     * Create an avatar skeleton.
     */
    public static function avatar(): self
    {
        return new self(
            lines: 1,
            backgroundColor: Color::hex('#E5E7EB'),
            foregroundColor: Color::hex('#9CA3AF'),
            lineWidths: [5],
            fillChar: '█',
            emptyChar: ' ',
        );
    }

    /**
     * Create a card skeleton.
     */
    public static function card(): self
    {
        return new self(
            lines: 4,
            backgroundColor: Color::hex('#E5E7EB'),
            foregroundColor: Color::hex('#9CA3AF'),
            lineWidths: [100, 80, 60, 90],
            fillChar: '█',
            emptyChar: ' ',
        );
    }

    /**
     * Set the allocated dimensions for this skeleton.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        return $this->mutate(['width' => $width, 'height' => $height]);
    }

    /**
     * Render the skeleton as a string.
     */
    public function render(): string
    {
        $maxWidth = $this->width ?? self::DEFAULT_WIDTH;
        // Height 0 or negative is this package's "unconstrained" allocation
        // sentinel: the containers size children with setSize($w, 0) to mean
        // "width only" (Card, Modal, Drawer, ListModal, BorderText). Only a
        // positive allocation caps how many lines render.
        $lineCount = ($this->height ?? 0) > 0 ? min($this->lines, $this->height) : $this->lines;
        $lines = [];

        for ($i = 0; $i < $lineCount; $i++) {
            $targetWidth = $this->getLineWidth($i, $maxWidth);

            // Apply colors
            $line = '';
            if ($this->backgroundColor !== null) {
                $line .= $this->backgroundColor->toBg(ColorMode::profile());
            }
            if ($this->foregroundColor !== null) {
                $line .= $this->foregroundColor->toFg(ColorMode::profile());
            }

            // Generate the skeleton bar with varying fill
            $filledWidth = (int) floor($targetWidth * $this->getShimmerProgress($i));
            $line .= $this->generateShimmerLine($filledWidth, $targetWidth);

            // Reset ANSI
            if ($this->backgroundColor !== null || $this->foregroundColor !== null) {
                $line .= Ansi::reset();
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    /**
     * Get the width for a specific line.
     *
     * Configured lineWidths are percentages of the allocated width (0-100,
     * clamped), so a profile keeps its shape at any allocation — that is the
     * whole point of text()/card() shipping 90/75/60-style values.
     */
    private function getLineWidth(int $index, int $maxWidth): int
    {
        if (isset($this->lineWidths[$index])) {
            $percent = max(0, min(100, $this->lineWidths[$index]));

            return (int) floor($maxWidth * $percent / 100);
        }

        // Default: last line is shorter
        if ($index === $this->lines - 1 && $this->lines > 1) {
            return (int) floor($maxWidth * 0.6);
        }

        return $maxWidth;
    }

    /**
     * Simulate shimmer effect with varying fill amount.
     */
    private function getShimmerProgress(int $lineIndex): float
    {
        // Create a pseudo-random but consistent fill percentage per line
        // Lines are slightly different to simulate natural loading
        $base = 0.7 + ($lineIndex * 0.05);
        $variation = ($lineIndex % 3) * 0.08;

        return min(1.0, $base - $variation + 0.15);
    }

    /**
     * Generate a line with shimmer effect.
     */
    private function generateShimmerLine(int $filledWidth, int $totalWidth): string
    {
        $totalWidth = max(0, $totalWidth);
        if ($totalWidth === 0) {
            return '';
        }
        if ($filledWidth >= $totalWidth) {
            return str_repeat($this->fillChar, $totalWidth);
        }

        if ($filledWidth <= 0) {
            return str_repeat($this->emptyChar, $totalWidth);
        }

        // Create a gradient-like effect using different characters
        $line = '';
        for ($i = 0; $i < $totalWidth; $i++) {
            $position = $i / $totalWidth;
            $fillPosition = $filledWidth / $totalWidth;

            if ($position < $fillPosition * 0.7) {
                $line .= $this->fillChar;
            } elseif ($position < $fillPosition) {
                // Gradient transition
                $line .= '▒';
            } else {
                $line .= $this->emptyChar;
            }
        }

        return $line;
    }

    /**
     * Calculate the natural dimensions of this skeleton.
     *
     * The height is the line count capped by the allocated height, matching
     * what render() will actually emit.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->width ?? self::DEFAULT_WIDTH;
        $height = ($this->height ?? 0) > 0 ? min($this->lines, $this->height) : $this->lines;

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the number of lines.
     */
    public function withLines(int $lines): self
    {
        return $this->mutate(['lines' => $lines]);
    }

    /**
     * Set per-line width percentages.
     *
     * @param list<int> $widths Percentages of the allocated width (0-100)
     */
    public function withLineWidths(array $widths): self
    {
        return $this->mutate(['lineWidths' => $widths]);
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        return $this->mutate(['backgroundColor' => $color]);
    }

    /**
     * Set the foreground (fill) color.
     */
    public function withForegroundColor(?Color $color): self
    {
        return $this->mutate(['foregroundColor' => $color]);
    }

    /**
     * Set the fill character.
     */
    public function withFillChar(string $char): self
    {
        return $this->mutate(['fillChar' => $char]);
    }

    /**
     * Set the empty character.
     */
    public function withEmptyChar(string $char): self
    {
        return $this->mutate(['emptyChar' => $char]);
    }
}
