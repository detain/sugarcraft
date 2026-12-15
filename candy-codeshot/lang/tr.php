<?php

/**
 * Turkish translations for candy-codeshot.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'cli.unknown_flag'          => "candy-codeshot: bilinmeyen bayrak '{flag}'",
'cli.unexpected_argument'  => "candy-codeshot: beklenmeyen argüman '{arg}' - en fazla bir giriş dosyası verilebilir",
    'cli.unknown_theme'         => "candy-codeshot: bilinmeyen tema '{name}'. Bilinenler: dark, light, dracula, tokyo-night, nord veya bir JSON tema dosyası yolu",
    'cli.theme_file_unreadable' => "candy-codeshot: '{path}' tema dosyası geçerli bir JSON teması olarak okunamadı",
    'cli.theme_not_regular_file'  => "candy-codeshot: tema yolu '{path}' düzenli bir dosya değil",
    'cli.theme_too_large'         => "candy-codeshot: tema dosyası '{path}', {limit} bayt sınırını aşıyor; yükleme reddedildi",
    'cli.theme_no_recognized_keys' => "candy-codeshot: '{path}' tema dosyası tema biçimlerinden hiçbiri tarafından tanınan anahtar taşımıyordu — yerleşik varsayılanlarla oluşturuluyor",
    'cli.unknown_window_style'  => "candy-codeshot: bilinmeyen pencere tarzı '{style}'. Bilinenler: macos, windows-terminal, iterm, hyper, none",
    'cli.unknown_format'        => "candy-codeshot: bilinmeyen biçem '{format}'. Bilinenler: svg, png",
    'cli.gd_required'           => 'candy-codeshot: PNG çıktısı için ext-gd gerekli',
    'cli.gd_image_failed'       => 'candy-codeshot: görüntü oluşturulamadı',
    'cli.gd_write_failed'       => 'candy-codeshot: PNG yazılamadı',
    'cli.font_not_found'        => "candy-codeshot: yazı tipi dosyası bulunamadı: '{path}'",
    'cli.font_invalid'          => "candy-codeshot: '{path}' geçerli bir yazı tipi dosyası değil (TTF, OTF, WOFF veya WOFF2 bekleniyordu)",
    'cli.bad_highlight'         => "candy-codeshot: geçersiz vurgu biçemi '{format}'. Kullanım: baş:bitiş (örn. 3:7) veya baş:bitiş:#renk (örn. 3:7:#fffbe6) kullanın",
    'cli.read_failed'           => "candy-codeshot: girdi okunamadı: '{path}'",
    'cli.read_failed_stdin'     => 'candy-codeshot: stdin okunamadı',
    'cli.input_too_large'       => 'candy-codeshot: giriş {limit} sınırını aşıyor; okuma reddedildi',
    'cli.path_outside_cwd'      => "candy-codeshot: '{path}' geçerli çalışma dizininin dışında (izin vermek için --unsafe-paths kullanın)",
    'cli.write_failed'          => "candy-codeshot: yazılamadı '{path}'",
    'cli.missing_value'         => "candy-codeshot: {option} bir değer bekliyor",
    'cli.bad_number'            => "candy-codeshot: {option} negatif olmayan bir tam sayı bekliyor, alınan '{value}'",
    'cli.png_ignores'           => "candy-codeshot: PNG çıktısı SVG'ye-özel seçenekleri yoksayar: {options} (--format svg kullanın)",
    'cli.highlight_rejected'    => "candy-codeshot: '{spec}' vurgusu reddedildi: {reason}",
    'cli.format_mismatch'       => "candy-codeshot: çıkış biçemi '{format}', '{path}' uzantısıyla eşleşmiyor",
    'cli.usage'                 => <<<'USAGE'
candy-codeshot - kodu veya terminal çıktısını SVG ya da PNG ekran görüntüsü olarak işler

Kullanım:
  echo "hello" | candy-codeshot --theme dracula > out.svg
  candy-codeshot input.txt --theme tokyo-night --no-window --line-numbers

Bayrak değerleri ayrı argümanlardır: "--theme dracula", "--theme=dracula" değil
("=" biçimi bilinmeyen bayrak olarak reddedilir).

Seçenekler:
  --theme <ad|dosya>      Tema adı (dark, light, dracula, tokyo-night, nord) veya JSON tema dosyası (varsayılan: dark)
  --padding <n>           İçerik çevresindeki boşluk (varsayılan: 24)
  --no-window             Pencere süslemelerini gizle (trafik lambaları, başlık çubuğu)
  --no-shadow             Gölgeyi kapat
  --no-border             Çerçeveyi gizle
  --line-numbers          Satır numaralarını göster
  --border-radius <n>     Köşe yarıçapı (varsayılan: 8; yalnız SVG)
  --window-style <tarz>   Pencere tarzı: macos, windows-terminal, iterm, hyper, none (varsayılan: macos)
  --ligatures             Ligatürleri aç (font-variant-ligatures: normal; yalnız SVG)
  --font <yol>            SVG'ye yerleştirilecek TTF/OTF/WOFF/WOFF2 yazı tipi dosyası yolu (yalnız SVG)
  --unsafe-paths          girdi/--font/--output/--theme yollarının CWD dışına çıkmasına izin ver
  --highlight <baş:bitiş[:renk]>
                          baş:bitiş satırlarını isteğe bağlı renkle vurgula (varsayılan renk: temanın vurgu rengi; yalnız SVG)
  --format <svg|png>      Çıkış biçemi (varsayılan: svg; png, ext-gd gerektirir)
  -t, --type <dil>        Sözdizimi vurgulama dilini zorla (varsayılan: dosya adı, shebang, içerik)
  -o, --output <yol>      Çıktıyı stdout yerine dosyaya yaz
  -h, --help              Bu yardım mesajını göster
  -v, --version           Sürümü yaz ve çık

Notlar:
  Girdi, --font, --output ve --theme yolları --unsafe-paths verilmedikçe
  geçerli çalışma dizininin içinde kalmalıdır. PNG çıktısı yukarıdaki yalnız-SVG seçenekleri yoksayar ve
  bıraktığı her birini stderr üzerinde duyurur. stdout bir terminalse
  --output dosyasız PNG reddedilir; etkileşimli stdin okuma bir uyarı
  yazdırır ve Ctrl-D bekler.
  Tek başına "-" stdin'i belirtir (dosya yokken zaten varsayılan); tek başına "--" seçenek
  çözümlemesini bitirir, sonrasında her belirteç bir işlenendir. theme ve window-style değerleri
  büyük/küçük harf ve alt çizgi ayrımı yapılmadan karşılaştırılır.

Çıkış kodları:
  0  başarılı
  1  G/Ç hatası (okunamayan girdi, yazılamayan çıktı, eksik autoload)
  2  kullanım veya girdi hatası (bilinmeyen bayrak, eksik değer, geçersiz sayı, bilinmeyen tema/biçim/stil, reddedilen yol veya yazı tipi, reddedilen vurgu, dizin girdisi, aşırı büyük girdi, eksik ext-gd, terminale PNG reddi, oluşturulma sırasında red)

Örnekler:
  cat script.php | candy-codeshot --theme dracula
  candy-codeshot script.php --theme tokyo-night --line-numbers -o out.svg
  candy-codeshot script.php --window-style none --highlight 3:7
  candy-codeshot notes.md --format png -o notes.png
USAGE,
    'cli.is_directory'          => 'candy-codeshot: girdi yolu "{path}" bir dizin - bir dosya verin veya stdin ile pipe edin',
    'cli.png_to_tty'            => 'candy-codeshot: ham PNG baytları terminale yazılmıyor (--output <dosya.png> kullanın)',
    'cli.stdin_tty'             => 'candy-codeshot: stdin\'den okunuyor - bir dosya verin veya girdi pipe\'layın (bitirmek için Ctrl-D)',
    'cli.render_failed'         => 'candy-codeshot: oluşturulama başarısız: {reason}',
    'cli.pixels_exceeded'       => 'candy-codeshot: {format} çıktısı çok büyük ({width} x {height} = {pixels} piksel; sınır {cap}). İçeriği, dolgu payını veya satır sayısını azaltın.',
    'cli.font_too_large'        => 'candy-codeshot: yazı tipi dosyası yansıtmak için çok büyük: {size} bayt, {cap} sınırını aşıyor ({path})',
];
