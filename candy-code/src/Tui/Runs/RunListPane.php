<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Runs;

use SugarCraft\Code\Lang;
use SugarCraft\Code\Util\TokenCount;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\AgentActivityLine;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Style\Border;
use SugarCraft\Style\Style;

/**
 * The run list under the input box, a row for each run:
 *
 *     ▸ ⠋ explore   map the login flow · Grep "auth"      0:42 · 4.1K tok
 *       ⠙ workflow  release · stage 2/4                   3:10
 *
 * It costs what its visible rows cost, however many runs there are. A narrow
 * list gives up the figures first, then the detail; the state and the name
 * always stay. Every row is a click zone.
 */
final class RunListPane
{
    /** Click-zone prefix of a row: `run:<runId>`. */
    public const ZONE_PREFIX = 'run:';

    /** The most rows the list takes, the lines that count the hidden ones included. */
    public const MAX_ROWS = 8;

    /** Under this many columns a row has no elapsed time and no tokens. */
    public const FIGURE_COLS = 70;

    /** Under this many columns a row has no detail either. */
    public const DETAIL_COLS = 45;

    private const NAME_COLS = 24;

    /** Border and padding, both sides. */
    private const CHROME_COLS = 4;

    private const SEPARATOR = ' · ';

    /** The charset {@see Mark} accepts for an id. */
    private const ZONE_ID_CHARSET = '/\A[A-Za-z0-9._:-]+\z/';

    private function __construct()
    {
    }

    /**
     * The boxed list, or '' for an empty one.
     *
     * @param list<RunEntry> $entries
     * @param int   $selected index into $entries
     * @param int   $width    the box's width, borders included
     * @param int   $lines    lines inside the box
     * @param float $now      the registry's clock
     */
    public static function render(array $entries, int $selected, int $width, int $lines, Theme $theme, int $spinnerFrame, float $now, bool $zones = false): string
    {
        $inner = $width - self::CHROME_COLS;
        if ($entries === [] || $inner < 1) {
            return '';
        }
        // The keys, when the list keeps five lines without them.
        $hint = $lines > min(\count($entries), 5);
        $window = RowWindow::around($selected, \count($entries), min(self::MAX_ROWS, $hint ? $lines - 1 : $lines));
        $dim = Style::new()->foreground($theme->systemLabel)->faint();

        $rows = [];
        $ids = [];
        if ($window->above > 0) {
            $rows[] = $dim->render(self::fit('  ' . Lang::t('tui.slash.more_above', ['count' => $window->above]), $inner));
        }
        $visible = \array_slice($entries, $window->from, $window->shown);
        $nameCols = min(self::NAME_COLS, max(array_map(static fn (RunEntry $entry): int => 2 * $entry->depth + Width::of(self::name($entry)), $visible)));
        foreach ($visible as $offset => $entry) {
            $ids[\count($rows)] = $entry->state->id;
            $rows[] = self::row($entry, $window->from + $offset === $selected, $inner, $nameCols, $width, $theme, $spinnerFrame, $now);
        }
        if ($window->below > 0) {
            $rows[] = $dim->render(self::fit('  ' . Lang::t('tui.slash.more_below', ['count' => $window->below]), $inner));
        }
        if ($hint) {
            $rows[] = $dim->render(self::fit(self::hint($inner), $inner));
        }

        $box = explode("\n", Style::new()
            ->border(ScreenReaderMode::border(Border::normal()))
            ->borderForeground($theme->border)
            ->padding(0, 1)
            ->render(implode("\n", $rows)));
        foreach ($zones ? $ids : [] as $row => $id) {
            // Below the top border. Marked last, so no zone is ever cut.
            if (preg_match(self::ZONE_ID_CHARSET, $id) === 1 && \strlen(self::ZONE_PREFIX . $id) <= Mark::MAX_ID_BYTES) {
                $box[$row + 1] = Mark::zone(self::ZONE_PREFIX . $id, $box[$row + 1]);
            }
        }

        return implode("\n", $box);
    }

