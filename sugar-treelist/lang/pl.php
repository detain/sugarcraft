<?php

/**
 * Polish translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'list.no_items'    => 'Brak elementów: lista jest pusta',
    // Filtered-to-zero prose (sugar-treelist-018): a list narrowed to
    // nothing by an active filter says the filter found nothing — the
    // _query variant echoes the fuzzy query the model knows; a hand-wired
    // predicate has none, so the plain sentence is the fallback. The
    // no_items sentence stays reserved for a truly-empty dataset.
    'list.no_matches' => 'Brak elementów pasujących do bieżącego filtra.',
    'list.no_matches_query' => 'Brak elementów pasujących do zapytania „{query}”.',
    'list.zero_viewport' => 'Nie można wyświetlić przy zerowej szerokości lub wysokości okna widoku',
    // Byte-cap marker: an item value over Model::MAX_ITEM_RENDER_BYTES
    // renders its first window plus this loud row (sugar-treelist-004).
    'list.render_truncated' => '… (pozycja skrócona)',
    'list.no_content_width' => 'Marginesy wierszy zajmują cały widok, więc lista nie może być wyświetlona.',
    // Neutral frame copy for a failed render (sugar-treelist-001): what the
    // prose frame says when an exception escaping a host callable is the
    // reason there is no content. The exception's own text is developer-
    // facing and never reaches the screen, so this sentence is the only
    // error prose a frame may carry for a foreign failure.
    'list.render_failed' => 'Nie można wyświetlić listy.',
];
