<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: pan the columns horizontally.
 *
 * One of the shared Table intents. $delta counts column steps: positive pans
 * right (toward later columns, {@see \SugarCraft\Table\Table::scrollRight()}),
 * negative pans left ({@see \SugarCraft\Table\Table::scrollLeft()}), and each
 * step re-clamps against the live frame width, so a large delta simply ends
 * at the far side.
 *
 * Original SugarCraft work.
 */
final class ScrollColumnMsg implements Msg
{
    public function __construct(public readonly int $delta = 1)
    {
    }
}
