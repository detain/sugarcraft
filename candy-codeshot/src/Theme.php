<?php

declare(strict_types=1);

namespace SugarCraft\CodeShot;

use SugarCraft\CodeShot\Theme\NormalizesHexColor;
use SugarCraft\CodeShot\Theme\SanitizesFontFamily;
use SugarCraft\Core\Util\Palettes;

/**
 * Visual theme shared by {@see SvgRenderer} and {@see PngRenderer}.
 * Carries the colors of every surface the renderers paint
 * (background, foreground, frame chrome, window controls, line
 * highlight band), plus
 * typographic settings (font family, size, line height). The active
 * window-chrome style lives on the renderers, not the theme.
 *
 * Related to charmbracelet/freeze's `Theme` but not a mirror of it:
 * freeze sources its chrome (border, shadow, window buttons) from a
 * separate style.Theme, while this class carries those chrome slots
 * directly, and it additionally carries the nullable syntax-token slots
 * below, which freeze has no equivalent for. Built-in presets cover the
 * common dark / light / Dracula / Tokyo Night / Nord palettes.
 *
 * Chrome and syntax are two separate axes: the window buttons,
 * border and gutter are chrome, and imported themes may only paint the
 * syntax slots — {@see \SugarCraft\CodeShot\Theme\VsCodeThemeLoader} and
 * {@see \SugarCraft\CodeShot\Theme\FlatPaletteThemeLoader} route token scopes
 * here, never onto the window colors, so a `keyword` scope can no
 * longer tint the traffic lights. Null token slots fall back to the
 * contrast heuristic in {@see CodeHighlighter::forTheme()}.
 */
final class Theme
{
    use NormalizesHexColor;
    use SanitizesFontFamily;

    public readonly string $background;
    public readonly string $foreground;
    public readonly string $border;
    public readonly string $shadow;
    public readonly string $lineNumber;
    public readonly string $windowRed;
    public readonly string $windowYellow;
    public readonly string $windowGreen;
    public readonly string $fontFamily;
    public readonly float $fontSize;
    public readonly float $lineHeight;
    public readonly ?string $highlight;
    /**
     * Syntax-token colors a theme carries for code text (the loaders'
     * own vocabularies). Null means "the theme says nothing about this
     * token" and {@see CodeHighlighter::forTheme()} falls back to its
     * contrast heuristic. The renderers never paint chrome from these.
     */
    public readonly ?string $keyword;
    public readonly ?string $string;
    public readonly ?string $number;
    public readonly ?string $comment;
    public readonly ?string $type;

    /**
     * Validate every slot at the trust boundary, so a constructed Theme
     * carries no junk for the tree downstream to re-defend. Colors ride
     * the loaders' own hex law: normalized to 6-digit lowercase #rrggbb
     * (#rgb expanded, #rrggbbaa truncated to its rgb pair, exactly as
     * {@see Theme\NormalizesHexColor} does), and anything the law rejects
     * throws instead of reaching an SVG paint attribute. $shadow must be a
     * numeric rgba() compositing value. $fontFamily rides the loaders'
     * sanitizer — junk falls back to the house stack, never refuses.
     * fontSize and lineHeight must be finite and positive: one negative
     * term made the renderers' pixel-gate product negative so the gate
     * could never fire, and NaN reached the output as literal
     * width="NAN" geometry.
     */
    public function __construct(
        string $background,
        string $foreground,
        string $border,
        string $shadow,
        string $lineNumber,
        string $windowRed,
        string $windowYellow,
        string $windowGreen,
        string $fontFamily = 'Hack, "JetBrains Mono", Menlo, Consolas, monospace',
        float $fontSize = 14.0,
        float $lineHeight = 1.4,
        ?string $highlight = null,
        ?string $keyword = null,
        ?string $string = null,
        ?string $number = null,
        ?string $comment = null,
        ?string $type = null,
    ) {
        $this->background   = self::requireHexColor('background', $background);
        $this->foreground   = self::requireHexColor('foreground', $foreground);
        $this->border       = self::requireHexColor('border', $border);
        $this->shadow       = self::requireRgbaColor($shadow);
        $this->lineNumber   = self::requireHexColor('lineNumber', $lineNumber);
        $this->windowRed    = self::requireHexColor('windowRed', $windowRed);
        $this->windowYellow = self::requireHexColor('windowYellow', $windowYellow);
        $this->windowGreen  = self::requireHexColor('windowGreen', $windowGreen);
        $this->fontFamily   = self::sanitizeFontFamily($fontFamily);
        $this->fontSize     = self::requirePositive('fontSize', $fontSize);
        $this->lineHeight   = self::requirePositive('lineHeight', $lineHeight);
        $this->highlight    = $highlight === null ? null : self::requireHexColor('highlight', $highlight);
        $this->keyword      = $keyword === null ? null : self::requireHexColor('keyword', $keyword);
        $this->string       = $string === null ? null : self::requireHexColor('string', $string);
        $this->number       = $number === null ? null : self::requireHexColor('number', $number);
        $this->comment      = $comment === null ? null : self::requireHexColor('comment', $comment);
        $this->type         = $type === null ? null : self::requireHexColor('type', $type);
    }

