<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot;

use SugarCraft\Core\Util\Width;

/**
 * Renders text (with optional ANSI styling) to a PNG image via GD.
 * Requires ext-gd.
 *
 * Covers charmbracelet/freeze's PNG output mode with a separate backend:
 * upstream freeze rasterises its own SVG document, while this class draws
 * the frame directly with GD — same advertised output shape, deliberately
 * not the same pipeline (no SVG, no external rasteriser). Supports:
 *
 *  - macOS-style window-control "traffic lights" (`withWindow(true)`)
 *  - Padding around the code area
 *  - Frame corners stay square (rounding is an SVG feature; the CLI
 *    announces --border-radius as dropped in PNG mode)
 *  - Optional drop shadow
 *  - Line numbers in the gutter
 *  - Inline ANSI SGR color parsing — foreground colors from the
 *    rendered tokens become colored text segments, and background
 *    colors are painted as bands behind them. Attribute flags (bold,
 *    italic, underline) cannot be honored: the built-in bitmap font
 *    has no such variants.
 *
 * Uses GD's built-in bitmap fonts (imagestring) for portability — no
 * TTF font file required. Because the bitmap font is fixed, the theme's
 * `fontSize`/`lineHeight` are not honored here (SVG only), and there is
 * no PNG equivalent of font embedding, ligatures or line highlighting;
 * the CLI announces those drops on stderr instead of ignoring them.
 *
 * @warning GD bitmap fonts do not support Unicode; multi-byte characters
 *          (including emoji, CJK, and most non-Latin scripts) will render
 *          as garbage. Use {@see SvgRenderer} for non-ASCII content.
 */
final class PngRenderer
{
    /** Built-in font size mapping: font number => [width, height] */
    private const FONT_SIZE = [
        1 => [5, 8],
        2 => [6, 13],
        3 => [7, 13],
        4 => [8, 16],
        5 => [8, 16],
    ];

    private const DEFAULT_FONT = 5;

    public readonly int $padding;

    public readonly int $borderRadius;

    /** Upper bound accepted for padding (cells); the ctor and withers door the value. */
    public const MAX_PADDING = 4096;

    /** Upper bound for corner rounding (pixels); the ctor and withers door the value. */
    public const MAX_BORDER_RADIUS = 256;

    /**
     * Hard ceiling on output pixels (~40M) to bound GD memory. With the cs-10
     * in-place shadow fill the render allocates ONE canvas at this size
     * (peak ~= 4 bytes/pixel); the pre-cure second full-canvas blit buffer
     * doubled it silently.
     */
    public const MAX_PNG_PIXELS = 40_000_000;

    /** Down/right offset (px) of the shadow rect from the frame corner. */
    private const SHADOW_OFFSET = 6;

    /** @var \WeakMap<\GdImage, array<string, int>> Per-image color cache */
    private \WeakMap $colorCache;

    public function __construct(
        public readonly Theme $theme       = new Theme(
            background:   '#0d1117',
            foreground:   '#c9d1d9',
            border:       '#30363d',
            shadow:       'rgba(0, 0, 0, 0.5)',
            lineNumber:   '#6e7681',
            windowRed:    '#ff5f56',
            windowYellow: '#ffbd2e',
            windowGreen:  '#27c93f',
        ),
        public readonly bool $window       = true,
        public readonly bool $shadow       = true,
        public readonly bool $border       = true,
        public readonly bool $lineNumbers  = false,
        public readonly WindowStyle $windowStyle = WindowStyle::Macos,
        int $padding = 24,
        int $borderRadius = 8,
    ) {
        // Mirror SvgRenderer's constructor door (M13).
        $this->padding      = max(0, min(self::MAX_PADDING, $padding));
        $this->borderRadius = max(0, min(self::MAX_BORDER_RADIUS, $borderRadius));
        $this->colorCache = new \WeakMap();
    }

    public static function dark():       self { return new self(theme: Theme::dark()); }
    public static function light():      self { return new self(theme: Theme::light()); }
    public static function dracula():    self { return new self(theme: Theme::dracula()); }
    public static function tokyoNight(): self { return new self(theme: Theme::tokyoNight()); }
    public static function nord():       self { return new self(theme: Theme::nord()); }

