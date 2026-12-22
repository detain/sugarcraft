<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Code\Tui\Window\AgentColor;
use SugarCraft\Code\Util\TokenCount;
use SugarCraft\Mouse\Mark;
use SugarCraft\Style\Style;

/**
 * The one row pinned above the read-only Agent View (roadmap P-C2, Appendix P
 * §5.2): where the user is, and how the run they are looking at is doing.
 *
 *     main ▸ explore  ‹ 1 of 3 ›  ⠋ running · step 4/50 · 0:12 · 4.1K tok · $0.0021   esc back
 *
 * - `main` is the breadcrumb back to the parent transcript — an
 *   `agent-nav:main` click zone ({@see BACK_ZONE}), the mouse twin of `Esc`.
 * - `‹ i of N ›` names the run's place among its siblings (the runs of the
 *   same Task batch) when it has any; each arrow is an `agent-nav:<runId>`
 *   zone naming that sibling, so a click opens it. Not the strip's
 *   `agent:<runId>`: the strip shows the same runs in the same frame, and two
 *   zones with one id make the scan throw.
 * - The status is {@see AgentActivityLine::glyph()}'s glyph plus a word, then
 *   the step, the clock, the tokens and the cost the frames reported, and the
 *   run's time per phase when its frames carried one.
 *
 * WIDTH-SAFE BY CONSTRUCTION, like {@see AgentActivityLine}: the figures are
 * dropped (phases, cost, tokens, step, clock), then the hint, then the sibling
 * counter, and the name is clipped to what is left — the row is never wider
 * than its width. Zones are marked only after that layout, so none is cut.
 *
 * The name is agent-originated (a preset's `name:`), so it passes
 * {@see PaneLabel::safe()}: no escape, control or Private-Use code point — the
 * range the zone sentinels live in — reaches the frame.
 */
final class AgentViewHeader
{
    /** The breadcrumb's click zone: back to the parent transcript. */
    public const BACK_ZONE = 'agent-nav:main';

    /** The prefix of the header's own navigation zones ({@see BACK_ZONE}). */
    public const NAV_ZONE_PREFIX = 'agent-nav:';

    /** Lang key of the breadcrumb back to the parent transcript. */
    public const CRUMB = 'tui.agent_view.crumb';

    public const ARROW = ' ▸ ';

    public const SEPARATOR = ' · ';

    /** Lang key of the key that leaves the view, said on the row itself. */
    public const HINT = 'tui.agent_view.hint';

    /** Lang key of what the view shows for a worker that wrote no transcript of its own. */
    public const NO_TRANSCRIPT = 'tui.agent_view.no_transcript';

    /** Lang key of what it shows before the run's log has its first line. */
    public const WAITING = 'tui.agent_view.waiting';

    /** The same charset {@see Mark} accepts for an id. */
    private const ZONE_ID_CHARSET = '/\A[A-Za-z0-9._:-]+\z/';

    private function __construct()
    {
    }

