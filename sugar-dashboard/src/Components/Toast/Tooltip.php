<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Toast;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A tooltip component.
 *
 * Displays a floating tooltip with:
 * - Customizable text content
 * - Position indicators (top, bottom, left, right)
 * - Border styling with box-drawing characters
 * - Background and foreground colors
 *
 * Mirrors the tooltip concept from bubble-tea/lipgloss but adapted
 * to PHP with wither-style immutable setters.
 */
final class Tooltip implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly string $text,
        private readonly string $position = 'top',
        private readonly ?Color $backgroundColor = null,
        private readonly ?Color $foregroundColor = null,
        private readonly ?Color $borderColor = null,
    ) {}

    /**
     * Create a new tooltip with default styling.
     *
     * Default: purple background, white text, top position.
     */
    public static function new(string $text): self
    {
        return new self(
            text: $text,
            position: 'top',
            backgroundColor: Color::hex('#874BFD'),
            foregroundColor: Color::hex('#FFFFFF'),
            borderColor: null,
        );
    }

    /**
     * Create a tooltip with a dark background.
     */
    public static function dark(string $text): self
    {
        return new self(
            text: $text,
            position: 'top',
            backgroundColor: Color::hex('#1E1E2E'),
            foregroundColor: Color::hex('#CDD6F4'),
            borderColor: null,
        );
    }

    /**
     * Create a tooltip with an info style.
     */
    public static function info(string $text): self
    {
        return new self(
            text: $text,
            position: 'top',
            backgroundColor: Color::hex('#3B82F6'),
            foregroundColor: Color::hex('#FFFFFF'),
            borderColor: null,
        );
    }

    /**
     * Create a tooltip with a warning style.
     */
    public static function warning(string $text): self
    {
        return new self(
            text: $text,
            position: 'top',
            backgroundColor: Color::hex('#F59E0B'),
            foregroundColor: Color::hex('#FFFFFF'),
            borderColor: null,
        );
    }

    /**
     * Create a tooltip with a danger/error style.
     */
    public static function danger(string $text): self
    {
        return new self(
            text: $text,
            position: 'top',
            backgroundColor: Color::hex('#EF4444'),
            foregroundColor: Color::hex('#FFFFFF'),
            borderColor: null,
        );
    }

    /**
     * Set the allocated dimensions for this tooltip.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the tooltip as a string.
     */
    public function render(): string
    {
        $textWidth = Width::string($this->text);
        // STEP-05: an allocated width is a budget, not a floor. The old arm
        // fell back to textWidth+4 whenever the text outgrew the allocation,
        // so the box autogrew past the host cell; the cap keeps the box at
        // the budget and the text truncates to fit (below). 3 is the
        // smallest renderable box: two borders plus one interior cell.
        $totalWidth = $this->width !== null
            ? max(3, $this->width)
            : $textWidth + 4; // padding for border and internal spacing

        $positionArrow = $this->getPositionArrow($totalWidth);

        // Build the tooltip box
        $result = '';

        // Apply colors
        if ($this->backgroundColor !== null) {
            $result .= $this->backgroundColor->toBg(ColorMode::profile());
        }
        if ($this->foregroundColor !== null) {
            $result .= $this->foregroundColor->toFg(ColorMode::profile());
        }

        // The severity pair, re-applied inside the text line: the border
        // segments reset the SGR state around themselves, so emitting the
        // codes once at the head never reaches the text (STEP-05).
        $severity = '';
        if ($this->backgroundColor !== null) {
            $severity .= $this->backgroundColor->toBg(ColorMode::profile());
        }
        if ($this->foregroundColor !== null) {
            $severity .= $this->foregroundColor->toFg(ColorMode::profile());
        }

        // Top border
        $innerWidth = max(1, $totalWidth - 2);
        $borderStr = $this->borderColor !== null
            ? $this->borderColor->toFg(ColorMode::profile())
            : '';
        $result .= $borderStr . '┌' . str_repeat('─', $innerWidth) . '┐' . Ansi::reset() . "\n";

        // Text line with padding. STEP-05: an allocated budget truncates the
        // text to the interior instead of letting the box autogrow past it —
        // which also clamps textPad at zero, so a 1-cell window renders
        // rather than throwing on str_repeat()'s negative count. An
        // unallocated tooltip keeps the old autogrow.
        $displayText = $this->width !== null
            ? Width::truncate($this->text, $innerWidth)
            : $this->text;
        $textPad = $innerWidth - Width::string($displayText);
        $leftPad = (int) floor($textPad / 2);
        $rightPad = $textPad - $leftPad;
        // No reset between the left border and the text: re-applying the
        // severity pair here is what carries the dark()/info()/warning()/
        // danger() colors onto the text — the codes emitted once at the head
        // of the render were wiped by the border segment's reset.
        $result .= $borderStr . '│' . $severity;
        $result .= str_repeat(' ', $leftPad) . $displayText . str_repeat(' ', $rightPad);
        $result .= Ansi::reset() . $borderStr . '│' . Ansi::reset() . "\n"; // border color for right border

        // Bottom border
        $result .= $borderStr . '└' . str_repeat('─', $innerWidth) . '┘' . Ansi::reset();

        // Position indicator (arrow)
        $result .= "\n" . $positionArrow;

        // Reset colors
        if ($this->backgroundColor !== null || $this->foregroundColor !== null) {
            $result .= Ansi::reset();
        }

        return $result;
    }

    /**
     * Get the position indicator arrow.
     */
    private function getPositionArrow(int $width): string
    {
        $centerX = (int) floor($width / 2);

        // STEP-05: the side arrows sit ON the box's first/last column — the
        // old arms padded a full $width, so the 'right' arrow landed one
        // cell past the box and each arrow line measured width+1 cells,
        // exceeding the host cell.
        return match ($this->position) {
            'top' => str_repeat(' ', $centerX) . '▲',
            'bottom' => str_repeat(' ', $centerX) . '▼',
            'left' => '◀' . str_repeat(' ', max(0, $width - 1)),
            'right' => str_repeat(' ', max(0, $width - 1)) . '▶',
            default => '',
        };
    }

    /**
     * Calculate the natural dimensions of this tooltip.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $textWidth = Width::string($this->text);
        // STEP-05: an allocation is a budget, not a floor — the old
        // max($this->width, $textWidth + 4) reported the autogrown box past
        // the host cell. 3 is the smallest renderable box (two borders plus
        // one interior cell), so a narrower allocation clamps up to it.
        $width = $this->width !== null ? max(3, $this->width) : $textWidth + 4;
        $height = 4; // top border + text + bottom border + position arrow

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the tooltip text.
     */
    public function withText(string $text): self
    {
        $next = new self(
            text: $text,
            position: $this->position,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the position of the tooltip indicator.
     */
    public function withPosition(string $position): self
    {
        $next = new self(
            text: $this->text,
            position: $position,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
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
            text: $this->text,
            position: $this->position,
            backgroundColor: $color,
            foregroundColor: $this->foregroundColor,
            borderColor: $this->borderColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the foreground (text) color.
     */
    public function withForegroundColor(?Color $color): self
    {
        $next = new self(
            text: $this->text,
            position: $this->position,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $color,
            borderColor: $this->borderColor,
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
            text: $this->text,
            position: $this->position,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderColor: $color,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}