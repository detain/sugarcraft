<?php

/**
 * Simplified Chinese translations for candy-flappy. Keys mirror en.php
 * exactly; {placeholder} tokens, key names and separators are contract
 * (LocaleParityTest).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'ui.score'               => '得分: {score}',
    'ui.best'                => ' 纪录: {best}',
    'ui.new_best'            => ' 🏆 新纪录: {best}',
    'ui.plain_new_best'      => ' 新纪录: {best}',
    'ui.crash_full'          => '💥 {why} — 按 r 重新开始 · 按 q 退出',
    'ui.crash_short'         => '💥 {why} — r 重新开始 · q 退出',
    'ui.crash_floor'         => 'r 重新开始 · q 退出',
    'ui.crash_cause_floor'   => '💥 {why} · r 重新开始',
    'ui.ready_full'          => '空格/⏎/↑/w 开始 · q 退出',
    'ui.ready_short'         => '空格开始 · q 退出',
    'ui.live_full'           => '空格/⏎/↑/w 拍翅 · r 重新开始 · q 退出',
    'ui.live_short'          => '空格拍翅 · q 退出',
    'ui.plain_crash_full'    => 'x {why} - 按 r 重新开始 - 按 q 退出',
    'ui.plain_crash_short'   => 'x {why} - r 重新开始 - q 退出',
    'ui.plain_crash_floor'   => 'r 重新开始 - q 退出',
    'ui.plain_crash_cause_floor' => 'x {why} - r 重新开始',
    'ui.why_splat'            => '撞上了',
    'ui.why_ceiling'          => '撞到天花板',
    'ui.why_ground'           => '撞到地面',
    'ui.why_pipe'             => '撞到水管',
    'ui.plain_why_splat'      => '撞上了',
    'ui.plain_why_ceiling'    => '撞到天花板',
    'ui.plain_why_ground'     => '撞到地面',
    'ui.plain_why_pipe'       => '撞到水管',
    'ui.plain_ready_full'    => '空格/Enter/up/w 开始 . q 退出',
    'ui.plain_ready_short'   => '空格开始 . q 退出',
    'ui.plain_live_full'     => '空格/Enter/up/w 拍翅 . r 重新开始 . q 退出',
    'ui.plain_live_short'    => '空格拍翅 . q 退出',
    'ui.quit_hint' => '按 q 退出。',
    'ui.quarantine'           => '⚠ 之前的排行榜无法读取 — 已存档为 {file}',
    'ui.plain_quarantine'     => 'x 之前的排行榜无法读取 - 已存档为 {file}',
    'notty.line1'            => 'candy-flappy 需要一个能渲染其输出的终端。',
    'notty.line2'            => 'stdout 不是交互式终端，或检测到 TERM=dumb。',
    'size.notice'            => 'candy-flappy 需要 {need} 的终端；当前是 {have}。',
    'size.resume'            => '调整窗口大小，游戏就会在此继续。',
    'config.no_dir'          => '找不到配置所在的位置 — 请将 $HOME 或 $XDG_CONFIG_HOME 指向你的配置目录。',
    'config.problem'         => '{path} 中：{detail}',
    'bin.usage'              => "candy-flappy — 面向终端的 Flappy Bird 风格游戏\n\nUsage:\n  candy-flappy            Play\n  candy-flappy --version  Print the version\n  candy-flappy -h, --help Show this help\n\n空格/回车/上/w 拍击 · r 重新开始 · q/Esc 退出 — 需要 62x21 终端",
    'bin.unknown_argument'   => 'candy-flappy: 未知参数: {arg}',
    'bin.missing_extensions' => 'candy-flappy: 缺少必需的 PHP 扩展: {list}',
    'bin.no_tty'             => "candy-flappy: 这个游戏需要在 stdout 上使用交互式终端。\n请在终端窗口中运行，或设置 FORCE_COLOR=1 以有意绘制到管道。",
    'bin.keys_ignored'       => 'candy-flappy: 已忽略键位文件: {problem}',
    'bin.new_best'           => 'candy-flappy: 新纪录 — {score}',
];
