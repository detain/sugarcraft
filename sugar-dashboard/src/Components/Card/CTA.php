<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Card;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A call-to-action button component.
 *
 * Displays a prominent CTA button with label, optional description,
 * and customizable styling for urgency/importance.
 *
 * Mirrors CTA button concepts adapted to PHP with wither-style immutable setters.
 */
final class CTA implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly string $label = 'Get Started',
        private readonly string $description = '',
        private readonly ?Color $bgColor = null,
        private readonly ?Color $textColor = null,
        private readonly ?Color $borderColor = null,
        private readonly string $borderChar = '═',
        private readonly string $style = 'rounded',
        private readonly bool $showArrow = true,
    ) {}

    /**
     * Create a new CTA button with default styling.
     */
    public static function new(string $label, string $description = ''): self
    {
        return new self(
            label: $label,
            description: $description,
            bgColor: Color::hex('#7C3AED'),
            textColor: Color::hex('#FFFFFF'),
            borderColor: Color::hex('#6D28D9'),
            borderChar: '═',
            style: 'rounded',
            showArrow: true,
        );
    }

    /**
     * Create a primary CTA button.
     */
    public static function primary(string $label, string $description = ''): self
    {
        return self::new($label, $description)
            ->withBackgroundColor(Color::hex('#2563EB'))
            ->withBorderColor(Color::hex('#1D4ED8'));
    }

    /**
     * Create a success CTA button.
     */
    public static function success(string $label, string $description = ''): self
    {
        return self::new($label, $description)
            ->withBackgroundColor(Color::hex('#059669'))
            ->withBorderColor(Color::hex('#047857'));
    }

    /**
     * Create a danger/warning CTA button.
     */
    public static function danger(string $label, string $description = ''): self
    {
        return self::new($label, $description)
            ->withBackgroundColor(Color::hex('#DC2626'))
            ->withBorderColor(Color::hex('#B91C1C'));
    }

    /**
     * Create an outline style CTA button.
     */
    public static function outline(string $label, string $description = ''): self
    {
        return new self(
            label: $label,
            description: $description,
            bgColor: null,
            textColor: Color::hex('#FAFAFA'),
            borderColor: Color::hex('#3F3F46'),
            borderChar: '─',
            style: 'square',
            showArrow: true,
        );
    }

    /**
     * Set the allocated dimensions for this CTA.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the CTA as a string.
     */
    public function render(): string
    {
        $useWidth = $this->getWidth();
        $lines = [];

        $labelWidth = Width::string($this->label);
        $contentWidth = $labelWidth + ($this->showArrow ? 4 : 0);
        $buttonContent = $this->label . ($this->showArrow ? ' →' : '');

        if ($this->description !== '') {
            $descWidth = Width::string($this->description);
            $contentWidth = max($contentWidth, $descWidth);
        }

        $totalWidth = max($useWidth, $contentWidth + 4); // +4 for padding

        // Top border
        $topBorder = '';
        if ($this->borderColor !== null) {
            $topBorder .= $this->borderColor->toFg(ColorMode::profile());
        }
        $topBorder .= str_repeat($this->borderChar, $totalWidth);
        $topBorder .= Ansi::reset();
        $lines[] = $topBorder;

        // Description line (if present)
        if ($this->description !== '') {
            $descLine = '';
            if ($this->textColor !== null) {
                $descLine .= $this->textColor->toFg(ColorMode::profile());
            }
            $descLine .= str_pad($this->description, $totalWidth);
            $descLine .= Ansi::reset();
            $lines[] = $descLine;
        }

        // Button line
        $buttonLine = '';
        if ($this->bgColor !== null) {
            $buttonLine .= $this->bgColor->toBg(ColorMode::profile());
        }
        if ($this->textColor !== null) {
            $buttonLine .= $this->textColor->toFg(ColorMode::profile());
        }
        $buttonLine .= ' ';
        $buttonLine .= str_pad($buttonContent, $totalWidth - 2);
        $buttonLine .= ' ';
        $buttonLine .= Ansi::reset();
        $lines[] = $buttonLine;

        // Bottom border
        $bottomBorder = '';
        if ($this->borderColor !== null) {
            $bottomBorder .= $this->borderColor->toFg(ColorMode::profile());
        }
        $bottomBorder .= str_repeat($this->borderChar, $totalWidth);
        $bottomBorder .= Ansi::reset();
        $lines[] = $bottomBorder;

        return implode("\n", $lines);
    }

    /**
     * Calculate the natural dimensions of this CTA.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();
        $labelWidth = Width::string($this->label) + ($this->showArrow ? 4 : 0);
        $contentWidth = $labelWidth;

        if ($this->description !== '') {
            $contentWidth = max($contentWidth, Width::string($this->description));
        }

        $height = $this->description !== '' ? 4 : 3; // borders + content (+ description)

        return [max($width, $contentWidth + 4), $height];
    }

    /**
     * Get the width to use for this CTA.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }

        $labelWidth = Width::string($this->label) + ($this->showArrow ? 4 : 0);
        $contentWidth = $labelWidth;

        if ($this->description !== '') {
            $contentWidth = max($contentWidth, Width::string($this->description));
        }

        return $contentWidth + 4;
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the button label.
     */
    public function withLabel(string $label): self
    {
        $next = new self(
            label: $label,
            description: $this->description,
            bgColor: $this->bgColor,
            textColor: $this->textColor,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            style: $this->style,
            showArrow: $this->showArrow,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the description text.
     */
    public function withDescription(string $description): self
    {
        $next = new self(
            label: $this->label,
            description: $description,
            bgColor: $this->bgColor,
            textColor: $this->textColor,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            style: $this->style,
            showArrow: $this->showArrow,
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
            label: $this->label,
            description: $this->description,
            bgColor: $color,
            textColor: $this->textColor,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            style: $this->style,
            showArrow: $this->showArrow,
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
     * Set the text color.
     */
    public function withTextColor(?Color $color): self
    {
        $next = new self(
            label: $this->label,
            description: $this->description,
            bgColor: $this->bgColor,
            textColor: $color,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            style: $this->style,
            showArrow: $this->showArrow,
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
            label: $this->label,
            description: $this->description,
            bgColor: $this->bgColor,
            textColor: $this->textColor,
            borderColor: $color,
            borderChar: $this->borderChar,
            style: $this->style,
            showArrow: $this->showArrow,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the border character.
     */
    public function withBorderChar(string $char): self
    {
        $next = new self(
            label: $this->label,
            description: $this->description,
            bgColor: $this->bgColor,
            textColor: $this->textColor,
            borderColor: $this->borderColor,
            borderChar: $char,
            style: $this->style,
            showArrow: $this->showArrow,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the button style.
     */
    public function withStyle(string $style): self
    {
        $next = new self(
            label: $this->label,
            description: $this->description,
            bgColor: $this->bgColor,
            textColor: $this->textColor,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            style: $style,
            showArrow: $this->showArrow,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide the arrow.
     */
    public function withShowArrow(bool $show): self
    {
        $next = new self(
            label: $this->label,
            description: $this->description,
            bgColor: $this->bgColor,
            textColor: $this->textColor,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            style: $this->style,
            showArrow: $show,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
