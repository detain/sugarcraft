<?php

/**
 * Simplified Chinese translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "用法：candy-ansi-inspect [文件]...\n  或：  cmd | candy-ansi-inspect\n  或：  candy-ansi-inspect [--help | -h]\n  或：  candy-ansi-inspect [OPTION]... -- cmd [args...]\n选项：\n      --json          以 JSON 数组报告各片段\n      --show-offsets  在每行报告前加上其字节偏移\n      --version       显示版本信息并退出\n  -h, --help          显示此帮助并退出",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: 无法读取：{path}",
    'cli.wrapper_note' => "  (不接受 php:// 或 data:// 等流包装器)",
    'cli.pty_unavailable' => "candy-ansi-inspect: 无法启动伪终端：{reason}",
];
