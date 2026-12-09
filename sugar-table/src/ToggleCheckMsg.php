<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: flip the checkbox on one row.
 *
 * One of the shared Table intents; answered by
 * {@see \SugarCraft\Table\Table::toggleChecked()}. $viewIndex addresses the
 * PAGE-GLOBAL filtered/sorted view; null means the cursor row — the space bar
 * path. An explicit index outside the view throws the same
 * OutOfBoundsException the imperative call does.
 *
 * Original SugarCraft work.
 */
final class ToggleCheckMsg implements Msg
{
    public function __construct(public readonly ?int $viewIndex = null)
    {
    }
}
