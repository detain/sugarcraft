<?php

/**
 * Simplified Chinese translations for candy-minesweeper.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'board.too_small' => '棋盘太小',
    'board.minecount_out_of_range' => '地雷数量超出范围',
    'board.rows_shape_mismatch' => '网格数据与 {width}×{height} 棋盘不匹配',
    'custom.min_rows' => '行数至少为 2',
    'custom.min_cols' => '列数至少为 2',
    'custom.max_rows' => '行数最多为 50',
    'custom.max_cols' => '列数最多为 50',
    'custom.min_mines' => '至少需要 1 个地雷',
    'custom.max_mines' => '地雷太多——请保留一个安全的起始区域',
    'custom.min_area'            => '自定义棋盘至少需要 10 个格子（行 × 列）',
    'custom.label' => '{width}×{height} · 地雷 {mines} 个',
    'ui.status' => '地雷: {mines}  ·  旗帜: {flags}  ·  剩余: {remaining}  ·  时间: {time}',
    'ui.status_stats' => '{preset}  ·  旗帜: {flags}  ·  剩余: {remaining}  ·  时间: {time}  ·  最佳: {best}',
    'ui.preset_easy' => '初级',
    'ui.preset_standard' => '标准',
    'ui.preset_medium' => '中级',
    'ui.preset_expert' => '专家',
    'ui.boom' => '💥 砰 — 按 r 重新开始 · n 选择棋盘',
    'ui.cleared' => '★ 通关 — 按 r 再玩一局 · n 选择棋盘',
    'ui.help_rules' => '数字表示周围地雷数 · 标记可疑地雷 · 翻开所有安全格获胜',
    'ui.help_moves' => '↑ ↓ ← → / hjkl  移动  ·  space / enter  翻开',
    'ui.help_board' => '左键  翻开 · f / 右键  插旗/? · c / 中键  翻开周围',
    'ui.help_loss' => '{mark} 错误旗帜 · * 漏掉的地雷',
    'ui.help_session' => 'r  重开 · n  新局 · S  保存 · L  读取 · q / Esc / Ctrl+C  退出',
    'ui.saved' => '游戏已保存',
    'ui.restarted' => '棋盘已重新开始',
    'ui.loaded' => '已读取存档',
    'ui.no_save' => '没有可读取的存档',
    'ui.load_refused' => '已拒绝存档(不可读或被篡改)',
    'ui.save_failed' => '保存失败',
    'ui.chord_not_ready' => '开周围需插旗数与数字一致',
    'ui.confirm_quit' => '再按一次 q 退出 — 游戏尚未保存',
    'ui.resume' => '有存档等待 — 按 L 读取',
    'ui.game_over' => '游戏结束 — 按 r 重新开始',
    'ui.flags_full' => '旗已放完',
    'ui.new_best' => '新纪录',
    'ui.beat_best' => '{prev} → 新纪录',
    'ui.picker_title' => '选择棋盘',
    'ui.picker_custom' => '自定义',
    'ui.picker_hint' => '1-4 开始 · c 自定义棋盘 · q / Esc 返回',
    'ui.picker_tally' => '已玩 {games} 局 · 胜 {wins} 局 · 胜率 {rate}%',
    'ui.form_width' => '宽度',
    'ui.form_height' => '高度',
    'ui.form_mines' => '地雷',
    'ui.form_hint' => '输入数字 · Tab 下一项 · 在雷数处 Enter 开始 · Esc 返回',
    'ui.fit_notice' => 'candy-minesweeper 需要 {need} 行高的终端；当前只有 {have} 行。放大窗口即可继续游戏。按 q 退出，或按 n 换更小的棋盘。',
    'ui.fit_notice_cols' => 'candy-minesweeper 需要 {need} 列宽的终端；当前只有 {have} 列。放大窗口即可继续游戏。按 q 退出，或按 n 换更小的棋盘。',
];
