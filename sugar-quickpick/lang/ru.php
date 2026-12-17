<?php

/**
 * Russian translations for sugar-quickpick.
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
    'showing_range' => '  ↕ показано {from}-{to} из {total}',
    'no_matches' => '  нет совпадений',
    'no_items' => '  нет элементов',
    'anchor_hidden' => '  {count} скрыто из-за смещения якоря',
    'anchor_hidden_inline' => ' (+{count} скрыто из-за смещения якоря)',
    'window_too_short' => '  {count} скрыто — окно слишком короткое',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
