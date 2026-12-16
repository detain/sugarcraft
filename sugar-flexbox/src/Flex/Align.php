<?php

declare(strict_types=1);

namespace SugarCraft\Flexbox\Flex;

/**
 * Item alignment within a {@see FlexBox}.
 *
 * ONE value drives BOTH axes (measured truth) — main-axis placement of
 * leftover cells is {@see Justify}, a separate value, and rows are always
 * placed top-down. In row mode the case selects the box height (Stretch
 * fills the declared totalHeight, every other case takes the tallest item)
 * AND how each item's text sits inside its allocated cell (Start=left,
 * End=right, Center=middle, Stretch=left-fill). In column mode it selects
 * the width each item's lines render into (Stretch=full declared width,
 * every other case the item's measured width) plus the same horizontal
 * text placement. Content beyond the declared height is clamped, never
 * distributed.
 *
 * WARNING: {@see self::Center} places an item's text INSIDE its own
 * cell — it is not a center-against-the-container primitive. For
 * uniform-width items it renders byte-identical to {@see self::Start},
 * and a mis-set value never errors: a centering intent the layout
 * cannot express fails silently. Center a whole item with spacers or
 * padding instead.
 */
enum Align {
    case Start;
    case Center;
    case End;
    case Stretch;
}
