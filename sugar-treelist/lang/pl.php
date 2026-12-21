<?php

/**
 * Polish translations for sugar-treelist.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'list.no_items'    => 'Brak elementów: lista jest pusta',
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
