<?php

/**
 * Polish translations for candy-ssh-launcher.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'launcher.exec_failed'     => 'wykonanie {bin} nie powiodło się',
    'launcher.transport_not_executable' => 'binarny plik transportu nie znaleziony lub nie jest wykonywalny: {bin}',
    'launcher.transport_dropped' => 'candy-ssh-launcher: punkt końcowy {endpoint}: własny transport ignoruje {legs}',
    'config.not_found'         => 'Nie znaleziono konfiguracji wishlist: {path}',
    'config.json_top_level'    => 'wishlist json: wartość najwyższego poziomu musi być tablicą',
    'config.json_entry_object' => 'wishlist json: każdy wpis musi być obiektem',
    'config.yaml_continuation' => "wishlist yaml: Continuation przed dowolnym blokiem '- name:'",
    'config.yaml_unparseable'  => 'wishlist yaml: nierozpoznawalna linia {line}: {found}',
    'config.yaml_block_mapping' => 'wishlist yaml: mapowanie bloku pod `{field}:` w linii {line}: {found} — to pole musi być listą elementów `- value`',
    'config.yaml_unterminated_quote' => 'wishlist yaml: niezamknięty cudzysłów w wartości: {found}',
    'config.entry_missing_field' => 'wpis wishlist #{index}: brakuje wymaganego pola: {field}',
    'config.unknown_key' => 'nieznane pole `{key}` zignorowane — nieudokumentowany klucz',
    'config.unknown_key_nearmiss' => 'nieznane pole `{key}` zignorowane — chodziło o `{field}`?',
    'config.duplicate_name' => 'zdublowana nazwa endpointu `{name}` — wszystkie wiersze się ładują; nazwy są identyfikatorami',
    'config.field_not_scalar'  => 'wpis wishlist: pole [{field}] musi być skalarem, otrzymano {type}',
    'config.too_large'          => 'plik konfiguracji wishlistu przekracza limit {limit} bajtów: {path}',
    'config.list_too_long'      => 'wpis wishlistu: pole [{field}] zawiera więcej niż {limit} elementów dozwolonych przez loader',
    'config.field_not_list'       => 'wpis wishlistu: pole [{field}] musi być listą wartości, nie mapą klucz-wartość',
    'config.encoding_utf16'       => 'plik {path} ma kodowanie UTF-16 — zapisz konfigurację ponownie jako UTF-8',
    'config.unreadable'       => 'nie można odczytać konfiguracji wishlist: {path}',
    'config.home_unset'       => 'nie można rozwinąć ~ bez $HOME: {path}',
    'config.yaml_inline_flow' => 'wishlist yaml: kolekcja flow w linii nie jest obsługiwana: {value} (użyj listy zagnieżdżonej)',

    // endpoint security
    'endpoint.option_injection' => 'punkt końcowy wishlist: pole [{field}] zawiera niebezpieczną wartość zaczynającą się od myślnika [{value}]',
    'endpoint.host_empty' => 'punkt `{name}` ma pusty host — wiersz do wyboru wymaga nazwy hosta',
    'endpoint.name_empty' => 'endpoint ma pustą nazwę — wybieralny wiersz wymaga nazwy',
    'endpoint.option_empty' => 'punkt `{name}` ma pustą pozycję options — pusta wartość -o jest odrzucana',
    'endpoint.port_invalid'     => 'punkt końcowy wishlist [{host}]: nieprawidłowy port [{port}] — musi to być liczba całkowita od 1 do 65535',

    'cli.usage'         => "Użycie: candy-ssh-launcher [--config <ścieżka>] [--ssh <ścieżka>] [--from-ssh-config] [--list] [-h|--help] [-v|--version] [--] [punkt końcowy]\nKlawisze: strzałki przesuwają (j/k to litery filtra i nigdy nie przesuwają), pisanie filtruje, Enter łączy, Ctrl+U czyści wiersz, Ctrl+W usuwa słowo, Ctrl+H usuwa wstecz, Esc anuluje\nKody wyjścia: 0 uruchomiono lub wypisano, 1 brak konfiguracji, uszkodzona konfiguracja albo odmowa pliku binarnego, 2 nieznana opcja lub argument albo brak terminala, 3 punkt końcowy odrzucony przy starcie, 130 anulowano\nBrak terminala interaktywnego? --list wypisuje wszystkie punkty końcowe, a dokładnie nazwany punkt i tak się uruchamia.\nSamo -- kończy przetwarzanie opcji; wszystko po nim jest ignorowane — nazwij punkt przed nim.",
    'cli.unknown_arg'   => 'candy-ssh-launcher: nieznany argument: {arg}',
    'cli.no_config'     => 'candy-ssh-launcher: nie znaleziono konfiguracji. Utwórz ~/.config/wishlist.yml (patrz szybki start w README) lub podaj --config <ścieżka>.',
    'cli.error'         => 'candy-ssh-launcher: {message}',
    'cli.cancelled'     => 'candy-ssh-launcher: anulowano.',
    'cli.ssh_not_executable' => 'candy-ssh-launcher: plik binarny ssh nie znaleziony lub nie wykonywalny: {bin} — użyj --ssh <ścieżka>, jeśli ssh znajduje się gdzieś indziej',
    'cli.missing_value'  => 'candy-ssh-launcher: {arg} wymaga wartości',
    'cli.duplicate_arg'   => 'candy-ssh-launcher: {arg} podany dwa razy — późniejsza wartość wygrałaby po cichu',
    'cli.unexpected_value' => 'candy-ssh-launcher: {arg} nie przyjmuje wartości',
    'cli.no_endpoints'   => 'candy-ssh-launcher: brak punktów końcowych w {path}',
    'cli.not_a_terminal' => 'wybieranie wymaga interaktywnego terminala — stdin i stdout muszą być TTY. Użyj --list dla wyjścia maszynowego.',
    'cli.config_unowned'   => 'candy-ssh-launcher: odrzucono konfigurację należącą do innego użytkownika: {path} — konfiguracje są danymi zaufanymi; patrz Bezpieczeństwo w README.',
    'cli.config_writable'  => 'candy-ssh-launcher: odrzucono konfigurację zapisywalną przez grupę lub wszystkich: {path} — ustaw 0644 albo 0600 lub podaj jawnie --config.',
    'cli.project_local'    => 'candy-ssh-launcher: używana lokalna wishlist projektu: {path}',
    'cli.unsafe_option_notice' => 'candy-ssh-launcher: punkt końcowy żąda -o {option} — {effect}',
    'cli.unsafe_option_effect_strict_host_key_checking' => 'sprawdzanie kluczy hosta jest osłabione — klucz serwera może pozostać niesprawdzony',
    'cli.unsafe_option_effect_user_known_hosts_file' => 'baza zaufanych znanych hostów użytkownika jest przekierowana',
    'cli.unsafe_option_effect_global_known_hosts_file' => 'systemowa baza zaufania jest przekierowana',
    'cli.unsafe_option_effect_log_level' => 'ostrzeżenia i komunikaty ssh są ukrywane',
    'cli.unsafe_option_effect_identity_agent' => 'uwierzytelnianie jest delegowane do innego gniazda agenta',
    'cli.unsafe_option_effect_certificate_file' => 'oferowany jest dodatkowy certyfikat uwierzytelniania',
    'cli.ssh_config_source'  => 'candy-ssh-launcher: importowanie punktów końcowych z konfiguracji ssh: {path}',
    'cli.ssh_config_missing' => 'candy-ssh-launcher: brak konfiguracji ssh w {path} — podaj --config <path> z --from-ssh-config, aby wskazać inny plik',
    'cli.config_is_ssh_config' => 'candy-ssh-launcher: {path} wygląda na konfigurację OpenSSH, a nie plik wishlist — zaimportuj go przez --from-ssh-config (opcjonalnie z --config <path>)',

    // picker chrome
    'picker.title'       => '── wishlist ──',
    'picker.filter'      => 'filtr: ',
    'picker.no_matches'  => '  (brak dopasowań — Backspace lub Esc)',
    'picker.help'        => '↑/↓ wybierz · Enter połącz · Esc wyjdź · pisz, aby filtrować',
    'picker.help_keys'   => '⌫ usuń · Ctrl+U/W wyczyść · PgUp/PgDn strona · Home/End skok',
    'picker.count'       => '  ({shown} z {total})',
];
