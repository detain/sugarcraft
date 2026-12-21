<?php

/**
 * Polish translations for candy-minesweeper.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'board.too_small' => 'plansza jest za mała',
    'board.minecount_out_of_range' => 'liczba min poza zakresem',
    'board.rows_shape_mismatch' => 'dane siatki nie pasują do planszy {width}×{height}',
    'custom.min_rows' => 'wierszy musi być co najmniej 2',
    'custom.min_cols' => 'kolumn musi być co najmniej 2',
    'custom.max_rows' => 'wierszy może być co najwyżej 50',
    'custom.max_cols' => 'kolumn może być co najwyżej 50',
    'custom.min_mines' => 'wymagana jest co najmniej 1 mina',
    'custom.max_mines' => 'za dużo min — zostaw bezpieczne pole startowe',
    'custom.min_area'            => 'własna plansza wymaga co najmniej 10 pól (wiersze × kolumny)',
    'custom.label' => '{width}×{height} · {mines} min',
    'ui.status' => 'miny: {mines}  ·  flagi: {flags}  ·  pozostało: {remaining}  ·  czas: {time}',
    'ui.status_stats' => '{preset}  ·  flagi: {flags}  ·  pozostało: {remaining}  ·  czas: {time}  ·  rekord: {best}',
    'ui.preset_easy' => 'łatwy',
    'ui.preset_standard' => 'standardowy',
    'ui.preset_medium' => 'średni',
    'ui.preset_expert' => 'ekspert',
    'ui.boom' => '💥 bum — naciśnij r, aby zacząć od nowa · n, aby wybrać planszę',
    'ui.cleared' => '★ wygrane — naciśnij r, aby zagrać ponownie · n, aby wybrać planszę',
    'ui.help_rules' => 'liczba = miny obok · flaguj podejrzane · odkryj resztę by wygrać',
    'ui.help_moves' => '↑ ↓ ← → / hjkl  ruch  ·  spacja / enter  odkryj',
    'ui.help_board' => 'lewy przycisk  odkryj · f / prawy  flaga/? · c / środkowy  odkryj okolice',
    'ui.help_loss' => '{mark} zła flaga · * pominięta mina',
    'ui.help_session' => 'r  restart · n  nowe · S  zapisz · L  wczytaj · q / Esc / Ctrl+C  wyjdź',
    'ui.saved' => 'Gra zapisana',
    'ui.restarted' => 'Plansza zrestartowana',
    'ui.loaded' => 'Gra wczytana',
    'ui.no_save' => 'Brak zapisu do wczytania',
    'ui.load_refused' => 'Zapis odrzucony (nieczytelny lub sfałszowany)',
    'ui.save_failed' => 'Nie udało się zapisać',
    'ui.chord_not_ready' => 'akord wymaga flag równych liczbie',
    'ui.confirm_quit' => 'naciśnij q ponownie, aby wyjść — gra nie jest zapisana',
    'ui.resume' => 'Czeka zapis gry — naciśnij L, aby go wczytać',
    'ui.game_over' => 'Koniec gry — naciśnij r, aby zagrać od nowa',
    'ui.flags_full' => 'Wszystkie flagi ustawione',
    'ui.new_best' => 'NOWY REKORD',
    'ui.beat_best' => '{prev} → NOWY REKORD',
    'ui.picker_title' => 'wybierz planszę',
    'ui.picker_custom' => 'własna plansza',
    'ui.picker_hint' => '1-4 startuj · c własna plansza · q / Esc wróć',
    'ui.picker_tally' => '{games} rozegrane · {wins} wygrane · {rate}%',
    'ui.form_width' => 'szerokość',
    'ui.form_height' => 'wysokość',
    'ui.form_mines' => 'miny',
    'ui.form_hint' => 'wpisz cyfry · Tab dalej · Enter przy minach startuje · Esc wraca',
    'ui.fit_notice' => 'candy-minesweeper potrzebuje terminala o wysokości {need} wierszy; ten ma {have}. Powiększ okno — gra wznowi się, gdy tylko się zmieści. q kończy, a n wybierze mniejszą planszę.',
    'ui.fit_notice_cols' => 'candy-minesweeper potrzebuje terminala o szerokości {need} kolumn; ten ma {have}. Powiększ okno — gra wznowi się, gdy tylko się zmieści. q kończy, a n wybierze mniejszą planszę.',
];
