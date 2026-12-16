<?php

/**
 * Korean translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "사용법: candy-ansi-inspect [파일]...\n  또는:  cmd | candy-ansi-inspect\n  또는:  candy-ansi-inspect [--help | -h]\n  또는:  candy-ansi-inspect [OPTION]... -- cmd [args...]\n옵션:\n      --json          구역을 JSON 배열로 보고합니다\n      --show-offsets  각 보고서 행 앞에 해당 바이트 오프셋을 붙입니다\n      --version       버전 정보를 출력하고 종료합니다\n  -h, --help          이 도움말을 표시하고 종료합니다",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: 읽을 수 없습니다: {path}",
    'cli.wrapper_note' => "  (php:// 또는 data:// 같은 스트림 래퍼는 허용되지 않습니다)",
    'cli.pty_unavailable' => "candy-ansi-inspect: 가상 터미널을 시작할 수 없습니다: {reason}",
];
