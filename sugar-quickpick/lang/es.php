<?php

/**
 * Spanish translations for sugar-quickpick.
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
    'showing_range' => '  ↕ mostrando {from}-{to} de {total}',
    'no_matches' => '  sin coincidencias',
    'no_items' => '  sin elementos',
    'anchor_hidden' => '  {count} ocultos por el sesgo del ancla',
    'anchor_hidden_inline' => ' (+{count} ocultos por el sesgo del ancla)',
    'window_too_short' => '  {count} ocultos — ventana demasiado corta',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
