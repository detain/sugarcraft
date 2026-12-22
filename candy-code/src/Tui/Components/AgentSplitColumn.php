<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Components;

use SugarCraft\Core\Util\Width;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Theme;
use SugarCraft\Code\Tui\AgentDisplayState;
use SugarCraft\Code\Tui\AgentLabelFolding;
use SugarCraft\Code\Tui\AgentOutputPane;
use SugarCraft\Code\Tui\AgentOutputState;
use SugarCraft\Code\Tui\Mode;
use SugarCraft\Style\Style;

/**
 * The split-pane compositor's second pane: a stack of live-agent peek tiles,
 * sized to an exact column budget.
 *
 * This is the consumer {@see AgentManager::liveOutputs()} was written for and
 * that its docblock names — "who is producing text right now", laid out beside
 * the shell rather than one name at a time. {@see
 * \SugarCraft\Code\Tui\Renderer::renderView()} calls it whenever that map is
 * non-empty and the terminal is wide enough to carry two panes.
 *
 * ## Width contract
 *
 * `render()` returns lines of AT MOST `$width` cells and at most `$rows`
 * lines — never more of either, whatever the tiles do. That is not a
 * politeness: the compositor hands this block to
 * {@see \SugarCraft\Code\Tui\SplitLayout}, which pads the FIRST pane to its
 * budget and then appends the divider and this pane's line verbatim, so one
 * over-wide row here is one over-wide row in the finished frame — and
 * sugar-core's renderer paints one line per terminal row with an absolute
 * `cursorTo()`, so the terminal wraps it and every row below lands on the
 * wrong line (`docs/ARCHITECTURE.md`, render invariants).
 *
 * {@see AgentOutputPane::render()} returns `$width + 4` cells, MEASURED, not
 * assumed: its border contributes 2 and its `padding(0, 1)` another 2, and
 * both sit OUTSIDE the `Style::width()` it is given. {@see PANE_CHROME} is
 * that measurement, and the {@see Width::truncateAnsi()} sweep at the end is
 * the backstop for any tile that mis-sizes itself anyway — the same
 * belt-and-braces discipline `Tui\Renderer::clipWidth()` applies to the whole
 * frame.
 *
 * ## Untrusted text
 *
 * Every byte in a live output buffer is model- or tool-authored, and it
 * reaches the terminal through this class without passing
 * {@see \SugarCraft\Code\Renderer}'s boundary, exactly as
 * {@see AgentDashboardPane}'s does. So the same two-part boundary is applied
 * here: {@see PaneLabel::of()} for escapes and line breaks, plus a
 * Private-Use sweep — the block hosts sugar-mouse's zone sentinels
 * (U+E000/U+E001) and sugar-core's image markers (U+E002 upward), so an agent
 * that echoes one would corrupt the frame's graphics/zone bookkeeping rather
 * than merely look wrong.
 */
final class AgentSplitColumn
{
    /**
     * Cells {@see AgentOutputPane::render()} adds beyond the width it is
     * asked for: rounded border (1 + 1) plus `padding(0, 1)` (1 + 1).
     */
    public const PANE_CHROME = 4;

    /** Bytes of each agent's buffer tail considered, before line splitting. */
    private const TAIL_BYTES = 4096;

    /** Lines kept from each agent's tail; the pane peeks fewer still. */
    private const TAIL_LINES = 8;

    /**
     * Render the live-agent column.
     *
     * Tiles are emitted in {@see AgentManager::liveOutputs()} order until the
     * row budget is spent; a tile that would not fit WHOLE is not started, so
     * the column never shows a box with its bottom border cut off. Whatever is
     * left over is reported as one muted "+ N more agents" line, which always
     * keeps its row ({@see stack()}).
     *
     * @param array<string, string> $liveOutputs agent name => live output, as
     *                                           {@see AgentManager::liveOutputs()} returns it
     * @param int                   $width       exact column budget in cells
     * @param int                   $rows        exact row budget
     */
    public static function render(
        array $liveOutputs,
        ?AgentManager $manager,
        Theme $theme,
        int $width,
        int $rows,
    ): string {
        $states = [];
        foreach ($liveOutputs as $name => $output) {
            $states[] = self::state((string) $name, $output, $manager);
        }

        return self::stack($states, $theme, $width, $rows)[0];
    }

    /**
     * Render the live-agent column with one tile per RUN — the shape the
     * shell uses, since a batch of Task calls is typically several runs of
     * one roster agent and {@see render()}'s name-keyed map folds them into
     * a single tile. Same budgets, same all-or-nothing tiles.
     *
     * $skip scrolls the column: that many tiles from the top are left out
     * (clamped to keep the last one on screen) and a muted "↑ N earlier"
     * line says so.
     *
     * @param list<\SugarCraft\Code\Agents\SubAgent|AgentOutputState> $runs foreground runs as
     *        {@see \SugarCraft\Code\Agents\Live\AgentLinger::tileRuns()} returns them, then background
     *        session tiles ({@see AgentDashboardPane::liveSessionTiles()})
     */
    public static function renderRuns(array $runs, Theme $theme, int $width, int $rows, int $skip = 0): string
    {
        return self::layoutRuns($runs, $theme, $width, $rows, $skip)[0];
    }

