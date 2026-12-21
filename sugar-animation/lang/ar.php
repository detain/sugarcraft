<?php

/**
 * Arabic translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: الملف غير موجود: {path}',
    'decoder.no_gd'              => 'sugar-animation: ثبّت امتداد الصور GD (ext-gd) لفك ترميز GIF - تشغيل فن .ansi لا يحتاجه',
    'decoder.not_gif'            => 'sugar-animation: ليس ملف GIF',
    'decoder.unreadable'         => 'sugar-animation: تعذّرت قراءة الملف: {path}',
    'decoder.input_too_large'    => 'sugar-animation: الملف كبير جدًا (الحد الأقصى {max})',
    'decoder.not_a_file' => 'sugar-animation: ليس ملفًا: {path}',
    'decoder.too_many_frames' => 'sugar-animation: عدد الإطارات كبير جدًا (الحد الأقصى {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: تجاوز إجمالي خلايا الرسم (الحد الأقصى {max} خلية)',
    'decoder.grid_too_large'     => 'sugar-animation: شبكة الخلايا كبيرة جدًا (الحد الأقصى {max} خلية)',
    'decoder.grid_too_small'     => 'sugar-animation: يجب أن تكون أبعاد شبكة الخلايا موجبة',
    'decoder.truncated'          => 'sugar-animation: ملف GIF مبتور',
    'decoder.screen_too_large'   => 'sugar-animation: تتجاوز أبعاد شاشة GIF الحد الأقصى ({max} بكسل)',
    'decoder.screen_too_small'   => 'sugar-animation: يجب أن تكون أبعاد شاشة GIF موجبة',
    'artlibrary.not_a_directory' => 'sugar-animation: ليس دليلًا: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: تعذّر سرد محتوى الدليل: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: تعذّرت قراءة ملف الفن: {path}',
    'ansiart.read_failed'        => 'sugar-animation: فشلت قراءة ملف الفن: {path}',
    'player.status' => 'لقطة {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'مسافة إيقاف   {arrows} خطوة   d نمط   q خروج',
    'player.no_frames' => '(لا توجد لقطات)',
    'player.quit_hint' => 'q خروج',
    'player.playing' => 'قيد التشغيل',
    'player.paused' => 'متوقف مؤقتًا',
    'player.preset.solid' => 'صلب',
    'player.preset.density' => 'كثافة',
    'ansiart.too_large' => 'sugar-animation: إدخال .ansi كبير جدًا (الحد الأقصى {max})',
    'ansiart.height_mismatch' => 'sugar-animation: إطار إعادة الرسم يعلن {declared} صفوف لكنه يرسم {painted}',
];
