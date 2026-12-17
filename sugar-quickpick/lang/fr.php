<?php

/**
 * French translations for sugar-quickpick.
 *
 * The glyph keys (filter_caret, filter_overflow) stay byte-identical to
 * the English catalogue on purpose: the frame arithmetic measures them
 * with Width::of(), so a locale that swaps a glyph for a wider one must
 * re-check the header clip before it may diverge. Leading two-space
 * indents are part of the catalogue — chrome rows pad from column 0.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'showing_range' => '  ↕ affiche {from}-{to} sur {total}',
    'no_matches' => '  aucune correspondance',
    'no_items' => '  aucun élément',
    'anchor_hidden' => "  {count} masqués par le biais d'ancre",
    'anchor_hidden_inline' => " (+{count} masqués par le biais d'ancre)",
    'window_too_short' => '  {count} masqués — fenêtre trop courte',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
