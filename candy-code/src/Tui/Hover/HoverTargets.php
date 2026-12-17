<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Hover;

use SugarCraft\Code\Chat;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Menu\PanelZoneComposer;
use SugarCraft\Code\Tui\Menu\PermissionModeMenu;
use SugarCraft\Code\Tui\Renderer as TuiRenderer;
use SugarCraft\Code\Tui\ScreenReaderMode;
use SugarCraft\Core\MouseMode;

/**
 * Which clickables light up under the pointer, and whether hover runs at all.
 *
 * Every click zone the last frame recorded is a candidate — the shell
 * chrome's (menu titles, pane headers, the window strip, side rows, …) and
 * the hosted chat's (tool rows, session tabs, the context meter, …) — except
 * the ones whose feedback is something else:
 *
 *  - the drag seams (`divider:`, `splitdiv:`, `stackdiv:`): a resize handle
 *    is a different affordance from a button;
 *  - the open menu's rows and box (`menuitem:`, `panetab:`, `menupanel:`)
 *    and the permission-mode list's rows: their cursor highlight already IS
 *    their hover.
 */
final class HoverTargets
{
    /** @var list<string> */
    private const EXCLUDED_PREFIXES = [
        Renderer::DIVIDER_ZONE_PREFIX,
        Renderer::STACK_DIVIDER_ZONE_PREFIX,
        TuiRenderer::SPLIT_DIVIDER_ZONE_PREFIX,
        MenuBar::MENU_ITEM_ZONE_PREFIX,
        MenuBar::PANE_TAB_ZONE_PREFIX,
        PanelZoneComposer::INERT_PREFIX,
        PermissionModeMenu::ROW_ZONE_PREFIX,
    ];

    private function __construct()
    {
    }

    /**
     * Whether hover feedback is on: the `mouseHover` setting, with the
     * mouse on and clicks live (with clicks off no zone resolves, so the
     * motion reports it would cost buy nothing), and the screen-reader
     * presentation off.
     */
    public static function enabled(): bool
    {
        return UiSettings::bool('mouseHover')
            && Chat::mouseMode() !== MouseMode::Off
            && Chat::mouseClicksEnabled()
            && !ScreenReaderMode::enabled();
    }

    public static function hoverable(string $id): bool
    {
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($id, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The hoverable under the frame cell ($x, $y), boxed in frame cells, or
     * null. The chrome answers first — it is painted over the chat — and a
     * chat zone is moved out of the chat's sub-frame by the zone origin.
     */
    public static function at(int $x, int $y): ?HoverTarget
    {
        $chrome = TuiRenderer::chromeZoneAt($x, $y);
        if ($chrome !== null) {
            return self::hoverable($chrome->id)
                ? HoverTarget::new($chrome->id, $chrome->startCol, $chrome->endCol, $chrome->startRow, $chrome->endRow)
                : null;
        }

        $zone = Chat::zoneAt($x, $y);
        if ($zone === null || !self::hoverable($zone->id)) {
            return null;
        }

        [$col, $row] = Renderer::zoneOrigin();

        return HoverTarget::new(
            $zone->id,
            $zone->startCol + $col,
            $zone->endCol + $col,
            $zone->startRow + $row,
            $zone->endRow + $row,
        );
    }
}
