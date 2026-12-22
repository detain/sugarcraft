<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Menu;

use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Mouse\Mark;
use SugarCraft\Mouse\Scanner;

/**
 * Builds the click map of a stack of open menu panels the way the frame
 * PAINTS them: cell by cell, the last panel covering a cell owning it.
 *
 * A child panel sits on its parent's highlighted line, flush against the
 * parent's right border, so the two share screen lines. The scan used to
 * replace each such line with the child's marked line, which erased the
 * parent's row zones on every line the child covered — the hovered row
 * included — while the picture still showed them. Hover then hit nothing,
 * and a press there read as a click-away that closed the menu. This class
 * is the scan-side twin of the overlay's cell splice, so the two can only
 * agree.
 *
 * What it emits per screen line is a scratch string for the zone scanner:
 * spaces, with one `Mark::zone()` around each maximal run of cells owned by
 * one panel line. The scanner only measures geometry, so the run's text is
 * spaces too. A run owned by a selectable row carries that row's click id;
 * every other run of a panel (border, separator, disabled row, ellipsis,
 * filler, the clipped continuation row) carries an inert
 * `menupanel:<panel>.<line>` id, so a press on the box absorbs instead of
 * dismissing the menu — a desktop menu ignores a click on its own frame.
 *
 * {@see MenuCascade} puts a child flush against its parent's right border,
 * flips it to the left, or right-aligns it to the frame's edge, so today no
 * child lies strictly inside a parent line and no panel line is ever split
 * in two. The widest-run rule below is defensive, for a layout that would:
 * such a line keeps its real id on its WIDER run and the narrower one gets
 * an inert id, because the scanner refuses a duplicate id outright and the
 * caller answers that refusal by clearing the whole registry.
 *
 * A screen line a panel covers can also carry the frame's own zones under
 * it (a dock divider, a pane header, the window strip). The cells the panels
 * leave uncovered keep those zones, so a seam beside an open menu stays
 * grabbable; a zone a panel splits keeps its id on its wider uncovered piece.
 */
final class PanelZoneComposer
{
    /** Zone-id prefix of the inert cells of an open panel (box, rules, dead rows). */
    public const INERT_PREFIX = 'menupanel:';

    /**
     * Whether $zoneId is a cell of an open menu box or mode list: one of its
     * rows or its inert chrome. A gesture there belongs to the box, never to
     * the pane or transcript painted beneath it.
     */
    public static function ownsCell(?string $zoneId): bool
    {
        if ($zoneId === null) {
            return false;
        }
        foreach ([self::INERT_PREFIX, MenuBar::MENU_ITEM_ZONE_PREFIX, MenuCascade::MORE_PREFIX, MenuBar::PANE_TAB_ZONE_PREFIX, PermissionModeMenu::ROW_ZONE_PREFIX] as $prefix) {
            if (str_starts_with($zoneId, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<MenuPanel> $panels    paint order: later panels win a cell
     * @param int             $cols      frame width; cells past it were never painted
     * @param int             $frameRows frame height; a panel taller than the band
     *                                   below its top paints its last row as the
     *                                   `…` continuation, which answers to no row
     * @param array<int, string> $under the frame's own marked scratch lines by
     *                                   0-based screen line; on a line a panel
     *                                   covers, their zones keep the cells the
     *                                   panels leave
     *
     * @return array<int, string> marked scratch line by 0-based screen line,
     *                            ascending
     */
    public static function compose(array $panels, int $cols, int $frameRows, array $under = []): array
    {
        /** @var array<int, array<int, array{0: int, 1: int|string}>> $owners screen line => col => [panel, line], or [-1, under zone id] */
        $owners = [];
        /** @var array<int, array<int, ?string>> $zones panel => line => click id */
        $zones = [];

        foreach (array_values($panels) as $p => $panel) {
            $budget = $frameRows - $panel->row;
            if ($budget <= 0 || $panel->lines === []) {
                continue;
            }

            $clipped = count($panel->lines) > $budget;
            $painted = $clipped ? $budget : count($panel->lines);
            $from = max(1, $panel->col);
            $to = min($cols, $panel->col + $panel->width() - 1);

            for ($i = 0; $i < $painted; ++$i) {
                // The overlay spends a clipped panel's last row on the `…`
                // continuation, not on the row it would have shown.
                $zones[$p][$i] = $clipped && $i === $painted - 1 ? null : ($panel->zones[$i] ?? null);

                for ($c = $from; $c <= $to; ++$c) {
                    $owners[$panel->row + $i][$c] = [$p, $i];
                }
            }
        }

        foreach ($under as $row => $line) {
            if (!isset($owners[$row]) || $line === '') {
                continue;
            }
            try {
                $underZones = Scanner::new()->scan($line, $cols)->all();
            } catch (\Throwable) {
                continue;
            }
            foreach ($underZones as $zone) {
                for ($c = max(1, $zone->startCol); $c <= min($cols, $zone->endCol); ++$c) {
                    $owners[$row][$c] ??= [-1, $zone->id];
                }
            }
        }

        ksort($owners);

        /** @var array<int, list<array{from: int, to: int, panel: int, line: int|string}>> $runsByRow */
        $runsByRow = [];
        /** @var array<string, array{row: int, run: int, width: int}> $widest "panel.line" => its widest run */
        $widest = [];

        foreach ($owners as $row => $cells) {
            ksort($cells);
            $runs = [];
            foreach ($cells as $c => [$p, $i]) {
                $last = $runs === [] ? null : $runs[count($runs) - 1];
                if ($last !== null && $last['to'] === $c - 1 && $last['panel'] === $p && $last['line'] === $i) {
                    $runs[count($runs) - 1]['to'] = $c;
                    continue;
                }
                $runs[] = ['from' => $c, 'to' => $c, 'panel' => $p, 'line' => $i];
            }

            foreach ($runs as $k => $run) {
                $key = $run['panel'] < 0 ? 'u:' . $run['line'] : $run['panel'] . '.' . $run['line'];
                $width = $run['to'] - $run['from'] + 1;
                if (!isset($widest[$key]) || $width > $widest[$key]['width']) {
                    $widest[$key] = ['row' => $row, 'run' => $k, 'width' => $width];
                }
            }

            $runsByRow[$row] = $runs;
        }

        $out = [];
        foreach ($runsByRow as $row => $runs) {
            $line = '';
            $at = 1;
            foreach ($runs as $k => $run) {
                $width = $run['to'] - $run['from'] + 1;
                if ($run['panel'] < 0) {
                    // The frame's own zone: only its widest uncovered piece
                    // answers, the scanner refusing a repeated id.
                    $key = 'u:' . $run['line'];
                    $primary = $widest[$key]['row'] === $row && $widest[$key]['run'] === $k;
                    $line .= str_repeat(' ', $run['from'] - $at)
                        . ($primary ? Mark::zone((string) $run['line'], str_repeat(' ', $width)) : str_repeat(' ', $width));
                    $at = $run['to'] + 1;
                    continue;
                }

                $key = $run['panel'] . '.' . $run['line'];
                $inert = self::INERT_PREFIX . $key;
                $primary = $widest[$key]['row'] === $row && $widest[$key]['run'] === $k;
                $id = $primary ? ($zones[$run['panel']][$run['line']] ?? $inert) : $inert . '.' . $run['from'];

                $line .= str_repeat(' ', $run['from'] - $at)
                    . Mark::zone($id, str_repeat(' ', $width));
                $at = $run['to'] + 1;
            }

            $out[$row] = $line;
        }

        return $out;
    }
}
