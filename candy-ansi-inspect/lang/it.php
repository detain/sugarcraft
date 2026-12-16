<?php

/**
 * Italian translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Uso: candy-ansi-inspect [file]...\n  oppure:  cmd | candy-ansi-inspect\n  oppure:  candy-ansi-inspect [--help | -h]\n  oppure:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nOpzioni:\n      --json          riporta i segmenti come array JSON\n      --show-offsets  prefissa ogni riga del report con il suo offset in byte\n      --version       mostra le informazioni sulla versione ed esce\n  -h, --help          mostra questo aiuto ed esce",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: impossibile leggere: {path}",
    'cli.wrapper_note' => "  (i wrapper di flusso come php:// o data:// non sono accettati)",
    'cli.pty_unavailable' => "candy-ansi-inspect: impossibile avviare un pseudo terminale: {reason}",
];
