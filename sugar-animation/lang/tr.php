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

    'ansiart.empty' => 'sugar-animation: boş bayt dizesi, ayrıştırılacak bir şey yok',
    'ansiart.split_failed' => 'sugar-animation: kare bölme başarısız (PCRE hatası)',
    'ansiart.no_renderable' => 'sugar-animation: bayt dizesinde çizilebilir hücre bulunamadı',
    'ansiart.too_many_cells' => 'sugar-animation: çok fazla hücre (en fazla {max} hücre)',
    'ansiart.frame_out_of_range' => 'sugar-animation: kare {frame}, 0..{max} aralığının dışında',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount >= 1 olmalı, alınan {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop döngüsü sonlu olmayan bir süreye taşıyor (frameCount × frameSeconds + pauseSeconds = {cycle})',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop döngüsü hiç ilerlemezdi (frameSeconds ve pauseSeconds sıfır)',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds sonlu olmalı, alınan {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds >= 0 olmalı, alınan {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} sonlu olmalı, alınan {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} >= 0 olmalı, alınan {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary bilinmeyen derinlik etiketi \'{tag}\' (beklenen tc|256|16)',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng, 0..{max} aralığında bir int döndürmeli',
    'player.poll_interval' => 'sugar-animation: Player::{method}() pozitif sonlu bir yoklama aralığı (saniye) veya null gerektirir, alınan {value}.',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() pozitif sonlu bir yoklama aralığı (saniye) veya null gerektirir; gecikme closure\'ı {value} döndürdü.',
    'player.start_index' => 'sugar-animation: Player başlangıç dizini {index}, {count} kare için aralığın dışında',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() pozitif sonlu fps gerektirir, alınan {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() pozitif sonlu saniye sayısı gerektirir, alınan {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() null veya >= 1 oynatma sayısı gerektirir, alınan {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() negatif olmayan bir döngü sayısı gerektirir (0 = sonsuz), alınan {value}.',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() {max} değerinden büyük olmayan bir döngü sayısı gerektirir (NETSCAPE alanı 16 bit; 0 = sonsuz), alınan {value}.',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() en az bir kare gerektirir.',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() kare {index} {width}x{height}, ancak her kare ilk kareyle ({first}x{second}) eşleşmeli.',
];
