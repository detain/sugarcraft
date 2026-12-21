<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

use SugarCraft\Core\Util\Ansi;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Charts\Plot\Foundation\ColorMode;

/**
 * A notification component for displaying alert messages.
 *
 * Notifications are used to display important information to the user
 * such as success messages, warnings, errors, or general info.
 * They can be styled to indicate severity and can include an icon.
 *
 * Mirrors the notification/alert concept adapted to PHP with wither-style immutable setters.
 */
final class Notification implements \SugarCraft\Charts\Plot\Foundation\SizedItem
{
    /**
     * Smallest box this component can paint: top frame, one interior row,
     * bottom frame. A height allocation below it is clamped up rather than
     * drawn with the two frame rows colliding.
     */
    private const MIN_HEIGHT = 3;

    /** How many grapheme clusters of icon are painted. */
    private const MAX_ICON_CLUSTERS = 2;

    private ?int $width = null;
    private ?int $height = null;

    public function __construct(
        private readonly string $message = '',
        private readonly string $title = '',
        private readonly ?Color $borderColor = null,
        private readonly ?Color $backgroundColor = null,
        private readonly ?Color $titleColor = null,
        private readonly ?Color $messageColor = null,
        private readonly string $icon = '',
    ) {}

    /**
     * Create a new notification with default styling.
     */
    public static function new(string $message = ''): self
    {
        return new self(
            message: $message,
            title: '',
            borderColor: Color::hex('#3F3F46'),
            backgroundColor: Color::hex('#18181B'),
            titleColor: Color::hex('#FAFAFA'),
            messageColor: Color::hex('#A1A1AA'),
            icon: '',
        );
    }

    /**
     * Create a success notification.
     */
    public static function success(string $message): self
    {
        return new self(
            message: $message,
            title: 'Success',
            borderColor: Color::hex('#22C55E'),
            backgroundColor: Color::hex('#052E16'),
            titleColor: Color::hex('#4ADE80'),
            messageColor: Color::hex('#86EFAC'),
            icon: '✓',
        );
    }

    /**
     * Create a warning notification.
     */
    public static function warning(string $message): self
    {
        return new self(
            message: $message,
            title: 'Warning',
            borderColor: Color::hex('#F59E0B'),
            backgroundColor: Color::hex('#451A03'),
            titleColor: Color::hex('#FCD34D'),
            messageColor: Color::hex('#FDE68A'),
            icon: '⚠',
        );
    }

    /**
     * Create an error/danger notification.
     */
    public static function error(string $message): self
    {
        return new self(
            message: $message,
            title: 'Error',
            borderColor: Color::hex('#EF4444'),
            backgroundColor: Color::hex('#450A0A'),
            titleColor: Color::hex('#FCA5A5'),
            messageColor: Color::hex('#FECACA'),
            icon: '✕',
        );
    }

    /**
     * Create an info notification.
     */
    public static function info(string $message): self
    {
        return new self(
            message: $message,
            title: 'Info',
            borderColor: Color::hex('#3B82F6'),
            backgroundColor: Color::hex('#1E3A5F'),
            titleColor: Color::hex('#93C5FD'),
            messageColor: Color::hex('#BFDBFE'),
            icon: 'ℹ',
        );
    }

    /**
     * Set the allocated dimensions for this notification.
     */
    public function setSize(int $width, int $height): \SugarCraft\Charts\Plot\Foundation\Sizer
    {
        $clone = clone $this;
        $clone->width = $width;
        $clone->height = $height;
        return $clone;
    }

    /**
     * Render the notification as a string.
     */
    public function render(): string
    {
        $useWidth = $this->getWidth();
        $contentWidth = $useWidth - 4; // Accounting for borders and padding

        $result = '';

        // Apply background color for entire box
        if ($this->backgroundColor !== null) {
            $result .= $this->backgroundColor->toBg(ColorMode::profile());
        }

        // Top border
        if ($this->borderColor !== null) {
            $result .= $this->borderColor->toFg(ColorMode::profile());
        }
        $result .= '╔' . str_repeat('═', max(0, $useWidth - 2)) . '╗' . "\n";

        // Icon + Title line (if present) above the wrapped message, fitted to
        // whatever height was allocated.
        $rows = $this->fitInterior($this->interiorRows($useWidth, $contentWidth), $contentWidth);
        foreach ($rows as $row) {
            $result .= $row . "\n";
        }

        // Bottom border
        if ($this->borderColor !== null) {
            $result .= Ansi::reset();
            $result .= $this->borderColor->toFg(ColorMode::profile());
            if ($this->backgroundColor !== null) {
                $result .= $this->backgroundColor->toBg(ColorMode::profile());
            }
        }
        $result .= '╚' . str_repeat('═', max(0, $useWidth - 2)) . '╝';

        $result .= Ansi::reset();

        return $result;
    }

