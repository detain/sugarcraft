<?php

/**
 * Spanish translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Uso: candy-ansi-inspect [archivo]...\n  o:  cmd | candy-ansi-inspect\n  o:  candy-ansi-inspect [--help | -h]\n  o:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nOpciones:\n      --json          informar los segmentos como una matriz JSON\n      --show-offsets  anteponer a cada línea del informe su desplazamiento en bytes\n      --version       mostrar la información de la versión y salir\n  -h, --help          mostrar esta ayuda y salir",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: no se puede leer: {path}",
    'cli.wrapper_note' => "  (los wrappers de flujo como php:// o data:// no se aceptan)",
    'cli.pty_unavailable' => "candy-ansi-inspect: no se puede iniciar un seudoterminal: {reason}",
];
