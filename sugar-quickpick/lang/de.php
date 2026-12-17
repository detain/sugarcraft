<?php

/**
 * German translations for sugar-quickpick.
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
    'showing_range' => '  ↕ Zeige {from}-{to} von {total}',
    'no_matches' => '  keine Treffer',
    'no_items' => '  keine Einträge',
    'anchor_hidden' => '  {count} durch Anker-Bias ausgeblendet',
    'anchor_hidden_inline' => ' (+{count} durch Anker-Bias ausgeblendet)',
    'window_too_short' => '  {count} ausgeblendet — Fenster zu kurz',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
