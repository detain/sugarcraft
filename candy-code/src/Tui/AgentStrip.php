<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Agents\Live\AgentLinger;
use SugarCraft\Code\Agents\Live\AgentLiveRegistry;
use SugarCraft\Code\Agents\Live\AgentLiveState;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Mouse\Mark;
use SugarCraft\Style\Style;

/**
 * The live agents strip: ONE faint row above the input box while delegated
 * runs are live (roadmap P-B3, Appendix P §4.5).
 *
 *     agents: ⠋ explore · ⠙ explore · ✗ reviewer   (alt+↓)
 *
 * The keyboard's way to these runs is the run list
 * ({@see \SugarCraft\Code\Tui\Runs\RunListPane}), which takes the strip's
 * place while it is open; the hint names the key that opens it.
 *
 * Claude Code's "panel below the prompt", compressed to one row because the
 * dock's Agents pane already gives the multi-row view.
 *
 * WHICH RUNS. Every run {@see AgentLiveRegistry} holds that is queued or
 * running, plus each finished one for the agent-list linger after it ended
 * ({@see AgentLinger}, the `agentListLingerSeconds` setting) — measured on the
 * registry's own clock, which only `update()` advances, so a frame stays a
 * pure function of state.
 *
 * WIDTH. One row no wider than the width it is given (the diff renderer is
 * one line per row): items are added in order while they fit, the rest
 * collapse into `+N more`, and the hint is the first thing dropped. Every name passes
 * {@see PaneLabel::safe()} — agent names are model- and file-supplied, and a
 * Private-Use code point in one would break every click zone after it.
 *
 * ZONES. Each visible item is an `agent:<runId>` click zone
 * ({@see ZONE_PREFIX}), marked after layout so no zone is ever cut.
 */
final class AgentStrip
{
    /** Click-zone prefix for one run: `agent:<runId>`, the run id {@see AgentLiveState::$id}. */
    public const ZONE_PREFIX = 'agent:';

    /** Lang key of the strip's leading label. */
    public const LABEL = 'tui.agent_strip.label';

    public const SEPARATOR = ' · ';

    /** Lang key of the hint: the chord that opens the run list. */
    public const HINT = 'tui.agent_strip.hint';

    /** Lang key of the hint while the bare arrow does. */
    public const BLANK_HINT = 'tui.agent_strip.hint_blank';

    /** Widest a run's name may be on the strip, in cells. */
    public const NAME_COLS = 20;

    /** The same charset {@see Mark} accepts for an id. */
    private const ZONE_ID_CHARSET = '/\A[A-Za-z0-9._:-]+\z/';

    private function __construct()
    {
    }

    /**
     * The runs the strip shows, in the registry's order, minus any the user
     * dismissed.
     *
     * @param array<string, true> $dismissed run ids taken off the strip
     *
     * @return list<AgentLiveState>
     */
    public static function items(AgentLiveRegistry $live, array $dismissed = []): array
    {
        return self::filter($live->all(), $dismissed, $live);
    }

    /**
     * The runs of one parent session the strip would show (P-AGENT.a) — the
     * same drop-list {@see items()} applies, taken from
     * {@see AgentLiveRegistry::forSession()}. A null $sessionId is the
     * unscoped read the server host and every not-yet-scoped caller keep
     * using; the per-tab scoped read arrives with the renderer switch.
     *
     * @param array<string, true> $dismissed run ids taken off the strip
     *
     * @return list<AgentLiveState>
     */
    public static function itemsFor(AgentLiveRegistry $live, array $dismissed, ?string $sessionId): array
    {
        return self::filter($live->forSession($sessionId), $dismissed, $live);
    }

