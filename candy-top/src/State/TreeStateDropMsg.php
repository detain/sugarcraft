<?php

declare(strict_types=1);

namespace SugarCraft\Top\State;

use SugarCraft\Core\Msg;

/**
 * A tree choice was dropped: `proc_tree_persist_state` is off, so the
 * collapse/expand applies visually but is never remembered. The load side
 * reads the state file unconditionally while the write side stays silent
 * (candy-top-016), and that asymmetry was invisible; this marker lets the
 * App surface one warning per wiring ({@see \SugarCraft\Top\Panel\ProcPanel::treeKey()}),
 * not one per write-skipped tick.
 */
final class TreeStateDropMsg implements Msg
{
}
