<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Menu;

/**
 * What a {@see MenuItem} row is to a {@see Menu}. Every row built by
 * {@see MenuItem::new()} is an {@see MenuItemKind::Item}, so a tree that never
 * names a kind behaves exactly as it did before kinds existed.
 *
 * Original SugarCraft work: charmbracelet/bubbles has no menu component,
 * so there is no upstream Mirrors citation.
 */
enum MenuItemKind
{
    /** A leaf that is chosen, or a branch that opens a cascade. */
    case Item;

    /**
     * A visual divider. It is drawn as a rule, and is never opened or chosen;
     * the separator-skip mode of {@see MenuOptions} also keeps the cursor
     * off it.
     */
    case Separator;

    /**
     * A leaf carrying a checked flag, drawn with a check column. Under the
     * toggle-row mode of {@see MenuOptions} choosing it flips the flag and
     * leaves the menu open.
     */
    case Toggle;
}
