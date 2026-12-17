<?php

/**
 * Turkish translations for sugar-quickpick.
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
    'showing_range' => '  ↕ {from}-{to} / {total} gösteriliyor',
    'no_matches' => '  eşleşme yok',
    'no_items' => '  öğe yok',
    'anchor_hidden' => '  çapa eğilimi nedeniyle {count} gizli',
    'anchor_hidden_inline' => ' (+çapa eğilimi nedeniyle {count} gizli)',
    'window_too_short' => '  {count} gizli — pencere çok kısa',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
