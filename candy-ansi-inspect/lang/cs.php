<?php

/**
 * Czech translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Použití: candy-ansi-inspect [soubor]...\n  nebo:  cmd | candy-ansi-inspect\n  nebo:  candy-ansi-inspect [--help | -h]\n  nebo:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nVolby:\n      --json          vypíše segmenty jako pole JSON\n      --show-offsets  před každý řádek hlášení přidá jeho bajtový offset\n      --version       vypíše informace o verzi a skončí\n  -h, --help          vypíše tuto nápovědu a skončí",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: nelze číst: {path}",
    'cli.wrapper_note' => "  (proudové obálky jako php:// nebo data:// nejsou přijímány)",
    'cli.pty_unavailable' => "candy-ansi-inspect: nelze spustit pseudoterminál: {reason}",
];
