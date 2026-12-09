<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: move the row cursor one row up.
 *
 * One of the shared Table intents; answered by
 * {@see \SugarCraft\Table\Table::selectPrevious()}.
 *
 * Original SugarCraft work.
 */
final class RowPrevMsg implements Msg
{
}
