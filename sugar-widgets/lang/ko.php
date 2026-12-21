<?php

/**
 * Korean translations for sugar-widgets.
 *
 * @return array<string, string>
 */

declare(strict_types=1);

return [
    'tabs.bad_index'              => '탭 인덱스가 범위 밖입니다',
    'tabs.neg_width'              => '탭 너비는 >= 0 이어야 합니다',
    'tabs.neg_padding'            => '탭 레이블 여백은 >= 0 이어야 합니다',
    'tabs.zone_key_empty'         => '탭 영역 키는 비워 둘 수 없습니다',
    'tabs.close_glyph_empty'      => '탭 닫기 기호는 비워 둘 수 없습니다',
    'tabs.scroll_mark_empty'      => '탭 스크롤 표시는 비어 있으면 안 됩니다',
    'progress.width_nonneg'       => '진행률 너비는 >= 0이어야 합니다',
    'tree.dim_nonneg'             => '트리 너비/높이는 >= 0이어야 합니다',
    'help.width_nonneg'           => '도움말 너비는 >= 0이어야 합니다',
    'stopwatch.interval_positive' => '스톱워치 간격은 > 0이어야 합니다',
    'timer.duration_nonneg'       => '타이머 지속 시간은 >= 0이어야 합니다',
    'timer.interval_positive'     => '타이머 간격은 > 0이어야 합니다',
    'paginator.arabic_format_invalid' => '아랍어 형식에는 %d 자리 표시자가 정확히 두 개 있어야 하며(예: "%d/%d"), 다른 % 지정자는 사용할 수 없습니다',
    'progress.bad_percent_format' => '퍼센트 형식은 정수 1개의 유효한 형식이어야 합니다',
    'progress.bad_value_format' => '값 형식은 정수 2개의 유효한 형식이어야 합니다',
    'progress.rune_cell_width' => '바 문자는 정확히 표시 셀 1개 너비여야 합니다',
    'progress.color_func_type' => '색상 함수는 색상 값을 반환해야 합니다',
    'progress.percent_scale' => '백분율 눈금 오류: withPercent({value})이 1.0을 초과합니다 — 눈금은 0..1이므로 {value}와 같은 0-100 백분율은 withPercent({fraction})을 의미합니다 (100으로 나누기)',
    'tabs.next_tab' => '다음 탭',
    'tabs.prev_tab' => '이전 탭',
    'tabs.jump_to' => '탭 {index}(으)로 이동',
    'tabs.close_tab' => '탭 닫기',
    'timer.paused_tag' => '일시정지',
    'timer.timeout_tag' => '시간 초과',
    'timer.not_started_tag' => '시작되지 않음',
    'stopwatch.not_started_tag' => '시작되지 않음',
    'stopwatch.paused_tag' => '일시정지',
    'key.bad_binding' => '잘못된 키 바인딩 {key}: 소문자 키 이름(ctrl+c, shift+tab, pageup, f5) 또는 인쇄 가능한 문자 하나를 사용하세요',
    'key.bad_binding_type' => '키 바인딩 키는 문자열이어야 하며, 받은 형식: {type}',
    'tree.use_branch_for_children' => '노드에 자식이 있으면 branch() 팩토리를 사용하세요',
    'button.pressed' => '{label} 실행됨',
    'rule.length_nonneg' => '구분선 길이는 0 이상이어야 합니다',
    'rule.bad_rune' => '구분선 문자는 정확히 한 칸을 차지해야 합니다',

    // Help/HelpOverlay.php, Key/KeyView.php
    'help_overlay.height_positive' => '도움말 오버레이 높이는 1 이상이어야 합니다',
    'help_overlay.more_marker' => '… 더 보기 …',
    'key_view.bad_columns' => '키 보기 열은 동작 이름 목록의 목록이어야 합니다',
    'key_view.column_size_nonneg' => '키 보기 열 크기는 0 이상이어야 합니다',

    // Confirm/Confirm.php
    'confirm.word_empty' => '입력할 확인 단어는 비어 있을 수 없습니다',
    'confirm.affirmatives_empty' => '긍정 키 집합에는 비어 있지 않은 키가 하나 이상 있어야 합니다',
    'confirm.affirmative_not_string' => '긍정 키는 문자열이어야 합니다. 받은 형식: {type}',
    'confirm.affirmative_not_single_key' => '긍정 키 "{key}"는 한 글자보다 길어서 키 한 번 입력으로는 일치할 수 없습니다',
    'confirm.affirmative_whitespace' => '긍정 키는 공백일 수 없습니다. Space, Enter, Tab은 문자 키가 아니므로 키 입력과 일치할 수 없습니다',
    'confirm.rejected_hint' => '"{typed}"이(가) "{word}"와(과) 일치하지 않습니다',
];
