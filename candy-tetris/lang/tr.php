<?php

/**
 * Turkish UI strings for candy-tetris.
 *
 * Keys, key order and every {placeholder} / sprintf token mirror
 * lang/en.php, which stays the source of truth. Flag spellings in the
 * usage screen are kept verbatim, so a refusal is never half-translated.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    // Single-player renderer
    'score_card' => 'skor:  {score}
satır: {lines}
seviye: {level}',
    'help_card'  => 'hareket
saat yönünde
ters yönde
180 döndür
yumuşak iniş
sert iniş
bekleme
duraklat
yeniden (sonra)
çık',
    'next_label' => 'sonraki:',
    'hold_label' => 'bekleme:',
    'paused'     => '[ duraklatıldı — devam için {keys} ]',

    // Game-over banner
    'over.title'                => 'OYUN BİTTİ',
    'over.final_score'          => 'son skor: {points}',
    'over.restart_hint'         => 'yeniden başlatmak için {restart} — çıkmak için {quit}',
    'over.reason'               => 'sebep: {reason}',
    'over.reason.spawn_blocked' => 'sonraki parça için yer yok',
    'over.reason.top_out'       => 'yığın tavana ulaştı',
    'over.reason.crushed'       => 'çöp tarafından ezildi',

    // On-frame cues
    'hold_used'  => '(kullanıldı)',
    'combo_line' => 'kombo x%d',
    'b2b_line'   => 'B2B hazır',
    'over.best'    => 'en iyi: {points}',
    'over.new_best' => 'yeni rekor!',
    'over.games' => 'tamamlanan oyunlar: {games}',

    // Versus renderer
    'label.player'   => 'OYUNCU',
    'label.computer' => 'BİLGİSAYAR',
    'win.player'     => 'KAZANDIN!',
    'win.computer'   => 'BİLGİSAYAR KAZANDI!',
    // The versus frame teaches the live keys through the shared
    // help_card column (candy-tetris-015 folded the five-verb roster
    // away); the exchange rule stays a sentence of its own.
    'vs.garbage_rule' => 'temizlenen satırlar rakibe çöp satırı gönderir — her satırda bir boşluk',
    'vs.record' => 'rekor: {wins} galibiyet, {losses} mağlubiyet',
    // Match-strip frame words (candy-tetris-008): the scoreboard
    // labels are catalogue-owned; keep them short — the strip
    // derives its columns from their display widths.
    'vs.strip.you' => 'sen',
    'vs.strip.computer' => 'bilgisayar',
    'vs.strip.score' => 'puan:',
    'vs.strip.lines' => 'satır:',
    'vs.strip.level' => 'seviye:',
    'vs.solo_only.help'    => '[ {keys} yardım yalnızca solo modda — şerit tuşları öğretir ]',
    'vs.solo_only.restart' => '[ canlı yeniden başlatma yalnızca solo modda — {keys} maç bitince başlatır ]',
    'intro.title' => 'candy-tetris oyununa hoş geldin',
    'intro.goal' => 'satırları temizle — tepeye ulaşma',
    'intro.press' => 'oynamak için {keys} tuşuna bas',
    // candy-tetris-006/-095 (tr): the on-ramp advertises the reachable key reference.
    'intro.keys' => 'tuşlar için istediğiniz zaman {keys} tuşuna basın',
    'intro.vs' => 'dövüş modu: candy-tetris -v',
    'key_or' => ' veya ',

    // Launch screen
    'mode.unknown' => 'candy-tetris: bilinmeyen mod "{flag}"',
    'help_text'    => 'candy-tetris - Tetris klonu

Kullanım: candy-tetris [seçenekler]
  (yok)      Tek kişilik oyun
  -v, --vs   Bilgisayara karşı mod
  -h, --help Bu yardımı göster
  --seed=N   Tohum N ile yeniden oynanabilir
  --version  Sürümü yazdır
',
    // candy-tetris-006/-095 (tr): --help keys section header.
    'help.keys' => 'tuşlar:',
    // candy-tetris-006/-095 (tr): the press that closes the key reference.
    'help.close' => 'kapatmak için tekrar {keys} tuşuna basın',
    // candy-tetris-006/-095 (tr): --help terminal floor, numbers read from the Renderer constants.
    'help.floor' => 'çerçeve en az {cols}x{rows} boyutunda bir terminal ister',
    // candy-tetris-006/-095 (tr): compact sidebar pointer replacing the budgeted-out help card.
    'keys.mini' => 'tuşlar: {keys}',
    // candy-tetris-054/-083 (tr): the confirm question for an armed
    // destructive press, naming the live binding.
    'confirm.quit' => 'çıkmak için tekrar {keys} tuşuna basın',
    // candy-tetris-054/-083 (tr): the confirm question for an armed
    // destructive press, naming the live binding.
    'confirm.restart' => 'yeniden başlatmak için tekrar {keys} tuşuna basın',
    // candy-tetris-092/-025 (tr): game-feel moments and the on-frame slot copy.
    'moment.lines.one' => '1 satır!',
    'moment.lines.many' => '{count} satır!',
    'moment.level' => 'seviye {level}!',
    'moment.garbage' => 'gelen çöp!',
    'cli.no_tty' => 'candy-tetris etkileşimli bir terminal gerektirir: onu bir boru veya yönlendirme yerine bir TTY\'den, TERM değeri dumb dışında olacak şekilde çalıştırın.',
    'launch.extras' => 'candy-tetris: yalnızca bir argüman kabul edilir, ama {count} fazla: {list}',
    'score.save.failed' => 'candy-tetris: puanlar kaydedilemedi ({problem})',
    'keys.ignored' => 'candy-tetris: okunamayan tuş dosyası yoksayılıyor ({problem})',
    'scores.ignored' => 'candy-tetris: okunamayan puan dosyası yoksayılıyor ({problem})',
    'config.problem' => '{path} içinde: {detail}',
    'cli.refusal' => 'candy-tetris etkileşimli bir terminal gerektirir (TTY).
Renksiz çalışır: NO_COLOR ayarlayın.',
    'cli.too_small' => 'candy-tetris {size} boyutunda bir terminal ister; bu {actual}.
Pencereyi yeniden boyutlandırın, oyun burada devam eder.',
    'cli.too_small_vs' => 'candy-tetris VS {size} boyutunda bir terminal ister; bu {actual}.
Pencereyi yeniden boyutlandırın, maç burada devam eder.',
];
