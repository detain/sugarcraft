<?php

/**
 * Dutch translations for sugar-quickpick.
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
    'showing_range' => '  ↕ toont {from}-{to} van {total}',
    'no_matches' => '  geen overeenkomsten',
    'no_items' => '  geen items',
    'anchor_hidden' => '  {count} verborgen door anker-voorkeur',
    'anchor_hidden_inline' => ' (+{count} verborgen door anker-voorkeur)',
    'window_too_short' => '  {count} verborgen — venster te kort',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
