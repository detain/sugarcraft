<?php

/**
 * German translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'Tabellenindex außerhalb des Bereichs',
    'tabs.neg_width'              => 'Tabs-Breite muss >= 0 sein',
    'tabs.neg_padding'            => 'Innenabstand der Tab-Beschriftung muss >= 0 sein',
    'tabs.zone_key_empty'         => 'Zonenschlüssel des Tabs darf nicht leer sein',
    'tabs.close_glyph_empty'      => 'Schließen-Symbol des Tabs darf nicht leer sein',
    'tabs.scroll_mark_empty'      => 'Scroll-Markierung des Tabs darf nicht leer sein',
    'progress.width_nonneg'       => 'Fortschrittsbreite muss >= 0 sein',
    'tree.dim_nonneg'             => 'Tree-Breite/-Höhe muss >= 0 sein',
    'help.width_nonneg'           => 'Hilfebreite muss >= 0 sein',
    'stopwatch.interval_positive' => 'Stoppuhr-Intervall muss > 0 sein',
    'timer.duration_nonneg'       => 'Timer-Dauer muss >= 0 sein',
    'timer.interval_positive'     => 'Timer-Intervall muss > 0 sein',
    'paginator.arabic_format_invalid' => 'Arabisches Format muss genau zwei %d-Platzhalter enthalten (z. B. "%d/%d") und keine anderen %-Angaben',
    'progress.bad_percent_format' => 'Prozentformat muss ein gültiges Format mit einer Ganzzahl sein',
    'progress.bad_value_format' => 'Wertformat muss ein gültiges Format mit zwei Ganzzahlen sein',
    'progress.rune_cell_width' => 'Balken-Zeichen müssen genau eine Anzeigenzelle breit sein',
    'progress.color_func_type' => 'Farbfunktion muss einen Farb-Wert zurückgeben',
    'progress.percent_scale' => 'Prozentskalenfehler: withPercent({value}) liegt über 1.0 — die Skala ist 0..1, ein 0-100-Prozentwert wie {value} bedeutet also withPercent({fraction}) (durch 100 teilen)',
    'tabs.next_tab' => 'nächster Tab',
    'tabs.prev_tab' => 'vorheriger Tab',
    'tabs.jump_to' => 'zu Tab {index} springen',
    'tabs.close_tab' => 'Tab schließen',
    'timer.paused_tag' => 'pausiert',
    'timer.timeout_tag' => 'Zeit abgelaufen',
    'timer.not_started_tag' => 'nicht gestartet',
    'stopwatch.not_started_tag' => 'nicht gestartet',
    'stopwatch.paused_tag' => 'pausiert',
    'key.bad_binding' => 'ungültige Tastenbelegung {key}: bitte kleinen Schlüsselnamen verwenden (ctrl+c, shift+tab, pageup, f5) oder ein druckbares Zeichen',
    'key.bad_binding_type' => 'Tastenbelegungen müssen Zeichenketten sein, erhalten: {type}',
    'tree.use_branch_for_children' => 'für einen Knoten mit Kindknoten die Factory branch() verwenden',
    'button.pressed' => '{label} ausgelöst',
    'rule.length_nonneg' => 'Trennlinienlänge muss >= 0 sein',
    'rule.bad_rune' => 'Trennlinien-Zeichen muss genau eine Zelle belegen',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'die Höhe des Hilfe-Overlays muss >= 1 sein',
    'help_overlay.more_marker' => '… mehr …',
    'key_view.bad_columns' => 'Spalten der Tastenansicht müssen eine Liste von Listen mit Aktionsnamen sein',
    'key_view.column_size_nonneg' => 'die Spaltengröße der Tastenansicht muss >= 0 sein',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'das einzugebende Bestätigungswort darf nicht leer sein',
    'confirm.affirmatives_empty' => 'die Menge der Bestätigungstasten muss mindestens eine nicht leere Taste enthalten',
    'confirm.affirmative_not_string' => 'Bestätigungstasten müssen Zeichenketten sein, erhalten: {type}',
    'confirm.affirmative_not_single_key' => 'die Bestätigungstaste „{key}“ ist länger als ein Zeichen, daher kann ein einzelner Tastendruck sie nie treffen',
    'confirm.affirmative_whitespace' => 'Bestätigungstasten dürfen keine Leerzeichen sein: Leertaste, Enter und Tab sind keine Zeichentasten, daher kann ein Tastendruck sie nie treffen',
    'confirm.rejected_hint' => '„{typed}“ passt nicht zu „{word}“',
];
