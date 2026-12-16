<?php

/**
 * Russian translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Использование: candy-ansi-inspect [файл]...\n  или:  cmd | candy-ansi-inspect\n  или:  candy-ansi-inspect [--help | -h]\n  или:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nПараметры:\n      --json          выводить сегменты в виде массива JSON\n      --show-offsets  добавлять к каждой строке отчёта её смещение в байтах\n      --version       вывести информацию о версии и завершить работу\n  -h, --help          вывести эту справку и завершить работу",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: не удалось прочитать: {path}",
    'cli.wrapper_note' => "  (потоковые обёртки, такие как php:// или data://, не принимаются)",
    'cli.pty_unavailable' => "candy-ansi-inspect: не удалось запустить псевдотерминал: {reason}",
];
