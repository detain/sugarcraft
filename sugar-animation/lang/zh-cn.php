<?php

/**
 * Simplified Chinese translations for sugar-animation.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'decoder.no_file'            => 'sugar-animation：文件不存在：{path}',
    'decoder.no_gd'              => 'sugar-animation: 解码 GIF 需要安装 GD 图像扩展（ext-gd）- .ansi 艺术播放不需要它',
    'decoder.not_gif'            => 'sugar-animation：不是 GIF 文件',
    'decoder.unreadable'         => 'sugar-animation: 无法读取文件：{path}',
    'decoder.input_too_large'    => 'sugar-animation: 文件过大（最多 {max}）',
    'decoder.not_a_file' => 'sugar-animation: 不是文件：{path}',
    'decoder.too_many_frames' => 'sugar-animation: 帧数过多（最多 {max}）',
    'decoder.total_cells_too_large' => 'sugar-animation: 总单元格数超出上限（最多 {max} 单元格）',
    'decoder.grid_too_large'     => 'sugar-animation: 单元格网格过大（最多 {max} 个单元格）',
    'decoder.grid_too_small'     => 'sugar-animation：单元格网格尺寸必须为正数',
    'decoder.truncated'          => 'sugar-animation：GIF 文件被截断',
    'decoder.screen_too_large'   => 'sugar-animation：GIF 屏幕尺寸超过上限（{max} 像素）',
    'decoder.screen_too_small'   => 'sugar-animation: GIF 屏幕尺寸必须为正数',
    'artlibrary.not_a_directory' => 'sugar-animation: 不是目录：{dir}',
    'artlibrary.cannot_list'     => 'sugar-animation: 无法列出目录：{dir}',
    'ansiart.cannot_read'        => 'sugar-animation: 无法读取艺术文件：{path}',
    'ansiart.read_failed'        => 'sugar-animation: 读取艺术文件失败：{path}',
    'player.status' => '帧 {current}/{total}  ·  {preset}  ·  {state}',
    'player.hint' => '空格 暂停   {arrows} 单帧   d 预设   q 退出',
    'player.no_frames' => '(无帧)',
    'player.quit_hint' => 'q 退出',
    'player.playing' => '播放中',
    'player.paused' => '已暂停',
    'player.preset.solid' => '实心',
    'player.preset.density' => '密度',
    'ansiart.too_large' => 'sugar-animation: .ansi 输入过大（最大 {max}）',
    'ansiart.height_mismatch' => 'sugar-animation: 重绘帧声明 {declared} 行但绘制了 {painted} 行',

    'ansiart.empty' => 'sugar-animation: 空字节串，无可解析内容',
    'ansiart.split_failed' => 'sugar-animation: 帧分割失败（PCRE 错误）',
    'ansiart.no_renderable' => 'sugar-animation: 字节串中未找到可渲染的单元格',
    'ansiart.too_many_cells' => 'sugar-animation: 单元格过多（最大 {max} 个单元格）',
    'ansiart.frame_out_of_range' => 'sugar-animation: 帧 {frame} 超出范围 0..{max}',
    'artloop.frame_count' => 'sugar-animation: ArtLoop frameCount 必须 >= 1，实际为 {value}',
    'artloop.cycle_overflow' => 'sugar-animation: ArtLoop 周期溢出为非有限时长（frameCount × frameSeconds + pauseSeconds = {cycle}）',
    'artloop.cycle_stalled' => 'sugar-animation: ArtLoop 周期永远不会推进（frameSeconds 和 pauseSeconds 均为零）',
    'artloop.elapsed_finite' => 'sugar-animation: ArtLoop elapsedSeconds 必须为有限值，实际为 {value}',
    'artloop.elapsed_negative' => 'sugar-animation: ArtLoop elapsedSeconds 必须 >= 0，实际为 {value}',
    'artloop.duration_finite' => 'sugar-animation: ArtLoop {name} 必须为有限值，实际为 {value}',
    'artloop.duration_negative' => 'sugar-animation: ArtLoop {name} 必须 >= 0，实际为 {value}',
    'artlibrary.unknown_depth' => 'sugar-animation: ArtLibrary 未知深度标记 \'{tag}\'（期望 tc|256|16）',
    'artlibrary.rng_range' => 'sugar-animation: ArtLibrary rng 必须返回 0..{max} 范围内的 int',
    'player.poll_interval' => 'sugar-animation: Player::{method}() 需要正有限轮询间隔（秒）或 null，实际为 {value}。',
    'player.poll_delay' => 'sugar-animation: Player::withWatch() 需要正有限轮询间隔（秒）或 null；延迟闭包返回了 {value}。',
    'player.start_index' => 'sugar-animation: Player 起始索引 {index} 超出 {count} 帧的范围',
    'player.fixed_fps' => 'sugar-animation: Player::withFixedFps() 需要正有限 fps，实际为 {value}',
    'player.max_seconds' => 'sugar-animation: Player::withMaxSeconds() 需要正有限的秒数，实际为 {value}',
    'player.loops' => 'sugar-animation: Player::withLoops() 需要 null 或 >= 1 的播放次数，实际为 {value}',
    'gifencoder.loops_negative' => 'sugar-animation: GifEncoder::withLoops() 需要非负循环次数（0 = 无限），实际为 {value}。',
    'gifencoder.loops_max' => 'sugar-animation: GifEncoder::withLoops() 需要不超过 {max} 的循环次数（NETSCAPE 字段为 16 位；0 = 无限），实际为 {value}。',
    'gifencoder.no_frames' => 'sugar-animation: GifEncoder::encode() 需要至少一帧。',
    'gifencoder.frame_mismatch' => 'sugar-animation: GifEncoder::encode() 帧 {index} 为 {width}x{height}，但每一帧必须与第一帧（{first}x{second}）匹配。',
];
