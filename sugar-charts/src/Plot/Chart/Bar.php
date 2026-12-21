<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Plot\Chart;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Output\Truncate;
use SugarCraft\Charts\Plot\Layout\HAlign;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Charts\Support\UntrustedText;

/**
 * A horizontal status bar component.
 *
 * Features:
 * - Displays text content in a single horizontal bar
 * - Configurable foreground/background colors
 * - Left/center/right section support via alignment
 * - Border characters to frame the bar
 *
 * Mirrors the bar concept from bubble-termbox/lipgloss but adapted
 * to PHP with wither-style immutable setters.
 *
 * Family 2 of the two same-named chart families: the sized-widget
 * `render()` door, `setSize()` first (README.md, "Which family?").
 *
 * @see \SugarCraft\Charts\BarChart\Bar Same-named twin: the single labeled value a
 *      `BarChart` draws through its `view()` — a DTO, not a widget.
 */
final class Bar implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    private readonly string $content;
    private readonly string $leftBorder;
    private readonly string $rightBorder;

    public function __construct(
        string $content = '',
        private readonly ?Color $foreground = null,
        private readonly ?Color $background = null,
        private readonly HAlign $align = HAlign::Left,
        string $leftBorder = '',
        string $rightBorder = '',
    ) {
        // SC-HH02: single choke — every wither rebuilds through `new self`.
        $this->content = UntrustedText::guard($content);
        $this->leftBorder = UntrustedText::guard($leftBorder);
        $this->rightBorder = UntrustedText::guard($rightBorder);
    }

    /**
     * Create a new bar with default styling.
     *
     * Default: purple foreground on dark background, left-aligned.
     */
    public static function new(string $content = ''): self
    {
        return new self(
            content: $content,
            foreground: Color::hex('#874BFD'),
            background: Color::hex('#1A1B26'),
            align: HAlign::Left,
            leftBorder: '',
            rightBorder: '',
        );
    }

    /**
     * Create a bar styled from a Theme's foreground/background pair.
     *
     * The theming factory lives here, in the layer that already knows
     * how to paint a bar, rather than on Foundation\Theme: a theme
     * must not import the widget layers built on top of it (finding
     * sugar-dashboard-138).
     */
    public static function themed(
        string $content,
        \SugarCraft\Charts\Plot\Foundation\Theme $theme,
        ?HAlign $align = null,
    ): self {
        return self::new($content)
            ->withForeground($theme->foreground())
            ->withBackground($theme->background())
            ->withAlign($align ?? HAlign::Left);
    }

    /**
     * Set the allocated dimensions for this bar.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the bar as a string.
     */
    public function render(): string
    {
        $width = $this->getWidth();

        if ($width <= 0) {
            return '';
        }

        $contentWidth = Width::string($this->content);
        $availableWidth = $width - Width::string($this->leftBorder) - Width::string($this->rightBorder);
        $availableWidth = max(0, $availableWidth);

        // Align content within available space
        $aligned = $this->alignContent($this->content, $availableWidth, $this->align);

        // Build the complete bar line
        $bar = $this->leftBorder . $aligned . $this->rightBorder;

        // Calculate total width after adding borders
        $totalWidth = Width::string($bar);

        // Pad with spaces if content + borders is less than requested width
        if ($totalWidth < $width) {
            $padding = $width - $totalWidth;
            // Extend the right side padding
            $bar .= str_repeat(' ', $padding);
        }

        // Apply colors if set
        $result = '';
        if ($this->foreground !== null || $this->background !== null) {
            if ($this->background !== null) {
                $result .= $this->background->toBg(ColorMode::profile());
            }
            if ($this->foreground !== null) {
                $result .= $this->foreground->toFg(ColorMode::profile());
            }
            $result .= $bar;
            $result .= Ansi::reset();
        } else {
            $result = $bar;
        }

        return $result;
    }

    /**
     * Get the width to use for the bar.
     */
    private function getWidth(): int
    {
        if ($this->width !== null) {
            // Explicit 0 means render nothing
            if ($this->width <= 0) {
                return 0;
            }
            return $this->width;
        }
        // If no explicit width set via setSize, auto-size to fit content + borders
        $contentWidth = Width::string($this->content);
        $borderWidth = Width::string($this->leftBorder) + Width::string($this->rightBorder);
        return max(1, $contentWidth + $borderWidth);
    }

    /**
     * Calculate the natural dimensions of this bar.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $w = $this->getWidth();
        // Bar is a single-line component
        return [$w > 0 ? $w : Width::string($this->content), 1];
    }

    /**
     * Align content within the given width.
     */
    private function alignContent(string $content, int $availableWidth, HAlign $align): string
    {
        $contentWidth = Width::string($content);

        if ($contentWidth >= $availableWidth) {
            // Truncate if too wide
            return Truncate::truncate($content, $availableWidth, '');
        }

        $padding = $availableWidth - $contentWidth;

        return match ($align) {
            HAlign::Left => $content . str_repeat(' ', $padding),
            HAlign::Right => str_repeat(' ', $padding) . $content,
            HAlign::Center => $this->centerAlign($content, $contentWidth, $availableWidth),
        };
    }

    /**
     * Center-align content within the given width.
     */
    private function centerAlign(string $content, int $contentWidth, int $width): string
    {
        $padding = $width - $contentWidth;
        $left = (int) floor($padding / 2);
        $right = $padding - $left;

        return str_repeat(' ', $left) . $content . str_repeat(' ', $right);
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the bar content text.
     */
    public function withContent(string $content): self
    {
        $clone = new self(
            content: $content,
            foreground: $this->foreground,
            background: $this->background,
            align: $this->align,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        if ($this->width !== null && $this->height !== null) {
            return $clone->setSize($this->width, $this->height);
        }
        return $clone;
    }

    /**
     * Set the foreground color.
     */
    public function withForeground(?Color $color): self
    {
        $clone = new self(
            content: $this->content,
            foreground: $color,
            background: $this->background,
            align: $this->align,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        if ($this->width !== null && $this->height !== null) {
            return $clone->setSize($this->width, $this->height);
        }
        return $clone;
    }

    public function withBackground(?Color $color): self
    {
        $clone = new self(
            content: $this->content,
            foreground: $this->foreground,
            background: $color,
            align: $this->align,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        if ($this->width !== null && $this->height !== null) {
            return $clone->setSize($this->width, $this->height);
        }
        return $clone;
    }

    public function withAlign(HAlign $align): self
    {
        $clone = new self(
            content: $this->content,
            foreground: $this->foreground,
            background: $this->background,
            align: $align,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        if ($this->width !== null && $this->height !== null) {
            return $clone->setSize($this->width, $this->height);
        }
        return $clone;
    }

    public function withBorders(string $left, string $right): self
    {
        $clone = new self(
            content: $this->content,
            foreground: $this->foreground,
            background: $this->background,
            align: $this->align,
            leftBorder: $left,
            rightBorder: $right,
        );
        if ($this->width !== null && $this->height !== null) {
            return $clone->setSize($this->width, $this->height);
        }
        return $clone;
    }

}
