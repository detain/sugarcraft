<?php

/**
 * Polish translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'nieznany motyw: {name} — pliki stylów JSON wczytuj przez --theme-config',
    'render.style_overrides_theme' => 'uwaga: --style "{style}" ma pierwszeństwo nad --theme "{theme}"',
    'render.config_unreadable' => 'plik konfiguracji nieczytelny: {path}',
    'render.config_too_large' => 'plik konfiguracji przekracza {limit}-bajtowy limit: {path}',
    'render.config_invalid' => 'plik konfiguracji nie jest prawidłowym obiektem JSON: {path} ({error})',
    'render.config_unknown_key' => 'nieznane klucze w pliku konfiguracji {path}: {keys}',
    'render.config_bad_value' => 'nieprawidłowa wartość {key} w {path}: oczekiwano {expected}',
    'render.theme_config_unreadable' => 'konfiguracja motywu nieczytelna: {path}',
    'render.theme_config_too_large' => 'konfiguracja motywu przekracza {limit}-bajtowy limit: {path}',
    'render.theme_config_unrecognized' => 'konfiguracja motywu nie pasuje ani do płaskiego schematu, ani do schematu glamour: {path}',
    'glamour.decoration_unsafe' => 'pole {slot} motywu może zawierać tylko nowe wiersze, tabulatory i spacje',
    'render.no_input_tty' => 'brak wejścia: podaj plik, prześlij Markdown na standardowe wejście lub uruchom z --help',
    'render.no_input_empty' => 'brak wejścia: standardowe wejście jest puste',
    'render.stdin_label' => 'wejście standardowe',
    'render.pager_needs_tty' => 'pager wymaga terminala; renderuj na standardowe wyjście bez -p',
    'render.file_missing' => 'nie można otworzyć {path}: nie ma takiego pliku',
    'render.file_is_directory' => 'nie można otworzyć {path}: to katalog',
    'render.file_unreadable' => 'nie można otworzyć {path}: plik nieczytelny',
    'render.binary_input' => 'odmowa renderowania {path}: to nie plik tekstowy',
    'render.input_too_large' => 'wejście przekracza {limit}-bajtowy limit: {path}',
    'render.output_truncated' => 'wyjście przekracza {limit}-bajtowy limit: pominięto {dropped} bajtów',
    'render.pathological_input' => 'odmowa renderowania {path}: ciąg ograniczników pogrubienia dłuższy niż {run} znaków',
    'render.fetch_failed' => 'nie można pobrać {url}: {reason}',
    'render.directory_empty' => 'brak dokumentu Markdown w {path}: szukano README.md, README.markdown, index.md lub pojedynczego *.md',
    'render.directory_ambiguous' => 'brak pojedynczego dokumentu w {path}: znaleziono {found} — wskaż jeden jawnie',
    'render.directory_chosen' => 'renderowanie {chosen} z argumentu katalogu {path}',
    'render.width_invalid' => 'nieprawidłowa wartość --width: {value} (oczekiwano liczby całkowitej od 0 do 9999; 0 wyłącza łamanie wierszy)',
    'render.expected_non_empty_string' => 'niepusty ciąg znaków',
    'render.expected_width_range' => 'liczba całkowita od 0 do 9999',
    'render.expected_boolean' => 'wartość logiczna',
    'render.expected_keymap_object' => 'obiekt par akcji: kombinacja klawiszy',
    'render.expected_chord_form' => 'kombinacja klawiszy jak "x", "ctrl-x" lub "alt-x"',
];
