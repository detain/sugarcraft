<?php

/**
 * Traditional Chinese translations for candy-flappy. Keys mirror en.php
 * exactly; {placeholder} tokens, key names and separators are contract
 * (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => '得分: {score}',
    'ui.best'                => ' 紀錄: {best}',
    'ui.new_best'            => ' 🏆 新紀錄: {best}',
    'ui.plain_new_best'      => ' 新紀錄: {best}',
    'ui.crash_full'          => '💥 {why} — 按 r 重新開始 · 按 q 退出',
    'ui.crash_short'         => '💥 {why} — r 重新開始 · q 退出',
    'ui.crash_floor'         => 'r 重新開始 · q 退出',
    'ui.crash_cause_floor'   => '💥 {why} · r 重新開始',
    'ui.ready_full'          => '空格/⏎/↑/w 開始 · q 退出',
    'ui.ready_short'         => '空格開始 · q 退出',
    'ui.live_full'           => '空格/⏎/↑/w 拍翅 · r 重新開始 · q 退出',
    'ui.live_short'          => '空格拍翅 · q 退出',
    'ui.plain_crash_full'    => 'x {why} - 按 r 重新開始 - 按 q 退出',
    'ui.plain_crash_short'   => 'x {why} - r 重新開始 - q 退出',
    'ui.plain_crash_floor'   => 'r 重新開始 - q 退出',
    'ui.plain_crash_cause_floor' => 'x {why} - r 重新開始',
    'ui.why_splat'            => '撞上了',
    'ui.why_ceiling'          => '撞到天花板',
    'ui.why_ground'           => '撞到地面',
    'ui.why_pipe'             => '撞到水管',
    'ui.plain_why_splat'      => '撞上了',
    'ui.plain_why_ceiling'    => '撞到天花板',
    'ui.plain_why_ground'     => '撞到地面',
    'ui.plain_why_pipe'       => '撞到水管',
    'ui.plain_ready_full'    => '空格/Enter/up/w 開始 . q 退出',
    'ui.plain_ready_short'   => '空格開始 . q 退出',
    'ui.plain_live_full'     => '空格/Enter/up/w 拍翅 . r 重新開始 . q 退出',
    'ui.plain_live_short'    => '空格拍翅 . q 退出',
    'ui.quit_hint' => '按 q 退出。',
    'ui.quarantine'           => '⚠ 先前的排行榜無法讀取 — 已儲存為 {file}',
    'ui.plain_quarantine'     => 'x 先前的排行榜無法讀取 - 已儲存為 {file}',
    'notty.line1'            => 'candy-flappy 需要一個能呈現其輸出的終端機。',
    'notty.line2'            => 'stdout 不是互動式終端機，或偵測到 TERM=dumb。',
    'size.notice'            => 'candy-flappy 需要 {need} 的終端機；目前為 {have}。',
    'size.resume'            => '調整視窗大小，遊戲就會在此繼續。',
    'config.no_dir'          => '找不到設定檔所在的位置 — 請將 $HOME 或 $XDG_CONFIG_HOME 指向你的設定目錄。',
    'config.problem'         => '{path} 中：{detail}',
    'bin.usage'              => "candy-flappy — 面向終端機的 Flappy Bird 風格遊戲\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\n空格/回車/上/w 拍翅 · r 重新開始 · q/Esc 退出 — 需要 62x21 終端機",
    'bin.unknown_argument'   => 'candy-flappy: 未知參數: {arg}',
    'bin.missing_extensions' => 'candy-flappy: 缺少必需的 PHP 擴充功能: {list}',
    'bin.no_tty'             => "candy-flappy: 這個遊戲需要在 stdout 上使用互動式終端機。\n請在終端機視窗中執行，或設定 FORCE_COLOR=1 以刻意繪製到管線。",
    'bin.keys_ignored'       => 'candy-flappy: 已忽略鍵位檔案: {problem}',
    'bin.new_best'           => 'candy-flappy: 新紀錄 — {score}',
];