    /**
     * Paint the interior: the icon + title row, then one row per wrapped
     * message line.
     *
     * @return list<string>
     */
    private function interiorRows(int $useWidth, int $contentWidth): array
    {
        $rows = [];

        if ($this->title !== '' || $this->icon !== '') {
            $rows[] = $this->formatTitleLine($useWidth);
        }

        foreach ($this->wrapText($this->message, $contentWidth) as $line) {
            $rows[] = $this->paintRow($line, $this->messageColor, $contentWidth);
        }

        return $rows;
    }

    /**
     * Fit the interior rows to the allocated height.
     *
     * Finding sugar-dashboard-122 (D7): setSize() stored a height that nothing
     * ever read, so the box ignored its slot in both directions — short
     * content painted fewer rows than the allocation, long content pushed the
     * bottom border past it. A tall allocation is now padded with blank
     * interior rows and a short one drops interior rows from the TAIL while
     * both frame rows survive: the box stays a box, the Modal law. An
     * allocation under self::MIN_HEIGHT is clamped up.
     *
     * @param list<string> $rows
     * @return list<string>
     */
    private function fitInterior(array $rows, int $contentWidth): array
    {
        if ($this->height === null) {
            return $rows;
        }

        $budget = max(self::MIN_HEIGHT - 2, $this->height - 2);
        $rows = array_slice($rows, 0, $budget);
        while (count($rows) < $budget) {
            $rows[] = $this->paintRow('', null, $contentWidth);
        }

        return $rows;
    }

    /**
     * Format the title line with icon and title.
     */
    private function formatTitleLine(int $totalWidth): string
    {
        $titleContent = '';
        if ($this->icon !== '') {
            $titleContent .= $this->icon . ' ';
        }
        if ($this->title !== '') {
            $titleContent .= $this->title;
        }

        $result = '║';

        if ($this->borderColor !== null) {
            $result .= $this->borderColor->toFg(ColorMode::profile());
        }
        if ($this->backgroundColor !== null) {
            $result .= $this->backgroundColor->toBg(ColorMode::profile());
        }

        // Finding sugar-dashboard-122 (D7), mirroring the Popover fix for
        // sugar-dashboard-072: the measured width was discarded here — the
        // trailing pad was max(0, ...) arithmetic, so a title longer than the
        // box burst the frame (a 60-cell title inside a 30-cell box) and the
        // right wall landed wherever the text happened to stop. The content is
        // clipped to the interior column and padded out to it, so the row
        // measures exactly $totalWidth cells.
        $interior = max(0, $totalWidth - 4);
        $clipped = Width::padRight(Width::truncateAnsi($titleContent, $interior), $interior);

        if ($this->titleColor !== null) {
            $result .= $this->titleColor->toFg(ColorMode::profile());
        }
        $result .= ' ' . $clipped . ' ';

        $result .= '║';

        return $result;
    }

