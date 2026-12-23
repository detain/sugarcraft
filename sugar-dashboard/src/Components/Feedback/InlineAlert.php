<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Feedback;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;
use SugarCraft\Dashboard\Components\Toast\Level;

/**
 * A non-modal alert feedback component.
 *
 * Displays an inline alert message with configurable severity level,
 * message content, and optional title. Unlike Modal\Alert, this is
 * a non-modal feedback alert intended for inline display.
 *
 * Renamed from `Alert` (sugar-dashboard-040, 2026-12-23): the package
 * spoke three types named Alert — this one, {@see
 * \SugarCraft\Dashboard\Components\Modal\Alert} (the bordered overlay
 * variant) and the sugar-toast `Alert` DTO the toast engine composes —
 * and one name for three concepts made every file that needed two of
 * them alias an import and every prose reference need a qualifier.
 * `InlineAlert` says which of the three this is. The old name stays
 * loadable as a dated deprecated alias (see Alert.php).
 *
 * The severity lives on the library-wide {@see Level} VO (finding
 * sugar-dashboard-041): the ::Info/::Success/::Warning/::Error consts below
 * are that enum's own spellings, the level door accepts the enum or the
 * string, and the icon comes from the enum — so a host can move between
 * this alert, a Notification and a Toast without re-mapping severities.
 *
 * Mirrors alert UI patterns adapted to PHP with wither-style immutable setters.
 */
