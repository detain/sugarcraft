<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Code\Tui\Components\AgentDashboardPane;
use SugarCraft\Code\Tui\Components\ContextPane;
use SugarCraft\Code\Tui\Components\FilesPane;
use SugarCraft\Code\Tui\Components\TasksPane;
use SugarCraft\Code\Tui\Components\TodoPane;
use SugarCraft\Code\Tui\Components\ToolsPane;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Constraints\Dock\DockLayout;
use SugarCraft\Constraints\Dock\Side;

/**
 * Leaves docked side panes with nothing to show off a narrow frame.
 *
 * On 80 columns an empty Files box took a quarter of the width from the chat
 * to say that it was empty. The dock itself, which is the user's saved
 * choice, is never changed: the pane is back with its first row of content,
 * on a wider terminal, or while it has the focus.
 *
 * Mirrors no upstream file: charmbracelet has no docked panes.
 */
final class EmptyPanes
{
    /** From this terminal width on every docked pane is shown, empty or not. */
    public const SHOW_ALL_COLS = 100;

    private function __construct()
    {
    }

    /** The app's dock without the panes that are not shown right now. */
    public static function visibleDock(App $a): DockLayout
    {
        $dock = $a->dock();
        if ($a->cols === null || $a->cols >= self::SHOW_ALL_COLS) {
            return $dock;
        }

        foreach ([Side::Left, Side::Right] as $side) {
            foreach ($dock->slots($side) as $slot) {
                $pane = Pane::tryFrom((string) $slot->paneId);
                if ($pane !== null && $pane !== $a->pane && !self::hasContent($a, $pane)) {
                    $dock = $dock->withSlotRemoved($slot->paneId);
                }
            }
        }

        return $dock;
    }

    /** Whether $pane has a row of its own to show, rather than a word that there is none. */
    private static function hasContent(App $a, Pane $pane): bool
    {
        return match ($pane) {
            Pane::Files => FilesPane::hasFiles($a),
            Pane::Tools => ToolsPane::hasCalls($a),
            Pane::Todo => !TodoPane::todos($a)->isEmpty(),
            Pane::Agents => AgentDashboardPane::entries($a) !== [],
            Pane::Context => ContextPane::heldCategories($a) !== null,
            Pane::Tasks => TasksPane::lines($a) !== [],
            Pane::Skills => $a->skillPickerOptions !== [] || $a->enabledSkills !== [] || $a->availableSkills->all() !== [],
            Pane::Sessions => ($a->deck?->count() ?? 0) > 0,
            // The Settings pane always lists settings, and a pane this rule
            // does not know is shown.
            default => true,
        };
    }
}
