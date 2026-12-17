<?php

/**
 * Simplified Chinese translations for candy-mdview.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'render.unknown_theme' => '未知主题：{name} —— JSON 样式文件请使用 --theme-config',
    'render.style_overrides_theme' => '注意：--style "{style}" 覆盖 --theme "{theme}"',
    'render.config_unreadable' => '配置文件不可读：{path}',
    'render.config_too_large' => '配置文件超过 {limit} 字节：{path}',
    'render.config_invalid' => '配置文件不是有效的 JSON 对象：{path}（{error}）',
    'render.config_unknown_key' => '配置文件中的未知键：{path}（{keys}）',
    'render.config_bad_value' => '{path} 中的 {key} 无效：应为 {expected}',
    'render.theme_config_unreadable' => '主题配置不可读：{path}',
    'render.theme_config_too_large' => '主题配置超过 {limit} 字节：{path}',
    'render.theme_config_unrecognized' => '主题配置既不匹配扁平 schema 也不匹配 glamour schema：{path}',
    'glamour.decoration_unsafe' => '主题 {slot} 只能包含换行、制表符和空格',
    'render.no_input_tty' => '无输入：请指定文件、向标准输入传入 Markdown，或运行 --help',
    'render.no_input_empty' => '无输入：标准输入为空',
    'render.stdin_label' => '标准输入',
    'render.pager_needs_tty' => '分页器需要终端；请去掉 -p 直接渲染到标准输出',
    'render.file_missing' => '无法打开 {path}：文件不存在',
    'render.file_is_directory' => '无法打开 {path}：这是一个目录',
    'render.file_unreadable' => '无法打开 {path}：文件不可读',
    'render.binary_input' => '拒绝渲染 {path}：不是文本文件',
    'render.input_too_large' => '输入超过 {limit} 字节：{path}',
    'render.output_truncated' => '输出超过 {limit} 字节：丢弃 {dropped} 字节',
    'render.pathological_input' => '拒绝渲染 {path}：强调分隔符连续串超过 {run} 个字符',
    'render.fetch_failed' => '无法获取 {url}：{reason}',
    'render.directory_empty' => '{path} 中没有 Markdown 文档：已查找 README.md、README.markdown、index.md 及单个 *.md',
    'render.directory_ambiguous' => '{path} 中没有唯一文档：找到 {found} —— 请显式指定其一',
    'render.directory_chosen' => '正在从目录参数 {path} 渲染 {chosen}',
    'render.width_invalid' => '无效的 --width 值：{value}（应为 0 到 9999 之间的整数；0 表示不换行）',
    'render.expected_non_empty_string' => '非空字符串',
    'render.expected_width_range' => '0-9999 之间的整数',
    'render.expected_boolean' => '布尔值',
    'render.expected_keymap_object' => '由动作与组合键配对组成的对象',
    'render.expected_chord_form' => '形如 "x"、"ctrl-x" 或 "alt-x" 的组合键',
];
