<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Workflow;

use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AnimatedCells;
use SugarCraft\Code\Host\Runs\HostRuns;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\AgentActivityLine;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Tui\Runs\RowWindow;
use SugarCraft\Code\Tui\Runs\RunListPane;
use SugarCraft\Code\Util\TokenCount;
use SugarCraft\Code\Workflows\WorkflowStep;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Mouse\Mark;
use SugarCraft\Style\Style;

/**
 * The steps of an open workflow run, pinned above the selected step's
 * transcript:
 *
 *       ✓ plan               planner · opus              0:42 · 12K tok
 *     ▸ ⠋ build · login      coder · sonnet              3:10 · 81K tok
 *       ✗ build · logout     the tests fail              1:02 · 9.4K tok
 *     ── step 2 of 3 · following the run ───────────────────────────────
 *
 * The list takes a third of the height, {@see MAX_LINES} lines at the most; a
 * short terminal has a single line that names the selected step. What is
 * drawn is what is on screen, however many steps the run has.
 */
final class WorkflowStepPane
{
    /** Click-zone prefix of a row: `wf-step:<step id>`. */
    public const ZONE_PREFIX = 'wf-step:';

    /** Rows the chat needs for a list; under it there is one line. */
    public const LISTED = 14;

    /** The most lines the list takes, the ones that count the hidden steps included. */
    public const MAX_LINES = 8;
    private const MIN_LINES = 3;

    private const LABEL_COLS = 44;

    /** The charset {@see Mark} accepts for an id. */
    private const ZONE_ID_CHARSET = '/\A[A-Za-z0-9._:-]+\z/';

    private function __construct()
    {
    }

    /**
     * @param int   $rows  the height the list, the transcript and the input box share
     * @param bool  $small one line, whatever the height: something else needs the room
     * @param float $now   the registry's clock
     *
     * @return list<string>
     */
    public static function render(WorkflowViewState $view, int $width, int $rows, bool $small, Theme $theme, int $spinnerFrame, float $now, bool $zones = false): array
    {
        $step = $view->step();
        if ($step === null || $width < 1) {
            return [];
        }
        $count = \count($view->steps);
        $dim = Style::new()->foreground($theme->systemLabel);
        if ($small || $rows < self::LISTED) {
            return [$dim->render(RunListPane::fit(implode(' · ', array_filter([
                Lang::t('tui.workflow.step_at', ['at' => $view->at + 1, 'count' => $count]), self::label($step), self::who($step),
            ], static fn (string $part): bool => $part !== '')), $width))];
        }

        $window = RowWindow::around($view->at, $count, max(self::MIN_LINES, min(self::MAX_LINES, intdiv($rows, 3))));
        $lines = [];
        if ($window->above > 0) {
            $lines[] = $dim->faint()->render(RunListPane::fit('  ' . Lang::t('tui.slash.more_above', ['count' => $window->above]), $width));
        }
        $visible = \array_slice($view->steps, $window->from, $window->shown);
        $labelCols = min(self::LABEL_COLS, max(array_map(static fn (WorkflowStep $shown): int => Width::of(self::label($shown)), $visible)));
        foreach ($visible as $offset => $shown) {
            $line = self::row($shown, $window->from + $offset === $view->at, $width, $labelCols, $theme, $spinnerFrame, $now);
            // Marked last, so no zone is ever cut.
            $id = self::ZONE_PREFIX . $shown->id;
            $lines[] = $zones && preg_match(self::ZONE_ID_CHARSET, $shown->id) === 1 && \strlen($id) <= Mark::MAX_ID_BYTES ? Mark::zone($id, $line) : $line;
        }
        if ($window->below > 0) {
            $lines[] = $dim->faint()->render(RunListPane::fit('  ' . Lang::t('tui.slash.more_below', ['count' => $window->below]), $width));
        }
        $rule = '── ' . Lang::t('tui.workflow.step_at', ['at' => $view->at + 1, 'count' => $count])
            . ($view->over ? '' : ' · ' . Lang::t($view->follows ? 'tui.workflow.following' : 'tui.workflow.pinned')) . ' ';
        $lines[] = $dim->faint()->render(RunListPane::fit($rule . str_repeat('─', max(0, $width - Width::of($rule))), $width));

        return $lines;
    }

