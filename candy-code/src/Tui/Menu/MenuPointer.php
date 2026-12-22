<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Menu;

use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\Renderer;

/**
 * What pointer motion does while a menu-bar menu is open.
 *
 * Over a dropdown row it lights the row (a submenu row previews its
 * submenu); over the `…` of a list longer than the screen it lights the next
 * row behind it, which scrolls the list; over another TITLE it switches the open dropdown to that menu,
 * the way sliding along a desktop menu bar does; anywhere else it does
 * nothing. The open menu owns all motion either way, so the caller swallows
 * the message.
 *
 * The answer is whether the menu moved. Under all-motion reporting every
 * cell the pointer crosses is a message, and most of them land on the row
 * that is already lit: those must cost no frame, so the caller marks them
 * inert when this returns false.
 */
final class MenuPointer
{
    private function __construct()
    {
    }

    /**
     * Apply one motion over the chrome zone $zoneId (null: no zone).
     *
     * @return bool whether the open menu's cursor, preview or title changed
     */
    public static function motion(?string $zoneId): bool
    {
        if ($zoneId === null || MenuBar::activeMenu() < 1) {
            return false;
        }

        $before = [MenuBar::path(), MenuBar::previewing()];

        $titles = MenuBar::MENU_TITLE_ZONE_PREFIX;
        if (str_starts_with($zoneId, $titles)) {
            $suffix = substr($zoneId, strlen($titles));
            // A title the bar no longer paints (a stale map) is not a menu
            // to open.
            if (preg_match('/\A[1-9]\d*\z/', $suffix) === 1 && (int) $suffix <= \count(MenuBar::tree()->menus)) {
                // activateMenu, not openMenu: openMenu toggles, and sliding
                // back over the open title must not close it.
                MenuBar::activateMenu((int) $suffix);
            }
        } elseif (str_starts_with($zoneId, MenuBar::MENU_ITEM_ZONE_PREFIX)
            || str_starts_with($zoneId, MenuBar::PANE_TAB_ZONE_PREFIX)
            || str_starts_with($zoneId, MenuCascade::MORE_PREFIX)
        ) {
            MenuBar::hover($zoneId);
        }

        return [MenuBar::path(), MenuBar::previewing()] !== $before;
    }

    /**
     * Scroll the menu panel that owns the cell of zone $zoneId by one row, as
     * pointing at its `…` does; nothing where no row is hidden that way.
     *
     * @param int $notch above 0 for down
     */
    public static function wheel(string $zoneId, int $notch): void
    {
        [$prefix, $rest] = explode(':', $zoneId, 2) + [1 => ''];
        // A panel's level is its place in the paint order.
        $level = match ($prefix . ':') {
            PanelZoneComposer::INERT_PREFIX => (int) $rest,
            MenuBar::PANE_TAB_ZONE_PREFIX => \count(MenuBar::tree()->pathOf('pane:' . $rest) ?? []) - 2,
            default => substr_count($rest, '.'),
        };
        foreach (array_keys(Renderer::chromeScanner()->idsStartingWith(MenuCascade::MORE_PREFIX . ($notch > 0 ? 'down:' : 'up:'))) as $more) {
            if (substr_count($more, '.') === $level) {
                self::motion($more);

                return;
            }
        }
    }
}
