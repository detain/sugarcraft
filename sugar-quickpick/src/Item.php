<?php

declare(strict_types=1);

namespace SugarCraft\QuickPick;

/**
 * Contract for items displayed in the QuickPick filter list.
 *
 * Mirrors Genekkion/theHermit `list.Item` (item.go) — whose single `Title()`
 * member maps to `value()` here; `number()` is package-local, added because
 * the ordinals are part of this lib's display contract (hosts persist the
 * selected values through sugar-readline's FileHistory since the P2-10
 * merge; the ordinals themselves are display-only, not archive keys).
 *
 * Allows the QuickPick to work with structured items rather than raw strings,
 * enabling numbered items, rich item types, and host-side replay of past
 * selections.
 */
interface Item
{
    /**
     * Returns the ordinal number of this item (1-based for display).
     */
    public function number(): int;

    /**
     * Returns the display text of this item.
     */
    public function value(): string;
}
