<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Agents\Live\ActivityItem;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Agents\Live\AnimatedCells;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Tui\Window\AgentColor;
use SugarCraft\Code\Util\TokenCount;
use SugarCraft\Style\Style;

/**
 * The one row a delegated run gets under its Task row in the transcript
 * (Appendix P §4.1, step P-B2):
 *
 *     └ ⠋ Grep "LoginController" routes/ · 7 tools · 0:12 · 4.1K tok · $0.0021
 *     └ ✓ done · 11 tools · 0:31 · 9.8K tok
 *     └ ✗ failed: step cap 50 reached · 11 tools · 0:31 · 9.8K tok · resumable
 *
 * The glyph is the animated spinner while the run works, then ✓ (complete),
 * ✗ (failed), ⏹ (cancelled) or ⏸ (ended without a report — stopped, and
 * resumable). The text after it is the run's latest item while it runs
 * ({@see AgentLiveState}) and its outcome once it finished.
 *
 * WIDTH-SAFE BY CONSTRUCTION. The diff renderer paints one line per row, and a
 * row wider than the pane corrupts the frame, so the line is laid out as
 * segments with a drop order: the cost goes first, then the tokens, then the
 * tool count, then the clock, then "resumable"; whatever is left goes to the
 * latest item, elided in the middle. Below the narrowest useful width the
 * whole line is cut. The result is never wider than `$width` cells.
 *
 * Every agent-originated string — tool names, summaries, prose, the error —
 * passes through {@see PaneLabel::safe()}: ANSI and control bytes stripped,
 * Private-Use code points (zone and image markers) stripped, tabs and
 * newlines folded to spaces.
 */
final class AgentActivityLine
{
    /** The cells before the glyph: indent and branch. */
    public const PREFIX = '  └ ';

    /** Between segments. */
    public const SEPARATOR = ' · ';

    /** The fewest cells the latest item keeps before a figure is dropped for it. */
    public const MIN_ITEM_CELLS = 10;

    private function __construct()
    {
    }

    /**
     * @param int        $spinnerFrame  index into {@see AgentLiveRegistry::brailleFrames()}
     * @param float      $now           the registry's clock ({@see AgentLiveRegistry::now()})
     * @param float|null $elapsedSeconds the run's duration when the caller knows
     *        it better than the frames do (a settled Task row's own duration);
     *        null reads it off the state
     */
    public static function render(AgentLiveState $state, int $width, Theme $theme, int $spinnerFrame, float $now, ?float $elapsedSeconds = null): string
    {
        if ($width <= 0) {
            return '';
        }

        [$glyph, $glyphColor] = self::glyph($state, $theme, $spinnerFrame);
        $glyphColor = self::accent($state->color, $theme, $glyphColor);
        $item = self::doing($state);
        $elapsed = $elapsedSeconds ?? $state->elapsed($now);

        // Display order; each carries its drop rank (lowest goes first).
        $segments = [];
        if ($state->toolCount > 0) {
            $segments[] = [2, $state->toolCount === 1 ? Lang::t('tui.agent.tool_one') : Lang::t('tui.agent.tools', ['count' => $state->toolCount])];
        }
        if ($elapsed !== null) {
            $segments[] = [3, $elapsedSeconds === null ? self::elapsed($state, $elapsed, $now) : self::clock($elapsed)];
        }
        if ($state->tokens() > 0) {
            $segments[] = [1, Lang::t('tui.agent.tokens', ['count' => TokenCount::compact($state->tokens())])];
        }
        if ($state->costUsd > 0.0) {
            $segments[] = [0, self::cost($state->costUsd)];
        }
        if ($state->isFinished() && $state->outcome !== SubAgentActivity::OUTCOME_COMPLETE && $state->resumeId !== null) {
            $segments[] = [4, Lang::t('tui.agent.resumable')];
        }

        $head = self::PREFIX . $glyph . ' ';
        $headCells = Width::string($head);
        $fixed = static function (array $kept): int {
            $cells = 0;
            foreach ($kept as [, $text]) {
                $cells += Width::string(self::SEPARATOR) + Width::string($text);
            }

            return $cells;
        };

        // Drop figures, lowest rank first, until the item keeps its minimum.
        $itemCells = Width::string($item);
        $wanted = min($itemCells, self::MIN_ITEM_CELLS);
        while ($segments !== [] && $headCells + $wanted + $fixed($segments) > $width) {
            $lowest = 0;
            foreach ($segments as $index => [$rank]) {
                if ($rank < $segments[$lowest][0]) {
                    $lowest = $index;
                }
            }
            array_splice($segments, $lowest, 1);
        }

        $room = $width - $headCells - $fixed($segments);
        if ($room < 1) {
            // Too narrow for even a glyph and one cell of text: the plain
            // head, cut to the pane.
            return Width::truncate($head . $item, $width);
        }

        $item = $itemCells <= $room ? $item : Width::truncateMiddle($item, $room);
        $tail = '';
        foreach ($segments as [, $text]) {
            $tail .= self::SEPARATOR . $text;
        }

        $dim = Style::new()->foreground($theme->systemLabel);

        return $dim->render(self::PREFIX)
            . Style::new()->foreground($glyphColor)->render($glyph)
            . ' '
            . $dim->render($item . $tail);
    }

