<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * The frame around a filterable list dialog (history search, rewind picker):
 * one border around everything, like the command palette's.
 *
 * These dialogs used to frame only their rows. The title, the query and the
 * key hints stood outside the border, directly on the dimmed transcript, where
 * they read as part of it.
 *
 * Block rows, which click geometry depends on ({@see ROWS_TOP}): top border
 * with the title, query, blank, section rule, the list rows, key hints, bottom
 * border.
 *
 * Mirrors no upstream file: charmbracelet's list has no dialog frame.
 */
final class ListOverlayBox
{
    /** Block row of the first list row. */
    public const ROWS_TOP = 4;

    /** Block rows that are not list rows. */
    public const CHROME_ROWS = 6;

    /** Columns the border and its padding add to the content width. */
    public const CHROME_COLS = 4;

    private function __construct()
    {
    }

    /**
     * @param int          $width   content cells per line; the block is {@see CHROME_COLS} wider
     * @param string       $query   the query with its caret, at most $width cells
     * @param list<string> $rows    painted list rows, each at most $width cells
     */
    public static function render(int $width, Theme $theme, string $title, string $query, string $section, array $rows, string $hints): string
    {
        $rule = Width::truncate('── ' . $section . ' ', $width);
        $rule .= str_repeat('─', max(0, $width - Width::string($rule)));

        return Style::new()
            ->border(ScreenReaderMode::border(Border::rounded()->withTitle(' ' . $title . ' ')))
            ->borderForeground($theme->shellPrimary)
            ->padding(0, 1)
            ->width($width)
            ->render(implode("\n", [
                Style::new()->foreground($theme->shellPrimary)->render($query),
                '',
                Style::new()->foreground($theme->border)->render(ScreenReaderMode::glyph($rule)),
                ...$rows,
                Style::new()->foreground($theme->shellMuted)->render(Width::string($hints) > $width ? Width::truncate($hints, max(0, $width - 1)) . '…' : $hints),
            ]));
    }
}
