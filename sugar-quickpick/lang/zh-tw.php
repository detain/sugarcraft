<?php

/**
 * Traditional Chinese translations for sugar-quickpick.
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
    'showing_range' => '  ↕ 顯示 {from}-{to}，共 {total}',
    'no_matches' => '  無匹配項',
    'no_items' => '  無項目',
    'anchor_hidden' => '  錨點偏好隱藏了 {count} 項',
    'anchor_hidden_inline' => ' (+錨點偏好隱藏了 {count} 項)',
    'window_too_short' => '  {count} 項隱藏 — 視窗太短',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
