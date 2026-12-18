<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Lang;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;
use SugarCraft\Code\App\App;
use SugarCraft\Code\Tui\AgentStatusBar;

/**
 * The shell's agents sidebar — the docked Agents slot's widget.
 *
 * Rows come from {@see AgentDashboardPane::entries()}, the single ordering
 * authority every agents surface shares: the manager's runs first —
 * registered agents, rows projected from the SubAgentActivity frame channel,
 * and unregistered workflow-stage rows — then background sessions, so a
 * Task-tool delegation, a parallel workflow stage and a `/bg` session all
 * appear here without this class knowing which is which.
 * Each row is the dashboard's own {@see AgentStatusBar::renderAgentLine()},
 * truncated to the sidebar's content width — the two widgets disagree only
 * in budget, never in data or vocabulary.
 *
 * This REPLACED the original hardcoded "(no active agents)" stub, which
 * could not be told apart from an empty dashboard on a session with three
 * delegations running: an always-false box on a live surface is worse than
 * no box, because it teaches the user to ignore the pane. The literal
 * survives as the honest EMPTY state, shared with AgentViewPane.
 */
final class AgentsPane
{
    /** Rows the rounded border's own top and bottom edges cost. */
    private const CHROME_ROWS = 2;

    /** The {@see App::paneScroll()} id this pane scrolls under. */
    public const SCROLL_ID = 'pane:agents';

    /** Lines of a run's latest activity an expanded row shows. */
    private const DETAIL_LINES = 6;

    public static function render(App $a, int $width, int $rows): string
    {
        return self::layout($a, $width, $rows)[0];
    }

    /**
     * The pane, and the click key of each BODY line: a run's id on its row
     * head (`siderow:agents:<id>` once the shell zones it), null elsewhere.
     * An expanded run shows the tail of its activity under its row.
     *
     * The third slot is the furthest the pane can be scrolled, which the
     * wheel clamps against.
     *
     * @return array{0: string, 1: list<?string>, 2: int}
     */
    public static function layout(App $a, int $width, int $rows): array
    {
        return self::prepare($a, $width)($rows)[1]();
    }

    /**
     * The pane's entries, read once, and a planner that answers, for any
     * height, how many rows the pane paints there and the paint itself,
     * exactly as {@see layout()} would: a stacked side sizes each pane from
     * its rows at the whole stack's height and then paints it once, at its
     * share. The width is fixed per prepare; each plan picks its height.
     *
     * @return \Closure(int): array{0: int, 1: \Closure(): array{0: string, 1: list<?string>, 2: int}}
     */
    public static function prepare(App $a, int $width): \Closure
    {
        $entries = AgentDashboardPane::entries($a);

        return static fn (int $rows): array => self::plan($a, $entries, $width, $rows);
    }

    /**
     * {@see layout()} over entries already read: the rows it paints, counted
     * without painting, and the paint.
     *
     * @param list<\SugarCraft\Code\Tui\AgentOutputState> $entries
     * @return array{0: int, 1: \Closure(): array{0: string, 1: list<?string>, 2: int}}
     */
    private static function plan(App $a, array $entries, int $width, int $rows): array
    {
        $theme = $a->theme();
        $muted = Style::new()->foreground($theme->shellMuted);
        $keys = [];
        $maxOffset = max(0, count($entries) - 1);
        // Style::width() is the CONTENT width — the border and padding paint
        // outside it — so the whole request is text budget.
        $inner = max(1, $width);

        // Each row is laid out here and painted only in the paint.
        /** @var list<\Closure(): string> $lines */
        $lines = [];
        if ($entries === []) {
            $lines[] = static fn (): string => $muted->render(Lang::t('tui.agents.none_active'));
            $keys[] = null;
        } else {
            // Same row-truncation idiom the dashboard applies at its own
            // width: measure the finished ANSI line, cut only when it
            // overflows, so the dot/name/status survive a 34-column side.
            $budget = max(1, $rows - self::CHROME_ROWS);
            $offset = min($a->paneScroll(self::SCROLL_ID), max(0, count($entries) - 1));
            if ($offset > 0) {
                $lines[] = static fn (): string => $muted->render(RowElide::text(Lang::t('tui.pane.scrolled_more', ['count' => $offset]), $inner));
                $keys[] = null;
            }

            $shown = 0;
            foreach (array_slice($entries, $offset) as $index => $entry) {
                // The trailer costs a row of the budget, never one past it:
                // a trailer added on top made the box one row taller than
                // its slot.
                $remaining = count($entries) - $offset - $index;
                if (count($lines) >= $budget - ($remaining > 1 ? 1 : 0)) {
                    break;
                }
                $lines[] = static function () use ($entry, $theme, $inner): string {
                    $line = AgentStatusBar::renderAgentLine($entry, $theme);

                    return Width::string($line) > $inner ? Width::truncateAnsi($line, $inner) : $line;
                };
                $keys[] = $entry->key;
                $shown++;

                if ($entry->key === null || !$a->isAgentExpanded($entry->key)) {
                    continue;
                }
                $detail = $entry->outputBuffer === [] ? [Lang::t('tui.agents.no_activity')] : array_slice($entry->outputBuffer, -self::DETAIL_LINES);
                foreach ($detail as $text) {
                    if (count($lines) >= $budget - 1) {
                        break;
                    }
                    $lines[] = static fn (): string => $muted->render(RowElide::text('  ' . PaneLabel::safe($text), $inner));
                    $keys[] = null;
                }
            }

            $hidden = count($entries) - $offset - $shown;
            if ($hidden > 0) {
                $lines[] = static fn (): string => $muted->render(Lang::t('tui.pane.more_below', ['count' => $hidden]));
                $keys[] = null;
            }
        }

        return [PaneFrame::height(count($lines)), static function () use ($a, $theme, $width, $lines, $keys, $maxOffset): array {
            $body = PaneFrame::body(array_map(static fn (\Closure $line): string => $line(), $lines));

            $st = Style::new()
                ->border(Border::rounded()->withTitle(' ' . ScreenReaderMode::paneIcon(Pane::Agents) . ' ' . Lang::t('tui.pane.title.agents') . ' '))
                ->padding(0, 1)
                ->width($width);

            $st = $a->pane === \SugarCraft\Code\Tui\Pane::Agents
                ? $st->borderForeground($theme->shellPrimary)
                : $st->borderForeground($theme->border);

            return [PaneFrame::render($st, $body, $theme->border), $keys, $maxOffset];
        }];
    }
}
