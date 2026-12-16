<?php

/**
 * Traditional Chinese (Taiwan) translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "用法：candy-ansi-inspect [檔案]...\n  或：  cmd | candy-ansi-inspect\n  或：  candy-ansi-inspect [--help | -h]\n  或：  candy-ansi-inspect [OPTION]... -- cmd [args...]\n選項：\n      --json          以 JSON 陣列報告各片段\n      --show-offsets  在每行報告前加上其位元組位移\n      --version       顯示版本資訊並結束\n  -h, --help          顯示此說明並結束",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: 無法讀取：{path}",
    'cli.wrapper_note' => "  (不接受 php:// 或 data:// 等流量包裝器)",
    'cli.pty_unavailable' => "candy-ansi-inspect: 無法啟動偽終端機：{reason}",
];
