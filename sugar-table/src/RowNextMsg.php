<?php

declare(strict_types=1);

namespace SugarCraft\Table;

use SugarCraft\Core\Msg;

/**
 * Intent: move the row cursor one row down.
 *
 * One of the shared Table intents: keys, mouse hits and host code all land
 * on the same message, and {@see \SugarCraft\Table\Table::step()} answers it
 * in exactly one place (by {@see \SugarCraft\Table\Table::selectNext()}).
 *
 * Original SugarCraft work — the intent surface is the shape the TEA update
 * path needs; upstream bubble-table has no message layer to mirror.
 */
final class RowNextMsg implements Msg
{
}
