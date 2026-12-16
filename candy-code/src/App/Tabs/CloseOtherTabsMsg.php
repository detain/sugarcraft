<?php

declare(strict_types=1);

namespace SugarCraft\Code\App\Tabs;

use SugarCraft\Code\App\Msg;

/**
 * Ask the App to close every tab of the session deck except the foreground
 * one — the palette's "Close other tabs". A tab whose turn is still running
 * is kept, so the bulk close never stops work without the per-tab
 * two-press confirmation a busy tab's own close asks for.
 */
final class CloseOtherTabsMsg implements Msg
{
}
