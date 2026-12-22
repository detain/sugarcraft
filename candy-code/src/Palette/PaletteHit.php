<?php

declare(strict_types=1);

namespace SugarCraft\Code\Palette;

use SugarCraft\Fuzzy\MatchResult;

/**
 * One row {@see PaletteSearch} answered, with what to highlight in it.
 *
 * $label is always there and carries no indices when the query was found
 * somewhere else. $name is the row's `/name` column (the alias, when an alias
 * is what the query hit), null for a row without one: a picker choice, a row
 * with no slash spelling, and a prefill row, whose label already starts with
 * its name.
 */
final class PaletteHit
{
    public function __construct(
        public readonly PaletteEntry $entry,
        public readonly MatchResult $label,
        public readonly ?MatchResult $name = null,
    ) {
    }
}