    /**
     * Dismissed ids off, finished runs past their linger off
     * ({@see AgentLinger::runListed()}); the rest in the order given.
     *
     * The linger check is a registry threshold read, never a clock read.
     * Finished runs stay in the registry long after they leave the strip, and
     * a frame that read the clock for them would depend on every tick of
     * every tab; the threshold read makes the frame depend only on the moment
     * a run actually leaves the strip, which is the one clock change it shows.
     *
     * @param list<AgentLiveState> $states
     * @param array<string, true>  $dismissed
     *
     * @return list<AgentLiveState>
     */
    private static function filter(array $states, array $dismissed, AgentLiveRegistry $live): array
    {
        $items = [];
        $seconds = AgentLinger::seconds();
        foreach ($states as $state) {
            if (isset($dismissed[$state->id]) || !AgentLinger::runListed($live, $state, $seconds)) {
                continue;
            }
            $items[] = $state;
        }

        return $items;
    }

    /**
     * The one row, or '' when there is nothing to show or no room.
     *
     * @param list<AgentLiveState> $items
     * @param bool                 $blank whether the prompt is blank, so that `↓` alone opens the run list
     * @param bool                 $zones wrap each visible item in its click zone
     */
    public static function render(array $items, int $width, Theme $theme, int $spinnerFrame, bool $blank = false, bool $zones = false): string
    {
        if ($items === [] || $width <= 0) {
            return '';
        }

        $labels = [];
        foreach ($items as $state) {
            $name = PaneLabel::safe($state->name);
            if ($name === '') {
                $name = Lang::t('tui.agent.unnamed');
            }
            [$glyph] = AgentActivityLine::glyph($state, $theme, $spinnerFrame);
            $labels[] = $glyph . ' ' . Width::truncate($name, self::NAME_COLS);
        }

        $hint = '   ' . Lang::t($blank ? self::BLANK_HINT : self::HINT);

        // The hint goes first: it stays only while it costs no item.
        $shown = self::visible($labels, $width);
        $tail = $shown > 0 && self::visible($labels, $width - Width::string($hint)) === $shown ? $hint : '';
        if ($shown === 0) {
            // Not even one item: the label and the count, cut to the row.
            return Style::new()->foreground($theme->systemLabel)
                ->render(Width::truncate(Lang::t(self::LABEL) . ' +' . count($items), $width));
        }

        $dim = Style::new()->foreground($theme->systemLabel);
        $row = $dim->render(Lang::t(self::LABEL) . ' ');
        for ($i = 0; $i < $shown; $i++) {
            if ($i > 0) {
                $row .= $dim->render(self::SEPARATOR);
            }
            $row .= self::item($items[$i], $labels[$i], $theme, $spinnerFrame, $zones);
        }
        $hidden = count($items) - $shown;
        if ($hidden > 0) {
            $row .= $dim->render(self::more($hidden));
        }
        if ($tail !== '') {
            $row .= $dim->render($tail);
        }

        return $row;
    }

    /** The `· +N more` trailer for runs that did not fit, separator included. */
    private static function more(int $count): string
    {
        return self::SEPARATOR . Lang::t('tui.agent_strip.more', ['count' => $count]);
    }

    /**
     * How many labels fit in $width cells, counting the
     * separators and the `+N more` the rest would need.
     *
     * @param list<string> $labels
     */
    private static function visible(array $labels, int $width): int
    {
        $total = count($labels);
        $shown = 0;
        $used = Width::string(Lang::t(self::LABEL) . ' ');
        for ($i = 0; $i < $total; $i++) {
            $add = ($shown > 0 ? Width::string(self::SEPARATOR) : 0) + Width::string($labels[$i]);
            $left = $total - ($shown + 1);
            $more = $left > 0 ? Width::string(self::more($left)) : 0;
            if ($used + $add + $more > $width) {
                break;
            }
            $used += $add;
            $shown++;
        }

        return $shown;
    }

    private static function item(AgentLiveState $state, string $label, Theme $theme, int $spinnerFrame, bool $zones): string
    {
        [, $color] = AgentActivityLine::glyph($state, $theme, $spinnerFrame);
        $painted = Style::new()->foreground(AgentActivityLine::accent($state->color, $theme, $color))->render($label);

        $zoneId = self::ZONE_PREFIX . $state->id;
        if (!$zones || preg_match(self::ZONE_ID_CHARSET, $state->id) !== 1 || strlen($zoneId) > Mark::MAX_ID_BYTES) {
            return $painted;
        }

        return Mark::zone($zoneId, $painted);
    }
}
