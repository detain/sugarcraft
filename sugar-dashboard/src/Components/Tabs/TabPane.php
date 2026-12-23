<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Tabs;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A pane container for tab content.
 *
 * Wrapper component that renders content within a tab pane context,
 * providing optional styling for the content area.
 *
 * Mirrors pane/container UI patterns adapted to PHP with
 * wither-style immutable setters.
 */
final class TabPane implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item $content,
        private readonly ?Color $borderColor = null,
        private readonly string $borderChar = '│',
        private readonly bool $padded = true,
    ) {}

    /**
     * Create a new tab pane with default styling.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item $content): self
    {
        return new self(
            content: $content,
            borderColor: Color::hex('#874BFD'),
            borderChar: '│',
            padded: true,
        );
    }

    /**
     * Set the allocated dimensions for this tab pane.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the tab pane.
     */
    public function render(): string
    {
        $contentWidth = $this->width;
        $contentHeight = $this->height;

        // Size the content if we have dimensions
        $content = $this->content;
        if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer && $contentWidth !== null && $contentHeight !== null) {
            $content = $content->setSize($contentWidth, $contentHeight);
        }

        $rendered = $content->render();

        // Apply border styling if color is set
        if ($this->borderColor !== null) {
            $rendered = $this->borderColor->toFg(ColorMode::profile()) . $rendered . Ansi::reset();
        }

        return $rendered;
    }

    /**
     * Calculate the natural dimensions of this tab pane.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $content = $this->content;

        if ($content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
            return $content->innerSize();
        }

        return [0, 0];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            borderColor: $color,
            borderChar: $this->borderChar,
            padded: $this->padded,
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
            content: $this->content,
            borderColor: $this->borderColor,
            borderChar: $char,
            padded: $this->padded,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the padded flag.
     */
    public function withPadded(bool $padded): self
    {
        $next = new self(
            content: $this->content,
            borderColor: $this->borderColor,
            borderChar: $this->borderChar,
            padded: $padded,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
