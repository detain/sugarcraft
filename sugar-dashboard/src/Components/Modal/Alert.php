<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * An alert / message box component.
 *
 * Displays a message with optional:
 * - Title/header text
 * - Different severity styles (info, warning, error, success)
 * - Border accent columns on both sides
 * - Icon prefix
 *
 * Mirrors the alert concept from bubble-tea/lipgloss but adapted
 * to PHP with wither-style immutable setters.
 */
final class Alert implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly string $message,
        private readonly ?string $title = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $backgroundColor = null,
        private readonly ?Color $foregroundColor = null,
        private readonly string $borderChar = '│',
        private readonly string $icon = '',
    ) {}

    /**
     * Create a new alert with default styling.
     *
     * Default: blue-bordered info alert.
     */
    public static function new(string $message): self
    {
        return new self(
            message: $message,
            title: null,
            borderColor: Color::hex('#3B82F6'),
            backgroundColor: Color::hex('#1E3A5F'),
            foregroundColor: Color::hex('#E5E7EB'),
            borderChar: '│',
            icon: 'ℹ',
        );
    }

    /**
     * Create an info-style alert.
     */
    public static function info(string $message): self
    {
        return new self(
            message: $message,
            title: null,
            borderColor: Color::hex('#3B82F6'),
            backgroundColor: Color::hex('#1E3A5F'),
            foregroundColor: Color::hex('#E5E7EB'),
            borderChar: '│',
            icon: 'ℹ',
        );
    }

    /**
     * Create a warning-style alert.
     */
    public static function warning(string $message): self
    {
        return new self(
            message: $message,
            title: null,
            borderColor: Color::hex('#F59E0B'),
            backgroundColor: Color::hex('#451A03'),
            foregroundColor: Color::hex('#FEF3C7'),
            borderChar: '│',
            icon: '⚠',
        );
    }

    /**
     * Create an error/danger-style alert.
     */
    public static function error(string $message): self
    {
        return new self(
            message: $message,
            title: null,
            borderColor: Color::hex('#EF4444'),
            backgroundColor: Color::hex('#450A0A'),
            foregroundColor: Color::hex('#FEE2E2'),
            borderChar: '│',
            icon: '✖',
        );
    }

    /**
     * Create a success-style alert.
     */
    public static function success(string $message): self
    {
        return new self(
            message: $message,
            title: null,
            borderColor: Color::hex('#22C55E'),
            backgroundColor: Color::hex('#052E16'),
            foregroundColor: Color::hex('#DCFCE7'),
            borderChar: '│',
            icon: '✓',
        );
    }

    /**
     * Set the allocated dimensions for this alert.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the alert as a string.
     */
    public function render(): string
    {
        $useWidth = $this->width ?? 40;
        $textWidth = max(0, $useWidth - 4); // walls + one pad cell per side

        // Colors open and reset INSIDE every painted row (sibling Modal.php,
        // finding sugar-dashboard-061): the border paints the walls, the
        // background spans the interior cells, and the foreground finally
        // reaches the text it was set for — every factory shipped a
        // foregroundColor that render() never read (finding
        // sugar-dashboard-032). Null colors collapse both parts to '' so an
        // uncolored alert emits plain bytes.
        $profile = ColorMode::profile();
        $borderSgr = $this->borderColor !== null ? $this->borderColor->toFg($profile) : '';
        $bgSgr = $this->backgroundColor !== null ? $this->backgroundColor->toBg($profile) : '';
        $fgSgr = $this->foregroundColor !== null ? $this->foregroundColor->toFg($profile) : '';
        $interiorEnd = ($bgSgr !== '' || $fgSgr !== '') ? Ansi::reset() : '';
        $rowEnd = $borderSgr !== '' ? Ansi::reset() : '';

        $rows = [];
        foreach ($this->contentLines($textWidth) as $line) {
            // Family law (sibling Popover::renderContent): a single
            // over-long word cannot wrap; clip it so the frame invariant
            // (every painted row is exactly useWidth cells) holds.
            $line = Width::truncateAnsi($line, $textWidth);
            $pad = str_repeat(' ', max(0, $textWidth - Width::string($line)));
            $interior = ' ' . $line . $pad . ' ';
            $rows[] = $borderSgr . $this->borderChar
                . $bgSgr . $fgSgr . $interior . $interiorEnd
                . $borderSgr . $this->borderChar . $rowEnd;
        }

        return implode("\n", $rows) . Ansi::reset();
    }

    /**
     * The wrapped content lines — the single source both render() and
     * innerSize() read, so the measured height can never drift from the
     * painted row count (finding sugar-dashboard-032: render() wrapped
     * message+icon while innerSize() wrapped the bare message, so the
     * icon's cells undercounted the height whenever they tipped a word
     * onto a new line).
     *
     * @return list<string>
     */
    private function contentLines(int $textWidth): array
    {
        $lines = [];

        if ($this->title !== null) {
            $lines = array_merge($lines, $this->wrapText($this->title, $textWidth));
        }

        $messageWithIcon = $this->icon !== '' ? $this->icon . ' ' . $this->message : $this->message;
        $lines = array_merge($lines, $this->wrapText($messageWithIcon, $textWidth));

        return $lines === [] ? [''] : $lines;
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
     * Calculate the natural dimensions of this alert.
     *
     * The height is the count of the very lines render() will paint —
     * title and message+icon through one shared wrap — so an allocating
     * host can never clip the surface it measured (finding
     * sugar-dashboard-032).
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $useWidth = $this->width ?? 40;
        $textWidth = max(0, $useWidth - 4);

        return [$useWidth, max(1, count($this->contentLines($textWidth)))];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the alert message.
     */
    public function withMessage(string $message): self
    {
        return new self(
            message: $message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
        );
    }

    /**
     * Set the alert title.
     */
    public function withTitle(?string $title): self
    {
        return new self(
            message: $this->message,
            title: $title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
        );
    }

    /**
     * Set the border color.
     */
    public function withBorderColor(?Color $color): self
    {
        return new self(
            message: $this->message,
            title: $this->title,
            borderColor: $color,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
        );
    }

    /**
     * Set the background color.
     */
    public function withBackgroundColor(?Color $color): self
    {
        return new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $color,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
        );
    }

    /**
     * Set the foreground (text) color.
     */
    public function withForegroundColor(?Color $color): self
    {
        return new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $color,
            borderChar: $this->borderChar,
            icon: $this->icon,
        );
    }

    /**
     * Set the border character.
     */
    public function withBorderChar(string $char): self
    {
        return new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $char,
            icon: $this->icon,
        );
    }

    /**
     * Set the icon prefix.
     */
    public function withIcon(string $icon): self
    {
        return new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $icon,
        );
    }
}