    /**
     * Paint one interior row: both walls around content clipped to $width
     * cells and padded out to them.
     *
     * Finding sugar-dashboard-122 (D7): the row used to pad but never clip — a
     * single over-long word cannot wrap, so it ran the full length of itself
     * and max(0, $padding) swallowed the deficit (an 80-cell word inside a
     * 30-cell box painted 84 cells). Same fix family as the title row.
     */
    private function paintRow(string $line, ?Color $color, int $width): string
    {
        $interior = max(0, $width);
        $clipped = Width::padRight(Width::truncateAnsi($line, $interior), $interior);

        $result = '║';

        if ($this->borderColor !== null) {
            $result .= $this->borderColor->toFg(ColorMode::profile());
        }
        if ($this->backgroundColor !== null) {
            $result .= $this->backgroundColor->toBg(ColorMode::profile());
        }
        if ($color !== null) {
            $result .= $color->toFg(ColorMode::profile());
        }

        $result .= ' ' . $clipped . ' ';

        if ($this->borderColor !== null) {
            $result .= Ansi::reset();
            $result .= $this->borderColor->toFg(ColorMode::profile());
            if ($this->backgroundColor !== null) {
                $result .= $this->backgroundColor->toBg(ColorMode::profile());
            }
        }
        $result .= '║';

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
     * Get the width to use for the notification.
     */
    private function getWidth(): int
    {
        if ($this->width !== null && $this->width > 0) {
            return $this->width;
        }
        // Auto-calculate based on content
        $titleWidth = Width::string($this->icon . ' ' . $this->title);
        $contentWidth = Width::string($this->message);
        $maxContent = max($titleWidth, $contentWidth);
        return max(25, $maxContent + 6); // Min 25, add padding
    }

    /**
     * Calculate the dimensions this notification renders into.
     *
     * Natural (content-driven) while no allocation was set; the allocation
     * itself once setSize() has run, because that is what fitInterior() paints
     * and a layout that reserved the natural height would be short by the
     * difference.
     *
     * @return array{0:int,1:int} [width, height]
     */
    public function innerSize(): array
    {
        $width = $this->getWidth();
        $contentWidth = $width - 4;

        $lineCount = count($this->wrapText($this->message, $contentWidth));
        if ($this->title !== '' || $this->icon !== '') {
            $lineCount++;
        }

        $height = 1 + $lineCount + 1; // top + content + bottom
        if ($this->height !== null) {
            $height = max(self::MIN_HEIGHT, $this->height);
        }

        return [$width, $height];
    }

    // ─── Withers ──────────────────────────────────────────────────

    /**
     * Set the notification message.
     */
    public function withMessage(string $message): self
    {
        $next = new self(
            message: $message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            messageColor: $this->messageColor,
            icon: $this->icon,
        );
        // Finding sugar-dashboard-122 (D7), mirroring the Popover fix for
        // sugar-dashboard-072: these rebuilds used to drop the width/height
        // allocation, so one wither after setSize() silently returned the box
        // to its content-driven size. A wither changes its own knob only.
        $next->width = $this->width;
        $next->height = $this->height;

        return $next;
    }

    /**
     * Set the notification title.
     */
    public function withTitle(string $title): self
    {
        $next = new self(
            message: $this->message,
            title: $title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            messageColor: $this->messageColor,
            icon: $this->icon,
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
            message: $this->message,
            title: $this->title,
            borderColor: $color,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            messageColor: $this->messageColor,
            icon: $this->icon,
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
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $color,
            titleColor: $this->titleColor,
            messageColor: $this->messageColor,
            icon: $this->icon,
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
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $color,
            messageColor: $this->messageColor,
            icon: $this->icon,
        );
        $next->width = $this->width;
        $next->height = $this->height;

        return $next;
    }

    /**
     * Set the message color.
     */
    public function withMessageColor(?Color $color): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            messageColor: $color,
            icon: $this->icon,
        );
        $next->width = $this->width;
        $next->height = $this->height;

        return $next;
    }

    /**
     * Set the icon.
     */
    public function withIcon(string $icon): self
    {
        $next = new self(
            message: $this->message,
            title: $this->title,
            borderColor: $this->borderColor,
            backgroundColor: $this->backgroundColor,
            titleColor: $this->titleColor,
            messageColor: $this->messageColor,
            icon: self::clipIcon($icon),
        );
        $next->width = $this->width;
        $next->height = $this->height;

        return $next;
    }

    /**
     * Clip an icon to {@see self::MAX_ICON_CLUSTERS} grapheme clusters.
     *
     * Finding sugar-dashboard-249 (D7): the clamp counted CODEPOINTS, so the
     * four-person family (7 codepoints, 1 cluster) was cut after its first
     * joiner and painted `👨` plus a dangling ZWJ — a broken glyph. Walking
     * Width::nextCluster() is the same segmentation every sugar-core
     * truncation path uses, so a cluster is kept whole or dropped whole.
     */
    private static function clipIcon(string $icon): string
    {
        $clipped = '';
        $at = 0;
        $length = strlen($icon);

        for ($taken = 0; $taken < self::MAX_ICON_CLUSTERS && $at < $length; $taken++) {
            $cluster = Width::nextCluster($icon, $at);
            if ($cluster === '') {
                break;
            }
            $clipped .= $cluster;
            $at += strlen($cluster);
        }

        return $clipped;
    }
}
