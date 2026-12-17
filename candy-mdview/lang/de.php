<?php

/**
 * German translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'unbekanntes Theme: {name} — JSON-Style-Dateien gehören in --theme-config',
    'render.style_overrides_theme' => 'Hinweis: --style "{style}" überschreibt --theme "{theme}"',
    'render.config_unreadable' => 'Konfigurationsdatei nicht lesbar: {path}',
    'render.config_too_large' => 'Konfigurationsdatei überschreitet {limit} Bytes: {path}',
    'render.config_invalid' => 'Konfigurationsdatei ist kein gültiges JSON-Objekt: {path} ({error})',
    'render.config_unknown_key' => 'Unbekannte Schlüssel in Konfigurationsdatei {path}: {keys}',
    'render.config_bad_value' => 'Ungültiger Wert für {key} in {path}: {expected} erwartet',
    'render.theme_config_unreadable' => 'Themenkonfiguration nicht lesbar: {path}',
    'render.theme_config_too_large' => 'Themenkonfiguration überschreitet {limit} Bytes: {path}',
    'render.theme_config_unrecognized' => 'Theme-Konfiguration entspricht weder dem flachen noch dem Glamour-Schema: {path}',
    'glamour.decoration_unsafe' => 'Theme-Feld {slot} darf nur Zeilenumbrüche, Tabs und Leerzeichen enthalten',
    'render.no_input_tty' => 'keine Eingabe: Datei als Argument übergeben, Markdown in die Standardeingabe pipeilen oder mit --help starten',
    'render.no_input_empty' => 'keine Eingabe: die Standardeingabe ist leer',
    'render.stdin_label' => 'Standardeingabe',
    'render.pager_needs_tty' => 'Pager benötigt ein Terminal; stattdessen ohne -p auf die Standardausgabe rendern',
    'render.file_missing' => 'kann {path} nicht öffnen: Datei nicht gefunden',
    'render.file_is_directory' => 'kann {path} nicht öffnen: ist ein Verzeichnis',
    'render.file_unreadable' => 'kann {path} nicht öffnen: Datei nicht lesbar',
    'render.binary_input' => 'Renderen von {path} verweigert: keine Textdatei',
    'render.input_too_large' => 'Eingabe überschreitet {limit} Bytes: {path}',
    'render.output_truncated' => 'Ausgabe überschreitet {limit} Bytes: {dropped} Bytes verworfen',
    'render.pathological_input' => 'Renderen von {path} verweigert: Folge von Betonungszeichen länger als {run} Zeichen',
    'render.fetch_failed' => 'Abruf von {url} fehlgeschlagen: {reason}',
    'render.directory_empty' => 'kein Markdown-Dokument in {path}: gesucht wurden README.md, README.markdown, index.md oder eine einzelne *.md',
    'render.directory_ambiguous' => 'kein einzelnes Dokument in {path}: gefunden {found} — gib eines explizit an',
    'render.directory_chosen' => 'gebe {chosen} aus Verzeichnis-Argument {path} wieder',
    'render.width_invalid' => 'ungültiger --width-Wert: {value} (erwartet eine Ganzzahl zwischen 0 und 9999; 0 deaktiviert den Umbruch)',
    'render.expected_non_empty_string' => 'eine nicht leere Zeichenkette',
    'render.expected_width_range' => 'eine Ganzzahl von 0 bis 9999',
    'render.expected_boolean' => 'ein boolescher Wert',
    'render.expected_keymap_object' => 'ein Objekt aus action: chord-Paaren',
    'render.expected_chord_form' => 'ein Kürzel wie "x", "ctrl-x" oder "alt-x"',
];