    /**
     * The run's state glyph and its colour: the spinner frame while it runs,
     * then ✓ / ⏹ / ⏸ / ↻ / ✗ by outcome. Public so the live agents strip
     * ({@see AgentStrip}) paints a run the way its transcript line does.
     *
     * @return array{0: string, 1: Color}
     */
    public static function glyph(AgentLiveState $state, Theme $theme, int $spinnerFrame): array
    {
        if (!$state->isFinished()) {
            return [AgentLiveRegistry::spinnerGlyph($spinnerFrame), $theme->assistantLabel];
        }

        return match ($state->outcome) {
            SubAgentActivity::OUTCOME_COMPLETE => ['✓', $theme->shellSuccess],
            SubAgentActivity::OUTCOME_CANCELLED => ['⏹', $theme->shellWarning],
            SubAgentActivity::OUTCOME_EMPTY => ['⏸', $theme->shellWarning],
            SubAgentActivity::OUTCOME_BACKGROUNDED => ['⧗', $theme->assistantLabel],
            SubAgentActivity::OUTCOME_STEP_CAP => ['↻', $theme->shellWarning],
            default => ['✗', $theme->shellError],
        };
    }

    /**
     * The colour one run's accents paint with (P-AGENT.a): the preset's own
     * colour word when the theme can render it legibly, else the status
     * colour the caller's {@see glyph()} answered. One helper so every live
     * surface — this line, the agents strip, the Agent View header, the
     * dashboard row — answers the same question the same way; a run with no
     * declared colour (or an illegible one) is byte-identical to the status
     * colour it always used.
     */
    public static function accent(?string $vocab, Theme $theme, Color $statusColor): Color
    {
        return AgentColor::resolve($vocab, $theme) ?? $statusColor;
    }

    /**
     * What the run is doing, or how it ended — already one safe line.
     */
    public static function doing(AgentLiveState $state): string
    {
        if ($state->isFinished()) {
            return match ($state->outcome) {
                // A workflow that completed may still have gone without an optional stage.
                SubAgentActivity::OUTCOME_COMPLETE => Lang::t('tui.agent.outcome.done') . (($without = self::reason($state)) === '' ? '' : ', ' . $without),
                SubAgentActivity::OUTCOME_CANCELLED => Lang::t('tui.agent.outcome.cancelled'),
                SubAgentActivity::OUTCOME_EMPTY => Lang::t('tui.agent.outcome.empty'),
                SubAgentActivity::OUTCOME_BACKGROUNDED => Lang::t('tui.agent.outcome.moved_to_background'),
                SubAgentActivity::OUTCOME_STEP_CAP => Lang::t('tui.agent.outcome.step_cap'),
                default => ($error = self::reason($state)) === ''
                    ? Lang::t('tui.agent.outcome.failed')
                    : Lang::t('tui.agent.outcome.failed_because', ['reason' => $error]),
            };
        }

        $current = $state->currentCall();
        if ($current !== null) {
            return self::call($current->tool, $current->summary);
        }

        $latest = $state->latest;
        if ($latest === null) {
            return Lang::t('tui.agent.starting');
        }

        return match ($latest->type) {
            ActivityItem::TOOL_FINISHED => ($latest->ok ? '✓ ' : '✗ ') . self::call($latest->tool, $state->latestSummary),
            ActivityItem::THINKING => Lang::t('tui.agent.thinking'),
            ActivityItem::TEXT => ($prose = PaneLabel::safe($latest->delta)) === '' ? Lang::t('tui.agent.writing') : '"' . $prose . '"',
            default => Lang::t('tui.agent.starting'),
        };
    }

    /**
     * Why a run failed, minus the `sub-agent "<name>" failed: ` preamble
     * TaskTool writes for the model — on this line the row already says
     * which agent, and "failed: … failed:" says it twice.
     */
    private static function reason(AgentLiveState $state): string
    {
        $error = PaneLabel::safe((string) $state->error);
        $preamble = 'sub-agent "' . PaneLabel::safe($state->name) . '" ';
        if (str_starts_with($error, $preamble)) {
            $error = substr($error, strlen($preamble));
        }
        if (str_starts_with($error, 'failed: ')) {
            $error = substr($error, strlen('failed: '));
        }

        return $error;
    }

    private static function call(string $tool, string $summary): string
    {
        $tool = PaneLabel::safe($tool);
        $summary = PaneLabel::safe($summary);

        return $summary === '' ? $tool : $tool . ' ' . $summary;
    }

    /**
     * A run's elapsed figure: one that counts on by itself
     * ({@see AnimatedCells}) while the run goes, a fixed one once it ended
     * or stopped giving signs of life.
     * $elapsed is {@see AgentLiveState::elapsed()} at $now.
     */
    public static function elapsed(AgentLiveState $state, float $elapsed, float $now): string
    {
        return !$state->isGoing() || $state->startedAt === null
            ? self::clock($elapsed)
            : AnimatedCells::since($state->startedAt, $now, self::clock(...));
    }

    /** `m:ss`, or `h:mm:ss` from an hour. */
    public static function clock(float $seconds): string
    {
        $total = (int) floor($seconds);
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $secs = $total % 60;

        return $hours > 0
            ? sprintf('%d:%02d:%02d', $hours, $minutes, $secs)
            : sprintf('%d:%02d', $minutes, $secs);
    }

    private static function cost(float $usd): string
    {
        return $usd >= 0.01 ? sprintf('$%.2f', $usd) : sprintf('$%.4f', $usd);
    }
}
