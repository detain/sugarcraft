<?php

/**
 * Italian translations for sugar-quickpick.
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
    'showing_range' => '  ↕ visualizzati {from}-{to} di {total}',
    'no_matches' => '  nessuna corrispondenza',
    'no_items' => '  nessun elemento',
    'anchor_hidden' => "  {count} nascosti dal bias dell'ancora",
    'anchor_hidden_inline' => " (+{count} nascosti dal bias dell'ancora)",
    'window_too_short' => '  {count} nascosti — finestra troppo corta',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
