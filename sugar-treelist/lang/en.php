<?php

/**
 * English (default) translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Human-facing refusal prose (surfaced through RuntimeException messages and
    // the sanitized error frame). The former 'NoItems:' Go-sentinel prefix was
    // retired 2026-11-03 — users get a sentence, not an error-variable name.
    'list.no_items'    => 'The list has no items to display.',
    // Filtered-to-zero prose (sugar-treelist-018): a list narrowed to
    // nothing by an active filter says the filter found nothing — the
    // _query variant echoes the fuzzy query the model knows; a hand-wired
    // predicate has none, so the plain sentence is the fallback. The
    // no_items sentence stays reserved for a truly-empty dataset.
    'list.no_matches' => 'No items match the current filter.',
    'list.no_matches_query' => 'No items match “{query}”.',
    'list.zero_viewport' => 'The viewport has zero width or height, so the list cannot be displayed.',
    // Byte-cap marker: an item value over Model::MAX_ITEM_RENDER_BYTES
    // renders its first window plus this loud row (sugar-treelist-004).
    'list.render_truncated' => '… (item truncated)',
    'list.no_content_width' => 'The line gutters consume the whole viewport, so the list cannot be displayed.',
    // Neutral frame copy for a failed render (sugar-treelist-001): what the
    // prose frame says when an exception escaping a host callable is the
    // reason there is no content. The exception's own text is developer-
    // facing and never reaches the screen, so this sentence is the only
    // error prose a frame may carry for a foreign failure.
    'list.render_failed' => 'The list could not be rendered.',
];
