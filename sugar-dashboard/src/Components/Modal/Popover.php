<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A popover component that displays content in a bordered box.
 *
 * Popovers are typically triggered on hover and contain supplementary
 * information, tooltips with more detail, or contextual actions.
 *
 * The arrow points at the anchor, away from the box: `placement` is where
 * the popover sits relative to the anchor — "bottom" (below it) puts an
 * up-arrow on the box's top edge, "top" (above it) a down-arrow on its
 * bottom edge.
 *
 * Mirrors the popover concept adapted to PHP with wither-style immutable setters.
 */
final class Popover implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly string $title = '',
        private readonly string $content = '',
        private readonly ?Color $borderColor = null,
        private readonly ?Color $backgroundColor = null,
        private readonly ?Color $titleColor = null,
        private readonly bool $showArrow = true,
        private readonly string $placement = 'bottom',
    ) {
        // Finding sugar-dashboard-255: the arrow was a fixed '▼' above the
        // box, so a popover below its anchor pointed INTO its own box, away
        // from the anchor. Validating here (not in the wither) keeps every
        // construction path — factories, withers, direct new — honest.
        if ($placement !== 'top' && $placement !== 'bottom') {
            throw new \InvalidArgumentException(
                'Popover placement must be "top" or "bottom", got: ' . $placement
            );
        }
    }

    /**
     * Create a new popover with default styling.
     */
    public static function new(string $title = '', string $content = ''): self
    {
        return new self(
            title: $title,
            content: $content,
            borderColor: Color::hex('#3F3F46'),
            backgroundColor: Color::hex('#18181B'),
            titleColor: Color::hex('#FAFAFA'),
            showArrow: true,
        );
    }

    /**
     * Create an informational popover.
     */
    public static function info(string $title, string $content): self
    {
        return new self(
            title: $title,
            content: $content,
            borderColor: Color::hex('#3B82F6'),
            backgroundColor: Color::hex('#1E3A5F'),
            titleColor: Color::hex('#93C5FD'),
            showArrow: true,
        );
    }

    /**
     * Create a warning popover.
     */
    public static function warning(string $title, string $content): self
    {
        return new self(
            title: $title,
            content: $content,
            borderColor: Color::hex('#F59E0B'),
            backgroundColor: Color::hex('#451A03'),
            titleColor: Color::hex('#FCD34D'),
            showArrow: true,
        );
    }

    /**
     * Create a danger popover.
     */
    public static function danger(string $title, string $content): self
    {
        return new self(
            title: $title,
            content: $content,
            borderColor: Color::hex('#EF4444'),
            backgroundColor: Color::hex('#450A0A'),
            titleColor: Color::hex('#FCA5A5'),
            showArrow: true,
        );
    }

    /**
     * Set the allocated dimensions for this popover.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the popover as a string.
     */
    public function render(): string
    {
        $useWidth = $this->getWidth();
        $contentWidth = $useWidth - 4; // Accounting for borders and padding

        $result = '';

        // Arrow on the anchor-facing edge: '▲' above the box when the
        // popover sits below its anchor ('top' takes the bottom-edge arm
        // at the end of this method).
        if ($this->showArrow && $this->placement === 'bottom') {
            $result .= $this->arrowLine($useWidth) . "\n";
        }

        // Top border
        if ($this->borderColor !== null) {
            $result .= $this->borderColor->toFg(ColorMode::profile());
        }
        $result .= '┌' . str_repeat('─', max(0, $useWidth - 2)) . '┐' . "\n";

        // Title bar (if present)
        if ($this->title !== '') {
            // Finding sugar-dashboard-072: the measured title width used to be
            // discarded - the row was neither truncated nor padded, so a long
            // title burst the box and a short one left a ragged row. The cell
            // count of every painted row is now exactly $useWidth.
            $textWidth = max(0, $contentWidth);
            $titleText = Width::padRight(Width::truncateAnsi($this->title, $textWidth), $textWidth);

            if ($this->titleColor !== null) {
                $result .= $this->titleColor->toFg(ColorMode::profile());
            }
            if ($this->backgroundColor !== null) {
                $result .= $this->backgroundColor->toBg(ColorMode::profile());
            }
            $result .= '│ ' . $titleText . ' │' . "\n";
        }

        // Content area
        $result .= $this->renderContent($contentWidth);

        // Bottom border
        if ($this->borderColor !== null) {
            $result .= Ansi::reset();
            $result .= $this->borderColor->toFg(ColorMode::profile());
        }
        $result .= '└' . str_repeat('─', max(0, $useWidth - 2)) . '┘';

        $result .= Ansi::reset();

        if ($this->showArrow && $this->placement === 'top') {
            $result .= "\n" . $this->arrowLine($useWidth);
        }

        return $result;
    }

    /**
     * The arrow row: the anchor-facing glyph, centered the same way the old
     * fixed arrow was.
     */
    private function arrowLine(int $useWidth): string
    {
        $arrowPadding = (int) floor($useWidth / 2) - 1;

        return str_repeat(' ', max(0, $arrowPadding))
            . ($this->placement === 'top' ? '▼' : '▲');
    }

    /**
     * Render the content area with word wrapping.
     */
    private function renderContent(int $width): string
    {
        $result = '';

        if ($this->backgroundColor !== null) {
            $result .= $this->backgroundColor->toBg(ColorMode::profile());
        }

        $lines = $this->wrapText($this->content, $width);

        foreach ($lines as $line) {
            // A single over-long word cannot wrap; clip it so the frame
            // geometry invariant (every row exactly useWidth cells) holds.
            $line = Width::truncateAnsi($line, max(0, $width));
            $lineWidth = Width::string($line);
            $padding = $width - $lineWidth;
            // Same fix family: the side gaps now match the title row and the
            // frame math, so the row lands on exactly useWidth cells.
            $result .= '│ ' . $line . str_repeat(' ', max(0, $padding)) . ' │' . "\n";
        }

        return $result;
    }

    /**
     * Wrap text to fit within a given width.
     *
     * @return list<string>
     */
    private function wrapText(string $text, int $width): array
    {
        if ($width <= 0) {
            return [''];
        }

        $words = preg_split('/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($words === false || $words === []) {
            return [''];
        }

        $lines = [];
        $currentLine = '';
        $currentWidth = 0;

        foreach ($words as $word) {
            $wordWidth = Width::string($word);

            if ($currentLine === '') {
                $currentLine = $word;
                $currentWidth = $wordWidth;
            } elseif ($currentWidth + 1 + $wordWidth <= $width) {
                $currentLine .= ' ' . $word;
                $currentWidth += 1 + $wordWidth;
            } else {
                $lines[] = $currentLine;
                $currentLine = $word;
                $currentWidth = $wordWidth;
            }
        }

        if ($currentLine !== '') {
            $lines[] = $currentLine;
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * Get the width to use for the popover.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        // Auto-calculate based on content
        $contentWidth = max(Width::string($this->title), Width::string($this->content));
        return max(20, $contentWidth + 6); // Min 20, add padding
    }

    /**
     * Calculate the natural dimensions of this popover.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();
        $contentWidth = $width - 4;

        $lineCount = count($this->wrapText($this->content, $contentWidth));
        if ($this->title !== '') {
            $lineCount++;
        }

        $height = 1 + $lineCount + 1; // top + content + bottom
        if ($this->showArrow) {
            $height++;
        }

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the popover title.
     */
    public function withTitle(string $title): self
    {
        $next = new self(
            title: $title,
            content: $this->content,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            showArrow: $this->showArrow,
            placement: $this->placement,
        );
        // Finding sugar-dashboard-072 exposed that these rebuilds used to drop
        // the width/height allocation: a wither must only change its own knob.
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the popover content.
     */
    public function withContent(string $content): self
    {
        $next = new self(
            title: $this->title,
            content: $content,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            showArrow: $this->showArrow,
            placement: $this->placement,
        );
        $next->width = $this->width;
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
            content: $this->content,
            borderColor: $color,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            showArrow: $this->showArrow,
            placement: $this->placement,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        $next = new self(
            title: $this->title,
            content: $this->content,
            borderColor: $this->borderColor,
            backgroundColor: $color,
            titleColor: $this->titleColor,
            showArrow: $this->showArrow,
            placement: $this->placement,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the title color.
     */
    public function withTitleColor(?Color $color): self
    {
        $next = new self(
            title: $this->title,
            content: $this->content,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $color,
            showArrow: $this->showArrow,
            placement: $this->placement,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Show or hide the arrow.
     */
    public function withShowArrow(bool $show): self
    {
        $next = new self(
            title: $this->title,
            content: $this->content,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            showArrow: $show,
            placement: $this->placement,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }

    /**
     * Place the popover relative to its anchor: "bottom" renders it below
     * the anchor (arrow on the box's top edge, pointing up at it), "top"
     * renders it above (arrow on the bottom edge, pointing down).
     */
    public function withPlacement(string $placement): self
    {
        $next = new self(
            title: $this->title,
            content: $this->content,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            showArrow: $this->showArrow,
            placement: $placement,
        );
        $next->width = $this->width;
        $next->height = $this->height;
        return $next;
    }
}
