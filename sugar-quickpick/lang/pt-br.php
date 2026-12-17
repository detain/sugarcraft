<?php

/**
 * Brazilian Portuguese translations for sugar-quickpick.
 *
 * The glyph keys (filter_caret, filter_overflow) stay byte-identical to
 * the English catalogue on purpose: the frame arithmetic measures them
 * with Width::of(), so a locale that swaps a glyph for a wider one must
 * re-check the header clip before it may diverge. Leading two-space
 * indents are part of the catalogue — chrome rows pad from column 0.
 *
 * Wording diverges from lang/pt.php deliberately ("exibindo"/"viés" are
 * the Brazilian shapes), which is the house bar for shipping a regional
 * file alongside its base language.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'showing_range' => '  ↕ exibindo {from}-{to} de {total}',
    'no_matches' => '  nenhuma correspondência',
    'no_items' => '  nenhum item',
    'anchor_hidden' => '  {count} ocultos pelo viés da âncora',
    'anchor_hidden_inline' => ' (+{count} ocultos pelo viés da âncora)',
    'window_too_short' => '  {count} ocultos — janela curta demais',
    'filter_overflow' => '▏⋯',
    'filter_caret' => '▏',
];
