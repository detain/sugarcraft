<?php

/**
 * Japanese translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => 'タブインデックスが範囲外です',
    'tabs.neg_width'              => 'タブの幅は >= 0 である必要があります',
    'tabs.neg_padding'            => 'タブラベルの余白は >= 0 である必要があります',
    'tabs.zone_key_empty'         => 'タブのゾーンキーは空にできません',
    'tabs.close_glyph_empty'      => 'タブの閉じる記号は空にできません',
    'tabs.scroll_mark_empty'      => 'タブのスクロールマークは空にできません',
    'progress.width_nonneg'       => 'プログレスの幅は >= 0 である必要があります',
    'tree.dim_nonneg'             => 'ツリーの幅/高さは >= 0 である必要があります',
    'help.width_nonneg'           => 'ヘルプの幅は >= 0 である必要があります',
    'stopwatch.interval_positive' => 'ストップウォッチの間隔は > 0 である必要があります',
    'timer.duration_nonneg'       => 'タイマーの持続時間は >= 0 である必要があります',
    'timer.interval_positive'     => 'タイマーの間隔は > 0 である必要があります',
    'paginator.arabic_format_invalid' => 'アラビア数字形式は %d 指定子をちょうど2つ含む必要があります（例: "%d/%d"）。他の % 指定子は使用できません',
    'progress.bad_percent_format' => 'パーセント形式は整数1個の有効な整形形式でなければなりません',
    'progress.bad_value_format' => '値形式は整数2個の有効な整形形式でなければなりません',
    'progress.rune_cell_width' => 'バーの文字はちょうど1表示セル幅でなければなりません',
    'progress.color_func_type' => '色関数は色値を返す必要があります',
    'progress.percent_scale' => 'パーセントのスケールエラー: withPercent({value}) は 1.0 を超えています — スケールは 0..1 です。{value} のような 0-100 の値は withPercent({fraction}) を意味します（100 で割ってください）',
    'tabs.next_tab' => '次のタブ',
    'tabs.prev_tab' => '前のタブ',
    'tabs.jump_to' => 'タブ{index}へ移動',
    'tabs.close_tab' => 'タブを閉じる',
    'timer.paused_tag' => '一時停止',
    'timer.timeout_tag' => 'タイムアウト',
    'timer.not_started_tag' => '未開始',
    'stopwatch.not_started_tag' => '未開始',
    'stopwatch.paused_tag' => '一時停止',
    'key.bad_binding' => '無効なキーバインド {key}：小文字のキー名 (ctrl+c, shift+tab, pageup, f5) または印字可能文字1文字を使用してください',
    'key.bad_binding_type' => 'キーバインドのキーは文字列である必要があります。受け取った型: {type}',
    'tree.use_branch_for_children' => '子ノードがある場合は branch() ファクトリを使用してください',
    'button.pressed' => '{label} を実行しました',
    'rule.length_nonneg' => '罫線の長さは 0 以上である必要があります',
    'rule.bad_rune' => '罫線の文字はちょうど 1 セル幅である必要があります',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => 'ヘルプオーバーレイの高さは 1 以上である必要があります',
    'help_overlay.more_marker' => '…もっと見る…',
    'key_view.bad_columns' => 'キービューの列はアクション名のリストのリストである必要があります',
    'key_view.column_size_nonneg' => 'キービューの列サイズは 0 以上である必要があります',

    // Confirm/Confirm.php
    'confirm.word_empty' => '入力する確認語は空にできません',
    'confirm.affirmatives_empty' => '肯定キーの集合には空でないキーが少なくとも 1 つ必要です',
    'confirm.affirmative_not_string' => '肯定キーは文字列でなければなりません（受け取った型: {type}）',
    'confirm.affirmative_not_single_key' => '肯定キー「{key}」は 1 文字より長いため、1 回のキー入力では一致しません',
    'confirm.affirmative_whitespace' => '肯定キーに空白は使えません。Space、Enter、Tab は文字キーではないため、キー入力と一致することはありません',
    'confirm.rejected_hint' => '「{typed}」は「{word}」と一致しません',
];
