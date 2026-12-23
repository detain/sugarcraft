<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\StatusBar;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Bar\StatusBar as StyleStatusBar;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A horizontal status bar with multiple segments.
 *
 * Features:
 * - Left, center, and right segment support
 * - Configurable foreground/background colors
 * - Border characters to frame the bar
 * - Automatic width allocation across segments
 *
 * Mirrors the statusbar concept from bubble-tea but adapted
 * to PHP with wither-style immutable setters.
 *
 * The three-column layout — segment positioning, gap-fill and (ANSI-aware)
 * truncation, plus the left/right border caps — is delegated to the shared
 * {@see StyleStatusBar} primitive. This class stays a thin themed
 * wrapper that adds fg/bg colours, {@see \SugarCraft\Charts\Plot\Foundation\Sizer}
 * sizing and the plain-string withers on top.
 */
final class StatusBar implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    /**
     * Cell-width measurements of the segment and cap strings. Width::string is
     * ANSI-aware and not free, and one paint measured the same border pair
     * twice — once through getWidth()'s auto-size leg, once in the cap math
     * (finding sugar-dashboard-133). The keys are readonly strings, so the
     * memo can never go stale.
     *
     * @var array<string, int>
     */
    private array $cellWidths = [];

    /**
     * The delegated three-column layout, memoized per (segments, caps, width).
     * StyleStatusBar is a pure function of exactly those inputs and this
     * instance cannot change any of them: every wither hands out a fresh
     * object, and the one mutable knob (setSize) puts its value in the key.
     * Rebuilding the whole chain per tick repaint was the cost (finding
     * sugar-dashboard-133).
     */
    private ?string $barMemoKey = null;

    private ?string $barMemo = null;

    /**
     * @internal test seam — counts real delegate builds, never production logic.
     */
    private static int $barBuilds = 0;

    /**
     * @internal test seam — counts real Width::string calls, never production logic.
     */
    private static int $measurements = 0;

    public function __construct(
        private readonly string $left = '',
        private readonly string $center = '',
        private readonly string $right = '',
        private readonly ?Color $foreground = null,
        private readonly ?Color $background = null,
        private readonly string $leftBorder = '',
        private readonly string $rightBorder = '',
    ) {}

    /**
     * Create a new status bar with default styling.
     *
     * Default: purple foreground on dark background.
     */
    public static function new(): self
    {
        return new self(
            left: '',
            center: '',
            right: '',
            foreground: Color::hex('#874BFD'),
            background: Color::hex('#1A1B26'),
            leftBorder: '',
            rightBorder: '',
        );
    }

    /**
     * Set the allocated dimensions for this status bar.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the status bar as a string.
     */
    public function render(): string
    {
        $width = $this->getWidth();

        if ($width <= 0) {
            return '';
        }

        $borderWidth = $this->measure($this->leftBorder) + $this->measure($this->rightBorder);
        $availableWidth = max(0, $width - $borderWidth);

        if ($availableWidth <= 0) {
            return '';
        }

        $memoKey = $this->left . "\0" . $this->center . "\0" . $this->right
            . "\0" . $this->leftBorder . "\0" . $this->rightBorder . "\0" . $width;

        if ($this->barMemo !== null && $this->barMemoKey === $memoKey) {
            $bar = $this->barMemo;
        } else {
            self::$barBuilds++;

            // Delegate the three-column layout (fill + ANSI-aware truncation)
            // and the border caps to the shared status-bar primitive. Empty
            // segments collapse to nothing there, matching the previous
            // concatenation.
            $bar = StyleStatusBar::new()
                ->left($this->left)
                ->center($this->center)
                ->right($this->right)
                ->caps($this->leftBorder, $this->rightBorder)
                ->width($width)
                ->render();

            // The primitive already fills to $width; this only pads back the
            // pathological case where the caps alone exceed the target width.
            $totalWidth = $this->measure($bar);
            if ($totalWidth < $width) {
                $bar .= str_repeat(' ', $width - $totalWidth);
            }

            $this->barMemoKey = $memoKey;
            $this->barMemo = $bar;
        }

        // Apply colors if set (byte layout unchanged: bg, fg, bar, reset).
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
     * Get the width to use for the status bar.
     */
    private function getWidth(): int
    {
        if ($this->width !== null) {
            if ($this->width <= 0) {
                return 0;
            }
            return $this->width;
        }
        // Auto-size to fit all content
        $contentWidth = $this->measure($this->left) + $this->measure($this->center) + $this->measure($this->right);
        $borderWidth = $this->measure($this->leftBorder) + $this->measure($this->rightBorder);
        return max(1, $contentWidth + $borderWidth);
    }

    /**
     * Measured cell width of one string, memoized per instance.
     */
    private function measure(string $cell): int
    {
        if (!array_key_exists($cell, $this->cellWidths)) {
            self::$measurements++;
            $this->cellWidths[$cell] = Width::string($cell);
        }

        return $this->cellWidths[$cell];
    }

    /**
     * Calculate the natural dimensions of this status bar.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $w = $this->getWidth();
        return [$w > 0 ? $w : 1, 1];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the left segment content.
     */
    public function withLeft(string $left): self
    {
        $next = new self(
            left: $left,
            center: $this->center,
            right: $this->right,
            foreground: $this->foreground,
            background: $this->background,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the center segment content.
     */
    public function withCenter(string $center): self
    {
        $next = new self(
            left: $this->left,
            center: $center,
            right: $this->right,
            foreground: $this->foreground,
            background: $this->background,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the right segment content.
     */
    public function withRight(string $right): self
    {
        $next = new self(
            left: $this->left,
            center: $this->center,
            right: $right,
            foreground: $this->foreground,
            background: $this->background,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set all segment contents at once.
     */
    public function withSegments(string $left, string $center, string $right): self
    {
        $next = new self(
            left: $left,
            center: $center,
            right: $right,
            foreground: $this->foreground,
            background: $this->background,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the foreground color.
     */
    public function withForeground(?Color $color): self
    {
        $next = new self(
            left: $this->left,
            center: $this->center,
            right: $this->right,
            foreground: $color,
            background: $this->background,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the background color.
     */
    public function withBackground(?Color $color): self
    {
        $next = new self(
            left: $this->left,
            center: $this->center,
            right: $this->right,
            foreground: $this->foreground,
            background: $color,
            leftBorder: $this->leftBorder,
            rightBorder: $this->rightBorder,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set border characters for left and right sides.
     */
    public function withBorders(string $left, string $right): self
    {
        $next = new self(
            left: $this->left,
            center: $this->center,
            right: $this->right,
            foreground: $this->foreground,
            background: $this->background,
            leftBorder: $left,
            rightBorder: $right,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
