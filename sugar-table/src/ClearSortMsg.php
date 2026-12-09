<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: drop every active sort, restoring natural row order.
 *
 * One of the shared Table intents; answered by
 * {@see \SugarCraft\Table\Table::clearSort()}.
 *
 * Original SugarCraft work.
 */
final class ClearSortMsg implements Msg
{
}
