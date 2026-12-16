<?php

/**
 * Turkish translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "Kullanım: candy-ansi-inspect [dosya]...\n  veya:  cmd | candy-ansi-inspect\n  veya:  candy-ansi-inspect [--help | -h]\n  veya:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nSeçenekler:\n      --json          parçaları bir JSON dizisi olarak raporlar\n      --show-offsets  her rapor satırının başına bayt konumunu ekler\n      --version       sürüm bilgisini gösterir ve çıkar\n  -h, --help          bu yardımı gösterir ve çıkar",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: okunamıyor: {path}",
    'cli.wrapper_note' => "  (php:// veya data:// gibi akış sarmalayıcıları kabul edilmez)",
    'cli.pty_unavailable' => "candy-ansi-inspect: bir sahte terminal başlatılamıyor: {reason}",
];