final class InlineAlert implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    private ?int $width = null;
    private ?int $height = null;

    public const Info = Level::Info->value;
    public const Success = Level::Success->value;
    public const Warning = Level::Warning->value;
    public const Error = Level::Error->value;

    private readonly Level $level;

    public function __construct(
        private readonly string $message = '',
        string|Level $level = self::Info,
        private readonly ?string $title = null,
        private readonly ?Color $color = null,
        private readonly ?string $borderChar = null,
        private readonly ?Color $borderColor = null,
        private readonly ?Color $backgroundColor = null,
    ) {
        $this->level = Level::coerce($level);
    }

    /**
     * Create a new alert with the given message.
     */
    public static function new(string $message = ''): self
    {
        return new self(message: $message);
    }

    /**
     * Create a new info alert.
     */
    public static function info(string $message): self
    {
        return new self(
            message: $message,
            level: Level::Info,
            title: 'Info',
            color: Color::hex(Level::Info->palette()[2]),
        );
    }

    /**
     * Create a new success alert.
     */
    public static function success(string $message): self
    {
        return new self(
            message: $message,
            level: Level::Success,
            title: 'Success',
            color: Color::hex(Level::Success->palette()[2]),
        );
    }

    /**
     * Create a new warning alert.
     */
    public static function warning(string $message): self
    {
        return new self(
            message: $message,
            level: Level::Warning,
            title: 'Warning',
            color: Color::hex(Level::Warning->palette()[2]),
        );
    }

    /**
     * Create a new error alert.
     */
    public static function error(string $message): self
    {
        return new self(
            message: $message,
            level: Level::Error,
            title: 'Error',
            color: Color::hex(Level::Error->palette()[2]),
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
        $color = $this->color ?? Color::hex('#6B7280');
        $border = $this->borderChar ?? '│';

        $width = $this->width ?? 40;
        // Finding sugar-dashboard-060 family clamp (D-66): below width 4 the
        // border/interior arithmetic went negative and str_repeat threw.
        // The border loop now carries the max(0,...) its siblings already
        // had; wordWrap/padRight are 0-width safe.
        $contentWidth = max(0, $width - 4); // Account for border chars and padding

        // The border and background colors reach the paint (finding
        // sugar-dashboard-034: withBorderColor()/withBackgroundColor() were
        // literal no-ops — the ctor had no fields for them, so each setter
        // rebuilt an identical instance and its argument evaporated). The
        // border SGR wraps the wall glyphs and the rules, the background
        // SGR spans each row's interior cells. Null colors collapse both
        // parts to '' so an uncolored alert emits the same plain bytes.
        $profile = ColorMode::profile();
        $borderSgr = $this->borderColor !== null ? $this->borderColor->toFg($profile) : '';
        $bgSgr = $this->backgroundColor !== null ? $this->backgroundColor->toBg($profile) : '';
        $borderEnd = $borderSgr !== '' ? Ansi::reset() : '';
        $fgSgr = $color->toFg($profile);

        $hasTitle = $this->title !== null;

        // Top border (only if title present)
        $topBottomBorder = $borderSgr . $border . ' ' . str_repeat('─', $contentWidth) . ' ' . $border . $borderEnd;
        $sideWall = $borderSgr . $border . $borderEnd;
        $output = $hasTitle ? [$topBottomBorder] : [];

        // Content lines with side borders. contentLines() is the single
        // source render() paints and innerSize() measures, so the reported
        // height can never drift from the painted row count.
        foreach ($this->contentLines($contentWidth) as $line) {
            $padded = $this->padRight($line, $contentWidth);
            $output[] = $sideWall . $bgSgr . $fgSgr . ' ' . $padded . ' ' . Ansi::reset() . $sideWall;
        }

        // Bottom border (only if title present)
        if ($hasTitle) {
            $output[] = $topBottomBorder;
        }

        return implode("\n", $output) . Ansi::reset();
    }

    /**
     * The plain (unpadded, uncolored) content lines — the single source
     * both render() and innerSize() read, so the measured height can never
     * drift from the painted row count (finding sugar-dashboard-034:
     * render() word-wrapped the message while innerSize() reported a flat
     * `title ? 2 : 1`, so a long error under-allocated and the host
     * clipped the alert surface).
     *
     * @return list<string>
     */
    private function contentLines(int $contentWidth): array
    {
        $prefix = $this->getIcon();
        $lines = [];

        // Title line if present
        if ($this->title !== null) {
            $lines[] = $prefix . ' ' . $this->title;
        }

        // Message line with word wrapping; the icon rides the message only
        // when there is no title line already carrying it.
        $messageText = $this->title !== null ? '  ' . $this->message : $prefix . ' ' . $this->message;
        foreach ($this->wordWrap($messageText, $contentWidth) as $line) {
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * Word-wrap text to fit within a given width.
     *
     * @return array<int, string>
     */
    private function wordWrap(string $text, int $width): array
    {
        $words = preg_split('/(\s+)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($words === false) {
            return [$text];
        }

        $lines = [];
        $currentLine = '';

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }

            $potentialLine = $currentLine === '' ? $word : $currentLine . $word;
            $lineLength = Width::string($potentialLine);

            if ($lineLength <= $width) {
                $currentLine = $potentialLine;
            } else {
                if ($currentLine !== '') {
                    $lines[] = $currentLine;
                }
                // If a single word is longer than width, break it — and
                // the break now keeps the promise the comment made
                // (finding sugar-dashboard-034: the code emitted the
                // over-long word whole and the row overran the frame).
                // Hard-split it into width-sized pieces; the tail piece
                // stays on the line so the next word can join it.
                if ($width > 0 && Width::string($word) > $width) {
                    do {
                        $lines[] = Width::takeAnsi($word, $width);
                        $word = Width::dropAnsi($word, $width);
                    } while (Width::string($word) > $width);
                }
                $currentLine = $word;
            }
        }

        if ($currentLine !== '') {
            $lines[] = $currentLine;
        }

        return $lines === [] ? [''] : $lines;
    }

    /**
     * Pad a string to the right to fill a given width (ANSI-aware).
     */
    private function padRight(string $text, int $width): string
    {
        return Width::padRight($text, $width);
    }

    /**
     * Get the icon for the current alert level — the shared {@see Level}
     * spelling, so this alert, a Toast and a Notification all lead with the
     * same glyph for the same severity.
     */
    private function getIcon(): string
    {
        return $this->level->icon();
    }

    /**
     * The alert's severity as the library-wide {@see Level} VO.
     */
    public function level(): Level
    {
        return $this->level;
    }

    /**
     * Calculate the natural dimensions of this alert.
     *
     * The height is the count of the very rows render() paints: the
     * wrapped content lines plus the top and bottom rules a titled alert
     * carries (finding sugar-dashboard-034: the old flat `title ? 2 : 1`
     * ignored wrapping, so a long error under-reported its height and an
     * allocating host clipped the alert surface).
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->width ?? 40;
        $contentWidth = max(0, $width - 4);
        $painted = count($this->contentLines($contentWidth))
            + ($this->title !== null ? 2 : 0);

        return [$width, max(1, $painted)];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the alert message.
     */
    public function withMessage(string $message): self
    {
        $next = new self(
            message: $message,
            level: $this->level,
            title: $this->title,
            color: $this->color,
            borderChar: $this->borderChar,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the alert level — accepts the {@see Level} VO or any of the
     * ::Info/::Success/::Warning/::Error string spellings; an unknown
     * string throws rather than silently downgrading to Info.
     */
    public function withLevel(string|Level $level): self
    {
        $next = new self(
            message: $this->message,
            level: $level,
            title: $this->title,
            color: $this->color,
            borderChar: $this->borderChar,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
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
            level: $this->level,
            title: $title,
            color: $this->color,
            borderChar: $this->borderChar,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }

    /**
     * Set the alert color.
     */
    public function withColor(?Color $color): self
    {
        $next = new self(
            message: $this->message,
            level: $this->level,
            title: $this->title,
            color: $color,
            borderChar: $this->borderChar,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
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
            level: $this->level,
            title: $this->title,
            color: $this->color,
            borderChar: $this->borderChar,
            borderColor: $color,
            backgroundColor: $this->backgroundColor,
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
            level: $this->level,
            title: $this->title,
            color: $this->color,
            borderChar: $char,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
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
            level: $this->level,
            title: $this->title,
            color: $this->color,
            borderChar: $this->borderChar,
            borderColor: $this->borderColor,
            backgroundColor: $color,
        );
        $next->width = $this->width; // S81 allocation carry (finding sugar-dashboard-030)
        $next->height = $this->height;
        return $next;
    }
}
