<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Host\TurnRunner;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Todo\TodoList;
use SugarCraft\Code\Todo\TodoReminder;
use SugarCraft\Code\Todo\TodoStatus;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * The dock's Todo pane (roadmap 3.C): the agent's checklist for the session,
 * one row per item — ☑ done, ▸ in progress, ☐ pending, ☒ cancelled — with
 * the done count in the frame title.
 *
 * READ, NEVER FETCHED. `view()` does no I/O, so the list comes from what is
 * already in memory: the session's list as its
 * {@see TurnRunner} holds it ({@see TurnRunner::heldTodos()}, updated as each
 * `Todo` call's frame arrives — the list that survives compaction), else the
 * newest copy the transcript shows ({@see TodoReminder::latestIn()}), which
 * is how a chat with no workspace-registered runner, or a session resumed but
 * not yet run, still shows its list.
 *
 * Every glyph is display-width 1 and East Asian Width N
 * ({@see TodoStatus::glyph()}), and every row is truncated to the pane, so no
 * line ever measures wider than the box the frame budgets.
 */
final class TodoPane
{
    /** Rows the rounded border's own top and bottom edges cost. */
    private const CHROME_ROWS = 2;

    /** Lang key of the text shown while the session has no list. */
    public const EMPTY_TEXT = 'tui.todo.empty';

    /** Transcripts {@see $latest} keeps: a few tabs' worth, so switching between them does not rescan. */
    private const LATEST_MAX = 4;

    /**
     * The last transcripts {@see todos()} scanned and the list each held,
     * oldest first. More than one, so two sessions painted in turn (tabs
     * switched back and forth) each keep theirs.
     *
     * @var list<array{history: array<mixed>, list: TodoList}>
     */
    private static array $latest = [];

    public static function render(App $a, int $width, int $rows): string
    {
        return self::plan($a, $width, $rows)[1]();
    }

    /**
     * {@see render()}: the rows the pane paints at $rows, counted without
     * painting it, and the paint — a stacked side sizes each pane before it
     * paints it once.
     *
     * @return array{0: int, 1: \Closure(): string}
     */
    public static function plan(App $a, int $width, int $rows): array
    {
        $budget = max(1, $rows - self::CHROME_ROWS);
        $todos = self::todos($a);
        $items = $todos->items();

        // Keep the item being worked on in view on a list longer than the
        // pane — with the one before it for context — rather than cutting
        // the list where the work is.
        $anchor = null;
        $firstOpen = null;
        foreach ($items as $i => $item) {
            if ($item->status === TodoStatus::InProgress) {
                $anchor = $i;
                break;
            }
            if ($firstOpen === null && $item->status->isOpen()) {
                $firstOpen = $i;
            }
        }
        $anchor ??= $firstOpen ?? 0;
        $shown = \array_slice($items, max(0, min($anchor - 1, \count($items) - $budget)), $budget);

        return [PaneFrame::height(\count($shown)), static function () use ($a, $width, $todos, $shown): string {
            $theme = $a->theme();
            // Style::width() is the CONTENT width — the border and padding paint
            // outside it — so the whole request is text budget.
            $labelWidth = max(1, $width);

            $title = ' ' . ScreenReaderMode::paneIcon(Pane::Todo) . ' ' . Lang::t('tui.pane.title.todo') . ' ';
            if ($todos->isEmpty()) {
                $body = Style::new()->foreground($theme->shellMuted)->render(RowElide::text(Lang::t(self::EMPTY_TEXT), $labelWidth));
            } else {
                $title = ' ' . ScreenReaderMode::paneIcon(Pane::Todo) . ' ' . Lang::t('tui.pane.title.todo') . ' ' . $todos->countOf(TodoStatus::Completed) . '/' . $todos->count() . ' ';
                $lines = [];
                foreach ($shown as $item) {
                    $style = match ($item->status) {
                        TodoStatus::InProgress => Style::new()->foreground($theme->shellPrimary)->bold(),
                        TodoStatus::Pending => Style::new()->foreground($theme->shellForeground),
                        TodoStatus::Completed, TodoStatus::Cancelled => Style::new()->foreground($theme->shellMuted),
                    };
                    $lines[] = $style->render(RowElide::text($item->status->glyph() . ' ' . $item->content, $labelWidth));
                }
                $body = PaneFrame::body($lines);
            }

            $st = Style::new()
                ->border(Border::rounded()->withTitle($title))
                ->padding(0, 1)
                ->width($width);

            $st = $a->pane === Pane::Todo
                ? $st->borderForeground($theme->shellPrimary)
                : $st->borderForeground($theme->border);

            return PaneFrame::render($st, $body, $theme->border);
        }];
    }

    /**
     * The list the pane shows for $a's session — see the class doc for the
     * order the two in-memory sources are read in.
     */
    public static function todos(App $a): TodoList
    {
        $chat = $a->chat;
        $runner = $chat?->workspace()?->service(TurnRunner::class);
        if ($runner instanceof TurnRunner) {
            $held = $runner->heldTodos($chat?->currentSessionId() ?? $a->sessionId);
            if ($held !== null) {
                return $held;
            }
        }

        $history = $chat?->history ?? $a->messages;
        // The transcript scan reads every row, and the pane is painted every
        // frame, so the answer is kept while the rows are
        // the same objects — a pure function of them, compared by identity.
        foreach (self::$latest as $kept) {
            if ($kept['history'] === $history) {
                return $kept['list'];
            }
        }
        $list = TodoReminder::latestIn($history) ?? TodoList::new();
        self::$latest[] = ['history' => $history, 'list' => $list];
        if (\count(self::$latest) > self::LATEST_MAX) {
            array_shift(self::$latest);
        }

        return $list;
    }
}
