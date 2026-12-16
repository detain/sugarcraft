<?php

/**
 * Arabic translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "الاستخدام: candy-ansi-inspect [ملف]...\n  أو:  cmd | candy-ansi-inspect\n  أو:  candy-ansi-inspect [--help | -h]\n  أو:  candy-ansi-inspect [OPTION]... -- cmd [args...]\nالخيارات:\n      --json          يعرض المقاطع كصفيفة JSON\n      --show-offsets  يسبق كل سطر من التقرير بإزاحته بالبايت\n      --version       يطبع معلومات الإصدار ويخرج\n  -h, --help          يطبع هذا المساعدة ويخرج",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: لا يمكن قراءة المسار: {path}",
    'cli.wrapper_note' => "  (مغلفات التدفق مثل php:// أو data:// غير مقبولة)",
    'cli.pty_unavailable' => "candy-ansi-inspect: لا يمكن بدء طرفية وهمية: {reason}",
];
