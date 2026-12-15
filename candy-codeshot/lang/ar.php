<?php

/**
 * Arabic translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: خيار غير معروف '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: وسيط غير متوقع '{arg}' - ملف إدخال واحد كحد أقصى",
    'cli.unknown_theme'         => "candy-codeshot: سمة غير معروفة '{name}'. المعروفة: dark, light, dracula, tokyo-night, nord أو مسار ملف سمة JSON",
    'cli.theme_file_unreadable' => "candy-codeshot: تعذر قراءة ملف السمة '{path}' كسمة JSON صالحة",
    'cli.theme_not_regular_file'  => "candy-codeshot: مسار السمة '{path}' ليس ملفًا منتظمًا",
    'cli.theme_too_large'         => "candy-codeshot: ملف السمة '{path}' يتجاوز حد {limit} بايت؛ تم رفض التحميل",
    'cli.theme_no_recognized_keys' => "candy-codeshot: ملف السمة '{path}' لا يحتوي على أي مفاتيح يتعرف إليها أي من نمطي السِمات؛ سيُعرض باستخدام الإعدادات المدمجة",
    'cli.unknown_window_style'  => "candy-codeshot: نمط نافذة غير معروف '{style}'. المعروفة: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: صيغة غير معروفة '{format}'. المعروفة: svg, png",
    'cli.gd_required'           => 'candy-codeshot: امتداد gd مطلوب لإخراج PNG',
    'cli.gd_image_failed'       => 'candy-codeshot: تعذر إنشاء الصورة',
    'cli.gd_write_failed'       => 'candy-codeshot: تعذر كتابة ملف PNG',
    'cli.font_not_found'        => "candy-codeshot: لم يتم العثور على ملف الخط: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' ليس ملف خط صالح (المتوقع TTF أو OTF أو WOFF أو WOFF2)",
    'cli.bad_highlight'         => "candy-codeshot: صيغة تظليل غير صالحة '{format}'. استخدم البداية:النهاية (مثل 3:7) أو البداية:النهاية:#اللون (مثل 3:7:#fffbe6)",
    'cli.read_failed'           => "candy-codeshot: تعذر قراءة الإدخال من '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: تعذر قراءة stdin',
    'cli.input_too_large'       => 'candy-codeshot: يتجاوز الإدخال حد {limit}؛ تم رفض القراءة',
    'cli.path_outside_cwd'      => "candy-codeshot: المسار '{path}' يقع خارج مجلد العمل الحالي (استخدم --unsafe-paths للسماح)",
    'cli.write_failed'          => "candy-codeshot: تعذر الكتابة إلى '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} يتطلب قيمة",
    'cli.bad_number'            => "candy-codeshot: {option} يتوقع عددًا صحيحًا غير سالب، وقد وصل '{value}'",
    'cli.png_ignores'           => "candy-codeshot: إخراج PNG يتجاهل خيارات SVG فقط: {options} (استخدم --format svg)",
    'cli.highlight_rejected'    => "candy-codeshot: رفض التظليل '{spec}': {reason}",
    'cli.format_mismatch'       => "candy-codeshot: صيغة الإخراج '{format}' لا تطابق امتداد '{path}'",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - يعرض الشفرة أو مخرجات الطرفية كلقطة SVG أو PNG

طريقة الاستخدام:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

قيم الخيارات هي وسائط منفصلة: "--theme dracula" وليس "--theme=dracula"
(صيغة "=" تُرفض كخيار غير معروف).

الخيارات:
  --theme <اسم|ملف>       اسم السمة (dark, light, dracula, tokyo-night, nord) أو ملف سمة JSON (الافتراضي: dark)
  --padding <n>           الحشوة حول المحتوى (الافتراضي: 24)
  --no-window             إخفاء زخرفة النافذة (أضواء المرور، شريط العنوان)
  --no-shadow             تعطيل الظل
  --no-border             إخفاء الإطار
  --line-numbers          إظهار أرقام الأسطر
  --border-radius <n>     نصف قطر الزوايا (الافتراضي: 8؛ SVG فقط)
  --window-style <style>  نمط النافذة: macos, windows-terminal, iterm, hyper, none (الافتراضي: macos)
  --ligatures             تفعيل الوصلات الخطية (font-variant-ligatures: normal؛ SVG فقط)
  --font <path>           مسار ملف خط TTF/OTF/WOFF/WOFF2 لتضمينه في SVG (SVG فقط)
  --unsafe-paths          السماح بمسارات الإدخال/--font/--output/--theme خارج مجلد العمل
  --highlight <start:end[:color]>
                          تظليل الأسطر start:end بلون اختياري (اللون الافتراضي: لون التظليل في السمة؛ SVG فقط)
  --format <svg|png>      صيغة الإخراج (الافتراضي: svg؛ png تتطلب ext-gd)
  -t, --type <lang>       فرض لغة تظليل الصيغة (الافتراضي: اسم الملف، shebang، المحتوى)
  -o, --output <path>     كتابة الإخراج إلى ملف بدلًا من stdout
  -h, --help              عرض رسالة المساعدة هذه
  -v, --version           عرض الإصدار والخروج

ملاحظات:
  يجب أن تبقى مسارات الإدخال و--font و--output و--theme داخل مجلد العمل الحالي ما لم تُعطَ
  --unsafe-paths. إخراج PNG يتجاهل خيارات SVG فقط أعلاه ويعلن عن كل خيار متروك
  على stderr. يُرفض تنسيق PNG بدون ملف --output عندما يكون stdout
  طرفية؛ وتطبع قراءة stdin التفاعلية تنبيهاً وتنتظر Ctrl-D.
  يسمّي "-" المفرد stdin (وهو الوضع الافتراضي عند غياب الملف أصلًا)؛ وينهي "--" المفرد تحليل الخيارات،
  فيصبح كل رمز بعده وسيطًا. وتُقارَن قيم theme وwindow-style دون تمييز لحالة الأحرف أو الخطوط السفلية.

رموز الخروج:
  0  نجاح
  1  خطأ إدخال/إخراج (تعذر قراءة الإدخال، تعذر كتابة الإخراج، autoload مفقود)
  2  خطأ استخدام أو إدخال (علامة غير معروفة، قيمة مفقودة، رقم غير صالح، سمة أو تنسيق أو نمط غير معروف، مسار أو خط مرفوض، تظليل مرفوض، إدخال من مجلد، إدخال يتجاوز الحد، غياب ext-gd، رفض PNG إلى الطرفية، رفض أثناء العرض)

أمثلة:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: مسار الإدخال "{path}" دليل - مرر ملفًا أو ادخل عبر stdin',
    'cli.png_to_tty'            => 'candy-codeshot: رفض كتابة بايتات PNG أولية إلى الطرفية (استخدم --output <file.png>)',
    'cli.stdin_tty'             => 'candy-codeshot: القراءة من stdin - مرر ملفًا أو ادخل البيانات (Ctrl-D للإنهاء)',
    'cli.render_failed'         => 'candy-codeshot: فشل العرض: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: مخرج {format} كبير جدًا ({width} x {height} = {pixels} بكسل؛ الحد {cap}). قلل المحتوى أو الحشو أو عدد الأسطر.',
    'cli.font_too_large'        => 'candy-codeshot: ملف الخط كبير جدًا للتضمين: {size} بايت تتجاوز حد {cap} ({path})',
];
