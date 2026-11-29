<?php

/**
 * Dutch translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'column.width_nonneg'         => 'Kolombreedte moet >= 0 zijn',
    'tabs.bad_index'              => 'tabindex valt buiten bereik',
    'tabs.neg_width'              => 'tabbreedte moet >= 0 zijn',
    'tabs.neg_padding'            => 'opvulling van tablabel moet >= 0 zijn',
    'tabs.zone_key_empty'         => 'de zonesleutel van het tabblad mag niet leeg zijn',
    'tabs.close_glyph_empty'      => 'het sluitsymbool van het tabblad mag niet leeg zijn',
    'tabs.scroll_mark_empty'      => 'scrollmarkering van tab mag niet leeg zijn',
    'table.dim_nonneg'            => 'tabel breedte/hoogte moet >= 0 zijn',
    'table.page_size_nonneg'      => 'paginagrootte moet >= 0 zijn',
    'table.set_columns_type'      => 'kolommen moeten kolom-instanties zijn',
    'table.sort_unknown_column'   => 'sorteerkolom niet gevonden: {column}',
    'progress.width_nonneg'       => 'voortgangsbreedte moet >= 0 zijn',
    'tree.dim_nonneg'             => 'boom breedte/hoogte moet >= 0 zijn',
    'help.width_nonneg'           => 'help-breedte moet >= 0 zijn',
    'stopwatch.interval_positive' => 'stopwatch-interval moet > 0 zijn',
    'timer.duration_nonneg'       => 'timer-duur moet >= 0 zijn',
    'timer.interval_positive'     => 'timer-interval moet > 0 zijn',
    'paginator.arabic_format_invalid' => 'Arabische notatie moet een geldige notatie met twee gehele getallen zijn',
    'progress.bad_percent_format' => 'percentage-notatie moet een geldige notatie met één geheel getal zijn',
    'progress.bad_value_format' => 'waarde-notatie moet een geldige notatie met twee gehele getallen zijn',
    'progress.rune_cell_width' => 'balktekens moeten exact één weergavecel breed zijn',
    'progress.color_func_type' => 'kleurfunctie moet een kleurwaarde teruggeven',
    'tabs.next_tab' => 'volgende tab',
    'tabs.prev_tab' => 'vorige tab',
    'tabs.jump_to' => 'tab {index}',
    'tabs.close_tab' => 'tab sluiten',
    'timer.paused_tag' => 'gepauzeerd',
    'timer.timeout_tag' => 'tijd verstreken',
    'stopwatch.not_started_tag' => 'niet gestart',
    'stopwatch.paused_tag' => 'gepauzeerd',
    'key.bad_binding' => 'ongeldige toetsenbinding {key}: gebruik een kleine sleutelnaam (ctrl+c, shift+tab, pageup, f5) of één afdrukbaar teken',
    'key.bad_binding_type' => 'bindingsleutels moeten tekenreeksen zijn, ontvangen: {key}',
    'tree.use_branch_for_children' => 'gebruik de factory branch() wanneer een knooppunt kinderen heeft',
    'button.pressed' => '{label} geactiveerd',
    'rule.length_nonneg' => 'lijnlengte moet >= 0 zijn',
    'rule.bad_rune' => 'lijnteken moet precies één cel innemen',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'de hoogte van de help-overlay moet >= 1 zijn',
    'key_view.bad_columns' => 'kolommen van de toetsweergave moeten een lijst van lijsten met actienamen zijn',
    'key_view.column_size_nonneg' => 'de kolomgrootte van de toetsweergave moet >= 0 zijn',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'het te typen bevestigingswoord mag niet leeg zijn',
    'confirm.affirmatives_empty' => 'de set bevestigingstoetsen moet ten minste één niet-lege toets bevatten',
    'confirm.affirmative_not_string' => 'bevestigingstoetsen moeten tekenreeksen zijn, kreeg {type}',
    'confirm.affirmative_not_single_key' => 'bevestigingstoets "{key}" is langer dan één teken, dus één toetsaanslag kan er nooit mee overeenkomen',
    'confirm.affirmative_whitespace' => 'bevestigingstoetsen mogen geen witruimte zijn: Spatie, Enter en Tab zijn geen tekentoetsen, dus een toetsaanslag kan er nooit mee overeenkomen',
];
