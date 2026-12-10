<?php

/**
 * Arabic translations for candy-ansi-inspect.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.usage' => "الاستخدام: candy-ansi-inspect [ملف]...\n  أو:  cmd | candy-ansi-inspect\n  أو:  candy-ansi-inspect [--help | -h]",
    'cli.bulk_header' => "==> {path} <==",
    'cli.not_a_file' => "candy-ansi-inspect: لا يمكن قراءة المسار: {path}",
    'cli.wrapper_note' => "  (مغلفات التدفق مثل php:// أو data:// غير مقبولة)",
    'cli.pty_unavailable' => "candy-ansi-inspect: لا يمكن بدء طرفية وهمية: {reason}",
];