    /**
     * {@see renderRuns()} plus a click key per painted line: each tile's
     * header line carries its entry key (`<runId>`, or `bg:<sessionId>` for
     * a background session), every other line null — the shell turns those
     * into `agent:<key>` zones, so a tile opens its agent like a dashboard
     * row does.
     *
     * @param list<\SugarCraft\Code\Agents\SubAgent|AgentOutputState> $runs
     * @param float|null $now the frame's clock; see {@see \SugarCraft\Code\Agents\SubAgent::elapsedSeconds()}
     *
     * @return array{0: string, 1: list<?string>}
     */
    public static function layoutRuns(array $runs, Theme $theme, int $width, int $rows, int $skip = 0, ?float $now = null): array
    {
        $skip = max(0, min($skip, count($runs) - 1));
        // CL-2 FIX 4: fold over the FULL run set before the scroll slice, so
        // a scrolled-off twin still explains why its visible sibling reads
        // "… sugar-dashboard". Fresh states, whole set in hand — the sibling seam
        // is AgentDashboardPane::managerEntries().
        $states = AgentLabelFolding::apply(array_map(
            static fn (\SugarCraft\Code\Agents\SubAgent|AgentOutputState $run): AgentOutputState => $run instanceof AgentOutputState ? $run : self::runState($run, $now),
            $runs,
        ));
        if ($skip === 0) {
            return self::stack($states, $theme, $width, $rows);
        }

        $marker = Style::new()->foreground($theme->shellMuted)->render('  ' . Lang::t('tui.agents.earlier', ['count' => $skip]));
        [$rest, $keys] = self::stack(\array_slice($states, $skip), $theme, $width, max(1, $rows - 1));

        return [self::clip($marker . "\n" . $rest, $width, $rows), \array_slice([null, ...$keys], 0, $rows)];
    }

    /**
     * Stack tiles until the row budget is spent; see {@see render()}.
     *
     * Agents that do not fit are always counted on a muted "+ N more agents"
     * line: when the tiles exactly fill the column, the last tile gives its
     * rows up for that line, because a hidden agent nobody is told about is
     * the very confusion this column exists to clear.
     *
     * @param list<AgentOutputState> $states
     *
     * @return array{0: string, 1: list<?string>}
     */
    private static function stack(array $states, Theme $theme, int $width, int $rows): array
    {
        if ($states === [] || $width <= 0 || $rows <= 0) {
            return ['', []];
        }

        $inner = max(1, $width - self::PANE_CHROME);
        $tiles = [];
        $used = 0;
        $shown = 0;

        foreach ($states as $state) {
            $tile = AgentOutputPane::render(
                $state,
                $inner,
                $rows,
                $theme,
                Mode::Peek,
            );

            $height = substr_count($tile, "\n") + 1;

            // A tile is all-or-nothing (see the method docblock); the first one
            // is exempt so a terminal too short for even one tile still shows
            // its head rather than an empty column.
            if ($shown > 0 && $used + $height > $rows) {
                break;
            }

            $tiles[] = [$tile, $height, $state->key];
            $used += $height;
            $shown++;

            if ($used >= $rows) {
                break;
            }
        }

        $hidden = count($states) - $shown;
        if ($hidden > 0 && $used >= $rows) {
            if ($shown > 1) {
                [, $height] = array_pop($tiles);
                $used -= $height;
                $hidden++;
            } else {
                // The one tile left is cut short of its last row instead —
                // the first-tile exemption already allows a cut tile.
                $lines = explode("\n", $tiles[0][0]);
                $tiles[0][0] = implode("\n", \array_slice($lines, 0, max(0, $rows - 1)));
                $tiles[0][1] = $used = max(0, $rows - 1);
            }
        }

        $blocks = [];
        $keys = [];
        foreach ($tiles as [$tile, $height, $key]) {
            if ($height <= 0) {
                continue;
            }
            $blocks[] = $tile;
            for ($i = 0; $i < $height; $i++) {
                // The header sits under the top border; a one-line tile is
                // all header.
                $keys[] = $i === min(1, $height - 1) ? $key : null;
            }
        }
        if ($hidden > 0) {
            $blocks[] = Style::new()
                ->foreground($theme->shellMuted)
                ->render('  ' . Lang::t('tui.agents.more_agents', ['count' => $hidden]));
            $keys[] = null;
        }

        return [self::clip(implode("\n", $blocks), $width, $rows), \array_slice($keys, 0, $rows)];
    }

