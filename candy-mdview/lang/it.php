<?php

/**
 * Italian translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'tema sconosciuto: {name} — i file di stile JSON usano --theme-config',
    'render.style_overrides_theme' => 'nota: --style "{style}" prevale su --theme "{theme}"',
    'render.config_unreadable' => 'file di configurazione non leggibile: {path}',
    'render.config_too_large' => 'il file di configurazione supera {limit} byte: {path}',
    'render.config_invalid' => 'il file di configurazione non è un oggetto JSON valido: {path} ({error})',
    'render.config_unknown_key' => 'chiavi sconosciute nel file di configurazione {path}: {keys}',
    'render.config_bad_value' => 'valore non valido per {key} in {path}: atteso {expected}',
    'render.theme_config_unreadable' => 'configurazione del tema non leggibile: {path}',
    'render.theme_config_too_large' => 'la configurazione del tema supera {limit} byte: {path}',
    'render.theme_config_unrecognized' => 'la configurazione del tema non corrisponde né allo schema piano né allo schema glamour: {path}',
    'glamour.decoration_unsafe' => 'il campo {slot} del tema può contenere solo a capo, tab e spazi',
    'render.no_input_tty' => 'nessun input: indicare un file, inviare Markdown sullo standard input o eseguire con --help',
    'render.no_input_empty' => 'nessun input: lo standard input è vuoto',
    'render.stdin_label' => 'input standard',
    'render.pager_needs_tty' => 'il pager richiede un terminale; renderizza su stdout senza -p',
    'render.file_missing' => 'impossibile aprire {path}: file inesistente',
    'render.file_is_directory' => 'impossibile aprire {path}: è una directory',
    'render.file_unreadable' => 'impossibile aprire {path}: file illeggibile',
    'render.binary_input' => 'rendering rifiutato per {path}: non è un file di testo',
    'render.input_too_large' => 'l\'input supera {limit} byte: {path}',
    'render.output_truncated' => 'l\'output supera {limit} byte: {dropped} byte eliminati',
    'render.pathological_input' => 'rendering rifiutato per {path}: sequenza di delimiteri di enfasi più lunga di {run} caratteri',
    'render.fetch_failed' => 'impossibile recuperare {url}: {reason}',
    'render.directory_empty' => 'nessun documento Markdown in {path}: cercati README.md, README.markdown, index.md o un singolo *.md',
    'render.directory_ambiguous' => 'nessun documento unico in {path}: trovato {found} — indicane uno esplicitamente',
    'render.directory_chosen' => 'rendering di {chosen} dall\'argomento cartella {path}',
    'render.width_invalid' => 'valore --width non valido: {value} (previsto un intero tra 0 e 9999; lo 0 disattiva il ritorno a capo)',
    'render.expected_non_empty_string' => 'una stringa non vuota',
    'render.expected_width_range' => 'un intero tra 0 e 9999',
    'render.expected_boolean' => 'un valore booleano',
    'render.expected_keymap_object' => 'un oggetto di coppie azione: combinazione',
    'render.expected_chord_form' => 'una combinazione come "x", "ctrl-x" o "alt-x"',
];
