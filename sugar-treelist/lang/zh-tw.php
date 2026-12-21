<?php

/**
 * Traditional Chinese translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'list.no_items'    => '清單沒有可顯示的項目。',
    // Filtered-to-zero prose (sugar-treelist-018): a list narrowed to
    // nothing by an active filter says the filter found nothing — the
    // _query variant echoes the fuzzy query the model knows; a hand-wired
    // predicate has none, so the plain sentence is the fallback. The
    // no_items sentence stays reserved for a truly-empty dataset.
    'list.no_matches' => '沒有項目符合目前篩選條件。',
    'list.no_matches_query' => '沒有項目符合「{query}」。',
    'list.zero_viewport' => '視窗的寬度或高度為零，因此無法顯示清單。',
    // Byte-cap marker: an item value over Model::MAX_ITEM_RENDER_BYTES
    // renders its first window plus this loud row (sugar-treelist-004).
    'list.render_truncated' => '…（條目已截斷）',
    'list.no_content_width' => '行邊欄佔用了整個視窗，因此無法顯示清單。',
    // Neutral frame copy for a failed render (sugar-treelist-001): what the
    // prose frame says when an exception escaping a host callable is the
    // reason there is no content. The exception's own text is developer-
    // facing and never reaches the screen, so this sentence is the only
    // error prose a frame may carry for a foreign failure.
    'list.render_failed' => '無法渲染清單。',
];
