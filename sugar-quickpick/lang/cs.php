<?php

/**
 * Czech translations for sugar-quickpick.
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
    'showing_range' => '  ↕ zobrazeno {from}-{to} z {total}',
    'no_matches' => '  žádné shody',
    'no_items' => '  žádné položky',
    'anchor_hidden' => '  {count} skryto kvůli zvýraznění kotvy',
    'anchor_hidden_inline' => ' (+{count} skryto kvůli zvýraznění kotvy)',
    'window_too_short' => '  {count} skryto — okno je příliš nízké',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
