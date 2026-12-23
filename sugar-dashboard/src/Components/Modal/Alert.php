<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Dashboard\Components\Toast\Level;

/**
 * An alert / message box component.
 *
 * Displays a message with optional:
 * - Title/header text
 * - Different severity styles (info, warning, error, success)
 * - Border accent columns on both sides
 * - Icon prefix
 *
 * The severity presets now ride the library-wide {@see Level} VO (finding
 * sugar-dashboard-041): every factory carries its level, and the triple
 * and icon they paint are that enum's shared palette — so an alert built
 * here, a Toast and a Feedback\InlineAlert agree on what "error" looks
 * like and a host can hand any of them the same Level.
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
        // Severity this alert was styled for (finding sugar-dashboard-041);
        // null for a bare ctor alert with no preset applied.
        private readonly ?Level $level = null,
    ) {}

    /**
     * Create a new alert with default styling.
     *
     * Default: blue-bordered info alert.
     */
    public static function new(string $message): self
    {
        return self::styledFor(Level::Info, $message);
    }

    /**
     * Create an info-style alert.
     */
    public static function info(string $message): self
    {
        return self::styledFor(Level::Info, $message);
    }

    /**
     * Create a warning-style alert.
     */
    public static function warning(string $message): self
    {
        return self::styledFor(Level::Warning, $message);
    }

    /**
     * Create an error/danger-style alert.
     */
    public static function error(string $message): self
    {
        return self::styledFor(Level::Error, $message);
    }

    /**
     * Create a success-style alert.
     */
    public static function success(string $message): self
    {
        return self::styledFor(Level::Success, $message);
    }

    /**
     * The one place a severity becomes a styled alert: the border/background/
     * foreground triple and the icon all come off the shared {@see Level}
     * palette, so these presets and the toast family cannot drift apart.
     */
    private static function styledFor(Level $level, string $message): self
    {
        [$background, $foreground, $border] = $level->palette();

        return new self(
            message: $message,
            title: null,
            borderColor: Color::hex($border),
            backgroundColor: Color::hex($background),
            foregroundColor: Color::hex($foreground),
            borderChar: '│',
            icon: $level->icon(),
            level: $level,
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
     * The severity this alert was styled for, or null for a bare
     * constructor-built alert that never went through a preset.
     */
    public function level(): ?Level
    {
        return $this->level;
    }

    /**
     * Re-style the alert for a severity — accepts the {@see Level} VO or
     * its string spelling (an unknown string throws). The severity's shared
     * palette and icon replace the current ones; message and border
     * character carry.
     */
    public function withLevel(string|Level $level): self
    {
        $level = Level::coerce($level);
        [$background, $foreground, $border] = $level->palette();

        $next = new self(
            message: $this->message,
            title: $this->title,
            borderColor: Color::hex($border),
            backgroundColor: Color::hex($background),
            foregroundColor: Color::hex($foreground),
            borderChar: $this->borderChar,
            icon: $level->icon(),
            level: $level,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the alert message.
     */
    public function withMessage(string $message): self
    {
        $next = new self(
            message: $message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
            level: $this->level,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the alert title.
     */
    public function withTitle(?string $title): self
    {
        $next = new self(
            message: $this->message,
            title: $title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
            level: $this->level,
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
            message: $this->message,
            title: $this->title,
            borderColor: $color,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
            level: $this->level,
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
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $color,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $this->icon,
            level: $this->level,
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
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $color,
            borderChar: $this->borderChar,
            icon: $this->icon,
            level: $this->level,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the border character.
     */
    public function withBorderChar(string $char): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $char,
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
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            foregroundColor: $this->foregroundColor,
            borderChar: $this->borderChar,
            icon: $icon,
            level: $this->level,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
