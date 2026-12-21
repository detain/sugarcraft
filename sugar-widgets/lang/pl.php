<?php

/**
 * Polish translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'indeks zakładek poza zakresem',
    'tabs.neg_width'              => 'szerokość zakładek musi być >= 0',
    'tabs.neg_padding'            => 'dopełnienie etykiety zakładki musi być >= 0',
    'tabs.zone_key_empty'         => 'klucz strefy zakładki nie może być pusty',
    'tabs.close_glyph_empty'      => 'symbol zamknięcia zakładki nie może być pusty',
    'tabs.scroll_mark_empty'      => 'znacznik przewijania zakładki nie może być pusty',
    'progress.width_nonneg'       => 'szerokość postępu musi być >= 0',
    'tree.dim_nonneg'             => 'szerokość/wysokość drzewa musi być >= 0',
    'help.width_nonneg'           => 'szerokość pomocy musi być >= 0',
    'stopwatch.interval_positive' => 'interwał stopera musi być > 0',
    'timer.duration_nonneg'       => 'czas trwania timera musi być >= 0',
    'timer.interval_positive'     => 'interwał timera musi być > 0',
    'paginator.arabic_format_invalid' => 'format arabski musi zawierać dokładnie dwa specyfikatory %d (np. "%d/%d") i nie może zawierać innych specyfikatorów %',
    'progress.bad_percent_format' => 'format procentów musi być prawidłowym formatem z jedną liczbą całkowitą',
    'progress.bad_value_format' => 'format wartości musi być prawidłowym formatem z dwiema liczbami całkowitymi',
    'progress.rune_cell_width' => 'znaki paska muszą mieć dokładnie jedną komórkę wyświetlania',
    'progress.color_func_type' => 'funkcja koloru musi zwracać kolor',
    'progress.percent_scale' => 'błąd skali procent: withPercent({value}) przekracza 1.0 — skala to 0..1, więc procent 0-100 taki jak {value} oznacza withPercent({fraction}) (podziel przez 100)',
    'tabs.next_tab' => 'następna karta',
    'tabs.prev_tab' => 'poprzednia karta',
    'tabs.jump_to' => 'przejdź do karty {index}',
    'tabs.close_tab' => 'zamknij kartę',
    'timer.paused_tag' => 'wstrzymane',
    'timer.timeout_tag' => 'przekroczono czas',
    'timer.not_started_tag' => 'nie rozpoczęto',
    'stopwatch.not_started_tag' => 'nie rozpoczęto',
    'stopwatch.paused_tag' => 'wstrzymane',
    'key.bad_binding' => 'nieprawidłowe powiązanie klawiszy {key}: użyj małej nazwy klawisza (ctrl+c, shift+tab, pageup, f5) albo jednego znakowi drukowalnego',
    'key.bad_binding_type' => 'klawisze powiązania muszą być łańcuchami, otrzymano {type}',
    'tree.use_branch_for_children' => 'użyj fabryki branch(), gdy węzeł ma dzieci',
    'button.pressed' => '{label} aktywowano',
    'rule.length_nonneg' => 'długość linii musi być >= 0',
    'rule.bad_rune' => 'znak linii musi zajmować dokładnie jedną komórkę',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'wysokość nakładki pomocy musi wynosić >= 1',
    'help_overlay.more_marker' => '… więcej …',
    'key_view.bad_columns' => 'kolumny widoku klawiszy muszą być listą list nazw akcji',
    'key_view.column_size_nonneg' => 'rozmiar kolumny widoku klawiszy musi wynosić >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'słowo potwierdzenia do wpisania nie może być puste',
    'confirm.affirmatives_empty' => 'zestaw klawiszy potwierdzenia musi zawierać co najmniej jeden niepusty klawisz',
    'confirm.affirmative_not_string' => 'klawisze potwierdzenia muszą być ciągami znaków, otrzymano {type}',
    'confirm.affirmative_not_single_key' => 'klawisz potwierdzenia „{key}” ma więcej niż jeden znak, więc pojedyncze naciśnięcie nigdy go nie dopasuje',
    'confirm.affirmative_whitespace' => 'klawisze potwierdzenia nie mogą być białymi znakami: Spacja, Enter i Tab nie są klawiszami znakowymi, więc naciśnięcie nigdy ich nie dopasuje',
    'confirm.rejected_hint' => '„{typed}” nie zgadza się z „{word}”',
];
