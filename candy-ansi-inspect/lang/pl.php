<?php

/**
 * Polish translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Użycie: candy-ansi-inspect [plik]...\n  lub:  cmd | candy-ansi-inspect\n  lub:  candy-ansi-inspect [--help | -h]\n  lub:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nOpcje:\n      --json          zgłasza segmenty jako tablicę JSON\n      --show-offsets  poprzedza każdy wiersz raportu jego przesunięciem w bajtach\n      --version       wyświetla informacje o wersji i kończy działanie\n  -h, --help          wyświetla tę pomoc i kończy działanie",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: nie można odczytać: {path}",
    'cli.wrapper_note' => "  (opakowania strumienia, takie jak php:// czy data://, nie są akceptowane)",
    'cli.pty_unavailable' => "candy-ansi-inspect: nie można uruchomić pseudoterminela: {reason}",
];
