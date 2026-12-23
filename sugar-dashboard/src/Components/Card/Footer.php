<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Card;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Foundation\EnumCoerce;
use SugarCraft\Dashboard\Layout\HAlign;
use SugarCraft\Dashboard\Output\Truncate;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A page footer component.
 *
 * Features:
 * - Horizontal or vertical layout
 * - Optional border top or bottom
 * - Text content with left, center, or right alignment
 * - Customizable border and text colors
 * - Support for multiple sections (left, center, right)
 * - Copyright notice support
 *
 * Mirrors footer UI concepts adapted to PHP with wither-style immutable setters.
 */
final class Footer implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /** @deprecated stringly vocabulary; pass {@see HAlign::Left} (D-147). */
    public const ALIGN_LEFT = 'left';
    /** @deprecated stringly vocabulary; pass {@see HAlign::Center} (D-147). */
    public const ALIGN_CENTER = 'center';
    /** @deprecated stringly vocabulary; pass {@see HAlign::Right} (D-147). */
    public const ALIGN_RIGHT = 'right';

    private readonly HAlign $align;

    public function __construct(
        private readonly string $content = '',
        HAlign|string $align = HAlign::Left,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $textColor = null,
        private readonly ?Color $bgColor = null,
        private readonly string $borderPosition = 'top', // 'top', 'bottom', 'both', 'none'
    ) {
        $this->align = EnumCoerce::from($align, HAlign::class, 'footer alignment');
    }

    /**
     * Create a new footer with default styling.
     *
     * Default: left-aligned, purple border on top.
     */
    public static function new(string $content = ''): self
    {
        return new self(
            content: $content,
            align: HAlign::Left,
            borderColor: Color::hex('#874BFD'),
            textColor: null,
            bgColor: null,
            borderPosition: 'top',
        );
    }

    /**
     * Create a footer with copyright notice.
     */
    public static function copyright(string $holder = '', ?int $year = null): self
    {
        $year = $year ?? (int) date('Y');
        $content = $holder !== ''
            ? "© $year $holder. All rights reserved."
            : "© $year. All rights reserved.";

        return new self(
            content: $content,
            align: HAlign::Center,
            borderColor: Color::hex('#874BFD'),
            textColor: null,
            bgColor: null,
            borderPosition: 'top',
        );
    }

    /**
     * Set the allocated dimensions for this footer.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the footer as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? 80;
        $useWidth = max($useWidth, 1);

        $result = '';

        // Background color if set
        if ($this->bgColor !== null) {
            $result .= $this->bgColor->toBg(ColorMode::profile());
        }

        $lines = [];

        // Top border
        if ($this->borderPosition === 'top' || $this->borderPosition === 'both') {
            if ($this->borderColor !== null) {
                $lines[] = $this->borderColor->toFg(ColorMode::profile()) . str_repeat('─', $useWidth) . Ansi::reset();
            } else {
                $lines[] = str_repeat('─', $useWidth);
            }
        }

        // Content line
        $contentLine = $this->renderContentLine($useWidth);
        if ($contentLine !== '') {
            if ($this->textColor !== null) {
                $contentLine = $this->textColor->toFg(ColorMode::profile()) . $contentLine . Ansi::reset();
            }
            $lines[] = $contentLine;
        } else {
            $lines[] = str_repeat(' ', $useWidth);
        }

        // Bottom border
        if ($this->borderPosition === 'bottom' || $this->borderPosition === 'both') {
            if ($this->borderColor !== null) {
                $lines[] = $this->borderColor->toFg(ColorMode::profile()) . str_repeat('─', $useWidth) . Ansi::reset();
            } else {
                $lines[] = str_repeat('─', $useWidth);
            }
        }

        // Pad to allocated height
        $lineCount = count($lines);
        while ($lineCount < ($this->height ?? 1)) {
            array_unshift($lines, str_repeat(' ', $useWidth));
            $lineCount++;
        }

        // Apply background to all lines
        if ($this->bgColor !== null) {
            $bgPrefix = $this->bgColor->toBg(ColorMode::profile());
            $bgReset = Ansi::reset();
            $lines = array_map(function ($line) use ($bgPrefix, $bgReset) {
                return $bgPrefix . $line . $bgReset;
            }, $lines);
        }

        return implode("\n", $lines);
    }

    /**
     * Render the content line with alignment.
     */
    private function renderContentLine(int $width): string
    {
        if ($this->content === '') {
            return str_repeat(' ', $width);
        }

        $contentWidth = Width::string($this->content);

        if ($contentWidth >= $width) {
            return Truncate::truncate($this->content, $width, '');
        }

        $padding = $width - $contentWidth;

        // Exhaustive over the enum: an unknown knob value can no longer reach
        // here, so the silent left-fallback default arm is gone (D-147).
        return match ($this->align) {
            HAlign::Left => $this->content . str_repeat(' ', $padding),
            HAlign::Right => str_repeat(' ', $padding) . $this->content,
            HAlign::Center => $this->centerAlign($this->content, $contentWidth, $width),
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

    /**
     * Calculate the natural dimensions of this footer.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = $this->width ?? 80;

        $height = 1;
        if ($this->borderPosition === 'top' || $this->borderPosition === 'both') {
            $height++;
        }
        if ($this->borderPosition === 'bottom' || $this->borderPosition === 'both') {
            $height++;
        }

        return [$useWidth, max(1, $height)];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the footer content.
     */
    public function withContent(string $content): self
    {
        $next = new self(
            content: $content,
            align: $this->align,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            bgColor: $this->bgColor,
            borderPosition: $this->borderPosition,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the text alignment (HAlign case; legacy strings accepted with a deprecation notice).
     */
    public function withAlign(HAlign|string $align): self
    {
        $next = new self(
            content: $this->content,
            align: $align,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            bgColor: $this->bgColor,
            borderPosition: $this->borderPosition,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            align: $this->align,
            borderColor: $color,
            textColor: $this->textColor,
            bgColor: $this->bgColor,
            borderPosition: $this->borderPosition,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the text color.
     */
    public function withTextColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            align: $this->align,
            borderColor: $this->borderColor,
            textColor: $color,
            bgColor: $this->bgColor,
            borderPosition: $this->borderPosition,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            align: $this->align,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            bgColor: $color,
            borderPosition: $this->borderPosition,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Legacy spelling of {@see self::withBackgroundColor()}.
     *
     * @deprecated 2026-12-23 (sugar-dashboard-STEP-52, finding
     *             sugar-dashboard-135) — the color-wither vocabulary is
     *             one family in this package,
     *             `withBackgroundColor()` and `withBorderColor()`;
     *             `Bg` was the second name the same knob answered to, so
     *             no chain spelled across the library. Same-behaviour
     *             delegation, pinned by ColorWitherVocabularyTest and
     *             removable one release after this lands. Docblock-only
     *             notice, no runtime E_USER_DEPRECATED (the house in-lib
     *             window precedent).
     */
    public function withBgColor(?Color $color): self
    {
        return $this->withBackgroundColor($color);
    }

    /**
     * Set the border position.
     */
    public function withBorderPosition(string $position): self
    {
        $next = new self(
            content: $this->content,
            align: $this->align,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            bgColor: $this->bgColor,
            borderPosition: $position,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}