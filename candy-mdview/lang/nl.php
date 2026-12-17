<?php

/**
 * Dutch translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'onbekend thema: {name} — JSON-stijlbestanden horen in --theme-config',
    'render.style_overrides_theme' => 'let op: --style "{style}" gaat voor --theme "{theme}"',
    'render.config_unreadable' => 'configuratiebestand niet leesbaar: {path}',
    'render.config_too_large' => 'configuratiebestand overschrijdt {limit} bytes: {path}',
    'render.config_invalid' => 'configuratiebestand is geen geldig JSON-object: {path} ({error})',
    'render.config_unknown_key' => 'onbekende sleutels in configuratiebestand {path}: {keys}',
    'render.config_bad_value' => 'ongeldige waarde voor {key} in {path}: {expected} verwacht',
    'render.theme_config_unreadable' => 'thema-configuratie niet leesbaar: {path}',
    'render.theme_config_too_large' => 'thema-configuratie overschrijdt {limit} bytes: {path}',
    'render.theme_config_unrecognized' => 'themaconfiguratie voldoet niet aan het platte of het glamour-schema: {path}',
    'glamour.decoration_unsafe' => 'thema-veld {slot} mag alleen newlines, tabs en spaties bevatten',
    'render.no_input_tty' => 'geen invoer: geef een bestand op, stuur Markdown naar standard input of voer --help uit',
    'render.no_input_empty' => 'geen invoer: standard input is leeg',
    'render.stdin_label' => 'standaardinvoer',
    'render.pager_needs_tty' => 'de pager heeft een terminal nodig; render naar standaarduitvoer zonder -p',
    'render.file_missing' => 'kan {path} niet openen: bestand bestaat niet',
    'render.file_is_directory' => 'kan {path} niet openen: het is een map',
    'render.file_unreadable' => 'kan {path} niet openen: bestand niet leesbaar',
    'render.binary_input' => 'weergeven van {path} geweigerd: geen tekstbestand',
    'render.input_too_large' => 'invoer overschrijdt {limit} bytes: {path}',
    'render.output_truncated' => 'uitvoer overschrijdt {limit} bytes: {dropped} bytes weggelaten',
    'render.pathological_input' => 'weergeven van {path} geweigerd: reeks nadrukscheidingstekens langer dan {run} tekens',
    'render.fetch_failed' => 'kan {url} niet ophalen: {reason}',
    'render.directory_empty' => 'geen Markdown-document in {path}: gezocht naar README.md, README.markdown, index.md of één *.md',
    'render.directory_ambiguous' => 'geen enkel document in {path}: gevonden {found} — geef er een expliciet op',
    'render.directory_chosen' => 'bezig {chosen} uit mapargument {path} te renderen',
    'render.width_invalid' => 'ongeldige --width-waarde: {value} (verwacht een geheel getal tussen 0 en 9999; 0 schakelt afbreken uit)',
    'render.expected_non_empty_string' => 'een niet-lege tekenreeks',
    'render.expected_width_range' => 'een geheel getal van 0 tot 9999',
    'render.expected_boolean' => 'een booleaanse waarde',
    'render.expected_keymap_object' => 'een object van paren actie: sneltoets',
    'render.expected_chord_form' => 'een sneltoets zoals "x", "ctrl-x" of "alt-x"',
];
