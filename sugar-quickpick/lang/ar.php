<?php

/**
 * Arabic translations for sugar-quickpick.
 *
 * The glyph keys (filter_caret, filter_overflow) stay byte-identical to
 * the English catalogue on purpose: the frame arithmetic measures them
 * with Width::of(), so a locale that swaps a glyph for a wider one must
 * re-check the header clip before it may diverge. Leading two-space
 * indents are part of the catalogue — chrome rows pad from column 0.
 *
 * Arabic is right-to-left: the chrome rows carry logical-order text and
 * rely on the terminal's bidi rendering. No RTL mirroring is attempted in
 * the catalogue itself — same decision the other libs' ar files ship.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'showing_range' => '  ↕ عرض {from}-{to} من {total}',
    'no_matches' => '  لا نتائج مطابقة',
    'no_items' => '  لا عناصر',
    'anchor_hidden' => '  {count} مخفية بسبب تحيز التثبيت',
    'anchor_hidden_inline' => ' (+{count} مخفية بسبب تحيز التثبيت)',
    'window_too_short' => '  {count} مخفي — النافذة قصيرة جدًا',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
