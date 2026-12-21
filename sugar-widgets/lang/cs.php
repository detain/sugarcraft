<?php

/**
 * Czech translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'index karty mimo rozsah',
    'tabs.neg_width'              => 'šířka karet musí být >= 0',
    'tabs.neg_padding'            => 'odsazení popisku karty musí být >= 0',
    'tabs.zone_key_empty'         => 'klíč zóny záložky nesmí být prázdný',
    'tabs.close_glyph_empty'      => 'symbol zavření záložky nesmí být prázdný',
    'tabs.scroll_mark_empty'      => 'značka posunu karty nesmí být prázdná',
    'progress.width_nonneg'       => 'šířka pokroku musí být >= 0',
    'tree.dim_nonneg'             => 'šířka/výška stromu musí být >= 0',
    'help.width_nonneg'           => 'šířka nápovědy musí být >= 0',
    'stopwatch.interval_positive' => 'interval stopek musí být > 0',
    'timer.duration_nonneg'       => 'trvání timeru musí být >= 0',
    'timer.interval_positive'     => 'interval timeru musí být > 0',
    'paginator.arabic_format_invalid' => 'arabský formát musí obsahovat právě dva specifikátory %d (např. "%d/%d") a žádné jiné %',
    'progress.bad_percent_format' => 'formát procent musí být platný formát s jedním celým číslem',
    'progress.bad_value_format' => 'formát hodnoty musí být platný formát se dvěma celými čísly',
    'progress.rune_cell_width' => 'znaky panelu musí být přesně jeden zobrazovací řádek',
    'progress.color_func_type' => 'funkce barev musí vrátit hodnotu barvy',
    'progress.percent_scale' => 'chyba měřítka procent: withPercent({value}) je více než 1.0 — měřítko je 0..1, takže procento 0-100 jako {value} znamená withPercent({fraction}) (vydělte 100)',
    'tabs.next_tab' => 'další karta',
    'tabs.prev_tab' => 'předchozí karta',
    'tabs.jump_to' => 'přejít na kartu {index}',
    'tabs.close_tab' => 'zavřít kartu',
    'timer.paused_tag' => 'pozastaveno',
    'timer.timeout_tag' => 'čas vypršel',
    'timer.not_started_tag' => 'nezahájeno',
    'stopwatch.not_started_tag' => 'nezahájeno',
    'stopwatch.paused_tag' => 'pozastaveno',
    'key.bad_binding' => 'neplatná vazba klávesu {key}: použijte malý název klávesy (ctrl+c, shift+tab, pageup, f5) nebo jeden tisknutelný znak',
    'key.bad_binding_type' => 'klávesy vazby musí být řetězce, obdrženo {type}',
    'tree.use_branch_for_children' => 'pro uzel s dětmi použijte továrnu branch()',
    'button.pressed' => '{label} aktivováno',
    'rule.length_nonneg' => 'délka oddělovače musí být >= 0',
    'rule.bad_rune' => 'znak oddělovače musí zabírat právě jednu buňku',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'výška překryvu nápovědy musí být >= 1',
    'help_overlay.more_marker' => '… více …',
    'key_view.bad_columns' => 'sloupce zobrazení kláves musí být seznamem seznamů názvů akcí',
    'key_view.column_size_nonneg' => 'velikost sloupce zobrazení kláves musí být >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'potvrzovací slovo k napsání nesmí být prázdné',
    'confirm.affirmatives_empty' => 'sada potvrzovacích kláves musí obsahovat alespoň jednu neprázdnou klávesu',
    'confirm.affirmative_not_string' => 'potvrzovací klávesy musí být řetězce, přijato {type}',
    'confirm.affirmative_not_single_key' => 'potvrzovací klávesa „{key}“ je delší než jeden znak, takže jediný stisk jí nikdy neodpovídá',
    'confirm.affirmative_whitespace' => 'potvrzovací klávesy nesmí být bílé znaky: Mezerník, Enter a Tab nejsou znakové klávesy, takže je stisk klávesy nikdy nemůže odpovídat',
    'confirm.rejected_hint' => '„{typed}“ neodpovídá „{word}“',
];
