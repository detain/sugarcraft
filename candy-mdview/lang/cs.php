<?php

/**
 * Czech translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'neznámé téma: {name} — JSON soubory stylů se načítají přes --theme-config',
    'render.style_overrides_theme' => 'poznámka: --style "{style}" přepisuje --theme "{theme}"',
    'render.config_unreadable' => 'konfigurační soubor nelze číst: {path}',
    'render.config_too_large' => 'konfigurační soubor překračuje {limit}-bajtový limit: {path}',
    'render.config_invalid' => 'konfigurační soubor není platný objekt JSON: {path} ({error})',
    'render.config_unknown_key' => 'neznámé klíče v konfiguračním souboru {path}: {keys}',
    'render.config_bad_value' => 'neplatná hodnota {key} v {path}: očekáváno {expected}',
    'render.theme_config_unreadable' => 'konfigurace motivu nečitelná: {path}',
    'render.theme_config_too_large' => 'konfigurace motivu překračuje {limit}-bajtový limit: {path}',
    'render.theme_config_unrecognized' => 'konfigurace motivu neodpovídá ani plochému, ani glamour schématu: {path}',
    'glamour.decoration_unsafe' => 'pole motivu {slot} musí obsahovat pouze konce řádků, tabulátory a mezery',
    'render.no_input_tty' => 'žádný vstup: zadejte soubor, nasměrujte Markdown na standardní vstup, nebo spusťte s --help',
    'render.no_input_empty' => 'žádný vstup: standardní vstup je prázdný',
    'render.stdin_label' => 'standardní vstup',
    'render.pager_needs_tty' => 'pager vyžaduje terminál; vykreslete na standardní výstup bez -p',
    'render.file_missing' => 'nelze otevřít {path}: soubor neexistuje',
    'render.file_is_directory' => 'nelze otevřít {path}: je to adresář',
    'render.file_unreadable' => 'nelze otevřít {path}: soubor nelze číst',
    'render.binary_input' => 'zamítnuto zobrazení {path}: není textový soubor',
    'render.input_too_large' => 'vstup přesahuje {limit}-bajtový limit: {path}',
    'render.output_truncated' => 'výstup přesahuje {limit}-bajtový limit: vynecháno {dropped} bajtů',
    'render.pathological_input' => 'zamítnuto zobrazení {path}: řada oddělovačů zvýraznění delší než {run} znaků',
    'render.fetch_failed' => 'nelze načíst {url}: {reason}',
    'render.directory_empty' => 'žádný dokument Markdown v {path}: hledáno README.md, README.markdown, index.md nebo libovolný *.md',
    'render.directory_ambiguous' => 'žádný jediný dokument v {path}: nalezeno {found} — zadejte jeden explicitně',
    'render.directory_chosen' => 'kreslí se {chosen} z argumentu adresáře {path}',
    'render.width_invalid' => 'neplatná hodnota --width: {value} (očekává se celé číslo od 0 do 9999; 0 vypíná zalomení)',
    'render.expected_non_empty_string' => 'neprázdný řetězec',
    'render.expected_width_range' => 'celé číslo od 0 do 9999',
    'render.expected_boolean' => 'logická hodnota',
    'render.expected_keymap_object' => 'objekt dvojic akce: zkratka',
    'render.expected_chord_form' => 'zkratka jako "x", "ctrl-x" nebo "alt-x"',
];
