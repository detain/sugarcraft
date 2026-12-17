<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: sort by a column, toggling the direction when it is already the
 * sole primary sort.
 *
 * One of the shared Table intents; answered by
 * {@see \SugarCraft\Table\Table::toggleSort()}, the imperative spelling of
 * the header-click flip, so the existing comparators (SortType
 * auto/text/natural, any custom sort func) are the engine — the intent adds
 * no new ordering logic.
 * An unknown column key throws the same InvalidArgumentException the
 * imperative call throws.
 *
 * Original SugarCraft work.
 */
final class SortColumnMsg implements Msg
{
    public function __construct(public readonly string $columnKey)
    {
    }
}
