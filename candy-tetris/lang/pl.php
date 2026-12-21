<?php

/**
 * Polish UI strings for candy-tetris.
 *
 * Keys, key order and every {placeholder} / sprintf token mirror
 * lang/en.php, which stays the source of truth. Flag spellings in the
 * usage screen are kept verbatim, so a refusal is never half-translated.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Single-player renderer
    'score_card' => 'wynik: {score}
linie: {lines}
poziom: {level}',
    'help_card'  => 'ruch
obrót w prawo
obrót w lewo
obrót o 180
powolny zjazd
szybki zjazd
bufor
pauza
restart (po)
wyjście',
    'next_label' => 'następna:',
    'hold_label' => 'bufor:',
    'paused'     => '[ pauza — naciśnij {keys} aby wznowić ]',

    // Game-over banner
    'over.title'                => 'KONIEC GRY',
    'over.final_score'          => 'wynik końcowy: {points}',
    'over.restart_hint'         => 'naciśnij {restart} aby zagrać ponownie — {quit} aby wyjść',
    'over.reason'               => 'powód: {reason}',
    'over.reason.spawn_blocked' => 'brak miejsca na następną figurę',
    'over.reason.top_out'       => 'stos sięgnął sufitu',
    'over.reason.crushed'       => 'zgnieciony przez śmieci',

    // On-frame cues
    'hold_used'  => '(użyty)',
    'combo_line' => 'combo x%d',
    'b2b_line'   => 'B2B gotowe',
    'over.best'    => 'rekord: {points}',
    'over.new_best' => 'nowy rekord!',
    'over.games' => 'ukończone gry: {games}',

    // Versus renderer
    'label.player'   => 'GRACZ',
    'label.computer' => 'KOMPUTER',
    'win.player'     => 'WYGRAŁEŚ!',
    'win.computer'   => 'KOMPUTER WYGRAŁ!',
    // The versus frame teaches the live keys through the shared
    // help_card column (candy-tetris-015 folded the five-verb roster
    // away); the exchange rule stays a sentence of its own.
    'vs.garbage_rule' => 'usunięte linie wysyłają przeciwnikowi śmieci — każdy rząd z jedną dziurą',
    'vs.record' => 'bilans: {wins} wygrane, {losses} przegrane',
    // Match-strip frame words (candy-tetris-008): the scoreboard
    // labels are catalogue-owned; keep them short — the strip
    // derives its columns from their display widths.
    'vs.strip.you' => 'ty',
    'vs.strip.computer' => 'komputer',
    'vs.strip.score' => 'wynik:',
    'vs.strip.lines' => 'linie:',
    'vs.strip.level' => 'poziom:',
    'vs.solo_only.help'    => '[ {keys} pomoc tylko w solo — pasek uczy klawiszy ]',
    'vs.solo_only.restart' => '[ restart w trakcie tylko w solo — {keys} restartuje po końcu ]',
    'intro.title' => 'witamy w candy-tetris',
    'intro.goal' => 'usuwaj linie — nie dotknij góry',
    'intro.press' => 'naciśnij {keys} aby grać',
    // candy-tetris-006/-095 (pl): the on-ramp advertises the reachable key reference.
    'intro.keys' => 'naciśnij {keys}, aby zobaczyć klawisze',
    'intro.vs' => 'tryb versus: candy-tetris -v',
    'key_or' => ' lub ',

    // Launch screen
    'mode.unknown' => 'candy-tetris: nieznany tryb "{flag}"',
    'help_text'    => 'candy-tetris - klon Tetrisa

Użycie: candy-tetris [opcje]
  (bez arg.) Gra pojedyncza
  -v, --vs   Tryb przeciw komputerowi
  -h, --help Pokaż tę pomoc
  --seed=N   Powtarzalna rozgrywka z ziarnem N
  --version  Wypisz wersję
',
    // candy-tetris-006/-095 (pl): --help keys section header.
    'help.keys' => 'klawisze:',
    // candy-tetris-006/-095 (pl): the press that closes the key reference.
    'help.close' => 'naciśnij ponownie {keys}, aby zamknąć',
    // candy-tetris-006/-095 (pl): --help terminal floor, numbers read from the Renderer constants.
    'help.floor' => 'ramka wymaga terminala o rozmiarze co najmniej {cols}x{rows}',
    // candy-tetris-006/-095 (pl): compact sidebar pointer replacing the budgeted-out help card.
    'keys.mini' => 'klawisze: {keys}',
    // candy-tetris-054/-083 (pl): the confirm question for an armed
    // destructive press, naming the live binding.
    'confirm.quit' => 'naciśnij ponownie {keys}, aby wyjść',
    // candy-tetris-054/-083 (pl): the confirm question for an armed
    // destructive press, naming the live binding.
    'confirm.restart' => 'naciśnij ponownie {keys}, aby zacząć od nowa',
    // candy-tetris-092/-025 (pl): game-feel moments and the on-frame slot copy.
    'moment.lines.one' => '1 linia!',
    'moment.lines.many' => '{count} linie!',
    'moment.level' => 'poziom {level}!',
    'moment.garbage' => 'nadlatuje śmieci!',
    'cli.no_tty' => 'candy-tetris wymaga interaktywnego terminala: uruchom go z TTY (nie przez potok ani przekierowanie), z TERM innym niż dumb.',
    'launch.extras' => 'candy-tetris: akceptowany jest tylko jeden argument, ale o {count} za dużo: {list}',
    'score.save.failed' => 'candy-tetris: nie udało się zapisać wyników ({problem})',
    'keys.ignored' => 'candy-tetris: pomijam nieczytelny plik klawiszy ({problem})',
    'scores.ignored' => 'candy-tetris: pomijam nieczytelny plik wyników ({problem})',
    'config.problem' => '{detail} w {path}',
    'cli.refusal' => 'candy-tetris wymaga terminala interaktywnego (TTY).
Działa bez koloru: ustaw NO_COLOR.',
    'cli.too_small' => 'candy-tetris wymaga terminala {size}; ten ma {actual}.
Zmień rozmiar okna, gra wznowi się tutaj.',
    'cli.too_small_vs' => 'candy-tetris VS wymaga terminala {size}; ten ma {actual}.
Zmień rozmiar okna, pojedynek wznowi się tutaj.',
];
