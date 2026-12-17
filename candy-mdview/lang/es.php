<?php

/**
 * Spanish translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'tema desconocido: {name} — los archivos de estilo JSON usan --theme-config',
    'render.style_overrides_theme' => 'nota: --style "{style}" anula a --theme "{theme}"',
    'render.config_unreadable' => 'archivo de configuración no legible: {path}',
    'render.config_too_large' => 'el archivo de configuración supera los {limit} bytes: {path}',
    'render.config_invalid' => 'el archivo de configuración no es un objeto JSON válido: {path} ({error})',
    'render.config_unknown_key' => 'claves desconocidas en el archivo de configuración {path}: {keys}',
    'render.config_bad_value' => 'valor no válido de {key} en {path}: se esperaba {expected}',
    'render.theme_config_unreadable' => 'configuración del tema no legible: {path}',
    'render.theme_config_too_large' => 'la configuración del tema supera los {limit} bytes: {path}',
    'render.theme_config_unrecognized' => 'la configuración del tema no coincide con el esquema plano ni con el de glamour: {path}',
    'glamour.decoration_unsafe' => 'el campo {slot} del tema solo puede contener saltos de línea, tabulaciones y espacios',
    'render.no_input_tty' => 'sin entrada: indique un archivo, envíe Markdown por la entrada estándar o ejecute con --help',
    'render.no_input_empty' => 'sin entrada: la entrada estándar está vacía',
    'render.stdin_label' => 'entrada estándar',
    'render.pager_needs_tty' => 'el paginador necesita una terminal; renderizad a la salida estándar sin -p',
    'render.file_missing' => 'no se puede abrir {path}: el archivo no existe',
    'render.file_is_directory' => 'no se puede abrir {path}: es un directorio',
    'render.file_unreadable' => 'no se puede abrir {path}: no se puede leer',
    'render.binary_input' => 'se rechaza renderizar {path}: no es un archivo de texto',
    'render.input_too_large' => 'la entrada supera los {limit} bytes: {path}',
    'render.output_truncated' => 'la salida supera los {limit} bytes: se descartaron {dropped} bytes',
    'render.pathological_input' => 'se rechaza renderizar {path}: serie de delimitadores de énfasis de más de {run} caracteres',
    'render.fetch_failed' => 'no se puede obtener {url}: {reason}',
    'render.directory_empty' => 'no hay documento Markdown en {path}: se buscó README.md, README.markdown, index.md o un único *.md',
    'render.directory_ambiguous' => 'no hay un único documento en {path}: se encontró {found} — indique uno explícitamente',
    'render.directory_chosen' => 'renderizando {chosen} del argumento de directorio {path}',
    'render.width_invalid' => 'valor de --width no válido: {value} (se esperaba un entero entre 0 y 9999; 0 desactiva el ajuste de línea)',
    'render.expected_non_empty_string' => 'una cadena no vacía',
    'render.expected_width_range' => 'un entero entre 0 y 9999',
    'render.expected_boolean' => 'un valor booleano',
    'render.expected_keymap_object' => 'un objeto de pares acción: combinación',
    'render.expected_chord_form' => 'una combinación como "x", "ctrl-x" o "alt-x"',
];