    /** Where $step stands in the plan, safe to paint. */
    public static function label(WorkflowStep $step): string
    {
        $parts = [HostRuns::label($step->label)];
        if ($parts[0] === '') {
            $parts = [$step->name === '' ? $step->agentId : $step->name];
        }
        if ($step->label->round > 1) {
            $parts[] = Lang::t('tui.workflow.round', ['round' => $step->label->round]);
        }
        if ($step->attempt > 1) {
            $parts[] = Lang::t('tui.workflow.attempt', ['attempt' => $step->attempt]);
        }
        if ($step->optional) {
            $parts[] = Lang::t('tui.workflow.optional');
        }

        return PaneLabel::safe(implode(' · ', $parts));
    }

    /** The agent's name, when the label does not say it already, and its model. */
    private static function who(WorkflowStep $step): string
    {
        $said = [$step->label->stepName(), $step->label->stage, ''];

        return PaneLabel::safe(implode(' · ', array_filter(
            [\in_array($step->name, $said, true) || $step->label->isEmpty() ? '' : $step->name, $step->model],
            static fn (string $part): bool => $part !== '',
        )));
    }

    private static function row(WorkflowStep $step, bool $selected, int $width, int $labelCols, Theme $theme, int $spinnerFrame, float $now): string
    {
        [$glyph, $color] = self::glyph($step, $theme, $spinnerFrame);
        $plain = Style::new()->foreground($theme->systemLabel);
        $accent = Style::new()->foreground($color);
        $head = $selected ? '▸ ' : '  ';
        if ($width <= 5) {
            return $accent->render(RunListPane::fit($glyph . ' ' . self::label($step), $width));
        }
        $right = $width < RunListPane::FIGURE_COLS ? '' : self::figures($step, $now);
        $left = max(1, $width - 4 - ($right === '' ? 0 : Width::of($right) + 2));
        $label = RunListPane::fit(self::label($step), min($left, $labelCols));
        $detail = '';
        if ($width >= RunListPane::DETAIL_COLS && $left - $labelCols > 3) {
            $label .= str_repeat(' ', $labelCols - Width::of($label));
            $error = PaneLabel::safe((string) $step->error);
            $detail = RunListPane::fit($error !== '' && !$step->isRunning() ? $error : self::who($step), $left - $labelCols - 2);
        }
        $gap = $right === '' ? 0 : max(0, $width - 4 - Width::of($label) - ($detail === '' ? 0 : 2 + Width::of($detail)) - Width::of($right));

        return ($selected ? Style::new()->foreground($theme->userLabel)->bold()->render($head) : $head)
            . $accent->render($glyph) . ' '
            . ($selected ? $plain->bold() : $plain)->render($label)
            . ($detail === '' ? '' : '  ' . $plain->faint()->render($detail))
            . str_repeat(' ', $gap)
            . ($right === '' ? '' : $plain->faint()->render($right));
    }

    /** @return array{0: string, 1: Color} */
    private static function glyph(WorkflowStep $step, Theme $theme, int $spinnerFrame): array
    {
        return match ($step->status) {
            WorkflowStep::RUNNING => [AgentLiveRegistry::spinnerGlyph($spinnerFrame), $theme->assistantLabel],
            WorkflowStep::COMPLETED => ['✓', $theme->shellSuccess],
            WorkflowStep::INTERRUPTED => ['⏸', $theme->shellWarning],
            'stopped' => ['⏹', $theme->shellWarning],
            default => ['✗', $step->optional ? $theme->shellWarning : $theme->shellError],
        };
    }

    private static function figures(WorkflowStep $step, float $now): string
    {
        $figures = [];
        if ($step->startedAt !== null) {
            if ($step->isRunning()) {
                $figures[] = AnimatedCells::since($step->startedAt, $now, AgentActivityLine::clock(...));
            } elseif ($step->settledAt !== null) {
                $figures[] = AgentActivityLine::clock(max(0.0, $step->settledAt - $step->startedAt));
            }
        }
        if ($step->tokens > 0) {
            $figures[] = Lang::t('tui.agent.tokens', ['count' => TokenCount::compact($step->tokens)]);
        }

        return implode(' · ', $figures);
    }
}
