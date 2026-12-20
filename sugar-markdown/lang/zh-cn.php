<?php

/**
 * Chinese (Simplified) translations for sugar-markdown.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'theme.read_failed'            => '无法读取主题文件：{path}',
    'theme.file_too_large'         => '主题文件超过 {bytes} 字节上限：{path}',
    'theme.json_invalid'           => '主题文件中的 JSON 无效',
    'theme.json_object'            => '主题 JSON 必须解码为对象',
    'theme.bad_color'              => '无效的颜色指定: {spec}',
    'renderer.unknown_style'       => '未知标准样式：{name} — {styles}',
    'renderer.stream_invalid'      => 'write() 需要流资源',
    'renderer.stream_not_writable' => 'write() 需要可写的流；获得的模式为 "{mode}"',
    'renderer.write_failed'        => '向输出流写入 {bytes} 字节失败',
    'renderer.chunk_invalid'       => 'stream() 的块必须是字符串',
    'sink.closed'                  => '接收器已关闭',
    'sink.parent_missing'          => '输出目录不存在: {dir}',
    'sink.path_unwritable'         => '输出路径不可写: {path}',
    'sink.open_failed'             => '打开输出路径失败: {path}',
    'sink.flush_failed'            => '刷新输出流失败',
    'writer.feed_after_close'      => '在 close() 之后调用了 feed() — 写入器已完成',
    'blockstack.pop_empty' => '块栈为空',
    'theme.mapper_not_style' => 'Theme::mapStyles() 期望映射器返回 Style，实际收到 {type}',
    'theme.with_slot_not_style' => 'Theme::with(): "{slot}" 不是 Style 槽位；有效槽位: {slots}',
    'theme.marker_format_invalid' => 'Theme::orderedListMarkerFormat "{format}" 不是可用于单个整数的 sprintf 格式：{error}',
    'fold.marker' => '▸ 已折叠',
    'glamour.value_too_large' => '主题 {key} 超出上限 {limit}',
];
