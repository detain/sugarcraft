<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: a row was clicked.
 *
 * One of the shared Table intents, and the click sibling of the wheel path.
 * Raw mouse bytes arrive as terminal-absolute coordinates (SGR 1006, 1-based;
 * see {@see \SugarCraft\Core\Msg\MouseMsg}) and a table embedded in a pane
 * cannot know its own screen origin — so the HOST hit-tests the click (zone
 * id, or the row count of its layout) and sends this intent. The Table answers
 * by parking the cursor on the clicked view row via
 * {@see \SugarCraft\Table\Table::withSelectedIndex()}; an index outside the
 * filtered/sorted view clamps exactly like the imperative call.
 *
 * Original SugarCraft work.
 */
final class ClickRowMsg implements Msg
{
    public function __construct(public readonly int $viewIndex)
    {
    }
}
