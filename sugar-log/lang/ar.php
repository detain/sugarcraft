<?php

/**
 * Arabic translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'سجل致命的: {message}',
    'logger.invalid_stream' => 'يجب أن يكون التدفق موردًا صالحًا',
    'logger.unwritable_stream' => 'التدفق غير قابل للكتابة',
    'logger.unwritable_path' => "مسار السجل '{path}' ليس ملفًا عاديًا",
    'psrbridge.not_string' => 'يجب أن تكون درجة السجل إحدى ثوابت PSR-3 LogLevel؛ المستلم {got}',
    'psrbridge.unknown_level' => 'درجة سجل غير معروفة \'{level}\'; المتوقع إحدى ثوابت PSR-3 LogLevel',
    'parts.unknown' => 'جزء (أجزاء) غير معروف من سطر السجل: {parts}',
    'parts.duplicate' => 'جزء (أجزاء) مكرر من سطر السجل: {parts}',
    'log.fatal_error' => 'خطأ قاتل',
    'log.fatal_parse' => 'خطأ تحليل',
    'log.fatal_core' => 'خطأ النواة',
    'log.fatal_compile' => 'خطأ ترجمة',
    'log.fatal_user' => 'خطأ المستخدم',
    'log.fatal_shutdown' => 'خطأ الإيقاف',
    'logger.unopenable_stream' => 'لا يمكن فتح ملف السجل \'{path}\'',
    'reader.negative_count' => 'يجب أن يكون عدد الأسطر صفرًا أو أكثر؛ القيمة {count}',
    'reader.unreadable' => 'لا يمكن قراءة ملف السجل \'{path}\'',
    'rotator.non_positive_bytes' => 'يجب أن تكون حدود البايات للتدوير أكبر من صفر؛ القيمة {value}',
    'rotator.negative_keep' => 'يجب أن يكون عدد النسخ المحتفظ بها عند التدوير صفرًا أو أكثر؛ القيمة {value}',
    'rotator.rotate_failed' => 'لا يمكن تدوير ملف السجل \'{path}\'',
    'viewer.not_positive' => 'يجب أن تكون قيمة {name} أكبر من صفر؛ القيمة {value}',
    'window.growth_too_small' => 'يجب أن تكون قيمة {name} 2 أو أكثر؛ القيمة {value}',
];
