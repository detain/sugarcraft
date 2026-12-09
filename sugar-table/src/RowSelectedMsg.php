<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Announcement: the cursor moved to a different row.
 *
 * Emitted through the Model Cmd channel — {@see \SugarCraft\Core\Cmd::send()}
 * wrapping this message — whenever a consumed {@see \SugarCraft\Table\Table::step()}
 * transition lands the selection on a new index. The index is in the
 * page-global filtered+sorted view domain (the same number
 * {@see \SugarCraft\Table\Table::selectedIndex()} reports and ClickRowMsg
 * addresses), so the host can read the row straight back with
 * {@see \SugarCraft\Table\Table::selectedRow()} on the returned table.
 *
 * The message announces movement, not presence: a dispatch that leaves the
 * index alone (a clamped edge, a check toggle, a scroll) emits nothing, and
 * the first render's default selection was never announced because nothing
 * changed.
 *
 * Original SugarCraft work.
 */
final class RowSelectedMsg implements Msg
{
    public function __construct(public readonly int $selectedIndex)
    {
    }
}
