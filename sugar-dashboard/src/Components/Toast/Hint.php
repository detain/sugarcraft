<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Toast;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A hint / caption text component.
 *
 * Features:
 * - Display supplementary text information
 * - Multiple styles (normal, italic, bold, underline)
 * - Customizable color
 * - Optional icon prefix
 * - Wraps long text within allocated width
 *
 * Mirrors hint/caption UI concepts adapted to PHP with wither-style immutable setters.
 */
final class Hint implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /**
     * The style strings render() knows how to emphasise. A constructor argument
     * outside this set is a typo (sugar-dashboard-129: "italc"), so it is
     * refused at construction rather than silently rendered as 'normal'.
     */
    private const STYLES = ['normal', 'italic', 'bold', 'underline'];

    private ?int $width = null;
    private ?int $height = null;

    /**
     * @throws \InvalidArgumentException when $style is not one of normal, italic, bold or underline
     */
    public function __construct(
        private readonly string $text,
        private readonly ?Color $color = null,
        private readonly string $style = 'normal',
        private readonly string $icon = '',
    ) {
        if (!in_array($this->style, self::STYLES, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Unknown Hint style "%s" (expected normal, italic, bold or underline)',
                $this->style,
            ));
        }
    }

    /**
     * Create a new hint with default styling.
     *
     * Default: muted gray text.
     */
    public static function new(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#6B7280'),
            style: 'normal',
            icon: '',
        );
    }

    /**
     * Create a muted/secondary hint.
     */
    public static function muted(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#9CA3AF'),
            style: 'normal',
            icon: '',
        );
    }

    /**
     * Create an italic hint.
     */
    public static function italic(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#6B7280'),
            style: 'italic',
            icon: '',
        );
    }

    /**
     * Create an info-style hint.
     */
    public static function info(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#3B82F6'),
            style: 'normal',
            icon: 'ℹ',
        );
    }

    /**
     * Create a success-style hint.
     */
    public static function success(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#22C55E'),
            style: 'normal',
            icon: '✓',
        );
    }

    /**
     * Create a warning-style hint.
     */
    public static function warning(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#F59E0B'),
            style: 'normal',
            icon: '⚠',
        );
    }

    /**
     * Create a danger-style hint.
     */
    public static function danger(string $text): self
    {
        return new self(
            text: $text,
            color: Color::hex('#EF4444'),
            style: 'normal',
            icon: '✖',
        );
    }

    /**
     * Set the allocated dimensions for this hint.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the hint as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? 80;

        $content = $this->icon !== '' ? $this->icon . ' ' . $this->text : $this->text;

        // Apply styling
        $styleCode = match ($this->style) {
            'italic' => Ansi::ITALIC,
            'bold' => Ansi::BOLD,
            'underline' => Ansi::UNDERLINE,
            default => null,
        };

        // Apply color. When emphasis is present the per-line reset below also
        // clears the foreground, so the color rides on each line's head instead
        // of once at the block's head; without emphasis no per-line reset is
        // emitted and the head color survives across all wrapped lines
        // (the Tooltip STEP-05 lesson, sugar-dashboard-129 r1).
        $fg = $this->color !== null ? $this->color->toFg(ColorMode::profile()) : '';
        $result = '';

        // Word wrap if needed, then emphasise every line. A wrapped hint is
        // composited row by row, so the SGR codes must be re-applied inside
        // each line rather than once at the head — a single leading code never
        // reaches the lines below it (the Tooltip STEP-05 lesson). Narrowing
        // used to drop italic/bold/underline entirely. (sugar-dashboard-129)
        if ($useWidth > 0 && Width::string($content) > $useWidth) {
            $lines = $this->wrapText($content, $useWidth);
        } else {
            $lines = [$content];
        }
        if ($styleCode !== null) {
            $sgr = Ansi::sgr($styleCode);
            $lines = array_map(
                static fn (string $line): string => $fg . $sgr . $line . Ansi::reset(),
                $lines,
            );
        } else {
            $result .= $fg;
        }
        $result .= implode("\n", $lines);

        // Reset ANSI
        if ($this->color !== null) {
            $result .= Ansi::reset();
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
     * Calculate the natural dimensions of this hint.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $content = $this->icon !== '' ? $this->icon . ' ' . $this->text : $this->text;
        $useWidth = $this->width ?? 80;

        if ($useWidth > 0 && Width::string($content) > $useWidth) {
            $wrapped = $this->wrapText($content, $useWidth);
            return [$useWidth, count($wrapped)];
        }

        return [Width::string($content), 1];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the hint text.
     */
    public function withText(string $text): self
    {
        $next = new self(
            text: $text,
            color: $this->color,
            style: $this->style,
            icon: $this->icon,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the hint color.
     */
    public function withColor(?Color $color): self
    {
        $next = new self(
            text: $this->text,
            color: $color,
            style: $this->style,
            icon: $this->icon,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the hint style.
     *
     * @throws \InvalidArgumentException for a style outside normal/italic/bold/underline
     */
    public function withStyle(string $style): self
    {
        $next = new self(
            text: $this->text,
            color: $this->color,
            style: $style,
            icon: $this->icon,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the icon prefix.
     */
    public function withIcon(string $icon): self
    {
        $next = new self(
            text: $this->text,
            color: $this->color,
            style: $this->style,
            icon: $icon,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