    /** The keys in at most $cells columns; how a run is stopped is the last to go. */
    private static function hint(int $cells): string
    {
        foreach ([Lang::t('tui.runs.hint'), Lang::t('tui.runs.hint_short')] as $hint) {
            if (Width::of($hint) <= $cells) {
                return $hint;
            }
        }

        return Lang::t('tui.runs.hint_stop');
    }

    private static function row(RunEntry $entry, bool $selected, int $inner, int $nameCols, int $width, Theme $theme, int $spinnerFrame, float $now): string
    {
        $state = $entry->state;
        [$glyph, $color] = AgentActivityLine::glyph($state, $theme, $spinnerFrame);
        $head = ($selected ? '▸ ' : '  ') . str_repeat('  ', min($entry->depth, 4));
        $plain = Style::new()->foreground($theme->systemLabel);
        $accent = Style::new()->foreground(AgentActivityLine::accent($state->color, $theme, $color));
        if ($inner <= Width::of($head) + 2) {
            return $accent->render(self::fit($glyph . ' ' . self::name($entry), $inner));
        }

        $right = $width < self::FIGURE_COLS ? '' : self::figures($entry, $now);
        $left = max(1, $inner - Width::of($head) - 2 - ($right === '' ? 0 : Width::of($right) + 2));
        $name = self::fit(self::name($entry), min($left, max(1, $nameCols - (Width::of($head) - 2))));
        $detail = '';
        if ($width >= self::DETAIL_COLS && $left - Width::of($name) > 3) {
            // The details stand in one column.
            $name .= str_repeat(' ', max(0, min($left - 4, $nameCols - (Width::of($head) - 2)) - Width::of($name)));
            $detail = self::fit(self::detail($entry), $left - Width::of($name) - 2);
        }
        $gap = $right === '' ? 0 : max(0, $inner - Width::of($head) - 2 - Width::of($name) - ($detail === '' ? 0 : 2 + Width::of($detail)) - Width::of($right));

        return ($selected ? Style::new()->foreground($theme->userLabel)->bold()->render($head) : $head)
            . $accent->render($glyph) . ' '
            . ($selected ? $accent->bold() : $accent)->render($name)
            . ($detail === '' ? '' : '  ' . ($selected ? $plain : $plain->faint())->render($detail))
            . str_repeat(' ', $gap)
            . ($right === '' ? '' : $plain->faint()->render($right));
    }

    private static function name(RunEntry $entry): string
    {
        $name = PaneLabel::safe($entry->state->name);

        return $name === '' ? Lang::t('tui.agent.unnamed') : $name;
    }

    /** What the run was asked for, then what it is doing or how it ended. */
    private static function detail(RunEntry $entry): string
    {
        // A workflow's row is called that already.
        $asked = (string) preg_replace($entry->state->isWorkflow() ? '/^workflow:\s*/' : '/^\s+/', '', PaneLabel::safe($entry->state->description));
        // A background workflow says how far it is in what it was asked for.
        $doing = $entry->state->isWorkflow() && $entry->state->isGoing() && $entry->state->latest === null ? '' : AgentActivityLine::doing($entry->state);

        return $asked === '' ? $doing : ($doing === '' ? $asked : $asked . self::SEPARATOR . $doing);
    }

    private static function figures(RunEntry $entry, float $now): string
    {
        $state = $entry->state;
        $figures = [];
        $elapsed = $state->elapsed($now);
        if ($elapsed !== null) {
            $figures[] = AgentActivityLine::elapsed($state, $elapsed, $now);
        }
        if ($state->tokens() > 0) {
            $figures[] = Lang::t('tui.agent.tokens', ['count' => TokenCount::compact($state->tokens())]);
        }

        return implode(self::SEPARATOR, $figures);
    }

    /** $text in at most $cells columns, the cut marked. */
    public static function fit(string $text, int $cells): string
    {
        return Width::of($text) <= $cells ? $text : ($cells < 2 ? Width::truncate($text, max(0, $cells)) : Width::truncate($text, $cells - 1) . '…');
    }
}
