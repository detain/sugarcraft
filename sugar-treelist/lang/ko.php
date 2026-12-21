<?php

/**
 * Korean translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'list.no_items'    => '항목 없음: 목록이 비어 있습니다',
    // Filtered-to-zero prose (sugar-treelist-018): a list narrowed to
    // nothing by an active filter says the filter found nothing — the
    // _query variant echoes the fuzzy query the model knows; a hand-wired
    // predicate has none, so the plain sentence is the fallback. The
    // no_items sentence stays reserved for a truly-empty dataset.
    'list.no_matches' => '현재 필터와 일치하는 항목이 없습니다.',
    'list.no_matches_query' => '"{query}"와 일치하는 항목이 없습니다.',
    'list.zero_viewport' => '뷰포트 너비 또는 높이가 0이어서 표시할 수 없음',
    // Byte-cap marker: an item value over Model::MAX_ITEM_RENDER_BYTES
    // renders its first window plus this loud row (sugar-treelist-004).
    'list.render_truncated' => '… (항목 잘림)',
    'list.no_content_width' => '여백이 뷰포트 전체를 차지하여 목록을 표시할 수 없습니다.',
    // Neutral frame copy for a failed render (sugar-treelist-001): what the
    // prose frame says when an exception escaping a host callable is the
    // reason there is no content. The exception's own text is developer-
    // facing and never reaches the screen, so this sentence is the only
    // error prose a frame may carry for a foreign failure.
    'list.render_failed' => '목록을 그리지 못했습니다.',
];
