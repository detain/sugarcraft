<?php

/**
 * Japanese translations for candy-flappy. Keys mirror en.php exactly;
 * {placeholder} tokens, key names and separators are contract (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => 'スコア: {score}',
    'ui.best'                => ' ベスト: {best}',
    'ui.new_best'            => ' 🏆 ベスト更新: {best}',
    'ui.plain_new_best'      => ' ベスト更新: {best}',
    'ui.crash_full'          => '💥 {why} — r で再起動 · q で終了',
    'ui.crash_short'         => '💥 {why} — r 再起動 · q 終了',
    'ui.crash_floor'         => 'r 再起動 · q 終了',
    'ui.crash_cause_floor'   => '💥 {why} · r 再起動',
    'ui.ready_full'          => 'スペース/⏎/↑/w でスタート · q 終了',
    'ui.ready_short'         => 'スペースでスタート · q 終了',
    'ui.live_full'           => 'スペース/⏎/↑/w はばたく · r 再起動 · q 終了',
    'ui.live_short'          => 'スペースではばたく · q 終了',
    'ui.plain_crash_full'    => 'x {why} - r で再起動 - q で終了',
    'ui.plain_crash_short'   => 'x {why} - r 再起動 - q 終了',
    'ui.plain_crash_floor'   => 'r 再起動 - q 終了',
    'ui.plain_crash_cause_floor' => 'x {why} - r 再起動',
    'ui.why_splat'            => '激突',
    'ui.why_ceiling'          => '天井に衝突',
    'ui.why_ground'           => '地面に衝突',
    'ui.why_pipe'             => '管に衝突',
    'ui.plain_why_splat'      => '激突',
    'ui.plain_why_ceiling'    => '天井に衝突',
    'ui.plain_why_ground'     => '地面に衝突',
    'ui.plain_why_pipe'       => '管に衝突',
    'ui.plain_ready_full'    => 'スペース/Enter/up/w でスタート . q 終了',
    'ui.plain_ready_short'   => 'スペースでスタート . q 終了',
    'ui.plain_live_full'     => 'スペース/Enter/up/w はばたく . r 再起動 . q 終了',
    'ui.plain_live_short'    => 'スペースではばたく . q 終了',
    'ui.quit_hint' => 'q キーで終了します。',
    'ui.quarantine'           => '⚠ 前回のリーダーボードを読み取れませんでした — {file} としてアーカイブしました',
    'ui.plain_quarantine'     => 'x 前回のリーダーボードを読み取れませんでした - {file} としてアーカイブしました',
    'notty.line1'            => 'candy-flappy は出力を描画できるターミナルが必要です。',
    'notty.line2'            => 'stdout が対話型ターミナルでないか、TERM=dumb が検出されました。',
    'size.notice'            => 'candy-flappy には {need} のターミナルが必要です。現在は {have} です。',
    'size.resume'            => 'ウィンドウを広げると、このままゲームが再開します。',
    'config.no_dir'          => '設定ファイルの場所が見つかりません — $HOME または $XDG_CONFIG_HOME を設定ファイルのあるディレクトリに設定してください。',
    'config.problem'         => '{path} — {detail}',
    'bin.usage'              => "candy-flappy — ターミナル用 Flappy Bird 風ゲーム\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\nスペース/Enter/上/w = はばたき · r = リスタート · q/Esc = 終了 — 62x21 のターミナルが必要",
    'bin.unknown_argument'   => 'candy-flappy: 不明な引数: {arg}',
    'bin.missing_extensions' => 'candy-flappy: 必要な PHP 拡張機能が未インストールです: {list}',
    'bin.no_tty'             => "candy-flappy: このゲームは stdout 上で対話型ターミナルを必要とします。\nターミナルウィンドウで実行するか、FORCE_COLOR=1 を設定して意図的にパイプへ描画してください。",
    'bin.keys_ignored'       => 'candy-flappy: キーファイルを無視しました: {problem}',
    'bin.new_best'           => 'candy-flappy: 新記録 — {score}',
];