    /**
     * The header row.
     *
     * @param string              $name     the run's agent name (sanitised here)
     * @param AgentLiveState|null $state    the run's live state, or null for a
     *        worker the frames never described (a workflow stage, a stored run)
     * @param list<string>        $siblings the run ids of its Task batch, in
     *        spawn order, itself included ([] or one id: no counter)
     * @param bool                $zones    mark the crumb and the arrows as click zones
     * @param list<string>        $progress how far a workflow run is, what matters most first: the last of the figures to go
     */
    public static function render(
        string $name,
        ?AgentLiveState $state,
        array $siblings,
        int $width,
        Theme $theme,
        int $spinnerFrame,
        float $now,
        bool $zones = false,
        array $progress = [],
    ): string {
        if ($width <= 0) {
            return '';
        }

        $name = PaneLabel::safe($name);
        if ($name === '') {
            $name = Lang::t('tui.agent.unnamed');
        }

        $at = $state === null ? -1 : array_search($state->id, $siblings, true);
        $at = \is_int($at) ? $at : -1;
        $counter = \count($siblings) > 1 && $at >= 0 ? '‹ ' . Lang::t('tui.agent_view.counter', ['at' => $at + 1, 'count' => \count($siblings)]) . ' ›' : '';

        $status = '';
        $glyph = '';
        $glyphColor = $theme->systemLabel;
        $figures = [];
        if ($state !== null) {
            [$glyph, $glyphColor] = AgentActivityLine::glyph($state, $theme, $spinnerFrame);
            $glyphColor = AgentActivityLine::accent($state->color, $theme, $glyphColor);
            $status = self::statusWord($state);
            // Display order; each carries its drop rank (lowest goes first).
            $figures = array_map(static fn (string $part, int $at): array => [3 + \count($progress) - $at, PaneLabel::safe($part)], $progress, array_keys($progress));
            if ($state->maxSteps > 0 || $state->step > 0) {
                $figures[] = [1, $state->maxSteps > 0
                    ? Lang::t('tui.agent_view.step_of', ['step' => $state->step, 'max' => $state->maxSteps])
                    : Lang::t('tui.agent_view.step', ['step' => $state->step])];
            }
            $elapsed = $state->elapsed($now);
            if ($elapsed !== null) {
                $figures[] = [3, AgentActivityLine::elapsed($state, $elapsed, $now)];
            }
            if ($state->tokens() > 0) {
                $figures[] = [2, Lang::t('tui.agent.tokens', ['count' => TokenCount::compact($state->tokens())])];
            }
            if ($state->costUsd > 0.0) {
                $figures[] = [0, sprintf('$%.4f', $state->costUsd)];
            }
            // Where the run's time went (waiting for a first byte, streaming,
            // tools, hooks, blocked on the parent): what tells a run held up
            // at the provider from one held up in its own tools. The longest
            // figure, so the first one a narrow row drops.
            $phases = self::phases($state);
            if ($phases !== '') {
                $figures[] = [-1, $phases];
            }
        }

        $hint = Lang::t(self::HINT);
        $crumbText = Lang::t(self::CRUMB);
        $crumb = $crumbText . self::ARROW;
        $layout = static function (array $figures, string $hint, string $counter) use ($crumb, $glyph, $status): int {
            $cells = Width::string($crumb);
            if ($counter !== '') {
                $cells += 2 + Width::string($counter);
            }
            if ($status !== '') {
                $cells += 2 + Width::string($glyph . ' ' . $status);
            }
            foreach ($figures as [, $text]) {
                $cells += Width::string(self::SEPARATOR . $text);
            }
            if ($hint !== '') {
                $cells += 3 + Width::string($hint);
            }

            return $cells;
        };

        // Keep at least this much of the name before anything else is cut.
        $nameFloor = min(Width::string($name), 8);
        while ($layout($figures, $hint, $counter) + $nameFloor > $width) {
            if ($figures !== []) {
                $lowest = 0;
                foreach ($figures as $index => [$rank]) {
                    if ($rank < $figures[$lowest][0]) {
                        $lowest = $index;
                    }
                }
                array_splice($figures, $lowest, 1);
                continue;
            }
            if ($hint !== '') {
                $hint = '';
                continue;
            }
            if ($counter !== '') {
                $counter = '';
                continue;
            }
            break;
        }

        $room = $width - $layout($figures, $hint, $counter);
        if ($room < 1) {
            // Too narrow for the crumb and one cell of name: the plain row, cut.
            return Width::truncate($crumbText . self::ARROW . $name, $width);
        }
        if (Width::string($name) > $room) {
            $name = Width::truncate($name, $room);
        }

        $dim = Style::new()->foreground($theme->systemLabel);
        $crumbPainted = Style::new()->foreground($theme->assistantLabel)->underline()->render($crumbText);
        if ($zones) {
            $crumbPainted = Mark::zone(self::BACK_ZONE, $crumbPainted);
        }

        // P-AGENT.a: the run's own colour names it, when its preset declared
        // one this theme renders legibly; without a legible colour the row is
        // byte-identical to the plain bold name it always was.
        $nameStyle = Style::new()->bold();
        $nameColor = $state === null ? null : AgentColor::resolve($state->color, $theme);
        if ($nameColor !== null) {
            $nameStyle = $nameStyle->foreground($nameColor);
        }

        $row = $crumbPainted . $dim->render(self::ARROW) . $nameStyle->render($name);
        if ($counter !== '') {
            $row .= '  ' . self::counter($counter, $siblings, $at, $dim, $zones);
        }
        if ($status !== '') {
            $tail = '';
            foreach ($figures as [, $text]) {
                $tail .= self::SEPARATOR . $text;
            }
            $row .= '  ' . Style::new()->foreground($glyphColor)->render($glyph) . ' ' . $dim->render($status . $tail);
        }
        if ($hint !== '') {
            $row .= '   ' . $dim->render($hint);
        }

        return $row;
    }

