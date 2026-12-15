<?php

/**
 * Polish translations for candy-flappy. Keys mirror en.php exactly;
 * {placeholder} tokens, key names and separators are contract (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => 'wynik: {score}',
    'ui.best'                => ' rekord: {best}',
    'ui.new_best'            => ' 🏆 NOWY REKORD: {best}',
    'ui.plain_new_best'      => ' NOWY REKORD: {best}',
    'ui.crash_full'          => '💥 {why} — naciśnij r aby zagrać od nowa · q aby wyjść',
    'ui.crash_short'         => '💥 {why} — r ponów · q wyjdź',
    'ui.crash_floor'         => 'r ponów · q wyjdź',
    'ui.crash_cause_floor'   => '💥 {why} · r ponów',
    'ui.ready_full'          => 'spacja/⏎/↑/w aby zacząć · q wyjdź',
    'ui.ready_short'         => 'spacja zaczyna · q wyjdź',
    'ui.live_full'           => 'spacja/⏎/↑/w macha · r ponów · q wyjdź',
    'ui.live_short'          => 'spacja macha · q wyjdź',
    'ui.plain_crash_full'    => 'x {why} - nacisnij r aby grac od nowa - q aby wyjsc',
    'ui.plain_crash_short'   => 'x {why} - r ponow - q wyjdz',
    'ui.plain_crash_floor'   => 'r ponow - q wyjdz',
    'ui.plain_crash_cause_floor' => 'x {why} - r ponow',
    'ui.why_splat'            => 'plusk',
    'ui.why_ceiling'          => 'uderzenie w sufit',
    'ui.why_ground'           => 'uderzenie w podłogę',
    'ui.why_pipe'             => 'uderzenie w rurę',
    'ui.plain_why_splat'      => 'plusk',
    'ui.plain_why_ceiling'    => 'uderzenie w sufit',
    'ui.plain_why_ground'     => 'uderzenie w podloge',
    'ui.plain_why_pipe'       => 'uderzenie w rure',
    'ui.plain_ready_full'    => 'spacja/Enter/up/w aby zaczac . q wyjdz',
    'ui.plain_ready_short'   => 'spacja zaczyna . q wyjdz',
    'ui.plain_live_full'     => 'spacja/Enter/up/w macha . r ponów . q wyjdz',
    'ui.plain_live_short'    => 'spacja macha . q wyjdz',
    'ui.quit_hint' => 'naciśnij q, aby zakończyć.',
    'ui.quarantine'           => '⚠ Poprzednia tabela wyników była nieczytelna — zarchiwizowano jako {file}',
    'ui.plain_quarantine'     => 'x Poprzednia tabela wyników była nieczytelna - zarchiwizowano jako {file}',
    'notty.line1'            => 'candy-flappy potrzebuje terminala, który potrafi wyświetlić jego wyjście.',
    'notty.line2'            => 'stdout nie jest interaktywnym terminalem albo wykryto TERM=dumb.',
    'size.notice'            => 'candy-flappy potrzebuje terminala {need}; ten ma {have}.',
    'size.resume'            => 'Zmień rozmiar okna, a gra wznowi dokładnie tutaj.',
    'config.no_dir'          => 'nie można znaleźć położenia konfiguracji — ustaw $HOME lub $XDG_CONFIG_HOME na katalog z konfiguracją.',
    'config.problem'         => '{detail} w {path}',
    'bin.usage'              => "candy-flappy — gra w stylu Flappy Bird dla terminala\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\nspacja/Enter/góra/w = machnij · r = restart · q/Esc = wyjście — wymaga terminala 62x21",
    'bin.unknown_argument'   => 'candy-flappy: nieznany argument: {arg}',
    'bin.missing_extensions' => 'candy-flappy: brakuje wymaganych rozszerzeń PHP: {list}',
    'bin.no_tty'             => "candy-flappy: ta gra potrzebuje interaktywnego terminala na stdout.\nUruchom ją w oknie terminala albo ustaw FORCE_COLOR=1, by celowo rysować w potoku.",
    'bin.keys_ignored'       => 'candy-flappy: plik klawiszy zignorowany: {problem}',
    'bin.new_best'           => 'candy-flappy: nowy rekord — {score}',
];
