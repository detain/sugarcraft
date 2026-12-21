<?php

/**
 * Italian translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'indice della scheda fuori intervallo',
    'tabs.neg_width'              => 'la larghezza delle schede deve essere >= 0',
    'tabs.neg_padding'            => 'la spaziatura dell\'etichetta della scheda deve essere >= 0',
    'tabs.zone_key_empty'         => 'la chiave di zona della scheda non deve essere vuota',
    'tabs.close_glyph_empty'      => 'il simbolo di chiusura della scheda non deve essere vuoto',
    'tabs.scroll_mark_empty'      => 'il segno di scorrimento della scheda non deve essere vuoto',
    'progress.width_nonneg'       => 'la larghezza del progresso deve essere >= 0',
    'tree.dim_nonneg'             => 'la larghezza/altezza dell\'albero deve essere >= 0',
    'help.width_nonneg'           => 'la larghezza dell\'aiuto deve essere >= 0',
    'stopwatch.interval_positive' => 'l\'intervallo del cronometro deve essere > 0',
    'timer.duration_nonneg'       => 'la durata del timer deve essere >= 0',
    'timer.interval_positive'     => 'l\'intervallo del timer deve essere > 0',
    'paginator.arabic_format_invalid' => 'il formato arabo deve contenere esattamente due specificatori %d (ad es. "%d/%d") e nessun altro %',
    'progress.bad_percent_format' => 'il formato percentuale deve essere un formato valido di un intero',
    'progress.bad_value_format' => 'il formato valore deve essere un formato valido di due interi',
    'progress.rune_cell_width' => 'i caratteri della barra devono essere larghi esattamente una cella',
    'progress.color_func_type' => 'la funzione colore deve restituire un colore',
    'progress.percent_scale' => 'errore di scala della percentuale: withPercent({value}) è maggiore di 1.0 — la scala è 0..1, quindi una percentuale 0-100 come {value} significa withPercent({fraction}) (dividere per 100)',
    'tabs.next_tab' => 'scheda successiva',
    'tabs.prev_tab' => 'scheda precedente',
    'tabs.jump_to' => 'vai alla scheda {index}',
    'tabs.close_tab' => 'chiudi scheda',
    'timer.paused_tag' => 'in pausa',
    'timer.timeout_tag' => 'tempo scaduto',
    'timer.not_started_tag' => 'non avviato',
    'stopwatch.not_started_tag' => 'non avviato',
    'stopwatch.paused_tag' => 'in pausa',
    'key.bad_binding' => 'associazione di tasti non valida {key}: usare un nome tasto minuscolo (ctrl+c, shift+tab, pageup, f5) oppure un singolo carattere stampabile',
    'key.bad_binding_type' => 'i tasti dell associazione devono essere stringhe, ricevuto {type}',
    'tree.use_branch_for_children' => 'usare il costruttore branch() quando un nodo ha figli',
    'button.pressed' => '{label} attivato',
    'rule.length_nonneg' => 'la lunghezza del righello deve essere >= 0',
    'rule.bad_rune' => 'il carattere del righello deve occupare esattamente una cella',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'l’altezza della sovrapposizione di aiuto deve essere >= 1',
    'help_overlay.more_marker' => '… altro …',
    'key_view.bad_columns' => 'le colonne della vista tasti devono essere un elenco di elenchi di nomi di azione',
    'key_view.column_size_nonneg' => 'la dimensione di colonna della vista tasti deve essere >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'la parola di conferma da digitare non deve essere vuota',
    'confirm.affirmatives_empty' => 'l\'insieme dei tasti affermativi deve contenere almeno un tasto non vuoto',
    'confirm.affirmative_not_string' => 'i tasti affermativi devono essere stringhe, ricevuto {type}',
    'confirm.affirmative_not_single_key' => 'il tasto affermativo "{key}" è più lungo di un carattere, quindi una singola pressione non può mai corrispondere',
    'confirm.affirmative_whitespace' => 'i tasti affermativi non possono essere spazi: Spazio, Invio e Tab non sono tasti carattere, quindi una pressione non può mai corrispondere',
    'confirm.rejected_hint' => '"{typed}" non corrisponde a "{word}"',
];