    /**
     * The loaders' hex law as a door: normalize first (so #rgb and
     * #rrggbbaa spellings enter the tree as the 6-digit form every sink
     * already accepts), then refuse what is still not #rrggbb.
     */
    private static function requireHexColor(string $slot, string $value): string
    {
        $normalized = self::normalizeHex($value);
        if (!self::isValidHexColor($normalized)) {
            throw new \InvalidArgumentException("Theme color slot {$slot} must be a #rgb, #rrggbb or #rrggbbaa hex color, got '{$value}'");
        }

        return $normalized;
    }

    /**
     * Shadow is a compositing value, not a palette color: the SVG engine
     * writes it into feDropShadow's flood-color, so it must stay a plain
     * numeric rgba() with in-range components.
     */
    private static function requireRgbaColor(string $value): string
    {
        if (preg_match('/^rgba\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d*\.?\d+)\s*\)$/', $value, $m) !== 1) {
            throw new \InvalidArgumentException("Theme shadow must be an rgba(r, g, b, a) color, got '{$value}'");
        }
        if ((int) $m[1] > 255 || (int) $m[2] > 255 || (int) $m[3] > 255 || (float) $m[4] > 1.0) {
            throw new \InvalidArgumentException("Theme shadow rgba components must be 0-255 with alpha 0-1, got '{$value}'");
        }

        return $value;
    }

    /**
     * One non-finite or non-positive typography term is the whole gate
     * bypass: the renderers multiply cell size by line count, so a
     * negative factor flips the sign of the oversized-output check and
     * NaN silences it outright.
     */
    private static function requirePositive(string $slot, float $value): float
    {
        if (!is_finite($value) || $value <= 0) {
            throw new \InvalidArgumentException("Theme {$slot} must be a finite positive number, got {$value}");
        }

        return $value;
    }

    /** Default dark theme (charm-ish). */
    public static function dark(): self
    {
        return new self(
            background:   '#0d1117',
            foreground:   '#c9d1d9',
            border:       '#30363d',
            shadow:       'rgba(0, 0, 0, 0.5)',
            lineNumber:   '#6e7681',
            windowRed:    '#ff5f56',
            windowYellow: '#ffbd2e',
            windowGreen:  '#27c93f',
            highlight:    '#2d333b',
        );
    }

    public static function light(): self
    {
        return new self(
            background:   '#f6f8fa',
            foreground:   '#24292f',
            border:       '#d0d7de',
            shadow:       'rgba(0, 0, 0, 0.15)',
            lineNumber:   '#8c959f',
            windowRed:    '#ff5f56',
            windowYellow: '#ffbd2e',
            windowGreen:  '#27c93f',
            highlight:    '#fff9c4',
        );
    }

    public static function dracula(): self
    {
        return new self(
            background:   Palettes::DRACULA['background'],
            foreground:   Palettes::DRACULA['foreground'],
            border:       Palettes::DRACULA['currentLine'],
            shadow:       'rgba(0, 0, 0, 0.5)', // not a Dracula palette color — keep as literal
            lineNumber:   Palettes::DRACULA['comment'],
            windowRed:    Palettes::DRACULA['red'],
            // Candy-codeshot deliberately uses Dracula 'yellow' for the window button;
            // this differs from sugar-style's 'warning' → 'orange' mapping.
            windowYellow: Palettes::DRACULA['yellow'],
            windowGreen:  Palettes::DRACULA['green'],
            highlight:    '#44475a',
        );
    }

    public static function tokyoNight(): self
    {
        return new self(
            background:   '#1a1b26',
            foreground:   '#a9b1d6',
            border:       '#414868',
            shadow:       'rgba(0, 0, 0, 0.5)',
            lineNumber:   '#565f89',
            windowRed:    '#f7768e',
            windowYellow: '#e0af68',
            windowGreen:  '#9ece6a',
            highlight:    '#2f334d',
        );
    }

    public static function nord(): self
    {
        return new self(
            background:   '#2e3440',
            foreground:   '#d8dee9',
            border:       '#4c566a',
            shadow:       'rgba(0, 0, 0, 0.4)',
            lineNumber:   '#4c566a',
            windowRed:    '#bf616a',
            windowYellow: '#ebcb8b',
            windowGreen:  '#a3be8c',
            highlight:    '#3b4252',
        );
    }
}
