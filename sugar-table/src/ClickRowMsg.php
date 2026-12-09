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
 * cannot know its own screen origin — so a host outside the zone machinery
 * hit-tests the click against its own layout and sends this intent. A host
 * using sugar-mouse zones attaches a Manager via
 * {@see \SugarCraft\Table\Table::withZoneManager()} instead: the table
 * stamps its row regions in view(), and a MsgZoneInBounds click resolved by
 * {@see \SugarCraft\Table\Table::step()} lands on THIS intent — direct
 * host-origin sends remain the supported fallback. The Table answers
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