    public function withTheme(Theme $t):       self { return $this->copy(theme: $t); }
    public function withPadding(int $p):       self { return $this->copy(padding: max(0, min(self::MAX_PADDING, $p))); }
    public function withWindow(bool $on):      self { return $this->copy(window: $on); }
    public function withShadow(bool $on):      self { return $this->copy(shadow: $on); }
    public function withBorder(bool $on):      self { return $this->copy(border: $on); }
    public function withLineNumbers(bool $on): self { return $this->copy(lineNumbers: $on); }
    public function withBorderRadius(int $r):  self { return $this->copy(borderRadius: max(0, min(self::MAX_BORDER_RADIUS, $r))); }
    public function withWindowStyle(WindowStyle|string $style): self
    {
        $style = $style instanceof WindowStyle ? $style : WindowStyle::from($style);
        return $this->copy(windowStyle: $style);
    }

    /**
     * Render `$text` (which may contain ANSI escape sequences) to a
     * PNG image and return the bytes.
     *
     * @throws \RuntimeException if ext-gd is not loaded
     * @note Unicode content produces incorrect output with GD's built-in
     *       bitmap fonts. For syntax highlighted code with non-ASCII
     *       characters, use {@see SvgRenderer} instead.
     */
    public function render(string $text): string
    {
        if (!extension_loaded('gd')) {
            throw new \RuntimeException(
                'ext-gd is required for PNG output. Install it or use SvgRenderer instead.'
            );
        }

        $lines = explode("\n", rtrim($text, "\n"));
        [$cellW, $cellH] = self::FONT_SIZE[self::DEFAULT_FONT];

        [, $gutter, $contentWidth, $contentHeight, $headerHeight, $shadowMargin, $totalW, $totalH] =
            LayoutCalculator::calculate(
                lines: $lines,
                lineNumbers: $this->lineNumbers,
                padding: $this->padding,
                window: $this->window,
                shadow: $this->shadow,
                cellW: $cellW,
                cellH: $cellH,
                // Mirror SvgRenderer: no painted title bar means no reserved
                // 36px band.
                chrome: $this->windowStyle !== WindowStyle::None,
            );

        // Ensure integer dimensions for GD functions.
        $totalW = (int) $totalW;
        $totalH = (int) $totalH;

        $frameWidth  = (int) ($contentWidth + $this->padding * 2);
        $frameHeight = (int) ($contentHeight + $this->padding * 2 + $headerHeight);

        if ($totalW * $totalH > self::MAX_PNG_PIXELS) {
            throw new Support\OutputTooLarge('PNG', $totalW, $totalH, self::MAX_PNG_PIXELS);
        }

        $img = imagecreatetruecolor((int) $totalW, (int) $totalH);
        if ($img === false) {
            throw new Support\GdImageCreateFailed();
        }

        // Fill with transparent first for shadow blending.
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        imagefill($img, 0, 0, $transparent);

        // Parse colors once.
        $bgColor    = $this->allocateColor($img, $this->theme->background);
        $borderColor = $this->theme->border ? $this->allocateColor($img, $this->theme->border) : null;

        // Draw shadow if enabled. cs-10: this used to render into a SECOND
        // full-canvas truecolor buffer ($totalW x $totalH) and imagecopy it
        // back — doubling peak GD memory to blit one opaque rectangle. With
        // alpha blending off (set above), the whole-canvas copy is exactly
        // "shadow rect pixels inside the rectangle, transparent outside"
        // onto an already-transparent canvas, so filling the offset rect
        // in place is byte-identical. One fill, one canvas.
        if ($this->shadow) {
            imagefilledrectangle(
                $img,
                $shadowMargin + self::SHADOW_OFFSET,
                $shadowMargin + self::SHADOW_OFFSET,
                $shadowMargin + $frameWidth - 1 + self::SHADOW_OFFSET,
                $shadowMargin + $frameHeight - 1 + self::SHADOW_OFFSET,
                imagecolorallocatealpha($img, 0, 0, 0, 60),
            );
        }

        // Draw background frame.
        imagefilledrectangle(
            $img,
            $shadowMargin,
            $shadowMargin,
            $shadowMargin + $frameWidth - 1,
            $shadowMargin + $frameHeight - 1,
            $bgColor,
        );

        // Draw border if enabled.
        if ($this->border && $borderColor !== null) {
            imagerectangle(
                $img,
                $shadowMargin,
                $shadowMargin,
                $shadowMargin + $frameWidth - 1,
                $shadowMargin + $frameHeight - 1,
                $borderColor,
            );
        }

        // Draw window controls.
        if ($this->window) {
            $this->buildWindowChrome($img, $shadowMargin, $frameWidth);
        }

        // Draw text.
        $textY0 = $shadowMargin + $this->padding + $headerHeight;
        $textX0 = $shadowMargin + $this->padding;

        $lineNumColor = $this->allocateColor($img, $this->theme->lineNumber);
        $fgColor      = $this->allocateColor($img, $this->theme->foreground);

        $sgrCarry = null;
        foreach ($lines as $i => $line) {
            $y = $textY0 + $i * $cellH;
            if ($this->lineNumbers) {
                $num = str_pad((string) ($i + 1), max(2, strlen((string) count($lines))), ' ', STR_PAD_LEFT);
                imagestring($img, self::DEFAULT_FONT, $textX0, $y, $num, $lineNumColor);
            }
            $segments = AnsiParser::parse($line, $sgrCarry);
            $x = $textX0 + $gutter * $cellW;
            foreach ($segments as $seg) {
                $segW = (int) round(Width::of($seg->text) * $cellW);
                if ($seg->bg !== null) {
                    imagefilledrectangle(
                        $img,
                        (int) $x,
                        (int) $y,
                        (int) $x + $segW - 1,
                        (int) $y + max(1, (int) round($cellH)) - 1,
                        $this->allocateColor($img, $seg->bg)
                    );
                }
                $color = $seg->fg !== null
                    ? $this->allocateColor($img, $seg->fg)
                    : $fgColor;
                imagestring($img, self::DEFAULT_FONT, $x, $y, $seg->text, $color);
                $x += $segW;
            }
        }

        ob_start();
        $ok = imagepng($img);
        imagedestroy($img);
        if (!$ok) {
            ob_end_clean();
            throw new Support\GdWriteFailed();
        }
        $png = ob_get_clean();
        return $png;
    }

