<?php

/**
 * Turkish translations for sugar-markdown.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'theme.read_failed'            => 'tema dosyası okunamadı: {path}',
    'theme.file_too_large'         => 'tema dosyası {bytes} bayt üst sınırını aşıyor: {path}',
    'theme.json_invalid'           => 'tema dosyasında geçersiz JSON',
    'theme.json_object'            => 'tema JSON\'u bir nesneye dönüştürülmelidir',
    'theme.bad_color'              => 'geçersiz renk tanımı: {spec}',
    'renderer.unknown_style'       => 'bilinmeyen standart stil: {name} — {styles}',
    'renderer.stream_invalid'      => 'write() bir akış kaynağı gerektirir',
    'renderer.stream_not_writable' => 'write() yazılabilir bir akış gerektirir; "{mode}" kipi alındı',
    'renderer.write_failed'        => 'akışa {bytes} bayt yazılamadı',
    'renderer.chunk_invalid'       => 'stream() parçaları dize olmalıdır',
    'sink.closed'                  => 'sink kapatıldı',
    'sink.parent_missing'          => 'çıkış dizini mevcut değil: {dir}',
    'sink.path_unwritable'         => 'çıkış yolu yazılabilir değil: {path}',
    'sink.open_failed'             => 'çıkış yolu açılamadı: {path}',
    'sink.flush_failed'            => 'çıkış akışı boşaltılamadı',
    'writer.feed_after_close'      => 'close() sonrasında feed() çağrıldı — yazıcı tamamlandı',
    'blockstack.pop_empty' => 'blok yığını boş',
    'theme.mapper_not_style' => 'Theme::mapStyles(), eşleyicinin bir Style döndürmesini bekliyor, alınan: {type}',
    'theme.with_slot_not_style' => 'Theme::with(): "{slot}" bir Style yuvası değil; geçerli yuvalar: {slots}',
    'theme.marker_format_invalid' => 'Theme::orderedListMarkerFormat "{format}" tek bir tam sayı için kullanılabilir bir sprintf biçimi değil: {error}',
    'fold.marker' => '▸ daraltıldı',
    'glamour.value_too_large' => 'tema {key} en fazla {limit} değerini aşıyor',
];
