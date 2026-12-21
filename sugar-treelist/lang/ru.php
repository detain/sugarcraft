<?php

/**
 * Russian translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'list.no_items'    => 'Нет элементов: список пуст',
    // Filtered-to-zero prose (sugar-treelist-018): a list narrowed to
    // nothing by an active filter says the filter found nothing — the
    // _query variant echoes the fuzzy query the model knows; a hand-wired
    // predicate has none, so the plain sentence is the fallback. The
    // no_items sentence stays reserved for a truly-empty dataset.
    'list.no_matches' => 'Нет элементов, соответствующих текущему фильтру.',
    'list.no_matches_query' => 'Нет элементов, соответствующих запросу «{query}».',
    'list.zero_viewport' => 'Невозможно отобразить при нулевой ширине или высоте области просмотра',
    // Byte-cap marker: an item value over Model::MAX_ITEM_RENDER_BYTES
    // renders its first window plus this loud row (sugar-treelist-004).
    'list.render_truncated' => '… (запись усечена)',
    'list.no_content_width' => 'Поля строк занимают весь вьюпорт, поэтому список не может быть отображён.',
    // Neutral frame copy for a failed render (sugar-treelist-001): what the
    // prose frame says when an exception escaping a host callable is the
    // reason there is no content. The exception's own text is developer-
    // facing and never reaches the screen, so this sentence is the only
    // error prose a frame may carry for a foreign failure.
    'list.render_failed' => 'Не удалось отобразить список.',
];
