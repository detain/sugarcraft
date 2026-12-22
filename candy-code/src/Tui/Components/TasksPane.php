<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Code\App\App;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Commands\TasksCommand;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * The dock's Tasks pane: the background work this session has running, the
 * same list `/tasks` prints — shells, sessions and sub-agent runs, each row
 * with its state and age.
 *
 * READ, NEVER RUN. `view()` does no I/O beyond the in-memory registries, and
 * the rows come from {@see TasksCommand::groups()}, the one assembly the
 * command also reads, so the pane and `/tasks` cannot disagree. Nothing is
 * started, tailed or stopped from here: tail and stop stay on the command,
 * which is where a write is gated by the read-only session rule.
 */
final class TasksPane
{
    /** Rows the rounded border's own top and bottom edges cost. */
    private const CHROME_ROWS = 2;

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
        $lines = self::lines($a);
        $shown = \array_slice($lines, 0, $budget);
        if (\count($lines) > $budget && $budget > 1) {
            $shown = \array_slice($lines, 0, $budget - 1);
            $shown[] = Lang::t('tui.pane.more_below', ['count' => (string) (\count($lines) - \count($shown))]);
        }

        return [PaneFrame::height(\count($shown)), static function () use ($a, $width, $shown): string {
            $theme = $a->theme();
            // Style::width() is the CONTENT width — the border and padding paint
            // outside it — so the whole request is text budget.
            $labelWidth = max(1, $width);
            $title = ' ' . ScreenReaderMode::paneIcon(Pane::Tasks) . ' ' . Lang::t('tui.pane.title.tasks') . ' ';

            $body = $shown === []
                ? Style::new()->foreground($theme->shellMuted)->render(RowElide::text(Lang::t('host.tasks.none'), $labelWidth))
                : PaneFrame::body(array_map(
                    static fn (string $line): string => self::styled($line, $theme, $labelWidth),
                    $shown,
                ));

            $st = Style::new()
                ->border(Border::rounded()->withTitle($title))
                ->padding(0, 1)
                ->width($width);

            $st = $a->pane === Pane::Tasks
                ? $st->borderForeground($theme->shellPrimary)
                : $st->borderForeground($theme->border);

            return PaneFrame::render($st, $body, $theme->border);
        }];
    }

    /**
     * The pane's lines, headings included, in the order `/tasks` prints them.
     *
     * @return list<string>
     */
    public static function lines(App $a): array
    {
        $chat = $a->chat;
        $owner = $chat?->currentSessionId() ?? $a->sessionId;
        $registry = $chat?->workspace()?->service(BackgroundShellRegistry::class);

        $groups = TasksCommand::groups(
            $registry instanceof BackgroundShellRegistry ? $registry : null,
            $chat?->backgroundSupervisor(),
            $chat?->agentLive(),
            $owner,
            // The frame's own clock, so a run is as old here as in the strip.
            $chat?->agentLive()->animatedNow() ?? \microtime(true),
        );

        $lines = [];
        foreach (TasksCommand::KINDS as $kind) {
            if ($groups[$kind] === []) {
                continue;
            }
            $lines[] = TasksCommand::heading($kind);
            $lines = [...$lines, ...$groups[$kind]];
        }

        return $lines;
    }

    /** A heading in the emphasis colour, a row in the body colour, both elided to the pane. */
    private static function styled(string $line, \SugarCraft\Code\Theme $theme, int $labelWidth): string
    {
        $text = RowElide::text($line, $labelWidth);
        if (!str_starts_with($line, ' ')) {
            return Style::new()->foreground($theme->shellPrimary)->bold()->render($text);
        }

        return Style::new()->foreground($theme->shellForeground)->render($text);
    }
}
