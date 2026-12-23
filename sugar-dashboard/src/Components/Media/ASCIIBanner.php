<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * ASCII art banner generator.
 *
 * Features:
 * - Multiple banner styles (classic, double, rounded, block, star, dash)
 * - Customizable border and text colors
 * - Title and subtitle support
 * - Customizable width
 * - Top and bottom decorative borders
 *
 * Mirrors ASCII banner/figlet patterns adapted to PHP with wither-style
 * immutable setters.
 */
final class ASCIIBanner implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * Cell counts of the title and subtitle. mb_strlen($this->title) ran 5+
     * times per paint — once in the width floor, twice in each centering
     * expression of the title line, again through calculateNaturalWidth()
     * (finding sugar-dashboard-261). Both strings are readonly, so the memo
     * can never go stale.
     *
     * @var array<string, int>
     */
    private array $cellCounts = [];

    /**
     * @internal test seam — counts real mb_strlen calls, never production logic.
     */
    private static int $measurements = 0;

    public function __construct(
        private readonly string $title,
        private readonly ?string $subtitle = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $textColor = null,
        private readonly string $style = 'classic',
        private readonly int $padding = 1,
    ) {}

    /**
     * Create a new ASCII banner.
     */
    public static function new(string $title): self
    {
        return new self(
            title: $title,
            subtitle: null,
            borderColor: Color::hex('#874BFD'),
            textColor: Color::hex('#FFFFFF'),
            style: 'classic',
            padding: 1,
        );
    }

    /**
     * Create a banner with a title and subtitle.
     */
    public static function withTitleAndSubtitle(string $title, string $subtitle): self
    {
        return new self(
            title: $title,
            subtitle: $subtitle,
            borderColor: Color::hex('#874BFD'),
            textColor: Color::hex('#FFFFFF'),
            style: 'classic',
            padding: 1,
        );
    }

    /**
     * Create a classic ASCII banner.
     */
    public static function classic(string $title): self
    {
        return self::new($title)->withStyle('classic');
    }

    /**
     * Create a double-line banner.
     */
    public static function double(string $title): self
    {
        return self::new($title)->withStyle('double');
    }

    /**
     * Create a block-style banner.
     */
    public static function block(string $title): self
    {
        return self::new($title)->withStyle('block');
    }

    /**
     * Create a star-decorated banner.
     */
    public static function stars(string $title): self
    {
        return self::new($title)->withStyle('stars');
    }

    /**
     * Set the allocated dimensions for this banner.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Get the style definition.
     *
     * @return array{0:string, 1:string, 2:string, 3:string, 4:string, 5:string, 6:string} top-left, top-right, bottom-left, bottom-right, horizontal, vertical, char
     */
    private function getStyleDefinition(): array
    {
        return match ($this->style) {
            'double' => ['╔', '╗', '╚', '╝', '═', '║', '═'],
            'rounded' => ['╭', '╮', '╰', '╯', '─', '│', '─'],
            'block' => ['┏', '┓', '┗', '┛', '━', '┃', '━'],
            'stars' => ['*', '*', '*', '*', '*', '*', '*'],
            'dash' => ['+', '+', '+', '+', '-', '+', '-'],
            'classic' => ['+', '+', '+', '+', '-', '+', '-'],
            'thick' => ['█', '█', '█', '█', '█', ' ', '█'],
            default => ['+', '+', '+', '+', '-', '+', '-'],
        };
    }

    /**
     * Render the banner.
     */
    public function render(): string
    {
        $titleCells = $this->measure($this->title);
        $useWidth = $this->width ?? $this->calculateNaturalWidth();
        $useWidth = max($useWidth, $titleCells + 6);

        [
            $tl, $tr, $bl, $br, $h, $v, $char
        ] = $this->getStyleDefinition();

        // One profile read and one resolved SGR per color for the whole paint:
        // the border sequence used to be re-derived at its second leg
        // (finding sugar-dashboard-261).
        $profile = ColorMode::profile();
        $borderTinted = $this->borderColor !== null;
        $borderFg = $borderTinted ? $this->borderColor->toFg($profile) : '';
        $textFg = $this->textColor !== null ? $this->textColor->toFg($profile) : '';

        $innerWidth = $useWidth - 2;
        $result = '';

        // Apply colors
        if ($borderTinted) {
            $result .= $borderFg;
        }

        // Top border
        $result .= $tl . str_repeat($h, $innerWidth) . $tr . "\n";

        // Title padding area
        for ($p = 0; $p < $this->padding; $p++) {
            $result .= $v . str_repeat(' ', $innerWidth) . $v . "\n";
        }

        // Title line
        if ($this->textColor !== null) {
            $result .= $v;
            $result .= str_repeat(' ', max(0, (int) (($innerWidth - $titleCells) / 2)));
            $result .= $textFg;
            $result .= $this->title;
            $result .= Ansi::reset();
            if ($borderTinted) {
                $result .= $borderFg;
            }
            $remaining = $innerWidth - $titleCells - (int) (($innerWidth - $titleCells) / 2);
            $result .= str_repeat(' ', max(0, $remaining));
            $result .= $v . "\n";
        } else {
            $titlePad = max(0, (int) (($innerWidth - $titleCells) / 2));
            $result .= $v . str_repeat(' ', $titlePad) . $this->title . str_repeat(' ', max(0, $innerWidth - $titlePad - $titleCells)) . $v . "\n";
        }

        // Subtitle line
        if ($this->subtitle !== null) {
            $subtitleCells = $this->measure($this->subtitle);
            $subtitlePad = max(0, (int) (($innerWidth - $subtitleCells) / 2));
            $result .= $v . str_repeat(' ', $subtitlePad) . $this->subtitle . str_repeat(' ', max(0, $innerWidth - $subtitlePad - $subtitleCells)) . $v . "\n";
        }

        // Bottom padding area
        for ($p = 0; $p < $this->padding; $p++) {
            $result .= $v . str_repeat(' ', $innerWidth) . $v . "\n";
        }

        // Bottom border
        $result .= $bl . str_repeat($h, $innerWidth) . $br;

        // Reset ANSI
        $result .= Ansi::reset();

        return rtrim($result, "\n");
    }

    /**
     * Calculate the natural width based on title and subtitle.
     */
    private function calculateNaturalWidth(): int
    {
        $maxLen = $this->measure($this->title);

        if ($this->subtitle !== null) {
            $maxLen = max($maxLen, $this->measure($this->subtitle));
        }

        return $maxLen + 6; // padding + borders
    }

    /**
     * Measured cell count of one string, memoized per instance.
     */
    private function measure(string $text): int
    {
        if (!array_key_exists($text, $this->cellCounts)) {
            self::$measurements++;
            $this->cellCounts[$text] = mb_strlen($text, 'UTF-8');
        }

        return $this->cellCounts[$text];
    }

    /**
     * Calculate the natural dimensions.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = $this->width ?? $this->calculateNaturalWidth();

        $rows = 1; // top border
        $rows += $this->padding; // top padding
        $rows += 1; // title
        if ($this->subtitle !== null) {
            $rows += 1; // subtitle
        }
        $rows += $this->padding; // bottom padding
        $rows += 1; // bottom border

        return [$useWidth, $rows];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the subtitle.
     */
    public function withSubtitle(?string $subtitle): self
    {
        $next = new self(
            title: $this->title,
            subtitle: $subtitle,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            style: $this->style,
            padding: $this->padding,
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
            title: $this->title,
            subtitle: $this->subtitle,
            borderColor: $color,
            textColor: $this->textColor,
            style: $this->style,
            padding: $this->padding,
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
            title: $this->title,
            subtitle: $this->subtitle,
            borderColor: $this->borderColor,
            textColor: $color,
            style: $this->style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the banner style.
     */
    public function withStyle(string $style): self
    {
        $next = new self(
            title: $this->title,
            subtitle: $this->subtitle,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            style: $style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the padding.
     */
    public function withPadding(int $padding): self
    {
        $next = new self(
            title: $this->title,
            subtitle: $this->subtitle,
            borderColor: $this->borderColor,
            textColor: $this->textColor,
            style: $this->style,
            padding: max(0, $padding),
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
