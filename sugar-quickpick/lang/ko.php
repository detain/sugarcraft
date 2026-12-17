<?php

/**
 * Korean translations for sugar-quickpick.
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
    'showing_range' => '  ↕ {from}-{to}개 표시 (전체 {total}개)',
    'no_matches' => '  일치 없음',
    'no_items' => '  항목 없음',
    'anchor_hidden' => '  앵커 편향으로 {count}개 숨김',
    'anchor_hidden_inline' => ' (+앵커 편향으로 {count}개 숨김)',
    'window_too_short' => '  {count}개 숨김 — 창이 너무 짧음',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
