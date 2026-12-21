<?php

/**
 * Japanese translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'list.no_items'    => '項目なし：リストは空です',
    // Filtered-to-zero prose (sugar-treelist-018): a list narrowed to
    // nothing by an active filter says the filter found nothing — the
    // _query variant echoes the fuzzy query the model knows; a hand-wired
    // predicate has none, so the plain sentence is the fallback. The
    // no_items sentence stays reserved for a truly-empty dataset.
    'list.no_matches' => '現在のフィルターに一致する項目はありません。',
    'list.no_matches_query' => '「{query}」に一致する項目はありません。',
    'list.zero_viewport' => 'ビューポートの幅または高さがゼロのため表示できません',
    // Byte-cap marker: an item value over Model::MAX_ITEM_RENDER_BYTES
    // renders its first window plus this loud row (sugar-treelist-004).
    'list.render_truncated' => '…（項目を切り詰めました）',
    'list.no_content_width' => 'ガッターがビューポート全体を占有しているため、リストを表示できません。',
    // Neutral frame copy for a failed render (sugar-treelist-001): what the
    // prose frame says when an exception escaping a host callable is the
    // reason there is no content. The exception's own text is developer-
    // facing and never reaches the screen, so this sentence is the only
    // error prose a frame may carry for a foreign failure.
    'list.render_failed' => 'リストを描画できませんでした。',
];
