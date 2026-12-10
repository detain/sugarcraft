<?php

/**
 * Turkish translations for candy-kv.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'database.entry_unreadable' => 'Kayıt yazıldı ancak artık okunamıyor (süresi doldu, silindi veya bozuk)',
    'store.cannot_read'         => 'Dosya okunamıyor: {path}',
    'cli.usage_set'             => 'Kullanım: {bin} set <anahtar> [değer] [--ttl SECONDS] [--binary|--text]',
    'cli.usage_get'             => 'Kullanım: {bin} get <anahtar> [--sanitize]',
    'cli.usage_delete'          => 'Kullanım: {bin} delete <anahtar>',
    'cli.usage_import'           => 'Kullanım: {bin} import <json|yaml|yml> <yol> [--no-atomic] [--if-exists=MODE] [--max-bytes=N]',
    'cli.usage_export'            => 'Kullanım: {bin} export <json|yaml|yml> [veritabanı] [desen]',
    'cli.deleted_n'             => '{count} kayıt silindi.',
    'cli.unknown_command'       => 'Bilinmeyen komut: {cmd}',
    'cli.deleted_none'           => 'Hiçbir şey silinmedi: "{key}" ile eşleşen kayıt yok.',
    'cli.dryrun_none'            => 'Hiçbir şey silinmeyecek: "{key}" ile eşleşen kayıt yok.',
    'cli.pattern_not_supported'  => 'get tam bir anahtar ister, desen değil. Glob desenleri için "{bin} list <pattern>" kullanın.',
    'cli.db_deleted'             => 'Veritabanı "{name}" silindi.',
    'cli.db_not_found'           => 'Veritabanı bulunamadı: {db}',
    'cli.db_did_you_mean'        => '\'{db}\' veritabanını mı kastettiniz?',
    'store.did_you_mean'         => 'Anahtar bulunamadı; \'{key}\' mi demek istediniz?',
    'cli.key_not_found'          => 'Anahtar bulunamadı: {key}',
    'cli.deleted_one'            => '1 kayıt silindi.',
    'cli.imported_one'           => '1 kayıt içe aktarıldı.',
    'cli.imported_n'             => '{count} kayıt içe aktarıldı.',
    'cli.overwrote_one'          => '1 kayıt üzerine yazıldı.',
    'cli.overwrote_n'            => '{count} kayıt üzerine yazıldı.',
    'cli.would_delete_one'       => '1 kayıt silinecek.',
    'cli.would_delete_n'         => '{count} kayıt silinecek.',
    'cli.pruned_n'               => '{count} süresi dolmuş kayıt kaldırıldı.',
    'cli.pruned_one'             => '1 süresi dolmuş kayıt kaldırıldı.',
    'cli.pruned_none'            => 'Kaldırılacak süresi dolmuş kayıt yok.',
    'cli.encrypt_no_key'         => 'Sistem anahtar deposunda candy-kv şifreleme sırrı yok; kaydetmek için README dosyasına bakın.',
    'cli.encrypt_no_openssl'     => 'Bu PHP OpenSSL desteğine sahip değil, değerler mühürlenemez.',
    'cli.sealed_none'            => 'Mühürlenecek düz metin kayıt yok.',
    'cli.sealed_one'             => '1 kayıt mühürlendi.',
    'cli.sealed_n'               => '{count} kayıt mühürlendi.',
    'cli.would_seal_one'         => '1 kayıt mühürlenecek.',
    'cli.would_seal_n'           => '{count} kayıt mühürlenecek.',
    'cli.already_sealed_one'     => 'Zaten mühürlü: 1 kayıt.',
    'cli.already_sealed_n'       => 'Zaten mühürlü: {count} kayıt.',

];
