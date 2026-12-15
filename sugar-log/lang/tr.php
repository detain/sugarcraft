<?php

/**
 * Turkish translations for sugar-log.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'logger.fatal' => 'öldürücü günlük: {message}',
    'logger.invalid_stream' => 'Akış geçerli bir kaynak olmalıdır',
    'logger.unwritable_stream' => 'Akış yazılabilir değil',
    'logger.unwritable_path' => "Günlük yolu '{path}' düzenli bir dosya değil",
    'psrbridge.not_string' => 'Günlük seviyesi PSR-3 LogLevel sabitlerinden biri olmalı; alınan {got}',
    'psrbridge.unknown_level' => 'Bilinmeyen günlük seviyesi \'{level}\'; PSR-3 LogLevel sabitlerinden biri bekleniyor',
    'parts.unknown' => 'bilinmeyen günlük satırı bölüm(ler)i: {parts}',
    'parts.duplicate' => 'yinelenen günlük satırı bölüm(ler)i: {parts}',
    'log.fatal_error' => 'Ölümcül hata',
    'log.fatal_parse' => 'Ayrıştırma hatası',
    'log.fatal_core' => 'Çekirdek hatası',
    'log.fatal_compile' => 'Derleme hatası',
    'log.fatal_user' => 'Kullanıcı hatası',
    'log.fatal_shutdown' => 'Kapatma hatası',
    'logger.unopenable_stream' => 'günlük dosyası \'{path}\' açılamıyor',
    'reader.negative_count' => 'satır sayısı sıfır veya daha fazla olmalı; alınan {count}',
    'reader.unreadable' => 'günlük dosyası \'{path}\' okunamıyor',
    'rotator.non_positive_bytes' => 'rotasyon bayt sınırı sıfırdan büyük olmalı; alınan {value}',
    'rotator.negative_keep' => 'rotasyonda saklanacak nesil sayısı sıfır veya daha büyük olmalı; alınan {value}',
    'rotator.rotate_failed' => 'günlük dosyası \'{path}\' döndürülemiyor',
    'viewer.not_positive' => '{name} sıfırdan büyük olmalı; alınan {value}',
    'window.growth_too_small' => '{name} en az 2 olmalı; alınan {value}',
];
