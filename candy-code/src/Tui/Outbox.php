<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Code\Chat\QueuedPrompt;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * The outbox: what the user sent while a turn runs and has not gone out yet,
 * pinned between the agents strip and the input box, one row per entry.
 *
 * WHY A BLOCK OF ITS OWN, drawn from Chat STATE rather than the transcript:
 * the notice a send writes is grey italic text among many other notices and
 * scrolls away, so a waiting message was easy to miss and read like incoming
 * text. These rows sit where the user is typing, carry a label coloured by
 * kind (`↪ steering ›` in the theme's info tone, `⧗ queued ›` in its warning
 * tone) and the text muted and italic — the same split Claude Code shows
 * under its prompt — and each row disappears the moment its entry is
 * delivered: a steer when the running turn acknowledges it, a queued entry
 * when it is sent. The label WORD carries the distinction too, so a
 * colourless profile still tells a steer from a queued message.
 *
 * At most {@see MAX_ROWS} rows, then one `+N more` row, and every row is cut
 * to the pane width so the block never widens the frame.
 */
final class Outbox
{
    /** Entries shown before the rest fold into one `+N more` row. */
    public const MAX_ROWS = 3;

    private function __construct()
    {
    }

    /**
     * The block for $entries at $cols wide, or '' when nothing is waiting.
     *
     * @param list<QueuedPrompt> $entries
     */
    public static function render(array $entries, int $cols, Theme $theme): string
    {
        if ($entries === [] || $cols < 1) {
            return '';
        }

        $rows = [];
        foreach (\array_slice($entries, 0, self::MAX_ROWS) as $entry) {
            $rows[] = self::row($entry, $cols, $theme);
        }

        $more = \count($entries) - self::MAX_ROWS;
        if ($more > 0) {
            $rows[] = Style::new()->foreground($theme->shellMuted)->render(
                Width::truncate(Lang::t('tui.outbox.more', ['count' => $more]), $cols),
            );
        }

        return implode("\n", $rows);
    }

    /** The label an entry of $kind is drawn with: the word that tells the kinds apart. */
    public static function label(string $kind): string
    {
        return $kind === QueuedPrompt::STEER
            ? '↪ ' . Lang::t('tui.outbox.steering') . ' › '
            : '⧗ ' . Lang::t('tui.outbox.queued') . ' › ';
    }

    private static function row(QueuedPrompt $entry, int $cols, Theme $theme): string
    {
        $label = Width::truncate(self::label($entry->kind), $cols);
        $tone = $entry->kind === QueuedPrompt::STEER ? $theme->shellInfo : $theme->shellWarning;
        $room = $cols - Width::string($label);
        // Keystroke data: a paste can carry ESC/C0 bytes and newlines, so the
        // text is flattened and stripped the way a notice quote is.
        $text = $room > 0 ? Width::truncateEllipsis(CompactionService::sanitizeSummaryLine($entry->text), $room, '…') : '';

        return Style::new()->foreground($tone)->bold()->render($label)
            . ($text === '' ? '' : Style::new()->foreground($theme->shellMuted)->italic()->render($text));
    }
}
