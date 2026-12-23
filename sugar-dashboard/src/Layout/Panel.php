<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Layout;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Dashboard\Output\Truncate;
use SugarCraft\Charts\Plot\Foundation\Drawable;
use SugarCraft\Charts\Plot\Foundation\Theme;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A panel component with header and footer sections.
 *
 * Features:
 * - Optional title header with border
 * - Main content area
 * - Optional footer with border
 * - Customizable border style (single, double, rounded, bold)
 * - Customizable border color
 * - Title and content colors
 *
 * Mirrors panel UI concepts adapted to PHP with wither-style immutable setters.
 */
final class Panel implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly \SugarCraft\Charts\Plot\Foundation\Item|string $content,
        private readonly ?string $title = null,
        private readonly \SugarCraft\Charts\Plot\Foundation\Item|string|null $header = null,
        private readonly \SugarCraft\Charts\Plot\Foundation\Item|string|null $footer = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $titleColor = null,
        private readonly string $style = 'single',
    ) {}

    /**
     * Create a new panel with default styling.
     *
     * Default: single border style, purple border color.
     */
    public static function new(\SugarCraft\Charts\Plot\Foundation\Item|string $content): self
    {
        return new self(
            content: $content,
            title: null,
            header: null,
            footer: null,
            borderColor: Color::hex('#874BFD'),
            titleColor: Color::hex('#874BFD'),
            style: 'single',
        );
    }

    /**
     * Create a panel with a title.
     */
    public static function titled(\SugarCraft\Charts\Plot\Foundation\Item|string $content, string $title): self
    {
        return new self(
            content: $content,
            title: $title,
            header: null,
            footer: null,
            borderColor: Color::hex('#874BFD'),
            titleColor: Color::hex('#874BFD'),
            style: 'single',
        );
    }

    /**
     * Set the allocated dimensions for this panel.
     */
    public function setSize(int $width, int $height): static
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Get the style characters for the panel border.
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
     * Render the panel as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? $this->calculateNaturalWidth();
        $useWidth = max($useWidth, 3);

        [$tl, $tr, $bl, $br, $h, $v] = $this->getStyleChars();

        $result = '';

        // Finding sugar-dashboard-135: the border SGR used to be emitted once
        // before the top row, so every wall painted after the content's own
        // color reset went out in the terminal default. Each frame row now
        // carries the border color itself; uncolored panels pass through
        // byte-identical.
        $borderFg = '';
        $rowEnd = '';
        if ($this->borderColor !== null) {
            $borderFg = $this->borderColor->toFg(ColorMode::profile());
            $rowEnd = Ansi::reset();
        }

        // Top border with title or header
        $result .= $borderFg . $tl;
        if ($this->title !== null) {
            $title = $this->title;
            $titleWidth = Width::string($title);
            // A title wider than the frame used to drive the border padding
            // negative and crash str_repeat (finding C-5). Clip it instead.
            if ($titleWidth > $useWidth - 2) {
                $title = Truncate::truncate($title, max(1, $useWidth - 2));
                $titleWidth = Width::string($title);
            }
            $paddingWidth = max(0, $useWidth - 2 - $titleWidth);
            $leftPad = (int) floor($paddingWidth / 2);
            $rightPad = $paddingWidth - $leftPad;

            $result .= str_repeat($h, $leftPad);
            if ($this->titleColor !== null) {
                $result .= $this->titleColor->toFg(ColorMode::profile());
            }
            $result .= $title;
            $result .= $borderFg;
            $result .= str_repeat($h, $rightPad);
        } elseif ($this->header !== null) {
            $headerStr = $this->header instanceof \SugarCraft\Charts\Plot\Foundation\Item ? $this->header->render() : $this->header;
            $headerWidth = Width::string($headerStr);
            if ($headerWidth > $useWidth - 2) {
                $headerStr = Truncate::truncate($headerStr, max(1, $useWidth - 2));
                $headerWidth = Width::string($headerStr);
            }
            $paddingWidth = max(0, $useWidth - 2 - $headerWidth);
            $leftPad = (int) floor($paddingWidth / 2);
            $rightPad = $paddingWidth - $leftPad;

            $result .= str_repeat($h, $leftPad) . $headerStr . $borderFg . str_repeat($h, $rightPad);
        } else {
            $result .= str_repeat($h, $useWidth - 2);
        }
        $result .= $tr . $rowEnd . "\n";

        // Content area
        $contentLines = $this->renderContentLines($useWidth - 2);
        foreach ($contentLines as $line) {
            $result .= $borderFg . $v . $line . $borderFg . $v . $rowEnd . "\n";
        }

        // Footer
        if ($this->footer !== null) {
            $result .= $borderFg . $bl . str_repeat($h, $useWidth - 2) . $br . $rowEnd . "\n";
            $footerLines = $this->renderContentLines($useWidth - 2, $this->footer);
            foreach ($footerLines as $line) {
                $result .= $borderFg . $v . $line . $borderFg . $v . $rowEnd . "\n";
            }
        }

        // Bottom border
        $result .= $borderFg . $bl . str_repeat($h, $useWidth - 2) . $br;

        // Reset ANSI
        $result .= Ansi::reset();

        return rtrim(Layout::clipToHeight($result, $this->height ?? 0), "\n");
    }

    /**
     * Size a child for this container's channels, preferring the child's
     * own natural extent over a lying zero (finding sugar-dashboard-032;
     * see Stack::sizedFor).
     *
     * @param \SugarCraft\Charts\Plot\Foundation\Sizer $item
     * @return \SugarCraft\Charts\Plot\Foundation\Sizer
     */
    private function sizedFor(\SugarCraft\Charts\Plot\Foundation\Sizer $item, int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        if ($width > 0 && $height > 0) {
            return $item->setSize($width, $height);
        }

        if ($item instanceof \SugarCraft\Dashboard\Foundation\Measurable) {
            $natural = $item->naturalExtent($width);
        } elseif ($item instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
            $inner = $item->innerSize();
            $natural = $inner[0] > 0 ? $inner : [0, 0];
        } else {
            $natural = [0, 0];
        }

        return $item->setSize(
            $width > 0 ? $width : $natural[0],
            $height > 0 ? $height : $natural[1],
        );
    }

    /**
     * Render content and return lines.
     *
     * @return list<string>
     */
    private function renderContentLines(int $contentWidth, \SugarCraft\Charts\Plot\Foundation\Item|string|null $content = null): array
    {
        $content ??= $this->content;

        if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            $contentToRender = $content;
            if ($content instanceof \SugarCraft\Charts\Plot\Foundation\Sizer) {
                // Height was a lying zero here: framed children dropped
                // their chrome (finding sugar-dashboard-032; see
                // Stack::sizedFor for the natural-extent rule).
                $contentToRender = $this->sizedFor($content, $contentWidth, 0);
            }
            $rendered = $contentToRender->render();

            if ($rendered === '') {
                return [str_repeat(' ', $contentWidth)];
            }

            $lines = explode("\n", $rendered);
            return array_map(function ($line) use ($contentWidth) {
                $lineWidth = Width::string($line);
                // Over-wide lines desynced the frame (they used to pass
                // through unsized). Clipping costs a colored line its SGR
                // on this degenerate path; frame integrity wins. Fitting
                // lines pass through byte-identical. (Panel is Truncate's
                // first production consumer — finding M-25.)
                if ($lineWidth > $contentWidth) {
                    $line = Truncate::truncate($line, $contentWidth);
                    $lineWidth = Width::string($line);
                }
                if ($lineWidth < $contentWidth) {
                    $line .= str_repeat(' ', $contentWidth - $lineWidth);
                }
                return $line;
            }, $lines);
        }

        // String content - simple word wrap
        if ($content === '') {
            return [str_repeat(' ', $contentWidth)];
        }

        $wrapped = $this->wrapText($content, $contentWidth);

        return array_map(function ($line) use ($contentWidth) {
            $lineWidth = Width::string($line);
            if ($lineWidth > $contentWidth) {
                $line = Truncate::truncate($line, $contentWidth);
                $lineWidth = Width::string($line);
            }
            if ($lineWidth < $contentWidth) {
                $line .= str_repeat(' ', $contentWidth - $lineWidth);
            }
            return $line;
        }, $wrapped);
    }

    /**
     * Wrap text to fit within a given width.
     *
     * Content newlines are verbatim content (finding sugar-dashboard-135):
     * each source line wraps on its own and survives as its own painted
     * row. The old preg_split('/\s+/') glued every paragraph together.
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

        foreach (explode("\n", $text) as $sourceLine) {
            $words = preg_split('/\s+/', $sourceLine, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($words === []) {
                $result[] = ''; // blank source line stays a blank painted row
                continue;
            }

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
        }

        return $result === [] ? [''] : $result;
    }

    /**
     * Calculate the natural width based on content.
     */
    private function calculateNaturalWidth(): int
    {
        $contentWidth = 0;

        if ($this->title !== null) {
            $contentWidth = Width::string($this->title) + 4;
        }

        if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$w, ] = $this->content->innerSize();
                $contentWidth = max($contentWidth, $w + 2);
            }
        } else {
            $contentWidth = max($contentWidth, Width::string($this->content) + 2);
        }

        if ($this->footer !== null) {
            if ($this->footer instanceof \SugarCraft\Charts\Plot\Foundation\Item && $this->footer instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [$fw, ] = $this->footer->innerSize();
                $contentWidth = max($contentWidth, $fw + 2);
            } else {
                $contentWidth = max($contentWidth, Width::string($this->footer) + 2);
            }
        }

        return max($contentWidth, 10);
    }

    /**
     * Calculate the natural dimensions of this panel.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = $this->width ?? $this->calculateNaturalWidth();
        $useWidth = max($useWidth, 3);

        $rows = 1; // Top border

        if ($this->title !== null) {
            $rows++; // Title line
        } elseif ($this->header !== null) {
            $rows++; // Header line
        }

        // Content lines
        $contentHeight = 1;
        if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\Item) {
            if ($this->content instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [, $h] = $this->content->innerSize();
                $contentHeight = max(1, $h);
            }
        } elseif ($this->content !== '') {
            $wrapped = $this->wrapText($this->content, $useWidth - 2);
            $contentHeight = max(1, count($wrapped));
        }
        $rows += $contentHeight;

        if ($this->footer !== null) {
            $rows++; // Footer separator
            $footerHeight = 1;
            if ($this->footer instanceof \SugarCraft\Charts\Plot\Foundation\Item && $this->footer instanceof \SugarCraft\Charts\Plot\Foundation\SizedItem) {
                [, $h] = $this->footer->innerSize();
                $footerHeight = max(1, $h);
            }
            $rows += $footerHeight;
        }

        $rows++; // Bottom border

        return [$useWidth, $rows];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * D-16 (finding sugar-dashboard-012): the box is owned by setSize(), not
     * by the constructor, so every rebuild in the wither family has to put it
     * back — otherwise ->setSize(80,24)->with*() renders at natural size
     * while ->with*()->setSize(80,24) does not, and the composition order
     * decides whether the allocation survives. The GridLayout/TileLayout
     * in-lib exemplar, factored into one call because the family carries
     * eighty-odd wither sites.
     */
    private function carried(self $built): static
    {
        if ($this->width !== null && $this->height !== null) {
            return $built->setSize($this->width, $this->height);
        }

        return $built;
    }

    /**
     * Set the panel content.
     */
    public function withContent(\SugarCraft\Charts\Plot\Foundation\Item|string $content): static
    {
        return $this->carried(new self(
            content: $content,
            title: $this->title,
            header: $this->header,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
        ));
    }

    /**
     * Set the panel title.
     */
    public function withTitle(?string $title): static
    {
        return $this->carried(new self(
            content: $this->content,
            title: $title,
            header: $this->header,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
        ));
    }

    /**
     * Set the panel header content.
     */
    public function withHeader(\SugarCraft\Charts\Plot\Foundation\Item|string|null $header): static
    {
        return $this->carried(new self(
            content: $this->content,
            title: $this->title,
            header: $header,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
        ));
    }

    /**
     * Set the panel footer.
     */
    public function withFooter(\SugarCraft\Charts\Plot\Foundation\Item|string|null $footer): static
    {
        return $this->carried(new self(
            content: $this->content,
            title: $this->title,
            header: $this->header,
            footer: $footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
        ));
    }

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): static
    {
        return $this->carried(new self(
            content: $this->content,
            title: $this->title,
            header: $this->header,
            footer: $this->footer,
            borderColor: $color,
            titleColor: $this->titleColor,
            style: $this->style,
        ));
    }

    /**
     * Set the title color.
     */
    public function withTitleColor(?Color $color): static
    {
        return $this->carried(new self(
            content: $this->content,
            title: $this->title,
            header: $this->header,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $color,
            style: $this->style,
        ));
    }

    /**
     * Set the border style.
     */
    public function withStyle(string $style): static
    {
        return $this->carried(new self(
            content: $this->content,
            title: $this->title,
            header: $this->header,
            footer: $this->footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $style,
        ));
    }

    /**
     * Apply a theme, fanning it down to any theme-aware children.
     */
    public function withTheme(Theme $theme): static
    {
        $content = $this->content;
        if ($content instanceof Drawable) {
            $content = $content->withTheme($theme);
        }

        $header = $this->header;
        if ($header instanceof Drawable) {
            $header = $header->withTheme($theme);
        }

        $footer = $this->footer;
        if ($footer instanceof Drawable) {
            $footer = $footer->withTheme($theme);
        }

        return $this->carried(new self(
            content: $content,
            title: $this->title,
            header: $header,
            footer: $footer,
            borderColor: $this->borderColor,
            titleColor: $this->titleColor,
            style: $this->style,
        ));
    }
}
