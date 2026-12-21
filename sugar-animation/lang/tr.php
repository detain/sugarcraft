<?php

/**
 * Turkish translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation: dosya bulunamadı: {path}',
    'decoder.no_gd'              => 'sugar-animation: GIF\'leri çözmek için GD görüntü uzantısını (ext-gd) kurun - .ansi sanat oynatma buna ihtiyaç duymaz',
    'decoder.not_gif'            => 'sugar-animation: GIF dosyası değil',
    'decoder.unreadable'         => 'sugar-animation: dosya okunamıyor: {path}',
    'decoder.input_too_large'    => 'sugar-animation: dosya çok büyük (en fazla {max})',
    'decoder.not_a_file' => 'sugar-animation: bir dosya değil: {path}',
    'decoder.too_many_frames' => 'sugar-animation: çok fazla kare (en fazla {max})',
    'decoder.total_cells_too_large' => 'sugar-animation: toplam hücre bütçesi aşıldı (en fazla {max} hücre)',
    'decoder.grid_too_large'     => 'sugar-animation: hücre ızgarası çok büyük (en fazla {max} hücre)',
    'decoder.grid_too_small'     => 'sugar-animation: hücre ızgara boyutları pozitif olmalı',
    'decoder.truncated'          => 'sugar-animation: eksik GIF',
    'decoder.screen_too_large'   => 'sugar-animation: GIF ekran boyutları en yüksek değeri ({max} piksel) aşıyor',
    'decoder.screen_too_small'   => 'sugar-animation: GIF ekran boyutları pozitif olmalı',
    'artlibrary.not_a_directory' => 'sugar-animation: bir dizin değil: {dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: dizin listelenemiyor: {dir}',
    'ansiart.cannot_read'        => 'sugar-animation: sanat dosyası okunamıyor: {path}',
    'ansiart.read_failed'        => 'sugar-animation: sanat dosyası okunamadı: {path}',
    'player.status' => 'Kare {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => 'Boşluk duraklat   {arrows} Adım   d Ön ayar   q Çık',
    'player.no_frames' => '(kare yok)',
    'player.quit_hint' => 'q Çık',
    'player.playing' => 'oynatılıyor',
    'player.paused' => 'duraklatıldı',
    'player.preset.solid' => 'Dolu',
    'player.preset.density' => 'Yoğunluk',
    'ansiart.too_large' => 'sugar-animation: .ansi girdisi çok büyük (en fazla {max})',
    'ansiart.height_mismatch' => 'sugar-animation: yeniden çizme çerçevesi {declared} satır bildiriyor ama {painted} çiziyor',
];
