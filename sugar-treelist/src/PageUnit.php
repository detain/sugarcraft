<?php

declare(strict_types=1);

namespace SugarCraft\TreeList;

/**
 * What one page of {@see Model::withCursorPageUp()}/
 * {@see Model::withCursorPageDown()} budgets: ITEMS or RENDERED ROWS.
 *
 * The upstream bubbles/list cursor pages by ITEMS — a page spans `height`
 * items however tall each item renders — and that stays the default
 * (sugar-treelist-011 keeps it as the BC floor). ROWS mode is the host-side
 * cure the sugar-treelist-031 note asked for: instead of every consumer
 * mapping rows back to items itself, the Model counts with its own row math
 * (the same per-item line layout lines() renders, multi-line and wrapped
 * items included) and lands the cursor on the item that fills `height` rows
 * per page.
 *
 * Case vocabulary follows {@see FilterState}: lowercase, unbacked.
 */
enum PageUnit
{
    /** A page spans `height` items, whatever rows each item renders (upstream default). */
    case items;

    /** A page spans `height` rendered rows, whichever items fill them. */
    case rows;
}