    /**
     * Allocate a GD color from a hex string, reusing cached allocations
     * per image to avoid leaks.
     *
     * @param \GdImage $img
     * @param string $hex Hex color like '#0d1117'
     * @return int GD color index
     */
    private function allocateColor(\GdImage $img, string $hex): int
    {
        // cs-26: cache hit first. Values only enter the cache after passing
        // the validator below, so a hit needs no re-match — the old order
        // ran the regex on every call despite the WeakMap memo.
        if (isset($this->colorCache[$img][$hex])) {
            return $this->colorCache[$img][$hex];
        }

        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) {
            // hexdec(substr(...)) on malformed input silently yielded 0 —
            // a black-on-black invisibility bug. Name the bad value instead.
            throw new \InvalidArgumentException("PNG color must be a 6-digit #rrggbb hex string, got '{$hex}'");
        }

        if (!isset($this->colorCache[$img])) {
            $this->colorCache[$img] = [];
        }
        $cache = &$this->colorCache[$img];

        $r = hexdec(substr($hex, 1, 2));
        $g = hexdec(substr($hex, 3, 2));
        $b = hexdec(substr($hex, 5, 2));

        $color = imagecolorallocate($img, $r, $g, $b);
        if ($color === false) {
            // A refused allocation answers with a best-effort white that is
            // NOT a mapping: the old code fell through to the cache write at
            // the bottom of this method, so one exhaustion moment pinned the
            // requested hex to white for the image's whole lifetime — the
            // exact silent-substitute class the hex validator above refuses.
            // Returning uncached keeps every later request an honest fresh
            // attempt. If the false was real exhaustion the white cannot
            // succeed either, and the throw stays loud and descriptive at
            // the failing call (never a cached false handed out until a
            // `: int` TypeError miles from the cause).
            $fallback = imagecolorallocate($img, 255, 255, 255);
            if ($fallback === false) {
                throw new \RuntimeException(
                    "GD ran out of palette entries and could not even allocate the white fallback (color '{$hex}')"
                );
            }
            return $fallback;
        }

