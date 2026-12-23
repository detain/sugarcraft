<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Card;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\Buffer;
use SugarCraft\Charts\Plot\Foundation\Drawable;
use SugarCraft\Charts\Plot\Foundation\Rect;
use SugarCraft\Charts\Plot\Foundation\Theme;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A card / container component with optional header and footer.
 *
 * Displays content within a bordered box:
 * - Optional title header with border
 * - Main content area
 * - Optional footer with border
 * - Customizable border style (single, double, rounded)
 * - Padding around content
 * - Theme-aware: withTheme() uses the theme's primary color
 *
 * Mirrors the card concept from typical UI toolkits but adapted
 * to PHP with wither-style immutable setters.
 */
final class Card implements \SugarCraft\Charts\Plot\Foundation\SizedItem, Drawable
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * @param \SugarCraft\Charts\Plot\Foundation\Item|string $content The main card content
     * @param \SugarCraft\Charts\Plot\Foundation\Item|string|null $footer The optional footer content
     */
    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item|string $content,
        private readonly ?string $title = null,
        private readonly \SugarCraft\Charts\Plot\Foundation\Item|string|null $footer = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $titleColor = null,
        private readonly string $style = 'single',
        private readonly int $padding = 1,
    ) {}

    /**
     * Create a new card with default styling.
     *
     * Default: rounded style, purple border.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item|string $content): self
    {
        return new self(
            content: $content,
            title: null,
            footer: null,
            borderColor: Color::hex('#874BFD'),
            titleColor: Color::hex('#874BFD'),
            style: 'single',
            padding: 1,
        );
    }

    /**
     * Create a card with a title (factory method).
     */
    public static function titled(\SugarCraft\Charts\Plot\Foundation\Item|string $content, string $title): self
    {
        return new self(
            content: $content,
            title: $title,
            footer: null,
            borderColor: Color::hex('#874BFD'),
            titleColor: Color::hex('#874BFD'),
            style: 'single',
            padding: 1,
        );
    }

    /**
     * Set the allocated dimensions for this card.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Get the style characters for the card border.
     *
     * @return array{0:string, 1:string, 2:string, 3:string, 4:string, 5:string} top-left, top-right, bottom-left, bottom-right, horizontal, vertical
     */
    private function getStyleChars(): array
    {
        return match ($this->style) {
            'double' => ['╔', '╗', '╚', '╝', '═', '║'],
            'rounded' => ['╭', '╮', '╰', '╯', '─', '│'],
            'single' => ['┌', '┐', '└', '┘', '─', '│'],
            'bold' => ['┏', '┓', '┗', '┛', '━', '┃'],
            'empty' => [' ', ' ', ' ', ' ', ' ', ' '],
            default => ['┌', '┐', '└', '┘', '─', '│'],
        };
    }

    /**
     * Render the card as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? $this->calculateNaturalWidth();
        $useWidth = max($useWidth, 3); // Minimum width

        [$tl, $tr, $bl, $br, $h, $v] = $this->getStyleChars();

        $result = '';

        // Apply border color if set
        if ($this->borderColor !== null) {
            $result .= $this->borderColor->toFg(ColorMode::profile());
        }

        // Top border with title
        $result .= $tl;
        if ($this->title !== null) {
            $titleWidth = Width::string($this->title);
            $paddingWidth = $useWidth - 2 - $titleWidth;
            $leftPad = (int) floor($paddingWidth / 2);
            $rightPad = $paddingWidth - $leftPad;

            $result .= str_repeat($h, max(0, $leftPad));
            if ($this->titleColor !== null) {
                $result .= $this->titleColor->toFg(ColorMode::profile());
            }
            $result .= $this->title;
            if ($this->borderColor !== null) {
                $result .= $this->borderColor->toFg(ColorMode::profile());
            }
            $result .= str_repeat($h, max(0, $rightPad));
        } else {
            $result .= str_repeat($h, $useWidth - 2);
        }
        $result .= $tr . "\n";

        // Content area
        $contentLines = $this->renderContent($useWidth - 2);
        foreach ($contentLines as $line) {
            $paddedLine = $v . $line . $v;
            $result .= $paddedLine . "\n";
        }

        // Footer
        if ($this->footer !== null) {
            $result .= $bl . str_repeat($h, $useWidth - 2) . $br . "\n";
            $footerLines = $this->renderContent($useWidth - 2, $this->footer);
            foreach ($footerLines as $line) {
                $paddedLine = $v . $line . $v;
                $result .= $paddedLine . "\n";
            }
        }

        // Bottom border
        $result .= $bl . str_repeat($h, $useWidth - 2) . $br;

        // Reset ANSI
        $result .= Ansi::reset();

        return rtrim($result, "\n");
    }

    /**
     * Render content and return lines.
     *
     * @return list<string>
     */
    private function renderContent(int $contentWidth, \SugarCraft\Charts\Plot\Foundation\Item|string|null $content = null): array
    {
        $content ??= $this->content;
        $padding = str_repeat(' ', $this->padding);

        if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            // Get content size and render
            $itemWidth = $contentWidth - (2 * $this->padding);

            $contentToRender = $content;
            if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                $contentToRender = $content->setSize($itemWidth, 0);
            }
            $rendered = $contentToRender->render();

            if ($rendered === '') {
                return [str_repeat(' ', $contentWidth)];
            }

            $lines = explode("\n", $rendered);
            return array_map(function ($line) use ($padding, $contentWidth) {
                $lineWidth = Width::string($line);
                $padded = $padding . $line;
                if ($lineWidth < $contentWidth - $this->padding) {
                    $padded .= str_repeat(' ', $contentWidth - $this->padding - $lineWidth);
                }
                return $padded;
            }, $lines);
        }

        // String content - simple word wrap
        if ($content === '') {
            return [str_repeat(' ', $contentWidth)];
        }

        $innerWidth = $contentWidth - (2 * $this->padding);
        $wrapped = $this->wrapText($content, $innerWidth);

        return array_map(function ($line) use ($padding, $contentWidth, $innerWidth) {
            $lineWidth = Width::string($line);
            $padded = $padding . $line;
            if ($lineWidth < $innerWidth) {
                $padded .= str_repeat(' ', $innerWidth - $lineWidth);
            }
            return $padded;
        }, $wrapped);
    }

    /**
     * Wrap text to fit within a given width.
     *
     * @return list<string>
     */
    private function wrapText(string $text, int $width): array
    {
        if ($width <= 0) {
            return [$text];
        }

        if ($text === '') {
            return [''];
        }

        $result = [];
        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $currentLine = '';
        $currentWidth = 0;

        foreach ($words as $word) {
            $wordWidth = Width::string($word);

            if ($currentWidth > 0 && $currentWidth + 1 + $wordWidth > $width) {
                $result[] = $currentLine;
                $currentLine = $word;
                $currentWidth = $wordWidth;
            } else {
                if ($currentLine !== '') {
                    $currentLine .= ' ';
                    $currentWidth++;
                }
                $currentLine .= $word;
                $currentWidth += $wordWidth;
            }
        }

        if ($currentLine !== '') {
            $result[] = $currentLine;
        }

        return $result === [] ? [''] : $result;
    }

    /**
     * Calculate the natural width based on content and footer.
     */
    private function calculateNaturalWidth(): int
    {
        $contentWidth = 0;

        if ($this->title !== null) {
            $contentWidth = Width::string($this->title) + 4; // +4 for padding
        }

        if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$w, ] = $this->content->innerSize();
                // Add space for borders (2) and padding (2 * padding)
                $contentWidth = max($contentWidth, $w + 2 + (2 * $this->padding));
            }
        } else {
            // Add space for borders (2) and padding (2 * padding)
            $contentWidth = max($contentWidth, Width::string($this->content) + 2 + (2 * $this->padding));
        }

        // Account for footer width as well
        if ($this->footer !== null) {
            if ($this->footer instanceof \SugarCraft\Charts\Plot\Foundation\Item && $this->footer instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$fw, ] = $this->footer->innerSize();
                $footerWidth = $fw + 2 + (2 * $this->padding);
            } else {
                $footerWidth = Width::string($this->footer) + 2 + (2 * $this->padding);
            }
            $contentWidth = max($contentWidth, $footerWidth);
        }

        return max($contentWidth, 10);
    }

    /**
     * Calculate the natural dimensions of this card.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = $this->width ?? $this->calculateNaturalWidth();
        $useWidth = max($useWidth, 3);

        // Calculate content height
        $rows = 1; // Top border

        if ($this->title !== null) {
            $rows++; // Title line
        }

        // Content lines
        $contentHeight = 1;
        if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [, $h] = $this->content->innerSize();
                $contentHeight = max(1, $h);
            }
        } elseif ($this->content !== '') {
            $innerWidth = $useWidth - 2 - (2 * $this->padding);
            $wrapped = $this->wrapText($this->content, $innerWidth);
            $contentHeight = max(1, count($wrapped));
        }
        $rows += $contentHeight;

        if ($this->footer !== null) {
            $rows++; // Footer separator
            $footerHeight = 1;
            if ($this->footer instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
                if ($this->footer instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                    [, $h] = $this->footer->innerSize();
                    $footerHeight = max(1, $h);
                }
            }
            $rows += $footerHeight;
        }

        $rows++; // Bottom border

        return [$useWidth, $rows];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the card content.
     */
    public function withContent(\SugarCraft\Charts\Plot\Foundation\Item|string $content): self
    {
        $next = new self(
            content: $content,
            title: $this->title,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the card title.
     */
    public function withTitle(?string $title): self
    {
        $next = new self(
            content: $this->content,
            title: $title,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the card footer.
     */
    public function withFooter(\SugarCraft\Charts\Plot\Foundation\Item|string|null $footer): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            footer: $footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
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
            content: $this->content,
            title: $this->title,
            footer: $this->footer,
            borderColor: $color,
            titleColor: $this->titleColor,
            style: $this->style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the title color.
     */
    public function withTitleColor(?Color $color): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $color,
            style: $this->style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the border style.
     */
    public function withStyle(string $style): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the content padding.
     */
    public function withPadding(int $padding): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
            padding: $padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Apply a theme to this card, using the theme's primary color
     * for border and title.
     */
    public function withTheme(Theme $theme): self
    {
        $next = new self(
            content: $this->content,
            title: $this->title,
            footer: $this->footer,
            borderColor: $theme->primary(),
            titleColor: $theme->primary(),
            style: $this->style,
            padding: $this->padding,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    // ─── Drawable implementation ──────────────────────────────────

    public function rect(): Rect
    {
        [$w, $h] = $this->innerSize();
        return new Rect(0, 0, $w - 1, $h - 1);
    }

    public function setRect(Rect $rect): self
    {
        return $this;
    }

    public function draw(Buffer $buffer): void
    {
        // Cards render to strings, not into Buffer grids
    }
}
