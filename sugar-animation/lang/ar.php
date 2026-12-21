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

    'ansiart.empty' => 'sugar-animation: سلسلة بايت فارغة، لا شيء للتحليل',
    'ansiart.split_failed' => 'sugar-animation: فشل تقسيم الإطارات (خطأ PCRE)',
    'ansiart.no_renderable' => 'sugar-animation: لم يتم العثور على خلايا قابلة للعرض في سلسلة البايتات',
    'ansiart.too_many_cells' => 'sugar-animation: عدد كبير جدًا من الخلايا (الحد الأقصى {max} خلية)',
    'ansiart.frame_out_of_range' => 'sugar-animation: الإطار {frame} خارج النطاق 0..{max}',
    'artloop.frame_count' => 'sugar-animation: يجب أن يكون ArtLoop frameCount أكبر من أو يساوي 1، القيمة المستلمة {value}',
    'artloop.cycle_overflow' => 'sugar-animation: دورة ArtLoop تفيض إلى مدة غير منتهية (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: دورة ArtLoop لن تتقدم أبدًا (frameSeconds و pauseSeconds صفر كلاهما)',
    'artloop.elapsed_finite' => 'sugar-animation: يجب أن يكون ArtLoop elapsedSeconds منتهيًا، القيمة المستلمة {value}',
    'artloop.elapsed_negative' => 'sugar-animation: يجب أن يكون ArtLoop elapsedSeconds أكبر من أو يساوي 0، القيمة المستلمة {value}',
    'artloop.duration_finite' => 'sugar-animation: يجب أن يكون ArtLoop {name} منتهيًا، القيمة المستلمة {value}',
    'artloop.duration_negative' => 'sugar-animation: يجب أن يكون ArtLoop {name} أكبر من أو يساوي 0، القيمة المستلمة {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary وسم عمق غير معروف \'{tag}\' (المتوقع tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: يجب أن يعيد ArtLibrary عددًا صحيحًا في 0..{max}',
    'player.poll_interval' => 'sugar-animation: يتطلب Player::{method}() فترة استطلاع موجبة منتهية (ثوانٍ) أو null، القيمة المستلمة {value}.',
    'player.poll_delay' => 'sugar-animation: يتطلب Player::withWatch() فترة استطلاع موجبة منتهية (ثوانٍ) أو null؛ أرجعت دالة الإغلاق للتأخير {value}.',
    'player.start_index' => 'sugar-animation: فهرس بدء Player {index} خارج النطاق لعدد {count} إطارًا',
    'player.fixed_fps' => 'sugar-animation: يتطلب Player::withFixedFps() معدل إطارات موجبًا منتهيًا، القيمة المستلمة {value}',
    'player.max_seconds' => 'sugar-animation: يتطلب Player::withMaxSeconds() عدد ثوانٍ موجبًا منتهيًا، القيمة المستلمة {value}',
    'player.loops' => 'sugar-animation: يتطلب Player::withLoops() null أو عدد مرات تشغيل >= 1، القيمة المستلمة {value}',
    'gifencoder.loops_negative' => 'sugar-animation: يتطلب GifEncoder::withLoops() عدد حلقات غير سالب (0 = لا نهائي)، القيمة المستلمة {value}.',
    'gifencoder.loops_max' => 'sugar-animation: يتطلب GifEncoder::withLoops() عدد حلقات لا يتجاوز {max} (حقل NETSCAPE هو 16 بت؛ 0 = لا نهائي)، القيمة المستلمة {value}.',
    'gifencoder.no_frames' => 'sugar-animation: يتطلب GifEncoder::encode() إطارًا واحدًا على الأقل.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() الإطار {index} هو {width}x{height}، لكن يجب أن يطابق كل إطار الإطار الأول ({first}x{second}).',
];
