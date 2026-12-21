<?php

/**
 * Turkish translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'sekme indeksi aralık dışında',
    'tabs.neg_width'              => 'sekme genişliği >= 0 olmalıdır',
    'tabs.neg_padding'            => 'sekme etiketi dolgusu >= 0 olmalıdır',
    'tabs.zone_key_empty'         => 'sekme bölgesi anahtarı boş olamaz',
    'tabs.close_glyph_empty'      => 'sekme kapatma simgesi boş olamaz',
    'tabs.scroll_mark_empty'      => 'sekme kaydırma işareti boş olmamalıdır',
    'progress.width_nonneg'       => 'ilerleme genişliği >= 0 olmalıdır',
    'tree.dim_nonneg'             => 'ağaç genişlik/yüksekliği >= 0 olmalıdır',
    'help.width_nonneg'           => 'yardım genişliği >= 0 olmalıdır',
    'stopwatch.interval_positive' => 'stopwatch aralığı > 0 olmalıdır',
    'timer.duration_nonneg'       => 'zamanlayıcı süresi >= 0 olmalıdır',
    'timer.interval_positive'     => 'zamanlayıcı aralığı > 0 olmalıdır',
    'paginator.arabic_format_invalid' => 'Arapça biçim tam olarak iki %d belirteci içermeli (örn. "%d/%d") ve başka % belirteci içermemeli',
    'progress.bad_percent_format' => 'yüzde biçimi tek tamsayılı geçerli bir biçim olmalıdır',
    'progress.bad_value_format' => 'değer biçimi iki tamsayılı geçerli bir biçim olmalıdır',
    'progress.rune_cell_width' => 'çubuk karakterleri tam olarak bir görüntü hücresi genişliğinde olmalıdır',
    'progress.color_func_type' => 'renk işlevi bir renk değeri döndürmeli',
    'progress.percent_scale' => 'yüzde ölçeği hatası: withPercent({value}) 1.0 üzerinde — ölçek 0..1 arasındadır, bu nedenle {value} gibi 0-100 aralığında bir yüzde withPercent({fraction}) anlamına gelir (100e bölün)',
    'tabs.next_tab' => 'sonraki sekme',
    'tabs.prev_tab' => 'önceki sekme',
    'tabs.jump_to' => '{index} numaralı sekmeye git',
    'tabs.close_tab' => 'sekmeyi kapat',
    'timer.paused_tag' => 'duraklatıldı',
    'timer.timeout_tag' => 'zaman aşımı',
    'timer.not_started_tag' => 'başlatılmadı',
    'stopwatch.not_started_tag' => 'başlatılmadı',
    'stopwatch.paused_tag' => 'duraklatıldı',
    'key.bad_binding' => 'geçersiz tuş bağı {key}: küçük harfli tuş adı (ctrl+c, shift+tab, pageup, f5) veya tek yazılabilir karakter kullanın',
    'key.bad_binding_type' => 'tuş bağları dize olmalıdır, alınan tür: {type}',
    'tree.use_branch_for_children' => 'bir düğümün alt düğümleri varsa branch() fabrikasını kullanın',
    'button.pressed' => '{label} etkinleştirildi',
    'rule.length_nonneg' => 'çizgi uzunluğu >= 0 olmalıdır',
    'rule.bad_rune' => 'çizgi karakteri tam olarak bir hücre kaplamalıdır',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'yardım katmanının yüksekliği >= 1 olmalıdır',
    'help_overlay.more_marker' => '… daha fazla …',
    'key_view.bad_columns' => 'tuş görünümü sütunları eylem adı listelerinden oluşan bir liste olmalıdır',
    'key_view.column_size_nonneg' => 'tuş görünümü sütun boyutu >= 0 olmalıdır',

    // Confirm/Confirm.php
    'confirm.word_empty' => 'yazılacak onay sözcüğü boş olamaz',
    'confirm.affirmatives_empty' => 'onay tuşu kümesi en az bir boş olmayan tuş içermelidir',
    'confirm.affirmative_not_string' => 'onay tuşları dize olmalıdır, alınan {type}',
    'confirm.affirmative_not_single_key' => '"{key}" onay tuşu bir karakterden uzun, bu yüzden tek bir tuş basışı onunla asla eşleşemez',
    'confirm.affirmative_whitespace' => 'onay tuşları boşluk olamaz: Boşluk, Enter ve Tab karakter tuşu değildir, bu yüzden bir tuş basışı onlarla asla eşleşemez',
    'confirm.rejected_hint' => '"{typed}", "{word}" ile eşleşmiyor',
];
