<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: park the row cursor on the first row of the filtered/sorted view.
 *
 * One of the shared Table intents; answered by
 * {@see \SugarCraft\Table\Table::withSelectedIndex()} with index 0.
 *
 * Original SugarCraft work.
 */
final class RowFirstMsg implements Msg
{
}
