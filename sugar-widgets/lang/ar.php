<?php

/**
 * Arabic translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'مؤشر علامة التبويب خارج النطاق',
    'tabs.neg_width'              => 'عرض علامات التبويب يجب أن يكون >= 0',
    'tabs.neg_padding'            => 'حشوة تسمية علامة التبويب يجب أن تكون >= 0',
    'tabs.zone_key_empty'         => 'يجب ألا يكون مفتاح منطقة التبويب فارغًا',
    'tabs.close_glyph_empty'      => 'يجب ألا يكون رمز إغلاق التبويب فارغًا',
    'tabs.scroll_mark_empty'      => 'علامة تمرير علامة التبويب يجب ألا تكون فارغة',
    'progress.width_nonneg'       => 'عرض التقدم يجب أن يكون >= 0',
    'tree.dim_nonneg'             => 'عرض/ارتفاع الشجرة يجب أن يكون >= 0',
    'help.width_nonneg'           => 'عرض المساعدة يجب أن يكون >= 0',
    'stopwatch.interval_positive' => 'فترة stopwatch يجب أن تكون > 0',
    'timer.duration_nonneg'       => 'مدة المؤقت يجب أن تكون >= 0',
    'timer.interval_positive'     => 'فترة المؤقت يجب أن تكون > 0',
    'paginator.arabic_format_invalid' => 'يجب أن يحتوي التنسيق العربي على علامتي %d فقط (مثال: "%d/%d")، دون أي علامات % أخرى',
    'progress.bad_percent_format' => 'يجب أن يكون تنسيق النسبة صالحًا لعدد صحيح واحد',
    'progress.bad_value_format' => 'يجب أن يكون تنسيق القيمة صالحًا لعددين صحيحين',
    'progress.rune_cell_width' => 'يجب أن يكون عرض رموز الشريط خانة عرض واحدة بالضبط',
    'progress.color_func_type' => 'يجب أن ترجع دالة الألوان قيمة لون',
    'progress.percent_scale' => 'خطأ في مقياس النسبة: withPercent({value}) أكبر من 1.0 — المقياس هو 0..1، لذا نسبة من 0-100 مثل {value} تعني withPercent({fraction}) (اقسم على 100)',
    'tabs.next_tab' => 'التبويب التالي',
    'tabs.prev_tab' => 'التبويب السابق',
    'tabs.jump_to' => 'الانتقال إلى التبويب {index}',
    'tabs.close_tab' => 'إغلاق التبويب',
    'timer.paused_tag' => 'متوقف',
    'timer.timeout_tag' => 'انتهى الوقت',
    'timer.not_started_tag' => 'لم يبدأ',
    'stopwatch.not_started_tag' => 'لم يبدأ',
    'stopwatch.paused_tag' => 'متوقف',
    'key.bad_binding' => 'ربط المفاتيح غير صالح "{key}": استخدم اسم مفتاح بأحرف صغيرة (ctrl+c، shift+tab، pageup، f5) أو حرفاً واحداً قابلاً للطباعة',
    'key.bad_binding_type' => 'يجب أن تكون مفاتيح الربط سلاسل نصية، والنوع المستلم هو {type}',
    'tree.use_branch_for_children' => 'عندما يحتوي العقدة على أبناء استخدم المصنع branch()',
    'button.pressed' => 'تم تفعيل {label}',
    'rule.length_nonneg' => 'يجب أن يكون طول الفاصل >= 0',
    'rule.bad_rune' => 'يجب أن يشغل رمز الفاصل خلية واحدة بالضبط',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'يجب أن يكون ارتفاع طبقة المساعدة >= 1',
    'help_overlay.more_marker' => '… المزيد …',
    'key_view.bad_columns' => 'يجب أن تكون أعمدة عرض المفاتيح قائمة من قوائم أسماء الإجراءات',
    'key_view.column_size_nonneg' => 'يجب أن يكون حجم عمود عرض المفاتيح >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'يجب ألا تكون كلمة التأكيد المكتوبة فارغة',
    'confirm.affirmatives_empty' => 'يجب أن تحتوي مجموعة مفاتيح التأكيد على مفتاح واحد غير فارغ على الأقل',
    'confirm.affirmative_not_string' => 'يجب أن تكون مفاتيح التأكيد سلاسل نصية، تم استلام {type}',
    'confirm.affirmative_not_single_key' => 'مفتاح التأكيد "{key}" أطول من حرف واحد، لذا لا يمكن لضغطة مفتاح واحدة أن تطابقه أبدًا',
    'confirm.affirmative_whitespace' => 'يجب ألا تكون مفاتيح التأكيد مسافات بيضاء: المسافة وEnter وTab ليست مفاتيح أحرف، لذا لا يمكن لضغطة مفتاح أن تطابقها أبدًا',
    'confirm.rejected_hint' => '"{typed}" لا يطابق "{word}"',
];
