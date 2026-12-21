<?php

/**
 * Turkish translations for candy-minesweeper.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'board.too_small' => 'tahta çok küçük',
    'board.minecount_out_of_range' => 'mayın sayısı aralık dışında',
    'board.rows_shape_mismatch' => 'ızgara verileri {width}×{height} tahtasıyla eşleşmiyor',
    'custom.min_rows' => 'satırlar en az 2 olmalı',
    'custom.min_cols' => 'sütunlar en az 2 olmalı',
    'custom.max_rows' => 'satırlar en fazla 50 olmalı',
    'custom.max_cols' => 'sütunlar en fazla 50 olmalı',
    'custom.min_mines' => 'en az 1 mayın gerekli',
    'custom.max_mines' => 'çok fazla mayın — güvenli bir başlangıç alanı bırakın',
    'custom.min_area'            => 'özel tahta en az 10 hücre gerektirir (satır × sütun)',
    'custom.label' => '{width}×{height} · {mines} mayın',
    'ui.status' => 'mayın: {mines}  ·  bayrak: {flags}  ·  kalan: {remaining}  ·  süre: {time}',
    'ui.status_stats' => '{preset}  ·  bayrak: {flags}  ·  kalan: {remaining}  ·  süre: {time}  ·  en iyi: {best}',
    'ui.preset_easy' => 'kolay',
    'ui.preset_standard' => 'standart',
    'ui.preset_medium' => 'orta',
    'ui.preset_expert' => 'uzman',
    'ui.boom' => '💥 bum — yeniden başlatmak için r · başka tahta için n',
    'ui.cleared' => '★ tamamlandı — tekrar oynamak için r · başka tahta için n',
    'ui.help_rules' => 'sayı yakındaki mayındır · şüpheliye bayrak · kazanmak için hepsini aç',
    'ui.help_moves' => '↑ ↓ ← → / hjkl  hareket  ·  space / enter  aç',
    'ui.help_board' => 'sol tık  aç · f / sağ tık  bayrak/? · c / orta tık  çevreyi aç',
    'ui.help_loss' => '{mark} yanlış bayrak · * kaçırılan mayın',
    'ui.help_session' => 'r  yeniden · n  yeni · S  kaydet · L  yükle · q / Esc / Ctrl+C  çık',
    'ui.saved' => 'Oyun kaydedildi',
    'ui.restarted' => 'Tahta yeniden başlatıldı',
    'ui.loaded' => 'Oyun yüklendi',
    'ui.no_save' => 'Yüklenecek kayıt yok',
    'ui.load_refused' => 'Kayıt reddedildi (okunamıyor veya değiştirilmiş)',
    'ui.save_failed' => 'Kaydetme başarısız',
    'ui.chord_not_ready' => 'çevre açma için bayraklar sayıyla eşit olmalı',
    'ui.confirm_quit' => 'çıkmak için tekrar q tuşuna bas — oyun kaydedilmedi',
    'ui.resume' => 'Bir kayıt bekliyor — yüklemek için L tuşuna bas',
    'ui.game_over' => 'Oyun bitti — yeniden başlatmak için r tuşuna bas',
    'ui.flags_full' => 'Tüm bayraklar yerleştirildi',
    'ui.new_best' => 'YENİ REKOR',
    'ui.beat_best' => '{prev} → YENİ REKOR',
    'ui.picker_title' => 'bir tahta seç',
    'ui.picker_custom' => 'özel',
    'ui.picker_hint' => '1-4 başlat · c özel tahta · q / Esc geri',
    'ui.picker_tally' => '{games} oynandı · {wins} kazanıldı · {rate}%',
    'ui.form_width' => 'genişlik',
    'ui.form_height' => 'yükseklik',
    'ui.form_mines' => 'mayın',
    'ui.form_hint' => 'rakam gir · Tab sonraki · mayında Enter başlat · Esc geri',
    'ui.fit_notice' => 'candy-minesweeper {need} satır yüksekliğinde bir terminal ister; bu terminal {have} satır. Pencereyi büyüt — oyun sığdığı anda devam eder. q çıkar, n daha küçük tahta için.',
    'ui.fit_notice_cols' => 'candy-minesweeper {need} sütun genişliğinde bir terminal ister; bu terminal {have} sütun. Pencereyi büyüt — oyun sığdığı anda devam eder. q çıkar, n daha küçük tahta için.',
];
