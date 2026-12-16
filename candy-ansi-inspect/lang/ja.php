<?php

/**
 * Japanese translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "用法：candy-ansi-inspect [ファイル]...\n  または：  cmd | candy-ansi-inspect\n  または：  candy-ansi-inspect [--help | -h]\n  または：  candy-ansi-inspect [OPTION]... -- cmd [args...]\nオプション:\n      --json          セグメントを JSON 配列として報告する\n      --show-offsets  各報告行の前にそのバイトオフセットを付与する\n      --version       バージョン情報を表示して終了する\n  -h, --help          このヘルプを表示して終了する",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: 読み取れません：{path}",
    'cli.wrapper_note' => "  (php:// や data:// などのストリームラッパーは使用できません)",
    'cli.pty_unavailable' => "candy-ansi-inspect: 疑似端末を開始できません：{reason}",
];
