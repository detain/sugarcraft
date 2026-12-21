<?php

/**
 * Traditional Chinese translations for sugar-widgets.
 *
 * Keys and placeholder tokens are contract: they ride lang/en.php verbatim
 * (only values are translated).
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => '標籤索引超出範圍',
    'tabs.neg_width'              => '標籤寬度必須 >= 0',
    'tabs.neg_padding'            => '標籤文字內邊距必須 >= 0',
    'tabs.zone_key_empty'         => '標籤頁區域鍵不能為空',
    'tabs.close_glyph_empty'      => '標籤頁關閉符號不能為空',
    'tabs.scroll_mark_empty'      => '標籤捲動標記不能為空',
    'progress.width_nonneg'       => '進度條寬度必須 >= 0',
    'tree.dim_nonneg'             => '樹寬/高必須 >= 0',
    'help.width_nonneg'           => '說明寬度必須 >= 0',
    'stopwatch.interval_positive' => '碼錶間隔必須 > 0',
    'timer.duration_nonneg'       => '計時器持續時間必須 >= 0',
    'timer.interval_positive'     => '計時器間隔必須 > 0',
    'paginator.arabic_format_invalid' => '阿拉伯數字格式必須恰好包含兩個 %d 佔位符（例如 "%d/%d"），且不能包含其他 % 序列',
    'progress.bad_percent_format' => '百分比格式必須是接受一個整數的有效格式',
    'progress.bad_value_format' => '值格式必須是接受兩個整數的有效格式',
    'progress.rune_cell_width' => '進度條字元必須恰好佔一個顯示單元',
    'progress.color_func_type' => '顏色函式必須傳回顏色值',
    'progress.percent_scale' => '百分比刻度錯誤：withPercent({value}) 大於 1.0 — 刻度為 0..1，因此 {value} 這樣的 0-100 百分比應寫成 withPercent({fraction})（除以 100）',
    'tabs.next_tab' => '下一個標籤頁',
    'tabs.prev_tab' => '上一個標籤頁',
    'tabs.jump_to' => '跳轉至標籤頁 {index}',
    'tabs.close_tab' => '關閉標籤頁',
    'timer.paused_tag' => '已暫停',
    'timer.timeout_tag' => '逾時',
    'timer.not_started_tag' => '未開始',
    'stopwatch.not_started_tag' => '未開始',
    'stopwatch.paused_tag' => '已暫停',
    'key.bad_binding' => '無效的按鍵綁定 {key}：請使用小寫按鍵名稱 (ctrl+c, shift+tab, pageup, f5) 或單一可列印字元',
    'key.bad_binding_type' => '按鍵綁定的鍵必須是字串，收到的型別為 {type}',
    'tree.use_branch_for_children' => '當節點有子節點時，請使用 branch() 工廠函式',
    'button.pressed' => '已觸發 {label}',
    'rule.length_nonneg' => '分隔線長度必須 >= 0',
    'rule.bad_rune' => '分隔線字元必須恰好佔一個儲存格',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => '說明浮層的高度必須 >= 1',
    'help_overlay.more_marker' => '… 更多 …',
    'key_view.bad_columns' => '按鍵檢視的欄必須是由動作名稱清單組成的清單',
    'key_view.column_size_nonneg' => '按鍵檢視的欄大小必須 >= 0',

    // Confirm/Confirm.php
    'confirm.word_empty' => '需要輸入的確認字詞不能為空',
    'confirm.affirmatives_empty' => '確認鍵集合必須至少包含一個非空按鍵',
    'confirm.affirmative_not_string' => '確認鍵必須是字串，收到 {type}',
    'confirm.affirmative_not_single_key' => '確認鍵「{key}」超過一個字元，單次按鍵永遠無法與之匹配',
    'confirm.affirmative_whitespace' => '確認鍵不能是空白字元：空格、Enter 和 Tab 不是字元鍵，按鍵永遠無法與之匹配',
    'confirm.rejected_hint' => '「{typed}」與「{word}」不符',
];