    /**
     * One run's display state: its roster agent's name and model, but the
     * run's OWN task, status, telemetry and output.
     */
    private static function runState(\SugarCraft\Code\Agents\SubAgent $run, ?float $now): AgentOutputState
    {
        return AgentOutputState::fromDisplayState(
            AgentDisplayState::new(
                name: self::safe($run->agent->name),
                // A live tile reads `working`, as the name-keyed one did; an
                // ended run's tile lingers (AgentLinger::tileRuns()) and says
                // how it ended until it closes.
                status: self::runStatus($run),
                operation: self::safe($run->task),
                elapsedSeconds: $run->elapsedSeconds($now),
                counting: $run->isCounting(),
                tokensUsed: $run->tokensUsed,
                costUsd: $run->costUsd,
                contextTokens: $run->contextTokens,
            ),
            model: self::safe($run->modelPair()),
            outputBuffer: self::tail($run->output),
            totalLines: $run->outputLineCount(),
            key: $run->id,
        );
    }

    /** The tile status of $run: `working` while it runs, else how it ended. */
    private static function runStatus(\SugarCraft\Code\Agents\SubAgent $run): string
    {
        return match (true) {
            $run->stepCapped => 'step_cap',
            $run->status === \SugarCraft\Code\Agents\SubAgent::STATUS_FAILED => 'failed',
            $run->status === \SugarCraft\Code\Agents\SubAgent::STATUS_STOPPED => 'stopped',
            $run->isComplete() => 'completed',
            default => 'working',
        };
    }

    /**
     * A live agent's display state.
     *
     * The manager is optional and THE AGENT IS ROUTINELY UNREGISTERED: the
     * caller derives the name list from {@see AgentManager::liveOutputs()},
     * which is keyed off the SUB-AGENT map, and the agents a workflow's
     * parallel stage spawns are ad-hoc — built from `$task->name ??
     * $task->agentType` and never passed to `register()`. So `get()` returning
     * null is the ordinary case here, not the defensive one, and every field
     * below has to read sensibly without it.
     *
     * Status comes from {@see AgentManager::isWorking()} rather than from the
     * registration's `isActive` flag, which mirrors what {@see
     * AgentManager::active()} does and is the only reading that survives both
     * shapes: `Bootstrap::agentRoster()` registers its roster INACTIVE, so a
     * registered agent that IS mid-flight would otherwise render "stopped"
     * beside its own streaming output. `isWorking()` consults the sub-agent
     * map, so it answers for unregistered names too.
     */
    private static function state(string $name, string $output, ?AgentManager $manager): AgentOutputState
    {
        $agent = $manager?->get($name);

        return AgentOutputState::fromDisplayState(
            AgentDisplayState::new(
                name: self::safe($name),
                status: ($manager?->isWorking($name) ?? true) ? 'working' : 'stopped',
                operation: self::safe($agent->description ?? ''),
                // Telemetry keys off the RAW name — sanitising is a display
                // concern and a sanitised key misses the map.
                elapsedSeconds: $manager?->elapsedSeconds($name) ?? 0,
                counting: $manager?->isCounting($name) ?? false,
                tokensUsed: $manager?->tokensUsed($name) ?? 0,
                costUsd: $manager?->costUsd($name) ?? 0.0,
            ),
            model: self::safe($agent->model ?? ''),
            outputBuffer: self::tail($output),
            totalLines: self::lineCount($output),
        );
    }

    /**
     * The bounded, sanitised tail of one output buffer.
     *
     * Byte-bounded first so a megabyte of streamed output is not exploded into
     * an array to throw all but eight entries away; the first surviving line is
     * dropped when the cut happened mid-buffer because a byte cut lands
     * mid-line and mid-codepoint. When the cut leaves a single line there is
     * nothing to drop, so the orphaned UTF-8 continuation bytes at its head
     * are stripped instead and the surviving fragment starts on a codepoint.
     *
     * @return list<string>
     */
    private static function tail(string $output): array
    {
        if ($output === '') {
            return [];
        }

        $cut = strlen($output) > self::TAIL_BYTES;
        $tail = $cut ? substr($output, -self::TAIL_BYTES) : $output;

        $lines = explode("\n", rtrim($tail, "\n"));
        if ($cut) {
            if (count($lines) > 1) {
                array_shift($lines);
            } else {
                $lines[0] = (string) preg_replace('/^[\x80-\xBF]+/', '', $lines[0]);
            }
        }

        return array_map(
            self::safe(...),
            array_values(array_slice($lines, -self::TAIL_LINES)),
        );
    }

    /** Lines in a whole buffer — the figure its tail alone cannot give. */
    private static function lineCount(string $output): int
    {
        return $output === '' ? 0 : substr_count(rtrim($output, "\n"), "\n") + 1;
    }

    /** This column's untrusted-text boundary; see the class docblock. */
    private static function safe(string $raw): string
    {
        return PaneLabel::safe($raw);
    }

    /** Hold the block to its exact budget in both axes; see the class docblock. */
    private static function clip(string $block, int $width, int $rows): string
    {
        $lines = explode("\n", $block);
        if (count($lines) > $rows) {
            $lines = array_slice($lines, 0, $rows);
        }

        foreach ($lines as $i => $line) {
            if (Width::string($line) > $width) {
                $lines[$i] = Width::truncateAnsi($line, $width);
            }
        }

        return implode("\n", $lines);
    }
}
