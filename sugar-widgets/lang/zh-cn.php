<?php

/**
 * Simplified Chinese translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => '标签索引超出范围',
    'tabs.neg_width'              => '标签宽度必须 >= 0',
    'tabs.neg_padding'            => '标签文字内边距必须 >= 0',
    'tabs.zone_key_empty'         => '标签页区域键不能为空',
    'tabs.close_glyph_empty'      => '标签页关闭符号不能为空',
    'tabs.scroll_mark_empty'      => '标签滚动标记不能为空',
    'progress.width_nonneg'       => '进度条宽度必须 >= 0',
    'tree.dim_nonneg'             => '树宽/高必须 >= 0',
    'help.width_nonneg'           => '帮助宽度必须 >= 0',
    'stopwatch.interval_positive' => '秒表间隔必须 > 0',
    'timer.duration_nonneg'       => '计时器持续时间必须 >= 0',
    'timer.interval_positive'     => '计时器间隔必须 > 0',
    'paginator.arabic_format_invalid' => '阿拉伯数字格式必须恰好包含两个 %d 占位符（例如 "%d/%d"），且不能包含其他 % 序列',
    'progress.bad_percent_format' => '百分比格式必须是接受一个整数的有效格式',
    'progress.bad_value_format' => '值格式必须是接受两个整数的有效格式',
    'progress.rune_cell_width' => '进度条字符必须恰好占一个显示单元',
    'progress.color_func_type' => '颜色函数必须返回颜色值',
    'progress.percent_scale' => '百分比刻度错误：withPercent({value}) 大于 1.0 — 刻度为 0..1，因此 {value} 这样的 0-100 百分比应写作 withPercent({fraction})（除以 100）',
    'tabs.next_tab' => '下一个标签页',
    'tabs.prev_tab' => '上一个标签页',
    'tabs.jump_to' => '跳转到标签页 {index}',
    'tabs.close_tab' => '关闭标签页',
    'timer.paused_tag' => '已暂停',
    'timer.timeout_tag' => '超时',
    'timer.not_started_tag' => '未开始',
    'stopwatch.not_started_tag' => '未开始',
    'stopwatch.paused_tag' => '已暂停',
    'key.bad_binding' => '无效的按键绑定 {key}：请使用小写按键名 (ctrl+c, shift+tab, pageup, f5) 或单个可打印字符',
    'key.bad_binding_type' => '按键绑定的键必须是字符串，收到的类型为 {type}',
    'tree.use_branch_for_children' => '当节点有子节点时，请使用 branch() 工厂函数',
    'button.pressed' => '已触发 {label}',
    'rule.length_nonneg' => '分隔线长度必须 >= 0',
    'rule.bad_rune' => '分隔线字符必须恰好占一个单元格',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => '帮助浮层的高度必须 >= 1',
    'help_overlay.more_marker' => '… 更多 …',
    'key_view.bad_columns' => '按键视图的列必须是由操作名列表组成的列表',
    'key_view.column_size_nonneg' => '按键视图的列大小必须 >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => '需要输入的确认词不能为空',
    'confirm.affirmatives_empty' => '确认键集合必须至少包含一个非空按键',
    'confirm.affirmative_not_string' => '确认键必须是字符串，收到 {type}',
    'confirm.affirmative_not_single_key' => '确认键“{key}”超过一个字符，单次按键永远无法与之匹配',
    'confirm.affirmative_whitespace' => '确认键不能是空白字符：空格、Enter 和 Tab 不是字符键，按键永远无法与之匹配',
    'confirm.rejected_hint' => '“{typed}”与“{word}”不匹配',
];