        $cache[$hex] = $color;
        return $color;
    }

    private function buildWindowChrome(\GdImage $img, int $shadowMargin, int $frameWidth): void
    {
        match ($this->windowStyle) {
            WindowStyle::Macos => $this->buildMacosWindow($img, $shadowMargin),
            WindowStyle::WindowsTerminal => $this->buildWindowsTerminalWindow($img, $shadowMargin, $frameWidth),
            WindowStyle::ITerm2 => $this->buildITerm2Window($img, $shadowMargin),
            WindowStyle::Hyper => $this->buildHyperWindow($img, $shadowMargin, $frameWidth),
            WindowStyle::None => null,
        };
    }

    private function buildMacosWindow(\GdImage $img, int $shadowMargin): void
    {
        $geo = WindowChromeGeometry::macos($shadowMargin);
        // Note: $geo->base == $geo->cy in macOS geometry (center x == left edge of first circle)
        $cx = $geo->base;

        $red    = $this->allocateColor($img, $this->theme->windowRed);
        $yellow = $this->allocateColor($img, $this->theme->windowYellow);
        $green  = $this->allocateColor($img, $this->theme->windowGreen);

        $colors = [$red, $yellow, $green];
        foreach ($colors as $i => $color) {
            imagefilledellipse($img, $cx + $i * $geo->gap, $geo->cy, $geo->r * 2, $geo->r * 2, $color);
        }
    }

    private function buildWindowsTerminalWindow(\GdImage $img, int $shadowMargin, int $frameWidth): void
    {
        $geo = WindowChromeGeometry::windowsTerminal($shadowMargin, $frameWidth);
        $titleBarY = $shadowMargin;
        $rightEdge = $shadowMargin + $frameWidth - 12;

        // Title bar background (dark)
        $titleBarBg = $this->allocateColor($img, '#1e1e1e');
        imagefilledrectangle($img, $shadowMargin, $titleBarY, $shadowMargin + $geo->frameWidth - 1, $titleBarY + $geo->titleBarHeight - 1, $titleBarBg);

        // Title bar border
        $titleBarBorder = $this->allocateColor($img, '#303030');
        imagerectangle($img, $shadowMargin, $titleBarY, $shadowMargin + $geo->frameWidth - 1, $titleBarY + $geo->titleBarHeight - 1, $titleBarBorder);

        // Windows-style buttons
        $buttonColors = ['#444444', '#444444', '#444444'];
        $buttonY = $titleBarY + ($geo->titleBarHeight - $geo->buttonSize) / 2;

        foreach ([0, 1, 2] as $i) {
            $bx = $rightEdge - ($geo->buttonSize + $geo->buttonGap) * (3 - $i);
            $btnColor = $this->allocateColor($img, $buttonColors[$i]);
            imagefilledrectangle($img, $bx, $buttonY, $bx + $geo->buttonSize - 1, $buttonY + $geo->buttonSize - 1, $btnColor);
        }
    }

    private function buildITerm2Window(\GdImage $img, int $shadowMargin): void
    {
        $geo = WindowChromeGeometry::iterm2($shadowMargin);
        // Note: $geo->base == $geo->cy in iTerm2 geometry
        $cx = $geo->base;

        $red    = $this->allocateColor($img, $this->theme->windowRed);
        $yellow = $this->allocateColor($img, $this->theme->windowYellow);
        $green  = $this->allocateColor($img, $this->theme->windowGreen);

        $colors = [$red, $yellow, $green];
        foreach ($colors as $i => $color) {
            imagefilledellipse($img, $cx + $i * $geo->gap, $geo->cy, $geo->r * 2, $geo->r * 2, $color);
        }
    }

    private function buildHyperWindow(\GdImage $img, int $shadowMargin, int $frameWidth): void
    {
        $geo = WindowChromeGeometry::hyper($shadowMargin, $frameWidth);
        $titleBarY = $shadowMargin;

        // Title bar background
        $titleBarBg = $this->allocateColor($img, $this->theme->border);
        imagefilledrectangle($img, $shadowMargin, $titleBarY, $shadowMargin + $geo->frameWidth - 1, $titleBarY + $geo->titleBarHeight - 1, $titleBarBg);

        // Traffic lights
        $red    = $this->allocateColor($img, $this->theme->windowRed);
        $yellow = $this->allocateColor($img, $this->theme->windowYellow);
        $green  = $this->allocateColor($img, $this->theme->windowGreen);

        $colors = [$red, $yellow, $green];
        foreach ($colors as $i => $color) {
            imagefilledellipse($img, $geo->base + $i * $geo->gap, $geo->cy, $geo->r * 2, $geo->r * 2, $color);
        }
    }

    private function copy(
        ?Theme $theme = null,
        ?int $padding = null,
        ?bool $window = null,
        ?bool $shadow = null,
        ?bool $border = null,
        ?bool $lineNumbers = null,
        ?int $borderRadius = null,
        ?WindowStyle $windowStyle = null,
    ): self {
        return new self(
            theme:        $theme        ?? $this->theme,
            padding:      $padding      ?? $this->padding,
            window:       $window       ?? $this->window,
            shadow:       $shadow       ?? $this->shadow,
            border:       $border       ?? $this->border,
            lineNumbers:  $lineNumbers  ?? $this->lineNumbers,
            borderRadius: $borderRadius ?? $this->borderRadius,
            windowStyle:  $windowStyle  ?? $this->windowStyle,
        );
    }
}
