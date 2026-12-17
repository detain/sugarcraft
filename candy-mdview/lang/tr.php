<?php

/**
 * Turkish translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => 'bilinmeyen tema: {name} — JSON stil dosyaları --theme-config ile yüklenir',
    'render.style_overrides_theme' => 'not: --style "{style}", --theme "{theme}" seçeneğini geçersiz kılıyor',
    'render.config_unreadable' => 'yapılandırma dosyası okunamıyor: {path}',
    'render.config_too_large' => 'yapılandırma dosyası {limit} baytı aşıyor: {path}',
    'render.config_invalid' => 'yapılandırma dosyası geçerli bir JSON nesnesi değil: {path} ({error})',
    'render.config_unknown_key' => 'yapılandırma dosyasında bilinmeyen anahtarlar: {path}: {keys}',
    'render.config_bad_value' => '{path} içinde geçersiz {key} değeri: beklenen {expected}',
    'render.theme_config_unreadable' => 'tema yapılandırması okunamıyor: {path}',
    'render.theme_config_too_large' => 'tema yapılandırması {limit} baytı aşıyor: {path}',
    'render.theme_config_unrecognized' => 'tema yapılandırması düz şemayla da glamour şemasıyla da eşleşmiyor: {path}',
    'glamour.decoration_unsafe' => 'tema alanı {slot} yalnızca satır sonu, sekme ve boşluk içerebilir',
    'render.no_input_tty' => 'girdi yok: bir dosya belirtin, Markdown\'ı standart girdiye yönlendirin veya --help ile çalıştırın',
    'render.no_input_empty' => 'girdi yok: standart girdi boş',
    'render.stdin_label' => 'standart girdi',
    'render.pager_needs_tty' => 'sayfalayıcı bir terminal ister; -p olmadan standart çıktıya işleyin',
    'render.file_missing' => '{path} açılamadı: dosya yok',
    'render.file_is_directory' => '{path} açılamadı: bir dizin',
    'render.file_unreadable' => '{path} açılamadı: dosya okunamıyor',
    'render.binary_input' => '{path} işlemesi reddedildi: metin dosyası değil',
    'render.input_too_large' => 'girdi {limit} baytı aşıyor: {path}',
    'render.output_truncated' => 'çıktı {limit} baytı aşıyor: {dropped} bayt atıldı',
    'render.pathological_input' => '{path} işlemesi reddedildi: {run} karakterden uzun vurgu ayırıcısı dizisi',
    'render.fetch_failed' => 'alınamadı {url}: {reason}',
    'render.directory_empty' => '{path} içinde Markdown belgesi yok: README.md, README.markdown, index.md veya tek bir *.md arandı',
    'render.directory_ambiguous' => '{path} içinde tek belge yok: bulunan {found} — birini açıkça verin',
    'render.directory_chosen' => 'dizin argümanı {path} içinden {chosen} işleniyor',
    'render.width_invalid' => 'geçersiz --width değeri: {value} (0 ile 9999 arasında tam sayı beklendi; 0 sarmalamayı kapatır)',
    'render.expected_non_empty_string' => 'boş olmayan bir dize',
    'render.expected_width_range' => '0-9999 arasında bir tam sayı',
    'render.expected_boolean' => 'bir mantıksal değer',
    'render.expected_keymap_object' => 'eylem: kısayol çiftlerinden oluşan bir nesne',
    'render.expected_chord_form' => '"x", "ctrl-x" veya "alt-x" gibi bir kısayol',
];