    /**
     * The status word after the glyph: what the run is doing, or how it ended.
     */
    public static function statusWord(AgentLiveState $state): string
    {
        if ($state->isQueued()) {
            return Lang::t('tui.agent.queued');
        }
        if (!$state->isFinished()) {
            return Lang::t('tui.agent.running');
        }

        return match ($state->outcome) {
            SubAgentActivity::OUTCOME_COMPLETE => Lang::t('tui.agent.outcome.done'),
            SubAgentActivity::OUTCOME_CANCELLED => Lang::t('tui.agent.outcome.cancelled'),
            SubAgentActivity::OUTCOME_EMPTY => Lang::t('tui.agent.outcome.empty'),
            SubAgentActivity::OUTCOME_BACKGROUNDED => Lang::t('tui.agent.outcome.in_background'),
            SubAgentActivity::OUTCOME_STEP_CAP => Lang::t('tui.agent.outcome.step_cap'),
            default => Lang::t('tui.agent.outcome.failed'),
        };
    }

    /**
     * `‹ i of N ›` with each arrow its sibling's zone. An arrow with no
     * sibling on its side is drawn dim and unzoned.
     *
     * @param list<string> $siblings
     */
    private static function counter(string $counter, array $siblings, int $at, Style $dim, bool $zones): string
    {
        $middle = mb_substr($counter, 1, -1);
        $prev = $siblings[$at - 1] ?? null;
        $next = $siblings[$at + 1] ?? null;

        return self::arrow('‹', $prev, $dim, $zones) . $dim->render($middle) . self::arrow('›', $next, $dim, $zones);
    }

    private static function arrow(string $glyph, ?string $runId, Style $dim, bool $zones): string
    {
        if ($runId === null) {
            return $dim->render($glyph);
        }

        $painted = Style::new()->bold()->render($glyph);
        $zoneId = self::NAV_ZONE_PREFIX . $runId;
        if (!$zones || preg_match(self::ZONE_ID_CHARSET, $runId) !== 1 || \strlen($zoneId) > Mark::MAX_ID_BYTES) {
            return $painted;
        }

        return Mark::zone($zoneId, $painted);
    }

    /**
     * The run's time per phase as one figure, or '' when its frames carried
     * none or every phase is still zero.
     */
    public static function phases(AgentLiveState $state): string
    {
        if ($state->phases === [] || array_sum($state->phases) <= 0.0) {
            return '';
        }

        return Lang::t('tui.agent_view.phases', [
            'wait' => self::duration($state->phases[SubAgentActivity::STAT_WAIT_SECONDS] ?? 0.0),
            'stream' => self::duration($state->phases[SubAgentActivity::STAT_STREAM_SECONDS] ?? 0.0),
            'tool' => self::duration($state->phases[SubAgentActivity::STAT_TOOL_SECONDS] ?? 0.0),
            'hook' => self::duration($state->phases[SubAgentActivity::STAT_HOOK_SECONDS] ?? 0.0),
            'parent' => self::duration($state->phases[SubAgentActivity::STAT_PARENT_SECONDS] ?? 0.0),
        ]);
    }

    /** Tenths below ten seconds, where a hook or a frame write lives; m:ss from a minute. */
    private static function duration(float $seconds): string
    {
        if ($seconds < 10.0) {
            return sprintf('%.1fs', $seconds);
        }
        if ($seconds < 60.0) {
            return sprintf('%ds', (int) $seconds);
        }

        return self::clock($seconds);
    }

    private static function clock(float $seconds): string
    {
        $whole = (int) $seconds;

        return sprintf('%d:%02d', intdiv($whole, 60), $whole % 60);
    }
}
