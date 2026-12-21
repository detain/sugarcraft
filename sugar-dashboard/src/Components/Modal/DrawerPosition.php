<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Modal;

/**
 * The four edges a {@see Drawer} can dock to.
 *
 * Finding sugar-dashboard-123 (D-8): the position was a bare stringly knob —
 * an unknown value ('rigt') matched none of render()'s branches and the
 * drawer failed OPEN, silently taking over the full allocation. The
 * vocabulary is closed, so the enum models it and the boundary refuses
 * anything outside the four cases (D-147 accept-both via EnumCoerce).
 */
enum DrawerPosition: string
{
    case Left = 'left';
    case Right = 'right';
    case Top = 'top';
    case Bottom = 'bottom';
}
