<?php

/**
 * Japanese translations for sugar-quickpick.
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
    'showing_range' => '  ↕ {from}-{to} 件を表示（全 {total} 件）',
    'no_matches' => '  マッチなし',
    'no_items' => '  項目なし',
    'anchor_hidden' => '  アンカーバイアスにより {count} 件非表示',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
