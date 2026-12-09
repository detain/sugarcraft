<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: park the row cursor on the last row of the filtered/sorted view.
 *
 * One of the shared Table intents. The row count lives in the model, not the
 * message, so the map can emit this intent without knowing the table state;
 * {@see \SugarCraft\Table\Table::step()} resolves the index.
 *
 * Original SugarCraft work.
 */
final class RowLastMsg implements Msg
{
}
