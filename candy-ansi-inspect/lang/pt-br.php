<?php

/**
 * Brazilian Portuguese translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Uso: candy-ansi-inspect [arquivo]...\n  ou:  cmd | candy-ansi-inspect\n  ou:  candy-ansi-inspect [--help | -h]\n  ou:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nOpções:\n      --json          apresenta os segmentos como uma matriz JSON\n      --show-offsets  prefixa cada linha do relatório com seu deslocamento em bytes\n      --version       mostra as informações da versão e sai\n  -h, --help          mostra esta ajuda e sai",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: não foi possível ler: {path}",
    'cli.wrapper_note' => "  (wrappers de stream como php:// ou data:// não são aceitos)",
    'cli.pty_unavailable' => "candy-ansi-inspect: não é possível iniciar um pseudoterminal: {reason}",
];
